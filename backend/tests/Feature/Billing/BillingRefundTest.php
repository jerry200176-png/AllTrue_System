<?php

namespace Tests\Feature\Billing;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentReport;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\BillingPayableResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BillingRefundTest extends TestCase
{
    use RefreshDatabase;

    private function token(int $campusId = 1): string
    {
        $user = User::create(['LoginName' => 'refund-' . uniqid() . '@example.com', 'Name' => 'Director fixture', 'PSW' => 'secret',
            'type' => 'A', 'phone' => '0900000000', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    /** 8 lessons x 500 = 4000 paid, 2 deducted (the absence is not): refundable 3000. */
    private function course(string $mode = 'count', float $rate = 500, int $charge = 4000): StudentClass
    {
        $student = Student::create(['name' => 'Fixture', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create(['StudentID' => $student->id, 'TeacherID' => 1, 'GradeID' => 1, 'SubjectID' => 1, 'by1' => 2, 'Period' => 4,
            'StartDate' => '2026-10-01', 'EndDate' => '2026-12-31', 'TotalHours' => 16, 'Charge' => $charge, 'Rate' => $rate, 'SessionCount' => 8,
            'RemainingSessions' => 5, 'Paid' => 1, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => $mode]);
        foreach (['2026-10-05' => 'attended', '2026-10-12' => 'late', '2026-10-19' => 'absent', '2026-10-26' => 'cancelled'] as $d => $st) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $d, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $st]);
        }
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => now()->addDays(3)->toDateString(), 'StartTime' => '23:00', 'EndTime' => '23:59', 'Status' => 'scheduled']);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-10-01',
            'TotalAmount' => $charge, 'PaidAmount' => $charge, 'Status' => 'paid']);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => 'tuition', 'Amount' => $charge]);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => $charge, 'PaidAt' => '2026-10-01', 'Method' => 'cash']);

        return $course;
    }

    private function body(int $amount = 3000): array
    {
        return ['amount' => $amount, 'method' => 'cash', 'date' => now()->toDateString(), 'reason' => 'moved away'];
    }

    private function send(string $token, StudentClass $c, array $body)
    {
        return $this->withToken($token)->postJson("/api/v1/student-classes/{$c->ID}/refund", $body);
    }

    private function state(StudentClass $c): array
    {
        return app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([$c->ID], [$c->fresh()])[$c->ID];
    }

    public function test_preview_is_computed_by_the_server(): void
    {
        $c = $this->course();
        $this->withToken($this->token())->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertOk()
            ->assertExactJson(['paid' => 4000, 'used_lessons' => 2, 'rate' => 500, 'refundable' => 3000, 'minimum_refund' => 1, 'kept_remainder' => 0]);

        // Zero-refundable contract reports minimum_refund = 0 so the UI does not offer a refund below 0 or 1.
        $zero = $this->course(rate: 500, charge: 1000);
        $this->withToken($this->token())->getJson("/api/v1/student-classes/{$zero->ID}/refund/preview")->assertOk()
            ->assertExactJson(['paid' => 1000, 'used_lessons' => 2, 'rate' => 500, 'refundable' => 0, 'minimum_refund' => 0, 'kept_remainder' => 0]);
    }

    public function test_refund_balances_the_books_and_ends_the_contract(): void
    {
        $c = $this->course();
        $this->assertSame('paid', $this->state($c)['status']);
        $this->send($this->token(), $c, $this->body(2000))->assertOk();

        $state = $this->state($c);
        $this->assertSame('paid', $state['status']); // not owing: total was cut together with the money
        $this->assertSame(0, $state['outstanding']);
        $this->assertSame(2000, $state['applied']);
        $this->assertSame(-2000, (int) Payment::query()->where('Amount', '<', 0)->sum('Amount'));
        $this->assertSame(2000, (int) Invoice::query()->value('TotalAmount'));
        $this->assertSame('refund', Payment::where('Amount', '<', 0)->value('Method'));
        $this->assertSame(2000, (int) InvoiceItem::query()->sum('Amount')); // lines add up to the new total
        $invoiceId = Invoice::query()->value('id');
        $slip = $this->withToken($this->token())->getJson("/api/v1/invoices/{$invoiceId}/slip-data")->assertOk()->json('items');
        $this->assertContains(-2000, array_column($slip, 'amount'));
        $this->assertSame([2, 1000], [(int) $c->fresh()->SessionCount, (int) $c->fresh()->Charge]);
        $audit0 = json_decode((string) DB::table('security_audit_events')->where('event_type', 'student_class.refund')->value('metadata'), true);
        $this->assertSame([2000, 3000, 4000], [$audit0['amount'], $audit0['refundable'], $audit0['paid']]);
        $this->assertSame([8, 2, 4000, 1000], [$audit0['old_session_count'], $audit0['new_session_count'], $audit0['old_charge'], $audit0['new_charge']]);
        $c = $c->fresh();
        $this->assertSame([1, 'refunded', 0], [(int) $c->Stop, $c->closed_reason, (int) $c->RemainingSessions]);
        $this->assertSame(now()->toDateString(), substr((string) $c->EndDate, 0, 10));
        $this->assertSame(0, ClassSession::where('StudentClassID', $c->ID)->where('Status', 'scheduled')->count());
        $audit = DB::table('security_audit_events')->where('event_type', 'student_class.refund')->first();
        $this->assertNotNull($audit);
        $this->assertSame(64, strlen((string) (json_decode((string) $audit->metadata, true)['reason_hash'] ?? '')));
        $rows = $this->withToken($this->token())->getJson('/api/v1/accounting/settled-courses?branch_id=1')->assertOk()->json('data');
        $row = collect($rows)->firstWhere('student_class_id', $c->ID);
        $this->assertNotNull($row);
        $this->assertSame('歷史 · 已退費', $row['reconciliation_label']);
    }

    public function test_over_refund_is_refused(): void
    {
        $c = $this->course();
        $this->send($this->token(), $c, $this->body(3001))->assertStatus(422);
        $this->assertSame(0, Payment::where('Amount', '<', 0)->count());
        $this->assertSame(0, (int) $c->fresh()->Stop);
    }

    public function test_double_refund_is_refused(): void
    {
        $c = $this->course();
        $token = $this->token();
        $this->send($token, $c, $this->body())->assertOk();
        $this->send($token, $c, $this->body())->assertStatus(409);
        $this->assertSame(1, Payment::where('Amount', '<', 0)->count());
    }

    public function test_other_campus_director_is_refused(): void
    {
        $c = $this->course();
        $this->send($this->token(2), $c, $this->body())->assertForbidden();
        $this->assertSame(0, Payment::where('Amount', '<', 0)->count());
    }

    public function test_monthly_contract_is_refused(): void
    {
        $c = $this->course('date');
        $this->send($this->token(), $c, $this->body())->assertStatus(422);
    }

    public function test_refund_rolls_back_when_the_audit_row_cannot_be_written(): void
    {
        $c = $this->course();
        $token = $this->token();
        $fail = true;
        DB::listen(function ($query) use (&$fail) {
            if ($fail && str_starts_with($query->sql, 'insert into `security_audit_events`')) {
                $fail = false;
                throw new \RuntimeException('synthetic audit failure');
            }
        });
        $this->send($token, $c, $this->body())->assertStatus(500);
        $this->assertSame(0, Payment::where('Amount', '<', 0)->count());
        $this->assertSame(4000, (int) Invoice::query()->value('TotalAmount'));
        $this->assertSame(0, (int) $c->fresh()->Stop);
    }

    public function test_paused_contract_can_be_refunded_but_a_closed_one_cannot(): void
    {
        $token = $this->token();
        $c = $this->course();
        $c->forceFill(['Stop' => 1])->save();
        $this->withToken($token)->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertOk()->assertJsonPath('refundable', 3000);
        $this->send($token, $c, $this->body(3000))->assertOk();
        $this->assertSame('refunded', $c->fresh()->closed_reason);

        $d = $this->course();
        $d->forceFill(['Stop' => 1, 'closed_reason' => 'completed'])->save();
        $this->send($token, $d, $this->body(3000))->assertStatus(422);
        $this->assertSame(1, Payment::where('Amount', '<', 0)->count());
    }

    public function test_a_lesson_paused_after_it_started_blocks_the_refund_until_resolved(): void
    {
        $token = $this->token();
        $c = $this->course();
        $today = now()->toDateString();
        ClassSession::create(['StudentClassID' => $c->ID, 'SessionDate' => $today, 'StartTime' => '00:00', 'EndTime' => '00:01', 'Status' => 'scheduled']);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$c->ID}/pause", ['action' => 'pause'])->assertOk();

        $this->withToken($token)->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertStatus(422);
        $this->send($token, $c, $this->body(3000))->assertStatus(422);
        $this->assertSame(0, Payment::where('Amount', '<', 0)->count());

        $this->withToken($token)->postJson("/api/v1/student-classes/{$c->ID}/pause", ['action' => 'resume'])->assertOk();
        ClassSession::where('StudentClassID', $c->ID)->where('SessionDate', $today)->update(['Status' => 'cancelled']);
        $this->send($token, $c, $this->body(3000))->assertOk();
    }

    public function test_a_lesson_that_ended_today_stays_unknown_through_resume_until_marked(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-02 12:00:00'));
        $token = $this->token();
        $c = $this->course();
        $lesson = ClassSession::create(['StudentClassID' => $c->ID, 'SessionDate' => '2026-11-02', 'StartTime' => '10:00', 'EndTime' => '11:00', 'Status' => 'scheduled']);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$c->ID}/pause", ['action' => 'pause'])->assertOk();
        $this->send($token, $c, $this->body(2500))->assertStatus(422);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$c->ID}/pause", ['action' => 'resume'])->assertOk();
        $this->assertSame('scheduled', $lesson->fresh()->Status);

        $this->withToken($token)->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertStatus(422);
        $this->send($token, $c, $this->body(2500))->assertStatus(422);
        $this->assertSame(0, Payment::where('Amount', '<', 0)->count());

        DB::table('ClassSession')->where('id', $lesson->id)->update(['Status' => 'attended']);
        $this->send($token, $c, $this->body(2500))->assertOk();
    }

    public function test_absence_without_deduction_is_not_used(): void
    {
        $c = $this->course();
        // fixture: attended + late + absent(not deducted) => 2 used, refundable 3000
        $this->withToken($this->token())->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertOk()
            ->assertJson(['used_lessons' => 2, 'refundable' => 3000]);
    }

    public function test_hourly_priced_contract_is_refused(): void
    {
        $c = $this->course();
        $c->update(['rate_unit' => 'hour']);
        $this->send($this->token(), $c, $this->body(100))->assertStatus(422);
    }

    public function test_partially_paid_contract_refunds_net_cash_and_cancels_unpaid_balance(): void
    {
        $c = $this->course(rate: 500, charge: 5000);
        // Billed 5000, paid 4000 (1000 still unpaid), 2 lessons used (1000) => refundable 3000.
        Invoice::query()->update(['TotalAmount' => 5000, 'PaidAmount' => 4000, 'Status' => 'partial']);
        InvoiceItem::query()->update(['Amount' => 5000]);
        Payment::query()->update(['Amount' => 4000]);

        $token = $this->token();
        $this->withToken($token)->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertOk()
            ->assertExactJson(['paid' => 4000, 'used_lessons' => 2, 'rate' => 500, 'refundable' => 3000, 'minimum_refund' => 1, 'kept_remainder' => 0]);

        $this->send($token, $c, $this->body(3000))->assertOk();
        $inv = Invoice::query()->first();
        $this->assertSame([1000, 1000, 'paid'], [(int) $inv->TotalAmount, (int) $inv->PaidAmount, $inv->Status]);
        $this->assertSame(1000, (int) InvoiceItem::where('InvoiceID', $inv->id)->sum('Amount'));
        $state = $this->state($c);
        $this->assertSame('paid', $state['status']);
        $this->assertSame(0, $state['outstanding']);
        $this->assertSame('refunded', $c->fresh()->closed_reason);
    }

    public function test_refund_also_cancels_a_second_completely_unpaid_invoice_on_the_same_course(): void
    {
        $c = $this->course(rate: 500, charge: 4000);
        $unpaid = Invoice::create(['StudentID' => $c->StudentID, 'StudentClassID' => $c->ID, 'IssueDate' => '2026-10-15',
            'TotalAmount' => 2000, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        InvoiceItem::create(['InvoiceID' => $unpaid->id, 'StudentClassID' => $c->ID, 'Description' => 'extra', 'Amount' => 2000]);

        $token = $this->token();
        $this->send($token, $c, $this->body(3000))->assertOk();
        $this->assertSame([0, 0, 'paid'], [(int) $unpaid->fresh()->TotalAmount, (int) $unpaid->fresh()->PaidAmount, $unpaid->fresh()->Status]);
        $this->assertSame(0, (int) InvoiceItem::where('InvoiceID', $unpaid->id)->sum('Amount'));
        $this->assertSame(0, $this->state($c)['outstanding']);
    }

    public function test_invoice_shared_with_another_contract_is_refused(): void
    {
        $c = $this->course();
        $other = $this->course();
        InvoiceItem::create(['InvoiceID' => Invoice::query()->where('StudentClassID', $c->ID)->value('id'), 'StudentClassID' => $other->ID, 'Description' => 'x', 'Amount' => 100]);
        $this->send($this->token(), $c, $this->body(100))->assertStatus(422);
    }

    public function test_receipt_void_after_refund_is_refused_and_history_reason_is_set(): void
    {
        $c = $this->course();
        $token = $this->token();
        $this->send($token, $c, $this->body(1000))->assertOk();
        $report = PaymentReport::create(['StudentID' => $c->StudentID, 'StudentClassID' => $c->ID, 'InvoiceID' => Invoice::query()->value('id'),
            'reported_by_name' => 'x', 'report_token_hash' => str_repeat('a', 64), 'token_expires_at' => now()->addDay(), 'reported_amount' => 4000, 'status' => 'confirmed', 'payment_date' => '2026-10-01']);
        $this->withToken($token)->putJson("/api/v1/payment-reports/{$report->id}/void", ['void_reason' => 'x'])->assertStatus(422)->assertJson(['code' => 'void_course_refunded']);
        $list = $this->withToken($token)->getJson('/api/v1/student-classes?branch_id=1&student_id=' . $c->StudentID)->assertOk()->json();
        $row = collect($list['data'] ?? $list)->firstWhere('ID', $c->ID);
        $this->assertSame('refunded', $row['history_reason'] ?? null);
    }

    public function test_full_refund_of_an_unused_contract_is_settled_history(): void
    {
        $c = $this->course();
        ClassSession::where('StudentClassID', $c->ID)->delete();
        $token = $this->token();
        $this->send($token, $c, $this->body(4000))->assertOk();
        $this->assertNotSame('review_required', $this->state($c)['status']);
        $rows = $this->withToken($token)->getJson('/api/v1/accounting/settled-courses?branch_id=1')->assertOk()->json('data');
        $this->assertSame('歷史 · 已退費', collect($rows)->firstWhere('student_class_id', $c->ID)['reconciliation_label'] ?? null);
    }

    public function test_partial_refund_leaves_no_remaining_lessons_or_balance_review(): void
    {
        $c = $this->course();
        $token = $this->token();
        $this->send($token, $c, $this->body(3000))->assertOk();
        $list = $this->withToken($token)->getJson('/api/v1/student-classes?branch_id=1&student_id=' . $c->StudentID)->assertOk()->json();
        $row = collect($list['data'] ?? $list)->firstWhere('ID', $c->ID);
        $this->assertSame(0, (int) $row['remaining_sessions']);
        $this->assertNotSame('review_required', $row['usage_balance_status'] ?? null);
    }

    public function test_ledger_keeps_original_receipts_applied_after_a_refund(): void
    {
        $c = $this->course(rate: 500, charge: 4000);
        $inv = Invoice::query()->first();
        Payment::query()->update(['Amount' => 2000]);
        Payment::create(['InvoiceID' => $inv->id, 'Amount' => 2000, 'PaidAt' => '2026-10-02', 'Method' => 'cash']);
        $token = $this->token();
        $this->send($token, $c, $this->body(2500))->assertOk();
        $res = $this->withToken($token)->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$c->ID}")->assertOk();
        $this->assertSame([], collect($res->json('anomalies'))->where('code', 'overpayment_pending_review')->all());
        $statuses = collect($res->json('invoices.0.payments'))->pluck('application_status')->all();
        $this->assertSame(['applied', 'applied', 'refunded'], $statuses);
    }

    public function test_fractional_rate_rounds_only_at_the_end(): void
    {
        $c = $this->course(rate: 500.5, charge: 4004);
        $this->withToken($this->token())->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertOk()
            ->assertJson(['rate' => 500.5, 'refundable' => 3003]);
    }

    public function test_clients_cannot_write_a_refund_method_payment(): void
    {
        $c = $this->course();
        $inv = Invoice::query()->first();
        $this->withToken($this->token())->postJson("/api/v1/invoices/{$inv->id}/payments", ['Amount' => 100, 'PaidAt' => '2026-10-02', 'Method' => 'refund'])->assertStatus(422)->assertJsonValidationErrors(['Method']);
        $this->assertSame(0, Payment::where('Method', 'refund')->count());
    }

    public function test_positive_refund_method_row_is_not_treated_as_a_refund(): void
    {
        $c = $this->course();
        $inv = Invoice::query()->first();
        $row = Payment::create(['InvoiceID' => $inv->id, 'Amount' => 500, 'PaidAt' => '2026-10-02', 'Method' => 'refund']);
        $res = $this->withToken($this->token())->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$c->ID}")->assertOk();
        $this->assertSame('overpayment_pending_review', collect($res->json('invoices.0.payments'))->firstWhere('id', $row->id)['application_status']);
    }

    public function test_refunded_course_with_an_extra_payment_stays_in_review(): void
    {
        $c = $this->course();
        ClassSession::where('StudentClassID', $c->ID)->delete();
        $this->send($this->token(), $c, $this->body(4000))->assertOk();
        $this->assertNotSame('review_required', $this->state($c)['status']);
        DB::table('Payment')->insert(['InvoiceID' => Invoice::query()->value('id'), 'Amount' => 500, 'PaidAt' => '2026-10-20', 'Method' => 'cash']); // bypasses the model hook: an unattributed row
        $this->assertSame('review_required', $this->state($c)['status']);
    }

    public function test_attendance_is_locked_after_a_refund(): void
    {
        $c = $this->course();
        $this->send($this->token(), $c, $this->body(1000))->assertOk();
        $held = ClassSession::where('StudentClassID', $c->ID)->where('Status', 'attended')->first();
        $this->expectException(\Illuminate\Validation\ValidationException::class); // same guard the waived / amended locks use
        $held->update(['Status' => 'cancelled']);
    }

    public function test_overpaid_contract_includes_overpayment_in_refundable_and_clears_anomaly(): void
    {
        $c = $this->course(rate: 500, charge: 4000);
        // Billed 4000, paid 4500 (500 overpaid), 2 lessons used (1000) => refundable 3500.
        Payment::query()->update(['Amount' => 4500]);
        Invoice::query()->update(['PaidAmount' => 4500]);

        $token = $this->token();
        $this->withToken($token)->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertOk()
            ->assertExactJson(['paid' => 4500, 'used_lessons' => 2, 'rate' => 500, 'refundable' => 3500, 'minimum_refund' => 500, 'kept_remainder' => 0]);

        $this->send($token, $c, $this->body(3500))->assertOk();
        $inv = Invoice::query()->first();
        $this->assertSame([1000, 1000, 'paid'], [(int) $inv->TotalAmount, (int) $inv->PaidAmount, $inv->Status]);
        $this->assertSame(1000, (int) InvoiceItem::where('InvoiceID', $inv->id)->sum('Amount'));
        $state = $this->state($c);
        $this->assertSame('paid', $state['status']);
        $this->assertSame(0, $state['outstanding']);
        $ledger = $this->withToken($token)->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$c->ID}")->assertOk();
        $this->assertSame([], collect($ledger->json('anomalies'))->where('code', 'overpayment_pending_review')->all());
    }

    public function test_overpaid_refund_below_overpayment_minimum_is_refused_without_ledger_write(): void
    {
        $c = $this->course(rate: 500, charge: 4000);
        // Billed 4000, paid 4500 (500 overpaid), 2 lessons used (1000).
        Payment::query()->update(['Amount' => 4500]);
        Invoice::query()->update(['PaidAmount' => 4500]);

        $token = $this->token();
        $res = $this->send($token, $c, $this->body(100))->assertStatus(422);
        $this->assertStringContainsString('500', (string) ($res->json('errors.amount.0') ?? $res->json('message')));
        $this->assertSame(0, Payment::where('Amount', '<', 0)->count());
        $this->assertNull($c->fresh()->closed_reason);
        $this->assertSame([4000, 4500], [(int) Invoice::query()->first()->TotalAmount, (int) Invoice::query()->first()->PaidAmount]);
    }

    public function test_multi_invoice_refund_clears_older_invoice_overpayment_first(): void
    {
        $c = $this->course(rate: 500, charge: 4000);
        // Old invoice: billed 400, paid 500 (100 overpaid). New invoice: billed 3600, paid 3600. Total paid 4100, used 2x500=1000 => refundable 3100.
        $oldInv = Invoice::query()->first();
        $oldInv->update(['TotalAmount' => 400, 'PaidAmount' => 500, 'Status' => 'paid']);
        InvoiceItem::where('InvoiceID', $oldInv->id)->update(['Amount' => 400]);
        Payment::where('InvoiceID', $oldInv->id)->update(['Amount' => 500]);

        $newInv = Invoice::create(['StudentID' => $c->StudentID, 'StudentClassID' => $c->ID, 'IssueDate' => '2026-10-15',
            'TotalAmount' => 3600, 'PaidAmount' => 3600, 'Status' => 'paid']);
        InvoiceItem::create(['InvoiceID' => $newInv->id, 'StudentClassID' => $c->ID, 'Description' => '續費', 'Amount' => 3600]);
        Payment::create(['InvoiceID' => $newInv->id, 'Amount' => 3600, 'PaidAt' => '2026-10-15', 'Method' => 'cash']);

        $token = $this->token();
        $this->send($token, $c, $this->body(3100))->assertOk();
        $this->assertSame([400, 400, 'paid'], [(int) $oldInv->fresh()->TotalAmount, (int) $oldInv->fresh()->PaidAmount, $oldInv->fresh()->Status]);
        $this->assertSame([600, 600, 'paid'], [(int) $newInv->fresh()->TotalAmount, (int) $newInv->fresh()->PaidAmount, $newInv->fresh()->Status]);
        $this->assertSame(0, $this->state($c)['outstanding']);
        $ledger = $this->withToken($token)->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$c->ID}")->assertOk();
        $this->assertSame([], collect($ledger->json('anomalies'))->where('code', 'overpayment_pending_review')->all());
    }

    public function test_mixed_overpaid_and_unpaid_invoices_whose_overpayment_exceeds_refundable_refuse_in_both_preview_and_refund(): void
    {
        $c = $this->course(rate: 500, charge: 4000);
        // Old invoice: billed 400, paid 1200 (800 overpaid). New invoice: billed 3600, paid 0.
        // Used: 2 x 500 = 1000 => course refundable ceiling is 200, which is below the 800 overpayment floor.
        $oldInv = Invoice::query()->first();
        $oldInv->update(['TotalAmount' => 400, 'PaidAmount' => 1200, 'Status' => 'paid']);
        InvoiceItem::where('InvoiceID', $oldInv->id)->update(['Amount' => 400]);
        Payment::where('InvoiceID', $oldInv->id)->update(['Amount' => 1200]);

        $newInv = Invoice::create(['StudentID' => $c->StudentID, 'StudentClassID' => $c->ID, 'IssueDate' => '2026-10-15',
            'TotalAmount' => 3600, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        InvoiceItem::create(['InvoiceID' => $newInv->id, 'StudentClassID' => $c->ID, 'Description' => '續費', 'Amount' => 3600]);

        $token = $this->token();
        $preview = $this->withToken($token)->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertStatus(422);
        $previewMsg = (string) ($preview->json('errors.course.0') ?? $preview->json('message'));
        $this->assertStringContainsString('800', $previewMsg);
        $this->assertStringContainsString('200', $previewMsg);

        foreach ([200, 800] as $amount) {
            $res = $this->send($token, $c, $this->body($amount))->assertStatus(422);
            $refundMsg = (string) ($res->json('errors.course.0') ?? $res->json('message'));
            $this->assertStringContainsString('800', $refundMsg);
            $this->assertStringContainsString('200', $refundMsg);
        }

        // Zero writes and zero cross-invoice reallocation.
        $this->assertSame(0, Payment::where('Amount', '<', 0)->count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(2, InvoiceItem::count());
        $this->assertSame([400, 1200, 'paid'], [(int) $oldInv->fresh()->TotalAmount, (int) $oldInv->fresh()->PaidAmount, $oldInv->fresh()->Status]);
        $this->assertSame([3600, 0, 'unpaid'], [(int) $newInv->fresh()->TotalAmount, (int) $newInv->fresh()->PaidAmount, $newInv->fresh()->Status]);
        $this->assertNull($c->fresh()->closed_reason);
        $this->assertSame(0, (int) $c->fresh()->Stop);
    }

    public function test_estimate_and_non_formal_invoices_are_refused_without_mutating_status_or_items(): void
    {
        foreach ([Invoice::STATUS_ESTIMATE, 'cancelled'] as $nonFormalStatus) {
            $c = $this->course(rate: 500, charge: 4000);
            $estimate = Invoice::create([
                'StudentID' => $c->StudentID,
                'StudentClassID' => $c->ID,
                'IssueDate' => '2026-10-15',
                'TotalAmount' => 3000,
                'PaidAmount' => 0,
                'Status' => $nonFormalStatus,
            ]);
            InvoiceItem::create([
                'InvoiceID' => $estimate->id,
                'StudentClassID' => $c->ID,
                'Description' => '預估單',
                'Amount' => 3000,
            ]);

            $token = $this->token();
            $this->withToken($token)->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertStatus(422);
            $this->send($token, $c, $this->body(1000))->assertStatus(422);

            // Estimate / non-formal bill must stay untouched — never turned into Status='paid' or given refund items.
            $this->assertSame([3000, 0, $nonFormalStatus], [
                (int) $estimate->fresh()->TotalAmount,
                (int) $estimate->fresh()->PaidAmount,
                $estimate->fresh()->Status,
            ]);
            $this->assertSame(1, InvoiceItem::where('InvoiceID', $estimate->id)->count());
            $this->assertSame(0, Payment::where('InvoiceID', $estimate->id)->count());
            $this->assertNull($c->fresh()->closed_reason);
        }
    }

    public function test_mismatched_student_invoice_is_refused_without_mutation(): void
    {
        $c = $this->course(rate: 500, charge: 4000);
        $otherStudent = Student::create(['name' => 'Other Student', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $foreign = Invoice::create([
            'StudentID' => $otherStudent->id,
            'StudentClassID' => $c->ID,
            'IssueDate' => '2026-10-15',
            'TotalAmount' => 1000,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
        ]);

        $token = $this->token();
        $this->withToken($token)->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertStatus(422);
        $this->send($token, $c, $this->body(1000))->assertStatus(422);
        $this->assertSame([1000, 0, 'unpaid'], [(int) $foreign->fresh()->TotalAmount, (int) $foreign->fresh()->PaidAmount, $foreign->fresh()->Status]);
        $this->assertNull($c->fresh()->closed_reason);
    }

    public function test_signed_in_scheduled_lesson_is_not_cancelled(): void
    {
        $c = $this->course();
        $s = ClassSession::where('StudentClassID', $c->ID)->where('Status', 'scheduled')->first();
        DB::table('StudentSingIn')->insert(['StudentClassID' => $c->ID, 'ClassSessionID' => $s->id, 'StudentID' => $c->StudentID, 'TeacherID' => 1, 'Status' => 'present', 'SignInDT' => now()]);
        $this->send($this->token(), $c, $this->body(1000))->assertOk();
        $this->assertSame('scheduled', $s->fresh()->Status);
        $list = $this->withToken($this->token())->getJson('/api/v1/student-classes?branch_id=1&student_id=' . $c->StudentID)->assertOk()->json();
        $this->assertNotSame('review_required', collect($list['data'] ?? $list)->firstWhere('ID', $c->ID)['usage_balance_status'] ?? null);
    }

    public function test_pause_and_close_are_refused_on_a_refunded_contract(): void
    {
        $c = $this->course();
        $token = $this->token();
        $this->send($token, $c, $this->body(1000))->assertOk();
        $this->withToken($token)->postJson("/api/v1/student-classes/{$c->ID}/pause", ['action' => 'pause', 'reason' => 'completed'])->assertStatus(422);
        $this->assertSame('refunded', $c->fresh()->closed_reason);
    }

    public function test_learning_record_rollback_is_refused_on_a_refunded_contract(): void
    {
        $c = $this->course();
        $token = $this->token();
        $s = ClassSession::where('StudentClassID', $c->ID)->where('Status', 'attended')->first();
        $lr = \App\Models\LearningRecord::create(['StudentClassID' => $c->ID, 'StudentID' => $c->StudentID, 'ClassSessionID' => $s->id, 'TeacherID' => 1, 'Content' => 'x', 'Status' => 'approved']);
        $this->send($token, $c, $this->body(1000))->assertOk();
        $this->withToken($token)->postJson("/api/v1/learning-records/{$lr->id}/rollback-approval", [])->assertStatus(422)->assertJsonPath('code', 'course_refunded');
        $this->assertSame('approved', $lr->fresh()->Status);
    }

    public function test_used_lessons_without_a_rate_are_refused(): void
    {
        $c = $this->course(rate: 0, charge: 8000);
        $token = $this->token();
        $this->withToken($token)->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertStatus(422);
        $this->send($token, $c, $this->body(100))->assertStatus(422);
    }

    public function test_unmarked_past_lesson_blocks_the_refund(): void
    {
        $c = $this->course();
        ClassSession::create(['StudentClassID' => $c->ID, 'SessionDate' => now()->subDays(2)->toDateString(), 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'scheduled']);
        $token = $this->token();
        $this->withToken($token)->getJson("/api/v1/student-classes/{$c->ID}/refund/preview")->assertStatus(422);
        $this->send($token, $c, $this->body(100))->assertStatus(422);
    }

    public function test_transfer_sessions_out_of_and_into_a_refunded_contract_is_refused(): void
    {
        $refunded = $this->course();
        $other = StudentClass::create(['StudentID' => $refunded->StudentID, 'TeacherID' => 1, 'GradeID' => 1, 'SubjectID' => 1, 'by1' => 2, 'Period' => 4,
            'StartDate' => '2026-10-01', 'EndDate' => '2026-12-31', 'TotalHours' => 16, 'Charge' => 1000, 'Rate' => 500, 'SessionCount' => 2, 'RemainingSessions' => 2,
            'Paid' => 0, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count']);
        $token = $this->token();
        $this->send($token, $refunded, $this->body(1000))->assertOk();
        $sid = ClassSession::where('StudentClassID', $refunded->ID)->where('Status', 'attended')->value('id');
        $this->withToken($token)->postJson("/api/v1/student-classes/{$refunded->ID}/transfer-sessions", ['session_ids' => [$sid], 'target_student_class_id' => $other->ID])->assertStatus(422);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$other->ID}/transfer-sessions", ['session_ids' => [$sid], 'target_student_class_id' => $refunded->ID])->assertStatus(422);
        $this->assertSame($refunded->ID, (int) ClassSession::find($sid)->StudentClassID);
    }

    public function test_no_new_payment_or_schedule_write_on_a_refunded_contract(): void
    {
        $c = $this->course();
        $token = $this->token();
        $this->send($token, $c, $this->body(1000))->assertOk();
        $inv = Invoice::query()->first();
        $this->assertSame(0, Payment::where('Amount', '>', 0)->where('PaidAt', '2026-11-01')->count());
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        Payment::create(['InvoiceID' => $inv->id, 'Amount' => 10, 'PaidAt' => '2026-11-01', 'Method' => 'cash']);
    }

    public function test_every_student_class_post_refuses_a_refunded_contract(): void
    {
        $c = $this->course();
        $token = $this->token();
        $this->send($token, $c, $this->body(1000))->assertOk();
        foreach (['add-session', 'renewal-confirm', 'purchase-batch', 'renew-monthly', 'convert-trial', 'confirm-payment', 'charge-correction', 'billing-correction',
                  'contract-amendment', 'split-contract', 'sibling-transfer', 'manual-sessions', 'continue-tutoring', 'convert-to-package'] as $path) {
            $this->withToken($token)->postJson("/api/v1/student-classes/{$c->ID}/{$path}", [])->assertStatus(422)->assertJsonPath('code', 'course_refunded');
        }
    }
}
