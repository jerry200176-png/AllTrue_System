<?php

namespace Tests\Feature;

use App\Services\SeatFill\SeatFillTurns;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * ABOUTME: Checks how often one family may come up on the nightly call list, without a database.
 * ABOUTME: Runs many days in a row for invented students and looks at the gaps between their turns.
 */
class SeatFillTurnsTest extends TestCase
{
    private const FROM = '2026-06-08';

    protected function setUp(): void
    {
        parent::setUp();
        config(['seat_fill.repeat_days' => 14, 'seat_fill.after_trial_days' => 14]);
    }

    public function test_every_student_has_exactly_one_turn_in_fourteen_days_and_the_turns_are_spread(): void
    {
        $perDay = [];
        foreach (range(1, 700) as $student) {
            $days = $this->days($student, 'add_subject', 42);
            $this->assertCount(3, $days, "student $student");
            $this->assertSame([14, 14], [$days[1] - $days[0], $days[2] - $days[1]]);
            $this->assertSame($days, $this->days($student, 'makeup', 42), 'the turn belongs to the student, not to the reason');
            $perDay[$days[0]] = ($perDay[$days[0]] ?? 0) + 1;
        }
        $this->assertCount(14, $perDay);
        $this->assertGreaterThan(20, min($perDay));
        $this->assertLessThan(90, max($perDay));
    }

    public function test_after_a_trial_every_other_day_then_a_rest_and_never_two_days_running(): void
    {
        foreach (range(1, 60) as $student) {
            $listed = [];
            foreach (range(0, 69) as $day) {
                // Trials on day 10 and, of another subject, on day 13; the after-trial need lives for fourteen days.
                $recent = $day > 10 && $day <= 27;
                if (($recent && $this->turns($day, $student, [10, 13])->due($this->need('after_trial', $student))) || $this->turns($day, $student, [10, 13])->due($this->need('makeup', $student))) {
                    $listed[] = $day;
                }
            }
            $gaps = array_map(fn (int $a, int $b): int => $b - $a, array_slice($listed, 0, -1), array_slice($listed, 1));
            $this->assertGreaterThan(1, min($gaps), "student $student: two days running");
            $during = array_values(array_filter($listed, fn (int $day): bool => $day > 10 && $day <= 27));
            $this->assertGreaterThanOrEqual(8, count($during));
            $after = array_values(array_filter($listed, fn (int $day): bool => $day > 27));
            $this->assertNotEmpty($after, 'the ordinary turns come back');
            $this->assertGreaterThanOrEqual(14, $after[0] - max($during));
        }
    }

    public function test_an_inquiry_has_its_first_turn_the_day_after_it_came_in(): void
    {
        $due = fn (int $day): bool => $this->turns($day, 1, [])->due(['kind' => 'trial', 'student_id' => null, 'since' => self::FROM]);
        $this->assertSame([1, 15, 29], array_values(array_filter(range(0, 35), $due)));
    }

    public function test_an_odd_number_of_days_is_rounded_up_and_zero_switches_the_turns_off(): void
    {
        config(['seat_fill.repeat_days' => 13]);
        $this->assertCount(3, $this->days(5, 'add_subject', 42));
        config(['seat_fill.repeat_days' => 0]);
        $this->assertCount(42, $this->days(5, 'add_subject', 42));
    }

    /** @return list<int> the days from FROM on which this student has a turn */
    private function days(int $student, string $kind, int $howMany): array
    {
        return array_values(array_filter(range(0, $howMany - 1), fn (int $day): bool => $this->turns($day, $student, [])->due($this->need($kind, $student))));
    }

    /** @return array{kind:string,student_id:int,since:null} */
    private function need(string $kind, int $student): array
    {
        return ['kind' => $kind, 'student_id' => $student, 'since' => null];
    }

    /** @param list<int> $trialDays */
    private function turns(int $day, int $student, array $trialDays): SeatFillTurns
    {
        $date = fn (int $n): string => Carbon::parse(self::FROM)->addDays($n)->toDateString();

        return new SeatFillTurns($date($day), array_map(fn (int $n): array => ['student_id' => $student, 'teacher_id' => 1, 'campus_id' => 1, 'home_campus_id' => 1, 'subject_id' => 1,
            'grade' => 8, 'class_type' => 'trial', 'date' => $date($n), 'start_min' => 1080, 'end_min' => 1200], $trialDays));
    }
}
