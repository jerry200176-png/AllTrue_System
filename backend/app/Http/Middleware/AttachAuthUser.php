<?php

namespace App\Http\Middleware;

use App\Models\AuthToken;
use App\Models\SecurityAuditEvent;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\StaffCapabilityAuthorizer;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;

class AttachAuthUser
{
    public function handle(Request $request, Closure $next)
    {
        try {
            // SEC-AUDIT-001 (#970): header-based identity is a dev/test affordance only.
            // In production, identity is derived strictly from a valid Bearer token;
            // otherwise any client could impersonate a user — and escalate role — by
            // sending X-User-Id / X-User-Role headers (auth bypass + privilege escalation).
            $allowHeaderAuth = app()->environment(['local', 'testing']);

            $userId = $allowHeaderAuth ? $request->header('X-User-Id') : null;
            $roleHeader = $allowHeaderAuth ? $request->header('X-User-Role') : null;
            $teacherHeader = $allowHeaderAuth ? $request->header('X-Teacher-Id') : null;

            // ── Resolve user from Bearer token if no (dev) X-User-Id header ───
            if (!$userId) {
                $bearer = $request->bearerToken();
                $authToken = $bearer ? AuthToken::where('token', $bearer)->first() : null;
                if ($authToken) {
                    // Check token expiration
                    if ($authToken->getAttribute('expires_at') && Carbon::parse($authToken->getAttribute('expires_at'))->isPast()) {
                        // An expired AI-connector token keeps its row: the refresh token lives on it (#6223).
                        if ($authToken->getAttribute('scope') !== 'mcp') {
                            $authToken->delete();
                        }
                        return response()->json(['message' => 'Token expired'], 401);
                    }
                    // #6223: an AI-connector token (scope mcp) works on /mcp only, never on the app's API routes.
                    if ($authToken->getAttribute('scope') === 'mcp') {
                        if (!$request->is('mcp')) {
                            return response()->json(['message' => 'Unauthorized', 'code' => 'token_scope_denied'], 401);
                        }
                        $request->attributes->set('auth_token_scope', 'mcp');
                    }
                    $userId = $authToken->user_id;
                }
            }

            if ($userId) {
                $user = User::find($userId);
                if (!$user) {
                    return response()->json(['message' => 'Invalid user'], 401);
                }
                // A suspended or inactive account cannot log in (AuthController), so its older tokens must not keep working
                // either (#888 access review): suspending someone used to leave their sessions alive for up to 7 days.
                if (in_array(strtolower(trim((string) ($user->status ?? ''))), ['inactive', 'suspended'], true)) {
                    if (AuthToken::revokeAllForUser((int) $user->id) > 0) {
                        SecurityAuditEvent::append('auth.tokens.revoked', 'denied', [
                            'actor_type' => 'user', 'actor_id' => $user->id,
                        ], ['reason_code' => 'account_disabled', 'method' => $request->method()]);
                    }
                    return response()->json(['message' => 'Account disabled'], 401);
                }

                $authorizer = app(StaffCapabilityAuthorizer::class);
                if ($user->type !== 'S' && $authorizer->enabled()) {
                    $actingHeader = $request->header((string) config('staff_capabilities.acting_as_header', 'X-Acting-As'));
                    $resolved = $authorizer->resolve($user, is_string($actingHeader) ? $actingHeader : null);
                    if ($resolved['context_denied'] === true) {
                        SecurityAuditEvent::append('staff.context.denied', 'denied', [
                            'actor_type' => 'user', 'actor_id' => $user->id,
                        ], ['reason_code' => 'acting_context_denied', 'method' => $request->method()]);
                        return response()->json(['message' => 'Forbidden', 'code' => 'acting_context_denied'], 403);
                    }
                    $role = $resolved['role'];
                    $teacherId = $resolved['teacher_id'];
                    $campusIds = $resolved['campus_ids'];
                    $request->attributes->set('auth_acting_as', $resolved['acting_as']);
                    $request->attributes->set('auth_capabilities', $resolved['capabilities']);
                    $request->attributes->set('auth_capability_campus_ids', $resolved['capability_campus_ids']);
                } else {
                    $role = $this->resolveRole($user, $roleHeader);
                    $teacherId = $teacherHeader ?: ($role === 'teacher' ? $user->id : null);
                    $campusIds = UserCampus::where('UserID', $user->id)
                        ->where(function ($q) {
                            $q->where('Approved', true)->orWhereNull('Approved');
                        })
                        ->pluck('CampusID')
                        ->map(fn ($id) => (int) $id)
                        ->all();
                }

                $request->attributes->set('auth_user', $user);
                $request->attributes->set('auth_role', $role);
                $request->attributes->set('auth_teacher_id', $teacherId ? (int) $teacherId : null);
                $request->attributes->set('auth_campus_ids', $campusIds);
                $request->attributes->set('auth_has_campus', !empty($campusIds));
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[AttachAuthUser] ' . $e->getMessage());
            // Continue without auth for public routes (e.g. /branches)
        }

        return $next($request);
    }

    private function resolveRole(User $user, ?string $roleHeader): string
    {
        // Super admin is resolved strictly from DB type — cannot be overridden by header
        if ($user->type === 'S') {
            return 'super_admin';
        }

        if ($roleHeader && in_array($roleHeader, ['director', 'teacher'], true)) {
            return $roleHeader;
        }

        return match ($user->type) {
            'T' => 'teacher',
            'U' => 'pending',
            default => 'director',
        };
    }
}
