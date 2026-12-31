<?php

namespace App\Services\SeatFill;

/**
 * ABOUTME: Decides whose turn it is to be on tonight's call list, so that one family is not called again and again.
 * ABOUTME: Works from the date and a fixed number per student alone, because the engine writes nothing down.
 *
 * The rule, with repeat_days = 16:
 * - A student has one turn in every 16 days. A stable hash of the student id picks the day, so the turns of a campus spread
 *   evenly over that time, and running the same date again gives the same list.
 * - 16 is no whole number of weeks, so a student's turn moves on two weekdays each time. A seat only shows up in the days
 *   just before its lesson; with whole weeks some students would have their turn on the wrong weekday for ever.
 * - Students with the same turn day who suit the same seat take the first place by rotation, each time the next best.
 * - A student who came to try a subject in the last after_trial_days and has not enrolled may be listed every other day, because
 *   that is when families decide. "Every other day" follows the calendar and the same hash, not the trial, so a second trial
 *   can never put the student on two lists in a row.
 * - After those days the student rests for 16 days before the ordinary turns start again.
 * - A family that filled in the inquiry form has its turn the day after, then every 16 days while the inquiry is open.
 * - A student whose lessons ran out is asked about renewing once, the day before the first lesson that is missing. That one
 *   call does not wait for the student's own turn, which could come after the seat has been given up.
 *
 * Whoever has a turn but no fitting seat that day waits for the next turn.
 *
 * @phpstan-import-type SnapshotLesson from SeatFillSnapshotLoader
 */
final class SeatFillTurns
{
    private readonly int $today;

    /**
     * Even, so that the every-other-day turns and the ordinary ones never fall on neighbouring days, and no multiple of
     * seven, so that turns move through the week. Another setting is rounded up. 0 = no turns.
     */
    private readonly int $cycle;

    /** @var array<int, int> student => day of the last trial */
    private array $lastTrial = [];

    /** @param list<SnapshotLesson> $lessons */
    public function __construct(string $asOf, array $lessons)
    {
        $this->today = self::day($asOf);
        $even = 2 * intdiv(max(0, (int) config('seat_fill.repeat_days')) + 1, 2);
        $this->cycle = $even > 0 && $even % 7 === 0 ? $even + 2 : $even;
        foreach ($lessons as $lesson) {
            if ($lesson['student_id'] !== null && $lesson['class_type'] === 'trial' && $lesson['held']) {
                $this->lastTrial[$lesson['student_id']] = max($this->lastTrial[$lesson['student_id']] ?? 0, self::day($lesson['date']));
            }
        }
    }

    /** @param array{kind:string,student_id:int|null,since:string|null,...} $need */
    public function due(array $need): bool
    {
        if ($this->cycle === 0) {
            return true;
        }
        if ($need['student_id'] === null) {
            return $need['since'] !== null && ($this->today - self::day($need['since'])) % $this->cycle === 1;
        }

        return $need['kind'] === 'after_trial' ? ($this->today - self::offset($need['student_id'])) % 2 === 0 : $this->studentDue($need['student_id']);
    }

    /** Is this the student's own turn in the cycle, and not in or just after the days following a trial? */
    public function studentDue(int $student): bool
    {
        if ($this->cycle === 0) {
            return true;
        }
        $rested = !isset($this->lastTrial[$student])
            || $this->today - $this->lastTrial[$student] > (int) config('seat_fill.after_trial_days') + $this->cycle;

        return $rested && ($this->today - self::offset($student)) % $this->cycle === 0;
    }

    /** Is this the morning to ask a student whose last lesson at a weekly place was on that day? */
    public function renewalDue(string $lastLesson): bool
    {
        return $this->cycle === 0 || $this->today - self::day($lastLesson) === 6;
    }

    /**
     * Puts the next one in front each time these people have a turn, so that everybody comes first once.
     *
     * @template T
     * @param list<T> $people always given in the same order
     * @return list<T>
     */
    public function rotate(array $people, string $kind): array
    {
        $every = $kind === 'after_trial' ? min(2, $this->cycle) : $this->cycle;
        $turn = $every === 0 ? 0 : intdiv($this->today, $every);
        $count = max(1, count($people));
        // A seat of one weekday meets the same turn day every seventh turn, so seven people need a step that is not seven.
        $first = ($count % 7 === 0 ? $turn % 7 + intdiv($turn, 7) : $turn) % $count;

        return [...array_slice($people, $first), ...array_slice($people, 0, $first)];
    }

    private static function offset(int $student): int
    {
        return crc32('seat-fill|'.$student) % 10000;
    }

    private static function day(string $date): int
    {
        return intdiv((int) strtotime(substr($date, 0, 10).' UTC'), 86400);
    }
}
