<?php

namespace Tests\Feature;

use App\Models\{Campus, Guardian, ParentSession, Student, StudentGuardian, StudentLineBinding, StudentSignIn};
use App\Services\Line\SwipeTelegramDelivery;
use App\Services\ParentBinding\TelegramBindCodeService;
use App\Support\LineNotifySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Http, Storage};
use Tests\TestCase;

final class SwipeTelegramDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const FIRST = 'Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SECOND = 'Ubbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private Campus $campus;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->travelTo(today()->setTime(10, 0));
        $this->campus = Campus::factory()->create([
            'name' => '模擬分校', 'Token' => 'fake-reader', 'TelegramToken' => 'test-bot',
            'TelegramWebhookSecret' => 'fake-hook', 'messaging_channel_token' => 'test-line',
        ]);
        $this->student = Student::create([
            'CampusID' => $this->campus->id, 'name' => '合成學生', 'RFID' => 'TEST-SWIPE', 'ClassID' => 1,
            'enable' => 1, 'TelegramID' => '88776651', 'TelegramID1' => '-123', 'TelegramID2' => '88776652',
        ]);
    }

    private function line(string $id): StudentLineBinding
    {
        return StudentLineBinding::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id,
            'line_user_id' => $id, 'bound_at' => now(), 'verified_at' => now()]);
    }

    private function bind(string $id = self::FIRST, string $chat = '88776651'): StudentGuardian
    {
        $guardian = Guardian::create(['line_user_id' => $id]);
        $link = StudentGuardian::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id,
            'guardian_id' => $guardian->id, 'student_line_binding_id' => $this->line($id)->id]);
        $session = ParentSession::create(['StudentID' => $this->student->id, 'line_user_id' => $id,
            'TokenHash' => hash('sha256', $id), 'ExpiresAt' => now()->addHour()]);
        $codes = app(TelegramBindCodeService::class);
        $this->assertNotNull($codes->redeemAndBind($codes->issueForSession($session)['code'], $this->campus->id, $chat));

        return $link;
    }

    private function swipe()
    {
        return $this->postJson('/api/v1/swipe-rfid', [
            'branch_code' => (string) $this->campus->id, 'rfid' => 'TEST-SWIPE',
        ], ['Authorization' => 'Bearer fake-reader']);
    }

    private function photo()
    {
        return $this->post('/api/v1/swipe-photo', [
            'branch_code' => (string) $this->campus->id, 'rfid' => 'TEST-SWIPE',
            'photo' => UploadedFile::fake()->image('test.jpg', 32, 32),
        ], ['Authorization' => 'Bearer fake-reader', 'Accept' => 'application/json']);
    }

    public function test_only_the_verified_private_chat_gets_arrival_and_departure_and_other_parent_keeps_line(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true]), 'api.line.me/*' => Http::response([])]);
        $this->bind();
        $this->line(self::SECOND);
        LineNotifySettings::set($this->campus->id, ['swipe_telegram' => true]);

        $in = $this->swipe()->assertCreated()->assertJsonPath('student.LineIDs', [self::SECOND]);
        foreach (['test-bot', 'fake-hook', '88776651', '88776652', self::FIRST] as $hidden) {
            $this->assertStringNotContainsString($hidden, $in->getContent());
        }
        Http::assertSentCount(1);
        $this->travel(30)->seconds();
        $this->swipe()->assertOk()->assertJsonPath('action', 'duplicate_ignored')->assertJsonPath('student.LineIDs', [self::SECOND]);
        Http::assertSentCount(1);
        $this->photo()->assertOk()->assertJsonPath('sent', 1);
        Http::assertSent(fn ($r) => $r->url() === 'https://api.line.me/v2/bot/message/push' && $r['to'] === self::SECOND);
        $this->travel(2)->minutes();
        $this->swipe()->assertOk()->assertJsonPath('action', 'sign_out')->assertJsonPath('student.LineIDs', [self::SECOND]);
        Http::assertSentCount(3);
        foreach (['10:00 到班', '10:02 離班'] as $label) {
            Http::assertSent(fn ($r) => $r->url() === 'https://api.telegram.org/bottest-bot/sendMessage'
                && $r['chat_id'] === '88776651' && $r['text'] === "【模擬分校】合成學生 已於 {$label}"
                && $r['protect_content'] === true && !isset($r['parse_mode']));
        }
        $this->assertNull(app('billing.telegram')($this->student->id, $this->campus->id));
    }

    public function test_default_off_and_legacy_slots_and_other_campuses_do_not_enable_telegram(): void
    {
        Http::fake();
        $this->line(self::SECOND);
        LineNotifySettings::set(Campus::factory()->create()->id, ['swipe_telegram' => true]);
        $this->swipe()->assertCreated()->assertJsonPath('student.LineIDs', [self::SECOND]);
        LineNotifySettings::set($this->campus->id, ['swipe_telegram' => true]);
        $this->travel(2)->minutes();
        $this->swipe()->assertOk()->assertJsonPath('student.LineIDs', [self::SECOND]);
        Http::assertNothingSent();
    }

    public function test_disabled_line_and_a_failed_bot_do_not_undo_a_swipe_or_retry(): void
    {
        Http::fake(fn () => throw new ConnectionException('synthetic timeout'));
        $this->bind();
        LineNotifySettings::set($this->campus->id, ['swipe' => false, 'swipe_telegram' => true]);
        $this->photo()->assertOk()->assertJsonPath('sent', 0);
        Http::assertNothingSent();
        $this->swipe()->assertCreated()->assertJsonPath('student.LineIDs', []);
        $this->swipe()->assertOk()->assertJsonPath('action', 'duplicate_ignored');
        $this->assertSame(1, StudentSignIn::count());
        $audit = DB::table('security_audit_events')->where('event_type', 'notification.delivery')->sole();
        $this->assertSame('unknown', $audit->outcome);
        $this->assertSame('telegram_push', json_decode($audit->metadata, true)['method']);
        foreach (['test-bot', '88776651', '合成學生', 'synthetic timeout', self::FIRST] as $hidden) {
            $this->assertStringNotContainsString($hidden, json_encode($audit, JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_recheck_each_guardian_and_do_not_treat_a_provider_rejection_as_delivery(): void
    {
        $this->bind();
        $second = $this->bind(self::SECOND, '88776652');
        LineNotifySettings::set($this->campus->id, ['swipe_telegram' => true]);
        Http::fake(function () use ($second) {
            $second->update(['revoked_at' => now()]);
            return Http::response(['ok' => false]);
        });
        $this->swipe()->assertCreated()->assertJsonPath('student.LineIDs', []);
        Http::assertSentCount(1);
        $this->assertSame('failure', DB::table('security_audit_events')->where('event_type', 'notification.delivery')->sole()->outcome);
    }

    public function test_rollback_discards_notification_and_a_new_swipe_rechecks_proof(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $link = $this->bind();
        LineNotifySettings::set($this->campus->id, ['swipe_telegram' => true]);
        DB::beginTransaction();
        $this->swipe()->assertCreated()->assertJsonPath('student.LineIDs', []);
        Http::assertNothingSent();
        DB::rollBack();
        $this->assertSame(0, StudentSignIn::count());
        $link->update(['revoked_at' => now()]);
        $this->swipe()->assertCreated()->assertJsonPath('student.LineIDs', []);
        Http::assertNothingSent();
    }

    public function test_telegram_needs_an_explicit_opt_in_and_preserves_the_original_channel_if_setup_is_missing(): void
    {
        Http::fake();
        $this->bind();
        $this->swipe()->assertCreated()->assertJsonPath('student.LineIDs', [self::FIRST]);
        $this->travel(2)->minutes();
        LineNotifySettings::set($this->campus->id, ['swipe_telegram' => true]);
        $this->campus->update(['TelegramWebhookSecret' => '']);
        $this->swipe()->assertOk()->assertJsonPath('student.LineIDs', [self::FIRST]);
        Http::assertNothingSent();
    }

    public function test_late_photo_after_switching_off_does_not_charge_line_and_the_next_event_uses_new_setting(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true]), 'api.line.me/*' => Http::response([])]);
        $this->bind();
        LineNotifySettings::set($this->campus->id, ['swipe_telegram' => true]);
        $this->swipe()->assertCreated();
        LineNotifySettings::set($this->campus->id, ['swipe_telegram' => false]);
        $this->photo()->assertOk()->assertJsonPath('sent', 0);
        $this->travel(2)->minutes();
        $this->swipe()->assertOk()->assertJsonPath('student.LineIDs', [self::FIRST]);
        $this->photo()->assertOk()->assertJsonPath('sent', 1);
        Http::assertSentCount(2);
    }

    public function test_only_one_send_per_parent_even_when_two_readers_schedule_the_same_event(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->bind();
        $this->bind(self::SECOND, '88776652');
        LineNotifySettings::set($this->campus->id, ['swipe' => false, 'swipe_telegram' => true]);
        $this->swipe()->assertCreated()->assertJsonPath('student.LineIDs', []);
        Http::assertSentCount(2);
        app(SwipeTelegramDelivery::class)->route($this->student, $this->campus, StudentSignIn::sole(), 'sign_in');
        $this->photo()->assertOk()->assertJsonPath('sent', 0);
        Http::assertSentCount(2);
    }

    public function test_no_private_message_if_the_binding_or_campus_changes_before_termination(): void
    {
        Http::fake();
        $this->bind();
        LineNotifySettings::set($this->campus->id, ['swipe_telegram' => true]);
        $other = Campus::factory()->create();
        $move = fn () => $this->student->update(['CampusID' => $other->id]);
        $this->app->terminating(static function () use (&$move) {
            if ($move) $move();
            $move = null;
        });
        $this->swipe()->assertCreated()->assertJsonPath('student.LineIDs', []);
        Http::assertNothingSent();
        $this->assertSame($other->id, (int) $this->student->fresh()->CampusID);
    }
}
