<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #6217 / in-app #669: when an overpaid invoice belongs to a removed historical course,
 * the ledger read returns actionable manual_review guidance without suggesting impossible
 * void/transfer actions, and attaches report_id only when unambiguously matched.
 */
class HistoricalCourseOverpaymentLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function actingDirector(int $campusId = 1): array
    {
        $user = User::create([
            'LoginName' => 'dir6217@example.com',
            'Name' => '測試主任',
            'PSW' => bcrypt('x'),
            'type' => 'D',
            'status' => 'active',
        ]);
        UserCampus::create(['UserID' => $user->id, 'CampusID' => $campusId, 'Admin' => 1, 'Approved' => 1]);
        $token = 'token-6217-'.bin2hex(random_bytes(8));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return [$user, ['Authorization' => 'Bearer '.$token]];
    }

    private function seedActiveStudent(int $campusId = 1): array
    {
        DB::table('Student')->insert(['id' => 7100, 'name' => '合成學生', 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1]);
        DB::table('Subject')->insert(['id' => 7601, 'School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => '數學']);
        DB::table('StudentClass')->insert([
            'ID' => 7200, 'StudentID' => 7100, 'GradeID' => 1, 'SubjectID' => 7601, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'Rate' => 1000, 'rate_unit' => 'session',
            'TotalHours' => 0, 'Charge' => 4000, 'Pay' => 0, 'ClassType' => 'one_on_one',
            'SessionCount' => 4, 'SessionDuration' => 120, 'RemainingSessions' => 4, 'UsedSessions' => 0,
            'Paid' => 0, 'Stop' => 0, 'settlement_day' => 5, 'ScheduleMode' => 'count',
            'StartDate' => '2026-10-01 00:00:00', 'EndDate' => '2026-10-31 00:00:00',
        ]);

        return [7100, 7200];
    }

    public function test_historical_overpayment_returns_manual_review_and_attaches_only_unambiguous_receipt(): void
    {
        [$user, $headers] = $this->actingDirector(1);
        [$studentId, $activeCourseId] = $this->seedActiveStudent(1);

        // Case 1: Historical removed course (7299), partial overpay with 1 unambiguous receipt (8001).
        DB::table('Invoice')->insert([
            'id' => 7301, 'StudentID' => $studentId, 'StudentClassID' => 7299,
            'TotalAmount' => 4000, 'PaidAmount' => 8000, 'Status' => 'paid',
            'IssueDate' => '2026-10-01', 'DueDate' => '2026-10-15',
        ]);
        DB::table('payment_reports')->insert([
            'id' => 8001, 'StudentID' => $studentId, 'StudentClassID' => 7299, 'InvoiceID' => 7301,
            'reported_by_name' => '測試家長', 'reported_amount' => 8000, 'payment_method' => 'transfer', 'status' => 'confirmed',
            'payment_date' => '2026-10-02', 'confirmed_by' => $user->id,
            'report_token_hash' => hash('sha256', 't-8001'), 'token_expires_at' => now()->addDay(),
        ]);
        DB::table('Payment')->insert([
            'id' => 9001, 'InvoiceID' => 7301, 'Amount' => 8000,
            'Method' => 'transfer', 'PaidAt' => '2026-10-02 10:00:00', 'payment_report_id' => 8001,
        ]);

        // Case 2: Historical removed course (7298), overpay with NO linked receipt.
        DB::table('Invoice')->insert([
            'id' => 7302, 'StudentID' => $studentId, 'StudentClassID' => 7298,
            'TotalAmount' => 2000, 'PaidAmount' => 3000, 'Status' => 'paid',
            'IssueDate' => '2026-10-01', 'DueDate' => '2026-10-15',
        ]);
        DB::table('Payment')->insert([
            'id' => 9002, 'InvoiceID' => 7302, 'Amount' => 3000,
            'Method' => 'cash', 'PaidAt' => '2026-10-03 10:00:00', 'payment_report_id' => null,
        ]);

        // Case 3: Historical removed course (7297), overpay with TWO distinct receipts (ambiguous -> report_id must be null).
        DB::table('Invoice')->insert([
            'id' => 7303, 'StudentID' => $studentId, 'StudentClassID' => 7297,
            'TotalAmount' => 2000, 'PaidAmount' => 5000, 'Status' => 'paid',
            'IssueDate' => '2026-10-01', 'DueDate' => '2026-10-15',
        ]);
        DB::table('payment_reports')->insert([
            ['id' => 8003, 'StudentID' => $studentId, 'StudentClassID' => 7297, 'InvoiceID' => 7303, 'reported_by_name' => '測試家長', 'reported_amount' => 3000, 'payment_method' => 'transfer', 'status' => 'confirmed', 'payment_date' => '2026-10-04', 'confirmed_by' => $user->id, 'report_token_hash' => hash('sha256', 't-8003'), 'token_expires_at' => now()->addDay()],
            ['id' => 8004, 'StudentID' => $studentId, 'StudentClassID' => 7297, 'InvoiceID' => 7303, 'reported_by_name' => '測試家長', 'reported_amount' => 2000, 'payment_method' => 'transfer', 'status' => 'confirmed', 'payment_date' => '2026-10-05', 'confirmed_by' => $user->id, 'report_token_hash' => hash('sha256', 't-8004'), 'token_expires_at' => now()->addDay()],
        ]);
        DB::table('Payment')->insert([
            ['id' => 9003, 'InvoiceID' => 7303, 'Amount' => 3000, 'Method' => 'transfer', 'PaidAt' => '2026-10-04 10:00:00', 'payment_report_id' => 8003],
            ['id' => 9004, 'InvoiceID' => 7303, 'Amount' => 2000, 'Method' => 'transfer', 'PaidAt' => '2026-10-05 10:00:00', 'payment_report_id' => 8004],
        ]);

        // Case 4: Applied receipt + unlinked cash overpay -> must NOT misattribute applied receipt 8005.
        DB::table('Invoice')->insert([
            'id' => 7305, 'StudentID' => $studentId, 'StudentClassID' => 7296,
            'TotalAmount' => 4000, 'PaidAmount' => 6000, 'Status' => 'paid',
            'IssueDate' => '2026-10-01', 'DueDate' => '2026-10-15',
        ]);
        DB::table('payment_reports')->insert([
            'id' => 8005, 'StudentID' => $studentId, 'StudentClassID' => 7296, 'InvoiceID' => 7305,
            'reported_by_name' => '測試家長', 'reported_amount' => 4000, 'payment_method' => 'transfer', 'status' => 'confirmed',
            'payment_date' => '2026-10-06', 'confirmed_by' => $user->id,
            'report_token_hash' => hash('sha256', 't-8005'), 'token_expires_at' => now()->addDay(),
        ]);
        DB::table('Payment')->insert([
            ['id' => 9006, 'InvoiceID' => 7305, 'Amount' => 4000, 'Method' => 'transfer', 'PaidAt' => '2026-10-06 10:00:00', 'payment_report_id' => 8005],
            ['id' => 9007, 'InvoiceID' => 7305, 'Amount' => 2000, 'Method' => 'cash', 'PaidAt' => '2026-10-06 11:00:00', 'payment_report_id' => null],
        ]);

        // Case 5: Reversed receipt + unlinked overpay -> must NOT misattribute reversed receipt 8006.
        DB::table('Invoice')->insert([
            'id' => 7306, 'StudentID' => $studentId, 'StudentClassID' => 7295,
            'TotalAmount' => 2000, 'PaidAmount' => 3000, 'Status' => 'paid',
            'IssueDate' => '2026-10-01', 'DueDate' => '2026-10-15',
        ]);
        DB::table('payment_reports')->insert([
            'id' => 8006, 'StudentID' => $studentId, 'StudentClassID' => 7295, 'InvoiceID' => 7306,
            'reported_by_name' => '測試家長', 'reported_amount' => 2000, 'payment_method' => 'transfer', 'status' => 'voided',
            'payment_date' => '2026-10-07', 'confirmed_by' => $user->id,
            'report_token_hash' => hash('sha256', 't-8006'), 'token_expires_at' => now()->addDay(),
        ]);
        DB::table('Payment')->insert([
            ['id' => 9008, 'InvoiceID' => 7306, 'Amount' => 2000, 'Method' => 'transfer', 'PaidAt' => '2026-10-07 10:00:00', 'payment_report_id' => 8006],
            ['id' => 9009, 'InvoiceID' => 7306, 'Amount' => -2000, 'Method' => 'void', 'PaidAt' => '2026-10-07 10:30:00', 'payment_report_id' => 8006],
            ['id' => 9010, 'InvoiceID' => 7306, 'Amount' => 3000, 'Method' => 'cash', 'PaidAt' => '2026-10-07 11:00:00', 'payment_report_id' => null],
        ]);

        // Case 6: Active (non-removed) course overpay keeps original self-service wording.
        DB::table('Invoice')->insert([
            'id' => 7304, 'StudentID' => $studentId, 'StudentClassID' => $activeCourseId,
            'TotalAmount' => 4000, 'PaidAmount' => 5000, 'Status' => 'paid',
            'IssueDate' => '2026-10-01', 'DueDate' => '2026-10-15',
        ]);
        DB::table('Payment')->insert([
            'id' => 9005, 'InvoiceID' => 7304, 'Amount' => 5000,
            'Method' => 'cash', 'PaidAt' => '2026-10-06 10:00:00', 'payment_report_id' => null,
        ]);

        $res = $this->getJson('/api/v1/accounting/ledger?student_class_id='.$activeCourseId, $headers)
            ->assertOk()
            ->json();

        $byInvoice = collect($res['anomalies'])
            ->where('code', 'overpayment_pending_review')
            ->keyBy('invoice_id');

        // Case 1: unambiguous receipt 8001 attached, manual_review action, no dead void/transfer text.
        $a1 = $byInvoice->get(7301);
        $this->assertNotNull($a1);
        $this->assertSame(8001, $a1['report_id']);
        $this->assertSame('manual_review', $a1['action']['type']);
        $this->assertStringContainsString('原課程已移除', $a1['message']);
        $this->assertStringContainsString('4,000', $a1['message']);
        $this->assertStringNotContainsString('請撤銷或轉到其他帳單', $a1['message']);

        // Case 2: unlinked payment -> report_id is null, still manual_review.
        $a2 = $byInvoice->get(7302);
        $this->assertNotNull($a2);
        $this->assertNull($a2['report_id']);
        $this->assertSame('manual_review', $a2['action']['type']);
        $this->assertStringContainsString('1,000', $a2['message']);

        // Case 3: two receipts with unapplied amounts -> must NOT guess report_id.
        $a3 = $byInvoice->get(7303);
        $this->assertNotNull($a3);
        $this->assertNull($a3['report_id']);
        $this->assertSame('manual_review', $a3['action']['type']);

        // Case 4: applied receipt + unlinked overpay -> must NOT misattribute applied receipt.
        $a5 = $byInvoice->get(7305);
        $this->assertNotNull($a5);
        $this->assertNull($a5['report_id']);
        $this->assertSame('manual_review', $a5['action']['type']);

        // Case 5: reversed receipt + unlinked overpay -> must NOT misattribute reversed receipt.
        $a6 = $byInvoice->get(7306);
        $this->assertNotNull($a6);
        $this->assertNull($a6['report_id']);
        $this->assertSame('manual_review', $a6['action']['type']);

        // Case 6: active course unchanged.
        $a4 = $byInvoice->get(7304);
        $this->assertNotNull($a4);
        $this->assertNull($a4['report_id']);
        $this->assertSame('review', $a4['action']['type']);
        $this->assertStringContainsString('請撤銷或轉到其他帳單', $a4['message']);
    }
}
