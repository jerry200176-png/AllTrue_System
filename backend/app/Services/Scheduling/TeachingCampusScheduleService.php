<?php

namespace App\Services\Scheduling;

use App\Models\StudentClass;
use App\Services\ScheduleGuardService;
use App\Services\StaleScheduleExceptionFilter;
use App\Services\SubstituteScheduleService;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

final class TeachingCampusScheduleService
{
    public function __construct(
        private ScheduleGuardService $guard,
        private StaleScheduleExceptionFilter $exceptions
    ) {}

    /** Called inside the course edit transaction after its final timetable is known. */
    public function moveUpcomingLessons(StudentClass $course): void
    {
        $now = Carbon::now();
        $campusId = $course->teachingCampusId();
        $courseId = (int) $course->getKey();
        $schedules = DB::table('schedules')->where('student_course_id', $courseId);
        $this->upcoming($schedules, 'schedule_date', 'start_time', $now);
        (clone $schedules)->whereIn('status', ['scheduled', 'rescheduled', 'leave'])
            ->update(['branch_id' => $campusId]);

        $sessions = DB::table('ClassSession')->where('StudentClassID', $courseId)->where('Status', 'scheduled');
        $this->upcoming($sessions, 'SessionDate', 'StartTime', $now);
        $rows = $sessions->get(['SessionDate as date', 'StartTime as start_time', 'EndTime as end_time']);
        $extras = $schedules->where('status', 'scheduled')
            ->get(['student_course_id', 'schedule_date', 'start_time', 'end_time', 'teacher_id'])
            ->groupBy('schedule_date')->all();
        foreach ($this->exceptions->rejectStaleBatch($extras) as $day => $live) {
            foreach ($live as $row) {
                $row->date = $day;
                $rows->push($row);
            }
        }

        $occurrences = $rows->map(fn ($row) => [
            'course_id' => $courseId, 'date' => $row->date, 'start_time' => $row->start_time,
            'contract_teacher_id' => (int) (($row->teacher_id ?? null) ?: $course->TeacherID),
        ]);
        $teachers = SubstituteScheduleService::teachersForOccurrences($occurrences);
        $byTeacher = [];
        foreach ($rows as $row) {
            $key = SubstituteScheduleService::occurrenceKey($courseId, $row->date, $row->start_time);
            $teacher = $teachers[$key] ?? (int) $course->TeacherID;
            $byTeacher[$teacher][$key.'|'.$row->end_time] = [
                'date' => $row->date, 'start_time' => $row->start_time, 'end_time' => $row->end_time,
            ];
        }
        foreach ($byTeacher as $teacherId => $slots) {
            if ($refusal = TeachingCampus::teacherRefusal($teacherId, $campusId)) {
                throw new HttpResponseException(response()->json([
                    'code' => 'teaching_campus_teacher_not_bound', 'message' => $refusal,
                    'errors' => ['teacher_id' => [$refusal]],
                ], 422));
            }
            $conflicts = $this->guard->validateOccurrences([
                'branch_id' => $campusId, 'teacher_id' => $teacherId,
                'class_type' => $course->ClassType, 'trial_target_class_type' => $course->trial_target_class_type,
                'room_id' => $course->room_id, 'exclude_course_id' => $courseId,
                'exclude_student_id' => (int) $course->StudentID,
            ], $slots, true);
            if ($conflicts) {
                throw new HttpResponseException(response()->json([
                    'code' => 'teacher_schedule_conflict', 'message' => $conflicts[0]['message'],
                    'conflicts' => $conflicts, 'suggested_actions' => $conflicts[0]['suggested_actions'] ?? [],
                ], 409));
            }
        }
    }

    private function upcoming(Builder $query, string $date, string $start, Carbon $now): void
    {
        $today = $now->toDateString();
        $query->where(fn ($q) => $q->where($date, '>', $today)
            ->orWhere(fn ($q) => $q->where($date, $today)->where($start, '>=', $now->toTimeString())));
    }
}
