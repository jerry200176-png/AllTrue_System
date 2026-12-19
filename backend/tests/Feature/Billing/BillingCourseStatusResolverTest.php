<?php

namespace Tests\Feature\Billing;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\BillingPayableResolver;
use App\Services\InvoiceAmountReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F7 S1: course-level contract of BillingPayableResolver::courseStatusesByStudentClassIds (additive). */
class BillingCourseStatusResolverTest extends TestCase
{
    use RefreshDatabase;

    /** @param list<array{0:string,1:int,2:string,3:list<array{0:int,1:string}>}> $invoices [period, total, status, [[amount, method]]] */
    private function course(array $invoices, array $attrs = [], array $sessions = []): StudentClass
    {
        $student = Student::create(['name' => 'S1 resolver', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $date = ($attrs['ScheduleMode'] ?? 'count') === 'date';
        $course = StudentClass::create($attrs + [
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => $date ? '2026-07-01' : '2026-08-01', 'EndDate' => $date ? '2026-08-31' : null, 'TotalHours' => 20,
            'Charge' => 10000, 'Paid' => 0, 'Rate' => 1500, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
            'SessionCount' => $date ? 0 : 10, 'SessionDuration' => 120, 'RemainingSessions' => 2, 'UsedSessions' => 0,
            'ClassType' => 'one_on_one', 'LearnTimeID' => null,
        ]);
        foreach ($sessions as $d) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $d, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        }
        foreach ($invoices as [$period, $total, $status, $payments]) {
            $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => "$period-01", 'DueDate' => "$period-15",
                'TotalAmount' => $total, 'PaidAmount' => 0, 'Status' => $status, 'billing_period' => $period]);
            foreach ($payments as [$amount, $method]) {
                Payment::create(['InvoiceID' => $invoice->id, 'Amount' => $amount, 'PaidAt' => "$period-05", 'Method' => $method]);
            }
        }

