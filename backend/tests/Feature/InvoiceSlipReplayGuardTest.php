<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLineBinding;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** #6573 / #6574: compare deliveries at the HTTP boundary, without inspecting cache keys. */
class InvoiceSlipReplayGuardTest extends TestCase
{
    use RefreshDatabase;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['cache.default' => 'array']);
        Http::preventStrayRequests();
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        DB::table('Campus')->updateOrInsert(['id' => 1], ['name' => '測試校', 'messaging_channel_token' => 'fake']);
        $director = User::create([
            'LoginName' => 'slip-test@example.invalid', 'Name' => '測試主任',
            'PSW' => 'test', 'type' => 'A', 'phone' => 0, 'password_changed_at' => now(),
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $this->withToken($token);
        $this->student = Student::create([
            'name' => '測試學生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        StudentLineBinding::create([
            'student_id' => $this->student->id, 'line_user_id' => 'Ufake', 'campus_id' => 1,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
    }

    public function test_distinct_invoices_with_identical_parent_text_can_each_be_sent_once(): void
    {
        $a = $this->issueBill('2026-11-30');
        $b = $this->issueBill('2026-12-01');
        $this->assertNotSame($a, $b);

        foreach ([$a, $b] as $url) {
            $this->postJson($url)->assertOk()->assertJsonPath('sent', 1);
        }
        Http::assertSentCount(2);
        $requests = Http::recorded()->values();
        $text = $requests[0][0]['messages'][0]['text'];
        $this->assertStringContainsString('6,600', $text);
        $this->assertSame($text, $requests[1][0]['messages'][0]['text']);

        foreach ([$a, $b] as $url) {
            $this->postJson($url)->assertConflict();
        }
        Http::assertSentCount(2);
    }

    public function test_refused_invoice_retry_does_not_extend_the_original_ten_minute_window(): void
    {
        $course = StudentClass::create([
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99,
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 20, 'Charge' => 6600,
            'Paid' => 0, 'Rate' => 0, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
            'SessionCount' => 8, 'SessionDuration' => 60, 'RemainingSessions' => 4,
            'ClassType' => 'one_on_one', 'UsedSessions' => 0,
        ]);
        $slip = "/api/v1/alerts/tuition-slip/{$course->ID}";
        $snapshot = $this->getJson($slip)->assertOk()->json('send_snapshot');
        $this->postJson($slip . '/send-to-parents', ['snapshot' => $snapshot])->assertOk()->assertJsonPath('sent', 1);
        Http::assertSentCount(1);

        // At minute 9 the course is still protected. A refused send must release the
        // new invoice reservation, otherwise the next request waits until minute 19.
        $this->travel(9)->minutes();
        $invoice = $this->issueBill('2026-12-01', $course->ID);
        $this->postJson($invoice)->assertConflict();
        Http::assertSentCount(1);
        $this->travel(1)->minute();
        $this->postJson($invoice)->assertOk()->assertJsonPath('sent', 1);
        $this->postJson($invoice)->assertConflict();
        Http::assertSentCount(2);
    }

    private function issueBill(string $issued, ?int $courseId = null): string
    {
        $invoice = Invoice::create([
            'StudentID' => $this->student->id, 'StudentClassID' => $courseId, 'IssueDate' => $issued,
            'DueDate' => '2026-12-15', 'TotalAmount' => 6600, 'PaidAmount' => 0, 'Status' => 'unpaid',
        ]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'Description' => '學費', 'Amount' => 6600]);

        return "/api/v1/invoices/{$invoice->id}/send-to-parents";
    }
}
