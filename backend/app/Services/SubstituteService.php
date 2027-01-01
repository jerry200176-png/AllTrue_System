<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\Notification;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\UserCampus;
use App\Support\ClassTypeCapacity;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * SubstituteService — 代課流程 UX 優化（PRD 9c058f19）
 *
 * 提供跨分校（物理不可分身）衝堂偵測、家長通知建立、
 * 以及代課/取消代課的原子寫入邏輯，供單堂、批次、Undo
 * 等上層 Controller 共用。
 */
class SubstituteService
{
    /**
     * 收集老師某日在所有已綁定分校的忙碌時段。
     *
     * 回傳僅含 {start_time, end_time, campus_id}，不揭露別分校
     * 的學生/科目/教室等敏感欄位。PRD FR-004a / 第 9 節 Info Disclosure。
     *
     * @param  int[]  $excludeScheduleIds  排除這些 schedules.id（例：本次代課 anchor）
     * @param  int|null  $excludeStudentId  排除該學生既有佔用（代課／續約雙軌自撞，in-app #203）
     * @return array<int, array{start_time:string,end_time:string,campus_id:int,source:string}>
     */
    public function collectTeacherBusySlots(int $teacherId, string $date, array $excludeScheduleIds = [], ?int $excludeStudentId = null): array
    {
        if ($teacherId <= 0) {
            return [];
        }
        $ymd = Carbon::parse($date)->toDateString();
        $excludeScheduleIds = array_values(array_unique(array_filter(array_map('intval', $excludeScheduleIds))));
        $excludeStudentId = $excludeStudentId && $excludeStudentId > 0 ? (int) $excludeStudentId : null;

        // 來源 1：schedules 內正班 / 代課 / 加課 (status=scheduled)
        $scheduleQuery = DB::table('schedules')
            ->leftJoin('StudentClass as sc2', 'sc2.ID', '=', 'schedules.student_course_id')
            ->where('schedules.teacher_id', $teacherId)
            ->whereDate('schedules.schedule_date', $ymd)
            ->where('schedules.status', 'scheduled')
            ->select('schedules.id', 'schedules.start_time', 'schedules.end_time', DB::raw('COALESCE(sc2.teaching_campus_id, schedules.branch_id) as branch_id'), 'schedules.student_course_id', 'schedules.student_id');
        if (!empty($excludeScheduleIds)) {
            $scheduleQuery->whereNotIn('schedules.id', $excludeScheduleIds);
        }
        if ($excludeStudentId) {
            $scheduleQuery->where(function ($q) use ($excludeStudentId) {
                $q->whereNull('student_id')->orWhere('student_id', '!=', $excludeStudentId);
            });
        }
        // #1296：ClassSession 已全數取消的 scheduled 例外 row 不再佔用時段
        SubstituteScheduleService::excludeLeaveAnchors($scheduleQuery);
        $scheduleRows = app(StaleScheduleExceptionFilter::class)
            ->rejectStale($scheduleQuery->get(), $ymd);

        // 來源 2：ClassSession.SessionDate 當日 + StudentClass.TeacherID = 老師，
        // 排除已 cancelled / leave，以及已有其他代課老師的堂次（合約老師不需出席）。
        $sessionQuery = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'cs.StudentClassID', '=', 'sc.ID')
            ->leftJoin('Student as st', 'sc.StudentID', '=', 'st.id')
            ->where('sc.TeacherID', $teacherId)
            ->whereDate('cs.SessionDate', $ymd)
            ->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses())
            ->whereNotExists(function ($sub) use ($teacherId) {
                // 若該堂已有「其他老師」的代課安排，合約老師視為空閒
                $sub->select(DB::raw(1))
                    ->from('schedules as sub_sched')
                    ->whereColumn('sub_sched.student_course_id', 'cs.StudentClassID')
                    ->whereRaw('DATE(sub_sched.schedule_date) = DATE(cs.SessionDate)')
                    ->whereRaw('SUBSTRING(sub_sched.start_time, 1, 5) = SUBSTRING(cs.StartTime, 1, 5)')
                    ->where('sub_sched.status', 'scheduled')
                    ->whereNotNull('sub_sched.original_schedule_id')
                    ->where('sub_sched.teacher_id', '!=', $teacherId);
            });
        if ($excludeStudentId) {
            $sessionQuery->where('sc.StudentID', '!=', $excludeStudentId);
        }
        $sessionRows = $sessionQuery
            ->select(
                'cs.id as class_session_id',
                'sc.ID as course_id',
                'sc.TeacherID as teacher_id',
                'cs.SessionDate as d',
                'st.id as joined_student_id',
                'st.CampusID as enrollment_campus_id',
                'cs.StartTime as start_time',
                'cs.EndTime as end_time',
                DB::raw(StudentClass::teachingCampusSql().' as campus_id')
            )
            ->get();
        $sessionRows = $this->keepContractTeacherSessions($sessionRows);

        [$sessionRows, $scheduleRows] = $this->applyGuardLiveRowRules(
            $ymd, $this->guardRows([$teacherId], $ymd, $excludeScheduleIds), $sessionRows, $scheduleRows
        );
        // #3590 item 9 (flag on): a substitute on a makeup occurrence is busy too.
        $scheduleRows = $scheduleRows->concat(SubstituteScheduleService::makeupOccurrencesTaughtBy($teacherId, $ymd, $excludeScheduleIds, $excludeStudentId));

        $busy = [];
        foreach ($scheduleRows as $row) {
            $start = $this->hhmm($row->start_time);
            $end = $this->hhmm($row->end_time);
            if ($start === '' || $end === '') {
                continue;
            }
            $busy[] = [
                'start_time' => $start,
                'end_time' => $end,
                'campus_id' => (int) ($row->branch_id ?? 0),
                'source' => 'schedules',
            ];
        }
        foreach ($sessionRows as $row) {
            $start = $this->hhmm($row->start_time);
            $end = $this->hhmm($row->end_time);
            if ($start === '' || $end === '') {
                continue;
            }
            $busy[] = [
                'start_time' => $start,
                'end_time' => $end,
                'campus_id' => (int) ($row->campus_id ?? 0),
                'source' => 'class_session',
            ];
        }
        // 試聽暫留 (in-app #575): a held hold makes the teacher busy at every campus, like its trial would.
        foreach (ScheduleGuardService::heldTrialHolds($teacherId, null, $ymd, $ymd) as $hold) {
            $busy[] = [
                'start_time' => $this->hhmm($hold->start_time),
                'end_time' => $this->hhmm($hold->end_time),
                'campus_id' => (int) $hold->campus_id,
                'source' => 'trial_hold',
            ];
        }

        return $this->mergeBusySlots($busy);
    }

    /**
     * FR-005：含容量資訊的忙碌時段查詢，供 availability 端點使用。
     *
     * 每個 slot 額外帶有 class_type / student_count / remaining_capacity，
     * 讓前端判斷「重疊是否真的超過容量」，而非任何重疊都標為衝堂。
     *
     * 設計原則：不使用 mergeBusySlots（保留每個 slot 的完整 metadata），
     * 與原有 collectTeacherBusySlots 互相獨立，向下相容不受影響。
     *
     * @param  int[]  $excludeScheduleIds
     * @param  int|null  $excludeStudentId
     * @return array<int, array{start_time:string,end_time:string,campus_id:int,class_type:string,student_count:int,configured_capacity:int,occupied_capacity:int,remaining_capacity:int,one_on_three:bool,occupant_key:string,course_ids:int[],class_session_ids:int[],schedule_ids:int[],source_types:string[]}>
     */
    public function collectTeacherBusySlotsWithCapacity(int $teacherId, string $date, array $excludeScheduleIds = [], ?int $excludeStudentId = null): array
    {
        return $this->busySlotsWithCapacityByTeacher([$teacherId], $date, $excludeScheduleIds, $excludeStudentId)[$teacherId] ?? [];
    }

    /**
     * Read the same day's sources once for an already scoped list. Count occupants separately per teacher.
     * A teacher with no lessons must keep their own empty list. Nothing is shared between requests.
     *
     * @param  int[]  $teacherIds
     * @param  int[]  $excludeScheduleIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function busySlotsWithCapacityByTeacher(array $teacherIds, string $date, array $excludeScheduleIds = [], ?int $excludeStudentId = null): array
    {
        $teacherIds = array_values(array_unique(array_filter(array_map('intval', $teacherIds), static fn (int $id) => $id > 0)));
        if ($teacherIds === []) {
            return [];
        }
        $ymd = Carbon::parse($date)->toDateString();
        $excludeScheduleIds = array_values(array_unique(array_filter(array_map('intval', $excludeScheduleIds))));
        $excludeStudentId = $excludeStudentId && $excludeStudentId > 0 ? (int) $excludeStudentId : null;

        // 來源 1：ClassSession（含 ClassType，用於計算容量）
        // 排除已有其他代課老師的堂次（合約老師不需出席，不佔用容量）。
        $sessionQuery = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'cs.StudentClassID', '=', 'sc.ID')
            ->leftJoin('Student as st', 'sc.StudentID', '=', 'st.id')
            ->whereIn('sc.TeacherID', $teacherIds)
            ->whereDate('cs.SessionDate', $ymd)
            ->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses())
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('schedules as sub_sched')
                    ->whereColumn('sub_sched.student_course_id', 'cs.StudentClassID')
                    ->whereRaw('DATE(sub_sched.schedule_date) = DATE(cs.SessionDate)')
                    ->whereRaw('SUBSTRING(sub_sched.start_time, 1, 5) = SUBSTRING(cs.StartTime, 1, 5)')
                    ->where('sub_sched.status', 'scheduled')
                    ->whereNotNull('sub_sched.original_schedule_id')
                    ->whereColumn('sub_sched.teacher_id', '!=', 'sc.TeacherID');
            });
        if ($excludeStudentId) {
            $sessionQuery->where('sc.StudentID', '!=', $excludeStudentId);
        }
        // A multi-teacher range may scan by student instead of by course, changing slot and occupant order.
        $sessionRows = $sessionQuery
            ->when(count($teacherIds) > 1, fn ($q) => $q->orderBy('sc.ID')->orderBy('cs.id'))
            ->select(
                'cs.StartTime as start_time',
                'cs.EndTime as end_time',
                'cs.id as class_session_id',
                'sc.ID as course_id',
                'sc.TeacherID as teacher_id',
                'cs.SessionDate as d',
                'st.id as joined_student_id',
                'st.CampusID as enrollment_campus_id',
                'sc.StudentID as student_id',
                'sc.ClassType as class_type',
                DB::raw(StudentClass::teachingCampusSql().' as campus_id')
            )
            ->get();
        $sessionRows = $this->keepContractTeacherSessions($sessionRows);

        // 來源 2：schedules (status=scheduled)，透過 StudentClass 取得 ClassType
        // 使用 Query Builder（非 Eloquent），避免 join 後 student_id alias 被 Model 丟棄。
        $scheduleQuery = DB::table('schedules')
            ->whereIn('schedules.teacher_id', $teacherIds)
            ->whereDate('schedules.schedule_date', $ymd)
            ->where('schedules.status', 'scheduled')
            ->leftJoin('StudentClass as sc2', 'sc2.ID', '=', 'schedules.student_course_id')
            ->select(
                'schedules.id',
                'schedules.teacher_id',
                'schedules.start_time',
                'schedules.end_time',
                DB::raw('COALESCE(sc2.teaching_campus_id, schedules.branch_id) as branch_id'),
                'schedules.student_course_id',
                DB::raw('COALESCE(schedules.student_id, sc2.StudentID) as student_id'),
                DB::raw("COALESCE(sc2.ClassType, 'one_on_one') as class_type")
            );
        if (!empty($excludeScheduleIds)) {
            $scheduleQuery->whereNotIn('schedules.id', $excludeScheduleIds);
        }
        if ($excludeStudentId) {
            $scheduleQuery->where(function ($q) use ($excludeStudentId) {
                $q->whereNull('schedules.student_id')
                    ->orWhere('schedules.student_id', '!=', $excludeStudentId);
            });
        }
        // #1296：ClassSession 已全數取消的 scheduled 例外 row 不再佔用時段
        SubstituteScheduleService::excludeLeaveAnchors($scheduleQuery);
        if (count($teacherIds) > 1) {
            $scheduleQuery->orderBy('schedules.id');
        }
        $scheduleRows = app(StaleScheduleExceptionFilter::class)
            ->rejectStale($scheduleQuery->get(), $ymd);

        $sessions = $sessionRows->groupBy('teacher_id');
        $schedules = collect($scheduleRows)->groupBy('teacher_id');
        $guardRows = $this->guardRows($teacherIds, $ymd, $excludeScheduleIds)->groupBy('teacher_id');
        $makeups = SubstituteScheduleService::makeupOccurrencesByTeacher($teacherIds, $ymd, $excludeScheduleIds, $excludeStudentId);
        $holds = ScheduleGuardService::heldTrialsByTeacher($teacherIds, $ymd);

        $entries = [];
        foreach ($teacherIds as $id) {
            [$live, $planned] = $this->applyGuardLiveRowRules(
                $ymd, $guardRows->get($id, collect()), $sessions->get($id, []), $schedules->get($id, [])
            );
            // #3590: a substitute's makeup is added after the normal schedule precedence rules.
            foreach ($this->capacityEntries($live, $planned->concat($makeups[$id] ?? []), $holds->get($id, [])) as $entry) {
                $entries[] = ['teacher_id' => $id] + $entry;
            }
        }

        // Fetch all trial targets once, then keep overlap checks within each teacher's timetable.
        $guard = app(ScheduleGuardService::class);
        $byTeacher = collect($guard->withTrialTargets($entries))->groupBy('teacher_id');
        $result = [];
        foreach ($teacherIds as $id) {
            $result[$id] = $this->calculateCapacity($byTeacher->get($id)?->all() ?? [], $guard);
        }

        return $result;
    }

    /**
     * Read one teacher's busy slots across a closed date window in constant queries (fixes #6424 N+1).
     *
     * Each date entry returns:
     * - `has_any`: whether the teacher has any busy slot on that day (including $excludeStudentId),
     *   matching `collectTeacherBusySlots($teacherId, $date, $excludeScheduleIds) !== []`.
     * - `slots`: capacity-aware slots excluding $excludeStudentId, matching
     *   `collectTeacherBusySlotsWithCapacity($teacherId, $date, $excludeScheduleIds, $excludeStudentId)`.
     *
     * @param  int[]  $excludeScheduleIds
     * @return array<string, array{has_any: bool, slots: list<array<string, mixed>>}>
     */
    public function busySlotsWithCapacityByDateRange(
        int $teacherId,
        string $startDate,
        string $endDate,
        array $excludeScheduleIds = [],
        ?int $excludeStudentId = null,
    ): array {
        if ($teacherId <= 0) {
            return [];
        }
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();
        if ($start->gt($end)) {
            return [];
        }
        $startYmd = $start->toDateString();
        $endYmd = $end->toDateString();
        $excludeScheduleIds = array_values(array_unique(array_filter(array_map('intval', $excludeScheduleIds))));
        $excludeStudentId = $excludeStudentId && $excludeStudentId > 0 ? (int) $excludeStudentId : null;

        $dates = [];
        for ($cursor = $start->copy(); $cursor->lte($end); $cursor->addDay()) {
            $dates[] = $cursor->toDateString();
        }

        // Source 1: ClassSession across the entire window (one query; student exclusion applied in memory
        // so the same read also answers whether the teacher comes in at all on each day).
        $sessionRows = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'cs.StudentClassID', '=', 'sc.ID')
            ->leftJoin('Student as st', 'sc.StudentID', '=', 'st.id')
            ->where('sc.TeacherID', $teacherId)
            ->whereDate('cs.SessionDate', '>=', $startYmd)
            ->whereDate('cs.SessionDate', '<=', $endYmd)
            ->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses())
            ->whereNotExists(function ($sub) use ($teacherId) {
                $sub->select(DB::raw(1))
                    ->from('schedules as sub_sched')
                    ->whereColumn('sub_sched.student_course_id', 'cs.StudentClassID')
                    ->whereRaw('DATE(sub_sched.schedule_date) = DATE(cs.SessionDate)')
                    ->whereRaw('SUBSTRING(sub_sched.start_time, 1, 5) = SUBSTRING(cs.StartTime, 1, 5)')
                    ->where('sub_sched.status', 'scheduled')
                    ->whereNotNull('sub_sched.original_schedule_id')
                    ->where('sub_sched.teacher_id', '!=', $teacherId);
            })
            ->orderBy('cs.SessionDate')->orderBy('sc.ID')->orderBy('cs.id')
            ->select(
                'cs.StartTime as start_time',
                'cs.EndTime as end_time',
                'cs.id as class_session_id',
                'sc.ID as course_id',
                'sc.TeacherID as teacher_id',
                'cs.SessionDate as d',
                'st.id as joined_student_id',
                'st.CampusID as enrollment_campus_id',
                'sc.StudentID as student_id',
                'sc.ClassType as class_type',
                DB::raw(StudentClass::teachingCampusSql().' as campus_id')
            )
            ->get();
        $sessionRows = $this->keepContractTeacherSessions($sessionRows);

        // Source 2: schedules (status=scheduled) across the entire window, filtered in one batch.
        $scheduleQuery = DB::table('schedules')
            ->where('schedules.teacher_id', $teacherId)
            ->whereDate('schedules.schedule_date', '>=', $startYmd)
            ->whereDate('schedules.schedule_date', '<=', $endYmd)
            ->where('schedules.status', 'scheduled')
            ->leftJoin('StudentClass as sc2', 'sc2.ID', '=', 'schedules.student_course_id')
            ->orderBy('schedules.schedule_date')->orderBy('schedules.id')
            ->select(
                'schedules.id',
                'schedules.teacher_id',
                'schedules.schedule_date',
                'schedules.start_time',
                'schedules.end_time',
                DB::raw('COALESCE(sc2.teaching_campus_id, schedules.branch_id) as branch_id'),
                'schedules.student_course_id',
                'schedules.student_id as raw_schedule_student_id',
                DB::raw('COALESCE(schedules.student_id, sc2.StudentID) as student_id'),
                DB::raw("COALESCE(sc2.ClassType, 'one_on_one') as class_type")
            );
        if (!empty($excludeScheduleIds)) {
            $scheduleQuery->whereNotIn('schedules.id', $excludeScheduleIds);
        }
        SubstituteScheduleService::excludeLeaveAnchors($scheduleQuery);
        $rawSchedulesByYmd = $scheduleQuery->get()
            ->groupBy(fn ($r) => substr((string) $r->schedule_date, 0, 10))
            ->map(fn ($group) => $group->values()->all())
            ->all();
        $schedulesByYmd = $rawSchedulesByYmd === []
            ? []
            : app(StaleScheduleExceptionFilter::class)->rejectStaleBatch($rawSchedulesByYmd);

        $sessionsByYmd = $sessionRows->groupBy(fn ($r) => substr((string) $r->d, 0, 10));
        $guardRowsByYmd = $this->guardRowsInRange($teacherId, $startYmd, $endYmd, $excludeScheduleIds)
            ->groupBy(fn ($r) => substr((string) $r->schedule_date, 0, 10));
        $makeupsByYmd = collect(SubstituteScheduleService::makeupOccurrencesInRange($teacherId, $startYmd, $endYmd, $excludeScheduleIds))
            ->groupBy(fn ($r) => substr((string) $r->schedule_date, 0, 10));
        $holdsByYmd = ScheduleGuardService::heldTrialHolds($teacherId, null, $startYmd, $endYmd)
            ->groupBy(fn ($h) => substr((string) $h->hold_date, 0, 10));

        $hasAnyByYmd = [];
        $entries = [];
        foreach ($dates as $ymd) {
            $dayGuard = $guardRowsByYmd->get($ymd, collect());
            $daySessionsAll = $sessionsByYmd->get($ymd, collect());
            $daySchedulesAll = collect($schedulesByYmd[$ymd] ?? []);
            $dayMakeupsAll = $makeupsByYmd->get($ymd, collect());
            $dayHolds = $holdsByYmd->get($ymd, collect());

            [$liveAll, $plannedAll] = $this->applyGuardLiveRowRules($ymd, $dayGuard, $daySessionsAll, $daySchedulesAll);
            $hasAnyByYmd[$ymd] = $this->capacityEntries($liveAll, $plannedAll->concat($dayMakeupsAll), $dayHolds) !== [];

            if ($excludeStudentId !== null) {
                $daySessions = $daySessionsAll->filter(fn ($r) => (int) ($r->student_id ?? 0) !== $excludeStudentId)->values();
                $daySchedules = $daySchedulesAll->filter(
                    fn ($r) => $r->raw_schedule_student_id === null || (int) $r->raw_schedule_student_id !== $excludeStudentId
                )->values();
                $dayMakeups = $dayMakeupsAll->filter(fn ($r) => (int) ($r->student_id ?? 0) !== $excludeStudentId)->values();
                [$live, $planned] = $this->applyGuardLiveRowRules($ymd, $dayGuard, $daySessions, $daySchedules);
            } else {
                $live = $liveAll;
                $planned = $plannedAll;
                $dayMakeups = $dayMakeupsAll;
            }

            foreach ($this->capacityEntries($live, $planned->concat($dayMakeups), $dayHolds) as $entry) {
                $entries[] = ['slot_date' => $ymd] + $entry;
            }
        }

        $guard = app(ScheduleGuardService::class);
        $byDate = collect($guard->withTrialTargets($entries))->groupBy('slot_date');
        $result = [];
        foreach ($dates as $ymd) {
            $result[$ymd] = [
                'has_any' => $hasAnyByYmd[$ymd],
                'slots' => $this->calculateCapacity($byDate->get($ymd)?->all() ?? [], $guard),
            ];
        }

        return $result;
    }

    private function capacityEntries(iterable $sessionRows, iterable $scheduleRows, iterable $holds): array
    {
        // 彙整原始 slots（每個 slot = 1 位學生的 1 堂課）
        $rawSlots = [];
        foreach ($sessionRows as $row) {
            $start = $this->hhmm($row->start_time);
            $end   = $this->hhmm($row->end_time);
            if ($start === '' || $end === '') {
                continue;
            }
            $rawSlots[] = [
                'start_time' => $start,
                'end_time'   => $end,
                'campus_id'  => (int) ($row->campus_id ?? 0),
                'class_type' => (string) ($row->class_type ?: 'one_on_one'),
                'student_id' => (int) ($row->student_id ?? 0),
                'course_id' => (int) ($row->course_id ?? 0),
                'class_session_id' => (int) ($row->class_session_id ?? 0),
                'schedule_id' => 0,
                'source' => 'class_session',
                'occupancy_key' => 'class_session:' . (int) ($row->class_session_id ?? 0),
            ];
        }
        foreach ($scheduleRows as $row) {
            $start = $this->hhmm($row->start_time);
            $end   = $this->hhmm($row->end_time);
            if ($start === '' || $end === '') {
                continue;
            }
            $rawSlots[] = [
                'start_time' => $start,
                'end_time'   => $end,
                'campus_id'  => (int) ($row->branch_id ?? 0),
                'class_type' => (string) ($row->class_type ?: 'one_on_one'),
                'student_id' => (int) ($row->student_id ?? 0),
                'course_id' => (int) ($row->student_course_id ?? 0),
                'class_session_id' => 0,
                'schedule_id' => (int) ($row->id ?? 0),
                'source' => 'schedule',
                'occupancy_key' => 'schedule:' . (int) ($row->id ?? 0),
            ];
        }

        // 試聽暫留 (in-app #575): one anonymous trial seat, the same entry the write guard counts.
        foreach ($holds as $hold) {
            $rawSlots[] = [
                'start_time' => $this->hhmm($hold->start_time),
                'end_time'   => $this->hhmm($hold->end_time),
                'campus_id'  => (int) $hold->campus_id,
                'class_type' => 'trial',
                'student_id' => 0,
                'course_id' => 0,
                'class_session_id' => 0,
                'schedule_id' => 0,
                'source' => 'trial_hold',
                'occupancy_key' => 'trial_hold:' . (int) $hold->id,
            ];
        }

        return $rawSlots;
    }

    private function calculateCapacity(array $rawSlots, ScheduleGuardService $guard): array
    {
        // Unique students across overlapping rows, then remaining vs THIS row's
        // class type (#1889). Do not use another class type's remaining=0 to
        // mark a mixed 1-on-3 slot full. Do not mergeBusySlots (keep metadata).
        // #4368: classify trials with the write guard's own one-on-three rule (G-007), not capacity 1.
        $result = [];
        foreach ($rawSlots as $slot) {
            $occupants = [];
            foreach ($rawSlots as $other) {
                if ($this->overlaps($slot['start_time'], $slot['end_time'], $other['start_time'], $other['end_time'])) {
                    $studentId = (int) $other['student_id'];
                    $occupants[$studentId > 0
                        ? 'student:' . $studentId
                        : 'row:' . (string) $other['occupancy_key']] = true;
                }
            }
            $studentCount = count($occupants);
            $overlappingSources = array_values(array_filter(
                $rawSlots,
                fn (array $other): bool => $this->overlaps(
                    $slot['start_time'],
                    $slot['end_time'],
                    $other['start_time'],
                    $other['end_time']
                )
            ));
            $oneOnThree = $guard->isOneOnThreeSlot($overlappingSources, $slot);
            $capacity          = $slot['class_type'] === 'trial' && $oneOnThree ? 3 : ClassTypeCapacity::for($slot['class_type']);
            $remainingCapacity = max(0, $capacity - $studentCount);
            $result[] = [
                'start_time'         => $slot['start_time'],
                'end_time'           => $slot['end_time'],
                'campus_id'          => $slot['campus_id'],
                'class_type'         => $slot['class_type'],
                'student_count'      => $studentCount,
                'configured_capacity'=> $capacity,
                'occupied_capacity'  => $studentCount,
                'remaining_capacity' => $remainingCapacity,
                'one_on_three'       => $oneOnThree,
                // This row's own occupant, keyed like $occupants above (#4368: the picker counts them per requested span).
                'occupant_key'       => (int) $slot['student_id'] > 0 ? 'student:' . (int) $slot['student_id'] : 'row:' . $slot['occupancy_key'],
                'own_course_id'      => (int) $slot['course_id'], // internal, like the id lists below
                'course_ids'         => $this->uniquePositiveIds($overlappingSources, 'course_id'),
                'class_session_ids'  => $this->uniquePositiveIds($overlappingSources, 'class_session_id'),
                'schedule_ids'       => $this->uniquePositiveIds($overlappingSources, 'schedule_id'),
                'source_types'       => array_values(array_unique(array_map(
                    static fn (array $source): string => (string) $source['source'],
                    $overlappingSources
                ))),
            ];
        }

        return $result;
    }

    /** TD-076 flag on: the occurrence's live row (or makeup LearningRecord) names another teacher, so the contract teacher is free. */
    private function keepContractTeacherSessions(Collection $sessions): Collection
    {
        $away = SubstituteScheduleService::substitutedAwayOccurrences($sessions);

        return $sessions->reject(fn ($row) => isset($away[
            SubstituteScheduleService::occurrenceKey((int) $row->course_id, $row->d, $row->start_time)
        ]));
    }

    /** One query for planned rows and their course's Stop flag. */
    private function guardRows(array $teacherIds, string $ymd, array $excludeScheduleIds): Collection
    {
        $rowsQuery = DB::table('schedules')
            ->leftJoin('StudentClass as sc_stop', 'sc_stop.ID', '=', 'schedules.student_course_id')
            ->whereIn('schedules.teacher_id', $teacherIds)
            ->whereDate('schedules.schedule_date', $ymd)
            ->where('schedules.student_course_id', '>', 0);
        if (!empty($excludeScheduleIds)) {
            $rowsQuery->whereNotIn('schedules.id', $excludeScheduleIds);
        }

        return $rowsQuery->get(['schedules.id', 'schedules.teacher_id', 'schedules.student_course_id', 'schedules.start_time', 'schedules.status', 'sc_stop.Stop']);
    }

    /** One query for planned rows and their course's Stop flag across a closed date window. */
    private function guardRowsInRange(int $teacherId, string $startYmd, string $endYmd, array $excludeScheduleIds): Collection
    {
        $rowsQuery = DB::table('schedules')
            ->leftJoin('StudentClass as sc_stop', 'sc_stop.ID', '=', 'schedules.student_course_id')
            ->where('schedules.teacher_id', $teacherId)
            ->whereDate('schedules.schedule_date', '>=', $startYmd)
            ->whereDate('schedules.schedule_date', '<=', $endYmd)
            ->where('schedules.student_course_id', '>', 0);
        if (!empty($excludeScheduleIds)) {
            $rowsQuery->whereNotIn('schedules.id', $excludeScheduleIds);
        }

        return $rowsQuery->get(['schedules.id', 'schedules.teacher_id', 'schedules.schedule_date', 'schedules.student_course_id', 'schedules.start_time', 'schedules.status', 'sc_stop.Stop']);
    }

    /**
     * 與 ScheduleGuardService::buildTeacherDateOccupancyEntries 相同的「活課」規則（F8：三個入口算法一致）：
     * 同課程當日有 leave/rescheduled 的 schedules row → 該課程 ClassSession 視為空出；
     * 課程當日已有 ClassSession → 忽略其 schedules(scheduled) 覆寫 row。
     *
     * @param  Collection  $rows  Only rows for this teacher
     * @param  iterable<object>  $sessionRows  需含 course_id
     * @param  iterable<object>  $scheduleRows  需含 student_course_id
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection}
     */
    private function applyGuardLiveRowRules(string $ymd, Collection $rows, iterable $sessionRows, iterable $scheduleRows): array
    {
        $stopped = $rows->where('Stop', 1)->pluck('student_course_id')->flip()->all();
        $freed = SubstituteScheduleService::freedOccurrences($rows, $ymd);

        // Planned (schedules) rows of stopped courses never occupy a slot, same as their sessions.

        $sessions = collect($sessionRows)
            ->reject(fn ($r) => isset($freed[SubstituteScheduleService::occurrenceKey((int) $r->course_id, $ymd, $r->start_time)]))
            ->values();
        $sessionCourses = array_flip($sessions->pluck('course_id')->map(fn ($v) => (int) $v)->all());
        $schedules = collect($scheduleRows)->reject(function ($r) use ($freed, $sessionCourses, $stopped, $ymd) {
            $cid = (int) ($r->student_course_id ?? 0);

            return $cid > 0 && (isset($stopped[$cid]) || isset($freed[SubstituteScheduleService::occurrenceKey($cid, $ymd, $r->start_time)]) || isset($sessionCourses[$cid]));
        })->values();

        return [$sessions, $schedules];
    }

    /**
     * Return distinct positive identifiers for internal capacity diagnostics.
     * These identifiers are logged only; the public availability response
     * remains deliberately free of course/session details.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return int[]
     */
    private function uniquePositiveIds(array $rows, string $key): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row[$key] ?? 0);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        $ids = array_keys($ids);
        sort($ids, SORT_NUMERIC);

        return array_map('intval', $ids);
    }

    /**
     * 跨分校衝堂檢查：若老師在該時段於任一分校已有課，回 conflicts 陣列。
     *
     * 回應只含 campus_id 與時段，不含學生/科目/教室明細。
     *
     * @param  int[]  $excludeScheduleIds
     * @param  int|null  $excludeStudentId
     * @return array<int, array{start_time:string,end_time:string,campus_id:int}>
     */
    public function detectCrossCampusConflict(
        int $teacherId,
        string $date,
        string $start,
        string $end,
        array $excludeScheduleIds = [],
        ?int $excludeStudentId = null
    ): array {
        $start = $this->hhmm($start);
        $end = $this->hhmm($end);
        if ($start === '' || $end === '') {
            return [];
        }
        $busy = $this->collectTeacherBusySlots($teacherId, $date, $excludeScheduleIds, $excludeStudentId);
        $conflicts = [];
        foreach ($busy as $slot) {
            if ($this->overlaps($start, $end, $slot['start_time'], $slot['end_time'])) {
                $conflicts[] = [
                    'start_time' => $slot['start_time'],
                    'end_time' => $slot['end_time'],
                    'campus_id' => (int) $slot['campus_id'],
                ];
            }
        }

        return $conflicts;
    }

    /**
     * 判定老師是否綁定於任何一個給定的分校（operator 的 managed_campus_ids 聯集）。
     *
     * @param  int[]  $managedCampusIds
     */
    public function teacherBoundToAny(int $teacherId, array $managedCampusIds): bool
    {
        if ($teacherId <= 0) {
            return false;
        }
        // super_admin 情境 managedCampusIds 可能為空 → 視為通過
        if (empty($managedCampusIds)) {
            return UserCampus::where('UserID', $teacherId)->exists();
        }

        return UserCampus::where('UserID', $teacherId)
            ->whereIn('CampusID', $managedCampusIds)
            ->exists();
    }

    /**
     * In-app #441: a schedules row owned by an id that is not a teacher of a campus the caller manages makes the lesson vanish from
     * every teacher's workbench while directors still see it (a course id was once stored as the teacher). Same rule as the single
     * and batch substitute endpoints (teacherBoundToAny); the contract teacher is always accepted (ownership unchanged).
     * Returns a 422 body, or null when the teacher may be written.
     *
     * @param  int[]  $managedCampusIds  caller's campuses; empty = super_admin (any campus binding)
     * @return array{message: string, code: string}|null
     */
    public function assignableTeacherRefusal(int $teacherId, int $contractTeacherId, array $managedCampusIds): ?array
    {
        if ($teacherId <= 0 || $teacherId === $contractTeacherId || $this->teacherBoundToAny($teacherId, $managedCampusIds)) {
            return null;
        }

        return ['message' => '所選老師不是您管理分校的老師，不能指派這堂課。沒有變更任何資料。', 'code' => 'teacher_not_assignable'];
    }

    /**
     * 代課成功後建立家長站內通知（Type=substitute）。
     *
     * 會存：學生、科目、時段、原老師、代課老師、原因。
     * PRD FR-010：與代課同一交易；FR-011：Undo 時將 ResolvedAt 標記以 voided 之。
     */
    public function createParentNotification(array $payload): ?Notification
    {
        try {
            $campusId = (int) ($payload['campus_id'] ?? 0);
            if ($campusId <= 0) {
                return null;
            }
            $session = $payload['session'] ?? null;
            $classSessionId = (int) ($payload['class_session_id'] ?? ($session->id ?? 0));
            $studentName = (string) ($payload['student_name'] ?? '');
            $subject = (string) ($payload['subject'] ?? '課程');
            $dateLabel = (string) ($payload['session_date'] ?? '');
            $startTime = (string) ($payload['start_time'] ?? '');
            $endTime = (string) ($payload['end_time'] ?? '');
            $oldName = (string) ($payload['old_teacher_name'] ?? '');
            $newName = (string) ($payload['new_teacher_name'] ?? '');

            // PRD f0cce4d5 FR-006：合併代課+換時使用「課程異動通知」措辭
            $operationType = (string) ($payload['operation_type'] ?? 'substitute');
            $origDate = (string) ($payload['original_session_date'] ?? '');
            $origStart = (string) ($payload['original_start_time'] ?? '');
            $origEnd = (string) ($payload['original_end_time'] ?? '');
            $isCombined = $operationType === 'substitute_with_reschedule'
                && $origDate !== '' && $origStart !== '' && $origEnd !== ''
                && ($origDate !== $dateLabel || $origStart !== $startTime || $origEnd !== $endTime);

            if ($isCombined) {
                $title = sprintf(
                    '%s %s 課程異動通知',
                    $studentName !== '' ? $studentName : '學生',
                    $subject !== '' ? $subject : '課程'
                );
                $body = sprintf(
                    '原定 %s %s~%s 的課程已調整至 %s %s~%s，由 %s 代課。',
                    $origDate,
                    $origStart,
                    $origEnd,
                    $dateLabel,
                    $startTime,
                    $endTime,
                    $newName !== '' ? $newName : '未指派'
                );
            } else {
                $title = sprintf('%s %s 代課通知', $studentName !== '' ? $studentName : '學生', $subject !== '' ? $subject : '課程');
                $body = sprintf(
                    '%s %s~%s 原老師 %s 由 %s 代課。',
                    $dateLabel,
                    $startTime,
                    $endTime,
                    $oldName !== '' ? $oldName : '—',
                    $newName !== '' ? $newName : '未指派'
                );
            }

            $payloadData = [
                'student_id' => $payload['student_id'] ?? null,
                'student_class_id' => $payload['student_class_id'] ?? null,
                'student_name' => $studentName,
                'subject' => $subject,
                'session_date' => $dateLabel,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'old_teacher_id' => $payload['old_teacher_id'] ?? null,
                'old_teacher_name' => $oldName,
                'new_teacher_id' => $payload['new_teacher_id'] ?? null,
                'new_teacher_name' => $newName,
                'reason' => $payload['reason'] ?? null,
                'cross_campus' => (bool) ($payload['cross_campus'] ?? false),
                'operator_id' => $payload['operator_id'] ?? null,
                // PRD f0cce4d5：保留原始時間以供 Undo 還原 ClassSession.{SessionDate,StartTime,EndTime}
                'operation_type' => $isCombined ? 'substitute_with_reschedule' : 'substitute',
                'original_session_date' => $origDate ?: $dateLabel,
                'original_start_time' => $origStart ?: $startTime,
                'original_end_time' => $origEnd ?: $endTime,
                'created_at_ms' => (int) round(microtime(true) * 1000),
                'substitution_revision' => (string) \Illuminate\Support\Str::uuid(),
                'substituted_at' => now()->toISOString(),
                'substitution_context' => $payload['substitution_context'] ?? null,
                // The notification API serializes Payload. Use opaque values of the same length even for empty slots.
                'original_slot_context' => $payload['original_slot_context'] ?? bin2hex(random_bytes(32)),
            ];

            // FR-010 / 冪等：同一堂次若已有未撤銷的 substitute 通知，更新 Title/Body/Payload 以反映最新狀態。
            $sourceKey = 'substitute:'.$classSessionId;
            $existing = Notification::where('SourceKey', $sourceKey)->first();
            if ($existing) {
                return $this->refreshParentNotification($existing, $title, $body, $payloadData);
            }

            $attributes = [
                'CampusID' => $campusId,
                'Type' => 'substitute',
                'Severity' => 'low',
                'Title' => mb_substr($title, 0, 120, 'UTF-8'),
                'Body' => mb_substr($body, 0, 400, 'UTF-8'),
                'SourceType' => 'ClassSession',
                'SourceID' => $classSessionId > 0 ? $classSessionId : null,
                'SourceKey' => $sourceKey,
                'Payload' => $payloadData,
                'OccurredAt' => now(),
            ];

            try {
                return Notification::create($attributes);
            } catch (QueryException $e) {
                $driverCode = (int) ($e->errorInfo[1] ?? 0);
                $isSourceKeyRace = $driverCode === 1062
                    && stripos($e->getMessage(), 'notifications_sourcekey_unique') !== false;
                if (!$isSourceKeyRace) {
                    throw $e;
                }

                // The initial SELECT may have missed a concurrent committed row. A
                // locking read is a current read under MySQL REPEATABLE READ and
                // recovers the winner without hiding unrelated database failures.
                $existing = Notification::query()->where('SourceKey', $sourceKey)
                    ->lockForUpdate()
                    ->first();
                if (!$existing) {
                    throw $e;
                }

                Log::notice('substitute_notification_source_key_race_recovered', [
                    'campus_id' => $campusId,
                    'source_key_sha256' => hash('sha256', $sourceKey),
                ]);

                return $this->refreshParentNotification($existing, $title, $body, $payloadData);
            }
        } catch (\Throwable $e) {
            // 通知失敗仍算代課失敗（FR-010 要求同一交易），由呼叫端 catch 回滾。
            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $payloadData
     */
    private function refreshParentNotification(Notification $notification, string $title, string $body, array $payloadData): Notification
    {
        $notification->setAttribute('Title', mb_substr($title, 0, 120, 'UTF-8'));
        $notification->setAttribute('Body', mb_substr($body, 0, 400, 'UTF-8'));
        // The row belongs to the lesson, but a void and its deadline belong to only one assignment.
        $payload = $notification->getAttribute('Payload');
        $merged = is_array($payload) ? $payload : [];
        // A second substitution must not adopt a trial booked while the original teacher was free.
        if (!$notification->ResolvedAt && ($merged['original_slot_context'] ?? null) !== $payloadData['original_slot_context']) {
            $payloadData['original_slot_context'] = bin2hex(random_bytes(32));
        }
        unset($merged['voided'], $merged['voided_by'], $merged['voided_at_ms']);
        foreach ($payloadData as $k => $v) {
            $merged[$k] = $v;
        }
        $notification->setAttribute('Payload', $merged);
        $notification->setAttribute('ResolvedAt', null);
        $notification->save();

        return $notification;
    }

    /**
     * 撤銷一筆代課的家長通知：設 ResolvedAt，並於 Payload 寫入 voided 旗標。
     */
    public function voidParentNotificationForSession(int $classSessionId, int $operatorId): int
    {
        if ($classSessionId <= 0) {
            return 0;
        }
        $rows = Notification::where('Type', 'substitute')
            ->where('SourceType', 'ClassSession')
            ->where('SourceID', $classSessionId)
            ->whereNull('ResolvedAt')
            ->get();
        $count = 0;
        foreach ($rows as $row) {
            $payload = is_array($row->Payload) ? $row->Payload : [];
            $payload['voided'] = true;
            $payload['voided_by'] = $operatorId;
            $payload['voided_at_ms'] = (int) round(microtime(true) * 1000);
            $row->Payload = $payload;
            $row->ResolvedAt = now();
            $row->save();
            $count++;
        }

        return $count;
    }

    /**
     * @param  array<int, array{start_time:string,end_time:string,campus_id:int,source:string}>  $slots
     * @return array<int, array{start_time:string,end_time:string,campus_id:int,source:string}>
     */
    private function mergeBusySlots(array $slots): array
    {
        $key = static fn (array $s): string => $s['campus_id'].'|'.$s['start_time'].'|'.$s['end_time'];
        $seen = [];
        $out = [];
        foreach ($slots as $s) {
            $k = $key($s);
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $s;
        }
        usort($out, static fn ($a, $b) => strcmp($a['start_time'], $b['start_time']));

        return $out;
    }

    private function hhmm($value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof \Carbon\CarbonInterface) {
            return $value->format('H:i');
        }
        $s = trim((string) $value);
        if ($s === '') {
            return '';
        }
        if (preg_match('/(\d{1,2}):(\d{2})(?::\d{2})?/', $s, $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return $s;
    }

    private function overlaps(string $aStart, string $aEnd, string $bStart, string $bEnd): bool
    {
        if ($aStart === '' || $aEnd === '' || $bStart === '' || $bEnd === '') {
            return false;
        }

        return $aStart < $bEnd && $bStart < $aEnd;
    }
}
