<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\BugReportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Manual by default; the production Laravel scheduler invokes `--auto` daily.
 * Owner: Founder / CTO Agent. Cadence: weekly dry-run, then apply.
 * See docs/sop/BUG_REPORTER_TIMEOUT.md
 */
class CloseStaleResolvedBugsCommand extends Command
{
    /** --auto closes only reports resolved this long ago (Founder 2A, 2026-10-08; 14 → 3 days, FSD-2026-12-19-BATCH item 9). */
    public const AUTO_DAYS = 3;

    /** --auto closes at most this many per run, oldest resolve first; the rest wait for the next run (Founder 2026-11-17). */
    public const AUTO_MAX_PER_RUN = 20;

    protected $signature = 'bugs:close-stale-resolved
                            {--days=7 : Calendar days after resolved before timeout}
                            {--dry-run : List eligible bugs without changing status}
                            {--reviewed-ids= : Comma-separated eligible IDs individually reviewed for regression signals (required for apply)}
                            {--auto : Unattended daily run: close resolved reports silent for AUTO_DAYS days, no --reviewed-ids; fail-closed (resolved queue only, capped)}
                            {--actor= : User id for status log (default: first super_admin type S)}
                            {--legacy : One reviewed batch (Founder GO 2026-10-31): resolves without production evidence, 60+ days old}';

    protected $description = 'Close resolved in-app bugs after reporter-verify timeout (Evidence Contract). Manual by default.';

    public function handle(): int
    {
        $auto = (bool) $this->option('auto');
        if ($this->option('legacy') && ($auto || $this->input->hasParameterOption('--days'))) {
            $this->error('--legacy takes no --auto or --days');
            return self::FAILURE;
        }
        if ($auto && ((string) $this->option('reviewed-ids') !== '' || $this->input->hasParameterOption('--days'))) {
            $this->error('--auto fixes its own window and takes no --reviewed-ids or --days');
            return self::FAILURE;
        }
        $rawDays = $auto ? (string) self::AUTO_DAYS : (string) $this->option('days');
        if (!preg_match('/^[1-9][0-9]*$/', $rawDays) || (int) $rawDays < BugReportService::REPORTER_TIMEOUT_MIN_DAYS) {
            $this->error('Reporter timeout requires --days=' . BugReportService::REPORTER_TIMEOUT_MIN_DAYS . ' or more calendar days');
            return self::FAILURE;
        }
        $days = (int) $rawDays;
        $dryRun = (bool) $this->option('dry-run');
        $actorOpt = $this->option('actor');

        if ($actorOpt !== null && $actorOpt !== '') {
            $actorId = (int) $actorOpt;
        } else {
            $raw = User::query()->where('type', 'S')->orderByRaw('id asc')->value('id');
            $actorId = $raw !== null ? (int) $raw : 0;
        }

        if ($actorId <= 0 || !User::query()->where('id', $actorId)->where('type', 'S')->exists()) {
            $this->error('No actor user id (pass --actor= of a type=S super_admin, or ensure one exists)');
            return self::FAILURE;
        }

        if ($this->option('legacy')) {
            return $this->legacy($dryRun, $actorId);
        }

        $queues = [];
        $eligible = [];
        $lists = [
            // #5498: a self-filed resolve's own reply (same account, within 2 seconds) is support on both paths. --auto read it
            // as a reporter reply until 2026-12-26, so reports filed and fixed from one account waited for a host run forever.
            'resolved' => BugReportService::listEligibleForReporterTimeout($days, null, true),
            'awaiting_reporter' => BugReportService::listEligibleForAwaitingReporterTimeout(),
        ];
        if ($auto) {
            unset($lists['awaiting_reporter']); // --auto is the resolved queue only
        }
        foreach ($lists as $queue => $rows) {
            foreach ($rows as $row) {
                $queues[(int) $row['bug_id']] = $queue;
                $eligible[] = $row;
            }
        }
        $eligibleIds = array_map('intval', array_column($eligible, 'bug_id'));
        $reviewedIds = [];
        $deferred = 0;
        if ($auto && count($eligible) > self::AUTO_MAX_PER_RUN) {
            // Founder 2026-11-17: refusing the whole pile left 44 reports waiting with nobody reviewing them.
            usort($eligible, fn (array $a, array $b): int => strcmp((string) $a['resolved_at'], (string) $b['resolved_at']));
            $deferred = count($eligible) - self::AUTO_MAX_PER_RUN;
            $eligible = array_slice($eligible, 0, self::AUTO_MAX_PER_RUN);
            $eligibleIds = array_map('intval', array_column($eligible, 'bug_id'));
            $this->warn("--auto closes the oldest " . self::AUTO_MAX_PER_RUN . "; {$deferred} wait for the next run");
        }
        if ($auto) {
            $reviewedIds = $eligibleIds; // eligibility already excludes any reporter reply; closeByReporterTimeout rechecks under lock
        } elseif (!$dryRun) {
            $rawReviewed = trim((string) $this->option('reviewed-ids'));
            if (!preg_match('/^[0-9]+(?:,[0-9]+)*$/', $rawReviewed)) {
                $this->error('Apply requires --reviewed-ids=ID[,ID] after individual regression-signal review');
                return self::FAILURE;
            }
            $reviewedIds = array_map('intval', explode(',', $rawReviewed));
            if (count($reviewedIds) !== count(array_unique($reviewedIds)) || array_diff($reviewedIds, $eligibleIds)) {
                $this->error('Every reviewed ID must be unique and currently eligible; no status was changed');
                return self::FAILURE;
            }
        }
        $this->info(($dryRun ? '[dry-run] ' : '') . 'eligible=' . count($eligible) . " days={$days} actor={$actorId}");

        $closed = 0;
        $skipped = 0;
        foreach ($eligible as $row) {
            $bugId = (int) $row['bug_id'];
            if (!$dryRun && !in_array($bugId, $reviewedIds, true)) {
                $this->line("bug #{$bugId} [{$queues[$bugId]}]: awaiting_individual_review");
                $skipped++;
                continue;
            }
            $result = BugReportService::closeByReporterTimeout($bugId, $actorId, $dryRun, $days, true);
            $action = $result['action'];
            $this->line("bug #{$bugId} [{$queues[$bugId]}]: {$action}");
            if ($result['ok'] && in_array($action, ['closed', 'would_close'], true)) {
                $closed++;
            } else {
                $skipped++;
            }
        }

        Log::info('bugs_close_stale_resolved', [
            'dry_run' => $dryRun,
            'days' => $days,
            'eligible' => count($eligible),
            'deferred' => $deferred,
            'acted' => $closed,
            'skipped' => $skipped,
            'actor_user_id' => $actorId,
        ]);

        $this->info("done acted={$closed} skipped={$skipped}");
        return self::SUCCESS;
    }

