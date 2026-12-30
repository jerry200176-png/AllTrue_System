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

    public function test_due_date_alone_does_not_block_sending_a_bill_or_expire_the_verified_binding(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-29 13:30:00', 'Asia/Taipei'));
        AuthToken::query()->update(['expires_at' => now()->addDay()]);
        StudentLineBinding::where('student_id', $this->student->id)->update([
            'verified_at' => now()->subYear(), 'bound_at' => now()->subYear(),
        ]);
        $send = $this->issueBill('2026-12-01');
        $read = str_replace('/send-to-parents', '/slip-data', $send);
        foreach (['2026-12-30', '2026-12-29', '2026-12-28', '2026-12-01'] as $due) {
            Invoice::where('StudentID', $this->student->id)->update(['DueDate' => $due]);
            $preview = $this->getJson($read)->assertOk()->assertJsonPath('parent_line_bound', 1);
            $this->assertSame($due, substr((string) $preview->json('due_date'), 0, 10));
            $this->postJson($send, ['snapshot' => $preview->json('send_snapshot')])->assertOk()->assertJsonPath('sent', 1);
            $this->postJson($send)->assertStatus(409);
            $this->travel(11)->minutes();
        }
        Http::assertSentCount(4);
    }

    public function test_channel_unavailable_is_not_a_missing_parent_and_does_not_consume_the_send_window(): void
    {
        $send = $this->issueBill('2026-12-01');
        $read = str_replace('/send-to-parents', '/slip-data', $send);
        $preview = $this->getJson($read)->assertOk()->assertJsonPath('parent_line_bound', 1);
        foreach (['', '   '] as $missing) {
            DB::table('Campus')->where('id', 1)->update(['messaging_channel_token' => $missing]);
            $response = $this->postJson($send, ['snapshot' => $preview->json('send_snapshot')])
                ->assertStatus(422)->assertJsonPath('code', 'campus_line_unavailable');
            $this->assertStringContainsString('分校', $response->json('message'));
            $this->assertStringNotContainsString('沒有綁定', $response->json('message'));
        }
        DB::table('Campus')->where('id', 1)->update(['messaging_channel_token' => 'fake']);
        StudentLineBinding::where('student_id', $this->student->id)->update(['verified_at' => null]);
        $this->postJson($send)->assertStatus(422)->assertJsonPath('code', 'no_verified_campus_parent');
        Http::assertNothingSent();
        StudentLineBinding::where('student_id', $this->student->id)->update(['verified_at' => now()]);
        $this->postJson($send)->assertOk()->assertJsonPath('sent', 1);
        Http::assertSentCount(1);
    }

    public function test_an_extra_parent_bound_after_rendering_requires_confirmation_before_delivery(): void
    {
        $send = $this->issueBill('2026-12-01');
        $read = str_replace('/send-to-parents', '/slip-data', $send);
        $preview = $this->getJson($read)->assertOk()->assertJsonPath('parent_line_bound', 1);
        $snapshot = $preview->json('send_snapshot');
        StudentLineBinding::create([
            'student_id' => $this->student->id, 'line_user_id' => 'Unew', 'campus_id' => 1,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        $this->postJson($send, ['snapshot' => $snapshot, 'expected_parent_count' => 1])
            ->assertStatus(409)->assertJsonPath('code', 'slip_recipients_changed');
        $this->postJson($send, ['snapshot' => $snapshot, 'expected_parent_count' => 'invalid'])->assertStatus(422);
        Http::assertNothingSent();
        $again = $this->getJson($read)->assertOk()->assertJsonPath('parent_line_bound', 2);
        $this->postJson($send, ['snapshot' => $again->json('send_snapshot'), 'expected_parent_count' => 2])
            ->assertOk()->assertJson(['sent' => 2, 'total' => 2]);
        Http::assertSentCount(2);
    }

    public function test_a_different_recipient_with_the_same_count_requires_a_new_confirmation(): void
    {
        $send = $this->issueBill('2026-12-01');
        $read = str_replace('/send-to-parents', '/slip-data', $send);
        $preview = $this->getJson($read)->assertOk()->assertJsonPath('parent_line_bound', 1);
        $this->assertStringNotContainsString('Ufake', $preview->content());
        StudentLineBinding::where('student_id', $this->student->id)->update(['line_user_id' => 'Ureplaced']);
        $body = ['snapshot' => $preview->json('send_snapshot'), 'expected_parent_count' => 1,
            'recipient_snapshot' => $preview->json('recipient_snapshot')];
        $this->postJson($send, $body)->assertConflict()->assertJsonPath('code', 'slip_recipients_changed');
        Http::assertNothingSent();
        $fresh = $this->getJson($read)->assertOk()->assertJsonPath('parent_line_bound', 1);
        $this->assertSame($body['snapshot'], $fresh->json('send_snapshot'));
        $body['recipient_snapshot'] = $fresh->json('recipient_snapshot');
        $this->postJson($send, $body)->assertOk()->assertJson(['sent' => 1, 'total' => 1]);
        Http::assertSent(fn ($request) => $request['to'] === 'Ureplaced');
    }

    public function test_telegram_only_requires_confirmed_route_and_holds_a_replay_if_the_delivery_is_unknown(): void
    {
        $route = new class {
            public array $channels = ['telegram' => 1, 'line' => 0];
            public int $total = 1;
            public ?array $block = null;
            public string $digest = '';
            public array $kinds = [];

            public function deliver(string $kind, array $messages, $image): array
            {
                $this->kinds[] = $kind;
                return ['sent' => 0, 'uncertain' => true];
            }
        };
        $send = $this->issueBill('2026-12-01');
        $read = str_replace('/send-to-parents', '/slip-data', $send);
        $old = $this->getJson($read)->assertOk();
        $route->digest = str_repeat('d', 64);
        $this->app->instance('billing.telegram', fn () => $route);
        $this->postJson($send, ['snapshot' => $old->json('send_snapshot')])->assertConflict();
        $now = $this->getJson($read)->assertOk()->assertJsonPath('delivery_channels.telegram', 1)
            ->assertJsonPath('recipient_count', 1)->assertJsonPath('parent_line_bound', 0);
        $this->assertSame($old->json('send_snapshot'), $now->json('send_snapshot'));
        $body = ['snapshot' => $now->json('send_snapshot'), 'expected_parent_count' => 1];
        $this->postJson($send, $body + ['recipient_snapshot' => $old->json('recipient_snapshot')])->assertConflict();
        $body['recipient_snapshot'] = $now->json('recipient_snapshot');
        $this->postJson($send, $body)->assertStatus(502)->assertJsonPath('code', 'delivery_unknown');
        $this->postJson($send, $body)->assertConflict();
        $this->assertSame(['tuition_bill_manual'], $route->kinds);
        Http::assertNothingSent();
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
