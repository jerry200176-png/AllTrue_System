<?php

namespace Tests\Feature\Billing;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #5721: the 帳務中心 row's waive_block is the waive endpoint's own refusal (WaiveGate), word for word. */
class WaiveGateAgreesTest extends TestCase
{
    use RefreshDatabase;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::create(['LoginName' => 'wg-' . uniqid() . '@example.com', 'Name' => '帳務', 'PSW' => 'secret', 'type' => 'D', 'phone' => '0900000000']);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addHour()]);
        $this->headers = ['Authorization' => "Bearer {$token}"];
    }

    private function course(array $o = []): StudentClass
    {
        $student = Student::create(['name' => '不收測試生', 'CampusID' => 1, 'ClassID' => 1, 'SchoolName' => 'T', 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);

        return StudentClass::create(array_merge([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-04-01', 'TotalHours' => 20, 'Charge' => 8800, 'Paid' => 0, 'Rate' => 0, 'MDate' => now(),
            'Stop' => 1, 'closed_reason' => 'settled_pending', 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 60,
            'RemainingSessions' => 4, 'ClassType' => 'one_on_one', 'UsedSessions' => 0,
        ], $o));
    }

    private function invoice(StudentClass $c, int $total, int $paid = 0): Invoice
    {
        $invoice = Invoice::create(['StudentID' => $c->StudentID, 'StudentClassID' => $c->ID, 'IssueDate' => '2026-09-01',
            'DueDate' => '2026-09-10', 'TotalAmount' => $total, 'PaidAmount' => $paid, 'Status' => $paid > 0 ? 'partial' : 'unpaid']);
        if ($paid > 0) {
            Payment::create(['InvoiceID' => $invoice->id, 'Amount' => $paid, 'PaidAt' => '2026-09-05', 'Method' => 'cash']);
        }

        return $invoice;
    }

    private function tuitionRow(StudentClass $c): array
    {
        $row = collect($this->getJson('/api/v1/alerts/tuition?branch_id=1', $this->headers)->assertOk()->json())
            ->first(fn ($r) => (int) ($r['id'] ?? 0) === (int) $c->ID);
        $this->assertNotNull($row, 'fixture must be a stopped-and-owing row in the tuition list');
        $this->assertSame('pending_reconciliation', $row['alert_type']);

        return $row;
    }

    private function assertRefusedTheSameWay(StudentClass $c, string $message): void
    {
        $row = $this->tuitionRow($c);
        $this->assertSame($message, $row['waive_block']);
        $invoices = Invoice::query()->where('StudentClassID', $c->ID)->pluck('Status', 'id')->all();
        $closedReason = $c->fresh()->closed_reason;

        $this->postJson("/api/v1/accounting/courses/{$c->ID}/waive", ['reason' => '不收了', 'expected_amount' => (int) $row['outstanding']], $this->headers)
            ->assertStatus(422)->assertJsonPath('message', $row['waive_block']);

        $this->assertSame($closedReason, $c->fresh()->closed_reason);
        $this->assertSame($invoices, Invoice::query()->where('StudentClassID', $c->ID)->pluck('Status', 'id')->all());
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'accounting.course_waived')->count());
    }

    public function test_package_member(): void
    {
        $c = $this->course(['PackageID' => 1]);
        $this->invoice($c, 8800);
        $this->assertRefusedTheSameWay($c, '套裝課程請到套裝處理');
    }

    public function test_has_payment(): void
    {
        $c = $this->course();
        $this->invoice($c, 8800, 3000);
        $this->assertRefusedTheSameWay($c, '此合約已有收款紀錄，請先到帳務更正後再處理');
    }

    public function test_shared_bill(): void
    {
        $other = $this->course(['Stop' => 0, 'closed_reason' => null, 'Charge' => 1000]);
        $c = $this->course(['Charge' => 500]);
        $invoice = $this->invoice($c, 1500);
        DB::table('InvoiceItem')->insert(['InvoiceID' => $invoice->id, 'StudentClassID' => $other->ID, 'Description' => 'other', 'Amount' => 1000]);
        $this->assertRefusedTheSameWay($c, '此合約在合併帳單中，請先到帳務處理該帳單');
    }

    /** The course's own bill is plain, but the course is also a line on another course's bill (the InvoiceItem branch). */
    public function test_line_on_another_courses_bill(): void
    {
        $other = $this->course(['Stop' => 0, 'closed_reason' => null, 'Charge' => 1000]);
        $c = $this->course(['Charge' => 2000]);
        $this->invoice($c, 2000);
        $foreign = $this->invoice($other, 3000);
        DB::table('InvoiceItem')->insert(['InvoiceID' => $foreign->id, 'StudentClassID' => $c->ID, 'Description' => 'line', 'Amount' => 2000]);
        $this->assertRefusedTheSameWay($c, '此合約在合併帳單中，請先到帳務處理該帳單');
    }

    /** Only a line on another course's bill, no bill of its own: the resolver reads it through that bill (no own balance),
     * so the list may not show it at all. Whatever the list shows must still agree with the endpoint. */
    public function test_only_a_line_on_another_courses_bill(): void
    {
        $other = $this->course(['Stop' => 0, 'closed_reason' => null, 'Charge' => 1000]);
        $c = $this->course(['Charge' => 2000]);
        $foreign = $this->invoice($other, 3000);
        DB::table('InvoiceItem')->insert(['InvoiceID' => $foreign->id, 'StudentClassID' => $c->ID, 'Description' => 'line', 'Amount' => 2000]);
        $listed = collect($this->getJson('/api/v1/alerts/tuition?branch_id=1', $this->headers)->assertOk()->json())
            ->contains(fn ($r) => (int) ($r['id'] ?? 0) === (int) $c->ID);
        if ($listed) {
            $this->assertRefusedTheSameWay($c, '此合約在合併帳單中，請先到帳務處理該帳單');

            return;
        }
        $this->postJson("/api/v1/accounting/courses/{$c->ID}/waive", ['reason' => '不收了', 'expected_amount' => 2000], $this->headers)
            ->assertStatus(422)->assertJsonPath('message', '此合約在合併帳單中，請先到帳務處理該帳單');
        $this->assertSame('settled_pending', $c->fresh()->closed_reason);
        $this->assertSame('unpaid', $foreign->fresh()->Status);
    }

    public function test_confirmed_report(): void
    {
        $c = $this->course(['Charge' => 900]);
        $this->invoice($c, 900);
        PaymentReport::create([
            'StudentID' => $c->StudentID, 'StudentClassID' => $c->ID, 'reported_by_name' => '家長',
            'payment_date' => '2026-09-01', 'payment_method' => 'cash', 'reported_amount' => 900,
            'status' => 'confirmed', 'report_token_hash' => hash('sha256', 'wg-' . uniqid()), 'token_expires_at' => now()->addDay(),
        ]);
        $this->assertRefusedTheSameWay($c, '此合約已有確認過的繳費回報，請先到帳務更正後再處理');
    }

    /** Stopped and still owing, but closed as `settled` (not 課已結束，尚未收款): listed as pending_reconciliation, refused on state. */
    public function test_state_refusal_for_a_settled_contract_that_still_owes(): void
    {
        $c = $this->course(['closed_reason' => 'settled']);
        $this->invoice($c, 8800);
        $this->assertSame('pending_reconciliation', $this->tuitionRow($c)['payment_status']);
        $this->assertRefusedTheSameWay($c, '只有「課已結束，尚未收款」且還沒繳清的合約，才能改成「不收了」');
    }

    public function test_pending_report(): void
    {
        $c = $this->course(['Charge' => 5000]);
        $this->invoice($c, 5000);
        PaymentReport::create([
            'StudentID' => $c->StudentID, 'StudentClassID' => $c->ID, 'reported_by_name' => '家長',
            'payment_date' => '2026-09-02', 'payment_method' => 'cash', 'reported_amount' => 5000,
            'status' => 'pending', 'report_token_hash' => hash('sha256', 'wg-' . uniqid()), 'token_expires_at' => now()->addDay(),
        ]);
        $this->assertRefusedTheSameWay($c, '有待確認的繳費回報，請先確認或退回');
    }

    public function test_plain_settled_pending_without_payments_is_not_blocked_and_waives(): void
    {
        $c = $this->course();
        $invoice = $this->invoice($c, 8800);

        $row = $this->tuitionRow($c);
        $this->assertSame('pending_reconciliation', $row['payment_status']);
        $this->assertNull($row['waive_block']);

        $this->postJson("/api/v1/accounting/courses/{$c->ID}/waive", ['reason' => '不收了', 'expected_amount' => 8800], $this->headers)->assertOk();
        $this->assertSame('waived', $c->fresh()->closed_reason);
        $this->assertSame('void', $invoice->fresh()->Status);
    }

    /** #6452 / #6456: a monthly course stopped mid-month waits for month end — 確認不收 is refused both on its own and alongside an older unpaid month, then allowed once the month ends. */
    public function test_month_open_bill_refuses_waive_until_month_end_and_agrees_with_tuition_list(): void
    {
        Carbon::setTestNow('2026-08-19 12:00:00');
        try {
            $message = '這個月還沒結束，月底照實際上課堂數結算後才能確認不收';

            // Case 1: single running month (Aug) stopped mid-month (1 attended, 3 cancelled, full-month bill unpaid).
            $single = $this->course([
                'ScheduleMode' => 'date', 'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31',
                'Rate' => 1650, 'Charge' => 6600, 'SessionCount' => 0, 'RemainingSessions' => 0,
            ]);
            foreach ([['2026-08-05', 'attended'], ['2026-08-12', 'cancelled'], ['2026-08-19', 'cancelled'], ['2026-08-26', 'cancelled']] as [$date, $status]) {
                ClassSession::create(['StudentClassID' => $single->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status, 'Note' => '']);
            }
            $augBill = Invoice::create([
                'StudentID' => $single->StudentID, 'StudentClassID' => $single->ID, 'billing_period' => '2026-08',
                'IssueDate' => '2026-08-01', 'DueDate' => '2026-08-10', 'TotalAmount' => 6600, 'PaidAmount' => 0, 'Status' => 'unpaid',
            ]);
            DB::table('InvoiceItem')->insert([
                'InvoiceID' => $augBill->id, 'StudentClassID' => $single->ID, 'Description' => '2026-08',
                'Amount' => 6600, 'PeriodStart' => '2026-08-01', 'PeriodEnd' => '2026-08-31',
            ]);

            $this->postJson("/api/v1/accounting/courses/{$single->ID}/waive", ['reason' => '不收了', 'expected_amount' => 6600], $this->headers)
                ->assertStatus(422)
                ->assertJsonPath('message', $message);
            $this->assertSame('settled_pending', $single->fresh()->closed_reason);
            $this->assertSame('unpaid', $augBill->fresh()->Status);
            $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'accounting.course_waived')->count());

            // Case 2: older unpaid month (July) + current stopped month_open month (Aug): listed in 帳務中心 with exact waive_block parity.
            $multi = $this->course([
                'ScheduleMode' => 'date', 'StartDate' => '2026-07-01', 'EndDate' => '2026-08-31',
                'Rate' => 1650, 'Charge' => 13200, 'SessionCount' => 0, 'RemainingSessions' => 0,
            ]);
            foreach ([['2026-07-08', 'attended'], ['2026-07-15', 'attended'], ['2026-08-05', 'attended'], ['2026-08-12', 'cancelled'], ['2026-08-19', 'cancelled'], ['2026-08-26', 'cancelled']] as [$date, $status]) {
                ClassSession::create(['StudentClassID' => $multi->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status, 'Note' => '']);
            }
            $julyBill = Invoice::create([
                'StudentID' => $multi->StudentID, 'StudentClassID' => $multi->ID, 'billing_period' => '2026-07',
                'IssueDate' => '2026-07-01', 'DueDate' => '2026-07-10', 'TotalAmount' => 3300, 'PaidAmount' => 0, 'Status' => 'unpaid',
            ]);
            DB::table('InvoiceItem')->insert([
                'InvoiceID' => $julyBill->id, 'StudentClassID' => $multi->ID, 'Description' => '2026-07',
                'Amount' => 3300, 'PeriodStart' => '2026-07-01', 'PeriodEnd' => '2026-07-31',
            ]);
            $multiAugBill = Invoice::create([
                'StudentID' => $multi->StudentID, 'StudentClassID' => $multi->ID, 'billing_period' => '2026-08',
                'IssueDate' => '2026-08-01', 'DueDate' => '2026-08-10', 'TotalAmount' => 6600, 'PaidAmount' => 0, 'Status' => 'unpaid',
            ]);
            DB::table('InvoiceItem')->insert([
                'InvoiceID' => $multiAugBill->id, 'StudentClassID' => $multi->ID, 'Description' => '2026-08',
                'Amount' => 6600, 'PeriodStart' => '2026-08-01', 'PeriodEnd' => '2026-08-31',
            ]);
            $this->assertRefusedTheSameWay($multi, $message);

            // Once August ends (Sept 1), month_open clears and 確認不收 succeeds at the repriced held-lesson amount (1650).
            Carbon::setTestNow('2026-09-01 09:00:00');
            $this->assertNull($this->tuitionRow($single)['waive_block']);
            $this->postJson("/api/v1/accounting/courses/{$single->ID}/waive", ['reason' => '月底結算不收', 'expected_amount' => 1650], $this->headers)
                ->assertOk();
            $this->assertSame('waived', $single->fresh()->closed_reason);
            $this->assertSame('void', $augBill->fresh()->Status);
        } finally {
            Carbon::setTestNow();
        }
    }
}
