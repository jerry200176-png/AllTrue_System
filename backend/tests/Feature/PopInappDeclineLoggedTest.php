<?php

namespace Tests\Feature;

use App\Models\{BugReport, BugReportComment, BugReportEvidence, BugReportStatusLog, Campus, User};
use App\Operations\Inapp\{InappAgentClients, InappReportReplyGuard, InappRequesterGuard, InappStandingPolicy};
use App\Operations\{PopOperationCatalog, PopOperationService};
use App\Services\BugReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, File, Http};
use RuntimeException;
use Tests\TestCase;

/** #6159: a logged report whose issue was closed as not planned gets one reply and leaves "已記錄，還沒做"; human approval only. */
class PopInappDeclineLoggedTest extends TestCase
{
    use RefreshDatabase;
    private const OP = 'inapp-report-decline-logged';
    private string $dir;
    private string $deployed;
    private PopOperationService $service;
    private InappStandingPolicy $policy;
    private string $actor;
    private string $key;
    private int $campus;
    private int $admin;
    private int $reporter;
    private BugReport $bug;
    private string $url;
    private array $remoteIssue;
    private bool $githubDown = false;

    protected function setUp(): void
    {
        parent::setUp(); Carbon::setTestNow('2026-12-10 10:00:00');
        $this->dir = sys_get_temp_dir().'/pop-decline-'.bin2hex(random_bytes(6));
        File::copyDirectory(dirname(base_path()).'/operations', $this->dir);
        $this->deployed = str_repeat('d', 40);
        file_put_contents($this->dir.'/deployment.json', json_encode(['backend_sha' => $this->deployed]));
        $catalog = new PopOperationCatalog($this->dir.'/catalog.yaml');
        $this->app->instance(PopOperationCatalog::class, $catalog);
        $this->service = new PopOperationService($catalog, null, $this->dir.'/deployment.json');
        $this->app->instance(PopOperationService::class, $this->service);
        $this->policy = new InappStandingPolicy($catalog);
        config(['pop_inapp.standing_policy_enabled' => true, 'pop_inapp.daily_cap' => 20]);
        $this->campus = (int) Campus::factory()->create()->id;
        $admin = User::create(['LoginName' => 'decline-admin', 'Name' => 'Synthetic support', 'PSW' => 'test-only', 'type' => 'S', 'phone' => '0900000010']);
        $this->admin = (int) $admin->id;
        $this->reporter = (int) User::create(['LoginName' => 'decline-reporter', 'Name' => 'Synthetic reporter', 'PSW' => 'test-only', 'type' => 'T', 'phone' => '0900000011'])->id;
        $issued = InappAgentClients::issue($admin, 'synthetic-decline', [$this->campus]);
        $this->actor = InappAgentClients::actor((int) $issued['record']['id']); $this->key = $issued['key'];
        $repo = (string) config('pop_inapp.github_repo');
        $this->url = 'https://github.com/'.$repo.'/issues/500';
        $this->bug = BugReport::create(['CampusID' => $this->campus, 'reporter_user_id' => $this->reporter,
            'title' => 'synthetic suggestion', 'description' => 'synthetic idea', 'status' => 'triaged', 'severity' => 'low']);
        self::assertSame('closed', BugReportService::closeAsLogged((int) $this->bug->id, $this->admin, 'suggestion', $this->url,
            InappReportReplyGuard::loggedReceipt($this->url))['action']);
        $this->remoteIssue = ['number' => 500, 'repository_url' => 'https://api.github.com/repos/'.$repo, 'state' => 'closed', 'state_reason' => 'not_planned'];
        Http::fake(function ($request) use ($repo) {
            if (!$this->githubDown && $request->url() === 'https://api.github.com/repos/'.$repo.'/issues/'.$this->remoteIssue['number']) return Http::response($this->remoteIssue);
            return Http::response('', 599);
        });
    }

    protected function tearDown(): void { Carbon::setTestNow(); File::deleteDirectory($this->dir); parent::tearDown(); }

    public function test_human_approved_decline_replies_once_and_leaves_the_logged_list_while_staying_closed(): void
    {
        $bugId = (int) $this->bug->id;
        self::assertContains($bugId, BugReportService::loggedNotDoneIds());
        $params = $this->params(); $id = $this->draft($params);
        self::assertSame([], $this->dryPlan($id)['errors']);
        $this->approve($id);
        $run = $this->service->runApprovedLocally($id);
        self::assertSame(['succeeded', 'verify'], [$run['status'], $run['phase']]);

        self::assertSame('closed', $this->bug->fresh()->status);
        $close = BugReportService::loggedCloseDisposition($bugId);
        self::assertSame(['not_planned', $this->url], [$close['kind'], $close['github_issue_url']]);
        self::assertNotContains($bugId, BugReportService::loggedNotDoneIds());
        self::assertFalse(BugReportService::getDetail($bugId)['product_loop']['logged_not_done']);
        $log = BugReportStatusLog::where('bug_report_id', $bugId)->orderByDesc('id')->first();
        self::assertSame(['closed', 'closed', $this->admin], [$log->from_status, $log->to_status, (int) $log->changed_by]);
        $reply = BugReportComment::where('bug_report_id', $bugId)->where('body', $params['public_reply'])->sole();
        self::assertSame([$this->admin, false], [(int) $reply->author_user_id, (bool) $reply->is_internal_note]);
        // A reporter reply still reopens it.
        self::assertTrue(BugReportService::reopenIfClosedByTimeout($bugId, $this->reporter)['ok']);
        self::assertSame('triaged', $this->bug->fresh()->status);
    }

    public function test_self_filed_super_admin_report_declines_silently_without_self_reply(): void
    {
        $this->bug->update(['reporter_user_id' => $this->admin]);
        $params = $this->params();
        $id = $this->draft($params);
        self::assertSame([], $this->dryPlan($id)['errors']);
        self::assertSame([$id], $this->policy->approvePending($this->service)['approved']);
        $run = $this->service->runApprovedLocally($id);
        self::assertSame(['succeeded', 'verify'], [$run['status'], $run['phase']]);

        $bugId = (int) $this->bug->id;
        self::assertSame('closed', $this->bug->fresh()->status);
        self::assertSame('not_planned', BugReportService::loggedCloseDisposition($bugId)['kind']);
        self::assertNotContains($bugId, BugReportService::loggedNotDoneIds());
        // Silent close: no redundant self-authored public reply comment is added.
        self::assertSame(1, BugReportComment::where('bug_report_id', $bugId)->count());
    }

    public function test_self_filing_admin_can_reopen_after_another_admin_declines(): void
    {
        User::whereKey($this->reporter)->update(['type' => 'S']);
        $id = $this->draft($this->params());
        $this->approve($id);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        BugReportService::addSelfFiledAdminPublicComment((int) $this->bug->id, $this->reporter, '我想補充使用情境。');
        self::assertSame('triaged', $this->bug->fresh()->status);
    }

