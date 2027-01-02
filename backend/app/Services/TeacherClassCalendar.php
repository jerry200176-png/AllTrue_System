<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\Schedule;
use App\Models\StudentClass;
use App\Models\TrialHold;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 老師每天有哪些課（起始時間 + 分校），給出勤判斷遲到／缺卡用。
 *
 * 規則與 SubstituteService::collectTeacherBusySlots 相同，只是一次撈一段日期：
 * - ClassSession（G-010 來源真相）+ StudentClass.TeacherID，排除取消／請假，
 *   也排除已由別的老師代課的堂次（合約老師當天不用到）。
 * - schedules 的 scheduled 例外 row（代課／加課），用 StaleScheduleExceptionFilter 剔除殘影。
 * - 同一堂（課程＋日期＋起始時間）只認最新的一筆 scheduled row（舊一代的代課 row 不算，否則同一堂算給兩位老師）。
 * - 該時段另有較新的 rescheduled row、而且那個時段沒有有效的 ClassSession：這筆 scheduled 是改期後留下的殘影，不算
 *   （有 ClassSession 時不能這樣判：改期會把代課 row 原地搬到新時段、id 不變，可能比該時段的舊 rescheduled 小）。
 *   Founder 2026-11-20。
 */
class TeacherClassCalendar
{
    /**
     * @param  int[]|null  $campusIds  null = 不限分校
     * @param  int|int[]|null  $teacherId  one teacher, several, or null for all
     * @param  bool  $forPayroll  正職段數用：學生請假的堂次照算（已安排補課的 leave_adjusted 不算，補課算在新時段），行政／不可排時段不算
     * @return array<int, array<string, list<array{start:string,end:string,campus_id:int,student_id:int,course_id:int}>>> teacherId => Y-m-d => 課
     */
    public static function load(string $from, string $to, ?array $campusIds, int|array|null $teacherId = null, bool $forPayroll = false): array
    {
        $teacherIds = $teacherId === null || $teacherId === [] ? null : array_map('intval', (array) $teacherId);
        $scheduleQuery = DB::table('schedules')
            ->whereNotNull('teacher_id')
            ->whereBetween('schedule_date', [$from, $to])
            ->whereIn('status', ['scheduled', 'rescheduled'])
            ->when($forPayroll, fn ($q) => $q->whereNotIn('type', ['admin', 'unavailable']))
            ->select('id', 'status', 'type', 'teacher_id', 'schedule_date', 'start_time', 'end_time', 'branch_id', 'student_course_id', 'student_id', 'original_schedule_id',
                'original_schedule_date', 'original_start_time');
        // Legacy rows with invalid owners must not win a course slot over the real substitute.
        $scheduleQuery->where(function ($query) {
            $query->whereNull('student_course_id')->orWhere('student_course_id', '<=', 0)
                ->orWhere(fn ($courseRows) => SubstituteScheduleService::ownedByTeacher(
                    $courseRows,
                    DB::table('StudentClass')->select('TeacherID')->whereColumn('ID', 'schedules.student_course_id'),
                ));
        });
        if ($campusIds !== null) {
            $scheduleQuery->whereIn('branch_id', $campusIds);
        }
        $allRows = $scheduleQuery->get();
        // ClassSession statuses that are no lesson here; the same list decides below whether a slot is still held.
        $off = $forPayroll ? ['cancelled', 'voided', 'leave_adjusted'] : ['cancelled', 'leave'];
        $courses = DB::table('StudentClass as sc')->leftJoin('Student as s', 's.id', '=', 'sc.StudentID')
            ->whereIn('sc.ID', $allRows->pluck('student_course_id')->filter()->unique()->values()->all())
            ->get(['sc.ID', 'sc.TeacherID', 's.CampusID'])->keyBy('ID');
        $contractTeacher = $courses->map(fn ($course) => $course->TeacherID);
        // Stamps only rank where the course's campus has schedule-occurrence-v2 on (as occurrence() / the calendar do).
        $anyV2 = SubstituteScheduleService::anyCampusOn();
        $v2Campus = [];
        $stampsCount = function ($courseId) use ($anyV2, $courses, &$v2Campus): bool {
            $campusId = (int) ($courses[$courseId]->CampusID ?? 0);

            return $anyV2 && $campusId > 0 && ($v2Campus[$campusId] ??= OccurrenceAssignmentService::enabledFor($campusId));
        };
        // slot key => largest id. Precedence as in SubstituteScheduleService::occurrence(): a stamped live row
        // (original_schedule_date + original_start_time, not a makeup; written by schedule-occurrence-v2) wins, then a
        // substitute row (another teacher, with its anchor; substituteScheduleDerivedSql), then any other scheduled row.
        $newest = ['scheduled' => [], 'rescheduled' => [], 'substitute' => [], 'stamped' => []];
        foreach ($allRows as $row) {
            $row->status = strtolower(trim((string) $row->status));
            if ((int) $row->student_course_id > 0 && isset($newest[$row->status])) {
                $key = self::key($row->student_course_id, $row->schedule_date, $row->start_time);
                $isSubstitute = $row->status === 'scheduled' && $row->original_schedule_id !== null
                    && (int) $row->teacher_id !== (int) ($contractTeacher[$row->student_course_id] ?? 0);
                $isStamped = $row->status === 'scheduled' && $row->original_schedule_date !== null && $row->original_start_time !== null
                    && $row->type !== 'extra' && $stampsCount($row->student_course_id);
                $status = $isStamped ? 'stamped' : ($isSubstitute ? 'substitute' : $row->status);
                $newest[$status][$key] = max($newest[$status][$key] ?? 0, (int) $row->id);
            }
        }
        $newest['scheduled'] = $newest['stamped'] + $newest['substitute'] + $newest['scheduled'];
        // Slots whose live row is older than a rescheduled row on the same slot: a leftover only if no lesson is held there.
        $movedOn = array_filter($newest['scheduled'], fn ($id, $key) => ($newest['rescheduled'][$key] ?? 0) > $id, ARRAY_FILTER_USE_BOTH);
        $held = [];
        if ($movedOn !== []) {
            $sessions = DB::table('ClassSession')
                ->whereIn('StudentClassID', array_values(array_unique(array_map('intval', array_keys($movedOn)))))
                ->whereBetween('SessionDate', [$from, $to])
                ->whereNotIn('Status', $off)
                ->get(['StudentClassID', 'SessionDate', 'StartTime']);
            foreach ($sessions as $session) {
                $held[self::key($session->StudentClassID, $session->SessionDate, $session->StartTime)] = true;
            }
        }
        $scheduleRows = $allRows->filter(function ($row) use ($newest, $movedOn, $held, $courses) {
            if ($row->status !== 'scheduled' || (int) $row->student_course_id <= 0) {
                return $row->status === 'scheduled';
            }
            // A row left behind by a deleted course is no lesson (the course calendar inner-joins StudentClass). Founder 2026-11-20.
            if (! isset($courses[(int) $row->student_course_id])) {
                return false;
            }
            $key = self::key($row->student_course_id, $row->schedule_date, $row->start_time);

            return (int) $row->id === $newest['scheduled'][$key] && (! isset($movedOn[$key]) || isset($held[$key]));
        })->values();

        // 代課 row：course|日期|HH:MM → 代課老師 id
        $substitutedBy = [];
        foreach ($scheduleRows as $row) {
            if ($row->original_schedule_id !== null) {
                $substitutedBy[self::key($row->student_course_id, $row->schedule_date, $row->start_time)][(int) $row->teacher_id] = true;
            }
        }

        $sessionQuery = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'cs.StudentClassID', '=', 'sc.ID')
            ->leftJoin('Student as st', 'sc.StudentID', '=', 'st.id')
            ->whereNotNull('sc.TeacherID')
            ->whereBetween('cs.SessionDate', [$from, $to])
            ->whereNotIn('cs.Status', $off)
            ->select('sc.TeacherID as teacher_id', 'cs.StudentClassID as course_id', 'cs.SessionDate as d', 'cs.StartTime as start_time', 'cs.EndTime as end_time', 'st.CampusID as enrollment_campus_id', 'sc.StudentID as student_id', 'st.id as joined_student_id');
        if ($campusIds !== null) {
            $sessionQuery->whereIn('st.CampusID', $campusIds);
        }
        if ($teacherIds) {
            $sessionQuery->whereIn('sc.TeacherID', $teacherIds);
        }

