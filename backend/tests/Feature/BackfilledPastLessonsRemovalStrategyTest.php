<?php

namespace Tests\Feature;

use App\Models\CoursePackage;
use App\Operations\Strategies\BackfilledPastLessonsRemovalStrategy;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** GitHub #5803 / #5804: remove the past `completed` lessons a bought-count raise back-filled, with their blank records. */
final class BackfilledPastLessonsRemovalStrategyTest extends TestCase
{
    use RefreshDatabase;

    private int $phantom;
    private int $newCourseFill;

    protected function setUp(): void
    {
        parent::setUp();
        // #6533: every row is built from now(); a fixed clock (mid-day, so no second/midnight edge) keeps the age rules deterministic.
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', config('app.timezone')));
        DB::table('Student')->insert(['id' => 1, 'name' => 's1', 'CampusID' => 2, 'ClassID' => 1, 'enable' => 1]);
        $package = (int) CoursePackage::create(['student_id' => 1, 'campus_id' => 2, 'name' => 'pool', 'total_sessions' => 8, 'remaining_sessions' => 7,
            'used_sessions' => 1, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => false, 'stop' => false, 'enabled' => true])->id;
        foreach ([100 => $package, 101 => null] as $id => $pkg) {
            DB::table('StudentClass')->insert(['ID' => $id, 'StudentID' => 1, 'GradeID' => 1, 'SubjectID' => $id, 'TeacherID' => 1, 'by1' => 1, 'Period' => 4,
                'Pay' => 0, 'Rate' => 500, 'TotalHours' => 8, 'StartDate' => now()->subMonths(2)->toDateString(), 'ClassType' => 'one_on_one',
                'ScheduleMode' => 'count', 'SessionCount' => 8, 'UsedSessions' => 2, 'RemainingSessions' => 6, 'Stop' => 0, 'Paid' => 0, 'Charge' => 0, 'PackageID' => $pkg]);
        }
        $this->lesson(100, 40, now()->subDays(40), 'attended', '');           // the course's real history
        $this->phantom = $this->lesson(100, 14, now());                          // raised count back-filled a past slot
        $this->newCourseFill = $this->lesson(101, 21, now());                    // #4757: a new course's create-time back-fill
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lesson(int $course, int $daysAgo, $createdAt, string $status = 'completed', string $note = '系統補建堂次（增加已購堂數）'): int
    {
        $id = (int) DB::table('ClassSession')->insertGetId(['StudentClassID' => $course, 'SessionDate' => now()->subDays($daysAgo)->toDateString(),
            'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => $status, 'Note' => $note, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
        DB::table('LearningRecord')->insert(['StudentClassID' => $course, 'ClassSessionID' => $id, 'TeacherID' => 1, 'Content' => '', 'Subject' => 'x',
            'SessionDate' => now()->subDays($daysAgo)->toDateString(), 'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => 'pending',
            'created_at' => $createdAt, 'updated_at' => $createdAt]);
        return $id;
    }

    /** null = pinned to the current dry run */
    private function plan(?string $digest = ''): array
    {
        return (new BackfilledPastLessonsRemovalStrategy())->plan(['decision_reference' => 'remove-backfilled-past-lessons-5803-20261202',
            'expected_digest' => $digest ?? $this->plan()['digest']]);
    }

    public function test_a_backfill_on_a_course_with_older_history_is_delete_and_a_create_time_backfill_is_review(): void
    {
        $plan = $this->plan();
        $this->assertSame('unpinned', $plan['state']);
        $this->assertSame([
            ['session_id' => $this->phantom, 'course_id' => 100, 'package_id' => (int) CoursePackage::value('id'), 'action' => 'delete', 'reason' => 'backfilled_phantom'],
            ['session_id' => $this->newCourseFill, 'course_id' => 101, 'package_id' => null, 'action' => 'review', 'reason' => 'no_older_history'],
        ], $plan['manifest']);
        $this->assertSame([2, 1, 1, 1, 1], [$plan['totals']['rows'], $plan['totals']['delete'], $plan['totals']['review'], $plan['totals']['courses'], $plan['totals']['packages']]);
        $this->assertSame([now()->subDays(14)->format('Y-m') => 1], $plan['totals']['by_month']);
        $this->assertSame([['course_id' => 100, 'delete' => 1, 'bought' => 8, 'used' => 2, 'remaining' => 6]], $plan['totals']['by_course']);
        $this->assertFalse($this->plan('x')['ok']);
    }

    public static function guards(): array
    {
        return ['touched' => ['touched', 'touched'], 'live sign-in' => ['signin', 'referenced'], 'ledger row' => ['ledger', 'referenced'],
            'filled record' => ['filled', 'record_not_blank'], 'approved record' => ['approved', 'record_not_blank'],
            're-saved record' => ['resaved', 'record_not_blank'], 'closed course' => ['closed', 'course_closed']];
    }

    #[DataProvider('guards')]
    public function test_each_guard_turns_the_row_into_review(string $change, string $reason): void
    {
        $id = $this->phantom;
        match ($change) {
            'touched' => DB::table('ClassSession')->where('id', $id)->update(['updated_at' => now()->addMinute()]),
            'signin' => DB::table('StudentSingIn')->insert(['StudentClassID' => 100, 'StudentID' => 1, 'ClassSessionID' => $id, 'Status' => 'attended',
                'SignInDT' => now()->subDays(14), 'SignOutDT' => now()->subDays(14)]),
            'ledger' => DB::table('session_deduction_ledger')->insert(['student_class_id' => 100, 'event_type' => 'deduct', 'source' => 'attendance',
                'class_session_id' => $id, 'created_at' => now(), 'updated_at' => now()]),
            'filled' => DB::table('LearningRecord')->where('ClassSessionID', $id)->update(['Progress' => 'unit 3']),
            'approved' => DB::table('LearningRecord')->where('ClassSessionID', $id)->update(['ApprovedAt' => now()]),
            'resaved' => DB::table('LearningRecord')->where('ClassSessionID', $id)->update(['updated_at' => now()->addMinute()]),
            'closed' => DB::table('StudentClass')->where('ID', 100)->update(['closed_reason' => 'completed']),
        };
        $row = collect($this->plan()['manifest'])->firstWhere('session_id', $id);
        $this->assertSame(['review', $reason], [$row['action'], $row['reason']]);
    }

    /** A dated booking that day holds the row only when it still stands and no real lesson of the course carries it. */
    public function test_a_dated_booking_protects_only_when_it_stands_with_no_real_lesson_that_day(): void
    {
        $reason = fn () => collect($this->plan()['manifest'])->firstWhere('session_id', $this->phantom)['reason'];
        $row = fn (int $deduction, ?int $from = null, int $daysAgo = 14) => (int) DB::table('schedules')->insertGetId(['student_id' => 1, 'teacher_id' => 1,
            'branch_id' => 2,
            'student_course_id' => 100, 'day_of_week' => 1, 'start_time' => '10:00', 'end_time' => '12:00', 'schedule_date' => now()->subDays($daysAgo)->toDateString(), 'deduction' => $deduction,
            'original_schedule_id' => $from, 'created_at' => now(), 'updated_at' => now()]);
        $row(0);                                              // leave or move origin: the slot was vacated
        $this->assertSame('backfilled_phantom', $reason());
        $booking = $row(1);                                   // a standing make-up that day, no other lesson: the row may be it
        $this->assertSame('referenced', $reason());
        $real = $this->lesson(100, 14, now()->subDays(20), 'cancelled', '');
        foreach (\App\Services\CourseLeaveCascadeService::NON_BILLABLE_STATUSES as $status) {
            DB::table('ClassSession')->where('id', $real)->update(['Status' => $status]);
            $this->assertSame('referenced', $reason(), "a {$status} lesson does not carry the booking");
        }
        DB::table('ClassSession')->where('id', $real)->update(['Status' => 'attended']);
        $this->assertSame('backfilled_phantom', $reason(), 'the real lesson that day carries the booking');
        DB::table('ClassSession')->where('id', $real)->delete();
        DB::table('LearningRecord')->where('ClassSessionID', $real)->delete();
        $this->assertSame('referenced', $reason());
        $row(1, $booking, 7);                                 // the booking was moved on to another day
        $this->assertSame('backfilled_phantom', $reason());
    }

    public function test_older_untouched_backfill_rows_are_not_course_history(): void
    {
        // A course created with a past start (create-time back-fill, untouched) was raised later: its new rows stay review.
        DB::table('ClassSession')->where('id', $this->newCourseFill)->update(['created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10)]);
        $raised = $this->lesson(101, 7, now());
        $this->assertSame('older_only_backfill', collect($this->plan()['manifest'])->firstWhere('session_id', $raised)['reason']);
    }

    public function test_execute_deletes_only_delete_rows_and_their_records_and_verify_holds(): void
    {
        $s = new BackfilledPastLessonsRemovalStrategy();
        $plan = $this->plan(null);
        $result = $s->execute($plan, ['operation_id' => 'op-1']);
        $this->assertSame([1, 1], [$result['deleted'], $result['records_deleted']]);
        $this->assertFalse(DB::table('ClassSession')->where('id', $this->phantom)->exists());
        $this->assertFalse(DB::table('LearningRecord')->where('ClassSessionID', $this->phantom)->exists());
        $this->assertTrue(DB::table('LearningRecord')->where('ClassSessionID', $this->newCourseFill)->exists(), 'a review row is never written');
        // The canonical recompute stops counting the deleted `completed` lesson: used 2 -> 1, remaining 6 -> 7.
        $this->assertEquals([[['ID' => 100, 'UsedSessions' => 2, 'RemainingSessions' => 6]], [['ID' => 100, 'UsedSessions' => 1, 'RemainingSessions' => 7]]],
            [$result['snapshot']['courses'], $result['snapshot']['courses_after']]);
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'pop.backfilled_past_lessons_removal')->count());
        $this->assertSame(1, DB::table('schedule_audit_logs')->where('action_type', 'delete')->count());
        $this->assertSame(['ok' => true, 'errors' => []], array_intersect_key($s->verify($plan, $result), ['ok' => 0, 'errors' => 0]));
        $this->assertSame('after', $this->plan($plan['digest'])['state']);
    }

    public function test_drift_between_dry_run_and_execute_refuses(): void
    {
        $plan = $this->plan(null);
        DB::table('LearningRecord')->where('ClassSessionID', $this->phantom)->update(['Content' => 'taught after all']);
        $this->expectExceptionObject(new RuntimeException('backfilled_past_lessons_digest_drift'));
        (new BackfilledPastLessonsRemovalStrategy())->execute($plan, []);
    }
}
