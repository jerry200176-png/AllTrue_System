<?php

namespace App\Services;

/**
 * 學習計畫的日期演算法 (#4970 step 4a). Pure and deterministic: no DB, no clock.
 *
 * Rules:
 *  1. Boundaries = plan_start, every exam whose start lies inside [plan_start, plan_end], plan_end. A segment
 *     ends the day before the exam that closes it; the last one ends on plan_end. An exam on plan_start or
 *     plan_end is still a boundary; a segment with no room (zero days) puts its units on its first day.
 *  2. Units walk the exams in date order with a cursor (the segment of the previous unit) that never moves
 *     back. A unit with sequence k (untagged units inherit the previous one's; the first segment if none):
 *     (a) takes the exam with sequence k in the cursor's term at or after the cursor;
 *     (b) else, if k is lower than the previous unit's sequence (a term break in the template) and a later
 *         term exists, moves to that term's exam k, or that term's first exam;
 *     (c) else stays in the cursor's segment, or goes to the final segment when no exam of the last term at or
 *         after the cursor has a sequence >= k.
 *     Same-sequence neighbours share a segment. A term is (academic_year, semester).
 *  3. Inside a segment the days are split evenly over its units in order (earlier units take the remainder,
 *     at least one day each); with more units than days the extra units share the segment's last day.
 *  4. Units with dates_manual keep their dates: they are skipped here (but still walk the cursor, so they may
 *     overlap automatic units; the caller shows that honestly).
 */
final class LearningPlanScheduler
{
    /**
     * @param  list<array{exam_sequence?: int|null, dates_manual?: bool}>  $units  in plan order
     * @param  list<array{sequence: int, start_date: string, academic_year?: int, semester?: int}>  $exams
     * @return array<int, array{start: string, end: string}>  by unit index; manual units are absent
     */
    public static function schedule(array $units, string $planStart, string $planEnd, array $exams): array
    {
        $first = self::dayNumber($planStart);
        $last = self::dayNumber($planEnd);
        if ($units === [] || $last < $first) {
            return [];
        }

        [$starts, $ends, $bySegment] = self::buildSegments($units, $first, $last, $exams, skipCompleted: false);

        $out = [];
        foreach ($bySegment as $seg => $indexes) {
            $out += self::splitCalendarSegment($indexes, $starts[$seg], $ends[$seg], $first, $last);
        }
        ksort($out);

        return $out;
    }