        return $course;
    }

    private function resolve(StudentClass $course): array
    {
        return app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([(int) $course->ID], [$course])[(int) $course->ID];
    }

    public function test_kernel_does_not_net_mixed_reversal_encodings(): void
    {
        $course = $this->course([['2026-08', 10000, 'unpaid', [[10000, 'cash'], [-6000, 'cash'], [4000, 'void']]]]);
        $invoice = Invoice::query()->where('StudentClassID', $course->ID)->firstOrFail();

        $this->assertSame(0, app(InvoiceAmountReconciliationService::class)->resolve($invoice, $course)['net_applied']);
    }

    public function test_overpaid_is_capped_in_applied_and_reported(): void
    {
        $r = $this->resolve($this->course([['2026-08', 10000, 'paid', [[6000, 'cash'], [6000, 'cash']]]]));

        $this->assertSame(['paid', 10000, 10000, 0, 2000, 'invoice'], [$r['status'], $r['payable_total'], $r['applied'], $r['outstanding'], $r['overpaid'], $r['source']]);
    }

    public function test_monthly_oldest_unsettled_period_wins_and_july_receipt_does_not_pay_august(): void
    {
        $course = $this->course([
            ['2026-07', 6000, 'paid', [[6000, 'cash']]],
            ['2026-08', 6000, 'unpaid', []],
        ], ['ScheduleMode' => 'date', 'Charge' => 6000], ['2026-08-03', '2026-08-06', '2026-08-10', '2026-08-13', '2026-08-17']);
        $r = $this->resolve($course);

        // #3333: unpaid invoice with no net payment => confirmed sessions x rate (5 x 1500), July receipt stays on July.
        // Founder 2026-11-19: an unpaid bill of an ended period is plainly owed at that total, not a review.
        $this->assertSame(['unpaid', 13500, 6000, 7500], [$r['status'], $r['payable_total'], $r['applied'], $r['outstanding']]);
        $this->assertSame(['paid', 'unpaid'], array_column($r['periods'], 'status'));
        $this->assertSame($r['periods'][1]['invoice_ids'][0], $r['current_invoice_id']);
    }

    /** in-app #680: stopped mid-month, 1 lesson held, the rest cancelled, one unpaid NT$6,600 bill for the whole month. */
    private function stoppedMidMonth(): StudentClass
    {
        $attrs = ['ScheduleMode' => 'date', 'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31', 'Charge' => 6600, 'Rate' => 1650,
            'Stop' => 1, 'closed_reason' => 'settled_pending'];
        $course = $this->course([['2026-08', 6600, 'unpaid', []]], $attrs, ['2026-08-04']);
        foreach (['2026-08-21', '2026-08-25', '2026-08-28'] as $d) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $d, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'cancelled']);
        }

        return $course;
    }

    private function directorHeaders(): array
    {
        $user = \App\Models\User::create(['LoginName' => 'director-680@example.com', 'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => '0912345678']);
        \App\Models\UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addYears(2)]);

        return ['Authorization' => "Bearer $token", 'Accept' => 'application/json'];
    }

    public function test_course_stopped_inside_a_running_month_waits_for_month_end_not_a_review(): void // Founder 2026-12-19 option A
    {
        \Illuminate\Support\Carbon::setTestNow('2026-08-19 12:00:00');
        try {
            $course = $this->stoppedMidMonth();
            $invoiceId = (int) Invoice::query()->where('StudentClassID', $course->ID)->value('id');
            $open = $this->resolve($course);
            $this->assertSame(['month_open', 0, 0, null], [$open['status'], $open['payable_total'], $open['outstanding'], $open['current_invoice_id']]);
            $this->assertSame('month_open', $open['periods'][0]['status']);
            $this->assertTrue(BillingPayableResolver::isMonthOpenBill($open, $invoiceId));
            $this->assertFalse(BillingPayableResolver::isAmountPendingConfirmation($course, $open), 'not 金額待確認 (review)');
            $this->assertArrayHasKey((int) $course->ID, app(BillingPayableResolver::class)->settledCourseIds([$course], 'test'), 'never chased');
            $this->assertSame('month_open', app(\App\Services\Billing\RecordGate::class)->courseMoneyBlockReason((int) $course->ID, 0));

            // Nothing is collected or quoted before month end.
            $headers = $this->directorHeaders();
            $this->withHeaders($headers)->postJson("/api/v1/invoices/$invoiceId/payments", ['Amount' => 1650])
                ->assertStatus(422)->assertJsonPath('code', 'month_not_ended');
            $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', ['student_class_id' => $course->ID,
                'payment_date' => '2026-08-19', 'payment_method' => 'cash', 'amount' => 1650])->assertStatus(422)->assertJsonPath('code', 'month_not_ended');
            $this->withHeaders($headers)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")->assertStatus(422)->assertJsonPath('code', 'month_not_ended');
            $this->withHeaders($headers)->getJson("/api/v1/invoices/$invoiceId/slip-data")->assertOk()->assertJsonPath('amount_pending_confirmation', true);
            $this->withHeaders($headers)->getJson('/api/v1/alerts/tuition?branch_id=1')->assertOk()->assertJsonMissing(['id' => (int) $course->ID]);
            $ledger = $this->withHeaders($headers)->getJson("/api/v1/accounting/ledger?student_class_id={$course->ID}")->assertOk();
            $this->assertSame(['month_open', 0], [$ledger->json('invoices.0.status'), $ledger->json('invoices.0.outstanding_amount')]);
            $this->assertSame('month_not_ended', $ledger->json('courses.0.record_block.code'), 'the ledger card does not offer 登記這筆');
            $this->assertSame([0, 0], [$ledger->json('summary.invoice_total'), $ledger->json('summary.outstanding_total')], 'not billed money yet');
            $this->assertSame(0, Payment::query()->count());

            // Parents see no amount due, as for any amount still to be confirmed.
            $parent = app(\App\Services\ParentBalanceSummary::class)->forDashboard(collect([$course]),
                collect([(int) $course->StudentID => ['campus_id' => 1, 'campus_name' => 'x']]), collect(), [(int) $course->ID => $open]);
            $this->assertSame([null, 'review_required', null], [$parent['amount_due'], $parent['amount_due_status'], $parent['invoices'][0]['amount_due']]);

            // After month end the existing rule owes the held lessons.
            \Illuminate\Support\Carbon::setTestNow('2026-09-02 12:00:00');
            $ended = $this->resolve($course->fresh());
            $this->assertSame(['unpaid', 1650, 1650, $invoiceId], [$ended['status'], $ended['payable_total'], $ended['outstanding'], $ended['current_invoice_id']]);
            $this->assertNull(app(\App\Services\Billing\RecordGate::class)->courseMoneyBlockReason((int) $course->ID, 0));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_a_month_open_bill_is_refused_by_bill_even_while_an_older_month_owes(): void // #680 security review
    {
        \Illuminate\Support\Carbon::setTestNow('2026-08-19 12:00:00');
        try {
            $course = $this->course([['2026-07', 6600, 'unpaid', []], ['2026-08', 6600, 'unpaid', []]], ['ScheduleMode' => 'date', 'StartDate' => '2026-07-01',
                'EndDate' => '2026-08-31', 'Charge' => 6600, 'Rate' => 1650, 'Stop' => 1, 'closed_reason' => 'settled_pending', 'Paid' => 1], ['2026-07-07', '2026-08-04']);
            foreach (['2026-08-21', '2026-08-25'] as $d) {
                ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $d, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'cancelled']);
            }
            [$july, $august] = Invoice::query()->where('StudentClassID', $course->ID)->orderBy('billing_period')->pluck('id')->map(fn ($id) => (int) $id)->all();
            $verdict = $this->resolve($course);
            $this->assertSame(['unpaid', 1650, $july], [$verdict['status'], $verdict['outstanding'], $verdict['current_invoice_id']], 'July still owes');
            $this->assertTrue(BillingPayableResolver::isMonthOpenBill($verdict, $august));

            $headers = $this->directorHeaders();
            $record = ['student_class_id' => $course->ID, 'payment_date' => '2026-08-19', 'payment_method' => 'cash', 'amount' => 1650];
            $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', $record + ['invoice_id' => $august])
                ->assertStatus(422)->assertJsonPath('code', 'month_not_ended');
            $this->withHeaders($headers)->postJson("/api/v1/invoices/$august/payments", ['Amount' => 1650])
                ->assertStatus(422)->assertJsonPath('code', 'month_not_ended');
            $report = \App\Models\PaymentReport::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'InvoiceID' => $august,
                'reported_by_name' => 't', 'payment_date' => '2026-08-19', 'payment_method' => 'cash', 'reported_amount' => 1650, 'status' => 'pending',
                'report_token_hash' => hash('sha256', 'month-open-confirm'), 'token_expires_at' => now()->addDay()]);
            $this->withHeaders($headers)->putJson("/api/v1/payment-reports/{$report->id}/confirm")->assertStatus(422)->assertJsonPath('code', 'month_not_ended');
            $report->delete();
            // Legacy 補登 (Paid=1, no receipt) skips the course gate; the bill it names is still refused.
            $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', $record + ['invoice_id' => $august,
                'legacy_flag_backfill' => true, 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()])->assertStatus(422)->assertJsonPath('code', 'month_not_ended');
            $this->assertSame(0, Payment::query()->count());

            // The older month is still collected as usual.
            $this->withHeaders($headers)->postJson("/api/v1/invoices/$july/payments", ['Amount' => 1650])->assertSuccessful();
            $this->assertSame([$july], Payment::query()->pluck('InvoiceID')->map(fn ($id) => (int) $id)->all());
            $this->assertSame('month_open', $this->resolve($course->fresh())['status'], 'July paid; August still waits for month end');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_parent_report_and_legacy_backfill_refuse_a_month_open_course(): void // #680 security review
    {
        \Illuminate\Support\Carbon::setTestNow('2026-08-19 12:00:00');
        try {
            $course = $this->stoppedMidMonth();
            $tokens = app(\App\Services\PaymentReportTokenService::class);
            $submit = app(\App\Http\Controllers\PaymentReportController::class)->submit(\Illuminate\Http\Request::create('/x', 'POST', [
                'token' => $tokens->generate($course->ID, 1)['token'], 'payment_date' => '2026-08-19', 'payment_method' => 'cash', 'reported_amount' => 1650]), $tokens);
            $this->assertSame([422, 'month_not_ended'], [$submit->getStatusCode(), $submit->getData(true)['code'] ?? null]);
            $this->assertSame(0, \App\Models\PaymentReport::query()->count());

            $course->update(['Paid' => 1]);
            $this->withHeaders($this->directorHeaders())->postJson('/api/v1/payment-reports/director-record', ['student_class_id' => $course->ID,
                'payment_date' => '2026-08-19', 'payment_method' => 'cash', 'amount' => 1650, 'legacy_flag_backfill' => true, 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()])
                ->assertStatus(422)->assertJsonPath('code', 'month_not_ended');
            $this->assertSame(0, Payment::query()->count());
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_paused_then_resumed_in_the_same_month_runs_as_a_normal_month(): void // Founder 2026-12-19 (#680 review)
    {
        \Illuminate\Support\Carbon::setTestNow('2026-08-19 12:00:00');
        try {
            $course = $this->stoppedMidMonth();
            $course->update(['closed_reason' => 'completed']); // a 暫停 writes Stop=1 too
            $this->assertSame('month_open', $this->resolve($course->fresh())['status'], 'while paused nothing is collected short');

            // Resume restores the cancelled lessons: the month runs normally and the whole bill is owed.
            $course->update(['Stop' => 0, 'closed_reason' => null]);
            ClassSession::query()->where('StudentClassID', $course->ID)->where('Status', 'cancelled')->update(['Status' => 'scheduled']);
            $resumed = $this->resolve($course->fresh());
            $this->assertSame('review_required', $resumed['status'], 'same verdict as any running month (main)');
            $this->assertNull(app(\App\Services\Billing\RecordGate::class)->courseMoneyBlockReason((int) $course->ID, 0));
            $svc = app(\App\Services\MonthlyPeriodPaymentService::class);
            $shown = $svc->forDisplay($svc->batch(collect([$course->fresh()]))[(int) $course->ID]);
            $this->assertSame([false, 6600, 'unpaid'], [$shown['review_required'], $shown['periods'][0]['charge'], $shown['periods'][0]['payment_status']]);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_stopped_mid_month_keeps_review_when_another_reason_or_an_undecided_lesson_remains(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-08-19 12:00:00');
        try {
            $course = $this->stoppedMidMonth();
            $undecided = ClassSession::query()->where('StudentClassID', $course->ID)->where('SessionDate', '2026-08-21')->first();
            $undecided->update(['Status' => 'scheduled']);
            $this->assertSame('review_required', $this->resolve($course->fresh())['status'], 'a lesson still to come can change the total');
            $undecided->update(['Status' => 'cancelled']);
            // An issued month bill carries its service dates; a 結案 that pulls the end date back keeps the existing review rule.
            \App\Models\InvoiceItem::create(['InvoiceID' => Invoice::query()->where('StudentClassID', $course->ID)->value('id'), 'StudentClassID' => $course->ID,
                'Description' => '8月', 'Amount' => 6600, 'PeriodStart' => '2026-08-01', 'PeriodEnd' => '2026-08-31']);
            $this->assertSame('month_open', $this->resolve($course->fresh())['status'], 'completed or paused, end date kept');
            $course->update(['EndDate' => '2026-08-04']);
            $r = $this->resolve($course->fresh());
            $this->assertSame('review_required', $r['status']);
            $this->assertContains('item_period_outside_contract', $r['review_reasons']);
            $course->update(['EndDate' => '2026-08-31']);

            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-07-20', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
            $r = $this->resolve($course->fresh());
            $this->assertSame('review_required', $r['status'], 'a lesson outside the contract dates keeps its review');
            $this->assertContains('outside_contract_sessions', $r['review_reasons']);
            $this->assertContains('amount_discrepancy', $r['review_reasons'], 'the bill stays the mismatch it is today');
            $this->assertSame([1650, 1650], [$r['payable_total'], $r['outstanding']], 'same amount as today, nothing hidden');
            $this->assertFalse(BillingPayableResolver::isMonthOpenBill($r, (int) Invoice::query()->where('StudentClassID', $course->ID)->value('id')));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_legacy_flag_counts_only_without_a_non_void_invoice(): void
    {
        $legacy = $this->resolve($this->course([], ['Paid' => 1]));
        $this->assertSame(['paid', 'legacy_flag', null, 10000], [$legacy['status'], $legacy['source'], $legacy['current_invoice_id'], $legacy['applied']]);

        $voidOnly = $this->resolve($this->course([['2026-08', 10000, 'void', []]], ['Paid' => 1]));
        $this->assertSame('legacy_flag', $voidOnly['source']);

        $flagged = $this->resolve($this->course([['2026-08', 10000, 'unpaid', []]], ['Paid' => 1]));
        $this->assertSame(['unpaid', 'invoice'], [$flagged['status'], $flagged['source']]);

        $none = $this->resolve($this->course([]));
        $this->assertSame(['unbilled', 'none', 10000], [$none['status'], $none['source'], $none['outstanding']]);
    }

    public function test_tutoring_and_zero_fee_are_free_before_any_invoice_or_flag(): void
    {
        $tutoring = $this->resolve($this->course([['2026-08', 5000, 'paid', [[5000, 'cash']]]], ['ClassType' => 'tutoring']));
        $zeroFee = $this->resolve($this->course([], ['Charge' => 0, 'Rate' => 0, 'Paid' => 1]));
        $this->assertSame(['free', 0, 0], [$tutoring['status'], $tutoring['payable_total'], $tutoring['outstanding']]);
        $this->assertSame('free', $zeroFee['status']);

        // A zero Charge/Rate course that still carries a real invoice is billed, not free.
        $billed = $this->resolve($this->course([['2026-08', 5000, 'unpaid', []]], ['Charge' => 0, 'Rate' => 0]));
        $this->assertSame(['unpaid', 5000], [$billed['status'], $billed['outstanding']]);
    }

    public function test_multi_month_date_course_without_invoice_is_review_required_even_with_legacy_flag(): void
    {
        $r = $this->resolve($this->course([], ['ScheduleMode' => 'date', 'Paid' => 1], ['2026-07-03', '2026-08-04']));

        $this->assertSame(['review_required', 'none'], [$r['status'], $r['source']]);
    }

    public function test_period_engine_review_required_is_preserved(): void
    {
        // July-August contract with only a paid July invoice: B15 coverage gap (ambiguous), no unattributed row.
        $r = $this->resolve($this->course([['2026-07', 6000, 'paid', [[6000, 'cash']]]], ['ScheduleMode' => 'date', 'Charge' => 6000]));

        $this->assertSame('review_required', $r['status']);
    }

    public function test_current_invoice_is_an_unsettled_one_when_a_period_has_several(): void
    {
        $course = $this->course([['2026-08', 4000, 'unpaid', []], ['2026-08', 6000, 'paid', [[6000, 'cash']]]]);
        $r = $this->resolve($course);

        $this->assertSame('partial', $r['status']);
        $this->assertSame((int) Invoice::query()->where('StudentClassID', $course->ID)->where('TotalAmount', 4000)->value('id'), $r['current_invoice_id']);
    }

    public function test_default_path_loads_package_state_without_per_course_queries(): void
    {
        $ids = [];
        foreach (range(1, 6) as $i) {
            $course = $this->course([]);
            $pkg = \App\Models\CoursePackage::create(['student_id' => $course->StudentID, 'campus_id' => 1, 'name' => "p$i", 'billing_mode' => 'count',
                'total_sessions' => 10, 'remaining_sessions' => 10, 'used_sessions' => 0, 'rate' => 1000, 'rate_unit' => 'session',
                'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true]);
            $course->update(['PackageID' => $pkg->id]);
            $ids[] = (int) $course->ID;
        }
        $count = function (array $subset): int {
            \Illuminate\Support\Facades\DB::flushQueryLog();
            \Illuminate\Support\Facades\DB::enableQueryLog();
            app(BillingPayableResolver::class)->courseStatusesByStudentClassIds($subset);

            return count(\Illuminate\Support\Facades\DB::getQueryLog());
        };

        $this->assertSame($count(array_slice($ids, 0, 1)), $count($ids));
        $this->assertSame('paid', app(BillingPayableResolver::class)->courseStatusesByStudentClassIds($ids)[$ids[0]]['status']);
    }

    public function test_positive_charge_with_only_a_zero_value_invoice_is_not_settled(): void
    {
        $r = $this->resolve($this->course([['2026-08', 0, 'paid', []]], ['Charge' => 10000]));

        $this->assertSame('review_required', $r['status']);
    }

    public function test_unknown_course_ids_are_omitted_not_free(): void
    {
        $this->assertSame([], app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([987654]));
    }

    public function test_package_member_with_zero_charge_is_not_free(): void
    {
        $member = fn (bool $paid) => (function () use ($paid) {
            $course = $this->course([], ['Charge' => 0, 'Rate' => 0]);
            $pkg = \App\Models\CoursePackage::create(['student_id' => $course->StudentID, 'campus_id' => 1, 'name' => 'pz', 'billing_mode' => 'count',
                'total_sessions' => 10, 'remaining_sessions' => 10, 'used_sessions' => 0, 'rate' => 1000, 'rate_unit' => 'session',
                'class_type' => 'one_on_one', 'paid' => $paid, 'stop' => false, 'enabled' => true]);
            $course->update(['PackageID' => $pkg->id]);

            return $this->resolve($course->fresh());
        })();

        $this->assertSame('review_required', $member(false)['status']);
        $this->assertSame('paid', $member(true)['status']);
    }

    public function test_zero_charge_positive_rate_legacy_course_is_review_required(): void
    {
        foreach ([0, 1] as $paid) {
            $this->assertSame('review_required', $this->resolve($this->course([], ['Charge' => 0, 'Rate' => 1500, 'Paid' => $paid]))['status']);
        }
    }

    public function test_zero_columns_do_not_hide_a_monthly_review_verdict_as_free(): void
    {
        // Raw Charge/Rate are 0 but the period engine (sessions in two months, no invoice) demands review.
        $r = $this->resolve($this->course([], ['ScheduleMode' => 'date', 'Charge' => 0, 'Rate' => 0], ['2026-07-03', '2026-08-04']));

        $this->assertSame('review_required', $r['status']);
    }

    public function test_zero_value_invoice_does_not_settle_a_zero_charge_positive_rate_course(): void
    {
        $r = $this->resolve($this->course([['2026-08', 0, 'paid', []]], ['Charge' => 0, 'Rate' => 1500]));

        $this->assertSame('review_required', $r['status']);
    }
}
