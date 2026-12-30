<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\SharedPackagePlanningService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SubjectCreditFixtures;
use Tests\TestCase;

/** The reference commits after the first consistent read, before the rebalance selects rows for deletion. */
class SharedPoolRebalanceCurrentReadTest extends TestCase
{
    use DatabaseTruncation;
    use SubjectCreditFixtures;

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) DB::rollBack();
        DB::purge('pool_rebalance_peer');
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    public static function references(): array
    {
        return [['LearningRecord'], ['schedules'], ['package_session_ledger'], ['StudentClass']];
    }

    #[DataProvider('references')]
    public function test_rebalance_keeps_lessons_referenced_after_the_first_read(string $table): void
    {
        Carbon::setTestNow('2026-09-24 10:00:00');
        [$token, $source, $other] = $this->fixture(used: 0);
        $campus = (int) Student::findOrFail($source->StudentID)->CampusID;
        $pool = CoursePackage::create(['student_id' => $source->StudentID, 'campus_id' => $campus, 'name' => 'Synthetic',
            'total_sessions' => 4, 'remaining_sessions' => 4, 'used_sessions' => 0, 'rate' => 500, 'billing_mode' => 'count',
            'class_type' => 'one_on_one', 'paid' => true, 'enabled' => true, 'stop' => false]);
        foreach ([[$source, 4], [$other, 6]] as [$course, $weekday]) {
            StudentClass::whereKey($course->ID)->update(['PackageID' => $pool->id, 'StartDate' => '2026-10-01',
                'week1' => $weekday, 'time1' => '08:00', 'SessionDuration' => 60]);
        }
        $this->appendClassSession($source, '2026-10-01', 'scheduled');
        $session = ClassSession::where('StudentClassID', $source->ID)->firstOrFail();
        $row = match ($table) {
            'StudentClass' => ['scheduling_policy' => 'manual_occurrence'],
            'LearningRecord' => ['StudentClassID' => $source->ID, 'ClassSessionID' => $session->id,
                'TeacherID' => $source->TeacherID, 'Subject' => 'Synthetic', 'Content' => 'Synthetic',
                'SessionDate' => '2026-10-01', 'StartTime' => '08:00', 'EndTime' => '09:00', 'Status' => 'pending'],
            'schedules' => ['student_id' => $source->StudentID, 'student_course_id' => $source->ID,
                'teacher_id' => $source->TeacherID, 'branch_id' => $campus, 'subject' => 'Synthetic',
                'day_of_week' => 4, 'schedule_date' => '2026-10-01', 'start_time' => '08:00', 'end_time' => '09:00',
                'duration_hours' => 1, 'status' => 'scheduled', 'type' => 'normal'],
            'package_session_ledger' => ['package_id' => $pool->id, 'student_class_id' => $source->ID,
                'class_session_id' => $session->id, 'delta' => -1, 'reason' => 'attendance', 'created_at' => now(), 'updated_at' => now()],
        };
        require_once base_path('tests/Support/alltrueTestDatabase.php');
        config(['database.connections.pool_rebalance_peer' => alltrue_race_database_config(config('database.connections.mysql'))]);
        $peer = DB::connection('pool_rebalance_peer');
        $this->assertSame('REPEATABLE-READ', strtoupper(alltrue_race_isolation_level()));
        $plan = app(SharedPackagePlanningService::class);
        DB::beginTransaction();
        $this->assertCount(1, $plan->plannedSlots($pool)[0]);
        if ($table === 'StudentClass') {
            $key = $source->ID;
            $this->assertSame(1, $peer->table($table)->where('ID', $key)->update($row));
        } else {
            $key = $peer->table($table)->insertGetId($row);
        }
        $this->assertCount(1, $plan->plannedSlots($pool)[0], 'Plain reads still see the earlier snapshot.');
        $endpoint = "/api/v1/course-packages/{$pool->id}/rebalance";
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
        $response = $this->postJson($endpoint, ['dry_run' => true]);
        if ($table === 'package_session_ledger') {
            $response->assertStatus(409)->assertJsonPath('code', 'pool_changed');
            $this->assertSame(1, DB::transactionLevel());
            $this->assertSame(1, ClassSession::count());
            DB::commit();
            DB::beginTransaction();
            $response = $this->postJson($endpoint, ['dry_run' => true]);
            $response->assertOk()->assertJsonPath('remaining_sessions', 3)->assertJsonPath('planned_after', 3);
        }
        $proof = $response->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('preview_token');
        $this->postJson($endpoint, ['preview_token' => $proof])->assertOk()->assertJsonPath('dry_run', false);
        $this->assertDatabaseHas('ClassSession', ['id' => $session->id, 'StudentClassID' => $source->ID, 'Status' => 'scheduled']);
        DB::commit();
        $this->assertDatabaseHas($table, $table === 'StudentClass' ? ['ID' => $key] + $row : ['id' => $key]);
    }
}
