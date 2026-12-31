<?php

namespace App\Services\SeatFill;

/**
 * Read-only index over the lessons known on one day. Pure PHP: no database, no clock.
 *
 * Dated lessons are folded into weekly "habits": one student with one teacher at one
 * weekday + start. A habit remembers the dates it was seen on, so a caller can tell a
 * standing weekly lesson from a one-off. `held` = the student really came; where a lesson does not
 * say, every lesson before today counts.
 *
 * @phpstan-type Lesson array{student_id:int|null,teacher_id:int|null,campus_id:int,subject_id:int|null,grade:int|null,class_type:string,date:string,start_min:int,end_min:int,home_campus_id?:int|null,held?:bool}
 * @phpstan-type Habit array{student:int,teacher:int,campus:int,home:int,subject:int,grade:int|null,class_type:string,weekday:int,start:int,end:int,first:int,last:int,count:int,upcoming:int,held:int,days:array<int,true>}
 */
final class SeatFillRankerSnapshot
{
    /** A past lesson still counts as a standing weekly booking when it ran within this many days. */
    public const STANDING_DAYS = 14;

    /** @var array<int, Habit> */
    public array $habits = [];

    /** @var array<int, array<int, list<int>>> teacher => weekday => habit keys */
    private array $byTeacher = [];

    /** @var array<int, list<int>> student => habit keys */
    private array $byStudent = [];

    /** @var array<int, list<int>> campus => habit keys */
    private array $byCampus = [];

    public readonly int $today;

    /** @param array{as_of:string, lessons:list<Lesson>} $snapshot */
    public function __construct(array $snapshot)
    {
        $this->today = self::dayNumber($snapshot['as_of']);
        $keys = [];
        foreach ($snapshot['lessons'] as $lesson) {
            $day = self::dayNumber($lesson['date']);
            $weekday = self::weekday($day);
            $student = (int) ($lesson['student_id'] ?? 0);
            $teacher = (int) ($lesson['teacher_id'] ?? 0);
            $subject = (int) ($lesson['subject_id'] ?? 0);
            $start = (int) $lesson['start_min'];
            $end = (int) $lesson['end_min'];
            if ($end <= $start) {
                continue;
            }
            // campus_id = the building (who can clash); home = which campus of that building it belongs to.
            $home = (int) ($lesson['home_campus_id'] ?? $lesson['campus_id']);
            $id = $home.'|'.$student.'|'.$teacher.'|'.$lesson['campus_id'].'|'.$subject.'|'.$lesson['class_type'].'|'.$weekday.'|'.$start.'|'.$end;
            $upcoming = $day >= $this->today ? 1 : 0;
            $held = (int) ($lesson['held'] ?? $day < $this->today);
            if (isset($keys[$id])) {
                $habit = &$this->habits[$keys[$id]];
                $habit['first'] = min($habit['first'], $day);
                $habit['last'] = max($habit['last'], $day);
                $habit['count']++;
                $habit['upcoming'] += $upcoming;
                $habit['held'] += $held;
                $habit['days'][$day] = true;
                unset($habit);

                continue;
            }
            $key = count($this->habits);
            $keys[$id] = $key;
            $this->habits[$key] = [
                'student' => $student,
                'teacher' => $teacher,
                'campus' => (int) $lesson['campus_id'],
                'home' => $home,
                'subject' => $subject,
                'grade' => isset($lesson['grade']) ? (int) $lesson['grade'] : null,
                'class_type' => (string) $lesson['class_type'],
                'weekday' => $weekday,
                'start' => $start,
                'end' => $end,
                'first' => $day,
                'last' => $day,
                'count' => 1,
                'upcoming' => $upcoming,
                'held' => $held,
                'days' => [$day => true],
            ];
            $this->byTeacher[$teacher][$weekday][] = $key;
            $this->byStudent[$student][] = $key;
            $this->byCampus[(int) $lesson['campus_id']][] = $key;
        }
    }

    /** Days since 1970-01-01 for a Y-m-d date. */
    public static function dayNumber(string $date): int
    {
        static $cache = [];

        return $cache[$date] ??= intdiv((int) gmmktime(0, 0, 0, (int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)), 86400);
    }

    /** ISO weekday (1 = Monday .. 7 = Sunday). 1970-01-01 was a Thursday. */
    public static function weekday(int $dayNumber): int
    {
        return (($dayNumber + 3) % 7 + 7) % 7 + 1;
    }

    /**
     * Is this habit still holding its weekly place from today on?
     *
     * @param Habit $habit
     */
    public function isStanding(array $habit): bool
    {
        return $habit['upcoming'] > 0 || $habit['last'] >= $this->today - self::STANDING_DAYS;
    }

    /** @return list<Habit> */
    public function ofTeacher(int $teacher, int $weekday): array
    {
        return $this->pick($this->byTeacher[$teacher][$weekday] ?? []);
    }

    /** @return list<Habit> */
    public function ofStudent(?int $student): array
    {
        return $student === null || $student <= 0 ? [] : $this->pick($this->byStudent[$student] ?? []);
    }

    /** @return list<Habit> */
    public function ofCampus(int $campus): array
    {
        return $this->pick($this->byCampus[$campus] ?? []);
    }

    /**
     * @param list<int> $keys
     * @return list<Habit>
     */
    private function pick(array $keys): array
    {
        return array_map(fn (int $key): array => $this->habits[$key], $keys);
    }
}
