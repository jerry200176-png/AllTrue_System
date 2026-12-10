<?php

namespace App\Operations\Strategies;

use App\Operations\Inapp\InappSafetyHold;
use App\Models\BugReport;
use App\Models\BugReportComment;
use App\Models\BugReportEvidence;
use App\Models\BugReportStatusLog;
use App\Operations\Inapp\InappReportReplyGuard;
use App\Operations\Inapp\InappReportResolveEvidence;
use App\Operations\Inapp\InappReopenedSuggestion;
use App\Operations\Inapp\InappStandingPolicy;
use App\Operations\Inapp\InappSupportCommentOrigin;
use App\Services\BugReportService;
use App\Services\BugReportWritebackEvidence;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * ADR-POP-015 (b): resolve one triaged/in_progress report once its fix is verified in production. Every evidence check is a
 * hard plan error, so a super_admin fallback approval cannot skip one either. execute() rechecks report, review proof and
 * deployed SHA under the row lock, then posts the reply and walks triaged→in_progress→resolved in one transaction.
 * Founder 2026-11-15 adds a separate logged suggestion/UX branch: same deployment proof, exact close-cycle deduplication,
 * existing notifyLoggedSuggestionShipped service, closed status retained and no reporter acceptance claim.
 */
final class InappReportResolveAfterDeployStrategy
{
    public const OPERATION = 'inapp-report-resolve-after-deploy';
    private const FROM = ['triaged', 'in_progress'];

    public function __construct(private readonly InappReportResolveEvidence $evidence) {}

