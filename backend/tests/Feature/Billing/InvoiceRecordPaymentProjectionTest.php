<?php

namespace Tests\Feature\Billing;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * #3873 item 4: POST /invoices/{id}/payments follows the same R28 rule as payment-report confirm (#3864 hotfix P1-b):
 * money already paid = the invoice's Payment rows, never the stored PaidAmount; the amount is capped at what the bill
 * still owes by those rows; a bill the rows already cover is refused even when its stored Status is stale.
 */
class InvoiceRecordPaymentProjectionTest extends TestCase
{
    use BuildsMoneyFixtures;
    use RefreshDatabase;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-10 10:00:00');
        $user = User::create(['LoginName' => 'record3873@example.com', 'Name' => 'd', 'PSW' => 'secret', 'type' => 'A', 'phone' => 912345678]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $this->headers = ['Authorization' => "Bearer $token", 'Accept' => 'application/json'];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Stored PaidAmount says 800, Payment rows say 200: the new total is 200 + 300, not 800 + 300. */
    public function test_paid_amount_and_status_come_from_payment_rows_not_the_stored_paid_amount(): void
    {
        $invoice = $this->countInvoice(1000, 'partial', 800, [[200, 'cash']]);

        $this->pay($invoice, 300)->assertOk();

        $invoice->refresh();
        $this->assertSame(500, (int) $invoice->PaidAmount);
        $this->assertSame('partial', (string) $invoice->Status);
        $this->assertSame(0, (int) StudentClass::findOrFail($invoice->StudentClassID)->Paid);
    }

    public function test_amount_above_what_the_payment_rows_leave_owing_is_refused(): void
    {
        $invoice = $this->countInvoice(1000, 'unpaid', 0, [[600, 'cash']]);

        $this->pay($invoice, 500)->assertStatus(422)
            ->assertJsonPath('code', 'amount_exceeds_outstanding')
            ->assertJsonPath('expected_amount', 400)
            ->assertJsonPath('invoice_id', (int) $invoice->id);

        $this->assertSame(1, Payment::where('InvoiceID', $invoice->id)->count());
        $this->assertSame('unpaid', (string) $invoice->fresh()->Status);
    }

    public function test_bill_already_covered_by_payment_rows_is_refused_even_with_a_stale_unpaid_status(): void
    {
        $invoice = $this->countInvoice(1000, 'unpaid', 0, [[1000, 'cash']]);

        $this->pay($invoice, 1)->assertStatus(422)->assertJsonPath('code', 'course_already_paid');

        $this->assertSame(1, Payment::where('InvoiceID', $invoice->id)->count());
    }

    public function test_paying_exactly_the_remaining_balance_settles_the_bill_and_the_course(): void
    {
        $invoice = $this->countInvoice(1000, 'unpaid', 0, [[600, 'cash']]);

        $this->pay($invoice, 400)->assertOk();

        $invoice->refresh();
        $this->assertSame(1000, (int) $invoice->PaidAmount);
        $this->assertSame('paid', (string) $invoice->Status);
        $this->assertSame(1, (int) StudentClass::findOrFail($invoice->StudentClassID)->Paid);
    }

    /** A reversed payment (Method=void) frees the balance again; stored PaidAmount does not double-count it. */
    public function test_reversed_payment_rows_are_netted_out(): void
    {
        $invoice = $this->countInvoice(1000, 'unpaid', 1000, [[1000, 'cash'], [1000, 'void']]);

        $this->pay($invoice, 1000)->assertOk();

        $invoice->refresh();
        $this->assertSame(1000, (int) $invoice->PaidAmount);
        $this->assertSame('paid', (string) $invoice->Status);
    }

    /**
     * Unpaid monthly bill priced from its held lessons (3 x 1,500 = 4,500, stored 6,000): the cap uses the held-lesson
     * amount, and that amount is written to the bill before the payment, as payment-report confirm already does.
     */
    /**
     * One invoice and one service line before payment. The lesson-derived charge is 3 × 1,500.
     * @param array<string, mixed> $lineChanges
     * @return array{StudentClass, Invoice, InvoiceItem}
     */
    private function monthWithLine(int $header = 6000, array $lineChanges = []): array
    {
        $course = $this->course(
            [['2026-07', $header, 'unpaid', 0, []]],
            ['ScheduleMode' => 'date', 'Rate' => 1500, 'Charge' => $header],
            ['2026-07-06', '2026-07-13', '2026-07-20'],
        );
        $invoice = Invoice::where('StudentClassID', $course->ID)->firstOrFail();
        $line = $invoice->items()->create($lineChanges + [
            'StudentClassID' => $course->ID, 'Description' => '七月月結', 'Amount' => $header,
            'PeriodStart' => '2026-07-01', 'PeriodEnd' => '2026-07-31',
        ]);

        return [$course, $invoice, $line];
    }

    public function test_monthly_line_follows_the_charge_not_the_first_partial_payment(): void
    {
        [$course, $invoice, $line] = $this->monthWithLine();
        $original = $line->fresh()->only(['id', 'InvoiceID', 'StudentClassID', 'Description', 'PeriodStart', 'PeriodEnd']);

        $this->pay($invoice, 6000)->assertStatus(422)->assertJsonPath('expected_amount', 4500);
        $this->assertSame(6000, (int) $line->fresh()->Amount);
        $this->assertSame(0, $invoice->payments()->count());
        $first = $this->pay($invoice, 1000)->assertOk();
        $invoice->refresh();
        $line->refresh();
        $this->assertSame([4500, 4500, 1000, 'partial'], [(int) $invoice->TotalAmount, (int) $line->Amount, (int) $invoice->PaidAmount, $invoice->Status]);
        $this->assertSame(4500, (int) $first->json('invoice.items.0.Amount'));
        $this->assertSame($original, $line->only(array_keys($original)));
        $this->assertSame(1, $invoice->items()->count());

        // The second payment must not price later changes to attendance.
        ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '2026-07-20')->update(['Status' => 'cancelled']);
        $this->pay($invoice, 3500)->assertOk();
        $this->assertSame([4500, 4500, 4500], [(int) $invoice->fresh()->TotalAmount, (int) $line->fresh()->Amount, (int) $invoice->payments()->sum('Amount')]);
    }

