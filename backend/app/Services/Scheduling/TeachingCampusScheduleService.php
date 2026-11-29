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

    /** Discover the participating teachers before opening the write transaction's RR snapshot. */
    public function teacherIdsForTransfer(StudentClass $course, array $patch): array
    {
        $today = Carbon::today()->toDateString();
        $scheduled = DB::table('schedules')->where('student_course_id', $course->getKey())
            ->where('status', 'scheduled')->where('schedule_date', '>=', $today)->distinct()->pluck('teacher_id');
        $recorded = DB::table('LearningRecord as lr')->join('ClassSession as cs', 'cs.id', '=', 'lr.ClassSessionID')
            ->where('cs.StudentClassID', $course->getKey())->where('cs.SessionDate', '>=', $today)
            ->whereNull('lr.VoidedAt')->distinct()->pluck('lr.TeacherID');

        return $scheduled->merge($recorded)->push($course->TeacherID, $patch['TeacherID'] ?? null)
            ->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->sort()->values()->all();
    }

    /** Called inside the course edit transaction after its final timetable is known. */
    public function validateUpcomingLessons(StudentClass $course, array $reservedTeachers, bool $campusChanged, bool $contractTeacherChanged = false): void
    {
        $now = Carbon::now();
        $campusId = $course->teachingCampusId();
        $courseId = (int) $course->getKey();
        $schedules = DB::table('schedules')->where('student_course_id', $courseId);
        $this->upcoming($schedules, 'schedule_date', 'start_time', $now);
        if ($campusChanged) {
            (clone $schedules)->whereIn('status', ['scheduled', 'rescheduled', 'leave'])
                ->update(['branch_id' => $campusId]);
        }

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
        if ($campusChanged && array_diff(array_keys($byTeacher), $reservedTeachers)) {
            throw new HttpResponseException(response()->json([
                'code' => 'course_schedule_changed', 'message' => '課程的授課老師剛剛有異動，請重新整理後再試。',
            ], 409));
        }
        if ($contractTeacherChanged && StudentClass::whereKey($courseId)->holdsTemplateSeat()->exists()) {
            $coveredBySubstitute = [];
            foreach ($byTeacher as $assigned => $lessons) {
                if ((int) $assigned !== (int) $course->TeacherID) {
                    foreach ($lessons as $lesson) {
                        $coveredBySubstitute[substr($lesson['start_time'], 0, 5)][$lesson['date']] = true;
                    }
                }
            }
            $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($course);
            $this->refuseConflicts($this->guard->validateRecurringCourse([
                'branch_id' => $campusId, 'teacher_id' => (int) $course->TeacherID, 'class_type' => $course->ClassType,
                'room_id' => $course->room_id, 'trial_target_class_type' => $course->trial_target_class_type,
                'exclude_student_class_id' => $courseId, 'exclude_student_id' => (int) $course->StudentID,
                'start_date' => ContractSessionSchedule::normalizeDateString($course->StartDate),
                'end_date' => $course->ScheduleMode === 'date' ? ContractSessionSchedule::normalizeDateString($course->EndDate) : null,
                'slots' => ContractSessionSchedule::recurringSlotsFor($slots, $course),
            ], $coveredBySubstitute));
        }
        foreach ($byTeacher as $teacherId => $slots) {
            if ($contractTeacherChanged && (int) $teacherId !== (int) $course->TeacherID) {
                continue;
            }
            if ($campusChanged && ($refusal = TeachingCampus::teacherRefusal($teacherId, $campusId))) {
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
            ], $slots, true, true);
            if (!$campusChanged && !$contractTeacherChanged) {
                $conflicts = array_values(array_filter($conflicts, fn ($conflict) => $conflict['type'] === 'room_capacity'));
            }
            $this->refuseConflicts($conflicts);
        }
    }

    private function refuseConflicts(array $conflicts): void
    {
        if ($conflicts) {
            throw new HttpResponseException(response()->json([
                'code' => 'teacher_schedule_conflict', 'message' => $conflicts[0]['message'],
                'conflicts' => $conflicts, 'suggested_actions' => $conflicts[0]['suggested_actions'] ?? [],
            ], 409));
        }
    }

    private function upcoming(Builder $query, string $date, string $start, Carbon $now): void
    {
        $today = $now->toDateString();
        $query->where(fn ($q) => $q->where($date, '>', $today)
            ->orWhere(fn ($q) => $q->where($date, $today)->where($start, '>=', $now->toTimeString())));
    }
}
