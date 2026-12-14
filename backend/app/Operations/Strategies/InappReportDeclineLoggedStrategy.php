<?php

namespace App\Operations\Strategies;

use App\Models\{BugReport, BugReportComment, User};
use App\Operations\Inapp\{InappReportReplyGuard, InappReportResolveEvidence, InappSafetyHold, InappStandingPolicy};
use App\Services\BugReportService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * #6159: tell the reporter of a logged suggestion/UX report that it will not be built, once its own issue is closed as not
 * planned on GitHub. Re-records the close as not_planned so it leaves "已記錄，還沒做"; status stays closed. A product decision:
 * no standing policy approves it, only a super_admin (catalog founder-go reference).
 */
final class InappReportDeclineLoggedStrategy
{
    public const OPERATION = 'inapp-report-decline-logged';

    public function __construct(private readonly InappReportResolveEvidence $evidence) {}

    public function plan(array $p, array $context = []): array
    {
        $errors = [];
        if (!is_string($p['request_id'] ?? null) || preg_match('/^[a-z0-9][a-z0-9-]{2,63}$/', $p['request_id']) !== 1) $errors[] = 'request_id_invalid';
        $bug = is_int($p['bug_id'] ?? null) ? BugReport::find($p['bug_id']) : null;
        if (!$bug) return $this->result([...$errors, 'report_missing'], $p);
        $issue = $this->issueNumber($p);
        $close = BugReportService::latestLoggedClose((int) $bug->id);
        array_push($errors, ...$this->localErrors($bug, $p, $issue, $close));
        $violations = is_string($p['public_reply'] ?? null) && $issue !== null ? InappReportReplyGuard::violations($p['public_reply'], $p['github_issue_url'], false) : [];
        if (!is_string($p['public_reply'] ?? null) || $violations !== []) $errors[] = 'public_reply_invalid';
        // Remote last and only when everything local passes; any read failure or other state refuses.
        if ($errors === [] && !$this->evidence->issueClosedNotPlanned($issue)) $errors[] = 'issue_not_closed_not_planned';

        return $this->result($errors, $p, $violations, $close['id'] ?? null);
    }

    /** A new close can refer to the same issue. Only the close seen by the dry-run is eligible. */
    public function matchesReview(BugReport $bug, array $parameters, array $review): bool
    {
        if (($review['ok'] ?? false) !== true || !is_int($review['close_id'] ?? null)
            || ($parameters['bug_id'] ?? null) !== (int) $bug->id
            || ($review['bug_id'] ?? null) !== (int) $bug->id
            || ($review['issue_url'] ?? null) !== ($parameters['github_issue_url'] ?? null)
            || !is_string($parameters['public_reply'] ?? null)
            || ($review['reply_sha256'] ?? null) !== hash('sha256', $parameters['public_reply'])) return false;
        $issue = $this->issueNumber($parameters);
        $current = BugReportService::latestLoggedClose((int) $bug->id);

        return ($current['id'] ?? null) === $review['close_id']
            && $issue !== null && $this->localErrors($bug, $parameters, $issue, $current) === [];
    }

    public function execute(array $plan, array $context): array
    {
        if (($plan['ok'] ?? false) !== true) throw new RuntimeException('inapp_decline_plan_not_ready');
        $request = DB::table('pop_operation_requests')->where('id', (string) ($context['operation_id'] ?? ''))->first();
        if (!$request || $request->operation_id !== self::OPERATION || $request->strategy_id !== self::class)
            throw new RuntimeException('inapp_decline_request_untrusted');
        $p = json_decode((string) $request->parameters, true, 512, JSON_THROW_ON_ERROR);
        try {
            $actor = InappStandingPolicy::attributionUserId($request); // issuing or approving super admin
            $receipt = DB::table('pop_execution_records')->where('operation_id', $request->id)
                ->where('phase', 'dry-run')->orderByDesc('attempt_no')->first();
            $review = $receipt?->result === 'succeeded' ? (json_decode($receipt->payload, true)['plan'] ?? []) : [];
            $outcome = DB::transaction(function () use ($p, $actor, $review, $request): array {
                $bug = BugReport::query()->whereKey($p['bug_id'])->lockForUpdate()->first();
                InappStandingPolicy::assertKillSwitchesOpen((string) $request->id);
                if (!$bug || !$this->matchesReview($bug, $p, $review)) throw new RuntimeException('inapp_decline_source_changed');
                $done = BugReportService::declineLogged((int) $bug->id, $actor, $p['github_issue_url'], $p['public_reply']);
                if (($done['code'] ?? null) === 'reply_would_be_reporters_own') throw new RuntimeException('inapp_reply_would_be_reporters_own');
                if (($done['action'] ?? null) !== 'declined') throw new RuntimeException('inapp_decline_rejected');

                return ['comment_id' => $done['comment_id'] ?? null, 'silent' => (bool) ($done['silent'] ?? false)];
            });
        } catch (RuntimeException $e) {
            if (\App\Support\DeadlockRetry::causedBy($e)) throw $e;
            return ['ok' => false, 'errors' => [str_starts_with($e->getMessage(), 'inapp_') ? $e->getMessage() : 'inapp_decline_failed'], 'bug_id' => $p['bug_id']];
        }

        return ['ok' => true, 'bug_id' => $p['bug_id'], 'campus_id' => $p['campus_id'], 'status' => 'closed',
            'comment_id' => $outcome['comment_id'], 'silent' => $outcome['silent'],
            'author_id' => $actor, 'issue_url' => $p['github_issue_url'], 'reply_sha256' => hash('sha256', $p['public_reply'])];
    }

