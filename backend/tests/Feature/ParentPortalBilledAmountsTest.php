<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ParentSession;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\ParentBalanceSummary;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\AssertsQueryBudget;
use Tests\TestCase;

/**
 * #3521 (Founder 2026-11-27): where a parent sees an amount, a course that has bills shows what the bills say
 * (total after discounts, money actually received), not the stored Charge / Pay columns or sessions × unit price.
 */
class ParentPortalBilledAmountsTest extends TestCase
{
    use AssertsQueryBudget;
    use RefreshDatabase;

    private function student(): Student
    {
        return Student::create(['name' => '帳單金額測試生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '', 'Phone' => '0911003521']);
    }

    private function bearer(Student $student): array
    {
        $raw = Str::random(32);
        ParentSession::create(['StudentID' => $student->id, 'TokenHash' => hash('sha256', $raw), 'ExpiresAt' => now()->addHours(2)]);

        return ['Authorization' => 'Bearer ' . $raw];
    }

    private function course(Student $student, int $subjectId, array $extra = []): StudentClass
    {
        return StudentClass::create($extra + [
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => $subjectId, 'TeacherID' => 1, 'by1' => 1, 'Period' => 4,
            'StartDate' => now()->startOfMonth()->toDateString(), 'TotalHours' => 4, 'Charge' => 6600, 'Pay' => 0, 'Paid' => 0, 'Rate' => 1650,
            'MDate' => now()->toDateString(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 4, 'RemainingSessions' => 4,
            'UsedSessions' => 0, 'SessionDuration' => 90, 'ClassType' => 'one_on_one', 'CampusID' => 1,
        ]);
    }

    private function bill(StudentClass $course, int $total, int $received, array $extra = []): void
    {
        $invoice = Invoice::create($extra + ['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => now()->toDateString(),
            'TotalAmount' => $total, 'PaidAmount' => $received, 'Status' => $received >= $total ? 'paid' : ($received > 0 ? 'partial' : 'unpaid')]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => 'tuition', 'Amount' => $total]);
        if ($received > 0) {
            Payment::create(['InvoiceID' => $invoice->id, 'Amount' => $received, 'PaidAt' => now()->toDateString(), 'Method' => 'cash']);
        }
    }

    public function test_monthly_bill_matches_the_director_amount_without_changing_the_issued_invoice(): void
    {
        $this->travelTo(Carbon::parse('2026-07-17 12:00', 'Asia/Taipei'));
        $student = $this->student();
        $course = $this->course($student, 1, [
            'ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0, 'SessionDuration' => 120,
            'StartDate' => '2026-07-01', 'EndDate' => '2026-07-31', 'monthly_sessions' => 8,
            'settlement_day' => 15, 'Charge' => 6000, 'Rate' => 1500,
        ]);
        foreach (range(1, 5) as $day) {
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => sprintf('2026-07-%02d', $day),
                'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended',
            ]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-07-17',
            'DueDate' => '2026-07-17', 'TotalAmount' => 6000, 'PaidAmount' => 0, 'Status' => 'unpaid',
            'Note' => '', 'billing_period' => '2026-07',
        ]);

        $headers = $this->bearer($student);
        $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()->assertJsonCount(1, 'invoices')
            ->assertJsonPath('invoices.0.TotalAmount', 7500)->assertJsonPath('amount_due', 7500)->assertJsonPath('invoices.0.amount_due', 7500)
            ->assertJsonPath('amount_due_status', 'unpaid')->assertJsonPath('amount_due_count', 1)
            ->assertJsonPath('amount_due_date', '2026-07-17')->assertJsonPath('invoices.0.amount_applied', 0)->assertJsonMissingPath('invoices.0.student_class')
            ->assertJsonMissingPath('invoices.0.stored_total_amount')->assertJsonPath('invoices_available', true);
        $this->assertSame(6000, (int) $invoice->fresh()->TotalAmount);

        // As soon as a payment stands, the agreed total stays fixed. Include both forms of reversal.
        foreach ([[2000, 'cash'], [-200, 'cash'], [300, 'void']] as [$amount, $method]) {
            Payment::create(['InvoiceID' => $invoice->id, 'Amount' => $amount, 'PaidAt' => '2026-07-17',
                'Method' => $method, 'Note' => '']);
        }
        $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()
            ->assertJsonPath('invoices.0.TotalAmount', 6000)->assertJsonPath('invoices.0.amount_applied', 1500)
            ->assertJsonPath('invoices.0.amount_due', 4500)->assertJsonPath('amount_due', 4500);
        $invoice->update(['Status' => 'paid', 'PaidAmount' => 6000]);
        $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()
            ->assertJsonPath('amount_due', null)->assertJsonPath('amount_due_status', 'review_required')
            ->assertJsonPath('invoices.0.amount_due', null)->assertJsonPath('invoices.0.amount_applied', 1500);
    }

