<?php

// ABOUTME: Reads a waiting plan debit return on one connection while a second real connection works on the same lesson (#6913).
// ABOUTME: Proves that reading leaves no row and no lock behind, and gives up quickly when the lesson is in use.

namespace Tests\Feature;

use App\Models\{AuthToken, BugReport, Campus, ClassSession, CoursePackage, Student, StudentClass, User};
use App\Operations\Inapp\InappAgentClients;
use App\Operations\{PopOperationCatalog, PopOperationService};
use App\Services\{PackageDeductionService, SessionDeductionService};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Testing\TestResponse;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

final class PendingCaseApprovalLockTest extends TestCase
{
    use CleansCommittedRows;
    use RefreshDatabase;

    /** @var array<int, string|null> */
    protected $connectionsToTransact = [];

    private const OTHER = 'attendance_6913';
    private const WRITTEN_BY_THE_PREVIEW = ['ClassSession', 'StudentClass', 'course_packages', 'package_session_ledger', 'session_deduction_ledger',
        'security_audit_events', 'bug_reports', 'bug_report_comments', 'pop_operation_requests', 'pop_execution_records', 'pop_approval_events'];

    private string $manifest;
    private string $token;
    /** @var array<string, int> table => the row the preview locks */
    private array $locked;
    private int $bugId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 09:00:00');
        config(['database.connections.'.self::OTHER => config('database.connections.'.config('database.default')), 'pop_inapp.github_repo' => 'test/project']);
        DB::purge(self::OTHER);

