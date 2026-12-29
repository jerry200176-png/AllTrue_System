<?php

namespace Tests\Feature;

use App\Models\{Invoice, InvoiceItem, Payment, PaymentReport, StudentClass};
use App\Services\Billing\{BillCorrection, ExistingCourseCreditPreview};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SubjectCreditFixtures;
use Tests\TestCase;

/**
 * #6779 item #4: clean 0-net voided bills, 1-to-1 offset receipt voids, and verified BillCorrection
 * chains must not permanently block cross-subject credit transfer or reversal; unproven transfers,
 * refunds, non-zero voided bills, and unmatched voids must stay refused.
 */
final class SubjectCreditCleanPaidTest extends TestCase
{
    use RefreshDatabase;
    use SubjectCreditFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-09-30 10:00:00', 'Asia/Taipei'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_clean_zero_net_voided_bill_allows_preview_transfer_and_reversal(): void
    {
        [$token, $source, $target] = $this->fixture();
        // Prior mistaken invoice that was voided cleanly (0 net cash).
        $voided = Invoice::create([
            'StudentID' => $source->StudentID,
            'StudentClassID' => $source->ID,
            'IssueDate' => '2026-08-28',
            'TotalAmount' => 12000,
            'PaidAmount' => 0,
            'Status' => 'void',
            'ScheduleModeAtIssue' => 'count',
        ]);
        InvoiceItem::create(['InvoiceID' => $voided->id, 'StudentClassID' => $source->ID, 'Description' => 'voided', 'Amount' => 12000]);
        Payment::create(['InvoiceID' => $voided->id, 'Amount' => 12000, 'PaidAt' => '2026-08-28', 'Method' => 'cash']);
        Payment::create(['InvoiceID' => $voided->id, 'Amount' => -12000, 'PaidAt' => '2026-08-29', 'Method' => 'void']);

        $preview = $this->postPreview($token, $source, $target, 2)->assertOk()
            ->assertJsonPath('plan.moved_sessions', 2)
            ->assertJsonPath('plan.amount', 3000);

        $transfer = $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/subject-credit-transfer", [
            'target_course_id' => $target->ID,
            'sessions' => 2,
            'state_hash' => $preview->json('state_hash'),
            'reason' => 'voided prior bill transfer',
            'idempotency_key' => 'voided-bill-001',
        ])->assertCreated();

        // Reversal must also succeed cleanly despite the pre-existing 0-net voided bill.
        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$source->ID}/subject-credit-transfer/{$transfer->json('transfer.id')}/reverse",
            ['reason' => 'reverse with prior voided bill']
        )->assertOk()->assertJsonPath('transfer.reversed', true);
    }

    public function test_offset_receipt_void_and_reentry_allows_preview_transfer_and_second_transfer(): void
    {
        [$token, $source, $target, $invoice] = $this->fixture();
        // Wrong receipt (+10,000) voided (-10,000 Method='void', same payment_report_id), alongside valid +12,000 receipt.
        $report = PaymentReport::create([
            'StudentID' => $source->StudentID,
            'StudentClassID' => $source->ID,
            'InvoiceID' => $invoice->id,
            'reported_by_name' => 'mistaken payer',
            'payment_date' => '2026-08-30',
            'payment_method' => 'cash',
            'reported_amount' => 10000,
            'status' => 'voided',
            'report_token_hash' => hash('sha256', 'mistaken-receipt'),
            'token_expires_at' => now()->addDay(),
        ]);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 10000, 'PaidAt' => '2026-08-30', 'Method' => 'cash', 'payment_report_id' => $report->id]);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -10000, 'PaidAt' => '2026-08-30', 'Method' => 'void', 'payment_report_id' => $report->id]);

        $p1 = $this->postPreview($token, $source, $target, 2)->assertOk()->assertJsonPath('plan.amount', 3000);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/subject-credit-transfer", [
            'target_course_id' => $target->ID,
            'sessions' => 2,
            'state_hash' => $p1->json('state_hash'),
            'reason' => 'first transfer after offset void',
            'idempotency_key' => 'offset-void-001',
        ])->assertCreated();

        // A second transfer must also pass SubjectCreditFunding::knownPayments() provenance digest.
        $p2 = $this->postPreview($token, $source, $target, 1)->assertOk()->assertJsonPath('plan.amount', 1500);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/subject-credit-transfer", [
            'target_course_id' => $target->ID,
            'sessions' => 1,
            'state_hash' => $p2->json('state_hash'),
            'reason' => 'second transfer after offset void',
            'idempotency_key' => 'offset-void-002',
        ])->assertCreated();
    }

    public function test_verified_bill_correction_chain_allows_transfer_second_transfer_and_reversal(): void
    {
        [$token, $source, $target, $oldInvoice] = $this->fixture(rate: 1500, charge: 12000, used: 2);
        // Simulate a real count-course BillCorrection where an initially mis-priced bill (10,000 paid -> corrected to 12,000)
        // moved 10,000 via [bill_correction:{id}] transfer_out/transfer_in and the remaining 2,000 was collected in cash.
        $oldInvoice->forceFill(['TotalAmount' => 10000, 'PaidAmount' => 0, 'Status' => 'void'])->save();
        Payment::where('InvoiceID', $oldInvoice->id)->update(['Amount' => 10000]);

        $replacement = Invoice::create([
            'StudentID' => $source->StudentID,
            'StudentClassID' => $source->ID,
            'IssueDate' => '2026-09-02',
            'TotalAmount' => 12000,
            'PaidAmount' => 12000,
            'Status' => 'paid',
            'ScheduleModeAtIssue' => 'count',
            'Note' => '帳單更正，原帳單 #' . $oldInvoice->id,
        ]);
        InvoiceItem::create(['InvoiceID' => $replacement->id, 'StudentClassID' => $source->ID, 'Description' => '帳單更正', 'Amount' => 12000]);

        $campusId = (int) DB::table('Student')->where('id', $source->StudentID)->value('CampusID');
        $corrId = (int) DB::table('invoice_corrections')->insertGetId([
            'kind' => BillCorrection::KIND,
            'campus_id' => $campusId,
            'student_class_id' => $source->ID,
            'original_invoice_id' => $oldInvoice->id,
            'replacement_invoice_id' => $replacement->id,
            'payment_report_id' => null,
            'amount' => 10000,
            'old_charge' => 10000,
            'new_charge' => 12000,
            'original_invoice_total' => 10000,
            'reason' => '修正總額',
            'idempotency_key' => 'bc-test-001',
            'operator_user_id' => 1,
            'request_hash' => hash('sha256', 'req'),
            'state_hash' => hash('sha256', 'state'),
            'created_at' => now(),
        ]);
        $tag = BillCorrection::tag($corrId);
        Payment::create(['InvoiceID' => $oldInvoice->id, 'Amount' => -10000, 'PaidAt' => '2026-09-02', 'Method' => 'transfer_out', 'Note' => $tag . ' 轉出']);
        Payment::create(['InvoiceID' => $replacement->id, 'Amount' => 10000, 'PaidAt' => '2026-09-02', 'Method' => 'transfer_in', 'Note' => $tag . ' 轉入']);
        Payment::create(['InvoiceID' => $replacement->id, 'Amount' => 2000, 'PaidAt' => '2026-09-03', 'Method' => 'cash']);

        $p1 = $this->postPreview($token, $source, $target, 2)->assertOk()->assertJsonPath('plan.amount', 3000);
        $t1 = $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/subject-credit-transfer", [
            'target_course_id' => $target->ID,
            'sessions' => 2,
            'state_hash' => $p1->json('state_hash'),
            'reason' => 'transfer after bill correction',
            'idempotency_key' => 'bc-transfer-001',
        ])->assertCreated();

        // Second transfer + reversal must both succeed cleanly.
        $p2 = $this->postPreview($token, $source, $target, 1)->assertOk()->assertJsonPath('plan.amount', 1500);
        $t2 = $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/subject-credit-transfer", [
            'target_course_id' => $target->ID,
            'sessions' => 1,
            'state_hash' => $p2->json('state_hash'),
            'reason' => 'second transfer after bill correction',
            'idempotency_key' => 'bc-transfer-002',
        ])->assertCreated();

        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$source->ID}/subject-credit-transfer/{$t2->json('transfer.id')}/reverse",
            ['reason' => 'reverse second transfer']
        )->assertOk()->assertJsonPath('transfer.reversed', true);
        $this->assertNotNull($t1->json('transfer.id'));
    }

    public function test_unmatched_void_forged_correction_tag_nonzero_voided_bill_and_voided_refund_stay_refused(): void
    {
        // 1. Unmatched void row on active bill (+14,000 cash, -2,000 void = net 12,000 but no matching +2,000 receipt).
        [$token, $source, $target, $invoice] = $this->fixture();
        Payment::where('InvoiceID', $invoice->id)->update(['Amount' => 14000]);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -2000, 'PaidAt' => '2026-09-02', 'Method' => 'void']);
        $this->postPreview($token, $source, $target)->assertStatus(422)->assertJsonPath('code', 'subject_credit_paid_unclear');

        // 2. Forged [bill_correction:99999] tag without matching invoice_corrections row.
        [$token, $source, $target, $invoice] = $this->fixture();
        Payment::where('InvoiceID', $invoice->id)->update(['Method' => 'transfer_in', 'Note' => '[bill_correction:99999] forged']);
        $this->postPreview($token, $source, $target)->assertStatus(422)->assertJsonPath('code', 'subject_credit_paid_unclear');

        // 3. Voided bill still holding non-zero cash.
        [$token, $source, $target] = $this->fixture();
        $staleVoid = Invoice::create([
            'StudentID' => $source->StudentID,
            'StudentClassID' => $source->ID,
            'IssueDate' => '2026-08-25',
            'TotalAmount' => 1000,
            'PaidAmount' => 0,
            'Status' => 'void',
            'ScheduleModeAtIssue' => 'count',
        ]);
        Payment::create(['InvoiceID' => $staleVoid->id, 'Amount' => 1000, 'PaidAt' => '2026-08-25', 'Method' => 'cash']);
        $this->postPreview($token, $source, $target)->assertStatus(422)->assertJsonPath('code', 'subject_credit_paid_unclear');

        // 4. Voided bill containing a refund row.
        [$token, $source, $target] = $this->fixture();
        $refundVoid = Invoice::create([
            'StudentID' => $source->StudentID,
            'StudentClassID' => $source->ID,
            'IssueDate' => '2026-08-25',
            'TotalAmount' => 1000,
            'PaidAmount' => 0,
            'Status' => 'void',
            'ScheduleModeAtIssue' => 'count',
        ]);
        Payment::create(['InvoiceID' => $refundVoid->id, 'Amount' => 1000, 'PaidAt' => '2026-08-25', 'Method' => 'cash']);
        Payment::create(['InvoiceID' => $refundVoid->id, 'Amount' => -1000, 'PaidAt' => '2026-08-26', 'Method' => 'refund']);
        $this->postPreview($token, $source, $target)->assertStatus(422)->assertJsonPath('code', 'subject_credit_paid_unclear');
    }

    public function test_unmarked_ended_sessions_refusal_lists_count_and_sorted_dates(): void
    {
        [$token, $source, $target] = $this->fixture();
        $this->appendClassSession($source, '2026-09-28', 'scheduled');
        $this->appendClassSession($source, '2026-09-25', 'scheduled');

        $this->postPreview($token, $source, $target, 2)
            ->assertStatus(422)
            ->assertJsonPath('code', 'subject_credit_unmarked')
            ->assertJsonPath('message', '來源合約有 2 堂（2026-09-25、2026-09-28）已結束但尚未點名，請先完成點名或取消。');
    }


    public function test_existing_course_allocation_caller_keeps_strict_single_invoice_restriction(): void
    {
        [$token, $source, $target] = $this->fixture();
        $voided = Invoice::create([
            'StudentID' => $source->StudentID,
            'StudentClassID' => $source->ID,
            'IssueDate' => '2026-08-28',
            'TotalAmount' => 12000,
            'PaidAmount' => 0,
            'Status' => 'void',
            'ScheduleModeAtIssue' => 'count',
        ]);
        Payment::create(['InvoiceID' => $voided->id, 'Amount' => 12000, 'PaidAt' => '2026-08-28', 'Method' => 'cash']);
        Payment::create(['InvoiceID' => $voided->id, 'Amount' => -12000, 'PaidAt' => '2026-08-29', 'Method' => 'void']);

        // Direct cross-subject credit transfer succeeds.
        $this->postPreview($token, $source, $target, 2)->assertOk();

        // Separate existing-course allocation caller keeps strict 1-invoice rule so its inverse contract remains intact.
        // Remove target's pre-seeded unpaid bill so ExistingCourseCreditPreview reaches inspectSourceForAllocationLocked().
        InvoiceItem::where('StudentClassID', $target->ID)->delete();
        Invoice::where('StudentClassID', $target->ID)->delete();
        $campusId = (int) DB::table('Student')->where('id', $source->StudentID)->value('CampusID');
        try {
            app(ExistingCourseCreditPreview::class)->run($source, [
                'target_course_ids' => [(int) $target->ID],
                'released_session_ids' => [],
            ], [$campusId]);
            $this->fail('Expected ExistingCourseCreditPreview to refuse a source with a voided prior invoice.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
            $payload = json_decode((string) $e->getResponse()->getContent(), true);
            $this->assertSame('subject_credit_paid_unclear', is_array($payload) ? ($payload['code'] ?? null) : null);
        }
    }


    public function test_report_bound_void_never_cross_offsets_another_report_or_double_voids_same_report(): void
    {
        // Case 1: receipt +10,000 belongs to report B, void -10,000 points to report A (which has no receipt).
        [$token, $source, $target, $invoice] = $this->fixture();
        $reportA = PaymentReport::create([
            'StudentID' => $source->StudentID, 'StudentClassID' => $source->ID, 'InvoiceID' => $invoice->id,
            'reported_by_name' => 'report A', 'payment_date' => '2026-08-29', 'payment_method' => 'cash',
            'reported_amount' => 10000, 'status' => 'voided',
            'report_token_hash' => hash('sha256', 'cross-report-a'), 'token_expires_at' => now()->addDay(),
        ]);
        $reportB = PaymentReport::create([
            'StudentID' => $source->StudentID, 'StudentClassID' => $source->ID, 'InvoiceID' => $invoice->id,
            'reported_by_name' => 'report B', 'payment_date' => '2026-08-30', 'payment_method' => 'cash',
            'reported_amount' => 10000, 'status' => 'confirmed',
            'report_token_hash' => hash('sha256', 'cross-report-b'), 'token_expires_at' => now()->addDay(),
        ]);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 10000, 'PaidAt' => '2026-08-30', 'Method' => 'cash', 'payment_report_id' => $reportB->id]);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -10000, 'PaidAt' => '2026-08-30', 'Method' => 'void', 'payment_report_id' => $reportA->id]);

        $before1 = $this->businessSnapshot();
        $this->postPreview($token, $source, $target, 2)->assertStatus(422)->assertJsonPath('code', 'subject_credit_paid_unclear');
        $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/subject-credit-transfer", [
            'target_course_id' => $target->ID, 'sessions' => 2,
            'state_hash' => str_repeat('a', 64), 'reason' => 'must refuse cross-report void',
            'idempotency_key' => 'cross-report-void-1',
        ])->assertStatus(422)->assertJsonPath('code', 'subject_credit_paid_unclear');
        $this->assertSame($before1, $this->businessSnapshot());

        // Case 2: report A (+10,000) is voided TWICE (-10,000 x 2) while unrelated report B (+10,000) exists;
        // net cash equals 12,000 (12,000 + 10,000 - 10,000 - 10,000 + 10,000) but second void on A must NOT consume B.
        [$token2, $source2, $target2, $invoice2] = $this->fixture();
        $repA = PaymentReport::create([
            'StudentID' => $source2->StudentID, 'StudentClassID' => $source2->ID, 'InvoiceID' => $invoice2->id,
            'reported_by_name' => 'double void A', 'payment_date' => '2026-08-29', 'payment_method' => 'cash',
            'reported_amount' => 10000, 'status' => 'voided',
            'report_token_hash' => hash('sha256', 'double-void-a'), 'token_expires_at' => now()->addDay(),
        ]);
        $repB = PaymentReport::create([
            'StudentID' => $source2->StudentID, 'StudentClassID' => $source2->ID, 'InvoiceID' => $invoice2->id,
            'reported_by_name' => 'unrelated B', 'payment_date' => '2026-08-30', 'payment_method' => 'cash',
            'reported_amount' => 10000, 'status' => 'confirmed',
            'report_token_hash' => hash('sha256', 'double-void-b'), 'token_expires_at' => now()->addDay(),
        ]);
        Payment::create(['InvoiceID' => $invoice2->id, 'Amount' => 10000, 'PaidAt' => '2026-08-29', 'Method' => 'cash', 'payment_report_id' => $repA->id]);
        Payment::create(['InvoiceID' => $invoice2->id, 'Amount' => -10000, 'PaidAt' => '2026-08-29', 'Method' => 'void', 'payment_report_id' => $repA->id]);
        Payment::create(['InvoiceID' => $invoice2->id, 'Amount' => -10000, 'PaidAt' => '2026-08-30', 'Method' => 'void', 'payment_report_id' => $repA->id]);
        Payment::create(['InvoiceID' => $invoice2->id, 'Amount' => 10000, 'PaidAt' => '2026-08-30', 'Method' => 'cash', 'payment_report_id' => $repB->id]);

        $before2 = $this->businessSnapshot();
        $this->postPreview($token2, $source2, $target2, 2)->assertStatus(422)->assertJsonPath('code', 'subject_credit_paid_unclear');
        $this->withToken($token2)->postJson("/api/v1/student-classes/{$source2->ID}/subject-credit-transfer", [
            'target_course_id' => $target2->ID, 'sessions' => 2,
            'state_hash' => str_repeat('b', 64), 'reason' => 'must refuse double void on A',
            'idempotency_key' => 'double-void-a-1',
        ])->assertStatus(422)->assertJsonPath('code', 'subject_credit_paid_unclear');
        $this->assertSame($before2, $this->businessSnapshot());
    }


    #[\PHPUnit\Framework\Attributes\TestWith(['reverse'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['reverse_without_invoice'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['both'])]
    public function test_legacy_backfilled_receipt_linked_via_report_payment_id_pairs_with_void_and_allows_transfer(string $case): void
    {
        [$token, $source, $target, $invoice] = $this->fixture();
        // Legacy backfill creates Payment with payment_report_id = null, linked from PaymentReport.payment_id.
        $legacyReceipt = Payment::create([
            'InvoiceID' => $invoice->id, 'Amount' => 10000, 'PaidAt' => '2026-08-28',
            'Method' => 'cash', 'payment_report_id' => null,
        ]);
        $report = PaymentReport::create([
            'StudentID' => $source->StudentID, 'StudentClassID' => $source->ID, 'InvoiceID' => $invoice->id,
            'payment_id' => $legacyReceipt->id, 'reported_by_name' => 'legacy payer',
            'payment_date' => '2026-08-28', 'payment_method' => 'cash', 'reported_amount' => 10000,
            'status' => 'voided', 'report_token_hash' => hash('sha256', 'legacy-link'), 'token_expires_at' => now()->addDay(),
        ]);
        if ($case === 'reverse_without_invoice') {
            $report->update(['InvoiceID' => null]);
        } elseif ($case === 'both') {
            $legacyReceipt->update(['payment_report_id' => $report->id]);
        }
        Payment::create([
            'InvoiceID' => $invoice->id, 'Amount' => -10000, 'PaidAt' => '2026-08-29',
            'Method' => 'void', 'payment_report_id' => $report->id,
        ]);

        $preview = $this->postPreview($token, $source, $target, 2)->assertOk()->assertJsonPath('plan.amount', 3000);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/subject-credit-transfer", [
            'target_course_id' => $target->ID, 'sessions' => 2,
            'state_hash' => $preview->json('state_hash'), 'reason' => 'legacy backfilled void pair',
            'idempotency_key' => 'legacy-link-void-001',
        ])->assertCreated();
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['reused_report'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['student'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['invoice'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['class'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['contradiction'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['two_forward_links'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['amount'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['legacy_wrong_class'])]
    public function test_inconsistent_void_reports_stop_before_preview_and_commit(string $case): void
    {
        [$token, $source, $target, $invoice] = $this->fixture();
        $report = PaymentReport::create([
            'StudentID' => $source->StudentID, 'StudentClassID' => $source->ID, 'InvoiceID' => $invoice->id,
            'payment_date' => '2026-08-30', 'payment_method' => 'cash', 'reported_by_name' => 'test',
            'reported_amount' => 10000, 'status' => 'voided', 'report_token_hash' => hash('sha256', 'invalid-report'),
            'token_expires_at' => now()->addDay(),
        ]);
        $paid = Payment::where('InvoiceID', $invoice->id)->sole();
        $receipt = ['InvoiceID' => $invoice->id, 'PaidAt' => '2026-08-30', 'payment_report_id' => $report->id];
        Payment::create($receipt + ['Amount' => 10000, 'Method' => 'cash']);
        Payment::create($receipt + ['Amount' => -10000, 'Method' => 'void']);
        match ($case) {
            'amount' => $report->update(['reported_amount' => 9900]),
            'legacy_wrong_class' => $report->update(['StudentClassID' => $target->ID, 'InvoiceID' => null]),
            'student' => $report->update(['StudentID' => $source->StudentID + 990]),
            'invoice' => $report->update(['InvoiceID' => Invoice::where('StudentClassID', $target->ID)->sole()->id]),
            'class' => $report->update(['StudentClassID' => $target->ID]),
            'contradiction' => $report->update(['payment_id' => $paid->id]),
            'two_forward_links' => $paid->update(['payment_report_id' => $report->id]),
            'reused_report' => [
                Payment::create($receipt + ['Amount' => 10000, 'Method' => 'cash']),
                Payment::create($receipt + ['Amount' => -10000, 'Method' => 'void']),
            ],
        };

        $before = $this->businessSnapshot();
        $preview = $this->postPreview($token, $source, $target, 2);
        $attempt = $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/subject-credit-transfer", [
            'target_course_id' => $target->ID, 'sessions' => 2,
            'state_hash' => $preview->json('state_hash') ?? str_repeat('f', 64),
            'reason' => 'test', 'idempotency_key' => 'bad-offset-'.$case,
        ]);
        $preview->assertStatus(422)->assertJsonPath('code', 'subject_credit_paid_unclear');
        $attempt->assertStatus(422)->assertJsonPath('code', 'subject_credit_paid_unclear');
        self::assertSame($before, $this->businessSnapshot());
    }

    private function postPreview(string $token, StudentClass $source, StudentClass $target, int $sessions = 2)
    {
        return $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/subject-credit-transfer/preview", [
            'target_course_id' => $target->ID,
            'sessions' => $sessions,
        ]);
    }
}
