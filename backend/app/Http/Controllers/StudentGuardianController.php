<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\StudentGuardian;
use App\Services\ParentBinding\GuardianSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Staff multi-guardian CRUD. Gated by multi_guardian_enabled (dual-read/UX flag).
 * Dual-write tables may already exist while flag is off; mutating API stays dark.
 */
class StudentGuardianController extends Controller
{
    public function index(Request $request, Student $student)
    {
        if ($deny = $this->authorizeStudent($request, $student)) {
            return $deny;
        }
        if (!GuardianSyncService::enabled()) {
            return response()->json(['message' => 'Multi-guardian is not enabled', 'guardians' => []], 404);
        }

        $rows = app(GuardianSyncService::class)->listForStudent((int) $student->getKey());

        return response()->json([
            'guardians' => array_map(fn ($row) => $this->transform($row, $student), $rows),
        ]);
    }

    public function store(Request $request, Student $student)
    {
        if ($deny = $this->authorizeStudent($request, $student)) {
            return $deny;
        }
        if (!GuardianSyncService::enabled() || !GuardianSyncService::dualWriteEnabled()) {
            return response()->json(['message' => 'Multi-guardian is not enabled'], 404);
        }

        $data = $request->validate([
            'display_name' => 'nullable|string|max:64',
            'restore_confirmation' => 'nullable|uuid',
            'phone' => 'nullable|string|max:20',
            'line_user_id' => ['nullable', 'string', 'max:64', 'regex:/^U[0-9a-fA-F]{32}$/'],
            'role' => ['nullable', Rule::in([
                StudentGuardian::ROLE_FATHER,
                StudentGuardian::ROLE_MOTHER,
                StudentGuardian::ROLE_GUARDIAN,
                StudentGuardian::ROLE_OTHER,
            ])],
            'is_primary' => 'nullable|boolean',
            'notify_learning_feedback' => 'nullable|boolean',
            'notify_tuition' => 'nullable|boolean',
        ]);

        if (empty(trim((string) ($data['phone'] ?? ''))) && empty(trim((string) ($data['line_user_id'] ?? '')))) {
            return response()->json(['message' => 'phone or line_user_id is required'], 422);
        }

        $addPhone = trim((string) ($data['line_user_id'] ?? '')) === '';
        $actor = (int) ($request->attributes->get('auth_user')?->getKey() ?? $request->attributes->get('auth_user_id'));
        $restore = $data['restore_confirmation'] ?? null;
        unset($data['restore_confirmation']);
        if ($restore !== null && (!$addPhone || $actor <= 0)) {
            return response()->json(['message' => '確認已失效，請重新核對家長資料。'], 409);
        }
        $phoneAdd = $addPhone ? [
            'actor' => $actor,
            'offer' => (string) Str::uuid(),
            'confirmation' => $restore,
        ] : null;

        try {
            $link = app(GuardianSyncService::class)->upsertRelationship(
                $student, $data, StudentGuardian::SOURCE_STAFF, $phoneAdd
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($addPhone && !$link->wasRecentlyCreated && $restore === null) {
            if ($link->status === StudentGuardian::STATUS_REVOKED && $actor > 0 && $link->revoked_at) {
                return response()->json([
                    'message' => '這支手機曾解除關係，請先確認。',
                    'restore_confirmation' => $phoneAdd['offer'],
                ], 409);
            }
            if ($link->status !== StudentGuardian::STATUS_ACTIVE) {
                return response()->json(['message' => '請先核對這位家長的聯絡狀態。'], 409);
            }
            return response()->json(['already_exists' => true] + $this->transform($link, $student));
        }

        return response()->json($this->transform($link, $student), 201);
    }

    public function update(Request $request, Student $student, int $studentGuardianId)
    {
        if ($deny = $this->authorizeStudent($request, $student)) {
            return $deny;
        }
        if (!GuardianSyncService::enabled() || !GuardianSyncService::dualWriteEnabled()) {
            return response()->json(['message' => 'Multi-guardian is not enabled'], 404);
        }

        $link = StudentGuardian::query()
            ->where('id', $studentGuardianId)
            ->where('student_id', (int) $student->getKey())
            ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
            ->first();
        if (!$link) {
            return response()->json(['message' => 'Guardian link not found'], 404);
        }

        $data = $request->validate([
            'display_name' => 'nullable|string|max:64',
            'phone' => 'nullable|string|max:20',
            'line_user_id' => ['nullable', 'string', 'max:64', 'regex:/^U[0-9a-fA-F]{32}$/'],
            'role' => ['nullable', Rule::in([
                StudentGuardian::ROLE_FATHER,
                StudentGuardian::ROLE_MOTHER,
                StudentGuardian::ROLE_GUARDIAN,
                StudentGuardian::ROLE_OTHER,
            ])],
            'is_primary' => 'nullable|boolean',
            'notify_learning_feedback' => 'nullable|boolean',
            'notify_tuition' => 'nullable|boolean',
        ]);

        $guardian = $link->guardian;
        $payload = array_merge([
            'display_name' => null, // An omitted field never copies a shared name.
            'phone' => $guardian !== null ? $guardian->phone : null,
            'line_user_id' => $guardian !== null ? $guardian->line_user_id : null,
            'role' => $link->role,
            'is_primary' => $link->is_primary,
            'notify_learning_feedback' => $link->notify_learning_feedback,
            'notify_tuition' => $link->notify_tuition,
        ], array_filter($data, fn ($v) => $v !== null));

        $updated = app(GuardianSyncService::class)->updateRelationship($student, $link, $payload, StudentGuardian::SOURCE_STAFF);

        return response()->json($this->transform($updated, $student));
    }

    public function destroy(Request $request, Student $student, int $studentGuardianId)
    {
        if ($deny = $this->authorizeStudent($request, $student)) {
            return $deny;
        }
        if (!GuardianSyncService::enabled() || !GuardianSyncService::dualWriteEnabled()) {
            return response()->json(['message' => 'Multi-guardian is not enabled'], 404);
        }

        $link = StudentGuardian::query()
            ->where('id', $studentGuardianId)
            ->where('student_id', (int) $student->getKey())
            ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
            ->first();
        if (!$link) {
            return response()->json(['message' => 'Guardian link not found'], 404);
        }

        app(GuardianSyncService::class)->revoke($link);

        return response()->json(['message' => '已解除監護人關係']);
    }

    private function authorizeStudent(Request $request, Student $student)
    {
        // Same fail-closed rule as StudentController::denyOutsideCampus (F18): an empty campus list grants none.
        if ($request->attributes->get('auth_role') === 'super_admin') {
            return null;
        }
        $campusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        if (!in_array((int) $student->CampusID, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return null;
    }

    private function transform(StudentGuardian $link, Student $student): array
    {
        $g = $link->guardian;
        $lineUserId = $g !== null ? (string) ($g->line_user_id ?? '') : '';

        return [
            'id' => (int) $link->getKey(),
            'student_id' => (int) $link->student_id,
            'guardian_id' => (int) $link->guardian_id,
            'campus_id' => $link->campus_id !== null ? (int) $link->campus_id : null,
            'role' => (string) $link->role,
            'is_primary' => (bool) $link->is_primary,
            'status' => (string) $link->status,
            'notify_learning_feedback' => (bool) $link->notify_learning_feedback,
            'notify_tuition' => (bool) $link->notify_tuition,
            'source' => (string) $link->source,
            'display_name' => GuardianSyncService::localContactName($student, $g),
            'phone' => $g !== null ? $g->phone : null,
            'line_user_id_masked' => $this->maskLineUserId($lineUserId),
        ];
    }

    private function maskLineUserId(string $uid): ?string
    {
        if ($uid === '') {
            return null;
        }
        if (strlen($uid) <= 12) {
            return $uid;
        }

        return substr($uid, 0, 8) . '…' . substr($uid, -4);
    }
}
