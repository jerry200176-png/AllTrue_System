<?php

namespace App\Services\StaffReads;

use App\Models\Campus;
use Illuminate\Http\Request;
use UnexpectedValueException;

/** Shared fail-closed campus authorization and AllTrue deep-link helper for director MCP reads. */
final class StaffCampusScope
{
    public static function assertBranchAccess(Request $actor, mixed $branchId): int
    {
        if (!is_int($branchId) || $branchId < 1 || !Campus::query()->whereKey($branchId)->exists()) {
            throw new UnexpectedValueException('Unknown campus');
        }
        $role = (string) $actor->attributes->get('auth_role');
        if ($role === 'super_admin') {
            return $branchId;
        }
        $allowed = array_map('intval', (array) $actor->attributes->get('auth_campus_ids', []));
        if (!in_array($branchId, $allowed, true)) {
            throw new UnexpectedValueException('Campus outside authorized scope');
        }

        return $branchId;
    }

    /** The app is one page and reads only the query string: a path such as /attendance opens the default page. */
    private const PAGE_KEYS = [
        '/attendance' => 'attendance', '/calendar' => 'calendar', '/courses' => 'course-mgmt',
        '/tuition-collection' => 'tuition-collect', '/students' => 'students', '/duplicate-sessions' => 'duplicate-review',
    ];

    public static function appUrl(string $path): string
    {
        return self::base() . '/?app_page=' . (self::PAGE_KEYS['/' . ltrim($path, '/')] ?? 'calendar');
    }

    /** Opens one leave case on the director page, where the director picks a slot and presses 確認補課. */
    public static function leaveCaseUrl(int $workflowId, int $branchId): string
    {
        return self::base() . "/?page=director&section=exception-workflows&workflow_id={$workflowId}&branch_id={$branchId}";
    }

    private static function base(): string
    {
        return rtrim((string) config('app.url', ''), '/');
    }
}
