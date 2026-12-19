<?php

namespace Tests\Feature;

use App\Console\Commands\AutoCloseFinishedCourses;
use App\Models\ClassSession;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #6187: finished, paid, idle-30-days count-mode courses close themselves; everything else stays open. */
class AutoCloseFinishedCoursesTest extends TestCase
{
    use RefreshDatabase;

    private function course(array $overrides, int $lastLessonDaysAgo, int $lessons = 8): StudentClass
    {
        $student = Student::create([
            'name' => '結案', 'CampusID' => 1, 'ClassID' => 1, 'SchoolName' => '測',
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '', 'Phone' => '0912' . random_int(100000, 999999),
        ]);
        $course = StudentClass::create($overrides + [
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-01-01', 'EndDate' => '2026-03-31',
            'TotalHours' => 8, 'Charge' => 8800, 'Paid' => 1, 'Rate' => 1100, 'MDate' => now(),
            'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120,
            'RemainingSessions' => 0, 'ClassType' => 'one_on_one', 'UsedSessions' => 8,
        ]);
        for ($i = 0; $i < $lessons; $i++) {
            $this->lesson($course, $lastLessonDaysAgo + 7 * $i, 'attended');
        }

        return $course;
    }

    private function billPaid(StudentClass $course): StudentClass
    {
        $invoice = \App\Models\Invoice::create([
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-06-02',
            'TotalAmount' => 8800, 'PaidAmount' => 8800, 'Status' => 'paid',
        ]);
        \App\Models\Payment::create([
            'InvoiceID' => $invoice->id, 'Amount' => 8800, 'PaidAt' => '2026-06-02', 'Method' => 'transfer',
        ]);

        return $course;
    }

    public function test_a_real_run_closes_only_bill_paid_courses(): void
    {
        $unpriced = $this->course(['Paid' => 0, 'Charge' => 0, 'Rate' => 0], 45);
        $legacy = $this->course([], 45);
        $other = $this->course(['ClassType' => 'tutoring', 'Paid' => 0], 45);
        $invoiced = $this->billPaid($this->course(['Paid' => 0], 45));
        $freeBilled = $this->billPaid($this->course(['Paid' => 0], 45));
        StudentClass::query()->whereKey($freeBilled->ID)->update(['Charge' => 0]);   // bill-paid verdict, zero course fee

        $this->artisan('courses:auto-close-finished')
            ->expectsOutputToContain("closed=1 checked=5 failed=0 ids={$invoiced->ID}")->assertSuccessful();
        $this->assertSame([1, 'completed'], [(int) $invoiced->fresh()->Stop, $invoiced->fresh()->closed_reason]);
        foreach ([$unpriced, $legacy, $other, $freeBilled] as $open) {
            $this->assertSame(0, (int) $open->fresh()->Stop);
            $this->assertNull($open->fresh()->closed_reason);
        }
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.closed')->count());
    }

    public function test_a_real_run_stops_at_the_nightly_cap(): void
    {
        for ($i = 0; $i <= AutoCloseFinishedCourses::MAX_PER_RUN; $i++) {
            $this->billPaid($this->course(['Paid' => 0], 45));
        }
        $this->artisan('courses:auto-close-finished')
            ->expectsOutputToContain('closed=' . AutoCloseFinishedCourses::MAX_PER_RUN . ' ')->assertSuccessful();
        $this->assertSame(1, StudentClass::query()->where('Stop', 0)->count());
    }

