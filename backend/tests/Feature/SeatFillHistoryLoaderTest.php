<?php

namespace Tests\Feature;

use App\Services\SeatFill\SeatFillHistoryLoader;
use App\Services\SeatFill\SeatFillPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InventedEnrolments;
use Tests\Support\InventedTimetable;
use Tests\TestCase;

/**
 * ABOUTME: Puts an invented past into the test database and checks what the nightly seat-fill run learns from it, and when it does without.
 * ABOUTME: Every campus, teacher, student and lesson is made up.
 */
class SeatFillHistoryLoaderTest extends TestCase
{
    use InventedEnrolments, InventedTimetable, RefreshDatabase;

    public function test_the_nightly_plan_learns_once_and_says_so(): void
    {
        $this->openMathSeat();
        $this->recordPast();
        DB::enableQueryLog();

        $planner = app(SeatFillPlanner::class);
        $first = $planner->plan($this->campus, self::TODAY);
        $again = $planner->plan($this->campus, self::TODAY);

        $this->assertTrue($first['learnt']);
        $this->assertNotEmpty($first['suggestions']);
        $this->assertSame($first, $again);
        $this->assertCount(1, array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'OriginalSessionDate')));
    }

    public function test_with_little_history_the_plan_goes_on_without_it(): void
    {
        $this->openMathSeat();
        $report = app(SeatFillPlanner::class)->plan($this->campus, self::TODAY);
        $this->assertFalse($report['learnt']);
        $this->assertNotEmpty($report['suggestions']);
    }

    public function test_when_learning_breaks_the_plan_goes_on_without_it(): void
    {
        $this->openMathSeat();
        $this->recordPast();
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'OriginalSessionDate')) {
                throw new \RuntimeException('invented failure');
            }
        });
        $report = app(SeatFillPlanner::class)->plan($this->campus, self::TODAY);
        $this->assertFalse($report['learnt']);
        $this->assertNotEmpty($report['suggestions']);
    }

    public function test_test_campuses_and_lessons_without_a_typing_time_are_not_learnt_from(): void
    {
        $this->recordPast();
        $learns = fn (): bool => (new SeatFillHistoryLoader())->modelFor(self::TODAY) !== null;
        $this->assertTrue($learns());

        DB::table('Campus')->where('id', $this->campus)->update(['is_test' => 1]);
        $this->assertFalse($learns());

        DB::table('Campus')->where('id', $this->campus)->update(['is_test' => 0]);
        DB::table('ClassSession')->update(['created_at' => null]);
        $this->assertFalse($learns());
    }

    private function recordPast(): void
    {
        $lessons = $this->steadyFamilies(self::TODAY);
        $teacher = $this->teacher();
        $students = $courses = $sessions = [];
        foreach ($lessons as $l) {
            $typed = gmdate('Y-m-d H:i:s', $l['created']);
            $students[$l['student_id']] ??= $this->student();
            $courses[$l['contract_id']] ??= $this->course($students[$l['student_id']], $teacher, $l['subject_id'], 'one_on_two', ['MDate' => $typed]);
            $sessions[] = ['StudentClassID' => $courses[$l['contract_id']], 'SessionDate' => $l['date'], 'StartTime' => gmdate('H:i', $l['start_min'] * 60),
                'EndTime' => gmdate('H:i', $l['end_min'] * 60), 'Status' => $l['date'] < self::TODAY ? 'attended' : 'scheduled', 'created_at' => $typed, 'updated_at' => $typed];
        }
        DB::table('ClassSession')->insert($sessions);
    }
}
