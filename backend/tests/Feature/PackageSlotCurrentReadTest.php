<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\CoursePackage;
use App\Models\PendingSwipe;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\PackageDeductionService;
use App\Services\SessionDeductionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #4454: callers wrap the deduction in a transaction that has already read, so under REPEATABLE READ its snapshot
 * predates the package lock. Two members of one group slot attending at once must still debit the slot once.
 * Runs without the test transaction (a second connection must see real commits) and deletes only its own rows.
 */
class PackageSlotCurrentReadTest extends TestCase
{
    use \Tests\Support\CleansCommittedRows;
    use RefreshDatabase;

    protected array $connectionsToTransact = [];

    private string $originalConnection;
    private int $lockTimeout;
    private array $initialSubjectIds = [], $seededSubjectIds = [], $ownedStudentIds = [], $ownedCourseIds = [], $ownedPackageIds = [];
    private array $otherDebits = [], $ownedUserIds = [];
    private int $victimRuns = 0;

    protected function afterRefreshingDatabase(): void
    {
        $this->initialSubjectIds = DB::table('Subject')->pluck('id')->all();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seededSubjectIds = array_values(array_diff(DB::table('Subject')->pluck('id')->all(), $this->initialSubjectIds));
        $this->originalConnection = DB::getDefaultConnection();
        $this->lockTimeout = (int) DB::selectOne('SELECT @@innodb_lock_wait_timeout AS value')->value;
        config(['database.connections.package_current' => config('database.connections.' . $this->originalConnection)]);
    }

    protected function tearDown(): void
    {
        foreach ($this->otherDebits as $other) {
            proc_terminate($other['proc']);
            proc_close($other['proc']);
        }
        $reader = DB::connection('package_current');
        while ($reader->transactionLevel() > 0) $reader->rollBack();
        DB::purge('package_current');
        DB::setDefaultConnection($this->originalConnection);
        DB::statement('SET SESSION innodb_lock_wait_timeout = ' . $this->lockTimeout);
        try {
            DB::table('package_session_ledger')->whereIn('package_id', $this->ownedPackageIds)->delete();
            $lessonIds = DB::table('ClassSession')->whereIn('StudentClassID', $this->ownedCourseIds)->pluck('id')->all();
            DB::table('schedule_audit_logs')->whereIn('session_id', $lessonIds)->delete();
            DB::table('LearningRecord')->whereIn('StudentClassID', $this->ownedCourseIds)->delete();
            DB::table('auth_tokens')->whereIn('user_id', $this->ownedUserIds)->delete();
            DB::table('UserCampus')->whereIn('UserID', $this->ownedUserIds)->delete();
            DB::table('User')->whereIn('id', $this->ownedUserIds)->delete();
            DB::table('session_deduction_ledger')->whereIn('student_class_id', $this->ownedCourseIds)->delete();
            DB::table('StudentSingIn')->whereIn('StudentClassID', $this->ownedCourseIds)->delete();
            DB::table('ClassSession')->whereIn('StudentClassID', $this->ownedCourseIds)->delete();
            DB::table('StudentClass')->whereIn('ID', $this->ownedCourseIds)->delete();
            DB::table('course_packages')->whereIn('id', $this->ownedPackageIds)->delete();
            DB::table('Student')->whereIn('id', $this->ownedStudentIds)->delete();
            DB::table('Subject')->whereIn('id', $this->seededSubjectIds)->delete();
            $this->assertSame(0, DB::table('StudentClass')->whereIn('ID', $this->ownedCourseIds)->count());
        } finally {
            parent::tearDown();
        }
    }

    /** #4470: two requests can have the same lesson and an older view of its ledger. */
    public function test_one_lesson_rejects_stale_debits_and_credits_but_can_be_attended_again(): void
    {
        $package = $this->makePackage();
        $course = $this->makeMember($package);
        $lesson = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $course, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);
        $reader = DB::connection('package_current');
        $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $debit = fn (int $minutes) => SessionDeductionService::deductForSession($course, $lesson, minutes: $minutes);
        $credit = fn () => SessionDeductionService::reverseForSession($course, $lesson);

        // Pin the old snapshot before the other connection commits. An ordinary read
        // must still see the old count, and the service must act on the new balance.
        $afterCommit = function (int $oldCount, callable $other, callable $late) use ($reader, $lesson): bool {
            $snapshotCount = fn () => $reader->table('session_deduction_ledger')->where('class_session_id', $lesson)->count();
            $reader->beginTransaction();
            $this->assertSame($oldCount, $snapshotCount());
            $this->assertTrue($other());
            $this->assertSame($oldCount, $snapshotCount());
            DB::setDefaultConnection('package_current');
            try {
                $changed = $late();
                $reader->commit();
                return $changed;
            } finally {
                DB::setDefaultConnection($this->originalConnection);
            }
        };

        $this->assertFalse($afterCommit(0, fn () => $debit(45), fn () => $debit(45)));
        $this->assertSame(9, (int) CoursePackage::findOrFail($package)->remaining_sessions);
        $this->assertFalse($afterCommit(1, $credit, $credit));
        $this->assertSame(10, (int) CoursePackage::findOrFail($package)->remaining_sessions);

        // With the first pair netted out, a new attendance is legitimate. The late
        // reversal must use its 75 minutes, not the 45 in the old snapshot.
        $this->assertTrue($afterCommit(2, fn () => $debit(75), $credit));
        $events = DB::table('session_deduction_ledger')->where('student_class_id', $course)->orderBy('id')->get();
        $this->assertSame(['deduct', 'reverse', 'deduct', 'reverse'], $events->pluck('event_type')->all());
        $this->assertSame([45, 45, 75, 75], $events->pluck('minutes')->map(fn ($n) => (int) $n)->all());
        $this->assertSame([-1, 1, -1, 1], DB::table('package_session_ledger')
            ->where('package_id', $package)->orderBy('id')->pluck('delta')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(10, (int) CoursePackage::findOrFail($package)->remaining_sessions);
    }

