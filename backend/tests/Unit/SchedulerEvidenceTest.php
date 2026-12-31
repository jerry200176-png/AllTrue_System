<?php

namespace Tests\Unit;

use App\Support\SchedulerEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class SchedulerEvidenceTest extends TestCase
{
    private CarbonImmutable $date;

    protected function setUp(): void
    {
        parent::setUp();
        $this->date = CarbonImmutable::parse('2037-01-02 04:30:00', SchedulerEvidence::TIMEZONE);
        $this->cleanArtifacts();
        SchedulerEvidence::ensureDirectories();
    }

    protected function tearDown(): void
    {
        $this->cleanArtifacts();
        parent::tearDown();
    }

    public function test_summary_requires_one_successful_execution_and_parseable_output_for_every_job(): void
    {
        foreach (SchedulerEvidence::jobs() as $job => $definition) {
            file_put_contents(SchedulerEvidence::outputPath($job, $this->date), $this->outputFor($job));
            SchedulerEvidence::recordCompletion($job, 'success', $this->date);
        }

        $summary = SchedulerEvidence::summarize($this->date->toDateString());

        $this->assertTrue($summary['execution_healthy']);
        $this->assertTrue($summary['healthy']);
        $this->assertSame('succeeded', $summary['jobs']['reconcile-nightly']['status']);
        $this->assertSame(
            ['attendance_ahead' => 2, 'ledger_ahead' => 1],
            $summary['jobs']['reconcile-nightly']['observed_result']['cause_counts']
        );
        $this->assertSame(0, $summary['jobs']['bugs-verify-reproductions']['observed_result']['regressed']);
        $this->assertSame(
            ['key' => 'package_month_bill_line_vs_held_lessons', 'count' => 2, 'state' => 'OPEN', 'truncated' => true],
            $summary['jobs']['bugs-verify-reproductions']['observed_result']['conditions'][1]
        );
        $this->assertSame('succeeded_with_zero_work', $summary['jobs']['learning-records-backfill-missing']['status']);
        $this->assertSame(0, $summary['jobs']['learning-records-backfill-missing']['observed_result']['affected_rows']);
        $this->assertSame(3, $summary['jobs']['sessions-generate-forward']['observed_result']['sessions_created']);
        $this->assertSame(12, $summary['jobs']['ops-business-digest']['observed_result']['revenue_at_risk_sessions']);
        $this->assertSame(44, $summary['jobs']['ops-business-digest']['observed_result']['coverage_next_7d']);
        $this->assertSame('succeeded_with_zero_work', $summary['jobs']['teacher-signin-close-orphans']['status']);
        $timeout = $summary['jobs']['bugs-reporter-timeout'];
        $this->assertSame('succeeded', $timeout['status']);
        $this->assertSame(3, $timeout['processed_count']);
        $this->assertSame(['affected_rows' => 3], $timeout['observed_result']);
        $this->assertNotSame(
            $summary['jobs']['teacher-signin-close-orphans']['status'],
            'no_run',
            'zero-work must not be conflated with no-run'
        );
    }

    public function test_course_preview_exposes_only_aggregate_evidence_and_still_reads_older_runs(): void
    {
        $job = 'courses-auto-close-finished';
        SchedulerEvidence::recordCompletion($job, 'success', $this->date);
        $result = function (string $line, string $ending = "\n") use ($job) {
            file_put_contents(SchedulerEvidence::outputPath($job, $this->date), $line . $ending);
            return SchedulerEvidence::summarize($this->date->toDateString())['jobs'][$job];
        };
        $old = $result('closed=1 checked=2 failed=0 dry_run=1 ids=2456');
        $this->assertSame(['affected_rows' => 1], $old['observed_result']);
        $empty = $result('closed=0 checked=2 failed=0 dry_run=1 zero_fee=0 legacy_flag=0 invoice=0 other=0 ids=');
        $this->assertSame('succeeded_with_zero_work', $empty['status']);
        $this->assertSame(0, $empty['processed_count']);
        $this->assertSame(2, $empty['observed_result']['checked']);
        $line = 'closed=4 checked=5 failed=0 dry_run=1 zero_fee=1 legacy_flag=2 invoice=1 other=0 ids=71,72,73,74';
        $fresh = $result($line);
        $this->assertSame('succeeded', $fresh['status']);
        $this->assertSame('succeeded', $result($line, "\r\n")['status']);
        // A broken final ID (74 -> 7) still passes a count-only check.
        $this->assertSame('unknown', $result(substr($line, 0, -1), '')['status']);
        $this->assertSame(4, $fresh['processed_count']);
        $this->assertSame([
            'affected_rows' => 4, 'checked' => 5,
            'preview_by_payment' => ['zero_fee' => 1, 'legacy_flag' => 2, 'invoice' => 1, 'other' => 0],
        ], $fresh['observed_result']);
        foreach ([
            str_replace('invoice=1', 'invoice=0', $line),
            str_replace('checked=5', 'checked=3', $line),
            str_replace('failed=0', 'failed=1', $line),
            str_replace('other=0 ', '', $line),
            str_replace('dry_run=1 ', '', $line),
            str_replace('73,74', '73', $line),
            str_replace('73,74', '73,73', $line),
            $line . "\n" . $line,
        ] as $incomplete) {
            $this->assertSame('unknown', $result($incomplete)['status']);
        }
    }

    public function test_attachment_cleanup_counts_verified_storage_work_and_keeps_old_results_readable(): void
    {
        $job = 'privacy-prune-logs';
        $rows = "Pruned 0 rows (login=0, reset=0, binding=0, chat=0).\n";
        SchedulerEvidence::recordCompletion($job, 'success', $this->date);
        $read = function (string $output) use ($job) {
            file_put_contents(SchedulerEvidence::outputPath($job, $this->date), $output);

            return SchedulerEvidence::summarize($this->date->toDateString())['jobs'][$job];
        };
        $this->assertSame(['affected_rows' => 0], $read($rows)['observed_result']);
        // #6468, #6440: the same lines PruneSystemLogsTest pins as the command's real output; older logs lack one count or both.
        $this->assertSame(['affected_rows' => 0], $read("Pruned 0 rows (login=0, assistant=0, reset=0, binding=0, line=0, chat=0).\n")['observed_result']);
        $this->assertSame(['affected_rows' => 7], $read("Pruned 7 rows (login=1, assistant=1, reset=1, binding=1, line=2, chat=1).\n")['observed_result']);
        // #1442: the line the command prints now, also with nothing to delete.
        $none = $read("Pruned 0 rows (login=0, assistant=0, reset=0, binding=0, line=0, binding_requests=0, chat=0).\n");
        $this->assertSame(['succeeded_with_zero_work', ['affected_rows' => 0]], [$none['status'], $none['observed_result']]);
        $this->assertSame(['affected_rows' => 10], $read("Pruned 10 rows (login=1, assistant=1, reset=1, binding=1, line=2, binding_requests=3, chat=1).\n")['observed_result']);
        $this->assertSame('unknown', $read("Pruned 7 rows (login=1, assistant=1, reset=1, binding=1, line=2, binding_requests=3, chat=1).\n")['status']);
        $this->assertSame(['affected_rows' => 6], $read("Pruned 6 rows (login=1, reset=1, binding=1, line=2, chat=1).\n")['observed_result']);
        $this->assertSame('unknown', $read("Pruned 6 rows (login=1, assistant=1, reset=1, binding=1, line=2, chat=1).\n")['status']);
        $this->assertSame('unknown', $read("Pruned 4 rows (login=1, reset=1, binding=1, line=2, chat=1).\n")['status']);
        $result = $read($rows."Storage privacy cleanup: migrated_attachments=2, orphan_avatars=1.\n");
        $this->assertSame('succeeded', $result['status']);
        $this->assertSame(3, $result['processed_count']);
        $this->assertSame(['affected_rows' => 0, 'migrated_attachments' => 2, 'orphan_avatars' => 1], $result['observed_result']);
    }

    public function test_failed_cleanup_only_discloses_consistent_aggregate_counts_and_remains_failed(): void
    {
        $job = 'privacy-prune-logs';
        SchedulerEvidence::recordCompletion($job, 'failed', $this->date);
        $read = function (string $output) use ($job) {
            file_put_contents(SchedulerEvidence::outputPath($job, $this->date), $output);
            $result = SchedulerEvidence::summarize($this->date->toDateString())['jobs'][$job];
            $this->assertSame('failed', $result['status']);
            $this->assertSame('failed', $result['run_status']);
            $this->assertNull($result['processed_count']);

            return $result['observed_result'];
        };
        $raw = "Legacy attachment failures: directory_unwritable=2, storage=1\n"
            ."Pruned 4 rows (login=1, reset=2, binding=1, chat=0).\n"
            ."Storage privacy cleanup: migrated_attachments=1, orphan_avatars=2.\n"
            ."Could not complete 3 file operation(s) (chat=0, migrate=3, avatars=0); kept for the next run.\n";
        $this->assertSame([
            'affected_rows' => 4, 'migrated_attachments' => 1, 'orphan_avatars' => 2,
            'attachment_failures' => ['directory_unwritable' => 2, 'storage' => 1],
        ], $read($raw));
        $this->assertSame([
            'affected_rows' => 4, 'attachment_failures' => ['directory_unwritable' => 2, 'storage' => 1],
        ], $read(str_replace("Storage privacy cleanup: migrated_attachments=1, orphan_avatars=2.\n", '', $raw)));
        $chatOnly = "Pruned 0 rows (login=0, reset=0, binding=0, chat=0).\n"
            ."Could not complete 1 file operation(s) (chat=1, migrate=0, avatars=0); kept for the next run.\n";
        $this->assertSame(['affected_rows' => 0, 'chat_failures' => 1], $read($chatOnly));
        $this->assertSame(['affected_rows' => 0, 'avatar_failures' => 1],
            $read(str_replace('chat=1, migrate=0, avatars=0', 'chat=0, migrate=0, avatars=1', $chatOnly)));
        $mixed = str_replace(['complete 3', 'chat=0, migrate=3, avatars=0'], ['complete 6', 'chat=1, migrate=3, avatars=2'], $raw);
        $this->assertSame([
            'affected_rows' => 4, 'migrated_attachments' => 1, 'orphan_avatars' => 2,
            'attachment_failures' => ['directory_unwritable' => 2, 'storage' => 1], 'chat_failures' => 1, 'avatar_failures' => 2,
        ], $read($mixed));
        $this->assertNull($read(str_replace(['complete 1', 'chat=1, migrate=0'], ['complete 0', 'chat=0, migrate=0'], $chatOnly)));
        $this->assertNull($read(str_replace('chat=1, migrate=0', 'chat=0, migrate=1', $chatOnly)));
        foreach ([
            '', rtrim($raw), $raw.$raw, 'synthetic-private-name'.$raw, $raw."extra\n",
            str_replace('storage=1', 'directory_unwritable=1', $raw),
            str_replace('storage=1', 'unknown=1', $raw),
            str_replace('storage=1', 'storage=01', $raw),
            str_replace('storage=1', 'storage=2', $raw),
            str_replace('migrate=3', 'migrate=4', $raw),
            str_replace('complete 3', 'complete 4', $raw),
            str_replace('avatars=2', 'avatars=1', $mixed),
            str_replace('login=1', 'login=0', $raw),
            str_replace('migrated_attachments=1, orphan_avatars=2', 'migrated_attachments=0, orphan_avatars=0', $raw),
            str_repeat('a', 5000).$raw,
        ] as $invalid) {
            $this->assertNull($read($invalid));
        }
    }

    public function test_summary_rejects_duplicate_or_failed_execution_evidence(): void
    {
        $job = 'rfid-prune-pending';
        file_put_contents(SchedulerEvidence::outputPath($job, $this->date), $this->outputFor($job));
        SchedulerEvidence::recordCompletion($job, 'success', $this->date);
        SchedulerEvidence::recordCompletion($job, 'success', $this->date->addMinute());

        $summary = SchedulerEvidence::summarize($this->date->toDateString());

        $this->assertFalse($summary['healthy']);
        $this->assertSame('partial', $summary['jobs'][$job]['status']);
    }

    public function test_missing_job_is_no_run_not_zero_work(): void
    {
        // Only seed one job — others past due must be no_run
        $job = 'rfid-prune-pending';
        file_put_contents(SchedulerEvidence::outputPath($job, $this->date), $this->outputFor($job));
        SchedulerEvidence::recordCompletion($job, 'success', $this->date);

        $summary = SchedulerEvidence::summarize($this->date->toDateString(), $this->date);

        $this->assertFalse($summary['execution_healthy']);
        $this->assertSame('no_run', $summary['jobs']['reconcile-nightly']['status']);
        $this->assertNotSame('succeeded_with_zero_work', $summary['jobs']['reconcile-nightly']['status']);
    }

    public function test_summary_exposes_per_job_evidence_age_and_observation_time(): void
    {
        $job = 'rfid-prune-pending';
        $observedAt = $this->date->addMinutes(30);
        file_put_contents(SchedulerEvidence::outputPath($job, $this->date), $this->outputFor($job));
        SchedulerEvidence::recordCompletion($job, 'success', $this->date);

        $summary = SchedulerEvidence::summarize($this->date->toDateString(), $observedAt);

        $this->assertSame($observedAt->toIso8601String(), $summary['observed_at']);
        $this->assertSame($this->date->toIso8601String(), $summary['jobs'][$job]['evidence_timestamp']);
        $this->assertSame(1800, $summary['jobs'][$job]['evidence_age_seconds']);
        $this->assertNull($summary['jobs']['reconcile-nightly']['evidence_timestamp']);
        $this->assertNull($summary['jobs']['reconcile-nightly']['evidence_age_seconds']);
    }

    public function test_every_observed_job_is_registered_once_with_private_output_and_taipei_timezone(): void
    {
        $events = app(Schedule::class)->events();

        foreach (SchedulerEvidence::jobs() as $job => $definition) {
            $matching = array_values(array_filter($events, static function ($event) use ($definition): bool {
                return str_contains($event->command, $definition['command']);
            }));

            $this->assertCount(1, $matching, "{$job} must be scheduled exactly once");
            $this->assertSame(SchedulerEvidence::TIMEZONE, $matching[0]->timezone);
            $this->assertStringContainsString('scheduler-output', $matching[0]->output);
        }
    }

    public function test_pop_executor_is_a_local_minute_schedule_with_private_output(): void
    {
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            static fn ($event): bool => str_contains($event->command, 'pop:execute-approved')
        ));

        $this->assertCount(1, $events);
        $this->assertSame(SchedulerEvidence::TIMEZONE, $events[0]->timezone);
        $this->assertFalse($events[0]->withoutOverlapping, 'POP uses its DB claim lock, not the shared FPM file cache');
        $this->assertSame('* * * * *', $events[0]->expression);
        $this->assertStringContainsString('pop-execute-approved.log', $events[0]->output);
    }

    public function test_reporter_timeout_is_single_daily_production_schedule_with_overlap_guard(): void
    {
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            static fn ($event): bool => str_contains($event->command, 'bugs:close-stale-resolved')
        ));

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertStringEndsWith(' bugs:close-stale-resolved --auto', $event->command);
        $this->assertSame('20 8 * * *', $event->expression);
        $this->assertSame(SchedulerEvidence::TIMEZONE, $event->timezone);
        $this->assertTrue($event->runsInEnvironment('production'));
        $this->assertFalse($event->runsInEnvironment('testing'));
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_nine_am_health_check_can_detect_a_missing_reporter_timeout_run(): void
    {
        $date = $this->date->toDateString();
        $beforeDeadline = SchedulerEvidence::summarize($date, $this->date->setTime(8, 49));
        $healthCheck = SchedulerEvidence::summarize($date, $this->date->setTime(9, 0));

        $this->assertSame('scheduled', $beforeDeadline['jobs']['bugs-reporter-timeout']['status']);
        $this->assertSame('no_run', $healthCheck['jobs']['bugs-reporter-timeout']['status']);
    }

    private function outputFor(string $job): string
    {
        $outputs = [
            'teacher-signin-close-orphans' => "Closed 0 orphan TeacherSingIn record(s).\n",
            'monthly-estimate-finalize' => "finalized=1 voided=0 skipped=0 waiting=0 failed=0\n",
            'reconcile-nightly' => "Checked: 3 courses | Mismatches: 3 | Report: /private/path\nCauses: {\"attendance_ahead\":2,\"ledger_ahead\":1}\n",
            'student-signin-close-orphans' => "Closed 0 orphan StudentSignIn record(s).\n",
            'rfid-prune-pending' => "Deleted 0 pending swipes.\n",
            'privacy-prune-logs' => "Pruned 0 rows (login=0, reset=0, binding=0, line=0, chat=0).\n",
            'learning-records-drift-check' => "Drift counts: {\"null_class_session_id\":0}\n",
            'sessions-audit-stranded' => "{\"as_of\":\"2037-01-02\",\"stranded_courses\":0,\"stranded_sessions\":0}\n",
            'sessions-generate-forward' => "=== EXECUTE sessions:generate-forward (horizon=4w, courses=2) ===\n---\ncourses_planned=1 courses_skipped=1 slots_planned=3 sessions_created=3\n",
            'learning-records-backfill-missing' => "learning-records:backfill-missing — total created: 0.\n",
            'learning-records-void-stale-leave' => "learning-records:void-stale-leave — total voided: 0.\n",
            'bugs-verify-reproductions' => "{\"regressed\":0,\"conditions\":[{\"key\":\"fixed-condition\",\"count\":0,\"state\":\"FIXED-OK\"},{\"key\":\"package_month_bill_line_vs_held_lessons\",\"count\":2,\"state\":\"OPEN\",\"truncated\":true}]}\n",
            'bindings-cleanup-orphans' => "orphan_bindings_deleted=0 anomaly_students=0\n",
            'exam-periods-fill-reference' => "filled=0 term=115-1 by_campus=1:0,2:0\n",
            'courses-auto-close-finished' => "closed=0 checked=0 failed=0 dry_run=1 ids=\n",
            'grade-promotion-scheduled-preview' => "{\"status\":\"skipped\",\"reason\":\"empty_campus_allowlist\"}\n",
            'teaching-campus-audit' => "{\"ok\":true,\"total_findings\":0,\"unpartnered_courses\":{\"count\":0,\"ids\":[]},\"room_campus_mismatch\":{\"count\":0,\"ids\":[]},\"teacher_unbound_at_teaching_campus\":{\"count\":0,\"ids\":[]},\"double_payroll_sessions\":{\"count\":0,\"ids\":[]}}\n",
            'bugs-reporter-timeout' => "bug #99 [resolved]: closed\ndone acted=3 skipped=1\n",
            'ops-business-digest' => <<<'OUTPUT'
                === AllTrue Business Digest — 2037-01-02 04:10:00 ===
                +----------------------------+-------+-----------------------------------------+
                | Signal                     | Value | Meaning                                 |
                +----------------------------+-------+-----------------------------------------+
                | revenue_at_risk_sessions   | 12    | prepaid sessions owed                   |
                | revenue_at_risk_amount     | 24000 | estimated NT$ owed                      |
                | unpaid_bills               | 2     | same count as the billing screen        |
                | awaiting_confirmation_bills | 1    | reported paid, not confirmed            |
                | retention_risk_students    | 5     | active students with no upcoming class  |
                | dq_attended_no_LR          | 0     | attended sessions with no record        |
                | dq_cross_sc_dup            | 1     | cross-contract duplicates               |
                | dq_remaining_divergent     | 7     | remaining session divergence            |
                | coverage_next_7d           | 44    | materialized sessions                   |
                +----------------------------+-------+-----------------------------------------+
                OUTPUT,
        ];

        return $outputs[$job];
    }

    private function cleanArtifacts(): void
    {
        $date = $this->date ?? CarbonImmutable::parse('2037-01-02', SchedulerEvidence::TIMEZONE);
        @unlink(SchedulerEvidence::ledgerPath($date));
        foreach (array_keys(SchedulerEvidence::jobs()) as $job) {
            @unlink(SchedulerEvidence::outputPath($job, $date));
        }
    }
}
