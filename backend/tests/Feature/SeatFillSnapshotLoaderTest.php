<?php

namespace Tests\Feature;

use App\Services\SeatFill\SeatFillSnapshotLoader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InventedTimetable;
use Tests\TestCase;

/**
 * ABOUTME: Checks which lessons the seat-fill snapshot holds: past and coming ones, leaves, and held trial places.
 * ABOUTME: Also covers lessons ending at midnight and partner campuses that share one site; all data is invented.
 */
class SeatFillSnapshotLoaderTest extends TestCase
{
    use InventedTimetable, RefreshDatabase;

    public function test_a_lesson_is_read_with_the_facts_the_ranker_needs(): void
    {
        [$student, $teacher] = [$this->student(null, 9), $this->teacher()];
        $this->lesson($this->course($student, $teacher, self::MATH), '2026-06-10', '18:30', '20:00', 'scheduled');
        $this->assertSame([['student_id' => $student, 'teacher_id' => $teacher, 'campus_id' => $this->campus, 'home_campus_id' => $this->campus, 'subject_id' => self::MATH,
            'grade' => 9, 'class_type' => 'one_on_two', 'date' => '2026-06-10', 'start_min' => 1110, 'end_min' => 1200, 'held' => false]], $this->load()['lessons']);
    }

    public function test_only_a_lesson_the_student_came_to_counts_as_held(): void
    {
        $course = $this->course($this->student(), $this->teacher(), self::MATH);
        foreach (['attended' => true, 'completed' => true, 'late' => true, 'absent' => false, 'scheduled' => false] as $status => $held) {
            DB::table('ClassSession')->delete();
            $this->lesson($course, '2026-06-01', '18:00', '20:00', $status);
            $this->assertSame([$held], array_column($this->load()['lessons'], 'held'), $status);
        }
    }

    public function test_a_lesson_until_midnight_ends_after_it_began(): void
    {
        $this->lesson($this->course($this->student(), $this->teacher(), self::MATH), '2026-06-10', '22:00', '00:00', 'scheduled');
        $lesson = $this->load()['lessons'][0];
        $this->assertSame([1320, 1440], [$lesson['start_min'], $lesson['end_min']]);
    }

    public function test_cancelled_lessons_and_the_future_of_a_stopped_course_are_left_out_and_leaves_kept_apart(): void
    {
        $course = $this->course($this->student(), $this->teacher(), self::MATH);
        foreach (['2026-01-07' => 'attended', '2026-06-01' => 'attended', '2026-06-02' => 'cancelled', '2026-06-10' => 'scheduled', '2026-06-17' => 'leave'] as $date => $status) {
            $this->lesson($course, $date, '18:00', '20:00', $status);
        }
        $dates = fn (): array => [array_column($this->load()['lessons'], 'date'), array_column($this->load()['leaves'], 'date')];
        $this->assertSame([['2026-06-01', '2026-06-10'], ['2026-06-17']], $dates());
        DB::table('StudentClass')->where('ID', $course)->update(['Stop' => 1]);
        $this->assertSame([['2026-06-01'], []], $dates());
    }

    public function test_partner_campuses_of_one_site_are_read_together_and_others_are_not(): void
    {
        $twin = $this->campus();
        $teacher = $this->teacher($twin);
        $this->lesson($this->course($this->student($twin), $teacher, self::MATH), '2026-06-10', '18:00', '20:00', 'scheduled');
        DB::table('trial_holds')->insert(['campus_id' => $twin, 'teacher_id' => $teacher, 'hold_date' => '2026-06-11', 'start_time' => '18:00', 'end_time' => '20:00',
            'status' => 'held', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([], $this->load()['lessons']);

        config(['perfflags.clash_exempt_campus_pairs' => $this->campus.'-'.$twin]);
        $lessons = $this->load()['lessons'];
        $this->assertSame([[$this->campus, $twin, 'one_on_two'], [$this->campus, $twin, 'trial']],
            array_map(fn (array $l) => [$l['campus_id'], $l['home_campus_id'], $l['class_type']], $lessons));
        $this->assertNull($lessons[1]['student_id']);
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        return app(SeatFillSnapshotLoader::class)->load($this->campus, self::TODAY);
    }
}
