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
        $this->info("finalized={$r['finalized']} voided={$r['voided']} skipped={$r['skipped']}");

        return self::SUCCESS;
    }
}
