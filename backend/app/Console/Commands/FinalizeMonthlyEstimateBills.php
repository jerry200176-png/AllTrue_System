<?php

namespace App\Console\Commands;

use App\Services\Billing\MonthlyEstimateFinalizer;
use Illuminate\Console\Command;

class FinalizeMonthlyEstimateBills extends Command
{
    protected $signature = 'billing:finalize-monthly-estimates';

    protected $description = 'Turn each monthly 預估 bill whose month has ended into the formal bill (held lessons, due in 7 days)';

    public function handle(MonthlyEstimateFinalizer $finalizer): int
    {
        $r = $finalizer->run();
        $this->info("finalized={$r['finalized']} voided={$r['voided']} skipped={$r['skipped']} waiting={$r['waiting']} failed={$r['failed']}");
        foreach ($finalizer->manual as $courseId => $why) {
            $this->warn("月結預估帳單未結算：course {$courseId}，{$why}");
        }
        foreach ($finalizer->waiting as $courseId => $count) {
            $this->warn("月結有課未點名，帳單還沒出：course {$courseId}，{$count} 堂未點名"); // staff mark attendance; the next run bills it
        }

        // A bill that threw stays an estimate nobody can collect: report the run as failed so scheduler evidence shows it.
        return $r['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
