<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\ParentSession;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Services\ParentBinding\GuardianSyncService;
use App\Services\ParentBinding\LineSubjectAccessLock;
use App\Services\ParentBinding\LineSubjectLockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #4335: Real two-connection concurrency regressions (REPEATABLE READ and READ COMMITTED)
 * proving that LINE login, guardian creation, guardian updateRelationship(), and guardian
 * revoke() serialize on the stable per-LINE advisory lock key with zero live session leaks
 * and zero InnoDB deadlocks under PERF_MULTI_GUARDIAN dual-read.
 */
class ParentLineLoginGuardianRevokeConcurrency4335Test extends TestCase
{
    use \Tests\Support\CleansCommittedRows;
    use RefreshDatabase;

    /** @var array<int, string|null> */
    protected $connectionsToTransact = [];

    private const LINE_ID = 'U4335dddddddddddddddddddddddddddd';
    private const RACE = 'guardian_race_4335';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::connection()->getDriverName(), 'This regression covers MySQL GET_LOCK + InnoDB concurrency.');
        config([
            'perfflags.multi_guardian_enabled' => true,
            'parent_binding.line_lock_timeout_seconds' => 1,
            'database.connections.' . self::RACE => config('database.connections.' . config('database.default')),
        ]);
        DB::purge(self::RACE);
    }

    protected function tearDown(): void
    {
        ParentSession::flushEventListeners();
        $race = DB::connection(self::RACE);
        while ($race->transactionLevel() > 0) {
            $race->rollBack();
        }
        try {
            $race->selectOne('SELECT RELEASE_LOCK(?)', [LineSubjectAccessLock::lockName(self::LINE_ID)]);
        } catch (\Throwable) {
        }
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        try {
            DB::selectOne('SELECT RELEASE_LOCK(?)', [LineSubjectAccessLock::lockName(self::LINE_ID)]);
        } catch (\Throwable) {
        }
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::table('ParentSession')->where('line_user_id', self::LINE_ID)->delete();
        DB::table('student_line_bindings')->where('line_user_id', self::LINE_ID)->delete();
        $guardianIds = DB::table('guardians')->where('line_user_id', self::LINE_ID)->pluck('id');
        DB::table('student_guardians')->whereIn('guardian_id', $guardianIds)->delete();
        DB::table('guardians')->whereIn('id', $guardianIds)->delete();
        DB::table('Student')->where('name', 'race-4335-concurrent')->delete();
        DB::table('security_audit_events')->where('event_type', 'parent.auth')
            ->where('occurred_at', '>=', now()->subMinutes(10))->delete();
        DB::disconnect(self::RACE);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function isolationLevels(): array
    {
        return [
            'repeatable read' => ['REPEATABLE READ'],
            'read committed' => ['READ COMMITTED'],
        ];
    }

    private function useIsolation(string $level): void
    {
        DB::statement("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
        DB::connection(self::RACE)->statement("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
        $this->assertSame(str_replace(' ', '-', $level), alltrue_race_isolation_level());
    }

    /** @return array{Student, StudentGuardian} */
    private function guardianLinkedStudent(): array
    {
        $student = Student::create([
            'name' => 'race-4335-concurrent', 'CampusID' => 1, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $guardian = Guardian::create([
            'display_name' => 'race-4335-guardian', 'phone' => '0900004335',
            'phone_normalized' => Guardian::normalizePhone('0900004335'), 'line_user_id' => self::LINE_ID,
        ]);
        $link = StudentGuardian::create([
            'student_id' => $student->id, 'guardian_id' => $guardian->id, 'campus_id' => 1,
            'role' => StudentGuardian::ROLE_GUARDIAN, 'is_primary' => true,
            'status' => StudentGuardian::STATUS_ACTIVE, 'notify_learning_feedback' => true,
            'notify_tuition' => true, 'source' => StudentGuardian::SOURCE_STAFF,
        ]);
        Http::fake(['https://api.line.me/v2/profile' => Http::response(['userId' => self::LINE_ID], 200)]);

        return [$student, $link];
    }

    private function activeSessions(Student $student): int
    {
        return ParentSession::query()->where('StudentID', $student->id)
            ->where('line_user_id', self::LINE_ID)->where('ExpiresAt', '>', now())->count();
    }

    #[DataProvider('isolationLevels')]
    public function test_in_flight_guardian_revoke_blocks_line_login_without_binding_row(string $level): void
    {
        $this->useIsolation($level);
        [$student, $link] = $this->guardianLinkedStudent();

        // Simulate an in-flight GuardianSyncService::revoke() holding the per-LINE lock on connection 2.
        $race = DB::connection(self::RACE);
        $lockName = LineSubjectAccessLock::lockName(self::LINE_ID);
        $this->assertSame(1, (int) $race->selectOne('SELECT GET_LOCK(?, 1) AS acquired', [$lockName])->acquired);
        $race->beginTransaction();
        $race->table('student_guardians')->where('id', $link->id)->update([
            'status' => StudentGuardian::STATUS_REVOKED,
            'is_primary' => false,
            'revoked_at' => now(),
        ]);

        // Login must fail closed with 503 while the revoke holds the per-LINE lock.
        $res = $this->postJson('/api/v1/parent/login-line', ['access_token' => 'valid-token']);
        $res->assertStatus(503);

        $race->commit();
        $race->selectOne('SELECT RELEASE_LOCK(?)', [$lockName]);
        $this->assertSame(0, $this->activeSessions($student));

        // After revoke commits and releases the lock, login sees access gone (404).
        $this->postJson('/api/v1/parent/login-line', ['access_token' => 'valid-token'])->assertStatus(404);
        $this->assertSame(0, $this->activeSessions($student));
    }

    #[DataProvider('isolationLevels')]
    public function test_in_flight_line_login_blocks_concurrent_guardian_revoke_and_revoke_then_expires_session(string $level): void
    {
        $this->useIsolation($level);
        [$student, $link] = $this->guardianLinkedStudent();

        $race = DB::connection(self::RACE);
        $lockName = LineSubjectAccessLock::lockName(self::LINE_ID);
        $lockBlocked = null;

        ParentSession::creating(function () use (&$lockBlocked, $race, $lockName): void {
            if ($lockBlocked !== null) {
                return;
            }
            // While login is creating the session, connection 2 cannot acquire the per-LINE lock.
            $acquired = (int) $race->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName])->acquired;
            $lockBlocked = ($acquired === 0);
            if ($acquired === 1) {
                $race->selectOne('SELECT RELEASE_LOCK(?)', [$lockName]);
            }
        });

        $this->postJson('/api/v1/parent/login-line', ['access_token' => 'valid-token'])->assertOk();
        $this->assertTrue($lockBlocked, 'revoke must wait for the in-flight login per-LINE lock');
        $this->assertSame(1, $this->activeSessions($student));

        // Once login commits and releases the lock, GuardianSyncService::revoke() immediately invalidates the session.
        app(GuardianSyncService::class)->revoke($link->fresh());
        $this->assertSame(0, $this->activeSessions($student));
    }

    #[DataProvider('isolationLevels')]
    public function test_concurrent_guardian_creation_under_lock_cannot_create_unserialized_login(string $level): void
    {
        $this->useIsolation($level);
        $student = Student::create([
            'name' => 'race-4335-concurrent', 'CampusID' => 1, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        Http::fake(['https://api.line.me/v2/profile' => Http::response(['userId' => self::LINE_ID], 200)]);

        // Connection 2 holds the per-LINE lock while creating the guardian (no row existed beforehand:
        // tests the exact READ COMMITTED gap-lock-free creation scenario from #4335).
        $race = DB::connection(self::RACE);
        $lockName = LineSubjectAccessLock::lockName(self::LINE_ID);
        $this->assertSame(1, (int) $race->selectOne('SELECT GET_LOCK(?, 1) AS acquired', [$lockName])->acquired);

        // Concurrent upsertRelationship on connection 1 must block and fail with timeout rather than racing unlocked.
        try {
            app(GuardianSyncService::class)->upsertRelationship($student, [
                'display_name' => 'race-4335-new',
                'phone' => '0900004335',
                'line_user_id' => self::LINE_ID,
            ]);
            $this->fail('Expected LineSubjectLockTimeoutException while connection 2 holds per-LINE lock');
        } catch (LineSubjectLockTimeoutException) {
            // Expected.
        }

        // Concurrent login on connection 1 also blocks while connection 2 holds the per-LINE lock.
        $this->postJson('/api/v1/parent/login-line', ['access_token' => 'valid-token'])->assertStatus(503);
        $this->assertSame(0, $this->activeSessions($student));

        $race->selectOne('SELECT RELEASE_LOCK(?)', [$lockName]);

        // Once released, upsertRelationship creates the guardian cleanly and login succeeds.
        $link = app(GuardianSyncService::class)->upsertRelationship($student, [
            'display_name' => 'race-4335-new',
            'phone' => '0900004335',
            'line_user_id' => self::LINE_ID,
        ]);
        $this->postJson('/api/v1/parent/login-line', ['access_token' => 'valid-token'])->assertOk();
        $this->assertSame(1, $this->activeSessions($student));

        // Revoke immediately clears the session with no binding row.
        app(GuardianSyncService::class)->revoke($link);
        $this->assertSame(0, $this->activeSessions($student));
    }

    #[DataProvider('isolationLevels')]
    public function test_update_relationship_serializes_with_line_login_without_deadlock(string $level): void
    {
        $this->useIsolation($level);
        [$student, $link] = $this->guardianLinkedStudent();

        $race = DB::connection(self::RACE);
        $lockName = LineSubjectAccessLock::lockName(self::LINE_ID);
        $this->assertSame(1, (int) $race->selectOne('SELECT GET_LOCK(?, 1) AS acquired', [$lockName])->acquired);

        // updateRelationship must serialize on the per-LINE lock before touching InnoDB rows (no link->guardian deadlock).
        try {
            app(GuardianSyncService::class)->updateRelationship($student, $link, [
                'display_name' => 'race-4335-renamed',
                'phone' => '0900004335',
                'line_user_id' => self::LINE_ID,
            ]);
            $this->fail('Expected LineSubjectLockTimeoutException while connection 2 holds per-LINE lock');
        } catch (LineSubjectLockTimeoutException) {
            // Expected.
        }

        $race->selectOne('SELECT RELEASE_LOCK(?)', [$lockName]);

        // After release, updateRelationship completes cleanly without 500 or deadlock.
        $updated = app(GuardianSyncService::class)->updateRelationship($student, $link, [
            'display_name' => 'race-4335-renamed',
            'phone' => '0900004335',
            'line_user_id' => self::LINE_ID,
        ]);
        $this->assertSame('race-4335-renamed', $updated->guardian->display_name);
        $this->postJson('/api/v1/parent/login-line', ['access_token' => 'valid-token'])->assertOk();
        $this->assertSame(1, $this->activeSessions($student));
    }
}