    private function legacy(bool $dryRun, int $actorId): int
    {
        $rows = BugReportService::listLegacyResolvedWithoutEvidence();
        $eligibleIds = array_column($rows, 'bug_id');
        $reviewedIds = [];
        if (!$dryRun) {
            $raw = trim((string) $this->option('reviewed-ids'));
            $reviewedIds = preg_match('/^[0-9]+(?:,[0-9]+)*$/', $raw) ? array_map('intval', explode(',', $raw)) : [];
            if ($reviewedIds === [] || count($reviewedIds) !== count(array_unique($reviewedIds)) || array_diff($reviewedIds, $eligibleIds)) {
                $this->error('Legacy apply requires --reviewed-ids, each unique and currently listed; no status was changed');
                return self::FAILURE;
            }
        }
        $this->info(($dryRun ? '[dry-run] ' : '') . 'legacy eligible=' . count($rows) . ' min_days=' . BugReportService::LEGACY_CLOSE_MIN_DAYS . " actor={$actorId}");
        $closed = 0;
        foreach ($rows as $row) {
            $bugId = $row['bug_id'];
            $tag = $row['reporter_replied'] ? 'reporter_replied' : 'silent';
            if (!$dryRun && !in_array($bugId, $reviewedIds, true)) {
                $this->line("bug #{$bugId} [legacy {$tag}]: not_in_reviewed_ids");
                continue;
            }
            $result = BugReportService::closeLegacyResolved($bugId, $actorId, $dryRun);
            $this->line("bug #{$bugId} [legacy {$tag} resolved " . substr($row['resolved_at'], 0, 10) . "]: {$result['action']}");
            $closed += in_array($result['action'], ['closed', 'would_close'], true) ? 1 : 0;
        }
        $this->info("done acted={$closed}");

        return self::SUCCESS;
    }
}
