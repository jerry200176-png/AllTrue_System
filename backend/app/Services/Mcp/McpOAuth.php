<?php

namespace App\Services\Mcp;

use App\Models\AuthToken;
use App\Models\SecurityAuditEvent;
use App\Models\User;
use App\Services\StaffCapabilityAuthorizer;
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

    /**
     * Pilot campuses whose directors may connect ("*" = all, [] = none; 0 never passes).
     *
     * @return list<int>|string
     */
    public static function allowedDirectorCampusIds(): array|string
    {
        $raw = config('ai_mcp.allowed_director_campus_ids', '');
        if (is_array($raw)) {
            return array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $id) => $id > 0)));
        }
        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return [];
        }
        if ($trimmed === '*') {
            return '*';
        }

        return array_values(array_unique(array_filter(
            array_map('intval', explode(',', $trimmed)),
            static fn (int $id) => $id > 0
        )));
    }

    public static function userAllowed(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (in_array(strtolower(trim((string) ($user->status ?? ''))), ['inactive', 'suspended'], true)) {
            return false;
        }
        if ((string) $user->type === 'U' || (bool) ($user->MustChangePassword ?? false)) {
            return false;
        }

        $userId = (int) $user->getKey();
        if (in_array($userId, (array) config('ai_mcp.allowed_user_ids', []), true)) {
            return true;
        }
        if ((bool) config('ai_mcp.allow_super_admin', false) && (string) $user->type === 'S') {
            return true;
        }

        $allowedCampuses = self::allowedDirectorCampusIds();
        if ($allowedCampuses === []) {
            return false;
        }

        $authorizer = app(StaffCapabilityAuthorizer::class);
        $isDirector = (string) $user->type === 'D' || $authorizer->holdsDirectorGrant($userId);
        if (!$isDirector) {
            return false;
        }

        $directorCampuses = $authorizer->capabilityCampusMap($user)[StaffCapabilityAuthorizer::CAP_DIRECTOR] ?? [];
        if ($directorCampuses === []) {
            return false;
        }

        return $allowedCampuses === '*' || array_intersect($directorCampuses, $allowedCampuses) !== [];
    }

    /** One of the pinned callback URLs (config ai_mcp.redirect_urls; a trailing * stands for exactly one plain segment: no dots, slashes, % or query), or http on the machine itself (desktop clients, any port and path). No user-info, no fragment. */
    public static function redirectUriOk(string $uri): bool
    {
        $p = parse_url($uri);
        if (!is_array($p) || strlen($uri) > 1024 || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || empty($p['host'])) {
            return false;
        }
        $scheme = $p['scheme'] ?? '';

        return ($scheme === 'https' && collect((array) config('ai_mcp.redirect_urls'))->contains(fn ($u) => str_ends_with($u, '*') ? (str_starts_with($uri, substr($u, 0, -1)) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', substr($uri, strlen($u) - 1)) === 1) : $u === $uri)) || ($scheme === 'http' && in_array($p['host'], ['localhost', '127.0.0.1', '[::1]'], true));
    }

    /** @param list<string> $redirectUris */
    public function registerClient(string $name, array $redirectUris): string
    {
        $id = 'mcpc_' . Str::random(32);
        DB::table('mcp_oauth_clients')->insert([
            'client_id' => $id,
            'name' => mb_substr($name !== '' ? $name : 'AI', 0, 120),
            'redirect_uris' => json_encode($redirectUris, JSON_THROW_ON_ERROR),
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
        $hash = hash('sha256', $refreshToken);
        $row = AuthToken::query()->where('scope', self::SCOPE)->where(fn ($q) => $q->where('refresh_hash', $hash)->orWhere('prev_refresh_hash', $hash))->first();
        if ($row === null || $row->client_id !== $clientId) {
            return 'invalid_grant';
        }
        if ($row->refresh_hash !== $hash) {
            // An already-rotated refresh token came back: treat it as stolen and end every connection of this user and client.
            AuthToken::query()->where('user_id', $row->user_id)->where('client_id', $clientId)->where('scope', self::SCOPE)->delete();
            SecurityAuditEvent::append('mcp.oauth.token', 'denied', ['actor_type' => 'user', 'actor_id' => $row->user_id], ['client_id' => $clientId, 'reason_code' => 'refresh_reuse']);

            return 'invalid_grant';
        }
        $user = User::find($row->user_id);
        if ($row->refresh_expires_at === null || now()->gt($row->refresh_expires_at) || !self::userAllowed($user)) {
            return 'invalid_grant';
        }
        $tokens = $this->newPair();
        // Atomic claim: only the request that still sees the old refresh hash wins; a parallel one updates 0 rows.
        $won = AuthToken::query()->where('id', $row->id)->where('refresh_hash', $hash)->update([
            'token' => $tokens['access_token'], 'expires_at' => now()->addMinutes((int) config('ai_mcp.access_ttl_minutes', 60)),
            'refresh_hash' => hash('sha256', $tokens['refresh_token']), 'prev_refresh_hash' => $hash,
            'refresh_expires_at' => now()->addDays((int) config('ai_mcp.refresh_ttl_days', 30)),
        ]);

        return $won === 1 ? $tokens : 'invalid_grant';
    }

    /** @return array<string, mixed> */
    private function newPair(): array
    {
        $ttl = (int) config('ai_mcp.access_ttl_minutes', 60);

        return ['access_token' => 'mcp_' . Str::random(48), 'token_type' => 'Bearer', 'expires_in' => $ttl * 60,
            'refresh_token' => 'mcpr_' . Str::random(48), 'scope' => 'mcp:use'];
    }

    /** @return array<string, mixed> */
    private function issueTokens(User $user, string $clientId): array
    {
        AuthToken::query()->where('user_id', $user->getKey())->where('client_id', $clientId)->where('scope', self::SCOPE)->delete();
        $tokens = $this->newPair();
        AuthToken::create([
            'user_id' => $user->getKey(), 'token' => $tokens['access_token'], 'expires_at' => now()->addMinutes((int) config('ai_mcp.access_ttl_minutes', 60)),
            'scope' => self::SCOPE, 'client_id' => $clientId, 'refresh_hash' => hash('sha256', $tokens['refresh_token']),
            'refresh_expires_at' => now()->addDays((int) config('ai_mcp.refresh_ttl_days', 30)),
        ]);

        return $tokens;
    }
}
