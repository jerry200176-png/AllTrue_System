<?php

namespace Tests\Support;

/**
 * ABOUTME: Makes up past lessons in the shape SeatFillPastEnrolments reads, for the tests of what the seat-fill engine learns.
 * ABOUTME: In the big invented past every student keeps to one hour: whoever starts at 17:00 adds a subject at 17:00 too, never at 19:00.
 */
trait InventedEnrolments
{
    /**
     * One contract with its lessons, typed at one sitting.
     *
     * @param list<string> $dates
     * @param array<string, mixed> $extra
     * @return list<array<string, mixed>>
     */
    private function contract(int $id, int $student, string $typed, array $dates, int $start = 1080, array $extra = []): array
    {
        $at = (int) strtotime($typed.' UTC');

        return array_map(fn (string $date): array => $extra + [
            'contract_id' => $id, 'registered' => $at, 'student_id' => $student, 'teacher_id' => 7, 'campus_id' => 1, 'subject_id' => 1, 'grade' => 8,
            'class_type' => 'one_on_two', 'date' => $date, 'first_date' => $date, 'start_min' => $start, 'end_min' => $start + 120,
            'status' => 'scheduled', 'created' => $at, 'updated' => $at,
        ], $dates);
    }

    /** @return list<string> four dates a week apart, from the first such weekday after the day */
    private function fourWeeks(string $after, int $weekday): array
    {
        $first = (int) strtotime($after.' UTC') + 86400;
        while ((int) gmdate('N', $first) !== $weekday) {
            $first += 86400;
        }

        return array_map(fn (int $week): string => gmdate('Y-m-d', $first + $week * 7 * 86400), range(0, 3));
    }

    /**
     * Two students a day enrol, one at 17:00 and one at 19:00; ten days later each adds a subject on another day at the same hour.
     *
     * @return list<array<string, mixed>>
     */
    private function steadyFamilies(string $today, int $students = 170): array
    {
        $lessons = [];
        for ($n = 1; $n <= $students; $n++) {
            $typed = (int) strtotime($today.' 10:00 UTC') - (15 + intdiv($n, 2)) * 86400 + $n * 60;
            foreach ([0, 1] as $second) {
                $day = gmdate('Y-m-d', $typed + $second * 10 * 86400);
                $weekday = ($n + 2 * $second) % 5 + 1;
                $lessons[] = $this->contract(2 * $n + $second, $n, $day.gmdate(' H:i', $typed), $this->fourWeeks($day, $weekday), $n % 2 === 1 ? 1020 : 1140,
                    ['subject_id' => 1 + $second, 'teacher_id' => 1 + $n % 9]);
            }
        }

        return array_merge(...$lessons);
    }
}
