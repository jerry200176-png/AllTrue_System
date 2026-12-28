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

    /**
     * #6187: seven Taipei dates ending on the snapshot day, oldest first.
     * null = no trustworthy observation. Partial counts are lower bounds.
     * Never run the census or expose its per-record diagnostic data.
     *
     * @return list<array{count:int|null,complete:bool}|null>
     */
    public static function closedCourseWeek(CarbonImmutable $at): array
    {
        $now = $at->setTimezone(SchedulerEvidence::TIMEZONE);
        $days = [];
        for ($back = 6; $back >= 0; $back--) {
            try {
                $days[] = self::reminderDay($now->subDays($back), $now);
            } catch (\Throwable) {
                $days[] = null;
            }
        }

        return $days;
    }

    /** @return array{count:int|null,complete:bool}|null */
    private static function reminderDay(CarbonImmutable $day, CarbonImmutable $now): ?array
    {
        $last = self::lastEntry($day, bounded: true);
        if (!is_array($last)) return null;
        $entry = $last['entry'];
        $finished = $entry['completed_at'] ?? null;
        $path = SchedulerEvidence::outputPath(self::JOB, $day);
        $status = $entry['status'] ?? null;
        $failed = $status === 'failed';
        if (!self::onDate($finished, $day) || $finished > $now->toIso8601String()
            || ($entry['output_file'] ?? null) !== basename($path)
            || !in_array($status, ['succeeded', 'failed'], true)
            || ($failed ? ($entry['exit_code'] ?? null) !== 1 : ($entry['exit_code'] ?? 0) !== 0)) {
            return null;
        }

        // A complete run also exits 1 when an enforced condition regresses.
        // On failure apply the scheduler's stricter bound and require the full registry.
        $output = SchedulerEvidence::validatedBugOutput($path,
            $failed ? SchedulerEvidence::FAILED_BUG_OUTPUT_MAX_BYTES : self::MAX_BYTES, !$failed);
        if ($output === null) return null;
        $result = json_decode($output, true);
        $stamp = $result['as_of'] ?? null;
        $previous = $last['previous'];
        if (!self::onDate($stamp, $day) || $stamp > $finished
            || ($previous !== null && (!self::onDate($previous, $day) || $stamp <= $previous))
            || ($result['regressed'] > 0) !== $failed) {
            return null;
        }
        if ($failed) {
            foreach ($result['conditions'] as $check) {
                $enforced = in_array($check['key'], SchedulerEvidence::BUG_ENFORCED_CODES, true);
                if (($check['enforced'] ?? null) !== $enforced) return null;
                // Compare with the baseline stored by that run, not today's settings.
                $baseline = $check['baseline'] ?? null;
                if ($baseline !== null && (!is_int($baseline) || $baseline < 0)) return null;
                $regressed = $enforced && (($baseline !== null && $check['count'] > $baseline)
                    || ($check['census_error'] ?? 0) > 0);
                if (($check['state'] === 'REGRESSED') !== $regressed) return null;
            }
        }
        foreach ($result['conditions'] as $row) {
            if ($row['key'] !== 'closed_course_in_reminders') {
                continue;
            }
            if (($row['enforced'] ?? null) !== false || !isset($row['census_error'], $row['unevaluated'])) {
                return null;
            }
            $complete = $row['census_error'] === 0 && $row['unevaluated'] === 0 && !($row['truncated'] ?? false);
            $count = $row['count'];
            if ($row['state'] !== ($count > 0 ? 'OPEN' : ($complete ? 'OPEN-CLEARED' : 'INCOMPLETE'))) {
                return null;
            }

            return ['count' => $complete || $count > 0 ? $count : null, 'complete' => $complete];
        }

        return null;
    }

    private static function onDate(mixed $stamp, CarbonImmutable $day): bool
    {
        return is_string($stamp) && str_starts_with($stamp, $day->toDateString())
            && preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d\+08:00$/D', $stamp) === 1;
    }

    /** Completion time of the day's last run; null = no run recorded, false = the ledger cannot be trusted. */
    private static function completedAt(CarbonImmutable $day): string|false|null
    {
        $last = self::lastEntry($day, bounded: false);
        if (!is_array($last)) return $last;
        $found = $last['entry']['completed_at'] ?? false;
        try {
            return is_string($found) && $found !== '' ? CarbonImmutable::parse($found)->toIso8601String() : false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{entry:array,previous:mixed}|false|null */
    private static function lastEntry(CarbonImmutable $day, bool $bounded): array|false|null
    {
        $path = SchedulerEvidence::ledgerPath($day);
        if (!is_file($path)) {
            return null;
        }
        if ($bounded) {
            $raw = is_link($path) ? false : @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
            if ($raw === false || strlen($raw) > self::MAX_BYTES) {
                return false;
            }
            $lines = explode("\n", $raw);
        } else {
            $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines === false) {
                return false;
            }
        }
        $found = $previous = null;
        foreach ($lines as $line) {
            if ($line === '' || $line === "\r") {
                continue;
            }
            $entry = json_decode($line, true);
            if (!is_array($entry)) {
                return false;
            }
            if (($entry['job_key'] ?? $entry['job'] ?? null) === self::JOB) {
                // The dated file is overwritten. A later failure must never reuse the first run's data.
                if ($found !== null) $previous = $found['completed_at'] ?? false;
                $found = $entry;
            }
        }

        return $found === null ? null : ['entry' => $found, 'previous' => $previous];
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
