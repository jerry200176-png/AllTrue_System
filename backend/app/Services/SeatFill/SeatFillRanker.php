<?php

namespace App\Services\SeatFill;

/**
 * Suggests weekly times for one student need, or students for one open seat.
 * Pure PHP: the caller loads the lessons; nothing here reads the database or the clock.
 * Suggestions are not bookings: each one must still pass ScheduleGuardService.
 *
 * Method: (1) estimate how likely each weekly time is for this need from the lessons in
 * the snapshot, (2) pick the times that together cover the most likelihood, skipping any
 * time no teacher can take, (3) name the best conflict-free teacher for each time.
 *
 * @phpstan-import-type Lesson from SeatFillRankerSnapshot
 * @phpstan-import-type Need from SeatFillRankerDemand
 * @phpstan-import-type Grid from SeatFillRankerDemand
 * @phpstan-import-type Demand from SeatFillRankerDemand
 * @phpstan-import-type TeacherPick from SeatFillRankerTeachers
 * @phpstan-type Snapshot array{as_of:string, lessons:list<Lesson>}
 * @phpstan-type Slot array{weekday:int,start_min:int,end_min:int,teacher_id:int,campus_id:int,kind:'open_seat'|'free_time',seats_left:int,score:float,reasons:list<string>}
 */
final class SeatFillRanker
{
    /** Two suggestions on one weekday must start at least this far apart. */
    public const DISTINCT_MINUTES = 60;

    /** @var array<string, float|int> */
    private array $weights;

    /** @var array{snapshot:Snapshot, index:SeatFillRankerSnapshot, teachers:SeatFillRankerTeachers, model:SeatFillRankerDemand}|null */
    private ?array $prepared = null;

    private ?SeatFillTimeModel $learned = null;

    /** @param array<string, float|int> $weights overrides for SeatFillRankerDemand::WEIGHTS (experiments only) */
    public function __construct(array $weights = [])
    {
        $this->weights = $weights + SeatFillRankerDemand::WEIGHTS;
    }

    /** From now on ask this model how likely the times are for the kinds of need it learnt; null = the lessons alone decide. */
    public function useLearned(?SeatFillTimeModel $model): void
    {
        $this->learned = $model;
    }

    /**
     * @param Need $need
     * @param Snapshot $snapshot
     * @return list<Slot>
     */
    public function rankSlots(array $need, array $snapshot, int $top = 5): array
    {
        ['index' => $index, 'teachers' => $teachers, 'model' => $model] = $this->prepare($snapshot);
        $demand = $this->demand($need, $index, $model);
        $tolerance = (int) $this->weights['tolerance'];

        $candidates = [];
        foreach ($demand['all'] as $weekday => $starts) {
            foreach (array_keys($starts) as $start) {
                $pick = $teachers->best($need, $weekday, $start);
                if ($pick !== null) {
                    $candidates[] = ['weekday' => $weekday, 'start' => $start, 'pick' => $pick];
                }
            }
        }

        // Offer the hour people really start at, not a half-hour between two of them.
        $possible = [];
        foreach ($candidates as $c) {
            $possible[$c['weekday']][$c['start']] = $demand['all'][$c['weekday']][$c['start']];
        }
        $candidates = array_filter($candidates, static fn (array $c): bool => self::isUsualStart($possible, $c['weekday'], $c['start'], $tolerance));

        // A learnt likelihood belongs to one exact start; the plain one is a crowd spread over nearby starts.
        $tolerance = isset($demand['learnt']) ? 0 : $tolerance;
        $left = $demand['all'];
        $chosen = [];
        while (count($chosen) < $top && $candidates !== []) {
            $best = null;
            $bestKey = [];
            foreach ($candidates as $candidate) {
                $weekday = $candidate['weekday'];
                $start = $candidate['start'];
                // Likelihood not yet covered by an earlier pick; ties go to the more exact, then earlier time.
                $key = [
                    round(self::massNear($left, $weekday, $start, $tolerance), 9),
                    round($demand['all'][$weekday][$start], 9),
                    $candidate['pick']['fit'],
                    -$weekday,
                    -$start,
                ];
                if ($best === null || $key > $bestKey) {
                    $bestKey = $key;
                    $best = $candidate;
                }
            }
            $weekday = $best['weekday'];
            $start = $best['start'];
            $chosen[] = $this->slot($need, $best['pick'], $weekday, $start, (float) $bestKey[0], $demand, $index);
            foreach (array_keys($left[$weekday] ?? []) as $covered) {
                if (abs($covered - $start) <= $tolerance) {
                    unset($left[$weekday][$covered]);
                }
            }
            $candidates = array_filter($candidates, static fn (array $c): bool => $c['weekday'] !== $weekday
                || abs($c['start'] - $start) >= self::DISTINCT_MINUTES);
        }

        return $chosen;
    }

    /**
     * Which of these needs suits this open seat best? Same scoring, read the other way:
     * how much of each need's own likelihood sits on the seat's time.
     *
     * @param array{teacher_id:int,campus_id:int,weekday:int,start_min:int,end_min:int,seats_left?:int,...} $seat `seats_left` only words the reason
     * @param list<Need> $needs
     * @param Snapshot $snapshot
     * @return list<array{need_index:int, score:float, reasons:list<string>}>
     */
    public function rankNeedsForSeat(array $seat, array $needs, array $snapshot, int $top = 5): array
    {
        ['index' => $index, 'teachers' => $teachers, 'model' => $model] = $this->prepare($snapshot);
        $ranked = [];
        foreach ($needs as $i => $need) {
            if ($need['campus_id'] !== $seat['campus_id']) {
                continue;
            }
            // The newcomer joins the lesson that is already there, so the lesson's length rules.
            $need['duration_min'] = $seat['end_min'] - $seat['start_min'];
            $pick = $teachers->judge($need, $seat['teacher_id'], $seat['weekday'], $seat['start_min']);
            if ($pick === null) {
                continue;
            }
            $pick['seats'] = $seat['seats_left'] ?? $pick['seats'];
            $demand = $this->demand($need, $index, $model);
            $likely = self::massNear($demand['all'], $seat['weekday'], $seat['start_min'], (int) $this->weights['tolerance']);
            $slot = $this->slot($need, $pick, $seat['weekday'], $seat['start_min'], $likely * $pick['fit'], $demand, $index);
            $ranked[] = ['need_index' => $i, 'score' => $slot['score'], 'reasons' => $slot['reasons']];
        }
        usort($ranked, static fn (array $a, array $b): int => [$b['score'], $a['need_index']] <=> [$a['score'], $b['need_index']]);

        return array_slice($ranked, 0, $top);
    }

