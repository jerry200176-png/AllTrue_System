<?php

namespace Tests\Feature;

use App\Models\{ClassSession, CoursePackage};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\{CancelledLessonFixtures, CleansCommittedRows, PaymentReportRaceWorker};
use Tests\TestCase;

/** Cold HTTP workers need separate connections. A warm process can hide early metadata reads. */
final class CancelledLessonConcurrencyTest extends TestCase
{
    use CancelledLessonFixtures, CleansCommittedRows, PaymentReportRaceWorker, RefreshDatabase;

    protected array $connectionsToTransact = [];

    public static function contenders(): array
    {
        return [
            ['calendar', 'attendance'], ['calendar', 'convert'], ['attendance', 'calendar'], ['convert', 'calendar'],
            ['add', 'calendar'], ['manual', 'calendar'], ['add', 'attendance'], ['manual', 'convert'],
            ['add', 'convert', true], ['manual', 'attendance', true],
        ];
    }

    #[DataProvider('contenders')]
    public function test_only_one_request_can_use_the_last_place(string $first, string $second, bool $shared = false): void
    {
        [$course, $lesson] = $this->weekly(1);
        $booking = $course;
        if ($shared) {
            $pool = CoursePackage::create(['student_id' => $course->StudentID, 'campus_id' => $this->campus->id, 'name' => 'Shared',
                'class_type' => 'one_on_one', 'billing_mode' => 'count', 'total_sessions' => 1, 'remaining_sessions' => 1,
                'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session', 'paid' => true, 'stop' => false, 'enabled' => true]);
            $course->update(['PackageID' => $pool->id]);
            $booking = $this->course(['PackageID' => $pool->id, 'SubjectID' => 2, 'SessionCount' => 1, 'RemainingSessions' => 1]);
        }
        $this->cancel($lesson)->assertOk();
        $sign = $this->studySign((int) $course->StudentID);
        $studentCourse = "/api/v1/student-classes/{$booking->ID}";
        $slot = ['session_date' => '2027-01-04', 'start_time' => '15:00'];
        $requests = [
            'add' => [$studentCourse.'/add-session', $slot + ['duration_minutes' => 60]],
            'manual' => [$studentCourse.'/manual-sessions', $slot],
            'calendar' => ['/api/v1/schedules', [
                'student_id' => $course->StudentID, 'teacher_id' => $course->TeacherID, 'student_course_id' => $course->ID,
                'subject' => 'Math', 'day_of_week' => 7, 'start_time' => '15:00', 'end_time' => '16:00',
                'duration_hours' => 1, 'class_type' => $course->ClassType, 'status' => 'scheduled', 'type' => 'extra',
                'deduction' => 0, 'branch_id' => $this->campus->id, 'schedule_date' => '2027-01-03',
            ]],
            'attendance' => ['/api/v1/attendance', [
                'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
                'SessionDate' => '2026-12-24', 'StartTime' => '15:00', 'EndTime' => '16:00', 'Status' => 'present',
            ]],
            'convert' => ["/api/v1/attendance/{$sign->id}/convert-to-attended", ['student_class_id' => $course->ID]],
        ];
        [$winner, $loser] = $this->racePair($requests[$first], $requests[$second]);
        if (isset($pool)) $this->assertSame(1, $pool->refresh()->computeRemainingFromLedger());
        $this->assertSame($first === 'convert' ? 200 : 201, $winner['status']);
        $this->assertSame(409, $loser['status']);
        $this->assertSame('booking_quota_full', $loser['code']);
        $this->assertSame(1, ClassSession::whereIn('StudentClassID', [$course->ID, $booking->ID])->where('Status', '!=', 'cancelled')->count());
        $this->assertSame($first === 'calendar' ? 1 : 0, DB::table('schedules')->where('student_course_id', $course->ID)->count());
        $this->assertSame(in_array($first, ['attendance', 'convert'], true) ? 0 : 1, (int) $course->refresh()->RemainingSessions);
        if (isset($pool)) $this->assertSame(1, $pool->refresh()->computeRemainingFromLedger());
        $this->assertSame($first === 'convert', (bool) $sign->refresh()->SessionDeducted);
    }

    public function test_concurrent_subject_cancellations_reserve_one_group_slot(): void
    {
        [$plan, , $rows] = $this->groupPlan(4);
        $cancel = fn ($row) => ["/api/v1/class-sessions/{$row->id}", ['status' => 'cancelled'], 'PATCH'];
        $this->assertSame([200, 200], array_column($this->racePair(...array_map($cancel, $rows['2027-01-01'])), 'status'));
        $this->assertSame(1, \App\Services\Scheduling\LessonNotHeld::inPool($plan));
    }

    private function racePair(array $one, array $two): array
    {
        $timeout = (int) DB::selectOne('SELECT @@innodb_lock_wait_timeout AS t')->t;
        try {
            $this->raceAssertMysqlRr();
            $script = base_path('tests/Support/cancelled-lesson-worker.php');
            $pause = $this->racePause('from `student`');
            $a = $this->raceSpawn($script, ['token' => $this->director, 'request' => $one, 'pause' => $pause]);
            $this->raceAwait($pause['ready']);
            $attempt = $this->raceFile();
            $done = $this->raceFile();
            $b = $this->raceSpawn($script, [
                'token' => $this->director, 'request' => $two, 'attempt' => $attempt, 'done' => $done,
            ]);
            $this->raceAwait($attempt);
            $this->assertFileDoesNotExist($done);
            touch($pause['release']);
            return [$this->raceFinish($a), $this->raceFinish($b)];
        } finally {
            if (isset($pause)) touch($pause['release']);
            $this->raceTerminateAllWorkers();
            $this->raceCleanupFiles();
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.$timeout);
        }
    }
}
