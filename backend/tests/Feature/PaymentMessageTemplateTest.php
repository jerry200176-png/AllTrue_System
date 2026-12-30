<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLineBinding;
use App\Models\Subject;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentMessageTemplateTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_message_uses_expected_copy_template_with_auto_values(): void
    {
        $token = $this->createDirectorToken([1], 'director-template@example.com');

        $student = Student::create([
            'name' => '王小明',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        $mathSubject = Subject::create([
            'School_id' => 1,
            'Grade_no' => 0,
            'Subject_Name' => '數學',
        ]);
        $bioSubject = Subject::create([
            'School_id' => 1,
            'Grade_no' => 0,
            'Subject_Name' => '生物',
        ]);

        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-16',
            'SessionCount' => 8,
            'RemainingSessions' => 1,
            'Rate' => 1500,
            'Charge' => 12000,
            'Paid' => 0,
            'SubjectID' => $mathSubject->id,
        ]);

        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-03',
            'SessionCount' => 8,
            'RemainingSessions' => 2,
            'Rate' => 1500,
            'Charge' => 12000,
            'Paid' => 0,
            'SubjectID' => $bioSubject->id,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/parent/payment-message/{$student->id}");

        $res->assertOk()
            ->assertJsonPath('student_name', '王小明')
            ->assertJsonPath('total_amount', 24000);

        $message = (string) $res->json('message');
        $this->assertStringContainsString('媽媽你好:', $message);
        $this->assertStringContainsString('本期學費', $message);
        $this->assertStringContainsString("數學\n115.3.16~8堂\n1500*8 = *12,000*", $message);
        $this->assertStringContainsString("生物\n115.3.3~8堂\n1500*8 = *12,000*", $message);
        $this->assertStringContainsString('共24,000元', $message);
        $this->assertStringContainsString('再麻煩媽媽 幫我繳款 謝謝你', $message);
    }

    /** #3521: a total that is not unit price x sessions shows the amount only, never a fractional or wrong sum. */
    public function test_payment_message_drops_the_multiplication_when_it_does_not_add_up(): void
    {
        $token = $this->createDirectorToken([1], 'director-neat@example.com');
        $student = Student::create(['name' => '小數同學', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $noRate = Subject::create(['School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => '無單價']);
        $discount = Subject::create(['School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => '有折扣']);
        $neat = Subject::create(['School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => '剛好']);
        $this->createStudentClass($student->id, ['StartDate' => '2026-03-16', 'SessionCount' => 3, 'Rate' => 0, 'Charge' => 5000, 'SubjectID' => $noRate->id]);
        $this->createStudentClass($student->id, ['StartDate' => '2026-03-16', 'SessionCount' => 8, 'Rate' => 1500, 'Charge' => 10000, 'SubjectID' => $discount->id]);
        $this->createStudentClass($student->id, ['StartDate' => '2026-03-16', 'SessionCount' => 4, 'Rate' => 0, 'Charge' => 6000, 'SubjectID' => $neat->id]);

        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/parent/payment-message/{$student->id}");

        $res->assertOk()->assertJsonPath('total_amount', 21000);
        $message = (string) $res->json('message');
        $this->assertStringContainsString("無單價\n115.3.16~3堂\n待繳 *5,000*", $message);
        $this->assertStringContainsString("有折扣\n115.3.16~8堂\n待繳 *10,000*", $message);
        $this->assertStringContainsString("剛好\n115.3.16~4堂\n1500*4 = *6,000*", $message);
        $this->assertStringNotContainsString('1666', $message);
        $this->assertStringNotContainsString('1500*8', $message);
    }

    public function test_payment_message_uses_invoice_outstanding_not_rate_estimate_for_billed_course(): void
    {
        $token = $this->createDirectorToken([1], 'director-billed@example.com');
        $student = Student::create(['name' => '王小明', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-16', 'SessionCount' => 8, 'RemainingSessions' => 4,
            'Rate' => 1500, 'Charge' => 12000, 'Paid' => 1,
        ]);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-03-16',
            'TotalAmount' => 12000, 'PaidAmount' => 5000, 'Status' => 'partial', 'Note' => '', 'billing_period' => '2026-03',
        ]);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 5000, 'PaidAt' => '2026-03-16', 'Method' => 'cash']);

        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/parent/payment-message/{$student->id}");

        $res->assertOk()->assertJsonPath('total_amount', 7000);
        $this->assertStringContainsString('待繳 *7,000*', (string) $res->json('message'));
    }

    public function test_paid_package_is_excluded_and_an_unpaid_estimate_stays_on_the_director_preview_only(): void
    {
        $token = $this->createDirectorToken([1], 'director-pkg@example.com');
        $ids = [];
        foreach ([false, true] as $pkgPaid) {
            $student = Student::create(['name' => $pkgPaid ? '已繳' : '未繳', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
            $pkg = CoursePackage::create([
                'student_id' => $student->id, 'campus_id' => 1, 'name' => '方案', 'total_sessions' => 8,
                'remaining_sessions' => 8, 'used_sessions' => 0, 'rate' => 1000, 'rate_unit' => 'session',
                'class_type' => 'one_on_one', 'paid' => $pkgPaid, 'stop' => false, 'enabled' => true,
            ]);
            $member = $this->createStudentClass($student->id, [
                'StartDate' => '2026-03-16', 'SessionCount' => 8, 'RemainingSessions' => 8,
                'Rate' => 1000, 'Charge' => 0, 'Paid' => 0, 'PackageID' => $pkg->id,
            ]);
            if (!$pkgPaid) {
                $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$member->ID}")
                    ->assertOk()->assertJsonPath('estimated_amount', 8000)->assertJsonPath('charge_semantics', 'estimate_only');
            }
            $ids[$pkgPaid ? 'paid' : 'unpaid'] = $student->id;
        }
        $get = fn (int $id) => $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/parent/payment-message/{$id}");

        $get($ids['unpaid'])->assertStatus(422)->assertJsonPath('code', 'slip_not_confirmed')
            ->assertJsonMissingPath('total_amount')->assertJsonMissingPath('items');
        $this->assertStringContainsString('無待繳費課程', (string) $get($ids['paid'])->json('message'));
    }

    public function test_combined_copy_and_send_never_sum_an_unbilled_package_per_subject_or_silently_drop_it(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $campus = Campus::factory()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'test']);
        $this->withToken($this->createDirectorToken([$campus->id], 'director-shared@example.invalid'));
        $student = $this->studentWithUnpaidCourse($campus->id);
        $this->bind($student->id, $campus->id, 'Uverified');
        $pkg = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => $campus->id, 'name' => '方案', 'total_sessions' => 8,
            'remaining_sessions' => 8, 'used_sessions' => 0, 'rate' => 375, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => false, 'stop' => false, 'enabled' => true,
        ]);
        $members = [];
        foreach ([1, 2] as $subject) {
            $members[] = $this->createStudentClass($student->id, [
                'SubjectID' => $subject, 'SessionCount' => 8, 'RemainingSessions' => 8,
                'Rate' => 375, 'Charge' => 0, 'PackageID' => $pkg->id,
            ]);
        }
        $url = "/api/v1/parent/payment-message/{$student->id}";
        $assertBlocked = function () use ($url) {
            foreach ([$this->getJson($url), $this->postJson($url . '/send', ['message' => 'ignored'])] as $response) {
                $response->assertStatus(422)->assertJsonPath('code', 'slip_not_confirmed')
                    ->assertJsonMissingPath('total_amount')->assertJsonMissingPath('items');
                $this->assertStringContainsString('帳務中心', $response->json('message'));
            }
            Http::assertNothingSent();
        };
        $assertBlocked();
        // A real bill on one member must not be mixed with the other member's estimate.
        Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $members[0]->ID, 'IssueDate' => '2026-03-01',
            'DueDate' => '2026-03-15', 'TotalAmount' => 3000, 'PaidAmount' => 0, 'Status' => 'unpaid',
        ]);
        $assertBlocked();
        $this->assertDatabaseCount('Invoice', 1);
        $this->assertDatabaseCount('Payment', 0);
    }

    public function test_same_campus_recipient_and_channel_have_different_errors_on_the_text_send(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $campus = Campus::factory()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => '']);
        $this->withToken($this->createDirectorToken([$campus->id], 'director-channel@example.invalid'));
        $student = $this->studentWithUnpaidCourse($campus->id);
        $url = "/api/v1/parent/payment-message/{$student->id}/send";
        $this->bind($student->id, $campus->id + 1, 'Uother');
        $this->postJson($url)->assertStatus(422)->assertJsonPath('code', 'no_verified_campus_parent');
        $this->bind($student->id, $campus->id, 'Uverified');
        $missing = $this->postJson($url)->assertStatus(422)->assertJsonPath('code', 'campus_line_unavailable');
        $this->assertStringNotContainsString('未綁定', $missing->json('message'));
        Http::assertNothingSent();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'test']);
        $this->postJson($url)->assertOk()->assertJson(['sent' => 1, 'bound' => 1]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === 'Uverified');
    }

    public function test_director_home_confirms_one_current_amount_and_audience_before_the_send(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $campus = Campus::factory()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'test']);
        $this->withToken($this->createDirectorToken([$campus->id], 'home@example.invalid'));
        $student = $this->studentWithUnpaidCourse($campus->id);
        $url = "/api/v1/parent/payment-message/{$student->id}";
        $read = $url . '?for_delivery=1';
        $this->getJson($url)->assertOk()->assertJsonMissingPath('delivery_snapshot');
        $this->getJson($read)->assertStatus(422)->assertJsonPath('code', 'no_verified_campus_parent');
        $binding = $this->bind($student->id, $campus->id, 'Ufirst');
        $first = $this->getJson($read)->assertOk()->assertJsonPath('parent_line_bound', 1)->assertJsonPath('total_amount', 12000);
        $this->assertStringNotContainsString('Ufirst', $first->content());
        $binding->update(['line_user_id' => 'Unew']);
        $this->postJson($url . '/send', ['snapshot' => $first->json('delivery_snapshot')])->assertStatus(409);
        $second = $this->getJson($read)->assertOk()->json('delivery_snapshot');
        StudentClass::where('StudentID', $student->id)->update(['Charge' => 10000]);
        $this->postJson($url . '/send', ['snapshot' => $second])->assertStatus(409);
        Http::assertNothingSent();
        $current = $this->getJson($read)->assertOk()->assertJsonPath('total_amount', 10000);
        $this->postJson($url . '/send', ['snapshot' => $current->json('delivery_snapshot')])->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === 'Unew');
    }

    public function test_notice_switching_from_line_requires_confirmation_even_for_the_same_number_of_parents(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $campus = Campus::factory()->create(['messaging_channel_token' => 'stub']);
        $this->withToken($this->createDirectorToken([$campus->id], 'switch@example.invalid'));
        $student = $this->studentWithUnpaidCourse($campus->id);
        $this->bind($student->id, $campus->id, 'Ubefore');
        $url = "/api/v1/parent/payment-message/{$student->id}";
        $read = $url . '?for_delivery=1';
        $old = $this->getJson($read)->assertOk()->json('delivery_snapshot');
        $route = new class {
            public array $channels = ['telegram' => 1, 'line' => 0];
            public int $total = 1;
            public ?array $block = null;
            public string $digest = 'telegram';
            public array $kinds = [];

            public function deliver(string $kind, array $messages): array
            {
                $this->kinds[] = $kind;
                return ['sent' => 1, 'uncertain' => false];
            }
        };
        $this->app->instance('billing.telegram', fn () => $route);
        $this->postJson($url . '/send')->assertConflict();
        $this->postJson($url . '/send', ['snapshot' => $old])->assertConflict();
        $new = $this->getJson($read)->assertOk()->assertJsonPath('recipient_count', 1)
            ->assertJsonPath('parent_line_bound', 0)->assertJsonPath('delivery_channels.telegram', 1);
        $body = ['snapshot' => $new->json('delivery_snapshot')];
        $this->postJson($url . '/send', $body)->assertOk()->assertJson(['sent' => 1, 'bound' => 1]);
        $this->postJson($url . '/send', $body)->assertConflict();
        $this->assertSame(['payment_notice_manual'], $route->kinds);
        Http::assertNothingSent();
    }

    public function test_payment_message_rejects_cross_campus_access_for_director(): void
    {
        $token = $this->createDirectorToken([2], 'director-campus2@example.com');

        $student = Student::create([
            'name' => '跨校學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-16',
            'SessionCount' => 8,
            'RemainingSessions' => 1,
            'Rate' => 1500,
            'Charge' => 12000,
            'Paid' => 0,
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/parent/payment-message/{$student->id}")
            ->assertStatus(403);
    }

    public function test_payment_message_includes_only_unpaid_classes_and_uses_subject_name(): void
    {
        $token = $this->createDirectorToken([1], 'director-unpaid-only@example.com');

        $student = Student::create([
            'name' => '林同學',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        $english = Subject::create([
            'School_id' => 1,
            'Grade_no' => 0,
            'Subject_Name' => '英文',
        ]);
        $math = Subject::create([
            'School_id' => 1,
            'Grade_no' => 0,
            'Subject_Name' => '數學',
        ]);

        // 已繳費課程：即使剩餘堂數低，也不應出現在文案
        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-01',
            'SessionCount' => 4,
            'RemainingSessions' => 1,
            'Rate' => 1000,
            'Charge' => 4000,
            'Paid' => 1,
            'SubjectID' => $english->id,
        ]);

        // 未繳費課程：應出現在文案
        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-20',
            'SessionCount' => 6,
            'RemainingSessions' => 6,
            'Rate' => 1200,
            'Charge' => 7200,
            'Paid' => 0,
            'SubjectID' => $math->id,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/parent/payment-message/{$student->id}");

        $res->assertOk()->assertJsonPath('total_amount', 7200);
        $message = (string) $res->json('message');

        $this->assertStringContainsString("數學\n115.3.20~6堂\n1200*6 = *7,200*", $message);
        $this->assertStringContainsString('共7,200元', $message);
        $this->assertStringNotContainsString('英文', $message);
        $this->assertStringNotContainsString('115.3.1', $message);
    }

    public function test_text_notice_does_not_replay_a_lost_response_or_dump_the_error(): void
    {
        Http::preventStrayRequests();
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            ++$attempts;
            throw new \Illuminate\Http\Client\ConnectionException('synthetic interrupted response');
        });
        $campus = Campus::factory()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'test-channel']);
        $token = $this->createDirectorToken([$campus->id], 'director-notice@example.com');
        $student = $this->studentWithUnpaidCourse($campus->id);
        $this->bind($student->id, $campus->id, 'Uparent1');
        $url = "/api/v1/parent/payment-message/{$student->id}/send";
        $headers = ['Authorization' => "Bearer {$token}"];
        $first = $this->postJson($url, [], $headers)->assertStatus(502)->assertJsonPath('code', 'delivery_unknown');
        $this->assertStringNotContainsString('再試', $first->json('message'));
        $this->assertStringNotContainsString('synthetic', $first->getContent());
        $this->postJson($url, [], $headers)->assertStatus(409);
        $this->assertSame(1, $attempts);
        $e = DB::table('security_audit_events')->where('event_type', 'payment_notice.manual_send')->sole();
        $this->assertSame('unknown', json_decode($e->metadata, true)['delivery_status']);
    }

    public function test_a_verified_recipient_change_between_line_pushes_stops_the_remaining_delivery(): void
    {
        Http::preventStrayRequests();
        $campus = Campus::factory()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'test-channel']);
        $token = $this->createDirectorToken([$campus->id], 'director-guard@example.com');
        $student = $this->studentWithUnpaidCourse($campus->id);
        $this->bind($student->id, $campus->id, 'Ufirst');
        $this->bind($student->id, $campus->id, 'Usecond');
        Http::fake(function () use ($student) {
            \App\Models\StudentLineBinding::where('student_id', $student->id)->update(['verified_at' => null]);
            return Http::response([], 200);
        });
        $this->postJson("/api/v1/parent/payment-message/{$student->id}/send", [], ['Authorization' => "Bearer {$token}"])
            ->assertOk()->assertJson(['sent' => 1, 'bound' => 2]);
        Http::assertSentCount(1);
    }

    public function test_mixed_line_results_do_not_invite_a_second_send_to_successful_parents(): void
    {
        Http::preventStrayRequests();
        Http::fakeSequence()->push([], 200)->push([], 500)->push([], 403);
        $campus = Campus::factory()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'test-channel']);
        $token = $this->createDirectorToken([$campus->id], 'director-mixed@example.com');
        $student = $this->studentWithUnpaidCourse($campus->id);
        foreach (['Ufirst', 'Usecond', 'Uthird'] as $parent) {
            $this->bind($student->id, $campus->id, $parent);
        }
        $url = "/api/v1/parent/payment-message/{$student->id}/send";
        $headers = ['Authorization' => "Bearer {$token}"];
        $this->postJson($url, [], $headers)->assertStatus(502)
            ->assertJson(['code' => 'delivery_unknown', 'sent' => 1, 'bound' => 3]);
        $this->postJson($url, [], $headers)->assertStatus(409);
        Http::assertSentCount(3);
        $outcomes = DB::table('security_audit_events')->where('event_type', 'notification.delivery')
            ->orderBy('id')->pluck('metadata')->map(fn ($m) => json_decode($m, true)['delivery_status']);
        $this->assertSame(['delivered', 'unknown', 'failed'], $outcomes->all());
    }

    public function test_director_can_send_the_server_built_bill_to_bound_parents_once(): void
    {
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $campus = Campus::factory()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'tok-a']);
        $token = $this->createDirectorToken([$campus->id], 'director-send@example.com');
        $student = $this->studentWithUnpaidCourse($campus->id);
        $this->bind($student->id, $campus->id, 'Uparent1');
        // another campus's binding for the same student must never be messaged
        $this->bind($student->id, $campus->id + 999, 'Uother');

        $url = "/api/v1/parent/payment-message/{$student->id}/send";
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $this->withHeaders($headers)->postJson($url, ['message' => 'client text must be ignored'])
            ->assertOk()->assertJson(['sent' => 1, 'bound' => 1]);

        Http::assertSentCount(1);
        $sent = Http::recorded()->first()[0];
        $body = json_decode($sent->body(), true);
        $this->assertSame('Uparent1', $body['to']);
        $this->assertStringContainsString('再麻煩媽媽 幫我繳款 謝謝你', $body['messages'][0]['text']);
        $this->assertStringNotContainsString('client text', $body['messages'][0]['text']);

        $this->withHeaders($headers)->postJson($url)->assertStatus(409);
        Http::assertSentCount(1);
    }

    public function test_send_refuses_a_director_of_another_campus_and_unbound_students(): void
    {
        Http::fake();
        $campus = Campus::factory()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'tok-a']);
        $student = $this->studentWithUnpaidCourse($campus->id);
        $this->bind($student->id, $campus->id, 'Uparent1');

        $other = $this->createDirectorToken([$campus->id + 999], 'director-other@example.com');
        $this->withHeaders(['Authorization' => "Bearer {$other}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/parent/payment-message/{$student->id}/send")->assertStatus(403);

        $unbound = $this->studentWithUnpaidCourse($campus->id);
        $own = $this->createDirectorToken([$campus->id], 'director-own@example.com');
        $this->withHeaders(['Authorization' => "Bearer {$own}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/parent/payment-message/{$unbound->id}/send")->assertStatus(422);

        Http::assertNothingSent();
    }

    private function studentWithUnpaidCourse(int $campusId): Student
    {
        $student = Student::create([
            'name' => '傳送測試', 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '',
        ]);
        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-16', 'SessionCount' => 8, 'RemainingSessions' => 1,
            'Rate' => 1500, 'Charge' => 12000, 'Paid' => 0,
        ]);

        return $student;
    }

    private function bind(int $studentId, int $campusId, string $lineUserId): StudentLineBinding
    {
        return StudentLineBinding::create([
            'student_id' => $studentId, 'line_user_id' => $lineUserId, 'campus_id' => $campusId,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
    }

    private function createDirectorToken(array $campusIds, string $loginName): string
    {
        $user = User::create([
            'LoginName' => $loginName,
            'Name' => '主任測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0912345678',
        ]);

        foreach ($campusIds as $campusId) {
            UserCampus::create([
                'CampusID' => $campusId,
                'UserID' => $user->id,
                'Admin' => 1,
                'Approved' => 1,
            ]);
        }

        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addDay(),
        ]);

        return $token;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createStudentClass(int $studentId, array $overrides = []): StudentClass
    {
        $defaults = [
            'StudentID' => $studentId,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'Subject' => '課程',
            'by1' => 1,
            'Period' => 4,
            'StartDate' => now(),
            'EndDate' => null,
            'TotalHours' => 20,
            'Memo' => null,
            'Charge' => 0,
            'Pay' => null,
            'PayDate' => null,
            'Paid' => 0,
            'Disconunt' => null,
            'Rate' => 0,
            'LearnTimeID' => null,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 2,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
        ];

        return StudentClass::create(array_merge($defaults, $overrides));
    }
}
