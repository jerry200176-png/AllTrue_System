<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\User;
use App\Models\UserCampus;
use App\Models\UserCapabilityGrant;
use App\Services\Mcp\McpOAuth;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** #6223 four-branch pilot (新店 9, 大安 15, 木柵 16, 興隆 17): campus-scoped director access + instant revocation. */
final class McpFourBranchPilotTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    public function test_default_config_enables_mcp_for_the_four_pilot_campuses(): void
    {
        $this->assertTrue(McpOAuth::enabled());
        $this->assertSame([9, 15, 16, 17], McpOAuth::allowedDirectorCampusIds());
        $this->assertTrue((bool) config('ai_mcp.allow_super_admin'));
    }

    public function test_directors_of_the_four_pilot_campuses_can_connect_and_query_scoped_whoami(): void
    {
        foreach ([9 => '新店分校', 15 => '大安分校', 16 => '木柵分校', 17 => '興隆分校'] as $campusId => $name) {
            $this->ensureCampus($campusId, $name);
            $director = $this->createUser('D', "dir{$campusId}");
            UserCampus::create(['UserID' => $director->id, 'CampusID' => $campusId, 'Admin' => 1, 'Approved' => 1]);

            $tokens = $this->connect($director);
            $whoami = $this->callTool($tokens['access_token'], 'whoami');
            $this->assertSame('director', $whoami['role']);
            $this->assertFalse($whoami['all_campuses']);
            $this->assertSame([$campusId], array_column($whoami['campuses'], 'id'));
        }
    }

    public function test_non_pilot_director_and_pilot_teacher_and_unapproved_director_are_denied(): void
    {
        $this->ensureCampus(15, '大安分校');
        $this->ensureCampus(25, '板橋分校');

        $nonPilotDirector = $this->createUser('D', 'banqiao');
        UserCampus::create(['UserID' => $nonPilotDirector->id, 'CampusID' => 25, 'Admin' => 1, 'Approved' => 1]);

        $pilotTeacher = $this->createUser('T', 'daan_teacher');
        UserCampus::create(['UserID' => $pilotTeacher->id, 'CampusID' => 15, 'Admin' => 0, 'Approved' => 1]);

        $unapprovedDirector = $this->createUser('D', 'unapproved_daan');
        UserCampus::create(['UserID' => $unapprovedDirector->id, 'CampusID' => 15, 'Admin' => 1, 'Approved' => 0]);

        $inactiveDirector = $this->createUser('D', 'inactive_daan', ['status' => 'inactive']);
        UserCampus::create(['UserID' => $inactiveDirector->id, 'CampusID' => 15, 'Admin' => 1, 'Approved' => 1]);

        $mustChangePwDirector = $this->createUser('D', 'pw_daan', ['MustChangePassword' => 1]);
        UserCampus::create(['UserID' => $mustChangePwDirector->id, 'CampusID' => 15, 'Admin' => 1, 'Approved' => 1]);

        [$client, , $challenge] = $this->newClient();

        foreach ([$nonPilotDirector, $pilotTeacher, $unapprovedDirector, $mustChangePwDirector] as $user) {
            $this->assertFalse(McpOAuth::userAllowed($user));
            $this->post('/oauth/authorize', $this->authParams($client, $challenge) + [
                'account' => $user->LoginName, 'password' => 'pw-secret', 'action' => 'allow',
            ])->assertStatus(403)->assertHeaderMissing('Location');
        }
        $this->assertFalse(McpOAuth::userAllowed($inactiveDirector));
    }

    public function test_removing_pilot_campus_or_revoking_director_grant_immediately_blocks_mcp_and_refresh(): void
    {
        $this->ensureCampus(17, '興隆分校');
        $this->ensureCampus(25, '板橋分校');

        $director = $this->createUser('D', 'xinglong');
        UserCampus::create(['UserID' => $director->id, 'CampusID' => 17, 'Admin' => 1, 'Approved' => 1]);
        [$client, $tokens] = $this->connectWithClient($director);

        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($tokens['access_token']))->assertOk();

        // Transfer director out of pilot campus to a non-pilot campus: existing token & refresh fail immediately.
        UserCampus::where('UserID', $director->id)->update(['CampusID' => 25]);
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($tokens['access_token']))->assertForbidden();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $tokens['refresh_token'],
        ], ['Accept' => 'application/json'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // Multi-role teacher with a director grant on pilot campus 17: works while active, stops when revoked.
        $multiRole = $this->createUser('T', 'multi_role');
        UserCampus::create(['UserID' => $multiRole->id, 'CampusID' => 17, 'Admin' => 0, 'Approved' => 1]);
        $grant = UserCapabilityGrant::create([
            'user_id' => $multiRole->id, 'campus_id' => 17, 'capability' => 'director',
        ]);
        $this->assertTrue(McpOAuth::userAllowed($multiRole));
        $multiTokens = $this->connect($multiRole);
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($multiTokens['access_token']))->assertOk();

        $grant->update(['revoked_at' => now()]);
        $this->assertFalse(McpOAuth::userAllowed($multiRole->fresh()));
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($multiTokens['access_token']))->assertForbidden();
    }

    public function test_kill_switches_and_session_revocation_stop_access_immediately(): void
    {
        $this->ensureCampus(16, '木柵分校');
        $director = $this->createUser('D', 'muzha');
        UserCampus::create(['UserID' => $director->id, 'CampusID' => 16, 'Admin' => 1, 'Approved' => 1]);
        $tokens = $this->connect($director);

        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($tokens['access_token']))->assertOk();

        // Campus scope kill-switch: empty list denies immediately.
        config(['ai_mcp.allowed_director_campus_ids' => '']);
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($tokens['access_token']))->assertForbidden();

        // Restore campus scope, then test global kill-switch.
        config(['ai_mcp.allowed_director_campus_ids' => '9,15,16,17', 'ai_mcp.enabled' => false]);
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($tokens['access_token']))->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();

        // Restore global switch, then revoke session directly via auth_tokens.
        config(['ai_mcp.enabled' => true]);
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($tokens['access_token']))->assertOk();
        AuthToken::where('token', $tokens['access_token'])->delete();
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($tokens['access_token']))->assertUnauthorized();
    }

    public function test_super_admin_allowed_when_enabled_and_blocked_when_disabled(): void
    {
        $admin = $this->createUser('S', 'founder');
        $this->assertTrue(McpOAuth::userAllowed($admin));

        config(['ai_mcp.allow_super_admin' => false, 'ai_mcp.allowed_user_ids' => []]);
        $this->assertFalse(McpOAuth::userAllowed($admin));
    }

    private function ensureCampus(int $id, string $name): void
    {
        if (!Campus::query()->whereKey($id)->exists()) {
            CampusFactory::new()->create(['id' => $id, 'name' => $name, 'code' => "campus_{$id}"]);
        }
    }

    /** @param array<string, mixed> $extra */
    private function createUser(string $type, string $prefix, array $extra = []): User
    {
        return User::create(array_merge([
            'LoginName' => $prefix . '_' . uniqid() . '@example.com',
            'Name' => $prefix,
            'PSW' => password_hash('pw-secret', PASSWORD_DEFAULT),
            'type' => $type,
            'phone' => (string) random_int(900000000, 999999999),
        ], $extra));
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function newClient(): array
    {
        $client = $this->postJson('/oauth/register', ['client_name' => 'Pilot AI', 'redirect_uris' => [self::REDIRECT]])
            ->assertCreated()->json('client_id');
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

        return [$client, $verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    /** @return array<string, string> */
    private function authParams(string $client, string $challenge): array
    {
        return [
            'response_type' => 'code', 'client_id' => $client, 'redirect_uri' => self::REDIRECT,
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 'pilot',
        ];
    }

    /** @return array<string, mixed> */
    private function connect(User $user): array
    {
        return $this->connectWithClient($user)[1];
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function connectWithClient(User $user): array
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $res = $this->post('/oauth/authorize', $this->authParams($client, $challenge) + [
            'account' => $user->LoginName, 'password' => 'pw-secret', 'action' => 'allow',
        ])->assertRedirect();
        parse_str((string) parse_url((string) $res->headers->get('Location'), PHP_URL_QUERY), $q);

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'code' => $q['code'],
        ], ['Accept' => 'application/json'])->assertOk()->json();

        return [$client, $tokens];
    }

    /** @return array<string, string> */
    private function bearer(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json, text/event-stream'];
    }

    /** @return array<string, mixed> */
    private function rpc(string $tool, array $args = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]];
    }

    /** @return array<string, mixed> */
    private function callTool(string $access, string $name, array $args = []): array
    {
        $res = $this->postJson('/mcp', $this->rpc($name, $args), $this->bearer($access))->assertOk()->json();

        return json_decode($res['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    }
}