    public function plan(array $p, array $context = []): array
    {
        $repo = preg_quote((string) config('pop_inapp.github_repo'), '/');
        $errors = [];
        foreach (['bug_id', 'campus_id'] as $key) if (!is_int($p[$key] ?? null) || $p[$key] <= 0) $errors[] = $key . '_invalid';
        foreach (['request_id' => '/^[a-z0-9][a-z0-9-]{2,63}$/', 'fix_commit_sha' => '/^[0-9a-f]{40}$/', 'deploy_run_id' => '/^[1-9][0-9]{0,19}$/',
            'smoke_result_ref' => '/^(?:run:|https:\/\/github\.com\/' . $repo . '\/actions\/runs\/)[1-9][0-9]{0,19}(?:\/job\/[1-9][0-9]{0,19})?$/'] as $key => $pattern) {
            if (!is_string($p[$key] ?? null) || preg_match($pattern, $p[$key]) !== 1) $errors[] = $key . '_invalid';
        }
        $url = $p['github_issue_url'] ?? null;
        $issue = is_string($url) && preg_match('/^https:\/\/github\.com\/' . $repo . '\/issues\/([1-9][0-9]{0,9})$/', $url, $m) === 1 ? (int) $m[1] : null;
        if ($issue === null) $errors[] = 'github_issue_url_invalid';
        if (!is_string($p['public_reply'] ?? null)) $errors[] = 'public_reply_invalid';
        $proof = $p['writeback_proof'] ?? null;
        // Key order is not significant (a JSON column may store {proof, captured_at}); exactly these two string fields are.
        if (!is_array($proof) || count($proof) !== 2 || !is_string($proof['captured_at'] ?? null) || !is_string($proof['proof'] ?? null)) $errors[] = 'writeback_proof_invalid';
        if ($errors !== []) return $this->result($errors, $p);
        [$bugId, $fix, $run] = [$p['bug_id'], $p['fix_commit_sha'], $p['deploy_run_id']];
        preg_match('/(?:^run:|\/runs\/)([1-9][0-9]{0,19})(?:\/job\/([1-9][0-9]{0,19}))?/', $p['smoke_result_ref'], $smoke);

        $bug = BugReport::query()->whereKey($bugId)->first();
        if (!$bug) return $this->result(['report_missing'], $p);
        $status = (string) $bug->getRawOriginal('status');
        $logged = $status === 'closed' ? $this->loggedClose($bugId, $url) : null;
        $answered = $status === 'triaged' ? $this->answeredSuggestion($bug, $url, $p['public_reply']) : null;
        if ((int) $bug->getAttribute('CampusID') !== $p['campus_id']) $errors[] = 'report_outside_campus';
        if (!in_array($status, self::FROM, true) && $logged === null) $errors[] = 'status_not_resolvable';
        if ($logged !== null) {
            array_push($errors, ...$this->loggedBlockers($bug, $logged, InappStandingPolicy::plannedAttributionUserId($context), $url));
        } elseif ($answered === null && !$this->resolvesLikeBug($bugId)) {
            $errors[] = 'non_bug_requires_review';
        }
        array_push($errors, ...InappReportReplyGuard::violations($p['public_reply'], $url, $logged === null && $answered === null));
        // Automation never resolves a report the safety screen flags (its text or the reporter's own comments); a person handles it
        // in the app. A comment that arrives after this plan makes the write-back proof stale, which execute() re-checks under the lock.
        if (InappSafetyHold::held($bug)) $errors[] = 'safety_review_required';
        if ($errors !== []) return $this->result($errors, $p, $status, null, null, $logged, $answered);

        // Remote evidence before the proof check, so no report row is locked while waiting on the network.
        if (!$this->evidence->issueOwnsReport($issue, $bugId, completed: $answered !== null)) $errors[] = 'issue_source_ref_untrusted';
        $deploy = $this->evidence->successfulDeploy($run);
        $head = $deploy['head'] ?? null;
        $manifest = $this->evidence->manifest();
        if ($deploy === null) $errors[] = 'deploy_run_not_successful';
        elseif ($manifest['shas'] === []) $errors[] = 'deployment_manifest_unreadable';
        elseif (!in_array($head, $manifest['shas'], true)) $errors[] = 'deploy_run_not_in_production';
        elseif (!$this->evidence->isAncestor($fix, $head)) $errors[] = 'fix_not_in_deployed_revision';
        if (!$this->evidence->fixLinkedTo($fix, $issue, $bugId)) $errors[] = 'fix_not_linked_to_issue';
        if ($deploy !== null && !$this->evidence->smokePassedAfter($smoke[1], $smoke[2] ?? null, $deploy['completed_at'])) $errors[] = 'smoke_not_passed_after_deploy';
        if (!$this->evidence->healthOk()) $errors[] = 'health_not_ok';
        // The review proof binds the report, comments, attachments, status logs and evidence as they were read.
        if ($errors === [] && !DB::transaction(fn (): bool => BugReportWritebackEvidence::verify($bug, $proof['captured_at'], $proof['proof']))) {
            $errors[] = 'writeback_proof_stale';
        }

        return $this->result($errors, $p, $status, $head, $manifest, $logged, $answered);
    }

