<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression guard for reconcile:nightly (App\Console\Commands\NightlyReconcile).
 *
 * The command compares StudentClass.UsedSessions with the same attendance,
 * completed-session, orphan-LearningRecord, ledger, and fractional-minute
 * semantics used by SessionDeductionService::recomputeCounters(). It previously
 * used ClassSession status alone and therefore reported valid legacy/partial
 * deductions as drift. Before that, it also filtered on a non-existent
 * ClassSession.VoidedAt column and crashed when the scheduler invoked it.
 *
 * Assertions read the JSON report the command always writes, because Laravel 8
 * lacks expectsOutputToContain and the first Artisan call under RefreshDatabase
 * can swallow console output.
 */
class NightlyReconcileTest extends TestCase
{
    use RefreshDatabase;

    public function test_reconcile_runs_without_missing_column_error(): void
    {
        // The mere existence of ClassSession rows with attended status is enough
        // to exercise the aggregate query that used to reference VoidedAt.
        $courseId = $this->bootstrapCourse(2, 1);
        $this->attendedSession($courseId, Carbon::now()->subDays(1)->toDateString());

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertNotNull($this->readReport(), 'Reconcile report should be written');
    }

    public function test_reconcile_flags_used_sessions_mismatch(): void
    {
        // Recorded UsedSessions = 2 but only 1 attended session exists -> mismatch.
        $courseId = $this->bootstrapCourse(4, 2);
        $this->attendedSession($courseId, Carbon::now()->subDays(2)->toDateString());

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $report = $this->readReport();
        $this->assertSame(1, $report['mismatch_count']);
        $this->assertSame($courseId, $report['mismatches'][0]['student_class_id']);
        $this->assertSame(2, $report['mismatches'][0]['recorded_used']);
        $this->assertSame(1, $report['mismatches'][0]['actual_attended']);
        $this->assertSame('counter_overstated', $report['mismatches'][0]['category']);
        $this->assertSame(['counter_overstated' => 1], $report['cause_counts']);
    }

    /** #6627: closed and ended more than 60 days ago is history, with its own number; a contract that is still running is not. */
    public function test_reconcile_keeps_settled_contracts_out_of_the_daily_number(): void
    {
        $past = now()->subDays(61)->toDateString();
        $contract = function (array $state): int {
            $id = $this->bootstrapCourse(4, 2);
            StudentClass::whereKey($id)->update($state);

            return $id;
        };
        $stopped = $contract(['Stop' => 1, 'closed_reason' => 'settled', 'EndDate' => $past]);
        // Usage-locked but never stopped: this one used to be in the daily number.
        $locked = $contract(['closed_reason' => 'usage_settled', 'EndDate' => $past]);
        $running = $contract(['EndDate' => $past]);
        $justEnded = $contract(['closed_reason' => 'usage_settled', 'EndDate' => now()->subDays(60)->toDateString()]);
        $taughtLater = $contract(['EndDate' => $past]);
        $this->attendedSession($taughtLater, now()->subDays(5)->toDateString()); // before the lock, which refuses new lessons
        StudentClass::whereKey($taughtLater)->update(['closed_reason' => 'usage_settled']);
        $noEndDate = $contract(['closed_reason' => 'usage_settled', 'EndDate' => null]);

        $this->artisan('reconcile:nightly', ['--dry-run' => true])->assertExitCode(0);

        $report = $this->readReport();
        $this->assertSame([$running, $justEnded, $taughtLater, $noEndDate], array_column($report['mismatches'], 'student_class_id'));
        $this->assertSame([4, 2, 5], [$report['mismatch_count'], $report['settled_contract_count_mismatch'], $report['total_checked']]);

        $service = app(\App\Services\SessionDeductionMismatches::class);
        $rows = $service->closed(1)['settled'];
        $this->assertSame([[$stopped, $locked], [$past, $past]], [array_column($rows, 'student_class_id'), array_column($rows, 'ended_on')]);
        $this->assertSame(['settled' => [], 'stopped_other' => 0], $service->closed(2));
    }

    /** Only closed contracts differ: the live number is 0, and neither the console nor the scheduler evidence may read as all clear. */
    public function test_reconcile_with_only_closed_mismatches_does_not_look_all_clear(): void
    {
        foreach ([now()->subDays(61)->toDateString(), now()->subDays(60)->toDateString(), null] as $endDate) {
            StudentClass::whereKey($this->bootstrapCourse(4, 2))->update(['Stop' => 1, 'closed_reason' => 'settled', 'EndDate' => $endDate]);
        }

        \Illuminate\Support\Facades\Artisan::call('reconcile:nightly', ['--dry-run' => true]);
        $output = \Illuminate\Support\Facades\Artisan::output();

        $report = $this->readReport();
        $this->assertSame([0, 1, 2], [$report['mismatch_count'], $report['settled_contract_count_mismatch'], $report['stopped_contract_other_mismatch']]);
        $this->assertStringNotContainsString('All UsedSessions match', $output);
        $this->assertStringContainsString('Live contracts match', $output);

        $job = $this->evidence($output);
        $this->assertSame([0, 1, 2], [$job['observed_result']['mismatch_count'], $job['observed_result']['settled_contract_count_mismatch'],
            $job['observed_result']['stopped_contract_other_mismatch']]);
        $this->assertSame(['succeeded', false], [$job['status'], $job['zero_work']]);
        $this->assertSame(3, $job['processed_count']);
    }

