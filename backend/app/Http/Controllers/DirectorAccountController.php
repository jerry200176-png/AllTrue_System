<?php

namespace App\Http\Controllers;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\SecurityAuditEvent;
use App\Models\User;
use App\Services\StaffCapabilityAuthorizer;
use App\Models\UserCampus;
use App\Models\UserCapabilityGrant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Director self-registration (public) and super_admin approval (pending list, approve, reject).
 */
class DirectorAccountController extends Controller
{
    /**
     * POST /api/v1/directors/register (public)
     * Body: name, account/email, password, campus_id
     */
    public function register(Request $request)
    {
        // SEC-F1: If DIRECTOR_REGISTRATION_TOKEN is configured, the request must
        // include a matching registration_token. Prevents open enumeration/account creation.
        $requiredToken = config('app.director_registration_token', env('DIRECTOR_REGISTRATION_TOKEN', null));
        if (!empty($requiredToken)) {
            $provided = $request->input('registration_token', '');
            if (!hash_equals($requiredToken, (string) $provided)) {
                return response()->json(['message' => '無效的邀請碼 (Invalid registration token)'], 403);
            }
        }
        $data = $request->validate([
            'name'      => 'required|string|max:32',
            'account'   => 'nullable|string|max:64|required_without:email',
            'email'     => 'nullable|string|max:64|required_without:account',
            'password'  => 'required|string|min:8',
            'campus_id' => 'required|integer',
        ]);
        $loginName = trim((string) ($data['account'] ?? $data['email'] ?? ''));
        if ($loginName === '') {
            return response()->json(['message' => '帳號不可空白'], 422);
        }

        if (User::where('LoginName', $loginName)->exists()) {
            return response()->json(['message' => '此帳號已被使用'], 422);
        }

        $campus = Campus::find($data['campus_id']);
        if (!$campus) {
            return response()->json(['message' => '分校不存在'], 422);
        }

        $user = new User();
        $user->LoginName = $loginName;
        $user->Name = $data['name'];
        $user->PSW = Hash::make($data['password']);
        $user->type = 'U'; // pending until approved
        $user->phone = null;
        $user->save();

        UserCampus::create([
            'UserID'   => $user->id,
            'CampusID' => $data['campus_id'],
            'Admin'    => 0,
            'Approved' => false,
        ]);

        return response()->json([
            'message' => '已送出申請，請等候超級管理員審核 (Application submitted, pending approval)',
            // Return only the non-sensitive receipt identifier.  The caller
            // needs this to resume the bounded approval flow without using an
            // administrator session or searching by account name.  Passwords
            // and other user fields are intentionally never returned here.
            'pending_application_id' => (int) $user->getKey(),
        ], 201);
    }

    /**
     * GET /api/v1/directors/pending — super_admin only: list pending director applications.
     */
    public function pending(Request $request)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $userIds = UserCampus::where('Approved', false)->pluck('UserID')->unique()->all();
        if (empty($userIds)) {
            return response()->json([]);
        }

        // Only show director/admin applicants (type=U or A), not teachers (type=T).
        $users = User::whereIn('id', $userIds)
            ->whereIn('type', ['U', 'A'])
            ->get();
        $campuses = Campus::all()->keyBy('id');

        $list = [];
        foreach ($users as $user) {
            $uc = UserCampus::where('UserID', $user->id)->where('Approved', false)->first();
            if (!$uc) continue;
            $campus = $campuses->get($uc->CampusID);
            $list[] = [
                'id'         => $user->id,
                'name'       => $user->Name,
                'account'    => $user->LoginName,
                'email'      => $user->LoginName,
                'campus_id'  => (int) $uc->CampusID,
                'campus_name' => $campus ? $campus->name : '',
            ];
        }