    /**
     * #6469 v1: Schedule unfinished, non-manual units onto actual active class session dates before each exam.
     * Pure and deterministic: no DB, no clock.
     *
     * Rules:
     *  1. Segment boundaries and cursor walking match schedule().
     *  2. Units with `dates_manual` or `completed` keep their stored dates (absent from `dates`), while still
     *     walking the exam-sequence cursor so following units stay in the right segment.
     *  3. Inside each segment [segStart, segEnd]:
     *     - Collect sorted active session dates falling inside [segStart, segEnd] (multiple sessions on the same
     *       day count as separate slots).
     *     - If there are no sessions in the segment, fall back to calendar-day dates and report shortfall = count(units).
     *     - If the segment ends in an exam (`$examMeta !== null`) and `sessions_available >= units_count + 1`,
     *       reserve the last session before the exam as a review session (`review_reserved = true`, `review_date`)
     *       and split the remaining teaching slots evenly across units. Segments without a closing exam use all
     *       available sessions for teaching.
     *     - If 0 < sessions_available < units_count, assign 1 slot each to the first sessions_available - 1 units,
     *       compress the rest onto the last available session date, and report `shortfall_sessions` and
     *       `overflow_unit_indexes` honestly without inventing extra classes.
     *
     * @param  list<array{exam_sequence?: int|null, dates_manual?: bool, completed?: bool, planned_start?: string|null, planned_end?: string|null}>  $units  in plan order
     * @param  list<array{sequence: int, start_date: string, label?: string, academic_year?: int, semester?: int}>  $exams
     * @param  list<string>  $sessionDates  Y-m-d dates of active (scheduled, non-leave) lessons; duplicates allowed
     * @param  ?string  $today  Y-m-d; when set, the fallback never dates a unit before it
     * @return array{
     *   dates: array<int, array{start: string, end: string}>,
     *   segments: list<array{
     *     exam_sequence: ?int,
     *     exam_label: ?string,
     *     exam_date: ?string,
     *     window_start: string,
     *     window_end: string,
     *     units_count: int,
     *     sessions_available: int,
     *     teaching_sessions: int,
     *     review_reserved: bool,
     *     review_date: ?string,
     *     shortfall_sessions: int,
     *     overflow_unit_indexes: list<int>,
     *     used_calendar_fallback: bool
     *   }>
     * }
     */
    public static function scheduleBySessions(
        array $units,
        string $planStart,
        string $planEnd,
        array $exams,
        array $sessionDates,
        ?string $today = null,
    ): array {
        $first = self::dayNumber($planStart);
        $last = self::dayNumber($planEnd);
        if ($units === [] || $last < $first) {
            return ['dates' => [], 'segments' => []];
        }

        [$starts, $ends, $bySegment, $bounds] = self::buildSegments($units, $first, $last, $exams, skipCompleted: true);

        $manualRanges = [];
        foreach ($units as $u) {
            if (!empty($u['dates_manual']) && empty($u['completed']) && !empty($u['planned_start']) && !empty($u['planned_end'])) {
                $mStart = self::dayNumber((string) $u['planned_start']);
                $mEnd = self::dayNumber((string) $u['planned_end']);
                if ($mEnd >= $mStart) {
                    $manualRanges[] = [$mStart, $mEnd];
                }
            }
        }

        $sessionDays = [];
        foreach ($sessionDates as $d) {
            $day = self::dayNumber((string) $d);
            if ($day < $first || $day > $last) {
                continue;
            }
            $occupiedByManual = false;
            foreach ($manualRanges as [$mStart, $mEnd]) {
                if ($day >= $mStart && $day <= $mEnd) {
                    $occupiedByManual = true;
                    break;
                }
            }
            if (!$occupiedByManual) {
                $sessionDays[] = $day;
            }
        }
        sort($sessionDays);

        $out = [];
        $segments = [];
        foreach ($bySegment as $seg => $indexes) {
            $segStart = $starts[$seg];
            $segEnd = $ends[$seg];
            $segSessions = array_values(array_filter(
                $sessionDays,
                static fn (int $d): bool => $d >= $segStart && $d <= $segEnd,
            ));
            $unitCount = count($indexes);
            $available = count($segSessions);
            $examMeta = $bounds[$seg] ?? null;

            $reviewReserved = false;
            $reviewDate = null;
            $teachingSlots = $available;
            $shortfall = 0;
            $overflow = [];
            $usedFallback = false;

            if ($available === 0) {
                $usedFallback = true;
                $shortfall = $unitCount;
                $overflow = $indexes;
                // Estimated dates only. An open window starts today; a window that is already over has no
                // later day to use, so it is split over itself and shows as behind.
                $now = $today === null ? $segStart : self::dayNumber($today);
                $from = $now > $segStart && $now <= $segEnd ? $now : $segStart;
                $out += self::splitCalendarSegment($indexes, $from, $segEnd, $first, $last);
            } else {
                if ($examMeta !== null && $available >= $unitCount + 1) {
                    $reviewReserved = true;
                    $reviewDate = gmdate('Y-m-d', $segSessions[$available - 1] * 86400);
                    $teachingSlots = $available - 1;
                }

                if ($unitCount <= $teachingSlots) {
                    $slotCursor = 0;
                    foreach ($indexes as $n => $i) {
                        $len = intdiv($teachingSlots, $unitCount) + ($n < $teachingSlots % $unitCount ? 1 : 0);
                        $from = $segSessions[$slotCursor];
                        $to = $segSessions[$slotCursor + $len - 1];
                        $slotCursor += $len;
                        $out[$i] = ['start' => gmdate('Y-m-d', $from * 86400), 'end' => gmdate('Y-m-d', $to * 86400)];
                    }
                } else {
                    $shortfall = $unitCount - $teachingSlots;
                    $overflow = array_slice($indexes, $teachingSlots);
                    foreach ($indexes as $n => $i) {
                        $day = $segSessions[min($n, $teachingSlots - 1)];
                        $date = gmdate('Y-m-d', $day * 86400);
                        $out[$i] = ['start' => $date, 'end' => $date];
                    }
                }
            }

            $windowStart = min($last, max($first, $segStart));
            $windowEnd = $segEnd >= $segStart ? min($last, max($first, $segEnd)) : $windowStart;
            $segments[] = [
                'exam_sequence' => $examMeta !== null ? $examMeta[1] : null,
                'exam_label' => $examMeta !== null ? $examMeta[3] : null,
                'exam_date' => $examMeta !== null ? gmdate('Y-m-d', $examMeta[0] * 86400) : null,
                'window_start' => gmdate('Y-m-d', $windowStart * 86400),
                'window_end' => gmdate('Y-m-d', $windowEnd * 86400),
                'units_count' => $unitCount,
                'sessions_available' => $available,
                'teaching_sessions' => $teachingSlots,
                'review_reserved' => $reviewReserved,
                'review_date' => $reviewDate,
                'shortfall_sessions' => $shortfall,
                'overflow_unit_indexes' => $overflow,
                'used_calendar_fallback' => $usedFallback,
            ];
        }
        ksort($out);

        return ['dates' => $out, 'segments' => $segments];
    }

