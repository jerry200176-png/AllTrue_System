<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ScheduleGuardService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Regression test for Sentry #6350: validateRecurringCourse must not N+1 query schedules across slots/room teachers/campuses. */
class ScheduleGuardRecurringQueryCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_validate_recurring_course_batches_schedules_queries_and_preserves_conflicts(): void
    {
        $primaryTeacher = $this->createTeacher('primary-n1@example.com');
        $otherTeachers = [
            $this->createTeacher('room-t1@example.com'),
            $this->createTeacher('room-t2@example.com'),
            $this->createTeacher('room-t3@example.com'),
        ];

        foreach ([1, 2, 3] as $campusId) {
            UserCampus::create(['CampusID' => $campusId, 'UserID' => $primaryTeacher, 'Admin' => 0, 'Approved' => 1]);
        }

        $roomId = (int) DB::table('rooms')->insertGetId([
            'campus_id' => 1,
            'name' => '測試教室A',
            'capacity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $nextMonday = Carbon::today()->next('Monday')->addWeek();
        $nextWednesday = $nextMonday->copy()->addDays(2);
        $nextFriday = $nextMonday->copy()->addDays(4);

        // Give each other room teacher a future lesson in $roomId so roomTeachersInWindow returns all 3.
        foreach ($otherTeachers as $idx => $otherTeacherId) {
            $student = $this->createStudent(1, '同教室生' . $idx);
            $course = $this->createCourse($otherTeacherId, $student->id, $roomId);
            $sessionDate = $idx === 0 ? $nextWednesday->toDateString() : $nextMonday->copy()->addDays(1)->toDateString();
            $start = $idx === 0 ? '14:00:00' : '09:00:00';
            $end = $idx === 0 ? '16:00:00' : '11:00:00';
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => $sessionDate,
                'StartTime' => $start,
                'EndTime' => $end,
                'Status' => 'scheduled',
            ]);
        }

        // Cross-campus concrete schedule on Friday at campus 3 for primary teacher.
        $campus3Student = $this->createStudent(3, '跨校生C3');
        $campus3Course = $this->createCourse($primaryTeacher, $campus3Student->id, null);
        DB::table('schedules')->insert([
            'student_id' => $campus3Student->id,
            'teacher_id' => $primaryTeacher,
            'subject' => 'Math',
            'day_of_week' => 5,
            'start_time' => '18:00',
            'end_time' => '20:00',
            'duration_hours' => 2,
            'class_type' => 'one_on_one',
            'branch_id' => 3,
            'student_course_id' => $campus3Course->ID,
            'schedule_date' => $nextFriday->toDateString(),
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $guard = app(ScheduleGuardService::class);
        $payload = [
            'teacher_id' => $primaryTeacher,
            'branch_id' => 1,
            'room_id' => $roomId,
            'class_type' => 'one_on_one',
            'start_date' => Carbon::today()->toDateString(),
            'slots' => [
                ['day_of_week' => 1, 'start_time' => '14:00', 'end_time' => '16:00'],
                ['day_of_week' => 3, 'start_time' => '14:00', 'end_time' => '16:00'],
                ['day_of_week' => 5, 'start_time' => '18:00', 'end_time' => '20:00'],
            ],
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();
        $conflicts = $guard->validateRecurringCourse($payload);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $concreteScheduleWindowSelects = array_values(array_filter(
            $queries,
            static fn (array $q) => str_contains($q['query'], 'left join `StudentClass` as `sc_tc`')
                && str_contains($q['query'], 'schedules')
        ));
        $allScheduleSelects = array_values(array_filter(
            $queries,
            static fn (array $q) => str_contains($q['query'], 'from `schedules`')
        ));

        // Previously: 3 slots x (1 primary + 2 other campuses + 3 other room teachers) = 18 window queries.
        // With batching: 1 for primary+other campuses + 1 for other room teachers = 2 window queries.
        $this->assertLessThanOrEqual(
            2,
            count($concreteScheduleWindowSelects),
            'Expected batched concrete schedules window queries (<= 2), got ' . count($concreteScheduleWindowSelects)
        );
        // Including otherCampusesOf + roomTeachersInWindow + batched teachersForOccurrences + scheduleTeachers.
        $this->assertLessThanOrEqual(
            6,
            count($allScheduleSelects),
            'Expected bounded total schedules queries (<= 6), got ' . count($allScheduleSelects)
        );

        $types = array_column($conflicts, 'type');
        $this->assertContains('room_capacity', $types, 'Room conflict from another teacher must still be detected');
        $this->assertContains('cross_campus', $types, 'Cross-campus concrete conflict at campus 3 must still be detected');
    }

    private function createTeacher(string $email): int
    {
        return (int) User::create([
            'LoginName' => $email,
            'Name' => $email,
            'PSW' => 'secret',
            'type' => 'T',
            'phone' => '0922000000',
            'MustChangePassword' => false,
        ])->id;
    }

    private function createStudent(int $campusId, string $name): Student
    {
        return Student::create([
            'CampusID' => $campusId,
            'name' => $name,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
    }

    private function createCourse(int $teacherId, int $studentId, ?int $roomId): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $studentId,
            'TeacherID' => $teacherId,
            'ClassType' => 'one_on_one',
            'GradeID' => 1,
            'SubjectID' => 1,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => Carbon::today()->toDateString(),
            'TotalHours' => 16,
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 8,
            'UsedSessions' => 0,
            'Charge' => 500,
            'Pay' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'Stop' => 0,
            'MDate' => now(),
            'ScheduleMode' => 'count',
            'room_id' => $roomId,
        ]);
    }
}
