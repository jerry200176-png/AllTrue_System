<?php

// ABOUTME: Weekly correction list of the standing rule for package-total-sessions-adjust, and the entry that records a spot-check verdict.
// ABOUTME: Read-only without options. With --request and --result it stores one verdict; a `fail` switches the standing rule off.

namespace App\Console\Commands;

use App\Operations\PackageTotalCutStandingPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** FSD-2026-12-30-PACKAGE-TOTAL-CUT clauses 10 and 11. Output is ids and counts only, never a name. */
final class PopPackageTotalCutReview extends Command
{
    protected $signature = 'pop:package-total-cut-review {--request= : Request UUID of the sampled run} {--result= : pass or fail}';

    protected $description = 'List last week\'s standing-approved package total cuts, or record a spot-check verdict for one';

    public function handle(PackageTotalCutStandingPolicy $policy): int
    {
        $request = $this->option('request');
        $result = $this->option('result');
        if ($request === null && $result === null) {
            $this->line(json_encode(['active' => $policy->active(), 'tripped' => $policy->tripped()] + $policy->weeklyCorrections(), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        // Both or neither, and nothing but the two verdicts: a typo must not be read as "pass".
        if (!is_string($request) || !Str::isUuid($request) || !in_array($result, ['pass', 'fail'], true)) {
            $this->error('Give --request=<uuid> and --result=pass|fail together.');

            return self::FAILURE;
        }
        try {
            $policy->recordSpotCheck($request, $result === 'pass');
        } catch (\RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->line(json_encode(['request_id' => $request, 'result' => $result, 'active' => $policy->active()], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
