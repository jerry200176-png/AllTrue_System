<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserCampus;
use App\Support\LineNotifySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** GET/PUT /api/v1/line/notify-settings — 主任只改自己分校的 LINE 通知開關。 */
class LineNotifySettingsTest extends TestCase
{
    use RefreshDatabase;

    private Campus $mine;
    private Campus $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mine = Campus::factory()->create();
        $this->other = Campus::factory()->create();
    }

    private function token(string $type, int $campusId): string
    {
        static $n = 0;
        $n++;
        $user = User::create([
            'LoginName' => "line-notify-{$n}@example.com", 'Name' => "U{$n}", 'PSW' => 'secret',
            'type' => $type, 'phone' => '0912345678',
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    public function test_director_sees_defaults_then_turns_off_own_campus_only(): void
    {
        $h = ['Authorization' => 'Bearer ' . $this->token('A', $this->mine->id)];

        $this->getJson('/api/v1/line/notify-settings', $h)->assertOk()
            ->assertJson(['campus_id' => $this->mine->id, 'settings' => LineNotifySettings::DEFAULTS]);

        $off = ['swipe' => false] + LineNotifySettings::DEFAULTS;
        $this->putJson('/api/v1/line/notify-settings', ['settings' => $off], $h)
            ->assertOk()->assertJson(['settings' => $off]);

        $this->assertSame($off, LineNotifySettings::get($this->mine->id));
        $this->assertSame(LineNotifySettings::DEFAULTS, LineNotifySettings::get($this->other->id));
    }

    public function test_telegram_requires_local_setup_and_can_be_disabled_after_setup_is_removed(): void
    {
        $url = '/api/v1/line/notify-settings';
        $h = ['Authorization' => 'Bearer ' . $this->token('A', $this->mine->id)];
        $on = ['settings' => ['swipe_telegram' => true]];
        $this->getJson($url, $h)->assertOk()->assertJsonPath('telegram_ready', false)
            ->assertJsonPath('settings.swipe_telegram', false);
        $this->putJson($url, $on, $h)->assertUnprocessable();
        $this->mine->update(['TelegramToken' => 'fake-bot']);
        $this->putJson($url, $on, $h)->assertUnprocessable();
        $this->mine->update(['TelegramWebhookSecret' => 'fake-hook']);
        $this->getJson($url, $h)->assertJsonPath('telegram_ready', true)->assertDontSee('fake-bot')->assertDontSee('fake-hook');
        $this->putJson($url, ['branch_id' => $this->other->id] + $on, $h)->assertForbidden();
        $this->putJson($url, $on, $h)->assertOk()->assertJsonPath('settings.swipe_telegram', true)
            ->assertJsonPath('settings.swipe', true);
        $this->assertFalse(LineNotifySettings::enabled($this->other->id, 'swipe_telegram'));
        $this->mine->update(['TelegramToken' => null]);
        $this->putJson($url, ['settings' => ['swipe_telegram' => false]], $h)->assertOk()
            ->assertJsonPath('settings.swipe_telegram', false);
    }

    public function test_partial_settings_keep_an_explicit_billing_opt_out_and_unrelated_campus_settings(): void
    {
        $id = (int) $this->mine->id;
        $key = "line_notify.campus.{$id}";
        config(['feature_flags.values.FEATURE_BILLING_TELEGRAM_CAMPUS_' . $id => true]);
        SystemSetting::set($key, '{"other_type":true,"billing_telegram":false}');
        LineNotifySettings::set($id, ['swipe_telegram' => true]);
        LineNotifySettings::set($id, ['swipe' => false]);
        $this->assertSame(['swipe' => false, 'swipe_telegram' => true, 'billing_telegram' => false], LineNotifySettings::get($id));
        $this->assertTrue(json_decode(SystemSetting::get($key), true)['other_type']);
    }

    public function test_billing_opt_in_is_local_manual_and_independent_from_attendance(): void
    {
        Http::fake();
        $url = '/api/v1/line/notify-settings';
        $h = ['Authorization' => 'Bearer ' . $this->token('A', $this->mine->id)];
        $on = ['settings' => ['billing_telegram' => true]];
        $this->getJson($url, $h)->assertOk()->assertJsonPath('settings.billing_telegram', false);
        $this->putJson($url, $on, $h)->assertUnprocessable();
        $this->mine->update(['TelegramToken' => 'fake-bot', 'TelegramWebhookSecret' => 'fake-hook']);
        $this->putJson($url, ['branch_id' => $this->other->id] + $on, $h)->assertForbidden();
        $this->putJson($url, $on, ['Authorization' => 'Bearer ' . $this->token('T', $this->mine->id)])->assertForbidden();
        $this->putJson($url, ['settings' => ['billing_telegram' => 'false']], $h)->assertUnprocessable();
        $this->putJson($url, $on, $h)->assertOk()->assertJsonPath('settings.billing_telegram', true)
            ->assertJsonPath('settings.swipe_telegram', false)->assertJsonPath('settings.swipe', true);
        $this->putJson($url, ['settings' => ['swipe_telegram' => true]], $h)->assertOk()
            ->assertJsonPath('settings.billing_telegram', true);
        $this->assertFalse(LineNotifySettings::enabled($this->other->id, 'billing_telegram'));
        $this->mine->update(['TelegramWebhookSecret' => '']);
        $this->putJson($url, ['settings' => ['billing_telegram' => false]], $h)->assertOk()
            ->assertJsonPath('settings.billing_telegram', false)->assertJsonPath('settings.swipe_telegram', true);
        Http::assertNothingSent();
    }

    public function test_rejects_other_campus_unknown_type_and_teacher(): void
    {
        $director = ['Authorization' => 'Bearer ' . $this->token('A', $this->mine->id)];

        $this->putJson('/api/v1/line/notify-settings', ['branch_id' => $this->other->id, 'settings' => ['swipe' => false]], $director)
            ->assertForbidden();
        $this->getJson("/api/v1/line/notify-settings?branch_id={$this->other->id}", $director)->assertForbidden();
        foreach ([['marketing_blast' => true], ['swipe' => false, 'marketing_blast' => true]] as $settings) {
            $this->putJson('/api/v1/line/notify-settings', ['settings' => $settings], $director)->assertStatus(422);
        }

        $teacher = ['Authorization' => 'Bearer ' . $this->token('T', $this->mine->id)];
        $this->putJson('/api/v1/line/notify-settings', ['settings' => ['swipe' => false]], $teacher)
            ->assertForbidden();

        $this->assertSame(LineNotifySettings::DEFAULTS, LineNotifySettings::get($this->mine->id));
        $this->assertSame(LineNotifySettings::DEFAULTS, LineNotifySettings::get($this->other->id));
    }
}
