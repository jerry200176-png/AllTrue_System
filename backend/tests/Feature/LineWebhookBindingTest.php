<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\Student;
use App\Models\StudentLineBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LINE OA「綁定 姓名 手機」must honor parent_phone (§R10), not Phone-only.
 */
class LineWebhookBindingTest extends TestCase
{
    use RefreshDatabase;

    private function postBindingMessage(Campus $campus, string $lineUserId, string $text): \Illuminate\Testing\TestResponse
    {
        $secret = 'bind-test-secret';
        DB::table('Campus')->where('id', $campus->id)->update([
            'messaging_channel_secret' => $secret,
            'messaging_channel_token' => 'bind-test-token',
        ]);

        $body = json_encode([
            'events' => [[
                'type' => 'message',
                'source' => ['userId' => $lineUserId],
                'message' => ['type' => 'text', 'text' => $text],
                'replyToken' => 'reply-token-1',
            ]],
        ]);
        $sig = base64_encode(hash_hmac('sha256', $body, $secret, true));

        return $this->call(
            'POST',
            "/api/v1/line/webhook/{$campus->id}",
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_LINE_SIGNATURE' => $sig,
            ],
            $body
        );
    }

    public function test_copy_paste_padding_does_not_silence_binding_or_change_identity_checks(): void
    {
        Http::fake();
        $campus = Campus::factory()->create();
        $student = Student::factory()->create(['name' => '範例生', 'CampusID' => $campus->id, 'parent_phone' => '0912345678', 'enable' => 1]);
        $this->postBindingMessage($campus, 'U'.str_repeat('a', 32), "\u{200B}　綁定 範例生 0912345678\u{FEFF}")->assertOk();
        $this->assertDatabaseHas('student_line_bindings', ['student_id' => $student->id, 'campus_id' => $campus->id]);
        $this->postBindingMessage($campus, 'U'.str_repeat('b', 32), "\u{200B}綁定 範例生 0912345679　")->assertOk();
        $this->postBindingMessage($campus, 'U'.str_repeat('c', 32), "綁定 範\u{200B}例生 0912345678")->assertOk();
        $this->assertSame(1, StudentLineBinding::where('student_id', $student->id)->count());
        $this->postBindingMessage($campus, 'U'.str_repeat('d', 32), '明天要上課嗎')->assertOk();
        Http::assertSentCount(3);
    }

    public function test_binding_reply_http_failure_is_visible_without_logging_the_message_or_retrying(): void
    {
        Http::fakeSequence()->push(['message' => 'private-response'], 401)->push([], 503)->push([], 429);
        $campus = Campus::factory()->create();
        foreach (['rejected', 'unknown', 'limited'] as $outcome) {
            $this->postBindingMessage($campus, 'U'.str_repeat('e', 32), '綁定 未登記 0912345678')->assertOk();
            $event = DB::table('security_audit_events')->where('event_type', 'line.reply.binding')->latest('id')->first();
            $this->assertSame($outcome, $event?->outcome);
            $this->assertSame($campus->id, $event->campus_id);
            foreach (['private-response', '0912345678', '未登記', 'reply-token-1', 'bind-test-token', str_repeat('e', 32)] as $raw) {
                $this->assertStringNotContainsString($raw, json_encode($event, JSON_UNESCAPED_UNICODE));
            }
        }
        Http::assertSentCount(3);
    }

    public function test_reply_transport_failure_never_posts_twice_or_reverses_a_successful_binding(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new \Illuminate\Http\Client\ConnectionException('timeout');
        });
        $campus = Campus::factory()->create();
        $student = Student::factory()->create(['name' => '範例生', 'CampusID' => $campus->id, 'parent_phone' => '0912345678', 'enable' => 1]);
        $this->postBindingMessage($campus, 'U'.str_repeat('b', 32), '綁定 範例生 0912345678')->assertOk();
        $this->assertSame(1, $calls);
        $this->assertDatabaseHas('student_line_bindings', ['student_id' => $student->id]);
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'line.reply.binding', 'outcome' => 'unknown']);
    }

    public function test_interruption_before_reply_keeps_the_original_error_and_a_campus_only_trace(): void
    {
        Http::fake();
        $campus = Campus::factory()->create();
        $this->withoutExceptionHandling();
        $changed = false;
        DB::listen(function ($query) use (&$changed) {
            if (!$changed && str_contains($query->sql, 'TRIM(name)')) {
                $changed = true;
                throw new \RuntimeException('simulated interruption');
            }
        });
        try {
            $this->postBindingMessage($campus, 'U'.str_repeat('k', 32), '綁定 測試生 0912345678');
            $this->fail('expected original interruption');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated interruption', $e->getMessage());
        }
        Http::assertNothingSent();
        $this->assertDatabaseHas('security_audit_events', ['campus_id' => $campus->id, 'event_type' => 'line.reply.binding', 'outcome' => 'interrupted']);
    }

    public function test_binding_by_name_and_phone_succeeds_with_parent_phone_only(): void
    {
        Http::fake([
            'https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200),
        ]);

        $campus = Campus::factory()->create();
        $lineUserId = 'U' . str_repeat('a', 32);
        $student = Student::create([
            'name' => '綁定測試生',
            'CampusID' => $campus->id,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
            'Phone' => '',
            'parent_phone' => '0912345678',
        ]);

        $res = $this->postBindingMessage($campus, $lineUserId, '綁定 綁定測試生 0912345678');
        $res->assertOk();

        $this->assertTrue(
            StudentLineBinding::where('student_id', $student->id)
                ->where('line_user_id', $lineUserId)
                ->whereNotNull('verified_at')
                ->where('verification_method', 'contact_phone')
                ->exists(),
            'Binding row should be created when parent_phone matches'
        );
    }

    public function test_transferred_student_rebind_moves_stale_binding_to_new_campus(): void
    {
        // 轉校：舊的已驗證綁定還掛舊分校 → 在新分校重新驗證要更新成新分校（不能回「已綁定」不動）。
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $old = Campus::factory()->create();
        $new = Campus::factory()->create();
        $lineUserId = 'U' . str_repeat('b', 32);
        $student = Student::create([
            'name' => '轉校測試生', 'CampusID' => $new->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(),
            'Notify_Token' => '', 'Phone' => '', 'parent_phone' => '0912345678',
        ]);
        StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => $lineUserId, 'campus_id' => $old->id,
            'bound_at' => now()->subYear(), 'verified_at' => now()->subYear(), 'verification_method' => 'contact_phone',
        ]);

        $this->postBindingMessage($new, $lineUserId, '綁定 轉校測試生 0912345678')->assertOk();

        $rows = StudentLineBinding::where('student_id', $student->id)->where('line_user_id', $lineUserId)->get();
        $this->assertCount(1, $rows, 'existing row is updated, not duplicated');
        $this->assertSame((int) $new->id, (int) $rows->first()->campus_id);
        $this->assertTrue($rows->first()->verified_at->isToday());
    }

    public function test_binding_by_name_and_phone_fails_when_only_legacy_phone_differs(): void
    {
        Http::fake([
            'https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200),
        ]);

        $campus = Campus::factory()->create();
        $lineUserId = 'U' . str_repeat('b', 32);
        Student::create([
            'name' => '舊手機生',
            'CampusID' => $campus->id,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
            'Phone' => '0999888777',
            'parent_phone' => '0911222333',
        ]);

        $res = $this->postBindingMessage($campus, $lineUserId, '綁定 舊手機生 0999888777');
        $res->assertOk();

        $this->assertFalse(
            StudentLineBinding::where('line_user_id', $lineUserId)->exists(),
            'Legacy Phone must not match when parent_phone is set to a different number'
        );
    }

    /** #5572 sibling: a 4-byte character in the name answers not-found and never binds the student named by the remainder. */
    public function test_binding_by_a_name_with_a_four_byte_character_binds_no_one(): void
    {
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $campus = Campus::factory()->create();
        $lineUserId = 'U' . str_repeat('c', 32);
        Student::create(['name' => '王小', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
            'Phone' => '0911222333', 'parent_phone' => '0911222333']);

        $this->postBindingMessage($campus, $lineUserId, '綁定 王小𠮷 0911222333')->assertOk();

        $this->assertFalse(StudentLineBinding::where('line_user_id', $lineUserId)->exists());
    }

    public function test_binding_by_name_without_phone_is_rejected(): void
    {
        Http::fake([
            'https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200),
        ]);

        $campus = Campus::factory()->create();
        $lineUserId = 'U' . str_repeat('c', 32);
        Student::create([
            'name' => '不可裸綁學生',
            'CampusID' => $campus->id,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
            'parent_phone' => '0912345678',
        ]);

        $this->postBindingMessage($campus, $lineUserId, '綁定 不可裸綁學生')
            ->assertOk();

        $this->assertFalse(StudentLineBinding::where('line_user_id', $lineUserId)->exists());
    }

    public function test_binding_by_student_id_without_phone_is_rejected(): void
    {
        Http::fake([
            'https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200),
        ]);

        $campus = Campus::factory()->create();
        $lineUserId = 'U' . str_repeat('d', 32);
        $student = Student::create([
            'name' => '不可裸綁編號',
            'CampusID' => $campus->id,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
            'parent_phone' => '0912345678',
        ]);

        $this->postBindingMessage($campus, $lineUserId, '綁定 ' . $student->id)
            ->assertOk();

        $this->assertFalse(StudentLineBinding::where('line_user_id', $lineUserId)->exists());
    }

    // ── 錯誤回饋強化（W31 P2-3）：各類失敗場景須回覆明確中文提示 ────────

    private function assertReplyText(string $expected): void
    {
        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.line.me/v2/bot/message/reply')
            && ($req->data()['messages'][0]['text'] ?? null) === $expected);
    }

    /** 比對失敗一律同一句：說明要檢查什麼、找誰，且不洩漏學生是否存在（no enumeration）。 */
    private function assertMismatchReply(Campus $campus, string $example): void
    {
        $this->assertReplyText(
            "在 {$campus->name} 找不到相符的資料，請檢查：\n"
            . "1. 學生姓名（或學生代號）要和報名時登記的一致\n"
            . "2. 手機要填報名時留給分校的「家長手機」，只輸入數字\n"
            . "範例：{$example}\n\n"
            . "為保護學生資料，系統不會說明是哪一項不符。若確認無誤仍無法綁定，可能是分校尚未登記或需要更新資料，請洽 {$campus->name} 主任協助。"
        );
    }

    public function test_failure_replies_do_not_reveal_whether_student_exists(): void
    {
        $captured = [];
        Http::fake(function ($req) use (&$captured) {
            $captured[] = $req->data()['messages'][0]['text'] ?? '';
            return Http::response(['ok' => true], 200);
        });
        $campus = Campus::factory()->create();
        $other = Campus::factory()->create();
        Student::create(['name' => '存在生', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'parent_phone' => '0911222333']);
        Student::create(['name' => '他校生', 'CampusID' => $other->id, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'parent_phone' => '0912345678']);

        foreach (['綁定 存在生 0912345678', '綁定 查無此人 0912345678', '綁定 他校生 0912345678'] as $i => $text) {
            $this->postBindingMessage($campus, 'U' . str_repeat((string) $i, 32), $text)->assertOk();
        }

        $this->assertCount(3, $captured);
        $this->assertCount(1, array_unique($captured), 'existing / unknown / other-campus student must get the identical reply');
        $this->assertStringNotContainsString('存在生', $captured[0]);
        $this->assertStringNotContainsString('他校生', $captured[0]);
        $this->assertStringContainsString($campus->name, $captured[0]);
    }

    public function test_bad_phone_replies_are_identical_for_existing_and_missing_student_id_and_name(): void
    {
        $captured = [];
        Http::fake(function ($req) use (&$captured) {
            $captured[] = $req->data()['messages'][0]['text'] ?? '';
            return Http::response(['ok' => true], 200);
        });
        $campus = Campus::factory()->create();
        $student = Student::create(['name' => '存在生', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'parent_phone' => '0911222333']);

        // Same bad phone (no digits): an existing and a non-existing student must be indistinguishable.
        $this->postBindingMessage($campus, 'U' . str_repeat('1', 32), "綁定 {$student->id} +++")->assertOk();
        $this->postBindingMessage($campus, 'U' . str_repeat('2', 32), '綁定 ' . ($student->id + 99999) . ' +++')->assertOk();
        $this->postBindingMessage($campus, 'U' . str_repeat('3', 32), '綁定 存在生 +++')->assertOk();
        $this->postBindingMessage($campus, 'U' . str_repeat('4', 32), '綁定 查無此人 +++')->assertOk();

        $this->assertCount(4, $captured);
        $this->assertSame($captured[0], $captured[1], 'existing vs missing student ID must get the same reply');
        $this->assertSame($captured[2], $captured[3], 'existing vs missing name must get the same reply');
        $this->assertStringContainsString('請照這個格式輸入', $captured[0]);
        $this->assertStringContainsString('請照這個格式輸入', $captured[2]);
    }

    public function test_failure_by_name_student_not_found_replies_uniform_hint(): void
    {
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $campus = Campus::factory()->create();

        $this->postBindingMessage($campus, 'U' . str_repeat('n', 32), '綁定 查無此人 0912345678')->assertOk();

        $this->assertMismatchReply($campus, '綁定 王小明 0912345678');
        $this->assertFalse(StudentLineBinding::where('line_user_id', 'U' . str_repeat('n', 32))->exists());
    }

    public function test_failure_by_name_phone_mismatch_replies_uniform_hint(): void
    {
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $campus = Campus::factory()->create();
        Student::create([
            'name' => '電話不符生', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'parent_phone' => '0911222333',
        ]);

        $this->postBindingMessage($campus, 'U' . str_repeat('p', 32), '綁定 電話不符生 0912345678')->assertOk();

        $this->assertMismatchReply($campus, '綁定 王小明 0912345678');
        $this->assertFalse(StudentLineBinding::where('line_user_id', 'U' . str_repeat('p', 32))->exists());
    }

    public function test_failure_by_name_invalid_format_replies_format_example(): void
    {
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $campus = Campus::factory()->create();

        // 手機號碼全為非數字 → INVALID_INPUT
        $this->postBindingMessage($campus, 'U' . str_repeat('f', 32), '綁定 王小明 +++')->assertOk();

        $this->assertReplyText('還差一點，請照這個格式輸入「綁定 學生姓名 手機號碼」，例如：綁定 王小明 0912345678。');
    }

    public function test_failure_by_name_cross_campus_student_replies_uniform_hint(): void
    {
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $campusA = Campus::factory()->create();
        $campusB = Campus::factory()->create();
        Student::create([
            'name' => '跨校生', 'CampusID' => $campusB->id, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'parent_phone' => '0912345678',
        ]);

        $this->postBindingMessage($campusA, 'U' . str_repeat('c', 32), '綁定 跨校生 0912345678')->assertOk();

        $this->assertMismatchReply($campusA, '綁定 王小明 0912345678');
        $this->assertFalse(StudentLineBinding::where('line_user_id', 'U' . str_repeat('c', 32))->exists());
    }

    public function test_failure_by_id_student_not_found_replies_uniform_hint(): void
    {
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $campus = Campus::factory()->create();

        $this->postBindingMessage($campus, 'U' . str_repeat('i', 32), '綁定 99999999 0912345678')->assertOk();

        $this->assertMismatchReply($campus, '綁定 1234 0912345678');
    }

    public function test_failure_by_id_phone_mismatch_replies_uniform_hint(): void
    {
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $campus = Campus::factory()->create();
        $student = Student::create([
            'name' => '代號電話不符', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'parent_phone' => '0911222333',
        ]);

        $this->postBindingMessage($campus, 'U' . str_repeat('j', 32), "綁定 {$student->id} 0912345678")->assertOk();

        $this->assertMismatchReply($campus, '綁定 1234 0912345678');
        $this->assertFalse(StudentLineBinding::where('line_user_id', 'U' . str_repeat('j', 32))->exists());
    }

    public function test_failure_by_id_cross_campus_student_replies_uniform_hint(): void
    {
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $campusA = Campus::factory()->create();
        $campusB = Campus::factory()->create();
        $student = Student::create([
            'name' => '代號跨校生', 'CampusID' => $campusB->id, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'parent_phone' => '0912345678',
        ]);

        $this->postBindingMessage($campusA, 'U' . str_repeat('k', 32), "綁定 {$student->id} 0912345678")->assertOk();

        $this->assertMismatchReply($campusA, '綁定 1234 0912345678');
        $this->assertFalse(StudentLineBinding::where('line_user_id', 'U' . str_repeat('k', 32))->exists());
    }

    public function test_failure_by_id_invalid_format_replies_format_example(): void
    {
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $campus = Campus::factory()->create();
        $student = Student::create([
            'name' => '代號格式錯', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'parent_phone' => '0912345678',
        ]);

        $this->postBindingMessage($campus, 'U' . str_repeat('m', 32), "綁定 {$student->id} +++")->assertOk();

        $this->assertReplyText("還差一點，請照這個格式輸入「綁定 學生代號 手機號碼」，例如：綁定 1234 0912345678。");
    }

    public function test_failure_by_name_missing_stored_phone_replies_uniform_hint(): void
    {
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $campus = Campus::factory()->create();
        Student::create([
            'name' => '無手機生', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'Phone' => '', 'parent_phone' => '',
        ]);

        $this->postBindingMessage($campus, 'U' . str_repeat('z', 32), '綁定 無手機生 0912345678')->assertOk();

        $this->assertMismatchReply($campus, '綁定 王小明 0912345678');
        $this->assertFalse(StudentLineBinding::where('line_user_id', 'U' . str_repeat('z', 32))->exists());
    }
}