    public function execute(array $plan, array $context): array
    {
        if (!($plan['ok'] ?? false)) throw new RuntimeException('inapp_resolve_plan_not_ready');
        $request = DB::table('pop_operation_requests')->where('id', (string) $context['operation_id'])->first();
        $p = json_decode((string) $request?->parameters, true, 512, JSON_THROW_ON_ERROR);
        $bugId = (int) $p['bug_id'];
        $commentId = null;
        $reclosedId = null;
        try {
            $actor = InappStandingPolicy::attributionUserId($request);
            $from = DB::transaction(function () use ($p, $plan, $bugId, $actor, $context, &$commentId, &$reclosedId): string {
                $bug = BugReport::query()->whereKey($bugId)->lockForUpdate()->first();
                InappStandingPolicy::assertKillSwitchesOpen((string) $context['operation_id']);
                if (!$bug || (int) $bug->getAttribute('CampusID') !== (int) $p['campus_id']) throw new RuntimeException('inapp_resolve_report_outside_campus');
                $from = (string) $bug->getRawOriginal('status');
                $logged = $from === 'closed' ? $this->loggedClose($bugId, $p['github_issue_url']) : null;
                if ($from !== ($plan['from_status'] ?? null) || $logged !== ($plan['logged_close'] ?? null)
                    || (!in_array($from, self::FROM, true) && $logged === null)) throw new RuntimeException('inapp_resolve_status_changed');
                if (!BugReportWritebackEvidence::verify($bug, (string) $p['writeback_proof']['captured_at'], (string) $p['writeback_proof']['proof'])) {
                    throw new RuntimeException('inapp_resolve_writeback_proof_stale');
                }
                if (!in_array($plan['deployed_sha'] ?? null, $this->evidence->deployedShas(), true)) throw new RuntimeException('inapp_resolve_deployment_changed');
                if (($plan['answered_suggestion'] ?? null) !== null) {
                    $answered = $this->answeredSuggestion($bug, $p['github_issue_url'], $p['public_reply']);
                    if ($answered !== $plan['answered_suggestion']) throw new RuntimeException('inapp_resolve_answered_cycle_changed');
                    $reclosedId = $this->recloseAnsweredSuggestion($bugId, $actor, $answered, $plan, $p, (string) $context['operation_id']);

                    return $from;
                }
                if ($logged !== null) {
                    $errors = $this->loggedBlockers($bug, $logged, $actor, $p['github_issue_url']);
                    if ($errors !== []) throw new RuntimeException('inapp_resolve_' . $errors[0]);
                    $result = BugReportService::notifyLoggedSuggestionShipped($bugId, $actor, $p['github_issue_url'], $plan['deployed_sha'], $p['deploy_run_id'], $p['public_reply']);
                    if ($result['ok'] !== true || ($result['action'] ?? null) !== 'notified') throw new RuntimeException('inapp_resolve_logged_ship_rejected');
                    $commentId = BugReportComment::query()->where('bug_report_id', $bugId)->where('is_internal_note', false)->max('id');

                    return $from;
                }
                if (!$this->resolvesLikeBug($bugId)) {
                    throw new RuntimeException('inapp_resolve_non_bug_requires_review');
                }
                $note = 'pop ' . self::OPERATION . ' ' . $context['operation_id'];
                if ($from === 'triaged') $this->step(BugReportService::changeStatus($bugId, $actor, 'in_progress', $note));
                // Posted unconditionally: the resolve check reads the latest public reply, so an older copy never counts.
                $commentId = BugReportService::addComment($bugId, $actor, (string) $p['public_reply'], false)->id;
                $this->step(BugReportService::changeStatus($bugId, $actor, 'resolved', $note, [
                    'production_revision' => $plan['deployed_sha'],
                    'deploy_run_id' => (string) $p['deploy_run_id'],
                    'require_both_outcomes_reply' => true,
                ]));

                return $from;
            });
        } catch (RuntimeException $e) {
            // The close and receipt share POP's outer transaction, which must roll back on any failed write.
            if (($plan['answered_suggestion'] ?? null) !== null) throw $e;
            $code = $e->getMessage();

            return ['ok' => false, 'errors' => [str_starts_with($code, 'inapp_') ? $code : 'inapp_resolve_failed'], 'bug_id' => $bugId];
        }

        $replyResult = $reclosedId === null ? ['comment_id' => (int) $commentId] : [
            'reused_comment_id' => $plan['answered_suggestion']['reply_id'], 'reclosed_id' => $reclosedId,
            'reopened_status_log_id' => $plan['answered_suggestion']['reopen_id'],
        ];
        return $replyResult + ['ok' => true, 'bug_id' => $bugId, 'from_status' => $from,
            'status' => $plan['logged_close'] === null && $reclosedId === null ? 'resolved' : 'closed',
            'author_id' => $actor, 'production_revision' => $plan['deployed_sha'],
            'logged_close' => $plan['logged_close'], 'issue_url' => (string) $p['github_issue_url'],
            'reply_sha256' => hash('sha256', (string) $p['public_reply']),
            'deploy_run_id' => (string) $p['deploy_run_id'], 'smoke_result_ref' => (string) $p['smoke_result_ref']];
    }

