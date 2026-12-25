<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Services\SessionDeductionMismatches;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class NightlyReconcile extends Command
{
    protected $signature = 'reconcile:nightly
                            {--dry-run : Preview only, no DB writes or alerts}
                            {--threshold=0 : Minimum discrepancy count to trigger alert}';

    protected $description = 'Nightly session-count check: compare StudentClass.UsedSessions with SessionDeductionService (not bank/tuition). Alert only; never rewrite counters.';

    public function handle(): int
    {
        $dryRun    = (bool) $this->option('dry-run');
        $threshold = max(0, (int) $this->option('threshold'));

        // #4068: serialize overlapping scheduled + manual runs so summary/rows
        // files share one checked_at (Laravel Cache::lock — same idea as
        // schedule withoutOverlapping, but also covers artisan manual runs).
        $lock = null;
        $lockKey = $dryRun ? 'reconcile:nightly:dry-run' : 'reconcile:nightly:live';
        try {
            $lock = Cache::lock($lockKey, 600);
            if (!$lock->get()) {
                $this->warn('Another reconcile:nightly is already running; skipping overlapping publish.');
                return self::SUCCESS;
            }
        } catch (LockTimeoutException $e) {
            $this->warn('Another reconcile:nightly is already running; skipping overlapping publish.');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            // Cache store without lock support: continue unlocked rather than fail the job.
            report($e);
            $lock = null;
        }

        try {
            return $this->runReconcile($dryRun, $threshold);
        } finally {
            if ($lock instanceof Lock) {
                $lock->release();
            }
        }
    }

    /**
     * Write JSON via temp file + rename so concurrent readers never observe a
     * truncated publish. Returns false when encoding or write fails.
     */
    /** @param string|false|null $json */
    private function publishJsonAtomically(string $path, $json): bool
    {
        if (!is_string($json)) {
            return false;
        }
        $tmp = $path . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $json) === false) {
            @unlink($tmp);

            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    private function runReconcile(bool $dryRun, int $threshold): int
    {
        if (!DB::getSchemaBuilder()->hasTable('StudentClass') || !DB::getSchemaBuilder()->hasTable('ClassSession')) {
            $this->warn('Required tables missing; skipping.');
            return self::SUCCESS;
        }

        $service = app(SessionDeductionMismatches::class);
        ['checked' => $checked, 'mismatches' => $mismatches] = $service->live($threshold);
        // Closed and ended more than 60 days ago: history, kept out of the daily number (#6627).
        ['settled' => $settled, 'stopped_other' => $stoppedOther] = $service->closed(null, $threshold);
        $settledCount = count($settled);
        $causeCounts = array_count_values(array_column($mismatches, 'category'));
        ksort($causeCounts);

        $total      = count($mismatches);
        $checkedAt  = now()->toDateTimeString();

        $payload = [
            'checked_at'  => $checkedAt,
            'mode'        => $dryRun ? 'dry-run' : 'live',
            'threshold'   => $threshold,
            'total_checked' => $checked,
            'mismatch_count' => $total,
            'settled_contract_count_mismatch' => $settledCount,
            'stopped_contract_other_mismatch' => $stoppedOther,
            'cause_counts' => $causeCounts,
            'mismatches'  => array_slice($mismatches, 0, 200),
        ];

        // A dry-run preview gets its own file so it never replaces the scheduled
        // live report the admin panel reads (#3945).
        $reportPath = storage_path('logs/' . ($dryRun ? 'nightly-reconcile-dryrun-' : 'nightly-reconcile-') . now()->format('Ymd') . '.json');
        $reportJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        // Atomic publish: temp + rename so readers never see a half-written file
        // while an overlapping run is publishing (#4068).
        $this->publishJsonAtomically($reportPath, $reportJson);

        // Every mismatch row (IDs, counts and category only, no names) goes to a
        // compact per-day sibling file so the panel can page past the 200 rows
        // kept in the summary report (#4044). checked_at ties it to the report.
        $rowsPath = storage_path('logs/' . ($dryRun ? 'nightly-reconcile-rows-dryrun-' : 'nightly-reconcile-rows-') . now()->format('Ymd') . '.json');
        $rowsJson = json_encode([
            'checked_at'     => $checkedAt,
            'mode'           => $dryRun ? 'dry-run' : 'live',
            'mismatch_count' => $total,
            'mismatches'     => $mismatches,
        ], JSON_UNESCAPED_UNICODE);
        // Do not claim success when the complete row list could not be written:
        // rows past the first 200 would be unreachable (#4063 review). The panel
        // already falls back to the summary rows with complete=false.
        $rowsWritten = $this->publishJsonAtomically($rowsPath, $rowsJson);
        if (!$rowsWritten) {
            Log::error('nightly_reconcile_rows_write_failed', [
                'checked_at' => $checkedAt,
                'rows_path'  => $rowsPath,
                'json_error' => $rowsJson === false ? json_last_error_msg() : null,
            ]);
            $this->error("Could not write the complete mismatch rows file: {$rowsPath}");
        }

        Log::info('nightly_reconcile', [
            'checked_at'     => $checkedAt,
            'total_checked'  => $checked,
            'mismatch_count' => $total,
            'settled_contract_count_mismatch' => $settledCount,
            'stopped_contract_other_mismatch' => $stoppedOther,
            'cause_counts'   => $causeCounts,
            'report_path'    => $reportPath,
        ]);

        $this->line("Checked: {$checked} courses | Mismatches: {$total} | Report: {$reportPath}");
        // SchedulerEvidence reads this line; without it a run with only closed-contract mismatches would look all clear.
        $this->line("Closed contracts: Historical: {$settledCount} | Recent or undated: {$stoppedOther}");
        $this->line('Causes: ' . json_encode($causeCounts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($total === 0) {
            $this->info($settledCount + $stoppedOther === 0
                ? 'All UsedSessions match canonical expected_used.'
                : "Live contracts match canonical expected_used; {$settledCount} historical and {$stoppedOther} other closed contract(s) do not.");
            return $rowsWritten ? self::SUCCESS : self::FAILURE;
        }

        $this->warn("{$total} mismatch(es) found.");

        if (!$dryRun && $total > 0) {
            $this->alertSuperAdmin($total, $causeCounts);
        }

        return $rowsWritten ? self::SUCCESS : self::FAILURE;
    }

    private function causeLabel(string $category): string
    {
        return [
            'partial_minutes' => '部分時數換算',
            'contract_cap' => '使用紀錄超出合約堂數',
            'counter_overstated' => '已用堂數高於現有證據',
            'ledger_ahead' => '扣堂帳本領先計數器',
            'attendance_ahead' => '出勤或評量證據領先計數器',
            'source_conflict' => '課堂狀態與扣堂證據衝突',
        ][$category] ?? '待分類';
    }

    /** @param array<string,int> $causeCounts */
    private function alertSuperAdmin(int $count, array $causeCounts): void
    {
        if (!DB::table('User')->where('type', 'S')->exists()) {
            return;
        }

        $causeSummary = collect($causeCounts)->map(function (int $causeCount, string $category): string {
            return $this->causeLabel($category) . " {$causeCount} 筆";
        })->implode('、');

        $title = "⚠ 夜間堂數對帳：{$count} 筆課程異常";
        $body  = "已用堂數與權威扣堂口徑不一致（不是學費／銀行勾稽）。分類：{$causeSummary}。請開啟「夜間堂數對帳」面板檢視；資料修復需另走核准與回滾流程。";

        try {
            Notification::query()->updateOrCreate(
                ['SourceKey' => 'nightly_reconcile:' . now()->toDateString()],
                [
                    'CampusID' => null,
                    'Type' => 'system_alert',
                    'Severity' => 'high',
                    'Title' => $title,
                    'Body' => $body,
                    'SourceType' => 'nightly_reconcile',
                    'SourceID' => now()->toDateString(),
                    'Payload' => ['cause_counts' => $causeCounts],
                    'OccurredAt' => now(),
                    'ResolvedAt' => null,
                ]
            );
        } catch (\Exception $e) {
            Log::error('nightly_reconcile_notify_failed: ' . $e->getMessage());
        }
    }
}
