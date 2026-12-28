<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\BillingPayableResolver;
use App\Services\SessionDeductionService;
use App\Services\StudentClassActivity;
use App\Support\AccountingCourseClarity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #6456: on a monthly (date-mode) course 暫停 and 結束 are stored apart. A plain pause keeps closed_reason null
 * (as on a count course); 結束 keeps its inferred reason. Money of a stopped month is unchanged (#6452: waits for month end).
 */
class MonthlyPauseVsEndTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-08-19 12:00:00');
        $this->campus = Campus::factory()->create();
        $this->token = $this->director((int) $this->campus->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_plain_pause_keeps_no_close_reason_and_reads_as_paused_paid_or_unpaid(): void
    {
        foreach ([['Paid' => 1], ['Paid' => 0]] as $money) {
            $course = $this->monthlyCourse($money);
            $this->lifecycle($course, ['action' => 'pause'])->assertOk()->assertJsonPath('pending_reconciliation', false);

            $course->refresh();
            $this->assertSame([1, null], [(int) $course->Stop, $course->closed_reason]);
            $this->assertNull(StudentClassActivity::historyReason($course, 0, null), 'paused, not history');
            $this->assertSame('paused', AccountingCourseClarity::lifecycle($course)['code']);
        }
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'student_class.closed')->count(), 'a pause is not a close');

        // Once the contract end date has passed, a stopped monthly course without a reason has ended: 完課 when paid,
        // 結束未收款 while money is still owed (P2-a review).
        Carbon::setTestNow('2026-09-01 09:00:00');
        $this->assertSame('completed', StudentClassActivity::historyReason($course->fresh(), 0, ['status' => 'paid']));
        $this->assertSame('settled_pending', StudentClassActivity::historyReason($course->fresh(), 0, ['status' => 'unpaid']));
        $this->assertSame('history_completed', AccountingCourseClarity::lifecycle($course->fresh())['code']);
    }

    public function test_paused_then_resumed_in_the_same_month_keeps_the_bill_untouched(): void
    {
        $course = $this->monthlyCourse();
        $invoice = $this->monthBill($course);
        $before = $invoice->fresh()->only(['TotalAmount', 'PaidAmount', 'Status', 'billing_period']);

        $this->lifecycle($course, ['action' => 'pause'])->assertOk();
        $this->assertSame('month_open', $this->resolve($course)['status'], 'stopped inside the month waits for month end (#6452)');

        $this->lifecycle($course, ['action' => 'resume'])->assertOk()->assertJsonPath('restored_count', 3);
        $course->refresh();
        $this->assertSame([0, null], [(int) $course->Stop, $course->closed_reason]);
        $this->assertSame($before, $invoice->fresh()->only(['TotalAmount', 'PaidAmount', 'Status', 'billing_period']));
        $this->assertSame(3, ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->count());
        $this->assertNotSame('month_open', $this->resolve($course)['status']);
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'student_class.close_reopened')->count());
        $this->assertSame(0, Payment::count());
    }

    public function test_resume_after_weeks_only_restores_lessons_that_can_still_be_taught(): void
    {
        $course = $this->monthlyCourse();
        $this->lifecycle($course, ['action' => 'pause'])->assertOk();

        // Three weeks later: the 21st and 25th have passed, only the 28th is still ahead.
        Carbon::setTestNow('2026-08-27 12:00:00');
        $this->lifecycle($course, ['action' => 'resume'])->assertOk()->assertJsonPath('restored_count', 1);

        $scheduled = ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->pluck('SessionDate')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $this->assertSame(['2026-08-28'], $scheduled, 'no overdue unmarked lesson is created by resuming');
    }

    public function test_resume_the_same_day_skips_a_lesson_that_already_ended_unstarted(): void
    {
        $course = $this->monthlyCourse();
        Carbon::setTestNow('2026-08-21 07:00:00');
        $early = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-08-21', 'StartTime' => '08:00', 'EndTime' => '09:00', 'Status' => 'scheduled']);
        $this->lifecycle($course, ['action' => 'pause'])->assertOk();

        Carbon::setTestNow('2026-08-21 13:00:00');
        $this->lifecycle($course, ['action' => 'resume'])->assertOk();

        $this->assertSame('cancelled', ClassSession::find($early->id)->Status, 'ended before anyone could teach it, never started: not an unmarked lesson');
        $this->assertSame(1, ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '2026-08-21')->where('Status', 'scheduled')->where('StartTime', '23:00')->count(), 'a later lesson the same day is restored');
    }

    public function test_paused_month_is_not_collected_before_month_end_and_owes_held_lessons_after(): void
    {
        $course = $this->monthlyCourse();
        $invoice = $this->monthBill($course);
        $this->lifecycle($course, ['action' => 'pause'])->assertOk();

        $open = $this->resolve($course);
        $this->assertSame(['month_open', 0], [$open['status'], $open['outstanding']]);
        $this->withHeaders($this->headers())->postJson('/api/v1/payment-reports/director-record', ['student_class_id' => $course->ID,
            'payment_date' => '2026-08-19', 'payment_method' => 'cash', 'amount' => 1650])->assertStatus(422)->assertJsonPath('code', 'month_not_ended');
        $this->withHeaders($this->headers())->postJson("/api/v1/invoices/{$invoice->id}/payments", ['Amount' => 1650])
            ->assertStatus(422)->assertJsonPath('code', 'month_not_ended');

        // Parents see no amount due while the month is open.
        $parent = app(\App\Services\ParentBalanceSummary::class)->forDashboard(collect([$course->fresh()]),
            collect([(int) $course->StudentID => ['campus_id' => (int) $this->campus->id, 'campus_name' => 'x']]), collect(), [(int) $course->ID => $open]);
        $this->assertSame([null, 'review_required'], [$parent['amount_due'], $parent['amount_due_status']]);

        // A recount (e.g. an attendance edit) does not reopen the paused course.
        SessionDeductionService::recomputeCounters((int) $course->ID);
        $this->assertSame([1, null], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason]);

        Carbon::setTestNow('2026-09-02 12:00:00');
        $ended = $this->resolve($course->fresh());
        $this->assertSame(['unpaid', 1650, (int) $invoice->id], [$ended['status'], $ended['outstanding'], $ended['current_invoice_id']]);
        $this->assertSame(0, Payment::count());
    }

    public function test_end_mid_month_keeps_the_inferred_reason(): void
    {
        $paid = $this->monthlyCourse(['Paid' => 1]);
        $course = $this->monthlyCourse();
        $this->monthBill($course);
        $this->lifecycle($course, ['action' => 'pause'])->assertOk();
        // 結束 from a paused monthly course: the same request the 結束課程 action sends.
        $this->lifecycle($course, ['action' => 'pause', 'reason' => 'settled'])->assertOk()->assertJsonPath('pending_reconciliation', true);

        $course->refresh();
        $this->assertSame([1, 'settled_pending', '2026-08-19'], [(int) $course->Stop, $course->closed_reason, substr((string) $course->EndDate, 0, 10)]);
        $this->assertSame('settled_pending', StudentClassActivity::historyReason($course, 0, null));
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.closed')->count());

        $this->lifecycle($course, ['action' => 'pause'])->assertStatus(409)->assertJsonPath('error_code', 'course_already_closed');
        $this->lifecycle($course, ['action' => 'pause', 'reason' => 'manual'])->assertStatus(422)->assertJsonPath('error_code', 'invalid_close_reason');
        $this->lifecycle($paid, ['action' => 'pause', 'reason' => 'settled'])->assertOk()->assertJsonPath('pending_reconciliation', false);
        $this->assertSame('settled', $paid->fresh()->closed_reason);

        Carbon::setTestNow('2026-08-20 09:00:00'); // past the closer's own same-day undo
        // A new 結束 is guarded like any close, paid or unpaid: 續課 or an admin, not a plain resume (#4188).
        foreach ([$paid, $course] as $ended) {
            $this->lifecycle($ended, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
            $this->assertSame(1, (int) $ended->fresh()->Stop);
        }
    }

    public function test_the_director_who_ended_it_may_undo_the_same_day(): void
    {
        $course = $this->monthlyCourse();
        $this->monthBill($course);
        $this->lifecycle($course, ['action' => 'pause', 'reason' => 'settled'])->assertOk();
        $this->lifecycle($course, ['action' => 'resume'])->assertOk();
        $this->assertSame([0, null], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason]);
    }

    public function test_an_old_pause_with_an_unmarked_close_record_still_resumes(): void
    {
        // Monthly pauses saved between 2026-12-05 and #6456 were stored as completed / settled_pending AND wrote a close
        // record without the 結束 marker. They stay resumable by any director.
        foreach (['completed', 'settled_pending'] as $reason) {
            $course = $this->monthlyCourse();
            DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => $reason]);
            \App\Models\SecurityAuditEvent::append('student_class.closed', 'success', ['actor_type' => 'user', 'actor_id' => 1,
                'subject_type' => 'student_class', 'subject_id' => $course->ID], ['reason_code' => $reason]);
            Carbon::setTestNow('2026-08-25 09:00:00');
            $this->lifecycle($course, ['action' => 'resume'])->assertOk();
            $this->assertSame([0, null], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason]);
            Carbon::setTestNow('2026-08-19 12:00:00');
        }
    }

    public function test_end_on_an_old_monthly_pause_is_recorded_and_guarded(): void
    {
        foreach (['settled_pending', 'completed'] as $reason) {
            $course = $this->monthlyCourse();
            $this->monthBill($course);
            DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => $reason]); // saved before #6456
            $this->lifecycle($course->fresh(), ['action' => 'pause', 'reason' => 'settled'])->assertOk();
            $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.closed')
                ->where('subject_ref', \App\Models\SecurityAuditEvent::ref('student_class', $course->ID))->count());

            // A close recorded on top of a close grants no same-day undo, not even to the person who pressed it.
            $this->lifecycle($course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
            Carbon::setTestNow('2026-08-20 09:00:00');
            $this->lifecycle($course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
            $this->assertSame(1, (int) $course->fresh()->Stop);
            Carbon::setTestNow('2026-08-19 12:00:00');
        }
    }

    public function test_end_on_a_monthly_row_already_closed_otherwise_never_opens_a_resume(): void
    {
        foreach (['settled', 'converted_trial'] as $reason) { // no close record (before 2026-12-05)
            $course = $this->monthlyCourse(['Paid' => 1]);
            DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => $reason]);
            $this->lifecycle($course->fresh(), ['action' => 'pause', 'reason' => 'settled'])->assertOk();
            $this->lifecycle($course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
            Carbon::setTestNow('2026-08-20 09:00:00');
            $this->lifecycle($course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
            $this->assertSame(1, (int) $course->fresh()->Stop);
            Carbon::setTestNow('2026-08-19 12:00:00');
        }
        // 退費 is terminal: neither a 結束 nor a resume touches it.
        $course = $this->monthlyCourse(['Paid' => 1]);
        DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => 'refunded']);
        $this->lifecycle($course->fresh(), ['action' => 'pause', 'reason' => 'settled'])->assertStatus(422);
        $this->lifecycle($course, ['action' => 'resume'])->assertStatus(422);
        $this->assertSame([1, 'refunded'], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason]);
    }

    public function test_a_re_close_cannot_launder_a_guarded_monthly_close_into_an_old_pause(): void
    {
        // [stored reason, Paid, bill?, re-close reason] — the re-close stores completed / settled_pending, the old-pause set.
        foreach ([['settled', 1, false, 'completed'], ['converted_trial', 1, false, 'completed'], ['settled', 0, true, 'settled']] as [$stored, $paid, $bill, $again]) {
            $course = $this->monthlyCourse(['Paid' => $paid]);
            if ($bill) {
                $this->monthBill($course);
            }
            DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => $stored]); // no close record
            $this->lifecycle($course->fresh(), ['action' => 'pause', 'reason' => $again])->assertOk();
            $this->assertContains($course->fresh()->closed_reason, ['completed', 'settled_pending'], $stored);

            $this->lifecycle($course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
            Carbon::setTestNow('2026-08-20 09:00:00');
            $this->lifecycle($course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
            $this->assertSame(1, (int) $course->fresh()->Stop);
            Carbon::setTestNow('2026-08-19 12:00:00');
        }
    }

    public function test_paused_course_with_an_earlier_unpaid_bill_reads_as_ended_unpaid_once_the_contract_is_over(): void
    {
        foreach ([[0, 'settled_pending'], [6600, 'completed']] as [$paidJuly, $expected]) {
            $course = $this->monthlyCourse(['StartDate' => '2026-07-01']);
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-07-07', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
            $july = Invoice::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-07-01',
                'DueDate' => '2026-07-15', 'TotalAmount' => 1650, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-07']);
            if ($paidJuly) {
                Payment::create(['InvoiceID' => $july->id, 'Amount' => 1650, 'PaidAt' => '2026-07-10', 'Method' => 'cash']);
                $july->update(['PaidAmount' => 1650, 'Status' => 'paid']);
            }
            Invoice::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-08-01',
                'DueDate' => '2026-08-15', 'TotalAmount' => 1650, 'PaidAmount' => 1650, 'Status' => 'paid', 'billing_period' => '2026-08']);
            Payment::create(['InvoiceID' => Invoice::query()->where('StudentClassID', $course->ID)->where('billing_period', '2026-08')->value('id'),
                'Amount' => 1650, 'PaidAt' => '2026-08-05', 'Method' => 'cash']);
            $this->lifecycle($course, ['action' => 'pause'])->assertOk();

            Carbon::setTestNow('2026-09-05 12:00:00'); // contract end date (08-31) has passed
            $verdict = app(StudentClassActivity::class)->evaluate(collect([$course->fresh()]))[(int) $course->ID];
            $this->assertSame([$expected, false], [$verdict['history_reason'], $verdict['is_active_course']], "July paid: {$paidJuly}");
            Carbon::setTestNow('2026-08-19 12:00:00');
        }
    }

    public function test_old_monthly_rows_stored_as_completed_keep_todays_behaviour(): void
    {
        foreach (['completed', 'settled_pending'] as $reason) {
            $course = $this->monthlyCourse();
            $this->monthBill($course);
            ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->update(['Status' => 'cancelled', 'Note' => ' [暫停取消]']);
            DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => $reason]);
            $course->refresh();

            $this->assertSame($reason, StudentClassActivity::historyReason($course, 0, null));
            $this->assertSame('month_open', $this->resolve($course)['status'], 'money as #6452');
            $this->lifecycle($course, ['action' => 'pause'])->assertStatus(409)->assertJsonPath('error_code', 'course_already_closed');
            // It may be an old pause: it still resumes without an admin.
            $this->lifecycle($course, ['action' => 'resume'])->assertOk()->assertJsonPath('restored_count', 3);
            $this->assertSame([0, null], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason]);
        }
    }

    public function test_an_ended_course_that_owes_again_stays_ended(): void
    {
        // Closed 結案 by a path that wrote no record (before the close records existed), then its payment is taken back.
        $course = $this->monthlyCourse(['Stop' => 1, 'Paid' => 1, 'closed_reason' => 'settled']);
        \App\Services\Billing\CollectionTarget::unsettle($course, null, false);

        $this->assertSame('settled_pending', $course->fresh()->closed_reason);
        $this->assertTrue(StudentClass::hasRecordedEnd((int) $course->ID), 'the end is recorded before the reason changes');
        $this->lifecycle($course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
    }

    public function test_a_paid_unrecorded_close_becomes_settled_and_stays_guarded(): void
    {
        // A monthly close with no end record is not proof of an old pause (billing catch-up contracts look the same):
        // once paid it is 結案, guarded like any other.
        $course = $this->monthlyCourse(['Stop' => 1, 'closed_reason' => 'settled_pending']);
        $bill = $this->monthBill($course); // one lesson was taught: the month owes 1650
        $bill->update(['TotalAmount' => 1650, 'PaidAmount' => 1650, 'Status' => 'paid']);
        Payment::create(['InvoiceID' => $bill->id, 'Amount' => 1650, 'PaidAt' => '2026-08-19', 'Method' => 'cash']);
        Carbon::setTestNow('2026-09-05 12:00:00'); // a stopped month settles once it is over (#6452)
        \App\Services\Billing\CollectionTarget::settle($course->fresh(), null, 'paid', false, '2026-08-19');

        $this->assertSame([1, 'settled'], [(int) $course->fresh()->Paid, $course->fresh()->closed_reason]);
        $this->lifecycle($course, ['action' => 'resume'])->assertStatus(409);
    }

    public function test_the_general_edit_cannot_reopen_an_ended_course_or_change_its_billing_mode(): void
    {
        $course = $this->monthlyCourse();
        $this->lifecycle($course, ['action' => 'pause', 'reason' => 'settled'])->assertOk();
        $before = $course->fresh()->only(['Stop', 'closed_reason', 'ScheduleMode']);

        $this->putJson("/api/v1/student-classes/{$course->ID}", ['payment_type' => 'monthly', 'memo' => 'note'], $this->headers())
            ->assertOk(); // an ordinary edit that repeats the same mode still works
        foreach ([['status' => 'active'], ['payment_type' => 'session']] as $body) {
            $this->putJson("/api/v1/student-classes/{$course->ID}", $body, $this->headers())
                ->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
            $this->assertSame($before, $course->fresh()->only(['Stop', 'closed_reason', 'ScheduleMode']));
        }
    }

    public function test_end_on_an_early_settled_course_keeps_its_usage_lock(): void
    {
        $course = $this->monthlyCourse();
        DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => 'contract_amended']);
        $this->lifecycle($course, ['action' => 'pause', 'reason' => 'settled'])->assertStatus(409)->assertJsonPath('error_code', 'course_already_closed');

        $this->assertSame('contract_amended', $course->fresh()->closed_reason);
        $this->assertTrue($course->fresh()->isUsageSettlementLocked());
    }

    public function test_undoing_an_end_pressed_on_a_paused_course_goes_back_to_paused(): void
    {
        $course = $this->monthlyCourse();
        $this->lifecycle($course, ['action' => 'pause'])->assertOk();
        $this->lifecycle($course, ['action' => 'pause', 'reason' => 'settled'])->assertOk();
        $this->lifecycle($course, ['action' => 'resume'])->assertOk();

        $this->assertSame([1, null], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason], 'paused again, not running');
        $this->assertSame('2026-08-31', substr((string) $course->fresh()->EndDate, 0, 10), 'the end date the 結束 pulled to today is back');
        Carbon::setTestNow('2026-08-20 12:00:00');
        $this->assertTrue(StudentClass::isPausedMonthly($course->fresh()), 'still paused the next day');
        $this->lifecycle($course, ['action' => 'resume'])->assertOk();
        $this->assertSame(0, (int) $course->fresh()->Stop);
    }

    public function test_undo_then_resume_of_a_count_course_ends_on_its_last_lesson_again(): void
    {
        $course = $this->monthlyCourse();
        DB::table('StudentClass')->where('ID', $course->ID)->update(['ScheduleMode' => 'count', 'SessionCount' => 4, 'RemainingSessions' => 3, 'Paid' => 1]);
        $this->lifecycle($course, ['action' => 'pause'])->assertOk();
        $this->lifecycle($course, ['action' => 'pause', 'reason' => 'settled', 'forfeit_remaining' => true])->assertOk();
        $this->lifecycle($course, ['action' => 'resume'])->assertOk(); // undo: paused again
        $this->lifecycle($course, ['action' => 'resume'])->assertOk(); // running again

        $course->refresh();
        $last = substr((string) ClassSession::where('StudentClassID', $course->ID)->where('Status', '!=', 'cancelled')->max('SessionDate'), 0, 10);
        $this->assertSame(0, (int) $course->Stop);
        $this->assertGreaterThanOrEqual($last, substr((string) $course->EndDate, 0, 10), 'no live lesson sits after the contract end');
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_monthly_receipt_reversal_and_retry_do_not_reopen_an_end_or_duplicate_money(bool $legacy): void
    {
        $course = $this->monthlyCourse();
        $bill = $this->monthBill($course);
        if ($legacy) {
            // Already closed before dedicated end events were recorded.
            DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => 'settled_pending']);
            ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->update(['Status' => 'cancelled']);
        } else {
            $this->lifecycle($course, ['action' => 'pause', 'reason' => 'settled'])->assertOk();
        }
        $bill->update(['TotalAmount' => 1650]); // only one lesson was held
        $this->assertSame(!$legacy, StudentClass::hasRecordedEnd((int) $course->ID));
        $this->assertSame('settled_pending', $course->fresh()->closed_reason);
        Carbon::setTestNow('2026-09-05 12:00:00');

        $id = $this->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $course->ID, 'payment_date' => '2026-09-05',
            'payment_method' => 'cash', 'amount' => 1650,
        ], $this->headers())->assertOk()->json('report_id');
        $uri = "/api/v1/payment-reports/{$id}";
        $this->putJson("{$uri}/confirm", [], $this->headers())->assertOk();
        $this->assertSame('paid', $bill->fresh()->Status);
        $this->assertSame(1650, (int) $bill->payments()->sum('Amount'));
        $this->assertSame([1, 'settled'], [(int) $course->fresh()->Paid, $course->fresh()->closed_reason]);

        $undo = ['void_reason' => 'Synthetic reversal'];
        $this->putJson("{$uri}/void", $undo, $this->headers())->assertOk();
        $this->putJson("{$uri}/void", $undo, $this->headers())->assertStatus(422);
        $this->assertSame(['unpaid', 0], [$bill->fresh()->Status, (int) $bill->fresh()->PaidAmount]);
        $this->assertSame(2, $bill->payments()->count());
        $this->assertSame(0, (int) $bill->payments()->sum('Amount'));
        $this->assertSame(1, Invoice::where('StudentClassID', $course->ID)->count());
        $this->assertTrue(StudentClass::hasRecordedEnd((int) $course->ID));
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.closed')->count());
        $this->putJson("/api/v1/student-classes/{$course->ID}", [
            'payment_type' => 'monthly', 'memo' => 'Corrected note',
        ], $this->headers())->assertOk();
        $this->lifecycle($course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
        $fresh = $course->fresh();
        $this->assertSame([1, 0, 'settled_pending'], [(int) $fresh->Stop, (int) $fresh->Paid, $fresh->closed_reason]);
        $this->assertSame(1650, (int) $this->resolve($fresh)['outstanding']);
    }

    public function test_monthly_same_day_undo_belongs_to_the_closer_and_restores_the_pause_once(): void
    {
        $course = $this->monthlyCourse();
        $this->lifecycle($course, ['action' => 'pause'])->assertOk();
        $this->lifecycle($course, ['action' => 'pause', 'reason' => 'settled'])->assertOk();
        $closed = $course->fresh()->only(['Stop', 'EndDate', 'closed_reason', 'Paid']);
        $another = $this->director((int) $this->campus->id);
        $this->postJson("/api/v1/student-classes/{$course->ID}/pause", ['action' => 'resume'],
            ['Authorization' => "Bearer {$another}"])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
        $this->assertEquals($closed, $course->fresh()->only(['Stop', 'EndDate', 'closed_reason', 'Paid']));
        $this->assertTrue(StudentClass::hasRecordedEnd((int) $course->ID));

        $this->lifecycle($course, ['action' => 'resume'])->assertOk()->assertJsonPath('restored_count', 0);
        $this->assertTrue(StudentClass::isPausedMonthly($course->fresh()));
        $this->assertFalse(StudentClass::hasRecordedEnd((int) $course->ID));
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.close_reopened')->count());
        $this->assertSame(0, ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->count());
        $this->assertSame(0, Payment::count());
    }

    public function test_another_campus_cannot_pause_or_end_the_course(): void
    {
        $course = $this->monthlyCourse();
        $other = $this->director((int) Campus::factory()->create()->id);
        foreach ([['action' => 'pause'], ['action' => 'pause', 'reason' => 'settled']] as $body) {
            $this->postJson("/api/v1/student-classes/{$course->ID}/pause", $body, ['Authorization' => "Bearer {$other}"])->assertStatus(403);
        }
        $this->assertSame([0, null], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason]);
    }

    /** One lesson held on 08-04, three still to come; contract 08-01..08-31, NT$1,650 a lesson. */
    private function monthlyCourse(array $attrs = []): StudentClass
    {
        $student = Student::create(['name' => 'Monthly pause fixture', 'CampusID' => $this->campus->id, 'ClassID' => 1,
            'SchoolName' => 'Test School', 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create($attrs + [
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31', 'TotalHours' => 8, 'Charge' => 6600, 'Paid' => 0, 'Rate' => 1650,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'date', 'SessionCount' => 0, 'SessionDuration' => 120,
            'RemainingSessions' => 0, 'UsedSessions' => 0, 'ClassType' => 'one_on_one', 'settlement_day' => 1, 'monthly_sessions' => 4,
        ]);
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-08-04', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        foreach (['2026-08-21', '2026-08-25', '2026-08-28'] as $d) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $d, 'StartTime' => '23:00', 'EndTime' => '23:30', 'Status' => 'scheduled']);
        }

        return $course;
    }

    private function monthBill(StudentClass $course): Invoice
    {
        return Invoice::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-08-01',
            'DueDate' => '2026-08-15', 'TotalAmount' => 6600, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-08']);
    }

    private function resolve(StudentClass $course): array
    {
        $course = $course->fresh();

        return app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([(int) $course->ID], [$course])[(int) $course->ID];
    }

    private function lifecycle(StudentClass $course, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/student-classes/{$course->ID}/pause", $body, ['Authorization' => "Bearer {$this->token}"]);
    }

    private function headers(): array
    {
        return ['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'];
    }

    private function director(int $campusId): string
    {
        $user = User::create(['LoginName' => 'monthly-pause-' . uniqid() . '@example.com', 'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => '0900000000']);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addYears(2)]);

        return $token;
    }
}
