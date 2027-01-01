<?php

namespace Tests\Feature;

use App\Models\{Campus, Guardian, ParentSession, Student, StudentGuardian, StudentLineBinding};
use App\Services\Billing\TelegramBillingRoute;
use App\Services\Line\LinePush;
use App\Services\ParentBinding\TelegramBindCodeService;
use App\Support\LineNotifySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Http};
use Tests\TestCase;

final class TelegramBillingRouteTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 'Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OTHER = 'Ubbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const BILL = [['type' => 'text', 'text' => '待繳金額 NT$ 600']];
    private Campus $campus;
    private Student $student;
    private ParentSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->campus = Campus::factory()->create(['TelegramToken' => 'stub-tg', 'messaging_channel_token' => 'stub-line']);
        config(['feature_flags.values.FEATURE_BILLING_TELEGRAM_CAMPUS_' . $this->campus->id => true]);
        $this->student = Student::create(['CampusID' => $this->campus->id, 'name' => '合成學生', 'ClassID' => 1, 'enable' => 1, 'TelegramID' => '781']);
        $owner = Guardian::create(['line_user_id' => self::OWNER]);
        StudentGuardian::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id,
            'guardian_id' => $owner->id, 'student_line_binding_id' => $this->line(self::OWNER)->id]);
        $this->session = ParentSession::create(['StudentID' => $this->student->id, 'line_user_id' => self::OWNER,
            'TokenHash' => hash('sha256', 'test-guardian'), 'ExpiresAt' => now()->addHour()]);
    }

    private function line(string $id): StudentLineBinding
    {
        return StudentLineBinding::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id,
            'line_user_id' => $id, 'bound_at' => now(), 'verified_at' => now()]);
    }

    private function route(): ?TelegramBillingRoute
    {
        return app('billing.telegram')($this->student->id, $this->campus->id);
    }

    private function bind(string $chat = '781'): TelegramBillingRoute
    {
        $codes = app(TelegramBindCodeService::class);
        $codes->redeemAndBind($codes->issueForSession($this->session)['code'], $this->campus->id, $chat);
        return $this->route();
    }

    public function test_telegram_requires_an_explicit_campus_opt_in_even_for_a_verified_parent(): void
    {
        Http::fake();
        $route = $this->bind();
        $id = $this->campus->id;
        $flag = 'feature_flags.values.FEATURE_BILLING_TELEGRAM_CAMPUS_';
        config(['feature_flags.values' => []]);
        $this->assertNull($this->route());
        config(['feature_flags.values.FEATURE_BILLING_TELEGRAM' => true, $flag . ($id + 1) => true]);
        $this->assertNull($this->route());
        config([$flag . $id => true]);
        $this->assertSame(['telegram' => 1, 'line' => 0], $this->route()->channels);
        config([$flag . $id => false]);
        $this->assertNull($this->route());
        $this->assertSame(0, $route->deliver('receipt_manual', self::BILL)['attempted']);
        Http::assertNothingSent();
    }

    public function test_manual_billing_switch_overrides_legacy_opt_in_and_invalidates_previews_without_sending(): void
    {
        Http::fake();
        $id = $this->campus->id;
        $previous = $this->bind();
        LineNotifySettings::set($id, ['billing_telegram' => false, 'swipe_telegram' => true]);
        $this->assertNull($this->route());
        $this->assertSame(0, $previous->deliver('receipt_manual', self::BILL)['attempted']);
        config(['feature_flags.values' => []]);
        LineNotifySettings::set($id + 1, ['billing_telegram' => true]);
        $this->assertNull($this->route());
        LineNotifySettings::set($id, ['billing_telegram' => true, 'swipe_telegram' => false]);
        $manual = $this->route();
        $this->assertSame(['telegram' => 1, 'line' => 0], $manual->channels);
        LineNotifySettings::set($id, ['billing_telegram' => false]);
        $this->assertSame(0, $manual->deliver('receipt_manual', self::BILL)['attempted']);
        Http::assertNothingSent();
    }

    public function test_an_opt_out_cannot_fall_back_to_line_when_the_last_telegram_recipient_disappears(): void
    {
        Http::fake();
        $before = $this->bind();
        $link = StudentGuardian::where('student_id', $this->student->id)->sole();
        $link->update(['notify_tuition' => false]);
        $this->assertSame(0, $before->deliver('receipt_manual', self::BILL)['attempted']);
        $this->assertSame('no_eligible_billing_parent', $this->route()?->block['code']);
        $this->assertSame(0, $this->route()->total);
        config(['feature_flags.values' => []]);
        $this->assertSame('no_eligible_billing_parent', $this->route()?->block['code']);
        $this->line(self::OTHER);
        $route = $this->route();
        $this->assertSame(['telegram' => 0, 'line' => 1], $route->channels);
        $this->assertSame(1, $route->deliver('receipt_manual', self::BILL)['sent']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->url() === LinePush::ENDPOINT && $r['to'] === self::OTHER);
    }

    public function test_verified_parent_uses_only_telegram_and_the_other_parent_keeps_line(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true]), LinePush::ENDPOINT => Http::response([])]);
        $this->assertNull($this->route()); // Historical chat only.
        $this->line(self::OTHER);
        $this->line('U' . str_repeat('c', 32))->update(['campus_id' => $this->campus->id + 1]);
        $this->line('U' . str_repeat('d', 32))->update(['verified_at' => null]);
        $blocked = $this->line('U' . str_repeat('e', 32));
        StudentGuardian::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'notify_tuition' => false,
            'guardian_id' => Guardian::create(['line_user_id' => $blocked->line_user_id])->id]);
        $this->bind();
        $route = $this->bind('782');
        $this->assertSame(['telegram' => 1, 'line' => 1], $route->channels);
        $this->assertSame($route->digest, $this->route()->digest);
        $this->assertNull(app('billing.telegram')($this->student->id, $this->campus->id + 1));
        $messages = [
            ['type' => 'flex', 'altText' => '預覽', 'contents' => ['type' => 'bubble', 'body' => ['contents' => [
                ['type' => 'text', 'text' => '電子收據 R-123'], ['type' => 'separator'],
                ['type' => 'text', 'text' => '第1堂 2026/11/10 09:10–10:30'],
            ]]]],
            ['type' => 'text', 'text' => '第13堂 2027/02/02 18:00–19:30'],
        ];
        $this->assertSame(['sent' => 2, 'total' => 2, 'attempted' => 2, 'uncertain' => false],
            $route->deliver('payment_receipt_manual', $messages));
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->url() === 'https://api.telegram.org/botstub-tg/sendMessage'
            && $r['chat_id'] === '781' && $r['text'] === "電子收據 R-123\n第1堂 2026/11/10 09:10–10:30\n第13堂 2027/02/02 18:00–19:30");
        Http::assertSent(fn ($r) => $r->url() === LinePush::ENDPOINT && $r['to'] === self::OTHER && $r['messages'] === $messages);
        $logs = DB::table('security_audit_events')->where('event_type', 'notification.delivery')->get();
        $this->assertCount(2, $logs);
        foreach ([self::OWNER, self::OTHER, 'stub-tg', 'R-123'] as $private) {
            $this->assertStringNotContainsString($private, json_encode([$logs, $route]));
        }
    }

    public function test_rebinding_or_token_changes_invalidate_the_preview_and_missing_selected_tokens_block_all(): void
    {
        Http::fake();
        $before = $this->bind();
        $this->student->refresh()->update(['TelegramID' => '783']);
        $this->assertNull($this->route());
        $after = $this->bind('783');
        $this->assertNotSame($before->digest, $after->digest);
        $this->assertSame(0, $before->deliver('payment_notice_manual', self::BILL)['attempted']);
        Campus::whereKey($this->campus->id)->update(['TelegramToken' => '', 'messaging_channel_token' => '']);
        $this->assertSame('campus_telegram_unavailable', $this->route()->block['code']);
        $this->assertSame(0, $after->deliver('payment_notice_manual', self::BILL)['attempted']);
        Campus::whereKey($this->campus->id)->update(['TelegramToken' => 'new-bot']);
        $this->assertNull($this->route()->block);
        $this->assertSame(0, $after->deliver('payment_notice_manual', self::BILL)['attempted']);
        $this->line(self::OTHER);
        $this->assertSame('campus_line_unavailable', $this->route()->block['code']);
        $this->assertSame(0, $this->route()->deliver('payment_notice_manual', self::BILL)['attempted']);
        Http::assertNothingSent();
    }

    public function test_stops_on_a_changed_document_or_a_recipient_revoked_between_pushes(): void
    {
        $other = $this->line(self::OTHER);
        $route = $this->bind();
        Http::fake(function () use ($other) {
            $other->update(['verified_at' => null]);
            return Http::response(['ok' => true]);
        });
        $this->assertSame(0, $route->deliver('tuition_bill_manual', self::BILL, null, fn () => false)['attempted']);
        $this->assertSame(['sent' => 1, 'total' => 2, 'attempted' => 1, 'uncertain' => false],
            $route->deliver('tuition_bill_manual', self::BILL, null, fn () => true));
        Http::assertSentCount(1);
    }

    public function test_uploads_bytes_without_a_signed_url_and_keeps_long_receipts_in_one_file(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $route = $this->bind();
        $messages = [['type' => 'image', 'originalContentUrl' => 'https://example.org/private-signed-link'], ...self::BILL];
        $this->assertSame(1, $route->deliver('tuition_bill_manual', $messages, UploadedFile::fake()->image('student-private.jpg'))['sent']);
        $long = [['type' => 'text', 'text' => str_repeat('上課時間', 1200) . '最後一堂 19:00–20:30']];
        $this->assertSame(1, $route->deliver('payment_receipt_manual', $long)['sent']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendPhoto') && str_contains($r->body(), 'bill.jpg')
            && !str_contains($r->body(), 'private-signed-link') && !str_contains($r->body(), 'student-private'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendDocument') && str_contains($r->body(), $long[0]['text']));
    }

    public function test_uncertain_telegram_results_are_never_retried_or_rerouted_to_line(): void
    {
        $route = $this->bind();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            return match (++$calls) {
                1 => Http::response(['ok' => false], 503),
                2 => Http::response('', 307, ['Location' => 'https://example.org/other']),
                3 => Http::response(['ok' => false], 400),
                default => throw new ConnectionException('timeout'),
            };
        });
        foreach ([true, true, false, true] as $unknown) {
            $this->assertSame(['sent' => 0, 'total' => 1, 'attempted' => 1, 'uncertain' => $unknown],
                $route->deliver('payment_notice_manual', self::BILL));
        }
        $this->assertSame(4, $calls);
    }
}
