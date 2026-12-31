<?php

namespace Tests\Feature\Ops;

use App\Operations\PopOperationService;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\Support\MisfiledAssessmentFixture;
use Tests\TestCase;

/** Committed synthetic rows, with a second real InnoDB connection on either side of the pair lock. */
final class MisfiledAssessmentConcurrencyTest extends TestCase
{
    use DatabaseTruncation;
    use MisfiledAssessmentFixture;

    private function writer(): Connection
    {
        $cfg = config('database.connections.'.DB::getDefaultConnection());
        self::assertSame('127.0.0.1', $cfg['host']);
        self::assertStringStartsWith('AllTrue_test', $cfg['database']);
        self::assertSame(0, DB::transactionLevel());
        config(['database.connections.assessment_peer' => $cfg]);
        DB::purge('assessment_peer');
        $peer = DB::connection('assessment_peer');
        self::assertNotSame(DB::connection()->getPdo(), $peer->getPdo());
        $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');

        return $peer;
    }

    protected function tearDown(): void
    {
        DB::purge('assessment_peer');
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    private static function isPairLock(string $sql): bool
    {
        return str_contains($sql, 'from `LearningRecord`') && str_contains($sql, 'for update');
    }

    public function test_a_new_edit_committed_by_a_real_second_connection_is_not_moved(): void
    {
        $writer = $this->writer();
        [$id, $proof] = $this->approved();
        $before = $this->unchanged(false);
        $committed = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($writer, &$committed): void {
            if ($committed || !self::isPairLock($sql)) {
                return;
            }
            $committed = $writer->table('LearningRecord')->where('id', 83001)
                ->update(['Progress' => 'newly saved by the teacher']) === 1;
        });

        self::assertFalse(app(PopOperationService::class)->run($id, 'execute', $proof, self::VERSION, 'pop-pi-local')['ok']);
        self::assertTrue($committed);
        $this->assertDatabaseHas('LearningRecord', ['id' => 83001, 'Content' => self::TEXT, 'Progress' => 'newly saved by the teacher']);
        $this->assertDatabaseHas('LearningRecord', ['id' => 83002, 'Content' => self::PLACEHOLDER, 'Status' => 'approved']);
        $this->assertDatabaseMissing('learning_record_author_snapshots', ['learning_record_id' => 83001]);
        self::assertSame($before, $this->unchanged(false));
    }

    public function test_the_pair_lock_blocks_a_concurrent_writer_before_clearing_anything(): void
    {
        $writer = $this->writer();
        [$id, $proof] = $this->approved();
        $before = $this->unchanged(false);
        $primary = DB::getDefaultConnection();
        $attempted = false;
        $blocked = false;
        DB::listen(function ($query) use ($writer, $primary, &$attempted, &$blocked): void {
            if ($attempted || $query->connectionName !== $primary || !self::isPairLock($query->sql)) {
                return;
            }
            $attempted = true;
            try {
                $writer->table('LearningRecord')->where('id', 83002)->update(['Content' => 'concurrent edit']);
            } catch (QueryException $e) {
                self::assertSame(1205, (int) ($e->errorInfo[1] ?? 0));
                $blocked = true;
            }
        });
        $pop = app(PopOperationService::class);
        self::assertTrue($pop->run($id, 'execute', $proof, self::VERSION, 'pop-pi-local')['ok']);
        self::assertTrue($blocked);
        self::assertTrue($pop->run($id, 'verify', $proof, self::VERSION, 'pop-pi-local')['ok']);
        $this->assertDatabaseHas('LearningRecord', ['id' => 83002, 'Content' => self::TEXT, 'Status' => 'pending']);
        self::assertSame($before, $this->unchanged(false));
    }
}
