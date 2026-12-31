<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\Guardian;
use App\Models\ParentSession;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Services\ParentBinding\GuardianSyncService;
use App\Services\ParentBinding\VerifiedTelegramRecipients;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TelegramWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);
    }

    private function postWebhook(string $code, array $payload)
    {
        return $this->call(
            'POST',
            "/api/v1/telegram/webhook/{$code}",
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => self::WEBHOOK_SECRET,
            ],
            json_encode($payload)
        );
    }

    private function campusWithTelegram(array $overrides = []): Campus
    {
        return Campus::factory()->create(array_merge([
            'TelegramToken' => 'telegram-token',
            'TelegramWebhookSecret' => self::WEBHOOK_SECRET,
        ], $overrides));
    }

    private function makeStudent(int $campusId, string $name, array $overrides = []): Student
    {
        return Student::create(array_merge([
            'name' => $name,
            'CampusID' => $campusId,
            'ClassID' => 1,
            'enable' => 1,
            'TelegramID' => '',
        ], $overrides));
    }

    private const LINE = 'Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @return array{0: Student, 1: string} student + parent bearer token of a LINE-verified active guardian */
    private function verifiedGuardian(Campus $campus, array $student = [], array $link = []): array
    {
        $s = $this->makeStudent($campus->id, '王小明', $student);
        $g = Guardian::firstOrCreate(['line_user_id' => self::LINE], ['display_name' => '家長', 'phone' => '0912000111', 'phone_normalized' => '0912000111']);
        StudentGuardian::create(array_merge([
            'student_id' => $s->id, 'guardian_id' => $g->id, 'campus_id' => $campus->id, 'role' => 'mother', 'is_primary' => true,
            'status' => StudentGuardian::STATUS_ACTIVE, 'notify_learning_feedback' => true, 'notify_tuition' => true,
        ], $link));
        $token = 'parent-token-' . $s->id;
        $session = new ParentSession(['StudentID' => $s->id, 'TokenHash' => hash('sha256', $token), 'ExpiresAt' => now()->addHour()]);
        $session->line_user_id = self::LINE;
        $session->save();

        return [$s, $token];
    }

    private function issueCode(string $token): ?string
    {
        return $this->postJson('/api/v1/parent/telegram-bind-code', [], ['Authorization' => 'Bearer ' . $token])->json('code');
    }

    private function say(string $campusCode, int $chat, string $text)
    {
        return $this->postWebhook($campusCode, ['message' => [
            'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat, 'is_bot' => false], 'text' => $text,
        ]])->assertOk();
    }

    public function test_name_based_bind_is_refused(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_name']);
        $student = $this->makeStudent($campus->id, '王小明');

        $this->say('tw_name', 123, '王小明');

        $this->assertSame('', $student->fresh()->TelegramID);
        Http::assertSent(fn ($r) => str_contains((string) $r['text'], '綁定碼') && $r['chat_id'] === '123');
    }

    public function test_valid_code_binds_to_next_slot_and_is_single_use(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_ok']);
        [$student, $token] = $this->verifiedGuardian($campus, ['TelegramID' => '111']);
        $code = $this->issueCode($token);
        $this->assertNotEmpty($code);

        $this->say('tw_ok', 222, "/start {$code}");
        $this->assertSame('222', $student->fresh()->TelegramID1);
        Http::assertSent(fn ($r) => $r['text'] === '王小明 綁定成功');

        $this->say('tw_ok', 333, "/start {$code}"); // reuse
        $fresh = $student->fresh();
        $this->assertNull($fresh->TelegramID2);
        Http::assertSent(fn ($r) => $r['chat_id'] === '333' && str_contains((string) $r['text'], '已經不能用了'));
    }

    public function test_expired_code_is_refused(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_exp']);
        [$student, $token] = $this->verifiedGuardian($campus);
        $code = $this->issueCode($token);

        $this->travel(16)->minutes();
        $this->say('tw_exp', 444, "/start {$code}");

        $this->assertSame('', $student->fresh()->TelegramID);
    }

    public function test_cross_campus_code_is_refused_and_consumed(): void
    {
        $a = $this->campusWithTelegram(['code' => 'tw_a']);
        $b = $this->campusWithTelegram(['code' => 'tw_b']);
        [$student, $token] = $this->verifiedGuardian($a);
        $code = $this->issueCode($token);

        $this->say('tw_b', 555, "/start {$code}");
        $this->say('tw_a', 555, "/start {$code}");

        $this->assertSame('', $student->fresh()->TelegramID);
    }

    public function test_code_is_dead_after_the_guardian_link_is_revoked(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_rev']);
        [$student, $token] = $this->verifiedGuardian($campus);
        $code = $this->issueCode($token);
        StudentGuardian::query()->update(['status' => StudentGuardian::STATUS_REVOKED]);

        $this->say('tw_rev', 666, "/start {$code}");

        $this->assertSame('', $student->fresh()->TelegramID);
    }

    public function test_concurrent_second_redeem_sees_the_code_consumed(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_race']);
        [$student, $token] = $this->verifiedGuardian($campus);
        $code = $this->issueCode($token);
        $svc = app(\App\Services\ParentBinding\TelegramBindCodeService::class);

        $this->assertSame($student->id, $svc->redeem($code, $campus->id)?->id);
        $this->assertNull($svc->redeem($code, $campus->id));
    }

    public function test_code_is_dead_after_the_guardian_on_the_link_is_replaced(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_swap']);
        [$student, $token] = $this->verifiedGuardian($campus);
        $code = $this->issueCode($token);
        $other = Guardian::create(['display_name' => '新監護人', 'phone' => '0912000222', 'phone_normalized' => '0912000222']);
        StudentGuardian::query()->update(['guardian_id' => $other->id]);

        $this->say('tw_swap', 777, "/start {$code}");

        $this->assertSame('', $student->fresh()->TelegramID);
    }

    public function test_code_is_not_issued_without_a_verified_guardian_link(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_noissue']);
        [, $token] = $this->verifiedGuardian($campus, [], ['status' => StudentGuardian::STATUS_SUSPENDED]);

        $this->postJson('/api/v1/parent/telegram-bind-code', [], ['Authorization' => 'Bearer ' . $token])->assertStatus(403);
        $this->postJson('/api/v1/parent/telegram-bind-code', [], ['Authorization' => 'Bearer nope'])->assertStatus(401);
    }

    public function test_dashboard_exposes_only_a_boolean_when_telegram_is_configured(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_flag']);
        [, $token] = $this->verifiedGuardian($campus);

        $res = $this->getJson('/api/v1/parent/dashboard', ['Authorization' => 'Bearer ' . $token])->assertOk();
        $this->assertTrue($res->json('student.telegram_bind_available'));
        $this->assertStringNotContainsString('telegram-token', $res->getContent());

        Campus::whereKey($campus->id)->update(['TelegramToken' => '']);
        $this->assertFalse($this->getJson('/api/v1/parent/dashboard', ['Authorization' => 'Bearer ' . $token])->json('student.telegram_bind_available'));
    }

    public function test_bind_attempts_are_rate_limited_per_chat(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_rate']);
        $this->makeStudent($campus->id, '限流生');

        foreach (range(1, 11) as $_) {
            $this->say('tw_rate', 900, '/start abcdef1234');
        }

        Http::assertSent(fn ($r) => str_contains((string) $r['text'], '嘗試次數過多'));
    }

    public function test_refuses_when_all_telegram_slots_are_full(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_full_slots']);
        [$student, $token] = $this->verifiedGuardian($campus, ['TelegramID' => '111', 'TelegramID1' => '222', 'TelegramID2' => '333']);
        $code = $this->issueCode($token);

        $this->say('tw_full_slots', 444, "/start {$code}");

        $this->assertSame('333', $student->fresh()->TelegramID2);
        Http::assertSent(fn ($r) => $r['chat_id'] === '444' && $r['text'] === '王小明 的通知名額已滿（最多三個 Telegram），請洽櫃台。');
    }

    /** #5012: read-only guardian links may bind outbound Telegram notifications; pending links are refused. */
    public function test_read_only_guardian_link_may_bind_telegram_notifications_while_pending_is_refused(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_ro']);
        [$student, $roToken] = $this->verifiedGuardian($campus, [], ['status' => StudentGuardian::STATUS_READ_ONLY]);

        $code = $this->issueCode($roToken);
        $this->say('tw_ro', 888, "/start {$code}");
        $this->assertSame('888', $student->fresh()->TelegramID);
        $this->assertSame(['888'], array_column($this->recipients($student), 'chat_id'));

        [, $pendingToken] = $this->verifiedGuardian($campus, ['name' => '待審生'], ['status' => StudentGuardian::STATUS_PENDING]);
        $this->postJson('/api/v1/parent/telegram-bind-code', [], ['Authorization' => 'Bearer ' . $pendingToken])->assertStatus(403);
    }

    private function recipients(Student $student): array
    {
        return app(VerifiedTelegramRecipients::class)->forStudent($student->id, $student->CampusID);
    }

    public function test_full_legacy_slots_are_not_proof_but_reverification_targets_only_that_guardian_and_slot(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_again']);
        [$student, $token] = $this->verifiedGuardian($campus, [
            'TelegramID' => '111', 'TelegramID1' => '61234567890', 'TelegramID2' => '333',
        ]);
        $link = StudentGuardian::where('student_id', $student->id)->sole();
        $other = Guardian::create(['line_user_id' => 'U' . str_repeat('b', 32)]);
        StudentGuardian::create(['student_id' => $student->id, 'campus_id' => $campus->id, 'guardian_id' => $other->id]);
        $this->assertSame([], $this->recipients($student));

        $this->say('tw_again', 61234567890, '/start ' . $this->issueCode($token));
        $this->assertSame($student->only(VerifiedTelegramRecipients::SLOTS), $student->fresh()->only(VerifiedTelegramRecipients::SLOTS));
        $this->assertSame([[
            'chat_id' => '61234567890', 'line_user_id' => self::LINE, 'guardian_id' => (int) $link->guardian_id, 'link_id' => $link->id,
        ]], $this->recipients($student));
        Http::assertSent(fn ($r) => str_contains($r['text'], '重新驗證'));
        $proof = DB::table('student_telegram_binding_proofs')->where('student_id', $student->id)->sole();
        $this->assertSame(1, (int) $proof->slot);
        $this->assertNotNull($proof->verified_at);
        $this->assertStringNotContainsString('61234567890', json_encode($proof));
        $this->assertStringNotContainsString(self::LINE, json_encode($proof));

        $otherStudent = $this->makeStudent($campus->id, '同校另一生', ['TelegramID1' => '61234567890']);
        $this->assertSame([], $this->recipients($otherStudent));
        $otherCampus = $this->campusWithTelegram();
        $this->assertSame([], app(VerifiedTelegramRecipients::class)->forStudent($student->id, $otherCampus->id));
        $student->update(['TelegramID1' => '555', 'TelegramID2' => '61234567890']);
        $this->assertSame([], $this->recipients($student));
    }

    public function test_telegram_proof_rechecks_student_guardian_and_current_line_binding_before_delivery(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_check']);
        [$student, $token] = $this->verifiedGuardian($campus);
        $link = StudentGuardian::where('student_id', $student->id)->sole();
        $binding = StudentLineBinding::create([
            'student_id' => $student->id, 'campus_id' => $campus->id, 'verified_at' => now(), 'line_user_id' => self::LINE,
        ]);
        $link->update(['student_line_binding_id' => $binding->id]);
        $this->say('tw_check', 711, '/start ' . $this->issueCode($token));
        $this->assertCount(1, $this->recipients($student));

        foreach ([
            ['status' => 'revoked'], ['status' => 'pending'], ['status' => 'suspended'], ['revoked_at' => now()],
            ['campus_id' => $campus->id + 1], ['campus_id' => null], ['notify_tuition' => false],
            ['student_line_binding_id' => null], ['student_line_binding_id' => $binding->id + 1],
        ] as $changes) {
            $before = $link->only(array_keys($changes));
            $link->update($changes);
            $this->assertSame([], $this->recipients($student), json_encode($changes));
            $link->update($before);
        }
        $this->assertCount(1, $this->recipients($student));
        $student->update(['enable' => 0]);
        $this->assertSame([], $this->recipients($student));
        $student->update(['enable' => 1]);
        $link->guardian->update(['line_user_id' => 'U' . str_repeat('c', 32)]);
        $this->assertSame([], $this->recipients($student));
        $link->guardian->update(['line_user_id' => self::LINE]);
        $binding->update(['verified_at' => null]);
        $this->assertSame([], $this->recipients($student));
    }

    public function test_group_or_unconfirmed_sender_cannot_bind_or_reuse_the_disclosed_code(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_group']);
        [$student, $token] = $this->verifiedGuardian($campus);
        foreach ([['group', -123, 123], ['supergroup', 123, 123], ['private', 123, 456], [null, 123, 123], ['private', -666, -666]] as [$type, $chat, $sender]) {
            $code = $this->issueCode($token);
            $this->postWebhook('tw_group', ['message' => [
                'chat' => ['id' => $chat, 'type' => $type], 'from' => ['id' => $sender], 'text' => "/start {$code}",
            ]])->assertOk();
            $this->say('tw_group', 123, "/start {$code}");
        }

        $this->assertSame('', $student->fresh()->TelegramID);
        $this->assertSame([], $this->recipients($student));
        Http::assertNotSent(fn ($r) => str_contains($r['text'], $student->name));
    }

    public function test_outstanding_codes_fail_on_contact_change_or_notification_opt_out_and_expired_sessions(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_switch']);
        [$student, $token] = $this->verifiedGuardian($campus);
        $link = StudentGuardian::where('student_id', $student->id)->sole();
        $code = $this->issueCode($token);
        $link->guardian->update(['line_user_id' => 'U' . str_repeat('d', 32)]);
        $this->say('tw_switch', 531, "/start {$code}");
        $link->guardian->update(['line_user_id' => self::LINE]);
        $code = $this->issueCode($token);
        $link->update(['notify_tuition' => false]);
        $this->say('tw_switch', 532, "/start {$code}");
        $this->assertNull($this->issueCode($token));
        $link->update(['notify_tuition' => true]);
        $code = $this->issueCode($token);
        ParentSession::where('StudentID', $student->id)->update(['ExpiresAt' => now()]);
        $this->say('tw_switch', 533, "/start {$code}");
        $this->assertSame('', $student->fresh()->TelegramID);
        $this->assertSame([], $this->recipients($student));
    }

    public function test_reactivated_relationship_does_not_resurrect_previously_verified_chats(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_return']);
        [$student, $token] = $this->verifiedGuardian($campus);
        $link = StudentGuardian::where('student_id', $student->id)->sole();
        $this->say('tw_return', 111, '/start ' . $this->issueCode($token));
        $this->say('tw_return', 222, '/start ' . $this->issueCode($token));
        $this->assertSame(['111', '222'], array_column($this->recipients($student), 'chat_id'));
        app(GuardianSyncService::class)->revoke($link);
        $link->update(['status' => 'active', 'revoked_at' => null]);
        $this->assertSame([], $this->recipients($student));
        $this->assertSame('111', $student->fresh()->TelegramID);
    }

    public function test_pre_migration_binding_still_works_but_never_authorizes_tuition_delivery(): void
    {
        $campus = $this->campusWithTelegram(['code' => 'tw_legacy']);
        [$student, $token] = $this->verifiedGuardian($campus);
        $code = $this->issueCode($token);
        Schema::partialMock()->shouldReceive('hasTable')->with('student_telegram_binding_proofs')->andReturn(false);
        $this->say('tw_legacy', 450, "/start {$code}");
        $this->assertSame('450', $student->fresh()->TelegramID);
        $this->assertSame([], $this->recipients($student));
    }
}