    public static function receiptTimeouts(): array
    {
        return [['pop_execution_records'], ['bug_report_comments']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('receiptTimeouts')]
    public function test_timeout_keeps_original_status_and_comment_until_the_whole_action_commits(string $table): void
    {
        $id = $this->draft($this->params());
        $this->approve($id);
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$injected, $table): void {
            if ($injected || !str_starts_with(strtolower($sql), 'insert') || !str_contains($sql, $table)
                || ($table === 'pop_execution_records' && !in_array('execute', $bindings, true))) return;
            $injected = true;
            throw new \Illuminate\Database\QueryException('mysql', $sql, [],
                new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
        });
        self::assertSame('failed', $this->service->runApprovedLocally($id)['status']);
        self::assertTrue($injected);
        self::assertSame(1, BugReportStatusLog::where('bug_report_id', $this->bug->id)->count());
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        self::assertContains((int) $this->bug->id, BugReportService::loggedNotDoneIds());
        self::assertSame('failed', DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'execute')->value('result'));
    }

    public function test_replay_posts_nothing_more(): void
    {
        $params = $this->params(); $id = $this->draft($params); $this->approve($id);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        $comments = BugReportComment::where('bug_report_id', $this->bug->id)->count();
        $logs = BugReportStatusLog::where('bug_report_id', $this->bug->id)->count();
        self::assertSame('skipped', $this->service->runApprovedLocally($id)['status']);
        $again = $this->draft($this->params(['request_id' => 'decline-two']), 'decline-two');
        self::assertSame(['not_logged_close'], $this->dryPlan($again)['errors']);
        self::assertSame(['ok' => true, 'action' => 'already_declined'],
            BugReportService::declineLogged((int) $this->bug->id, $this->admin, $this->url, $params['public_reply']));
        self::assertSame([$comments, $logs], [BugReportComment::where('bug_report_id', $this->bug->id)->count(),
            BugReportStatusLog::where('bug_report_id', $this->bug->id)->count()]);
    }

    public function test_common_approval_requires_a_case_reference_and_current_decision(): void
    {
        $id = $this->draft($this->params());
        foreach (['founder-go-', 'founder-go-reviewed'] as $reference) {
            if ($reference === 'founder-go-reviewed') $this->remoteIssue['state_reason'] = 'completed';
            try {
                $this->service->approve($id, $reference, 'user:'.$this->admin, 'super_admin', $this->deployed, $this->admin);
                $this->fail('Expected a refusal before writing the approval.');
            } catch (RuntimeException) {
                self::assertSame(0, DB::table('pop_approval_events')->count());
            }
        }
    }

    public function test_standing_policy_approves_when_checks_pass_and_unapproved_or_disabled_never_runs(): void
    {
        $params = $this->params();
        $id = $this->draft($params);
        $request = DB::table('pop_operation_requests')->where('id', $id)->first();
        self::assertSame([], $this->policy->evaluate($request));
        self::assertTrue(app(InappRequesterGuard::class)->allows($request));

        // Unapproved request never runs when standing policy is disabled.
        config(['pop_inapp.standing_policy_enabled' => false]);
        self::assertSame('disabled', $this->policy->approvePending($this->service)['status']);
        self::assertSame('idle', $this->service->runApprovedLocally()['status']);
        self::assertSame('skipped', $this->service->runApprovedLocally($id)['status']);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());

        // With standing policy enabled, machine checks pass -> auto-approved -> executed locally.
        config(['pop_inapp.standing_policy_enabled' => true]);
        self::assertSame([$id], $this->policy->approvePending($this->service)['approved']);
        $run = $this->service->runApprovedLocally($id);
        self::assertSame(['succeeded', 'verify'], [$run['status'], $run['phase']]);
        self::assertNotContains((int) $this->bug->id, BugReportService::loggedNotDoneIds());
        self::assertSame(2, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public static function refusals(): array
    {
        return [['request_id', 'request_id_invalid'], ['missing', 'report_missing'], ['campus', 'report_outside_campus'],
            ['open', 'status_not_closed'], ['not_logged', 'not_logged_close'], ['issue', 'issue_mismatch'], ['shipped', 'not_pending'],
            ['completed', 'issue_not_closed_not_planned'], ['issue_open', 'issue_not_closed_not_planned'],
            ['github_down', 'issue_not_closed_not_planned'], ['phone', 'public_reply_invalid'], ['too_long', 'public_reply_invalid'],
            ['no_link', 'public_reply_invalid']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_each_precondition_is_refused_with_its_own_code(string $case, string $error): void
    {
        $params = $this->params();
        if ($case === 'request_id') $params['request_id'] = 'Not Valid';
        if ($case === 'missing') $params['bug_id'] = (int) $this->bug->id + 1000;
        if ($case === 'campus') $this->bug->forceFill(['CampusID' => Campus::factory()->create()->id])->save();
        if ($case === 'open') DB::table('bug_reports')->where('id', $this->bug->id)->update(['status' => 'triaged']); // $this->bug is stale (still triaged), so save() would write nothing
        if ($case === 'not_logged') BugReportStatusLog::create(['bug_report_id' => $this->bug->id, 'changed_by' => $this->admin,
            'from_status' => 'closed', 'to_status' => 'closed', 'note' => 'closed_by_timeout', 'created_at' => now()]);
        if ($case === 'issue') {
            $other = str_replace('/500', '/501', $this->url);
            $params = $this->params(['github_issue_url' => $other, 'public_reply' => '這個建議決定先不做，謝謝你。紀錄：'.$other]);
        }
        if ($case === 'shipped') BugReportEvidence::create(['bug_report_id' => $this->bug->id,
            'evidence_type' => BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION, 'production_revision' => $this->deployed,
            'deploy_run_id' => '42', 'verified_by' => $this->admin, 'verified_at' => now(), 'created_at' => now(),
            'source_ref' => 'logged_ship:'.BugReportStatusLog::where('bug_report_id', $this->bug->id)->max('id').':'.$this->deployed]);
        if ($case === 'completed') $this->remoteIssue['state_reason'] = 'completed';
        if ($case === 'issue_open') $this->remoteIssue = array_replace($this->remoteIssue, ['state' => 'open', 'state_reason' => null]);
        if ($case === 'github_down') $this->githubDown = true;
        if ($case === 'phone') $params['public_reply'] .= ' 0912345678';
        if ($case === 'too_long') $params['public_reply'] .= str_repeat('好', 600);
        if ($case === 'no_link') $params['public_reply'] = '這個建議決定先不做，謝謝你。';
        $comments = BugReportComment::where('bug_report_id', $this->bug->id)->count();
        $id = $this->draft($params);
        self::assertSame([$error], $this->dryPlan($id)['errors']);
        self::assertSame('failed', DB::table('pop_operation_requests')->where('id', $id)->value('status'));
        self::assertSame($comments, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public function test_a_change_after_approval_stops_execution(): void
    {
        $id = $this->draft($this->params()); $this->approve($id);
        $this->remoteIssue = array_replace($this->remoteIssue, ['state' => 'open', 'state_reason' => 'reopened']);
        self::assertNotSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        self::assertContains((int) $this->bug->id, BugReportService::loggedNotDoneIds());
    }

    public function test_http_agent_key_drafts_and_dry_runs_in_its_campus_but_cannot_approve(): void
    {
        $path = '/api/v1/pop/machine/operations/'.self::OP.'/draft';
        $draft = $this->withHeader('X-POP-MACHINE-KEY', $this->key)->postJson($path,
            ['idempotency_key' => 'http-decline', 'parameters' => $this->params()])->assertCreated()->json('data');
        $this->withHeader('X-POP-MACHINE-KEY', $this->key)->postJson('/api/v1/pop/machine/operations/requests/'.$draft['id'].'/dry-run')
            ->assertOk()->assertJsonPath('data.result', 'succeeded');
        $this->withHeader('X-POP-MACHINE-KEY', $this->key)->postJson($path,
            ['idempotency_key' => 'http-decline-foreign', 'parameters' => $this->params(['campus_id' => (int) Campus::factory()->create()->id])])->assertForbidden();
        $this->withHeader('X-POP-MACHINE-KEY', $this->key)->postJson('/api/v1/pop/operations/requests/'.$draft['id'].'/approvals',
            ['approval_reference' => 'founder-go-6154', 'commit_sha' => $this->deployed])->assertUnauthorized();
        self::assertSame(0, DB::table('pop_approval_events')->count());
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    private function reviewPath(): string
    {
        return '/api/v1/pop/operations/inapp-decline-reviews/'.$this->bug->id;
    }

    private function human(): array
    {
        return ['X-User-Id' => (string) $this->admin];
    }

    private function confirm(string $id): array
    {
        return ['request_id' => $id, 'commit_sha' => $this->deployed, 'approval_reference' => 'founder-go-test-6159'];
    }

    public function test_review_shows_only_one_public_draft_and_approval_does_not_execute_it(): void
    {
        $url = $this->reviewPath();
        $this->getJson($url, $this->human())->assertOk()->assertExactJson(['data' => null]);
        $params = $this->params();
        $id = $this->draft($params);
        $this->getJson($url, $this->human())->assertOk()->assertExactJson(['data' => [
            'request_id' => $id, 'commit_sha' => $this->deployed, 'public_reply' => $params['public_reply'],
        ]]);
        $this->postJson($url.'/approvals', $this->confirm($id), $this->human())->assertOk()
            ->assertExactJson(['data' => ['request_id' => $id, 'status' => 'approved']]);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        self::assertContains($this->bug->id, BugReportService::loggedNotDoneIds());
        $this->getJson($url, $this->human())->assertOk()->assertExactJson(['data' => null]);
        $this->postJson($url.'/approvals', $this->confirm($id), $this->human())->assertConflict();
        self::assertSame(1, DB::table('pop_approval_events')->where('operation_id', $id)->count());
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertSame(1, BugReportComment::where('body', $params['public_reply'])->count());
    }

    /** #6933: a closed report whose decline waits for review is named on the inbox list, and leaves it once approved. */
    public function test_the_inbox_lists_a_closed_report_whose_decline_waits_for_review(): void
    {
        $list = fn () => $this->getJson('/api/v1/bugs?branch_id='.$this->campus.'&status=awaiting_approval', $this->human())->assertOk();
        $list()->assertJsonPath('total', 0)->assertJsonPath('awaiting_approval_count', 0);
        $id = $this->draft($this->params());
        $list()->assertJsonPath('total', 1)->assertJsonPath('awaiting_approval_count', 1)->assertJsonPath('data.0.id', (int) $this->bug->id)
            ->assertJsonPath('data.0.awaiting_approval', true)->assertJsonPath('data.0.logged_not_done', true);
        // The account that filed the report is not asked to approve the answer to itself.
        User::whereKey($this->reporter)->update(['type' => 'S']);
        $this->getJson('/api/v1/bugs?branch_id='.$this->campus.'&status=awaiting_approval', ['X-User-Id' => (string) $this->reporter])
            ->assertOk()->assertJsonPath('total', 0)->assertJsonPath('awaiting_approval_count', 0);
        User::whereKey($this->reporter)->update(['type' => 'T']);
        $this->postJson($this->reviewPath().'/approvals', $this->confirm($id), $this->human())->assertOk();
        $list()->assertJsonPath('total', 0)->assertJsonPath('awaiting_approval_count', 0);
    }

    public function test_review_requires_a_different_human_super_admin_and_a_real_reference(): void
    {
        $url = $this->reviewPath();
        $id = $this->draft($this->params());
        $teacher = ['X-User-Id' => (string) $this->reporter];
        $this->getJson($url, $teacher)->assertForbidden();
        $this->postJson($url.'/approvals', $this->confirm($id), $teacher)->assertForbidden();
        $director = ['X-User-Role' => 'director'] + $teacher;
        $this->getJson($url, $director)->assertForbidden();
        $this->postJson($url.'/approvals', $this->confirm($id), $director)->assertForbidden();
        $this->getJson($url, ['X-POP-MACHINE-KEY' => $this->key])->assertUnauthorized();
        $this->postJson($url.'/approvals', $this->confirm($id), ['X-POP-MACHINE-KEY' => $this->key])->assertUnauthorized();
        foreach (['', 'founder-go-', 'reviewed'] as $ref) {
            $this->postJson($url.'/approvals', ['approval_reference' => $ref] + $this->confirm($id), $this->human())->assertUnprocessable();
        }
        $this->bug->update(['reporter_user_id' => $this->admin]);
        $this->getJson($url, $this->human())->assertOk()->assertExactJson(['data' => null]);
        $this->postJson($url.'/approvals', $this->confirm($id), $this->human())->assertConflict();
        try {
            $this->approve($id);
            self::fail('A reporter cannot approve their own decision via the existing endpoint either.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Decline review', $e->getMessage());
        }
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public function test_review_refuses_stale_or_ambiguous_drafts_and_issue_changes(): void
    {
        $id = $this->draft($this->params());
        $url = $this->reviewPath().'/approvals';
        $this->postJson($url, ['commit_sha' => str_repeat('e', 40)] + $this->confirm($id), $this->human())->assertConflict();
        $this->postJson($url, $this->confirm((string) \Illuminate\Support\Str::uuid()), $this->human())->assertConflict();
        $this->remoteIssue['state_reason'] = 'completed';
        $this->postJson($url, $this->confirm($id), $this->human())->assertConflict();
        $this->remoteIssue['state_reason'] = 'not_planned';
        $this->draft($this->params(['request_id' => 'decline-two']), 'second-decline');
        $this->postJson($url, $this->confirm($id), $this->human())->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public function test_review_cannot_move_to_another_report_or_proceed_without_issue_evidence(): void
    {
        $id = $this->draft($this->params());
        $other = $this->bug->replicate();
        $other->status = 'triaged';
        $other->save();
        BugReportService::closeAsLogged((int) $other->id, $this->admin, 'suggestion', $this->url,
            InappReportReplyGuard::loggedReceipt($this->url));
        $path = '/api/v1/pop/operations/inapp-decline-reviews/'.$other->id;
        $this->getJson($path, $this->human())->assertOk()->assertExactJson(['data' => null]);
        $this->postJson($path.'/approvals', $this->confirm($id), $this->human())->assertConflict();
        $this->githubDown = true;
        $this->postJson($this->reviewPath().'/approvals', $this->confirm($id), $this->human())->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
        self::assertSame(0, BugReportComment::where('body', $this->params()['public_reply'])->count());
    }

    public function test_a_stale_pending_draft_does_not_block_a_new_review_for_the_same_issue(): void
    {
        $old = $this->draft($this->params());
        $url = $this->reviewPath();
        $bugId = (int) $this->bug->id;
        self::assertTrue(BugReportService::reopenIfClosedByTimeout($bugId, $this->reporter)['ok']);
        self::assertSame('closed', BugReportService::closeAsLogged($bugId, $this->admin, 'suggestion', $this->url,
            InappReportReplyGuard::loggedReceipt($this->url))['action']);
        $this->getJson($url, $this->human())->assertOk()->assertExactJson(['data' => null]);
        $fresh = $this->draft($this->params(['request_id' => 'current-cycle']), 'current-cycle');
        $this->getJson($url, $this->human())->assertOk()->assertJsonPath('data.request_id', $fresh);
        $this->postJson($url.'/approvals', $this->confirm($old), $this->human())->assertConflict();
        $this->postJson($url.'/approvals', $this->confirm($fresh), $this->human())->assertOk();
        self::assertSame([$fresh], DB::table('pop_approval_events')->pluck('operation_id')->all());
    }

    public function test_one_live_approval_blocks_a_different_reply_until_expiry(): void
    {
        $url = $this->reviewPath();
        $first = $this->draft($this->params());
        $this->postJson($url.'/approvals', $this->confirm($first), $this->human())->assertOk();
        $next = $this->draft($this->params(['request_id' => 'second-reply',
            'public_reply' => str_replace('先不做', '暫不做', $this->params()['public_reply'])]), 'second-reply');
        $this->getJson($url, $this->human())->assertOk()->assertExactJson(['data' => null]);
        $this->postJson($url.'/approvals', $this->confirm($next), $this->human())->assertConflict();
        try {
            $this->approve($next);
            self::fail('The general approval path must honor the same lock.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Decline review', $e->getMessage());
        }
        self::assertSame([$first], DB::table('pop_approval_events')->pluck('operation_id')->all());
        Carbon::setTestNow(now()->addMinutes(16));
        $this->getJson($url, $this->human())->assertOk()->assertJsonPath('data.request_id', $next);
        $this->postJson($url.'/approvals', $this->confirm($next), $this->human())->assertOk();
        self::assertSame('succeeded', $this->service->runApprovedLocally()['status']);
        self::assertSame(0, BugReportComment::where('body', $this->params()['public_reply'])->count());
    }

    public function test_an_old_version_approval_does_not_block_a_current_draft(): void
    {
        $old = $this->draft($this->params());
        $this->approve($old);
        $this->deployed = str_repeat('a', 40);
        file_put_contents($this->dir.'/deployment.json', json_encode(['backend_sha' => $this->deployed]));
        $fresh = $this->draft($this->params(['request_id' => 'fresh-version']), 'fresh-version');
        $this->getJson($this->reviewPath(), $this->human())->assertOk()->assertJsonPath('data.request_id', $fresh);
        $this->postJson($this->reviewPath().'/approvals', $this->confirm($fresh), $this->human())->assertOk();
    }

    public function test_a_legacy_dry_run_and_a_self_drafted_request_are_not_reviewable(): void
    {
        $old = $this->draft($this->params());
        $legacy = DB::table('pop_execution_records')->where('operation_id', $old)->where('phase', 'dry-run');
        $payload = json_decode($legacy->value('payload'), true);
        unset($payload['plan']['close_id']);
        $legacy->update(['payload' => json_encode($payload)]);
        $this->getJson($this->reviewPath(), $this->human())->assertOk()->assertExactJson(['data' => null]);
        $this->postJson($this->reviewPath().'/approvals', $this->confirm($old), $this->human())->assertConflict();
        $actor = 'user:'.$this->admin;
        $draft = $this->service->createDraft(self::OP, $this->params(['request_id' => 'self-draft']),
            'self-draft', $actor, 'super_admin', [$this->campus], $this->admin);
        $this->service->runDryRun($draft['id'], $actor, $this->admin, 'super_admin', [$this->campus]);
        self::assertTrue($this->dryPlan($draft['id'])['ok']);
        $this->getJson($this->reviewPath(), $this->human())->assertOk()->assertExactJson(['data' => null]);
        $this->postJson($this->reviewPath().'/approvals', $this->confirm($draft['id']), $this->human())->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public function test_invalid_dry_run_has_no_review_and_no_approval(): void
    {
        $this->githubDown = true;
        $id = $this->draft($this->params());
        $this->getJson($this->reviewPath(), $this->human())->assertOk()->assertExactJson(['data' => null]);
        $this->postJson($this->reviewPath().'/approvals', $this->confirm($id), $this->human())->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public function test_a_decline_cannot_follow_a_report_into_a_new_close_for_the_same_issue(): void
    {
        $id = $this->draft($this->params());
        $this->approve($id);
        $bugId = (int) $this->bug->id;
        self::assertTrue(BugReportService::reopenIfClosedByTimeout($bugId, $this->reporter)['ok']);
        self::assertSame('closed', BugReportService::closeAsLogged($bugId, $this->admin, 'suggestion', $this->url,
            InappReportReplyGuard::loggedReceipt($this->url))['action']);
        self::assertNotSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertContains($bugId, BugReportService::loggedNotDoneIds());
        self::assertSame(0, BugReportComment::where('body', $this->params()['public_reply'])->count());
    }

    /** Synthetic data with the two permitted historical reference tuples. No production text or user IDs. */
    public function test_answer_draft_and_cached_receipt_need_the_same_scoped_inapp_client(): void
    {
        $p = $this->answer();
        $id = $this->draftAnswer($p);
        $user = User::create(['LoginName' => 'ordinary-director', 'Name' => 'Fixture', 'PSW' => 'test-only',
            'type' => 'D', 'status' => 'active', 'phone' => '0900000018']);
        \App\Models\UserCampus::create(['UserID' => $user->id, 'CampusID' => $this->campus,
            'Admin' => 1, 'Approved' => 1]);
        $director = ['X-User-Id' => (string) $user->id];
        $root = '/api/v1/pop/operations';
        foreach ([$director, $this->human()] as $viewer) {
            $this->postJson("$root/inapp-report-mark-answered/draft",
                ['idempotency_key' => 'second-answer', 'parameters' => $p], $viewer)->assertForbidden();
            $this->postJson("$root/requests/$id/dry-run", [], $viewer)->assertForbidden();
        }
        $this->getJson("$root/requests/$id/status", $director)->assertForbidden();
        $other = InappAgentClients::issue(User::findOrFail($this->admin), 'other-scope', [$this->campus]);
        $this->postJson("/api/v1/pop/machine/operations/requests/$id/dry-run", [],
            ['X-POP-MACHINE-KEY' => $other['key']])->assertForbidden();
        $this->postJson('/api/v1/pop/machine/operations/inapp-report-mark-answered/draft',
            ['idempotency_key' => 'answered-once', 'parameters' => $p], ['X-POP-MACHINE-KEY' => $other['key']])->assertForbidden();
        self::assertSame(1, DB::table('pop_operation_requests')->count());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside the actor scope');
        $this->service->runDryRun($id, InappAgentClients::actor($other['record']['id']), null, 'pop_machine', [$this->campus]);
    }

    public function test_answer_receipt_cannot_be_read_after_revoking_the_requester(): void
    {
        $id = $this->draftAnswer($this->answer());
        $client = InappAgentClients::forActor($this->actor);
        InappAgentClients::revoke((int) $client->id);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside the actor scope');
        $this->service->runDryRun($id, $this->actor, null, 'pop_machine', [$this->campus]);
    }

    public function test_answer_plan_rejects_non_cases_before_querying_any_report_or_github(): void
    {
        $p = $this->answer();
        $strategy = app(\App\Operations\Strategies\InappReportMarkAnsweredStrategy::class);
        DB::enableQueryLog();
        try {
            foreach (['bug_id' => 999999, 'campus_id' => 1, 'github_issue_url' => $this->url.'0', 'answer_comment_id' => 7] as $k => $v) {
                self::assertSame(['historical_case_mismatch'], $strategy->plan([...$p, $k => $v])['errors']);
            }
            self::assertSame([], DB::getQueryLog());
            Http::assertNothingSent();
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_neither_approval_path_can_skip_the_review_or_reuse_another_reviewers_proof(): void
    {
        $id = $this->draftAnswer($this->answer());
        $path = '/api/v1/pop/operations/inapp-logged-reviews/384';
        $generic = '/api/v1/pop/operations/requests/'.$id.'/approvals';
        $this->postJson($generic, $this->confirm($id), $this->human())->assertConflict();
        $this->postJson($path.'/approvals', $this->confirm($id), $this->human())->assertConflict();
        $signed = $this->answerConfirmation($id);
        $this->postJson($generic, $signed, $this->human())->assertConflict();
        $this->postJson($path.'/approvals', [...$signed, 'answer_review_proof' => 'invalid'], $this->human())->assertConflict();
        $other = User::create(['LoginName' => 'second-reviewer', 'Name' => 'Fixture', 'PSW' => 'test-only',
            'type' => 'S', 'status' => 'active', 'phone' => '0900000017']);
        $this->postJson($path.'/approvals', $signed, ['X-User-Id' => (string) $other->id])->assertConflict();
        Carbon::setTestNow(now()->addMinutes(16));
        $this->postJson($path.'/approvals', $signed, $this->human())->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
        $this->postJson($path.'/approvals', $this->answerConfirmation($id), $this->human())->assertOk();
        self::assertSame(1, DB::table('pop_approval_events')->count());
    }

    public function test_revoked_requester_cannot_be_approved_or_executed(): void
    {
        $id = $this->draftAnswer($this->answer());
        $signed = $this->answerConfirmation($id);
        $client = InappAgentClients::forActor($this->actor);
        $client->forceFill(['Active' => false])->save();
        $path = '/api/v1/pop/operations/inapp-logged-reviews/384/approvals';
        $this->postJson($path, $signed, $this->human())->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
        $client->forceFill(['Active' => true])->save();
        $this->postJson($path, $this->answerConfirmation($id), $this->human())->assertOk();
        InappAgentClients::revoke((int) $client->id);
        self::assertNotSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertContains(384, BugReportService::loggedNotDoneIds());
    }

    public function test_replacement_client_can_repropose_after_revocation_and_expiry_but_old_proof_stays_invalid(): void
    {
        $params = $this->answer();
        $path = '/api/v1/pop/operations/inapp-logged-reviews/384';
        $stale = [];
        foreach (['revoked', 'expired'] as $condition) {
            $id = $this->draftAnswer($params, 'before-'.$condition);
            $stale[] = $this->answerConfirmation($id);
            $client = InappAgentClients::forActor($this->actor);
            if ($condition === 'revoked') InappAgentClients::revoke((int) $client->id);
            else $client->forceFill(['ExpiresAt' => now()])->save();
            $next = InappAgentClients::issue(User::findOrFail($this->admin), 'replacement-'.$condition, [$this->campus]);
            $this->actor = InappAgentClients::actor((int) $next['record']['id']);
        }

        $id = $this->draftAnswer($params, 'current-answer');
        $current = $this->answerConfirmation($id);
        foreach ($stale as $old) {
            $this->postJson($path.'/approvals', $old, $this->human())->assertConflict();
            $this->postJson($path.'/approvals', [...$current, 'answer_review_proof' => $old['answer_review_proof']], $this->human())->assertConflict();
            self::assertTrue($this->dryPlan($old['request_id'])['ok']);
        }
        self::assertSame(0, DB::table('pop_approval_events')->count());
        $this->postJson($path.'/approvals', $current, $this->human())->assertOk();
        self::assertSame(1, DB::table('pop_approval_events')->count());
    }

    public function test_two_live_answer_clients_still_require_manual_reconciliation(): void
    {
        $params = $this->answer();
        $this->draftAnswer($params, 'one-answer');
        $other = InappAgentClients::issue(User::findOrFail($this->admin), 'other-answer', [$this->campus]);
        $this->actor = InappAgentClients::actor((int) $other['record']['id']);
        $this->draftAnswer($params, 'another-answer');
        $this->getJson('/api/v1/pop/operations/inapp-logged-reviews/384', $this->human())->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public function test_one_requester_withdrawing_its_answer_proposal_lets_the_other_be_reviewed(): void
    {
        $params = $this->answer();
        $first = $this->draftAnswer($params, 'one-answer');
        $firstActor = $this->actor;
        $other = InappAgentClients::issue(User::findOrFail($this->admin), 'other-answer', [$this->campus]);
        $this->actor = InappAgentClients::actor((int) $other['record']['id']);
        $second = $this->draftAnswer($params, 'another-answer');
        $this->getJson('/api/v1/pop/operations/inapp-logged-reviews/384', $this->human())->assertConflict();

        $this->service->withdrawOwnRequest($first, $firstActor);
        $this->getJson('/api/v1/pop/operations/inapp-logged-reviews/384', $this->human())
            ->assertOk()->assertJsonPath('data.request_id', $second);
        $this->service->approveLoggedReview(384, $this->answerConfirmation($second), $this->admin, 'super_admin', []);
        self::assertSame('succeeded', $this->service->runApprovedLocally($second)['status']);
        self::assertSame('cancelled', DB::table('pop_operation_requests')->where('id', $first)->value('status'));
    }

    public static function retiredKeys(): array
    {
        return [['revoked'], ['expired']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retiredKeys')]
    public function test_only_a_live_approved_answer_blocks_another_review_after_key_rotation(string $state): void
    {
        $p = $this->answer();
        $first = $this->draftAnswer($p, 'initial-answer');
        $this->service->approveLoggedReview(384, $this->answerConfirmation($first), $this->admin, 'super_admin', []);
        $old = InappAgentClients::forActor($this->actor);
        $next = InappAgentClients::issue(User::findOrFail($this->admin), 'new-answer-key', [$this->campus]);
        $this->actor = InappAgentClients::actor((int) $next['record']['id']);
        $second = $this->draftAnswer($p, 'replacement-answer');
        self::assertNull($this->service->pendingLoggedReview(384, $this->admin, 'super_admin', []));
        if ($state === 'revoked') InappAgentClients::revoke((int) $old->id);
        else $old->forceFill(['ExpiresAt' => now()])->save();

        $this->service->approveLoggedReview(384, $this->answerConfirmation($second), $this->admin, 'super_admin', []);
        self::assertSame(2, DB::table('pop_approval_events')->where('event_type', 'approved')->count());
        self::assertSame('failed', $this->service->runApprovedLocally($first)['status']);
        self::assertContains(384, BugReportService::loggedNotDoneIds());
        self::assertSame('succeeded', $this->service->runApprovedLocally($second)['status']);
        self::assertSame(2, BugReportStatusLog::where('bug_report_id', 384)->count());
        self::assertSame(1, BugReportComment::where('bug_report_id', 384)->count());
    }

    public function test_answer_approval_locks_requester_after_report_and_refuses_expiry_during_wait(): void
    {
        $id = $this->draftAnswer($this->answer());
        $input = $this->answerConfirmation($id);
        InappAgentClients::forActor($this->actor)->forceFill(['ExpiresAt' => now()->addMinute()])->save();
        $reportLocked = $expired = false;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$reportLocked, &$expired): void {
            if (!str_contains(strtolower($sql), 'for update')) return;
            if (str_contains($sql, 'bug_reports')) $reportLocked = true;
            if (!$expired && $reportLocked && str_contains($sql, 'ApiClient')) {
                $expired = true;
                Carbon::setTestNow(now()->addMinute());
            }
        });
        $this->postJson('/api/v1/pop/operations/inapp-logged-reviews/384/approvals', $input, $this->human())->assertConflict();
        self::assertTrue($expired);
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public static function authorizationWaits(): array
    {
        return [['key-revoked'], ['key-expired'], ['approval-expired'], ['approval-expired-at-insert']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('authorizationWaits')]
    public function test_answer_cannot_commit_after_authority_lost_during_wait(string $case): void
    {
        $id = $this->draftAnswer($this->answer());
        $this->service->approveLoggedReview(384, $this->answerConfirmation($id), $this->admin, 'super_admin', []);
        $client = InappAgentClients::forActor($this->actor);
        if ($case === 'key-expired') $client->forceFill(['ExpiresAt' => now()->addMinutes(2)])->save();
        $injected = false;
        DB::connection()->beforeExecuting(static function (string $sql) use ($client, $case, &$injected): void {
            $writing = str_starts_with(strtolower($sql), 'insert') && str_contains($sql, 'bug_report_status_logs');
            $locking = str_contains(strtolower($sql), 'for update') && str_contains($sql, 'bug_reports');
            if ($injected || !($case === 'approval-expired-at-insert' ? $writing : $locking)) return;
            $injected = true;
            if ($case === 'key-revoked') $client->forceFill(['Active' => false])->save();
            else Carbon::setTestNow(now()->addMinutes($case === 'key-expired' ? 2 : 15));
        });
        self::assertSame('failed', $this->service->runApprovedLocally($id)['status']);
        self::assertTrue($injected);
        self::assertSame(1, BugReportStatusLog::where('bug_report_id', 384)->count());
        self::assertContains(384, BugReportService::loggedNotDoneIds());
        self::assertSame('failed', DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'execute')->value('result'));
    }

    private function answerConfirmation(string $id): array
    {
        $path = '/api/v1/pop/operations/inapp-logged-reviews/'.$this->bug->id;
        $review = $this->getJson($path, $this->human())->assertOk()->assertJsonPath('data.request_id', $id);
        $proof = $review->json('data.answer_review_proof');
        self::assertIsString($proof);
        return [...$this->confirm($id), 'answer_review_proof' => $proof];
    }

    private function answer(int $bugId = 384): array
    {
        // Replace the default synthetic decline (including its comment and log). A shared
        // MySQL suite can otherwise allocate one of the reserved historical IDs to that fixture.
        $this->bug->delete();
        [$campus, $issue, $answer, $close] = $bugId === 458 ? [15, 4789, 1268, 1652] : [9, 3774, 918, 1304];
        if (!Campus::find($campus)) Campus::factory()->create(['id' => $campus]);
        $this->campus = $campus;
        $admin = User::findOrFail($this->admin);
        $issued = InappAgentClients::issue($admin, 'synthetic-answered', [$campus]);
        $this->actor = InappAgentClients::actor((int) $issued['record']['id']);
        $this->key = $issued['key'];
        $staff = User::create(['LoginName' => 'historical-support', 'Name' => 'Fixture', 'PSW' => 'test-only',
            'type' => 'A', 'status' => 'active', 'phone' => '0900000019']);
        \App\Models\UserCampus::create(['CampusID' => Campus::factory()->create()->id, 'UserID' => $staff->id,
            'Admin' => 1, 'Approved' => 1]);
        $this->url = 'https://github.com/'.config('pop_inapp.github_repo').'/issues/'.$issue;
        $this->bug = BugReport::forceCreate(['id' => $bugId, 'CampusID' => $campus,
            'reporter_user_id' => $bugId === 458 ? $this->admin : $this->reporter,
            'title' => 'synthetic question', 'description' => 'synthetic question', 'status' => 'triaged', 'severity' => 'low']);
        $reply = '從日誌選學生，再按下載就能取得紀錄。追蹤單 '.$this->url;
        self::assertSame('closed', BugReportService::closeAsLogged($bugId, (int) $staff->id, 'ux_friction', $this->url, $reply)['action']);
        BugReportComment::where('bug_report_id', $bugId)->update(['id' => $answer]);
        BugReportStatusLog::where('bug_report_id', $bugId)->update(['id' => $close]);
        $this->remoteIssue['number'] = $issue;
        $this->remoteIssue['state_reason'] = 'completed';
        $this->remoteIssue['user'] = ['login' => explode('/', config('pop_inapp.github_repo'))[0]];
        $this->remoteIssue['body'] = "SourceRef: alltrue:bug_report:$bugId";

        return ['bug_id' => $bugId, 'campus_id' => $campus, 'github_issue_url' => $this->url,
            'answer_comment_id' => $answer, 'request_id' => 'mark-answered'];
    }

    public function test_headquarters_may_confirm_its_own_historical_458_answer_but_never_approve_a_decline_here(): void
    {
        $p = $this->answer(458);
        $id = $this->draftAnswer($p);
        self::assertSame([], $this->dryPlan($id)['errors']);
        self::assertSame([], $this->policy->approvePending($this->service)['approved']);
        $path = '/api/v1/pop/operations/inapp-logged-reviews/458';
        $this->getJson($this->reviewPath(), $this->human())->assertOk()->assertExactJson(['data' => null]);
        $this->getJson($path, $this->human())->assertOk()->assertJsonPath('data.request_id', $id)
            ->assertJsonPath('data.existing_answer', BugReportComment::findOrFail(1268)->body);
        $this->postJson($path.'/approvals', $this->answerConfirmation($id), $this->human())->assertOk();
        self::assertContains(458, BugReportService::loggedNotDoneIds());
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertTrue(BugReportService::loggedCloseDisposition(458)['self_filed']);
        self::assertNotContains(458, BugReportService::loggedNotDoneIds());
        self::assertSame(1, BugReportComment::where('bug_report_id', 458)->count());
        self::assertSame(0, BugReportEvidence::where('bug_report_id', 458)->count());
    }

    public function test_384_does_not_inherit_the_458_self_review_exception(): void
    {
        $p = $this->answer();
        $this->bug->update(['reporter_user_id' => $this->admin]);
        $id = $this->draftAnswer($p);
        self::assertTrue($this->dryPlan($id)['ok']);
        $path = '/api/v1/pop/operations/inapp-logged-reviews/384';
        $this->getJson($path, $this->human())->assertOk()->assertExactJson(['data' => null]);
        $this->postJson($path.'/approvals', $this->confirm($id), $this->human())->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public function test_458_cannot_be_reused_for_a_different_reporter_after_preview(): void
    {
        $p = $this->answer(458);
        $id = $this->draftAnswer($p);
        self::assertTrue($this->dryPlan($id)['ok']);
        $this->bug->update(['reporter_user_id' => $this->reporter]);
        $this->postJson('/api/v1/pop/operations/inapp-logged-reviews/458/approvals', $this->confirm($id), $this->human())
            ->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public function test_the_machine_cannot_make_a_human_reviewable_case_by_switching_its_scope(): void
    {
        $p = $this->answer();
        $review = app(\App\Operations\Strategies\InappReportMarkAnsweredStrategy::class);
        $other = (int) Campus::factory()->create()->id;
        $this->bug->update(['CampusID' => $other]);
        self::assertSame(['historical_case_mismatch'], $review->plan([...$p, 'campus_id' => $other])['errors']);
        $this->bug->update(['CampusID' => $this->campus]);
        BugReportStatusLog::whereKey(1304)->update(['id' => 9981]);
        self::assertSame(['historical_case_mismatch'], $review->plan($p)['errors']);
    }

    public function test_another_completed_case_even_with_a_headquarters_answer_is_out_of_scope(): void
    {
        $bugId = (int) $this->bug->id;
        $this->remoteIssue['state_reason'] = 'completed';
        $this->remoteIssue['user'] = ['login' => explode('/', config('pop_inapp.github_repo'))[0]];
        $this->remoteIssue['body'] = "SourceRef: alltrue:bug_report:$bugId";
        $comment = BugReportComment::where('bug_report_id', $bugId)->sole();
        $comment->update(['body' => '已協助說明。追蹤單 '.$this->url]);
        $p = ['bug_id' => $bugId, 'campus_id' => $this->campus,
            'github_issue_url' => $this->url, 'answer_comment_id' => (int) $comment->id, 'request_id' => 'different-case'];
        $this->postJson('/api/v1/pop/machine/operations/inapp-report-mark-answered/draft',
            ['idempotency_key' => 'other-case', 'parameters' => $p], ['X-POP-MACHINE-KEY' => $this->key])->assertForbidden();
        self::assertSame(0, DB::table('pop_operation_requests')->count());
        self::assertContains($bugId, BugReportService::loggedNotDoneIds());
    }

    private function draftAnswer(array $params, string $key = 'answered-once'): string
    {
        $request = $this->service->createDraft('inapp-report-mark-answered', $params, $key, $this->actor, 'pop_machine', [$this->campus]);
        $this->service->runDryRun($request['id'], $this->actor, null, 'pop_machine', [$this->campus]);

        return $request['id'];
    }

    public function test_mark_answered_uses_the_existing_answer_without_a_second_message_shipment_or_auto_approval(): void
    {
        $p = $this->answer();
        $comment = BugReportComment::findOrFail($p['answer_comment_id']);
        $bugId = $p['bug_id'];
        $id = $this->draftAnswer($p);
        self::assertSame([], $this->dryPlan($id)['errors']);
        self::assertStringNotContainsString($comment->body, json_encode($this->dryPlan($id), JSON_UNESCAPED_UNICODE));
        $request = DB::table('pop_operation_requests')->where('id', $id)->first();
        self::assertSame(['policy_inactive_or_operation_not_governed'], $this->policy->evaluate($request));
        self::assertFalse(app(InappRequesterGuard::class)->allows($request));
        $path = '/api/v1/pop/operations/inapp-logged-reviews/'.$bugId;
        $this->getJson($this->reviewPath(), $this->human())->assertOk()->assertExactJson(['data' => null]);
        $this->postJson($this->reviewPath().'/approvals', $this->confirm($id), $this->human())->assertConflict();
        $this->getJson($path, $this->human())->assertOk()
            ->assertJsonPath('data.request_id', $id)->assertJsonPath('data.commit_sha', $this->deployed)
            ->assertJsonPath('data.existing_answer', $comment->body)
            ->assertJsonCount(4, 'data')->assertJsonStructure(['data' => ['answer_review_proof']]);
        $this->postJson($path.'/approvals', $this->answerConfirmation($id), $this->human())->assertOk()->assertJsonPath('data.status', 'approved');
        self::assertContains($bugId, BugReportService::loggedNotDoneIds());
        $this->postJson($path.'/approvals', $this->confirm($id), $this->human())->assertConflict();
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertNotContains($bugId, BugReportService::loggedNotDoneIds());
        $detail = BugReportService::getDetail($bugId);
        self::assertCount(1, $detail['comments']);
        self::assertSame($comment->body, $detail['comments'][0]['body']);
        self::assertSame($detail['status_logs'][0]['created_at'], $detail['status_logs'][1]['created_at']);
        self::assertSame(['triaged', 'closed'], array_column($detail['status_logs'], 'from_status'));
        $loop = $detail['product_loop'];
        self::assertTrue($loop['answered']);
        self::assertSame(['closed', 'answered', false, false, false, $this->url],
            [$loop['status'], $loop['disposition'], $loop['shipped'], $loop['logged_not_done'], $loop['engineering_required'], $loop['github_issue_url']]);
        self::assertTrue(BugReportService::listForUser($this->reporter, [$this->campus])['data'][0]['answered']);
        self::assertSame([], BugReportService::listForAdmin([$this->campus], ['status' => 'logged'])['data']);
        self::assertFalse($this->dryPlan($this->draftAnswer([...$p, 'request_id' => 'answer-again'], 'answer-again'))['ok']);
        self::assertSame(2, BugReportStatusLog::where('bug_report_id', $bugId)->count());
        self::assertSame(0, BugReportEvidence::where('bug_report_id', $bugId)->count());
        self::assertTrue(BugReportService::reopenIfClosedByTimeout($bugId, $this->reporter)['ok']);
        self::assertFalse(BugReportService::listForUser($this->reporter, [$this->campus])['data'][0]['answered']);
        self::assertFalse(BugReportService::getDetail($bugId)['product_loop']['answered']);
    }

    public static function badAnswers(): array
    {
        return array_map(fn ($case) => [$case], ['missing-source', 'open', 'not-planned', 'github-down', 'wrong-comment',
            'wrong-issue', 'other-campus', 'receipt', 'private', 'own-answer', 'no-link', 'not-at-close', 'newer-message', 'already-shipped',
            'revoked-admin', 'different-staff', 'inactive-staff']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badAnswers')]
    public function test_answer_requires_completed_owned_issue_and_public_staff_response_for_this_exact_close(string $case): void
    {
        $p = $this->answer();
        $comment = BugReportComment::findOrFail($p['answer_comment_id']);
        match ($case) {
            'missing-source' => $this->remoteIssue['body'] = '',
            'open' => $this->remoteIssue['state'] = 'open',
            'not-planned' => $this->remoteIssue['state_reason'] = 'not_planned',
            'github-down' => $this->githubDown = true,
            'wrong-comment' => $p['answer_comment_id']++,
            'wrong-issue' => $p['github_issue_url'] .= '1',
            'other-campus' => $this->bug->update(['CampusID' => Campus::factory()->create()->id]),
            'receipt' => $comment->update(['body' => InappReportReplyGuard::loggedReceipt($this->url)]),
            'private' => $comment->update(['is_internal_note' => true]),
            'revoked-admin' => \App\Models\UserCampus::where('UserID', $comment->author_user_id)->update(['Approved' => 0]),
            'different-staff' => $comment->update(['author_user_id' => $this->admin]),
            'inactive-staff' => User::whereKey($comment->author_user_id)->update(['status' => 'inactive']),
            'own-answer' => $this->bug->update(['reporter_user_id' => $comment->author_user_id]),
            'no-link' => $comment->update(['body' => '請參考說明 '.$this->url.'1']),
            'not-at-close' => $comment->update(['created_at' => now()->subDay()]),
            'newer-message' => BugReportService::addComment($p['bug_id'], $this->reporter, '還有別的問題'),
            'already-shipped' => BugReportEvidence::create(['bug_report_id' => $p['bug_id'], 'evidence_type' => BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION,
                'production_revision' => $this->deployed, 'deploy_run_id' => '42', 'verified_by' => $this->admin, 'verified_at' => now(), 'created_at' => now(),
                'source_ref' => 'logged_ship:'.BugReportStatusLog::where('bug_report_id', $p['bug_id'])->max('id').':'.$this->deployed]),
        };
        if (in_array($case, ['wrong-comment', 'wrong-issue'], true)) {
            $this->postJson('/api/v1/pop/machine/operations/inapp-report-mark-answered/draft',
                ['idempotency_key' => 'wrong-answer', 'parameters' => $p], ['X-POP-MACHINE-KEY' => $this->key])->assertForbidden();
            self::assertSame(0, DB::table('pop_operation_requests')->count());
            return;
        }
        $plan = $this->dryPlan($this->draftAnswer($p));
        self::assertFalse($plan['ok'], $case);
        self::assertNotContains('strategy_plan_failed', $plan['errors']);
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public function test_answer_body_change_after_review_blocks_approval_even_at_same_id(): void
    {
        $p = $this->answer();
        $id = $this->draftAnswer($p);
        $signed = $this->answerConfirmation($id);
        BugReportComment::findOrFail($p['answer_comment_id'])->update(['body' => '新的答覆 '.$this->url]);
        $this->postJson('/api/v1/pop/operations/inapp-logged-reviews/384/approvals', $signed, $this->human())->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public function test_answer_move_to_new_cycle_is_refused_after_approval(): void
    {
        $p = $this->answer();
        $id = $this->draftAnswer($p);
        $this->service->approveLoggedReview((int) $this->bug->id, $this->answerConfirmation($id), $this->admin, 'super_admin', []);
        self::assertTrue(BugReportService::reopenIfClosedByTimeout($p['bug_id'], $this->reporter)['ok']);
        self::assertTrue(BugReportService::closeAsLogged($p['bug_id'], $this->admin, 'ux_friction', $this->url, '新的答覆 '.$this->url)['ok']);
        self::assertNotSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertContains($p['bug_id'], BugReportService::loggedNotDoneIds());
    }

    public function test_approval_of_an_answer_needs_a_distinct_reviewer_and_an_unchanged_completed_issue(): void
    {
        $params = $this->answer();
        $id = $this->draftAnswer($params);
        $path = '/api/v1/pop/operations/inapp-logged-reviews/'.$params['bug_id'].'/approvals';
        $this->postJson($path, $this->confirm($id), ['X-User-Id' => (string) $this->reporter])->assertForbidden();
        $this->postJson($path, [...$this->confirm($id), 'approval_reference' => ''], $this->human())->assertUnprocessable();
        $signed = $this->answerConfirmation($id);
        $this->remoteIssue['state'] = 'open';
        $this->postJson($path, $signed, $this->human())->assertConflict();
        self::assertSame(0, DB::table('pop_approval_events')->count());
        $this->remoteIssue['state'] = 'closed';
        $this->service->approveLoggedReview((int) $this->bug->id, $this->answerConfirmation($id), $this->admin, 'super_admin', []);
        $this->remoteIssue['state_reason'] = 'not_planned';
        self::assertNotSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertContains($params['bug_id'], BugReportService::loggedNotDoneIds());
    }

    public function test_answer_cannot_compete_with_a_decline_for_the_same_close(): void
    {
        $params = $this->answer();
        $this->remoteIssue['state_reason'] = 'not_planned';
        $this->draft($this->params());
        $this->remoteIssue['state_reason'] = 'completed';
        $id = $this->draftAnswer($params);
        self::assertTrue($this->dryPlan($id)['ok']);
        $this->getJson('/api/v1/pop/operations/inapp-logged-reviews/'.$this->bug->id, $this->human())->assertConflict();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ambiguous logged review.');
        $this->service->approveLoggedReview($params['bug_id'], $this->confirm($id), $this->admin, 'super_admin', []);
    }

    public function test_the_same_answer_proposal_drafted_twice_stays_reviewable(): void
    {
        $params = $this->answer();
        $first = $this->draftAnswer($params);
        $second = $this->draftAnswer([...$params, 'request_id' => 'mark-answered-again'], 'answered-twice');
        $shown = $this->getJson('/api/v1/pop/operations/inapp-logged-reviews/'.$params['bug_id'], $this->human())
            ->assertOk()->json('data.request_id');
        self::assertContains($shown, [$first, $second]);
        $this->service->approveLoggedReview($params['bug_id'], $this->answerConfirmation($shown), $this->admin, 'super_admin', []);
        self::assertSame('succeeded', $this->service->runApprovedLocally($shown)['status']);
        self::assertNotContains($params['bug_id'], BugReportService::loggedNotDoneIds());
        // The repeat is spent with the case: nothing is left to review or run twice.
        $this->getJson('/api/v1/pop/operations/inapp-logged-reviews/'.$params['bug_id'], $this->human())->assertOk()->assertJsonPath('data', null);
    }

    public function test_machine_may_request_only_a_preview_of_the_answer_within_scope(): void
    {
        $params = $this->answer();
        $path = '/api/v1/pop/machine/operations/inapp-report-mark-answered/draft';
        $agent = ['X-POP-MACHINE-KEY' => $this->key];
        $id = $this->postJson($path, ['idempotency_key' => 'http-answer', 'parameters' => $params], $agent)
            ->assertCreated()->json('data.id');
        $this->postJson('/api/v1/pop/machine/operations/requests/'.$id.'/dry-run', [], $agent)
            ->assertOk()->assertJsonPath('data.result', 'succeeded');
        $this->postJson($path, ['idempotency_key' => 'http-answer-foreign',
            'parameters' => [...$params, 'campus_id' => (int) Campus::factory()->create()->id]], $agent)->assertForbidden();
        $this->postJson('/api/v1/pop/operations/inapp-logged-reviews/'.$params['bug_id'].'/approvals', $this->confirm($id), $agent)
            ->assertUnauthorized();
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    public static function changedDecision(): array
    {
        return [['open'], ['lost-source'], ['no-reference']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('changedDecision')]
    public function test_reviewed_approval_rechecks_current_issue_and_reference(string $change): void
    {
        $id = $this->draftAnswer($this->answer());
        $input = $this->answerConfirmation($id);
        if ($change === 'open') $this->remoteIssue['state'] = 'open';
        if ($change === 'lost-source') $this->remoteIssue['body'] = '';
        $reference = $change === 'no-reference' ? 'founder-go-' : 'founder-go-reviewed';
        try {
            $this->service->approveLoggedReview(384, [...$input, 'approval_reference' => $reference], $this->admin, 'super_admin', []);
            $this->fail('Expected refusal before recording an approval.');
        } catch (RuntimeException) {
            self::assertSame(0, DB::table('pop_approval_events')->count());
        }
    }

    public function test_original_answer_stays_public_until_reopened_even_after_a_later_comment(): void
    {
        $p = $this->answer();
        $id = $this->draftAnswer($p);
        $this->service->approveLoggedReview((int) $this->bug->id, $this->answerConfirmation($id), $this->admin, 'super_admin', []);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        $new = BugReportService::addComment($p['bug_id'], $this->admin, '補充說明');
        $path = '/api/v1/bugs/'.$p['bug_id'].'/comments/';
        $hide = ['is_internal_note' => true];
        $answer = $path.$p['answer_comment_id'].'/visibility';
        $this->patchJson($answer, $hide, $this->human())->assertUnprocessable()->assertJsonPath('code', 'cannot_hide_recorded_answer');
        $this->patchJson($path.$new->id.'/visibility', $hide, $this->human())->assertOk();
        self::assertFalse(BugReportComment::findOrFail($p['answer_comment_id'])->is_internal_note);
        BugReportService::addReporterCommentAndReopen($p['bug_id'], $this->reporter, '還有問題');
        $this->patchJson($answer, $hide, $this->human())->assertOk();
    }

    public function test_answer_receipt_timeout_keeps_original_status_and_comment(): void
    {
        $id = $this->draftAnswer($this->answer());
        $this->service->approveLoggedReview((int) $this->bug->id, $this->answerConfirmation($id), $this->admin, 'super_admin', []);
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$injected): void {
            if ($injected || !str_starts_with(strtolower($sql), 'insert') || !str_contains($sql, 'pop_execution_records')
                || !in_array('execute', $bindings, true)) return;
            $injected = true;
            throw new \Illuminate\Database\QueryException('mysql', $sql, [],
                new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
        });
        self::assertSame('failed', $this->service->runApprovedLocally($id)['status']);
        self::assertTrue($injected);
        self::assertSame(1, BugReportStatusLog::where('bug_report_id', $this->bug->id)->count());
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        self::assertContains((int) $this->bug->id, BugReportService::loggedNotDoneIds());
        self::assertSame('failed', DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'execute')->value('result'));
    }

    private function params(array $extra = []): array
    {
        return array_replace(['bug_id' => (int) $this->bug->id, 'campus_id' => $this->campus, 'github_issue_url' => $this->url,
            'public_reply' => '謝謝你的建議。我們評估後決定先不做這項調整；之後若有變化會在這裡告訴你，想補充可以直接回覆。紀錄：'.$this->url,
            'request_id' => 'decline-one'], $extra);
    }

    private function draft(array $params, string $key = 'decline-once'): string
    {
        $r = $this->service->createDraft(self::OP, $params, $key, $this->actor, 'pop_machine', [$this->campus]);
        $id = (string) $r['id']; $this->service->runDryRun($id, $this->actor, null, 'pop_machine', [$this->campus]); return $id;
    }

    private function approve(string $id): void
    {
        $this->service->approve($id, 'founder-go-6154', 'user:'.$this->admin, 'super_admin', $this->deployed, $this->admin);
    }

    private function dryPlan(string $id): array
    {
        return json_decode(DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'dry-run')->value('payload'), true)['plan'];
    }
}
