<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\Schedule;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Director home has no reason to materialize a lesson, an evaluation or a charge (#5177). */
final class DirectorTodaySessions
{
    public function __construct(
        private ClassSessionIndexReadService $index,
        private ClassSessionMaterializationService $availability,
    ) {
    }

    /** @param list<int> $campuses
     *  @return list<array<string,mixed>>
     */
    public function read(int $branch, Carbon $today, string $role, array $campuses): array
    {
        $date = $today->toDateString();
        // Do not forward course-detail filters: they would include the billing campus.
        $scope = Request::create('/', 'GET', [
            'branch_id' => $branch, 'start' => $date, 'end' => $date,
            // Even hidden cancellation placeholders occupy their slot. None are returned.
            'include_internal_placeholder' => true,
        ]);
        $scope->attributes->set('auth_role', $role);
        $scope->attributes->set('auth_campus_ids', $campuses);
        $rows = $this->index->buildQuery($scope)->orderBy('cs.id')->limit(15001)->get();
        abort_if($rows->count() > 15000, 413, 'Today exceeds the session read limit');

        $result = $occupied = [];
        foreach ($rows as $row) {
            $item = $this->index->transformRow($row, $role === 'super_admin' ? [] : $campuses);
            $course = $item->student_class_id;
            $occupied[SubstituteScheduleService::occurrenceKey($course, $date, $item->start_time)] = true;
            $status = strtolower($item->status);
            if (in_array($status, ['cancelled', 'voided'], true)) {
                continue;
            }
            $result[] = [
                'id' => $item->id, 'student_class_id' => $course,
                'student_name' => $item->student_name, 'teacher_name' => $item->teacher_name,
                'subject_name' => $item->subject_name, 'start_time' => $item->start_time,
                'end_time' => $item->end_time, 'status' => $status,
            ];
        }

        $dated = [];
        $slots = $this->exceptions($branch, $date, $occupied, $dated);
        $weekly = $this->contracts($branch)
            ->where('sc.ScheduleMode', 'count')->where('sc.SessionCount', '>', 0)
            // A reservation moved to a different date still occupies a purchased lesson.
            ->where('sc.SessionCount', '>', fn ($q) => $q->from('ClassSession as held')
                ->selectRaw('COUNT(*)')->whereColumn('held.StudentClassID', 'sc.ID')
                ->whereNotIn('held.Status', SessionStatus::futureReservationExclusionStatuses()))
            ->where(fn ($q) => $q->whereNull('sc.PackageID')->orWhere('sc.PackageID', '<=', 0))
            ->where(fn ($q) => $q->whereNull('sc.scheduling_policy')->orWhere('sc.scheduling_policy', '!=', 'manual_occurrence'))
            ->where('sc.StartDate', '<=', $date)
            ->where(fn ($q) => $q->whereNull('sc.EndDate')->orWhere('sc.EndDate', '>=', $date))
            ->where(function ($q) use ($today) {
                foreach (['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'] as $day) {
                    $q->orWhere("sc.{$day}", $today->dayOfWeekIso);
                }
            })->orderBy('sc.ID')->pluck('sc.ID')->map(fn ($id) => (int) $id)->all();

        $result = array_merge($result, $this->previews($branch, $date, $slots, $weekly, $dated));
        usort($result, fn ($a, $b) => [$a['start_time'], $a['student_class_id']] <=> [$b['start_time'], $b['student_class_id']]);
        return $result;
    }

    private function contracts(int $branch): \Illuminate\Database\Query\Builder
    {
        $campus = TeachingCampus::listCampusSql('r.campus_id', 's.CampusID');
        return DB::table('StudentClass as sc')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->leftJoin('rooms as r', 'r.id', '=', 'sc.room_id')
            ->whereRaw("COALESCE(sc.teaching_campus_id, {$campus}) = ?", [$branch])
            ->where(fn ($q) => $q->whereNull('sc.Stop')->orWhere('sc.Stop', 0));
    }

    /** A dated change takes precedence over recurrence, including a cancellation or a move off this day. */
    private function exceptions(int $branch, string $date, array $occupied, array &$dated): array
    {
        $changes = $this->contracts($branch)
            ->join('schedules as d', 'd.student_course_id', '=', 'sc.ID')
            ->leftJoin('schedules as a', 'a.id', '=', 'd.original_schedule_id')
            ->where('d.schedule_date', $date)->where('d.branch_id', $branch)
            ->whereColumn('d.student_id', 'sc.StudentID')
            ->where('d.status', '!=', Schedule::STATUS_SUPERSEDED)
            ->where(fn ($q) => $q->whereNull('d.type')->orWhere('d.type', '!=', 'extra'))
            ->orderByDesc('d.id')
            ->get(['d.status', 'd.start_time', 'd.end_time', 'd.original_schedule_id',
                'a.schedule_date as anchor_date', 'sc.ID as student_class_id']);
        $slots = [];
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
        return $slots;
    }

    private function previews(int $branch, string $date, array $slots, array $weekly, array $dated): array
    {
        $ids = array_unique(array_merge($weekly, array_column($slots, 'student_class_id')));
        if (!$ids) {
            return [];
        }
        $courses = $this->contracts($branch)->whereIn('sc.ID', $ids)
            ->leftJoin('Subject as sub', 'sub.id', '=', 'sc.SubjectID')
            ->get(['sc.*', 's.name as student_name', 'sub.Subject_Name as subject_name'])
            ->map(fn ($row) => (new StudentClass())->newFromBuilder((array) $row))->keyBy('ID');
        $counted = $courses->filter(fn ($course) => $course->ScheduleMode === 'count'
            && (int) $course->SessionCount > 0 && (int) $course->PackageID <= 0);
        $history = $counted->isNotEmpty() ? ClassSession::whereIn('StudentClassID', $counted->keys())
            ->get(['StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'IsContractException'])
            ->groupBy('StudentClassID') : collect();
        foreach ($weekly as $id) {
            if (!$counted->has($id)) {
                continue;
            }
            $plan = ContractSessionSchedule::previewMissingSessions($courses[$id], $history->get($id, collect()));
            foreach ($plan as $session) {
                if ($session['SessionDate'] === $date) {
                    $key = SubstituteScheduleService::occurrenceKey($id, $date, $session['StartTime']);
                    if (isset($dated[$key])) {
                        continue;
                    }
                    $slots[$key] = [
                        'student_class_id' => $id, 'start_time' => $session['StartTime'], 'end_time' => $session['EndTime'],
                    ];
                }
            }
        }
        if (!$slots) {
            return [];
        }
        $diagnostics = SessionDeductionService::batchExpectedUsedSessionDiagnostics(array_unique(array_column($slots, 'student_class_id')));
        $busy = $this->otherBookings($date, $courses->pluck('StudentID')->unique()->all());
        $visible = $accepted = $remaining = [];
        // Dated bookings precede template gaps. A purchased lesson can fund at most one preview.
        foreach ($counted as $id => $course) {
            $held = $history->get($id, collect())->whereNotIn('Status', SessionStatus::futureReservationExclusionStatuses())->count();
            $remaining[$id] = (int) $course->SessionCount - max($held, (int) ($diagnostics[$id]['expected_used'] ?? 0));
        }
        foreach ($slots as $slot) {
            $id = (int) $slot['student_class_id'];
            $course = $courses->get($id);
            if (!$course || ($remaining[$id] ?? 1) <= 0
                || ClassSessionIndexProjectionService::isCountContractCapped($diagnostics[$id] ?? null)) {
                continue;
            }
            foreach ($accepted[$course->StudentID] ?? [] as [$prior, $priorSlot]) {
                if ((int) $prior->ID !== $id
                    && strtolower(trim((string) $course->ClassType)) !== 'trial'
                    && strtolower(trim((string) $prior->ClassType)) !== 'trial'
                    && !((int) $course->PackageID > 0 && (int) $course->PackageID === (int) $prior->PackageID)
                    && self::overlaps($slot, $priorSlot['start_time'], $priorSlot['end_time'])) {
                    continue 2;
                }
            }
            foreach ($busy[$course->StudentID] ?? [] as $row) {
                if ((int) $row->course_id !== $id && self::overlaps($slot, $row->start_time, $row->end_time)) {
                    if ($this->availability->findStudentSlotConflict($course, $date, $slot['start_time'], $slot['end_time'])) {
                        continue 2;
                    }
                    break;
                }
            }
            if (isset($remaining[$id])) {
                $remaining[$id]--;
            }
            $accepted[$course->StudentID][] = [$course, $slot];
            $visible[] = $slot + ['teacher_id' => (int) $course->TeacherID,
                'student_name' => $course->getAttribute('student_name'), 'subject_name' => $course->getAttribute('subject_name')];
        }
        if (!$visible) {
            return [];
        }
        $slots = $visible;
        $teachers = SubstituteScheduleService::teachersForOccurrences(array_map(fn ($slot) => [
            'course_id' => (int) $slot['student_class_id'], 'date' => $date, 'start_time' => $slot['start_time'],
            'contract_teacher_id' => (int) $slot['teacher_id'],
        ], $slots));
        $names = DB::table('User')->whereIn('id', array_unique($teachers))->pluck('Name', 'id');
        return array_map(function ($slot) use ($date, $teachers, $names) {
            $id = (int) $slot['student_class_id'];
            $key = SubstituteScheduleService::occurrenceKey($id, $date, $slot['start_time']);
            return [
                'id' => null, 'student_class_id' => $id, 'student_name' => $slot['student_name'],
                'teacher_name' => $names[$teachers[$key]] ?? '', 'subject_name' => $slot['subject_name'],
                'start_time' => substr($slot['start_time'], 0, 5), 'end_time' => substr($slot['end_time'], 0, 5),
                'status' => 'projected',
            ];
        }, $slots);
    }

    private static function overlaps(array $slot, ?string $start, ?string $end): bool
    {
        return substr((string) $start, 0, 5) < substr($slot['end_time'], 0, 5)
            && substr((string) $end, 0, 5) > substr($slot['start_time'], 0, 5);
    }

    /** Batch pre-filter only. Defer overlaps to the same trial, package and campus rules as booking. */
    private function otherBookings(string $date, array $students): array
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
}
