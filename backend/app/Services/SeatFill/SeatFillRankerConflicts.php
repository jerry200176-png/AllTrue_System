<?php

namespace App\Services\SeatFill;

use App\Support\ClassTypeCapacity;

/**
 * Pre-filter that keeps the ranker from naming a time that is plainly taken.
 * It is only a filter over the snapshot: ScheduleGuardService stays the one authority
 * and every suggestion must still pass it before a person sees it.
 *
 * @phpstan-import-type Habit from SeatFillRankerSnapshot
 */
final class SeatFillRankerConflicts
{
    /** Same absolute ceiling as the schedule guard: never more than three students at once. */
    public const TEACHER_MAX = 3;

    /** @var array<string, array{seats:int, sharing:list<Habit>}> */
    private array $memo = [];

    public function __construct(private readonly SeatFillRankerSnapshot $snapshot)
    {
    }

    /**
     * Seats this teacher still has for one more student of this class type (0 = cannot take it),
     * plus the lessons the newcomer would sit beside.
     *
     * @return array{seats:int, sharing:list<Habit>}
     */
    public function teacherSeats(int $teacher, int $campus, int $weekday, int $start, int $end, string $classType, ?int $student): array
    {
        $key = "$teacher|$campus|$weekday|$start|$end|$classType|".(int) $student;

        return $this->memo[$key] ??= $this->countSeats($teacher, $campus, $weekday, $start, $end, $classType, $student);
    }

    /** @return array{seats:int, sharing:list<Habit>} */
    private function countSeats(int $teacher, int $campus, int $weekday, int $start, int $end, string $classType, ?int $student): array
    {
        $none = ['seats' => 0, 'sharing' => []];
        $sharing = [];
        $people = [];
        foreach ($this->snapshot->ofTeacher($teacher, $weekday) as $habit) {
            if ($habit['start'] >= $end || $habit['end'] <= $start || ! $this->snapshot->isStanding($habit)) {
                continue;
            }
            if ($student !== null && $habit['student'] === $student) {
                continue; // the student's own week is studentFree()'s job
            }
            if ($habit['campus'] !== $campus || $habit['class_type'] === 'one_on_one') {
                return $none;
            }
            if ($classType === 'trial' && $habit['class_type'] === 'trial') {
                return $none;
            }
            // A held seat without a name is still one person.
            $people[$habit['student'] > 0 ? $habit['student'] : 'held-'.count($people)] = true;
            $sharing[] = $habit;
        }
        // A trial student sits in on a shared lesson, so only the absolute ceiling applies.
        $capacity = $classType === 'trial' ? self::TEACHER_MAX : min(self::TEACHER_MAX, ClassTypeCapacity::for($classType));

        return ['seats' => max(0, $capacity - count($people)), 'sharing' => $sharing];
    }

    /**
     * @param list<array{weekday:int,start_min?:int|null,end_min?:int|null}> $unavailable
     */
    public function studentFree(?int $student, array $unavailable, int $weekday, int $start, int $end): bool
    {
        foreach ($unavailable as $block) {
            if ((int) $block['weekday'] === $weekday
                && (int) ($block['start_min'] ?? 0) < $end
                && (int) ($block['end_min'] ?? 1440) > $start) {
                return false;
            }
        }
        foreach ($this->snapshot->ofStudent($student) as $habit) {
            if ($habit['weekday'] === $weekday && $habit['start'] < $end && $habit['end'] > $start
                && $this->snapshot->isStanding($habit)
                // A trial that already happened does not hold the student's time any more.
                && ($habit['class_type'] !== 'trial' || $habit['last'] > $this->snapshot->today)) {
                return false;
            }
        }

        return true;
    }
}