    /**
     * @param  list<array{exam_sequence?: int|null, dates_manual?: bool, completed?: bool}>  $units
     * @param  list<array{sequence: int, start_date: string, label?: string, academic_year?: int, semester?: int}>  $exams
     * @return array{list<int>, list<int>, array<int, list<int>>, list<array{int, int, int, ?string}>}
     */
    private static function buildSegments(array $units, int $first, int $last, array $exams, bool $skipCompleted): array
    {
        $bounds = []; // [day, sequence, term, label], date order
        foreach ($exams as $e) {
            $day = self::dayNumber((string) $e['start_date']);
            if ($day >= $first && $day <= $last) {
                $bounds[] = [
                    $day,
                    (int) $e['sequence'],
                    (int) ($e['academic_year'] ?? 0) * 10 + (int) ($e['semester'] ?? 0),
                    isset($e['label']) ? (string) $e['label'] : null,
                ];
            }
        }
        usort($bounds, fn ($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        $starts = array_merge([$first], array_column($bounds, 0));
        $ends = array_merge(array_map(fn ($d) => $d - 1, array_column($bounds, 0)), [$last]);

        $bySegment = [];
        $prevSeq = null;
        $cursor = 0;
        foreach ($units as $i => $unit) {
            $seq = isset($unit['exam_sequence']) ? (int) $unit['exam_sequence'] : $prevSeq;
            if ($seq !== null && $seq !== $prevSeq) {
                $cursor = self::segmentFor($seq, $prevSeq, $cursor, $bounds);
            }
            $prevSeq = $seq;
            if (!empty($unit['dates_manual']) || ($skipCompleted && !empty($unit['completed']))) {
                continue;
            }
            $bySegment[$cursor][] = $i;
        }

        return [$starts, $ends, $bySegment, $bounds];
    }

    /**
     * @param  list<int>  $indexes
     * @return array<int, array{start: string, end: string}>
     */
    private static function splitCalendarSegment(array $indexes, int $segStart, int $segEnd, int $first, int $last): array
    {
        $days = $segEnd - $segStart + 1;
        $count = count($indexes);
        $cursor = $segStart;
        $out = [];
        foreach ($indexes as $n => $i) {
            if ($days <= 0) { // no room before the exam: share the segment's first day
                $from = $to = min($last, max($first, $segStart));
            } elseif ($count > $days) { // more units than days: one day each, the rest share the last day
                $from = $to = $segStart + min($n, $days - 1);
            } else {
                $len = intdiv($days, $count) + ($n < $days % $count ? 1 : 0);
                [$from, $to] = [$cursor, $cursor + $len - 1];
                $cursor += $len;
            }
            $out[$i] = ['start' => gmdate('Y-m-d', $from * 86400), 'end' => gmdate('Y-m-d', $to * 86400)];
        }

        return $out;
    }

    /** @param list<array{int, int, int, ?string}> $bounds [day, sequence, term, label] in date order */
    private static function segmentFor(int $seq, ?int $prev, int $cursor, array $bounds): int
    {
        $m = count($bounds);
        if ($cursor >= $m) {
            return $m;
        }
        $term = $bounds[$cursor][2];
        $next = null; // first exam of a later term
        for ($j = $cursor; $j < $m; $j++) {
            if ($bounds[$j][2] === $term && $bounds[$j][1] === $seq) {
                return $j;
            }
            $next ??= $bounds[$j][2] !== $term ? $j : null;
        }
        if ($next !== null && $prev !== null && $seq < $prev) {
            for ($j = $next; $j < $m && $bounds[$j][2] === $bounds[$next][2]; $j++) {
                if ($bounds[$j][1] === $seq) {
                    return $j;
                }
            }

            return $next;
        }
        if ($next === null && max(array_column(array_slice($bounds, $cursor), 1)) < $seq) {
            return $m;
        }

        return $cursor;
    }

    private static function dayNumber(string $date): int
    {
        return intdiv((int) strtotime(substr($date, 0, 10) . ' 00:00:00 UTC'), 86400);
    }
}
