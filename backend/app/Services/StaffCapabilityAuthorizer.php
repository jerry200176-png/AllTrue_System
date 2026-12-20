<?php
namespace App\Services;
use App\Models\User;
use App\Models\UserCampus;
use App\Models\UserCapabilityGrant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
/**
 * Campus-aware staff capability resolution (in-app #299 Phase A).
 */
class StaffCapabilityAuthorizer
{
    public const CAP_DIRECTOR = 'director';
    public const CAP_TEACHER = 'teacher';
    public function enabled(): bool
    {
        return (bool) config('staff_capabilities.multi_role_v1_enabled', false);
    }
    /**
     * @return array{
     *   role: string,
     *   teacher_id: ?int,
     *   campus_ids: list<int>,
     *   capabilities: list<string>,
     *   acting_as: ?string,
     *   capability_campus_ids: array<string, list<int>>,
     *   context_denied: bool
     * }
     */
    public function resolve(User $user, ?string $actingAsHeader): array
    {
        $capabilityCampuses = $this->capabilityCampusMap($user);
        $capabilities = array_values(array_filter(
            array_keys($capabilityCampuses),
            static fn (string $cap) => $capabilityCampuses[$cap] !== []
        ));
        $requestedContext = is_string($actingAsHeader) && trim($actingAsHeader) !== '';
        $actingAs = $this->normalizeActingAs($actingAsHeader);
        $contextDenied = $requestedContext
            && ($actingAs === null || !in_array($actingAs, $capabilities, true));
        if ($contextDenied) {
            return [
                'role' => 'forbidden',
                'teacher_id' => null,
                'campus_ids' => [],
                'capabilities' => $capabilities,
                'acting_as' => null,
                'capability_campus_ids' => $capabilityCampuses,
                'context_denied' => true,
            ];
        }
        $userType = (string) $user->getAttribute('type');
        $userId = (int) $user->getKey();
        if ($actingAs === null) {
            if (count($capabilities) === 1) {
                $actingAs = $capabilities[0];
            } elseif ($userType === 'T' && in_array(self::CAP_TEACHER, $capabilities, true)) {
                $actingAs = self::CAP_TEACHER;
            } elseif (in_array(self::CAP_DIRECTOR, $capabilities, true)) {
                $actingAs = self::CAP_DIRECTOR;
            } elseif (in_array(self::CAP_TEACHER, $capabilities, true)) {
                $actingAs = self::CAP_TEACHER;
            }
        }
        $role = match ($actingAs) {
            self::CAP_TEACHER => 'teacher',
            self::CAP_DIRECTOR => 'director',
            default => $this->legacyRoleFromType($userType),
        };
        $campusIds = $actingAs && isset($capabilityCampuses[$actingAs])
            ? $capabilityCampuses[$actingAs]
            : $this->legacyCampusIds($userId);
        $teacherId = null;
        if ($role === 'teacher' && in_array(self::CAP_TEACHER, $capabilities, true) && $campusIds !== []) {
            $teacherId = $userId;
        }
        // No capability at all = a teacher account with no campus yet: stays itself, exactly as with the flag off (#2908).
        if ($role === 'teacher' && $capabilities === []) {
            $teacherId = $userId;
        }
        return [
            'role' => $role,
            'teacher_id' => $teacherId,
            'campus_ids' => $campusIds,
            'capabilities' => $capabilities,
            'acting_as' => $actingAs,
            'capability_campus_ids' => $capabilityCampuses,
            'context_denied' => false,
        ];
    }
    public function hasCapabilityOnCampus(User $user, string $capability, int $campusId): bool
    {
        $map = $this->capabilityCampusMap($user);
        return in_array($campusId, $map[$capability] ?? [], true);
    }

    /**
     * Founder policy 3 (2026-10-22): an unrevoked director grant makes the account a director for account management,
     * whatever User.type says (a merged staff identity stays type T). Checked whether or not STAFF_MULTI_ROLE_V1 is on, so
     * turning the flag on later cannot leave such an account editable by another director. Unrevoked, not active(): while
     * the linked director is suspended the account stays protected, or someone could take it over before they come back.
     */
    public function holdsDirectorGrant(int $userId): bool
    {
        return Schema::hasTable('user_capability_grants')
            && UserCapabilityGrant::query()
                ->where('user_id', $userId)
                ->where('capability', self::CAP_DIRECTOR)
                ->whereNull('revoked_at')
                ->exists();
    }

