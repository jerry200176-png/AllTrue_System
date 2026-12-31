<?php

namespace Tests\Feature;

use App\Services\SeatFill\SeatFillPlanner;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InventedTimetable;
use Tests\TestCase;

/**
 * ABOUTME: Runs the seat-fill plan on many mornings and checks that everybody with a fitting seat is reached in time.
 * ABOUTME: Covers seats on one weekday only, students who share a turn day, and turns around trials; all data is invented.
 */
class SeatFillFairTurnsTest extends TestCase
{
    use InventedTimetable, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['seat_fill.repeat_days' => 16]);
    }

    public function test_a_seat_on_one_weekday_reaches_students_of_every_turn_day(): void
    {
        // Something to fill from Monday to Saturday, but maths only on Saturday.
        foreach (range(1, 6) as $weekday) {
            $regular = $this->student();
            DB::table('scheduling_notes')->insert(['campus_id' => $this->campus, 'student_id' => $regular, 'kind' => 'fixed']); // only the others are looked for
            $this->weekly($regular, $this->teacher(), $weekday, '14:00', $weekday === 6 ? self::MATH : self::ENGLISH, 'one_on_three', null, null, 120, 12);
        }
        $waiting = [];
        foreach (range(0, 15) as $offset) {
            $student = $this->student();
            $this->weekly($student, $this->teacher(), 5, '18:00', self::ENGLISH, 'one_on_two', null, null, 120, 12);
            $waiting[$this->withTurnAfter($student, $offset)] = $offset;
        }
        $this->assertSame([], $this->neverOffered($waiting, 4), 'four turns are enough for everybody');
    }

    public function test_everybody_who_shares_a_turn_day_and_a_seat_is_in_front_once(): void
    {
        $this->weekly($this->student(), $this->teacher(), 3, '18:00', self::MATH, 'one_on_two', null, null, 120, 12);
        $waiting = [];
        // They do not suit the seat equally well: some come at that hour on another day, some at another hour.
        foreach (['18:00', '18:00', '16:00', '10:00'] as $start) {
            $student = $this->student();
            $this->weekly($student, $this->teacher(), 5, $start, self::ENGLISH, 'one_on_two', null, null, 120, 12);
            $waiting[$this->withTurnAfter($student, 1)] = 1;
        }
        $this->assertSame([], $this->neverOffered($waiting, 4));
    }

    /**
     * Plans only on the mornings somebody has a turn.
     *
     * @param array<int, int> $waiting student => days from TODAY to the first turn
     * @return list<int> students who were not offered maths in this many turns
     */
    private function neverOffered(array $waiting, int $turns): array
    {
        $mornings = [];
        foreach (array_unique($waiting) as $first) {
            foreach (range(0, $turns - 1) as $turn) {
                $mornings[] = $first + 16 * $turn;
            }
        }
        sort($mornings);
        $reached = [];
        foreach ($mornings as $morning) {
            foreach ($this->planOn($morning)['suggestions'] as $s) {
                $reached[] = $s['subject_id'] === self::MATH ? $s['student_id'] : null;
            }
        }

        return array_values(array_diff(array_keys($waiting), $reached));
    }

    /** @return array<string, mixed> */
    private function planOn(int $daysAfterToday): array
    {
        $date = Carbon::parse(self::TODAY)->addDays($daysAfterToday)->toDateString();
        Carbon::setTestNow(Carbon::parse($date.' 05:00:00', 'Asia/Taipei'));

        return app(SeatFillPlanner::class)->plan($this->campus, $date);
    }
}
