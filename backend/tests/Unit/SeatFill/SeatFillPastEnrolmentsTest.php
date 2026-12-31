<?php

namespace Tests\Unit\SeatFill;

use App\Services\SeatFill\SeatFillPastEnrolments;
use PHPUnit\Framework\TestCase;
use Tests\Support\InventedEnrolments;

/**
 * ABOUTME: Checks which lessons on record count as a family choosing a new weekly time, and what the timetable looked like before.
 * ABOUTME: Every person, lesson and date is invented; 2030-05-06 is a Monday.
 */
class SeatFillPastEnrolmentsTest extends TestCase
{
    use InventedEnrolments;

    private const TYPED = '2030-05-06 14:00';

    public function test_a_new_contract_is_an_enrolment_at_its_weekly_times(): void
    {
        $lessons = $this->contract(1, 5, self::TYPED, ['2030-05-08', '2030-05-15', '2030-05-22', '2030-05-25']);

        $found = (new SeatFillPastEnrolments($lessons))->all;

        $this->assertCount(1, $found);
        $this->assertSame([[3, 1080]], $found[0]['slots'], 'the single Saturday lesson is no weekly time');
        $this->assertSame([5, 1, 8, 'one_on_two', 120], [$found[0]['student_id'], $found[0]['subject_id'], $found[0]['grade'], $found[0]['class_type'], $found[0]['duration_min']]);
    }

    public function test_without_a_weekly_time_every_time_counts(): void
    {
        $found = (new SeatFillPastEnrolments($this->contract(1, 5, self::TYPED, ['2030-05-08', '2030-05-10'])))->all;
        $this->assertSame([[3, 1080], [5, 1080]], $found[0]['slots']);
    }

    public function test_a_renewal_is_not_an_enrolment_but_another_subject_is(): void
    {
        $before = $this->contract(1, 5, '2030-03-01 14:00', ['2030-03-06', '2030-03-13']);
        $this->assertSame(1, $this->found($before, $this->contract(2, 5, self::TYPED, ['2030-05-08'])));
        $this->assertSame(2, $this->found($before, $this->contract(2, 5, self::TYPED, ['2030-05-08'], 1080, ['subject_id' => 2])));
        $this->assertSame(2, $this->found($before, $this->contract(2, 6, self::TYPED, ['2030-05-08'])));
        $longAgo = $this->contract(1, 5, '2029-11-01 14:00', ['2029-11-07', '2029-11-14']);
        $this->assertSame(2, $this->found($longAgo, $this->contract(2, 5, self::TYPED, ['2030-05-08'])), 'coming back after half a year is a new choice');
    }

    public function test_the_contract_after_a_trial_is_an_enrolment(): void
    {
        $trial = $this->contract(1, 5, '2030-04-29 14:00', ['2030-05-01'], 1080, ['class_type' => 'trial']);
        $this->assertSame(2, $this->found($trial, $this->contract(2, 5, self::TYPED, ['2030-05-08'])));
    }

    public function test_old_records_typed_in_later_are_not_choices(): void
    {
        $this->assertSame(0, $this->found($this->contract(1, 5, self::TYPED, ['2030-03-06', '2030-05-08'])), 'copied in');
        $this->assertSame(0, $this->found($this->contract(1, 5, self::TYPED, ['2030-05-01'])), 'all in the past');
        $this->assertSame(0, $this->found($this->contract(1, 5, self::TYPED, ['2030-05-08'], 1080, ['registered' => (int) strtotime('2030-04-01 UTC')])), 'lessons rebuilt');
    }

    public function test_the_timetable_is_shown_as_it_stood_the_evening_before(): void
    {
        $later = (int) strtotime('2030-05-20 UTC');
        $typed = '2030-04-20 14:00';
        $past = new SeatFillPastEnrolments([
            ...$this->contract(1, 11, $typed, ['2030-05-09'], 600, ['status' => 'cancelled', 'updated' => $later]),
            ...$this->contract(2, 12, $typed, ['2030-05-09'], 660, ['status' => 'cancelled']),
            ...$this->contract(3, 13, $typed, ['2030-05-24'], 720, ['first_date' => '2030-05-10', 'updated' => $later]),
            ...$this->contract(4, 14, '2030-05-06 09:00', ['2030-05-09'], 780),
            ...$this->contract(5, 15, $typed, ['2030-05-09'], 840, ['campus_id' => 2]),
            ...$this->contract(6, 5, self::TYPED, ['2030-05-08']),
        ]);

        $before = $past->timetableBefore($past->all[array_key_last($past->all)]);

        $this->assertSame('2030-05-06', $before['as_of']);
        $this->assertSame(
            [[600, '2030-05-09'], [720, '2030-05-10']],
            array_map(fn (array $l): array => [$l['start_min'], $l['date']], $before['lessons']),
            'cancelled or moved only later still stands; cancelled before, typed that same day, another campus and its own lessons do not',
        );
    }

    public function test_recent_leaves_out_what_was_typed_too_late_to_be_known(): void
    {
        $past = new SeatFillPastEnrolments($this->contract(1, 5, self::TYPED, ['2030-05-08']));
        $this->assertCount(0, $past->recent((int) strtotime('2030-05-07 UTC'), 60));
        $this->assertCount(1, $past->recent((int) strtotime('2030-05-08 UTC'), 60));
        $this->assertCount(0, $past->recent((int) strtotime('2030-07-08 UTC'), 60));
    }

    /** @param list<array<string, mixed>> ...$contracts */
    private function found(array ...$contracts): int
    {
        return count((new SeatFillPastEnrolments(array_merge(...$contracts)))->all);
    }
}