        $out = [];
        $sessions = $sessionQuery->get();
        $substitutedAway = SubstituteScheduleService::substitutedAwayOccurrences($sessions);
        foreach ($sessions as $row) {
            $key = SubstituteScheduleService::occurrenceKey((int) $row->course_id, $row->d, $row->start_time);
            $subs = $substitutedBy[self::key($row->course_id, $row->d, $row->start_time)] ?? [];
            unset($subs[(int) $row->teacher_id]);
            if ($subs !== [] || isset($substitutedAway[$key])) {
                continue;
            }
            self::push($out, $row->teacher_id, $row->d, $row->start_time, $row->end_time, $row->enrollment_campus_id, $row->student_id, $row->course_id);
        }

        $filter = app(StaleScheduleExceptionFilter::class);
        $byDate = collect($scheduleRows)
            ->filter(fn ($r) => ! $teacherIds || in_array((int) $r->teacher_id, $teacherIds, true))
            ->groupBy(fn ($r) => substr((string) $r->schedule_date, 0, 10));
        foreach ($byDate as $date => $rows) {
            foreach ($filter->rejectStale($rows, $date, false, $forPayroll ? ['leave'] : []) as $row) {
                self::push($out, $row->teacher_id, $date, $row->start_time, $row->end_time, $row->branch_id, $row->student_id, $row->student_course_id);
            }
        }

