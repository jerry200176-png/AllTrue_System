<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\Support\HourlyCourseFixture;
use Tests\TestCase;

class HourlyCourseRepriceRetryTest extends TestCase
{
    use RefreshDatabase;
    use CleansCommittedRows;
    use HourlyCourseFixture;

    protected function connectionsToTransact()
    {
        return []; // Exercise Laravel's actual outermost transaction retry.
    }

    public function test_shortening_a_lesson_observes_a_rate_edit_committed_after_the_schedule_check(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 500, 'rate_unit' => 'hour', 'SessionCount' => 4,
            'RemainingSessions' => 4, 'TotalHours' => 8, 'SessionDuration' => 120, 'Charge' => 4000,
        ]);
        $directorId = AuthToken::where('token', $token)->value('user_id');
        $connection = DB::getDefaultConnection();
        config(['database.connections.concurrent_course' => config("database.connections.{$connection}")]);
        try {
            $lesson = DB::table('ClassSession')->insertGetId([
                'StudentClassID' => $course->ID, 'SessionDate' => '2030-01-07',
                'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'scheduled',
            ]);
            $rateChanged = false;
            DB::listen(function (QueryExecuted $query) use (&$rateChanged, $connection, $course) {
                // The ordinary schedule check has just opened the lesson writer's repeatable-read snapshot.
                if ($rateChanged || $query->connectionName !== $connection || !$query->connection->transactionLevel()
                    || !str_starts_with(strtolower($query->sql), 'select * from `studentclass`')
                    || str_contains(strtolower($query->sql), 'for update')) {
                    return;
                }
                $rateChanged = true;
                DB::connection('concurrent_course')->table('StudentClass')->where('ID', $course->ID)
                    ->update(['Rate' => 600, 'Charge' => 4800]);
            });
            $this->withToken($token)->patchJson("/api/v1/class-sessions/{$lesson}", ['status' => 'scheduled', 'end_time' => '19:00'])
                ->assertOk();
            $this->assertTrue($rateChanged);
            $this->assertSame(4200, (int) $course->refresh()->Charge);
            $this->assertSame(600, (int) DB::table('ClassSession')->where('id', $lesson)->value('session_charge'));
        } finally {
            DB::disconnect('concurrent_course');
            DB::table('UserCampus')->where('UserID', $directorId)->delete();
        }
    }

    public function test_rate_edit_replays_from_committed_prices_after_a_deadlock(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 500, 'rate_unit' => 'hour', 'SessionCount' => 4,
            'RemainingSessions' => 4, 'TotalHours' => 8, 'SessionDuration' => 120, 'Charge' => 3500,
        ]);
        $directorId = AuthToken::where('token', $token)->value('user_id');
        try {
            $lesson = DB::table('ClassSession')->insertGetId([
                'StudentClassID' => $course->ID, 'SessionDate' => '2030-01-07',
                'StartTime' => '18:00', 'EndTime' => '19:00', 'Status' => 'scheduled', 'session_charge' => 500,
            ]);
            $deadlocks = 0;
            DB::connection()->beforeExecuting(function ($sql) use (&$deadlocks) {
                if (!$deadlocks && str_starts_with(strtolower($sql), 'update `classsession` set `session_charge`')) {
                    $deadlocks++;
                    $error = new \PDOException('Deadlock found when trying to get lock; try restarting transaction');
                    $error->errorInfo = ['40001', 1213, $error->getMessage()];
                    throw new QueryException('mysql', $sql, [], $error);
                }
            });
            $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", ['rate_per_30min' => 600])
                ->assertOk()->assertJsonPath('Rate', 600)->assertJsonPath('Charge', 4200);
            $this->assertSame(1, $deadlocks);
            $this->assertSame(4200, (int) $course->refresh()->Charge);
            $this->assertSame(600, (int) DB::table('ClassSession')->where('id', $lesson)->value('session_charge'));
        } finally {
            DB::table('UserCampus')->where('UserID', $directorId)->delete();
        }
    }
}
