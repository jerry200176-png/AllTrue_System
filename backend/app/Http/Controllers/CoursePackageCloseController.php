<?php

namespace App\Http\Controllers;

use App\Services\CoursePackageCloseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * #6627: POST /api/v1/course-packages/{id}/close and .../close/undo
 * Extracted from CoursePackageController to respect the #6196 file-size ratchet.
 */
final class CoursePackageCloseController extends Controller
{
    public function close(Request $request, int $id, CoursePackageCloseService $closer): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $input = $request->validate([
            'dry_run' => ['sometimes', 'required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:200'],
            'preview_token' => ['nullable', 'string', 'size:64'],
        ]);

        // Only an explicit false writes.
        $dryRun = !in_array($input['dry_run'] ?? true, [false, 0, '0'], true);
        $campusIds = $role === 'super_admin'
            ? null
            : array_values(array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])));
        $actorId = (int) ($request->attributes->get('auth_user')->id ?? 0);
        $reason = trim((string) ($input['reason'] ?? ''));
        $previewToken = is_string($input['preview_token'] ?? null) ? $input['preview_token'] : null;

        $result = $closer->run($id, $campusIds, $actorId, $reason, $dryRun, $previewToken);

        return response()->json($result['body'], $result['status']);
    }

    public function undo(Request $request, int $id, CoursePackageCloseService $closer): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $input = $request->validate([
            'correlation_id' => ['required', 'uuid'],
            'dry_run' => ['sometimes', 'required', 'boolean'],
            'reason' => ['required', 'string', 'min:1', 'max:200'],
            'preview_token' => ['nullable', 'string', 'size:64'],
        ]);

        // Only an explicit false writes.
        $dryRun = !in_array($input['dry_run'] ?? true, [false, 0, '0'], true);
        $campusIds = $role === 'super_admin'
            ? null
            : array_values(array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])));
        $actorId = (int) ($request->attributes->get('auth_user')->id ?? 0);
        $reason = trim((string) $input['reason']);
        $previewToken = is_string($input['preview_token'] ?? null) ? $input['preview_token'] : null;

        $result = $closer->undo($id, $campusIds, $actorId, (string) $input['correlation_id'], $reason, $dryRun, $previewToken);

        return response()->json($result['body'], $result['status']);
    }
}
