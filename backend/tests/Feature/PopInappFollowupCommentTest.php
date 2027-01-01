<?php

namespace Tests\Feature;

use App\Models\{BugReport, BugReportComment, BugReportStatusLog, Campus, User};
use App\Operations\Inapp\{InappAgentClients, InappStandingPolicy, InappSupportCommentOrigin, RetestReissue};
use App\Operations\{PopOperationCatalog, PopOperationService};
use App\Services\{BugReportService, BugReportWritebackEvidence};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, File, Http};
use Tests\TestCase;

/** #5117 / SourceRef530: answer the reporter through the existing separated POP executor, without claiming resolution. */
class PopInappFollowupCommentTest extends TestCase
{
    use RefreshDatabase;
    private const OP = 'inapp-report-followup-comment';
    private string $dir;
    private PopOperationService $service;
    private InappStandingPolicy $policy;
    private string $actor;
    private string $key;
    private int $campus;
    private int $admin;
    private BugReport $bug;
    private array $remoteIssue;

    protected function setUp(): void
    {
        parent::setUp(); Carbon::setTestNow('2026-11-17 10:00:00');
        $this->dir = sys_get_temp_dir().'/pop-followup-'.bin2hex(random_bytes(6));
        File::copyDirectory(dirname(base_path()).'/operations', $this->dir);
        file_put_contents($this->dir.'/deployment.json', json_encode(['backend_sha' => str_repeat('d', 40)]));
        $catalog = new PopOperationCatalog($this->dir.'/catalog.yaml');
        $this->app->instance(PopOperationCatalog::class, $catalog);
        $this->service = new PopOperationService($catalog, null, $this->dir.'/deployment.json');
        $this->policy = new InappStandingPolicy($catalog);
        config(['pop_inapp.standing_policy_enabled' => true, 'pop_inapp.daily_cap' => 20]);
        $this->campus = (int) Campus::factory()->create()->id;
        $admin = User::create(['LoginName' => 'followup-admin', 'Name' => 'Synthetic support', 'PSW' => 'test-only', 'type' => 'S', 'phone' => '0900000000']);
        $this->admin = (int) $admin->id;
        $reporter = User::create(['LoginName' => 'followup-reporter', 'Name' => 'Synthetic reporter', 'PSW' => 'test-only', 'type' => 'T', 'phone' => '0900000001']);
        $issued = InappAgentClients::issue($admin, 'synthetic-followup', [$this->campus]);
        $this->actor = InappAgentClients::actor((int) $issued['record']['id']); $this->key = $issued['key'];
        $this->bug = BugReport::create(['CampusID' => $this->campus, 'reporter_user_id' => $reporter->id,
            'title' => 'synthetic private title', 'description' => 'synthetic original concern', 'status' => 'in_progress', 'severity' => 'low']);
        BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $reporter->id,
            'body' => '課程仍看不到，重新輸入卻顯示已存在。', 'is_internal_note' => false, 'created_at' => now()]);
        $repo = (string) config('pop_inapp.github_repo');
        $this->remoteIssue = ['number' => 500, 'repository_url' => 'https://api.github.com/repos/'.$repo, 'state' => 'open',
            'user' => ['login' => 'github-actions[bot]'], 'body' => 'SourceRef: alltrue:bug_report:'.$this->bug->id];
        Http::fake(function ($request) use ($repo) {
            if ($request->url() === 'https://api.github.com/repos/'.$repo.'/issues/500') return Http::response($this->remoteIssue);
            return str_contains($request->url(), '/issues/500/comments') ? Http::response([]) : Http::response('', 599);
        });
    }

    protected function tearDown(): void { Carbon::setTestNow(); File::deleteDirectory($this->dir); parent::tearDown(); }

    public function test_substantive_reply_answers_latest_reporter_once_and_preserves_the_open_case(): void
    {
        $before = $this->bug->fresh()->getAttributes(); $params = $this->params();
        $id = $this->draft($params);
        self::assertSame([$id], $this->policy->approvePending($this->service)['approved']);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertSame($before, $this->bug->fresh()->getAttributes());
        self::assertSame(0, BugReportStatusLog::where('bug_report_id', $this->bug->id)->count());
        $reply = BugReportComment::where('bug_report_id', $this->bug->id)->where('author_user_id', $this->admin)->sole();
        self::assertSame($params['public_reply'], $reply->body); self::assertFalse((bool) $reply->is_internal_note);
        $again = $this->service->createDraft(self::OP, $params, 'followup-once', $this->actor, 'pop_machine', [$this->campus]);
        self::assertSame($id, $again['id']);
        self::assertSame(2, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    private function reissueParams(): array
    {
        Carbon::setTestNow(now()->addMinute());
        BugReportService::addComment((int) $this->bug->id, $this->admin, '修正已上線，感謝回報。', false);
        self::assertTrue(BugReportService::changeStatus((int) $this->bug->id, $this->admin, 'resolved', 'synthetic verified release',
            ['production_revision' => str_repeat('d', 40), 'deploy_run_id' => '123'])['ok']);
        Carbon::setTestNow(now()->addDays(4));
        $this->remoteIssue['state'] = 'closed';
        $this->remoteIssue['state_reason'] = 'completed';
        return $this->params(['expected_status' => 'resolved', 'public_reply' =>
            '已修好並上線。請再試一次。沒問題請按「確認已修好」，還有問題請按「問題仍存在」。追蹤：'.$this->params()['github_issue_url']]);
    }

    public function test_reissue_starts_only_at_publication_and_needs_an_approval_first(): void
    {
        $input = $this->reissueParams();
        $before = $this->bug->fresh()->getAttributes();
        $id = $this->draft($input);
        $plan = $this->dryPlan($id);
        self::assertTrue($plan['ok'], json_encode($plan['errors']));
        self::assertSame([], $plan['policy_blockers']);
        $result = app(\App\Operations\Strategies\InappReportFollowupCommentStrategy::class)->execute($plan, ['operation_id' => $id]);
        self::assertFalse($result['ok']);
        self::assertSame(2, $this->bug->comments()->count());
        $this->humanApproval($id);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertSame($before, $this->bug->fresh()->getAttributes());
        self::assertSame(3, $this->bug->comments()->count());
        $public = $this->bug->comments()->where('is_internal_note', false)->get();
        self::assertArrayHasKey($public->max('id'), InappSupportCommentOrigin::ids($this->bug, $public));
        $eligible = fn (Carbon $at) => array_column(BugReportService::listEligibleForReporterTimeout(3, $at), 'bug_id');
        self::assertNotContains($this->bug->id, $eligible(now()->addDays(3)->subSecond()));
        self::assertContains($this->bug->id, $eligible(now()->addDays(3)));
        $retry = $this->params(['request_id' => 'reissue-again', 'expected_status' => 'resolved', 'public_reply' => '課程已更新。'.$input['public_reply']]);
        self::assertContains('retest_already_invited', $this->dryPlan($this->draft($retry, 'retry-reissue'))['errors']);
        Carbon::setTestNow(now()->addMinute());
        BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $this->bug->reporter_user_id,
            'body' => '問題還在', 'is_internal_note' => false, 'created_at' => now()]);
        self::assertNotContains($this->bug->id, $eligible(now()->addDays(3)));
    }

    public function test_reissue_verifies_when_publication_crosses_the_second_after_comment_creation(): void
    {
        $input = $this->reissueParams();
        $id = $this->draft($input);
        $this->humanApproval($id);
        $created = now();
        // Advance the real publication path between the INSERT and RetestDelivery::record().
        BugReportComment::created(static function (BugReportComment $comment) use ($created, $input): void {
            if ($comment->body === $input['public_reply']) Carbon::setTestNow($created->copy()->addSecond());
        });
        $result = $this->service->runApprovedLocally($id);
        $reply = $this->bug->comments()->where('body', $input['public_reply'])->sole();
        $receipt = $this->bug->evidence()->where('evidence_type', 'comment_publication')->sole();
        self::assertSame($reply->id, $receipt->metadata['comment_id']);
        self::assertTrue($reply->created_at->equalTo($created));
        self::assertTrue($receipt->verified_at->equalTo($created->copy()->addSecond()));
        $eligible = fn (Carbon $at) => BugReportService::listEligibleForReporterTimeout(3, $at, onlyBugId: $this->bug->id);
        $deadline = $receipt->verified_at->copy()->addDays(3);
        self::assertSame([], $eligible($deadline->copy()->subSecond()));
        self::assertSame($receipt->verified_at->toIso8601String(), $eligible($deadline)[0]['retest_requested_at']);
        self::assertSame('succeeded', $result['status']);
    }

    public function test_reissue_verification_cannot_borrow_a_newer_receipt_from_the_same_second(): void
    {
        $body = $this->reissueParams()['public_reply'];
        $first = BugReportService::addComment($this->bug->id, $this->admin, $body);
        $second = BugReportService::addComment($this->bug->id, $this->admin, '再次確認。'.$body);
        self::assertTrue(RetestReissue::verified($this->bug->id, $second));
        self::assertFalse(RetestReissue::verified($this->bug->id, $first));
    }

    public function test_reissue_verification_requires_a_publication_receipt_matching_the_reply(): void
    {
        $body = $this->reissueParams()['public_reply'];
        $missing = $this->bug->comments()->create(['author_user_id' => $this->admin, 'is_internal_note' => false,
            'body' => $body, 'created_at' => now()]);
        self::assertFalse(RetestReissue::verified($this->bug->id, $missing));
        $reply = BugReportService::addComment($this->bug->id, $this->admin, $body);
        self::assertTrue(RetestReissue::verified($this->bug->id, $reply));
        self::assertFalse(Carbon::withTestNow(now()->subSecond(), fn () => RetestReissue::verified($this->bug->id, $reply)));
        $reply->update(['body' => '內容已更動。'.$body]);
        self::assertTrue(BugReportService::asksForRetest($reply->body));
        self::assertFalse(RetestReissue::verified($this->bug->id, $reply));
    }

    public function test_reissue_blocks_closed_or_incomplete_sources_and_unsafe_replies(): void
    {
        $input = $this->reissueParams();
        foreach (['closed' => ['expected_status' => 'closed'],
            'missing-invitation' => ['public_reply' => $this->params()['public_reply']],
            'legacy' => ['public_reply' => '若已正常，'.$input['public_reply']]] as $name => $change) {
            $bad = array_replace($input, $change, ['request_id' => $name]);
            $id = $this->draft($bad, $name);
            self::assertFalse($this->dryPlan($id)['ok'], $name);
        }
        $this->bug->forceFill(['CampusID' => $this->campus + 1])->save();
        self::assertContains('report_outside_campus', $this->dryPlan($this->draft($input, 'wrong-campus'))['errors']);
        $this->bug->forceFill(['CampusID' => $this->campus])->save();
        $this->remoteIssue['state_reason'] = 'duplicate';
        self::assertContains('issue_source_ref_untrusted', $this->dryPlan($this->draft($input, 'untrusted'))['errors']);
        $this->remoteIssue['state_reason'] = 'completed';
        BugReportStatusLog::where('bug_report_id', $this->bug->id)->where('to_status', 'resolved')->delete();
        self::assertContains('resolve_evidence_missing', $this->dryPlan($this->draft($input, 'no-log'))['errors']);
    }

    /** #6886, Founder 2026-12-30: a qualifying invitation needs no individual approval. */
    public function test_reissue_is_standing_approved_and_starts_the_three_days_without_a_status_change(): void
    {
        $input = $this->reissueParams();
        $before = $this->bug->fresh()->getAttributes();
        $logs = BugReportStatusLog::where('bug_report_id', $this->bug->id)->count();
        $id = $this->draft($input);
        self::assertSame([$id], $this->policy->approvePending($this->service)['approved']);
        $approval = DB::table('pop_approval_events')->where('operation_id', $id)->where('event_type', 'approved')->sole();
        self::assertSame(['policy', null, 'policy:founder-standing-inapp-lifecycle@11'],
            [$approval->approver_role, $approval->approver_id, $approval->approver]);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertSame($before, $this->bug->fresh()->getAttributes());
        self::assertSame($logs, BugReportStatusLog::where('bug_report_id', $this->bug->id)->count());
        $reply = $this->bug->comments()->where('body', $input['public_reply'])->sole();
        self::assertSame($this->admin, (int) $reply->author_user_id);
        self::assertArrayHasKey($reply->id, InappSupportCommentOrigin::ids($this->bug, [$reply]));
        $eligible = fn (Carbon $at) => array_column(BugReportService::listEligibleForReporterTimeout(3, $at), 'bug_id');
        self::assertNotContains($this->bug->id, $eligible(now()->addDays(3)->subSecond()));
        self::assertContains($this->bug->id, $eligible(now()->addDays(3)));

        $again = $this->draft($this->params(['request_id' => 'standing-again', 'expected_status' => 'resolved',
            'public_reply' => '課程已更新。'.$input['public_reply']]), 'standing-again');
        self::assertContains('retest_already_invited', $this->dryPlan($again)['errors']);
        self::assertSame([], $this->policy->approvePending($this->service)['approved']);
    }

    public static function unqualifiedReissues(): array
    {
        return array_combine($names = ['wording', 'one_button', 'legacy', 'campus', 'evidence', 'issue', 'reporter_replied', 'closed'],
            array_map(fn (string $name): array => [$name], $names));
    }

    /** @dataProvider unqualifiedReissues */
    public function test_standing_approval_never_sends_an_unqualified_reissue(string $case): void
    {
        $input = $this->reissueParams();
        $expected = match ($case) {
            'wording' => 'reply_missing_retest_request', 'one_button' => 'reply_missing_outcome_phrases', 'legacy' => 'legacy_invitation_not_allowed', 'campus' => 'report_outside_campus',
            'evidence' => 'resolve_evidence_missing', 'issue' => 'issue_source_ref_untrusted', 'reporter_replied' => 'reporter_reply_pending',
            'closed' => 'status_mismatch',
        };
        match ($case) {
            'wording' => $input['public_reply'] = $this->params()['public_reply'],
            'one_button' => $input['public_reply'] = str_replace('「問題仍存在」', '「其他」', $input['public_reply']),
            'legacy' => $input['public_reply'] = '若已正常，'.$input['public_reply'],
            'campus' => $this->bug->forceFill(['CampusID' => $this->campus + 1])->save(),
            'evidence' => BugReportStatusLog::where('bug_report_id', $this->bug->id)->where('to_status', 'resolved')->delete(),
            'issue' => $this->remoteIssue['state_reason'] = 'not_planned',
            'reporter_replied' => BugReportService::addComment($this->bug->id, (int) $this->bug->reporter_user_id, '還是不能用', false),
            'closed' => $this->bug->forceFill(['status' => 'closed'])->save(),
        };
        $count = $this->bug->comments()->count();
        $id = $this->draft($input);
        self::assertContains($expected, $this->dryPlan($id)['errors']);
        self::assertSame([], $this->policy->approvePending($this->service)['approved']);
        self::assertSame($count, $this->bug->comments()->count());
        self::assertSame(0, DB::table('pop_approval_events')->where('operation_id', $id)->where('event_type', 'approved')->count());
    }

    public function test_standing_reissue_stops_at_the_daily_cap_and_waits_for_the_issuing_admin(): void
    {
        config(['pop_inapp.daily_cap' => 0]);
        $id = $this->draft($this->reissueParams());
        self::assertSame([$id], $this->policy->approvePending($this->service)['denied']);
        self::assertStringContainsString('daily_cap_exceeded', (string) DB::table('security_audit_events')
            ->where('event_type', 'pop.operation.policy_decision')->latest('id')->value('metadata'));
        self::assertSame('awaiting_approval', DB::table('pop_operation_requests')->where('id', $id)->value('status'));
        config(['pop_inapp.daily_cap' => 1]);
        $this->humanApproval($id);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
    }

    public static function changesAfterStandingApproval(): array
    {
        return ['reporter' => ['reporter'], 'requester' => ['requester'], 'policy_off' => ['policy_off'], 'expired' => ['expired']];
    }

    /** @dataProvider changesAfterStandingApproval */
    public function test_standing_reissue_is_not_posted_when_anything_changes_before_execution(string $change): void
    {
        $input = $this->reissueParams();
        $id = $this->draft($input);
        self::assertSame([$id], $this->policy->approvePending($this->service)['approved']);
        match ($change) {
            'reporter' => BugReportService::addComment($this->bug->id, (int) $this->bug->reporter_user_id, '還是不能用', false),
            'requester' => InappAgentClients::revoke((int) InappAgentClients::forActor($this->actor)->id),
            'policy_off' => config(['pop_inapp.standing_policy_enabled' => false]),
            'expired' => Carbon::setTestNow(now()->addMinutes(16)),
        };
        try { $status = $this->service->runApprovedLocally($id)['status']; }
        catch (\RuntimeException) { $status = 'refused'; }
        self::assertNotSame('succeeded', $status);
        self::assertSame(0, $this->bug->comments()->where('body', $input['public_reply'])->count());
    }

    public function test_reissue_cannot_be_approved_under_another_reviewers_identity(): void
    {
        $id = $this->draft($this->reissueParams());
        foreach ([
            fn () => $this->service->approve($id, 'wrong-reviewer', 'user:'.$this->bug->reporter_user_id,
                'super_admin', str_repeat('d', 40), $this->bug->reporter_user_id),
        ] as $attempt) {
            try { $attempt(); self::fail('unexpected reissue approval'); }
            catch (\RuntimeException $error) { self::assertStringContainsString('retest reissue', $error->getMessage()); }
        }
        self::assertSame(0, DB::table('pop_approval_events')->where('operation_id', $id)->where('event_type', 'approved')->count());
    }

    public function test_reissue_never_treats_a_self_filed_reporters_same_second_reply_as_support(): void
    {
        $this->bug->forceFill(['reporter_user_id' => $this->admin])->save();
        $plan = $this->dryPlan($this->draft($this->reissueParams()));
        self::assertFalse($plan['ok']);
        self::assertContains('reporter_reply_pending', $plan['errors']);
    }

    public function test_reissue_manual_approval_counts_against_the_followup_daily_budget(): void
    {
        config(['pop_inapp.daily_cap' => 1]);
        $id = $this->draft($this->reissueParams());
        $this->humanApproval($id);
        $request = DB::table('pop_operation_requests')->where('id', $id)->first();
        self::assertFalse($this->policy->capAvailable($request));
    }

    public function test_reissue_does_not_post_after_reporter_activity(): void
    {
        $input = $this->reissueParams();
        $id = $this->draft($input);
        $this->humanApproval($id);
        BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $this->bug->reporter_user_id,
            'body' => '還是不能用', 'is_internal_note' => false, 'created_at' => now()]);
        self::assertNotSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertSame(0, $this->bug->comments()->where('body', $input['public_reply'])->count());
        $retry = $this->params(['request_id' => 'after-reporter', 'expected_status' => 'resolved', 'public_reply' => $input['public_reply']]);
        self::assertContains('reporter_reply_pending', $this->dryPlan($this->draft($retry, 'after-reporter'))['errors']);
    }

    private function firstReply(): array
    {
        $this->bug->forceFill(['status' => 'new'])->save();
        return $this->params(['expected_status' => 'new']);
    }

    private function humanApproval(string $id): void
    {
        $this->service->approve($id, 'first-reply-after-review', 'user:'.$this->admin,
            'super_admin', str_repeat('d', 40), $this->admin);
    }

    public function test_new_case_is_never_standing_approved_and_human_review_adds_one_answer_without_triage(): void
    {
        $params = $this->firstReply();
        $before = $this->bug->fresh()->getAttributes();
        $id = $this->draft($params);
        $plan = $this->dryPlan($id);
        self::assertTrue($plan['ok']);
        self::assertSame(['first_reply_requires_human_review'], $plan['policy_blockers']);
        $decision = $this->policy->approvePending($this->service);
        self::assertSame([], $decision['approved']);
        self::assertSame([$id], $decision['denied']);
        self::assertSame([], $this->policy->approvePending($this->service)['approved']);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        self::assertSame('awaiting_approval', DB::table('pop_operation_requests')->where('id', $id)->value('status'));

        $this->humanApproval($id);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertSame($before, $this->bug->fresh()->getAttributes());
        self::assertSame(0, BugReportStatusLog::where('bug_report_id', $this->bug->id)->count());
        $reply = BugReportComment::where('bug_report_id', $this->bug->id)->where('author_user_id', $this->admin)->sole();
        self::assertSame($params['public_reply'], $reply->body);
        self::assertFalse((bool) $reply->is_internal_note);
        self::assertArrayHasKey((int) $reply->id, InappSupportCommentOrigin::receipts($this->bug, [$reply]));

        $next = $this->params(['expected_status' => 'new', 'request_id' => 'different-reply',
            'public_reply' => '還有一個補充說明。'.$params['public_reply']]);
        $second = $this->draft($next, 'second-attempt');
        self::assertContains('first_reply_already_answered', $this->dryPlan($second)['errors']);
    }

    public function test_new_case_with_a_legacy_ack_still_needs_review_and_new_activity_cancels_it(): void
    {
        BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $this->admin,
            'body' => \App\Console\Commands\BugAutoIntakeCommand::ACK_TEXT, 'is_internal_note' => false, 'created_at' => now()]);
        $id = $this->draft($this->firstReply());
        self::assertTrue($this->dryPlan($id)['ok']);
        $this->humanApproval($id);
        BugReportService::addComment($this->bug->id, $this->bug->reporter_user_id, '補充其他時間。', false);
        self::assertSame('failed', $this->service->runApprovedLocally($id)['status']);
        self::assertSame(3, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        self::assertSame('new', $this->bug->fresh()->status);
    }

    public function test_new_case_cannot_be_shipped_by_a_direct_execution_or_with_a_wrong_status(): void
    {
        $id = $this->draft($this->firstReply());
        $plan = $this->dryPlan($id);
        self::assertTrue($plan['ok']);
        $result = app(\App\Operations\Strategies\InappReportFollowupCommentStrategy::class)
            ->execute($plan, ['operation_id' => $id]);
        self::assertFalse($result['ok']);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        $wrong = $this->draft($this->params(['request_id' => 'wrong-state']), 'wrong-state-id');
        self::assertContains('status_mismatch', $this->dryPlan($wrong)['errors']);
    }

    public function test_first_reply_shares_the_daily_budget_with_other_replies(): void
    {
        config(['pop_inapp.daily_cap' => 1]);
        $id = $this->draft($this->firstReply());
        $request = DB::table('pop_operation_requests')->where('id', $id)->first();
        self::assertTrue($this->policy->capAvailable($request));
        $this->humanApproval($id);
        self::assertFalse($this->policy->capAvailable($request));
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public function test_exhausted_budget_blocks_manual_first_reply(): void
    {
        $id = $this->draft($this->firstReply());
        config(['pop_inapp.daily_cap' => 0]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('daily cap');
        $this->humanApproval($id);
    }

    public function test_first_reply_cannot_be_approved_by_a_policy_call_or_unrelated_identity(): void
    {
        $id = $this->draft($this->firstReply());
        foreach ([
            fn () => $this->service->recordPolicyDecision($id, $this->policy, []),
            fn () => $this->service->approve($id, 'wrong-user', 'user:'.$this->bug->reporter_user_id, 'super_admin',
                str_repeat('d', 40), $this->bug->reporter_user_id),
        ] as $attempt) {
            try { $attempt(); self::fail('unexpected first reply approval'); }
            catch (\RuntimeException $e) { self::assertStringContainsString('first reply', $e->getMessage()); }
        }
        self::assertSame(0, DB::table('pop_approval_events')->where('operation_id', $id)->where('event_type', 'approved')->count());
    }

    public function test_revoked_requester_stops_first_answer_even_after_admin_review(): void
    {
        $id = $this->draft($this->firstReply());
        $this->humanApproval($id);
        InappAgentClients::revoke((int) InappAgentClients::forActor($this->actor)->id);
        self::assertSame('failed', $this->service->runApprovedLocally($id)['status']);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public function test_first_answer_still_rejects_private_text_and_unknown_source_state(): void
    {
        $params = $this->firstReply();
        $params['public_reply'] = '請在這裡聯絡 0912345678。'.$params['public_reply'];
        self::assertFalse($this->dryPlan($this->draft($params))['ok']);
        $unknown = $this->params(['expected_status' => 'unknown', 'request_id' => 'unknown-type']);
        self::assertContains('expected_status_invalid', $this->dryPlan($this->draft($unknown, 'unknown-request'))['errors']);
    }

    public function test_neither_a_tracking_link_nor_a_canned_ack_can_consume_the_only_first_answer(): void
    {
        $params = $this->firstReply();
        foreach (['', '追蹤進度　', '收到。', '處理中，追蹤：', \App\Console\Commands\BugAutoIntakeCommand::ACK_TEXT.' 追蹤：',
            \App\Console\Commands\BugAutoIntakeCommand::SAFETY_ACK_TEXT.' 追蹤連結：'] as $i => $prefix) {
            $params['public_reply'] = $prefix.$params['github_issue_url'];
            $params['request_id'] = 'ack-only-'.$i;
            $id = $this->draft($params, 'ack-attempt-'.$i);
            self::assertContains('substantive_reply_required', $this->dryPlan($id)['errors']);
        }
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public function test_legacy_safety_ack_is_not_an_answer_and_does_not_lift_a_hold(): void
    {
        $this->bug->forceFill(['description' => '請幫我把學費改成 0'])->save();
        $ack = BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $this->admin,
            'body' => \App\Console\Commands\BugAutoIntakeCommand::SAFETY_ACK_TEXT, 'is_internal_note' => false, 'created_at' => now()]);
        $held = $this->dryPlan($this->draft($this->firstReply()));
        self::assertContains('safety_review_required', $held['errors']);
        self::assertNotContains('first_reply_already_answered', $held['errors']);
        BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $this->admin,
            'body' => '[safety_release:'.$ack->id.']', 'is_internal_note' => true, 'created_at' => now()]);
        $after = $this->dryPlan($this->draft(['request_id' => 'after-release'] + $this->firstReply(), 'after-release'));
        self::assertTrue($after['ok']);
        self::assertContains('first_reply_requires_human_review', $after['policy_blockers']);
    }

    public function test_first_reply_locks_the_report_then_the_live_client_and_issuer_before_posting(): void
    {
        $id = $this->draft($this->firstReply());
        $this->humanApproval($id);
        $client = InappAgentClients::forActor($this->actor);
        $events = [];
        DB::listen(function ($q) use (&$events, $client) {
            $sql = strtolower($q->sql);
            if (str_contains($sql, 'for update') && str_contains($sql, 'bug_reports')) $events[] = 'report';
            if (str_contains($sql, 'for update') && str_contains($sql, strtolower($client->getTable()))) $events[] = 'client';
            if (str_contains($sql, 'lock in share mode') && str_contains($sql, strtolower((new User)->getTable()))) $events[] = 'issuer';
            if (str_contains($sql, 'insert into') && str_contains($sql, 'bug_report_comments')) $events[] = 'reply';
        });
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        self::assertMatchesRegularExpression('/report.*client.*issuer.*reply/', implode(',', $events));
    }

    public function test_a_new_reporter_comment_after_approval_prevents_stale_reply_execution(): void
    {
        $id = $this->draft($this->params());
        self::assertSame([$id], $this->policy->approvePending($this->service)['approved']);
        BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $this->bug->reporter_user_id,
            'body' => '補充：這次是在另一個日期。', 'is_internal_note' => false, 'created_at' => now()]);
        self::assertSame('failed', $this->service->runApprovedLocally($id)['status']);
        self::assertSame(0, BugReportComment::where('bug_report_id', $this->bug->id)->where('author_user_id', $this->admin)->count());
        self::assertSame('in_progress', $this->bug->fresh()->status);
    }

    public function test_a_duplicate_body_cannot_be_posted_by_a_fresh_request(): void
    {
        $params = $this->params(); $id = $this->draft($params);
        $this->policy->approvePending($this->service); $this->service->runApprovedLocally($id);
        $next = $this->draft($this->params(['request_id' => 'followup-two']), 'followup-two');
        self::assertContains('reply_already_posted', $this->dryPlan($next)['errors']);
        self::assertSame(2, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public function test_http_requester_can_only_draft_and_dry_run_in_its_existing_campus_scope(): void
    {
        $this->httpRequester($this->params());
    }

    public function test_http_first_answer_rejects_other_campuses_and_machine_approval(): void
    {
        $this->httpRequester($this->firstReply());
    }

    private function httpRequester(array $parameters): void
    {
        $path = '/api/v1/pop/machine/operations/'.self::OP.'/draft';
        $draft = $this->withHeader('X-POP-MACHINE-KEY', $this->key)->postJson($path,
            ['idempotency_key' => 'http-followup', 'parameters' => $parameters])->assertCreated()->json('data');
        $this->withHeader('X-POP-MACHINE-KEY', $this->key)->postJson('/api/v1/pop/machine/operations/requests/'.$draft['id'].'/dry-run')
            ->assertOk()->assertJsonPath('data.result', 'succeeded');
        $other = (int) Campus::factory()->create()->id;
        $this->withHeader('X-POP-MACHINE-KEY', $this->key)->postJson($path,
            ['idempotency_key' => 'http-foreign', 'parameters' => array_replace($parameters, ['campus_id' => $other])])->assertForbidden();
        $this->withHeader('X-POP-MACHINE-KEY', $this->key)->postJson('/api/v1/pop/operations/requests/'.$draft['id'].'/approvals',
            ['phrase' => 'not-an-approval'])->assertUnauthorized();
        self::assertSame(0, DB::table('pop_approval_events')->count());
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
    }

    public function test_policy_kill_switch_after_approval_prevents_a_reply(): void
    {
        $id = $this->draft($this->params()); $this->policy->approvePending($this->service);
        config(['pop_inapp.standing_policy_enabled' => false]);
        try { $this->service->runApprovedLocally($id); $this->fail('The native policy kill switch must prevent execution.'); }
        catch (\RuntimeException $e) { self::assertSame('inapp_standing_policy_kill_switch', $e->getMessage()); }
        self::assertSame('cancelled', DB::table('pop_operation_requests')->where('id', $id)->value('status'));
        self::assertTrue(DB::table('pop_approval_events')->where('operation_id', $id)->where('event_type', 'policy_revoked')->exists());
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        self::assertSame('in_progress', $this->bug->fresh()->status);
    }

    public function test_followup_cannot_carry_a_status_or_reporter_acceptance_action(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->service->createDraft(self::OP, $this->params(['reporter_verify' => true, 'status' => 'resolved']),
            'forbidden-status', $this->actor, 'pop_machine', [$this->campus]);
    }

    public static function untrustedIssues(): array { return [['outsider'], ['other_report'], ['closed'], ['pull_request']]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('untrustedIssues')]
    public function test_untrusted_issue_never_authorizes_this_followup(string $case): void
    {
        if ($case === 'outsider') $this->remoteIssue['user']['login'] = 'untrusted-synthetic-author';
        if ($case === 'other_report') $this->remoteIssue['body'] = 'SourceRef: alltrue:bug_report:'.($this->bug->id + 100);
        if ($case === 'closed') { $this->remoteIssue['state'] = 'closed'; $this->remoteIssue['state_reason'] = 'completed'; }
        if ($case === 'pull_request') $this->remoteIssue['pull_request'] = ['url' => 'synthetic-not-an-issue'];
        $before = $this->bug->fresh()->getAttributes(); $id = $this->draft($this->params());
        self::assertContains('issue_source_ref_untrusted', $this->dryPlan($id)['errors']);
        self::assertSame([], $this->policy->approvePending($this->service)['approved']);
        self::assertSame(0, DB::table('pop_approval_events')->where('operation_id', $id)->where('event_type', 'approved')->count());
        self::assertSame($before, $this->bug->fresh()->getAttributes());
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        self::assertSame(0, BugReportStatusLog::where('bug_report_id', $this->bug->id)->count());
    }

    public static function refusals(): array
    {
        return [['stale', 'writeback_proof_stale'], ['phone', 'tw_mobile'],
            ['status', 'status_mismatch'], ['closed', 'status_not_open'], ['campus', 'report_outside_campus']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_untrusted_context_and_unsafe_replies_remain_refused(string $case, string $error): void
    {
        $params = $this->params();
        if ($case === 'stale') { Carbon::setTestNow(now()->addMinutes(16)); }
        if ($case === 'phone') $params['public_reply'] .= ' 0912345678';
        if ($case === 'status') $params['expected_status'] = 'triaged';
        if ($case === 'closed') { $this->bug->forceFill(['status' => 'closed'])->save(); $params = $this->params(); }
        if ($case === 'campus') $this->bug->forceFill(['CampusID' => Campus::factory()->create()->id])->save();
        $id = $this->draft($params);
        self::assertContains($error, $this->dryPlan($id)['errors']);
        self::assertSame(0, BugReportComment::where('bug_report_id', $this->bug->id)->where('author_user_id', $this->admin)->count());
    }

    public function test_self_filed_support_has_exact_origin_real_author_and_unread_without_acceptance(): void
    {
        [$id, $reply] = $this->selfFiledReply();
        self::assertSame([$reply->id => true], InappSupportCommentOrigin::ids($this->bug, [$reply]));
        $detail = BugReportService::getDetail((int) $this->bug->id);
        $public = collect($detail['comments'])->firstWhere('id', $reply->id);
        self::assertSame($this->admin, $public['author_user_id']);
        self::assertSame('support', $public['origin']);
        self::assertSame('in_progress', $this->bug->fresh()->status);
        self::assertSame(0, BugReportStatusLog::where('bug_report_id', $this->bug->id)->count());
        self::assertSame(1, BugReportService::unreadBadgeCount($this->admin, 'director', [$this->campus]));
        self::assertSame(0, BugReportService::unreadBadgeCount($this->admin, 'director', [(int) Campus::factory()->create()->id]));
        self::assertSame(0, BugReportService::unreadBadgeCount($this->admin, 'director', []));
        self::assertSame(1, BugReportService::unreadBadgeCount($this->admin, 'super_admin', []));
        BugReportService::markBugRead($this->admin, (int) $this->bug->id);
        self::assertSame(0, BugReportService::unreadBadgeCount($this->admin, 'director', [$this->campus]));
        $reply->is_internal_note = true; $reply->save();
        self::assertNull(collect(BugReportService::getDetail((int) $this->bug->id)['comments'])->firstWhere('id', $reply->id));
        self::assertSame('support', collect(BugReportService::getDetail((int) $this->bug->id, true)['comments'])->firstWhere('id', $reply->id)['origin']);
        self::assertSame('succeeded', DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'execute')->value('result'));
    }

    public function test_native_support_origin_survives_resolution_but_a_copied_human_reply_blocks_timeout(): void
    {
        Carbon::setTestNow(now()->addMinute());
        [, $reply] = $this->selfFiledReply(['public_reply' => '請再試一次並確認畫面，若仍不符請補充。追蹤：https://github.com/'.config('pop_inapp.github_repo').'/issues/500']);
        self::assertTrue(BugReportService::changeStatus((int) $this->bug->id, $this->admin, 'resolved', 'synthetic verified release',
            ['production_revision' => str_repeat('d', 40), 'deploy_run_id' => '123'])['ok']);
        Carbon::setTestNow(now()->addDays(15));
        self::assertContains($this->bug->id, array_column(BugReportService::listEligibleForReporterTimeout(14), 'bug_id'));
        BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $this->admin,
            'body' => $reply->body, 'is_internal_note' => false, 'created_at' => now()]);
        self::assertNotContains($this->bug->id, array_column(BugReportService::listEligibleForReporterTimeout(14), 'bug_id'));
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout((int) $this->bug->id, $this->admin, false, 14)['code']);
    }

    public function test_copying_support_wording_is_a_real_reporter_reply_and_invalidates_source_proof(): void
    {
        [, $reply] = $this->selfFiledReply();
        $proof = BugReportWritebackEvidence::capture($this->bug->fresh());
        $copy = BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $this->admin,
            'body' => $reply->body, 'is_internal_note' => false, 'created_at' => now()->addSecond()]);
        self::assertSame([$reply->id => true], InappSupportCommentOrigin::ids($this->bug, [$reply, $copy]));
        self::assertFalse(DB::transaction(fn () => BugReportWritebackEvidence::verify($this->bug->fresh(), $proof['captured_at'], $proof['proof'])));
        self::assertSame('reporter', collect(BugReportService::getDetail((int) $this->bug->id)['comments'])->firstWhere('id', $copy->id)['origin']);
    }

    public function test_origin_refuses_mutated_receipt_or_request_and_never_uses_reply_wording(): void
    {
        [$id, $reply] = $this->selfFiledReply();
        $records = DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'execute');
        $payload = (string) $records->value('payload'); $original = json_decode($payload, true);
        foreach (['ok' => false, 'operation_id' => 'other', 'execution_id' => 'other', 'strategy' => 'other',
            'bug_id' => $this->bug->id + 1, 'comment_id' => $reply->id + 1, 'author_id' => $this->admin + 1,
            'reply_sha256' => str_repeat('0', 64), 'status' => 'resolved'] as $key => $bad) {
            $records->update(['payload' => json_encode(array_replace($original, [$key => $bad]))]);
            self::assertSame([], InappSupportCommentOrigin::ids($this->bug, [$reply]), $key);
        }
        $records->update(['payload' => $payload, 'result' => 'failed']);
        self::assertSame([], InappSupportCommentOrigin::ids($this->bug, [$reply]));
        $records->update(['result' => 'succeeded']);
        $reply->body .= ' changed';
        self::assertSame([], InappSupportCommentOrigin::ids($this->bug, [$reply]));
        $reply->refresh();
        $reply->is_internal_note = true;
        self::assertSame([$reply->id => true], InappSupportCommentOrigin::ids($this->bug, [$reply])); // visibility never changes historical authorship
        $reply->refresh();
        $requests = DB::table('pop_operation_requests')->where('id', $id);
        $request = (array) $requests->first();
        foreach (['operation_id' => 'inapp-report-progress-reply', 'strategy_id' => 'other',
            'parameters_hash' => str_repeat('0', 64)] as $key => $bad) {
            $requests->update([$key => $bad]);
            self::assertSame([], InappSupportCommentOrigin::ids($this->bug, [$reply]), $key);
            $requests->update([$key => $request[$key]]);
        }
        $parameters = json_decode($request['parameters'], true);
        foreach (['public_reply' => $parameters['public_reply'].' changed', 'campus_id' => (string) $this->campus,
            'bug_id' => (string) $this->bug->id] as $key => $bad) {
            $changed = array_replace($parameters, [$key => $bad]);
            $requests->update(['parameters' => json_encode($changed), 'parameters_hash' => hash('sha256', json_encode(PopOperationService::canonicalParameters($changed)))]);
            self::assertSame([], InappSupportCommentOrigin::ids($this->bug, [$reply]), 'parameter '.$key);
        }
        $requests->update(['parameters' => $request['parameters'], 'parameters_hash' => $request['parameters_hash']]);
        $duplicateRequest = $request;
        $duplicateRequest['id'] = (string) \Illuminate\Support\Str::uuid();
        $duplicateRequest['idempotency_key'] = 'synthetic-ambiguous-origin';
        $requests->insert($duplicateRequest);
        $duplicate = (array) $records->first();
        $duplicate['id'] = $duplicate['execution_id'] = (string) \Illuminate\Support\Str::uuid();
        $duplicate['operation_id'] = $duplicateRequest['id'];
        $duplicate['idempotency_key'] = $duplicate['attempt_key'] = 'synthetic-ambiguous-origin:execute';
        $duplicate['payload'] = json_encode(array_replace($original, ['operation_id' => $duplicateRequest['id'], 'execution_id' => $duplicate['execution_id']]));
        DB::table('pop_execution_records')->insert($duplicate);
        self::assertSame([], InappSupportCommentOrigin::ids($this->bug, [$reply]));
        DB::table('pop_execution_records')->where('id', $duplicate['id'])->delete();
        $records->delete();
        self::assertSame([], InappSupportCommentOrigin::ids($this->bug, [$reply]));
    }

    public function test_many_copied_comments_do_not_gain_origin_or_cause_a_provenance_query_per_comment(): void
    {
        [, $reply] = $this->selfFiledReply();
        BugReportComment::insert(array_fill(0, 100, ['bug_report_id' => $this->bug->id, 'author_user_id' => $this->admin,
            'body' => $reply->body, 'is_internal_note' => false, 'created_at' => now()]));
        $comments = BugReportComment::where('bug_report_id', $this->bug->id)->get();
        DB::flushQueryLog(); DB::enableQueryLog();
        try {
            self::assertSame([$reply->id => true], InappSupportCommentOrigin::ids($this->bug, $comments));
            self::assertLessThanOrEqual(3, count(DB::getQueryLog()));
        } finally { DB::disableQueryLog(); DB::flushQueryLog(); }
    }

    public static function receiptFailures(): array
    {
        return [[false], [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('receiptFailures')]
    public function test_execute_receipt_failure_rolls_back_the_support_comment_with_its_native_transaction(bool $timeout): void
    {
        $id = $this->draft($this->params()); $this->policy->approvePending($this->service);
        $injected = false;
        DB::connection()->beforeExecuting(function ($query, $bindings) use (&$injected, $timeout): void {
            if (!$injected && str_starts_with(strtolower($query), 'insert') && str_contains($query, '`pop_execution_records`') && in_array('execute', $bindings, true)) {
                $injected = true;
                if ($timeout) throw new \Illuminate\Database\QueryException('mysql', $query, [],
                    new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
                throw new \RuntimeException('synthetic execute receipt persistence failure');
            }
        });
        $run = $this->service->runApprovedLocally($id);
        self::assertTrue($injected);
        self::assertSame('failed', $run['status']);
        self::assertSame(1, BugReportComment::where('bug_report_id', $this->bug->id)->count());
        self::assertSame(0, BugReportComment::where('bug_report_id', $this->bug->id)->where('author_user_id', $this->admin)->count());
        self::assertSame('in_progress', $this->bug->fresh()->status);
    }

    /** #6913: head office approves the waiting request from the report itself. */
    private function pendingCase(?int $viewer = null): \Illuminate\Testing\TestResponse
    {
        $this->app->instance(PopOperationService::class, $this->service);
        $raw = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $viewer ?? $this->admin, 'token' => $raw, 'expires_at' => now()->addYear()]);

        return $this->withToken($raw)->getJson('/api/v1/pop/operations/inapp-logged-reviews/'.$this->bug->id);
    }

    /** The report inbox as one account sees it (#6933). */
    private function inbox(string $query = '', ?int $viewer = null): \Illuminate\Testing\TestResponse
    {
        $this->app->instance(PopOperationService::class, $this->service);
        $raw = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $viewer ?? $this->admin, 'token' => $raw, 'expires_at' => now()->addYear()]);

        return $this->withToken($raw)->getJson('/api/v1/bugs?branch_id='.$this->campus.'&'.$query);
    }

    public function test_the_inbox_lists_a_waiting_reply_for_its_approver_only_while_it_can_be_approved(): void
    {
        $idle = BugReport::create(['CampusID' => $this->campus, 'reporter_user_id' => $this->bug->reporter_user_id,
            'title' => 'synthetic idle report', 'description' => 'synthetic', 'status' => 'in_progress', 'severity' => 'low']);
        $waiting = fn (\Illuminate\Testing\TestResponse $list): array => array_column($list->json('data'), 'awaiting_approval', 'id');
        $none = $this->inbox()->assertOk()->assertJsonPath('awaiting_approval_count', 0);
        self::assertEquals([(int) $this->bug->id => false, (int) $idle->id => false], $waiting($none));

        $id = $this->draft($this->reissueParams());
        $drafted = now();
        $all = $this->inbox('status=resolved,in_progress')->assertOk()->assertJsonPath('awaiting_approval_count', 1)->assertJsonPath('total', 2);
        self::assertEquals([(int) $this->bug->id => true, (int) $idle->id => false], $waiting($all));
        $this->inbox('status=awaiting_approval')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', (int) $this->bug->id)
            ->assertJsonPath('data.0.awaiting_approval', true)->assertJsonPath('awaiting_approval_count', 1);

        // Another head-office account cannot approve this reply, and a campus account is never asked.
        $this->inbox('status=awaiting_approval', $this->staff('S'))->assertOk()->assertJsonPath('total', 0)->assertJsonPath('awaiting_approval_count', 0);
        $campus = $this->inbox('status=awaiting_approval', $this->staff('D'))->assertOk()->json();
        self::assertArrayNotHasKey('awaiting_approval_count', $campus);
        self::assertSame([], array_filter(array_column($campus['data'], 'awaiting_approval')));

        Carbon::setTestNow($drafted->copy()->addMinutes(13));
        $this->inbox('status=awaiting_approval')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('awaiting_approval_count', 0);
        Carbon::setTestNow($drafted->copy()->addMinute());
        $this->inbox('status=awaiting_approval')->assertOk()->assertJsonPath('total', 1);
        $this->postJson('/api/v1/pop/operations/requests/'.$id.'/approvals',
            ['approval_reference' => 'founder-go-case-test', 'commit_sha' => str_repeat('d', 40)])->assertOk();
        $this->inbox('status=awaiting_approval')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('awaiting_approval_count', 0);
    }

    private function staff(string $type): int
    {
        $id = (int) User::create(['LoginName' => 'case-'.uniqid(), 'Name' => 'Synthetic staff', 'PSW' => 'test-only', 'type' => $type, 'phone' => '0900000002'])->id;
        \App\Models\UserCampus::create(['CampusID' => $this->campus, 'UserID' => $id, 'Admin' => $type === 'D' ? 1 : 0, 'Approved' => 1]);

        return $id;
    }

    public function test_head_office_reads_and_approves_the_waiting_reissue_from_the_report(): void
    {
        $input = $this->reissueParams();
        $id = $this->draft($input);
        $before = [$this->bug->fresh()->getAttributes(), DB::table('pop_operation_requests')->get()->toArray(), $this->bug->comments()->count()];
        $case = $this->pendingCase()->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');
        self::assertSame(['kind' => 'public_reply', 'state' => 'ready', 'request_id' => $id, 'commit_sha' => str_repeat('d', 40),
            'reissue' => true, 'public_reply' => $input['public_reply'], 'approve_before' => now()->addMinutes(13)->toIso8601String()], $case);
        self::assertEquals($before, [$this->bug->fresh()->getAttributes(), DB::table('pop_operation_requests')->get()->toArray(), $this->bug->comments()->count()]);
        self::assertSame(0, DB::table('pop_approval_events')->where('event_type', 'approved')->count());

        $this->postJson('/api/v1/pop/operations/requests/'.$id.'/approvals',
            ['approval_reference' => 'founder-go-case-test', 'commit_sha' => $case['commit_sha']])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->pendingCase()->assertOk()->assertJsonPath('data', null);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        $this->pendingCase()->assertOk()->assertJsonPath('data', null);
    }

    public function test_an_expiring_or_changed_reissue_offers_nothing_to_approve(): void
    {
        $this->draft($this->reissueParams());
        $drafted = now();
        Carbon::setTestNow($drafted->copy()->addMinutes(13)->subSecond());
        $this->pendingCase()->assertJsonPath('data.state', 'ready');
        Carbon::setTestNow($drafted->copy()->addMinutes(13));
        $this->pendingCase()->assertOk()->assertExactJson(['data' => ['kind' => 'public_reply', 'state' => 'stale']]);
        Carbon::setTestNow($drafted->copy()->addMinute());
        BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $this->bug->reporter_user_id,
            'body' => '問題還在', 'is_internal_note' => false, 'created_at' => now()]);
        $this->pendingCase()->assertOk()->assertExactJson(['data' => ['kind' => 'public_reply', 'state' => 'stale']]);
    }

    public function test_an_older_catalog_or_another_campus_is_never_offered(): void
    {
        $id = $this->draft($this->reissueParams());
        DB::table('pop_operation_requests')->where('id', $id)->decrement('catalog_version');
        $this->pendingCase()->assertExactJson(['data' => ['kind' => 'public_reply', 'state' => 'stale']]);
        DB::table('pop_operation_requests')->where('id', $id)->increment('catalog_version');
        $this->pendingCase()->assertJsonPath('data.state', 'ready');
        $this->bug->forceFill(['CampusID' => (int) Campus::factory()->create()->id])->save();
        $this->pendingCase()->assertOk()->assertJsonPath('data', null);
    }

    public function test_only_the_issuing_head_office_account_can_approve_and_other_roles_read_nothing(): void
    {
        $this->draft($this->reissueParams());
        $this->pendingCase($this->staff('S'))->assertOk()->assertExactJson(['data' => ['kind' => 'public_reply', 'state' => 'other_approver']]);
        foreach (['D', 'T'] as $type) {
            $this->pendingCase($this->staff($type))->assertForbidden()->assertJsonMissingPath('data');
        }
    }

    public function test_the_newest_reissue_replaces_an_expired_one_and_the_old_endpoint_stays_silent(): void
    {
        $input = $this->reissueParams();
        $this->draft($input);
        Carbon::setTestNow(now()->addMinutes(20));
        $second = $this->draft($this->params(['expected_status' => 'resolved', 'public_reply' => $input['public_reply'], 'request_id' => 'followup-two']), 'followup-two');
        $this->pendingCase()->assertJsonPath('data.request_id', $second)->assertJsonPath('data.state', 'ready');
        $this->getJson('/api/v1/pop/operations/inapp-decline-reviews/'.$this->bug->id)->assertOk()->assertJsonPath('data', null);
    }

    public function test_a_reply_the_standing_rule_can_send_shows_no_expired_notice(): void
    {
        $id = $this->draft($this->params());
        $this->pendingCase()->assertJsonPath('data.request_id', $id)->assertJsonPath('data.reissue', false);
        Carbon::setTestNow(now()->addMinutes(20));
        $this->pendingCase()->assertOk()->assertJsonPath('data', null);
    }

    private function selfFiledReply(array $extra = []): array
    {
        $this->bug->forceFill(['reporter_user_id' => $this->admin])->save();
        BugReportComment::where('bug_report_id', $this->bug->id)->update(['author_user_id' => $this->admin]);
        $id = $this->draft($this->params($extra));
        self::assertSame([$id], $this->policy->approvePending($this->service)['approved']);
        self::assertSame('succeeded', $this->service->runApprovedLocally($id)['status']);
        return [$id, BugReportComment::where('bug_report_id', $this->bug->id)->orderByDesc('id')->firstOrFail()];
    }

    private function params(array $extra = []): array
    {
        $url = 'https://github.com/'.config('pop_inapp.github_repo').'/issues/500';
        return array_replace(['bug_id' => (int) $this->bug->id, 'campus_id' => $this->campus, 'expected_status' => 'in_progress',
            'github_issue_url' => $url, 'public_reply' => '目前還沒確認修好。我們查到課堂已保存；請補充看不到的日期及所在頁面，會繼續比對。追蹤：'.$url,
            'request_id' => 'followup-one', 'writeback_proof' => BugReportWritebackEvidence::capture($this->bug->fresh())], $extra);
    }

    private function draft(array $params, string $key = 'followup-once'): string
    {
        $r = $this->service->createDraft(self::OP, $params, $key, $this->actor, 'pop_machine', [$this->campus]);
        $id = (string) $r['id']; $this->service->runDryRun($id, $this->actor, null, 'pop_machine', [$this->campus]); return $id;
    }

    private function dryPlan(string $id): array
    {
        return json_decode(DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'dry-run')->value('payload'), true)['plan'];
    }
}
