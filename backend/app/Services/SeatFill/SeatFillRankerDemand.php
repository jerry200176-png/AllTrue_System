<?php

namespace App\Services\SeatFill;

/**
 * How likely is each weekly time for this need? Every number comes from the snapshot;
 * the class only holds a few round mixing weights.
 *
 * Three voices, each a distribution that sums to 1:
 *  - crowd: when similar students at this campus come (closer grade / subject / class type counts more);
 *  - fresh: the same, but only lessons that began inside the snapshot window (what families choose now);
 *  - own:   around the student's own lessons (just before / after them, or the slot they already tried).
 *
 * @phpstan-import-type Habit from SeatFillRankerSnapshot
 * @phpstan-type Grid array<int, array<int, float>>
 * @phpstan-type Demand array{crowd:Grid, fresh:Grid, own:Grid, all:Grid}
 * @phpstan-type Need array{student_id?:int|null,campus_id:int,grade?:int|null,subject_id:int,class_type:string,duration_min:int,unavailable?:list<array{weekday:int,start_min?:int|null,end_min?:int|null}>}
 */
final class SeatFillRankerDemand
{
    public const WEIGHTS = [
        'fresh' => 1.0,          // voice of newly started lessons, against 1.0 for the whole crowd
        'own' => 1.0,            // voice of the student's own week
        'same_grade' => 4.0,     // a student of the same grade counts this many times ...
        'same_band' => 2.0,      // ... and of the same school stage this many times a stranger
        'same_subject' => 2.0,
        'same_type' => 1.5,
        'fresh_days' => 28,      // "newly started" = first seen within this many days
        'tolerance' => 30,       // minutes either side that still count as the same time
        'tried' => 3.0,          // a slot the student already sat in for this subject or as a trial
        'adjacent' => 1.0,       // back to back with an own lesson
        'other_day' => 1.0,      // same clock time as an own lesson, on another day
    ];

    /** @var array<string, float|int> */
    private array $w;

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
     * @param Need $need
     * @return Demand weekday => start minute => probability
     */
    public function distribution(array $need): array
    {
        $crowd = $fresh = [];
        $horizon = $this->snapshot->today - (int) $this->w['fresh_days'];
        foreach ($this->snapshot->ofCampus($need['campus_id']) as $habit) {
            $weight = $this->likeness($need, $habit);
            $crowd[$habit['weekday']][$habit['start']] = ($crowd[$habit['weekday']][$habit['start']] ?? 0.0) + $weight;
            if ($habit['first'] >= $horizon) {
                $fresh[$habit['weekday']][$habit['start']] = ($fresh[$habit['weekday']][$habit['start']] ?? 0.0) + $weight;
            }
        }
        $own = $this->ownWeek($need);
        $parts = [
            'crowd' => self::normalise($crowd, 1.0),
            'fresh' => self::normalise($fresh, 1.0),
            'own' => self::normalise($own, 1.0),
        ];
        $all = [];
        foreach (['crowd' => 1.0, 'fresh' => (float) $this->w['fresh'], 'own' => (float) $this->w['own']] as $name => $share) {
            foreach ($parts[$name] as $weekday => $starts) {
                foreach ($starts as $start => $mass) {
                    $all[$weekday][$start] = ($all[$weekday][$start] ?? 0.0) + $share * $mass;
                }
            }
        }

        return $parts + ['all' => self::normalise($all, 1.0)];
    }

    /**
     * @param Need $need
     * @param Habit $habit
     */
    private function likeness(array $need, array $habit): float
    {
        $weight = 1.0;
        $grade = $need['grade'] ?? null;
        if ($grade !== null && $habit['grade'] === $grade) {
            $weight *= $this->w['same_grade'];
        } elseif (self::band($grade) !== null && self::band($grade) === self::band($habit['grade'])) {
            $weight *= $this->w['same_band'];
        }
        if ($habit['subject'] === $need['subject_id']) {
            $weight *= $this->w['same_subject'];
        }
        if ($habit['class_type'] === $need['class_type']) {
            $weight *= $this->w['same_type'];
        }

        return $weight;
    }

    /**
     * @param Need $need
     * @return array<int, array<int, float>>
     */
    private function ownWeek(array $need): array
    {
        $own = [];
        $add = static function (int $weekday, int $start, float $weight) use (&$own): void {
            if ($weight > 0 && $start >= 0 && $start < 1440) {
                $own[$weekday][$start] = ($own[$weekday][$start] ?? 0.0) + $weight;
            }
        };
        foreach ($this->snapshot->ofStudent($need['student_id'] ?? null) as $habit) {
            if ($habit['class_type'] === 'trial' || $habit['subject'] === $need['subject_id']) {
                $add($habit['weekday'], $habit['start'], (float) $this->w['tried']);
            }
            if ($habit['class_type'] === 'trial') {
                continue;
            }
            $add($habit['weekday'], $habit['end'], (float) $this->w['adjacent']);
            $add($habit['weekday'], $habit['start'] - $need['duration_min'], (float) $this->w['adjacent']);
            for ($weekday = 1; $weekday <= 7; $weekday++) {
                if ($weekday !== $habit['weekday'] && ($weekday >= 6) === ($habit['weekday'] >= 6)) {
                    $add($weekday, $habit['start'], (float) $this->w['other_day'] / 4);
                }
            }
        }

        return $own;
    }

    /**
     * @param array<int, array<int, float>> $mass
     * @return array<int, array<int, float>>
     */
    private static function normalise(array $mass, float $to): array
    {
        $sum = array_sum(array_map('array_sum', $mass));
        if ($sum <= 0) {
            return [];
        }
        foreach ($mass as $weekday => $starts) {
            foreach ($starts as $start => $value) {
                $mass[$weekday][$start] = $value / $sum * $to;
            }
        }

        return $mass;
    }
}
