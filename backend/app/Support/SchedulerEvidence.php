<?php

namespace App\Support;

use App\Services\CrossContractSubjects;
use App\Services\LegacyAttachmentMigration;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Keeps PII-free, per-run evidence for scheduled production commands.
 *
 * Raw command output stays on the Pi under storage/logs. The JSONL ledger only
 * contains a fixed job key, configured local schedule, completion timestamp,
 * outcome and output filename so it is safe for the health workflow to report.
 *
 * Execution health is separate from reconciliation residuals (see summarize()).
 */
final class SchedulerEvidence
{
    public const TIMEZONE = 'Asia/Taipei';
    public const POP_EXECUTOR_JOB = 'pop-execute-approved';

    /** Execution outcomes that count as "ran successfully" for SLI. */
    public const EXECUTION_OK_STATUSES = [
        'succeeded',
        'succeeded_with_zero_work',
        'skipped_by_policy',
    ];

    public const FAILED_BUG_OUTPUT_MAX_BYTES = 65536;
    /** Single list of `bugs:verify-reproductions` condition keys: the command refuses to emit any other set. */
    public const BUG_CONDITION_CODES = [
        'attended_session_without_learning_record', 'leave_session_with_live_learning_record',
        'stranded_prepaid_course', 'duplicate_session_same_slot', CrossContractSubjects::KEY,
        'remaining_sessions_diverges_from_derived', 'package_over_debit', 'session_debited_twice',
        'shared_pool_member_generation_stopped',
        'unpaid_charge_vs_rate_count', 'paid_flag_vs_invoice', 'package_paid_flag_vs_invoice',
        'screen_amount_vs_resolver', 'lesson_teacher_disagreement',
        'lesson_before_contract_start',
        'seat_held_by_finished_contract',
        'monthly_period_billed_twice', 'monthly_lessons_without_bill',
        'lesson_before_start_unbilled', 'lesson_uncovered_in_billed_month',
        'past_unmarked_lesson',
        'backfilled_past_lesson_unmarked',
        'monthly_package_lessons_without_bill',
        'package_month_bill_line_vs_held_lessons',
        'count_bill_above_charge_paid_in_full',
        'schedule_row_without_course',
        'pool_lesson_taught_by_other_subject_teacher',
        'contract_schedule_occupancy',
        'closed_course_in_reminders',
        'taught_session_end_not_after_start',
        'taught_session_over_five_hours',
        'taught_session_without_sign_in',
        'invoice_net_payment_out_of_range',
        'cancelled_session_with_net_debit',
        'used_up_contract_with_future_lesson',
        'single_contract_balance_vs_recount',
        'plan_member_balance_vs_plan',
        'count_bill_total_vs_contract_charge',
        'session_signed_in_twice',
        'teacher_tomorrow_capacity_conflict',
        'student_two_held_lessons_same_slot',
        'student_two_scheduled_lessons_overlap',
        'scheduled_lesson_off_fixed_slot',
        'package_under_debit',
    ];
    /** The conditions that alert (`'enforced' => true`). The command refuses to run with any other set (#6591). */
    public const BUG_ENFORCED_CODES = [
        'attended_session_without_learning_record', 'leave_session_with_live_learning_record',
        'package_over_debit', 'session_debited_twice', 'unpaid_charge_vs_rate_count', 'paid_flag_vs_invoice',
    ];
    public const BUG_CONDITION_STATES = [
        'FIXED-OK', 'BASELINE-PENDING', 'REGRESSED', 'WITHIN-BASELINE', 'OPEN-CLEARED', 'OPEN', 'INCOMPLETE',
    ];