        return $out;
    }

    /**
     * Of the given dates, those that still have a live schedule-only lesson (a makeup or substitute row whose
     * slot has no called-off ClassSession). Company-wide; used to tell a real closure day from a day that
     * only moved its lessons.
     *
     * @param  list<string>  $dates  Y-m-d
     * @return list<string>
     */
    public static function datesWithLiveExceptionLessons(array $dates): array
    {
        if ($dates === []) {
            return [];
        }
        $rowsByDate = DB::table('schedules')
            ->whereNotNull('teacher_id')
            ->whereIn('schedule_date', $dates)
            ->where('status', 'scheduled')
            ->whereNotIn('type', ['admin', 'unavailable'])
            ->get(['schedule_date', 'start_time', 'student_course_id'])
            ->groupBy(fn ($row) => substr((string) $row->schedule_date, 0, 10))
            ->map(fn ($rows) => $rows->all())
            ->all();

        return array_keys(array_filter(app(StaleScheduleExceptionFilter::class)->rejectStaleBatch($rowsByDate)));
    }

    /** Active courses by the campus where lessons are taught. The billing campus cannot widen this scope. */
    public static function activeTeachingContracts(array $branches): \Illuminate\Database\Query\Builder
    {
        return DB::table('StudentClass as sc')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->leftJoin('rooms as r', 'r.id', '=', 'sc.room_id')
            ->whereIn(DB::raw(self::teachingCampusSql()), $branches)
            ->where(fn ($q) => $q->whereNull('sc.Stop')->orWhere('sc.Stop', 0));
    }

    /**
     * Times that lessons of these students were moved away from.
     *
     * @return list<string> course|Y-m-d|HH:MM
     */
    public static function movedAwaySlots(array $studentIds, string $from, string $to): array
    {
        return DB::table('schedules as s')->join('StudentClass as sc', 'sc.ID', '=', 's.student_course_id')
            ->whereIn('sc.StudentID', $studentIds)->whereBetween('s.schedule_date', [$from, $to])->where('s.status', 'rescheduled')
            ->get(['sc.ID', 's.schedule_date', 's.start_time'])
            ->map(fn ($s) => self::key($s->ID, $s->schedule_date, $s->start_time))->values()->all();
    }

    private static function teachingCampusSql(): string
    {
        $campus = TeachingCampus::listCampusSql('r.campus_id', 's.CampusID');
        return "COALESCE(sc.teaching_campus_id, {$campus})";
    }

    /** Include the full same-day chain so a moved monthly lesson still covers its original time.
     *  @param list<int> $classIds
     *  @return \Illuminate\Database\Eloquent\Collection<int, Schedule>
     */
    public static function monthlyScheduleMarkers(array $classIds, string $targetDate): \Illuminate\Database\Eloquent\Collection
    {
        return Schedule::whereIn('student_course_id', $classIds)->whereDate('schedule_date', $targetDate)
            ->get(['id', 'student_course_id', 'start_time', 'status', 'type', 'original_schedule_id', 'original_schedule_date', 'original_start_time'])
            ->keyBy('id');
    }

    /** A cancelled makeup belongs only to the exact lesson that cancelled it, never a new booking at its slot. */
    public static function reservationMakeupSlots(int $classId, int $studentId, array $lessonIds): \Illuminate\Support\Collection
    {
        $rows = Schedule::query()->where('student_course_id', $classId)->where('student_id', $studentId)
            ->where('branch_id', \App\Models\Student::query()->select('CampusID')->whereKey($studentId))
            ->whereIn('status', ['scheduled', 'rescheduled', 'cancelled'])
            ->selectRaw('id, LOWER(type) AS type, LOWER(status) AS status, schedule_date, start_time, end_time')->get();
        $slot = static fn (Schedule $row): string => $row->schedule_date.'|'.substr($row->start_time, 0, 5);
        $active = $rows->where('status', '!=', 'cancelled');
        $extras = $active->where('type', 'extra')->keyBy($slot);
        $cancelled = $rows->where('status', 'cancelled')->where('type', 'extra')->keyBy('id');
        if ($cancelled->isEmpty()) return $extras;
        $normal = $active->where('status', 'scheduled')->where('type', '!=', 'extra')->keyBy($slot);
        $latest = \App\Models\ScheduleAuditLog::whereIn('session_id', $lessonIds)->where('action_type', 'update')
            ->where('old_data->Status', '!=', 'cancelled')->where('new_data->Status', 'cancelled')
            ->orderBy('id')->pluck('new_data', 'session_id');
        foreach ($latest as $lessonId => $then) {
            $row = $cancelled->get($then['cancelled_makeup_id'] ?? null);
            if (!$row || $normal->has($slot($row))) continue;
            $original = ($then['SessionDate'] ?? '').'|'.substr($then['StartTime'] ?? '', 0, 5).'|'.substr($then['EndTime'] ?? '', 0, 5);
            if ($original !== $slot($row).'|'.substr($row->end_time, 0, 5)) continue;
            $extras->put($lessonId.'|'.$original, $row);
        }
        return $extras;
    }

    /**
     * Calendar exceptions for the effective count sequence, restricted to the
     * authorized courses, their students and their teaching campuses.
     * @param list<int> $classIds
     * @return array{array<int, array<string, bool>>, array<int, array<string, bool>>} excluded and scheduled days
     */
    public static function countProjectionMarkers(array $classIds): array
    {
        $leave = $scheduled = [];
        $markers = DB::table('schedules as d')->join('StudentClass as sc', 'sc.ID', '=', 'd.student_course_id')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')->leftJoin('rooms as r', 'r.id', '=', 'sc.room_id')
            ->whereIn('sc.ID', $classIds)->whereColumn('d.student_id', 'sc.StudentID')
            ->whereRaw('d.branch_id = ' . self::teachingCampusSql())
            ->where('d.status', '!=', Schedule::STATUS_SUPERSEDED)->whereNotNull('d.schedule_date')
            ->get(['d.student_course_id', 'd.schedule_date', 'd.status']);
        foreach ($markers as $marker) {
            $day = substr((string) $marker->schedule_date, 0, 10);
            if ($marker->status === 'scheduled') {
                $scheduled[(int) $marker->student_course_id][$day] = true;
            } else {
                $leave[(int) $marker->student_course_id][$day] = true;
            }
        }
        return [$leave, $scheduled];
    }

    /** The latest non-extra decision owns the minute. Only an unfilled booking needs repair. */
    public static function missingDatedBookings(): \Illuminate\Database\Query\Builder
    {
        return self::latestDatedDecisions()
            ->leftJoin('schedules as a', 'a.id', '=', 'd.original_schedule_id')
            ->where('d.status', 'scheduled')
            ->where(fn ($q) => $q->whereNull('a.schedule_date')->orWhereColumn('a.schedule_date', 'd.schedule_date'))
            ->whereNotNull('d.end_time')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ClassSession as held')
                ->whereColumn('held.StudentClassID', 'd.student_course_id')->whereColumn('held.SessionDate', 'd.schedule_date')
                ->whereRaw('LEFT(held.StartTime, 5) = LEFT(d.start_time, 5)'));
    }

    /** Latest non-extra decision per course, date and minute. Consumers select the statuses they need. */
    public static function latestDatedDecisions(): \Illuminate\Database\Query\Builder
    {
        return DB::table('schedules as d')
            ->whereNotNull('d.student_course_id')
            ->where(fn ($q) => $q->whereNull('d.type')->orWhere('d.type', '!=', 'extra'))
            ->whereNotNull('d.schedule_date')->whereNotNull('d.start_time')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('schedules as newer')
                ->whereColumn('newer.student_course_id', 'd.student_course_id')
                ->whereColumn('newer.schedule_date', 'd.schedule_date')
                ->whereRaw('LEFT(newer.start_time, 5) = LEFT(d.start_time, 5)')
                ->whereColumn('newer.id', '>', 'd.id')->where('newer.status', '!=', Schedule::STATUS_SUPERSEDED)
                ->where(fn ($type) => $type->whereNull('newer.type')->orWhere('newer.type', '!=', 'extra')));
    }

    /**
     * Single-day attendance repairs these calendar bookings. Hold each once in count-mode
     * quota before extending recurrence, even when a different day is opened first.
     * @param list<int> $classIds
     * @return array<int, list<ClassSession>>
     */
    public static function pendingCountReservations(array $classIds, bool $lock = false): array
    {
        if (!$classIds) return [];
        $rows = self::missingDatedBookings()->whereIn('d.student_course_id', $classIds)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderBy('d.id')
            ->get(['d.student_course_id', 'd.schedule_date', 'd.start_time', 'd.end_time']);
        $bookings = [];
        foreach ($rows as $row) {
            $id = (int) $row->student_course_id;
            $key = $row->schedule_date . '|' . substr($row->start_time, 0, 5);
            $bookings[$id][$key] ??= new ClassSession([
                'StudentClassID' => $id, 'SessionDate' => $row->schedule_date,
                'StartTime' => $row->start_time, 'EndTime' => $row->end_time,
                'Status' => 'scheduled', 'IsContractException' => true,
            ]);
        }
        return array_map('array_values', $bookings);
    }

    /** Recurrence cannot replace a cancellation, move or substitution stored only on the calendar. */
    public static function hasDatedDecision(int $classId, array $slots, bool $lock): bool
    {
        $dates = array_column($slots, 'session_date');
        $markers = DB::table('schedules as d')
            ->leftJoin('schedules as a', 'a.id', '=', 'd.original_schedule_id')
            ->where('d.student_course_id', $classId)
            ->where('d.status', '!=', Schedule::STATUS_SUPERSEDED)
            ->where(fn ($q) => $q->whereIn('d.schedule_date', $dates)
                ->orWhereIn('d.original_schedule_date', $dates)->orWhereIn('a.schedule_date', $dates))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['d.schedule_date', 'd.start_time', 'd.end_time', 'd.original_schedule_date', 'd.original_start_time',
                'a.schedule_date as anchor_date', 'a.start_time as anchor_start']);
        foreach ($markers as $row) {
            foreach ($slots as $slot) {
                $date = $slot['session_date'];
                $start = $slot['start_time'];
                if ($date === $row->schedule_date && (!$row->start_time || !$row->end_time ||
                    (substr($row->start_time, 0, 5) < $slot['end_time'] && substr($row->end_time, 0, 5) > $start))) return true;
                if ($date === $row->original_schedule_date && (!$row->original_start_time || substr($row->original_start_time, 0, 5) === $start)) return true;
                if ($date === $row->anchor_date && (!$row->anchor_start || substr($row->anchor_start, 0, 5) === $start)) return true;
            }
        }
        return false;
    }

    /** A dated change takes precedence over recurrence, including a cancellation or a move off this day. */
    public static function datedPreviewSlots(array $branches, string $date, array $occupied, ?int $teacherId): array
    {
        $changes = self::activeTeachingContracts($branches)
            ->join('schedules as d', 'd.student_course_id', '=', 'sc.ID')
            ->leftJoin('schedules as a', 'a.id', '=', 'd.original_schedule_id')
            ->where('d.schedule_date', $date)->whereIn('d.branch_id', $branches)
            ->whereRaw('d.branch_id = ' . self::teachingCampusSql())
            ->when($teacherId, fn ($q) => $q->where(fn ($scope) => $scope
                ->where('sc.TeacherID', $teacherId)
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('schedules as assigned')
                    ->whereColumn('assigned.student_course_id', 'sc.ID')
                    ->where('assigned.schedule_date', $date)->where('assigned.teacher_id', $teacherId))))
            ->whereColumn('d.student_id', 'sc.StudentID')
            ->where('d.status', '!=', Schedule::STATUS_SUPERSEDED)
            ->where(fn ($q) => $q->whereNull('d.type')->orWhere('d.type', '!=', 'extra'))
            ->orderByDesc('d.id')
            ->get(['d.status', 'd.start_time', 'd.end_time', 'd.original_schedule_id',
                'a.schedule_date as anchor_date', 'sc.ID as student_class_id']);
        $slots = $dated = [];
        foreach ($changes as $change) {
            $id = (int) $change->student_class_id;
            $key = SubstituteScheduleService::occurrenceKey($id, $date, $change->start_time);
            if (isset($occupied[$key]) || isset($dated[$key])) {
                continue;
            }
            // The latest decision owns the slot even when it cancels an older scheduled row.
            $dated[$key] = true;
            if ($change->status !== 'scheduled' || !$change->start_time || !$change->end_time
                || ($change->original_schedule_id && $change->anchor_date !== $date)) {
                continue;
            }
            $slots[$key] = (array) $change;
        }
        return [$slots, $dated];
    }

    /** @param array<int,string> $dates */
    private static function makeupInstructors(array $dates): \Illuminate\Database\Query\Builder
    {
        // A V2 makeup can retain the original teacher on the schedule, while the
        // evaluation assigns another teacher. The guard uses the schedule interval.
        // Keep both spans as candidates. Only the guard resolves effective occupancy.
        return DB::table('schedules as m')
            ->join('StudentClass as sc', 'sc.ID', '=', 'm.student_course_id')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->join('ClassSession as cs', 'cs.StudentClassID', '=', 'sc.ID')
            ->join('LearningRecord as lr', 'lr.ClassSessionID', '=', 'cs.id')
            ->whereIn('m.schedule_date', $dates)->where('m.status', 'scheduled')->where('m.type', 'extra')
            ->whereColumn('cs.SessionDate', 'm.schedule_date')
            ->whereRaw('SUBSTRING(cs.StartTime, 1, 5) = SUBSTRING(m.start_time, 1, 5)')
            ->whereNull('lr.VoidedAt')->where('lr.TeacherID', '>', 0)
            ->where(fn ($q) => $q->whereNull('m.teacher_id')->orWhereColumn('lr.TeacherID', '<>', 'm.teacher_id'));
    }

    /**
     * Candidate seats only. The scheduling guard resolves substitutions, releases, stale rows
     * and anonymous holds before they can be counted. Read one extra row to detect overflow.
     *
     * @return \Generator<int,object>
     */
    public static function possibleTeacherBookings(string $date, int $maxRows): \Generator
    {
        if ($maxRows < 1) throw new \InvalidArgumentException('Positive row limit required');
        $campus = StudentClass::teachingCampusSql();
        $lessons = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->where('cs.SessionDate', '>=', $date)
            ->where('cs.SessionDate', '<', CarbonImmutable::parse($date)->addDay()->toDateString())
            ->where('sc.Stop', 0)->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses());
        $queries = [
            (clone $lessons)->selectRaw("sc.TeacherID teacher, $campus campus, cs.StartTime begins, cs.EndTime ends"),
            (clone $lessons)->join('LearningRecord as lr', 'lr.ClassSessionID', '=', 'cs.id')
                ->whereNull('lr.VoidedAt')->where('lr.TeacherID', '>', 0)
                ->whereColumn('lr.TeacherID', '<>', 'sc.TeacherID')
                ->selectRaw("lr.TeacherID teacher, $campus campus, cs.StartTime begins, cs.EndTime ends")
                ->unionAll(self::makeupInstructors([$date])
                    ->selectRaw("lr.TeacherID teacher, $campus campus, m.start_time begins, m.end_time ends")),
            DB::table('schedules as s')->leftJoin('StudentClass as sc', 'sc.ID', '=', 's.student_course_id')
                ->where('s.schedule_date', $date)->where('s.status', 'scheduled')
                ->selectRaw('s.teacher_id teacher, COALESCE(sc.teaching_campus_id, s.branch_id) campus, s.start_time begins, s.end_time ends'),
            DB::table('trial_holds')->where('hold_date', $date)->where('status', TrialHold::HELD)
                ->selectRaw('teacher_id teacher, campus_id campus, start_time begins, end_time ends'),
        ];
        $limit = $maxRows + 1;
        foreach ($queries as $query) {
            $rows = $query->limit($limit)->get();
            yield from $rows;
            $limit -= count($rows);
            if ($limit <= 0) return;
        }
    }

    /**
     * Coarse filter for the read-only dashboard. A hit still goes through the ordinary
     * guard, including campus, room, trial, makeup and substitute exceptions.
     * @return array<string, array<string, list<array{string,string}>>>
     */
    public static function possibleBookingConflicts(array $dates, array $teachers, array $students, array $ids): array
    {
        $sessions = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->whereIn('cs.SessionDate', $dates)
            ->where(fn ($q) => $q->whereIn('sc.TeacherID', $teachers)->orWhereIn('sc.StudentID', $students))
            ->select(['sc.TeacherID as teacher', 'sc.StudentID as student', 'cs.SessionDate as day',
                'cs.StartTime as start_at', 'cs.EndTime as end_at']);
        $dated = DB::table('schedules as d')->leftJoin('StudentClass as sc', 'sc.ID', '=', 'd.student_course_id')
            ->whereIn('d.schedule_date', $dates)
            ->where(fn ($q) => $q->whereIn('d.teacher_id', $teachers)->orWhereIn('d.student_id', $students)
                ->orWhereIn('sc.TeacherID', $teachers)->orWhereIn('sc.StudentID', $students))
            ->selectRaw('COALESCE(d.teacher_id, sc.TeacherID), COALESCE(d.student_id, sc.StudentID), d.schedule_date, d.start_time, d.end_time');
        $decisions = DB::table('schedules as d')->leftJoin('schedules as a', 'a.id', '=', 'd.original_schedule_id')
            ->whereIn('d.student_course_id', $ids)->where('d.status', '!=', Schedule::STATUS_SUPERSEDED)
            ->where(fn ($q) => $q->whereIn('d.schedule_date', $dates)
                ->orWhereIn('d.original_schedule_date', $dates)->orWhereIn('a.schedule_date', $dates))
            ->distinct()->pluck('d.student_course_id');
        $holds = DB::table('trial_holds')->whereIn('teacher_id', $teachers)->whereIn('hold_date', $dates)
            ->where('status', \App\Models\TrialHold::HELD)->selectRaw('teacher_id, NULL, hold_date, start_time, end_time');
        $assigned = DB::table('LearningRecord as lr')->join('ClassSession as cs', 'cs.id', '=', 'lr.ClassSessionID')
            ->whereIn('lr.TeacherID', $teachers)->whereIn('cs.SessionDate', $dates)->whereNull('lr.VoidedAt')
            ->selectRaw('lr.TeacherID, NULL, cs.SessionDate, cs.StartTime, cs.EndTime')
            ->unionAll(self::makeupInstructors($dates)->whereIn('lr.TeacherID', $teachers)
                ->selectRaw('lr.TeacherID, NULL, m.schedule_date, m.start_time, m.end_time'));
        $index = [];
        foreach ($sessions->unionAll($dated)->unionAll($holds)->unionAll($assigned)->get() as $row) {
            $interval = [substr((string) $row->start_at, 0, 5), substr((string) $row->end_at, 0, 5)];
            if ($row->teacher) $index['t'.$row->teacher][$row->day][] = $interval;
            if ($row->student) $index['s'.$row->student][$row->day][] = $interval;
        }
        foreach ($decisions as $id) $index['c'.$id] = [];

        return $index;
    }

    /** Batch pre-filter only. Defer overlaps to the same trial, package and campus rules as booking. */
    public static function possibleStudentBookings(string $date, array $students): array
    {
        $lessons = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->whereIn('sc.StudentID', $students)->whereDate('cs.SessionDate', $date)
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses())
            ->select(['sc.StudentID as student_id', 'sc.ID as course_id', 'cs.StartTime as start_time', 'cs.EndTime as end_time']);
        $dated = DB::table('schedules')->whereIn('student_id', $students)
            ->where('schedule_date', $date)->where('status', 'scheduled')
            ->select(['student_id', 'student_course_id as course_id', 'start_time', 'end_time']);
        return $lessons->unionAll($dated)->get()->groupBy('student_id')->all();
    }

    private static function push(array &$out, $teacherId, $date, $start, $end, $campusId, $studentId, $courseId): void
    {
        $hhmm = self::hhmm($start);
        if ($hhmm !== '') {
            $out[(int) $teacherId][substr((string) $date, 0, 10)][] = ['start' => $hhmm, 'end' => self::hhmm($end), 'campus_id' => (int) $campusId,
                'student_id' => (int) $studentId, 'course_id' => (int) $courseId];
        }
    }

    private static function key($courseId, $date, $start): string
    {
        return (int) $courseId . '|' . substr((string) $date, 0, 10) . '|' . self::hhmm($start);
    }

    private static function hhmm($value): string
    {
        $ts = strtotime((string) $value);

        return $value === null || $ts === false ? '' : date('H:i', $ts);
    }
}
