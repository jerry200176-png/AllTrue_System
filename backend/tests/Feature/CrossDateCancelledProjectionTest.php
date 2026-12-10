<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrossDateCancelledProjectionTest extends TestCase
{
    use RefreshDatabase;

    private function createDirectorHeaders(int $campusId = 1): array
    {
        $user = User::create([
            'LoginName' => 'dir-5069-' . uniqid() . '@example.com',
            'Name' => '測試主任',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0912345678',
        ]);
        UserCampus::create([
            'CampusID' => $campusId,
            'UserID' => $user->id,
            'Admin' => 1,
            'Approved' => 1,
        ]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addDay(),
        ]);

        return [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];
    }

    private function createMonthlyCourse(int $campusId = 1, int $teacherId = 99): array
    {
        $student = Student::create([
            'name' => '跨日測試學生',
            'CampusID' => $campusId,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        // Recurring slot is Mondays 10:00-12:00 (week=1); Tuesday/Wednesday are off-contract.
        $course = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => $teacherId,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-04-01',
            'EndDate' => '2026-04-30',
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 0,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'date',
            'SessionCount' => 0,
            'SessionDuration' => 120,
            'RemainingSessions' => 0,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
            'week' => 1,
            'time' => '10:00:00',
        ]);

        return [$student, $course];
    }

    public function test_cancelling_materialized_cross_date_destination_with_different_teacher_does_not_resurface_chip(): void
    {
        $headers = $this->createDirectorHeaders(1);
        [$student, $course] = $this->createMonthlyCourse(1, 99);
        $substituteTeacherId = 188;

        $anchor = Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $course->TeacherID,
            'subject' => '數學',
            'day_of_week' => 1,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'branch_id' => 1,
            'schedule_date' => '2026-04-06',
            'status' => 'rescheduled',
            'type' => 'normal',
            'student_course_id' => $course->ID,
        ]);
        $destination = Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $substituteTeacherId,
            'subject' => '數學',
            'day_of_week' => 3,
            'start_time' => '14:00',
            'end_time' => '16:00',
            'branch_id' => 1,
            'schedule_date' => '2026-04-08',
            'status' => 'scheduled',
            'type' => 'normal',
            'student_course_id' => $course->ID,
            'original_schedule_id' => $anchor->id,
        ]);

        $ensureRes = $this->withHeaders($headers)
            ->postJson('/api/v1/class-sessions/ensure-projected', [
                'student_class_id' => (int) $course->ID,
                'session_date' => '2026-04-08',
                'start_time' => '14:00',
                'branch_id' => 1,
            ])
            ->assertOk();

        $sessionId = (int) $ensureRes->json('session.id');

        $this->withHeaders($headers)
            ->patchJson("/api/v1/class-sessions/{$sessionId}", ['status' => 'cancelled'])
            ->assertOk();

        // Cross-date destination schedule row is owned by this occurrence even with a different teacher.
        $this->assertSame('cancelled', (string) $destination->fresh()->status);

        // Neither /class-sessions nor /student-classes/session-dates resurfaces a projected chip on 2026-04-08.
        $indexRes = $this->withHeaders($headers)
            ->getJson("/api/v1/class-sessions?branch_id=1&from=2026-04-06&to=2026-04-12&student_class_id={$course->ID}")
            ->assertOk();
        $projectedIndexDates = array_column($indexRes->json("projected_by_class.{$course->ID}") ?? [], 'session_date');
        $this->assertNotContains('2026-04-08', $projectedIndexDates);

        $datesRes = $this->withHeaders($headers)
            ->getJson("/api/v1/student-classes/session-dates?branch_id=1&class_ids={$course->ID}&from=2026-04-06&to=2026-04-12")
            ->assertOk();
        $projectedSplitDates = array_column($datesRes->json("{$course->ID}.projected") ?? [], 'session_date');
        $this->assertNotContains('2026-04-08', $projectedSplitDates);
    }

    public function test_legacy_cancelled_cross_date_destination_with_remaining_scheduled_row_does_not_resurface_chip(): void
    {
        $headers = $this->createDirectorHeaders(1);
        [$student, $course] = $this->createMonthlyCourse(1, 99);
        $substituteTeacherId = 188;

        $anchor = Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $course->TeacherID,
            'subject' => '數學',
            'day_of_week' => 1,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'branch_id' => 1,
            'schedule_date' => '2026-04-06',
            'status' => 'rescheduled',
            'type' => 'normal',
            'student_course_id' => $course->ID,
        ]);
        // Legacy state: destination schedule row remained 'scheduled' with a different teacher
        // after the materialized ClassSession was cancelled.
        Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $substituteTeacherId,
            'subject' => '數學',
            'day_of_week' => 3,
            'start_time' => '14:00',
            'end_time' => '16:00',
            'branch_id' => 1,
            'schedule_date' => '2026-04-08',
            'status' => 'scheduled',
            'type' => 'normal',
            'student_course_id' => $course->ID,
            'original_schedule_id' => $anchor->id,
        ]);
        ClassSession::create([
            'StudentClassID' => $course->ID,
            'SubjectID' => $course->SubjectID,
            'SessionDate' => '2026-04-08',
            'StartTime' => '14:00:00',
            'EndTime' => '16:00:00',
            'Status' => 'cancelled',
            'Note' => 'projected-monthly-materialized',
            'IsContractException' => 1,
        ]);

        $indexRes = $this->withHeaders($headers)
            ->getJson("/api/v1/class-sessions?branch_id=1&from=2026-04-06&to=2026-04-12&student_class_id={$course->ID}")
            ->assertOk();
        $projectedIndexDates = array_column($indexRes->json("projected_by_class.{$course->ID}") ?? [], 'session_date');
        $this->assertNotContains('2026-04-08', $projectedIndexDates);

        $datesRes = $this->withHeaders($headers)
            ->getJson("/api/v1/student-classes/session-dates?branch_id=1&class_ids={$course->ID}&from=2026-04-06&to=2026-04-12")
            ->assertOk();
        $projectedSplitDates = array_column($datesRes->json("{$course->ID}.projected") ?? [], 'session_date');
        $this->assertNotContains('2026-04-08', $projectedSplitDates);
    }

    public function test_cancelling_projected_exception_preserves_same_day_substitute_schedule_row(): void
    {
        $headers = $this->createDirectorHeaders(1);
        [$student, $course] = $this->createMonthlyCourse(1, 99);
        $substituteTeacherId = 188;

        $anchor = Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $course->TeacherID,
            'subject' => '數學',
            'day_of_week' => 1,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'branch_id' => 1,
            'schedule_date' => '2026-04-06',
            'status' => 'rescheduled',
            'type' => 'normal',
            'student_course_id' => $course->ID,
        ]);
        $sameDaySubstitute = Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $substituteTeacherId,
            'subject' => '數學',
            'day_of_week' => 1,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'branch_id' => 1,
            'schedule_date' => '2026-04-06',
            'status' => 'scheduled',
            'type' => 'normal',
            'student_course_id' => $course->ID,
            'original_schedule_id' => $anchor->id,
        ]);

        $session = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SubjectID' => $course->SubjectID,
            'SessionDate' => '2026-04-06',
            'StartTime' => '10:00:00',
            'EndTime' => '12:00:00',
            'Status' => 'scheduled',
            'Note' => 'projected-monthly-materialized',
            'IsContractException' => 1,
        ]);

        $this->withHeaders($headers)
            ->patchJson("/api/v1/class-sessions/{$session->id}", ['status' => 'cancelled'])
            ->assertOk();

        // Same-day substitute row is an independent assignment and must survive cancellation.
        $this->assertSame('scheduled', (string) $sameDaySubstitute->fresh()->status);
    }
}