    /** @var array<string,array{command:string,time:string}> */
    private const JOBS = [
        'teacher-signin-close-orphans' => ['command' => 'teacher-signin:close-orphans', 'time' => '00:05'],
        'monthly-estimate-finalize' => ['command' => 'billing:finalize-monthly-estimates', 'time' => '01:30'],
        'reconcile-nightly' => ['command' => 'reconcile:nightly', 'time' => '02:00'],
        'student-signin-close-orphans' => ['command' => 'student-signin:close-orphans', 'time' => '02:30'],
        'rfid-prune-pending' => ['command' => 'rfid:prune-pending', 'time' => '03:00'],
        'privacy-prune-logs' => ['command' => 'privacy:prune-logs', 'time' => '03:05'],
        'learning-records-drift-check' => ['command' => 'learning-records:drift-check --fix', 'time' => '03:20'],
        'sessions-audit-stranded' => ['command' => 'sessions:audit-stranded --json', 'time' => '03:40'],
        'sessions-generate-forward' => ['command' => 'sessions:generate-forward --execute --scheduled --horizon-weeks=4', 'time' => '03:45'],
        'learning-records-backfill-missing' => ['command' => 'learning-records:backfill-missing', 'time' => '03:50'],
        'learning-records-void-stale-leave' => ['command' => 'learning-records:void-stale-leave', 'time' => '03:55'],
        'bugs-verify-reproductions' => ['command' => 'bugs:verify-reproductions --json', 'time' => '04:00'],
        'ops-business-digest' => ['command' => 'ops:business-digest', 'time' => '04:10'],
        'teaching-campus-audit' => ['command' => 'teaching-campus:audit --json --fail-on-findings', 'time' => '04:20'],
        'bindings-cleanup-orphans' => ['command' => 'bindings:cleanup-orphans', 'time' => '04:30'],
        'exam-periods-fill-reference' => ['command' => 'exam-periods:fill-reference', 'time' => '04:40'],
        'courses-auto-close-finished' => ['command' => 'courses:auto-close-finished', 'time' => '04:50'],
        'grade-promotion-scheduled-preview' => [
            'command' => 'grade-promotion:scheduled-preview',
            'time' => '08:00',
        ],
        'bugs-reporter-timeout' => ['command' => 'bugs:close-stale-resolved --auto', 'time' => '08:20'],
    ];

    /** @return array<string,array{command:string,time:string}> */
    public static function jobs(): array
    {
        return self::JOBS;
    }

