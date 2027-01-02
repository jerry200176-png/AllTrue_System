<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Student;
use App\Models\StudentLineBinding;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** #6425: a director-pressed LINE send of one bill; the server writes the text and refuses what is not owed. */
class InvoiceSendToParentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_sends_owed_bill_to_verified_parent_and_refuses_paid_and_unbound(): void
    {
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $token = $this->directorToken();
        DB::table('Campus')->updateOrInsert(['id' => 1], ['name' => '測試校', 'messaging_channel_token' => 'tok']);
        $student = Student::create(['name' => '寄送測試', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $owed = $this->invoice($student, 3000, 0, 'unpaid');
        $paid = $this->invoice($student, 2000, 2000, 'paid');
        $headers = ['Authorization' => "Bearer {$token}"];

        // No verified binding yet: nothing is sent.
        $this->postJson("/api/v1/invoices/{$owed->id}/send-to-parents", [], $headers)->assertStatus(422);
        Http::assertNothingSent();

        StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => 'Uparent1', 'campus_id' => 1,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);

        $this->postJson("/api/v1/invoices/{$owed->id}/send-to-parents", [], $headers)
            ->assertOk()->assertJson(['sent' => 1, 'total' => 1]);
        Http::assertSent(fn ($r) => str_contains($r['messages'][0]['text'], '3,000') && $r['to'] === 'Uparent1');

        // With the slip picture: parents get the picture first, then the server's text; the link is signed and served.
        \Illuminate\Support\Facades\Cache::flush();
        \Illuminate\Support\Facades\Storage::fake('local');
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $this->post("/api/v1/invoices/{$owed->id}/send-to-parents", ['snapshot' => $this->getJson("/api/v1/invoices/{$owed->id}/slip-data", $headers)->json('send_snapshot'), 'image' => \Illuminate\Http\UploadedFile::fake()->image('slip.jpg', 400, 900)], $headers + ['Accept' => 'application/json'])->assertOk();
        $url = null;
        Http::assertSent(function ($r) use (&$url) {
            if ($r['messages'][0]['type'] !== 'image') {
                return false;
            }
            $url = $r['messages'][0]['originalContentUrl'];

            return $r['messages'][0]['previewImageUrl'] === $url && str_contains($r['messages'][1]['text'], '3,000');
        });
        $this->get(substr((string) $url, strlen(rtrim((string) config('app.url'), '/'))))->assertOk();
        $this->post("/api/v1/invoices/{$owed->id}/send-to-parents", ['snapshot' => $this->getJson("/api/v1/invoices/{$owed->id}/slip-data", $headers)->json('send_snapshot'), 'image' => \Illuminate\Http\UploadedFile::fake()->create('slip.pdf', 10)], $headers + ['Accept' => 'application/json'])->assertStatus(422);

        // A repeat within 10 minutes (lost response, second director) is refused and nothing more is pushed.
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $this->postJson("/api/v1/invoices/{$owed->id}/send-to-parents", [], $headers)
            ->assertStatus(409)->assertJson(['message' => '這張繳費單正在傳送或剛傳過，10 分鐘內不會重複傳。']);
        Http::assertNothingSent();

        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'invoice_slip.manual_send', 'outcome' => 'success', 'campus_id' => 1]);
        // The audit record says whether the picture went with the text, and the 1MB preview limit is enforced.
        $methods = DB::table('security_audit_events')->where('event_type', 'invoice_slip.manual_send')->pluck('metadata')
            ->map(fn ($m) => json_decode($m, true)['method'] ?? null)->all();
        $this->assertContains('text_and_image', $methods);
        $this->assertContains('text', $methods);
        $this->post("/api/v1/invoices/{$owed->id}/send-to-parents", ['snapshot' => $this->getJson("/api/v1/invoices/{$owed->id}/slip-data", $headers)->json('send_snapshot'), 'image' => \Illuminate\Http\UploadedFile::fake()->create('big.jpg', 2048, 'image/jpeg')], $headers + ['Accept' => 'application/json'])->assertStatus(422);

        // A part-paid bill says what was paid, so the amounts add up; a void bill is never pushed.
        $part = $this->invoice($student, 3000, 2000, 'partial');
        $void = $this->invoice($student, 1500, 0, 'void');
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $this->postJson("/api/v1/invoices/{$part->id}/send-to-parents", [], $headers)->assertOk();
        Http::assertSent(fn ($r) => str_contains($r['messages'][0]['text'], '應繳總額 NT$ 3,000，已繳 NT$ 2,000') && str_contains($r['messages'][0]['text'], '待繳金額：NT$ 1,000'));
        $this->postJson("/api/v1/invoices/{$void->id}/send-to-parents", [], $headers)->assertStatus(422);

        // A bill that is already paid is never pushed.
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $this->postJson("/api/v1/invoices/{$paid->id}/send-to-parents", [], $headers)->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_a_failed_push_releases_the_replay_guard_so_a_retry_can_go_out(): void
    {
        $token = $this->directorToken();
        DB::table('Campus')->updateOrInsert(['id' => 1], ['name' => '測試校', 'messaging_channel_token' => 'tok']);
        $student = Student::create(['name' => '重送測試', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $owed = $this->invoice($student, 3000, 0, 'unpaid');
        StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => 'Uparent2', 'campus_id' => 1,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        $headers = ['Authorization' => "Bearer {$token}"];

        // One stub for both calls: a second Http::fake() would not replace the first one's answer.
        $lineStatus = 400; // An explicit rejection, not an ambiguous server error.
        Http::fake(function () use (&$lineStatus) {
            return Http::response([], $lineStatus);
        });
        $this->postJson("/api/v1/invoices/{$owed->id}/send-to-parents", [], $headers)->assertStatus(502);

        $lineStatus = 200;
        $this->postJson("/api/v1/invoices/{$owed->id}/send-to-parents", [], $headers)->assertOk()->assertJson(['sent' => 1]);
        Http::assertSentCount(2);
    }

    public static function uncertainLineResponses(): array
    {
        return [
            'no reply' => [null], 'request timeout' => [408],
            'provider server error' => [500], 'gateway timeout' => [504],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('uncertainLineResponses')]
    public function test_uncertain_line_slip_is_logged_and_not_retried(?int $status): void
    {
        $token = $this->directorToken();
        DB::table('Campus')->updateOrInsert(['id' => 1], ['name' => '測試校', 'messaging_channel_token' => 'tok']);
        $student = Student::create(['name' => '重送測試', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $owed = $this->invoice($student, 3000, 0, 'unpaid');
        StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => 'Uparent2', 'campus_id' => 1,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        $headers = ['Authorization' => "Bearer {$token}"];

        $attempts = 0;
        Http::preventStrayRequests();
        Http::fake(function () use ($status, &$attempts) {
            ++$attempts;
            if ($status === null) {
                throw new \Illuminate\Http\Client\ConnectionException('synthetic timeout');
            }
            return Http::response([], $status);
        });

        $url = "/api/v1/invoices/{$owed->id}/send-to-parents";
        $first = $this->postJson($url, [], $headers)->assertStatus(502)
            ->assertJson(['code' => 'delivery_unknown', 'sent' => 0, 'total' => 1]);
        $this->assertStringNotContainsString('再試', $first->json('message'));
        $this->assertStringNotContainsString('synthetic', $first->getContent());
        $this->postJson($url, [], $headers)->assertStatus(409);
        $this->assertSame(1, $attempts);
        foreach (['notification.delivery', 'invoice_slip.manual_send'] as $event) {
            $row = DB::table('security_audit_events')->where('event_type', $event)->sole();
            $this->assertSame('unknown', json_decode($row->metadata, true)['delivery_status']);
            $this->assertStringNotContainsString('Uparent2', $row->metadata);
        }
        $this->travel(11)->minutes();
        $this->postJson($url, [], $headers)->assertStatus(502)->assertJsonPath('code', 'delivery_unknown');
        $this->assertSame(2, $attempts);
    }

    public function test_only_unpaid_pass_through_fees_are_listed_in_the_message(): void
    {
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $token = $this->directorToken();
        DB::table('Campus')->updateOrInsert(['id' => 1], ['name' => '測試校', 'messaging_channel_token' => 'tok']);
        $student = Student::create(['name' => '代收測試', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $owed = $this->invoice($student, 3000, 0, 'unpaid');
        StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => 'Uparent3', 'campus_id' => 1,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        $fee = ['campus_id' => 1, 'student_id' => $student->id, 'category' => 'books', 'amount' => 450, 'charged_on' => '2026-12-01', 'created_by' => 1];
        \App\Models\FeeCharge::create($fee + ['title' => '未繳講義費']);
        \App\Models\FeeCharge::create($fee + ['title' => '已繳教材費', 'paid_on' => '2026-12-05', 'paid_method' => 'cash']);

        $this->postJson("/api/v1/invoices/{$owed->id}/send-to-parents", [], ['Authorization' => "Bearer {$token}"])->assertOk();
        Http::assertSent(fn ($r) => str_contains($r['messages'][0]['text'], '代收款（非學費，另計）')
            && str_contains($r['messages'][0]['text'], '未繳講義費　NT$ 450')
            && !str_contains($r['messages'][0]['text'], '已繳教材費'));
    }

    /** #6573 (Founder 2026-12-24): nobody has to issue a bill first; only a confirmed amount goes out, once per debt. */
    public function test_a_slip_is_sent_by_its_course_with_or_without_a_bill(): void
    {
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $headers = ['Authorization' => 'Bearer ' . $this->directorToken()];
        DB::table('Campus')->updateOrInsert(['id' => 1], ['name' => '測試校', 'messaging_channel_token' => 'tok']);
        $student = Student::create(['name' => '課程寄送', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = fn (int $charge, array $o = []) => \App\Models\StudentClass::create($o + [
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-04-01', 'TotalHours' => 20, 'Charge' => $charge, 'Paid' => 0, 'Rate' => 0, 'MDate' => now(),
            'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 60, 'RemainingSessions' => 4,
            'ClassType' => 'one_on_one', 'UsedSessions' => 0,
        ]);
        $slipUrl = fn ($c) => "/api/v1/alerts/tuition-slip/{$c->ID}";
        $snapshot = fn ($c) => $this->getJson($slipUrl($c), $headers)->assertOk()->json('send_snapshot');
        $send = fn ($c, $snap) => $this->postJson($slipUrl($c) . '/send-to-parents', array_filter(['snapshot' => $snap]), $headers);
        $unbilled = $course(8800);
        $billed = $course(6600);
        $bill = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $billed->ID, 'IssueDate' => '2026-12-01', 'DueDate' => '2026-12-15',
            'TotalAmount' => 6600, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        InvoiceItem::create(['InvoiceID' => $bill->id, 'Description' => '學費', 'Amount' => 6600]);

        // No bound parent: the slip says so, and a send is refused with nothing pushed.
        // The optional staff control is outside the document. Merely opening either slip never issues a credential.
        $urls = [$slipUrl($unbilled), "/api/v1/invoices/{$bill->id}/slip-data"];
        config(['feature_flags.values' => []]);
        $before = [];
        foreach ($urls as $url) {
            $before[$url] = $this->getJson($url, $headers)->assertOk()->assertJsonMissingPath('line_pairing_student')->json('send_snapshot');
        }
        config(['feature_flags.values' => ['FEATURE_PARENT_BINDING_PAIRING_CAMPUS_1' => true]]);
        foreach ($urls as $url) {
            $this->getJson($url, $headers)->assertOk()->assertJsonPath('parent_line_bound', 0)
                ->assertJsonPath('line_pairing_student', ['id' => (int) $student->id, 'branch_id' => 1])
                ->assertJsonPath('send_snapshot', $before[$url]);
        }
        $this->assertSame(0, \App\Models\PairingCredential::count());
        Http::assertNothingSent();
        $send($unbilled, $snapshot($unbilled))->assertStatus(422);
        StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => 'Uparent1', 'campus_id' => 1,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        foreach ($urls as $url) {
            $this->getJson($url, $headers)->assertOk()->assertJsonPath('parent_line_bound', 1)
                ->assertJsonMissingPath('line_pairing_student')->assertJsonPath('send_snapshot', $before[$url]);
        }
        $this->getJson($slipUrl($unbilled), $headers)->assertOk()->assertJsonPath('parent_line_bound', 1)
            ->assertJsonPath('charge_semantics', 'contract_fee')->assertJsonPath('estimated_amount', 8800);

        // The picture's snapshot is required, and one drawn before the fee changed sends nothing.
        $send($unbilled, null)->assertStatus(422);
        $old = $snapshot($unbilled);
        $unbilled->forceFill(['Charge' => 9900])->save();
        $send($unbilled, $old)->assertStatus(409)->assertJsonPath('code', 'slip_changed');
        // Never a request for payment: a waived contract, another campus's director. (A package member with a real
        // snapshot: SharedPackageSlipOneSlipTest.)
        $waived = $course(5000, ['closed_reason' => 'waived']);
        $send($waived, 'x')->assertStatus(422);
        $other = User::create(['LoginName' => 'director-other@example.com', 'Name' => '他校主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => 912345679]);
        UserCampus::create(['CampusID' => 2, 'UserID' => $other->id, 'Admin' => 1, 'Approved' => 1]);
        AuthToken::create(['user_id' => $other->id, 'token' => 'othercampustoken0000000000000000', 'expires_at' => now()->addDay()]);
        $this->postJson($slipUrl($unbilled) . '/send-to-parents', ['snapshot' => 'x'], ['Authorization' => 'Bearer othercampustoken0000000000000000'])->assertStatus(403);
        Http::assertNothingSent();

        // After looking again the same button sends exactly once, at the amount now on the slip.
        $send($unbilled, $snapshot($unbilled))->assertOk()->assertJson(['sent' => 1, 'total' => 1]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r['messages'][0]['text'], '待繳金額：NT$ 9,900') && $r['to'] === 'Uparent1');
        $send($unbilled, $snapshot($unbilled))->assertStatus(409);
        // The same debt through the other door: a bill issued for that course at that amount is not sent again.
        $issued = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $unbilled->ID, 'IssueDate' => '2026-12-01', 'DueDate' => '2026-12-15',
            'TotalAmount' => 9900, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        InvoiceItem::create(['InvoiceID' => $issued->id, 'Description' => '學費', 'Amount' => 9900]);
        $this->postJson("/api/v1/invoices/{$issued->id}/send-to-parents", [], $headers)->assertStatus(409);
        Http::assertSentCount(1);

        // A course that already has a bill is never sent from the course's slip: the dialog is told to show the bill.
        $send($billed, $snapshot($billed))->assertStatus(409)->assertJsonPath('code', 'slip_changed');
        $billUrl = "/api/v1/invoices/{$bill->id}";
        $billSnapshot = fn () => $this->getJson("{$billUrl}/slip-data", $headers)->assertOk()->json('send_snapshot');
        // A picture never travels without the version it was drawn from.
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->post("{$billUrl}/send-to-parents", ['image' => \Illuminate\Http\UploadedFile::fake()->image('slip.jpg', 400, 900)], $headers + ['Accept' => 'application/json'])->assertStatus(422);
        // Same amount still owed, other figures moved (total 6,600 -> 8,600 with 2,000 paid): the old picture is refused.
        $old = $billSnapshot();
        $bill->forceFill(['TotalAmount' => 8600, 'PaidAmount' => 2000, 'Status' => 'partial'])->save();
        InvoiceItem::where('InvoiceID', $bill->id)->update(['Amount' => 8600]);
        \App\Models\Payment::create(['InvoiceID' => $bill->id, 'Amount' => 2000, 'PaidAt' => '2026-12-05', 'Method' => 'cash']);
        $this->postJson("{$billUrl}/send-to-parents", ['snapshot' => $old], $headers)->assertStatus(409)->assertJsonPath('code', 'slip_changed');
        Http::assertSentCount(1);
        $this->postJson("{$billUrl}/send-to-parents", ['snapshot' => $billSnapshot()], $headers)->assertOk();
        Http::assertSent(fn ($r) => str_contains($r['messages'][0]['text'], '已繳 NT$ 2,000') && str_contains($r['messages'][0]['text'], '待繳金額：NT$ 6,600'));
        Http::assertSentCount(2);
        $this->assertSame(2, DB::table('security_audit_events')->where(['event_type' => 'invoice_slip.manual_send', 'outcome' => 'success'])->count());
    }

    private function invoice(Student $student, int $total, int $paidAmount, string $status): Invoice
    {
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'IssueDate' => '2026-12-01', 'DueDate' => '2026-12-15',
            'TotalAmount' => $total, 'PaidAmount' => $paidAmount, 'Status' => $status,
        ]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'Description' => '學費', 'Amount' => $total]);
        if ($paidAmount > 0) {
            \App\Models\Payment::create(['InvoiceID' => $invoice->id, 'Amount' => $paidAmount, 'PaidAt' => '2026-12-05', 'Method' => 'cash']);
        }

        return $invoice;
    }

    private function directorToken(): string
    {
        $user = User::create(['LoginName' => 'director-send@example.com', 'Name' => '主任測試', 'PSW' => 'secret', 'type' => 'A', 'phone' => 912345678]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    public function test_image_store_that_throws_releases_the_replay_guard(): void
    {
        $token = $this->directorToken();
        DB::table('Campus')->updateOrInsert(['id' => 1], ['name' => '測試校', 'messaging_channel_token' => 'tok']);
        $student = Student::create(['name' => '寄送測試', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $owed = $this->invoice($student, 3000, 0, 'unpaid');
        StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => 'Uparent3', 'campus_id' => 1,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $disk = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class)->makePartial();
        $disk->shouldReceive('files')->andThrow(new \RuntimeException('disk gone'));
        \Illuminate\Support\Facades\Storage::set('local', $disk);

        $img = fn () => \Illuminate\Http\UploadedFile::fake()->image('slip.jpg', 400, 900);
        $this->post("/api/v1/invoices/{$owed->id}/send-to-parents", ['snapshot' => $this->getJson("/api/v1/invoices/{$owed->id}/slip-data", $headers)->json('send_snapshot'), 'image' => $img()], $headers)->assertStatus(500);

        // Nothing went out, so the retry is not told "just sent".
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->post("/api/v1/invoices/{$owed->id}/send-to-parents", ['snapshot' => $this->getJson("/api/v1/invoices/{$owed->id}/slip-data", $headers)->json('send_snapshot'), 'image' => $img()], $headers)->assertOk();
    }

    public function test_image_over_one_mb_is_refused_and_nothing_is_sent(): void
    {
        $token = $this->directorToken();
        DB::table('Campus')->updateOrInsert(['id' => 1], ['name' => '測試校', 'messaging_channel_token' => 'tok']);
        $student = Student::create(['name' => '寄送測試', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $owed = $this->invoice($student, 3000, 0, 'unpaid');
        StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => 'Uparent4', 'campus_id' => 1,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $big = \Illuminate\Http\UploadedFile::fake()->create('slip.jpg', 1500, 'image/jpeg');

        $this->post("/api/v1/invoices/{$owed->id}/send-to-parents", ['snapshot' => $this->getJson("/api/v1/invoices/{$owed->id}/slip-data", ["Authorization" => "Bearer {$token}"])->json('send_snapshot'), 'image' => $big],
            ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_prune_removes_only_expired_photos_and_survives_a_vanished_file(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $disk->put('swipe-photos/1/old.jpg', 'x');
        $disk->put('swipe-photos/1/new.jpg', 'x');
        touch($disk->path('swipe-photos/1/old.jpg'), now()->subDays(60)->getTimestamp());

        \App\Http\Controllers\SwipeRfidController::prunePhotos('swipe-photos/1');

        $this->assertFalse($disk->exists('swipe-photos/1/old.jpg'));
        $this->assertTrue($disk->exists('swipe-photos/1/new.jpg'));
        \App\Http\Controllers\SwipeRfidController::prunePhotos('swipe-photos/missing'); // empty dir: no error
    }
}
