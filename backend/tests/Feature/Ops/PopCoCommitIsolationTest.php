<?php

namespace Tests\Feature\Ops;

use App\Operations\PopOperationCatalog;
use App\Operations\PopOperationService;
use App\Operations\Strategies\UnpaidHiddenClosuresManifest;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #5739: run() switches a co-committing repair to READ COMMITTED only at transaction level 0, which RefreshDatabase's
 * wrapping transaction never reaches. Here the repair runs in real transactions: a payment a second connection commits after
 * the repair's snapshot (taken by its plan reads) and before its locks must be seen, and the session's own isolation level
 * comes back afterwards. Synthetic ids only.
 */
final class PopCoCommitIsolationTest extends TestCase
{
    use DatabaseTruncation;
    use \Tests\Support\PaymentReportRaceWorker;

    private const PARAMS = ['decision_reference' => 'repair-unpaid-hidden-closures-20261005'];

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('The isolation switch is MySQL/MariaDB only; this connection is ' . DB::getDriverName() . '.');
        }
        UnpaidHiddenClosuresManifest::useCasesForTesting([
            9101 => ['closed_reason' => 'settled', 'outstanding' => 3000, 'campus_id' => 1],
            9102 => ['closed_reason' => 'completed', 'outstanding' => 2000, 'campus_id' => 1],
        ]);
        foreach ([9101 => ['settled', 3000], 9102 => ['completed', 2000]] as $id => [$reason, $total]) {
            DB::table('Student')->insert(['id' => $id, 'name' => "s{$id}", 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1]);
            DB::table('StudentClass')->insert([
                'ID' => $id, 'StudentID' => $id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1,
                'Period' => 4, 'Pay' => 0, 'Rate' => 0, 'TotalHours' => 4, 'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31',
                'ClassType' => 'one_on_one', 'ScheduleMode' => 'date', 'Stop' => 1, 'Paid' => 0, 'closed_reason' => $reason, 'Charge' => $total,
            ]);
            DB::table('Invoice')->insert(['id' => $id, 'StudentID' => $id, 'StudentClassID' => $id, 'IssueDate' => '2026-09-01',
                'TotalAmount' => $total, 'PaidAmount' => 0, 'Status' => 'unpaid', 'Note' => '', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function tearDown(): void
    {
        UnpaidHiddenClosuresManifest::useCasesForTesting(null);
        while (DB::transactionLevel() > 0) DB::rollBack();
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::purge('pop_isolation_peer');
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, true])]
    public function test_real_innodb_contention_at_receipt_is_atomic(bool $cycle, bool $nested): void
    {
        $timeout = (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        $this->raceAssertMysqlRr();
        $service = new PopOperationService(new PopOperationCatalog(dirname(__DIR__, 4) . '/operations/catalog.yaml'));
        $sha = str_repeat('e', 40);
        $id = (string) $service->createDraft('unpaid-hidden-closures-20261005', self::PARAMS, 'uhc-lock-' . bin2hex(random_bytes(4)), 'user:1', 'super_admin', [], 1)['id'];
        $service->runDryRun($id, 'user:1', 1, 'super_admin', []);
        $token = $service->approve($id, 'founder-go-unpaid-hidden-iso-' . substr($id, 0, 8), 'user:2', 'super_admin', $sha, 2, [], 15)['token'];
        $release = $this->raceFile();
        $worker = $this->raceSpawn(base_path('tests/Support/pop-receipt-lock-worker.php'), compact('release', 'cycle'));
        $attempts = 0;
        $errno = 0;
        $reasons = fn () => DB::table('StudentClass')->whereIn('ID', [9101, 9102])->orderBy('ID')->pluck('closed_reason')->all();
        DB::statement('SET SESSION innodb_lock_wait_timeout = ' . ($cycle ? 7 : 1));
        DB::connection()->beforeExecuting(function ($query, $bindings) use (&$attempts, &$errno, $cycle, $release, $reasons): void {
            if (!str_starts_with(strtolower($query), 'insert') || !str_contains($query, '`pop_execution_records`')
                || !in_array('execute', $bindings, true) || !in_array('succeeded', $bindings, true)) return;
            if (++$attempts !== 1) return;
            self::assertSame(['settled_pending', 'settled_pending'], $reasons());
            if ($cycle) touch($release);
            try {
                DB::table('Student')->where('id', 9510)->lockForUpdate()->first();
            } catch (\Illuminate\Database\QueryException $e) {
                $errno = (int) $e->errorInfo[1];
                throw $e;
            } finally {
                touch($release);
            }
        });

        try {
            $execute = fn () => $service->run($id, 'execute', $token, $sha, 'pop-pi-local');
            $run = $nested ? DB::transaction($execute, 3) : $execute();
            self::assertTrue($this->raceFinish($worker)['rolled_back']);
            self::assertSame($cycle ? 1213 : 1205, $errno);
            self::assertSame(0, DB::transactionLevel());
            self::assertFalse(DB::connection()->getPdo()->inTransaction());
            $records = DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'execute')->get();
            if ($nested && !$cycle) {
                self::assertSame(1, $attempts);
                self::assertSame(['execution_failed'], $run['errors']);
                self::assertSame(['settled', 'completed'], $reasons());
                self::assertSame(['failed'], $records->pluck('result')->all());
                self::assertNull($records->first()->snapshot);
            } else {
                self::assertSame(2, $attempts);
                self::assertSame(['settled_pending', 'settled_pending'], $reasons());
                self::assertSame(['succeeded'], $records->pluck('result')->all());
                self::assertNotNull($records->first()->snapshot);
            }
        } finally {
            touch($release);
            $this->raceTerminateAllWorkers();
            $this->raceCleanupFiles();
            DB::statement('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
        }
    }

    public function test_repair_sees_a_payment_committed_after_its_snapshot_and_restores_the_session_level(): void
    {
        require_once base_path('tests/Support/alltrueTestDatabase.php');
        config(['database.connections.pop_isolation_peer' => alltrue_race_database_config(config('database.connections.mysql'))]);
        $peer = DB::connection('pop_isolation_peer');

        $service = new PopOperationService(new PopOperationCatalog(dirname(__DIR__, 4) . '/operations/catalog.yaml'));
        $sha = str_repeat('e', 40);
        $id = (string) $service->createDraft('unpaid-hidden-closures-20261005', self::PARAMS, 'uhc-iso-' . bin2hex(random_bytes(4)), 'user:1', 'super_admin', [], 1)['id'];
        $service->runDryRun($id, 'user:1', 1, 'super_admin', []);
        $token = $service->approve($id, 'founder-go-unpaid-hidden-iso-' . substr($id, 0, 8), 'user:2', 'super_admin', $sha, 2, [], 15)['token'];

        // A level that is not the InnoDB default, so a hard-coded restore would show.
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $level = fn (): string => strtoupper(alltrue_race_isolation_level()); // MySQL 8 and MariaDB names
        $inside = null;
        // The plan's plain reads inside run() have already taken the snapshot; just before the repair locks its courses,
        // another connection commits a partial payment on one of them.
        DB::connection()->beforeExecuting(function (string $query) use (&$inside, $level, $peer): void {
            if ($inside !== null || !preg_match('/^select .* from `StudentClass` .* for update$/is', $query)) return;
            $inside = 'pending';
            $inside = $level();
            $peer->table('Payment')->insert(['InvoiceID' => 9101, 'Amount' => 1000, 'PaidAt' => now(), 'Method' => 'cash', 'created_at' => now()]);
        });

        $run = $service->run($id, 'execute', $token, $sha, 'pop-pi-local');

        self::assertSame('READ-COMMITTED', $inside, 'the repair ran at READ COMMITTED');
        // The new payment changed what is owed, so the repair refused instead of closing on the stale snapshot.
        self::assertSame(['execution_failed'], $run['errors']);
        self::assertSame(['settled', 'completed'], DB::table('StudentClass')->whereIn('ID', [9101, 9102])->orderBy('ID')->pluck('closed_reason')->all());
        self::assertSame(0, DB::transactionLevel());
        self::assertSame('SERIALIZABLE', $level(), 'the session level from before run() is restored, not a fixed one');
    }
}