    private function lesson(StudentClass $course, int $daysAgo, string $status): void
    {
        ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => Carbon::today()->subDays($daysAgo)->toDateString(),
            'StartTime' => '17:00:00', 'EndTime' => '19:00:00', 'Status' => $status,
        ]);
    }

    public function test_preview_separates_payment_evidence_without_changing_eligibility_or_writing(): void
    {
        $unpriced = $this->course(['Paid' => 0, 'Charge' => 0, 'Rate' => 0], 45);
        $legacy = $this->course([], 45);
        $invoiced = $this->course(['Paid' => 0], 45);
        $invoice = \App\Models\Invoice::create([
            'StudentID' => $invoiced->StudentID, 'StudentClassID' => $invoiced->ID, 'IssueDate' => '2026-06-02',
            'TotalAmount' => 8800, 'PaidAmount' => 8800, 'Status' => 'paid',
        ]);
        \App\Models\Payment::create([
            'InvoiceID' => $invoice->id, 'Amount' => 8800, 'PaidAt' => '2026-06-02', 'Method' => 'transfer',
        ]);
        $other = $this->course(['ClassType' => 'tutoring', 'Paid' => 0], 45);
        $owed = $this->course(['Paid' => 0], 45);
        $reopened = $this->course([], 45);
        SecurityAuditEvent::append('student_class.close_reopened', 'success', [
            'actor_type' => 'user', 'actor_id' => 1, 'subject_type' => 'student_class',
            'subject_id' => (int) $reopened->ID, 'campus_id' => 1,
        ], ['reason_code' => 'completed']);

        $expected = "closed=4 checked=6 failed=0 dry_run=1 zero_fee=1 legacy_flag=1 invoice=1 other=1"
            . " ids={$unpriced->ID},{$legacy->ID},{$invoiced->ID},{$other->ID}";
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            for ($i = 0; $i < 2; $i++) {
                $this->artisan('courses:auto-close-finished --dry-run')->expectsOutput($expected)->assertSuccessful();
            }
            $this->assertDoesNotMatchRegularExpression('/^\s*(update|insert|delete|replace)\b/im',
                implode("\n", array_column(DB::getQueryLog(), 'query')));
        } finally {
            DB::disableQueryLog();
        }
        foreach ([$unpriced, $legacy, $invoiced, $other, $owed, $reopened] as $course) {
            $this->assertSame(0, (int) $course->fresh()->Stop);
            $this->assertNull($course->fresh()->closed_reason);
        }
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'student_class.closed')->count());
    }

    public function test_preview_counts_only_the_payment_source_used_when_the_course_would_close(): void
    {
        $this->course(['Paid' => 1, 'Charge' => 0, 'Rate' => 0], 45);
        $this->course(['Paid' => 0, 'Charge' => 0, 'Rate' => 1100], 45);
        $this->course([], 29);
        $this->artisan('courses:auto-close-finished --dry-run')
            ->expectsOutputToContain('closed=1 checked=2 failed=0 dry_run=1 zero_fee=1 legacy_flag=0 invoice=0 other=0 ')
            ->assertSuccessful();
    }

    public function test_only_used_up_paid_courses_idle_for_30_days_close(): void
    {
        $done = $this->billPaid($this->course(['Paid' => 0], 31));
        $recent = $this->course([], 10);                                 // renewal reminder still up
        $lessonsLeft = $this->course(['RemainingSessions' => 2, 'UsedSessions' => 6], 40, 6);
        $unpaid = $this->course(['Paid' => 0], 40);
        $trial = $this->course(['ClassType' => 'trial'], 40);
        $tutoring = $this->course(['SessionCount' => 0, 'UsedSessions' => 0], 40, 0);   // counter reads 0, nothing bought
        $alreadyClosed = $this->course(['closed_reason' => 'usage_settled'], 40);   // legacy Stop=0 with a reason

        $this->artisan('courses:auto-close-finished --dry-run')->expectsOutputToContain("closed=1 ")->assertSuccessful();
        $this->assertSame(0, (int) $done->fresh()->Stop, 'dry run writes nothing');

        $this->artisan('courses:auto-close-finished')->expectsOutputToContain("ids={$done->ID}")->assertSuccessful();
        $this->assertSame([1, 'completed'], [(int) $done->fresh()->Stop, $done->fresh()->closed_reason]);
        foreach ([$recent, $lessonsLeft, $unpaid, $trial, $tutoring, $alreadyClosed] as $open) {
            $this->assertSame(0, (int) $open->fresh()->Stop, "course {$open->ID} stays open");
            $this->assertSame($open->closed_reason, $open->fresh()->closed_reason);
        }
    }

    /** The shapes the #6240 review found: each looks finished by the stored counters and the old payment check. */
    public function test_a_course_that_still_needs_someone_stays_open(): void
    {
        $open = [
            'no bill, no total, only a unit price: still owes' => $this->course(['Charge' => 0, 'Paid' => 0], 40),
            'counter says 8 of 8, only 6 lessons were held' => $this->billPaid($this->course(['Paid' => 0], 40, 6)),
            'a lesson nobody marked' => $unmarked = $this->billPaid($this->course(['Paid' => 0], 40)),
            'a payment report waits for 確認入帳' => $reported = $this->billPaid($this->course(['Paid' => 0], 40)),
            'a person reopened it' => $reopened = $this->billPaid($this->course(['Paid' => 0], 40)),
        ];
        $this->lesson($unmarked, 100, 'scheduled');
        DB::table('payment_reports')->insert(['StudentID' => $reported->StudentID, 'StudentClassID' => $reported->ID,
            'reported_by_name' => 'p', 'payment_date' => now()->toDateString(), 'payment_method' => 'cash', 'reported_amount' => 8800,
            'status' => 'pending', 'report_token_hash' => str_repeat('a', 64), 'token_expires_at' => now()->addDay(),
            'created_at' => now(), 'updated_at' => now()]);
        SecurityAuditEvent::append('student_class.close_reopened', 'success', ['actor_type' => 'user', 'actor_id' => 1,
            'subject_type' => 'student_class', 'subject_id' => (int) $reopened->ID, 'campus_id' => 1], ['reason_code' => 'completed']);

        $this->artisan('courses:auto-close-finished')->expectsOutputToContain('closed=0 ')->assertSuccessful();
        foreach ($open as $why => $course) {
            $this->assertSame(0, (int) $course->fresh()->Stop, $why);
        }
    }
}