    /** The closed-contract line is missing (a log from before it existed, or cut short) or malformed: unknown, never zero work. */
    public function test_scheduler_evidence_without_closed_counts_is_unknown_not_zero(): void
    {
        $head = "Checked: 3 courses | Mismatches: 0 | Report: /x\n";
        foreach (["Causes: []\n", '', "Closed contracts: Historical: 4", "Closed contracts: Historical: x | Recent or undated: 0\nCauses: []\n"] as $rest) {
            $job = $this->evidence($head . $rest);
            $this->assertSame(['succeeded', 'succeeded', false, null, 0, null, null], [$job['status'], $job['run_status'], $job['zero_work'], $job['processed_count'],
                $job['observed_result']['mismatch_count'], $job['observed_result']['settled_contract_count_mismatch'],
                $job['observed_result']['stopped_contract_other_mismatch']], $rest);
        }
        // All three numbers known and 0 is the only zero.
        $job = $this->evidence($head . "Closed contracts: Historical: 0 | Recent or undated: 0\nCauses: []\n");
        $this->assertSame(['succeeded_with_zero_work', true, 0], [$job['status'], $job['zero_work'], $job['processed_count']]);
    }

    /** @return array<string, mixed> what the scheduler evidence says about this output */
    private function evidence(string $output): array
    {
        $date = \Carbon\CarbonImmutable::parse('2037-02-03 04:30:00', 'Asia/Taipei');
        $path = \App\Support\SchedulerEvidence::outputPath('reconcile-nightly', $date);
        @mkdir(dirname($path), 0775, true);
        try {
            file_put_contents($path, $output);
            \App\Support\SchedulerEvidence::recordCompletion('reconcile-nightly', 'success', $date);

            return \App\Support\SchedulerEvidence::summarize($date->toDateString())['jobs']['reconcile-nightly'];
        } finally {
            @unlink($path);
            @unlink(\App\Support\SchedulerEvidence::ledgerPath($date));
        }
    }

    public function test_reconcile_reports_no_mismatch_when_counts_align(): void
    {
        $courseId = $this->bootstrapCourse(2, 2);
        $this->attendedSession($courseId, Carbon::now()->subDays(2)->toDateString());
        $this->attendedSession($courseId, Carbon::now()->subDays(3)->toDateString());

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame(0, $this->readReport()['mismatch_count']);
    }

    public function test_reconcile_accepts_deducted_attendance_without_completed_session_status(): void
    {
        $courseId = $this->bootstrapCourse(4, 1);
        $course = StudentClass::findOrFail($courseId);

        StudentSignIn::create([
            'StudentClassID' => $courseId,
            'StudentID' => $course->StudentID,
            'SignInDT' => now()->subDay(),
            'MDT' => now(),
            'Status' => 'present',
            'SessionDeducted' => true,
        ]);

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame(0, $this->readReport()['mismatch_count']);
    }

    public function test_reconcile_uses_fractional_ledger_rounding_for_partial_makeup(): void
    {
        $courseId = $this->bootstrapCourse(6, 1);

        SessionDeductionLedger::create([
            'student_class_id' => $courseId,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'minutes' => 90,
        ]);

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame(0, $this->readReport()['mismatch_count']);
    }

    public function test_reconcile_classifies_ledger_evidence_ahead_of_counter(): void
    {
        $courseId = $this->bootstrapCourse(6, 0);

        SessionDeductionLedger::create([
            'student_class_id' => $courseId,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'minutes' => null,
        ]);

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $report = $this->readReport();
        $this->assertSame('ledger_ahead', $report['mismatches'][0]['category']);
        $this->assertSame(['ledger_ahead' => 1], $report['cause_counts']);
    }

