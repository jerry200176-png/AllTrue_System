<?php

namespace App\Services\ParentBinding;

use Illuminate\Support\Facades\DB;

/**
 * #4335: Stable per-LINE-subject advisory serialization key shared by LINE login
 * and every guardian/link lifecycle mutation (create, update, revoke, bind).
 *
 * Always acquired OUTSIDE DB::transaction() so the lock stays held until after
 * InnoDB COMMIT/ROLLBACK, avoiding:
 *   1. InnoDB lock-order deadlocks between login and updateRelationship()
 *   2. READ COMMITTED phantom guardian creation between login's lock check and session insert
 *
 * Multiple subjects are locked in canonical sorted order so cross-subject updates
 * cannot AB/BA deadlock. Lock names hash the subject to <= 64 bytes (MySQL GET_LOCK limit)
 * without exposing raw LINE user IDs in performance_schema.
 */
final class LineSubjectAccessLock
{
    private const DEFAULT_TIMEOUT_SECONDS = 5;

    public static function lockName(string $lineUserId): string
    {
        return 'alltrue:line:' . substr(hash('sha256', trim($lineUserId)), 0, 48);
    }

    public static function timeoutSeconds(): int
    {
        return max(0, (int) config('parent_binding.line_lock_timeout_seconds', self::DEFAULT_TIMEOUT_SECONDS));
    }

    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public function withLock(?string $lineUserId, callable $callback): mixed
    {
        return $this->withLocks($lineUserId === null ? [] : [$lineUserId], $callback);
    }

    /**
     * Acquire MySQL GET_LOCK() for every distinct non-empty LINE user ID in sorted order,
     * execute $callback, and release all acquired locks in reverse order.
     *
     * @template T
     * @param  list<string|null>  $lineUserIds
     * @param  callable(): T  $callback
     * @return T
     */
    public function withLocks(array $lineUserIds, callable $callback): mixed
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (?string $id): string => trim((string) $id), $lineUserIds),
            static fn (string $id): bool => $id !== ''
        )));
        if ($ids === []) {
            return $callback();
        }

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            return $callback();
        }

        sort($ids, SORT_STRING);
        $timeout = self::timeoutSeconds();
        $acquired = [];

        try {
            foreach ($ids as $id) {
                $name = self::lockName($id);
                $row = $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, $timeout]);
                if ((int) ($row->acquired ?? 0) !== 1) {
                    throw new LineSubjectLockTimeoutException('Timed out waiting for LINE subject access lock');
                }
                $acquired[] = $name;
            }

            return $callback();
        } finally {
            foreach (array_reverse($acquired) as $name) {
                try {
                    $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
                } catch (\Throwable) {
                    // Connection already dropped; MySQL releases session-scoped GET_LOCK automatically.
                }
            }
        }
    }
}