        $campus = (int) Campus::factory()->create()->id;
        [$hq, $teacher] = array_map(fn (string $type): User => User::create(['LoginName' => 'case-lock-'.$type, 'Name' => '合成人員',
            'PSW' => 'test-only', 'type' => $type, 'phone' => '0900000003']), ['S', 'T']);
        $this->token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $hq->id, 'token' => $this->token, 'expires_at' => now()->addDay()]);
        $student = Student::create(['name' => '合成學生', 'CampusID' => $campus, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $plan = CoursePackage::create(['student_id' => $student->id, 'campus_id' => $campus, 'name' => '合成方案', 'billing_mode' => 'count',
            'total_sessions' => 8, 'remaining_sessions' => 8, 'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_two', 'paid' => true, 'stop' => false, 'enabled' => true]);
        $course = StudentClass::create(['StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $teacher->id, 'by1' => 1,
            'Period' => 1, 'StartDate' => '2026-12-01', 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 1, 'Rate' => 500, 'MDate' => now(),
            'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120, 'UsedSessions' => 0, 'RemainingSessions' => 8,
            'ClassType' => 'one_on_two', 'PackageID' => $plan->id]);
        $lesson = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-12-16', 'StartTime' => '19:00:00',
            'EndTime' => '21:00:00', 'Status' => 'scheduled', 'Note' => '']);
        PackageDeductionService::deductUnderSlotRule((int) $plan->id, (int) $course->ID, (int) $lesson->id);
        DB::table('ClassSession')->where('id', $lesson->id)->update(['Status' => 'cancelled']);
        PackageDeductionService::recomputeCounters((int) $plan->id);
        SessionDeductionService::recomputeCounters((int) $course->ID);
        $this->bugId = (int) BugReport::create(['title' => '合成回報', 'description' => '合成', 'CampusID' => $campus,
            'reporter_user_id' => $hq->id, 'status' => 'in_progress'])->getKey();
        $this->locked = ['ClassSession' => (int) $lesson->id, 'StudentClass' => (int) $course->ID, 'course_packages' => (int) $plan->id, 'bug_reports' => $this->bugId];

        Http::fake(['*/issues/42' => Http::response(['number' => 42, 'state' => 'open', 'user' => ['login' => 'test'],
            'repository_url' => 'https://api.github.com/repos/test/project', 'body' => 'SourceRef: alltrue:bug_report:'.$this->bugId]), '*' => Http::response([])]);
        $this->manifest = (string) tempnam(sys_get_temp_dir(), 'case-lock-');
        file_put_contents($this->manifest, json_encode(['backend_sha' => str_repeat('a', 40)]));
        $service = new PopOperationService(app(PopOperationCatalog::class), null, $this->manifest);
        $this->app->instance(PopOperationService::class, $service);
        $actor = InappAgentClients::actor((int) InappAgentClients::issue($hq, 'fixture', [$campus])['record']['id']);
        $request = $service->createDraft('return-cancelled-plan-debit', ['campus_id' => $campus, 'bug_id' => $this->bugId, 'issue_number' => 42,
            'lesson_id' => (int) $lesson->id, 'course_id' => (int) $course->ID, 'package_id' => (int) $plan->id], 'case-lock', $actor, 'pop_machine', [$campus]);
        self::assertSame('succeeded', $service->runDryRun($request['id'], $actor, null, 'pop_machine', [$campus])['result']);
    }

    protected function tearDown(): void
    {
        DB::purge(self::OTHER); // closing the connection drops its open transaction
        @unlink($this->manifest);
        // CleansCommittedRows does not track a table keyed by UUID.
        $requests = DB::table('pop_operation_requests')->where('idempotency_key', 'case-lock')->pluck('id');
        foreach (['pop_execution_records', 'pop_approval_events'] as $table) DB::table($table)->whereIn('operation_id', $requests)->delete();
        DB::table('pop_operation_requests')->whereIn('id', $requests)->delete();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function read(): TestResponse
    {
        return $this->withToken($this->token)->getJson('/api/v1/pop/operations/inapp-logged-reviews/'.$this->bugId);
    }

    /** What another connection sees, so an uncommitted or leftover row cannot hide. @return array<string, string> */
    private function committed(): array
    {
        $rows = [];
        foreach (self::WRITTEN_BY_THE_PREVIEW as $table) $rows[$table] = json_encode(DB::connection(self::OTHER)->table($table)->get(), JSON_THROW_ON_ERROR);

        return $rows;
    }

    public function test_reading_rolls_its_preview_back_and_releases_every_lock(): void
    {
        $before = $this->committed();
        $written = [];
        DB::listen(function ($query) use (&$written): void {
            if ($query->connectionName !== self::OTHER && str_starts_with(strtolower($query->sql), 'insert into `package_session_ledger`')) $written[] = $query->sql;
        });
        $this->read()->assertOk()->assertJsonPath('data.state', 'ready')->assertJsonPath('data.after.used', 0);
        self::assertCount(1, $written, 'the preview really simulated the return');
        self::assertSame(0, DB::transactionLevel());
        self::assertSame($before, $this->committed());

        // Attendance or a cancellation on the same lesson can start at once.
        $other = DB::connection(self::OTHER);
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $other->beginTransaction();
        foreach ($this->locked as $table => $id) {
            self::assertNotNull($other->table($table)->where($table === 'StudentClass' ? 'ID' : 'id', $id)->lockForUpdate()->first(), $table);
        }
        $other->rollBack();
    }

    public function test_reading_gives_up_quickly_while_the_lesson_is_being_changed(): void
    {
        $before = $this->committed();
        $configured = DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        $other = DB::connection(self::OTHER);
        $other->beginTransaction();
        $other->table('ClassSession')->where('id', $this->locked['ClassSession'])->lockForUpdate()->first();

        $started = microtime(true);
        $this->read()->assertConflict()->assertJsonMissingPath('data');
        self::assertLessThan(6, microtime(true) - $started);
        self::assertSame(0, DB::transactionLevel());
        self::assertEquals($configured, DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds);
        // The other side was never blocked: it finishes its own write.
        $other->table('ClassSession')->where('id', $this->locked['ClassSession'])->update(['Note' => '合成異動']);
        $other->rollBack();

        self::assertSame($before, $this->committed());
        $this->read()->assertOk()->assertJsonPath('data.state', 'ready');
    }
}
