<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * #6627: a contract with no lessons left still held a scheduled lesson, and cancelling it was refused (422): the
 * replacement lesson landed on the renewal's lesson. A used-up contract gets no replacement.
 */
class CancelUsedUpContractLessonTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-09 10:00:00')); // Wednesday
        $user = User::create(['LoginName' => 'used-up-' . uniqid() . '@example.com', 'Name' => '主任', 'PSW' => 'x', 'type' => 'A', 'status' => 'active']);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $this->token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $this->token, 'expires_at' => now()->addDays(30)]);
        $this->student = Student::create(['name' => '用完合約測試生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    public function test_cancelling_a_lesson_of_a_used_up_contract_adds_no_lesson_and_is_not_refused(): void
    {
        $old = $this->course(['EndDate' => '2026-12-11']);
        $extra = $this->taughtLessonsAndOneScheduled($old, 3);
        $this->looseSignIn($old, '2026-11-12'); // the 4th bought lesson: used, but it has no lesson row
        $this->renewalHoldsNextFriday();

        $this->setStatus($extra, 'cancelled')->assertOk();

        $this->assertSame(['cancelled', 0], $this->outcome($old, $extra));
        $this->assertStringStartsWith('2026-12-11', (string) $old->refresh()->EndDate);
    }

    /** #6686: only a leave defers; the cancelled lesson goes back to the contract unplanned. */
    public function test_with_lessons_left_a_cancel_adds_none_and_a_leave_adds_one(): void
    {
        $course = $this->course();
        $lesson = $this->taughtLessonsAndOneScheduled($course, 3); // bought 4, used 3
        $this->setStatus($lesson, 'cancelled')->assertOk();
        $this->assertSame(['cancelled', 0], $this->outcome($course, $lesson));

        $this->student = Student::create(['name' => '請假測試生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = $this->course();
        $lesson = $this->taughtLessonsAndOneScheduled($course, 3);
        $this->setStatus($lesson, 'leave')->assertOk();
        $this->assertSame(['leave', 1], $this->outcome($course, $lesson));
        $this->assertSame('2026-12-18', $this->scheduledDate($course));
    }

    public function test_cancelling_a_taught_lesson_gives_it_back_and_books_nothing(): void
    {
        $course = $this->course(['SessionCount' => 4]);
        for ($i = 0; $i < 4; $i++) {
            $taught = $this->lesson($course, Carbon::parse('2026-11-13')->addWeeks($i)->toDateString(), 'attended'); // last 2026-12-04
        }

        $this->setStatus($taught, 'cancelled')->assertOk();

        $this->assertSame(['cancelled', 0], $this->outcome($course, $taught));
        $this->assertSame(1, (int) $course->refresh()->RemainingSessions, 'the lesson is back on the contract');
    }

    public function test_leave_on_a_used_up_contract_keeps_its_present_rule(): void
    {
        $course = $this->course();
        $extra = $this->taughtLessonsAndOneScheduled($course, 3);
        $this->looseSignIn($course, '2026-11-12');

        $this->setStatus($extra, 'leave')->assertOk();

        $this->assertSame(['leave', 1], $this->outcome($course, $extra));
    }

    public function test_a_member_of_a_shared_plan_with_nothing_left_gets_no_replacement(): void
    {
        [$member, $lesson] = $this->planMember(total: 6, used: 6);
        $this->renewalHoldsNextFriday();

        $this->setStatus($lesson, 'cancelled')->assertOk();

        $this->assertSame(['cancelled', 0], $this->outcome($member, $lesson));
    }

    public function test_a_member_of_a_shared_plan_with_lessons_left_gets_no_replacement(): void
    {
        [$member, $lesson] = $this->planMember(total: 6, used: 5);

        $this->setStatus($lesson, 'cancelled')->assertOk();

        $this->assertSame(['cancelled', 0], $this->outcome($member, $lesson));
    }

    /** @return array<string, array{0: string}> */
    public static function unknownBalances(): array
    {
        return ['no lesson count' => ['contract'], 'plan without a lesson count' => ['plan'], 'plan of another campus' => ['stray']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unknownBalances')]
    public function test_an_unknown_balance_gets_no_replacement_either(string $case): void
    {
        if ($case === 'contract') {
            $course = $this->course(['SessionCount' => 0]);
            $lesson = $this->taughtLessonsAndOneScheduled($course, 2);
        } else {
            [$course, $lesson] = $case === 'plan'
                ? $this->planMember(total: 0, used: 0)
                : $this->planMember(total: 6, used: 6, planCampus: 2);
        }

        $foreign = $case === 'stray' ? CoursePackage::findOrFail($course->PackageID) : null;
        $this->setStatus($lesson, 'cancelled')->assertOk();

        $this->assertSame(['cancelled', 0], $this->outcome($course, $lesson));
        if ($foreign) {
            $this->assertSame($foreign->getAttributes(), $foreign->fresh()->getAttributes());
            $this->assertCount(0, \App\Services\Scheduling\LessonNotHeld::rowsOf([(int) $course->ID]));
        }
    }

    private function course(array $over = []): StudentClass
    {
        return StudentClass::create($over + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-11-06', 'TotalHours' => 0, 'Charge' => 4400, 'Paid' => 1, 'Rate' => 1100, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => 4, 'SessionDuration' => 120, 'RemainingSessions' => 4, 'UsedSessions' => 0,
            'ClassType' => 'one_on_one', 'week' => 5, 'time' => '18:00',
        ]);
    }

    /** Fridays from 2026-11-13 are taught; the scheduled lesson is Friday 2026-12-11. */
    private function taughtLessonsAndOneScheduled(StudentClass $course, int $taught): int
    {
        for ($i = 0; $i < $taught; $i++) {
            $this->lesson($course, Carbon::parse('2026-11-13')->addWeeks($i)->toDateString(), 'attended');
        }

        return $this->lesson($course, '2026-12-11', 'scheduled');
    }

    private function renewalHoldsNextFriday(): void
    {
        $this->lesson($this->course(['StartDate' => '2026-12-18']), '2026-12-18', 'scheduled');
    }

    private function lesson(StudentClass $course, string $date, string $status): int
    {
        return (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status, 'Note' => '',
        ]);
    }

    private function looseSignIn(StudentClass $course, string $date): void
    {
        DB::table('StudentSingIn')->insert([
            'StudentID' => $this->student->id, 'StudentClassID' => $course->ID, 'ClassSessionID' => null, 'TeacherID' => 1,
            'SignInDT' => $date . ' 18:00:00', 'Status' => 'present', 'SessionDeducted' => 1, 'Memo' => '', 'MDT' => now(),
        ]);
    }

    /** @return array{0: StudentClass, 1: int} a member with one taught and one scheduled lesson; the plan's ledger holds $used */
    private function planMember(int $total, int $used, int $planCampus = 1): array
    {
        $plan = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => $planCampus, 'name' => '共用方案' . uniqid(), 'billing_mode' => 'count',
            'total_sessions' => $total, 'used_sessions' => $used, 'remaining_sessions' => $total - $used, 'rate' => 500,
            'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $member = $this->course(['PackageID' => $plan->id]);
        $sibling = $this->course(['PackageID' => $plan->id, 'SubjectID' => 2, 'week' => 2]);
        $lesson = $this->taughtLessonsAndOneScheduled($member, 1);
        if ($used > 0) {
            DB::table('package_session_ledger')->insert([
                'package_id' => $plan->id, 'student_class_id' => $sibling->ID, 'delta' => -$used, 'reason' => 'attendance',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return [$member, $lesson];
    }

    private function setStatus(int $lessonId, string $status): TestResponse
    {
        return $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->patchJson("/api/v1/class-sessions/{$lessonId}", ['status' => $status, 'reason' => '測試']);
    }

    /** @return array{0: string, 1: int} the lesson's status, and how many scheduled lessons the contract has now */
    private function outcome(StudentClass $course, int $lessonId): array
    {
        return [
            (string) DB::table('ClassSession')->where('id', $lessonId)->value('Status'),
            DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('Status', 'scheduled')->count(),
        ];
    }

    private function scheduledDate(StudentClass $course): string
    {
        return substr((string) DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('Status', 'scheduled')->value('SessionDate'), 0, 10);
    }
}