    public function test_shared_estimated_and_settled_bills_keep_their_agreed_totals_and_scope(): void
    {
        $student = $this->student();
        $header = $this->course($student, 1);
        $member = $this->course($student, 2);
        $this->bill($header, 10000, 1000);
        InvoiceItem::sole()->update(['Amount' => 5000]);
        InvoiceItem::create(['InvoiceID' => Invoice::sole()->id, 'StudentClassID' => $member->ID, 'Description' => 'B', 'Amount' => 5000]);
        $this->bill($member, 5000, 5000);
        $this->bill($this->course($student, 3), 4000, 0, ['Status' => 'estimate']);
        $this->bill($header, 2500, 0, ['Status' => 'void']);
        $this->bill($header, 2100, 0, ['Status' => 'cancelled']);
        $this->bill($this->course($this->student(), 4), 9000, 0);

        $response = $this->getJson('/api/v1/parent/dashboard', $this->bearer($student))->assertOk();
        $rows = collect($response->json('invoices'))->keyBy('TotalAmount');
        $this->assertCount(3, $response->json('invoices'));
        $this->assertSame([9000, 0, 0], [$rows[10000]['amount_due'], $rows[5000]['amount_due'], $rows[4000]['amount_due']]);
        $this->assertSame('estimate', $rows[4000]['Status']);
        $response->assertJsonPath('amount_due', 9000)->assertJsonPath('amount_due_count', 1);
        $extra = $this->course($student, 5);
        InvoiceItem::create(['InvoiceID' => $rows[10000]['id'], 'StudentClassID' => $extra->ID,
            'Description' => 'unpriced line', 'Amount' => 0]);
        $this->getJson('/api/v1/parent/dashboard', $this->bearer($student))->assertOk()
            ->assertJsonPath('amount_due', null)->assertJsonPath('amount_due_status', 'review_required');
    }

    public function test_tutoring_with_a_positive_legacy_bill_never_prompts_for_payment(): void
    {
        $student = $this->student();
        $this->bill($this->course($student, 1, ['ClassType' => 'tutoring']), 9600, 0);
        $this->getJson('/api/v1/parent/dashboard', $this->bearer($student))->assertOk()
            ->assertJsonPath('payment_alerts', [])->assertJsonPath('invoices.0.amount_due', null)
            ->assertJsonPath('amount_due_status', 'review_required')->assertJsonPath('amount_due_count', 0)
            ->assertJsonPath('amount_due', null);
    }