    public function verify(array $plan, array $result): array
    {
        if (isset($result['reclosed_id'])) {
            $ok = $this->verifyAnsweredSuggestion($result);

            return ['ok' => $ok, 'errors' => $ok ? [] : ['answered_suggestion_not_verified'], 'checks' => ['logged_closed', 'production_evidence', 'reused_reply']];
        }
        // POP re-plans after execute: the fresh plan correctly refuses a duplicate notice.
        // Verify the immutable execution receipt, not that now-ineligible plan's empty deploy fields.
        if (($result['logged_close'] ?? null) !== null) {
            $bugId = (int) ($result['bug_id'] ?? 0);
            $p = $result['logged_close'];
            if (!is_array($p) || !is_int($p['id'] ?? null) || $p['id'] <= 0
                || !in_array($p['kind'] ?? null, InappStandingPolicy::LOGGED_DISPOSITIONS, true)
                || !is_string($result['issue_url'] ?? null) || !is_string($result['production_revision'] ?? null)) {
                return ['ok' => false, 'errors' => ['logged_ship_receipt_invalid']];
            }
            $reply = BugReportComment::query()->whereKey((int) ($result['comment_id'] ?? 0))->where('bug_report_id', $bugId)
                ->where('is_internal_note', false)->where('author_user_id', (int) ($result['author_id'] ?? 0))->first();
            $evidence = BugReportEvidence::query()->where('bug_report_id', $bugId)->where('source_ref', 'logged_ship:' . $p['id'] . ':' . $result['production_revision'])
                ->where('evidence_type', BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION)->where('verified_by', (int) ($result['author_id'] ?? 0))
                ->where('production_revision', $result['production_revision'])->where('deploy_run_id', $result['deploy_run_id'] ?? null)->exists();
            $ok = ($result['ok'] ?? false) === true && BugReport::query()->whereKey($bugId)->value('status') === 'closed'
                && $this->loggedClose($bugId, $result['issue_url']) === $p && $evidence
                && $reply !== null && hash('sha256', (string) $reply->body) === ($result['reply_sha256'] ?? null);

            return ['ok' => $ok, 'errors' => $ok ? [] : ['logged_ship_not_verified'], 'checks' => ['logged_closed', 'production_evidence', 'public_reply']];
        }
        $resolved = ($result['ok'] ?? false) === true
            && BugReport::query()->whereKey((int) ($result['bug_id'] ?? 0))->value('status') === 'resolved';

        return ['ok' => $resolved, 'errors' => $resolved ? [] : ['not_resolved'], 'checks' => ['resolved']];
    }

    public function rollback(array $snapshot, array $context): array
    {
        return ['ok' => false, 'errors' => ['not_reversible']]; // a sent reply stays; a mistaken resolve is reopened by a new status change
    }

    /** @param array{ok?:bool, code?:string} $result */
    private function step(array $result): void
    {
        if (($result['ok'] ?? false) !== true) {
            throw new RuntimeException('inapp_resolve_rejected_' . preg_replace('/[^a-z_]/', '', (string) ($result['code'] ?? 'unknown')));
        }
    }

    /**
     * Any report whose own fix shipped resolves like a bug (both retest outcomes, then reporter confirm or the 14-day
     * timeout), whatever triage first called it: bug, unclassified, suggestion, ux_friction, needs_info, already_solved.
     * The evidence gates (fix PR names the issue, fix in the deployed revision, smoke, health) are what prove a fix exists.
     * An allowlist: `duplicate`/`not_planned` and any future kind stay with a person; so does a report ever closed as logged (that has its own ship branch;
     * a reporter-timeout close after an earlier resolve is not a logged close). In-app 631/634/641 sat in triaged for days.
     */
    /** Kinds whose own shipped fix resolves like a bug (null = deliberately unclassified legacy data). */
    private const SHIPPABLE_KINDS = [null, 'bug', 'suggestion', 'ux_friction', 'needs_info', 'already_solved'];