    /** POP re-plans after execute and that plan now refuses (no longer logged), so this reads the execute receipt. */
    public function verify(array $plan, array $result): array
    {
        $bugId = (int) ($result['bug_id'] ?? 0);
        $authorId = (int) ($result['author_id'] ?? 0);
        $silent = ($result['silent'] ?? false) === true;
        $replyOk = $silent
            ? ($result['comment_id'] ?? null) === null
                && (int) BugReport::query()->whereKey($bugId)->value('reporter_user_id') === $authorId
                && User::query()->whereKey($authorId)->where('type', 'S')->exists()
            : (($reply = BugReportComment::query()->whereKey((int) ($result['comment_id'] ?? 0))->where('bug_report_id', $bugId)
                ->where('is_internal_note', false)->where('author_user_id', $authorId)->first()) !== null
                && hash_equals((string) ($result['reply_sha256'] ?? ''), hash('sha256', (string) $reply->body)));
        $close = BugReportService::loggedCloseDisposition($bugId);
        $ok = ($result['ok'] ?? false) === true && BugReport::query()->whereKey($bugId)->value('status') === 'closed'
            && ($close['kind'] ?? null) === 'not_planned' && ($close['github_issue_url'] ?? null) === ($result['issue_url'] ?? false)
            && !in_array($bugId, BugReportService::loggedNotDoneIds([$bugId]), true)
            && $replyOk;

        return ['ok' => $ok, 'errors' => $ok ? [] : ['decline_not_verified'], 'checks' => ['closed', 'not_planned', 'left_logged_list', 'public_reply']];
    }

    public function rollback(array $snapshot, array $context): array
    {
        return ['ok' => false, 'errors' => ['not_reversible']]; // a sent reply stays; a reporter reply reopens the report
    }

    private function issueNumber(array $p): ?int
    {
        $repo = preg_quote((string) config('pop_inapp.github_repo'), '/');
        $url = $p['github_issue_url'] ?? null;

        return is_string($url) && preg_match('/^https:\/\/github\.com\/' . $repo . '\/issues\/([1-9][0-9]{0,9})$/', $url, $m) === 1 ? (int) $m[1] : null;
    }

    /** Rechecked under the row lock at execute. */
    private function localErrors(BugReport $bug, array $p, ?int $issue, ?array $current): array
    {
        $errors = (int) $bug->getAttribute('CampusID') === ($p['campus_id'] ?? null) ? [] : ['report_outside_campus'];
        if ((string) $bug->getRawOriginal('status') !== 'closed') return [...$errors, 'status_not_closed'];
        $close = $current['disposition'] ?? null;
        if (!in_array($close['kind'] ?? null, InappStandingPolicy::LOGGED_DISPOSITIONS, true)) return [...$errors, 'not_logged_close'];
        if ($issue === null || ($close['github_issue_url'] ?? null) !== $p['github_issue_url']) $errors[] = 'issue_mismatch';
        if (!in_array((int) $bug->id, BugReportService::loggedNotDoneIds([(int) $bug->id]), true)) $errors[] = 'not_pending';
        if (InappSafetyHold::held($bug)) $errors[] = 'safety_review_required'; // same rule as the follow-up reply

        return $errors;
    }

    /** IDs, the public issue URL and hashes only; rule names (never matched text) for a refused reply. */
    private function result(array $errors, array $p, array $violations = [], ?int $closeId = null): array
    {
        $hash = is_string($p['public_reply'] ?? null) ? hash('sha256', $p['public_reply']) : null;

        return ['ok' => $errors === [], 'errors' => array_values(array_unique($errors)), 'policy_blockers' => [],
            'reply_violations' => $violations, 'bug_id' => $p['bug_id'] ?? null,
            'issue_url' => is_string($p['github_issue_url'] ?? null) ? $p['github_issue_url'] : null, 'reply_sha256' => $hash,
            'close_id' => $closeId,
            'digest' => hash('sha256', json_encode([self::OPERATION, $p['bug_id'] ?? null, $p['github_issue_url'] ?? null, $hash, $closeId], JSON_THROW_ON_ERROR))];
    }
}
