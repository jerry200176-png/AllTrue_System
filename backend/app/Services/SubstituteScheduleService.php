<?php

namespace App\Services;

use App\Models\Schedule;
use App\Models\StudentClass;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Single-session substitute is stored on `schedules`:
 * status=scheduled, original_schedule_id IS NOT NULL, teacher_id = 代課 User id.
 *
 * TD-076 Track B PR-C: with `schedule-occurrence-v2` on for the course's campus, "who teaches this occurrence"
 * is the one live identity row (teacherForOccurrence); flag off = the legacy lookup below, unchanged.
 */
class SubstituteScheduleService
{
    private const FLAG_KEY = 'FEATURE_SCHEDULE_OCCURRENCE_V2';

    /**
     * #6525: live lessons of a shared count plan that the plan's other-subject teacher is standing in for. The
     * lesson still belongs to the first subject, so attendance is blocked (#6510) until it is moved to that
     * teacher's course (ClassSessionContractReassigner). Observe-only count for bugs:verify-reproductions.
     */
    public const POOL_OTHER_SUBJECT_SUBSTITUTE_SQL = "SELECT COUNT(DISTINCT cs.id) AS c
        FROM ClassSession cs
        JOIN StudentClass sc ON sc.ID = cs.StudentClassID AND sc.PackageID > 0
        JOIN course_packages p ON p.id = sc.PackageID AND p.billing_mode = 'count'
        JOIN schedules s ON s.student_course_id = sc.ID AND s.schedule_date = cs.SessionDate
            AND SUBSTRING(s.start_time, 1, 5) = SUBSTRING(cs.StartTime, 1, 5)
            AND s.status = 'scheduled' AND s.original_schedule_id IS NOT NULL
        JOIN StudentClass peer ON peer.PackageID = sc.PackageID AND peer.StudentID = sc.StudentID
            AND peer.SubjectID <> sc.SubjectID AND peer.TeacherID = s.teacher_id AND peer.TeacherID <> sc.TeacherID
        WHERE LOWER(cs.Status) NOT IN ('cancelled', 'voided')";

    /**
     * A correction must see the original AND substitute, including inactive rows hidden from
     * the calendar. Include descendants moved off these dates so an extra link vetoes repair.
     *
     * @param list<int> $courseIds
     * @param array<int,string> $dates
     * @param list<int> $scheduleIds
     * @return array<int,array<string,mixed>>
     */
    public static function relatedRowsForCorrection(array $courseIds, array $dates, array $scheduleIds, bool $lock): array
    {
        if ($lock && DB::transactionLevel() < 1) {
            throw new \LogicException('Locking substitute records requires a transaction.');
        }

        return DB::table('schedules')->whereIn('id', $scheduleIds)->orWhereIn('original_schedule_id', $scheduleIds)
            ->orWhere(fn ($q) => $q->whereIn('student_course_id', $courseIds)->whereIn('schedule_date', $dates))
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()
            ->keyBy('id')->map(fn ($row) => (array) $row)->all();
    }