    private function resolvesLikeBug(int $bugId): bool
    {
        if (!in_array(BugReportService::latestDispositionWithKind($bugId)['kind'] ?? null, self::SHIPPABLE_KINDS, true)) return false;

        return !BugReportStatusLog::query()->where('bug_report_id', $bugId)->where('to_status', 'closed')->pluck('note')
            ->contains(fn ($note): bool => str_contains((string) $note, BugReportService::CLOSED_AS_LOGGED_NOTE));
    }

    /** Only this exact latest close cycle and its issue may use the newly authorized branch. */
    private function loggedClose(int $bugId, string $issueUrl): ?array
    {
        $linked = BugReportService::loggedCloseDisposition($bugId);
        if (!in_array($linked['kind'] ?? null, InappStandingPolicy::LOGGED_DISPOSITIONS, true)
            || ($linked['github_issue_url'] ?? null) !== $issueUrl) return null;
        $id = (int) BugReportStatusLog::query()->where('bug_report_id', $bugId)->where('to_status', 'closed')->max('id');

        return $id > 0 ? ['id' => $id, 'kind' => $linked['kind']] : null;
    }

    /** The exact previous logged phase and verified support reply make this a re-close, not a bug resolution. */
    private function answeredSuggestion(BugReport $bug, string $issueUrl, string $reply): ?array
    {
        $bugId = (int) $bug->getKey();
        $close = $this->loggedClose($bugId, $issueUrl);
        if (!$close || (BugReportService::latestDispositionWithKind($bugId)['kind'] ?? null) !== $close['kind']) return null;
        $cycle = InappReopenedSuggestion::answeredCycle($bug, $close, $issueUrl, $reply);

        return $cycle === null ? null : $cycle + ['previous_close' => $close];
    }

    private function recloseAnsweredSuggestion(int $bugId, int $actor, array $answered, array $plan, array $p, string $operationId): int
    {
        if (!DB::table('pop_approval_events')->where('operation_id', $operationId)->where('event_type', 'approved')
            ->where('approver_role', 'super_admin')->where('approver_id', $actor)->exists()) {
            throw new RuntimeException('inapp_resolve_answered_requires_human_approval');
        }
        $this->step(BugReportService::changeStatus($bugId, $actor, 'closed',
            BugReportService::CLOSED_AS_LOGGED_NOTE . "\n已使用原客服回覆與正式上線紀錄結案。", [
                'disposition' => $answered['previous_close']['kind'], 'github_issue_url' => $p['github_issue_url'],
            ]));
        $closed = $this->loggedClose($bugId, $p['github_issue_url']);
        if ($closed === null || $closed['id'] <= $answered['reopen_id']) throw new RuntimeException('inapp_resolve_answered_close_missing');
        BugReportEvidence::create([
            'bug_report_id' => $bugId, 'evidence_type' => BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION,
            'production_revision' => $plan['deployed_sha'], 'deploy_run_id' => $p['deploy_run_id'],
            'source_ref' => 'logged_ship:' . $closed['id'] . ':' . $plan['deployed_sha'],
            'verified_by' => $actor, 'verified_at' => now(), 'created_at' => now(),
            'metadata' => ['github_issue_url' => $p['github_issue_url'], 'reused_comment_id' => $answered['reply_id'],
                'reopened_status_log_id' => $answered['reopen_id']],
        ]);

        return $closed['id'];
    }

