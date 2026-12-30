<?php

namespace App\Operations;

use RuntimeException;

/** Exact parameter set and campus membership shared by draft, dry-run, approval and execution. */
final class PopRequestScope
{
    /** @param array<string,mixed> $entry @param array<string,mixed> $parameters */
    public static function assertParameterContract(array $entry, array $parameters): void
    {
        $keys = array_values(array_map('strval', (array) $entry['parameter_keys']));
        $actual = array_map('strval', array_keys($parameters));
        if (array_diff($actual, $keys) !== [] || array_diff($keys, $actual) !== []) {
            throw new RuntimeException('POP parameters do not exactly match the catalog contract.');
        }
    }

    /** @param array<string,mixed> $parameters @param array<int,int> $campusIds */
    public static function assertCampusScope(array $parameters, ?string $role, array $campusIds): void
    {
        if ($role === null) {
            throw new RuntimeException('POP actor role is required; fail closed.');
        }
        if ($role === 'super_admin') {
            return;
        }
        $campusId = (int) ($parameters['campus_id'] ?? 0);
        if ($campusId <= 0 || !in_array($campusId, array_map('intval', $campusIds), true)) {
            throw new RuntimeException('POP campus is outside the actor scope.');
        }
    }
}
