<?php

namespace App\Http\Controllers;

use App\Models\AuthToken;
use App\Models\SecurityAuditEvent;
use App\Models\User;
use App\Models\UserCampus;
use App\Models\UserCapabilityGrant;
use App\Services\StaffCapabilityAuthorizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A director who also teaches joins their two accounts without an engineer (#2908, in-app #299).
 * The teacher account is the one they keep: it gains the director role on the director's campuses and can switch between
 * the two. No record moves and the director account stays, so it can be undone at any time.
 */
class DirectorTeacherLinkController extends Controller
{
    private const MAX_ATTEMPTS = 5;
    private const DECAY_SECONDS = 900;

    public function __construct(private StaffCapabilityAuthorizer $authorizer)
    {
    }

    /** GET me/teacher-link — the account joined now, or the teacher accounts this director may pick. */
    public function show(Request $request): JsonResponse
    {
        $me = $this->me($request);
        if (!$this->authorizer->enabled()) {
            return response()->json(['available' => false, 'linked' => null, 'teachers' => []]);
        }
        $linked = $this->grants($me)->first();
        if ($linked) {
            $teacher = User::find($linked->getAttribute('user_id'));

            return response()->json(['available' => true, 'teachers' => [], 'linked' => [
                'name' => $teacher?->getAttribute('Name'), 'account' => $teacher?->getAttribute('LoginName'),
            ]]);
        }
        if ((string) $me->getAttribute('type') !== 'D') {
            return response()->json(['available' => false, 'linked' => null, 'teachers' => []]);
        }
        $teachers = $this->teachers($request)->orderBy('Name')->get();
        $directors = array_merge($this->authorizer->directorGrantHolderIds($teachers->modelKeys()), $this->someoneElses($me, $teachers->modelKeys()));

        return response()->json(['available' => true, 'linked' => null, 'teachers' => $teachers
            ->reject(fn (Model $t) => in_array((int) $t->getKey(), $directors, true))
            ->map(fn (Model $t) => ['id' => (int) $t->getKey(), 'name' => $t->getAttribute('Name'),
                'account' => $t->getAttribute('LoginName'), 'likely' => $this->looksLikeMe($me, $t)])
            ->sortByDesc('likely')->values()]);
    }

    /** POST me/teacher-link {teacher_id, teacher_password, password} */
    public function store(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate([
            'teacher_id' => 'required|integer', 'teacher_password' => 'required|string|max:255', 'password' => 'required|string|max:255',
        ], ['required' => '請選老師帳號，並填好兩個密碼。']);
        if (!$this->authorizer->enabled() || (string) $me->getAttribute('type') !== 'D') {
            return response()->json(['message' => '請用主任帳號登入後再合併。'], 403);
        }

        // Counted per director and per target, so nobody can guess a teacher's password from here by changing accounts.
        $keys = ['teacher-link|by|' . $me->getKey(), 'teacher-link|to|' . $data['teacher_id']];
        foreach ($keys as $key) {
            if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
                return response()->json(['message' => '輸入錯誤太多次，請 15 分鐘後再試。'], 429);
            }
        }
        $refuse = function (string $message, string $reason) use ($keys, $me, $data): JsonResponse {
            array_map(fn (string $key) => RateLimiter::hit($key, self::DECAY_SECONDS), $keys);
            $this->audit('staff.teacher_link.created', 'denied', $me, (int) $data['teacher_id'], ['reason_code' => $reason]);

            return response()->json(['message' => $message], 422);
        };
        // The director's own password too: an unattended director screen must not be enough to hand the role to someone else.
        if (!password_verify($data['password'], (string) $me->getAttribute('PSW'))) {
            return $refuse('你的主任帳號密碼不對。', 'own_password');
        }
        $teacher = $this->teachers($request)->whereKey($data['teacher_id'])->first();
        if (!$teacher || !password_verify($data['teacher_password'], (string) $teacher->getAttribute('PSW'))) {
            return $refuse('老師帳號的密碼不對。', 'teacher_password');
        }
        // A password someone else set proves nothing about who owns the account.
        if ($teacher->getAttribute('MustChangePassword')
            || !in_array((int) $teacher->getAttribute('PasswordSetByUserID'), [0, (int) $teacher->getKey()], true)) {
            return response()->json(['message' => '這個老師帳號的密碼是別人設定的。請先用老師帳號登入改好密碼，再回來合併。'], 422);
        }

        $done = DB::transaction(function () use ($request, $me, $teacher): bool {
            $now = User::query()->whereKey([$me->getKey(), $teacher->getKey()])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            // A password replaced since it was checked above proves nothing any more.
            foreach ([$me, $teacher] as $checked) {
                if ($now->get($checked->getKey())?->getAttribute('PSW') !== $checked->getAttribute('PSW')) {
                    return false;
                }
            }
            if ($this->grants($me)->exists() || $this->authorizer->holdsDirectorGrant((int) $teacher->getKey())
                || $this->someoneElses($me, [$teacher->getKey()]) !== []) {
                return false;
            }
            foreach ($this->campusIds($request) as $campusId) {
                UserCapabilityGrant::updateOrCreate(
                    ['user_id' => $teacher->getKey(), 'capability' => StaffCapabilityAuthorizer::CAP_DIRECTOR, 'campus_id' => $campusId],
                    ['granted_by' => $me->getKey(), 'granted_at' => now(), 'revoked_at' => null]
                );
            }
            // The account just became stronger: every device still signed in to it has to prove the password again.
            $ended = AuthToken::revokeAllForUser((int) $teacher->getKey());
            $this->audit('staff.teacher_link.created', 'success', $me, (int) $teacher->getKey(),
                ['campus_count' => count($this->campusIds($request)), 'revoked_session_count' => $ended], true);

            return true;
        });
        if (!$done) {
            return response()->json(['message' => '這個主任帳號或老師帳號已經合併過，或剛改了密碼。請重新整理再試。'], 409);
        }
        array_map(fn (string $key) => RateLimiter::clear($key), $keys);

        return response()->json(['message' => '合併好了。', 'linked' => [
            'name' => $teacher->getAttribute('Name'), 'account' => $teacher->getAttribute('LoginName'),
        ]]);
    }

    /** DELETE me/teacher-link — from either account. */
    public function destroy(Request $request): JsonResponse
    {
        $me = $this->me($request);
        DB::transaction(function () use ($me) {
            $rows = $this->grants($me)->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                return;
            }
            UserCapabilityGrant::query()->whereKey($rows->modelKeys())->update(['revoked_at' => now()]);
            $this->audit('staff.teacher_link.removed', 'success', $me, (int) $rows->first()->getAttribute('user_id'),
                ['campus_count' => $rows->count()], true);
        });

        return response()->json(['message' => '已分開。老師帳號只剩老師身分，主任請用原本的主任帳號登入。']);
    }

    private function me(Request $request): User
    {
        return $request->attributes->get('auth_user');
    }

    /** @return list<int> */
    private function campusIds(Request $request): array
    {
        return array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
    }

    /** Self-made director grants this account gave or received and nobody undid, in force or not. @return Builder<UserCapabilityGrant> */
    private function grants(User $me): Builder
    {
        return UserCapabilityGrant::query()->whereNull('revoked_at')->where('capability', StaffCapabilityAuthorizer::CAP_DIRECTOR)
            ->whereNotNull('granted_by')
            ->where(fn ($q) => $q->where('granted_by', $me->getKey())->orWhere('user_id', $me->getKey()));
    }

    /**
     * Teacher accounts another director account once joined as their own, undone or not, until that director account is deleted (a
     * suspended one counts). A second director may not take them over: the new grant would overwrite `granted_by`, and
     * SelfApprovalGuard needs it to know the first director is that teacher.
     *
     * @param array<int, mixed> $teacherIds
     * @return list<int>
     */
    private function someoneElses(User $me, array $teacherIds): array
    {
        return UserCapabilityGrant::query()->whereIn('user_id', $teacherIds)->where('capability', StaffCapabilityAuthorizer::CAP_DIRECTOR)
            ->where('granted_by', '!=', $me->getKey())
            ->whereIn('granted_by', User::query()->select('id')->where('type', 'D'))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Teacher accounts in use and approved on one of this director's campuses. @return Builder<User> */
    private function teachers(Request $request): Builder
    {
        return User::query()->where('type', 'T')
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['inactive', 'suspended']))
            ->whereIn('id', UserCampus::query()->select('UserID')->whereIn('CampusID', $this->campusIds($request))
                ->where(fn ($q) => $q->where('Approved', 1)->orWhereNull('Approved')));
    }

    private function looksLikeMe(User $me, Model $teacher): bool
    {
        foreach (['Name', 'phone', 'LineID', 'LoginName'] as $field) {
            $mine = trim((string) $me->getAttribute($field));
            if ($mine !== '' && $mine === trim((string) $teacher->getAttribute($field))) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, int|string> $metadata */
    private function audit(string $event, string $outcome, User $me, int $teacherId, array $metadata, bool $required = false): void
    {
        SecurityAuditEvent::append($event, $outcome, [
            'actor_type' => 'user', 'actor_id' => $me->getKey(), 'subject_type' => 'user', 'subject_id' => $teacherId,
        ], $metadata, $required);
    }
}
