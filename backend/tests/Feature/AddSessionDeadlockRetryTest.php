<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\StudentSignIn;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\Support\HourlyCourseFixture;
use Tests\TestCase;

/**
 * #4939: a deadlock inside add-session re-runs the whole transaction (DeadlockRetry::ATTEMPTS) with a fresh course
 * row, so an auto-approved past lesson ends with one lesson, one record and one set of counters, not a 500.
 */
class AddSessionDeadlockRetryTest extends TestCase
{
    use RefreshDatabase;
    use CleansCommittedRows;
    use HourlyCourseFixture;

    protected function connectionsToTransact()
    {
        return []; // Exercise Laravel's actual outermost transaction retry.
    }

    public function test_a_deadlock_after_the_lesson_is_written_replays_add_session_once(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse();
        $directorId = AuthToken::where('token', $token)->value('user_id');
        $date = today()->subDay()->toDateString();
        try {
            $sessionWritten = false;
            $deadlocks = 0;
            DB::connection()->beforeExecuting(function ($sql) use (&$sessionWritten, &$deadlocks) {
                $sql = strtolower($sql);
                if (str_starts_with($sql, 'insert into `classsession`')) {
                    $sessionWritten = true;

                    return;
                }
                // The first write after the lesson row: the attempt has already changed the lesson and maybe the course.
                if ($sessionWritten && !$deadlocks && preg_match('/^(insert|update) /', $sql)) {
                    $deadlocks++;
                    $error = new \PDOException('Deadlock found when trying to get lock; try restarting transaction');
                    $error->errorInfo = ['40001', 1213, $error->getMessage()];
                    throw new QueryException('mysql', $sql, [], $error);
                }
            });

            $response = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/add-session", [
                'session_date' => $date, 'start_time' => '10:00', 'auto_approve' => true,
            ])->assertCreated();

            $this->assertSame(1, $deadlocks, 'the first attempt was rolled back and the request re-ran');
            $this->assertSame(1, ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', $date)->count());
            $this->assertSame(1, LearningRecord::where('StudentClassID', $course->ID)->count());
            $deducted = (bool) $response->json('deducted');
            $used = $deducted ? 1 : 0;
            $this->assertLessThanOrEqual(1, StudentSignIn::where('StudentClassID', $course->ID)->count(), 'no second sign-in');
            $course->refresh();
            $this->assertSame($used, (int) $course->UsedSessions, 'counters are not applied twice');
            $this->assertSame(8 - $used, (int) $course->RemainingSessions);
        } finally {
            DB::table('UserCampus')->where('UserID', $directorId)->delete();
        }
    }
}
