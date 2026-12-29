<?php

namespace Tests\Unit;

use App\Services\ParentBinding\LineSubjectAccessLock;
use App\Services\ParentBinding\LineSubjectLockTimeoutException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * #6827: Unit tests verifying write-PDO pinning ($useReadPdo = false) and safe
 * same-session re-entrancy of LineSubjectAccessLock under a strict non-reentrant
 * advisory lock fake (fails closed if any lock is re-acquired while already held).
 */
class LineSubjectAccessLockTest extends TestCase
{
    protected function tearDown(): void
    {
        DB::clearResolvedInstances();
        Mockery::close();
        parent::tearDown();
    }

    /**
     * Build a mocked Connection whose GET_LOCK is strictly non-reentrant and
     * asserts that every GET_LOCK / RELEASE_LOCK call passes $useReadPdo = false.
     *
     * @param  array<int, string>  $alwaysTimeoutLocks  lock names that always return 0
     * @return array{
     *     connection: Connection&MockInterface,
     *     log: \ArrayObject<int, array{op: string, name: string, useReadPdo: bool}>,
     *     held: \ArrayObject<string, true>
     * }
     */
    private function makeStrictConnection(array $alwaysTimeoutLocks = [], string $driver = 'mysql'): array
    {
        $log = new \ArrayObject();
        $held = new \ArrayObject();
        $fakePdo = new \stdClass();

        /** @var Connection&MockInterface $conn */
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getDriverName')->andReturn($driver);
        $conn->shouldReceive('getPdo')->andReturn($fakePdo);
        $conn->shouldReceive('selectOne')
            ->andReturnUsing(function (string $query, array $bindings = [], bool $useReadPdo = true) use ($log, $held, $alwaysTimeoutLocks) {
                $name = (string) ($bindings[0] ?? '');
                if (str_contains($query, 'GET_LOCK')) {
                    $log->append(['op' => 'GET_LOCK', 'name' => $name, 'useReadPdo' => $useReadPdo]);
                    if (in_array($name, $alwaysTimeoutLocks, true) || isset($held[$name])) {
                        return (object) ['acquired' => 0];
                    }
                    $held[$name] = true;

                    return (object) ['acquired' => 1];
                }
                if (str_contains($query, 'RELEASE_LOCK')) {
                    $log->append(['op' => 'RELEASE_LOCK', 'name' => $name, 'useReadPdo' => $useReadPdo]);
                    $released = isset($held[$name]) ? 1 : 0;
                    unset($held[$name]);

                    return (object) ['released' => $released];
                }

                return null;
            });

        return ['connection' => $conn, 'log' => $log, 'held' => $held];
    }

    public function test_nested_same_subject_reentrancy_acquires_and_releases_once_on_write_pdo(): void
    {
        ['connection' => $conn, 'log' => $log, 'held' => $held] = $this->makeStrictConnection();
        DB::shouldReceive('connection')->andReturn($conn);

        $lineId = 'U6827aaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $lockName = LineSubjectAccessLock::lockName($lineId);

        $result = (new LineSubjectAccessLock())->withLock($lineId, function () use ($lineId, $lockName, $held) {
            $this->assertTrue(isset($held[$lockName]));

            // Separate instance (as with app(LineSubjectAccessLock::class)) + whitespace variant.
            $inner = (new LineSubjectAccessLock())->withLock(' ' . $lineId . ' ', function () use ($lineId, $lockName, $held) {
                $this->assertTrue(isset($held[$lockName]));

                // Triple-nested (mirrors deleteBinding -> revokeGuardianAccess -> GuardianSyncService::revoke).
                return (new LineSubjectAccessLock())->withLocks([$lineId], fn () => 'triple-ok');
            });

            // Inner frame must NOT release the outer lock.
            $this->assertTrue(isset($held[$lockName]));

            return $inner;
        });

        $this->assertSame('triple-ok', $result);
        $this->assertCount(0, $held);
        $this->assertSame([
            ['op' => 'GET_LOCK', 'name' => $lockName, 'useReadPdo' => false],
            ['op' => 'RELEASE_LOCK', 'name' => $lockName, 'useReadPdo' => false],
        ], $log->getArrayCopy());
    }

    public function test_nested_subset_and_superset_acquire_only_unheld_sorted_and_release_own_frame(): void
    {
        ['connection' => $conn, 'log' => $log, 'held' => $held] = $this->makeStrictConnection();
        DB::shouldReceive('connection')->andReturn($conn);

        $a = 'U6827_A';
        $b = 'U6827_B';
        $c = 'U6827_C';
        $lockA = LineSubjectAccessLock::lockName($a);
        $lockB = LineSubjectAccessLock::lockName($b);
        $lockC = LineSubjectAccessLock::lockName($c);

        (new LineSubjectAccessLock())->withLock($a, function () use ($a, $b, $c, $lockA, $lockB, $lockC, $held) {
            $this->assertTrue(isset($held[$lockA]));

            // Superset: A already held -> only acquire B, C in sorted order.
            (new LineSubjectAccessLock())->withLocks([$c, $a, $b], function () use ($b, $lockA, $lockB, $lockC, $held) {
                $this->assertTrue(isset($held[$lockA]));
                $this->assertTrue(isset($held[$lockB]));
                $this->assertTrue(isset($held[$lockC]));

                // Subset: B already held -> no DB call.
                (new LineSubjectAccessLock())->withLock($b, fn () => null);
            });

            // After superset frame exits, B and C are released but A remains held.
            $this->assertTrue(isset($held[$lockA]));
            $this->assertFalse(isset($held[$lockB]));
            $this->assertFalse(isset($held[$lockC]));
        });

        $this->assertCount(0, $held);
        $this->assertSame([
            ['op' => 'GET_LOCK', 'name' => $lockA, 'useReadPdo' => false],
            ['op' => 'GET_LOCK', 'name' => $lockB, 'useReadPdo' => false],
            ['op' => 'GET_LOCK', 'name' => $lockC, 'useReadPdo' => false],
            ['op' => 'RELEASE_LOCK', 'name' => $lockC, 'useReadPdo' => false],
            ['op' => 'RELEASE_LOCK', 'name' => $lockB, 'useReadPdo' => false],
            ['op' => 'RELEASE_LOCK', 'name' => $lockA, 'useReadPdo' => false],
        ], $log->getArrayCopy());
    }