    public function test_confirming_a_monthly_report_updates_its_only_service_line_even_when_the_charge_increases(): void
    {
        [$course, $invoice, $line] = $this->monthWithLine(3000);
        $report = \App\Models\PaymentReport::create([
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'InvoiceID' => $invoice->id,
            'reported_by_name' => 'fixture', 'payment_date' => '2026-08-10', 'payment_method' => 'cash',
            'reported_amount' => 4500, 'status' => 'pending', 'report_token_hash' => hash('sha256', 'monthly-line-4991'),
            'token_expires_at' => now()->addDay(),
        ]);
        $this->putJson("/api/v1/payment-reports/{$report->id}/confirm", [], $this->headers)->assertOk();
        $this->assertSame('confirmed', $report->fresh()->status);
        $this->assertSame([4500, 4500, 4500], [(int) $invoice->fresh()->TotalAmount, (int) $line->fresh()->Amount, (int) $invoice->payments()->sum('Amount')]);
        $this->assertSame(1, $invoice->payments()->count());
    }

    public function test_repayment_after_a_reversal_moves_the_same_line_with_the_new_lesson_snapshot(): void
    {
        [$course, $invoice, $line] = $this->monthWithLine();
        $this->pay($invoice, 4500)->assertOk();
        $this->assertSame(4500, (int) $line->fresh()->Amount);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -4500, 'PaidAt' => now(), 'Method' => 'cash', 'Note' => 'reversal']);
        Invoice::whereKey($invoice->id)->update(['Status' => 'unpaid', 'PaidAmount' => 0]);
        ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '2026-07-20')->update(['Status' => 'cancelled']);

        $this->pay($invoice, 3000)->assertOk();
        $this->assertSame([3000, 3000, 3000], [(int) $invoice->fresh()->billing_snapshot['charge'], (int) $line->fresh()->Amount, (int) $invoice->payments()->sum('Amount')]);
        $this->assertSame(1, $invoice->items()->count());
    }

    public function test_repricing_does_not_rewrite_unexplained_old_amounts_or_split_service_lines(): void
    {
        [, $invoice, $line] = $this->monthWithLine(6000, ['Amount' => 5700]);
        $this->pay($invoice, 4500)->assertOk();
        $this->assertSame(4500, (int) $invoice->fresh()->TotalAmount);
        $this->assertSame(5700, (int) $line->fresh()->Amount);

        [$course, $split, $one] = $this->monthWithLine();
        $other = $split->items()->create(['StudentClassID' => $course->ID, 'Description' => '備註', 'Amount' => 0]);
        $this->pay($split, 4500)->assertOk();
        $this->assertSame([6000, 0], [(int) $one->fresh()->Amount, (int) $other->fresh()->Amount]);
    }

    public function test_repricing_leaves_a_line_that_does_not_cover_the_billed_lessons_alone(): void
    {
        [, $invoice, $line] = $this->monthWithLine(6000, ['PeriodEnd' => '2026-07-19']);
        $this->pay($invoice, 4500)->assertOk();
        $this->assertSame(4500, (int) $invoice->fresh()->TotalAmount);
        $this->assertSame(6000, (int) $line->fresh()->Amount);
    }

    public function test_a_stale_loaded_line_cannot_override_the_locked_amount_or_its_course(): void
    {
        foreach (['amount', 'course', 'extra'] as $change) {
            [$course, $invoice, $line] = $this->monthWithLine();
            $invoice->load('items');
            $before = app(\App\Services\InvoiceAmountReconciliationService::class)->resolve($invoice, $course);
            if ($change === 'amount') {
                $line->update(['Amount' => 5700]);
            } elseif ($change === 'course') {
                $other = $course->replicate();
                $other->save();
                $line->update(['StudentClassID' => $other->ID]);
            } else {
                $invoice->items()->create(['StudentClassID' => $course->ID, 'Description' => '另一項', 'Amount' => 0]);
            }
            $rows = fn () => $invoice->items()->orderBy('id')->get()->toArray();
            $current = $rows();
            app(\App\Services\Billing\MonthlyBillFreeze::class)->priceBeforeFirstPayment($invoice, $course, $before, now());
            $this->assertSame(4500, (int) $invoice->fresh()->TotalAmount);
            $this->assertSame($current, $rows(), $change);
        }
    }

    public function test_monthly_line_and_lesson_evidence_roll_back_with_the_bill(): void
    {
        [$course, $invoice, $line] = $this->monthWithLine();
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($course, $invoice, $line) {
                $bill = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                $bill->load('items');
                $before = app(\App\Services\InvoiceAmountReconciliationService::class)->resolve($bill, $course);
                app(\App\Services\Billing\MonthlyBillFreeze::class)->priceBeforeFirstPayment($bill, $course, $before, now());
                $this->assertSame(4500, (int) $line->fresh()->Amount);
                $this->assertSame(4500, (int) $bill->items->first()->Amount);
                throw new \RuntimeException('synthetic payment failure');
            });
            $this->fail('Expected the synthetic failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('synthetic payment failure', $e->getMessage());
        }
        $this->assertSame(6000, (int) $line->fresh()->Amount);
        $this->assertSame(6000, (int) $invoice->fresh()->TotalAmount);
        $this->assertNull($invoice->fresh()->billing_snapshot);
        $this->assertSame(0, $invoice->payments()->count());
    }

    public function test_unpaid_monthly_bill_is_capped_and_settled_at_its_held_lesson_amount(): void
    {
        $course = $this->course(
            [['2026-07', 6000, 'unpaid', 0, []]],
            ['ScheduleMode' => 'date', 'Rate' => 1500, 'Charge' => 6000],
            ['2026-07-06', '2026-07-13', '2026-07-20'],
        );
        $invoice = Invoice::where('StudentClassID', $course->ID)->firstOrFail();

        $this->pay($invoice, 6000)->assertStatus(422)
            ->assertJsonPath('code', 'amount_exceeds_outstanding')
            ->assertJsonPath('expected_amount', 4500);
        $this->assertSame(0, Payment::where('InvoiceID', $invoice->id)->count());
        $this->assertSame(6000, (int) $invoice->fresh()->TotalAmount, 'a refused payment changes nothing');

        $this->pay($invoice, 4500)->assertOk();

        $invoice->refresh();
        $this->assertSame(4500, (int) $invoice->TotalAmount);
        $this->assertSame(4500, (int) $invoice->PaidAmount);
        $this->assertSame('paid', (string) $invoice->Status);
        $this->assertSame(0, $invoice->items()->count(), 'a header-only bill stays header-only');
    }

    /** The repriced amount is backed by the same billing snapshot confirm stores, and it survives later session edits. */
    public function test_repriced_monthly_bill_keeps_a_billing_snapshot_after_session_edits(): void
    {
        $course = $this->course(
            [['2026-07', 6000, 'unpaid', 0, []]],
            ['ScheduleMode' => 'date', 'Rate' => 1500, 'Charge' => 6000],
            ['2026-07-06', '2026-07-13', '2026-07-20'],
        );
        $invoice = Invoice::where('StudentClassID', $course->ID)->firstOrFail();

        $this->pay($invoice, 4500)->assertOk();
        ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '2026-07-20')->delete();

        $invoice->refresh();
        $snapshot = $invoice->billing_snapshot;
        $this->assertSame('2026-07', $snapshot['billing_period']);
        $this->assertSame(3, $snapshot['period_sessions']);
        $this->assertSame(4500, $snapshot['charge']);
        $this->assertCount(3, $snapshot['sessions']);
        $this->assertSame(4500, (int) $invoice->TotalAmount);
    }

    /** #3949: paid, reversed back to unpaid, a lesson removed, paid again: the snapshot follows the new amount. */
    public function test_a_reversed_then_repaid_bill_replaces_its_lesson_snapshot(): void
    {
        $course = $this->course(
            [['2026-07', 6000, 'unpaid', 0, []]],
            ['ScheduleMode' => 'date', 'Rate' => 1500, 'Charge' => 6000],
            ['2026-07-06', '2026-07-13', '2026-07-20'],
        );
        $invoice = Invoice::where('StudentClassID', $course->ID)->firstOrFail();
        $this->pay($invoice, 4500)->assertOk();
        $this->assertSame(4500, (int) $invoice->fresh()->billing_snapshot['charge']);

        // The payment is reversed (as PaymentReportController::void leaves it: net zero, unpaid, snapshot kept).
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -4500, 'PaidAt' => now(), 'Method' => 'cash', 'Note' => 'reversal']);
        Invoice::whereKey($invoice->id)->update(['Status' => 'unpaid', 'PaidAmount' => 0]); // the in-memory model is stale after the request
        \Illuminate\Support\Facades\DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('SessionDate', '2026-07-20')->update(['Status' => 'cancelled']); // a lesson that no longer bills

        $before = app(\App\Services\InvoiceAmountReconciliationService::class)->resolve($invoice->fresh());
        $this->assertSame([3000, 0, true], [$before['computed_total_amount'], $before['net_applied'], $before['repriceable']], json_encode($before));
        $this->pay($invoice, 3000)->assertOk();

        $invoice->refresh();
        $this->assertSame(3000, (int) $invoice->TotalAmount);
        $this->assertSame(3000, (int) $invoice->billing_snapshot['charge']);
        $this->assertSame(2, (int) $invoice->billing_snapshot['period_sessions']);
        $this->assertCount(2, $invoice->billing_snapshot['sessions']);
    }

    /** #3949: a lesson swap that keeps the same total still refreshes the lesson list on a re-pay. */
    public function test_a_same_total_lesson_swap_refreshes_the_lesson_snapshot(): void
    {
        $course = $this->course(
            [['2026-07', 6000, 'unpaid', 0, []]],
            ['ScheduleMode' => 'date', 'Rate' => 1500, 'Charge' => 6000],
            ['2026-07-06', '2026-07-13', '2026-07-20'],
        );
        $invoice = Invoice::where('StudentClassID', $course->ID)->firstOrFail();
        $this->pay($invoice, 4500)->assertOk();
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -4500, 'PaidAt' => now(), 'Method' => 'cash', 'Note' => 'reversal']);
        Invoice::whereKey($invoice->id)->update(['Status' => 'unpaid', 'PaidAmount' => 0]);
        \Illuminate\Support\Facades\DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('SessionDate', '2026-07-20')->update(['Status' => 'cancelled']);
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-07-27', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);

        $this->pay($invoice, 4500)->assertOk();

        $snapshot = $invoice->fresh()->billing_snapshot;
        $this->assertSame(4500, (int) $snapshot['charge']);
        $this->assertContains('2026-07-27', collect($snapshot['sessions'])->map(fn ($s) => substr((string) ($s['date'] ?? $s['SessionDate'] ?? ''), 0, 10))->all());
    }

    /** #3949 item 2: an old bill whose anchor course belongs to another student is refused before any reprice. */
    public function test_a_cross_student_bill_is_never_priced_from_the_other_students_lessons(): void
    {
        $course = $this->course(
            [['2026-07', 6000, 'unpaid', 0, []]],
            ['ScheduleMode' => 'date', 'Rate' => 1500, 'Charge' => 6000],
            ['2026-07-06', '2026-07-13', '2026-07-20'],
        );
        $invoice = Invoice::where('StudentClassID', $course->ID)->firstOrFail();
        $other = $this->course([], ['Charge' => 1000], [])->StudentID; // a second student in the same campus
        Invoice::whereKey($invoice->id)->update(['StudentID' => $other]);

        $this->pay($invoice, 4500)->assertStatus(422)->assertJsonPath('code', 'invoice_course_student_mismatch');
        $this->assertSame(6000, (int) $invoice->fresh()->TotalAmount);
        $this->assertSame(0, Payment::where('InvoiceID', $invoice->id)->count());
    }

    /** #3949: the confirm / receipt-move path (MonthlyBillFreeze) replaces the same stale lesson snapshot; a fixed bill keeps it. */
    public function test_the_confirm_path_replaces_a_stale_lesson_snapshot_only_when_it_reprices(): void
    {
        $course = $this->course(
            [['2026-07', 6000, 'unpaid', 0, []]],
            ['ScheduleMode' => 'date', 'Rate' => 1500, 'Charge' => 6000],
            ['2026-07-06', '2026-07-13', '2026-07-20'],
        );
        $invoice = Invoice::where('StudentClassID', $course->ID)->firstOrFail();
        $this->pay($invoice, 4500)->assertOk();
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -4500, 'PaidAt' => now(), 'Method' => 'cash', 'Note' => 'reversal']);
        Invoice::whereKey($invoice->id)->update(['Status' => 'unpaid', 'PaidAmount' => 0]); // the in-memory model is stale after the request
        \Illuminate\Support\Facades\DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('SessionDate', '2026-07-20')->update(['Status' => 'cancelled']); // a lesson that no longer bills

        $invoice->refresh();
        $projection = app(\App\Services\InvoiceAmountReconciliationService::class)->resolve($invoice);
        app(\App\Services\Billing\MonthlyBillFreeze::class)->priceBeforeFirstPayment($invoice, $course->fresh(), $projection, now());
        $invoice->save();

        $invoice->refresh();
        $this->assertSame(3000, (int) $invoice->TotalAmount);
        $this->assertSame(3000, (int) $invoice->billing_snapshot['charge']);
        $this->assertSame(2, (int) $invoice->billing_snapshot['period_sessions']);

        // A bill with money on it is not repriceable: its snapshot stays as it is.
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 1000, 'PaidAt' => now(), 'Method' => 'cash', 'Note' => '']);
        Invoice::whereKey($invoice->id)->update(['Status' => 'partial', 'PaidAmount' => 1000]);
        \Illuminate\Support\Facades\DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('SessionDate', '2026-07-13')->update(['Status' => 'cancelled']); // a lesson that no longer bills
        $invoice->refresh();
        $projection = app(\App\Services\InvoiceAmountReconciliationService::class)->resolve($invoice);
        app(\App\Services\Billing\MonthlyBillFreeze::class)->priceBeforeFirstPayment($invoice, $course->fresh(), $projection, now());
        $invoice->save();
        $this->assertSame(3000, (int) $invoice->fresh()->billing_snapshot['charge']);
        $this->assertSame(3000, (int) $invoice->fresh()->TotalAmount);
    }

    /**
     * A date-mode anchor course plus another course on one bill: the anchor's held lessons (4,500) do not price the
     * whole bill, so the stored 8,000 total stays the cap and is never rewritten.
     */
    public function test_multi_course_bill_keeps_its_stored_total(): void
    {
        $course = $this->course(
            [['2026-07', 8000, 'unpaid', 0, []]],
            ['ScheduleMode' => 'date', 'Rate' => 1500, 'Charge' => 6000],
            ['2026-07-06', '2026-07-13', '2026-07-20'],
        );
        $other = $this->course([], ['Charge' => 2000], [], Student::findOrFail($course->StudentID));
        $invoice = Invoice::where('StudentClassID', $course->ID)->firstOrFail();
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => 'a', 'Amount' => 6000]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $other->ID, 'Description' => 'b', 'Amount' => 2000]);

        $this->pay($invoice, 8001)->assertStatus(422)->assertJsonPath('expected_amount', 8000);
        $this->pay($invoice, 4500)->assertOk();

        $invoice->refresh();
        $this->assertSame(8000, (int) $invoice->TotalAmount);
        $this->assertSame(4500, (int) $invoice->PaidAmount);
        $this->assertSame('partial', (string) $invoice->Status);
        $this->assertNull($invoice->billing_snapshot);
    }

    /** Method=void is a reversal in the projection: this endpoint must not let it erase applied money. */
    public function test_void_method_is_refused(): void
    {
        $invoice = $this->countInvoice(1000, 'partial', 600, [[600, 'cash']]);

        $this->postJson("/api/v1/invoices/{$invoice->id}/payments", ['Amount' => 400, 'Method' => 'void'], $this->headers)
            ->assertStatus(422)->assertJsonValidationErrors('Method');

        $this->assertSame(1, Payment::where('InvoiceID', $invoice->id)->count());
        $this->assertSame(600, (int) $invoice->fresh()->PaidAmount);
    }

    private function countInvoice(int $total, string $status, int $storedPaid, array $payments): Invoice
    {
        $course = $this->course([['2026-08', $total, $status, $storedPaid, $payments]], ['Charge' => $total]);

        return Invoice::where('StudentClassID', $course->ID)->firstOrFail();
    }

    private function pay(Invoice $invoice, int $amount): TestResponse
    {
        return $this->postJson("/api/v1/invoices/{$invoice->id}/payments", ['Amount' => $amount, 'PaidAt' => '2026-09-10'], $this->headers);
    }
}
