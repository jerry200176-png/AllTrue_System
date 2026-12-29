<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\Guardian;
use App\Models\ParentSession;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Models\User;
use App\Services\ParentBinding\BindingConflictService;
use App\Services\ParentBinding\BindingService;
use App\Services\ParentBinding\LineBindingWriter;
use App\Services\ParentBinding\LineSubjectAccessLock;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Database\Factories\UserCampusFactory;
use Database\Factories\UserFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #6827: Real-DB regression for nested LineSubjectAccessLock flows on a fresh
 * request connection (no outer RefreshDatabase transaction, $recordsModified = false)
 * where Laravel's read/write PDO split previously acquired GET_LOCK on readPdo and
 * then switched to writePdo inside DB::transaction() -> self-deadlock timeout and
 * leaked locks after writes.
 */
class LineSubjectAccessLockReentrancyTest extends TestCase
{
    use \Tests\Support\CleansCommittedRows;
    use RefreshDatabase;

    /** @var array<int, string|null> */
    protected $connectionsToTransact = [];

    private const PEER = 'lock_reentrancy_peer_6827';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::connection()->getDriverName(), 'Requires MySQL/MariaDB GET_LOCK.');
        config([
            'perfflags.multi_guardian_enabled' => true,
            'parent_binding.line_lock_timeout_seconds' => 1,
            'database.connections.' . self::PEER => config('database.connections.' . config('database.default')),
        ]);
        DB::purge(self::PEER);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::disconnect(self::PEER);
        parent::tearDown();
    }

    /**
     * Reset the default MySQL connection so transactions=0 and recordsModified=false,
     * reproducing a fresh production HTTP request with Laravel's read/write PDO split.
     */
    private function simulateFreshRequestConnection(): void
    {
        DB::purge(config('database.default'));
        $this->assertSame(0, DB::transactionLevel());
    }

    private function assertLockIsFreeOnPeer(string $lineUserId): void
    {
        $lockName = LineSubjectAccessLock::lockName($lineUserId);
        $free = (int) DB::connection(self::PEER)
            ->selectOne('SELECT IS_FREE_LOCK(?) AS free', [$lockName], false)->free;
        $this->assertSame(1, $free, "LINE lock {$lockName} must not leak after withLock() returns");
    }

    /**
     * Record every GET_LOCK and RELEASE_LOCK query executed during $action.
     *
     * @template T
     * @param  callable(): T  $action
     * @return array{result: T, getLocks: list<string>, releaseLocks: list<string>}
     */
    private function recordAdvisoryLocks(callable $action): array
    {
        $getLocks = [];
        $releaseLocks = [];
        $active = true;

        DB::listen(function (QueryExecuted $q) use (&$active, &$getLocks, &$releaseLocks): void {
            if (!$active) {
                return;
            }
            if (str_contains($q->sql, 'GET_LOCK(')) {
                $getLocks[] = (string) ($q->bindings[0] ?? '');
            } elseif (str_contains($q->sql, 'RELEASE_LOCK(')) {
                $releaseLocks[] = (string) ($q->bindings[0] ?? '');
            }
        });

        try {
            $result = $action();
        } finally {
            $active = false;
        }

        return compact('result', 'getLocks', 'releaseLocks');
    }

    /** @return array{Campus, Student, StudentLineBinding, string} */
    private function seedBoundStudent(string $tag): array
    {
        $campus = CampusFactory::new()->create();
        $student = StudentFactory::new()->create([
            'CampusID' => $campus->id,
            'enable' => 1,
            'parent_phone' => '0912345678',
        ]);
        $lineId = 'U6827' . str_pad($tag, 28, 'a');
        $binding = StudentLineBinding::create([
            'student_id' => $student->id,
            'line_user_id' => $lineId,
            'campus_id' => $campus->id,
            'bound_at' => now(),
            'verified_at' => now(),
            'verification_method' => 'contact_phone',
        ]);
        $guardian = Guardian::create([
            'display_name' => 'G-' . $tag,
            'phone' => '0912345678',
            'phone_normalized' => Guardian::normalizePhone('0912345678'),
            'line_user_id' => $lineId,
        ]);
        StudentGuardian::create([
            'student_id' => $student->id,
            'guardian_id' => $guardian->id,
            'campus_id' => $campus->id,
            'role' => StudentGuardian::ROLE_GUARDIAN,
            'is_primary' => true,
            'status' => StudentGuardian::STATUS_ACTIVE,
            'notify_learning_feedback' => true,
            'notify_tuition' => true,
            'source' => StudentGuardian::SOURCE_LINE_BINDING,
            'student_line_binding_id' => $binding->id,
        ]);
        ParentSession::create([
            'StudentID' => $student->id,
            'line_user_id' => $lineId,
            'TokenHash' => hash('sha256', Str::random(48)),
            'ExpiresAt' => now()->addDays(7),
        ]);

        return [$campus, $student, $binding, $lineId];
    }

    public function test_delete_binding_does_not_self_deadlock_or_leak_lock_on_fresh_connection(): void
    {
        [, $student, $binding, $lineId] = $this->seedBoundStudent('del');
        $this->simulateFreshRequestConnection();

        $recorded = $this->recordAdvisoryLocks(
            fn () => app(BindingService::class)->deleteBinding((int) $binding->id)
        );

        $this->assertTrue($recorded['result']);
        $this->assertDatabaseMissing('student_line_bindings', ['id' => $binding->id]);
        $this->assertSame(
            StudentGuardian::STATUS_REVOKED,
            StudentGuardian::query()->where('student_id', $student->id)->value('status')
        );
        $this->assertSame(
            0,
            ParentSession::query()->where('StudentID', $student->id)->where('ExpiresAt', '>', now())->count()
        );

        $expectedLock = LineSubjectAccessLock::lockName($lineId);
        $this->assertSame([$expectedLock], $recorded['getLocks'], 'deleteBinding -> revokeGuardianAccess -> GuardianSyncService::revoke must acquire GET_LOCK once');
        $this->assertSame([$expectedLock], $recorded['releaseLocks'], 'Must release GET_LOCK exactly once');
        $this->assertLockIsFreeOnPeer($lineId);
    }

    public function test_student_page_remove_line_binding_does_not_self_deadlock_on_fresh_connection(): void
    {
        [$campus, $student, $binding, $lineId] = $this->seedBoundStudent('stu');
        $director = UserFactory::new()->director()->create();
        UserCampusFactory::new()->create([
            'UserID' => $director->id,
            'CampusID' => $campus->id,
            'Approved' => true,
        ]);

        $this->simulateFreshRequestConnection();

        $recorded = $this->recordAdvisoryLocks(
            fn () => $this->deleteJson(
                "/api/v1/students/{$student->id}/line-bindings/{$binding->id}",
                [],
                ['X-User-Id' => (string) $director->id]
            )
        );

        $recorded['result']->assertOk();
        $this->assertDatabaseMissing('student_line_bindings', ['id' => $binding->id]);

        $expectedLock = LineSubjectAccessLock::lockName($lineId);
        $this->assertSame([$expectedLock], $recorded['getLocks']);
        $this->assertSame([$expectedLock], $recorded['releaseLocks']);
        $this->assertLockIsFreeOnPeer($lineId);
    }

    public function test_conflict_resolve_keep_and_delete_do_not_self_deadlock_on_fresh_connection(): void
    {
        [$campusA, $student, $keepBinding, $keptLine] = $this->seedBoundStudent('keep');
        $campusB = CampusFactory::new()->create();
        $purgedLine = 'U6827' . str_pad('purge', 28, 'b');
        $purgedBinding = StudentLineBinding::create([
            'student_id' => $student->id,
            'line_user_id' => $purgedLine,
            'campus_id' => $campusB->id,
            'bound_at' => now(),
            'verified_at' => now(),
            'verification_method' => 'contact_phone',
        ]);
        $purgedGuardian = Guardian::create([
            'display_name' => 'G-purge',
            'phone' => '0987654321',
            'phone_normalized' => Guardian::normalizePhone('0987654321'),
            'line_user_id' => $purgedLine,
        ]);
        StudentGuardian::create([
            'student_id' => $student->id,
            'guardian_id' => $purgedGuardian->id,
            'campus_id' => $campusB->id,
            'role' => StudentGuardian::ROLE_GUARDIAN,
            'is_primary' => false,
            'status' => StudentGuardian::STATUS_ACTIVE,
            'notify_learning_feedback' => true,
            'notify_tuition' => true,
            'source' => StudentGuardian::SOURCE_LINE_BINDING,
            'student_line_binding_id' => $purgedBinding->id,
        ]);

        // Sibling 1: resolveKeep (withLocks -> revokeGuardianAccess -> GuardianSyncService::revoke)
        $this->simulateFreshRequestConnection();
        $keepRec = $this->recordAdvisoryLocks(
            fn () => app(BindingConflictService::class)->resolveKeep((int) $student->id, (int) $keepBinding->id, null)
        );
        $this->assertSame([$purgedBinding->id], $keepRec['result']['removed_binding_ids']);
        $this->assertSame([LineSubjectAccessLock::lockName($purgedLine)], $keepRec['getLocks']);
        $this->assertSame([LineSubjectAccessLock::lockName($purgedLine)], $keepRec['releaseLocks']);
        $this->assertLockIsFreeOnPeer($purgedLine);

        // Sibling 2: resolveDelete (withLock -> revokeGuardianAccess -> GuardianSyncService::revoke)
        $this->simulateFreshRequestConnection();
        $delRec = $this->recordAdvisoryLocks(
            fn () => app(BindingConflictService::class)->resolveDelete((int) $student->id, (int) $keepBinding->id, [$campusA->id])
        );
        $this->assertSame($keepBinding->id, $delRec['result']['removed_binding_id']);
        $this->assertSame([LineSubjectAccessLock::lockName($keptLine)], $delRec['getLocks']);
        $this->assertSame([LineSubjectAccessLock::lockName($keptLine)], $delRec['releaseLocks']);
        $this->assertLockIsFreeOnPeer($keptLine);
    }

    public function test_bind_siblings_nested_guardian_link_does_not_self_deadlock_on_fresh_connection(): void
    {
        [$campus, $source, , $lineId] = $this->seedBoundStudent('sib');
        $sibling = StudentFactory::new()->create([
            'CampusID' => $campus->id,
            'enable' => 1,
            'parent_phone' => '0912345678',
        ]);

        $this->simulateFreshRequestConnection();

        $writer = app(LineBindingWriter::class);
        $recorded = $this->recordAdvisoryLocks(
            fn () => $writer->bindSiblings(
                (int) $source->id,
                (int) $campus->id,
                $lineId,
                '0912345678',
                'line_webhook',
                fn () => $writer->unboundSiblings((int) $campus->id, $lineId, '0912345678')
            )
        );

        $this->assertSame([(int) $sibling->id], $recorded['result']->pluck('id')->map(fn ($v) => (int) $v)->all());
        $expectedLock = LineSubjectAccessLock::lockName($lineId);
        $this->assertSame([$expectedLock], $recorded['getLocks'], 'bindSiblings -> bind -> linkFromLineBinding must acquire GET_LOCK once');
        $this->assertSame([$expectedLock], $recorded['releaseLocks']);
        $this->assertLockIsFreeOnPeer($lineId);
    }

    public function test_pairing_code_nested_bind_and_guardian_link_does_not_self_deadlock_on_fresh_connection(): void
    {
        $campus = CampusFactory::new()->create();
        $student = StudentFactory::new()->create(['CampusID' => $campus->id, 'enable' => 1]);
        $lineId = 'U6827' . str_pad('pair', 28, 'c');

        $this->simulateFreshRequestConnection();

        // Mirrors LineWebhookController::handleBindingByCode(): withLock -> DB::transaction -> bind -> linkFromLineBinding.
        $recorded = $this->recordAdvisoryLocks(function () use ($student, $lineId) {
            return app(LineSubjectAccessLock::class)->withLock($lineId, function () use ($student, $lineId) {
                return DB::transaction(
                    fn () => app(LineBindingWriter::class)->bind($student, $lineId, 'pairing_code')
                );
            });
        });

        $this->assertNotNull($recorded['result']->getKey());
        $guardianId = Guardian::query()->where('line_user_id', $lineId)->value('id');
        $this->assertNotNull($guardianId, 'Guardian dual-write must succeed instead of silently timing out on nested lock');
        $this->assertDatabaseHas('student_guardians', [
            'student_id' => $student->id,
            'guardian_id' => $guardianId,
            'status' => StudentGuardian::STATUS_ACTIVE,
        ]);

        $expectedLock = LineSubjectAccessLock::lockName($lineId);
        $this->assertSame([$expectedLock], $recorded['getLocks']);
        $this->assertSame([$expectedLock], $recorded['releaseLocks']);
        $this->assertLockIsFreeOnPeer($lineId);
    }

    public function test_non_nested_with_lock_containing_write_releases_lock_on_same_write_pdo(): void
    {
        [$campus, $student, , $lineId] = $this->seedBoundStudent('wr');
        $this->simulateFreshRequestConnection();

        // A write inside withLock() flips Laravel's sticky recordsModified flag; RELEASE_LOCK
        // must still hit the exact same write PDO that acquired GET_LOCK (no leaked lock).
        app(LineSubjectAccessLock::class)->withLock($lineId, function () use ($student, $lineId) {
            DB::transaction(function () use ($student, $lineId) {
                ParentSession::create([
                    'StudentID' => $student->id,
                    'line_user_id' => $lineId,
                    'TokenHash' => hash('sha256', Str::random(48)),
                    'ExpiresAt' => now()->addDays(7),
                ]);
            });
        });

        $this->assertLockIsFreeOnPeer($lineId);
    }
}