    public static function ensureDirectories(): void
    {
        foreach ([self::ledgerDirectory(), self::outputDirectory()] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
                throw new RuntimeException("Unable to create scheduler evidence directory: {$directory}");
            }
        }
    }

    public static function outputPath(string $job, ?CarbonInterface $at = null): string
    {
        self::assertKnownJob($job);

        return self::outputDirectory() . '/' . self::localTime($at)->format('Y-m-d') . "-{$job}.log";
    }

    public static function executorOutputPath(): string
    {
        return self::outputDirectory() . '/' . self::POP_EXECUTOR_JOB . '.log';
    }

    public static function recordExecutorCompletion(string $status, ?CarbonInterface $at = null): void
    {
        if (!in_array($status, ['succeeded', 'failed'], true)) {
            throw new \InvalidArgumentException("Unsupported POP executor evidence status: {$status}");
        }
        self::ensureDirectories();
        $local = self::localTime($at);
        $entry = [
            'schema_version' => 2,
            'job_key' => self::POP_EXECUTOR_JOB,
            'finished_at' => $local->toIso8601String(),
            'status' => $status,
            'exit_code' => $status === 'succeeded' ? 0 : 1,
            'output_file' => basename(self::executorOutputPath()),
            'evidence_timestamp' => $local->toIso8601String(),
        ];
        $encoded = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false || file_put_contents(self::ledgerDirectory() . '/pop-executor.jsonl', $encoded . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Unable to write POP executor evidence');
        }
    }

    public static function ledgerPath(?CarbonInterface $at = null): string
    {
        return self::ledgerDirectory() . '/' . self::localTime($at)->format('Y-m-d') . '.jsonl';
    }

    public static function recordCompletion(string $job, string $status, ?CarbonInterface $at = null): void
    {
        self::assertKnownJob($job);
        // Accept legacy success/failure plus Phase 1 vocabulary.
        $normalized = match ($status) {
            'success', 'succeeded' => 'succeeded',
            'failure', 'failed' => 'failed',
            default => $status,
        };
        if (!in_array($normalized, ['succeeded', 'failed', 'partial', 'timed_out', 'skipped_by_policy'], true)) {
            throw new \InvalidArgumentException("Unsupported scheduler evidence status: {$status}");
        }

        self::ensureDirectories();
        $local = self::localTime($at);
        $runId = sprintf('%s-%s-%s', $job, $local->format('Ymd-His'), bin2hex(random_bytes(4)));
        $entry = [
            'schema_version' => 2,
            'job_key' => $job,
            'job' => $job, // backward compatible
            'run_id' => $runId,
            'command' => self::JOBS[$job]['command'],
            'expected_schedule' => self::JOBS[$job]['time'],
            'scheduled_for' => $local->toDateString() . 'T' . self::JOBS[$job]['time'] . ':00+08:00',
            'timezone' => self::TIMEZONE,
            'started_at' => null,
            'finished_at' => $local->toIso8601String(),
            'completed_at' => $local->toIso8601String(),
            'status' => $normalized,
            'exit_code' => $normalized === 'succeeded' || $normalized === 'skipped_by_policy' ? 0 : 1,
            'output_file' => basename(self::outputPath($job, $local)),
            'evidence_timestamp' => $local->toIso8601String(),
            'application_sha' => null,
            'migration_version' => null,
            'error_class' => $normalized === 'failed' ? 'command_failure' : null,
            'safe_error_summary' => null,
        ];

        $encoded = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false || file_put_contents(self::ledgerPath($local), $encoded . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("Unable to write scheduler evidence for {$job}");
        }
    }

    /** @return array<string,mixed> */
    public static function summarize(string $date, ?CarbonInterface $now = null): array
    {
        $at = CarbonImmutable::parse($date, self::TIMEZONE)->startOfDay();
        $nowLocal = self::localTime($now);
        $entries = self::readLedger($at);
        $jobs = [];
        $executionHealthy = true;
        $counts = [
            'expected' => count(self::JOBS),
            'executed' => 0,
            'succeeded' => 0,
            'succeeded_with_zero_work' => 0,
            'partial' => 0,
            'failed' => 0,
            'stale' => 0,
            'no_run' => 0,
            'unknown' => 0,
        ];

        foreach (self::JOBS as $key => $definition) {
            $records = array_values(array_filter(
                $entries,
                static fn (array $entry): bool => ($entry['job_key'] ?? $entry['job'] ?? null) === $key
            ));
            $outputPath = self::outputPath($key, $at);
            $expectedAt = $at->setTimeFromTimeString($definition['time'] . ':00');
            $pastDue = $nowLocal->greaterThan($expectedAt->addMinutes(30));
            $latestRecord = $records === [] ? null : $records[array_key_last($records)];
            $candidateTimestamp = is_array($latestRecord)
                ? ($latestRecord['completed_at'] ?? $latestRecord['finished_at'] ?? null)
                : null;
            $evidenceTimestamp = is_string($candidateTimestamp) ? $candidateTimestamp : null;

            $result = [
                'job_key' => $key,
                'expected_schedule' => $definition['time'],
                'executions' => count($records),
                'latest_execution' => $evidenceTimestamp,
                'evidence_timestamp' => $evidenceTimestamp,
                'evidence_age_seconds' => self::evidenceAgeSeconds($evidenceTimestamp, $nowLocal),
                'status' => 'succeeded',
                'run_status' => 'succeeded',
                'observed_result' => null,
                'processed_count' => null,
                'zero_work' => false,
            ];

            if (count($records) === 0) {
                $result['status'] = $pastDue ? 'no_run' : 'scheduled';
                $result['run_status'] = $result['status'];
                if ($pastDue) {
                    $counts['no_run']++;
                    $executionHealthy = false;
                }
            } elseif (count($records) > 1) {
                $result['status'] = 'partial';
                $result['run_status'] = 'partial';
                $counts['executed']++;
                $counts['partial']++;
                $executionHealthy = false;
            } else {
                $counts['executed']++;
                $ledgerStatus = $records[0]['status'] ?? 'unknown';
                if (in_array($ledgerStatus, ['failure', 'failed'], true)) {
                    $result['status'] = 'failed';
                    $result['run_status'] = 'failed';
                    $counts['failed']++;
                    $executionHealthy = false;
                    if ($key === 'bugs-verify-reproductions') {
                        $result['observed_result'] = self::readFailedBugObservation($outputPath);
                    } elseif ($key === 'privacy-prune-logs' && !is_link($outputPath) && is_file($outputPath)) {
                        $output = @file_get_contents($outputPath, false, null, 0, 4097);
                        if ($output !== false && strlen($output) <= 4096) {
                            $result['observed_result'] = self::summarizePrivacy($output, true);
                        }
                    }
                } elseif ($ledgerStatus === 'partial') {
                    $result['status'] = 'partial';
                    $result['run_status'] = 'partial';
                    $counts['partial']++;
                    $executionHealthy = false;
                } elseif ($ledgerStatus === 'timed_out') {
                    $result['status'] = 'timed_out';
                    $result['run_status'] = 'timed_out';
                    $counts['failed']++;
                    $executionHealthy = false;
                } elseif ($ledgerStatus === 'skipped_by_policy') {
                    $result['status'] = 'skipped_by_policy';
                    $result['run_status'] = 'skipped_by_policy';
                    $counts['succeeded']++;
                } elseif (!is_file($outputPath) || filesize($outputPath) === 0) {
                    $result['status'] = 'unknown';
                    $result['run_status'] = 'unknown';
                    $counts['unknown']++;
                    $executionHealthy = false;
                } else {
                    $parsed = self::summarizeOutput($key, (string) file_get_contents($outputPath));
                    if ($parsed === null) {
                        $result['status'] = 'unknown';
                        $result['run_status'] = 'unknown';
                        $counts['unknown']++;
                        $executionHealthy = false;
                    } else {
                        $result['observed_result'] = $parsed;
                        $zero = self::isZeroWork($key, $parsed);
                        $result['zero_work'] = $zero;
                        $result['processed_count'] = self::extractProcessedCount($key, $parsed);
                        if ($zero) {
                            $result['status'] = 'succeeded_with_zero_work';
                            $result['run_status'] = 'succeeded_with_zero_work';
                            $counts['succeeded_with_zero_work']++;
                        } else {
                            $result['status'] = 'succeeded';
                            $result['run_status'] = 'succeeded';
                            $counts['succeeded']++;
                        }
                    }
                }
            }

            // Legacy alias used by older tests/docs
            if ($result['status'] === 'succeeded' || $result['status'] === 'succeeded_with_zero_work') {
                $result['legacy_status'] = 'verified';
            } elseif ($result['status'] === 'no_run') {
                $result['legacy_status'] = 'missing';
            } else {
                $result['legacy_status'] = $result['status'];
            }

            $jobs[$key] = $result;
        }

        $sli = [
            'execution_sli' => [
                'numerator' => $counts['executed'],
                'denominator' => $counts['expected'],
                'ratio' => round($counts['executed'] / max(1, $counts['expected']), 4),
            ],
            'success_sli' => [
                'numerator' => $counts['succeeded'] + $counts['succeeded_with_zero_work'],
                'denominator' => max($counts['executed'], 1),
                'ratio' => $counts['executed'] > 0
                    ? round(($counts['succeeded'] + $counts['succeeded_with_zero_work']) / $counts['executed'], 4)
                    : null,
            ],
            'evidence_freshness_seconds' => self::evidenceFreshnessSeconds($at, $nowLocal),
        ];

        return [
            'date' => $at->toDateString(),
            'timezone' => self::TIMEZONE,
            'observed_at' => $nowLocal->toIso8601String(),
            'execution_healthy' => $executionHealthy,
            // Phase 1: healthy means execution truth only — residuals are separate.
            'healthy' => $executionHealthy,
            'critical_jobs' => $counts,
            'sli' => $sli,
            'jobs' => $jobs,
        ];
    }

    /** @param array<string,mixed> $parsed */
    private static function isZeroWork(string $job, array $parsed): bool
    {
        $count = self::extractProcessedCount($job, $parsed);
        return $count === 0;
    }

    /** @param array<string,mixed> $parsed */
    private static function extractProcessedCount(string $job, array $parsed): ?int
    {
        if ($job === 'privacy-prune-logs') {
            return $parsed['affected_rows'] + ($parsed['migrated_attachments'] ?? 0) + ($parsed['orphan_avatars'] ?? 0);
        }
        if (isset($parsed['affected_rows'])) {
            return (int) $parsed['affected_rows'];
        }
        if (isset($parsed['sessions_created'])) {
            return (int) $parsed['sessions_created'];
        }
        if (isset($parsed['mismatch_count'])) {
            // Closed-contract counts missing (an old, cut or malformed log): the total is unknown, never zero work.
            return isset($parsed['settled_contract_count_mismatch'], $parsed['stopped_contract_other_mismatch'])
                ? (int) $parsed['mismatch_count'] + $parsed['settled_contract_count_mismatch'] + $parsed['stopped_contract_other_mismatch']
                : null;
        }
        if (isset($parsed['stranded_sessions'])) {
            return (int) $parsed['stranded_sessions'];
        }
        if (isset($parsed['regressed'])) {
            return (int) $parsed['regressed'];
        }
        if (isset($parsed['actionable'])) {
            return (int) $parsed['actionable'];
        }
        if (isset($parsed['total_findings'])) {
            return (int) $parsed['total_findings'];
        }
        if ($job === 'ops-business-digest' && isset($parsed['revenue_at_risk_sessions'])) {
            return (int) $parsed['revenue_at_risk_sessions'];
        }
        if ($job === 'learning-records-drift-check' && isset($parsed['remaining_counts']) && is_array($parsed['remaining_counts'])) {
            return (int) array_sum($parsed['remaining_counts']);
        }

        return null;
    }

    private static function evidenceFreshnessSeconds(CarbonImmutable $date, CarbonImmutable $nowLocal): ?int
    {
        $path = self::ledgerPath($date);
        if (!is_file($path)) {
            return null;
        }
        $mtime = filemtime($path);
        if ($mtime === false) {
            return null;
        }

        return max(0, $nowLocal->getTimestamp() - $mtime);
    }

    private static function evidenceAgeSeconds(?string $evidenceTimestamp, CarbonImmutable $nowLocal): ?int
    {
        if ($evidenceTimestamp === null) {
            return null;
        }

        try {
            return max(0, $nowLocal->getTimestamp() - CarbonImmutable::parse(
                $evidenceTimestamp,
                self::TIMEZONE
            )->setTimezone(self::TIMEZONE)->getTimestamp());
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<array<string,mixed>> */
    private static function readLedger(CarbonInterface $at): array
    {
        $path = self::ledgerPath($at);
        if (!is_file($path)) {
            return [];
        }

        $entries = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry)) {
                throw new RuntimeException("Malformed scheduler evidence ledger: {$path}");
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * #5115: diagnostic counts cannot turn a failed ledger outcome into success.
     * Only this registered job's complete, bounded schema may be read on failure.
     * Scheduler directories are trusted; this is not a filesystem sandbox.
     *
     * @return array<string,mixed>|null
     */
    private static function readFailedBugObservation(string $path): ?array
    {
        $output = self::validatedBugOutput($path, self::FAILED_BUG_OUTPUT_MAX_BYTES);
        // Validation precedes the existing projector; labels, errors, IDs and
        // unknown fields are never included in its condition rows.
        return $output === null ? null : self::summarizeOutput('bugs-verify-reproductions', $output);
    }

    /**
     * The file's raw text when it is a complete, consistent `bugs:verify-reproductions --json` result, else null.
     * $allowMissing: registered keys may be absent (a run stored before a deploy added one); unknown keys never pass.
     */
    public static function validatedBugOutput(string $path, int $maxBytes, bool $allowMissing = false): ?string
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        // Bound the actual read, including if the file grows during observation.
        // Do not print filesystem/JSON errors or any raw command output.
        $output = @file_get_contents($path, false, null, 0, $maxBytes + 1);
        if ($output === false || strlen($output) > $maxBytes) {
            return null;
        }
        $decoded = json_decode($output, false, 32);
        if (!($decoded instanceof \stdClass)
            || !is_int($decoded->regressed ?? null) || $decoded->regressed < 0
            || $decoded->regressed > count(self::BUG_CONDITION_CODES)
            || !is_array($decoded->conditions ?? null)
            || (!$allowMissing && count($decoded->conditions) !== count(self::BUG_CONDITION_CODES))) {
            return null;
        }
        $allowed = array_fill_keys(self::BUG_CONDITION_CODES, true);
        $seen = [];
        $regressed = 0;
        foreach ($decoded->conditions as $condition) {
            if (!($condition instanceof \stdClass)
                || !is_string($condition->key ?? null) || !isset($allowed[$condition->key])
                || isset($seen[$condition->key])
                || !is_int($condition->count ?? null) || $condition->count < 0
                || !is_string($condition->state ?? null)
                || !in_array($condition->state, self::BUG_CONDITION_STATES, true)
                || (property_exists($condition, 'unevaluated') && (!is_int($condition->unevaluated) || $condition->unevaluated < 0))
                || (property_exists($condition, 'census_error') && !in_array($condition->census_error, [0, 1], true))
                || (property_exists($condition, 'truncated') && !is_bool($condition->truncated))) {
                return null;
            }
            $seen[$condition->key] = true;
            $regressed += (int) ($condition->state === 'REGRESSED');
        }
        if ($decoded->regressed !== $regressed) {
            return null;
        }
        return $output;
    }

    /**
     * Project only the two non-identifying totals, on both success and failure.
     * A missing or invalid breakdown must never turn an unknown value into zero.
     */
    private static function unmarkedCounts(array $condition): array
    {
        $detail = $condition['detail'] ?? null;
        if (($condition['key'] ?? null) !== 'past_unmarked_lesson' || !is_array($detail)
            || !is_int($condition['count'] ?? null)
            || ($condition['census_error'] ?? 0) !== 0 || ($condition['truncated'] ?? false) !== false
            || ($detail['census_error'] ?? 0) !== 0 || ($detail['truncated'] ?? false) !== false
            || (array_key_exists('mismatch_count', $detail) && $detail['mismatch_count'] !== $condition['count'])) {
            return [];
        }
        $active = $detail['active'] ?? null;
        $stopped = $detail['stopped'] ?? null;
        if (!is_int($active) || $active < 0 || !is_int($stopped) || $stopped < 0
            || $active + $stopped !== $condition['count']) {
            return [];
        }

        return ['unmarked_counts' => ['active' => $active, 'stopped' => $stopped]];
    }

    /** Ignore malformed optional details without losing the legacy total or changing run status. */
    private static function overlapCounts(array $condition): array
    {
        $raw = $condition['overlap_counts'] ?? null;
        if (($condition['key'] ?? null) !== CrossContractSubjects::KEY || !is_int($condition['count'] ?? null)
            || !is_array($raw) || count($raw) !== count(CrossContractSubjects::BUCKETS)) {
            return [];
        }
        $counts = [];
        foreach (CrossContractSubjects::BUCKETS as $key) {
            if (!is_int($raw[$key] ?? null) || $raw[$key] < 0) {
                return [];
            }
            $counts[$key] = $raw[$key];
        }
        return array_sum($counts) === $condition['count'] ? ['overlap_counts' => $counts] : [];
    }

    /** Only aggregate results may leave the private scheduler output. */
    private static function summarizeCourseClosures(string $output): ?array
    {
        $pattern = '/\Aclosed=(?<closed>\d+) checked=(?<checked>\d+) failed=0(?<dry> dry_run=1)?'
            . '(?: zero_fee=(?<zero_fee>\d+) legacy_flag=(?<legacy_flag>\d+) invoice=(?<invoice>\d+) other=(?<other>\d+))?'
            . ' ids=(?<ids>[\d,]*)(?<ending>\r?\n)?\z/';
        if (!preg_match($pattern, $output, $parts, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $closed = (int) $parts['closed'];
        $ids = $parts['ids'] === '' ? [] : explode(',', $parts['ids']);
        if ($closed > (int) $parts['checked'] || count($ids) !== $closed
            || count(array_unique($ids)) !== $closed || in_array('', $ids, true)) {
            return null;
        }
        if ($parts['zero_fee'] === null) {
            return ['affected_rows' => $closed]; // Previous format did not record payment categories.
        }
        $byPayment = [
            'zero_fee' => (int) $parts['zero_fee'], 'legacy_flag' => (int) $parts['legacy_flag'],
            'invoice' => (int) $parts['invoice'], 'other' => (int) $parts['other'],
        ];
        // The command always ends its line. A partial final ID can still look valid.
        if ($parts['dry'] === null || $parts['ending'] === null || array_sum($byPayment) !== $closed) {
            return null;
        }
        return ['affected_rows' => $closed, 'checked' => (int) $parts['checked'], 'preview_by_payment' => $byPayment];
    }

    /**
     * #6387: release only complete, internally consistent counts. The ledger decides success.
     *
     * @return array<string, mixed>|null
     */
    private static function summarizePrivacy(string $output, bool $failed): ?array
    {
        $n = '0|[1-9][0-9]{0,8}';
        $warning = $failed ? '(?:Legacy attachment failures: (?<reasons>[a-z0-9_=, ]+)\r?\n)?' : '';
        // no assistant= before #6468, no line= before #6440, no binding_requests= before #1442
        $rows = "Pruned (?<total>$n) rows \(login=(?<login>$n), (?:assistant=(?<assistant>$n), )?reset=(?<reset>$n), binding=(?<binding>$n), (?:line=(?<line>$n), )?(?:binding_requests=(?<binding_requests>$n), )?chat=(?<chat>$n)\)\.\r?\n";
        $storage = "(?:Storage privacy cleanup: migrated_attachments=(?<moved>$n), orphan_avatars=(?<pruned>$n)\.\r?\n)?";
        $error = $failed ? "Could not complete (?<stuck>$n) file operation\(s\) "
            . "\(chat=(?<chat_fail>$n), migrate=(?<move_fail>$n), avatars=(?<avatar_fail>$n)\); kept for the next run\.\r?\n" : '';
        if (!preg_match("/\A$warning$rows$storage$error\z/", $output, $parts, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $total = (int) $parts['total'];
        if ($total !== (int) $parts['login'] + (int) $parts['assistant'] + (int) $parts['reset'] + (int) $parts['binding'] + (int) $parts['line'] + (int) $parts['binding_requests'] + (int) $parts['chat']) {
            return null;
        }
        $result = ['affected_rows' => $total];
        if ($parts['moved'] !== null) {
            if ((int) $parts['moved'] + (int) $parts['pruned'] === 0) {
                return null; // The command omits the storage line in this case.
            }
            $result += ['migrated_attachments' => (int) $parts['moved'], 'orphan_avatars' => (int) $parts['pruned']];
        }
        if ($failed) {
            $counts = [];
            $reasons = $parts['reasons'] === null ? [] : explode(', ', $parts['reasons']);
            foreach ($reasons as $entry) {
                if (!preg_match('/\A([a-z_]+)=([1-9][0-9]{0,8})\z/', $entry, $pair)
                    || !in_array($pair[1], LegacyAttachmentMigration::FAILURES, true) || isset($counts[$pair[1]])) {
                    return null;
                }
                $counts[$pair[1]] = (int) $pair[2];
            }
            if ((int) $parts['stuck'] === 0 || (int) $parts['move_fail'] !== array_sum($counts)
                || (int) $parts['stuck'] !== (int) $parts['chat_fail'] + (int) $parts['move_fail'] + (int) $parts['avatar_fail']) {
                return null;
            }
            if ($counts !== []) {
                $result['attachment_failures'] = $counts;
            }
            foreach (['chat_fail' => 'chat_failures', 'avatar_fail' => 'avatar_failures'] as $field => $key) {
                if ((int) $parts[$field] > 0) {
                    $result[$key] = (int) $parts[$field];
                }
            }
        }

        return $result;
    }

    /** @return array<string,mixed>|null */
    private static function summarizeOutput(string $job, string $output): ?array
    {
        if ($job === 'privacy-prune-logs') {
            return self::summarizePrivacy($output, false);
        }
        if ($job === 'sessions-generate-forward' && preg_match(
            '/courses_planned=(\d+) courses_skipped=(\d+) slots_planned=(\d+) sessions_created=(\d+)/',
            $output,
            $matches
        )) {
            return [
                'courses_planned' => (int) $matches[1],
                'courses_skipped' => (int) $matches[2],
                'slots_planned' => (int) $matches[3],
                'sessions_created' => (int) $matches[4],
                'sha256' => hash('sha256', $output),
                'bytes' => strlen($output),
            ];
        }

        if ($job === 'ops-business-digest') {
            $metrics = [];
            foreach ([
                'revenue_at_risk_sessions',
                'revenue_at_risk_amount',
                'unpaid_bills',
                'awaiting_confirmation_bills',
                'retention_risk_students',
                'dq_attended_no_LR',
                'dq_cross_sc_dup',
                'dq_remaining_divergent',
                'coverage_next_7d',
            ] as $metric) {
                if (!preg_match('/^\|\s*' . preg_quote($metric, '/') . '\s*\|\s*(-?\d+(?:\.\d+)?)\s*\|/m', $output, $matches)) {
                    return null;
                }
                $metrics[$metric] = str_contains($matches[1], '.') ? (float) $matches[1] : (int) $matches[1];
            }

            return $metrics + [
                'sha256' => hash('sha256', $output),
                'bytes' => strlen($output),
            ];
        }

        if ($job === 'reconcile-nightly' && preg_match('/Checked:\s*(\d+) courses \| Mismatches:\s*(\d+)/', $output, $matches)) {
            $causeCounts = [];
            if (preg_match('/^Causes:\s*(\{.*\}|\[\])\s*$/m', $output, $causeMatches)) {
                $decoded = json_decode($causeMatches[1], true);
                if (!is_array($decoded)) {
                    return null;
                }
                foreach ($decoded as $category => $count) {
                    if (!is_string($category) || !is_numeric($count)) {
                        return null;
                    }
                    $causeCounts[$category] = (int) $count;
                }
            }

            // Null for output written before the line existed: unknown, not zero.
            $closed = preg_match('/^Closed contracts: Historical: (\d+) \| Recent or undated: (\d+)\s*$/m', $output, $closedMatches) === 1;

            return [
                'checked_courses' => (int) $matches[1],
                'mismatch_count' => (int) $matches[2],
                'settled_contract_count_mismatch' => $closed ? (int) $closedMatches[1] : null,
                'stopped_contract_other_mismatch' => $closed ? (int) $closedMatches[2] : null,
                'cause_counts' => $causeCounts,
            ];
        }

        if ($job === 'courses-auto-close-finished') {
            return self::summarizeCourseClosures($output);
        }

        $countPatterns = [
            'student-signin-close-orphans' => '/Closed\s+(\d+) orphan StudentSignIn record/',
            'teacher-signin-close-orphans' => '/Closed\s+(\d+) orphan TeacherSingIn record/',
            'rfid-prune-pending' => '/Deleted\s+(\d+) pending swipes/',
            'learning-records-backfill-missing' => '/total created:\s*(\d+)/',
            'learning-records-void-stale-leave' => '/total voided:\s*(\d+)/',
            'bugs-reporter-timeout' => '/^done acted=(\d+) skipped=\d+\r?$/m',
            'monthly-estimate-finalize' => '/^finalized=(\d+) voided=\d+ skipped=\d+/m',
            'exam-periods-fill-reference' => '/^filled=(\d+) term=/m',
        ];
        if (isset($countPatterns[$job]) && preg_match($countPatterns[$job], $output, $matches)) {
            return ['affected_rows' => (int) $matches[1]];
        }

        if ($job === 'learning-records-drift-check' && preg_match('/Drift counts:\s*(\{.+\})/', $output, $matches)) {
            $counts = json_decode($matches[1], true);
            return is_array($counts) ? ['remaining_counts' => $counts] : null;
        }

        if ($job === 'sessions-audit-stranded') {
            $decoded = json_decode(trim($output), true);
            if (is_array($decoded) && isset($decoded['stranded_courses'], $decoded['stranded_sessions'])) {
                return [
                    'as_of' => $decoded['as_of'] ?? null,
                    'stranded_courses' => (int) $decoded['stranded_courses'],
                    'stranded_sessions' => (int) $decoded['stranded_sessions'],
                ];
            }
        }

        if ($job === 'bindings-cleanup-orphans' && preg_match(
            '/orphan_bindings_deleted=(\d+) anomaly_students=(\d+)/',
            $output,
            $matches
        )) {
            return [
                'orphan_bindings_deleted' => (int) $matches[1],
                'anomaly_students' => (int) $matches[2],
            ];
        }

        if ($job === 'bugs-verify-reproductions') {
            $decoded = json_decode(trim($output), true);
            if (!is_array($decoded) || !isset($decoded['regressed'], $decoded['conditions']) || !is_array($decoded['conditions'])) {
                return null;
            }
            return [
                'regressed' => (int) $decoded['regressed'],
                'conditions' => array_map(static fn (array $condition): array => [
                    'key' => $condition['key'] ?? 'unknown',
                    'count' => (int) ($condition['count'] ?? 0),
                    'state' => $condition['state'] ?? 'unknown',
                ] + self::overlapCounts($condition) + self::unmarkedCounts($condition)
                    + (is_int($condition['unevaluated'] ?? null) ? ['unevaluated' => $condition['unevaluated']] : [])
                    + (is_int($condition['census_error'] ?? null) ? ['census_error' => $condition['census_error']] : [])
                    + (is_bool($condition['truncated'] ?? null) ? ['truncated' => $condition['truncated']] : []), $decoded['conditions']),
            ];
        }

        if ($job === 'grade-promotion-scheduled-preview') {
            $decoded = json_decode(trim($output), true);
            if (!is_array($decoded) || !isset($decoded['status']) || !is_string($decoded['status'])) {
                return null;
            }
            $actionable = 0;
            if (isset($decoded['campuses']) && is_array($decoded['campuses'])) {
                foreach ($decoded['campuses'] as $campus) {
                    if (is_array($campus) && isset($campus['actionable'])) {
                        $actionable += (int) $campus['actionable'];
                    }
                }
            }

            return [
                'scheduler_status' => $decoded['status'],
                'season_year' => isset($decoded['season_year']) ? (int) $decoded['season_year'] : null,
                'actionable' => $actionable,
            ];
        }

        if ($job === 'teaching-campus-audit') {
            $decoded = json_decode(trim($output), true);
            if (!is_array($decoded) || !isset($decoded['total_findings']) || !is_numeric($decoded['total_findings'])) {
                return null;
            }
            return [
                'ok' => (bool) ($decoded['ok'] ?? ((int) $decoded['total_findings'] === 0)),
                'total_findings' => (int) $decoded['total_findings'],
                'unpartnered_courses' => (int) ($decoded['unpartnered_courses']['count'] ?? 0),
                'room_campus_mismatch' => (int) ($decoded['room_campus_mismatch']['count'] ?? 0),
                'teacher_unbound_at_teaching_campus' => (int) ($decoded['teacher_unbound_at_teaching_campus']['count'] ?? 0),
                'double_payroll_sessions' => (int) ($decoded['double_payroll_sessions']['count'] ?? 0),
            ];
        }

        return null;
    }

    private static function ledgerDirectory(): string
    {
        return storage_path('logs/scheduler-evidence');
    }

    private static function outputDirectory(): string
    {
        return storage_path('logs/scheduler-output');
    }

    private static function localTime(?CarbonInterface $at = null): CarbonImmutable
    {
        return CarbonImmutable::instance($at ?? now())->setTimezone(self::TIMEZONE);
    }

    private static function assertKnownJob(string $job): void
    {
        if (!isset(self::JOBS[$job])) {
            throw new \InvalidArgumentException("Unknown scheduler evidence job: {$job}");
        }
    }
}
