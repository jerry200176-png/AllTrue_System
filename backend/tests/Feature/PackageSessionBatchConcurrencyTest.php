<?php

namespace Tests\Feature;

use App\Models\{ClassSession, CoursePackage, Student, StudentClass, User, UserCampus};
use App\Services\PackageSessionBatchService;
use Illuminate\Foundation\Testing\{DatabaseTruncation, RefreshDatabaseState};
use Illuminate\Support\Facades\DB;
use Tests\Support\PaymentReportRaceWorker;
use Tests\TestCase;

/** Two committed InnoDB connections, using the same loopback-only harness as the ledger races. */
final class PackageSessionBatchConcurrencyTest extends TestCase
{
    use DatabaseTruncation, PaymentReportRaceWorker;

    protected function tearDown(): void
    {
        $this->raceTerminateAllWorkers();
        $this->raceCleanupFiles();
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    private function contend(array $proposal, ?array $pause = null): array
    {
        $file = $this->raceFile();

        return $this->raceSpawn(base_path('tests/Support/package-session-batch-worker.php'),
            $proposal + ['pause' => $pause, 'connection_file' => $file]) + ['connection_file' => $file];
    }

    public function test_different_subjects_cannot_both_book_the_last_slot_after_valid_previews(): void
    {
        $this->raceAssertMysqlRr();
        $student = Student::create(['name' => 'Batch learner', 'CampusID' => 1, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $package = CoursePackage::create(['student_id' => $student->id, 'campus_id' => 1, 'name' => 'Batch race',
            'total_sessions' => 1, 'remaining_sessions' => 1, 'used_sessions' => 0, 'billing_mode' => 'count',
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'stop' => false, 'enabled' => true]);
        $id = (int) $package->id;
        $actor = (int) User::create(['LoginName' => 'batch-director', 'Name' => 'Director', 'PSW' => 'test-only',
            'type' => 'D', 'phone' => '0900000000'])->id;
        $proposals = [];
        $courses = [];
        foreach ([1, 2] as $subject) {
            $teacher = User::create(['LoginName' => 'batch-teacher-'.$subject, 'Name' => 'Teacher '.$subject,
                'PSW' => 'test-only', 'type' => 'T', 'phone' => '090000000'.$subject]);
            UserCampus::create(['CampusID' => 1, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
            $courses[] = StudentClass::create(['StudentID' => $student->id, 'TeacherID' => $teacher->id,
                'GradeID' => 1, 'SubjectID' => $subject, 'StartDate' => today()->toDateString(), 'by1' => 1, 'MDate' => now(),
                'ScheduleMode' => 'count', 'scheduling_policy' => 'manual_occurrence', 'ClassType' => 'one_on_one',
                'SessionCount' => 1, 'RemainingSessions' => 1, 'UsedSessions' => 0, 'SessionDuration' => 60,
                'TotalHours' => 1, 'Rate' => 500, 'Charge' => 0, 'Stop' => 0, 'PackageID' => $id]);
        }
        foreach ($courses as $i => $course) {
            $slots = [['student_class_id' => (int) $course->ID, 'date' => today()->addDays(2 + $i)->toDateString(), 'start_time' => '16:00']];
            $preview = app(PackageSessionBatchService::class)->evaluate($id, $slots, $actor, [1]);
            self::assertTrue($preview['can_book']);
            $proposals[] = compact('id', 'actor', 'slots') + ['digest' => $preview['preview_digest']];
        }
        $pause = $this->racePause('from `course_packages`');
        $first = $this->contend($proposals[0], $pause);
        $this->raceAwait($pause['ready']);
        $second = $this->contend($proposals[1]);
        $connection = (int) file_get_contents($second['connection_file']);
        $deadline = microtime(true) + 3;
        do {
            $sql = DB::selectOne('SELECT INFO AS query_text FROM information_schema.PROCESSLIST WHERE ID = ?', [$connection]);
            $waiting = str_contains(strtolower((string) ($sql->query_text ?? '')), 'for update');
            if (!$waiting) usleep(5000);
        } while (!$waiting && microtime(true) < $deadline);
        touch($pause['release']);
        self::assertTrue($waiting, 'Second booking must be waiting on the first transaction');
        self::assertSame(1, $this->raceFinish($first)['created_count']);
        $blocked = $this->raceFinish($second);
        self::assertFalse($blocked['can_book']);
        self::assertSame('package_full', $blocked['conflicts'][0]['code']);
        self::assertSame(1, ClassSession::whereIn('StudentClassID', array_column($courses, 'ID'))->count());
        self::assertSame(1, $package->fresh()->computeRemainingFromLedger());
    }
}
