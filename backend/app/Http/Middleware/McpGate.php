<?php

namespace App\Http\Middleware;

use App\Models\SecurityAuditEvent;
use App\Services\Mcp\McpOAuth;
use Closure;
use Illuminate\Http\Request;

/** #6223 /mcp gate: flag off -> 404; AttachAuthUser resolves role + campuses; token must be scope mcp of an allow-listed account. */
final class McpGate
{
    public function handle(Request $request, Closure $next)
    {
        if (!McpOAuth::enabled()) {
            return response()->json(['message' => 'Not found'], 404);
        }

        return app(AttachAuthUser::class)->handle($request, function (Request $request) use ($next) {
            $user = $request->attributes->get('auth_user');
            if ($user === null || $request->attributes->get('auth_token_scope') !== McpOAuth::SCOPE) {
                return response()->json(['message' => 'Unauthorized'], 401);
            }
            if (!McpOAuth::userAllowed($user) || $request->attributes->get('auth_role') === 'pending' || (bool) ($user->MustChangePassword ?? false)) {
                SecurityAuditEvent::append('mcp.call', 'denied', ['actor_type' => 'user', 'actor_id' => $user->id], ['reason_code' => 'not_allowed']);

                return response()->json(['message' => 'Forbidden'], 403);
            }

            // Same rule and answer as the app's routes: no approved campus (and not super_admin) = nothing, for every tool.
            return app(RequireCampus::class)->handle($request, $next);
        });
    }
}
