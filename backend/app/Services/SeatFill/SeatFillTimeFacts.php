<?php

namespace App\Services\SeatFill;

/**
 * ABOUTME: Lists every weekly time a family could be offered at a campus, with the facts that may sway their choice.
 * ABOUTME: Pure PHP over one timetable snapshot; learning from past enrolments and scoring a need today read the same facts.
 *
 * Shares are logs of ratios ("how much more often than usual"). A time is weekday * 1440 + start minute.
 *
 * @phpstan-import-type Habit from SeatFillRankerSnapshot
 * @phpstan-import-type Need from SeatFillRankerDemand
 * @phpstan-import-type Row from SeatFillLogit
 * @phpstan-import-type Enrolment from SeatFillPastEnrolments
 */
final class SeatFillTimeFacts
{
    public const NAMES = [
        'site', 'future', 'stage', 'grade', 'subject', 'type', 'chosen_lately', 'start', 'near',
        'own_busy', 'own_day', 'own_adjacent', 'own_clock', 'own_clock_next_day', 'own_trial', 'own_trial_day', 'half_hour', 'saturday', 'sunday',
        'today', 'in_1_day', 'in_2_days', 'in_3_days', 'in_4_days', 'in_5_days', 'gone_today',
    ];

    /** @var list<Habit> */
    private readonly array $habits;

    /** @var array<string, array<int, array<int, array<int, true>>>> group => time => student => subjects */
    private array $tallies = [];

    /**
     * @param list<Enrolment> $recent enrolments of the last weeks at every campus, whose chosen times show what is wanted now
     * @param int $minute the time of day, in minutes
     */
    public function __construct(private readonly SeatFillRankerSnapshot $snapshot, private readonly int $campus, private readonly array $recent, private readonly int $minute = 0)
    {
        $this->habits = $snapshot->ofCampus($campus);
    }

    /**
     * @param Need $need
     * @return array{times:list<int>, rows:list<Row>} one row per time, its facts numbered as NAMES
     */
    public function table(array $need): array
    {
        $student = $need['student_id'] ?? null;
        $stage = SeatFillRankerDemand::band($need['grade'] ?? null);
        $visits = $this->tally('all', true, $student);
        $starts = [];
        foreach ($visits as $time => $n) {
            $starts[$time % 1440] = ($starts[$time % 1440] ?? 0) + $n;
        }
        $usual = self::usual($visits, $starts);
        $site = self::share($visits, $usual, 30);
        $byStage = self::share($this->tally('stage', $stage, $student), $site, 20);
        $shares = [
            [self::share($this->tally('upcoming', true, $student), $site, 20), $site],
            [$byStage, $site],
            [self::share($this->tally('grade', $need['grade'] ?? null, $student), $byStage, 15), $byStage],
            [self::share($this->tally('subject', $need['subject_id'], $student), $site, 20), $site],
            [self::share($this->tally('class_type', $need['class_type'], $student), $site, 20), $site],
            [self::share($this->chosenLately($stage), $byStage, 15), $byStage],
        ];
        $own = array_filter($this->snapshot->ofStudent($student), fn (array $h): bool => $h['campus'] === $this->campus && ($h['class_type'] !== 'trial' || $h['subject'] === $need['subject_id']));
        [$today, $rows] = [SeatFillRankerSnapshot::weekday($this->snapshot->today), []];
        foreach (array_keys($usual) as $time) {
            [$day, $start] = [intdiv($time, 1440), $time % 1440];
            $ahead = ($day - $today + 7) % 7;
            $row = [
                log($site[$time]),
                ...array_map(fn (array $pair): float => log($pair[0][$time] / $pair[1][$time]), $shares),
                log((($starts[$start] ?? 0) + 1) / (max(1, array_sum($starts)) + count($usual) / 7)),
                log(($site[$time - 30] ?? 0.0) + $site[$time] + ($site[$time + 30] ?? 0.0)),
                ...self::ownFacts($own, $day, $start, $start + $need['duration_min']),
                ...[$start % 60 !== 0, $day === 6, $day === 7, $ahead === 0, $ahead === 1, $ahead === 2, $ahead === 3, $ahead === 4, $ahead === 5, $ahead === 0 && $start <= $this->minute],
            ];
            $rows[] = array_filter(array_map('floatval', $row));
        }

        return ['times' => array_keys($usual), 'rows' => $rows];
    }

