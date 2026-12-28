<?php

namespace App\Services\Scheduling;

use App\Services\ScheduleGuardService;
use App\Services\TeacherClassCalendar;
use App\Support\TeachingCampus;
use Carbon\CarbonImmutable;

/**
 * #6590. Observe tomorrow's concrete teacher load. Raw rows only find candidates, never decide a clash.
 * Resolve exceptions, released seats, holds and same-site teaching through the booking guard. No people or
 * lesson IDs leave this class. A partial read must never turn into an all-clear.
 */
final class TeacherCapacityCensus
{
    private const MAX_ROWS = 4096;
    private const MAX_SITE_READS = 128;
    private const MAX_ENTRIES = 80;

    public function __construct(private ScheduleGuardService $guard) {}

    /** @return array{checked:int,mismatch_count:int,unevaluated:int,truncated:bool} */
    public function run(): array
    {
        $date = CarbonImmutable::now('Asia/Taipei')->addDay()->toDateString();
        $out = ['checked' => 0, 'mismatch_count' => 0, 'unevaluated' => 0, 'truncated' => false];
        $candidates = [];
        $total = 0;
        foreach (TeacherClassCalendar::possibleTeacherBookings($date, self::MAX_ROWS) as $row) {
            if (++$total > self::MAX_ROWS) {
                $out['truncated'] = true;
                return $out;
            }
            $teacher = (int) $row->teacher;
            $campus = (int) $row->campus;
            $start = self::time($row->begins);
            $end = self::time($row->ends);
            if ($teacher <= 0 || $campus <= 0 || !$start || !$end || $start >= $end) {
                $out['unevaluated']++;
                continue;
            }
            $candidates[$teacher][] = [$start, $end, $campus];
        }
        $remaining = self::MAX_SITE_READS;
        ksort($candidates);
        foreach ($candidates as $teacher => $rows) {
            sort($rows);
            $lastEnd = '';
            $possible = false;
            $sites = [];
            foreach ($rows as [$start, $end, $campus]) {
                $possible = $possible || $start < $lastEnd;
                $lastEnd = max($lastEnd, $end);
                $ids = TeachingCampus::sameSiteIds($campus);
                $sites[implode(',', $ids)] = $ids;
            }
            if (!$possible) continue;
            if (count($sites) > $remaining) {
                $out['truncated'] = true;
                break;
            }
            $remaining -= count($sites);
            $result = $this->check($teacher, $date, array_values($sites));
            if ($result === null) {
                $out['unevaluated']++;
                continue;
            }
            $out['checked']++;
            if ($result) $out['mismatch_count']++;
        }

        return $out;
    }

    private static function time(?string $value): ?string
    {
        return preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/D', trim((string) $value), $m)
            ? sprintf('%02d:%02d', $m[1], $m[2]) : null;
    }

    /** @param list<list<int>> $sites */
    private function check(int $teacher, string $date, array $sites): ?bool
    {
        $entries = [];
        $seen = [];
        foreach ($sites as $ids) {
            // Overlapping but different same-site configurations cannot safely be joined.
            if (array_intersect($seen, $ids) || TeachingCampus::sameSiteIds($ids[0]) !== $ids) return null;
            $seen = array_merge($seen, $ids);
            $raw = $this->guard->buildTeacherDateOccupancyEntries($teacher, $ids[0], $date);
            if (count($entries) + count($raw) > self::MAX_ENTRIES) return null;
            foreach ($this->guard->prepareTeacherCapacityContext([$date => $raw], null)['entries_by_date'][$date] as $entry) {
                if ($entry['end_time'] <= $entry['start_time']) return null;
                $entries[] = $entry + ['site' => $ids[0]];
            }
        }

        // Seat count can fall while the rules become stricter. When a three-seat
        // lesson ends, two remaining trials may lose permission to share the slot.
        $boundaries = array_unique([...array_column($entries, 'start_time'), ...array_column($entries, 'end_time')]);
        sort($boundaries, SORT_STRING);
        foreach ($boundaries as $time) {
            $present = [];
            $site = null;
            foreach ($entries as $entry) {
                if ($entry['start_time'] > $time || $entry['end_time'] <= $time) continue;
                if ($site !== null && $site !== $entry['site']) return true;
                $site = $entry['site'];
                $student = (int) $entry['student_id'];
                $key = $student > 0 ? $student : $entry['source'] . ':' . $entry['source_id'];
                if (isset($present[$key])) {
                    if ($present[$key]['class_type'] !== $entry['class_type']) return null;
                    // The guard counts unique students, but ANY active three-seat trial
                    // qualifies the interval. Recompute on each boundary, never carry it forward.
                    if (($present[$key]['trial_target_class_type'] ?? null) === 'one_on_three') continue;
                }
                $present[$key] = $entry;
            }
            if (count($present) > 1 && !$this->canFit($present, [], $time)) return true;
        }

        return false;
    }

    /**
     * Booking rules are directional (a trial may join a private lesson). Flag only loads impossible
     * in every insertion order. At most three regular seats plus one trial, so at most 4! paths.
     * @param array<int|string,array<string,mixed>> $waiting
     * @param list<array<string,mixed>> $booked
     */
    private function canFit(array $waiting, array $booked, string $start): bool
    {
        if (!$waiting) return true;
        if (count($waiting) > ScheduleGuardService::TEACHER_SLOT_ABSOLUTE_MAX + 1) return false;
        $slot = ['start_time' => $start, 'end_time' => min(array_column([...array_values($waiting), ...$booked], 'end_time'))];
        foreach ($waiting as $key => $entry) {
            $decision = $this->guard->teacherCapacityDecision($entry['class_type'], $slot, $booked, $entry['trial_target_class_type'] ?? null);
            if (!$decision['allowed']) continue;
            $rest = $waiting;
            unset($rest[$key]);
            if ($this->canFit($rest, [...$booked, $entry], $start)) return true;
        }

        return false;
    }
}
