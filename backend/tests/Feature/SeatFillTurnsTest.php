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
        config(['seat_fill.repeat_days' => 16, 'seat_fill.after_trial_days' => 14]);
    }

    public function test_every_student_has_exactly_one_turn_in_sixteen_days_and_the_turns_are_spread(): void
    {
        $perDay = [];
        foreach (range(1, 700) as $student) {
            $days = $this->days($student, 'add_subject', 48);
            $this->assertCount(3, $days, "student $student");
            $this->assertSame([16, 16], [$days[1] - $days[0], $days[2] - $days[1]]);
            $this->assertSame($days, $this->days($student, 'makeup', 48), 'the turn belongs to the student, not to the reason');
            $perDay[$days[0]] = ($perDay[$days[0]] ?? 0) + 1;
        }
        $this->assertCount(16, $perDay);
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
            $this->assertGreaterThanOrEqual(16, $after[0] - max($during));
        }
    }

    public function test_a_trial_nobody_came_to_changes_no_turns(): void
    {
        foreach (range(1, 40) as $student) {
            $missed = array_filter(range(11, 60), fn (int $day): bool => $this->turns($day, $student, [10], false)->studentDue($student));
            $this->assertSame(array_filter(range(11, 60), fn (int $day): bool => $this->turns($day, $student, [])->studentDue($student)), $missed, "student $student");
        }
    }

    public function test_a_student_whose_lessons_ran_out_is_asked_once_on_the_eve_of_the_first_missed_lesson(): void
    {
        $asked = array_values(array_filter(range(1, 30), fn (int $day): bool => $this->turns($day, 1, [])->renewalDue(self::FROM)));
        $this->assertSame([6], $asked);
        config(['seat_fill.repeat_days' => 0]);
        $this->assertTrue($this->turns(3, 1, [])->renewalDue(self::FROM));
    }

    public function test_an_inquiry_has_its_first_turn_the_day_after_it_came_in(): void
    {
        $due = fn (int $day): bool => $this->turns($day, 1, [])->due(['kind' => 'trial', 'student_id' => null, 'since' => self::FROM]);
        $this->assertSame([1, 17, 33], array_values(array_filter(range(0, 40), $due)));
    }

    public function test_odd_numbers_and_whole_weeks_are_rounded_up_and_zero_switches_the_turns_off(): void
    {
        foreach ([1 => 2, 6 => 6, 9 => 10, 13 => 16, 14 => 16, 15 => 16, 16 => 16, 28 => 30] as $asked => $used) {
            config(['seat_fill.repeat_days' => $asked]);
            $days = $this->days(5, 'add_subject', 2 * $used);
            $this->assertSame([2, $used], [count($days), $days[1] - $days[0]], "asked for $asked days");
        }
        foreach ([0, -5] as $none) {
            config(['seat_fill.repeat_days' => $none]);
            $this->assertCount(42, $this->days(5, 'add_subject', 42));
        }
    }

    public function test_every_student_has_a_turn_on_every_weekday_sooner_or_later(): void
    {
        foreach (range(1, 20) as $student) {
            $weekdays = array_unique(array_map(fn (int $day): int => $day % 7, $this->days($student, 'add_subject', 7 * 16)));
            $this->assertCount(7, $weekdays, "student $student");
        }
    }

    public function test_people_with_the_same_turn_day_take_the_first_place_in_rotation(): void
    {
        $order = fn (int $day, string $kind): array => $this->turns($day, 1, [])->rotate(['a', 'b', 'c'], $kind);
        $firsts = fn (int $step, string $kind): array => array_map(fn (int $time): string => $order(3 + $time * $step, $kind)[0], [0, 1, 2]);
        $this->assertEqualsCanonicalizing(['a', 'b', 'c'], $firsts(16, 'add_subject'));
        $this->assertEqualsCanonicalizing(['a', 'b', 'c'], $firsts(2, 'after_trial'));
        $this->assertEqualsCanonicalizing(['a', 'b', 'c'], $order(5, 'makeup'), 'nobody gets lost');
        $this->assertSame([], $this->turns(5, 1, [])->rotate([], 'makeup'));
        config(['seat_fill.repeat_days' => 0]);
        $this->assertSame(['a', 'b', 'c'], $order(5, 'after_trial'));
    }

    public function test_a_seat_of_one_weekday_puts_everybody_in_front_however_many_wait(): void
    {
        config(['seat_fill.repeat_days' => 16]);
        foreach (range(1, 15) as $waiting) {
            $first = [];
            // The same turn day meets the same weekday once in seven turns.
            for ($night = 0; $night < 7 * 16 * $waiting; $night += 7 * 16) {
                $turns = new SeatFillTurns(Carbon::parse(self::FROM)->addDays($night)->toDateString(), []);
                $first[] = $turns->rotate(range(1, $waiting), 'add_subject')[0];
            }
            $this->assertCount($waiting, array_unique($first), "$waiting students wait for one seat");
        }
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
    private function turns(int $day, int $student, array $trialDays, bool $held = true): SeatFillTurns
    {
        $date = fn (int $n): string => Carbon::parse(self::FROM)->addDays($n)->toDateString();

        return new SeatFillTurns($date($day), array_map(fn (int $n): array => ['student_id' => $student, 'teacher_id' => 1, 'campus_id' => 1, 'home_campus_id' => 1, 'subject_id' => 1,
            'grade' => 8, 'class_type' => 'trial', 'date' => $date($n), 'start_min' => 1080, 'end_min' => 1200, 'held' => $held], $trialDays));
    }
}
