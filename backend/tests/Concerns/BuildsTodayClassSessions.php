<?php

namespace Tests\Concerns;

use App\Models\{AuthToken, ClassSession, LearningRecord, Schedule, ScheduleAuditLog, Student, StudentClass, User, UserCampus};
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

trait BuildsTodayClassSessions
{
    private const DAY = '2026-06-20';

    private string $director;
    private string $teacher;
    private int $teacherId;
    private int $subId;
    private string $sub;
    private StudentClass $course;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 09:00:00', 'Asia/Taipei'));
        [, $this->director] = $this->staff('主任', 1, true);
        [$this->teacherId, $this->teacher] = $this->staff('原任', 2);
        [$this->subId, $this->sub] = $this->staff('代課', 3);
        $student = Student::create([
            'name' => '今日測試', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $this->course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacherId,
            'by1' => 1, 'Period' => 4, 'StartDate' => self::DAY, 'TotalHours' => 0, 'Charge' => 0,
            'Paid' => 1, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
            'SessionCount' => 4, 'SessionDuration' => 120, 'RemainingSessions' => 4, 'UsedSessions' => 0,
            'ClassType' => 'one_on_one', 'week' => 6, 'time' => '10:00:00',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string $name, int $index, bool $director = false): array
    {
        $user = User::create([
            'LoginName' => 'day-' . $index . '@example.com', 'Name' => $name, 'PSW' => 'secret',
            'type' => $director ? 'A' : 'T', 'phone' => '091100055' . $index, 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => (int) $director, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return [(int) $user->id, $token];
    }

    private function scheduled(array $override = []): Schedule
    {
        return Schedule::create($override + [
            'student_id' => $this->course->StudentID, 'teacher_id' => $this->teacherId, 'subject' => '數學',
            'day_of_week' => 6, 'start_time' => '10:00', 'end_time' => '12:00', 'duration_hours' => 2,
            'class_type' => 'one_on_one', 'status' => 'scheduled', 'type' => 'normal', 'deduction' => 1,
            'branch_id' => 1, 'schedule_date' => self::DAY, 'student_course_id' => $this->course->ID,
        ]);
    }

    private function lesson(string $status, array $override = []): int
    {
        return (int) ClassSession::create($override + [
            'StudentClassID' => $this->course->ID, 'SessionDate' => self::DAY, 'SubjectID' => 1,
            'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => $status,
        ])->id;
    }

    private function state(): array
    {
        return [ClassSession::count(), Schedule::count(), LearningRecord::count(), ScheduleAuditLog::count(),
            DB::table('StudentSingIn')->count(), $this->course->fresh()->getAttributes()];
    }
}