    public function test_one_settled_month_cannot_clear_another_month_with_unbilled_lessons(): void
    {
        $this->travelTo(Carbon::parse('2026-09-22 12:00', 'Asia/Taipei'));
        $student = $this->student();
        $course = $this->course($student, 1, [
            'ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0, 'SessionDuration' => 120,
            'StartDate' => '2026-08-01', 'EndDate' => '2026-09-30', 'settlement_day' => 20,
            'Charge' => 4000, 'Rate' => 1000, 'Paid' => 1,
        ]);
        foreach (['2026-08-15', '2026-09-02'] as $date) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        }
        $this->bill($course, 1000, 1000, ['billing_period' => '2026-08', 'IssueDate' => '2026-08-01']);
        $headers = $this->bearer($student);
        $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()
            ->assertJsonPath('invoices.0.amount_due', 0)->assertJsonPath('amount_due_status', 'review_required')
            ->assertJsonPath('amount_due', null);
        $this->bill($this->course($student, 2), 3000, 0);
        $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()
            ->assertJsonPath('amount_due_status', 'review_required')->assertJsonPath('amount_due_count', 1)
            ->assertJsonPath('amount_due', null);
        $this->bill($course, 1000, 1000, ['billing_period' => '2026-09', 'IssueDate' => '2026-09-01']);
        $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()
            ->assertJsonPath('amount_due', 3000)->assertJsonPath('amount_due_status', 'unpaid');
    }

    public function test_do_not_collect_the_whole_month_twice_or_mark_a_month_of_leave_as_settled(): void
    {
        $this->travelTo(Carbon::parse('2026-09-05 12:00', 'Asia/Taipei'));
        $student = $this->student();
        $course = $this->course($student, 1, ['ScheduleMode' => 'date', 'SessionCount' => 0,
            'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31', 'SessionDuration' => 120, 'Rate' => 1000]);
        $lesson = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-08-15',
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        $bill = fn () => $this->bill($course, 2000, 0, ['billing_period' => '2026-08', 'IssueDate' => '2026-08-01']);
        $headers = $this->bearer($student);
        $dashboard = fn () => $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk();
        $bill();
        $dashboard()->assertJsonPath('amount_due', 1000);
        $bill();
        $dashboard()->assertJsonPath('amount_due', null)->assertJsonPath('amount_due_count', 0)
            ->assertJsonPath('invoices.0.amount_due', null)->assertJsonPath('invoices.1.amount_due', null)
            ->assertJsonPath('amount_due_status', 'review_required');
        Invoice::latest('id')->firstOrFail()->update(['Status' => 'void']);
        $dashboard()->assertJsonPath('amount_due', 1000);
        $lesson->update(['Status' => 'leave']);
        $dashboard()->assertJsonPath('invoices.0.amount_due', null)->assertJsonPath('amount_due_status', 'review_required');
    }

    public function test_paid_count_course_cannot_mask_a_separate_unbilled_month(): void
    {
        $this->travelTo(Carbon::parse('2026-09-05 12:00', 'Asia/Taipei'));
        $student = $this->student();
        $this->bill($this->course($student, 1), 3000, 3000);
        $course = $this->course($student, 2, ['ScheduleMode' => 'date', 'SessionCount' => 0,
            'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31', 'SessionDuration' => 120, 'Rate' => 1000]);
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-08-15',
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        $this->getJson('/api/v1/parent/dashboard', $this->bearer($student))->assertOk()
            ->assertJsonPath('amount_due_status', 'review_required')->assertJsonPath('amount_due', null)
            ->assertJsonPath('amount_due_count', 0);
    }

    public function test_old_payment_columns_and_terminal_courses_do_not_become_new_requests(): void
    {
        $student = $this->student();
        $this->bill($this->course($student, 1), 3000, 0, ['PaidAmount' => 2000, 'Status' => 'partial']);
        $closed = $this->course($student, 2);
        $this->bill($closed, 2500, 0);
        \Illuminate\Support\Facades\DB::table('StudentClass')->where('ID', $closed->ID)->update(['closed_reason' => 'waived']);
        $this->getJson('/api/v1/parent/dashboard', $this->bearer($student))->assertOk()
            ->assertJsonPath('amount_due_status', 'review_required')->assertJsonPath('amount_due_count', 0)
            ->assertJsonCount(2, 'invoices')->assertJsonPath('invoices.0.amount_due', null)
            ->assertJsonPath('invoices.1.amount_due', null);
    }

    public function test_a_paused_month_that_never_started_does_not_create_an_unbilled_balance(): void
    {
        $student = $this->student();
        $this->course($student, 1, ['ScheduleMode' => 'date', 'SessionCount' => 0, 'Stop' => 1,
            'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31']);
        $this->getJson('/api/v1/parent/dashboard', $this->bearer($student))->assertOk()
            ->assertJsonPath('amount_due_status', 'not_due')->assertJsonPath('amount_due', 0);
    }

    public function test_invoice_reads_do_not_grow_with_monthly_bill_count(): void
    {
        $student = $this->student();
        $headers = $this->bearer($student);
        $course = $this->course($student, 1, ['ScheduleMode' => 'date', 'SessionCount' => 0,
            'StartDate' => now()->subYears(2)->startOfMonth()->toDateString(), 'monthly_sessions' => 4]);
        $read = fn (int $n) => $this->assertQueryCountAtMost(110, function () use ($n, $headers) {
            $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()->assertJsonCount($n, 'invoices')
                ->assertJsonPath('invoices_available', true);
        });
        foreach (range(0, 11) as $offset) {
            $this->bill($course, 6600, 0, ['billing_period' => now()->startOfMonth()->subMonths($offset)->format('Y-m')]);
            if ($offset === 1) {
                $pair = $read(2);
            }
        }
        $this->assertLessThanOrEqual($pair, $read(12));
    }

    public function test_an_alert_without_a_bill_prevents_a_misleading_partial_total(): void
    {
        $student = $this->student();
        $headers = $this->bearer($student);
        $this->course($student, 1);
        $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()
            ->assertJsonPath('amount_due', null)->assertJsonPath('amount_due_status', 'unbilled');
        $this->bill($this->course($student, 2), 6000, 1000);
        $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()
            ->assertJsonPath('invoices.0.amount_due', 5000)->assertJsonPath('amount_due', null)
            ->assertJsonPath('amount_due_status', 'review_required');
    }

    public function test_no_pricing_a_cross_month_bill_from_only_one_of_its_months(): void
    {
        $this->travelTo(Carbon::parse('2026-08-01 12:00', 'Asia/Taipei'));
        $student = $this->student();
        $course = $this->course($student, 1, [
            'ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0,
            'StartDate' => '2026-07-01', 'EndDate' => '2026-08-31', 'monthly_sessions' => 4,
        ]);
        $this->bill($course, 6000, 0, ['billing_period' => '2026-07']);
        InvoiceItem::sole()->update(['PeriodStart' => '2026-07-15', 'PeriodEnd' => '2026-08-14']);
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-07-18',
            'StartTime' => '18:00', 'EndTime' => '19:30', 'Status' => 'attended']);
        $this->getJson('/api/v1/parent/dashboard', $this->bearer($student))->assertOk()
            ->assertJsonPath('amount_due', 6000)->assertJsonPath('invoices.0.TotalAmount', 6000);
    }

    public function test_a_stopped_courses_unconfirmed_amount_is_not_a_payment_instruction(): void
    {
        $student = $this->student();
        $course = $this->course($student, 1, ['Stop' => 1]);
        $this->bill($course, 6000, 1000);
        $result = app(ParentBalanceSummary::class)->forDashboard(collect([$course]),
            collect([$student->id => ['campus_id' => 1, 'campus_name' => null]]), collect(),
            [$course->ID => ['status' => 'review_required', 'source' => 'invoice', 'outstanding' => 5000]]);
        $this->assertSame('review_required', $result['amount_due_status']);
        $this->assertNull($result['amount_due']);
        $this->assertNull($result['invoices'][0]['amount_due']);
    }

    public function test_a_failed_bill_read_does_not_report_a_zero_balance(): void
    {
        $student = $this->student();
        $this->bill($this->course($student, 1), 6000, 0);
        $this->mock(ParentBalanceSummary::class)->shouldReceive('forDashboard')->once()->andThrow(new \RuntimeException());
        $this->getJson('/api/v1/parent/dashboard', $this->bearer($student))->assertOk()
            ->assertJsonPath('invoices_available', false)->assertJsonCount(0, 'invoices')
            ->assertJsonPath('amount_due', null)->assertJsonPath('amount_due_status', 'review_required')
            ->assertJsonCount(1, 'classes');
    }

    public function test_billing_history_shows_the_bill_total_and_money_received_for_a_billed_course(): void
    {
        $student = $this->student();
        $billed = $this->course($student, 1);          // stored 6600 / 0, billed 6000 after a discount, 2000 received
        $this->bill($billed, 6000, 2000);
        $unbilled = $this->course($student, 2, ['Pay' => 3000]); // never billed: the stored columns stay the source

        $rows = collect($this->getJson('/api/v1/parent/billing-history', $this->bearer($student))->assertOk()->json('records'))
            ->keyBy('student_class_id');

        $this->assertSame([6000, 2000, 'partial'], [$rows[$billed->ID]['charge'], $rows[$billed->ID]['paid'], $rows[$billed->ID]['status']]);
        $this->assertSame([6600, 3000, 'partial'], [$rows[$unbilled->ID]['charge'], $rows[$unbilled->ID]['paid'], $rows[$unbilled->ID]['status']]);
    }

    public function test_a_bill_shared_by_two_courses_does_not_put_its_whole_total_on_the_header_course(): void
    {
        $student = $this->student();
        $header = $this->course($student, 1, ['Charge' => 5000]);
        $member = $this->course($student, 2, ['Charge' => 5000]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $header->ID, 'IssueDate' => now()->toDateString(),
            'TotalAmount' => 10000, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $header->ID, 'Description' => 'A', 'Amount' => 5000]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $member->ID, 'Description' => 'B', 'Amount' => 5000]);

        $rows = collect($this->getJson('/api/v1/parent/billing-history', $this->bearer($student))->assertOk()->json('records'))
            ->keyBy('student_class_id');

        $this->assertSame([5000, 5000], [$rows[$header->ID]['charge'], $rows[$member->ID]['charge']], 'NT$10,000 billed once, not 10,000 + 5,000');
    }

    public function test_billing_history_lists_no_amount_for_a_month_still_open(): void // Founder 2026-12-19 (in-app #680)
    {
        $this->travelTo(Carbon::parse('2026-08-19 12:00', 'Asia/Taipei'));
        $student = $this->student();
        $course = $this->course($student, 1, ['ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0, 'SessionDuration' => 120,
            'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31', 'Stop' => 1, 'closed_reason' => 'settled_pending']);
        foreach (['2026-08-04' => 'attended', '2026-08-21' => 'cancelled'] as $date => $status) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
        }
        $this->bill($course, 6600, 0, ['billing_period' => '2026-08']);
        $history = fn () => collect($this->getJson('/api/v1/parent/billing-history', $this->bearer($student))->assertOk()->json('records'))->keyBy('student_class_id');

        $this->assertArrayNotHasKey($course->ID, $history()->all(), 'no amount before month end: the whole month (6,600) would be wrong');

        $this->travelTo(Carbon::parse('2026-09-02 12:00', 'Asia/Taipei'));
        $row = $history()[$course->ID];
        $this->assertSame([1650, 'unpaid'], [$row['charge'], $row['status']], 'settled at month end at the held lesson');
    }
}
