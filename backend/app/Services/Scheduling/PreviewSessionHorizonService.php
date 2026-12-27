<?php

namespace App\Services\Scheduling;

use App\Services\BackfillScheduleOccurrenceIdentityService;
use App\Services\TeacherClassCalendar;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ADR-006 Phase 1A — PreviewSessionHorizon (read-only dry-run DTO).
 * Never creates ClassSession; never mutates entitlement / coverage / ledger.
 */
final class PreviewSessionHorizonService
{
    public const DEFAULT_HORIZON_DAYS = 28;

    public function __construct(
        private ?ScheduleCommitmentClassifier $classifier = null,
        private ?CommitmentOccurrenceExpander $expander = null,
    ) {
        $this->classifier = $classifier ?? new ScheduleCommitmentClassifier();
        $this->expander = $expander ?? new CommitmentOccurrenceExpander();
    }

    /**
     * @return array<string,mixed>
     */
    public function preview(
        int $studentClassId,
        ?Carbon $throughDate = null,
        ?Carbon $today = null,
        ?int $requireCampusId = null,
    ): array {
        $today = ($today ?? Carbon::today('Asia/Taipei'))->copy()->startOfDay();
        $through = ($throughDate ?? $today->copy()->addDays(self::DEFAULT_HORIZON_DAYS))
            ->copy()->startOfDay();

        $course = $this->loadCourse($studentClassId);
        if ($course === null) {
            return $this->emptyResult($studentClassId, $today, $through, [
                'ok' => false,
                'primary_reason' => 'NOT_FOUND',
                'classification' => null,
                'occurrences' => [],
                'pool_projection' => null,
                'auto_ensure_eligible' => false,
                'error' => 'student_class_not_found',
            ]);
        }

        $campusId = (int) ($course->CampusID ?? 0);
        if ($requireCampusId !== null && $requireCampusId > 0 && $campusId !== $requireCampusId) {
            return $this->emptyResult($studentClassId, $today, $through, [
                'ok' => false,
                'primary_reason' => CommitmentReasonCodes::FAIL_BRANCH_ISOLATION,
                'classification' => null,
                'campus_id' => $campusId,
                'occurrences' => [],
                'pool_projection' => null,
                'auto_ensure_eligible' => false,
                'error' => 'branch_isolation',
            ]);
        }

        $recent = $this->loadRecentSessions($studentClassId);
        $classified = $this->classifier->classify($course, $recent, $today);
        $class = $classified['classification'];
        $reason = $classified['primary_reason'];

        $base = [
            'ok' => true,
            'student_class_id' => $studentClassId,
            'campus_id' => $campusId > 0 ? $campusId : null,
            'package_id' => $classified['package_id'],
            'classification' => $class,
            'primary_reason' => $reason,
            'bucket' => $classified['bucket'],
            'guess_required' => (bool) ($classified['guess_required'] ?? false),
            'auto_ensure_eligible' => (bool) ($classified['auto_ensure_eligible'] ?? false),
            'commitment_snapshot' => $classified['commitment_snapshot'],
            'commitment_fingerprint' => $classified['commitment_fingerprint'],
            'contract_slots' => $classified['contract_slots'],
            'history_cadence' => $classified['history_cadence'],
            'suggested_cadence' => null,
            'occurrences' => [],
            'pool_projection' => null,
            'detail' => $classified['detail'] ?? null,
        ];

        if ($class === CommitmentReasonCodes::CLASS_LEGACY) {
            $base['suggested_cadence'] = $classified['history_cadence'];
            $base['auto_ensure_eligible'] = false;

            return $this->wrap($today, $through, $base);
        }

        if ($class !== CommitmentReasonCodes::CLASS_EXPLICIT) {
            $base['auto_ensure_eligible'] = false;

            return $this->wrap($today, $through, $base);
        }

        $cStart = $course->StartDate ? Carbon::parse((string) $course->StartDate) : null;
        $cEnd = $course->EndDate ? Carbon::parse((string) $course->EndDate) : null;
        $planned = $this->expander->expand($classified['contract_slots'], $today, $through, $cStart, $cEnd);
        $weekdays = array_map('intval', array_column($classified['contract_slots'], 'iso_weekday'));
        $slots = $this->loadExistingKeys($studentClassId, $today, $through, $weekdays);
        $detail = $slots === null ? 'transfer_slot_unverified' : null;
        [$existingKeys, $uncertain] = $slots ?? [[], []];
        // A real lesson or dated decision settles the minute, even if an older row also points to it.
        // Stale origins outside the current plan must not block a different minute or a later week.
        if ($uncertain !== []) {
            foreach ($planned as $slot) {
                $key = $slot['date'].'|'.$slot['start_hm'];
                if (isset($uncertain[$key]) && !isset($existingKeys[$key])) {
                    $detail = 'past_slot_unverified';
                    break;
                }
            }
        }
        if ($detail !== null) {
            // A disputed occurrence can change which week consumes the last credit.
            return $this->wrap($today, $through, array_replace($base, [
                'classification' => CommitmentReasonCodes::CLASS_CONFLICT,
                'bucket' => 'commitment_conflict',
                'primary_reason' => CommitmentReasonCodes::BLOCK_COMMITMENT_CONFLICT,
                'detail' => $detail,
                'auto_ensure_eligible' => false,
                'guess_required' => true,
            ]));
        }


        $pkgId = (int) ($course->PackageID ?? 0);
        $poolRemaining = $pkgId > 0 ? $this->loadPackageRemaining($pkgId) : null;
        // Member course entitlement cap (standalone count course): RemainingSessions.
        // Shared pool: do NOT expose remaining on member; use pool_projection only.
        $memberRemaining = (int) ($course->RemainingSessions ?? 0);

        $coverBudget = $pkgId > 0
            ? (int) ($poolRemaining ?? 0)
            : max(0, $memberRemaining);

        $occurrences = [];
        $expectedNew = 0;
        $coveredNew = 0;
        $uncoveredNew = 0;

        foreach ($planned as $o) {
            $key = $o['date'].'|'.$o['start_hm'];
            if (isset($existingKeys[$key])) {
                $occurrences[] = [
                    'date' => $o['date'],
                    'start_hm' => $o['start_hm'],
                    'end_hm' => $o['end_hm'],
                    'iso_weekday' => $o['iso_weekday'],
                    'state' => 'exists',
                    'reason_code' => CommitmentReasonCodes::OK_EXISTS,
                    'covered' => true,
                ];
                continue;
            }

            $expectedNew++;
            if ($coverBudget > 0) {
                $coverBudget--;
                $coveredNew++;
                $occurrences[] = [
                    'date' => $o['date'],
                    'start_hm' => $o['start_hm'],
                    'end_hm' => $o['end_hm'],
                    'iso_weekday' => $o['iso_weekday'],
                    'state' => 'planned_covered',
                    'reason_code' => CommitmentReasonCodes::OK_PLAN,
                    'covered' => true,
                ];
            } else {
                $uncoveredNew++;
                $occurrences[] = [
                    'date' => $o['date'],
                    'start_hm' => $o['start_hm'],
                    'end_hm' => $o['end_hm'],
                    'iso_weekday' => $o['iso_weekday'],
                    'state' => 'planned_uncovered',
                    'reason_code' => CommitmentReasonCodes::OK_PREVIEW_UNCOVERED,
                    'covered' => false,
                ];
            }
        }

        $base['occurrences'] = $occurrences;
        $base['occurrence_summary'] = [
            'planned_total' => count($planned),
            'already_exists' => count($planned) - $expectedNew,
            'expected_new' => $expectedNew,
            'coverable_new' => $coveredNew,
            'uncovered_new' => $uncoveredNew,
        ];

        if ($pkgId > 0) {
            // Pool-layer projection only — never "member pool remaining".
            $base['pool_projection'] = [
                'package_id' => $pkgId,
                'horizon_expected_new' => $expectedNew,
                'horizon_coverable' => $coveredNew,
                'horizon_uncovered' => $uncoveredNew,
                // A shared package may be planned beyond its current ledger
                // balance. Keep the uncovered count as a renewal signal, but
                // never turn future planning into a write-time capacity gate.
                'ensure_would_block' => false,
                'ensure_block_reason' => null,
                'renewal_warning' => $uncoveredNew > 0,
                'overage_sessions' => $uncoveredNew,
            ];
        } else {
            $base['pool_projection'] = null;
            $base['standalone_entitlement'] = [
                'horizon_expected_new' => $expectedNew,
                'horizon_coverable' => $coveredNew,
                'horizon_uncovered' => $uncoveredNew,
            ];
        }

        return $this->wrap($today, $through, $base);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function wrap(Carbon $today, Carbon $through, array $payload): array
    {
        return [
            'meta' => [
                'command' => 'PreviewSessionHorizon',
                'rule_version' => CommitmentReasonCodes::RULE_VERSION,
                'as_of' => $today->toDateString(),
                'through_date' => $through->toDateString(),
                'timezone' => 'Asia/Taipei',
                'default_horizon_days' => self::DEFAULT_HORIZON_DAYS,
                'read_only' => true,
                'writes' => false,
                'will_create_sessions' => false,
                'will_deduct' => false,
            ],
            'preview' => $payload,
        ];
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function emptyResult(int $studentClassId, Carbon $today, Carbon $through, array $payload): array
    {
        $payload['student_class_id'] = $studentClassId;

        return $this->wrap($today, $through, $payload);
    }

    private function loadCourse(int $studentClassId): ?object
    {
        return DB::table('StudentClass as sc')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->where('sc.ID', $studentClassId)
            ->select([
                'sc.ID', 'sc.StudentID', 'sc.TeacherID', 'sc.SubjectID', 'sc.ScheduleMode',
                'sc.RemainingSessions', 'sc.SessionCount', 'sc.SessionDuration',
                'sc.StartDate', 'sc.EndDate', 'sc.Stop', 'sc.PackageID',
                'sc.week', 'sc.time', 'sc.week1', 'sc.time1', 'sc.week2', 'sc.time2',
                'sc.week3', 'sc.time3', 'sc.week4', 'sc.time4', 'sc.week5', 'sc.time5',
                'sc.week6', 'sc.time6', 's.CampusID',
            ])
            ->first();
    }

    /** @return list<object> */
    private function loadRecentSessions(int $studentClassId): array
    {
        return DB::table('ClassSession')
            ->where('StudentClassID', $studentClassId)
            ->whereRaw("LOWER(Status) NOT IN ('cancelled','voided')")
            ->orderByDesc('SessionDate')->orderByDesc('id')
            ->limit(6)
            ->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status'])
            ->all();
    }

    /**
     * @param list<int> $weekdays
     * @return array{array<string,true>,array<string,true>}|null Verified slots, possible past moves, or an unresolved transfer.
     */
    private function loadExistingKeys(int $studentClassId, Carbon $today, Carbon $through, array $weekdays): ?array
    {
        $range = [$today->toDateString(), $through->toDateString()];
        // A move can finish beyond the horizon. Check both dates, but do not count a weekly edit twice.
        $rows = DB::table('ClassSession as cs')
            ->where('cs.StudentClassID', $studentClassId)
            ->where(self::liveLesson(...))
            ->where(fn ($q) => $q->whereBetween('SessionDate', $range)->orWhereBetween('OriginalSessionDate', $range))
            ->get(['id', 'SessionDate', 'StartTime', 'OriginalSessionDate', 'OriginalStartTimeHM', 'IsContractException']);
        [$incoming, $outgoing, $unknown] = $this->transfers($studentClassId, $weekdays);
        $uncertain = [];
        [$keys, $linked] = $this->linkedOrigins($studentClassId, $range, $outgoing);
        foreach ($rows as $r) {
            $keys[self::minute($r->SessionDate, $r->StartTime)] = true;
            // An incoming lesson's birth slot belongs to the source, not the receiving contract.
            if (isset($incoming[(int) $r->id]) || isset($linked[(int) $r->id])) continue;
            $origin = self::frozenOrigin($r, $weekdays);
            if ($origin === null) continue;
            // A weekly rebuild and a legacy early move can leave the same past non-exception row.
            // Its birth minute alone proves neither that we should book nor that the lesson exists.
            if ($r->SessionDate < $range[0] && !(bool) $r->IsContractException) {
                $uncertain[$origin] = true;
                continue;
            }
            $keys[$origin] = true;
        }
        foreach ($outgoing as $id => $row) {
            if ((int) $row->old_student_class_id !== $studentClassId) continue;
            if (isset($linked[$id])) continue;
            if (isset($unknown[$id])) {
                foreach ($unknown[$id] as $date) {
                    if ($date >= $range[0] && $date <= $range[1]) return null;
                }
                continue;
            }
            if ((bool) $row->OriginalSessionDate !== (bool) $row->OriginalStartTimeHM) continue;
            $key = self::frozenOrigin($row, $weekdays) ?? self::minute($row->SessionDate, $row->StartTime);
            $keys[$key] = true;
        }

        return [$keys, $uncertain];
    }

    /**
     * R165: rebuilding a weekly series re-dates rows without changing the original slot.
     * As in ContractSessionSchedule::movedAwayDatesByClass, a destination on a current
     * contract day needs independent evidence of an individual move (linkedOrigins).
     * @param list<int> $weekdays
     */
    private static function frozenOrigin(object $row, array $weekdays): ?string
    {
        if (!$row->OriginalSessionDate || !$row->OriginalStartTimeHM
            || in_array(Carbon::parse($row->SessionDate)->dayOfWeekIso, $weekdays, true)) {
            return null;
        }

        return self::minute($row->OriginalSessionDate, $row->OriginalStartTimeHM);
    }

    private static function minute(string $date, ?string $time): string
    {
        return substr($date, 0, 10).'|'.substr((string) $time, 0, 5);
    }

    private static function liveLesson(Builder $q): void
    {
        $q->whereRaw("LOWER(cs.Status) NOT IN ('cancelled','voided')")
            ->where(fn ($q) => $q->whereNull('cs.Note')->orWhere('cs.Note', 'NOT LIKE', '%cancelled-duplicate-reschedule-placeholder%'));
    }

    /**
     * A connected move ending in a real lesson establishes its origin, including on a contract day.
     * A rescheduled marker by itself could be a stale decision. Never count a makeup as a series lesson.
     *
     * @param  array{string,string}  $range
     * @param  array<int,object>  $outgoing
     * @return array{array<string,true>,array<int,true>} reserved minutes and lessons with a linked decision
     */
    private function linkedOrigins(int $course, array $range, array $outgoing): array
    {
        $anchors = TeacherClassCalendar::latestDatedDecisions()
            ->where('d.student_course_id', $course)->where('d.status', 'rescheduled')
            ->get(['id', 'schedule_date', 'start_time', 'original_schedule_id'])->keyBy('id');
        if ($anchors->isEmpty()) return [[], []];

        $moves = TeacherClassCalendar::latestDatedDecisions()
            ->where('d.student_course_id', $course)
            ->whereIn('d.status', ['scheduled', 'leave'])->whereNotNull('d.original_schedule_id');
        $destinations = (clone $moves)
            ->join('ClassSession as cs', function ($join) {
                $join->on('cs.SessionDate', '=', 'd.schedule_date')
                    ->whereRaw('SUBSTRING(cs.StartTime,1,5) = SUBSTRING(d.start_time,1,5)');
            })
            // Do not restrict this lookup to the visible range. Both dates can be outside it.
            ->where('cs.StudentClassID', $course)
            ->where(self::liveLesson(...))
            ->get(['d.original_schedule_id', 'd.created_at as assigned', 'cs.id as session_id',
                'cs.created_at as lesson_created', 'cs.OriginalSessionDate', 'cs.OriginalStartTimeHM']);
        if ($outgoing) {
            // Join to the exact minute *at handoff*. A later lesson moved by a receiving
            // contract can now be on a different day or outside this preview altogether.
            $byMinute = $moves->get(['d.original_schedule_id', 'd.created_at', 'd.schedule_date', 'd.start_time'])
                ->keyBy(fn ($move) => self::minute($move->schedule_date, $move->start_time));
            foreach ($outgoing as $exit) {
                $move = $byMinute->get(self::minute($exit->SessionDate, $exit->StartTime));
                if (!$move || ($exit->handed_at && $move->created_at > $exit->handed_at)) continue;
                $destinations->push((object) [
                    'session_id' => $exit->id, 'lesson_created' => $exit->lesson_created, 'assigned' => $move->created_at,
                    'original_schedule_id' => $move->original_schedule_id, 'OriginalSessionDate' => $exit->OriginalSessionDate,
                    'OriginalStartTimeHM' => $exit->OriginalStartTimeHM,
                ]);
            }
        }
        $keys = [];
        $linked = [];
        foreach ($destinations as $dest) {
            $parent = $dest->original_schedule_id;
            for ($hop = 0; $hop < BackfillScheduleOccurrenceIdentityService::MAX_HOPS; $hop++) {
                $anchor = $anchors->get((int) $parent);
                if (!$anchor) break;
                $parent = $anchor->original_schedule_id;
                if ($parent) continue;

                // A weekly edit can move the row once before its first individual move.
                // Its immutable original date predates that edit. Never reserve both dates,
                // even when the individual move originated outside the requested range.
                $linked[(int) $dest->session_id] = true;
                if ($anchor->schedule_date < $range[0] || $anchor->schedule_date > $range[1]) break;
                $key = self::minute($anchor->schedule_date, $anchor->start_time);
                if (self::matchesMove($dest, $anchor->schedule_date, $key)) $keys[$key] = true;
                break;
            }
        }

        return [$keys, $linked];
    }

    private static function matchesMove(object $dest, string $fromDate, string $key): bool
    {
        if (!$dest->OriginalSessionDate && !$dest->OriginalStartTimeHM) return true;
        if (!$dest->OriginalSessionDate || !$dest->OriginalStartTimeHM) return false;
        if ($dest->OriginalSessionDate === $fromDate) {
            return self::minute($dest->OriginalSessionDate, $dest->OriginalStartTimeHM) === $key;
        }

        // A newer replacement at this minute cannot substantiate an earlier move.
        return $dest->lesson_created && $dest->assigned && $dest->lesson_created <= $dest->assigned;
    }

    /**
     * Follow the exact lesson across a contiguous chain, including a return to its
     * original owner. Only the first contract can inherit the frozen booking.
     * A course in the middle needs its own linked scheduling decision.
     *
     * @param list<int> $weekdays
     * @return array{array<int,true>,array<int,object>,array<int,list<string>>}
     */
    private function transfers(int $course, array $weekdays): array
    {
        $rows = DB::table('class_session_reassignments as a')
            ->join('ClassSession as cs', 'cs.id', '=', 'a.class_session_id')
            ->leftJoin('StudentClass as src', 'src.ID', '=', 'a.old_student_class_id')
            ->leftJoin('StudentClass as dest', 'dest.ID', '=', 'a.new_student_class_id')
            // Read the whole chain for these sessions, even steps on other contracts.
            ->whereIn('a.class_session_id', fn ($q) => $q->select('class_session_id')
                ->from('class_session_reassignments')
                ->where('old_student_class_id', $course)->orWhere('new_student_class_id', $course))
            ->where(self::liveLesson(...))
            ->orderBy('a.id')
            ->get(['cs.id', 'cs.StudentClassID', 'cs.SessionDate', 'cs.StartTime', 'cs.OriginalSessionDate', 'cs.OriginalStartTimeHM',
                'cs.created_at as lesson_created', 'a.created_at as handed_at',
                'a.old_student_class_id', 'a.new_student_class_id', 'src.StudentID as from_student', 'dest.StudentID as to_student']);
        $incoming = [];
        $outgoing = [];
        $trails = [];
        foreach ($rows->groupBy('id') as $chain) {
            $row = $chain->first();
            $id = (int) $row->id;
            $current = (int) $row->StudentClassID;
            $origin = (int) $row->old_student_class_id;
            $owner = $origin;
            // Even an incomplete trail cannot grant a receiving course a previous
            // course's slot. Keep the actual lesson but require proof of its origin.
            if ($current === $course) $incoming[$id] = true;
            foreach ($chain as $step) {
                if ($owner !== (int) $step->old_student_class_id || $owner === (int) $step->new_student_class_id
                    || !$step->from_student || (int) $step->from_student !== (int) $step->to_student) continue 2;
                $owner = (int) $step->new_student_class_id;
            }
            if ($owner !== $current) continue;
            if ($current === $course && $origin === $course) unset($incoming[$id]);
            // A may move its lesson, switch to B, then B may move it before
            // switching to C. Bound each decision by that owner's own handoff.
            $exit = $chain->firstWhere('old_student_class_id', $course);
            if (!$exit) continue;
            $outgoing[$id] = clone $row;
            $outgoing[$id]->handed_at = $exit->handed_at;
            $trails[$id] = $chain->reverse()->values()->all();
        }

        $unknown = $this->recoverHandoffs($course, $trails, $outgoing, $weekdays);
        return [$incoming, $outgoing, $unknown];
    }

    /**
     * Reassigning a contract leaves the date untouched. Undo only audited changes
     * on the receiving owners, walking back from the live minute by session ID.
     * Read just the slot fields in one batch. No notes or operator details.
     *
     * @param  array<int,list<object>>  $trails  newest owner first
     * @param  array<int,object>  $outgoing
     * @param  list<int>  $weekdays
     * @return array<int,list<string>> Unverified transfers with dates that may affect the source.
     */
    private function recoverHandoffs(int $course, array $trails, array $outgoing, array $weekdays): array
    {
        if (!$trails) return [];
        $unknown = [];
        $candidates = [];
        $candidateDates = [];
        $events = DB::table('schedule_audit_logs')->whereIn('session_id', array_keys($trails))
            ->where('action_type', 'update')->orderByDesc('id')
            ->get(['session_id', 'created_at',
                'old_data->StudentClassID as old_course', 'new_data->StudentClassID as new_course',
                'old_data->SessionDate as old_date', 'new_data->SessionDate as new_date',
                'old_data->StartTime as old_time', 'new_data->StartTime as new_time'])
            ->groupBy('session_id');
        foreach ($trails as $id => $steps) {
            $exit = $outgoing[$id];
            $dates = [(string) $exit->SessionDate, (string) $exit->OriginalSessionDate];
            $broken = false;
            $index = 0;
            $lastRewoundOwner = 0;
            foreach ($events->get($id, []) as $event) {
                if ((int) $event->old_course !== (int) $event->new_course) continue;
                if ($event->old_date === $event->new_date && $event->old_time === $event->new_time) continue;
                if ($exit->handed_at && $event->created_at && $event->created_at < $exit->handed_at) break;
                if (!self::validSlot($event->old_date, $event->old_time) || !self::validSlot($event->new_date, $event->new_time)) {
                    $broken = true;
                    break;
                }
                $before = self::minute($event->old_date, $event->old_time);
                $after = self::minute($event->new_date, $event->new_time);
                if ($before === $after) continue;
                if ($after !== self::minute($exit->SessionDate, $exit->StartTime)) {
                    $broken = true;
                    break;
                }
                // Some owners never changed the date. Skip only those legs. Never
                // walk back across the source's own move (resolved by linkedOrigins).
                while (isset($steps[$index]) && (int) $steps[$index]->new_student_class_id !== (int) $event->new_course) {
                    if ((int) $steps[$index]->old_student_class_id === $course) break 2;
                    $index++;
                }
                $leg = $steps[$index] ?? null;
                if (!$leg || ($leg->handed_at && $event->created_at < $leg->handed_at)) break;
                $exit->SessionDate = $event->old_date;
                $exit->StartTime = $event->old_time;
                $dates[] = (string) $event->old_date;
                $lastRewoundOwner = $index;
            }

            if ($broken) {
                $unknown[$id] = $dates;
                continue;
            }
            $birth = $exit->OriginalSessionDate;
            $clock = $exit->OriginalStartTimeHM;
            $minute = self::minute($exit->SessionDate, $exit->StartTime);
            if (!$birth || !$clock || self::minute($birth, $clock) === $minute) continue;
            $birthDay = Carbon::parse($birth)->dayOfWeekIso;
            $exitDay = Carbon::parse($exit->SessionDate)->dayOfWeekIso;
            if (!in_array($birthDay, $weekdays, true) || !in_array($exitDay, $weekdays, true)) continue;
            if ($birthDay === $exitDay) {
                $unknown[$id] = $dates;
                continue;
            }
            // A weekly rebuild can change weekdays before handoff. Check whether a
            // receiver moved TO the proposed handoff minute without a matching audit.
            $candidateDates[$exit->SessionDate] = true;
            foreach (array_slice($steps, $lastRewoundOwner, null, true) as $i => $step) {
                $candidates[$step->new_student_class_id][$minute][] = [
                    $id, $dates, $step->handed_at, $steps[$i - 1]->handed_at ?? null,
                ];
                if ((int) $step->old_student_class_id === $course) break;
            }
        }
        if ($candidates) {
            $arrivals = TeacherClassCalendar::latestDatedDecisions()
                ->whereIn('d.student_course_id', array_keys($candidates))->whereIn('d.schedule_date', array_keys($candidateDates))
                ->whereIn('d.status', ['scheduled', 'leave', 'rescheduled'])->whereNotNull('d.original_schedule_id')
                ->get(['d.student_course_id', 'd.schedule_date', 'd.start_time', 'd.created_at']);
            foreach ($arrivals as $move) {
                $minute = self::minute($move->schedule_date, $move->start_time);
                foreach ($candidates[$move->student_course_id][$minute] ?? [] as [$id, $dates, $from, $until]) {
                    if ($move->created_at && (($from && $move->created_at < $from) || ($until && $move->created_at > $until))) continue;
                    $unknown[$id] = $dates;
                }
            }
        }

        return $unknown;
    }

    private static function validSlot(mixed $date, mixed $time): bool
    {
        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && is_string($time) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $time) === 1;
    }

    private function loadPackageRemaining(int $packageId): int
    {
        $v = DB::table('course_packages')->where('id', $packageId)->value('remaining_sessions');

        return (int) ($v ?? 0);
    }
}