    public function test_reconcile_flags_positive_usage_artifact_on_cancelled_session(): void
    {
        $courseId = $this->bootstrapCourse(8, 7);
        $sessions = [];
        for ($i = 1; $i <= 6; $i++) {
            $sessions[] = $this->attendedSession($courseId, Carbon::now()->subDays(10 + $i)->toDateString());
        }
        $cancelled = ClassSession::create([
            'StudentClassID' => $courseId,
            'SessionDate' => Carbon::now()->subDays(20)->toDateString(),
            'StartTime' => '16:00',
            'EndTime' => '18:00',
            'Status' => 'cancelled',
        ]);
        $sessions[] = $cancelled;

        foreach ($sessions as $session) {
            SessionDeductionLedger::create([
                'student_class_id' => $courseId,
                'class_session_id' => $session->id,
                'event_type' => 'deduct',
                'source' => 'attendance',
            ]);
        }

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $report = $this->readReport();
        $this->assertSame(1, $report['mismatch_count']);
        $this->assertSame('source_conflict', $report['mismatches'][0]['category']);
        $this->assertSame(['source_conflict' => 1], $report['cause_counts']);
    }

    public function test_reconcile_does_not_report_zero_count_difference_for_cancelled_artifact(): void
    {
        $courseId = $this->bootstrapCourse(8, 0);
        $sessionId = DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseId,
            'SessionDate' => Carbon::now()->subDay()->toDateString(),
            'StartTime' => '16:00',
            'EndTime' => '18:00',
            'Status' => 'cancelled',
        ]);
        DB::table('LearningRecord')->insert([
            'StudentClassID' => $courseId,
            'ClassSessionID' => $sessionId,
            'TeacherID' => 1,
            'Content' => '',
            'Subject' => '數學',
            'SessionDate' => Carbon::now()->subDay()->toDateString(),
            'StartTime' => '16:00',
            'EndTime' => '18:00',
            'Status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $report = $this->readReport();
        $this->assertSame(0, $report['mismatch_count']);
        $this->assertSame([], $report['mismatches']);
    }

    public function test_reconcile_classifies_fractional_minute_drift(): void
    {
        $courseId = $this->bootstrapCourse(6, 0);

        SessionDeductionLedger::create([
            'student_class_id' => $courseId,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'minutes' => 90,
        ]);

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $report = $this->readReport();
        $this->assertSame(1, $report['mismatches'][0]['expected_used']);
        $this->assertSame('partial_minutes', $report['mismatches'][0]['category']);
    }

    public function test_reconcile_classifies_attendance_beyond_contract_cap(): void
    {
        $courseId = $this->bootstrapCourse(2, 1);
        $this->attendedSession($courseId, Carbon::now()->subDays(2)->toDateString());
        $this->attendedSession($courseId, Carbon::now()->subDays(3)->toDateString());
        $this->attendedSession($courseId, Carbon::now()->subDays(4)->toDateString());

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $report = $this->readReport();
        $this->assertSame(2, $report['mismatches'][0]['expected_used']);
        $this->assertSame(3, $report['mismatches'][0]['actual_attended']);
        $this->assertSame('contract_cap', $report['mismatches'][0]['category']);
    }

    public function test_live_reconcile_notifies_actual_super_admin_role_without_internal_ids(): void
    {
        User::create([
            'LoginName' => 'nr-super-' . uniqid(), 'Name' => '系統管理員', 'PSW' => 'secret',
            'type' => 'S', 'phone' => '0922000001', 'MustChangePassword' => false,
        ]);
        $courseId = $this->bootstrapCourse(4, 2);
        $this->attendedSession($courseId, Carbon::now()->subDays(2)->toDateString());

        $this->artisan('reconcile:nightly')
            ->assertExitCode(0);

        $notification = DB::table('Notifications')
            ->where('SourceKey', 'nightly_reconcile:' . now()->toDateString())
            ->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('已用堂數高於現有證據 1 筆', $notification->Body);
        $this->assertStringContainsString('不是學費', $notification->Body);
        $this->assertStringNotContainsString('Course #', $notification->Body);
    }

    public function test_dry_run_does_not_replace_the_live_report(): void
    {
        $courseId = $this->bootstrapCourse(4, 2);
        $this->attendedSession($courseId, Carbon::now()->subDays(2)->toDateString());
        @unlink($this->reportPath(false));
        @unlink($this->reportPath(true));

        $this->artisan('reconcile:nightly')->assertExitCode(0);
        $live = (string) file_get_contents($this->reportPath(false));

        $this->artisan('reconcile:nightly', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame($live, (string) file_get_contents($this->reportPath(false)));
        $this->assertSame('live', $this->readReport(false)['mode']);
        $this->assertSame('dry-run', $this->readReport(true)['mode']);
    }

    public function test_partial_minutes_applies_only_to_count_mode_courses(): void
    {
        // A date-mode course never converts minutes to sessions, so a
        // nonstandard-minute ledger row cannot explain its counter gap.
        $courseId = $this->bootstrapCourse(6, 0, 'date');

        SessionDeductionLedger::create([
            'student_class_id' => $courseId,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'minutes' => 90,
        ]);

        $this->artisan('reconcile:nightly', ['--dry-run' => true])
            ->assertExitCode(0);

        $report = $this->readReport();
        $this->assertSame($courseId, $report['mismatches'][0]['student_class_id']);
        $this->assertNotSame('partial_minutes', $report['mismatches'][0]['category']);
        $this->assertSame('ledger_ahead', $report['mismatches'][0]['category']);
    }

    public function test_every_mismatch_beyond_the_200_row_summary_is_stored_without_names(): void
    {
        // Counter says 2 used, no evidence exists -> one mismatch per course.
        $ids = [];
        for ($i = 0; $i < 205; $i++) {
            $ids[] = $this->bootstrapCourse(4, 2);
        }
        $rowsPath = storage_path('logs/nightly-reconcile-rows-dryrun-' . now()->format('Ymd') . '.json');
        @unlink($rowsPath);

        $this->artisan('reconcile:nightly', ['--dry-run' => true])->assertExitCode(0);

        $report = $this->readReport();
        $this->assertSame(205, $report['mismatch_count']);
        $this->assertCount(200, $report['mismatches']);

        $raw = (string) file_get_contents($rowsPath);
        $rows = json_decode($raw, true);
        $this->assertSame($report['checked_at'], $rows['checked_at']);
        $this->assertSame(205, $rows['mismatch_count']);
        $stored = array_column($rows['mismatches'], 'student_class_id');
        sort($stored);
        $this->assertSame($ids, $stored);
        // The summary's 200 rows are the head of the full list, in order.
        $this->assertSame($report['mismatches'], array_slice($rows['mismatches'], 0, 200));
        $this->assertStringNotContainsString('對帳測試', $raw);
        $this->assertStringNotContainsString('student_name', $raw);
        @unlink($rowsPath);
    }

    public function test_failed_rows_file_write_fails_the_run(): void
    {
        $this->bootstrapCourse(4, 2);
        $rowsPath = storage_path('logs/nightly-reconcile-rows-dryrun-' . now()->format('Ymd') . '.json');
        @unlink($rowsPath);
        // A directory at the target path makes file_put_contents fail.
        mkdir($rowsPath);

        try {
            $this->artisan('reconcile:nightly', ['--dry-run' => true])->assertExitCode(1);
        } finally {
            @rmdir($rowsPath);
        }

        // The summary report is still written for the panel's fallback.
        $this->assertSame(1, $this->readReport()['mismatch_count']);
    }

    /** #4068: a held Cache lock must skip overlapping publish (scheduled + manual). */
    public function test_overlapping_run_skips_when_lock_held(): void
    {
        $this->bootstrapCourse(4, 2);
        $lock = \Illuminate\Support\Facades\Cache::lock('reconcile:nightly:dry-run', 30);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('reconcile:nightly', ['--dry-run' => true])
                ->expectsOutput('Another reconcile:nightly is already running; skipping overlapping publish.')
                ->assertExitCode(0);
        } finally {
            $lock->release();
        }
    }

    // ── Helpers ──

    /** Most tests run --dry-run, which writes its own preview file (#3945). */
    private function readReport(bool $dryRun = true): ?array
    {
        $path = $this->reportPath($dryRun);
        if (!is_file($path)) {
            return null;
        }
        return json_decode((string) file_get_contents($path), true);
    }

    private function reportPath(bool $dryRun): string
    {
        return storage_path('logs/' . ($dryRun ? 'nightly-reconcile-dryrun-' : 'nightly-reconcile-') . now()->format('Ymd') . '.json');
    }

    private function bootstrapCourse(int $sessionCount, int $usedSessions, string $scheduleMode = 'count'): int
    {
        $teacher = User::create([
            'LoginName' => 'nr-teacher-' . uniqid(), 'Name' => '老師', 'PSW' => 'secret',
            'type' => 'T', 'phone' => '0922000000', 'MustChangePassword' => false,
        ]);
        $student = Student::create([
            'name' => '對帳測試', 'CampusID' => 1, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $teacher->id, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-03-01', 'TotalHours' => 40, 'Memo' => 'nr-test',
            'Paid' => 0, 'Stop' => 0, 'ScheduleMode' => $scheduleMode,
            'SessionCount' => $sessionCount, 'RemainingSessions' => max(0, $sessionCount - $usedSessions),
            'UsedSessions' => $usedSessions,
            'SessionDuration' => 120, 'ClassType' => 'one_on_one',
            'MDate' => now(), 'Rate' => 500,
        ]);
        return (int) $course->ID;
    }

    private function attendedSession(int $courseId, string $date): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $courseId,
            'SessionDate' => $date,
            'StartTime' => '16:00',
            'EndTime' => '18:00',
            'Status' => 'attended',
            'Note' => '',
        ]);
    }
}
