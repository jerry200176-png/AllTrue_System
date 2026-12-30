<?php
// ABOUTME: #6886 — a resolved report whose last support reply is not a valid invitation can get one reissued.
// ABOUTME: The reissue never changes status, needs per-case human approval, and starts the existing 3-day timeout.

namespace Tests\Feature;

use App\Console\Commands\CloseStaleResolvedBugsCommand;
use App\Models\{BugReport, BugReportComment, BugReportEvidence, BugReportStatusLog, Campus, User};
use App\Operations\Inapp\{InappAgentClients, InappStandingPolicy, InappSupportCommentOrigin};
use App\Operations\{PopOperationCatalog, PopOperationService};
use App\Operations\Strategies\InappReportFollowupCommentStrategy;
use App\Services\{BugReportService, BugReportWritebackEvidence};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, File, Http};
use Tests\TestCase;

class PopInappRetestReissueTest extends TestCase
{
    use RefreshDatabase;

    private const OP = 'inapp-report-followup-comment';
    private const OLD_WORDING = '已修正並上線。確認已修好／問題仍存在。';
    private string $dir;
    private PopOperationService $service;
    private InappStandingPolicy $policy;
    private string $actor;
    private int $campus;
    private int $admin;
    private int $reporter;
    private BugReport $bug;
    private array $remoteIssue;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 10:00:00');
        $this->dir = sys_get_temp_dir().'/pop-reissue-'.bin2hex(random_bytes(6));
        File::copyDirectory(dirname(base_path()).'/operations', $this->dir);
        file_put_contents($this->dir.'/deployment.json', json_encode(['backend_sha' => str_repeat('d', 40)]));
        $catalog = new PopOperationCatalog($this->dir.'/catalog.yaml');
        $this->app->instance(PopOperationCatalog::class, $catalog);
        $this->service = new PopOperationService($catalog, null, $this->dir.'/deployment.json');
        $this->policy = new InappStandingPolicy($catalog);
        config(['pop_inapp.standing_policy_enabled' => true, 'pop_inapp.daily_cap' => 20]);
        $this->campus = (int) Campus::factory()->create()->id;
        $admin = User::create(['LoginName' => 'reissue-admin', 'Name' => 'Synthetic support', 'PSW' => 'test-only', 'type' => 'S', 'phone' => '0900000000']);
        $this->admin = (int) $admin->id;
        $this->reporter = (int) User::create(['LoginName' => 'reissue-reporter', 'Name' => 'Synthetic reporter', 'PSW' => 'test-only', 'type' => 'T', 'phone' => '0900000001'])->id;
        $issued = InappAgentClients::issue($admin, 'synthetic-reissue', [$this->campus]);
        $this->actor = InappAgentClients::actor((int) $issued['record']['id']);
        $this->bug = $this->resolvedBug(now()->subDays(5));
        $repo = (string) config('pop_inapp.github_repo');
        // A fixed report's tracking issue is normally closed as completed.
        $this->remoteIssue = ['number' => 500, 'repository_url' => 'https://api.github.com/repos/'.$repo, 'state' => 'closed',
            'state_reason' => 'completed', 'user' => ['login' => 'github-actions[bot]'], 'body' => 'SourceRef: alltrue:bug_report:'.$this->bug->id];
        Http::fake(function ($request) use ($repo) {
            if ($request->url() === 'https://api.github.com/repos/'.$repo.'/issues/500') return Http::response($this->remoteIssue);
            return str_contains($request->url(), '/issues/500/comments') ? Http::response([]) : Http::response('', 599);
        });
    }

    protected function tearDown(): void { Carbon::setTestNow(); File::deleteDirectory($this->dir); parent::tearDown(); }

    public function test_fixture_is_the_reported_gap_old_wording_never_becomes_eligible(): void
    {
        self::assertFalse(BugReportService::asksForRetest(self::OLD_WORDING));
        self::assertNotContains((int) $this->bug->id, $this->eligible(now()->addDays(30)));
    }

    public function test_reissue_posts_one_invitation_keeps_status_and_starts_the_three_day_timeout(): void
    {
        $before = $this->bug->fresh()->getAttributes();
        $logs = BugReportStatusLog::where('bug_report_id', $this->bug->id)->count();
        $evidence = BugReportEvidence::where('bug_report_id', $this->bug->id)->where('evidence_type', BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION)->count();
        $params = $this->params();
        $id = $this->draft($params);
        $plan = $this->dryPlan($id);
        self::assertSame([], $plan['errors']);
        self::assertSame(['retest_reissue_requires_human_review'], $plan['policy_blockers']);

        $decision = $this->policy->approvePending($this->service);
        self::assertSame([], $decision['approved']);
        self::assertSame([$id], $decision['denied']);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());

        $this->humanApproval($id);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertSame($before, $this->bug->fresh()->getAttributes());
        self::assertSame('resolved', $this->bug->fresh()->status);
        self::assertSame($logs, BugReportStatusLog::where('bug_report_id', $this->bug->id)->count());
        self::assertSame($evidence, BugReportEvidence::where('bug_report_id', $this->bug->id)->where('evidence_type', BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION)->count());
        $reply = BugReportComment::where('bug_report_id', $this->bug->id)->latest('id')->firstOrFail();
        self::assertSame($params['public_reply'], $reply->body);
        self::assertSame($this->admin, (int) $reply->author_user_id);
        self::assertFalse((bool) $reply->is_internal_note);
        self::assertArrayHasKey((int) $reply->id, InappSupportCommentOrigin::receipts($this->bug, [$reply]));

        // The clock starts at this reply, not at the old resolve five days ago.
        self::assertNotContains((int) $this->bug->id, $this->eligible(now()));
        self::assertNotContains((int) $this->bug->id, $this->eligible(now()->addDays(3)->subMinute()));
        self::assertContains((int) $this->bug->id, $this->eligible(now()->addDays(3)->addMinute()));
    }

    public function test_reporter_comment_after_the_reissue_keeps_the_report_open(): void
    {
        $id = $this->draft($this->params());
        $this->humanApproval($id);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        Carbon::setTestNow(now()->addDay());
        BugReportService::addComment((int) $this->bug->id, $this->reporter, '還是一樣。');
        self::assertNotContains((int) $this->bug->id, $this->eligible(now()->addDays(10)));
    }

    public function test_self_filed_reissue_is_read_as_support_through_its_receipt(): void
    {
        // The approving super admin filed the report: only the receipt tells the reissue from a reporter reply.
        $bug = $this->resolvedBug(now()->subDays(5), $this->admin, withOldReply: false);
        $this->remoteIssue['body'] = 'SourceRef: alltrue:bug_report:'.$bug->id;
        $id = $this->draft($this->params(['bug_id' => (int) $bug->id, 'writeback_proof' => BugReportWritebackEvidence::capture($bug->fresh())]));
        $this->humanApproval($id);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertContains((int) $bug->id, $this->eligible(now()->addDays(3)->addMinute()));
    }

    public function test_wording_that_is_not_a_valid_invitation_is_refused(): void
    {
        $url = $this->issueUrl();
        $cases = [
            'old' => [self::OLD_WORDING.'追蹤：'.$url, 'reply_missing_retest_request'],
            'plain' => ['這個問題已經修好了，謝謝回報。追蹤：'.$url, 'reply_missing_retest_request'],
            'one-button' => ['已修好並上線，重新整理後再試一次。沒問題請按「確認已修好」。追蹤：'.$url, 'reply_missing_outcome_phrases'],
            'legacy' => ['已修好並上線：修正課表。請重新整理頁面後確認；若已正常，請按「確認已修好」；若仍有問題，請按「問題仍存在」並簡述，我們會再追。'
                ."\n\n詳情：".$url, 'reply_legacy_retest_format'],
        ];
        foreach ($cases as $key => [$reply, $error]) {
            $plan = $this->dryPlan($this->draft($this->params(['public_reply' => $reply, 'request_id' => 'bad-'.$key]), 'bad-'.$key));
            self::assertFalse($plan['ok'], $key);
            self::assertContains($error, $plan['errors'], $key);
        }
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public function test_a_live_invitation_is_not_reissued(): void
    {
        $id = $this->draft($this->params());
        $this->humanApproval($id);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        $again = $this->params(['request_id' => 'reissue-two', 'public_reply' => '修正已上線。請您再試一次，沒問題請按「確認已修好」，仍有問題請按「問題仍存在」。'.$this->issueUrl()]);
        $plan = $this->dryPlan($this->draft($again, 'reissue-twice'));
        self::assertFalse($plan['ok']);
        self::assertContains('retest_invitation_already_pending', $plan['errors']);
        self::assertSame(2, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public function test_closed_report_is_refused_even_when_resolved_is_claimed(): void
    {
        $this->bug->forceFill(['status' => 'closed'])->save();
        foreach (['resolved' => 'status_not_resolved', 'closed' => 'expected_status_invalid'] as $expected => $error) {
            $plan = $this->dryPlan($this->draft($this->params(['expected_status' => $expected, 'request_id' => 'closed-'.$expected]), 'closed-'.$expected));
            self::assertFalse($plan['ok'], $expected);
            self::assertContains($error, $plan['errors'], $expected);
        }
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public function test_other_campus_is_refused(): void
    {
        $other = (int) Campus::factory()->create()->id;
        $client = InappAgentClients::forActor($this->actor);
        $client->forceFill(['CampusIDs' => [$this->campus, $other]])->save();
        $r = $this->service->createDraft(self::OP, $this->params(['campus_id' => $other]), 'other-campus', $this->actor, 'pop_machine', [$this->campus, $other]);
        $this->service->runDryRun((string) $r['id'], $this->actor, null, 'pop_machine', [$this->campus, $other]);
        $plan = $this->dryPlan((string) $r['id']);
        self::assertFalse($plan['ok']);
        self::assertContains('report_outside_campus', $plan['errors']);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public function test_reporter_reply_since_the_resolve_blocks_a_reissue(): void
    {
        BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $this->reporter,
            'body' => '我這邊還是看不到。', 'is_internal_note' => false, 'created_at' => now()->subDay()]);
        $plan = $this->dryPlan($this->draft($this->params()));
        self::assertFalse($plan['ok']);
        self::assertContains('reporter_reply_pending', $plan['errors']);
    }

    public function test_resolve_without_production_evidence_is_refused(): void
    {
        $bug = $this->resolvedBug(now()->subDays(5), withEvidence: false);
        $this->remoteIssue['body'] = 'SourceRef: alltrue:bug_report:'.$bug->id;
        $plan = $this->dryPlan($this->draft($this->params(['bug_id' => (int) $bug->id, 'writeback_proof' => BugReportWritebackEvidence::capture($bug->fresh())])));
        self::assertFalse($plan['ok']);
        self::assertContains('resolution_evidence_missing', $plan['errors']);
    }

    public function test_tracking_issue_must_still_own_the_report_and_not_be_dropped(): void
    {
        foreach (['duplicate', 'not_planned'] as $reason) {
            $this->remoteIssue['state_reason'] = $reason;
            $plan = $this->dryPlan($this->draft($this->params(['request_id' => 'issue-'.str_replace('_', '-', $reason)]), 'issue-'.$reason));
            self::assertContains('issue_source_ref_untrusted', $plan['errors'], $reason);
        }
        $this->remoteIssue['state_reason'] = 'completed';
        $this->remoteIssue['body'] = 'no source reference';
        self::assertContains('issue_source_ref_untrusted', $this->dryPlan($this->draft($this->params(['request_id' => 'issue-unowned']), 'issue-unowned'))['errors']);
    }

    public function test_neither_the_standing_policy_nor_a_direct_call_can_send_a_reissue(): void
    {
        $id = $this->draft($this->params());
        $plan = $this->dryPlan($id);
        $result = app(InappReportFollowupCommentStrategy::class)->execute($plan, ['operation_id' => $id]);
        self::assertFalse($result['ok']);
        self::assertSame(['inapp_followup_human_review_required'], $result['errors']);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());

        // Even a policy approval recorded past the evaluator is stopped at the write.
        $this->service->recordPolicyDecision($id, $this->policy, []);
        self::assertSame('failed', $this->service->runApprovedLocally($id)['status']);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        self::assertSame('resolved', $this->bug->fresh()->status);
    }

    public function test_open_statuses_keep_requiring_an_open_issue_and_standing_approval_still_works(): void
    {
        $this->bug->forceFill(['status' => 'in_progress'])->save();
        $params = $this->params(['expected_status' => 'in_progress', 'request_id' => 'open-closed-issue',
            'public_reply' => '目前還沒確認修好。我們查到課堂已保存；請補充看不到的日期及所在頁面，會繼續比對。追蹤：'.$this->issueUrl(),
            'writeback_proof' => BugReportWritebackEvidence::capture($this->bug->fresh())]);
        self::assertContains('issue_source_ref_untrusted', $this->dryPlan($this->draft($params, 'open-closed-issue'))['errors']);

        $this->remoteIssue['state'] = 'open';
        unset($this->remoteIssue['state_reason']);
        $id = $this->draft([...$params, 'request_id' => 'open-open-issue'], 'open-open-issue');
        self::assertSame([], $this->dryPlan($id)['policy_blockers']);
        self::assertContains($id, $this->policy->approvePending($this->service, 5)['approved']);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertSame('in_progress', $this->bug->fresh()->status);
    }

    private function resolvedBug(Carbon $resolvedAt, ?int $reporter = null, bool $withEvidence = true, bool $withOldReply = true): BugReport
    {
        $bug = BugReport::create(['CampusID' => $this->campus, 'reporter_user_id' => $reporter ?? $this->reporter,
            'title' => 'synthetic private title', 'description' => 'synthetic original concern', 'status' => 'resolved', 'severity' => 'low']);
        if ($withOldReply) BugReportComment::create(['bug_report_id' => $bug->id, 'author_user_id' => $this->admin,
            'body' => self::OLD_WORDING, 'is_internal_note' => false, 'created_at' => $resolvedAt]);
        BugReportStatusLog::create(['bug_report_id' => $bug->id, 'changed_by' => $this->admin, 'from_status' => 'in_progress',
            'to_status' => 'resolved', 'note' => 'synthetic resolve', 'created_at' => $resolvedAt]);
        if ($withEvidence) BugReportEvidence::create(['bug_report_id' => $bug->id,
            'evidence_type' => BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION, 'production_revision' => str_repeat('a', 40),
            'verified_by' => $this->admin, 'verified_at' => $resolvedAt, 'created_at' => $resolvedAt]);
        return $bug;
    }

    /** @return list<int> */
    private function eligible(Carbon $now): array
    {
        return array_column(BugReportService::listEligibleForReporterTimeout(CloseStaleResolvedBugsCommand::AUTO_DAYS, $now), 'bug_id');
    }

    private function issueUrl(): string
    {
        return 'https://github.com/'.config('pop_inapp.github_repo').'/issues/500';
    }

    private function params(array $extra = []): array
    {
        return array_replace(['bug_id' => (int) $this->bug->id, 'campus_id' => $this->campus, 'expected_status' => 'resolved',
            'github_issue_url' => $this->issueUrl(),
            'public_reply' => '這個問題已修好並上線。請重新整理頁面後確認；正常請按「確認已修好」，還是不對請按「問題仍存在」並簡述。追蹤：'.$this->issueUrl(),
            'request_id' => 'reissue-one', 'writeback_proof' => BugReportWritebackEvidence::capture($this->bug->fresh())], $extra);
    }

    private function draft(array $params, string $key = 'reissue-once'): string
    {
        $r = $this->service->createDraft(self::OP, $params, $key, $this->actor, 'pop_machine', [$this->campus]);
        $id = (string) $r['id'];
        $this->service->runDryRun($id, $this->actor, null, 'pop_machine', [$this->campus]);
        return $id;
    }

    private function dryPlan(string $id): array
    {
        return json_decode(DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'dry-run')->value('payload'), true)['plan'];
    }

    private function humanApproval(string $id): void
    {
        $this->service->approve($id, 'retest-reissue-after-review', 'user:'.$this->admin, 'super_admin', str_repeat('d', 40), $this->admin);
    }
}
