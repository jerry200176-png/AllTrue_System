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

    /** @return list<array{key:string,count:int|null,enforced:bool}>|null */
    private static function conditions(string $path): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $output = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($output === false || strlen($output) > self::MAX_BYTES) {
            return null;
        }
        $decoded = json_decode($output, true);
        $rows = is_array($decoded) ? ($decoded['conditions'] ?? null) : null;
        if (!is_array($rows) || $rows === []) {
            return null;
        }
        $result = [];
        foreach ($rows as $row) {
            $row = is_array($row) ? $row : [];
            $key = $row['key'] ?? null;
            $count = $row['count'] ?? null;
            $enforced = $row['enforced'] ?? null;
            if (!is_string($key) || preg_match('/\A[a-z0-9_]{1,80}\z/', $key) !== 1 || isset($result[$key])
                || !is_int($count) || $count < 0 || !is_bool($enforced)) {
                return null;
            }
            // A census that crashed is stored as count 0; null keeps "not measured" apart from "none found".
            $measured = ($row['census_error'] ?? 0) === 0;
            $result[$key] = ['key' => $key, 'count' => $measured ? $count : null, 'enforced' => $enforced];
        }

        return array_values($result);
    }
}