        return response()->json($list);
    }

    /**
     * POST /api/v1/directors/{id}/approve — super_admin only.
     */
    public function approve(Request $request, int $id)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $user = User::find($id);
        if (!$user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $oldType = (string) $user->type;
        $campusId = UserCampus::query()->where('UserID', $id)->where('Approved', false)->value('CampusID');

        DB::transaction(function () use ($request, $user, $id, $oldType, $campusId) {
            UserCampus::where('UserID', $id)->where('Approved', false)->update(['Approved' => true]);
            $user->type = 'D';
            $user->save();

            // #1810: director approval is a highest-privilege role change.
            $this->auditDirectorDecision($request, $id, 'approve', $campusId !== null ? (int) $campusId : null, $oldType, 'D');
        });

        return response()->json(['message' => '已通過審核']);
    }

    /**
     * POST /api/v1/directors/{id}/reject — super_admin only.
     */
    public function reject(Request $request, int $id)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $user = User::find($id);
        if (!$user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $oldType = (string) $user->type;
        $campusId = UserCampus::query()->where('UserID', $id)->where('Approved', false)->value('CampusID');

        DB::transaction(function () use ($request, $user, $id, $oldType, $campusId) {
            UserCampus::where('UserID', $id)->where('Approved', false)->delete();
            // #1810: record who rejected whom before the pending user row is removed.
            $this->auditDirectorDecision($request, $id, 'reject', $campusId !== null ? (int) $campusId : null, $oldType, 'deleted');
            // Leave user as type U with no campus; they can re-register if needed. Optionally delete user.
            $user->delete();
        });

        return response()->json(['message' => '已拒絕']);
    }

    /**
     * GET /api/v1/directors — super_admin only: list active directors.
     */
    public function index(Request $request)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $authorizer = app(StaffCapabilityAuthorizer::class);
        $users = User::query()->whereIn('id', $authorizer->directorUserIds(null))->orderBy('id')->get();
        $campuses = Campus::all()->keyBy('id');

        // #6998 (in-app #709): a teacher account linked to an active director via DirectorTeacherLinkController
        // (user_capability_grants.granted_by = director.id) is the same person. Fold it into the director's row
        // so the table shows one row per person while keeping every account and permission untouched.
        $usersById = $users->keyBy(fn (User $u) => (int) $u->id);
        $directorIds = $users
            ->filter(fn (User $u) => (string) $u->getAttribute('type') === 'D')
            ->map(fn (User $u) => (int) $u->id)
            ->values()
            ->all();
        $nonDirectorIds = $users
            ->filter(fn (User $u) => (string) $u->getAttribute('type') !== 'D')
            ->map(fn (User $u) => (int) $u->id)
            ->values()
            ->all();

        /** @var array<int, list<int>> $linkedByDirector */
        $linkedByDirector = [];
        /** @var array<int, true> $foldedUserIds */
        $foldedUserIds = [];

        if ($directorIds !== [] && $nonDirectorIds !== [] && Schema::hasTable('user_capability_grants')) {
            $directorIdLookup = array_fill_keys($directorIds, true);
            $grantsByUser = UserCapabilityGrant::query()
                ->whereIn('user_id', $nonDirectorIds)
                ->where('capability', StaffCapabilityAuthorizer::CAP_DIRECTOR)
                ->active()
                ->get(['user_id', 'granted_by'])
                ->groupBy(fn (UserCapabilityGrant $g) => (int) $g->user_id);

            foreach ($grantsByUser as $teacherId => $rows) {
                $grantors = $rows
                    ->pluck('granted_by')
                    ->map(fn ($id) => $id === null ? null : (int) $id)
                    ->unique()
                    ->values();
                // Fold only when every active director grant for this account comes from one active type-D director.
                if ($grantors->count() === 1) {
                    $grantorId = $grantors->first();
                    if ($grantorId !== null && isset($directorIdLookup[$grantorId])) {
                        $linkedByDirector[$grantorId][] = (int) $teacherId;
                        $foldedUserIds[(int) $teacherId] = true;
                    }
                }
            }
        }

        $list = $users
            ->reject(fn (User $user) => isset($foldedUserIds[(int) $user->id]))
            ->map(function (User $user) use ($campuses, $authorizer, $linkedByDirector, $usersById) {
                $uid = (int) $user->id;
                // Grant-only directors (type T survivor): campuses come from their director grants.
                $campusIds = (string) $user->getAttribute('type') === 'D'
                    ? UserCampus::where('UserID', $user->id)
                        ->where('Approved', true)
                        ->pluck('CampusID')
                        ->map(fn ($id) => (int) $id)
                        ->all()
                    : $authorizer->capabilityCampusMap($user)[StaffCapabilityAuthorizer::CAP_DIRECTOR];

                $campusNames = collect($campusIds)
                    ->map(fn ($id) => $campuses->get($id)?->name)
                    ->filter()
                    ->values()
                    ->all();

                $linkedIds = $linkedByDirector[$uid] ?? [];
                sort($linkedIds);
                $linkedAccounts = [];
                foreach ($linkedIds as $linkedId) {
                    $linkedUser = $usersById->get($linkedId);
                    if (!$linkedUser) {
                        continue;
                    }
                    $linkedAccounts[] = [
                        'id'      => (int) $linkedUser->id,
                        'name'    => $linkedUser->Name,
                        'account' => $linkedUser->LoginName,
                        'type'    => (string) $linkedUser->getAttribute('type'),
                    ];
                }

                return [
                    'id'              => $user->id,
                    'name'            => $user->Name,
                    'account'         => $user->LoginName,
                    'campus_ids'      => $campusIds,
                    'campus_names'    => $campusNames,
                    'type'            => (string) $user->getAttribute('type'),
                    'linked_accounts' => $linkedAccounts,
                ];
            })
            ->values();

        return response()->json($list);
    }

    /**
     * POST /api/v1/directors/{id}/reset-password — super_admin only.
     */
    public function resetPassword(Request $request, int $id)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $user = User::find($id);
        if (!$user || (string) $user->type !== 'D') {
            return response()->json(['message' => '找不到此主任帳號'], 404);
        }

        $temporaryPassword = $this->generatePassword();
        $operator = $request->attributes->get('auth_user');
        $campusId = UserCampus::query()->where('UserID', $id)->where('Approved', true)->value('CampusID');

        DB::transaction(function () use ($user, $temporaryPassword, $operator, $id, $campusId) {
            $user->PSW = password_hash($temporaryPassword, PASSWORD_DEFAULT);
            if (Schema::hasColumn('User', 'MustChangePassword')) {
                $user->MustChangePassword = true;
            }
            if (Schema::hasColumn('User', 'PasswordChangedAt')) {
                $user->PasswordChangedAt = null;
            }
            if (Schema::hasColumn('User', 'PasswordSetByUserID')) {
                $user->PasswordSetByUserID = $operator?->id;
            }
            $user->save();
            // Founder 2026-10-22: the director is signed out on every device; the caller's own session is untouched.
            $revoked = AuthToken::revokeAllForUser((int) $user->id);
            UserCapabilityGrant::undoJoinsOf((int) $user->id);

            // #1813: admin-initiated password reset must leave a hashed trail; never log the temp password.
            // Required (2026-10-22): a failed audit insert rolls back the new password and the sign-out.
            SecurityAuditEvent::append(
                'director.password.reset',
                'success',
                [
                    'actor_type' => 'user',
                    'actor_id' => $operator?->id,
                    'subject_type' => 'user',
                    'subject_id' => $id,
                    'campus_id' => $campusId !== null ? (int) $campusId : null,
                ],
                [
                    'reason_code' => 'admin_reset',
                    'method' => 'super_admin',
                    'source' => 'directors.reset-password',
                    'revoked_session_count' => $revoked,
                ],
                required: true
            );
        });

        return response()->json([
            'message'            => '密碼已重設',
            'id'                 => (int) $user->id,
            'name'               => $user->Name,
            'account'            => $user->LoginName,
            'temporary_password' => $temporaryPassword,
            'must_change_password' => true,
        ]);
    }

    /**
     * DELETE /api/v1/directors/{id} — super_admin only: remove an approved director account.
     */
    public function destroy(Request $request, int $id)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $operator = $request->attributes->get('auth_user');
        if ($operator && (int) $operator->id === $id) {
            return response()->json(['message' => '不可刪除目前登入帳號'], 422);
        }

        $user = User::find($id);
        if (!$user || (string) $user->type !== 'D') {
            return response()->json(['message' => '找不到此主任帳號'], 404);
        }

        DB::transaction(function () use ($user) {
            $uid = (int) $user->id;

            if (Schema::hasTable('LearningRecord')) {
                if (Schema::hasColumn('LearningRecord', 'ApprovedBy')) {
                    DB::table('LearningRecord')->where('ApprovedBy', $uid)->update(['ApprovedBy' => null]);
                }
                if (Schema::hasColumn('LearningRecord', 'CreatedByUserID')) {
                    DB::table('LearningRecord')->where('CreatedByUserID', $uid)->update(['CreatedByUserID' => null]);
                }
            }

            if (Schema::hasTable('User') && Schema::hasColumn('User', 'PasswordSetByUserID')) {
                DB::table('User')->where('PasswordSetByUserID', $uid)->update(['PasswordSetByUserID' => null]);
            }

            UserCampus::where('UserID', $uid)->delete();

            // No revoked_by column exists on user_capability_grants; revoked_at alone marks the revocation.
            if (Schema::hasTable('user_capability_grants')) {
                DB::table('user_capability_grants')
                    ->where(fn ($q) => $q->where('user_id', $uid)->orWhere('granted_by', $uid)) // also their joined teacher account
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => now()]);
            }

            if (Schema::hasTable('NotificationReads')) {
                DB::table('NotificationReads')->where('UserID', $uid)->delete();
            }
            if (Schema::hasTable('auth_tokens')) {
                DB::table('auth_tokens')->where('user_id', $uid)->delete();
            }
            if (Schema::hasTable('user_login_activities')) {
                DB::table('user_login_activities')->where('user_id', $uid)->delete();
            }
            if (Schema::hasTable('user_notification_preferences')) {
                DB::table('user_notification_preferences')->where('user_id', $uid)->delete();
            }
            if (Schema::hasTable('password_reset_requests')) {
                DB::table('password_reset_requests')->where('user_id', $uid)->delete();
            }

            $user->delete();
        });

        return response()->json(['message' => '主任帳號已刪除', 'id' => $id]);
    }

    /**
     * PUT /api/v1/directors/{id}/campuses — super_admin only: update campus assignments.
     */
    public function updateCampuses(Request $request, int $id)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'campus_ids'   => 'required|array|min:1',
            'campus_ids.*' => 'integer',
        ]);

        $user = User::find($id);
        if (!$user || (string) $user->type !== 'D') {
            return response()->json(['message' => '找不到此主任帳號'], 404);
        }

        $campusIds = array_values(array_unique(array_map('intval', $data['campus_ids'])));
        $validIds = Campus::whereIn('id', $campusIds)->pluck('id')->all();
        if (empty($validIds)) {
            return response()->json(['message' => '至少需指定一間有效分校'], 422);
        }

        DB::transaction(function () use ($user, $validIds) {
            UserCampus::where('UserID', $user->id)->delete();
            foreach ($validIds as $cid) {
                UserCampus::create([
                    'UserID'   => $user->id,
                    'CampusID' => $cid,
                    'Admin'    => 0,
                    'Approved' => true,
                ]);
            }
        });

        $campusNames = Campus::whereIn('id', $validIds)->pluck('name')->all();

        return response()->json([
            'message'      => '分校已更新',
            'campus_ids'   => $validIds,
            'campus_names' => $campusNames,
        ]);
    }

    private function auditDirectorDecision(
        Request $request,
        int $subjectUserId,
        string $action,
        ?int $campusId,
        string $oldType,
        string $newType
    ): void {
        $actor = $request->attributes->get('auth_user');
        SecurityAuditEvent::append(
            $action === 'approve' ? 'director.account.approved' : 'director.account.rejected',
            'success',
            [
                'actor_type' => 'user',
                'actor_id' => $actor?->id,
                'subject_type' => 'user',
                'subject_id' => $subjectUserId,
                'campus_id' => $campusId,
            ],
            [
                'reason_code' => $action,
                'old_type' => $oldType,
                'new_type' => $newType,
            ]
        );
    }

    private function generatePassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $password = '';
        for ($i = 0; $i < 12; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $password;
    }
}