    public function test_timeout_in_inner_superset_releases_only_inner_acquired_locks_and_preserves_outer(): void
    {
        $a = 'U6827_A';
        $b = 'U6827_B';
        $c = 'U6827_C';
        $lockA = LineSubjectAccessLock::lockName($a);
        $lockB = LineSubjectAccessLock::lockName($b);
        $lockC = LineSubjectAccessLock::lockName($c);

        ['connection' => $conn, 'log' => $log, 'held' => $held] = $this->makeStrictConnection([$lockC]);
        DB::shouldReceive('connection')->andReturn($conn);

        (new LineSubjectAccessLock())->withLock($a, function () use ($a, $b, $c, $lockA, $lockB, $held) {
            try {
                (new LineSubjectAccessLock())->withLocks([$a, $b, $c], fn () => $this->fail('Should time out on C'));
            } catch (LineSubjectLockTimeoutException) {
                // Expected.
            }

            // Inner frame rolled back B, kept A held, and did not leave B stuck in held tracking.
            $this->assertTrue(isset($held[$lockA]));
            $this->assertFalse(isset($held[$lockB]));

            // Subsequent acquisition of B succeeds cleanly.
            (new LineSubjectAccessLock())->withLock($b, function () use ($lockB, $held) {
                $this->assertTrue(isset($held[$lockB]));
            });
            $this->assertFalse(isset($held[$lockB]));
            $this->assertTrue(isset($held[$lockA]));
        });

        $this->assertCount(0, $held);
        $this->assertSame([
            ['op' => 'GET_LOCK', 'name' => $lockA, 'useReadPdo' => false],
            ['op' => 'GET_LOCK', 'name' => $lockB, 'useReadPdo' => false],
            ['op' => 'GET_LOCK', 'name' => $lockC, 'useReadPdo' => false],
            ['op' => 'RELEASE_LOCK', 'name' => $lockB, 'useReadPdo' => false],
            ['op' => 'GET_LOCK', 'name' => $lockB, 'useReadPdo' => false],
            ['op' => 'RELEASE_LOCK', 'name' => $lockB, 'useReadPdo' => false],
            ['op' => 'RELEASE_LOCK', 'name' => $lockA, 'useReadPdo' => false],
        ], $log->getArrayCopy());
    }

    public function test_separate_db_sessions_do_not_share_reentrancy_state(): void
    {
        ['connection' => $conn1, 'held' => $held1] = $this->makeStrictConnection();
        ['connection' => $conn2, 'log' => $log2] = $this->makeStrictConnection();

        $activeConn = $conn1;
        DB::shouldReceive('connection')->andReturnUsing(static function () use (&$activeConn) {
            return $activeConn;
        });

        $lineId = 'U6827_SEPARATE';
        $lockName = LineSubjectAccessLock::lockName($lineId);

        (new LineSubjectAccessLock())->withLock($lineId, function () use (&$activeConn, $conn2, $lineId, $lockName, $held1) {
            $this->assertTrue(isset($held1[$lockName]));
            $activeConn = $conn2;
            (new LineSubjectAccessLock())->withLock($lineId, fn () => null);
        });

        // conn2 must have executed its own GET_LOCK / RELEASE_LOCK rather than skipping via conn1's state.
        $this->assertSame([
            ['op' => 'GET_LOCK', 'name' => $lockName, 'useReadPdo' => false],
            ['op' => 'RELEASE_LOCK', 'name' => $lockName, 'useReadPdo' => false],
        ], $log2->getArrayCopy());
    }

    public function test_mariadb_driver_is_supported_and_uses_write_pdo(): void
    {
        ['connection' => $conn, 'log' => $log] = $this->makeStrictConnection([], 'mariadb');
        DB::shouldReceive('connection')->andReturn($conn);

        $lineId = 'U6827_MARIADB';
        $lockName = LineSubjectAccessLock::lockName($lineId);

        (new LineSubjectAccessLock())->withLock($lineId, fn () => 'ok');

        $this->assertSame([
            ['op' => 'GET_LOCK', 'name' => $lockName, 'useReadPdo' => false],
            ['op' => 'RELEASE_LOCK', 'name' => $lockName, 'useReadPdo' => false],
        ], $log->getArrayCopy());
    }
}