    /**
     * @param list<int> $userIds
     * @return list<int>
     */
    public function directorGrantHolderIds(array $userIds): array
    {
        if ($userIds === [] || !Schema::hasTable('user_capability_grants')) {
            return [];
        }

        // Keep the capability and revocation predicate in sync with holdsDirectorGrant().
        return UserCapabilityGrant::query()->whereIn('user_id', $userIds)
            ->where('capability', self::CAP_DIRECTOR)->whereNull('revoked_at')
            ->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * #4433: the account is linked to one of these campuses through an approved UserCampus row (Approved = 1, or a legacy
     * NULL as in legacyCampusIds()), or through a legacy teacher_branches row at a campus where it has no UserCampus row.
     * A pending request (Approved = 0) is not a link, so it gives that campus's director no management.
     *
     * @param array<int> $campusIds
     */
    public function hasApprovedCampusLink(int $userId, array $campusIds): bool
    {
        if ($campusIds === []) {
            return false;
        }
        $approved = UserCampus::query()->where('UserID', $userId)->whereIn('CampusID', $campusIds)
            ->where(fn ($q) => $q->where('Approved', true)->orWhereNull('Approved'))->exists();

        return $approved || (Schema::hasTable('teacher_branches') && DB::table('teacher_branches')
            ->where('teacher_id', $userId)->whereIn('branch_id', $campusIds)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('UserCampus')
                ->whereColumn('UserCampus.UserID', 'teacher_branches.teacher_id')
                ->whereColumn('UserCampus.CampusID', 'teacher_branches.branch_id'))
            ->exists());
    }

    /**
     * @return array<string, list<int>>
     */
    public function capabilityCampusMap(User $user): array
    {
        $map = [
            self::CAP_DIRECTOR => [],
            self::CAP_TEACHER => [],
        ];
        $userId = (int) $user->getKey();
        $userType = (string) $user->getAttribute('type');
        if (Schema::hasTable('user_capability_grants')) {
            $rows = UserCapabilityGrant::query()
                ->where('user_id', $userId)
                ->active()
                ->get(['capability', 'campus_id', 'granted_by']);
            foreach ($rows as $row) {
                $cap = (string) $row->getAttribute('capability');
                if (!isset($map[$cap])) {
                    continue;
                }
                $map[$cap][] = (int) $row->getAttribute('campus_id');
            }
            // Linked by the director themselves (#2908): teaching campuses stay the account's own live list.
            if ($userType === 'T' && $map[self::CAP_TEACHER] === [] && $rows->whereNotNull('granted_by')->isNotEmpty()) {
                $map[self::CAP_TEACHER] = $this->legacyCampusIds($userId);
            }
        }
        // Legacy synthesis for single-role accounts (not dual-account merge).
        if ($map[self::CAP_DIRECTOR] === [] && $map[self::CAP_TEACHER] === []) {
            $campusIds = $this->legacyCampusIds($userId);
            if ($userType === 'T') {
                $map[self::CAP_TEACHER] = $campusIds;
            } elseif ($userType !== 'S' && $userType !== 'U') {
                $map[self::CAP_DIRECTOR] = $campusIds;
            }
        }
        foreach ($map as $cap => $ids) {
            $map[$cap] = array_values(array_unique(array_map('intval', $ids)));
        }
        return $map;
    }
    /**
     * "Directors of campus X" (or of any campus when $campusId is null).
     *
     * Legacy: type-D users (approved on the campus). Flag ON adds users holding an active
     * `director` grant on the campus, so a type-T survivor is not dropped from director lookups.
     * Flag OFF is exactly the legacy query.
     *
     * @return list<int>
     */
    public function directorUserIds(?int $campusId): array
    {
        $legacy = User::query()->where('type', 'D');
        if ($campusId !== null) {
            $legacy->whereIn('id', UserCampus::query()
                ->select('UserID')
                ->where('CampusID', $campusId)
                ->where('Approved', 1));
        }
        $ids = $legacy->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_merge($ids, $this->grantedDirectorUserIds($campusId))));
    }

    /**
     * Active director-grant holders only (empty when the flag is OFF or the table is absent).
     *
     * @return list<int>
     */
    public function grantedDirectorUserIds(?int $campusId): array
    {
        if (!$this->enabled() || !Schema::hasTable('user_capability_grants')) {
            return [];
        }

        return UserCapabilityGrant::query()
            ->where('capability', self::CAP_DIRECTOR)
            ->active()
            ->when($campusId !== null, fn ($q) => $q->where('campus_id', $campusId))
            // Grant holder must still exist, be a teacher/director account and not be inactive/suspended.
            ->whereExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('User')
                    ->whereColumn('User.id', 'user_capability_grants.user_id')
                    ->whereIn('User.type', ['T', 'D'])
                    ->where(function ($w) {
                        $w->whereNull('User.status')->orWhereNotIn('User.status', ['inactive', 'suspended']);
                    });
            })
            ->orderBy('user_id')
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function normalizeActingAs(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = strtolower(trim($value));
        return in_array($value, [self::CAP_DIRECTOR, self::CAP_TEACHER], true) ? $value : null;
    }
    private function legacyRoleFromType(string $type): string
    {
        if ($type === 'S') {
            return 'super_admin';
        }
        if ($type === 'T') {
            return 'teacher';
        }
        if ($type === 'U') {
            return 'pending';
        }
        return 'director';
    }
    /**
     * @return list<int>
     */
    private function legacyCampusIds(int $userId): array
    {
        return UserCampus::query()
            ->where('UserID', $userId)
            ->where(function ($q) {
                $q->where('Approved', true)->orWhereNull('Approved');
            })
            ->pluck('CampusID')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
