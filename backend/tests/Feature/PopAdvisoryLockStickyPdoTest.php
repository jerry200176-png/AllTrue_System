<?php

namespace Tests\Feature;

use App\Models\BugReport;
use App\Models\BugReportComment;
use App\Models\BugReportStatusLog;
use App\Models\User;
use App\Operations\Inapp\InappRequesterGuard;
use App\Operations\Inapp\InappStandingPolicy;
use App\Operations\PopLockName;
use App\Operations\PopOperationCatalog;
use App\Operations\PopOperationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

/**
 * Sibling regression of #6827: on a fresh request connection (no outer RefreshDatabase
 * transaction, $recordsModified = false) with Laravel's sticky read/write PDO split,
 * InappStandingPolicy::approvePending() and PopOperationService::runApprovedLocally()
 * previously acquired GET_LOCK() on the read PDO and called RELEASE_LOCK() on the write
 * PDO after DB writes, silently leaking the session-scoped lock until disconnect.
 */
final class PopAdvisoryLockStickyPdoTest extends TestCase
{
    use CleansCommittedRows;
    use RefreshDatabase;

    /** @var array<int, string|null> */
    protected $connectionsToTransact = [];

    private const PEER = 'pop_lock_sticky_peer';

    private string $dir;
    private PopOperationService $service;
    private InappStandingPolicy $policy;
    private int $admin;
    private int $reporter;
    /** @var list<string> */
    private array $createdRequestIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::connection()->getDriverName(), 'Requires MySQL/MariaDB GET_LOCK.');
        Carbon::setTestNow(Carbon::parse('2026-10-14 10:00:00'));

        $this->dir = sys_get_temp_dir() . '/pop-lock-' . bin2hex(random_bytes(6));
        File::copyDirectory(dirname(base_path()) . '/operations', $this->dir);
        file_put_contents($this->dir . '/deployment.json', json_encode(['backend_sha' => str_repeat('a', 40)]));

        $catalog = new PopOperationCatalog($this->dir . '/catalog.yaml');
        $this->app->instance(PopOperationCatalog::class, $catalog);
        $this->service = new PopOperationService($catalog, null, $this->dir . '/deployment.json');
        $this->policy = new InappStandingPolicy($catalog);

        config([
            'pop_inapp.standing_policy_enabled' => true,
            'pop_inapp.daily_cap' => 20,
            'database.connections.' . self::PEER => config('database.connections.' . config('database.default')),
        ]);
        DB::purge(self::PEER);

        $this->admin = User::create([
            'LoginName' => 'popLockAdmin@test.com',
            'Name' => 'Admin',
            'PSW' => 'x',
            'type' => 'S',
            'phone' => (string) random_int(900000000, 999999999),
        ])->id;
        $this->reporter = User::create([
            'LoginName' => 'popLockRep@test.com',
            'Name' => 'Rep',
            'PSW' => 'x',
            'type' => 'T',
            'phone' => (string) random_int(900000000, 999999999),
        ])->id;

        $adminId = $this->admin;
        $this->app->instance(InappRequesterGuard::class, new class ($adminId) extends InappRequesterGuard {
            public function __construct(private readonly int $adminId) {}
            public function allows(object $request): bool { return true; }
            public function attributionUserId(object $request): int { return $this->adminId; }
        });
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($this->createdRequestIds !== []) {
            DB::table('pop_execution_records')->whereIn('operation_id', $this->createdRequestIds)->delete();
            DB::table('pop_approval_events')->whereIn('operation_id', $this->createdRequestIds)->delete();
            DB::table('pop_operation_requests')->whereIn('id', $this->createdRequestIds)->delete();
            $this->createdRequestIds = [];
        }
        DB::disconnect(self::PEER);
        Carbon::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_standing_policy_and_local_executor_release_advisory_locks_on_sticky_read_write_pdo_split(): void
    {
        $bugId = BugReport::create([
            'CampusID' => 1,
            'reporter_user_id' => $this->reporter,
            'title' => 'Sticky lock test',
            'description' => 'Verify GET_LOCK/RELEASE_LOCK share write PDO',
            'severity' => 'low',
            'status' => 'resolved',
        ])->id;
        $at = now()->subDays(20);
        BugReportComment::create([
            'bug_report_id' => $bugId,
            'author_user_id' => $this->admin,
            'body' => '請再試一次',
            'is_internal_note' => false,
            'created_at' => $at,
        ]);
        BugReportStatusLog::create([
            'bug_report_id' => $bugId,
            'changed_by' => $this->admin,
            'from_status' => 'in_progress',
            'to_status' => 'resolved',
            'note' => '[resolution_evidence]{"production_revision":"662960e5"}',
            'created_at' => $at,
        ]);

        $draft = $this->service->createDraft(
            'inapp-report-reporter-timeout',
            ['bug_ids' => [$bugId], 'campus_id' => 1, 'request_id' => 'req-sticky-001'],
            'idem-sticky-001',
            'api-client:7',
            'super_admin'
        );
        $requestId = (string) $draft['id'];
        $this->createdRequestIds[] = $requestId;
        $this->service->runDryRun($requestId, 'api-client:7', null, 'super_admin');

        // 1. Fresh request connection ($recordsModified = false): approvePending writes approval + audit rows.
        DB::purge(config('database.default'));
        $approved = $this->policy->approvePending($this->service, 1);
        $this->assertSame([$requestId], $approved['approved']);
        $this->assertLockFreeOnPeer('alltrue:pop:standing-policy');

        // 2. Fresh request connection ($recordsModified = false): runApprovedLocally acquires both
        //    alltrue:pop:executor and alltrue:pop:<id>, executes & verifies writes, and must release both.
        DB::purge(config('database.default'));
        $executed = $this->service->runApprovedLocally($requestId);
        $this->assertSame('succeeded', $executed['status']);
        $this->assertLockFreeOnPeer('alltrue:pop:executor');
        $this->assertLockFreeOnPeer('alltrue:pop:' . $requestId);
        $this->assertSame('closed', BugReport::query()->whereKey($bugId)->value('status'));
    }

    private function assertLockFreeOnPeer(string $rawName): void
    {
        $lockName = PopLockName::for($rawName);
        $free = (int) DB::connection(self::PEER)
            ->selectOne('SELECT IS_FREE_LOCK(?) AS free', [$lockName], false)->free;
        $this->assertSame(1, $free, "Advisory lock {$lockName} must be released after writes on sticky read/write PDOs.");
    }
}