    /**
     * The one clean substitute pair (rescheduled anchor + scheduled substitute) of this occurrence, locked; null
     * when there is none or more than one. `moved` (#6530): the lesson was also re-dated, so its anchor marks another
     * slot. Input for retireForCorrection().
     *
     * @return array{campus:int,anchor:int,substitute:int,moved:bool}|null
     */
    public static function livePairForCorrection(int $courseId, string $date, string $startTime, int $teacherId): ?array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Locking substitute records requires a transaction.');
        }
        // Every row of this course at the slot, plus anything hanging off them. Extra rows or links are not a simple substitution.
        $hm = substr($startTime, 0, 5);
        $slot = DB::table('schedules')->where('student_course_id', $courseId)->where('schedule_date', $date)
            ->whereRaw('LEFT(start_time, 5) = ?', [$hm])->where('status', '<>', Schedule::STATUS_SUPERSEDED)
            ->lockForUpdate()->get(['id', 'original_schedule_id', 'branch_id', 'status', 'type', 'teacher_id']);
        $sub = $slot->first(fn ($r) => $r->status === 'scheduled' && $r->type === 'normal' && (int) $r->teacher_id === $teacherId && $r->original_schedule_id !== null);
        $anchor = $sub ? DB::table('schedules')->where('id', $sub->original_schedule_id)->where('student_course_id', $courseId)
            ->where('branch_id', $sub->branch_id)->where('status', 'rescheduled')->where('type', 'normal')
            ->lockForUpdate()->first(['id', 'original_schedule_id']) : null;
        $moved = $anchor && !$slot->contains(fn ($r) => (int) $r->id === (int) $anchor->id);
        // Moved: nothing else may be live here; another lesson's "moved away" marker at this slot is not ours and stays.
        $clean = $anchor && ($moved ? $slot->where('status', '<>', 'rescheduled')->count() === 1
            : $slot->count() === 2 && $anchor->original_schedule_id === null);
        if (!$clean || DB::table('schedules')->whereIn('original_schedule_id', [$anchor->id, $sub->id])
            ->where('id', '<>', $sub->id)->where('status', '<>', Schedule::STATUS_SUPERSEDED)->lockForUpdate()->exists()) {
            return null;
        }

        return ['campus' => (int) $sub->branch_id, 'anchor' => (int) $anchor->id, 'substitute' => (int) $sub->id, 'moved' => $moved];
    }

    /**
     * Retire what livePairForCorrection() found. A re-dated lesson keeps its anchor: that row is what says the original
     * slot was moved away, so retiring it would let the timetable fill that slot again.
     *
     * @param array{campus:int,anchor:int,substitute:int,moved:bool} $pair
     */
    public static function retireForCorrection(array $pair, int $courseId, string $at): void
    {
        if (!$pair['moved']) {
            self::supersedePair($pair['campus'], $courseId, $pair['anchor'], $pair['substitute'], $at);

            return;
        }
        if (DB::table('schedules')->where('id', $pair['substitute'])->where('student_course_id', $courseId)
            ->where('original_schedule_id', $pair['anchor'])->where('status', 'scheduled')
            ->update(['status' => Schedule::STATUS_SUPERSEDED, 'deduction' => 0, 'updated_at' => $at]) !== 1) {
            throw new \RuntimeException('Substitution changed during correction.');
        }
    }

    /** Any live timetable row of this course at the slot (moved here, leave, make-up, substitute), locked. */
    public static function hasLiveRowAtSlot(int $courseId, string $date, string $startTime): bool
    {
        return DB::table('schedules')->where('student_course_id', $courseId)->where('schedule_date', $date)
            ->whereRaw('LEFT(start_time, 5) = ?', [substr($startTime, 0, 5)])
            ->where('status', '<>', Schedule::STATUS_SUPERSEDED)->lockForUpdate()->exists();
    }

    /** Both rows must have been locked and checked by the caller in the same transaction. */
    public static function supersedePair(int $campusId, int $courseId, int $anchor, int $substitute, string $at): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Retiring substitute records requires a transaction.');
        }
        $pair = DB::table('schedules')->where('branch_id', $campusId)->where('student_course_id', $courseId)
            ->where('type', 'normal')->where(function ($q) use ($anchor, $substitute) {
                $q->where(fn ($q) => $q->where('id', $anchor)->whereNull('original_schedule_id')->where('status', 'rescheduled'))
                    ->orWhere(fn ($q) => $q->where('id', $substitute)->where('original_schedule_id', $anchor)->where('status', 'scheduled'));
            });
        if ($pair->update(['status' => Schedule::STATUS_SUPERSEDED, 'deduction' => 0, 'updated_at' => $at]) !== 2) {
            throw new \RuntimeException('Substitution changed during correction.');
        }
    }

    /** Rows belong to one teacher. A newer booking can reclaim a previously released occurrence. */
    public static function freedOccurrences(iterable $rows, ?string $date = null): array
    {
        $latest = [];
        foreach ($rows as $row) {
            if (!$row->student_course_id || $row->status === Schedule::STATUS_SUPERSEDED) {
                continue;
            }
            $key = self::occurrenceKey((int) $row->student_course_id, $date ?? (string) $row->schedule_date, (string) $row->start_time);
            if (!isset($latest[$key]) || $row->id > $latest[$key]->id) {
                $latest[$key] = $row;
            }
        }
        $statuses = array_map(fn ($row) => $row->status, $latest);
        return array_filter($statuses, fn ($status) => in_array($status, ['leave', 'rescheduled'], true));
    }

    /** A linked row for a lesson on leave cannot reserve the original slot for its substitute. */
    public static function excludeLeaveAnchors(Builder $rows, bool $lock = false): void
    {
        $rows->whereNotExists(fn ($q) => $q->selectRaw('1')->from('schedules as leave_anchor')
            ->whereColumn('leave_anchor.id', 'schedules.original_schedule_id')
            ->whereColumn('leave_anchor.student_course_id', 'schedules.student_course_id')
            ->whereColumn('leave_anchor.schedule_date', 'schedules.schedule_date')
            ->whereRaw('LEFT(leave_anchor.start_time, 5) = LEFT(schedules.start_time, 5)')
            ->where('leave_anchor.status', 'leave')->when($lock, fn ($q) => $q->sharedLock()));
    }

    /** @return \Illuminate\Support\Collection<int, mixed> */
    public static function scheduledTeacherIdsSince(int $courseId, string $sinceYmd): \Illuminate\Support\Collection
    {
        return DB::table('schedules')->where('student_course_id', $courseId)
            ->where('status', 'scheduled')->where('schedule_date', '>=', $sinceYmd)->distinct()->pluck('teacher_id');
    }

    /** @return array<string, list<object>> */
    public static function upcomingScheduledRowsByDate(int $courseId, Carbon $now): array
    {
        $today = $now->toDateString();

        return DB::table('schedules')->where('student_course_id', $courseId)->where('status', 'scheduled')
            ->where(fn ($q) => $q->where('schedule_date', '>', $today)
                ->orWhere(fn ($q) => $q->where('schedule_date', $today)->where('start_time', '>=', $now->toTimeString())))
            ->get(['student_course_id', 'schedule_date', 'start_time', 'end_time', 'teacher_id'])
            ->groupBy('schedule_date')->map(fn ($g) => $g->values()->all())->all();
    }

    public static function resolveSubstituteUserId(int $studentClassId, $sessionDate, ?string $startTime = null): ?int
    {
        if ($studentClassId <= 0) {
            return null;
        }
        $v2 = self::occurrence($studentClassId, $sessionDate, $startTime);
        if ($v2 !== null) {
            return $v2[0] > 0 && $v2[0] !== $v2[1] ? $v2[0] : null;
        }

        return self::legacySubstituteUserId($studentClassId, $sessionDate, $startTime);
    }

    /**
     * For LearningRecord.TeacherID and similar: prefer substitute when scheduled, else contract teacher.
     */
    public static function effectiveInstructorUserId(int $studentClassId, $sessionDate, int $contractTeacherUserId, ?string $startTime = null): int
    {
        return self::teacherForOccurrence($studentClassId, $sessionDate, $contractTeacherUserId, $startTime);
    }

    /**
     * The one answer to "who teaches this occurrence" (the occurrence is addressed by its current slot).
     * Flag on: the live row's teacher (see occurrence()); flag off: exactly the legacy effective instructor.
     */
    public static function teacherForOccurrence(int $studentClassId, $sessionDate, int $contractTeacherUserId, ?string $startTime = null, bool $lock = false): int
    {
        $v2 = $studentClassId > 0 ? self::occurrence($studentClassId, $sessionDate, $startTime, $lock) : null;
        if ($v2 !== null) {
            return $v2[0] > 0 ? $v2[0] : max($contractTeacherUserId, $v2[1], 0);
        }
        $sub = self::legacySubstituteUserId($studentClassId, $sessionDate, $startTime, $lock);
        if ($sub !== null) {
            return $sub;
        }

        return $contractTeacherUserId > 0 ? $contractTeacherUserId : 0;
    }

    /**
     * Effective Teacher for many occurrences (docs/adr/ADR-EFFECTIVE-TEACHER.md): teacherForOccurrence() semantics per distinct
     * course/date/start (unlocked reads batched), so pay, stats and attribution read the same answer as the calendar and guard.
     * Locking callers retain the single-occurrence locking resolver.
     *
     * @param  iterable<array{course_id:int, date:string, start_time:?string, contract_teacher_id:int}>  $occurrences
     * @return array<string, int> occurrenceKey() => teacher user id
     */
    public static function teachersForOccurrences(iterable $occurrences, bool $lock = false): array
    {
        $items = [];
        foreach ($occurrences as $o) $items[self::occurrenceKey((int) $o['course_id'], (string) $o['date'], $o['start_time'] ?? null)] ??= $o;
        if ($items === []) return [];
        $ids = array_values(array_unique(array_column($items, 'course_id')));
        [$v2, $contracts] = self::routeCourses($ids, $lock);
        $readTeachers = !$lock ? self::readOnlyV2Teachers(array_filter($items, fn ($o) => $v2[(int) $o['course_id']] ?? false), $contracts) : [];
        $latest = self::legacyLatest($items, array_values(array_filter($ids, fn ($id) => !($v2[$id] ?? false))), $lock);
        $out = [];
        foreach ($items as $key => $o) {
            $out[$key] = ($v2[(int) $o['course_id']] ?? false)
                ? ($lock ? self::teacherForOccurrence((int) $o['course_id'], $o['date'], (int) $o['contract_teacher_id'], $o['start_time'] ?? null, true) : $readTeachers[$key])
                : (($latest[$key] ?? 0) > 0 ? $latest[$key] : max(0, (int) $o['contract_teacher_id']));
        }
        return $out;
    }

    /**
     * Read-only resolveSubstituteUserId() for many occurrences (#5061 list N+1): same routing and rows as teachersForOccurrences().
     * Flag on: the occurrence teacher when it is not the contract teacher (isSubstitutedAway()); flag off: the latest legacy row.
     *
     * @param  iterable<array{course_id:int, date:string, start_time:?string}>  $occurrences  date already Y-m-d
     * @return array<string, int|null> occurrenceKey() => substitute teacher id, null where resolveSubstituteUserId() gives null
     */
    public static function substitutesForOccurrences(iterable $occurrences): array
    {
        $items = [];
        foreach ($occurrences as $o) $items[self::occurrenceKey((int) $o['course_id'], (string) $o['date'], $o['start_time'] ?? null)] ??= $o + ['contract_teacher_id' => 0];
        if ($items === []) return [];
        $ids = array_values(array_unique(array_column($items, 'course_id')));
        [$v2, $contracts] = self::routeCourses($ids, false);
        $read = self::readOnlyV2Teachers(array_filter($items, fn ($o) => $v2[(int) $o['course_id']] ?? false), $contracts);
        $latest = self::legacyLatest($items, array_values(array_filter($ids, fn ($id) => !($v2[$id] ?? false))), false);
        $out = [];
        foreach ($items as $key => $o) {
            $id = (int) $o['course_id'];
            $teacher = ($v2[$id] ?? false) ? ($read[$key] !== $contracts[$id] ? $read[$key] : 0) : ($latest[$key] ?? 0);
            $out[$key] = $teacher > 0 ? $teacher : null;
        }
        return $out;
    }

    /** @return array{0: array<int, bool>, 1: array<int, int>} course id => occurrence() applies (flag on), course id => contract teacher */
    private static function routeCourses(array $ids, bool $lock): array
    {
        $v2 = $contracts = [];
        if (self::anyCampusOn()) {
            $courses = DB::table('StudentClass as sc')->join('Student as s', 's.id', '=', 'sc.StudentID')
                ->whereIn('sc.ID', $ids)->when($lock, fn ($q) => $q->sharedLock())->get(['sc.ID', 's.CampusID', 'sc.TeacherID']);
            foreach ($courses as $course) {
                $v2[(int) $course->ID] = OccurrenceAssignmentService::enabledFor((int) $course->CampusID);
                $contracts[(int) $course->ID] = (int) $course->TeacherID;
            }
        }
        return [$v2, $contracts];
    }

    /** legacySubstituteUserId() for many occurrences: occurrenceKey() (slot, and null start = any slot) => latest owned row's teacher. */
    private static function legacyLatest(array $items, array $legacyIds, bool $lock): array
    {
        $latest = [];
        if ($legacyIds === []) return $latest;
        $query = DB::table($lock ? DB::raw('schedules FORCE INDEX (idx_sched_course_date_time_status)') : 'schedules')
            ->whereIn('student_course_id', $legacyIds)->whereIn('schedule_date', array_unique(array_column($items, 'date')))
            ->where('status', 'scheduled')->whereNotNull('original_schedule_id');
        self::ownedByTeacher($query); // #4835: same owner rule as occurrence() and the derived table
        $rows = $query->orderByDesc('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get(['student_course_id', 'schedule_date', 'start_time', 'teacher_id']);
        foreach ($rows as $row) {
            $teacher = (int) $row->teacher_id;
            $latest[self::occurrenceKey((int) $row->student_course_id, (string) $row->schedule_date, (string) $row->start_time)] ??= $teacher;
            $latest[self::occurrenceKey((int) $row->student_course_id, (string) $row->schedule_date, null)] ??= $teacher;
        }
        return $latest;
    }

    /** Read-only counterpart of occurrence(); reuse the canonical owned-row/precedence SQL, never cache across requests. */
    private static function readOnlyV2Teachers(array $items, array $contracts): array
    {
        $normalized = $out = [];
        foreach ($items as $key => $item) {
            $out[$key] = max(0, (int) $item['contract_teacher_id']);
            try {
                $normalized[$key] = ['course' => (int) $item['course_id'], 'date' => Carbon::parse((string) $item['date'])->toDateString(),
                    'start' => self::normalizeTime($item['start_time'] ?? null)];
            } catch (\Throwable) {
                // occurrence() returns null for invalid dates; the caller's contract fallback remains authoritative.
            }
        }
        if ($normalized === []) return $out;
        $ids = array_values(array_unique(array_column($normalized, 'course')));
        $dates = array_values(array_unique(array_column($normalized, 'date')));
        $bound = ' AND sub2.student_course_id IN (' . implode(',', $ids) . ') AND DATE(sub2.schedule_date) IN (' . implode(',', array_fill(0, count($dates), '?')) . ')';
        $rows = DB::query()->fromRaw(self::substituteScheduleDerivedSql($bound) . ' as occurrence_rows', $dates)
            // A null start means ALL slots: stamped > legacy > makeup still precedes latest id across those slots.
            ->orderByRaw("CASE WHEN type = 'extra' THEN 3 WHEN original_schedule_date IS NOT NULL AND original_start_time IS NOT NULL THEN 1 ELSE 2 END")
            ->orderByDesc('id')->get();
        $latest = [];
        foreach ($rows as $row) {
            $latest[self::occurrenceKey((int) $row->student_course_id, (string) $row->schedule_date, (string) $row->start_time)] ??= $row;
            $latest[self::occurrenceKey((int) $row->student_course_id, (string) $row->schedule_date, null)] ??= $row;
        }
        $makeupTeachers = [];
        if ($rows->contains('type', 'extra')) {
            $records = DB::table('LearningRecord as lr')->join('ClassSession as cs', 'cs.id', '=', 'lr.ClassSessionID')
                ->whereIn('cs.StudentClassID', $ids)->whereIn(DB::raw('DATE(cs.SessionDate)'), $dates)
                ->whereNull('lr.VoidedAt')->where('lr.TeacherID', '>', 0)->orderByDesc('lr.id')
                ->get(['cs.StudentClassID', 'cs.SessionDate', 'cs.StartTime', 'lr.TeacherID']);
            foreach ($records as $record) {
                $makeupTeachers[self::occurrenceKey((int) $record->StudentClassID, (string) $record->SessionDate, (string) $record->StartTime)] ??= (int) $record->TeacherID;
                $makeupTeachers[self::occurrenceKey((int) $record->StudentClassID, (string) $record->SessionDate, null)] ??= (int) $record->TeacherID;
            }
        }
        foreach ($normalized as $key => $item) {
            $slot = self::occurrenceKey($item['course'], $item['date'], $item['start']);
            $row = $latest[$slot] ?? null;
            $teacher = $row ? ((int) $row->teacher_id ?: $contracts[$item['course']]) : $contracts[$item['course']];
            $teacher = $row && $row->type === 'extra' ? ($makeupTeachers[$slot] ?? $teacher) : $teacher;
            $out[$key] = $teacher > 0 ? $teacher : max($out[$key], $contracts[$item['course']], 0);
        }
        return $out;
    }

    public static function occurrenceKey(int $courseId, string $date, ?string $startTime): string
    {
        return $courseId . '|' . substr($date, 0, 10) . '|' . substr((string) $startTime, 0, 5);
    }

    /** Flag on for this course's campus and someone other than the contract teacher teaches the occurrence. */
    public static function isSubstitutedAway(int $studentClassId, $sessionDate, ?string $startTime = null, bool $lock = false): bool
    {
        $v2 = $studentClassId > 0 ? self::occurrence($studentClassId, $sessionDate, $startTime, $lock) : null;

        return $v2 !== null && $v2[0] > 0 && $v2[0] !== $v2[1];
    }

    /**
     * Read-side isSubstitutedAway() for sessions already joined to their contract and enrollment campus.
     * @param iterable<object> $sessions Rows with course_id, teacher_id, joined_student_id, enrollment_campus_id, d and start_time.
     * @return array<string, true> occurrenceKey() of sessions taught by another teacher
     */
    public static function substitutedAwayOccurrences(iterable $sessions): array
    {
        if (!self::anyCampusOn()) {
            return [];
        }

        $enabled = $items = $contracts = [];
        foreach ($sessions as $row) {
            $campus = (int) $row->enrollment_campus_id;
            if ($row->joined_student_id === null || !($enabled[$campus] ??= OccurrenceAssignmentService::enabledFor($campus))) {
                continue;
            }
            $id = (int) $row->course_id;
            $key = self::occurrenceKey($id, $row->d, $row->start_time);
            $contracts[$id] = (int) $row->teacher_id;
            $items[$key] = ['course_id' => $id, 'date' => $row->d, 'start_time' => $row->start_time,
                'contract_teacher_id' => $contracts[$id]];
        }

        $away = [];
        foreach (self::readOnlyV2Teachers($items, $contracts) as $key => $teacher) {
            if ($teacher > 0 && $teacher !== $items[$key]['contract_teacher_id']) {
                $away[$key] = true;
            }
        }
        return $away;
    }

    /** False with no queries unless some `schedule-occurrence-v2` value (global or per campus) is on. */
    public static function anyCampusOn(): bool
    {
        foreach ((array) config('feature_flags.values', []) as $key => $value) {
            if ($value && is_string($key) && str_starts_with($key, self::FLAG_KEY)) {
                return true;
            }
        }

        return false;
    }

    /** SQL predicate (ints only) true for rows whose campus column has the flag on; mirrors FeatureFlag::enabled(). */
    public static function campusOnSql(string $campusColumn): string
    {
        $values = (array) config('feature_flags.values', []);
        $on = $off = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match('/^' . self::FLAG_KEY . '_CAMPUS_(\d+)$/', $key, $m) && $value !== null) {
                if ($value) {
                    $on[] = (int) $m[1];
                } else {
                    $off[] = (int) $m[1];
                }
            }
        }
        if (!empty($values[self::FLAG_KEY])) {
            return $off === [] ? '1=1' : "{$campusColumn} NOT IN (" . implode(',', $off) . ')';
        }

        return $on === [] ? '0=1' : "{$campusColumn} IN (" . implode(',', $on) . ')';
    }

    /** #6460: OR-clause for lessons with a dated schedule row (substitute, makeup) naming this teacher. Candidates only; the payee resolver decides. */
    public static function orWhereTeacherScheduledOn($scope, string $courseIdColumn, string $dateColumn, int $teacherId): void
    {
        $scope->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('schedules as wk_s')
            ->whereColumn('wk_s.student_course_id', $courseIdColumn)
            ->whereColumn('wk_s.schedule_date', $dateColumn)
            ->where('wk_s.teacher_id', $teacherId));
    }

    /**
     * TD-076 flag on, #3590 item 8: a substitute for a makeup (`extra`) occurrence lives on the LearningRecord only, so
     * course-level "does this teacher teach here" scopes need it too. Adds an OR EXISTS to the scope builder
     * (no-op with no flag on).
     *
     * @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder $scope
     */
    public static function orWhereTeachesMakeup($scope, string $courseIdColumn, int $teacherId): void
    {
        if (!self::anyCampusOn()) {
            return;
        }
        $scope->orWhereExists(function ($sub) use ($courseIdColumn, $teacherId) {
            $sub->select(DB::raw(1))->from('LearningRecord as mk_lr')
                ->join('ClassSession as mk_cs', 'mk_cs.id', '=', 'mk_lr.ClassSessionID')
                ->join('StudentClass as mk_sc', 'mk_sc.ID', '=', 'mk_cs.StudentClassID')
                ->join('Student as mk_s', 'mk_s.id', '=', 'mk_sc.StudentID')
                ->whereColumn('mk_cs.StudentClassID', $courseIdColumn)
                ->where('mk_lr.TeacherID', $teacherId)
                ->whereNull('mk_lr.VoidedAt')
                ->whereRaw(self::campusOnSql('mk_s.CampusID'))
                ->whereExists(function ($x) {
                    $x->select(DB::raw(1))->from('schedules as mk_x')
                        ->whereColumn('mk_x.student_course_id', 'mk_cs.StudentClassID')
                        ->whereColumn('mk_x.schedule_date', 'mk_cs.SessionDate')
                        ->whereRaw('SUBSTRING(mk_x.start_time, 1, 5) = SUBSTRING(mk_cs.StartTime, 1, 5)')
                        ->where('mk_x.status', 'scheduled')
                        ->where('mk_x.type', 'extra');
                });
        });
    }

    /**
     * Derived table `sub_sched` (one row per course/date/slot) for list queries; callers join it on
     * course + date + start. No flag on: the legacy "latest substitute row" table. Flag on: per slot the
     * stamped live row wins, then the legacy substitute row, then (flag-on campus) a makeup row.
     */
    public static function substituteScheduleDerivedSql(string $dateBound = '', bool $withStartHm = true): string
    {
        $hm = $withStartHm ? ', SUBSTRING(ss.start_time, 1, 5) AS start_time_hm' : '';
        // In-app #468: a row owned by an id with no campus binding (e.g. a course id) is no teacher; it must not take the lesson
        // off its contract teacher. Same test as the write guard (SubstituteService::teacherBoundToAny, any campus).
        $dateBound = " AND (sub2.teacher_id IS NULL OR sub2.teacher_id = sc2.TeacherID
                      OR EXISTS (SELECT 1 FROM `UserCampus` uc2 WHERE uc2.UserID = sub2.teacher_id)){$dateBound}";
        if (!self::anyCampusOn()) {
            return "(
                SELECT ss.*{$hm}
                FROM `schedules` ss
                INNER JOIN (
                    SELECT sub2.student_course_id,
                           sub2.schedule_date,
                           SUBSTRING(sub2.start_time, 1, 5) AS st_hm,
                           MAX(sub2.id) AS max_id
                    FROM `schedules` sub2
                    INNER JOIN `StudentClass` sc2 ON sc2.ID = sub2.student_course_id
                    WHERE sub2.status = \"scheduled\"
                      AND sub2.original_schedule_id IS NOT NULL
                      AND sub2.teacher_id <> sc2.TeacherID
                      {$dateBound}
                    GROUP BY sub2.student_course_id, sub2.schedule_date, SUBSTRING(sub2.start_time, 1, 5)
                ) sub_latest ON ss.id = sub_latest.max_id
            )";
        }
        $on = self::campusOnSql('s2.CampusID');

        return "(
                SELECT ss.*{$hm}
                FROM `schedules` ss
                INNER JOIN (
                    SELECT sub2.student_course_id,
                           sub2.schedule_date,
                           SUBSTRING(sub2.start_time, 1, 5) AS st_hm,
                           COALESCE(
                               MAX(CASE WHEN {$on} AND sub2.status IN ('scheduled', 'leave') AND COALESCE(sub2.type, '') <> 'extra'
                                         AND sub2.original_schedule_date IS NOT NULL AND sub2.original_start_time IS NOT NULL THEN sub2.id END),
                               MAX(CASE WHEN sub2.status = 'scheduled' AND sub2.original_schedule_id IS NOT NULL
                                         AND sub2.teacher_id <> sc2.TeacherID AND (NOT ({$on}) OR COALESCE(sub2.type, '') <> 'extra') THEN sub2.id END),
                               MAX(CASE WHEN {$on} AND sub2.status = 'scheduled' AND sub2.type = 'extra' THEN sub2.id END)
                           ) AS max_id
                    FROM `schedules` sub2
                    INNER JOIN `StudentClass` sc2 ON sc2.ID = sub2.student_course_id
                    INNER JOIN `Student` s2 ON s2.id = sc2.StudentID
                    WHERE sub2.status IN ('scheduled', 'leave')
                      {$dateBound}
                    GROUP BY sub2.student_course_id, sub2.schedule_date, SUBSTRING(sub2.start_time, 1, 5)
                    HAVING max_id IS NOT NULL
                ) sub_latest ON ss.id = sub_latest.max_id
            )";
    }

    /**
     * SQL for the substitute teacher of a session row over `sub_sched` (+ `lr`, `sc`, `s`): NULL when the contract
     * teacher teaches. Makeup rows (flag-on campus) resolve to the non-voided LearningRecord teacher when it differs.
     */
    public static function substituteTeacherSql(): string
    {
        if (!self::anyCampusOn()) {
            return 'sub_sched.teacher_id';
        }
        $on = self::campusOnSql('s.CampusID');
        $eff = "CASE WHEN {$on} AND sub_sched.type = 'extra' AND lr.TeacherID > 0 AND lr.TeacherID <> sub_sched.teacher_id
                     THEN lr.TeacherID ELSE sub_sched.teacher_id END";

        return "(CASE WHEN ({$eff}) <> sc.TeacherID THEN ({$eff}) END)";
    }

    /** @return array{0: int, 1: int}|null [teacher, contractTeacher] of the occurrence for the occurrence; null = flag off for this course's campus. */
    public static function occurrence(int $courseId, $sessionDate, ?string $startTime, bool $lock = false): ?array
    {
        if (!self::anyCampusOn()) {
            return null;
        }
        $course = DB::table('StudentClass as sc')->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->where('sc.ID', $courseId)->when($lock, fn ($q) => $q->lockForUpdate())->first(['sc.TeacherID', 's.CampusID']);
        if (!$course || !OccurrenceAssignmentService::enabledFor((int) $course->CampusID)) {
            return null;
        }
        try {
            $d = Carbon::parse((string) $sessionDate)->toDateString();
        } catch (\Throwable) {
            return null;
        }
        $contract = (int) $course->TeacherID;
        $start = self::normalizeTime($startTime);
        $at = function () use ($courseId, $d, $start, $lock, $contract) {
            $q = DB::table($lock ? DB::raw('schedules FORCE INDEX (idx_sched_course_date_time_status)') : 'schedules')
                ->where('student_course_id', $courseId)
                ->when($lock, fn ($q) => $q->where('schedule_date', $d), fn ($q) => $q->whereDate('schedule_date', $d))
                ->when($lock, fn ($q) => $q->lockForUpdate());

            self::ownedByTeacher($q, $contract);

            return $start !== null ? $q->whereRaw('SUBSTRING(start_time, 1, 5) = ?', [$start]) : $q;
        };
        $notMakeup = fn ($q) => $q->where(fn ($t) => $t->whereNull('type')->orWhere('type', '<>', 'extra'));

        // 1. the single live identity row (stamped); its teacher wins. A null teacher means the contract teacher.
        $live = $notMakeup($at())->whereIn('status', ['scheduled', 'leave'])
            ->whereNotNull('original_schedule_date')->whereNotNull('original_start_time')
            ->orderByDesc('id')->first(['teacher_id']);
        if ($live) {
            return [(int) $live->teacher_id ?: $contract, $contract];
        }
        // 2. not yet stamped: today's slot match.
        $legacy = (int) ($notMakeup($at())->where('status', 'scheduled')->whereNotNull('original_schedule_id')
            ->where('teacher_id', '<>', $contract)->orderByDesc('id')->value('teacher_id') ?? 0);
        if ($legacy > 0) {
            return [$legacy, $contract];
        }
        // 3. makeup (#3590 item 8): the extra row keeps its own teacher; a substitute is recorded on the LearningRecord only.
        $makeup = $at()->where('status', 'scheduled')->where('type', 'extra')->orderByDesc('id')->first(['teacher_id']);
        if ($makeup) {
            $rowTeacher = (int) $makeup->teacher_id ?: $contract;
            $lr = $lock
                ? DB::table(DB::raw('ClassSession as cs FORCE INDEX (cs_scid_sessiondate_idx)'))
                    ->join(DB::raw('LearningRecord as lr FORCE INDEX (idx_lr_class_session_teacher)'), 'lr.ClassSessionID', '=', 'cs.id')
                    ->selectRaw('STRAIGHT_JOIN lr.TeacherID')
                : DB::table('LearningRecord as lr')->join('ClassSession as cs', 'cs.id', '=', 'lr.ClassSessionID');
            $lr->where('cs.StudentClassID', $courseId)
                ->when($lock, fn ($q) => $q->where('cs.SessionDate', $d), fn ($q) => $q->whereDate('cs.SessionDate', $d))
                ->whereNull('lr.VoidedAt')->where('lr.TeacherID', '>', 0);
            if ($start !== null) {
                $lr->whereRaw('SUBSTRING(cs.StartTime, 1, 5) = ?', [$start]);
            }
            $lrTeacher = (int) ($lr->orderByDesc('lr.id')->when($lock, fn ($q) => $q->lockForUpdate())->value('lr.TeacherID') ?? 0);

            return [$lrTeacher > 0 ? $lrTeacher : $rowTeacher, $contract];
        }

        return [$contract, $contract];
    }

    /**
     * #3590 item 9: makeup (extra) occurrences on $ymd that $teacherId teaches only as a substitute (recorded on the
     * non-voided LearningRecord; the makeup row keeps its own teacher), so busy-slot readers can count them.
     * Candidates are narrowed in SQL, then confirmed with teacherForOccurrence (no second rule). Flag off: [] with no query.
     *
     * @param  int[]  $excludeScheduleIds
     * @return list<object>  id, start_time, end_time, branch_id, student_course_id, student_id, class_type
     */
    public static function makeupOccurrencesTaughtBy(int $teacherId, string $ymd, array $excludeScheduleIds = [], ?int $excludeStudentId = null, ?int $branchId = null, bool $lock = false): array
    {
        return self::loadMakeupOccurrences($teacherId, $ymd, $ymd, $excludeScheduleIds, $excludeStudentId, $branchId, $lock);
    }

    /**
     * Same day, read only. Keep each candidate's own LearningRecord until the occurrence resolver confirms it.
     * @param  list<int>  $teacherIds
     * @return array<int, list<object>>
     */
    public static function makeupOccurrencesByTeacher(array $teacherIds, string $ymd, array $excludeScheduleIds = [], ?int $excludeStudentId = null): array
    {
        if ($teacherIds === [] || !self::anyCampusOn()) {
            return [];
        }
        if (count($teacherIds) === 1) {
            return [$teacherIds[0] => self::makeupOccurrencesTaughtBy($teacherIds[0], $ymd, $excludeScheduleIds, $excludeStudentId)];
        }

        // Match the single-teacher EXISTS on course and day. Different instructors may teach different starts.
        $q = self::makeupCandidates($ymd, $ymd)
            ->join('ClassSession as cs', function ($join) {
                $join->on('cs.StudentClassID', '=', 'm.student_course_id')
                    ->on('cs.SessionDate', '=', 'm.schedule_date');
            })
            ->join('LearningRecord as lr', 'lr.ClassSessionID', '=', 'cs.id')
            ->whereNull('lr.VoidedAt')->whereIn('lr.TeacherID', $teacherIds)
            ->where(fn ($t) => $t->whereNull('m.teacher_id')->orWhereColumn('m.teacher_id', '<>', 'lr.TeacherID'))
            ->distinct()
            ->orderBy('student_id')->orderBy('m.student_course_id')->orderBy('m.start_time')->orderBy('m.id');

        $rows = self::resolveMakeups($q, null, $ymd, $excludeScheduleIds, $excludeStudentId, null, false);

        return collect($rows)->groupBy('candidate_teacher_id')->map->all()->all();
    }

    private static function makeupCandidates(string $ymd, ?string $endDate): Builder
    {
        return DB::table('schedules as m')
            ->join('StudentClass as sc', 'sc.ID', '=', 'm.student_course_id')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->where('m.schedule_date', '>=', $ymd)
            ->when($endDate !== null, fn ($q) => $q->where('m.schedule_date', '<=', $endDate));
    }

    /** A recurring edit may have no end date. Query real bookings in its window without scanning one date at a time. */
    public static function makeupOccurrencesInWindow(int $teacherId, int $branchId, string $startDate, ?string $endDate, ?int $excludeStudentId): array
    {
        return self::loadMakeupOccurrences($teacherId, $startDate, $endDate, [], $excludeStudentId, $branchId, false);
    }

    /**
     * Cross-campus counterpart for a closed date range, matching makeupOccurrencesTaughtBy() per date without N+1 queries.
     *
     * @param  int[]  $excludeScheduleIds
     * @return list<object>
     */
    public static function makeupOccurrencesInRange(int $teacherId, string $startDate, string $endDate, array $excludeScheduleIds = [], ?int $excludeStudentId = null): array
    {
        return self::loadMakeupOccurrences($teacherId, $startDate, $endDate, $excludeScheduleIds, $excludeStudentId, null, false);
    }

    private static function loadMakeupOccurrences(int $teacherId, string $ymd, ?string $endDate, array $excludeScheduleIds, ?int $excludeStudentId, ?int $branchId, bool $lock): array
    {
        if ($teacherId <= 0 || !self::anyCampusOn()) {
            return [];
        }
        if ($lock && (!$branchId || $branchId <= 0)) {
            throw new \InvalidArgumentException('Current makeup occupancy requires a campus');
        }
        // The assignment rollout follows the course owner. A partner can host its lesson
        // even when the hosting campus has not enabled the rollout for its own students.
        $localRollout = $branchId && \App\Helpers\FeatureFlag::enabled(RescheduleSessionService::OCCURRENCE_V2_FLAG, $branchId);
        if (!$lock && $branchId && !$localRollout
            && !StudentClass::where('teaching_campus_id', $branchId)->exists()) {
            return [];
        }
        $lrIds = [];
        if ($lock) {
            $courses = DB::table(DB::raw('StudentClass FORCE INDEX (sc_teaching_campus_teacher_idx)'))
                ->where('teaching_campus_id', $branchId)->sharedLock()->pluck('ID');
            if ($localRollout) {
                $students = DB::table(DB::raw('Student FORCE INDEX (idx_student_campus_name)'))
                    ->where('CampusID', $branchId)->sharedLock()->pluck('id');
                $homeCourses = DB::table(DB::raw('StudentClass FORCE INDEX (idx_sc_student_id)'))
                    ->whereIn('StudentID', $students)->sharedLock()->pluck('ID');
                $courses = $courses->merge($homeCourses)->unique();
            }
            if ($courses->isEmpty()) {
                return [];
            }
            $sessions = DB::table(DB::raw('ClassSession FORCE INDEX (cs_scid_sessiondate_idx)'))
                ->whereIn('StudentClassID', $courses)->where('SessionDate', $ymd)->sharedLock()->pluck('id');
            $lrIds = DB::table(DB::raw('LearningRecord FORCE INDEX (idx_lr_class_session_teacher)'))
                ->whereIn('ClassSessionID', $sessions)->where('TeacherID', $teacherId)->sharedLock()->pluck('id')->all();
        }
        $q = $lock
            ? DB::table(DB::raw('LearningRecord as current_lr FORCE INDEX (PRIMARY)'))->whereIn('current_lr.id', $lrIds)
                ->join(DB::raw('ClassSession as current_cs FORCE INDEX (PRIMARY)'), 'current_cs.id', '=', 'current_lr.ClassSessionID')
                ->join(DB::raw('StudentClass as sc FORCE INDEX (PRIMARY)'), 'sc.ID', '=', 'current_cs.StudentClassID')
                ->join(DB::raw('Student as st FORCE INDEX (PRIMARY)'), 'st.id', '=', 'sc.StudentID')
                ->join(DB::raw('schedules as m FORCE INDEX (idx_sched_course_date_time_status)'), 'm.student_course_id', '=', 'sc.ID')
                ->where('current_cs.SessionDate', $ymd)
                ->where('current_lr.TeacherID', $teacherId)->whereNull('current_lr.VoidedAt')
                ->where('m.schedule_date', $ymd)->distinct()
            : self::makeupCandidates($ymd, $endDate)
                ->whereExists(fn ($e) => $e->select(DB::raw(1))->from('LearningRecord as lr')
                    ->join('ClassSession as cs', 'cs.id', '=', 'lr.ClassSessionID')
                    ->whereColumn('cs.StudentClassID', 'm.student_course_id')
                    ->whereColumn('cs.SessionDate', 'm.schedule_date')
                    ->whereNull('lr.VoidedAt')->where('lr.TeacherID', $teacherId));
        $q->where(fn ($t) => $t->whereNull('m.teacher_id')->orWhere('m.teacher_id', '<>', $teacherId));

        return self::resolveMakeups($q, $teacherId, $ymd, $excludeScheduleIds, $excludeStudentId, $branchId, $lock);
    }

    /** A null teacher means a read with a candidate on each row. Locked callers always supply one teacher. */
    private static function resolveMakeups(Builder $q, ?int $teacherId, string $ymd, array $excludeScheduleIds, ?int $excludeStudentId, ?int $branchId, bool $lock): array
    {
        $q->where('m.status', 'scheduled')->where('m.type', 'extra')
            ->whereRaw(self::campusOnSql('st.CampusID'));
        if ($excludeScheduleIds) {
            $q->whereNotIn('m.id', $excludeScheduleIds);
        }
        if ($excludeStudentId) {
            $q->whereRaw('COALESCE(m.student_id, sc.StudentID) <> ?', [$excludeStudentId]);
        }
        if ($branchId) {
            $q->whereRaw(StudentClass::teachingCampusSql().' = ?', [$branchId]);
        }
        $columns = [
            $lock ? DB::raw('STRAIGHT_JOIN m.id') : 'm.id', 'm.schedule_date', 'm.start_time', 'm.end_time',
            DB::raw('COALESCE(sc.teaching_campus_id, m.branch_id) as branch_id'), 'm.student_course_id',
            'sc.room_id', 'sc.TeacherID as contract_teacher_id',
            DB::raw('COALESCE(m.student_id, sc.StudentID) as student_id'), DB::raw("COALESCE(sc.ClassType, 'one_on_one') as class_type"),
        ];
        if ($teacherId === null) {
            $columns[] = 'lr.TeacherID as candidate_teacher_id';
        }
        $rows = $q->when($lock, fn ($q) => $q->lockForUpdate())->get($columns);

        // A surviving LearningRecord assigns an instructor, but only a live occurrence reserves their time.
        $rows = collect(app(StaleScheduleExceptionFilter::class)->rejectStaleBatch(
            $rows->groupBy('schedule_date')->toArray(), $lock
        ))->collapse();

        if ($lock) {
            return $rows->filter(fn ($r) => self::teacherForOccurrence((int) $r->student_course_id, $ymd, (int) $r->contract_teacher_id, (string) $r->start_time, true) === $teacherId)->values()->all();
        }
        $teachers = self::teachersForOccurrences($rows->map(fn ($r) => [
            'course_id' => (int) $r->student_course_id, 'date' => (string) $r->schedule_date,
            'start_time' => (string) $r->start_time, 'contract_teacher_id' => (int) $r->contract_teacher_id,
        ]));

        return $rows->filter(function ($r) use ($teachers, $teacherId) {
            $key = self::occurrenceKey((int) $r->student_course_id, (string) $r->schedule_date, (string) $r->start_time);

            return $teachers[$key] === ($teacherId ?? (int) $r->candidate_teacher_id);
        })->values()->all();
    }

    private static function legacySubstituteUserId(int $studentClassId, $sessionDate, ?string $startTime, bool $lock = false): ?int
    {
        if ($studentClassId <= 0) {
            return null;
        }
        try {
            $d = Carbon::parse((string) $sessionDate)->toDateString();
        } catch (\Throwable) {
            return null;
        }
        $query = DB::table($lock ? DB::raw('schedules FORCE INDEX (idx_sched_course_date_time_status)') : 'schedules')
            ->where('student_course_id', $studentClassId)
            ->when($lock, fn ($q) => $q->where('schedule_date', $d), fn ($q) => $q->whereDate('schedule_date', $d))
            ->where('status', 'scheduled')
            ->whereNotNull('original_schedule_id');
        self::ownedByTeacher($query);

        $normalizedStart = self::normalizeTime($startTime);
        if ($normalizedStart !== null) {
            $query->whereRaw('SUBSTRING(start_time, 1, 5) = ?', [$normalizedStart]);
        }

        $tid = (int) ($query->orderByDesc('id')->when($lock, fn ($q) => $q->lockForUpdate())->value('teacher_id') ?? 0);

        return $tid > 0 ? $tid : null;
    }

    /** In-app #468: same owner rule as substituteScheduleDerivedSql(), applied before ranking schedules. */
    public static function ownedByTeacher(Builder $query, int|Builder $contract = 0): void
    {
        $query->where(fn ($t) => $t->whereNull('teacher_id')->orWhere('teacher_id', $contract)
            ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('UserCampus')->whereColumn('UserCampus.UserID', 'schedules.teacher_id')));
    }

    private static function normalizeTime(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2}:\d{2})/', $value, $m)) {
            return $m[1];
        }

        return null;
    }
}