    /**
     * @param Need $need
     * @return Demand
     */
    private function demand(array $need, SeatFillRankerSnapshot $index, SeatFillRankerDemand $model): array
    {
        $learnt = $this->learned?->likelihood($need, $index);

        return ($learnt === null ? [] : ['all' => $learnt, 'learnt' => true]) + $model->distribution($need);
    }

    /**
     * Callers ask about many seats against one snapshot, so the last one stays ready.
     *
     * @param Snapshot $snapshot
     * @return array{snapshot:Snapshot, index:SeatFillRankerSnapshot, teachers:SeatFillRankerTeachers, model:SeatFillRankerDemand}
     */
    private function prepare(array $snapshot): array
    {
        if ($this->prepared === null || $this->prepared['snapshot'] !== $snapshot) {
            $index = new SeatFillRankerSnapshot($snapshot);
            $this->prepared = [
                'snapshot' => $snapshot,
                'index' => $index,
                'teachers' => new SeatFillRankerTeachers($index, new SeatFillRankerConflicts($index)),
                'model' => new SeatFillRankerDemand($index, $this->weights),
            ];
        }

        return $this->prepared;
    }

    /** @param Grid $mass */
    private static function isUsualStart(array $mass, int $weekday, int $start, int $tolerance): bool
    {
        foreach ($mass[$weekday] as $at => $value) {
            if (abs($at - $start) <= $tolerance && $value > $mass[$weekday][$start]) {
                return false;
            }
        }

        return true;
    }

    /** @param Grid $mass */
    private static function massNear(array $mass, int $weekday, int $start, int $tolerance): float
    {
        $sum = 0.0;
        foreach ($mass[$weekday] ?? [] as $at => $value) {
            if (abs($at - $start) <= $tolerance) {
                $sum += $value;
            }
        }

        return $sum;
    }

    /**
     * @param Need $need
     * @param TeacherPick $pick
     * @param Demand $demand
     * @return Slot
     */
    private function slot(array $need, array $pick, int $weekday, int $start, float $score, array $demand, SeatFillRankerSnapshot $index): array
    {
        return [
            'weekday' => $weekday,
            'start_min' => $start,
            'end_min' => $start + $need['duration_min'],
            'teacher_id' => $pick['teacher'],
            'campus_id' => $need['campus_id'],
            'kind' => $pick['open'] ? 'open_seat' : 'free_time',
            'seats_left' => $pick['seats'],
            'score' => round($score, 6),
            'reasons' => $this->reasons($need, $pick, $weekday, $start, $demand, $index),
        ];
    }

    /**
     * @param Need $need
     * @param TeacherPick $pick
     * @param Demand $demand
     * @return list<string>
     */
    private function reasons(array $need, array $pick, int $weekday, int $start, array $demand, SeatFillRankerSnapshot $index): array
    {
        $tolerance = (int) $this->weights['tolerance'];
        $end = $start + $need['duration_min'];
        $reasons = [];
        if ($pick['open']) {
            $reasons[] = '老師這堂共班課還有 '.$pick['seats'].' 個位子';
        }
        $sameDay = $adjacent = $tried = $sameClock = false;
        foreach ($index->ofStudent($need['student_id'] ?? null) as $habit) {
            if ($habit['weekday'] !== $weekday) {
                $sameClock = $sameClock || ($habit['start'] === $start && $habit['class_type'] !== 'trial' && $index->isStanding($habit));

                continue;
            }
            if (abs($habit['start'] - $start) <= $tolerance) {
                $tried = true;
            } elseif ($index->isStanding($habit)) {
                $sameDay = true;
                $adjacent = $adjacent || abs($habit['end'] - $start) <= $tolerance || abs($habit['start'] - $end) <= $tolerance;
            }
        }
        if ($tried) {
            $reasons[] = '學生來上過這個時間的課';
        }
        if ($adjacent) {
            $reasons[] = '接著學生原本的課，同一天來一趟就好';
        } elseif ($sameDay) {
            $reasons[] = '學生這天本來就會來';
        }
        if ($sameClock) {
            $reasons[] = '學生別天也在這個鐘點上課';
        }
        // "Often" = at least twice what an even spread over a week of times would give.
        $even = 2 / max(1, array_sum(array_map('count', $demand['all'])));
        if (self::massNear($demand['crowd'], $weekday, $start, $tolerance) >= $even) {
            $reasons[] = '情況相近的學生常在這個時間上課';
        }
        if ($pick['knows_student']) {
            $reasons[] = '學生上過這位老師的這一科';
        } elseif ($pick['knows_grade']) {
            $reasons[] = '老師教過這個學程的這一科';
        }
        if ($reasons === []) {
            $reasons[] = $pick['on_site'] ? '老師這時段在班內而且有空' : '老師這時段沒有排課，要先問老師';
        }

        return $reasons;
    }
}
