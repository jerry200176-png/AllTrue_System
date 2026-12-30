<?php

// ABOUTME: Locks the standing rule for package-total-sessions-adjust: off by default, and each clause it owns (7, 9, 11, plus 6 and 8 from the plan) has a case that breaks it.
// ABOUTME: A request the rule refuses stays with the super admin; a request it approved is cancelled if the rule is switched off before it runs.

namespace Tests\Feature\Ops;

use App\Models\ApiClient;
use App\Models\BugReport;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\User;
use App\Operations\PackageTotalCutStandingPolicy;
use App\Operations\PopOperationCatalog;
use App\Operations\PopOperationService;
use App\Operations\Strategies\PackageTotalSessionsAdjustStrategy;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class PackageTotalCutStandingPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const OP = PackageTotalSessionsAdjustStrategy::OPERATION;
    private const ISSUE = 6781;
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $dir;
    private PopOperationService $service;
    private PackageTotalCutStandingPolicy $policy;
    private int $admin;
    private int $client;
    private int $n = 0;
    private string $issueState = 'open';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-30 10:00:00'));
        $this->dir = sys_get_temp_dir() . '/pop-cut-policy-' . bin2hex(random_bytes(6));
        File::copyDirectory(dirname(base_path()) . '/operations', $this->dir);
        file_put_contents($this->dir . '/deployment.json', json_encode(['backend_sha' => self::SHA]));
        $catalog = new PopOperationCatalog($this->dir . '/catalog.yaml');
        $this->app->instance(PopOperationCatalog::class, $catalog);
        $this->service = new PopOperationService($catalog, null, $this->dir . '/deployment.json');
        $this->app->instance(PopOperationService::class, $this->service);
        $this->policy = new PackageTotalCutStandingPolicy($catalog);
        $this->app->instance(PackageTotalCutStandingPolicy::class, $this->policy);
        // Both switches on for the tests; the shipped state (both off) has its own test.
        config(['pop_package_total_cut.standing_policy_enabled' => true, 'pop_inapp.github_repo' => 'acme/school']);
        $this->editPolicy('lifecycle: frozen', 'lifecycle: active');
        $this->admin = User::create(['LoginName' => 'cutAdmin@test.com', 'Name' => 'A', 'PSW' => 'x', 'type' => 'S', 'phone' => 900000001])->id;
        $client = new ApiClient(['Name' => 'pop-cut', 'ApiKeyHash' => hash('sha256', 'k'), 'CampusID' => 1, 'Active' => 1,
            'Purpose' => 'pop_control_plane', 'Scopes' => ['pop:draft', 'pop:dry-run']]);
        $client->save();
        $this->client = (int) $client->getKey();
        Http::fake(fn (Request $r) => match (true) {
            str_contains($r->url(), '/issues/' . self::ISSUE . '/comments') => Http::response([]),
            $r->url() === 'https://api.github.com/repos/acme/school/issues/' . self::ISSUE => Http::response(['number' => self::ISSUE,
                'repository_url' => 'https://api.github.com/repos/acme/school', 'state' => $this->issueState, 'state_reason' => null,
                'user' => ['login' => 'github-actions[bot]'], 'body' => 'SourceRef: alltrue:bug_report:' . (int) BugReport::query()->max('id')]),
            default => Http::response('', 599),
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function editPolicy(string $from, string $to): void
    {
        $file = $this->dir . '/policies/' . PackageTotalCutStandingPolicy::FILE;
        file_put_contents($file, str_replace($from, $to, (string) file_get_contents($file)));
    }

    /** A lesson-count package in campus 1 with $future weekly planned lessons and nothing used. */
    private function package(int $total, int $future): int
    {
        $student = ++$this->n;
        DB::table('Student')->insert(['id' => $student, 'name' => 's' . $student, 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1]);
        $pkg = (int) CoursePackage::create(['student_id' => $student, 'campus_id' => 1, 'name' => 'plan', 'billing_mode' => 'count', 'total_sessions' => $total,
            'remaining_sessions' => $total, 'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one',
            'paid' => false, 'stop' => false, 'enabled' => true])->id;
        $course = (int) DB::table('StudentClass')->insertGetId(['StudentID' => $student, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1,
            'Period' => 4, 'Pay' => 0, 'Rate' => 500, 'TotalHours' => 8, 'StartDate' => now()->toDateString(), 'ClassType' => 'one_on_one',
            'ScheduleMode' => 'count', 'SessionCount' => $total, 'PackageTotalSessions' => $total, 'Stop' => 0, 'Paid' => 0, 'Charge' => 0, 'PackageID' => $pkg]);
        for ($k = 1; $k <= $future; $k++) {
            ClassSession::create(['StudentClassID' => $course, 'SessionDate' => now()->addWeeks($k)->toDateString(), 'StartTime' => '16:00:00',
                'EndTime' => '18:00:00', 'Status' => 'scheduled', 'Note' => '']);
        }

        return $pkg;
    }

    /** Draft and dry-run a cut as the machine client does, citing an open report unless $report is false. Returns the request id. */
    private function drafted(int $pkg, int $newTotal, bool $report = true, ?string $rid = null, ?string $actor = null): string
    {
        $rid ??= 'req-' . ++$this->n;
        $bug = $report ? BugReport::create(['CampusID' => 1, 'reporter_user_id' => $this->admin, 'title' => 'T', 'description' => 'D',
            'severity' => 'low', 'status' => 'triaged'])->id : null;
        $p = ['bug_id' => $bug, 'campus_id' => 1, 'decision_reference' => 'issue-6850', 'expected_cancel_session_ids' => [], 'expected_digest' => null,
            'expected_total' => (int) CoursePackage::find($pkg)->total_sessions, 'github_issue_url' => $report ? 'https://github.com/acme/school/issues/' . self::ISSUE : null,
            'new_total' => $newTotal, 'package_id' => $pkg, 'request_id' => $rid];
        $look = app(PackageTotalSessionsAdjustStrategy::class)->plan($p);
        $p = ['expected_cancel_session_ids' => array_column($look['cancel_sessions'], 'session_id'), 'expected_digest' => $look['digest']] + $p;
        $actor ??= 'machine:api-client:' . $this->client;
        $id = (string) $this->service->createDraft(self::OP, $p, 'idem-' . $rid . '-' . ++$this->n, $actor, 'pop_machine', [1], $this->client)['id'];
        $this->service->runDryRun($id, $actor, $this->client, 'pop_machine', [1]);

        return $id;
    }

    private function stored(string $id): string
    {
        return (string) DB::table('pop_operation_requests')->where('id', $id)->value('status');
    }

    /** A standing approval already given today for $campus, as the cap counts it. */
    private function approvedToday(int $campus): void
    {
        $id = (string) $this->service->createDraft(self::OP, ['bug_id' => null, 'campus_id' => $campus, 'decision_reference' => 'issue-6850',
            'expected_cancel_session_ids' => [], 'expected_digest' => null, 'expected_total' => 9, 'github_issue_url' => null, 'new_total' => 8,
            'package_id' => 900000 + ++$this->n, 'request_id' => 'req-old-' . $this->n], 'idem-old-' . $this->n, 'user:' . $this->admin, 'super_admin', [], $this->admin)['id'];
        DB::table('pop_approval_events')->insert(['operation_id' => $id, 'event_type' => 'approved', 'approval_reference' => $this->policy->decisionReference(),
            'approver' => $this->policy->approverRef(), 'approver_role' => 'policy', 'commit_sha' => self::SHA, 'phase' => 'execute', 'parameters_hash' => 'h',
            'expires_at' => now(), 'created_at' => now()]);
        DB::table('pop_operation_requests')->where('id', $id)->update(['status' => 'succeeded']);
    }

    /** Clause 9 and the default: as shipped, neither switch is on, and either one alone keeps every request with the super admin. */
    public function test_shipped_state_is_off_and_each_switch_alone_keeps_the_rule_off(): void
    {
        $shipped = (string) file_get_contents(dirname(base_path()) . '/operations/policies/' . PackageTotalCutStandingPolicy::FILE);
        $this->assertMatchesRegularExpression('/^lifecycle: frozen$/m', $shipped);
        // Read through the real config file: only the env value `true` switches it on. A word meant as "off" must not.
        $flag = function (?string $value): bool {
            $name = 'POP_PACKAGE_TOTAL_CUT_STANDING_POLICY';
            $before = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            try {
                if ($value === null) unset($_ENV[$name], $_SERVER[$name]);
                else $_ENV[$name] = $_SERVER[$name] = $value;

                return (require base_path('config/pop_package_total_cut.php'))['standing_policy_enabled'];
            } finally {
                foreach ([$before[0] => '_ENV', $before[1] => '_SERVER'] as $old => $bag) {
                    if ($old === '' || $old === null) unset($GLOBALS[$bag][$name]);
                    else $GLOBALS[$bag][$name] = $old;
                }
            }
        };
        $this->assertFalse($flag(null), 'not set = off');
        foreach (['off', 'no', 'disabled', '0', '1', 'yes', 'false', ''] as $notTrue) {
            $this->assertFalse($flag($notTrue), "env value '{$notTrue}' must not switch the rule on");
        }
        $this->assertTrue($flag('true'));
        $id = $this->drafted($pkg = $this->package(12, 10), 8);

        foreach ([fn () => config(['pop_package_total_cut.standing_policy_enabled' => false]),
            fn () => [config(['pop_package_total_cut.standing_policy_enabled' => true]), $this->editPolicy('lifecycle: active', 'lifecycle: frozen')],
            // "1" from a mis-set env is not `true`: the flag is compared strictly.
            fn () => [$this->editPolicy('lifecycle: frozen', 'lifecycle: active'), config(['pop_package_total_cut.standing_policy_enabled' => 1])]] as $switchOff) {
            $switchOff();
            $this->assertFalse($this->policy->active());
            $this->assertSame(['status' => 'disabled', 'approved' => [], 'denied' => []], $this->policy->approvePending($this->service));
        }
        $this->assertSame(['awaiting_approval', 0], [$this->stored($id), DB::table('pop_approval_events')->where('operation_id', $id)->count()]);
        $this->assertTrue($this->service->approve($id, 'founder-go-6850', 'user:' . $this->admin, 'super_admin', self::SHA, $this->admin)['ready']);
        $this->assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        $this->assertSame(8, (int) CoursePackage::find($pkg)->total_sessions);
    }

    public function test_every_check_passing_approves_through_the_ordinary_approval_path_and_the_run_is_marked_standing(): void
    {
        $id = $this->drafted($pkg = $this->package(12, 10), 8);

        $this->assertSame([$id], $this->policy->approvePending($this->service)['approved']);
        $event = DB::table('pop_approval_events')->where('operation_id', $id)->sole();
        $this->assertSame(['approved', 'policy', 'policy:founder-standing-package-total-cut@1', $this->policy->decisionReference(), null, self::SHA, 'approved'],
            [$event->event_type, $event->approver_role, $event->approver, $event->approval_reference, $event->approver_id, $event->commit_sha, $this->stored($id)]);
        $this->assertStringStartsWith('founder-go-', $event->approval_reference);

        $this->assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        $this->assertSame(8, (int) CoursePackage::find($pkg)->total_sessions);
        $receipt = json_decode((string) DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'execute')->value('payload'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('standing', $receipt['approval_kind']);
    }

    /** [what is wrong, the denial the rule must record]. Each leaves the request waiting for a super admin, who can still approve it. */
    public static function refusals(): array
    {
        return [
            'clause 6: no report cited' => ['no_report', 'plan:report_evidence_missing'],
            'clause 8: more than 30 lessons in one request' => ['big', 'plan:cut_exceeds_standing_limit'],
            'clause 7: fourth request of the campus today' => ['campus_cap', 'daily_cap_exceeded'],
            'clause 7: eleventh request of the company today' => ['company_cap', 'daily_cap_exceeded'],
            'requester is not an active control-plane machine client' => ['requester', 'requester_client_unverified'],
            'requester client was switched off' => ['client_off', 'requester_client_unverified'],
            'request id used before' => ['replay', 'request_id_replayed'],
            'the reviewed dry run no longer matches' => ['moved', 'plan_failed'],
        ];
    }

    /** @dataProvider refusals */
    public function test_each_failing_check_is_denied_once_and_left_to_the_super_admin(string $case, string $reason): void
    {
        $pkg = $this->package($case === 'big' ? 60 : 12, $case === 'big' ? 0 : 10);
        if ($case === 'campus_cap') array_map(fn () => $this->approvedToday(1), range(1, 3));
        if ($case === 'company_cap') array_map(fn (int $campus) => $this->approvedToday($campus), [2, 2, 2, 3, 3, 3, 4, 4, 4, 5]);
        if ($case === 'replay') $this->drafted($this->package(12, 10), 8, true, 'req-dup');
        $id = $this->drafted($pkg, $case === 'big' ? 29 : 8, $case !== 'no_report', $case === 'replay' ? 'req-dup' : null, $case === 'requester' ? 'user:' . $this->admin : null);
        if ($case === 'client_off') ApiClient::query()->whereKey($this->client)->update(['Active' => 0]);
        if ($case === 'moved') ClassSession::query()->orderByDesc('id')->limit(1)->update(['EndTime' => '17:00:00']);

        $out = $this->policy->approvePending($this->service, 5);

        $this->assertNotContains($id, $out['approved']);
        $this->assertContains($id, $out['denied']);
        // The audit row keeps the reason (its subject is stored as a hash, so match on the reason itself).
        $this->assertStringContainsString($reason, DB::table('security_audit_events')->where('event_type', 'pop.operation.policy_decision')
            ->where('outcome', 'failure')->pluck('metadata')->implode('|'));
        $this->assertSame(['awaiting_approval', 1], [$this->stored($id), DB::table('pop_approval_events')->where('operation_id', $id)->where('event_type', 'policy_denied')->count()]);
        $this->assertSame(['approved' => [], 'denied' => []], array_intersect_key($this->policy->approvePending($this->service, 5), ['approved' => 1, 'denied' => 1]), 'decided once');
        // Not for a stale plan (nobody may approve it) nor for a person's own draft (the same person may not approve it).
        if (!in_array($case, ['moved', 'requester'], true)) {
            $this->assertTrue($this->service->approve($id, 'founder-go-6850', 'user:' . $this->admin, 'super_admin', self::SHA, $this->admin)['ready']);
        }
    }

    /** Clause 7 boundary: the third request of a campus and the tenth of the company are still inside the caps. */
    public function test_the_last_request_inside_each_daily_cap_is_approved(): void
    {
        // Yesterday (Asia/Taipei day) the campus and the company were both over their caps: none of that counts today.
        array_map(fn () => $this->approvedToday(1), range(1, 12));
        DB::table('pop_approval_events')->update(['created_at' => now('Asia/Taipei')->startOfDay()->subMinute()->setTimezone(config('app.timezone'))]);
        array_map(fn () => $this->approvedToday(1), range(1, 2));
        array_map(fn (int $campus) => $this->approvedToday($campus), [2, 2, 2, 3, 3, 3, 4]);
        $id = $this->drafted($this->package(12, 10), 8);

        $this->assertSame([$id], $this->policy->approvePending($this->service)['approved']);
    }

    /** The approval service checks again by itself: a caller that skips evaluate() still cannot pass the cap or borrow another rule. */
    public function test_the_service_refuses_a_policy_approval_over_the_cap_or_from_another_rule(): void
    {
        $id = $this->drafted($pkg = $this->package(12, 10), 8);
        // The same rule read from another policy file version: not the rule that governs this catalog, so not a valid approver.
        File::copyDirectory($this->dir, $other = $this->dir . '-other');
        file_put_contents($other . '/policies/' . PackageTotalCutStandingPolicy::FILE, str_replace('version: 1', 'version: 9',
            (string) file_get_contents($other . '/policies/' . PackageTotalCutStandingPolicy::FILE)));
        $stranger = new PackageTotalCutStandingPolicy(new PopOperationCatalog($other . '/catalog.yaml'));
        try {
            $this->service->recordPolicyDecision($id, $stranger, []);
            $this->fail('another version of the rule is not this catalog\'s rule');
        } catch (RuntimeException $e) {
            $this->assertSame('POP standing-policy approval is not valid for this operation; fail closed.', $e->getMessage());
        } finally {
            File::deleteDirectory($other);
        }
        array_map(fn () => $this->approvedToday(1), range(1, 3));
        try {
            $this->service->recordPolicyDecision($id, $this->policy, []);
            $this->fail('the cap is checked again inside the approval');
        } catch (RuntimeException $e) {
            $this->assertSame('POP standing-policy daily cap is exhausted; fail closed.', $e->getMessage());
        }
        $this->assertSame(['awaiting_approval', 0, 12], [$this->stored($id), DB::table('pop_approval_events')->where('operation_id', $id)->count(),
            (int) CoursePackage::find($pkg)->total_sessions]);
    }

    /** Clause 7 is a ceiling in code: a deployment setting can lower the caps, never raise them past 3 and 10. */
    public function test_a_setting_cannot_raise_the_daily_caps_and_can_lower_them(): void
    {
        config(['pop_package_total_cut.daily_cap_per_campus' => 99, 'pop_package_total_cut.daily_cap_company' => 99]);
        array_map(fn () => $this->approvedToday(1), range(1, 3));
        $id = $this->drafted($this->package(12, 10), 8);
        $request = fn () => DB::table('pop_operation_requests')->where('id', $id)->first();
        $this->assertFalse($this->policy->capAvailable($request()), 'campus cap stays 3');

        DB::table('pop_approval_events')->delete();
        array_map(fn (int $campus) => $this->approvedToday($campus), [2, 2, 2, 3, 3, 3, 4, 4, 4, 5]);
        $this->assertFalse($this->policy->capAvailable($request()), 'company cap stays 10');

        DB::table('pop_approval_events')->delete();
        $this->approvedToday(1);
        $this->assertTrue($this->policy->capAvailable($request()));
        config(['pop_package_total_cut.daily_cap_per_campus' => 1]);
        $this->assertFalse($this->policy->capAvailable($request()), 'a lower setting is honoured');
        // One setting at a time, so each is seen to block by itself.
        config(['pop_package_total_cut.daily_cap_per_campus' => 3, 'pop_package_total_cut.daily_cap_company' => 'x']);
        $this->assertFalse($this->policy->capAvailable($request()), 'a setting that is not a number allows nothing');
        config(['pop_package_total_cut.daily_cap_per_campus' => -5, 'pop_package_total_cut.daily_cap_company' => 10]);
        $this->assertFalse($this->policy->capAvailable($request()), 'a negative setting allows nothing');
    }

    /** Clause 11 fails closed: a run the rule approved that nobody sampled within a week stops the rule until a check is recorded. */
    public function test_an_overdue_weekly_spot_check_stops_the_rule_until_one_is_recorded(): void
    {
        $run = $this->executedByPolicy();
        Carbon::setTestNow(now()->addDays(7)->subMinute());
        $this->assertTrue($this->policy->active(), 'still inside the week the clause gives');

        Carbon::setTestNow(now()->addMinutes(2));
        $this->assertSame([false, true, false], [$this->policy->active(), $this->policy->reviewOverdue(), $this->policy->tripped()]);
        $waiting = $this->drafted($this->package(12, 10), 8);
        $this->assertSame('disabled', $this->policy->approvePending($this->service)['status']);
        $this->assertSame('awaiting_approval', $this->stored($waiting));

        // The list must still name the overdue run and offer it as the sample, or there is nothing to check and no way back.
        $this->assertSame([[$run], $run], [array_column($this->policy->weeklyCorrections()['runs'], 'request_id'), $this->policy->weeklyCorrections()['sample']]);
        // A recorded verdict on a run of that period clears it (a pass; a fail would trip the rule instead).
        $this->artisan('pop:package-total-cut-review', ['--request' => $run, '--result' => 'pass'])->assertExitCode(0);
        $this->assertSame([true, false], [$this->policy->active(), $this->policy->reviewOverdue()]);
    }

    /** While another process holds the decision lock, this one decides nothing: two executors cannot both take the last slot of a cap. */
    public function test_a_second_decider_waits_while_the_decision_lock_is_held(): void
    {
        $id = $this->drafted($this->package(12, 10), 8);
        config(['database.connections.other' => config('database.connections.' . config('database.default'))]);
        $other = DB::connection('other');
        $name = \App\Operations\PopLockName::for('alltrue:pop:standing-policy:package-total-cut');
        $this->assertSame(1, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS got', [$name])->got);
        try {
            $this->assertSame(['status' => 'busy', 'approved' => [], 'denied' => []], $this->policy->approvePending($this->service));
            $this->assertSame(['awaiting_approval', 0], [$this->stored($id), DB::table('pop_approval_events')->where('operation_id', $id)->count()]);
        } finally {
            $other->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
            DB::purge('other');
        }
        $this->assertSame([$id], $this->policy->approvePending($this->service)['approved'], 'and decides once the lock is free');
    }

    public static function killSwitches(): array
    {
        return ['clause 9: flag off' => ['flag'], 'clause 9: policy frozen' => ['frozen'], 'policy re-versioned' => ['version'],
            'clause 11: a sampled run was found wrong' => ['trip'], 'requester client switched off' => ['client'],
            // Clauses 1-6 and 8 must still hold at the moment of the run, not only when the rule approved.
            'clause 6: the report was closed after approval' => ['report_closed'], 'clause 6: the tracking issue was closed after approval' => ['issue_closed'],
            'clause 4: a listed lesson was taught after approval' => ['lesson_taught']];
    }

    /** @dataProvider killSwitches */
    public function test_a_switch_thrown_after_approval_cancels_the_request_before_it_writes(string $switch): void
    {
        $earlier = $switch === 'trip' ? $this->executedByPolicy() : null;
        $id = $this->drafted($pkg = $this->package(12, 10), 8);
        $this->policy->approvePending($this->service);
        match ($switch) {
            'flag' => config(['pop_package_total_cut.standing_policy_enabled' => false]),
            'frozen' => $this->editPolicy('lifecycle: active', 'lifecycle: frozen'),
            'version' => $this->editPolicy('version: 1', 'version: 2'),
            'trip' => $this->policy->recordSpotCheck($earlier, false),
            'client' => ApiClient::query()->whereKey($this->client)->update(['Active' => 0]),
            'report_closed' => BugReport::query()->orderByDesc('id')->limit(1)->update(['status' => 'closed']),
            'issue_closed' => $this->issueState = 'closed',
            'lesson_taught' => ClassSession::query()->orderByDesc('id')->limit(1)->update(['Status' => 'attended']),
        };

        try {
            $this->service->runApprovedLocally($id);
            $this->fail('a thrown switch must stop the run');
        } catch (RuntimeException) {
        }
        $this->assertSame(['cancelled', 12], [$this->stored($id), (int) CoursePackage::find($pkg)->total_sessions]);
        $this->assertTrue(DB::table('pop_approval_events')->where('operation_id', $id)->where('event_type', 'policy_revoked')->exists());
    }

    /** A request the rule approved and the executor ran, for the weekly list and the sample. */
    private function executedByPolicy(): string
    {
        $id = $this->drafted($this->package(12, 10), 8);
        $this->assertSame([$id], $this->policy->approvePending($this->service)['approved']);
        $this->assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);

        return $id;
    }

    /** Clause 10: the weekly list holds exactly the runs the rule approved, by id; a run a person approved is not on it. */
    public function test_weekly_list_names_standing_runs_only_and_draws_the_sample_from_them(): void
    {
        $standing = $this->executedByPolicy();
        $human = $this->drafted($this->package(12, 10), 8, false);
        $this->service->approve($human, 'founder-go-6850', 'user:' . $this->admin, 'super_admin', self::SHA, $this->admin);
        $this->service->runApprovedLocally($human);

        $week = $this->policy->weeklyCorrections();

        $this->assertSame([$standing], array_column($week['runs'], 'request_id'));
        $this->assertSame(['request_id', 'campus_id', 'package_id', 'from_total', 'to_total', 'cancelled', 'executed_at', 'spot_check'], array_keys($week['runs'][0]));
        $this->assertSame([12, 8, 2, null], [$week['runs'][0]['from_total'], $week['runs'][0]['to_total'], $week['runs'][0]['cancelled'], $week['runs'][0]['spot_check']]);
        $this->assertSame($standing, $week['sample']);
        // Checked and older than a week: off the list, and with nothing unchecked there is nothing to sample.
        $this->policy->recordSpotCheck($standing, true);
        Carbon::setTestNow(now()->addDays(8));
        $this->assertSame(['runs' => [], 'sample' => null], $this->policy->weeklyCorrections());
        $this->artisan('pop:package-total-cut-review')->assertExitCode(0);
    }

    /** Clause 11: one sampled run found wrong switches the rule off until a new policy version; a run found right does not. */
    public function test_one_failed_spot_check_switches_the_rule_off_and_a_passed_one_does_not(): void
    {
        $first = $this->executedByPolicy();
        $this->artisan('pop:package-total-cut-review', ['--request' => $first, '--result' => 'pass'])->assertExitCode(0);
        $this->assertTrue($this->policy->active());
        $this->assertSame(['pass', null], [$this->policy->weeklyCorrections()['runs'][0]['spot_check'], $this->policy->weeklyCorrections()['sample']]);

        $second = $this->executedByPolicy();
        $this->artisan('pop:package-total-cut-review', ['--request' => $second, '--result' => 'fail'])->assertExitCode(0);

        $this->assertFalse($this->policy->active());
        $waiting = $this->drafted($this->package(12, 10), 8);
        $this->assertSame('disabled', $this->policy->approvePending($this->service)['status']);
        $this->assertSame('awaiting_approval', $this->stored($waiting));
        // Only a new reviewed policy version switches it back on; the flag alone does not.
        config(['pop_package_total_cut.standing_policy_enabled' => true]);
        $this->assertFalse($this->policy->active());
        $this->editPolicy('version: 1', 'version: 2');
        $this->assertTrue($this->policy->active());
    }

    public function test_a_spot_check_is_recorded_once_and_only_for_a_run_the_rule_approved(): void
    {
        $standing = $this->executedByPolicy();
        $human = $this->drafted($this->package(12, 10), 8, false);
        $this->service->approve($human, 'founder-go-6850', 'user:' . $this->admin, 'super_admin', self::SHA, $this->admin);
        $this->service->runApprovedLocally($human);

        $this->artisan('pop:package-total-cut-review', ['--request' => $human, '--result' => 'fail'])->assertExitCode(1);
        $this->artisan('pop:package-total-cut-review', ['--request' => $standing, '--result' => 'maybe'])->assertExitCode(1);
        $this->assertTrue($this->policy->active());
        $this->artisan('pop:package-total-cut-review', ['--request' => $standing, '--result' => 'pass'])->assertExitCode(0);
        $this->artisan('pop:package-total-cut-review', ['--request' => $standing, '--result' => 'fail'])->assertExitCode(1);
        $this->assertTrue($this->policy->active(), 'a recorded verdict is not overwritten');
        $this->assertSame(1, DB::table('pop_approval_events')->where('operation_id', $standing)->whereIn('event_type', ['spot_check_passed', 'spot_check_failed'])->count());
        try {
            DB::table('pop_operation_requests')->where('id', $standing)->delete();
            $this->policy->recordSpotCheck($standing, false);
            $this->fail('a run whose request row is gone cannot be judged');
        } catch (RuntimeException $e) {
            $this->assertSame('spot_check_target_is_not_a_standing_run', $e->getMessage());
        }
    }

    /** The other standing rule is untouched: this rule approves nothing but its own operation, and the executor asks both. */
    public function test_the_rule_governs_only_its_own_operation_and_the_executor_command_runs_it(): void
    {
        $catalog = app(PopOperationCatalog::class);
        $this->assertTrue(PackageTotalCutStandingPolicy::governs($catalog->operation(self::OP)));
        $this->assertFalse(PackageTotalCutStandingPolicy::governs($catalog->operation('inapp-report-triage')));
        $this->assertFalse(PackageTotalCutStandingPolicy::governs($catalog->operation('shared-pool-lesson-correction')));
        $id = $this->drafted($pkg = $this->package(12, 10), 8);

        $this->artisan('pop:execute-approved')->assertExitCode(0); // decides, then runs the approved request in the same pass
        $this->assertSame(['succeeded', 8], [$this->stored($id), (int) CoursePackage::find($pkg)->total_sessions]);
    }
}
