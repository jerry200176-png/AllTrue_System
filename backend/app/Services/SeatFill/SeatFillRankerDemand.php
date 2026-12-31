<?php

namespace App\Services\SeatFill;

/**
 * How likely is each weekly time for this need? Every number comes from the snapshot;
 * the class only holds a few round mixing weights.
 *
 * 1. The crowd: when students at this campus come. Closer in age counts more. Subject and class
 *    type were tried and did not help: they decide the teacher, not the hour a family is free.
 * 2. The student's own week: a clock time they already keep on another day is more likely
 *    (people keep their hour and add a day, rather than stay longer on the same day).
 * 3. A trial lesson: if it worked, families mostly keep that very slot, so it gets its own share.
 *
 * @phpstan-import-type Habit from SeatFillRankerSnapshot
 * @phpstan-type Grid array<int, array<int, float>>
 * @phpstan-type Demand array{crowd:Grid, all:Grid, learnt?:true}
 * @phpstan-type Need array{kind?:string,student_id?:int|null,campus_id:int,home_campus_id?:int|null,grade?:int|null,subject_id:int,class_type:string,duration_min:int,unavailable?:list<array{weekday:int,start_min?:int|null,end_min?:int|null}>}
 */
final class SeatFillRankerDemand
{
    public const WEIGHTS = [
        'same_home' => 4.0,      // where two campuses share a building: a student of the same campus
        'same_stage' => 2.0,     // a student of the same school stage counts twice a stranger ...
        'same_grade' => 2.0,     // ... twice again when the grade is the same too
        'same_clock' => 3.0,     // the student already keeps this clock time on another day
        'tried' => 1.0,          // the slot tried in a trial, against 1.0 for all other times together
        'soon' => 2.0,           // trial lessons only: tomorrow and the day after
        'tolerance' => 30,       // minutes either side that still count as the same time
    ];

    /** @var array<string, float|int> */
    private array $w;

    /** @var array<string, Demand> */
    private array $memo = [];

    /** @var array<string, Grid> */
    private array $crowds = [];

    /** @param array<string, float|int> $weights */
    public function __construct(private readonly SeatFillRankerSnapshot $snapshot, array $weights = [])
    {
        $this->w = $weights + self::WEIGHTS;
    }

    /** Elementary, junior high, senior high. */
    public static function band(?int $grade): ?int
    {
        return $grade === null || $grade <= 0 ? null : ($grade <= 6 ? 1 : ($grade <= 9 ? 2 : 3));
    }

    /**
     * Does not read duration_min, subject_id or unavailable, so one answer serves a need at every seat.
     *
     * @param Need $need
     * @return Demand weekday => start minute => probability
     */
    public function distribution(array $need): array
    {
        $key = implode('|', [$need['student_id'] ?? '', $need['campus_id'], $need['home_campus_id'] ?? '', $need['grade'] ?? '', $need['class_type'] === 'trial']);

        return $this->memo[$key] ??= $this->estimate($need);
    }

    /**
     * @param Need $need
     * @return Demand
     */
    private function estimate(array $need): array
    {
        $crowd = $all = $this->crowd($need);
        $own = $this->snapshot->ofStudent($need['student_id'] ?? null);
        foreach ($all as $weekday => $starts) {
            foreach ($starts as $start => $mass) {
                $all[$weekday][$start] = $mass * $this->ownWeek($own, $weekday, $start) * $this->soon($need, $weekday);
            }
        }
        $all = self::normalise($all);

        $tried = [];
        foreach ($own as $habit) {
            if ($habit['class_type'] === 'trial' && $need['class_type'] !== 'trial') {
                $tried[$habit['weekday']][$habit['start']] = ($tried[$habit['weekday']][$habit['start']] ?? 0.0) + 1.0;
            }
        }
        foreach (self::normalise($tried) as $weekday => $starts) {
            foreach ($starts as $start => $mass) {
                $all[$weekday][$start] = ($all[$weekday][$start] ?? 0.0) + $this->w['tried'] * $mass;
            }
        }

        return ['crowd' => $crowd, 'all' => self::normalise($all)];
    }

    /**
     * @param Need $need
     * @return Grid
     */
    private function crowd(array $need): array
    {
        $key = implode('|', [$need['campus_id'], $need['home_campus_id'] ?? '', $need['grade'] ?? '']);
        if (! isset($this->crowds[$key])) {
            $crowd = [];
            foreach ($this->snapshot->ofCampus($need['campus_id']) as $habit) {
                $crowd[$habit['weekday']][$habit['start']] = ($crowd[$habit['weekday']][$habit['start']] ?? 0.0) + $this->likeness($need, $habit);
            }
            $this->crowds[$key] = self::normalise($crowd);
        }

        return $this->crowds[$key];
    }

    /** @param list<Habit> $own */
    private function ownWeek(array $own, int $weekday, int $start): float
    {
        foreach ($own as $habit) {
            if ($habit['class_type'] !== 'trial' && $habit['weekday'] !== $weekday
                && abs($habit['start'] - $start) <= $this->w['tolerance']) {
                return (float) $this->w['same_clock'];
            }
        }

        return 1.0;
    }

    /** @param Need $need */
    private function soon(array $need, int $weekday): float
    {
        $ahead = ($weekday - SeatFillRankerSnapshot::weekday($this->snapshot->today) + 7) % 7;

        return $need['class_type'] === 'trial' && ($ahead === 1 || $ahead === 2) ? (float) $this->w['soon'] : 1.0;
    }

    /**
     * @param Need $need
     * @param Habit $habit
     */
    private function likeness(array $need, array $habit): float
    {
        $weight = $habit['home'] === ($need['home_campus_id'] ?? $need['campus_id']) ? (float) $this->w['same_home'] : 1.0;
        $grade = $need['grade'] ?? null;
        if (self::band($grade) !== null && self::band($grade) === self::band($habit['grade'])) {
            $weight *= $this->w['same_stage'] * ($habit['grade'] === $grade ? $this->w['same_grade'] : 1.0);
        }
        return $weight;
    }

    /**
     * @param Grid $mass
     * @return Grid
     */
    private static function normalise(array $mass): array
    {
        $sum = array_sum(array_map('array_sum', $mass));
        if ($sum <= 0) {
            return [];
        }
        foreach ($mass as $weekday => $starts) {
            foreach ($starts as $start => $value) {
                $mass[$weekday][$start] = $value / $sum;
            }
        }

        return $mass;
    }
}
