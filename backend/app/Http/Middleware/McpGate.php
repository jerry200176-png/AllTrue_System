<?php

namespace App\Http\Middleware;

use App\Models\SecurityAuditEvent;
use App\Services\Mcp\McpOAuth;
use Closure;
use Illuminate\Http\Request;

/** #6223 /mcp gate: AttachAuthUser resolves role + campuses; token must be scope mcp of an allow-listed account. */
final class McpGate
{
    public function handle(Request $request, Closure $next)
    {
        return app(AttachAuthUser::class)->handle($request, function (Request $request) use ($next) {
            $user = $request->attributes->get('auth_user');
            if ($user === null || $request->attributes->get('auth_token_scope') !== McpOAuth::SCOPE) {
                return response()->json(['message' => 'Unauthorized'], 401);
            }
            $actor = [
                'actor_type' => 'user', 'actor_id' => $user->id,
                'correlation_id' => $request->attributes->get('request_id'),
            ];
            if (!McpOAuth::userAllowed($user) || $request->attributes->get('auth_role') === 'pending' || (bool) ($user->MustChangePassword ?? false)) {
                SecurityAuditEvent::append('mcp.call', 'denied', $actor, ['reason_code' => 'not_allowed']);

                return response()->json(['message' => 'Forbidden'], 403);
            }

            // Keep RequireCampus authoritative. A later refusal by a tool is a different outcome.
            $denied = app(RequireCampus::class)->handle($request, static fn () => null);
            if ($denied !== null) {
                SecurityAuditEvent::append('mcp.call', 'denied', $actor, ['reason_code' => 'no_campus']);

                return $denied;
            }

            return $next($request);
        });
    }
}
