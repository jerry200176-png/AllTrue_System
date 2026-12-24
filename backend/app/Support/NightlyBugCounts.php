<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * #6591: the latest stored `bugs:verify-reproductions` result, for `health/detailed`.
 *
 * Reads the scheduler ledger and that run's output file; never runs the census. Only condition keys, counts and the
 * enforced flag leave this class: no labels, details, ids or paths. Anything missing or unreadable is `unavailable`.
 */
final class NightlyBugCounts
{
    private const JOB = 'bugs-verify-reproductions';
    /** Older runs than this are reported as unavailable; the reader applies its own, shorter freshness limit. */
    private const LOOKBACK_DAYS = 7;
    private const MAX_BYTES = 1048576;

    /** @return array{status:string,produced_at?:string,conditions?:list<array{key:string,count:int|null,enforced:bool}>} */
    public static function latest(): array
    {
        $today = CarbonImmutable::now(SchedulerEvidence::TIMEZONE);
        for ($back = 0; $back <= self::LOOKBACK_DAYS; $back++) {
            $day = $today->subDays($back);
            $producedAt = self::completedAt($day);
            if ($producedAt === null) {
                continue;
            }
            // The newest run decides: an unreadable one is not hidden behind an older good one.
            $conditions = $producedAt === false ? null : self::conditions(SchedulerEvidence::outputPath(self::JOB, $day));

            return $conditions === null
                ? ['status' => 'unavailable']
                : ['status' => 'available', 'produced_at' => $producedAt, 'conditions' => $conditions];
        }

        return ['status' => 'unavailable'];
    }

    /** Completion time of the day's last run; null = no run recorded, false = the ledger cannot be trusted. */
    private static function completedAt(CarbonImmutable $day): string|false|null
    {
        $path = SchedulerEvidence::ledgerPath($day);
        if (!is_file($path)) {
            return null;
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return false;
        }
        $found = null;
        foreach ($lines as $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry)) {
                return false;
            }
            if (($entry['job_key'] ?? $entry['job'] ?? null) === self::JOB) {
                $found = $entry['completed_at'] ?? false;
            }
        }
        if ($found === null) {
            return null;
        }
        try {
            return is_string($found) && $found !== '' ? CarbonImmutable::parse($found)->toIso8601String() : false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * One row per registered condition, in registry order; null when the stored result cannot be trusted.
     * count null = not measured: the run predates the condition, or its census crashed or was cut short at zero.
     *
     * @return list<array{key:string,count:int|null,enforced:bool}>|null
     */
    private static function conditions(string $path): ?array
    {
        $output = SchedulerEvidence::validatedBugOutput($path, self::MAX_BYTES, true);
        if ($output === null) {
            return null;
        }
        $enforced = array_fill_keys(SchedulerEvidence::BUG_ENFORCED_CODES, true);
        $counts = [];
        foreach (json_decode($output, true)['conditions'] as $row) {
            // The run's own flag must agree with the registry, so a downgraded condition cannot go quiet.
            if (($row['enforced'] ?? null) !== isset($enforced[$row['key']])) {
                return null;
            }
            $incomplete = ($row['census_error'] ?? 0) > 0 || ($row['truncated'] ?? false) || ($row['unevaluated'] ?? 0) > 0;
            $counts[$row['key']] = $row['count'] === 0 && $incomplete ? null : $row['count'];
        }

        return array_map(static fn (string $key): array => [
            'key' => $key, 'count' => $counts[$key] ?? null, 'enforced' => isset($enforced[$key]),
        ], SchedulerEvidence::BUG_CONDITION_CODES);
    }
}
