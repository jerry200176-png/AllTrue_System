<?php

namespace App\Services\SeatFill;

/**
 * ABOUTME: Decides whose turn it is to be on tonight's call list, so that one family is not called again and again.
 * ABOUTME: Works from the date and a fixed number per student alone, because the engine writes nothing down.
 *
 * The rule, with repeat_days = 14:
 * - A student has one turn in every 14 days. A stable hash of the student id picks the day, so the turns of a campus spread
 *   evenly over the two weeks, and running the same date again gives the same list.
 * - A student who tried a subject in the last after_trial_days and has not enrolled may be listed every other day, because
 *   that is when families decide. "Every other day" follows the calendar and the same hash, not the trial, so a second trial
 *   can never put the student on two lists in a row.
 * - After those days the student rests for 14 days before the ordinary turns start again.
 * - A family that filled in the inquiry form has its turn the day after, then every 14 days while the inquiry is open.
 * - A student who may renew is asked first about that seat, so that student has to have a turn too.
 *
 * Whoever has a turn but no fitting seat that day waits for the next turn.
 *
 * @phpstan-import-type SnapshotLesson from SeatFillSnapshotLoader
 */
final class SeatFillTurns
{
    private readonly int $today;

    /** An even number of days, so that the every-other-day turns and the ordinary ones never fall on neighbouring days. 0 = no turns. */
    private readonly int $cycle;

    /** @var array<int, int> student => day of the last trial */
    private array $lastTrial = [];

    /** @param list<SnapshotLesson> $lessons */
    public function __construct(string $asOf, array $lessons)
    {
        $this->today = self::day($asOf);
        $this->cycle = 2 * intdiv(max(0, (int) config('seat_fill.repeat_days')) + 1, 2);
        foreach ($lessons as $lesson) {
            if ($lesson['student_id'] !== null && $lesson['class_type'] === 'trial' && $lesson['date'] < $asOf) {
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

    private static function offset(int $student): int
    {
        return crc32('seat-fill|'.$student) % 10000;
    }

    private static function day(string $date): int
    {
        return intdiv((int) strtotime(substr($date, 0, 10).' UTC'), 86400);
    }
}