    public function test_slot_check_sees_a_debit_committed_after_the_callers_snapshot(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $pkg = $this->makePackage();
        [$first, $second] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        $lesson = fn (int $courseId) => DB::table('ClassSession')->insertGetId(['StudentClassID' => $courseId,
            'SessionDate' => '2026-04-16', 'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended']);
        [$firstLesson, $secondLesson] = [$lesson($first), $lesson($second)];

        // The second member's request: its transaction reads first (as ClassSessionController::update does).
        $reader = DB::connection('package_current');
        $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $reader->beginTransaction();
        $this->assertSame(0, $reader->table('package_session_ledger')->where('package_id', $pkg)->count());

        // Meanwhile the first member's attendance commits the slot debit.
        $this->assertTrue(SessionDeductionService::deductForSession($first, $firstLesson, 'attendance'));
        $this->assertSame(0, $reader->table('package_session_ledger')->where('package_id', $pkg)->count(),
            'precondition: the second request still reads its older snapshot');

        DB::setDefaultConnection('package_current');
        try {
            $this->assertTrue(SessionDeductionService::deductForSession($second, $secondLesson, 'attendance'));
            $reader->commit();
        } finally {
            DB::setDefaultConnection($this->originalConnection);
        }

        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->sum('delta'),
            'one group lesson debits the shared package once');
        $this->assertSame(0, DB::table('package_session_ledger')->where('class_session_id', $secondLesson)->count());
        $this->assertSame(9, (int) DB::table('course_packages')->where('id', $pkg)->value('remaining_sessions'),
            'the counter is recomputed from current rows, not the snapshot');
    }

    /** #4470: B carried no debit at 16:00 and acquires one at 18:00 after C's snapshot. */
    public function test_a_retimed_sibling_already_pays_for_the_new_slot_on_the_last_lesson(): void
    {
        $pkg = $this->makePackage();
        DB::table('course_packages')->where('id', $pkg)->update(['total_sessions' => 2, 'remaining_sessions' => 2]);
        [$a, $b, $c] = [$this->makeMember($pkg), $this->makeMember($pkg), $this->makeMember($pkg)];
        $first = $this->attendanceLesson($a, '16:00');
        $moving = $this->attendanceLesson($b, '16:00');
        $last = $this->attendanceLesson($c, '18:00', 'scheduled');
        $this->assertTrue(SessionDeductionService::deductForSession($a, $first));
        $this->assertTrue(SessionDeductionService::deductForSession($b, $moving));
        $this->assertSame(1, DB::table('package_session_ledger')->where('package_id', $pkg)->count());

        $this->afterSiblingMoved($moving, function () use ($pkg, $last, $c): void {
            $this->assertNull(app(\App\Services\SharedPackagePlanningService::class)->usedUpRefusal($pkg, $last));
            $this->assertFalse(PackageDeductionService::isKnownLesson($pkg, $last, '19:00'));
            $this->assertTrue(SessionDeductionService::deductForSession($c, $last));
        });

        $this->assertSame(-2, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->sum('delta'));
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('class_session_id', $moving)->sum('delta'));
        $this->assertSame(0, DB::table('package_session_ledger')->where('class_session_id', $last)->count());
        $this->assertSame(1, DB::table('session_deduction_ledger')->where('class_session_id', $last)->count());
        $this->assertSame(0, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
    }

    /** No new ledger row: the only charged lesson moved away, so 16:00 needs its own debit. */
    public function test_a_departed_carrier_no_longer_covers_attendance_at_the_old_time(): void
    {
        $pkg = $this->makePackage();
        [$a, $b] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        $moving = $this->attendanceLesson($a, '16:00');
        $last = $this->attendanceLesson($b, '16:00', 'scheduled');
        $this->assertTrue(SessionDeductionService::deductForSession($a, $moving));

        $this->afterSiblingMoved($moving, function () use ($pkg, $last, $b): void {
            $this->assertFalse(PackageDeductionService::isKnownLesson($pkg, $last));
            $this->assertTrue(PackageDeductionService::isKnownLesson($pkg, $last, '18:00'));
            $this->assertTrue(SessionDeductionService::deductForSession($b, $last));
        });

        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('class_session_id', $last)->sum('delta'));
        $this->assertSame(8, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
    }

    private function attendanceLesson(int $courseId, string $time, string $status = 'attended'): int
    {
        return (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseId, 'SessionDate' => '2026-04-16', 'Status' => $status,
            'StartTime' => $time, 'EndTime' => $time === '16:00' ? '18:00' : '20:00',
        ]);
    }

    private function afterSiblingMoved(int $moving, callable $attend): void
    {
        $reader = DB::connection('package_current');
        $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $time = fn () => $reader->table('ClassSession')->where('id', $moving)->value('StartTimeHM');
        $reader->beginTransaction();
        try {
            $this->assertSame('16:00', $time());
            DB::transaction(static function () use ($moving): void {
                PackageDeductionService::lockForRetime($moving);
                DB::table('ClassSession')->where('id', $moving)->update(['StartTime' => '18:00', 'EndTime' => '20:00']);
                PackageDeductionService::reslotRetimedSession($moving, '16:00', 'attended');
            });
            $this->assertSame('18:00', DB::table('ClassSession')->where('id', $moving)->value('StartTimeHM'));
            $this->assertSame('16:00', $time());
            DB::setDefaultConnection('package_current');
            $attend();
            $reader->commit();
        } finally {
            DB::setDefaultConnection($this->originalConnection);
            $reader->rollBack();
        }
    }

    public function test_a_busy_sibling_retries_the_whole_transaction_without_waiting_under_the_package_lock(): void
    {
        $pkg = $this->makePackage();
        [$a, $b] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        $first = $this->attendanceLesson($a, '16:00');
        $other = $this->attendanceLesson($b, '16:00');
        $this->assertTrue(SessionDeductionService::deductForSession($a, $first));

        $locker = DB::connection('package_current');
        $locker->beginTransaction();
        $tries = 0;
        DB::statement('SET SESSION innodb_lock_wait_timeout = 2');
        try {
            $locker->table('ClassSession')->where('id', $first)->lockForUpdate()->first();
            DB::transaction(function () use (&$tries, $locker, $b, $other, $pkg): void {
                if (++$tries === 2) {
                    $this->assertSame(0, DB::table('session_deduction_ledger')->where('class_session_id', $other)->count());
                    $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->sum('delta'));
                    $locker->commit();
                }
                try {
                    $this->assertTrue(SessionDeductionService::deductForSession($b, $other));
                } catch (\Throwable $e) {
                    $this->assertTrue(\App\Support\DeadlockRetry::causedBy($e));
                    $this->assertSame(40001, $e->getCode());
                    throw $e;
                }
            }, \App\Support\DeadlockRetry::ATTEMPTS);
        } finally {
            $locker->rollBack();
        }

        $this->assertSame(2, $tries);
        $this->assertSame(1, DB::table('session_deduction_ledger')->where('class_session_id', $other)->count());
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->sum('delta'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
    }

    public function test_when_the_lesson_stays_locked_no_partial_debit_or_counter_change_survives(): void
    {
        $pkg = $this->makePackage();
        [$a, $b] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        $first = $this->attendanceLesson($a, '16:00');
        $other = $this->attendanceLesson($b, '16:00');
        $this->assertTrue(SessionDeductionService::deductForSession($a, $first));
        $locker = DB::connection('package_current');
        $locker->beginTransaction();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 2');
        try {
            $locker->table('ClassSession')->where('id', $first)->lockForUpdate()->first();
            SessionDeductionService::deductForSession($b, $other);
            $this->fail('A busy sibling must not be skipped or read from an older snapshot.');
        } catch (\PDOException $e) {
            $this->assertSame(40001, $e->getCode());
            $cause = $e;
            while (!$cause instanceof \Illuminate\Database\QueryException && $cause->getPrevious()) {
                $cause = $cause->getPrevious();
            }
            $this->assertInstanceOf(\Illuminate\Database\QueryException::class, $cause);
            $this->assertStringContainsString('nowait', strtolower($cause->getSql()));
        } finally {
            $locker->rollBack();
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('session_deduction_ledger')->where('class_session_id', $other)->count());
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->sum('delta'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
    }

    public function test_a_waiting_swipe_match_reloads_the_pending_row_and_commits_once(): void
    {
        [$pkg, $course, $lesson, $student, $peer] = $this->holdSiblingSlot();
        $swipe = PendingSwipe::create([
            'RFID' => 'R'.random_int(100000, 999999), 'StudentID' => $student,
            'CampusID' => 1, 'SwipeAt' => '2026-04-16 16:02:00', 'Reason' => 'no_course',
        ]);
        try {
            $this->releaseAfterRollback($peer, $pkg);
            $this->withToken($this->directorToken())->postJson("/api/v1/pending-swipes/{$swipe->id}/match", [
                'StudentClassID' => $course, 'ClassSessionID' => $lesson,
            ])->assertCreated();
            $this->assertDatabaseMissing('PendingSwipe', ['id' => $swipe->id]);
            $this->assertSlotRecordedOnce($pkg, $lesson, $peer);
        } finally {
            PendingSwipe::query()->whereKey($swipe->id)->delete();
        }
    }

    public function test_a_pending_swipe_retimed_between_attempts_is_not_consumed(): void
    {
        [$pkg, $course, $lesson, $student, $peer] = $this->holdSiblingSlot();
        $swipe = PendingSwipe::create([
            'RFID' => 'R'.random_int(100000, 999999), 'StudentID' => $student,
            'CampusID' => 1, 'SwipeAt' => '2026-04-16 16:02:00', 'Reason' => 'no_course',
        ]);
        try {
            $this->releaseAfterRollback($peer, $pkg, fn () => $peer->table('PendingSwipe')
                ->where('id', $swipe->id)->update(['SwipeAt' => '2026-04-16 20:00:00']));
            $this->withToken($this->directorToken())->postJson("/api/v1/pending-swipes/{$swipe->id}/match", [
                'StudentClassID' => $course, 'ClassSessionID' => $lesson,
            ])->assertStatus(409);
            $this->assertDatabaseHas('PendingSwipe', ['id' => $swipe->id, 'SwipeAt' => '2026-04-16 20:00:00']);
            $this->assertDatabaseMissing('StudentSingIn', ['ClassSessionID' => $lesson]);
            $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $lesson]);
        } finally {
            PendingSwipe::query()->whereKey($swipe->id)->delete();
        }
    }

    public function test_attendance_swipe_retries_after_rollback_and_records_one_attendance(): void
    {
        [$pkg, , $lesson, $student, $peer] = $this->holdSiblingSlot();
        $this->releaseAfterRollback($peer, $pkg);
        $this->assertSame(201, $this->swipeStudent($student)->getStatusCode());
        $this->assertSlotRecordedOnce($pkg, $lesson, $peer);
    }

    public function test_a_continuously_busy_attendance_swipe_refuses_without_partial_writes(): void
    {
        [$pkg, , $lesson, $student, $peer] = $this->holdSiblingSlot();
        $times = [];
        // Count completed top-level rollbacks, independent of how the driver renders the lock clause.
        $writer = DB::connection();
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class,
            static function ($event) use ($writer, &$times): void {
                if ($event->connection === $writer && $writer->transactionLevel() === 0) $times[] = hrtime(true);
            });
        $response = $this->swipeStudent($student);
        $peer->rollBack();
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('attendance_busy', $response->getData(true)['error']);
        $this->assertCount(\App\Support\DeadlockRetry::ATTEMPTS, $times);
        $this->assertGreaterThanOrEqual(30000000, end($times) - $times[0]);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertDatabaseMissing('StudentSingIn', ['ClassSessionID' => $lesson]);
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $lesson]);
        $this->assertDatabaseHas('ClassSession', ['id' => $lesson, 'Status' => 'scheduled']);
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
    }

    public function test_orphan_close_reloads_the_open_sign_in_and_backfills_once_after_rollback(): void
    {
        $this->travelTo(now()->setDate(2026, 4, 17)->startOfDay());
        [$pkg, $course, $lesson, $student, $peer] = $this->holdSiblingSlot();
        $orphan = \App\Models\StudentSignIn::create([
            'StudentClassID' => $course, 'StudentID' => $student, 'CampusID' => 1, 'TeacherID' => 78171,
            'GradeID' => 1, 'SubjectID' => 1, 'Memo' => 'swipe-rfid', 'Status' => 'present',
            'SignInDT' => '2026-04-16 15:30:00', 'MDT' => now(), 'PersonType' => 'student', 'SessionDeducted' => false,
        ]);
        // This test commits its fixtures. Only run the command against this one synthetic orphan.
        $this->assertSame([$orphan->id], DB::table('StudentSingIn')->whereNull('SignOutDT')
            ->whereNull('VoidedAt')->where('SignInDT', '<', today())->pluck('id')->all());
        $this->releaseAfterRollback($peer, $pkg);
        $this->artisan('student-signin:close-orphans')->expectsOutput('Closed 1 orphan StudentSignIn record(s).')->assertSuccessful();
        $this->assertSame('2026-04-16 18:00:00', $orphan->fresh()->SignOutDT);
        $this->assertSlotRecordedOnce($pkg, $lesson, $peer);
    }

    public function test_a_changed_card_between_attempts_cannot_mark_the_previous_student(): void
    {
        [$pkg, , $lesson, $student, $peer] = $this->holdSiblingSlot();
        $this->releaseAfterRollback($peer, $pkg, fn () => $peer->table('Student')->where('id', $student)
            ->update(['RFID' => 'new-card']));
        $this->assertSame(409, $this->swipeStudent($student)->getStatusCode());
        $this->assertDatabaseMissing('StudentSingIn', ['ClassSessionID' => $lesson]);
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $lesson]);
    }

    private function swipeStudent(int $student): \Illuminate\Http\JsonResponse
    {
        $card = 'R'.random_int(100000, 999999);
        DB::table('Student')->where('id', $student)->update(['RFID' => $card, 'enable' => 1]);
        $request = \Illuminate\Http\Request::create('/', 'POST', ['RFID' => $card, 'SwipeAt' => '2026-04-16 16:00:00']);
        $request->attributes->set('api_campus_id', 1);

        return app(\App\Http\Controllers\AttendanceController::class)->swipe($request);
    }

    private function holdSiblingSlot(): array
    {
        $pkg = $this->makePackage();
        [$a, $b] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        $first = $this->attendanceLesson($a, '16:00');
        $other = $this->attendanceLesson($b, '16:00', 'scheduled');
        $this->assertTrue(SessionDeductionService::deductForSession($a, $first));
        $peer = DB::connection('package_current');
        $peer->beginTransaction();
        $peer->table('ClassSession')->where('id', $first)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 2');

        return [$pkg, $b, $other, (int) StudentClass::findOrFail($b)->StudentID, $peer];
    }

    private function releaseAfterRollback($peer, int $pkg, ?callable $change = null): void
    {
        $writer = DB::connection();
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class,
            static function ($event) use ($peer, $writer, $pkg, $change) {
                if ($event->connection !== $writer || $writer->transactionLevel() || !$peer->transactionLevel()) return;
                // Only the full rollback makes it possible for the other writer to acquire the package.
                $peer->table('course_packages')->where('id', $pkg)->lock('for update nowait')->first();
                if ($change) $change();
                $peer->commit();
            });
    }

    private function assertSlotRecordedOnce(int $pkg, int $lesson, $peer): void
    {
        $this->assertSame(0, $peer->transactionLevel(), 'A rollback must have released the competing writer');
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, DB::table('StudentSingIn')->where('ClassSessionID', $lesson)->count());
        $this->assertDatabaseHas('StudentSingIn', ['ClassSessionID' => $lesson, 'SessionDeducted' => true]);
        $this->assertSame(1, DB::table('session_deduction_ledger')->where('class_session_id', $lesson)->count());
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->sum('delta'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
    }

    public function test_the_used_up_notice_sees_a_debit_committed_after_the_callers_snapshot(): void
    {
        // #4731: two subjects checking in at once on the pool's last lesson must not both be told "用完".
        $pkg = $this->makePackage(); // 10 bought
        [$first, $second] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        $debit = fn (int $course, int $n) => DB::table('package_session_ledger')->insert(array_fill(0, $n, ['package_id' => $pkg,
            'student_class_id' => $course, 'class_session_id' => null, 'delta' => -1, 'reason' => 'attendance', 'created_at' => now(), 'updated_at' => now()]));
        $debit($first, 9);

        $reader = DB::connection('package_current');
        $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $reader->beginTransaction();
        $this->assertSame(-9, (int) $reader->table('package_session_ledger')->where('package_id', $pkg)->sum('delta'));
        $debit($first, 1); // the other subject's check-in commits the 10th lesson first
        $debit($second, 1); // this request's own debit: the 11th

        DB::setDefaultConnection('package_current');
        try {
            $this->assertSame('共用方案已超出 1 堂，請先續課。', app(\App\Services\SharedPackagePlanningService::class)->usedUpNotice($pkg));
            $reader->commit();
        } finally {
            DB::setDefaultConnection($this->originalConnection);
        }
    }

    public function test_the_current_read_does_not_hold_up_another_package_debiting_the_next_lesson(): void
    {
        // Lessons created together get adjacent ids; a lock on a class_session_id range would make them wait on each other.
        [$a, $b] = [$this->makePackage(), $this->makePackage()];
        [$memberA, $memberB] = [$this->makeMember($a), $this->makeMember($b)];
        $lesson = fn (int $courseId, string $date) => DB::table('ClassSession')->insertGetId(['StudentClassID' => $courseId,
            'SessionDate' => $date, 'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended']);
        SessionDeductionService::deductForSession($memberA, $lesson($memberA, '2026-04-09'), 'attendance');
        SessionDeductionService::deductForSession($memberB, $lesson($memberB, '2026-04-09'), 'attendance');
        [$nextA, $nextB] = [$lesson($memberA, '2026-04-16'), $lesson($memberB, '2026-04-16')];

        $reader = DB::connection('package_current');
        $reader->beginTransaction();
        DB::setDefaultConnection('package_current');
        try {
            $this->assertTrue(SessionDeductionService::deductForSession($memberA, $nextA, 'attendance'));
        } finally {
            DB::setDefaultConnection($this->originalConnection);
        }

        // Package A's transaction is still open, holding its locks; package B must not wait for it.
        // Also assert the locking read on package_session_ledger stays free of SQL ORDER BY (which lets MySQL pick a PRIMARY scan).
        DB::statement('SET SESSION innodb_lock_wait_timeout = 2');
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->assertTrue(SessionDeductionService::deductForSession($memberB, $nextB, 'attendance'));
            $ledgerLockQueries = array_values(array_filter(
                array_map(static fn (array $q): string => (string) ($q['query'] ?? ''), DB::getQueryLog()),
                static fn (string $sql): bool => str_contains($sql, 'package_session_ledger')
                    && stripos($sql, 'select') === 0
                    && stripos($sql, 'lock in share mode') !== false
            ));
            $this->assertNotEmpty($ledgerLockQueries);
            foreach ($ledgerLockQueries as $sql) {
                $this->assertStringNotContainsStringIgnoringCase('order by', $sql, 'locking read must use package_id index, not PRIMARY scan');
            }
        } finally {
            DB::disableQueryLog();
        }
        $reader->commit();

        foreach ([$a, $b] as $pkg) {
            $this->assertSame(-2, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->sum('delta'));
        }
    }

    public function test_first_debits_of_two_packages_without_ledger_rows_survive_their_gap_lock_deadlock(): void
    {
        // #4470: with no ledger rows, both current reads lock the same index gap and then both insert into it. Package A
        // debits in another process; this lighter transaction is the deadlock victim and its outermost transaction re-runs.
        [$a, $b, $other] = $this->raceFirstDebits('attended');

        $this->assertTrue(SessionDeductionService::deductForSession($b['course'], $b['lesson'], 'attendance'));
        $this->assertBothDebitedOnce($a, $b, $other);
    }

    public function test_a_calendar_attendance_whose_debit_is_the_deadlock_victim_runs_again_whole(): void
    {
        // The deduction is nested in the request's transaction: the deadlock must reach it, not be swallowed (#4470).
        [$a, $b, $other] = $this->raceFirstDebits('scheduled');

        $this->withHeaders(['Authorization' => 'Bearer ' . $this->directorToken(), 'Accept' => 'application/json'])
            ->patchJson("/api/v1/class-sessions/{$b['lesson']}", ['status' => 'attended'])->assertOk();
        $this->assertBothDebitedOnce($a, $b, $other);
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $b['lesson'])->value('Status'));
        $this->assertSame(1, DB::table('StudentSingIn')->where('ClassSessionID', $b['lesson'])->count(), 'the rerun leaves one sign-in (#4931)');
    }

    /** #6687 (Codex P1): under REPEATABLE READ, reversing carrier A after another connection commits B's reversal must not hand off to B. */
    public function test_group_slot_handoff_sees_sibling_cancellation_committed_after_callers_snapshot(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $pkg = $this->makePackage();
        [$courseA, $courseB] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        $lessonA = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseA, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);
        $lessonB = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseB, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);

        $this->assertTrue(SessionDeductionService::deductForSession($courseA, $lessonA, 'attendance'));
        $this->assertTrue(SessionDeductionService::deductForSession($courseB, $lessonB, 'attendance'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        $reader = DB::connection('package_current');
        $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $reader->beginTransaction();
        $this->assertSame('attended', (string) $reader->table('ClassSession')->where('id', $lessonB)->value('Status'));
        $this->assertSame(1, $reader->table('session_deduction_ledger')->where('class_session_id', $lessonB)->count());

        $this->assertTrue(SessionDeductionService::reverseForSession($courseB, $lessonB, 'status_adjust'));
        DB::table('ClassSession')->where('id', $lessonB)->update(['Status' => 'cancelled']);

        // Plain snapshot on package_current still sees B as attended with 1 course-ledger row.
        $this->assertSame('attended', (string) $reader->table('ClassSession')->where('id', $lessonB)->value('Status'));
        $this->assertSame(1, $reader->table('session_deduction_ledger')->where('class_session_id', $lessonB)->count());

        DB::setDefaultConnection('package_current');
        try {
            $this->assertTrue(SessionDeductionService::reverseForSession($courseA, $lessonA, 'status_adjust'));
            DB::table('ClassSession')->where('id', $lessonA)->update(['Status' => 'cancelled']);
            $reader->commit();
        } finally {
            DB::setDefaultConnection($this->originalConnection);
        }

        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonA)->sum('delta'));
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->sum('delta'));
        $this->assertSame(0, DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->count());
        $this->assertSame(10, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
        $this->assertSame(0, (int) CoursePackage::findOrFail($pkg)->used_sessions);
    }

    /** #6687 (Codex P1): under REPEATABLE READ, if sibling B retimes out of 16:00 and gets a new 18:00 debit after A's snapshot, A must still hand 16:00 to C. */
    public function test_group_slot_handoff_sees_sibling_retime_committed_after_callers_snapshot(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $pkg = $this->makePackage();
        [$courseA, $courseB, $courseC] = [$this->makeMember($pkg), $this->makeMember($pkg), $this->makeMember($pkg)];
        $mk = static fn (int $courseId): int => (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseId, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);
        [$lessonA, $lessonB, $lessonC] = [$mk($courseA), $mk($courseB), $mk($courseC)];

        // A is package-only carrier at 16:00; B and C are normally attended at 16:00.
        $this->assertTrue(\App\Services\PackageDeductionService::deductUnderSlotRule($pkg, $courseA, $lessonA, 'attended'));
        \App\Services\PackageDeductionService::recomputeCounters($pkg);
        $this->assertTrue(SessionDeductionService::deductForSession($courseB, $lessonB, 'attendance'));
        $this->assertTrue(SessionDeductionService::deductForSession($courseC, $lessonC, 'attendance'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        // Pin A's caller snapshot BEFORE B retimes to 18:00.
        $reader = DB::connection('package_current');
        $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $reader->beginTransaction();
        $this->assertSame('16:00', (string) $reader->table('ClassSession')->where('id', $lessonB)->value('StartTimeHM'));

        // B moves from 16:00 to 18:00 and receives its own 18:00 debit on the default connection.
        DB::table('ClassSession')->where('id', $lessonB)->update(['StartTime' => '18:00', 'EndTime' => '20:00']);
        $this->assertTrue(\App\Services\PackageDeductionService::reslotRetimedSession($lessonB, '16:00', 'attended'));
        $this->assertSame(8, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        // Plain snapshot on package_current STILL sees B at 16:00.
        $this->assertSame('16:00', (string) $reader->table('ClassSession')->where('id', $lessonB)->value('StartTimeHM'));

        // A reverses on package_current: slotNet(..., currentRead: true) must see B is now at 18:00 and hand 16:00 to C.
        DB::setDefaultConnection('package_current');
        try {
            $this->assertTrue(SessionDeductionService::reverseForSession($courseA, $lessonA, 'status_adjust'));
            DB::table('ClassSession')->where('id', $lessonA)->update(['Status' => 'cancelled']);
            $reader->commit();
        } finally {
            DB::setDefaultConnection($this->originalConnection);
        }

        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonA)->sum('delta'));
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->sum('delta'));
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonC)->sum('delta'));
        $this->assertSame(8, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
    }

    /** #6687 (Codex P2): ScheduleController::retroLeave uses DeadlockRetry and hands off then credits cleanly across same-slot siblings. */
    public function test_retro_leave_hands_off_slot_debit_then_credits_when_last_sibling_leaves(): void
    {
        $pkg = $this->makePackage();
        [$courseA, $courseB] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        $lessonA = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseA, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);
        $lessonB = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseB, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);
        $this->assertTrue(SessionDeductionService::deductForSession($courseA, $lessonA, 'attendance'));
        $this->assertTrue(SessionDeductionService::deductForSession($courseB, $lessonB, 'attendance'));
        $api = $this->withHeaders(['Authorization' => 'Bearer ' . $this->directorToken(), 'Accept' => 'application/json']);

        $api->postJson('/api/v1/schedules/retro-leave', [
            'student_course_id' => $courseA, 'class_session_id' => $lessonA, 'session_date' => '2026-04-16', 'reason' => '補請假A',
        ])->assertOk();
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonA)->sum('delta'));
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->sum('delta'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        $api->postJson('/api/v1/schedules/retro-leave', [
            'student_course_id' => $courseB, 'class_session_id' => $lessonB, 'session_date' => '2026-04-16', 'reason' => '補請假B',
        ])->assertOk();
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->sum('delta'));
        $this->assertSame(10, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
    }

    /** #6687 (Codex P1): under REPEATABLE READ, reversing carrier A sees a course B bound and attended after A's snapshot. */
    public function test_group_slot_handoff_sees_course_bound_and_attended_after_callers_snapshot(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $pkg = $this->makePackage();
        $courseA = $this->makeMember($pkg);
        // Course B starts unbound (PackageID = null) with a scheduled lesson in the same slot.
        $courseBModel = StudentClass::create([
            'StudentID' => $this->makeStudent(), 'GradeID' => 1, 'SubjectID' => 2, 'TeacherID' => 78171, 'by1' => 1,
            'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 10,
            'RemainingSessions' => 10, 'UsedSessions' => 0, 'SessionDuration' => 120, 'ClassType' => 'one_on_two',
            'Rate' => 500, 'rate_unit' => 'session', 'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Stop' => 0,
            'PackageID' => null, 'PackageTotalSessions' => null, 'PackageName' => null,
        ]);
        $courseB = $this->ownedCourseIds[] = (int) $courseBModel->ID;

        $lessonA = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseA, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);
        $lessonB = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseB, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);

        // A carries the slot debit before B is bound.
        $this->assertTrue(SessionDeductionService::deductForSession($courseA, $lessonA, 'attendance'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        // Pin A's caller snapshot BEFORE B is bound to $pkg.
        $reader = DB::connection('package_current');
        $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $reader->beginTransaction();
        $this->assertSame([$courseA], $reader->table('StudentClass')->where('PackageID', $pkg)->pluck('ID')->map(fn ($id) => (int) $id)->all());

        // On default connection, bind B into $pkg and attend B at 16:00 (package debit skipped because A carries 16:00).
        DB::table('StudentClass')->where('ID', $courseB)->update(['PackageID' => $pkg, 'PackageTotalSessions' => 10, 'PackageName' => '並發時段方案']);
        DB::table('ClassSession')->where('id', $lessonB)->update(['Status' => 'attended']);
        $this->assertTrue(SessionDeductionService::deductForSession($courseB, $lessonB, 'attendance'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        // Plain snapshot on package_current STILL sees only courseA in $pkg.
        $this->assertSame([$courseA], $reader->table('StudentClass')->where('PackageID', $pkg)->pluck('ID')->map(fn ($id) => (int) $id)->all());

        // A reverses on package_current: currentMemberIds() before lockPackage() must see newly bound B and hand off 16:00 to B.
        DB::setDefaultConnection('package_current');
        try {
            $this->assertTrue(SessionDeductionService::reverseForSession($courseA, $lessonA, 'status_adjust'));
            DB::table('ClassSession')->where('id', $lessonA)->update(['Status' => 'cancelled']);
            $reader->commit();
        } finally {
            DB::setDefaultConnection($this->originalConnection);
        }

        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonA)->sum('delta'));
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->sum('delta'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
        $this->assertSame(1, (int) CoursePackage::findOrFail($pkg)->used_sessions);
    }

    /** #6687 (Codex P2): concurrent approval rollbacks on different-teacher package members survive StudentClass sibling-lock deadlock via DeadlockRetry. */
    public function test_concurrent_approval_rollbacks_on_different_teacher_package_members_retry_cleanly(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $pkg = $this->makePackage();
        $mkTeacher = function (string $tag): int {
            $t = User::create([
                'LoginName' => "rb-teacher-{$tag}-" . uniqid() . '@t.com', 'Name' => "老師{$tag}", 'PSW' => 's',
                'type' => 'T', 'phone' => 911000000 + random_int(1, 9999), 'TeachingSessionCount' => 1,
            ]);
            return $this->ownedUserIds[] = (int) $t->id;
        };
        [$teacherA, $teacherB] = [$mkTeacher('a'), $mkTeacher('b')];
        [$courseA, $courseB] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        DB::table('StudentClass')->where('ID', $courseA)->update(['TeacherID' => $teacherA]);
        DB::table('StudentClass')->where('ID', $courseB)->update(['TeacherID' => $teacherB]);

        $lessonA = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseA, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);
        $lessonB = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseB, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);

        $recA = \App\Models\LearningRecord::create([
            'StudentClassID' => $courseA, 'ClassSessionID' => $lessonA, 'TeacherID' => $teacherA, 'Subject' => 'Math',
            'Content' => '評量A', 'Progress' => '第一章', 'Status' => 'pending',
            'SessionDate' => '2026-04-16', 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
        ]);
        $recB = \App\Models\LearningRecord::create([
            'StudentClassID' => $courseB, 'ClassSessionID' => $lessonB, 'TeacherID' => $teacherB, 'Subject' => 'English',
            'Content' => '評量B', 'Progress' => '第一章', 'Status' => 'pending',
            'SessionDate' => '2026-04-16', 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
        ]);

        $api = $this->withHeaders(['Authorization' => 'Bearer ' . $this->directorToken(), 'Accept' => 'application/json']);
        $api->postJson("/api/v1/learning-records/{$recA->id}/approve", [])->assertOk();
        $api->postJson("/api/v1/learning-records/{$recB->id}/approve", [])->assertOk();
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonA)->sum('delta'));
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->sum('delta'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        // Helper process holds X-lock on courseB and waits to take S-lock on StudentClass(PackageID=$pkg) once rollbackA holds courseA.
        require_once base_path('tests/Support/alltrueTestDatabase.php');
        $db = alltrue_race_database_config(config('database.connections.' . $this->originalConnection));
        $proc = proc_open([PHP_BINARY, '-r', self::OTHER_COURSE_LOCK, '--', $pkg, $courseB],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(),
            ['DSN' => "mysql:host={$db['host']};port={$db['port']};dbname={$db['database']}", 'USER' => $db['username'], 'PASS' => $db['password']]);
        $this->assertIsResource($proc);
        $this->otherDebits[] = $other = ['proc' => $proc, 'pipes' => $pipes];
        $this->assertSame('locked', $this->otherDebitLine($other));

        $released = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$released, $other): void {
            $lower = strtolower($sql);
            if (!$released && str_contains($lower, 'studentclass') && (str_contains($lower, 'lock in share mode') || str_contains($lower, 'for share'))) {
                $released = true;
                fwrite($other['pipes'][0], "\n");
                fflush($other['pipes'][0]);
                usleep(50_000);
            }
        });

        try {
            $api->postJson("/api/v1/learning-records/{$recA->id}/rollback-approval", [])->assertOk();
        } finally {
            if (!$released) {
                fwrite($other['pipes'][0], "\n");
                fflush($other['pipes'][0]);
            }
        }
        $this->assertTrue($released, 'rollbackApproval must execute the sibling StudentClass sharedLock read');
        $this->assertSame('committed', $this->otherDebitLine($other));

        $this->assertSame('pending', $recA->fresh()->Status);
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonA)->sum('delta'));
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->sum('delta'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        // Rolling back B now credits the pool back cleanly.
        $api->postJson("/api/v1/learning-records/{$recB->id}/rollback-approval", [])->assertOk();
        $this->assertSame('pending', $recB->fresh()->Status);
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->sum('delta'));
        $this->assertSame(10, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
        $this->assertSame(0, (int) CoursePackage::findOrFail($pkg)->used_sessions);
    }

    /** #6687 (Codex P2): concurrent deletions of blank approved learning records on different-teacher package members survive deadlock via DeadlockRetry. */
    public function test_concurrent_approved_record_deletions_on_different_teacher_package_members_retry_cleanly(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $pkg = $this->makePackage();
        $mkTeacher = function (string $tag): int {
            $t = User::create([
                'LoginName' => "del-teacher-{$tag}-" . uniqid() . '@t.com', 'Name' => "老師{$tag}", 'PSW' => 's',
                'type' => 'T', 'phone' => 911000000 + random_int(1, 9999), 'TeachingSessionCount' => 0,
            ]);
            return $this->ownedUserIds[] = (int) $t->id;
        };
        [$teacherA, $teacherB] = [$mkTeacher('a'), $mkTeacher('b')];
        [$courseA, $courseB] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        DB::table('StudentClass')->where('ID', $courseA)->update(['TeacherID' => $teacherA]);
        DB::table('StudentClass')->where('ID', $courseB)->update(['TeacherID' => $teacherB]);

        $lessonA = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseA, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);
        $lessonB = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseB, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);

        // Blank approved records are deletable (not teacher-locked) and still trigger syncOnRollback() -> reverseForSession().
        $recA = \App\Models\LearningRecord::create([
            'StudentClassID' => $courseA, 'ClassSessionID' => $lessonA, 'TeacherID' => $teacherA, 'Subject' => 'Math',
            'Content' => '', 'Progress' => '', 'Status' => 'pending',
            'SessionDate' => '2026-04-16', 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
        ]);
        $recB = \App\Models\LearningRecord::create([
            'StudentClassID' => $courseB, 'ClassSessionID' => $lessonB, 'TeacherID' => $teacherB, 'Subject' => 'English',
            'Content' => '', 'Progress' => '', 'Status' => 'pending',
            'SessionDate' => '2026-04-16', 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
        ]);

        $api = $this->withHeaders(['Authorization' => 'Bearer ' . $this->directorToken(), 'Accept' => 'application/json']);
        $api->postJson("/api/v1/learning-records/{$recA->id}/approve", [])->assertOk();
        $api->postJson("/api/v1/learning-records/{$recB->id}/approve", [])->assertOk();
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        require_once base_path('tests/Support/alltrueTestDatabase.php');
        $db = alltrue_race_database_config(config('database.connections.' . $this->originalConnection));
        $proc = proc_open([PHP_BINARY, '-r', self::OTHER_COURSE_LOCK, '--', $pkg, $courseB],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(),
            ['DSN' => "mysql:host={$db['host']};port={$db['port']};dbname={$db['database']}", 'USER' => $db['username'], 'PASS' => $db['password']]);
        $this->assertIsResource($proc);
        $this->otherDebits[] = $other = ['proc' => $proc, 'pipes' => $pipes];
        $this->assertSame('locked', $this->otherDebitLine($other));

        $released = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$released, $other): void {
            $lower = strtolower($sql);
            if (!$released && str_contains($lower, 'studentclass') && (str_contains($lower, 'lock in share mode') || str_contains($lower, 'for share'))) {
                $released = true;
                fwrite($other['pipes'][0], "\n");
                fflush($other['pipes'][0]);
                usleep(50_000);
            }
        });

        try {
            $api->deleteJson("/api/v1/learning-records/{$recA->id}")->assertOk();
        } finally {
            if (!$released) {
                fwrite($other['pipes'][0], "\n");
                fflush($other['pipes'][0]);
            }
        }
        $this->assertTrue($released, 'destroy must execute the sibling StudentClass sharedLock read');
        $this->assertSame('committed', $this->otherDebitLine($other));

        $this->assertNull(\App\Models\LearningRecord::find($recA->id));
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonA)->sum('delta'));
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->sum('delta'));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        $api->deleteJson("/api/v1/learning-records/{$recB->id}")->assertOk();
        $this->assertNull(\App\Models\LearningRecord::find($recB->id));
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lessonB)->sum('delta'));
        $this->assertSame(10, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
        $this->assertSame(0, (int) CoursePackage::findOrFail($pkg)->used_sessions);
    }

    /** #6687 (Astra review): destroy() re-checks isFilledAndApproved and ownership on the locked row so interleaved fill+approve is never deleted or reversed. */
    public function test_destroy_refuses_record_that_became_filled_and_approved_or_reassigned_after_route_binding(): void
    {
        $pkg = $this->makePackage();
        $teacher = User::create([
            'LoginName' => 'fresh-app-teacher-' . uniqid() . '@t.com', 'Name' => '評量老師', 'PSW' => 's',
            'type' => 'T', 'phone' => 911000000 + random_int(1, 9999), 'TeachingSessionCount' => 0,
        ]);
        $this->ownedUserIds[] = (int) $teacher->id;
        [$courseA, $courseB] = [$this->makeMember($pkg), $this->makeMember($pkg)];
        DB::table('StudentClass')->where('ID', $courseA)->update(['TeacherID' => $teacher->id]);

        $lesson = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseA, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);
        $staleBound = \App\Models\LearningRecord::create([
            'StudentClassID' => $courseA, 'ClassSessionID' => $lesson, 'TeacherID' => $teacher->id, 'Subject' => 'Math',
            'Content' => '', 'Progress' => '', 'Status' => 'pending',
            'SessionDate' => '2026-04-16', 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
        ]);
        // Snapshot stale route-bound model before concurrent fill + approve commits.
        $staleBeforeApprove = clone $staleBound;

        $token = $this->directorToken();
        $director = AuthToken::where('token', $token)->firstOrFail();
        $directorUser = User::findOrFail($director->user_id);

        // Interleaved teacher fill + director approve commits before destroy() acquires the row lock.
        DB::table('LearningRecord')->where('id', $staleBound->id)->update(['Content' => '老師實際填寫的評量正文', 'Progress' => '第三章']);
        $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'])
            ->postJson("/api/v1/learning-records/{$staleBound->id}/approve", [])->assertOk();
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
        $this->assertSame(1, (int) $teacher->fresh()->TeachingSessionCount);

        $makeRequest = static function () use ($directorUser): \Illuminate\Http\Request {
            $req = \Illuminate\Http\Request::create('/api/v1/learning-records/0', 'DELETE');
            $req->attributes->set('auth_role', 'director');
            $req->attributes->set('auth_campus_ids', [1]);
            $req->attributes->set('auth_user', $directorUser);

            return $req;
        };

        $res = app(\App\Http\Controllers\LearningRecordController::class)->destroy($makeRequest(), $staleBeforeApprove);
        $this->assertSame(409, $res->getStatusCode());
        $this->assertSame('approved_assessment_teacher_locked', $res->getData(true)['code'] ?? null);
        $this->assertSame('approved', \App\Models\LearningRecord::findOrFail($staleBound->id)->Status);
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
        $this->assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $pkg)->where('class_session_id', $lesson)->sum('delta'));
        $this->assertSame(1, (int) $teacher->fresh()->TeachingSessionCount);

        // Even if the record stayed blank, a status change (pending -> approved) after binding must refuse with 409 and keep the debit.
        DB::table('LearningRecord')->where('id', $staleBound->id)->update(['Content' => '', 'Progress' => '']);
        $resStatus = app(\App\Http\Controllers\LearningRecordController::class)->destroy($makeRequest(), clone $staleBeforeApprove);
        $this->assertSame(409, $resStatus->getStatusCode());
        $this->assertNotNull(\App\Models\LearningRecord::find($staleBound->id));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);

        // Interleaved ownership change (StudentClassID reassigned) must also refuse with 409 without deleting or reversing.
        $staleReassigned = clone $staleBeforeApprove;
        DB::table('LearningRecord')->where('id', $staleBound->id)->update(['StudentClassID' => $courseB]);
        $res2 = app(\App\Http\Controllers\LearningRecordController::class)->destroy($makeRequest(), $staleReassigned);
        $this->assertSame(409, $res2->getStatusCode());
        $this->assertNotNull(\App\Models\LearningRecord::find($staleBound->id));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkg)->remaining_sessions);
    }

    /** Holds X-lock on courseB with undo weight so InnoDB picks rollbackA as deadlock victim when both read PackageID members. */
    private const OTHER_COURSE_LOCK = <<<'PHP'
        [, $pkg, $courseB] = array_map('intval', $argv);
        $pdo = new PDO(getenv('DSN'), getenv('USER'), getenv('PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
        $pdo->beginTransaction();
        $pdo->query("SELECT ID FROM StudentClass WHERE ID = $courseB FOR UPDATE")->fetchAll();
        for ($i = 0; $i < 100; $i++) $pdo->exec("UPDATE StudentClass SET TotalHours = TotalHours + 1 WHERE ID = $courseB");
        $pdo->exec("UPDATE StudentClass SET TotalHours = TotalHours - 100 WHERE ID = $courseB");
        echo "locked\n";
        fgets(STDIN);
        try {
            $pdo->query("SELECT ID FROM StudentClass WHERE PackageID = $pkg ORDER BY ID LOCK IN SHARE MODE")->fetchAll();
            $pdo->commit();
            echo "committed\n";
        } catch (PDOException $e) {
            echo 'failed ', $e->getMessage(), "\n";
        }
        PHP;

    /** Two group packages without ledger rows, a lesson each; package A's first debit holds its locks in another process. */
    private function raceFirstDebits(string $statusB): array
    {
        $lesson = function (string $status): array {
            $course = $this->makeMember($pkg = $this->makePackage());
            return ['package' => $pkg, 'course' => $course, 'lesson' => DB::table('ClassSession')->insertGetId(['StudentClassID' => $course,
                'SessionDate' => '2026-04-16', 'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => $status])];
        };
        [$a, $b] = [$lesson('attended'), $lesson($statusB)];
        $other = $this->startOtherDebit($a);
        PackageSessionLedger::creating(function (PackageSessionLedger $row) use ($b, $other) {
            if ((int) $row->package_id === $b['package'] && ++$this->victimRuns === 1) {
                fwrite($other['pipes'][0], "insert\n"); // package A inserts into the gap this transaction has locked too
            }
        });
        DB::statement('SET SESSION innodb_lock_wait_timeout = 20');

        return [$a, $b, $other];
    }

    private function assertBothDebitedOnce(array $a, array $b, array $other): void
    {
        $this->assertSame('committed', $this->otherDebitLine($other), 'package A debits in the other transaction');
        $this->assertSame(2, $this->victimRuns, 'the deadlock victim runs again');
        foreach ([$a, $b] as $side) {
            $this->assertSame([-1], DB::table('package_session_ledger')->where('package_id', $side['package'])->pluck('delta')
                ->map(fn ($delta) => (int) $delta)->all());
        }
        $this->assertSame(1, DB::table('session_deduction_ledger')->where('student_class_id', $b['course'])->count(),
            'the rolled-back run leaves no course debit behind');
    }

    /** Package A's first debit as PackageDeductionService runs it, in a race worker that waits before its insert. */
    private function startOtherDebit(array $a): array
    {
        require_once base_path('tests/Support/alltrueTestDatabase.php');
        $db = alltrue_race_database_config(config('database.connections.' . $this->originalConnection));
        $proc = proc_open([PHP_BINARY, '-r', self::OTHER_DEBIT, '--', $a['package'], $a['course'], $a['lesson']],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(),
            ['DSN' => "mysql:host={$db['host']};port={$db['port']};dbname={$db['database']}", 'USER' => $db['username'], 'PASS' => $db['password']]);
        $this->assertIsResource($proc);
        $this->otherDebits[] = $other = ['proc' => $proc, 'pipes' => $pipes];
        $this->assertSame('locked', $this->otherDebitLine($other));

        return $other;
    }

    private function otherDebitLine(array $other): string
    {
        stream_set_timeout($other['pipes'][1], 30);
        $line = fgets($other['pipes'][1]);

        return $line === false ? 'no answer: ' . stream_get_contents($other['pipes'][2]) : trim($line);
    }

    /** Locks package A and reads its ledger current (a gap lock); its extra undo makes InnoDB pick the test's side as victim. */
    private const OTHER_DEBIT = <<<'PHP'
        [, $pkg, $course, $lesson] = array_map('intval', $argv);
        $pdo = new PDO(getenv('DSN'), getenv('USER'), getenv('PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
        $pdo->beginTransaction();
        $pdo->query("SELECT id FROM course_packages WHERE id = $pkg FOR UPDATE")->fetchAll();
        for ($i = 0; $i < 100; $i++) $pdo->exec("UPDATE course_packages SET used_sessions = used_sessions + 1 WHERE id = $pkg");
        $pdo->exec("UPDATE course_packages SET used_sessions = used_sessions - 100 WHERE id = $pkg");
        $pdo->query("SELECT class_session_id, delta, reason FROM package_session_ledger WHERE package_id = $pkg LOCK IN SHARE MODE")->fetchAll();
        echo "locked\n";
        fgets(STDIN);
        try {
            $pdo->exec("INSERT INTO package_session_ledger (package_id, student_class_id, class_session_id, delta, reason, created_at, updated_at)"
                . " VALUES ($pkg, $course, $lesson, -1, 'attendance', NOW(), NOW())");
            $pdo->commit();
            echo "committed\n";
        } catch (PDOException $e) {
            echo 'failed ', $e->getMessage(), "\n";
        }
        PHP;

    private function directorToken(): string
    {
        $director = User::create(['LoginName' => 'deadlock-dir-' . uniqid() . '@t.com', 'Name' => '主任', 'PSW' => 's',
            'type' => 'A', 'phone' => 900000000, 'MustChangePassword' => false]);
        $this->ownedUserIds[] = (int) $director->id;
        UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        AuthToken::create(['user_id' => $director->id, 'token' => $token = bin2hex(random_bytes(16)), 'expires_at' => now()->addDay()]);

        return $token;
    }

    private function makePackage(): int
    {
        return $this->ownedPackageIds[] = (int) CoursePackage::create(['student_id' => $this->makeStudent(), 'campus_id' => 1,
            'name' => '並發時段方案', 'total_sessions' => 10, 'remaining_sessions' => 10, 'used_sessions' => 0, 'rate' => 500,
            'rate_unit' => 'session', 'class_type' => 'one_on_two', 'paid' => false, 'stop' => false, 'enabled' => true])->id;
    }

    private function makeStudent(): int
    {
        return $this->ownedStudentIds[] = (int) Student::factory()->create(['CampusID' => 1])->id;
    }

    private function makeMember(int $packageId): int
    {
        $pkg = CoursePackage::findOrFail($packageId);
        $course = StudentClass::create([
            'StudentID' => $this->makeStudent(), 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 78171, 'by1' => 1,
            'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 10,
            'RemainingSessions' => 10, 'UsedSessions' => 0, 'SessionDuration' => 120, 'ClassType' => 'one_on_two',
            'Rate' => 500, 'rate_unit' => 'session', 'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Stop' => 0,
            'PackageID' => $pkg->id, 'PackageTotalSessions' => 10, 'PackageName' => $pkg->name,
        ]);

        return $this->ownedCourseIds[] = (int) $course->ID;
    }
}
