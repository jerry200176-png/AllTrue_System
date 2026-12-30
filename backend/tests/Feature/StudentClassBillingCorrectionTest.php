<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentReport;
use App\Models\SecurityAuditEvent;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Billing\BillingCountIncreasePlan;
use App\Services\Scheduling\ContractSessionSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudentClassBillingCorrectionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Retirable surplus reservations are scheduled rows dated on or after
     * "today" in the app timezone (Asia/Taipei). Tests whose fixtures use
     * literal future dates pin the clock before them; otherwise they go red
     * once Taipei's calendar passes a fixture date (2026-10-16 00:00 Taipei =
     * 2026-10-15T16:00Z broke the quota-sequence test). Laravel's tearDown
     * resets the test clock.
     */
    private function pinClockBeforeFixtureDates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-25 10:00:00', 'Asia/Taipei'));
    }

    public function test_full_receipt_reversal_allows_an_eligible_trial_obligation_correction_and_repayment(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['Rate' => 500, 'Charge' => 8000, 'SessionCount' => 16,
            'RemainingSessions' => 16, 'UsedSessions' => 0, 'TotalHours' => 32]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID,
            'IssueDate' => '2026-09-01', 'TotalAmount' => 8000, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID,
            'Description' => 'Synthetic trial correction', 'Amount' => 8000]);
        $body = ['student_class_id' => $course->ID, 'invoice_id' => $invoice->id,
            'payment_date' => '2026-09-02', 'payment_method' => 'cash', 'amount' => 8000];
        $original = $this->withToken($token)->postJson('/api/v1/payment-reports/director-record', $body)->assertOk()->json('report_id');
        $this->withToken($token)->putJson("/api/v1/payment-reports/{$original}/confirm")->assertOk();
        $this->withToken($token)->putJson("/api/v1/payment-reports/{$original}/void", ['void_reason' => 'Synthetic mistaken receipt'])->assertOk();
        $correction = ['new_session_count' => 1, 'new_charge' => 500, 'reason' => 'Synthetic verified trial obligation'];
        $preview = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", $correction + ['preview' => true])->assertOk();
        $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction",
            $correction + ['confirmation_token' => $preview->json('confirmation_token')])->assertOk();
        $this->assertSame([8000, -8000], DB::table('Payment')->where('InvoiceID', $invoice->id)->orderBy('id')->pluck('Amount')->map(fn ($v) => (int) $v)->all());
        $body['amount'] = 500;
        $replacement = $this->withToken($token)->postJson('/api/v1/payment-reports/director-record', $body)->assertOk()->json('report_id');
        $this->assertSame(2, DB::table('Payment')->where('InvoiceID', $invoice->id)->count());
        $this->withToken($token)->putJson("/api/v1/payment-reports/{$replacement}/confirm")->assertOk();
        $this->assertSame([8000, -8000, 500], DB::table('Payment')->where('InvoiceID', $invoice->id)->orderBy('id')->pluck('Amount')->map(fn ($v) => (int) $v)->all());
        $this->assertDatabaseHas('payment_reports', ['id' => $original, 'status' => 'voided']);
        $this->assertDatabaseHas('Invoice', ['id' => $invoice->id, 'TotalAmount' => 500, 'PaidAmount' => 500]);
    }

    public function test_reject_and_replace_pending_amount_does_not_post_money_before_confirmation(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['Charge' => 8800]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID,
            'IssueDate' => '2026-09-01', 'TotalAmount' => 8800, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $body = ['student_class_id' => $course->ID, 'invoice_id' => $invoice->id,
            'payment_date' => '2026-09-02', 'payment_method' => 'cash', 'amount' => 8000];
        $original = $this->withToken($token)->postJson('/api/v1/payment-reports/director-record', $body)->assertOk()->json('report_id');
        $this->withToken($token)->putJson("/api/v1/payment-reports/{$original}/reject", ['rejection_note' => 'Synthetic wrong reported amount'])->assertOk();
        $body['amount'] = 8800;
        $replacement = $this->withToken($token)->postJson('/api/v1/payment-reports/director-record', $body)->assertOk()->json('report_id');
        $this->assertSame(0, DB::table('Payment')->where('InvoiceID', $invoice->id)->count());
        $this->assertDatabaseHas('payment_reports', ['id' => $original, 'status' => 'rejected', 'reported_amount' => 8000]);
        $this->withToken($token)->putJson("/api/v1/payment-reports/{$replacement}/confirm")->assertOk();
        $this->assertSame([8800], DB::table('Payment')->where('InvoiceID', $invoice->id)->pluck('Amount')->map(fn ($v) => (int) $v)->all());
    }

    public function test_selected_invoice_cap_is_not_bypassed_by_another_invoice(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['Charge' => 16800]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID,
            'IssueDate' => '2026-09-01', 'TotalAmount' => 8000, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID,
            'IssueDate' => '2026-09-02', 'TotalAmount' => 8800, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $this->withToken($token)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $course->ID, 'invoice_id' => $invoice->id, 'amount' => 8800,
            'payment_date' => '2026-09-02', 'payment_method' => 'cash',
        ])->assertStatus(422)->assertJsonPath('code', 'amount_exceeds_outstanding');
        $this->assertSame(0, DB::table('Payment')->count());
        $this->assertSame(0, PaymentReport::where('StudentClassID', $course->ID)->count());
        $this->assertSame(8000, (int) $invoice->fresh()->TotalAmount);
    }

    public function test_partial_reversal_after_preview_still_blocks_the_locked_correction(): void
    {
        [$token, $actorId] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['Rate' => 500, 'Charge' => 8000, 'SessionCount' => 16,
            'RemainingSessions' => 16, 'UsedSessions' => 0]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID,
            'IssueDate' => '2026-09-01', 'TotalAmount' => 8000, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $correction = ['new_session_count' => 1, 'new_charge' => 500, 'reason' => 'Synthetic correction'];
        $preview = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", $correction + ['preview' => true])->assertOk();
        foreach ([8000, -7500] as $amount) {
            DB::table('Payment')->insert(['InvoiceID' => $invoice->id, 'Amount' => $amount,
                'Method' => $amount < 0 ? 'void' : 'cash', 'PaidAt' => '2026-09-02']);
        }
        try {
            app(\App\Services\Billing\BillingCorrection::class)->applyCountCorrection(
                $course, 1, 500, 'Synthetic correction', 16, 8000, $preview->json('confirmation_token'),
                $actorId
            );
            $this->fail('A surviving receipt must block the locked correction');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
            $this->assertSame(409, $exception->getResponse()->getStatusCode());
            $this->assertSame('billing_correction_payment_locked', json_decode($exception->getResponse()->getContent(), true)['code']);
        }
        $this->assertSame(8000, (int) $course->fresh()->Charge);
        $this->assertSame(8000, (int) $invoice->fresh()->TotalAmount);
    }

    /** PR #4217 P1: matched full reversal + ≥2 open invoices must not stamp full charge onto each. */
    public function test_multiple_open_invoices_after_matched_reversal_refuse_duplicate_full_charge(): void
    {
        [$token, $actorId] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['Rate' => 500, 'Charge' => 8000, 'SessionCount' => 16,
            'RemainingSessions' => 16, 'UsedSessions' => 0, 'TotalHours' => 32]);
        $invoiceA = $this->openInvoice($student->id, $course->ID, '2026-09-01');
        $invoiceB = $this->openInvoice($student->id, $course->ID, '2026-09-02');
        $this->recordConfirmVoid($token, $course->ID, $invoiceA->id, 8000, '2026-09-02');

        $this->assertFalse(\App\Services\Billing\ContractMoneyState::blocksUnpaidCorrection((int) $course->ID));
        $correction = ['new_session_count' => 1, 'new_charge' => 500, 'reason' => 'Synthetic multi-invoice refuse'];
        $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", $correction + ['preview' => true])
            ->assertStatus(409)->assertJsonPath('code', 'billing_correction_multiple_open_invoices');

        $service = app(\App\Services\Billing\BillingCorrection::class);
        try {
            $service->applyCountCorrection($course->fresh(), 1, 500, 'Synthetic multi-invoice refuse', 16, 8000,
                $service->confirmationToken($course->fresh(), 1, 500, 0, [], $actorId), $actorId);
            $this->fail('locked multi-invoice correction must refuse');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
            $this->assertSame('billing_correction_multiple_open_invoices', json_decode($e->getResponse()->getContent(), true)['code']);
        }
        $this->assertSame([8000, 16, 8000, 8000], [(int) $course->fresh()->Charge, (int) $course->fresh()->SessionCount,
            (int) $invoiceA->fresh()->TotalAmount, (int) $invoiceB->fresh()->TotalAmount]);
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'student_class.billing_contract_correction')->count());
    }

    /** PR #4217 P2: preview token binds ledger; confirm→void after preview fails under payment locks. */
    public function test_preview_token_invalidates_after_payment_void_cycle_under_locks(): void
    {
        [$token, $actorId] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['Rate' => 500, 'Charge' => 8000, 'SessionCount' => 16,
            'RemainingSessions' => 16, 'UsedSessions' => 0, 'TotalHours' => 32]);
        $invoice = $this->openInvoice($student->id, $course->ID, '2026-09-01');
        $correction = ['new_session_count' => 1, 'new_charge' => 500, 'reason' => 'Synthetic ledger-bound preview'];
        $previewToken = (string) $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", $correction + ['preview' => true])
            ->assertOk()->json('confirmation_token');

        $this->recordConfirmVoid($token, $course->ID, $invoice->id, 8000, '2026-09-03');
        $this->assertFalse(\App\Services\Billing\ContractMoneyState::blocksUnpaidCorrection((int) $course->ID));
        $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", $correction + ['confirmation_token' => $previewToken])
            ->assertStatus(409)->assertJsonPath('code', 'billing_correction_confirmation_required');

        try {
            app(\App\Services\Billing\BillingCorrection::class)->applyCountCorrection(
                $course->fresh(), 1, 500, 'Synthetic ledger-bound preview', 16, 8000, $previewToken, $actorId);
            $this->fail('preview token must be stale after void cycle');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
            $this->assertSame('billing_correction_confirmation_stale', json_decode($e->getResponse()->getContent(), true)['code']);
        }
        $this->assertSame([8000, 16, 8000], [(int) $course->fresh()->Charge, (int) $course->fresh()->SessionCount, (int) $invoice->fresh()->TotalAmount]);
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'student_class.billing_contract_correction')->count());
    }

    public function test_monthly_reversed_receipt_keeps_both_date_correction_paths_blocked_without_repricing(): void
    {
        // PR4217: a real confirmation snapshot and billable sessions must not be bypassed by changing stored totals.
        Carbon::setTestNow('2026-09-30 12:00:00');
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['ScheduleMode' => 'date', 'StartDate' => '2026-09-01',
            'EndDate' => '2026-09-30', 'Rate' => 2000, 'Charge' => 8000, 'SessionCount' => 4,
            'RemainingSessions' => 4, 'monthly_sessions' => 4, 'settlement_day' => 30]);
        foreach (['2026-09-02', '2026-09-09', '2026-09-16', '2026-09-23'] as $date) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        }
        $body = ['student_class_id' => $course->ID, 'payment_date' => '2026-09-30',
            'payment_method' => 'cash', 'amount' => 8000];
        $original = $this->withToken($token)->postJson('/api/v1/payment-reports/director-record', $body)->assertOk()->json('report_id');
        $confirmed = $this->withToken($token)->putJson("/api/v1/payment-reports/{$original}/confirm")->assertOk();
        $invoice = Invoice::findOrFail($confirmed->json('invoice_id'));
        $this->assertSame(4, (int) $invoice->billing_snapshot['period_sessions']);
        $this->assertCount(4, $invoice->billing_snapshot['sessions']);
        $this->withToken($token)->putJson("/api/v1/payment-reports/{$original}/void",
            ['void_reason' => 'Synthetic mistaken monthly receipt'])->assertOk();
        $snapshot = $invoice->fresh()->billing_snapshot;
        $history = DB::table('Payment')->where('InvoiceID', $invoice->id)->orderBy('id')->get()->toArray();
        $reportCount = PaymentReport::where('StudentClassID', $course->ID)->count();

        // This separate date-mode path was already conservative before PR4217; it is not widened here.
        $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction",
            ['new_session_count' => 3, 'new_charge' => 6000, 'new_end_date' => '2026-09-30',
                'reason' => 'Synthetic date boundary correction'])->assertStatus(409)->assertJsonPath('code', 'billing_correction_payment_locked');
        $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/charge-correction",
            ['new_charge' => 500, 'reason' => 'Synthetic verified charge'])->assertStatus(409)->assertJsonPath('code', 'charge_correction_payment_locked');
        $this->assertSame(8000, (int) $course->fresh()->Charge);
        $this->assertSame(4, (int) $course->fresh()->SessionCount);
        $this->assertSame('2026-09-30', Carbon::parse($course->fresh()->EndDate)->toDateString());
        $this->assertSame(8000, (int) $invoice->fresh()->TotalAmount);
        $this->assertSame($snapshot, $invoice->fresh()->billing_snapshot);
        $this->assertEquals($history, DB::table('Payment')->where('InvoiceID', $invoice->id)->orderBy('id')->get()->toArray());
        $this->assertSame($reportCount, PaymentReport::where('StudentClassID', $course->ID)->count());

        // The unchanged authoritative monthly amount can still be recorded and confirmed separately.
        $replacement = $this->withToken($token)->postJson('/api/v1/payment-reports/director-record',
            $body + ['invoice_id' => $invoice->id])->assertOk()->json('report_id');
        $this->withToken($token)->putJson("/api/v1/payment-reports/{$replacement}/confirm")->assertOk();
        $this->assertSame(8000, (int) $invoice->fresh()->TotalAmount);
        $this->assertSame([8000, -8000, 8000], DB::table('Payment')->where('InvoiceID', $invoice->id)->orderBy('id')->pluck('Amount')->map(fn ($v) => (int) $v)->all());
    }

    public function test_editability_preflight_explains_locked_contract_and_safe_actions(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, [
            'UsedSessions' => 1,
            'RemainingSessions' => 7,
        ]);
        $session = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-05-01',
            'StartTime' => '15:00',
            'EndTime' => '17:00',
            'Status' => 'attended',
        ]);
        SessionDeductionLedger::create([
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'minutes' => 120,
        ]);

        $this->withToken($token)->getJson(
            "/api/v1/student-classes/{$course->ID}/editability"
        )->assertOk()
            ->assertJsonPath('course_id', $course->ID)
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('locked_fields.0', 'sessions_purchased')
            ->assertJsonFragment(['code' => 'billing_contract_locked'])
            ->assertJsonPath('reasons.0.next_step', 'billing_correction')
            ->assertJsonPath('available_actions.1', 'billing_correction')
            ->assertJsonPath('available_actions.2', 'transfer_sessions');

        // #6779: with money reported, 更正未付款堂數 would only refuse again, so the next step is the adjustment dialog.
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'reported_by_name' => $student->name,
            'payment_date' => now()->toDateString(), 'reported_amount' => 3300, 'status' => 'pending',
            'report_token_hash' => hash('sha256', 'editability-' . uniqid()), 'token_expires_at' => now()->addDay(),
        ]);
        $this->withToken($token)->getJson("/api/v1/student-classes/{$course->ID}/editability")
            ->assertOk()->assertJsonPath('reasons.0.next_step', 'contract_adjustment');
        $report->delete();

        $this->withToken($token)->putJson(
            "/api/v1/student-classes/{$course->ID}",
            ['sessions_purchased' => 6]
        )->assertStatus(422)->assertJsonPath('code', 'billing_contract_locked');

        $this->assertDatabaseHas('security_audit_events', [
            'event_type' => 'student_class.edit_blocked',
            'outcome' => 'blocked',
        ]);
    }

    public function test_director_can_correct_unpaid_count_course_after_deduction(): void
    {
        $this->pinClockBeforeFixtureDates();
        [$token, $userId] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, [
            'TotalHours' => 10,
            'Charge' => 5500,
            'SessionCount' => 5,
            'RemainingSessions' => 5,
        ]);

        $attended = [];
        for ($i = 1; $i <= 4; $i++) {
            $attended[] = ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => "2026-05-{$i}",
                'StartTime' => '15:00',
                'EndTime' => '17:00',
                'Status' => 'attended',
            ]);
        }
        $futureScheduled = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-10-17',
            'StartTime' => '15:00',
            'EndTime' => '17:00',
            'Status' => 'scheduled',
        ]);
        SessionDeductionLedger::create([
            'student_class_id' => $course->ID,
            'class_session_id' => $attended[0]->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'minutes' => 120,
        ]);
        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $course->ID,
            'IssueDate' => '2026-08-12',
            'TotalAmount' => 5500,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
        ]);
        InvoiceItem::create([
            'InvoiceID' => $invoice->id,
            'StudentClassID' => $course->ID,
            'Description' => '高中理化',
            'Amount' => 5500,
        ]);

        $preview = $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/billing-correction",
            [
                'new_session_count' => 4,
                'new_charge' => 4400,
                'reason' => '主任確認本期理化實際上四堂',
                'preview' => true,
            ]
        );

        $preview->assertOk()
            ->assertJsonPath('requires_confirmation', true)
            ->assertJsonPath('affected_scheduled_sessions.0.session_id', $futureScheduled->id)
            ->assertJsonPath('new_session_count', 4);

        $this->assertDatabaseHas('StudentClass', [
            'ID' => $course->ID,
            'SessionCount' => 5,
            'Charge' => 5500,
        ]);
        $this->assertDatabaseHas('ClassSession', [
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-10-17',
            'Status' => 'scheduled',
        ]);

        $response = $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/billing-correction",
            [
                'new_session_count' => 4,
                'new_charge' => 4400,
                'reason' => '主任確認本期理化實際上四堂',
                'confirmation_token' => $preview->json('confirmation_token'),
            ]
        );

        $response->assertOk()
            ->assertJsonPath('new_session_count', 4)
            ->assertJsonPath('new_charge', 4400)
            ->assertJsonPath('remaining_sessions', 0)
            ->assertJsonPath('payment_status', 'unpaid')
            ->assertJsonPath('cancelled_scheduled_sessions.0.session_id', $futureScheduled->id);

        $this->assertDatabaseHas('StudentClass', [
            'ID' => $course->ID,
            'SessionCount' => 4,
            'Charge' => 4400,
            'Paid' => 0,
            'RemainingSessions' => 0,
            'UsedSessions' => 4,
        ]);
        $this->assertDatabaseHas('ClassSession', [
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-10-17',
            'Status' => 'cancelled',
        ]);
        $this->assertSame(0, DB::table('payment_reports')->where('StudentClassID', $course->ID)->count());
        $this->assertDatabaseHas('Invoice', [
            'id' => $invoice->id,
            'TotalAmount' => 4400,
        ]);
        $this->assertDatabaseHas('InvoiceItem', [
            'InvoiceID' => $invoice->id,
            'Amount' => 4400,
        ]);

        // Replaying the same confirmation after the contract changed must not
        // make a second correction or recreate the cancelled future slot.
        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/billing-correction",
            [
                'new_session_count' => 4,
                'new_charge' => 4400,
                'reason' => '主任確認本期理化實際上四堂',
                'confirmation_token' => $preview->json('confirmation_token'),
            ]
        )->assertStatus(422)->assertJsonPath('code', 'billing_correction_unchanged');
        $this->assertSame(1, DB::table('security_audit_events')
            ->where('event_type', 'student_class.billing_contract_correction')->count());

        $audit = DB::table('security_audit_events')
            ->where('event_type', 'student_class.billing_contract_correction')
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame(SecurityAuditEvent::ref('user', $userId), $audit->actor_ref);
        $metadata = json_decode($audit->metadata, true);
        $this->assertSame(5, (int) $metadata['old_session_count']);
        $this->assertSame(4, (int) $metadata['new_session_count']);
        $this->assertSame(5500, (int) $metadata['old_charge']);
        $this->assertSame(4400, (int) $metadata['new_charge']);
    }

    public function test_correction_cannot_reduce_below_observed_usage(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id);

        for ($i = 1; $i <= 7; $i++) {
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => "2026-05-{$i}",
                'StartTime' => '15:00',
                'EndTime' => '17:00',
                'Status' => 'attended',
            ]);
        }

        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/billing-correction",
            ['new_session_count' => 6, 'new_charge' => 6600, 'reason' => '測試低於已使用']
        )->assertStatus(422)
            ->assertJsonPath('code', 'billing_correction_below_observed_usage')
            ->assertJsonPath('next_step', 'edit_charge_only');

        $this->assertDatabaseHas('StudentClass', [
            'ID' => $course->ID,
            'SessionCount' => 8,
            'Charge' => 8800,
        ]);
    }

    public function test_unbilled_course_can_be_raised_for_lessons_still_to_come(): void
    {
        // Founder 2026-12-06: one lesson taught, three to come, no bill: raising 4 -> 5 keeps one contract.
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['SessionCount' => 4, 'RemainingSessions' => 3, 'Charge' => 4400]);
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-05-01', 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'attended']);
        for ($i = 1; $i <= 3; $i++) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => "2099-01-0{$i}", 'StartTime' => '23:00', 'EndTime' => '23:50', 'Status' => 'scheduled']);
        }
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $body = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '再加一堂'];

        $preview = $this->withToken($token)->postJson($url, $body + ['preview' => true])->assertOk()
            ->assertJsonPath('affected_scheduled_sessions', []);
        $this->withToken($token)->postJson($url, $body + ['confirmation_token' => $preview->json('confirmation_token')])->assertOk()
            ->assertJsonPath('new_charge', 5500);

        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 5, 'Charge' => 5500]);
        $this->assertSame(3, ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->count());
        $this->assertSame(4, (int) DB::table('StudentClass')->where('ID', $course->ID)->value('RemainingSessions'));
    }

    public function test_unbilled_course_can_be_raised_to_cover_lessons_already_taught(): void
    {
        // in-app #466 (Founder 2026-11-03): a 4-lesson contract with a 5th lesson taught and no bill becomes 5 lessons.
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['SessionCount' => 4, 'RemainingSessions' => 0, 'Charge' => 4400]);
        for ($i = 1; $i <= 5; $i++) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => "2026-05-0{$i}", 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'attended']);
        }
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $body = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '多上的一堂補進合約'];

        $preview = $this->withToken($token)->postJson($url, $body + ['preview' => true])->assertOk()
            ->assertJsonPath('requires_confirmation', true)
            ->assertJsonPath('old_session_count', 4)
            ->assertJsonPath('new_session_count', 5)
            ->assertJsonPath('affected_scheduled_sessions', []);
        $this->withToken($token)->postJson($url, $body + ['confirmation_token' => $preview->json('confirmation_token')])->assertOk()
            ->assertJsonPath('new_charge', 5500)
            ->assertJsonPath('remaining_sessions', 0);

        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 5, 'Charge' => 5500]);
        $this->assertSame(5, ClassSession::where('StudentClassID', $course->ID)->where('Status', 'attended')->count());
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.billing_contract_correction')->count());
    }

    public function test_raise_above_lessons_taught_is_allowed_until_billed(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['SessionCount' => 4, 'RemainingSessions' => 0, 'Charge' => 4400]);
        for ($i = 1; $i <= 5; $i++) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => "2026-05-0{$i}", 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'attended']);
        }
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";

        // Founder 2026-12-06: an unpaid, unbilled contract may be raised for lessons still to come (one contract, not 續課).
        $this->withToken($token)->postJson($url, ['new_session_count' => 6, 'new_charge' => 6600, 'reason' => '加到六堂', 'preview' => true])
            ->assertOk()->assertJsonPath('new_session_count', 6)->assertJsonPath('requires_confirmation', true);
        // Keeping 4 while 5 were taught is below the usage; 'unchanged' is covered by the replay in the deduction test.
        $this->withToken($token)->postJson($url, ['new_session_count' => 4, 'new_charge' => 4400, 'reason' => '不變', 'preview' => true])
            ->assertStatus(422)->assertJsonPath('code', 'billing_correction_below_observed_usage');

        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-05-06', 'TotalAmount' => 4400, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '英文', 'Amount' => 4400]);
        $this->withToken($token)->postJson($url, ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '已開帳單', 'preview' => true])
            ->assertStatus(409)->assertJsonPath('code', 'billing_correction_increase_billed');

        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 4, 'Charge' => 4400]);
        $this->assertDatabaseHas('Invoice', ['id' => $invoice->id, 'TotalAmount' => 4400]);
    }

    public function test_correction_rejects_paid_and_pending_report_courses(): void
    {
        [$token] = $this->director();
        $student = $this->student();

        $paid = $this->course($student->id, ['Paid' => 1]);
        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$paid->ID}/billing-correction",
            ['new_session_count' => 7, 'new_charge' => 7700, 'reason' => '測試已收款']
        )->assertStatus(409)->assertJsonPath('code', 'billing_correction_paid_locked');

        $pending = $this->course($student->id);
        PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $pending->ID,
            'reported_by_name' => $student->name,
            'payment_date' => now()->toDateString(),
            'reported_amount' => 8800,
            'status' => 'pending',
            'report_token_hash' => hash('sha256', 'billing-correction-pending-' . uniqid()),
            'token_expires_at' => now()->addDay(),
        ]);
        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$pending->ID}/billing-correction",
            ['new_session_count' => 7, 'new_charge' => 7700, 'reason' => '測試待對帳']
        )->assertStatus(409)->assertJsonPath('code', 'billing_correction_payment_report_locked');
    }

    public function test_confirmation_rechecks_payment_report_created_after_preview_without_partial_write(): void
    {
        $this->pinClockBeforeFixtureDates();
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['SessionCount' => 4, 'Charge' => 4400, 'RemainingSessions' => 3, 'UsedSessions' => 1]);
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-05-01', 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'attended']);
        foreach (['2026-09-01', '2026-09-08', '2026-09-15'] as $date) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'scheduled']);
        }

        $preview = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", [
            'new_session_count' => 3, 'new_charge' => 3300, 'reason' => '主任確認未收款三堂', 'preview' => true,
        ])->assertOk();
        PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'reported_by_name' => $student->name,
            'payment_date' => now()->toDateString(), 'reported_amount' => 3300, 'status' => 'pending',
            'report_token_hash' => hash('sha256', 'after-preview-' . uniqid()), 'token_expires_at' => now()->addDay(),
        ]);

        $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", [
            'new_session_count' => 3, 'new_charge' => 3300, 'reason' => '主任確認未收款三堂',
            'confirmation_token' => $preview->json('confirmation_token'),
        ])->assertStatus(409)->assertJsonPath('code', 'billing_correction_payment_report_locked');

        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 4, 'Charge' => 4400]);
        $this->assertSame(3, ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->count());
        $this->assertSame(0, DB::table('security_audit_events')
            ->where('event_type', 'student_class.billing_contract_correction')->count());
    }

    public function test_four_to_three_after_one_attended_cancels_tail_through_confirmed_api_flow(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-25 10:00:00', 'Asia/Taipei'));
        try {
            [$token] = $this->director();
            $student = $this->student();
            $course = $this->course($student->id, ['SessionCount' => 4, 'Charge' => 4400, 'RemainingSessions' => 3, 'UsedSessions' => 1]);
            $attended = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-05-01', 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'attended']);
            SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $attended->id, 'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]);
            $scheduled = collect(['2026-09-01', '2026-09-08', '2026-09-15'])->map(fn (string $date) => ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'scheduled',
            ]));

            $preview = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", [
                'new_session_count' => 3, 'new_charge' => 3300, 'reason' => '主任確認四堂改為三堂', 'preview' => true,
            ])->assertOk()->assertJsonPath('affected_scheduled_sessions.0.session_id', $scheduled->last()->id);
            $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", [
                'new_session_count' => 3, 'new_charge' => 3300, 'reason' => '主任確認四堂改為三堂',
                'confirmation_token' => $preview->json('confirmation_token'),
            ])->assertOk()->assertJsonPath('remaining_sessions', 2);

            $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 3, 'Charge' => 3300, 'UsedSessions' => 1, 'RemainingSessions' => 2]);
            $this->assertDatabaseHas('ClassSession', ['id' => $scheduled->last()->id, 'Status' => 'cancelled']);
            $this->assertSame(2, ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_confirmation_uses_the_same_quota_sequence_when_cancelled_and_leave_history_exist(): void
    {
        $this->pinClockBeforeFixtureDates();
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, [
            'SessionCount' => 4,
            'Charge' => 4400,
            'RemainingSessions' => 3,
            'UsedSessions' => 1,
        ]);

        // These historical rows must remain untouched and must not shift the
        // retained purchased-session sequence used by preview or confirmation.
        $cancelled = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-04-01', 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'cancelled']);
        $leave = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-04-08', 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'leave']);
        $attended = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-05-01', 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'attended']);
        SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $attended->id, 'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]);
        $scheduled = collect(['2026-10-01', '2026-10-08', '2026-10-15'])->map(fn (string $date) => ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'scheduled',
        ]));

        $preview = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", [
            'new_session_count' => 3, 'new_charge' => 3300, 'reason' => '主任確認取消與請假歷史不佔本期堂數', 'preview' => true,
        ])->assertOk();
        $preview->assertJsonPath('affected_scheduled_sessions.0.session_id', $scheduled->last()->id)
            ->assertJsonCount(1, 'affected_scheduled_sessions');

        $confirmed = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", [
            'new_session_count' => 3, 'new_charge' => 3300, 'reason' => '主任確認取消與請假歷史不佔本期堂數',
            'confirmation_token' => $preview->json('confirmation_token'),
        ])->assertOk();
        $confirmed->assertJsonPath('cancelled_scheduled_sessions.0.session_id', $scheduled->last()->id)
            ->assertJsonCount(1, 'cancelled_scheduled_sessions');

        $this->assertDatabaseHas('ClassSession', ['id' => $cancelled->id, 'Status' => 'cancelled']);
        $this->assertDatabaseHas('ClassSession', ['id' => $leave->id, 'Status' => 'leave']);
        $this->assertDatabaseHas('ClassSession', ['id' => $attended->id, 'Status' => 'attended']);
        $this->assertDatabaseHas('ClassSession', ['id' => $scheduled->last()->id, 'Status' => 'cancelled']);
        $this->assertSame(2, ClassSession::whereIn('id', $scheduled->take(2)->pluck('id'))->where('Status', 'scheduled')->count());
    }

    /**
     * Regression for the 2026-10-15T16:00Z CI break: whether the tail
     * reservation is retired depends only on its Taipei calendar date versus
     * Taipei "today", never on the runner's wall clock or UTC date. Dated
     * today it is retired exactly as previewed; dated yesterday and never
     * recorded, the correction is refused (fail closed).
     */
    #[DataProvider('taipeiMidnightBoundaryProvider')]
    public function test_tail_reservation_retirement_follows_the_taipei_calendar_day(string $utcNow, bool $tailIsRetirable): void
    {
        Carbon::setTestNow(Carbon::parse($utcNow, 'UTC'));

        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, [
            'SessionCount' => 4,
            'Charge' => 4400,
            'RemainingSessions' => 3,
            'UsedSessions' => 1,
        ]);
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-04-01', 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'cancelled']);
        $attended = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-05-01', 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'attended']);
        SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $attended->id, 'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]);
        $scheduled = collect(['2026-10-01', '2026-10-08', '2026-10-15'])->map(fn (string $date) => ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'scheduled',
        ]));

        $preview = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", [
            'new_session_count' => 3, 'new_charge' => 3300, 'reason' => '主任確認跨午夜邊界', 'preview' => true,
        ]);

        if (!$tailIsRetirable) {
            // Fail closed (Founder 2026-10-16): a tail dated yesterday (Taipei)
            // that was never recorded blocks the reduction; nothing is written.
            $preview->assertStatus(422)
                ->assertJsonPath('code', 'billing_correction_past_unrecorded_sessions')
                ->assertJsonCount(1, 'past_unrecorded_sessions')
                ->assertJsonPath('past_unrecorded_sessions.0.session_id', $scheduled->last()->id);
            $this->assertDatabaseHas('ClassSession', ['id' => $scheduled->last()->id, 'Status' => 'scheduled']);
            $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 4, 'Charge' => 4400]);
            $this->assertSame(3, ClassSession::whereIn('id', $scheduled->pluck('id'))->where('Status', 'scheduled')->count());

            return;
        }

        $preview->assertOk()
            ->assertJsonCount(1, 'affected_scheduled_sessions')
            ->assertJsonPath('affected_scheduled_sessions.0.session_id', $scheduled->last()->id);

        // The confirmed write retires exactly what the preview listed.
        $confirmed = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", [
            'new_session_count' => 3, 'new_charge' => 3300, 'reason' => '主任確認跨午夜邊界',
            'confirmation_token' => $preview->json('confirmation_token'),
        ])->assertOk();
        $this->assertSame($preview->json('affected_scheduled_sessions'), $confirmed->json('cancelled_scheduled_sessions'));
        $this->assertDatabaseHas('ClassSession', ['id' => $scheduled->last()->id, 'Status' => 'cancelled']);
        $this->assertSame(2, ClassSession::whereIn('id', $scheduled->take(2)->pluck('id'))->where('Status', 'scheduled')->count());
    }

    /** @return array<string, array{string, bool}> */
    public static function taipeiMidnightBoundaryProvider(): array
    {
        return [
            '2026-10-15 23:59 Taipei: tail dated today is retirable' => ['2026-10-15T15:59:00Z', true],
            '2026-10-16 00:01 Taipei: unrecorded tail dated yesterday blocks the reduction' => ['2026-10-15T16:01:00Z', false],
        ];
    }

    /** #4017: a charge correction to NT$0 is refused; the open bill and the course stay as they were. */
    public function test_charge_correction_to_zero_is_refused_and_leaves_the_bill_unchanged(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, [
            'ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0, 'UsedSessions' => 2,
            'Charge' => 4400, 'Rate' => 1100,
        ]);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-08-25',
            'TotalAmount' => 4400, 'PaidAmount' => 0, 'Status' => 'unpaid',
        ]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '數學 8 月', 'Amount' => 4400]);

        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/charge-correction",
            ['new_charge' => 0, 'reason' => '主任確認本期不收費']
        )->assertStatus(422)->assertJsonPath('code', 'charge_correction_zero_forbidden');

        $this->assertSame(4400, (int) $course->fresh()->Charge);
        $this->assertSame(4400, (int) $invoice->fresh()->TotalAmount);
        $this->assertSame(4400, (int) InvoiceItem::query()->where('InvoiceID', $invoice->id)->sum('Amount'));
        $this->assertNull($invoice->fresh()->zero_amount_reason);
    }

    public function test_director_cannot_override_amount_on_either_monthly_correction_path(): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['ScheduleMode' => 'date', 'Charge' => 7800]);
        $invoice = $this->openInvoice($course->StudentID, $course->ID, '2026-08-25', 7800);
        $path = "/api/v1/student-classes/{$course->ID}";
        $input = ['new_charge' => 6000, 'new_session_count' => 7, 'reason' => '更正', 'auth_role' => 'super_admin'];
        foreach (['billing-correction' => 7700, 'charge-correction' => 8800] as $endpoint => $expected) {
            $this->withToken($token)->postJson("$path/$endpoint", $input)
                ->assertStatus(422)->assertJsonPath('expected_charge', $expected)->assertJsonPath('code', 'billing_correction_charge_mismatch');
        }
        $this->assertSame(7800, (int) $course->fresh()->Charge);
        $this->assertSame(7800, (int) $invoice->fresh()->TotalAmount);
        $this->withToken($token)->postJson("$path/charge-correction", ['new_charge' => 8800, 'reason' => '核對單價與堂數'])->assertOk();
        $this->assertSame(8800, (int) $course->fresh()->Charge);
        $this->assertSame(8800, (int) $invoice->fresh()->TotalAmount);
        foreach ([['SessionCount' => 0], ['SessionCount' => 8, 'rate_unit' => 'hour']] as $changes) {
            $course->update($changes);
            $this->withToken($token)->postJson("$path/charge-correction", $input)
                ->assertStatus(422)->assertJsonPath('expected_charge', null);
        }
    }

    public static function hqSavedCases(): array
    {
        return [
            'unbilled count' => ['count', 'session', false, 'billing-correction'],
            'billed count' => ['count', 'session', true, 'billing-correction'],
            'billed monthly session' => ['date', 'session', true, 'charge-correction'],
            'billed monthly hourly' => ['date', 'hour', true, 'charge-correction'],
            'monthly count change' => ['date', 'session', true, 'billing-correction'],
        ];
    }

    #[DataProvider('hqSavedCases')]
    public function test_hq_amount_survives_director_resaving_unchanged_prices(string $mode, string $unit, bool $billed, string $endpoint): void
    {
        $this->pinClockBeforeFixtureDates();
        [$director] = $this->director();
        [$hq, $hqId] = $this->director();
        User::query()->whereKey($hqId)->update(['type' => 'S']);
        $student = $this->student();
        $amount = $unit === 'hour' ? 17600 : 8800;
        $course = $this->course($student->id, ['ScheduleMode' => $mode, 'rate_unit' => $unit, 'Charge' => $amount]);
        $path = "/api/v1/student-classes/{$course->ID}";
        $bill = $billed ? $this->openInvoice($student->id, $course->ID, '2026-08-25', $amount) : null;
        $target = $mode === 'date' && $endpoint === 'billing-correction' ? 7 : 8;
        $input = ['new_session_count' => $target, 'new_charge' => 8100, 'reason' => '合成案例約定金額'];
        if ($mode === 'count') {
            $preview = $this->withToken($hq)->postJson("$path/billing-correction", $input + ['preview' => true])
                ->assertOk()->json('confirmation_token');
            $this->withToken($hq)->postJson("$path/billing-correction", $input + ['confirmation_token' => $preview])->assertOk();
        } else {
            $this->withToken($hq)->postJson("$path/$endpoint", $input)->assertOk();
        }
        $this->assertSame(8100, (int) $course->fresh()->Charge);
        if ($bill) {
            $this->assertSame(8100, (int) $bill->fresh()->TotalAmount);
        }

        $this->withToken($director)->putJson($path, [
            'subject' => 'Math', 'teacher_id' => 99, 'class_type' => 'one_on_one',
            'rate_per_30min' => 1100, 'rate_unit' => $unit, 'sessions_purchased' => $target, 'remaining_sessions' => $target,
            'payment_type' => $mode === 'date' ? 'monthly' : 'session', 'scheduling_policy' => 'auto_recurrence',
            'settlement_day' => $mode === 'date' ? 5 : null, 'monthly_sessions' => $mode === 'date' ? $target : null,
            'room_id' => null, 'Memo' => '只改備註',
        ])->assertOk();
        if ($bill) {
            $this->assertSame(8100, (int) $bill->fresh()->TotalAmount);
            $this->assertSame(8100, (int) InvoiceItem::where('InvoiceID', $bill->id)->sum('Amount'));
        }
        $this->assertSame('只改備註', $course->fresh()->Memo);
        $this->assertSame(8100, (int) $course->fresh()->Charge);
        $this->assertSame($target, (int) $course->fresh()->SessionCount);
        $correction = DB::table('invoice_corrections')->where('student_class_id', $course->ID)
            ->where('kind', 'hq_charge_exception')->sole();
        $this->assertSame((int) $hqId, (int) $correction->operator_user_id);
        $this->assertSame($amount, (int) $correction->old_charge);
        $this->assertSame(8100, (int) $correction->new_charge);
        $this->assertNull($correction->original_invoice_id);
        $this->assertNull($correction->replacement_invoice_id);
        $this->assertSame('sha256:' . hash('sha256', $input['reason']), $correction->reason);
        if (!$billed) {
            // A real unit-price change still uses Rate × count.
            $this->withToken($director)->putJson($path, ['rate_per_30min' => 1200])->assertOk();
            $this->assertSame(9600, (int) $course->fresh()->Charge);
        }
    }

    public function test_only_headquarters_can_preview_and_confirm_an_exception_with_reason_and_no_entitlement_change(): void
    {
        [$director] = $this->director();
        [$hq, $hqId] = $this->director();
        User::query()->whereKey($hqId)->update(['type' => 'S']);
        $student = $this->student();
        $course = $this->course($student->id);
        $path = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $input = ['new_session_count' => 8, 'new_charge' => 8100, 'reason' => '核准的補償'];
        $this->withToken($director)->postJson($path, $input + ['preview' => true, 'auth_role' => 'super_admin'])
            ->assertStatus(422)->assertJsonPath('expected_charge', 8800)->assertJsonPath('code', 'billing_correction_charge_mismatch');
        $this->withToken($hq)->postJson($path, ['reason' => ' '] + $input)->assertStatus(422);
        $preview = $this->withToken($hq)->postJson($path, $input + ['preview' => true])->assertOk()
            ->assertJsonPath('affected_scheduled_sessions', [])->json('confirmation_token');
        $this->assertSame(8800, (int) $course->fresh()->Charge);
        $apply = $input + ['confirmation_token' => $preview];
        $this->withToken($director)->postJson($path, $apply)->assertStatus(422);
        $this->withToken($hq)->postJson($path, $apply)->assertOk();
        $this->assertSame(8100, (int) $course->fresh()->Charge);
        $this->assertSame(8, (int) $course->fresh()->RemainingSessions);
        $audit = DB::table('security_audit_events')->where('event_type', 'student_class.billing_contract_correction')->latest('id')->first();
        $this->assertSame(SecurityAuditEvent::ref('user', $hqId), $audit->actor_ref);
        $this->assertSame(hash('sha256', $input['reason']), json_decode($audit->metadata, true)['reason_hash']);
        $student->update(['CampusID' => 2]);
        $this->withToken($director)->postJson($path, $input + ['preview' => true])->assertForbidden();
    }

    public function test_headquarters_cannot_replace_a_shared_invoice_total_with_one_course_amount(): void
    {
        [$hq, $id] = $this->director();
        User::query()->whereKey($id)->update(['type' => 'S']);
        $course = $this->course($this->student()->id);
        $invoice = $this->openInvoice($course->StudentID, $course->ID, '2026-08-25', 8800);
        $other = $this->course($course->StudentID);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $other->ID, 'Description' => 'Synthetic', 'Amount' => 900]);
        $invoice->update(['TotalAmount' => 9700]);
        $path = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $body = ['new_session_count' => 8, 'new_charge' => 8200, 'reason' => 'Synthetic'];
        $token = $this->withToken($hq)->postJson($path, $body + ['preview' => true])->assertOk()->json('confirmation_token');
        $this->withToken($hq)->postJson($path, $body + ['confirmation_token' => $token])
            ->assertStatus(409)->assertJsonPath('code', 'billing_correction_shared_bill');
        $this->assertSame(9700, (int) $invoice->fresh()->TotalAmount);
        $this->assertSame(8800, (int) $course->fresh()->Charge);
    }

    public function test_headquarters_can_correct_unpaid_date_mode_charge_without_touching_entitlement(): void
    {
        [$token, $userId] = $this->director();
        User::query()->whereKey($userId)->update(['type' => 'S']);
        $student = $this->student();
        $course = $this->course($student->id, [
            'ScheduleMode' => 'date',
            'SessionCount' => 0,
            'RemainingSessions' => 0,
            'UsedSessions' => 2,
            'Charge' => 4400,
            'Rate' => 1100,
        ]);
        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $course->ID,
            'IssueDate' => '2026-08-25',
            'TotalAmount' => 4400,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
        ]);
        InvoiceItem::create([
            'InvoiceID' => $invoice->id,
            'StudentClassID' => $course->ID,
            'Description' => '數學 8 月',
            'Amount' => 4400,
        ]);

        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/charge-correction",
            ['new_charge' => 6500, 'reason' => '主任確認八月五堂新制費用']
        )->assertOk()
            ->assertJsonPath('old_charge', 4400)
            ->assertJsonPath('new_charge', 6500)
            ->assertJsonPath('used_sessions', 2)
            ->assertJsonPath('remaining_sessions', 0)
            ->assertJsonPath('adjusted_invoice_count', 1)
            ->assertJsonPath('payment_status', 'unpaid');

        $this->assertDatabaseHas('StudentClass', [
            'ID' => $course->ID,
            'Charge' => 6500,
            'SessionCount' => 0,
            'UsedSessions' => 2,
            'RemainingSessions' => 0,
        ]);
        $this->assertDatabaseHas('Invoice', ['id' => $invoice->id, 'TotalAmount' => 6500]);
        $this->assertDatabaseHas('InvoiceItem', ['InvoiceID' => $invoice->id, 'Amount' => 6500]);

        $audit = DB::table('security_audit_events')
            ->where('event_type', 'student_class.date_mode_charge_correction')
            ->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame(SecurityAuditEvent::ref('user', $userId), $audit->actor_ref);
        $metadata = json_decode($audit->metadata, true);
        $this->assertSame(4400, (int) $metadata['old_charge']);
        $this->assertSame(6500, (int) $metadata['new_charge']);
        $this->assertSame(hash('sha256', '主任確認八月五堂新制費用'), $metadata['reason_hash']);
    }

    public function test_date_mode_transfer_reconciliation_syncs_contract_and_records_cash_without_reviving_void_invoice(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, [
            'ScheduleMode' => 'date',
            'StartDate' => '2026-08-01',
            'EndDate' => '2026-08-28',
            'SessionCount' => 4,
            'RemainingSessions' => 0,
            'UsedSessions' => 5,
            'Charge' => 7200,
            'Rate' => 1800,
        ]);
        foreach (['2026-08-01', '2026-08-08', '2026-08-15', '2026-08-22', '2026-08-29'] as $date) {
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00',
                'EndTime' => '20:00',
                'Status' => 'attended',
            ]);
        }
        $voidInvoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $course->ID,
            'IssueDate' => '2026-08-01',
            'TotalAmount' => 6600,
            'PaidAmount' => 0,
            'Status' => 'void',
            'billing_period' => '2026-07',
        ]);

        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/billing-correction",
            [
                'new_session_count' => 5,
                'new_charge' => 9000,
                'new_end_date' => '2026-08-29',
                'reason' => 'in-app-259-august-session-transfer',
            ]
        )->assertOk()
            ->assertJsonPath('new_session_count', 5)
            ->assertJsonPath('new_charge', 9000)
            ->assertJsonPath('new_end_date', '2026-08-29')
            ->assertJsonPath('remaining_sessions', 0)
            ->assertJsonPath('adjusted_invoice_count', 0);

        $course->refresh();
        $this->assertSame(5, (int) $course->SessionCount);
        $this->assertSame(9000, (int) $course->Charge);
        $this->assertSame('2026-08-29', substr((string) $course->EndDate, 0, 10));
        $this->assertDatabaseHas('Invoice', [
            'id' => $voidInvoice->id, 'Status' => 'void', 'TotalAmount' => 6600, 'PaidAmount' => 0,
        ]);

        $this->withToken($token)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $course->ID,
            'invoice_id' => $voidInvoice->id,
            'payment_date' => '2026-09-04',
            'payment_method' => 'cash',
            'amount' => 9000,
        ])->assertStatus(422)->assertJsonPath('code', 'void_invoice_cannot_record');

        $invoice = $this->withToken($token)->postJson('/api/v1/invoices', [
            'StudentID' => $student->id,
            'StudentClassID' => $course->ID,
            'IssueDate' => '2026-09-04',
            'TotalAmount' => 9000,
            'billing_period' => '2026-08',
            'Items' => [[
                'StudentClassID' => $course->ID,
                'Description' => '2026 年 8 月數學',
                'Amount' => 9000,
                'PeriodStart' => '2026-08-01',
                'PeriodEnd' => '2026-08-29',
            ]],
        ])->assertCreated()->json();

        $record = $this->withToken($token)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $course->ID,
            'invoice_id' => $invoice['id'],
            'payment_date' => '2026-09-04',
            'payment_method' => 'cash',
            'amount' => 9000,
            'note' => '主任 9/4 現金收訖；in-app #259',
        ])->assertOk()->json();

        $this->withToken($token)->putJson('/api/v1/payment-reports/' . $record['report_id'] . '/confirm')
            ->assertOk();

        $this->assertDatabaseHas('Invoice', [
            'id' => $invoice['id'], 'Status' => 'paid', 'TotalAmount' => 9000, 'PaidAmount' => 9000,
        ]);
        $this->assertDatabaseHas('Payment', [
            'InvoiceID' => $invoice['id'], 'Amount' => 9000, 'Method' => 'cash',
        ]);
        $this->assertDatabaseHas('payment_reports', [
            'id' => $record['report_id'], 'StudentClassID' => $course->ID, 'status' => 'confirmed',
        ]);
        $this->assertSame(2, Invoice::where('StudentClassID', $course->ID)->count());
        $this->assertSame(0, (int) Invoice::where('StudentClassID', $course->ID)->where('Status', 'void')->sum('PaidAmount'));
        $this->assertSame(1, (int) $course->fresh()->Paid);
    }

    public function test_charge_correction_rejects_count_mode_courses(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id);

        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/charge-correction",
            ['new_charge' => 7700, 'reason' => '測試']
        )->assertStatus(422)->assertJsonPath('code', 'charge_correction_date_mode_only');

        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'Charge' => 8800]);
    }

    public function test_count_increase_is_not_an_unbilled_correction_for_a_shared_bill_line(): void
    {
        $course = $this->weeklyUnbilled();
        [$token] = $this->director();
        $other = $this->course((int) $course->StudentID);
        $bill = $this->openInvoice((int) $course->StudentID, $other->ID, '2026-08-25');
        InvoiceItem::create(['InvoiceID' => $bill->id, 'StudentClassID' => $course->ID, 'Amount' => 4400, 'Description' => '合併開單']);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/billing-correction", [
            'new_session_count' => 5, 'new_charge' => 5500, 'reason' => '增加堂數', 'with_schedule' => true, 'preview' => true,
        ])->assertStatus(409)->assertJsonPath('code', 'billing_correction_increase_billed');
        $this->assertDatabaseCount('ClassSession', 4);
    }

    public function test_count_increase_rechecks_the_exact_week_and_requires_the_same_scheduling_choice(): void
    {
        $course = $this->weeklyUnbilled();
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $body = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '補排確認'];
        $request = fn ($extra) => $this->withToken($token)->postJson($url, $extra + $body);
        $old = $request(['preview' => true])->assertOk()->assertJsonMissingPath('schedule_plan');
        $request(['with_schedule' => true, 'confirmation_token' => $old->json('confirmation_token')])->assertStatus(409);
        $plan = $request(['preview' => true, 'with_schedule' => true])->assertOk()
            ->assertJsonPath('schedule_plan.sessions.0.session_date', '2026-09-21');
        $confirmation = ['confirmation_token' => $plan->json('confirmation_token')];
        $request($confirmation)->assertStatus(409);
        StudentClass::whereKey($course->ID)->update(['time' => '18:00']);
        $request($confirmation + ['with_schedule' => true])->assertStatus(409)
            ->assertJsonPath('code', 'billing_correction_confirmation_required');
        $this->assertDatabaseCount('ClassSession', 4);
        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 4, 'Charge' => 4400]);
    }

    public function test_count_increase_fails_if_the_student_gets_another_lesson_after_preview(): void
    {
        $course = $this->weeklyUnbilled();
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $body = ['new_session_count' => 6, 'new_charge' => 6600, 'reason' => '調整堂數', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $body + ['preview' => true])->assertOk()
            ->assertJsonCount(2, 'schedule_plan.sessions');
        $other = $this->course((int) $course->StudentID);
        ClassSession::create(['StudentClassID' => $other->ID, 'SessionDate' => '2026-09-28',
            'StartTime' => '17:00', 'EndTime' => '19:00', 'Status' => 'scheduled']);
        $this->withToken($token)->postJson($url, $body + ['confirmation_token' => $preview->json('confirmation_token')])
            ->assertStatus(409)->assertJsonPath('code', 'billing_correction_confirmation_required');
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-09-21']);
        $this->assertSame(4, (int) $course->fresh()->SessionCount);
        $retry = $this->withToken($token)->postJson($url, $body + ['preview' => true])->assertOk()
            ->assertJsonPath('schedule_plan.reason', 'conflict')->assertJsonPath('schedule_plan.unplanned', 2);
        $this->withToken($token)->postJson($url, $body + ['confirmation_token' => $retry->json('confirmation_token')])
            ->assertOk()->assertJsonPath('remaining_sessions', 5)->assertJsonPath('schedule_plan.sessions', []);
        $this->assertSame(4, ClassSession::where('StudentClassID', $course->ID)->count());
    }

    public function test_count_increase_rolls_back_the_first_slot_and_charge_if_the_second_late_slot_is_taken(): void
    {
        $course = $this->weeklyUnbilled();
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $body = ['new_session_count' => 6, 'new_charge' => 6600, 'reason' => '加兩堂', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $body + ['preview' => true])->assertOk()
            ->assertJsonCount(2, 'schedule_plan.sessions');
        $service = app(\App\Services\Billing\BillingCorrection::class);
        $this->app->instance(\App\Services\Billing\BillingCorrection::class, $service);
        $service->setAfterConfirmationTokenForTests(static function (int $id): void {
            ClassSession::create(['StudentClassID' => $id, 'SessionDate' => '2026-09-28',
                'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'cancelled']);
        });
        $this->withToken($token)->postJson($url, $body + ['confirmation_token' => $preview->json('confirmation_token')])
            ->assertStatus(409)->assertJsonPath('code', 'billing_correction_confirmation_stale');
        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 4, 'Charge' => 4400]);
        $this->assertDatabaseCount('ClassSession', 4);
        $this->assertDatabaseMissing('security_audit_events', ['event_type' => 'student_class.billing_contract_correction', 'outcome' => 'success']);
    }

    public function test_a_late_minutes_debit_rolls_back_the_whole_correction(): void
    {
        $course = $this->weeklyUnbilled();
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $body = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '核對補課分鐘', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $body + ['preview' => true])->assertOk()
            ->assertJsonCount(1, 'schedule_plan.sessions');
        $service = app(\App\Services\Billing\BillingCorrection::class);
        $this->app->instance(\App\Services\Billing\BillingCorrection::class, $service);
        $service->setAfterConfirmationTokenForTests(static function (int $id): void {
            $row = ClassSession::where('StudentClassID', $id)->where('Status', 'attended')->value('id');
            SessionDeductionLedger::create(['student_class_id' => $id, 'class_session_id' => $row,
                'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 180]);
        });
        $this->withToken($token)->postJson($url, $body + ['confirmation_token' => $preview->json('confirmation_token')])
            ->assertStatus(409)->assertJsonPath('code', 'billing_correction_confirmation_stale');
        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 4, 'Charge' => 4400]);
        $this->assertDatabaseCount('ClassSession', 4);
    }

    public static function staleCountRequests(): array
    {
        return [['preview'], ['confirmation_token']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('staleCountRequests')]
    public function test_count_request_never_dispatches_a_date_mode_write(string $field): void
    {
        $course = $this->weeklyUnbilled();
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $payload = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '試算更新', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $payload + ['preview' => true])->assertOk();
        StudentClass::whereKey($course->ID)->update(['ScheduleMode' => 'date']);
        $bill = $this->openInvoice($course->StudentID, $course->ID, '2026-08-25', 4400);
        $value = $field === 'preview' ? true : $preview->json('confirmation_token');
        $this->withToken($token)->postJson($url, $payload + [$field => $value])->assertStatus(409);
        unset($payload['with_schedule']);
        $this->withToken($token)->postJson($url, $payload + [$field => $value])->assertStatus(409);
        $this->assertSame(4400, (int) $bill->fresh()->TotalAmount);
        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 4, 'Charge' => 4400]);
        $this->assertDatabaseCount('ClassSession', 4);
    }

    private function reserveOnCalendar(StudentClass $course, string $date, array $changes = []): int
    {
        return DB::table('schedules')->insertGetId($changes + [
            'student_course_id' => $course->ID, 'student_id' => $course->StudentID, 'teacher_id' => $course->TeacherID,
            'branch_id' => 1, 'schedule_date' => $date, 'day_of_week' => 2, 'subject' => 'math',
            'start_time' => '16:00', 'end_time' => '18:00', 'duration_hours' => 2, 'class_type' => 'one_on_one',
            'status' => 'scheduled', 'type' => 'regular', 'deduction' => 1,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function test_unmaterialized_booking_counts_once_through_confirmation_and_attendance_read(bool $weeklyFirst): void
    {
        $course = $this->weeklyUnbilled();
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $payload = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '行事曆已有一堂', 'with_schedule' => true];
        $this->reserveOnCalendar($course, '2026-09-14');
        $this->reserveOnCalendar($course, '2026-09-22', ['original_schedule_date' => '2026-09-21', 'original_start_time' => '09:00']);
        $this->reserveOnCalendar($course, '2026-09-22');
        $preview = $this->withToken($token)->postJson($url, $payload + ['preview' => true])->assertOk();
        $this->assertDatabaseCount('ClassSession', 4);
        $this->withToken($token)->postJson($url, $payload + ['confirmation_token' => $preview->json('confirmation_token')])->assertOk();
        foreach ($weeklyFirst ? ['21', '22'] : ['22', '21'] as $day) {
            $this->withToken($token)->getJson("/api/v1/class-sessions?branch_id=1&start=2026-09-$day&end=2026-09-$day")->assertOk();
        }
        $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-09-22']);
        $this->assertDatabaseCount('ClassSession', 5);
        $preview->assertJsonCount(0, 'schedule_plan.sessions')->assertJsonPath('schedule_plan.covered', 1);
        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 5, 'Charge' => 5500]);
    }

    public function test_calendar_change_invalidates_even_a_covered_preview_and_only_the_true_shortfall_is_appended(): void
    {
        $course = $this->weeklyUnbilled();
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $payload = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '核對原有預約', 'with_schedule' => true];
        $id = $this->reserveOnCalendar($course, '2026-09-22');
        $this->reserveOnCalendar($course, '2026-09-30', ['type' => 'extra']);
        $preview = $this->withToken($token)->postJson($url, $payload + ['preview' => true])->assertOk()
            ->assertJsonCount(0, 'schedule_plan.sessions')->assertJsonPath('schedule_plan.covered', 1);
        DB::table('schedules')->where('id', $id)->update(['schedule_date' => '2026-09-23']);
        $this->withToken($token)->postJson($url, $payload + ['confirmation_token' => $preview->json('confirmation_token')])
            ->assertStatus(409);
        $payload['new_session_count'] = 6;
        $payload['new_charge'] = 6600;
        $new = $this->withToken($token)->postJson($url, $payload + ['preview' => true])->assertOk()
            ->assertJsonPath('schedule_plan.covered', 1)->assertJsonCount(1, 'schedule_plan.sessions')
            ->assertJsonPath('schedule_plan.sessions.0.session_date', '2026-09-28');
        $this->withToken($token)->postJson($url, $payload + ['confirmation_token' => $new->json('confirmation_token')])->assertOk();
        $this->assertDatabaseCount('ClassSession', 5);
        $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-09-28']);
    }

    public function test_dated_cancellation_without_a_session_invalidates_the_proposed_tail(): void
    {
        $course = $this->weeklyUnbilled();
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $payload = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '確認前取消', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $payload + ['preview' => true])->assertOk()
            ->assertJsonPath('schedule_plan.sessions.0.session_date', '2026-09-21');
        $id = DB::table('schedules')->insertGetId([
            'student_course_id' => $course->ID, 'student_id' => $course->StudentID, 'teacher_id' => $course->TeacherID,
            'branch_id' => 1, 'schedule_date' => '2026-09-21', 'day_of_week' => 1, 'subject' => 'math',
            'start_time' => '16:00', 'end_time' => '18:00', 'duration_hours' => 2, 'class_type' => 'one_on_one',
            'status' => 'cancelled', 'type' => 'regular', 'deduction' => 1,
        ]);
        $this->withToken($token)->postJson($url, $payload + ['confirmation_token' => $preview->json('confirmation_token')])
            ->assertStatus(409);
        $this->assertSame('conflict', $this->increasePlan($course)['reason']);
        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 4, 'Charge' => 4400]);
        $this->assertDatabaseHas('schedules', ['id' => $id, 'status' => 'cancelled']);
        $this->assertDatabaseCount('ClassSession', 4);
        DB::table('schedules')->where('id', $id)->update([
            'status' => 'scheduled', 'schedule_date' => '2026-09-22', 'original_schedule_date' => '2026-09-21',
            'original_start_time' => '16:00',
        ]);
        $this->assertSame(1, $this->increasePlan($course)['covered']);
        DB::table('schedules')->where('id', $id)->update(['status' => 'cancelled']);
        $this->assertSame('conflict', $this->increasePlan($course)['reason']);
        DB::table('schedules')->where('id', $id)->update(['original_start_time' => '09:00']);
        $this->assertCount(1, $this->increasePlan($course)['sessions']);
        DB::table('schedules')->where('id', $id)->update(['schedule_date' => '2026-09-21', 'start_time' => '17:15']);
        $this->assertSame('conflict', $this->increasePlan($course)['reason']);
        DB::table('schedules')->where('id', $id)->update(['status' => 'superseded', 'start_time' => '16:00']);
        $this->assertCount(1, $this->increasePlan($course)['sessions']);
        DB::table('schedules')->insert([
            'student_course_id' => $course->ID, 'student_id' => $course->StudentID, 'teacher_id' => $course->TeacherID,
            'branch_id' => 1, 'schedule_date' => '2026-09-22', 'day_of_week' => 2, 'subject' => 'math',
            'start_time' => '16:00', 'end_time' => '18:00', 'duration_hours' => 2, 'class_type' => 'one_on_one',
            'status' => 'scheduled', 'type' => 'regular', 'deduction' => 1, 'original_schedule_id' => $id,
        ]);
        $this->assertSame('conflict', $this->increasePlan($course)['reason']);
    }

    public function test_increase_with_fractional_minutes_needs_a_manual_slot(): void
    {
        $course = $this->weeklyUnbilled();
        $id = ClassSession::where('StudentClassID', $course->ID)->where('Status', 'attended')->value('id');
        SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $id,
            'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 180]);
        $plan = $this->increasePlan($course);
        $this->assertSame('manual', $plan['reason']);
        $this->assertSame([], $plan['sessions']);
    }

    public function test_extra_minutes_already_deducted_do_not_create_an_unfunded_booking(): void
    {
        $course = $this->weeklyUnbilled(['SessionCount' => 1, 'Charge' => 1100, 'RemainingSessions' => 0]);
        ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->update(['Status' => 'cancelled']);
        $row = ClassSession::where('StudentClassID', $course->ID)->where('Status', 'attended')->firstOrFail();
        SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $row->id,
            'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 240]);
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $payload = ['new_session_count' => 2, 'new_charge' => 2200, 'reason' => '補足已用分鐘', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $payload + ['preview' => true])->assertOk()
            ->assertJsonCount(0, 'schedule_plan.sessions')->assertJsonPath('schedule_plan.covered', 1);
        $larger = $this->increasePlan($course, 3);
        $this->assertSame(1, $larger['covered']);
        $this->assertCount(1, $larger['sessions']);
        $this->withToken($token)->postJson($url, $payload + ['confirmation_token' => $preview->json('confirmation_token')])
            ->assertOk()->assertJsonPath('remaining_sessions', 0);
        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 2, 'RemainingMinutes' => 0]);
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID, 'Status' => 'scheduled']);
        $this->withToken($token)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-09-21&end=2026-09-21')->assertOk();
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID, 'Status' => 'scheduled']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['time'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['duration'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['end'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['moved'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['cancel'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['teacher'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['minutes'])]
    public function test_an_unplanned_increase_stays_unplanned_after_the_ordinary_attendance_read(string $why): void
    {
        $course = $this->weeklyUnbilled(match ($why) {
            'time' => ['time' => null],
            'duration' => ['deduction_basis' => 'actual_duration', 'standard_lesson_minutes' => 120],
            'end' => ['EndDate' => '2026-09-19'],
            'moved' => ['EndDate' => '2026-09-27'],
            default => [],
        });
        [$token] = $this->director();
        if ($why === 'moved') {
            ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-09-14')->update([
                'OriginalSessionDate' => '2026-09-21', 'OriginalStartTimeHM' => '16:00',
            ]);
        } elseif ($why === 'cancel') {
            $this->reserveOnCalendar($course, '2026-09-21', ['status' => 'cancelled']);
        } elseif ($why === 'teacher') {
            $other = $this->course((int) $this->student()->id, ['TeacherID' => $course->TeacherID]);
            ClassSession::create(['StudentClassID' => $other->ID, 'SessionDate' => '2026-09-21',
                'StartTime' => '17:30', 'EndTime' => '19:30', 'Status' => 'scheduled']);
        } elseif ($why === 'minutes') {
            $row = ClassSession::where('StudentClassID', $course->ID)->where('Status', 'attended')->value('id');
            SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $row,
                'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 180]);
        }
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $body = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '確認一堂待排', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $body + ['preview' => true])->assertOk()
            ->assertJsonPath('schedule_plan.unplanned', 1);
        $this->withToken($token)->postJson($url, $body + ['confirmation_token' => $preview->json('confirmation_token')])
            ->assertOk()->assertJsonPath('schedule_plan.unplanned', 1);
        $count = fn () => ClassSession::where('StudentClassID', $course->ID)->count();
        $this->assertSame(4, $count());
        Carbon::setTestNow(Carbon::parse('2026-09-21 08:00:00', 'Asia/Taipei'));
        [$token] = $this->director();
        $today = $this->withToken($token)->getJson('/api/v1/director/today-sessions?branch_id=1')->assertOk();
        $this->withToken($token)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-09-21&end=2026-09-21')->assertOk();
        $this->assertSame(4, $count());
        $this->assertNotContains((int) $course->ID, array_column($today->json('data'), 'student_class_id'));
    }


    public function test_a_newer_calendar_cancellation_retires_the_old_booking_for_quota_and_repair(): void
    {
        $course = $this->weeklyUnbilled();
        $this->reserveOnCalendar($course, '2026-09-21');
        $this->reserveOnCalendar($course, '2026-09-21', ['status' => 'cancelled']);
        [$token] = $this->director();
        $plan = $this->confirmExtra($course, $token, 5);
        $this->withToken($token)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-09-21&end=2026-09-21')->assertOk();
        $this->assertSame(1, $plan['unplanned']);
        $this->assertDatabaseCount('ClassSession', 4);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['2026-09-22'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['2026-09-28'])]
    public function test_accepted_dated_lesson_is_not_swapped_back_to_the_series(string $booked): void
    {
        $course = $this->weeklyUnbilled(['StartDate' => '2026-09-14', 'SessionCount' => 1, 'Charge' => 1100,
            'RemainingSessions' => 1, 'UsedSessions' => 0]);
        ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '<', '2026-09-14')->delete();
        $this->reserveOnCalendar($course, $booked);
        [$token] = $this->director();
        $this->assertSame(1, $this->confirmExtra($course, $token, 2)['covered']);
        foreach ([$booked, '2026-09-21', $booked] as $date) {
            $this->withToken($token)->getJson("/api/v1/class-sessions?branch_id=1&start=$date&end=$date")->assertOk();
        }
        $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => $booked, 'Status' => 'scheduled']);
        $this->assertDatabaseCount('ClassSession', 2);
    }

    public function test_overlapping_weekly_times_left_unplanned_are_not_added_by_attendance(): void
    {
        $course = $this->weeklyUnbilled(['week1' => 1, 'time1' => '16:30', 'duration1' => 60,
            'SessionCount' => 1, 'Charge' => 1100, 'RemainingSessions' => 0]);
        ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->delete();
        [$token] = $this->director();
        $this->assertSame(3, $this->confirmExtra($course, $token, 4)['unplanned']);
        $this->withToken($token)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-08-31&end=2026-08-31')->assertOk();
        $this->assertDatabaseCount('ClassSession', 1);
    }

    private function confirmExtra(StudentClass $course, string $token, int $count): array
    {
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $body = ['new_session_count' => $count, 'new_charge' => 1100 * $count, 'reason' => '核對原排課', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $body + ['preview' => true])->assertOk();
        $saved = $this->withToken($token)->postJson($url, $body + ['confirmation_token' => $preview->json('confirmation_token')])->assertOk();
        $this->assertSame($preview->json('schedule_plan'), $saved->json('schedule_plan'));

        return $saved->json('schedule_plan');
    }

    public function test_shorter_calendar_booking_keeps_its_end_time_beside_the_confirmed_lesson(): void
    {
        $course = $this->weeklyUnbilled(['week1' => 1, 'time1' => '17:00', 'duration1' => 60,
            'SessionCount' => 1, 'Charge' => 1100, 'RemainingSessions' => 0, 'StartDate' => '2026-09-14']);
        ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '<', '2026-09-14')->delete();
        ClassSession::where('StudentClassID', $course->ID)->update(['Status' => 'attended']);
        $this->reserveOnCalendar($course, '2026-09-21', ['end_time' => '17:00', 'duration_hours' => 1]);
        Carbon::setTestNow(Carbon::parse('2026-09-15 09:00', 'Asia/Taipei'));
        [$token] = $this->director();
        $plan = $this->confirmExtra($course, $token, 3);
        $this->assertSame(1, $plan['covered']);
        $this->assertSame([['session_date' => '2026-09-21', 'start_time' => '17:00', 'end_time' => '18:00']], $plan['sessions']);
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00', 'Asia/Taipei'));
        [$token] = $this->director();
        $today = $this->withToken($token)->getJson('/api/v1/director/today-sessions?branch_id=1')->assertOk();
        $this->withToken($token)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-09-21&end=2026-09-21')->assertOk();
        $rows = ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-09-21')->orderBy('StartTime')->get();
        $this->assertSame(['16:00-17:00', '17:00-18:00'], $rows->map(fn ($s) => substr($s->StartTime, 0, 5).'-'.substr($s->EndTime, 0, 5))->all());
        $today->assertJsonCount(2, 'data');
        $this->assertDatabaseCount('ClassSession', 3);
    }

    public function test_automatic_extension_does_not_overlap_a_lesson_already_moved_inside_this_course(): void
    {
        $course = $this->weeklyUnbilled(['SessionCount' => 5, 'Charge' => 5500, 'Paid' => 0,
            'PurchasedMinutes' => 600, 'RemainingMinutes' => 480, 'RemainingSessions' => 4]);
        ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-09-14')->update([
            'SessionDate' => '2026-09-21', 'StartTime' => '17:00', 'EndTime' => '19:00', 'IsContractException' => 1,
            'OriginalSessionDate' => '2026-09-14', 'OriginalStartTimeHM' => '16:00',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00', 'Asia/Taipei'));
        [$token] = $this->director();
        $today = $this->withToken($token)->getJson('/api/v1/director/today-sessions?branch_id=1')->assertOk();
        $this->withToken($token)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-09-21&end=2026-09-21')->assertOk();
        $this->assertDatabaseCount('ClassSession', 4);
        $today->assertJsonCount(1, 'data');
    }

    private function weeklyUnbilled(array $overrides = []): StudentClass
    {
        $this->pinClockBeforeFixtureDates();
        $student = $this->student();
        $teacher = User::create(['LoginName' => uniqid('plan-').'@example.com', 'Name' => '合成授課老師',
            'PSW' => 'test', 'type' => 'T', 'phone' => '', 'MustChangePassword' => false]);
        UserCampus::create(['UserID' => $teacher->id, 'CampusID' => 1, 'Approved' => 1, 'Admin' => 0]);
        $course = $this->course($student->id, $overrides + [
            'TeacherID' => $teacher->id, 'StartDate' => '2026-08-24', 'week' => 1, 'time' => '16:00',
            'SessionCount' => 4, 'RemainingSessions' => 3, 'UsedSessions' => 1, 'Charge' => 4400,
        ]);
        foreach (['2026-08-24', '2026-08-31', '2026-09-07', '2026-09-14'] as $i => $date) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => $i ? 'scheduled' : 'attended']);
        }

        return $course->fresh();
    }

    public function test_weekly_increase_previews_one_more_lesson_and_creates_only_that_lesson_on_confirmation(): void
    {
        $course = $this->weeklyUnbilled();
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $payload = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '合約原約定五堂', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $payload + ['preview' => true])->assertOk()
            ->assertJsonPath('schedule_plan.sessions.0.session_date', '2026-09-21')
            ->assertJsonPath('schedule_plan.sessions.0.start_time', '16:00')
            ->assertJsonPath('schedule_plan.sessions.0.end_time', '18:00')
            ->assertJsonPath('schedule_plan.unplanned', 0)->assertJsonCount(1, 'schedule_plan.sessions');
        $this->assertDatabaseCount('ClassSession', 4);
        $body = $payload + ['confirmation_token' => $preview->json('confirmation_token')];
        $this->withToken($token)->postJson($url, $body)->assertOk()
            ->assertJsonPath('schedule_plan', $preview->json('schedule_plan'))
            ->assertJsonPath('remaining_sessions', 4);
        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 5, 'Charge' => 5500]);
        $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-09-21',
            'StartTime' => '16:00:00', 'EndTime' => '18:00:00', 'Status' => 'scheduled']);
        $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-08-24', 'Status' => 'attended']);
        $this->withToken($token)->postJson($url, $body)->assertStatus(422);
        $this->assertDatabaseCount('ClassSession', 5);
        $this->assertDatabaseCount('Invoice', 0);
    }

    private function increasePlan(StudentClass $course, int $newCount = 5, int $observed = 1): array
    {
        $history = ClassSession::where('StudentClassID', $course->ID)
            ->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')->get();

        $quota = ContractSessionSchedule::partitionExcessScheduledRows($history, $newCount);
        return app(BillingCountIncreasePlan::class)->forCourse($course, $history, $newCount, $observed, $quota)['effects'];
    }

    public function test_count_increase_plan_adds_only_new_future_slots_and_is_read_only(): void
    {
        $course = $this->weeklyUnbilled();
        $plan = $this->increasePlan($course, 6);
        $this->assertSame([
            ['session_date' => '2026-09-21', 'start_time' => '16:00', 'end_time' => '18:00'],
            ['session_date' => '2026-09-28', 'start_time' => '16:00', 'end_time' => '18:00'],
        ], $plan['sessions']);
        $this->assertSame(0, $plan['unplanned']);
        $this->assertSame(0, $plan['covered']);
        $this->assertSame(4, (int) $course->SessionCount);
        $this->assertDatabaseHas('StudentClass', ['ID' => $course->ID, 'SessionCount' => 4, 'Charge' => 4400]);
        $this->assertDatabaseCount('ClassSession', 4);
        $this->assertDatabaseCount('Invoice', 0);
        $this->assertDatabaseCount('session_deduction_ledger', 0);
    }

    public function test_count_increase_plan_does_not_add_lessons_for_observed_usage_or_existing_reservations(): void
    {
        $course = $this->weeklyUnbilled();
        $covered = $this->increasePlan($course, 5, 2);
        $this->assertSame(1, $covered['covered']);
        $this->assertSame([], $covered['sessions']);
        $this->assertSame(0, $covered['unplanned']);
        $course->SessionCount = 3;
        $this->assertSame([], $this->increasePlan($course, 4)['sessions']);
        $this->assertSame(1, count($this->increasePlan($course, 5)['sessions']));
    }

    public function test_count_increase_does_not_count_a_deducted_scheduled_row_twice(): void
    {
        $course = $this->weeklyUnbilled();
        $row = ClassSession::where('StudentClassID', $course->ID)->orderBy('SessionDate')->firstOrFail();
        $row->update(['Status' => 'scheduled']);
        SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $row->id,
            'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]);
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";
        $body = ['new_session_count' => 5, 'new_charge' => 5500, 'reason' => '舊預排已扣堂', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $body + ['preview' => true])->assertOk()
            ->assertJsonPath('observed_used_sessions', 1)
            ->assertJsonPath('schedule_plan.sessions.0.session_date', '2026-09-21')
            ->assertJsonPath('schedule_plan.covered', 0);
        $this->withToken($token)->postJson($url, $body + ['confirmation_token' => $preview->json('confirmation_token')])
            ->assertOk()->assertJsonPath('observed_used_sessions', 1)->assertJsonPath('remaining_sessions', 4);
        $this->assertDatabaseCount('ClassSession', 5);
        $this->assertDatabaseCount('session_deduction_ledger', 1);
        $this->assertDatabaseHas('ClassSession', ['id' => $row->id, 'Status' => 'scheduled']);
    }

    public function test_legacy_leave_still_labelled_scheduled_cannot_cover_an_extra_lesson(): void
    {
        $course = $this->weeklyUnbilled(['SessionCount' => 3, 'Charge' => 3300]);
        $id = ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-08-31')->value('id');
        StudentSignIn::create(['StudentClassID' => $course->ID, 'StudentID' => $course->StudentID, 'CampusID' => 1,
            'ClassSessionID' => $id, 'Status' => 'leave', 'SignInDT' => '2026-08-31 16:00:00', 'SignOutDT' => '2026-08-31 18:00:00']);
        $plan = $this->increasePlan($course, 4);
        $this->assertSame(['2026-09-21'], array_column($plan['sessions'], 'session_date'));
        $this->assertSame(0, $plan['covered']);
    }

    public function test_count_increase_plan_never_reconstructs_a_moved_or_cancelled_slot(): void
    {
        $course = $this->weeklyUnbilled();
        ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-09-07')
            ->update(['SessionDate' => '2026-09-08', 'IsContractException' => 1]);
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-09-21',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'cancelled']);
        $plan = $this->increasePlan($course);
        $this->assertSame(['2026-09-28'], array_column($plan['sessions'], 'session_date'));
        $this->assertDatabaseCount('ClassSession', 5);
        $this->assertDatabaseHas('ClassSession', ['SessionDate' => '2026-09-21', 'Status' => 'cancelled']);
    }

    public function test_count_increase_plan_needs_a_real_template_and_only_applies_to_a_local_single_course(): void
    {
        $course = $this->weeklyUnbilled();
        $original = $course->getAttributes();
        foreach ([
            ['time' => null], ['week' => null], ['week1' => 3, 'time1' => null], ['time' => '25:00'],
            ['time' => '23:45'], ['Stop' => 1], ['Paid' => 1], ['PackageID' => 5], ['teaching_campus_id' => 2],
            ['SessionDuration' => 1500], ['week1' => 3, 'time1' => '16:00', 'duration1' => 1500],
            ['deduction_basis' => 'actual_duration', 'standard_lesson_minutes' => 60],
            ['TeacherID' => 0], ['TeacherID' => 99999], ['ScheduleMode' => 'date'], ['ClassType' => 'partner'],
            ['scheduling_policy' => 'manual_occurrence'], ['EndDate' => '2026-09-19'],
        ] as $values) {
            $course->setRawAttributes($values + $original);
            $plan = $this->increasePlan($course);
            $this->assertSame([], $plan['sessions'], json_encode($values));
            $this->assertSame(1, $plan['unplanned']);
        }
        $course->setRawAttributes($original);
        $this->assertSame([], $this->increasePlan($course, 3)['sessions']);
        $this->assertSame([], $this->increasePlan($course, 1000000)['sessions']);
        $this->assertDatabaseCount('ClassSession', 4);
    }

    public function test_count_increase_plan_leaves_conflicted_dates_for_manual_arrangement(): void
    {
        $course = $this->weeklyUnbilled();
        foreach ([[$course->StudentID, 88888], [$this->student()->id, $course->TeacherID]] as [$student, $teacher]) {
            $other = $this->course((int) $student, ['TeacherID' => $teacher]);
            $collision = ClassSession::create(['StudentClassID' => $other->ID, 'SessionDate' => '2026-09-21',
                'StartTime' => '17:30', 'EndTime' => '19:30', 'Status' => 'scheduled']);
            $plan = $this->increasePlan($course, 6);
            $this->assertSame('conflict', $plan['reason']);
            $this->assertSame(2, $plan['unplanned']);
            $this->assertSame([], $plan['sessions']);
            $collision->update(['Status' => 'cancelled']);
        }
        $this->assertSame(2, count($this->increasePlan($course, 6)['sessions']));
    }

    public function test_count_increase_plan_skips_the_original_time_of_a_lesson_moved_earlier(): void
    {
        $course = $this->weeklyUnbilled();
        ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-09-14')->update([
            'OriginalSessionDate' => '2026-09-21', 'OriginalStartTimeHM' => '16:00', 'IsContractException' => 1,
        ]);
        $plan = $this->increasePlan($course);
        $this->assertSame(['2026-09-28'], array_column($plan['sessions'], 'session_date'));
    }

    public function test_count_increase_plan_preserves_second_time_and_stops_at_an_overlap(): void
    {
        $course = $this->weeklyUnbilled(['week1' => 1, 'time1' => '18:30', 'duration1' => 60]);
        $sessions = $this->increasePlan($course, 6)['sessions'];
        $this->assertSame(['2026-09-14', '2026-09-21'], array_column($sessions, 'session_date'));
        $this->assertSame(['18:30', '16:00'], array_column($sessions, 'start_time'));
        $this->assertSame(['19:30', '18:00'], array_column($sessions, 'end_time'));
        $course->time1 = '16:30';
        $this->assertSame([], $this->increasePlan($course, 6)['sessions']);
    }

    /** @return array{0:string,1:int} */
    private function director(): array
    {
        $user = User::create([
            'LoginName' => 'billing-correction-' . uniqid() . '@example.com',
            'Name' => '測試主任',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0900000000',
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return [$token, (int) $user->id];
    }

    private function student(): Student
    {
        return Student::create([
            'name' => '洪睿淵測試',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
    }

    private function course(int $studentId, array $overrides = []): StudentClass
    {
        return StudentClass::create(array_merge([
            'StudentID' => $studentId,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-05-01',
            'TotalHours' => 16,
            'Charge' => 8800,
            'Paid' => 0,
            'Rate' => 1100,
            'rate_unit' => 'session',
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 8,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
        ], $overrides));
    }

    public function test_one_on_three_count_increase_materializes_tail_within_capacity_and_blocks_when_full(): void
    {
        $course = $this->weeklyUnbilled(['ClassType' => 'one_on_three']);
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";

        // Two existing one_on_three classmates share the exact same teacher slot (2 + 1 = 3 <= capacity 3).
        foreach ([1, 2] as $_) {
            $mateStudent = $this->student();
            $mateCourse = $this->course($mateStudent->id, [
                'TeacherID' => $course->TeacherID, 'ClassType' => 'one_on_three',
                'StartDate' => '2026-08-24', 'week' => 1, 'time' => '16:00',
            ]);
            foreach (['2026-09-21', '2026-09-28'] as $date) {
                ClassSession::create([
                    'StudentClassID' => $mateCourse->ID, 'SessionDate' => $date,
                    'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
                ]);
            }
        }

        $payload = ['new_session_count' => 6, 'new_charge' => 6600, 'reason' => '一對三加堂', 'with_schedule' => true];
        $preview = $this->withToken($token)->postJson($url, $payload + ['preview' => true])->assertOk()
            ->assertJsonPath('schedule_plan.unplanned', 0)
            ->assertJsonPath('schedule_plan.reason', null)
            ->assertJsonCount(2, 'schedule_plan.sessions')
            ->assertJsonPath('schedule_plan.sessions.0.session_date', '2026-09-21')
            ->assertJsonPath('schedule_plan.sessions.1.session_date', '2026-09-28');

        $this->withToken($token)->postJson($url, $payload + ['confirmation_token' => $preview->json('confirmation_token')])
            ->assertOk()
            ->assertJsonPath('new_session_count', 6)
            ->assertJsonPath('new_charge', 6600);

        $this->assertSame(6, ClassSession::where('StudentClassID', $course->ID)->count());

        // Adding a 3rd classmate on 2026-10-05 fills capacity=3; extending to 7 must fail closed as conflict
        // and remain unplanned even after director today-sessions + ordinary attendance reads.
        $thirdStudent = $this->student();
        $thirdCourse = $this->course($thirdStudent->id, [
            'TeacherID' => $course->TeacherID, 'ClassType' => 'one_on_three',
            'StartDate' => '2026-08-24', 'week' => 1, 'time' => '16:00',
        ]);
        ClassSession::create([
            'StudentClassID' => $thirdCourse->ID, 'SessionDate' => '2026-10-05',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);
        // Also occupy 2026-10-05 for the first two classmates so 3 students are already booked.
        foreach (StudentClass::where('TeacherID', $course->TeacherID)->where('ID', '!=', $course->ID)->where('ID', '!=', $thirdCourse->ID)->get() as $mate) {
            ClassSession::create([
                'StudentClassID' => $mate->ID, 'SessionDate' => '2026-10-05',
                'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
            ]);
        }

        $fullBody = ['new_session_count' => 7, 'new_charge' => 7700, 'reason' => '滿員檢查', 'with_schedule' => true];
        $fullPreview = $this->withToken($token)->postJson($url, $fullBody + ['preview' => true])->assertOk()
            ->assertJsonPath('schedule_plan.sessions', [])
            ->assertJsonPath('schedule_plan.unplanned', 1)
            ->assertJsonPath('schedule_plan.reason', 'conflict');

        $this->withToken($token)->postJson($url, $fullBody + ['confirmation_token' => $fullPreview->json('confirmation_token')])
            ->assertOk()
            ->assertJsonPath('schedule_plan.unplanned', 1);
        $this->assertSame(6, ClassSession::where('StudentClassID', $course->ID)->count());

        Carbon::setTestNow(Carbon::parse('2026-10-05 08:00:00', 'Asia/Taipei'));
        [$token] = $this->director();
        $today = $this->withToken($token)->getJson('/api/v1/director/today-sessions?branch_id=1')->assertOk();
        $todayIds = collect($today->json('sessions') ?? [])->pluck('student_class_id')->all();
        $this->assertNotContains($course->ID, $todayIds);
        $this->withToken($token)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-10-05&end=2026-10-05')->assertOk();
        $this->assertSame(6, ClassSession::where('StudentClassID', $course->ID)->count());
    }

    public function test_one_on_two_count_increase_allows_one_classmate_and_blocks_one_on_one_overlap(): void
    {
        $course = $this->weeklyUnbilled(['ClassType' => 'one_on_two']);
        [$token] = $this->director();
        $url = "/api/v1/student-classes/{$course->ID}/billing-correction";

        // One existing one_on_two classmate shares 2026-09-21 (1 + 1 = 2 <= capacity 2).
        $mateStudent = $this->student();
        $mateCourse = $this->course($mateStudent->id, [
            'TeacherID' => $course->TeacherID, 'ClassType' => 'one_on_two',
            'StartDate' => '2026-08-24', 'week' => 1, 'time' => '16:00',
        ]);
        ClassSession::create([
            'StudentClassID' => $mateCourse->ID, 'SessionDate' => '2026-09-21',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);

        $this->withToken($token)->postJson($url, [
            'new_session_count' => 5, 'new_charge' => 5500, 'reason' => '一對二加堂', 'with_schedule' => true, 'preview' => true,
        ])->assertOk()
            ->assertJsonPath('schedule_plan.unplanned', 0)
            ->assertJsonPath('schedule_plan.sessions.0.session_date', '2026-09-21');

        // A one_on_one course on 2026-09-28 blocks extending to 6 sessions and stays unplanned after reads.
        $soloStudent = $this->student();
        $soloCourse = $this->course($soloStudent->id, [
            'TeacherID' => $course->TeacherID, 'ClassType' => 'one_on_one',
            'StartDate' => '2026-08-24', 'week' => 1, 'time' => '16:00',
        ]);
        ClassSession::create([
            'StudentClassID' => $soloCourse->ID, 'SessionDate' => '2026-09-28',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);

        $conflictBody = ['new_session_count' => 6, 'new_charge' => 6600, 'reason' => '一對一衝堂檢查', 'with_schedule' => true];
        $conflictPreview = $this->withToken($token)->postJson($url, $conflictBody + ['preview' => true])->assertOk()
            ->assertJsonPath('schedule_plan.sessions', [])
            ->assertJsonPath('schedule_plan.unplanned', 2)
            ->assertJsonPath('schedule_plan.reason', 'conflict');

        $this->withToken($token)->postJson($url, $conflictBody + ['confirmation_token' => $conflictPreview->json('confirmation_token')])
            ->assertOk()
            ->assertJsonPath('schedule_plan.unplanned', 2);
        $this->assertSame(4, ClassSession::where('StudentClassID', $course->ID)->count());

        Carbon::setTestNow(Carbon::parse('2026-09-28 08:00:00', 'Asia/Taipei'));
        [$token] = $this->director();
        $this->withToken($token)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-09-28&end=2026-09-28')->assertOk();
        $this->assertSame(0, ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-09-28')->count());
    }

    private function openInvoice(int $studentId, int $classId, string $issueDate, int $amount = 8000): Invoice
    {
        $invoice = Invoice::create(['StudentID' => $studentId, 'StudentClassID' => $classId,
            'IssueDate' => $issueDate, 'TotalAmount' => $amount, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $classId, 'Description' => 'Synthetic', 'Amount' => $amount]);

        return $invoice;
    }

    private function recordConfirmVoid(string $token, int $classId, int $invoiceId, int $amount, string $paymentDate): void
    {
        $reportId = $this->withToken($token)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $classId, 'invoice_id' => $invoiceId, 'payment_date' => $paymentDate,
            'payment_method' => 'cash', 'amount' => $amount,
        ])->assertOk()->json('report_id');
        $this->withToken($token)->putJson("/api/v1/payment-reports/{$reportId}/confirm")->assertOk();
        $this->withToken($token)->putJson("/api/v1/payment-reports/{$reportId}/void", ['void_reason' => 'Synthetic void'])->assertOk();
    }
}
