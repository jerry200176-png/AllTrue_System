<?php

namespace App\Http\Controllers;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\SecurityAuditEvent;
use App\Models\User;
use App\Models\UserCampus;
use App\Models\UserCapabilityGrant;
use App\Services\StaffCapabilityAuthorizer;
use App\Services\TeacherRfidAssignment;
use App\Services\TeacherScopeService;
use App\Support\PinGate;
use App\Support\Utf8mb3SearchSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProfileController extends Controller
{
    /**
     * GET /api/v1/profiles
     * Returns teachers/directors visible to the authenticated user's campus.
     */
    public function index(Request $request)
    {
        // #5776: the course form's teacher picker for a partner teaching campus. Widened to that one campus only when
        // the server confirms the partner pair for the student's campus; id and name only.
        if ($request->has('teaching_campus_id')) {
            $campusId = \App\Support\TeachingCampus::pickerCampus($request);

            return $campusId === null
                ? response()->json(['message' => 'Forbidden'], 403)
                : response()->json(\App\Support\TeachingCampus::teacherOptions($campusId));
        }

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        // TD-066：老師管理頁為 #769 D2 受保護頁，但其資料端點被多頁共用，無法以
        // require_pin 整路擋（會誤傷下拉用途）。改在控制器層做欄位級遮罩：未通過
        // PIN（且非 super_admin、已設 PIN）時，隱去老師 PII（phone/line_id/rfid）。
        // soft：未設 PIN 者為 true → 零回歸。下拉頁本就不讀這些欄位，不受影響。
        $pinUnlocked = PinGate::isUnlocked($request);

        $query = User::query()->whereIn('type', ['T', 'D', 'S']);

        // Filter by single id.
        $requestedId = $request->filled('id') ? (int) $request->input('id') : null;
        if ($requestedId !== null) {
            $query->where('id', $requestedId);
        }
        $readsSelf = $requestedId !== null && $this->isCaller($request, $requestedId);

        // Filter by campus: show users linked via UserCampus or (for teachers) teacher_branches.
        // #4460: ?id= gets the same scope as the list (only the caller's own profile is exempt), so below super_admin an id
        // outside the caller's campuses finds nothing, like an id that does not exist. An empty scope matches no one.
        if ($role !== 'super_admin' && !$readsSelf) {
            $query->where(function ($q) use ($campusIds, $request) {
                $q->whereIn('id', function ($sub) use ($campusIds) {
                    $sub->select('UserID')
                        ->from('UserCampus')
                        ->whereIn('CampusID', $campusIds);
                });
                // Fallback: teachers may only have teacher_branches (e.g. legacy data)
                if (Schema::hasTable('teacher_branches')) {
                    $q->orWhere(function ($q2) use ($campusIds) {
                        $q2->where('User.type', 'T')
                            ->whereIn('id', function ($sub) use ($campusIds) {
                                $sub->select('teacher_id')
                                    ->from('teacher_branches')
                                    ->whereIn('branch_id', $campusIds);
                            });
                    });
                }
            });
        }

        // Optional: filter to teachers that have this branch (main or cross-branch)
        if ($request->filled('branch_id')) {
            $branchId = (int) $request->input('branch_id');
            $query->where(function ($q) use ($branchId) {
                $q->whereExists(function ($sub) use ($branchId) {
                    $sub->select(DB::raw(1))
                        ->from('UserCampus')
                        ->whereColumn('UserCampus.UserID', 'User.id')
                        ->where('UserCampus.CampusID', $branchId);
                });
                // Fallback: teacher_branches so teachers without UserCampus still show
                if (Schema::hasTable('teacher_branches')) {
                    $q->orWhereExists(function ($sub) use ($branchId) {
                        $sub->select(DB::raw(1))
                            ->from('teacher_branches')
                            ->whereColumn('teacher_branches.teacher_id', 'User.id')
                            ->where('teacher_branches.branch_id', $branchId);
                    });
                }
            });
        }

        if ($request->filled('username__ilike')) {
            Utf8mb3SearchSanitizer::applyLike($query, 'Name', $request->input('username__ilike'));
        }

        // Search by name or phone (q)
        if ($request->filled('q')) {
            $q = $request->input('q');
            $nameTerm = Utf8mb3SearchSanitizer::forLike((string) $q);
            $query->where(function ($qry) use ($q, $nameTerm) {
                if ($nameTerm !== '') {
                    $qry->where('User.Name', 'like', '%' . $nameTerm . '%');
                }
                $qry->orWhere('User.phone', 'like', '%' . $q . '%');
            });
        }

        // Filter by status
        if ($request->filled('status')) {
            $query->where('User.status', $request->input('status'));
        }

        // Filter by teachable subject (teacher_subjects)
        if ($request->filled('subject_id') && Schema::hasTable('teacher_subjects')) {
            $query->whereExists(function ($sub) use ($request) {
                $sub->select(DB::raw(1))
                    ->from('teacher_subjects')
                    ->whereColumn('teacher_subjects.teacher_id', 'User.id')
                    ->where('teacher_subjects.subject_id', (int) $request->input('subject_id'));
            });
        }

        // Filter by role (teacher/director/super_admin) — maps to type column
        if ($request->filled('role')) {
            $roleMap = ['teacher' => 'T', 'director' => 'D', 'super_admin' => 'S'];
            $typeFilter = $roleMap[$request->input('role')] ?? null;
            if ($typeFilter) {
                $query->where('type', $typeFilter);
            }
        }

        $isSingle = $request->boolean('single');
        $perPage  = $request->input('per_page');
        // #4433: campuses whose pending links the caller may approve or reject (null = every campus, super_admin). The
        // decide endpoints are director-only, so any other role (a teacher reading this list) gets none.
        $reviewScope = match ($role) {
            'super_admin' => null,
            'director' => array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])),
            default => [],
        };

        // Pre-load branch assignments for all users
        $allCampusRows = DB::table('UserCampus')->get()->groupBy('UserID');

        // The same grant predicate used for account writes, fetched once for the returned teachers.
        $grantHolders = function ($users) use ($role) {
            if ($role === 'super_admin') return [];
            $ids = $users->where('type', 'T')->pluck('id')->map(fn ($id) => (int) $id)->all();
            return array_fill_keys(app(StaffCapabilityAuthorizer::class)->directorGrantHolderIds($ids), true);
        };

        $buildTeacherExtras = function ($userCollection) {
            $userIds = $userCollection->pluck('id')->all();
            $teacherIds = $userCollection->where('type', 'T')->pluck('id')->all();
            $extras = [];
            foreach ($userIds as $uid) {
                $extras[$uid] = ['phone' => '', 'line_id' => '', 'rfid' => '', 'subject_ids' => [], 'subject_names' => [], 'subject_level_scopes' => []];
            }
            if (empty($teacherIds)) {
                return $extras;
            }
            $tsRows = Schema::hasTable('teacher_subjects')
                ? DB::table('teacher_subjects')->whereIn('teacher_id', $teacherIds)->get()->groupBy('teacher_id')
                : collect();
            $allSubjectIds = $tsRows->flatten(1)->pluck('subject_id')->unique()->all();
            $subjectNames = empty($allSubjectIds)
                ? []
                : DB::table('Subject')->whereIn('id', $allSubjectIds)->pluck('Subject_Name', 'id')->all();
            $ucByTeacher = collect();
            if (Schema::hasColumn('UserCampus', 'RFID')) {
                $ucByTeacher = DB::table('UserCampus')->whereIn('UserID', $teacherIds)->get()->groupBy('UserID');
            }
            $userRows = DB::table('User')->whereIn('id', $teacherIds)->get()->keyBy('id');
            $hasUserLineId = Schema::hasColumn('User', 'LineID');
            foreach ($teacherIds as $tid) {
                $u = $userRows->get($tid);
                $extras[$tid]['phone'] = $u->phone ?? '';
                $extras[$tid]['line_id'] = $hasUserLineId ? ($u->LineID ?? '') : '';
                $byBranch = [];
                foreach ($ucByTeacher->get($tid, collect()) as $ucRow) {
                    $r = isset($ucRow->RFID) ? trim((string) $ucRow->RFID) : '';
                    if ($r !== '') {
                        $byBranch[(string) (int) $ucRow->CampusID] = $r;
                    }
                }
                $extras[$tid]['rfid_by_branch'] = $byBranch;
                $displayRfid = '';
                if (!empty($byBranch)) {
                    $displayRfid = (string) reset($byBranch);
                }
                $extras[$tid]['rfid'] = $displayRfid;
                $ids = $tsRows->get($tid, collect())->pluck('subject_id')->all();
                $extras[$tid]['subject_ids'] = array_map('intval', $ids);
                $extras[$tid]['subject_names'] = array_values(array_map(fn($id) => $subjectNames[$id] ?? (string) $id, $ids));
            }
            $scopeMap = TeacherScopeService::getScopesForTeachers($teacherIds);
            foreach ($teacherIds as $tid) {
                $extras[$tid]['subject_level_scopes'] = $scopeMap[$tid] ?? [];
            }
            return $extras;
        };

        // .single() — return one object directly
        if ($isSingle) {
            $user = $query->first();
            if (!$user) return response()->json(['error' => ['message' => 'Not found']], 404);
            $teacherExtras = $buildTeacherExtras(collect([$user]));
            $holders = $grantHolders(collect([$user]));
            $allCampusRowsForSingle = DB::table('UserCampus')->get()->groupBy('UserID');
            $out = [
                'id'              => $user->id,
                'username'        => $user->Name,
                'account'         => $user->LoginName,
                'email'           => $user->LoginName,
                'role'            => match ($user->type) { 'S' => 'super_admin', 'T' => 'teacher', default => 'director' },
                'branch_id'       => $allCampusRowsForSingle->get($user->id, collect())->isNotEmpty() ? (int) $allCampusRowsForSingle->get($user->id)->first()->CampusID : null,
                'branch_ids'      => $allCampusRowsForSingle->get($user->id, collect())->pluck('CampusID')->map(fn($id) => (int)$id)->values()->all(),
                'status'          => $user->status ?? 'active',
                'employment_type' => $user->employment_type ?? 'full_time',
                'phone'           => $user->phone,
                'teaching_session_count' => $user->TeachingSessionCount ?? 0,
            ];
            if ($user->type === 'T' && isset($teacherExtras[$user->id])) {
                $out['phone'] = $teacherExtras[$user->id]['phone'] ?: $user->phone;
                $out['line_id'] = $teacherExtras[$user->id]['line_id'];
                $out['rfid'] = $teacherExtras[$user->id]['rfid'];
                $out['rfid_by_branch'] = $teacherExtras[$user->id]['rfid_by_branch'] ?? [];
                $out['subject_ids'] = $teacherExtras[$user->id]['subject_ids'];
                $out['subject_names'] = $teacherExtras[$user->id]['subject_names'];
                $out['subject_level_scopes'] = $teacherExtras[$user->id]['subject_level_scopes'] ?? [];
            }
            $out += $this->directorGrantManagementHint($request, $user, $holders);
            return response()->json(self::redactTeacherPii($out, $pinUnlocked));
        }

        $countBeforeGet = $query->count();

        // Fallback: when listing teachers with branch_id and result is empty, return all teachers visible to this director (ignore branch filter) so list is not empty
        if (
            $perPage === 'all'
            && $countBeforeGet === 0
            && $request->filled('branch_id')
            && $request->input('role') === 'teacher'
            && !$request->boolean('strict_branch')
            && !empty($campusIds)
        ) {
            $fallbackQuery = User::query()->where('type', 'T');
            $fallbackQuery->where(function ($q) use ($campusIds) {
                $q->whereIn('id', function ($sub) use ($campusIds) {
                    $sub->select('UserID')->from('UserCampus')->whereIn('CampusID', $campusIds);
                });
                if (Schema::hasTable('teacher_branches')) {
                    $q->orWhereIn('id', function ($sub) use ($campusIds) {
                        $sub->select('teacher_id')->from('teacher_branches')->whereIn('branch_id', $campusIds);
                    });
                }
            });
            if ($request->filled('q')) {
                $q = $request->input('q');
                $fallbackQuery->where(function ($qry) use ($q) {
                    $qry->where('User.Name', 'like', '%' . $q . '%')
                        ->orWhere('User.phone', 'like', '%' . $q . '%');
                });
            }
            if ($request->filled('status')) {
                $fallbackQuery->where('User.status', $request->input('status'));
            }
            if ($request->filled('subject_id') && Schema::hasTable('teacher_subjects')) {
                $fallbackQuery->whereExists(function ($sub) use ($request) {
                    $sub->select(DB::raw(1))->from('teacher_subjects')->whereColumn('teacher_subjects.teacher_id', 'User.id')->where('teacher_subjects.subject_id', (int) $request->input('subject_id'));
                });
            }
            $query = $fallbackQuery;
        }

        if ($perPage === 'all') {
            $users = $query->get();
            $teacherExtras = $buildTeacherExtras($users);
            $holders = $grantHolders($users);
            $users->transform(function ($user) use ($allCampusRows, $teacherExtras, $pinUnlocked, $reviewScope, $request, $holders) {
                $campusRows = $allCampusRows->get($user->id, collect());
                $out = [
                    'id'              => $user->id,
                    'username'        => $user->Name,
                    'account'         => $user->LoginName,
                    'email'           => $user->LoginName,
                    'role'            => match ($user->type) { 'S' => 'super_admin', 'T' => 'teacher', default => 'director' },
                    'branch_id'       => $campusRows->isNotEmpty() ? (int) $campusRows->first()->CampusID : null,
                    'branch_ids'      => $campusRows->pluck('CampusID')->map(fn($id) => (int)$id)->values()->all(),
                    'status'          => $user->status ?? 'active',
                    'employment_type' => $user->employment_type ?? 'full_time',
                    'phone'           => $user->phone,
                    'teaching_session_count' => $user->TeachingSessionCount ?? 0,
                ] + $this->campusLinkReview($request, $user, $campusRows, $reviewScope);
                if ($user->type === 'T' && isset($teacherExtras[$user->id])) {
                    $out['phone'] = $teacherExtras[$user->id]['phone'] ?: $user->phone;
                    $out['line_id'] = $teacherExtras[$user->id]['line_id'];
                    $out['rfid'] = $teacherExtras[$user->id]['rfid'];
                    $out['rfid_by_branch'] = $teacherExtras[$user->id]['rfid_by_branch'] ?? [];
                    $out['subject_ids'] = $teacherExtras[$user->id]['subject_ids'];
                    $out['subject_names'] = $teacherExtras[$user->id]['subject_names'];
                    $out['subject_level_scopes'] = $teacherExtras[$user->id]['subject_level_scopes'] ?? [];
                }
                return self::redactTeacherPii($out + $this->directorGrantManagementHint($request, $user, $holders), $pinUnlocked);
            });
        } else {
            $users = $query->paginate(min((int) ($perPage ?? 50), 200));
            $teacherExtras = $buildTeacherExtras($users->getCollection());
            $holders = $grantHolders(collect($users->items()));
            $users->getCollection()->transform(function ($user) use ($allCampusRows, $teacherExtras, $pinUnlocked, $reviewScope, $request, $holders) {
                $campusRows = $allCampusRows->get($user->id, collect());
                $out = [
                    'id'              => $user->id,
                    'username'        => $user->Name,
                    'account'         => $user->LoginName,
                    'email'           => $user->LoginName,
                    'role'            => match ($user->type) { 'S' => 'super_admin', 'T' => 'teacher', default => 'director' },
                    'branch_id'       => $campusRows->isNotEmpty() ? (int) $campusRows->first()->CampusID : null,
                    'branch_ids'      => $campusRows->pluck('CampusID')->map(fn($id) => (int)$id)->values()->all(),
                    'status'          => $user->status ?? 'active',
                    'employment_type' => $user->employment_type ?? 'full_time',
                    'phone'           => $user->phone,
                    'teaching_session_count' => $user->TeachingSessionCount ?? 0,
                ] + $this->campusLinkReview($request, $user, $campusRows, $reviewScope);
                if ($user->type === 'T' && isset($teacherExtras[$user->id])) {
                    $out['phone'] = $teacherExtras[$user->id]['phone'] ?: $user->phone;
                    $out['line_id'] = $teacherExtras[$user->id]['line_id'];
                    $out['rfid'] = $teacherExtras[$user->id]['rfid'];
                    $out['rfid_by_branch'] = $teacherExtras[$user->id]['rfid_by_branch'] ?? [];
                    $out['subject_ids'] = $teacherExtras[$user->id]['subject_ids'];
                    $out['subject_names'] = $teacherExtras[$user->id]['subject_names'];
                    $out['subject_level_scopes'] = $teacherExtras[$user->id]['subject_level_scopes'] ?? [];
                }
                return self::redactTeacherPii($out + $this->directorGrantManagementHint($request, $user, $holders), $pinUnlocked);
            });
        }

        return response()->json($perPage === 'all' ? $users : $users);
    }

    /**
     * TD-066：未通過 PIN 時遮罩老師敏感 PII（phone / line_id / rfid）。
     * unlocked=true（super_admin、未設 PIN、或已驗證）→ 原樣回傳。
     * 只動 PII 欄位，id/name/subject 等照常，下拉用途不受影響。
     */
    private static function redactTeacherPii(array $out, bool $unlocked): array
    {
        if ($unlocked) {
            return $out;
        }
        if (array_key_exists('phone', $out)) {
            $out['phone'] = '';
        }
        if (array_key_exists('line_id', $out)) {
            $out['line_id'] = '';
        }
        if (array_key_exists('rfid', $out)) {
            $out['rfid'] = '';
        }
        if (array_key_exists('rfid_by_branch', $out)) {
            $out['rfid_by_branch'] = [];
        }
        return $out;
    }

    /**
     * #4433: pending campus links are the rows the pending_teachers badge counts (UserCampus.Approved = 0; a legacy NULL
     * counts as approved). approvable_branch_ids is the subset in the caller's campuses: that campus's director decides it.
     *
     * @param mixed $user the listed User row
     * @param array<int>|null $scope null = super_admin (every campus)
     * @return array<string, array<int, int>> pending_branch_ids, approvable_branch_ids
     */
    private function campusLinkReview(Request $request, $user, \Illuminate\Support\Collection $campusRows, ?array $scope): array
    {
        $pending = $campusRows
            ->filter(fn ($row) => isset($row->Approved) && !(bool) $row->Approved)
            ->map(fn ($row) => (int) $row->CampusID)->unique()->values()->all();
        // Same refusals as decideCampusLink(): only a teacher, never the caller, and below super_admin no director-grant holder.
        $approvable = (string) ($user->type ?? '') === 'T' && !$this->isCaller($request, (int) $user->id)
            ? ($scope === null ? $pending : array_values(array_intersect($pending, $scope)))
            : [];
        if ($approvable !== [] && $scope !== null && app(StaffCapabilityAuthorizer::class)->holdsDirectorGrant((int) $user->id)) {
            $approvable = [];
        }

        return ['pending_branch_ids' => $pending, 'approvable_branch_ids' => $approvable];
    }

    private function getTeacherExtra(int $userId): array
    {
        $user = DB::table('User')->where('id', $userId)->first();
        $subjectIds = [];
        if (Schema::hasTable('teacher_subjects')) {
            $subjectIds = DB::table('teacher_subjects')->where('teacher_id', $userId)->pluck('subject_id')->all();
        }
        $subjectNames = [];
        if (!empty($subjectIds)) {
            $names = DB::table('Subject')->whereIn('id', $subjectIds)->pluck('Subject_Name', 'id')->all();
            $subjectNames = array_values(array_map(fn($id) => $names[$id] ?? (string) $id, $subjectIds));
        }
        $rfidByBranch = [];
        if (Schema::hasColumn('UserCampus', 'RFID')) {
            foreach (DB::table('UserCampus')->where('UserID', $userId)->get() as $ucRow) {
                $r = isset($ucRow->RFID) ? trim((string) $ucRow->RFID) : '';
                if ($r !== '') {
                    $rfidByBranch[(string) (int) $ucRow->CampusID] = $r;
                }
            }
        }
        $displayRfid = '';
        if (!empty($rfidByBranch)) {
            $displayRfid = (string) reset($rfidByBranch);
        }

        $scopes = TeacherScopeService::getScopesForTeachers([(int) $userId]);
        $subjectLevelScopes = $scopes[(int) $userId] ?? [];

        return [
            'phone'        => $user->phone ?? '',
            'line_id'      => Schema::hasColumn('User', 'LineID') ? ($user->LineID ?? '') : '',
            'rfid'         => $displayRfid,
            'rfid_by_branch' => $rfidByBranch,
            'subject_ids'   => array_map('intval', $subjectIds),
            'subject_names' => $subjectNames,
            'subject_level_scopes' => $subjectLevelScopes,
        ];
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name'           => 'required|string|max:64',
            'account'        => 'nullable|string|max:128|required_without:email',
            'email'          => 'nullable|string|max:128|required_without:account',
            'password'       => 'required|string|min:8|max:128',
            'role'           => 'nullable|string|in:teacher,director',
            'campus_id'      => 'nullable|integer',
            'branch_id'      => 'nullable|integer',
            'multi_branches' => 'nullable|array',
            'multi_branches.*' => 'integer',
            'status'         => 'nullable|string|in:active,pending,suspended',
            'phone'          => 'nullable|string|max:32',
            'line_id'        => 'nullable|string|max:128',
            'subject_ids'    => 'nullable|array',
            'subject_ids.*'  => 'integer',
            'subject_level_scopes' => 'nullable|array',
            'subject_level_scopes.*.subject_id' => 'required_with:subject_level_scopes|integer|min:1',
            'subject_level_scopes.*.level' => 'required_with:subject_level_scopes|string|in:elementary,junior,high',
            'allow_duplicate_name' => 'nullable|boolean',
        ]);
        // Below super_admin: teachers only, created in one of the caller's campuses (as bulkTeachers()).
        if ((string) $request->attributes->get('auth_role') !== 'super_admin') {
            if (($data['role'] ?? 'teacher') === 'director') {
                return response()->json(['message' => '主任帳號請由超級管理員建立'], 403);
            }
            $callerCampusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
            // The main campus must be one the caller manages (the caller then manages the new teacher). #4433 (Founder
            // policy 1): an extra campus the caller doesn't manage is created pending, for that campus's director.
            $mainCampus = $data['campus_id'] ?? $data['branch_id'] ?? null;
            if ($mainCampus !== null && (int) $mainCampus !== 0 && !in_array((int) $mainCampus, $callerCampusIds, true)) {
                return response()->json(['message' => '無權限在此分校建立帳號'], 403);
            }
            if (!Schema::hasColumn('UserCampus', 'Approved')) {
                foreach ((array) ($data['multi_branches'] ?? []) as $extra) {
                    if ((int) $extra !== 0 && !in_array((int) $extra, $callerCampusIds, true)) {
                        return response()->json(['message' => '無權限在此分校建立帳號'], 403); // no column to hold a pending link
                    }
                }
            }
        }
        $approvedHere = fn (int $campusId): bool => (string) $request->attributes->get('auth_role') === 'super_admin'
            || in_array($campusId, array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])), true);
        $loginName = trim((string) ($data['account'] ?? $data['email'] ?? ''));
        if ($loginName === '') {
            return response()->json(['message' => '帳號不可空白'], 422);
        }
        $normalizedPhone = preg_replace('/\D+/', '', (string) ($data['phone'] ?? ''));
        if ($normalizedPhone === '') {
            $normalizedPhone = null;
        }

        // R99 (in-app #219/#223) root-cause prevention: two teacher accounts sharing a
        // display name is exactly what let a course silently disappear from the calendar
        // (SmartCalendar merges same-name accounts into one visible column, but a course
        // tagged to the "losing" duplicate falls out of it). Block silent creation of a
        // second active teacher with the same name; require an explicit override so this
        // stays a deliberate choice, not an onboarding accident.
        if (($data['role'] ?? 'teacher') === 'teacher' && empty($data['allow_duplicate_name'])) {
            $duplicateName = trim((string) $data['name']);
            $existingSameName = $duplicateName !== ''
                ? User::where('type', 'T')->where('status', '!=', 'inactive')->where('Name', $duplicateName)->first()
                : null;
            if ($existingSameName) {
                return response()->json([
                    'message' => "已有同名老師帳號（帳號：{$existingSameName->LoginName}），可能是同一人重複建立。若確定要建立另一個獨立帳號，請再次送出並加上 allow_duplicate_name=true。",
                    'code' => 'DUPLICATE_TEACHER_NAME',
                    'existing_teacher_id' => $existingSameName->id,
                ], 409);
            }
        }

        $type = match ($data['role'] ?? 'teacher') {
            'director' => 'D',
            default    => 'T',
        };

        if (User::where('LoginName', $loginName)->exists()) {
            return response()->json(['message' => '此帳號已存在'], 409);
        }

        $attributes = [
            'LoginName' => $loginName,
            'Name'      => $data['name'],
            'PSW'       => password_hash($data['password'], PASSWORD_DEFAULT),
            'type'      => $type,
            'status'   => $data['status'] ?? 'active',
            'phone'    => $normalizedPhone,
        ];
        if (Schema::hasColumn('User', 'LineID')) {
            $attributes['LineID'] = $data['line_id'] ?? null;
        }
        if (Schema::hasColumn('User', 'PasswordSetByUserID')) {
            $attributes['PasswordSetByUserID'] = $request->attributes->get('auth_user')?->id;
        }

        $user = User::create($attributes);

        $campusId = $data['campus_id'] ?? $data['branch_id'] ?? null;
        if (!$campusId) {
            $campusIds = $request->attributes->get('auth_campus_ids', []);
            $campusId = $campusIds[0] ?? null;
        }
        if ($campusId) {
            UserCampus::firstOrCreate([
                'UserID'   => $user->id,
                'CampusID' => $campusId,
            ], ['Approved' => true]);
        }

        if (isset($data['multi_branches']) && is_array($data['multi_branches'])) {
            $mainBranch = $campusId;
            $allBranches = array_unique(array_merge(array_filter([$mainBranch]), $data['multi_branches']));
            foreach ($allBranches as $bid) {
                if ($bid) {
                    if ($approvedHere((int) $bid) && Schema::hasTable('teacher_branches')) { // no legacy mirror for a pending request
                        DB::table('teacher_branches')->insertOrIgnore(['teacher_id' => $user->id, 'branch_id' => (int) $bid]);
                    }
                    UserCampus::firstOrCreate(['UserID' => $user->id, 'CampusID' => (int) $bid], ['Approved' => $approvedHere((int) $bid)]);
                }
            }
        }

        if ($type === 'T' && !empty($data['subject_ids']) && Schema::hasTable('teacher_subjects')) {
            foreach (array_unique($data['subject_ids']) as $sid) {
                if ($sid) {
                    DB::table('teacher_subjects')->insertOrIgnore(['teacher_id' => $user->id, 'subject_id' => (int) $sid]);
                }
            }
        }
        if ($type === 'T' && array_key_exists('subject_level_scopes', $data)) {
            TeacherScopeService::replaceScopes((int) $user->id, (array) ($data['subject_level_scopes'] ?? []));
        }

        $user->setAttribute('username', $user->Name);
        return response()->json($user, 201);
    }

    public function bulkTeachers(Request $request)
    {
        $data = $request->validate([
            'default_branch_id' => 'nullable|integer',
            'teachers' => 'required|array|min:1|max:300',
            'teachers.*.name' => 'required|string|max:64',
            'teachers.*.account' => 'nullable|string|max:128',
            'teachers.*.email' => 'nullable|string|max:128',
            'teachers.*.branch_id' => 'nullable|integer',
            'teachers.*.multi_branches' => 'nullable|array',
            'teachers.*.multi_branches.*' => 'integer',
            'teachers.*.phone' => 'nullable|string|max:32',
            'teachers.*.line_id' => 'nullable|string|max:128',
            'teachers.*.subject_ids' => 'nullable|array',
            'teachers.*.subject_ids.*' => 'integer',
            'teachers.*.status' => 'nullable|string|in:active,pending,suspended',
        ]);

        $authUser = $request->attributes->get('auth_user');
        $authCampusIds = array_values(array_unique(array_map('intval', (array) ($request->attributes->get('auth_campus_ids', [])))));
        $enforceCampusScope = !empty($authCampusIds);

        $teachers = $data['teachers'] ?? [];
        $defaultBranchId = isset($data['default_branch_id'])
            ? (int) $data['default_branch_id']
            : ($authCampusIds[0] ?? null);

        $branchIdsForValidation = [];
        if (!empty($defaultBranchId)) {
            $branchIdsForValidation[] = (int) $defaultBranchId;
        }
        foreach ($teachers as $row) {
            if (!empty($row['branch_id'])) {
                $branchIdsForValidation[] = (int) $row['branch_id'];
            }
            foreach ((array) ($row['multi_branches'] ?? []) as $branchId) {
                if (!empty($branchId)) {
                    $branchIdsForValidation[] = (int) $branchId;
                }
            }
        }

        $branchIdsForValidation = array_values(array_unique(array_filter($branchIdsForValidation)));
        $existingCampusLookup = [];
        if (!empty($branchIdsForValidation)) {
            $existingCampusIds = Campus::query()
                ->whereIn('id', $branchIdsForValidation)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $existingCampusLookup = array_fill_keys($existingCampusIds, true);
        }

        $created = [];
        $failed = [];

        foreach ($teachers as $index => $row) {
            $rowNumber = $index + 1;
            $loginName = trim((string) ($row['account'] ?? $row['email'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            $branchId = isset($row['branch_id']) ? (int) $row['branch_id'] : $defaultBranchId;

            if ($loginName === '') {
                $failed[] = [
                    'row' => $rowNumber,
                    'account' => '',
                    'error' => '帳號不可空白',
                ];
                continue;
            }

            if ($branchId === null || $branchId <= 0) {
                $failed[] = [
                    'row' => $rowNumber,
                    'account' => $loginName,
                    'error' => '請提供有效主分校',
                ];
                continue;
            }

            if (!isset($existingCampusLookup[$branchId])) {
                $failed[] = [
                    'row' => $rowNumber,
                    'account' => $loginName,
                    'error' => '主分校不存在',
                ];
                continue;
            }

            if ($enforceCampusScope && !in_array($branchId, $authCampusIds, true)) {
                $failed[] = [
                    'row' => $rowNumber,
                    'account' => $loginName,
                    'error' => '主分校不在可操作範圍',
                ];
                continue;
            }

            $multiBranches = array_values(array_unique(array_map('intval', (array) ($row['multi_branches'] ?? []))));
            $multiBranches = array_values(array_filter($multiBranches, fn ($id) => $id > 0 && $id !== $branchId));

            $invalidMultiBranch = null;
            foreach ($multiBranches as $branch) {
                if (!isset($existingCampusLookup[$branch])) {
                    $invalidMultiBranch = '跨校分校不存在';
                    break;
                }
                if ($enforceCampusScope && !in_array($branch, $authCampusIds, true)) {
                    $invalidMultiBranch = '跨校分校不在可操作範圍';
                    break;
                }
            }
            if ($invalidMultiBranch !== null) {
                $failed[] = [
                    'row' => $rowNumber,
                    'account' => $loginName,
                    'error' => $invalidMultiBranch,
                ];
                continue;
            }

            $status = $row['status'] ?? 'active';
            $subjectIds = array_values(array_unique(array_filter(array_map('intval', (array) ($row['subject_ids'] ?? [])))));
            $normalizedPhone = preg_replace('/\D+/', '', (string) ($row['phone'] ?? ''));
            $normalizedPhone = $normalizedPhone === '' ? null : $normalizedPhone;
            $lineId = trim((string) ($row['line_id'] ?? ''));
            $initialPassword = $this->generateInitialPassword();

            try {
                $user = DB::transaction(function () use ($authUser, $branchId, $initialPassword, $lineId, $loginName, $multiBranches, $name, $normalizedPhone, $status, $subjectIds) {
                    $existsConflict = User::query()
                        ->where('LoginName', $loginName)
                        ->whereIn('type', ['T', 'S', 'A', 'U'])
                        ->exists();

                    if ($existsConflict) {
                        throw new \RuntimeException('此帳號已存在');
                    }

                    $attributes = [
                        'LoginName' => $loginName,
                        'Name' => $name,
                        'PSW' => password_hash($initialPassword, PASSWORD_DEFAULT),
                        'type' => 'T',
                        'status' => $status,
                        'phone' => $normalizedPhone,
                    ];
                    if (Schema::hasColumn('User', 'LineID')) {
                        $attributes['LineID'] = $lineId !== '' ? $lineId : null;
                    }

                    if (Schema::hasColumn('User', 'MustChangePassword')) {
                        $attributes['MustChangePassword'] = true;
                    }
                    if (Schema::hasColumn('User', 'PasswordChangedAt')) {
                        $attributes['PasswordChangedAt'] = null;
                    }
                    if (Schema::hasColumn('User', 'PasswordSetByUserID')) {
                        $attributes['PasswordSetByUserID'] = $authUser?->id;
                    }

                    $user = User::create($attributes);

                    $approvedAttr = Schema::hasColumn('UserCampus', 'Approved') ? ['Approved' => true] : [];
                    UserCampus::firstOrCreate(
                        ['UserID' => $user->id, 'CampusID' => $branchId],
                        $approvedAttr
                    );

                    foreach ($multiBranches as $multiBranchId) {
                        UserCampus::firstOrCreate(
                            ['UserID' => $user->id, 'CampusID' => $multiBranchId],
                            $approvedAttr
                        );
                    }

                    if (Schema::hasTable('teacher_branches')) {
                        $allBranches = array_values(array_unique(array_merge([$branchId], $multiBranches)));
                        foreach ($allBranches as $branch) {
                            DB::table('teacher_branches')->insertOrIgnore([
                                'teacher_id' => $user->id,
                                'branch_id' => $branch,
                            ]);
                        }
                    }

                    if (!empty($subjectIds) && Schema::hasTable('teacher_subjects')) {
                        foreach ($subjectIds as $subjectId) {
                            DB::table('teacher_subjects')->insertOrIgnore([
                                'teacher_id' => $user->id,
                                'subject_id' => $subjectId,
                            ]);
                        }
                    }

                    return $user;
                });

                $created[] = [
                    'row' => $rowNumber,
                    'user_id' => (int) $user->id,
                    'name' => $name,
                    'account' => $loginName,
                    'branch_id' => $branchId,
                    'initial_password' => $initialPassword,
                    'must_change_password' => true,
                ];
            } catch (\Throwable $e) {
                $failed[] = [
                    'row' => $rowNumber,
                    'account' => $loginName,
                    'error' => $e->getMessage() ?: '建立失敗',
                ];
            }
        }

        $response = [
            'message' => '批次建立完成',
            'created' => $created,
            'failed' => $failed,
            'summary' => [
                'total' => count($teachers),
                'created' => count($created),
                'failed' => count($failed),
            ],
        ];

        $statusCode = count($created) > 0 ? 201 : 422;
        return response()->json($response, $statusCode);
    }

    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);
        // Same target rule as resetPassword() and destroy(): below super_admin, only teachers the caller manages.
        if ((string) $request->attributes->get('auth_role') !== 'super_admin'
            && ((string) $user->type !== 'T' || !$this->canManageTeacher($request, (int) $user->id))) {
            return response()->json(['message' => '無權限修改此帳號'], 403);
        }
        $input = $request->validate([
            'username'        => 'nullable|string|max:64',
            'name'            => 'nullable|string|max:64',
            'account'         => 'nullable|string|max:128',
            'email'           => 'nullable|string|max:128',
            'password'        => 'nullable|string|min:8|max:128',
            'employment_type' => 'nullable|string|max:32',
            'status'          => 'nullable|string|in:active,pending,suspended',
            'phone'           => 'nullable|string|max:32',
            'line_id'         => 'nullable|string|max:128',
            'rfid'            => 'nullable|string|max:128',
            'rfid_by_branch'  => 'nullable|array',
            'rfid_by_branch.*' => 'nullable|string|max:32',
            'branch_id'       => 'nullable|integer',
            'multi_branches'  => 'nullable|array',
            'multi_branches.*'=> 'integer',
            'subject_ids'     => 'nullable|array',
            'subject_ids.*'   => 'integer',
            'subject_level_scopes' => 'sometimes|nullable|array',
            'subject_level_scopes.*.subject_id' => 'required_with:subject_level_scopes|integer|min:1',
            'subject_level_scopes.*.level' => 'required_with:subject_level_scopes|string|in:elementary,junior,high',
        ]);

        $newLoginName = trim((string) ($input['account'] ?? $input['email'] ?? ''));
        if ($newLoginName !== '') {
            $exists = User::where('LoginName', $newLoginName)
                ->where('id', '!=', $user->id)
                ->whereIn('type', $this->conflictingTypesForLoginName((string) $user->type))
                ->exists();
            if ($exists) {
                return response()->json(['message' => '此帳號已存在'], 409);
            }
            $user->LoginName = $newLoginName;
        }

        if (!empty($input['username'])) {
            $user->Name = $input['username'];
        }
        if (!empty($input['name'])) {
            $user->Name = $input['name'];
        }
        $endTargetSessions = false;
        if (!empty($input['password'])) {
            $user->PSW = password_hash($input['password'], PASSWORD_DEFAULT);
            $endTargetSessions = !$this->isCaller($request, (int) $user->id);
            if (Schema::hasColumn('User', 'PasswordSetByUserID')) {
                $user->PasswordSetByUserID = $request->attributes->get('auth_user')?->id;
            }
        }
        if (isset($input['employment_type']) && Schema::hasColumn('User', 'employment_type')) {
            $user->employment_type = $input['employment_type'];
        }
        $wasPending = (string) ($user->status ?? '') === 'pending';
        if (isset($input['status']) && Schema::hasColumn('User', 'status')) {
            $user->status = $input['status'];
        }
        $hasPhoneInput = array_key_exists('phone', $input);
        $normalizedPhone = null;
        if ($hasPhoneInput) {
            $digits = preg_replace('/\D+/', '', (string) ($input['phone'] ?? ''));
            $normalizedPhone = $digits !== '' ? $digits : null;
        }
        if ($hasPhoneInput && Schema::hasColumn('User', 'phone')) {
            $user->phone = $normalizedPhone;
        }
        if (array_key_exists('line_id', $input) && Schema::hasColumn('User', 'LineID')) {
            $lineId = trim((string) ($input['line_id'] ?? ''));
            $user->LineID = $lineId !== '' ? $lineId : null;
        }
        // One save, one transaction: account fields, campus links, cards, subjects and scopes land together or not at all
        // (#3758: a refused card used to arrive after the campus links were already changed).
        $cardCampuses = TeacherRfidAssignment::campuses($user, $input);
        $statusChanged = $user->isDirty('status');
        DB::beginTransaction();
        try {
            if ($cardCampuses && !TeacherRfidAssignment::lockCurrent($user, $cardCampuses)) {
                DB::rollBack();

                return response()->json(['message' => '老師的帳號或分校已異動，請重新整理再試。'], 409);
            }
            DB::transaction(function () use ($request, $user, $endTargetSessions) {
                $user->save();
                if ($endTargetSessions) {
                    $this->endSessionsAfterAdminPasswordChange($request, $user, 'admin_password_set', 'profiles.update');
                }
            });

            // #4433 (Founder policy 1): a campus link is approved only by that campus's director; super_admin approves any;
            // nobody approves their own. A campus new to this teacher that the caller may not approve is created pending.
            $hasApproved = Schema::hasColumn('UserCampus', 'Approved');
            $superAdmin = (string) $request->attributes->get('auth_role') === 'super_admin';
            $callerCampusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
            $isSelf = $this->isCaller($request, (int) $user->id);
            $mayApprove = fn (int $campusId): bool => !$isSelf && ($superAdmin || in_array($campusId, $callerCampusIds, true));

            // Account approval (stored status pending → active) releases the pending links in the caller's campuses. Saving an
            // already-active teacher's form resends status=active and approves nothing; a link is decided per campus.
            if ($wasPending && ($input['status'] ?? null) === 'active' && (string) $user->type === 'T' && $hasApproved && !$isSelf) {
                $release = DB::table('UserCampus')->where('UserID', $user->id)->where('Approved', false);
                if (!$superAdmin) {
                    $release->whereIn('CampusID', $callerCampusIds);
                }
                $released = (clone $release)->pluck('CampusID')->map(fn ($cid) => (int) $cid)->unique()->all();
                $release->update(['Approved' => true]);
                foreach ($released as $campusId) {
                    $this->auditCampusLinkDecision($request, (int) $user->id, $campusId, 'approved', 'profiles.update', false);
                }
            }

            // A campus the teacher already had keeps its own link (approval, card, Admin), even when the main-campus row moves.
            $before = DB::table('UserCampus')->where('UserID', $user->id)->get()->keyBy(fn ($row) => (int) $row->CampusID);
            $linkAttrs = fn (int $campusId): array => $before->has($campusId)
                ? array_intersect_key((array) $before->get($campusId), array_flip(['Approved', 'RFID', 'Admin']))
                : ($hasApproved ? ['Approved' => $mayApprove($campusId)] : []);

            $newCampusId = (int) ($input['branch_id'] ?? 0);
            // A main campus the teacher already has keeps its own link: moving another row onto it would duplicate it.
            $firstId = (int) ($before->first()->CampusID ?? 0);
            $mayTouch = fn (int $campusId): bool => $superAdmin || in_array($campusId, $callerCampusIds, true);
            if (isset($input['branch_id']) && $before->has($newCampusId) && $firstId !== $newCampusId && $mayTouch($firstId) && $mayTouch($newCampusId)) {
                // Making an already-linked campus the main one swaps it with the first row (each link keeps its own attributes).
                DB::transaction(function () use ($user, $firstId, $newCampusId, $before) {
                    $row = fn (int $cid) => DB::table('UserCampus')->where('UserID', $user->id)->where('CampusID', $cid);
                    $attrs = fn (int $cid) => array_intersect_key((array) $before->get($cid), array_flip(['Approved', 'RFID', 'Admin']));
                    $row($firstId)->update(['CampusID' => -1]);
                    $row($newCampusId)->update(['CampusID' => $firstId] + $attrs($firstId));
                    $row(-1)->update(['CampusID' => $newCampusId] + $attrs($newCampusId));
                });
            } elseif (isset($input['branch_id']) && !$before->has($newCampusId)) {
                // #4433 (Founder 3A): below super_admin only a link at the caller's own campuses may move.
                $existing = UserCampus::where('UserID', $user->id)
                    ->when(!$superAdmin, fn ($q) => $q->whereIn('CampusID', $callerCampusIds))->first();
                if ($existing) {
                    $updateData = ['CampusID' => $newCampusId];
                    if ((int) $existing->CampusID !== $newCampusId) {
                        $updateData += $linkAttrs($newCampusId);
                        // A new campus has no prior card. Never bring the old campus's card along.
                        if ($cardCampuses) {
                            $updateData['RFID'] = null;
                        }
                    }
                    DB::table('UserCampus')->where('UserID', $user->id)->where('CampusID', $existing->CampusID)->update($updateData);
                } else {
                    UserCampus::create(['UserID' => $user->id, 'CampusID' => $newCampusId] + $linkAttrs($newCampusId));
                }
            }

            if (isset($input['multi_branches']) && is_array($input['multi_branches'])) {
                $mainBranch = $input['branch_id'] ?? UserCampus::where('UserID', $user->id)->value('CampusID');
                $allBranches = array_values(array_unique(array_filter(array_map('intval', array_merge([$mainBranch], $input['multi_branches'])))));
                // #4433 (Founder 3A): below super_admin, links (and mirror rows) at campuses the caller doesn't manage are untouched.
                $inScope = fn ($q, string $col) => $superAdmin ? $q : $q->whereIn($col, $callerCampusIds);
                if (Schema::hasTable('teacher_branches')) {
                    $inScope(DB::table('teacher_branches')->where('teacher_id', $user->id), 'branch_id')->delete();
                }
                $inScope(DB::table('UserCampus')->where('UserID', $user->id)->whereNotIn('CampusID', $allBranches), 'CampusID')->delete();
                foreach ($allBranches as $bid) {
                    if ($bid) {
                        if (Schema::hasTable('teacher_branches') && ($superAdmin || in_array((int) $bid, $callerCampusIds, true))) {
                            DB::table('teacher_branches')->insertOrIgnore(['teacher_id' => $user->id, 'branch_id' => (int) $bid]);
                        }
                        // A row moved away above comes back with that campus's own link, never as a new pending one.
                        UserCampus::firstOrCreate(['UserID' => $user->id, 'CampusID' => (int) $bid], $linkAttrs((int) $bid));
                    }
                }
            }

            if ($user->type === 'T') {
                $rfidErr = $cardCampuses ? $this->applyTeacherRfidInput($user, $input, $statusChanged) : null;
                if (!$rfidErr && $cardCampuses && $statusChanged && $user->status === 'active' && !TeacherRfidAssignment::retainedCardsAvailable($user)) {
                    $rfidErr = response()->json(['message' => '原有打卡卡號已被使用，請先確認卡片歸屬再啟用帳號。'], 422);
                }
                if ($rfidErr !== null) {
                    DB::rollBack(); // a refused card leaves nothing of this save behind (#3758)

                    return $rfidErr;
                }
                if (array_key_exists('subject_ids', $input) && Schema::hasTable('teacher_subjects')) {
                    DB::table('teacher_subjects')->where('teacher_id', $user->id)->delete();
                    $ids = is_array($input['subject_ids']) ? array_unique(array_filter($input['subject_ids'])) : [];
                    foreach ($ids as $sid) {
                        DB::table('teacher_subjects')->insertOrIgnore(['teacher_id' => $user->id, 'subject_id' => (int) $sid]);
                    }
                }
                if (array_key_exists('subject_level_scopes', $input)) {
                    TeacherScopeService::replaceScopes((int) $user->id, (array) ($input['subject_level_scopes'] ?? []));
                }
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            if ($cardCampuses && DB::transactionLevel() === 0 && \App\Support\DeadlockRetry::causedBy($e)) {
                return response()->json(['message' => '另一位同仁正在更新資料，請重新整理再試。'], 409);
            }

            throw $e;
        }

        $campusRows = DB::table('UserCampus')->where('UserID', $user->id)->get();
        $out = [
            'id'              => $user->id,
            'username'        => $user->Name,
            'account'         => $user->LoginName,
            'email'           => $user->LoginName,
            'role'            => match ($user->type) { 'S' => 'super_admin', 'T' => 'teacher', default => 'director' },
            'branch_id'       => $campusRows->isNotEmpty() ? (int) $campusRows->first()->CampusID : null,
            'status'          => $user->status ?? 'active',
            'employment_type' => $user->employment_type ?? 'full_time',
        ];
        if ($user->type === 'T') {
            $this->teacherExtraCache = [];
            $extra = $this->getTeacherExtra($user->id);
            $out['phone'] = $extra['phone'] ?? '';
            $out['line_id'] = $extra['line_id'] ?? '';
            $out['rfid'] = $extra['rfid'] ?? '';
            $out['rfid_by_branch'] = $extra['rfid_by_branch'] ?? [];
            $out['subject_ids'] = $extra['subject_ids'] ?? [];
            $out['subject_names'] = $extra['subject_names'] ?? [];
            $out['subject_level_scopes'] = $extra['subject_level_scopes'] ?? [];
        }
        return response()->json($out);
    }

    /**
     * POST /api/v1/profiles/{id}/campus-links/{campusId}/approve — #4433, Founder policy 1: the pending link to this campus
     * is approved by this campus's director (or super_admin). Other links and User.status are not touched.
     */
    public function approveCampusLink(Request $request, $id, $campusId)
    {
        return $this->decideCampusLink($request, (int) $id, (int) $campusId, 'approved');
    }

    /**
     * POST /api/v1/profiles/{id}/campus-links/{campusId}/reject — removes only this campus's pending link (and its legacy
     * teacher_branches mirror), as DirectorAccountController::reject() removes a pending director link.
     */
    public function rejectCampusLink(Request $request, $id, $campusId)
    {
        return $this->decideCampusLink($request, (int) $id, (int) $campusId, 'rejected');
    }

    private function decideCampusLink(Request $request, int $teacherId, int $campusId, string $decision)
    {
        $type = DB::table('User')->where('id', $teacherId)->value('type');
        if ($type === null) {
            return response()->json(['message' => 'Not found'], 404);
        }
        if ((string) $type !== 'T') {
            return response()->json(['message' => '僅支援審核老師的分校加入申請'], 422);
        }
        if ($this->isCaller($request, $teacherId)) {
            return response()->json(['message' => '不能審核自己的分校加入申請', 'code' => 'self_approval_forbidden'], 422);
        }
        // Authorized on its own terms, not canManageTeacher(): the requester is not yet this campus's teacher (#4433).
        $superAdmin = (string) $request->attributes->get('auth_role') === 'super_admin';
        $callerCampusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        if (!$superAdmin && (!in_array($campusId, $callerCampusIds, true)
            || app(StaffCapabilityAuthorizer::class)->holdsDirectorGrant($teacherId))) {
            return response()->json(['message' => '只能審核自己分校的加入申請'], 403);
        }

        $decided = Schema::hasColumn('UserCampus', 'Approved') && DB::transaction(function () use ($request, $teacherId, $campusId, $decision) {
            $pending = DB::table('UserCampus')->where('UserID', $teacherId)->where('CampusID', $campusId)->where('Approved', false);
            $count = $decision === 'approved' ? $pending->update(['Approved' => true]) : $pending->delete();
            if ($count === 0) {
                return false;
            }
            if ($decision === 'rejected' && Schema::hasTable('teacher_branches')
                && !DB::table('UserCampus')->where('UserID', $teacherId)->where('CampusID', $campusId)->exists()) {
                DB::table('teacher_branches')->where('teacher_id', $teacherId)->where('branch_id', $campusId)->delete();
            }
            // Required: a failed audit insert rolls the decision back (500), as staff.password.admin_changed does.
            $this->auditCampusLinkDecision($request, $teacherId, $campusId, $decision, 'profiles.campus-link', true);

            return true;
        });
        if (!$decided) {
            return response()->json(['message' => '找不到此分校待審核的加入申請'], 404);
        }

        return response()->json([
            'message' => $decision === 'approved' ? '已核准加入分校' : '已拒絕加入分校',
            'teacher_id' => $teacherId,
            'campus_id' => $campusId,
            'decision' => $decision,
        ]);
    }

    private function auditCampusLinkDecision(Request $request, int $teacherId, int $campusId, string $decision, string $source, bool $required): void
    {
        SecurityAuditEvent::append("staff.campus_link.{$decision}", 'success', [
            'actor_type' => 'user', 'actor_id' => $request->attributes->get('auth_user')?->id,
            'subject_type' => 'user', 'subject_id' => $teacherId, 'campus_id' => $campusId,
        ], ['method' => (string) $request->attributes->get('auth_role'), 'source' => $source], required: $required);
    }

    public function resetPassword(Request $request, $id)
    {
        $user = User::findOrFail($id);
        if ((string) $user->type !== 'T') {
            return response()->json(['message' => '僅支援重設老師密碼'], 422);
        }

        if (!$this->canManageTeacher($request, (int) $user->id)) {
            return response()->json(['message' => '無權限操作此老師帳號'], 403);
        }

        $temporaryPassword = $this->generateInitialPassword();
        $user->PSW = password_hash($temporaryPassword, PASSWORD_DEFAULT);
        if (Schema::hasColumn('User', 'MustChangePassword')) {
            $user->MustChangePassword = true;
        }
        if (Schema::hasColumn('User', 'PasswordChangedAt')) {
            $user->PasswordChangedAt = null;
        }
        if (Schema::hasColumn('User', 'PasswordSetByUserID')) {
            $operator = $request->attributes->get('auth_user');
            $user->PasswordSetByUserID = $operator?->id;
        }
        $endTargetSessions = !$this->isCaller($request, (int) $user->id);
        DB::transaction(function () use ($request, $user, $endTargetSessions) {
            $user->save();
            if ($endTargetSessions) {
                $this->endSessionsAfterAdminPasswordChange($request, $user, 'admin_password_reset', 'profiles.reset-password');
            }
        });

        return response()->json([
            'message' => '密碼已重設',
            'id' => (int) $user->id,
            'username' => $user->Name,
            'account' => $user->LoginName,
            'temporary_password' => $temporaryPassword,
            'must_change_password' => true,
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $user = User::findOrFail($id);
        if ((string) $user->type !== 'T') {
            return response()->json(['message' => '僅支援刪除老師資料'], 422);
        }

        $authUser = $request->attributes->get('auth_user');
        if ($authUser && (int) $authUser->id === (int) $user->id) {
            return response()->json(['message' => '不可刪除目前登入的帳號'], 422);
        }

        if (!$this->canManageTeacher($request, (int) $user->id)) {
            return response()->json(['message' => '無權限操作此老師帳號'], 403);
        }

        $dependencyCounts = $this->getTeacherDependencyCounts((int) $user->id);
        $hasDependencies = array_sum($dependencyCounts) > 0;
        if ($hasDependencies) {
            return response()->json([
                'message' => '此老師已有授課或歷史資料，請先改為停用狀態',
                'dependency_counts' => $dependencyCounts,
            ], 409);
        }

        DB::transaction(function () use ($user) {
            if (Schema::hasTable('teacher_subjects')) {
                DB::table('teacher_subjects')->where('teacher_id', $user->id)->delete();
            }
            if (Schema::hasTable('teacher_branches')) {
                DB::table('teacher_branches')->where('teacher_id', $user->id)->delete();
            }

            DB::table('UserCampus')->where('UserID', $user->id)->delete();

            if (Schema::hasTable('auth_tokens')) {
                DB::table('auth_tokens')->where('user_id', $user->id)->delete();
            }
            if (Schema::hasTable('user_login_activities')) {
                DB::table('user_login_activities')->where('user_id', $user->id)->delete();
            }
            if (Schema::hasTable('user_notification_preferences')) {
                DB::table('user_notification_preferences')->where('user_id', $user->id)->delete();
            }
            if (Schema::hasTable('password_reset_requests')) {
                DB::table('password_reset_requests')->where('user_id', $user->id)->delete();
            }

            $user->delete();
        });

        return response()->json([
            'message' => '老師資料已刪除',
            'id' => (int) $user->id,
            'username' => $user->Name,
            'account' => $user->LoginName,
        ]);
    }

    /**
     * 寫入老師 RFID：UserCampus.RFID 是唯一權威來源。
     * #6830 / in-app #701: 停用（離職）老師帳號不得佔用打卡卡號；
     * 停用時自動釋放分校卡號，替在職老師綁卡時自動釋放同分校停用帳號遺留的舊卡號。
     *
     * @return \Illuminate\Http\JsonResponse|null 錯誤時回傳 JSON，成功為 null
     */
    private function applyTeacherRfidInput(User $user, array $input, bool $statusChanged): ?\Illuminate\Http\JsonResponse
    {
        $allowed = DB::table('UserCampus')
            ->where('UserID', $user->id)
            ->pluck('CampusID')
            ->map(fn ($id) => (int) $id)
            ->all();
        // F18 (#3740 review): a director may only write cards for campuses they manage, never the
        // teacher's other campuses. Super admins keep full scope; an empty list grants none.
        if (request()->attributes->get('auth_role') !== 'super_admin') {
            $mine = array_map('intval', (array) request()->attributes->get('auth_campus_ids', []));
            $allowed = array_values(array_intersect($allowed, $mine));
        }

        if (TeacherRfidAssignment::disabled($user)) {
            // The full edit form always resends status. Only an actual suspension clears all managed links.
            if (!$statusChanged) {
                $map = $input['rfid_by_branch'] ?? [];
                if (!array_key_exists('rfid_by_branch', $input) && array_key_exists('rfid', $input)) {
                    $main = (int) DB::table('UserCampus')->where('UserID', $user->id)->value('CampusID');
                    $map = [$main => $input['rfid']];
                }
                // An unchanged card is a no-op; only a blank returns it and only a different value is a new claim.
                $current = DB::table('UserCampus')->where('UserID', $user->id)->pluck('RFID', 'CampusID');
                $returned = [];
                foreach (array_intersect($allowed, array_map('intval', array_keys($map))) as $campus) {
                    $val = trim((string) ($map[$campus] ?? ''));
                    if ($val === '') {
                        $returned[] = $campus;
                    } elseif ($val !== trim((string) ($current[$campus] ?? ''))) {
                        return response()->json(['message' => '停用中的老師只能退卡，請先啟用帳號再綁定。'], 422);
                    }
                }
                $allowed = $returned;
            }
            if ($allowed !== []) {
                DB::table('UserCampus')
                    ->where('UserID', $user->id)
                    ->whereIn('CampusID', $allowed)
                    ->update(['RFID' => null]);
            }

            return null;
        }

        if (array_key_exists('rfid_by_branch', $input)) {
            $map = $input['rfid_by_branch'];
            if (!is_array($map)) {
                return response()->json(['message' => 'rfid_by_branch 必須為物件'], 422);
            }
            // Check every campus first, then write (#3758): a refused card at one campus must not leave the
            // others already changed.
            $writes = [];
            foreach ($map as $campusKey => $raw) {
                $cid = (int) $campusKey;
                if (!in_array($cid, $allowed, true)) {
                    continue;
                }
                $val = $raw === null ? '' : trim((string) $raw);
                if ($val === '') {
                    $writes[$cid] = null;
                    continue;
                }
                if (strlen($val) > 32) {
                    return response()->json(['message' => 'RFID 長度不可超過 32 字元'], 422);
                }
                if (!TeacherRfidAssignment::available($cid, $val, (int) $user->id)) {
                    $label = $this->campusLabel($cid);

                    return response()->json(['message' => "RFID「{$val}」在{$label}已被其他老師使用"], 422);
                }
                $writes[$cid] = $val;
            }
            foreach ($writes as $cid => $val) {
                if ($val !== null) {
                    TeacherRfidAssignment::releaseDisabled($cid, $val, (int) $user->id);
                }
                DB::table('UserCampus')->where('UserID', $user->id)->where('CampusID', $cid)->update(['RFID' => $val]);
            }
        } elseif (array_key_exists('rfid', $input)) {
            $raw = $input['rfid'];
            $val = trim((string) $raw);
            $val = $val === '' ? null : $val;
            if ($val !== null && strlen($val) > 32) {
                return response()->json(['message' => 'RFID 長度不可超過 32 字元'], 422);
            }
            $mainCampusId = (int) (DB::table('UserCampus')->where('UserID', $user->id)->value('CampusID') ?? 0);
            if ($mainCampusId > 0 && in_array($mainCampusId, $allowed, true)) {
                if ($val !== null && !TeacherRfidAssignment::available($mainCampusId, $val, (int) $user->id)) {
                    return response()->json(['message' => 'RFID 於主分校已被其他老師使用'], 422);
                }
                if ($val !== null) {
                    TeacherRfidAssignment::releaseDisabled($mainCampusId, $val, (int) $user->id);
                }
                DB::table('UserCampus')->where('UserID', $user->id)->where('CampusID', $mainCampusId)->update(['RFID' => $val]);
            }
        }

        return null;
    }

    private function campusLabel(int $campusId): string
    {
        if (!Schema::hasTable('Campus')) {
            return '分校';
        }
        $name = DB::table('Campus')->where('id', $campusId)->value('name');

        return $name ? "「{$name}」" : '該分校';
    }

    private function generateInitialPassword(): string
    {
        // Avoid ambiguous characters for easier manual typing.
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $password = '';
        $length = 12;
        for ($i = 0; $i < $length; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }

    private function getTeacherDependencyCounts(int $teacherUserId): array
    {
        $targets = [
            'StudentClass' => 'TeacherID',
            'LearningRecord' => 'TeacherID',
            'StudentSingIn' => 'TeacherID',
            'TeacherSingIn' => 'TeacherID',
            'schedules' => 'teacher_id',
            'parttime_payroll_admin_bonuses' => 'teacher_id',
        ];

        $counts = [];
        foreach ($targets as $table => $column) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
                $counts[$table] = 0;
                continue;
            }
            $counts[$table] = (int) DB::table($table)->where($column, $teacherUserId)->count();
        }

        return $counts;
    }

    /**
     * Founder 2026-10-22: an admin who sets or resets another user's password signs that user out
     * everywhere and leaves a PII-minimized audit row. Call inside the transaction that saves the new PSW:
     * the audit is required, so a failed audit insert rolls back the password and the sign-out with it.
     * The password, its hash and token values never reach the audit row.
     */
    private function endSessionsAfterAdminPasswordChange(Request $request, User $target, string $reasonCode, string $source): void
    {
        $revoked = AuthToken::revokeAllForUser((int) $target->id);
        UserCapabilityGrant::undoJoinsOf((int) $target->id);
        $role = (string) $request->attributes->get('auth_role');
        $campusQuery = DB::table('UserCampus')->where('UserID', $target->id)->orderBy('CampusID');
        if ($role !== 'super_admin') {
            $campusQuery->whereIn('CampusID', array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])));
        }
        $campusId = $campusQuery->value('CampusID');

        SecurityAuditEvent::append('staff.password.admin_changed', 'success', [
            'actor_type' => 'user',
            'actor_id' => $request->attributes->get('auth_user')?->id,
            'subject_type' => 'user',
            'subject_id' => (int) $target->id,
            'campus_id' => $campusId !== null ? (int) $campusId : null,
        ], [
            'reason_code' => $reasonCode,
            'method' => $role,
            'source' => $source,
            'revoked_session_count' => $revoked,
        ], required: true);
    }

    private function isCaller(Request $request, int $userId): bool
    {
        $caller = $request->attributes->get('auth_user');

        return $caller !== null && (int) $caller->id === $userId;
    }

    private function directorGrantBlocksManagement(Request $request, int $userId, array $holders): bool
    {
        if ((string) ($request->attributes->get('auth_role') ?? '') === 'super_admin') return false;
        $authUser = $request->attributes->get('auth_user');
        if (is_object($authUser) && (int) ($authUser->id ?? 0) === $userId) return false;

        return isset($holders[$userId]);
    }

    private function directorGrantManagementHint(Request $request, $user, array $holders): array
    {
        $blocked = (string) $user->type === 'T' && $this->directorGrantBlocksManagement($request, (int) $user->id, $holders);
        return [
            'profile_management_blocked_by_director_grant' => $blocked,
            'profile_management_block_reason' => $blocked ? 'director_grant_holder' : null,
        ];
    }

    private function canManageTeacher(Request $request, int $teacherUserId): bool
    {
        $role = (string) ($request->attributes->get('auth_role') ?? '');
        if ($role === 'super_admin') {
            return true;
        }
        // Founder policy 3: a director-grant holder is a director, even as type T; only super_admin manages it (its own
        // profile stays editable by the holder).
        $authUser = $request->attributes->get('auth_user');
        $self = is_object($authUser) && (int) ($authUser->id ?? 0) === $teacherUserId;
        if (!$self && app(StaffCapabilityAuthorizer::class)->holdsDirectorGrant($teacherUserId)) {
            return false;
        }

        $campusIds = array_values(array_unique(array_map(
            'intval',
            (array) ($request->attributes->get('auth_campus_ids', []))
        )));

        // #4433: a pending request to the caller's campus (Approved = 0) is decided by that director, not managed.
        return app(StaffCapabilityAuthorizer::class)->hasApprovedCampusLink($teacherUserId, $campusIds);
    }

    private function conflictingTypesForLoginName(string $type): array
    {
        return match ($type) {
            // teacher/director can share login account with each other only
            'T' => ['T', 'S', 'A', 'U'],
            'D' => ['D', 'S', 'A', 'U'],
            default => ['T', 'D', 'S', 'A', 'U'],
        };
    }
}
