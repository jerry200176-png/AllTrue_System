<?php

namespace App\Http\Controllers;

use App\Models\SecurityAuditEvent;
use App\Models\User;
use App\Services\Mcp\McpOAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** #6223 AI connector sign-in: discovery, registration, one stateless sign-in + allow form (password checked by AuthController), token endpoint. 404 while the flag is off. */
class McpOAuthController extends Controller
{
    public function __construct(private readonly McpOAuth $oauth)
    {
    }

    public function protectedResource(): JsonResponse
    {
        return $this->whenEnabled(fn () => response()->json(['resource' => url('/mcp'), 'authorization_servers' => [url('/')], 'scopes_supported' => ['mcp:use'], 'bearer_methods_supported' => ['header']]));
    }

    public function authorizationServer(): JsonResponse
    {
        return $this->whenEnabled(fn () => response()->json([
            'issuer' => url('/'), 'authorization_endpoint' => url('/oauth/authorize'), 'token_endpoint' => url('/oauth/token'),
            'registration_endpoint' => url('/oauth/register'), 'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'], 'token_endpoint_auth_methods_supported' => ['none'], 'scopes_supported' => ['mcp:use'],
        ]));
    }

    public function mcpOtherMethods()
    {
        return McpOAuth::enabled() ? response('', 405)->header('Allow', 'POST') : response()->json(['message' => 'Not found'], 404);
    }

    public function register(Request $request): JsonResponse
    {
        return $this->whenEnabled(function () use ($request) {
            $uris = $request->input('redirect_uris');
            $name = $request->input('client_name');
            if (!is_array($uris) || $uris === [] || count($uris) > 5 || (!is_null($name) && !is_string($name))
                || collect($uris)->contains(fn ($u) => !is_string($u) || !McpOAuth::redirectUriOk($u))) {
                return response()->json(['error' => 'invalid_redirect_uri', 'error_description' => 'https (or http on localhost) addresses only'], 400);
            }
            $clientId = $this->oauth->registerClient((string) $name, array_values($uris));
            SecurityAuditEvent::append('mcp.oauth.register', 'success', ['actor_type' => 'mcp_client', 'actor_id' => $clientId], ['client_id' => $clientId]);

            return response()->json([
                'client_id' => $clientId, 'client_name' => (string) $name, 'redirect_uris' => array_values($uris),
                'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none',
            ], 201);
        });
    }

    /** GET and POST /oauth/authorize. */
    public function authorizePage(Request $request)
    {
        if (!McpOAuth::enabled()) {
            return response()->json(['message' => 'Not found'], 404);
        }
        $client = $this->oauth->client((string) $request->input('client_id'));
        $redirect = (string) $request->input('redirect_uri');
        // An unknown client or a redirect that is not exactly a registered one is never redirected to.
        if ($client === null || !in_array($redirect, $client['redirect_uris'], true)) {
            return $this->page(['fatal' => '這個連線要求無效，請回到 AI 軟體重新連線。'], 400);
        }
        $challenge = (string) $request->input('code_challenge');
        if ($request->input('response_type') !== 'code' || $request->input('code_challenge_method') !== 'S256'
            || preg_match('/\A[A-Za-z0-9\-_]{43}\z/', $challenge) !== 1) {
            return $this->page(['fatal' => '這個連線要求不完整，請回到 AI 軟體重新連線。'], 400);
        }
        $params = $request->only(['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope']);
        $view = fn (?string $error = null, int $status = 200) => $this->page([
            'clientName' => $client['name'], 'params' => $params, 'error' => $error, 'host' => parse_url($redirect, PHP_URL_HOST),
        ], $status);

        if (!$request->isMethod('POST')) {
            return $view();
        }
        if ($request->input('action') === 'deny') {
            return $this->back($redirect, ['error' => 'access_denied'], $request);
        }

        $role = $request->input('role');
        $login = Request::create('/', 'POST', [
            'account' => (string) $request->input('account'), 'password' => (string) $request->input('password'),
            ...(in_array($role, ['teacher', 'director', 'super_admin'], true) ? ['role' => $role] : []),
        ], server: ['REMOTE_ADDR' => $request->ip(), 'HTTP_ACCEPT' => 'application/json']);
        try {
            $result = app(AuthController::class)->authenticateCredentials($login);
        } catch (ValidationException) {
            return $view('請輸入帳號和密碼。', 422);
        }
        if (!$result instanceof User) {
            $payload = $result->getData(true);
            if (($payload['data']['requires_account_choice'] ?? false) === true) {
                return $view('這組帳號有好幾個身分，請在下方選一個身分再試一次。', 422);
            }

            return $view((string) ($payload['message'] ?? '登入失敗，請再試一次。'), max(400, $result->getStatusCode()));
        }

        if (!McpOAuth::userAllowed($result) || $result->type === 'U' || (bool) ($result->MustChangePassword ?? false)) {
            SecurityAuditEvent::append('mcp.oauth.authorize', 'denied', ['actor_type' => 'user', 'actor_id' => $result->id], ['reason_code' => 'not_allowed', 'client_id' => (string) $params['client_id']]);

            return $view('這個帳號還沒開放 AI 連線。', 403);
        }
        $code = $this->oauth->issueCode((string) $params['client_id'], (int) $result->id, $redirect, $challenge);
        SecurityAuditEvent::append('mcp.oauth.authorize', 'success', ['actor_type' => 'user', 'actor_id' => $result->id], ['client_id' => (string) $params['client_id']]);

        return $this->back($redirect, ['code' => $code], $request);
    }

    public function token(Request $request): JsonResponse
    {
        return $this->whenEnabled(function () use ($request) {
            $client = (string) $request->input('client_id');
            $grant = $request->input('grant_type');
            $result = match ($grant) {
                'authorization_code' => $this->oauth->exchangeCode((string) $request->input('code'), $client,
                    (string) $request->input('redirect_uri'), (string) $request->input('code_verifier')),
                'refresh_token' => $this->oauth->refresh((string) $request->input('refresh_token'), $client),
                default => 'unsupported_grant_type',
            };
            $ok = is_array($result);
            SecurityAuditEvent::append('mcp.oauth.token', $ok ? 'success' : 'failure', ['actor_type' => 'mcp_client', 'actor_id' => $client],
                ['client_id' => $client, 'reason_code' => $ok ? (string) $grant : $result]);

            return response()->json($ok ? $result : ['error' => $result], $ok ? 200 : 400, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        });
    }

    /** The sign-in page can never be framed (consent phishing). */
    private function page(array $data, int $status)
    {
        return response(\App\Support\McpAuthorizePage::html($data), $status)->withHeaders(['Content-Type' => 'text/html; charset=UTF-8', 'X-Frame-Options' => 'DENY', 'Content-Security-Policy' => "frame-ancestors 'none'"]);
    }

    private function whenEnabled(\Closure $answer): JsonResponse
    {
        return McpOAuth::enabled() ? $answer() : response()->json(['message' => 'Not found'], 404);
    }

    /** @param array<string, string> $extra */
    private function back(string $redirect, array $extra, Request $request)
    {
        $state = (string) $request->input('state');
        $query = http_build_query([...$extra, ...($state !== '' ? ['state' => $state] : [])]);

        return redirect()->away($redirect . (str_contains($redirect, '?') ? '&' : '?') . $query);
    }
}
