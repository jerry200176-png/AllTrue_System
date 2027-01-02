<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Models\UserCampus;

/** Exercise the connector through its real HTTP sign-in and tool endpoints with test users. */
trait BuildsMcpClient
{
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private function user(string $type, string $name = 'u'): User
    {
        return User::create(['LoginName' => $name . uniqid() . '@example.com', 'Name' => $name, 'PSW' => password_hash('pw-secret', PASSWORD_DEFAULT),
            'type' => $type, 'phone' => (string) random_int(900000000, 999999999)]);
    }

    /** @param list<int> $campusIds */
    private function allowedUser(string $type = 'D', array $campusIds = [1]): User
    {
        $user = $this->user($type);
        foreach ($campusIds as $id) {
            UserCampus::create(['UserID' => $user->id, 'CampusID' => $id, 'Admin' => 1, 'Approved' => 1]);
        }
        config(['ai_mcp.allowed_user_ids' => [...config('ai_mcp.allowed_user_ids'), $user->id]]);

        return $user;
    }

    /** @return array{0: string, 1: string, 2: string} client id, verifier, challenge */
    private function newClient(string $redirect = self::REDIRECT): array
    {
        $client = $this->postJson('/oauth/register', ['client_name' => 'Test AI', 'redirect_uris' => [$redirect]])->assertCreated()->json('client_id');
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

        return [$client, $verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    /** @param array<string, string> $over */
    private function authParams(string $client, string $challenge, array $over = []): array
    {
        return array_merge(['response_type' => 'code', 'client_id' => $client, 'redirect_uri' => self::REDIRECT, 'code_challenge' => $challenge,
            'code_challenge_method' => 'S256', 'state' => 'st8'], $over);
    }

    private function creds(): array
    {
        return ['account' => 'nobody', 'password' => 'x', 'action' => 'allow'];
    }

    private function authorizeCode(string $client, string $challenge, User $user, string $redirect = self::REDIRECT): string
    {
        $res = $this->post('/oauth/authorize', $this->authParams($client, $challenge, ['redirect_uri' => $redirect]) + ['account' => $user->LoginName, 'password' => 'pw-secret', 'action' => 'allow']);
        $res->assertRedirect();
        $location = (string) $res->headers->get('Location');
        $this->assertStringStartsWith($redirect . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame('st8', $q['state']);

        return $q['code'];
    }

    /** @return array<string, mixed> */
    private function connect(User $user, string $redirect = self::REDIRECT): array
    {
        [$client, $verifier, $challenge] = $this->newClient($redirect);

        return $this->token(['grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => $redirect, 'code_verifier' => $verifier,
            'code' => $this->authorizeCode($client, $challenge, $user, $redirect)])->assertOk()->json();
    }

    private function token(array $body)
    {
        return $this->post('/oauth/token', $body, ['Accept' => 'application/json']);
    }

    private function bearer(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json, text/event-stream'];
    }

    private function rpc(string $tool, array $args = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]];
    }

    /** @return array<string, mixed> */
    private function tool(string $access, string $name, array $args = []): array
    {
        $res = $this->postJson('/mcp', $this->rpc($name, $args), $this->bearer($access))->assertOk()->json();

        return json_decode($res['result']['content'][0]['text'], true);
    }
}
