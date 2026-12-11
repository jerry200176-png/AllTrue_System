<?php

namespace App\Services\Mcp;

use App\Models\AuthToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** #6223 thin OAuth 2.1 for the AI connector: tokens are auth_tokens rows with scope 'mcp'; PKCE S256 only; codes single-use; refresh rotates. */
final class McpOAuth
{
    public const SCOPE = 'mcp';

    public static function enabled(): bool
    {
        return (bool) config('ai_mcp.enabled');
    }

    public static function userAllowed(?User $user): bool
    {
        return $user !== null && in_array((int) $user->getKey(), (array) config('ai_mcp.allowed_user_ids'), true);
    }

    /** https, or http on the machine itself (desktop clients). No user-info, no fragment. */
    public static function redirectUriOk(string $uri): bool
    {
        $p = parse_url($uri);
        if (!is_array($p) || strlen($uri) > 1024 || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || empty($p['host'])) {
            return false;
        }
        $scheme = $p['scheme'] ?? '';

        return $scheme === 'https' || ($scheme === 'http' && in_array($p['host'], ['localhost', '127.0.0.1', '[::1]'], true));
    }

    /** @param list<string> $redirectUris */
    public function registerClient(string $name, array $redirectUris): string
    {
        $id = 'mcpc_' . Str::random(32);
        DB::table('mcp_oauth_clients')->insert([
            'client_id' => $id,
            'name' => mb_substr($name !== '' ? $name : 'AI', 0, 120),
            'redirect_uris' => json_encode(array_values($redirectUris), JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        return $id;
    }

    /** @return array{name: string, redirect_uris: list<string>}|null */
    public function client(string $clientId): ?array
    {
        $row = DB::table('mcp_oauth_clients')->where('client_id', $clientId)->first();

        return $row === null ? null : ['name' => (string) $row->name, 'redirect_uris' => (array) json_decode((string) $row->redirect_uris, true)];
    }

    public function issueCode(string $clientId, int $userId, string $redirectUri, string $challenge): string
    {
        DB::table('mcp_oauth_codes')->where('expires_at', '<', now()->subHour())->delete();
        AuthToken::query()->where('scope', self::SCOPE)->where('refresh_expires_at', '<', now())->delete();
        $code = Str::random(48);
        DB::table('mcp_oauth_codes')->insert([
            'code_hash' => hash('sha256', $code),
            'client_id' => $clientId,
            'user_id' => $userId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'expires_at' => now()->addSeconds((int) config('ai_mcp.code_ttl_seconds', 60)),
        ]);

        return $code;
    }

    /**
     * @return array<string, mixed>|string tokens, or the OAuth error code
     */
    public function exchangeCode(string $code, string $clientId, string $redirectUri, string $verifier): array|string
    {
        $hash = hash('sha256', $code);
        $claimed = DB::table('mcp_oauth_codes')->where('code_hash', $hash)->whereNull('used_at')->where('expires_at', '>', now())
            ->update(['used_at' => now()]);
        $row = DB::table('mcp_oauth_codes')->where('code_hash', $hash)->first();
        if ($row !== null && $claimed === 0 && $row->used_at !== null) {
            // A code shown twice: whatever it produced is no longer trusted.
            AuthToken::query()->where('user_id', $row->user_id)->where('client_id', $row->client_id)->where('scope', self::SCOPE)->delete();
        }
        if ($claimed !== 1 || $row === null) {
            return 'invalid_grant';
        }
        $verifierOk = preg_match('/\A[A-Za-z0-9\-._~]{43,128}\z/', $verifier) === 1
            && hash_equals((string) $row->code_challenge, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));
        if ($row->client_id !== $clientId || $row->redirect_uri !== $redirectUri || !$verifierOk) {
            return 'invalid_grant';
        }
        $user = User::find($row->user_id);
        if ($user === null || !self::userAllowed($user)) {
            return 'invalid_grant';
        }

        return $this->issueTokens($user, $clientId);
    }

    /** @return array<string, mixed>|string */
    public function refresh(string $refreshToken, string $clientId): array|string
    {
        $row = AuthToken::query()->where('refresh_hash', hash('sha256', $refreshToken))->where('scope', self::SCOPE)->first();
        if ($row === null || $row->client_id !== $clientId || $row->refresh_expires_at === null || now()->gt($row->refresh_expires_at)) {
            return 'invalid_grant';
        }
        $user = User::find($row->user_id);
        $row->delete(); // rotation: the old pair never works again
        if ($user === null || !self::userAllowed($user)) {
            return 'invalid_grant';
        }

        return $this->issueTokens($user, $clientId);
    }

    /** @return array<string, mixed> */
    private function issueTokens(User $user, string $clientId): array
    {
        AuthToken::query()->where('user_id', $user->getKey())->where('client_id', $clientId)->where('scope', self::SCOPE)->delete();
        $access = 'mcp_' . Str::random(48);
        $refresh = 'mcpr_' . Str::random(48);
        $ttl = (int) config('ai_mcp.access_ttl_minutes', 60);
        AuthToken::create([
            'user_id' => $user->getKey(),
            'token' => $access,
            'expires_at' => now()->addMinutes($ttl),
            'scope' => self::SCOPE,
            'client_id' => $clientId,
            'refresh_hash' => hash('sha256', $refresh),
            'refresh_expires_at' => now()->addDays((int) config('ai_mcp.refresh_ttl_days', 30)),
        ]);

        return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => $ttl * 60, 'refresh_token' => $refresh, 'scope' => 'mcp:use'];
    }
}
