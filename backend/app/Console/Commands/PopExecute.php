<?php

namespace App\Console\Commands;

use App\Operations\Inapp\InappStandingPolicy;
use App\Operations\PackageTotalCutStandingPolicy;
use App\Operations\PopOperationService;
use Illuminate\Console\Command;

/** Local Pi adapter. Approval and execution policy remain in PopOperationService. */
final class PopExecute extends Command
{
    protected $signature = 'pop:execute-approved {--request= : Optional approved request UUID} {--phase=execute : Explicit supported recovery phase: verify or rollback}';

    protected $description = 'Execute one approved POP operation locally on the production host';

    public function handle(PopOperationService $service, InappStandingPolicy $standingPolicy, PackageTotalCutStandingPolicy $totalCutPolicy): int
    {
        if ($this->option('phase') === 'execute') {
            try {
                // ADR-POP-015: decide pending in-app requests first (no-op while the flag is off). IDs only.
                $this->line(json_encode(['standing_policy' => $standingPolicy->approvePending($service)], JSON_THROW_ON_ERROR));
            } catch (\Throwable $exception) {
                report($exception); // a policy failure approves nothing; the executor still runs human-approved work
            }
            try {
                // FSD-2026-12-30-PACKAGE-TOTAL-CUT: the same for package-total-sessions-adjust (no-op while its switches are off). IDs only.
                $this->line(json_encode(['package_total_cut_policy' => $totalCutPolicy->approvePending($service)], JSON_THROW_ON_ERROR));
            } catch (\Throwable $exception) {
                report($exception); // as above: nothing approved, human-approved work still runs
            }
        }
        try {
            $result = $service->runApprovedLocally($this->option('request') ?: null, (string) $this->option('phase'));
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            if (! ($result['ok'] ?? false)) {
                // #4820: name the request in the alert; the scheduler's output file is overwritten next minute. IDs only.
                report(new \RuntimeException('POP failed closed: ' . json_encode($result, JSON_UNESCAPED_SLASHES)));

                return self::FAILURE;
            }

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('POP failed closed. See the execution record or server log for the correlation id.');

            return self::FAILURE;
        }
    }
}
