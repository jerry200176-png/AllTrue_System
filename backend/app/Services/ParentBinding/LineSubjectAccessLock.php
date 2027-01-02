<?php

namespace App\Services\ParentBinding;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use WeakMap;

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
 * cannot AB/BA deadlock. Lock names hash the subject to <= 64 bytes (MySQL/MariaDB
 * GET_LOCK limit) without exposing raw LINE user IDs in performance_schema.
 *
 * #6827: Pin GET_LOCK/RELEASE_LOCK to the primary write PDO ($useReadPdo = false)
 * and track active locks per DB session via WeakMap so nested same-session calls
 * (e.g. deleteBinding -> revokeGuardianAccess -> GuardianSyncService::revoke, or
 * bindSiblings -> bind -> linkFromLineBinding) never split across read/write PDOs,
 * never self-deadlock on re-entry, and release only the locks each frame acquired.
 */
final class LineSubjectAccessLock
{
    private const DEFAULT_TIMEOUT_SECONDS = 5;

    /**
     * Active lock names held per DB session (keyed by underlying write PDO or connection).
     *
     * @var WeakMap<object, array<string, true>>|null
     */
    private static ?WeakMap $heldLocks = null;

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
     * Acquire MySQL/MariaDB GET_LOCK() on the primary write PDO for every distinct
     * non-empty LINE user ID in sorted order (skipping keys already held by an outer
     * frame on the same DB session), execute $callback, and release only the locks
     * acquired by this frame in reverse order.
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
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $callback();
        }

        sort($ids, SORT_STRING);

        $session = self::sessionKey($connection);
        $held = self::heldMap();
        $sessionHeld = $held[$session] ?? [];

        $toAcquire = [];
        foreach ($ids as $id) {
            $name = self::lockName($id);
            if (!isset($sessionHeld[$name])) {
                $toAcquire[] = $name;
            }
        }

        if ($toAcquire === []) {
            return $callback();
        }

        $timeout = self::timeoutSeconds();
        $acquired = [];

        try {
            foreach ($toAcquire as $name) {
                $row = $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, $timeout], false);
                if ((int) ($row->acquired ?? 0) !== 1) {
                    throw new LineSubjectLockTimeoutException('Timed out waiting for LINE subject access lock');
                }
                $acquired[] = $name;
                $current = $held[$session] ?? [];
                $current[$name] = true;
                $held[$session] = $current;
            }

            return $callback();
        } finally {
            $current = $held[$session] ?? [];
            foreach (array_reverse($acquired) as $name) {
                unset($current[$name]);
                try {
                    $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name], false);
                } catch (\Throwable) {
                    // Connection already dropped; MySQL/MariaDB releases session-scoped GET_LOCK automatically.
                }
            }
            if ($current === []) {
                unset($held[$session]);
            } else {
                $held[$session] = $current;
            }
        }
    }

    /** @return WeakMap<object, array<string, true>> */
    private static function heldMap(): WeakMap
    {
        return self::$heldLocks ??= new WeakMap();
    }

    private static function sessionKey(ConnectionInterface $connection): object
    {
        return $connection instanceof Connection ? $connection->getPdo() : $connection;
    }
}
