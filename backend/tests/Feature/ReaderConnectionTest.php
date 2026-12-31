<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\PendingSwipe;
use App\Models\SessionDeductionLedger;
use App\Models\StudentSignIn;
use App\Models\TeacherSignIn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** #6941: test only the reader connection, never simulate a swipe. */
class ReaderConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const HEALTH = '/api/v1/swipe-rfid/health?branch_code=';

    private function staff(string $type = 'S'): string
    {
        $user = User::create(['LoginName' => uniqid().'@test.com', 'Name' => 'Staff',
            'PSW' => 'test', 'type' => $type, 'phone' => random_int(900000000, 999999999)]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return $token;
    }

    public function test_only_new_authenticated_reports_for_this_campus_and_credential_are_visible(): void
    {
        Http::fake();
        $campus = Campus::factory()->create(['Token' => 'test-reader']);
        $other = Campus::factory()->create(['Token' => 'other-reader']);
        $admin = $this->staff();
        $path = "/api/v1/admin/campuses/{$campus->id}/reader-status";
        $ping = self::HEALTH.rawurlencode($campus->code);
        $this->getJson($ping)->assertUnauthorized();
        $this->getJson($path)->assertUnauthorized();
        $this->withToken($this->staff('D'))->getJson($path)->assertForbidden();
        $this->withToken('other-reader')->getJson($ping)->assertUnauthorized();
        $this->withToken('test-reader')->getJson($ping.'&rfid=unused')->assertUnprocessable();
        $this->withToken($admin)->getJson($path)->assertExactJson(['campus_id' => $campus->id, 'heartbeat' => null]);
        $this->withToken('test-reader')->json('HEAD', $ping)->assertOk();
        $this->withToken($admin)->getJson($path)->assertJsonPath('heartbeat', null);
        $health = $this->withToken('test-reader')->getJson($ping)->assertOk();
        $health->assertExactJson(['service' => 'swipe-rfid', 'status' => 'ready']);
        $this->assertStringContainsString('no-store', $health->headers->get('Cache-Control'));
        $status = $this->withToken($admin)->getJson($path)->assertOk();
        $first = $status->json('heartbeat');
        $this->assertIsString($first);
        $status->assertExactJson(['campus_id' => $campus->id, 'heartbeat' => $first]);
        $this->assertStringNotContainsString('test-reader', $status->getContent());
        $this->assertStringContainsString('no-store', $status->headers->get('Cache-Control'));
        $this->getJson("/api/v1/admin/campuses/{$other->id}/reader-status")->assertJsonPath('heartbeat', null);
        $this->withToken('test-reader')->getJson(self::HEALTH.$campus->id)->assertOk();
        $second = $this->withToken($admin)->getJson($path)->assertOk()->json('heartbeat');
        $this->assertIsString($second);
        $this->assertNotSame($first, $second);
        $this->putJson("/api/v1/admin/campuses/{$campus->id}", ['Token' => 'replacement-test'])->assertOk();
        $this->getJson($path)->assertJsonPath('heartbeat', null);
        $this->withToken('test-reader')->getJson($ping)->assertUnauthorized();
        $this->withToken('replacement-test')->getJson($ping)->assertOk();
        $this->travel(2)->minutes();
        $this->withToken($admin)->getJson($path)->assertJsonPath('heartbeat', null);
        $this->assertSame(0, StudentSignIn::count());
        $this->assertSame(0, TeacherSignIn::count());
        $this->assertSame(0, PendingSwipe::count());
        $this->assertSame(0, SessionDeductionLedger::count());
        Http::assertNothingSent();
    }

    public function test_saved_draft_survives_blank_edits_and_is_never_returned(): void
    {
        $draft = bin2hex(random_bytes(32));
        $created = $this->withToken($this->staff())->postJson('/api/v1/admin/campuses', [
            'name' => '讀卡測試分校', 'code' => 'test-reader', 'Token' => $draft,
        ])->assertCreated()->assertJsonPath('has_swipe_token', true)->assertJsonMissingPath('Token');
        $id = $created->json('id');
        $this->putJson("/api/v1/admin/campuses/$id", ['Token' => ''])->assertOk()->assertJsonMissingPath('Token');
        $this->withToken($draft)->getJson(self::HEALTH.'test-reader')->assertOk();
    }
}
