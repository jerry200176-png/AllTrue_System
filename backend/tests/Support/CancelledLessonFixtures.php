<?php

namespace Tests\Support;

use App\Models\{AuthToken, Campus, ClassSession, CoursePackage, ScheduleAuditLog, Student, StudentClass, User, UserCampus};
use Carbon\Carbon;

/** Courses, sign-ins and named cancellations for attendance and scheduling tests. */
trait CancelledLessonFixtures
{
    private Campus $campus;
    private Student $student;
    private User $teacher, $operator;
    private string $director, $teacherToken;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei')); // Friday
        $this->campus = Campus::factory()->createOne();
        $this->student = Student::create(['name' => '合成學生', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        [$this->operator, $this->director] = $this->user('A');
        [$this->teacher, $this->teacherToken] = $this->user('T');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function studySign(int $studentId): \App\Models\StudentSignIn
    {
        return \App\Models\StudentSignIn::create([
            'StudentID' => $studentId, 'SignInDT' => '2026-12-24 15:00:00', 'Status' => 'present',
            'Memo' => 'self_study', 'CampusID' => $this->campus->id, 'PersonType' => 'student',
            'SessionDeducted' => false, 'MDT' => now(),
        ]);
    }

    private function http(?string $token = null): static
    {
        return $this->flushHeaders()->withToken($token ?? $this->director);
    }

    /** @return array<int, StudentClass|ClassSession> a Friday contract and its lessons from 2027-01-01 on, all bought ones planned */
    private function weekly(int $count): array
    {
        $course = $this->course(['SessionCount' => $count, 'RemainingSessions' => $count]);

        return [$course, ...array_map(fn (int $i): ClassSession => $this->lesson($course, Carbon::parse('2027-01-01')->addWeeks($i)->toDateString()), range(0, $count - 1))];
    }

    private function course(array $overrides = []): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-12-11', 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionDuration' => 60, 'UsedSessions' => 0, 'ClassType' => 'one_on_one', 'week' => 5, 'time' => '20:00',
        ]);
    }

    private function lesson(StudentClass $course, string $date): ClassSession
    {
        return ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '20:00:00', 'EndTime' => '21:00:00', 'Status' => 'scheduled']);
    }

    /** @return array{0: User, 1: string} */
    private function user(string $type): array
    {
        $user = User::create(['LoginName' => 'restore-' . uniqid() . '@example.test', 'Name' => 'Q', 'PSW' => 'secret', 'type' => $type, 'phone' => 912000003]);
        UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addYear()]);

        return [$user, $raw];
    }

    /** Existing, audited cancellation. Do not depend on the policy for automatically booking a replacement. */
    private function seedCancellation(ClassSession $lesson): void
    {
        $before = $lesson->getAttributes();
        $lesson->update(['Status' => 'cancelled']);
        ScheduleAuditLog::create([
            'action_type' => 'update', 'session_id' => $lesson->id,
            'operator_id' => $this->operator->id, 'branch_id' => $this->campus->id,
            'old_data' => $before, 'new_data' => $lesson->getAttributes(), 'description' => '取消原課',
        ]);
    }

    /** @return array{0: CoursePackage, 1: list<StudentClass>, 2: array<string, list<ClassSession>>} two subjects, together on four Fridays */
    private function groupPlan(int $total): array
    {
        $plan = CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '團班方案', 'billing_mode' => 'count',
            'total_sessions' => $total, 'used_sessions' => 0, 'remaining_sessions' => $total, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_three',
            'paid' => true, 'stop' => false, 'enabled' => true]);
        $member = ['PackageID' => $plan->id, 'ClassType' => 'one_on_three', 'SessionCount' => $total, 'RemainingSessions' => $total, 'StartDate' => '2026-12-28'];
        $members = [$this->course($member), $this->course($member + ['SubjectID' => 2])];
        $rows = [];
        foreach (['2027-01-01', '2027-01-08', '2027-01-15', '2027-01-22'] as $day) {
            foreach ($members as $course) {
                $rows[$day][] = (new ClassSession(['StudentClassID' => $course->ID, 'SessionDate' => $day, 'StartTime' => '20:00:00', 'EndTime' => '21:00:00',
                    'Status' => 'scheduled']))->setAllowStudentOverlap();
                end($rows[$day])->save();
            }
        }

        return [$plan, $members, $rows];
    }
}