    private function verifyAnsweredSuggestion(array $result): bool
    {
        $bug = BugReport::query()->find($result['bug_id'] ?? null);
        if (($result['ok'] ?? null) !== true || !$bug || $bug->status !== 'closed'
            || ($this->loggedClose((int) $bug->id, $result['issue_url'])['id'] ?? null) !== $result['reclosed_id']) return false;
        $reply = BugReportComment::query()->where('bug_report_id', $bug->id)->where('is_internal_note', false)
            ->whereKey($result['reused_comment_id'])->first();
        $origin = $reply === null ? null : InappSupportCommentOrigin::receipts($bug, [$reply])[$result['reused_comment_id']] ?? null;

        return $reply !== null && hash('sha256', (string) $reply->body) === $result['reply_sha256']
            && ($origin['operation'] ?? null) === InappReportFollowupCommentStrategy::OPERATION
            && ($origin['parameters']['github_issue_url'] ?? null) === $result['issue_url']
            && BugReportEvidence::query()->where('bug_report_id', $bug->id)
                ->where('source_ref', 'logged_ship:' . $result['reclosed_id'] . ':' . $result['production_revision'])
                ->where('evidence_type', BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION)
                ->where('deploy_run_id', $result['deploy_run_id'])->where('production_revision', $result['production_revision'])
                ->where('verified_by', $result['author_id'])
                ->where('metadata->reused_comment_id', $result['reused_comment_id'])
                ->where('metadata->reopened_status_log_id', $result['reopened_status_log_id'])->exists();
    }

    private function loggedBlockers(BugReport $bug, array $logged, ?int $author, string $issueUrl): array
    {
        $errors = InappReportReplyGuard::loggedReportViolations($bug, $author, $logged, $issueUrl);
        $prefix = 'logged_ship:' . $logged['id'] . ':';
        // The underscore is literal namespace text, not SQL LIKE's single-character wildcard.
        if (BugReportEvidence::query()->where('bug_report_id', $bug->getKey())->pluck('source_ref')
            ->contains(static fn ($ref): bool => is_string($ref) && str_starts_with($ref, $prefix))) {
            $errors[] = 'logged_ship_already_notified';
        }

        return $errors;
    }

    /** IDs, public issue references and hashes only: never report or reply text. */
    private function result(array $errors, array $p, ?string $status = null, ?string $deployedSha = null, ?array $manifest = null, ?array $logged = null, ?array $answered = null): array
    {
        $errors = array_values(array_unique($errors));
        $reply = $p['public_reply'] ?? null;

        return ['ok' => $errors === [], 'errors' => $errors, 'bug_id' => is_int($p['bug_id'] ?? null) ? $p['bug_id'] : null,
            'from_status' => $status, 'deployed_sha' => $deployedSha,
            'policy_blockers' => $answered === null ? [] : ['answered_suggestion_requires_human_approval'],
            'answered_suggestion' => $answered,
            'logged_close' => $logged, 'issue_url' => is_string($p['github_issue_url'] ?? null) ? $p['github_issue_url'] : null,
            'reply_sha256' => is_string($reply) ? hash('sha256', $reply) : null,
            // Diagnostic only (public SHAs and a state word, never a path); deliberately outside the digest below.
            'manifest_state' => $manifest['state'] ?? null, 'manifest_shas' => $manifest['shas'] ?? [],
            'manifest_source' => $manifest['source'] ?? null,
            'digest' => hash('sha256', json_encode([self::OPERATION, $p['bug_id'] ?? null, $p['campus_id'] ?? null, $status, $logged, $deployedSha,
                $p['fix_commit_sha'] ?? null, $p['deploy_run_id'] ?? null, $p['smoke_result_ref'] ?? null, $p['github_issue_url'] ?? null,
                is_string($reply) ? hash('sha256', $reply) : null, is_array($p['writeback_proof'] ?? null) ? ($p['writeback_proof']['captured_at'] ?? null) : null,
                $errors, ...($answered === null ? [] : [$answered])], JSON_THROW_ON_ERROR))];
    }
}
