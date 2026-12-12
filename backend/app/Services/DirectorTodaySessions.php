<?php

namespace App\Services;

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
        private ClassSessionIndexProjectionService $projection,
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

        $result = $occupied = $represented = [];
        foreach ($rows as $row) {
            $item = $this->index->transformRow($row, $role === 'super_admin' ? [] : $campuses);
            $course = $item->student_class_id;
            $represented[$course] = true;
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

        $slots = $this->exceptions($branch, $date, $occupied, $represented);
        $ids = $this->contracts($branch)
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
            })->pluck('sc.ID')->map(fn ($id) => (int) $id)->diff(array_keys($represented))->values()->all();

        // The same course/day projection as the calendar. Never infer a second slot from a weekly
        // template if a dated decision already describes this course today.
        foreach ($this->projection->buildProjectedByClassForIndex($scope, [], $date, $date, $ids, true) as $projected) {
            foreach ($projected as $slot) {
                if ($slot['session_date'] === $date) {
                    $slots[] = $slot;
                }
            }
        }
        $result = array_merge($result, $this->previews($date, $slots));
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
    private function exceptions(int $branch, string $date, array $occupied, array &$represented): array
    {
        $changes = $this->contracts($branch)
            ->join('schedules as d', 'd.student_course_id', '=', 'sc.ID')
            ->leftJoin('schedules as a', 'a.id', '=', 'd.original_schedule_id')
            ->leftJoin('Subject as sub', 'sub.id', '=', 'sc.SubjectID')
            ->where('d.schedule_date', $date)
            ->where(fn ($q) => $q->whereNull('d.type')->orWhere('d.type', '!=', 'extra'))
            ->orderByDesc('d.id')
            ->get(['d.status', 'd.start_time', 'd.end_time', 'd.original_schedule_id', 'a.schedule_date as anchor_date',
                'sc.ID as student_class_id', 'sc.TeacherID as teacher_id', 's.name as student_name',
                'sub.Subject_Name as subject_name', 'd.student_id', 'sc.StudentID as owner_id']);
        $slots = [];
        foreach ($changes as $change) {
            $id = (int) $change->student_class_id;
            $represented[$id] = true;
            if ($change->status !== 'scheduled' || !$change->start_time || !$change->end_time
                || (int) $change->student_id !== (int) $change->owner_id
                || ($change->original_schedule_id && $change->anchor_date !== $date)) {
                continue;
            }
            $key = SubstituteScheduleService::occurrenceKey($id, $date, $change->start_time);
            if (!isset($occupied[$key])) {
                $slots[$key] ??= (array) $change;
            }
        }
        $diagnostics = SessionDeductionService::batchExpectedUsedSessionDiagnostics(array_unique(array_column($slots, 'student_class_id')));
        return array_values(array_filter($slots, fn ($slot) =>
            !ClassSessionIndexProjectionService::isCountContractCapped($diagnostics[$slot['student_class_id']] ?? null)));
    }

    private function previews(string $date, array $slots): array
    {
        if (!$slots) {
            return [];
        }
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
}