    /**
     * What to expect before looking at single times: how busy the day is, times how usual the hour is on such a day.
     * Offered are every full hour of the day and the starts people here really keep.
     *
     * @param array<int, int> $visits
     * @param array<int, int> $starts
     * @return array<int, float> time => share, summing to one
     */
    private static function usual(array $visits, array $starts): array
    {
        $kept = array_filter($starts, fn (int $n, int $start): bool => $n >= 3 && $start >= 480 && $start <= 1290, ARRAY_FILTER_USE_BOTH);
        $possible = array_unique([...range(540, 1260, 60), ...array_keys($kept)]);
        sort($possible);
        $perDay = $perKind = [];
        foreach ($visits as $time => $n) {
            $day = intdiv($time, 1440);
            $perDay[$day] = ($perDay[$day] ?? 0) + $n;
            $kind = max(0, $day - 5); // weekdays are alike; Saturday and Sunday each have hours of their own
            $perKind[$kind][$time % 1440] = ($perKind[$kind][$time % 1440] ?? 0) + $n;
        }
        [$usual, $lessons] = [[], array_sum($visits)];
        for ($day = 1; $day <= 7; $day++) {
            $hours = $perKind[max(0, $day - 5)] ?? [];
            foreach ($possible as $start) {
                $anyDay = (($starts[$start] ?? 0) + 0.5) / (max(1, $lessons) + 0.5 * count($possible));
                $usual[$day * 1440 + $start] = (($perDay[$day] ?? 0) + 1) / ($lessons + 7) * (($hours[$start] ?? 0) + 4 * $anyDay) / (array_sum($hours) + 4);
            }
        }

        return self::share($usual, array_fill_keys(array_keys($usual), 0.0), 0);
    }

    /**
     * @param array<int, int|float> $counts
     * @param array<int, float> $base what to expect without counts, worth $trust lessons
     * @return array<int, float>
     */
    private static function share(array $counts, array $base, int $trust): array
    {
        $all = array_sum($counts) + $trust;
        foreach ($base as $time => $expected) {
            $base[$time] = (($counts[$time] ?? 0) + $trust * $expected) / $all;
        }

        return $base;
    }

    /**
     * One vote per student and subject for each time they come, so a long contract does not count more.
     *
     * @return array<int, int> time => votes of everyone but this student
     */
    private function tally(string $by, int|string|bool|null $value, ?int $without): array
    {
        $key = $by.'|'.$value;
        if (!isset($this->tallies[$key])) {
            $this->tallies[$key] = [];
            foreach ($this->habits as $habit) {
                $group = match ($by) {
                    'all' => true,
                    'upcoming' => $habit['upcoming'] > 0,
                    'stage' => SeatFillRankerDemand::band($habit['grade']),
                    default => $habit[$by],
                };
                if ($group === $value) {
                    $this->tallies[$key][$habit['weekday'] * 1440 + $habit['start']][$habit['student']][$habit['subject']] = true;
                }
            }
        }
        $votes = [];
        foreach ($this->tallies[$key] as $time => $students) {
            unset($students[$without ?? -1]);
            $votes[$time] = array_sum(array_map('count', $students));
        }

        return $votes;
    }

    /** @return array<int, float> one vote per enrolment of this school stage; a weekday choice counts for each of the five weekdays alike */
    private function chosenLately(?int $stage): array
    {
        $votes = [];
        foreach ($this->recent as $enrolment) {
            foreach (SeatFillRankerDemand::band($enrolment['grade']) === $stage ? $enrolment['slots'] : [] as [$day, $start]) {
                $days = $day <= 5 ? range(1, 5) : [$day];
                foreach ($days as $each) {
                    $votes[$each * 1440 + $start] = ($votes[$each * 1440 + $start] ?? 0.0) + 1 / count($enrolment['slots']) / count($days);
                }
            }
        }

        return $votes;
    }

    /**
     * @param array<int, Habit> $own the student's lessons here, and trials of the subject asked for
     * @return list<bool> own_busy .. own_trial_day, in the order of NAMES
     */
    private static function ownFacts(array $own, int $day, int $start, int $end): array
    {
        $facts = array_fill(0, 7, false);
        foreach ($own as $habit) {
            [$trial, $sameDay, $sameStart] = [$habit['class_type'] === 'trial', $habit['weekday'] === $day, $habit['start'] === $start];
            $true = [
                !$trial && $sameDay && $start < $habit['end'] && $habit['start'] < $end,
                !$trial && $sameDay,
                !$trial && $sameDay && ($habit['end'] === $start || $habit['start'] === $end),
                !$trial && !$sameDay && $sameStart,
                !$trial && $sameStart && abs($habit['weekday'] - $day) === 1,
                $trial && $sameDay && $sameStart,
                $trial && $sameDay,
            ];
            $facts = array_map(fn (bool $before, bool $now): bool => $before || $now, $facts, $true);
        }

        return $facts;
    }
}
