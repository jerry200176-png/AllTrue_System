<?php

namespace App\Operations\Inapp;

/**
 * For a new "resolved" reply, compare the original list of promised outcomes with the
 * independent readbacks. Only item handles and outcome digests belong in the request.
 * The existing server-issued proof still checks the report and the last public reply.
 */
final class ResolutionChecklist
{
    private const MAX_AGE = 2 * 60 * 60;

    /** @param array<string, mixed> $proof */
    public static function error(array $proof, bool $resolving): ?string
    {
        if (!array_key_exists('checklist', $proof)) {
            return $resolving ? 'resolution_checklist_required' : null;
        }
        return self::matches($proof['checklist'], now()->timestamp) ? null : 'resolution_checklist_invalid';
    }

    private static function matches(mixed $list, int $now): bool
    {
        if (!is_array($list) || count($list) !== 2) return false;
        $promises = $list['promises'] ?? null;
        $readbacks = $list['readbacks'] ?? null;
        if (!is_array($promises) || !array_is_list($promises) || $promises === []
            || !is_array($readbacks) || !array_is_list($readbacks) || count($promises) !== count($readbacks)) {
            return false;
        }

        $pending = [];
        foreach ($promises as $promise) {
            if (!is_array($promise) || count($promise) !== 2
                || !is_string($promise['item'] ?? null) || !preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $promise['item'])
                || !is_string($promise['expected'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $promise['expected'])
                || isset($pending[$promise['item']])) {
                return false;
            }
            $pending[$promise['item']] = $promise['expected'];
        }

        foreach ($readbacks as $readback) {
            if (!is_array($readback) || count($readback) !== 3
                || !is_string($readback['item'] ?? null) || !isset($pending[$readback['item']])
                || ($readback['observed'] ?? null) !== $pending[$readback['item']]
                || !is_int($readback['read_at'] ?? null) || $readback['read_at'] > $now
                || $readback['read_at'] < $now - self::MAX_AGE) {
                return false;
            }
            unset($pending[$readback['item']]);
        }

        return $pending === [];
    }
}
