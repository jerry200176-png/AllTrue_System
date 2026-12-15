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

    public static function appUrl(string $path): string
    {
        $base = rtrim((string) config('app.url', ''), '/');
        $normalized = '/' . ltrim($path, '/');

        return $base !== '' ? $base . $normalized : $normalized;
    }
}
