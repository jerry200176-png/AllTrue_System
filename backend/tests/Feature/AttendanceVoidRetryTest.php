<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\StudentSignIn;
use App\Services\SessionDeductionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\Support\HourlyCourseFixture;
use Tests\TestCase;

class AttendanceVoidRetryTest extends TestCase
{
    use RefreshDatabase;
    use CleansCommittedRows;
    use HourlyCourseFixture;

    protected function connectionsToTransact()
    {
        return []; // Exercise Laravel's outermost retry and actual rollback.
    }

    public function test_deadlock_after_void_and_reversal_replays_once(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse();
        $director = AuthToken::where('token', $token)->value('user_id');
        try {
            $lesson = DB::table('ClassSession')->insertGetId([
                'StudentClassID' => $course->ID, 'SessionDate' => now()->subDay()->toDateString(),
                'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
            ]);
            $record = StudentSignIn::create([
                'ClassSessionID' => $lesson, 'StudentClassID' => $course->ID, 'StudentID' => $course->StudentID,
                'SignInDT' => now()->subDay(), 'Status' => 'present', 'CampusID' => 1,
                'PersonType' => 'student', 'SessionDeducted' => true, 'MDT' => now(),
            ]);
            SessionDeductionService::deductForSession($course->ID, $lesson);
            $tries = 0;
            DB::connection()->beforeExecuting(function (string $sql) use (&$tries) {
                if (str_starts_with(strtolower($sql), 'update `classsession` set `status`') && ++$tries === 1) {
                    throw new \PDOException('Deadlock found when trying to get lock', 40001);
                }
            });
            $this->withToken($token)->deleteJson('/api/v1/attendance/' . $record->id, ['void_reason' => '測試核對'])
                ->assertOk()->assertJsonPath('session_reversed', true)->assertJsonPath('class_session_reverted', true);
            $this->assertSame(2, $tries);
            $this->assertNotNull($record->refresh()->VoidedAt);
            $this->assertSame('scheduled', DB::table('ClassSession')->where('id', $lesson)->value('Status'));
            $this->assertSame(1, DB::table('session_deduction_ledger')->where('class_session_id', $lesson)->where('event_type', 'reverse')->count());
        } finally {
            DB::table('UserCampus')->where('UserID', $director)->delete();
        }
    }
}
