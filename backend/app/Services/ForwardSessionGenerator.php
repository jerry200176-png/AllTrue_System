<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractScheduleQuota;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\Scheduling\LessonNotHeld;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * #1062 Track A: forward session generation for active prepaid (count-mode) courses.
 *
 * Prepaid sessions are a liability owed to the customer; count-mode courses have no
 * forward-generation job, so active students' remaining sessions never materialise
 * ahead (stranded). This service plans (and, when executed, creates via the single
 * write authority {@see ClassSessionMaterializationService::upsertSlot}) the next
 * sessions for a course, derived from the course's OWN recent weekly cadence.
 *
 * Safety by design:
 *   - Scope is the ACTIVE stranded set only (recent attendance) — dormant courses are a
 *     business decision (resume/refund), never auto-generated (see #1152).
 *   - Cadence must be CONFIRMED (>=2 of the last sessions share weekday+time) or the
 *     course is SKIPPED and flagged — never guess a slot.
 *   - Generation is capped at min(remaining, horizonWeeks); remaining is the course's RemainingSessions, or for a
 *     shared count pool member the pool's unplanned remainder (ContractSessionSchedule::sharedPoolUnplanned).
 *   - Idempotent: upsertSlot no-ops on an existing slot; the #957 unique index is the
 *     backstop. Planning is 100% read-only.
 */
class ForwardSessionGenerator
{
    public function __construct(private ClassSessionMaterializationService $materializer) {}

    /**
     * Build the generation plan for one course. Read-only.
     *
     * @return array{student_class_id:int,status:string,reason?:string,cadence?:array,slots:list<array{SessionDate:string,StartTime:string,EndTime:string}>}
     */
    public function planCourse(int $studentClassId, int $horizonWeeks = 4, ?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();

        $sc = DB::table('StudentClass')->where('ID', $studentClassId)->first();
        if (!$sc) {
            return ['student_class_id' => $studentClassId, 'status' => 'skip', 'reason' => 'course not found', 'slots' => []];
        }
        if ((int) ($sc->Stop ?? 0) === 1
            || strtolower((string) $sc->ScheduleMode) !== 'count'
            || strtolower((string) ($sc->scheduling_policy ?? 'auto_recurrence')) === 'manual_occurrence'
        ) {
            return ['student_class_id' => $studentClassId, 'status' => 'skip', 'reason' => 'not an active count-mode course with remaining sessions', 'slots' => []];
        }
        $course = StudentClass::query()->find($studentClassId);
        $course = $course instanceof StudentClass ? $course : null;
        // A shared count pool member draws on the pool, so what is left is the pool's unplanned remainder (the rule every
        // other auto-fill uses), not the member's own counter: that one reads 0 for a member that taught lessons before
        // it joined, and more than the pool has for its sibling (in-app #530).
        $poolUnplanned = $course ? ContractSessionSchedule::sharedPoolUnplanned($course) : null;
        $remaining = $poolUnplanned ?? (int) ($sc->RemainingSessions ?? 0);
        // The stored counter can lag behind the lessons already used; a used-up contract gets no lesson (#6576).
        if ($poolUnplanned === null && $remaining > 0 && $course) {
            $remaining = min($remaining, ContractScheduleQuota::lessonsLeft($course, (int) $course->SessionCount) ?? $remaining);
        }
        if ($remaining <= 0) {
            return ['student_class_id' => $studentClassId, 'status' => 'skip', 'reason' => $poolUnplanned === null
                ? 'not an active count-mode course with remaining sessions'
                : 'shared pool has no unplanned lessons left (renew, mark the past lessons still open, or release lessons a sibling course planned)', 'slots' => []];
        }

        // Already has an upcoming session → not stranded.
        $hasUpcoming = DB::table('ClassSession')
            ->where('StudentClassID', $studentClassId)
            ->whereRaw('SessionDate >= ?', [$today->toDateString()])
            ->whereRaw("LOWER(Status) NOT IN ('cancelled','voided')")
            ->exists();
        if ($hasUpcoming) {
            return ['student_class_id' => $studentClassId, 'status' => 'skip', 'reason' => 'already has an upcoming session', 'slots' => []];
        }

        // A past lesson not yet marked still holds one of the remaining sessions (it can be marked
        // late or moved). Ignoring it added a 9th lesson to an 8-lesson course (#4515, course 2739).
        // Rows already deducted or on leave are excluded by the shared rule (counted elsewhere).
        // A shared pool already counted these for every member (sharedPoolUnplanned), so they are not taken off twice.
        if ($poolUnplanned === null) {
            $active = ClassSession::query()->where('StudentClassID', $studentClassId)
                ->whereRaw("LOWER(Status) NOT IN ('cancelled','voided')")->get();
            $remaining -= ContractSessionSchedule::partitionExcessScheduledRows($active, 0)['past_unrecorded']->count();
            // #6627: marked "not held, no make-up": a person books it if it is wanted after all.
            $remaining -= LessonNotHeld::rowsOf([$studentClassId])->count();
        }
        if ($remaining <= 0) {
            return ['student_class_id' => $studentClassId, 'status' => 'skip', 'reason' => 'remaining sessions already held by past sessions that are unmarked or marked not held', 'slots' => []];
        }

        // Derive cadence from the last up-to-6 non-cancelled sessions.
        $recent = DB::table('ClassSession')
            ->where('StudentClassID', $studentClassId)
            ->whereRaw("LOWER(Status) NOT IN ('cancelled','voided')")
            ->orderByDesc('SessionDate')->orderByDesc('id')
            ->limit(6)
            ->get(['SessionDate', 'StartTime', 'EndTime']);

        if ($recent->count() < 2) {
            return ['student_class_id' => $studentClassId, 'status' => 'skip', 'reason' => 'insufficient history to derive cadence', 'slots' => []];
        }

        $lastDate = Carbon::parse($recent->first()->SessionDate)->startOfDay();
        // Only the ACTIVE stranded set: last session within 3 weeks.
        if ($lastDate->lt($today->copy()->subWeeks(3))) {
            return ['student_class_id' => $studentClassId, 'status' => 'skip', 'reason' => 'dormant (no session in 3 weeks) — director decision, not auto-generation (#1152)', 'slots' => []];
        }

        $tally = [];
        foreach ($recent as $r) {
            $dow = Carbon::parse($r->SessionDate)->dayOfWeek; // 0=Sun..6=Sat
            $start = substr((string) $r->StartTime, 0, 5);
            $end = substr((string) $r->EndTime, 0, 5);
            $key = "$dow|$start|$end";
            $tally[$key] = ($tally[$key] ?? 0) + 1;
        }
        arsort($tally);
        $topKey = array_key_first($tally);
        $topCount = $tally[$topKey];
        if ($topCount < 2) {
            return ['student_class_id' => $studentClassId, 'status' => 'skip', 'reason' => 'no confirmed weekly cadence (sessions scattered)', 'slots' => []];
        }
        [$dow, $start, $end] = explode('|', $topKey);
        $dow = (int) $dow;

        // Generate forward weekly dates from the day after the anchor (last session or today, whichever later).
        // in-app #450: the course's CURRENT slot wins over the history tally, so a time edit made in 課程設定
        // is not undone by rows generated at the old time (history still holds more old-time rows).
        $isoDow = $dow === 0 ? 7 : $dow;
        $daySlots = array_values(array_filter(
            $course ? ContractSessionSchedule::resolveScheduleSlotsForRebuild($course) : [],
            fn ($slot) => (int) $slot['weekday'] === $isoDow
        ));
        $matchesHistory = array_filter($daySlots, fn ($slot) => substr((string) $slot['time'], 0, 5) === $start);
        // A same-day multi-slot contract keeps the slot the history confirms; only a single, different slot is a time edit.
        if (!$matchesHistory && count($daySlots) === 1) {
            $start = substr((string) $daySlots[0]['time'], 0, 5);
            $minutes = max(30, (int) ($daySlots[0]['duration_minutes'] ?? $course->SessionDuration ?? 120));
            $end = Carbon::createFromFormat('H:i', $start)->addMinutes($minutes)->format('H:i');
        }
        $cursor = $lastDate->gt($today) ? $lastDate->copy() : $today->copy();
        $count = min($remaining, $horizonWeeks);
        $slots = [];
        $guard = 0;
        while (count($slots) < $count && $guard < 60) {
            $guard++;
            $cursor->addDay();
            if ($cursor->dayOfWeek !== $dow) {
                continue;
            }
            $dateStr = $cursor->toDateString();
            // Skip if the course already has a non-cancelled session in this slot.
            $occupied = DB::table('ClassSession')
                ->where('StudentClassID', $studentClassId)
                ->whereDate('SessionDate', $dateStr)
                ->whereRaw('SUBSTRING(StartTime,1,5) = ?', [$start])
                ->whereRaw("LOWER(Status) NOT IN ('cancelled','voided')")
                ->exists();
            if ($occupied) {
                continue;
            }
            // Cross-SC guard (2026-07-18 / R20): same student already has an active slot
            // on another contract — do not amplify duplicate attendance rows.
            $crossConflictIds = DB::table('ClassSession as cs')
                ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
                ->where('sc.StudentID', (int) $sc->StudentID)
                ->where('cs.StudentClassID', '<>', $studentClassId)
                ->whereDate('cs.SessionDate', $dateStr)
                ->whereRaw('SUBSTRING(cs.StartTime,1,5) = ?', [$start])
                ->whereRaw("LOWER(cs.Status) NOT IN ('cancelled','voided')")
                ->pluck('cs.StudentClassID')
                ->map(fn ($v) => (int) $v)
                ->unique()
                ->values()
                ->all();
            if ($crossConflictIds !== []) {
                Log::warning('cross_sc_slot_conflict', [
                    'student_id' => (int) $sc->StudentID,
                    'session_date' => $dateStr,
                    'start' => $start,
                    'planned_student_class_id' => $studentClassId,
                    'existing_student_class_ids' => $crossConflictIds,
                    'source' => 'sessions:generate-forward',
                ]);
                continue;
            }
            // R20 above is stricter on purpose (same package, stopped contracts). The write guard also rejects any
            // partial overlap; skip that here too instead of throwing at execute (in-app #380, R142).
            if ($course && $end !== '' && $this->materializer->findStudentSlotConflict($course, $dateStr, $start . ':00', $end . ':00', $today->toDateString())) {
                Log::warning('cross_sc_slot_conflict', [
                    'student_id' => (int) $sc->StudentID, 'session_date' => $dateStr, 'start' => $start,
                    'planned_student_class_id' => $studentClassId, 'source' => 'sessions:generate-forward',
                ]);
                continue;
            }
            $slots[] = ['SessionDate' => $dateStr, 'StartTime' => $start . ':00', 'EndTime' => $end . ':00'];
        }

        return [
            'student_class_id' => $studentClassId,
            'status' => $slots === [] ? 'skip' : 'plan',
            'reason' => $slots === [] ? 'no future slots needed within horizon' : '',
            'cadence' => ['dow' => $dow, 'start' => $start, 'end' => $end, 'confidence' => $topCount . '/' . $recent->count()],
            'slots' => $slots,
        ];
    }

    /**
     * Execute a plan via the single write authority. Returns created session ids.
     *
     * @param array{student_class_id:int,slots:list<array<string,string>>} $plan
     * @return list<int>
     */
    public function executePlan(array $plan): array
    {
        $created = [];
        foreach ($plan['slots'] as $slot) {
            $res = $this->materializer->upsertSlot([
                'StudentClassID' => $plan['student_class_id'],
                'SessionDate' => $slot['SessionDate'],
                'StartTime' => $slot['StartTime'],
                'EndTime' => $slot['EndTime'],
                'Status' => 'scheduled',
                'Note' => '系統向前生成 #1062',
            ]);
            if ($res['created']) {
                $created[] = (int) $res['session']->id;
            }
        }

        return $created;
    }
}
