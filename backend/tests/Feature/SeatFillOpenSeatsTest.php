<?php

namespace Tests\Feature;

use App\Services\SeatFill\SeatFillOpenSeats;
use App\Services\SeatFill\SeatFillSnapshotLoader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InventedTimetable;
use Tests\TestCase;

/**
 * ABOUTME: Checks which shared lessons count as having a free seat, and what is said about the students around it.
 * ABOUTME: Covers full lessons, one-on-one, leaves, students who may renew, students who moved, and last lessons.
 */
class SeatFillOpenSeatsTest extends TestCase
{
    use InventedTimetable, RefreshDatabase;

    public function test_a_shared_lesson_with_room_is_an_open_seat_until_it_is_full(): void
    {
        $teacher = $this->teacher();
        $student = $this->student(null, 8);
        $this->weekly($student, $teacher, 3, '18:00', self::MATH);
        $this->weekly($this->student(), $this->teacher(), 3, '18:00', self::MATH, 'one_on_one');

        $seats = $this->seats();
        $this->assertSame(['2026-06-10', '2026-06-17'], array_column($seats, 'date'));
        $this->assertSame([$teacher, 1080, 1200, 1, [$student], true], array_map(fn (string $key) => $seats[0][$key], ['teacher_id', 'start_min', 'end_min', 'seats_left', 'student_ids', 'repeats']));
        $this->assertSame(['once' => [2], 'weekly' => [2]], $seats[0]['stages']);

        $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH);
        $this->assertSame([], $this->seats());
    }

    public function test_it_tells_a_leave_from_a_lapsed_package_and_from_a_move(): void
    {
        $teacher = $this->teacher();
        $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH);
        $other = $this->student();
        $course = $this->weekly($other, $teacher, 3, '18:00', self::MATH);
        $facts = fn (): array => array_intersect_key($this->seats()[0], ['date' => 0, 'on_leave' => 0, 'renewing' => 0, 'moved' => 0]);
        $coming = DB::table('ClassSession')->where('StudentClassID', $course)->where('SessionDate', '>=', self::TODAY);

        DB::table('ClassSession')->where(['StudentClassID' => $course, 'SessionDate' => '2026-06-10'])->update(['Status' => 'leave']);
        $this->assertSame(['date' => '2026-06-10', 'on_leave' => [$other], 'renewing' => [], 'moved' => []], $facts());
        (clone $coming)->update(['Status' => 'scheduled', 'StartTime' => '13:00', 'EndTime' => '15:00']);
        $this->assertSame([$other], collect($this->seats())->firstWhere('start_min', 1080)['moved']);
        (clone $coming)->delete();
        $this->assertSame(['date' => '2026-06-10', 'on_leave' => [], 'renewing' => [$other], 'moved' => []], $facts());
        DB::table('Student')->where('id', $other)->update(['enable' => 0]);
        $this->assertSame(['date' => '2026-06-10', 'on_leave' => [], 'renewing' => [], 'moved' => [$other]], $facts());
    }

    public function test_the_last_lesson_of_a_course_is_free_once_but_does_not_repeat(): void
    {
        $course = $this->weekly($this->student(), $this->teacher(), 3, '18:00', self::MATH);
        DB::table('ClassSession')->where('StudentClassID', $course)->where('SessionDate', '>', '2026-06-17')->delete();
        $this->assertSame(['2026-06-10' => true, '2026-06-17' => false], array_column($this->seats(), 'repeats', 'date'));
    }

    /** @return list<array<string, mixed>> */
    private function seats(): array
    {
        return app(SeatFillOpenSeats::class)->find($this->campus, app(SeatFillSnapshotLoader::class)->load($this->campus, self::TODAY), 14);
    }
}
