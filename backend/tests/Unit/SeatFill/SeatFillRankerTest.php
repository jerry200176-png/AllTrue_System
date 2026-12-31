<?php

namespace Tests\Unit\SeatFill;

use App\Services\SeatFill\SeatFillRanker;
use App\Services\SeatFill\SeatFillRankerSnapshot;
use PHPUnit\Framework\TestCase;

/** Every campus, person and lesson below is invented. */
class SeatFillRankerTest extends TestCase
{
    /** A Wednesday. */
    private const AS_OF = '2030-05-15';

    private const CAMPUS = 1;

    private const MATH = 11;

    public function test_empty_snapshot_gives_no_suggestions(): void
    {
        $this->assertSame([], $this->rank([], $this->need()));
        $ranked = (new SeatFillRanker())->rankNeedsForSeat($this->seat(), [$this->need()], ['as_of' => self::AS_OF, 'lessons' => []]);
        $this->assertSame([0.0], array_column($ranked, 'score'));
    }

    public function test_weekday_and_day_number_follow_iso(): void
    {
        $this->assertSame(3, SeatFillRankerSnapshot::weekday(SeatFillRankerSnapshot::dayNumber(self::AS_OF)));
        $this->assertSame(7, SeatFillRankerSnapshot::weekday(SeatFillRankerSnapshot::dayNumber('2030-05-19')));
        $this->assertSame(1, SeatFillRankerSnapshot::dayNumber('2030-03-01') - SeatFillRankerSnapshot::dayNumber('2030-02-28'));
    }

    public function test_suggestions_are_distinct_times_with_plain_reasons(): void
    {
        $slots = $this->rank($this->busyCampus(), $this->need());

        $this->assertCount(5, $slots);
        foreach ($slots as $i => $slot) {
            $this->assertSame(self::CAMPUS, $slot['campus_id']);
            $this->assertSame($slot['start_min'] + 120, $slot['end_min']);
            $this->assertGreaterThan(0, $slot['seats_left']);
            $this->assertNotEmpty($slot['reasons']);
            foreach ($slot['reasons'] as $reason) {
                $this->assertMatchesRegularExpression('/\p{Han}/u', $reason);
            }
            foreach (array_slice($slots, $i + 1) as $other) {
                $this->assertTrue($slot['weekday'] !== $other['weekday'] || abs($slot['start_min'] - $other['start_min']) >= 60);
            }
        }
    }

    public function test_no_suggestion_breaks_a_seat_rule(): void
    {
        $lessons = $this->busyCampus();
        foreach (['one_on_one', 'one_on_two', 'one_on_three', 'trial'] as $type) {
            $limit = ['one_on_one' => 1, 'one_on_two' => 2, 'one_on_three' => 3, 'trial' => 3][$type];
            foreach ($this->rank($lessons, $this->need(['class_type' => $type]), 20) as $slot) {
                $beside = [];
                foreach ($lessons as $l) {
                    if ($l['teacher_id'] === $slot['teacher_id'] && $this->weekdayOf($l) === $slot['weekday']
                        && $l['start_min'] < $slot['end_min'] && $l['end_min'] > $slot['start_min']) {
                        $this->assertNotSame('one_on_one', $l['class_type']);
                        $this->assertSame(self::CAMPUS, $l['campus_id']);
                        $beside[$l['student_id']] = true;
                    }
                }
                $this->assertLessThan($limit, count($beside));
                $this->assertSame($limit - count($beside), $slot['seats_left']);
                $this->assertSame($beside === [] ? 'free_time' : 'open_seat', $slot['kind']);
            }
        }
    }

    public function test_one_on_one_lesson_blocks_its_teacher(): void
    {
        $lessons = $this->weekly(1, 7, 2, 1080, 'one_on_one');
        $this->assertSame([], $this->rank($lessons, $this->need(['class_type' => 'one_on_two'])));
    }

    public function test_full_shared_lesson_is_not_offered(): void
    {
        $lessons = [...$this->weekly(1, 7, 2, 1080, 'one_on_two'), ...$this->weekly(2, 7, 2, 1080, 'one_on_two')];
        $this->assertSame([], $this->rank($lessons, $this->need(['class_type' => 'one_on_two'])));

        $third = $this->rank($lessons, $this->need(['class_type' => 'one_on_three']));
        $this->assertSame([2, 1080, 1], [$third[0]['weekday'], $third[0]['start_min'], $third[0]['seats_left']]);
    }

    public function test_teacher_at_another_campus_is_not_offered(): void
    {
        $lessons = [
            ...$this->weekly(1, 7, 2, 1080, 'one_on_two', weeksAgo: [5, 6]),
            ...$this->weekly(2, 7, 2, 1080, 'one_on_two', campus: 2),
        ];
        $this->assertSame([], $this->rank($lessons, $this->need()));
    }

    public function test_student_is_never_double_booked(): void
    {
        $lessons = [...$this->busyCampus(), ...$this->weekly(500, 99, 2, 1080, 'one_on_two', subject: 12)];
        $slots = $this->rank($lessons, $this->need(['student_id' => 500]), 20);
        $this->assertNotEmpty($slots);
        foreach ($slots as $slot) {
            $this->assertFalse($slot['weekday'] === 2 && $slot['start_min'] < 1200 && $slot['end_min'] > 1080);
        }
    }

    public function test_the_teacher_who_gave_the_trial_comes_before_an_equal_one(): void
    {
        $lessons = [];
        foreach ([31, 32] as $teacher) {
            $lessons = [...$lessons, ...$this->weekly(600 + $teacher, $teacher, 2, 1080, 'one_on_two'), ...$this->weekly(700 + $teacher, $teacher, 4, 1080, 'one_on_two')];
        }
        foreach ([31, 32] as $teacher) {
            $slots = $this->rank([...$lessons, ...$this->weekly(500, $teacher, 4, 1080, 'trial', weeksAgo: [1])], $this->need(['student_id' => 500]));
            $this->assertSame([$teacher], array_values(array_unique(array_column($slots, 'teacher_id'))));
            $this->assertContains('學生上過這位老師的這一科', $slots[0]['reasons']);
        }
        $ahead = $this->rank([...$lessons, ...$this->weekly(500, 32, 4, 1080, 'trial', weeksAgo: [-1])], $this->need(['student_id' => 500]));
        $this->assertNotContains('學生上過這位老師的這一科', array_merge(...array_column($ahead, 'reasons')), 'a trial next week is not a teacher the student has had');

        $said = fn (array $lesson): bool => in_array('學生上過這位老師的這一科', array_merge(...array_column($this->rank([...$lessons, $lesson], $this->need(['student_id' => 500])), 'reasons')), true);
        $lesson = $this->weekly(500, 32, 4, 1080, 'trial', weeksAgo: [1])[0];
        $this->assertTrue($said(['held' => true] + $lesson));
        $this->assertFalse($said(['held' => false] + $lesson), 'the student did not come');
        $this->assertFalse($said(['subject_id' => 12] + $lesson), 'another subject');
        $this->assertFalse($said(['date' => self::AS_OF, 'held' => false] + $lesson), 'the lesson is still to come today');
        $this->assertFalse($said(['date' => self::AS_OF] + $lesson), 'today has only begun');
    }

    public function test_a_time_the_student_missed_is_not_called_a_time_the_student_came(): void
    {
        $lesson = $this->weekly(500, 21, 3, 1110, 'trial', weeksAgo: [1])[0];
        $said = fn (bool $held): bool => in_array('學生來上過這個時間的課', $this->rank([...$this->busyCampus(), ['held' => $held] + $lesson], $this->need(['student_id' => 500]))[0]['reasons'], true);
        $this->assertSame([true, false], [$said(true), $said(false)]);
    }

    public function test_same_hour_on_another_day_is_said_only_while_that_course_goes_on(): void
    {
        $reasons = fn (array $weeksAgo): array => array_merge(...array_column(
            $this->rank([...$this->busyCampus(), ...$this->weekly(500, 99, 5, 1080, 'one_on_two', subject: 12, weeksAgo: $weeksAgo)], $this->need(['student_id' => 500])), 'reasons'));
        $this->assertContains('學生別天也在這個鐘點上課', $reasons([3, 2, 1, -1, -2]));
        $this->assertNotContains('學生別天也在這個鐘點上課', $reasons([7, 6, 5]));
        $this->assertNotContains('學生別天也在這個鐘點上課', $reasons([3, 2, 1]), 'the last lesson was last week');
        $trial = [...$this->busyCampus(), ...$this->weekly(500, 99, 5, 1080, 'trial', subject: 12, weeksAgo: [-1])];
        $this->assertNotContains('學生別天也在這個鐘點上課', array_merge(...array_column($this->rank($trial, $this->need(['student_id' => 500])), 'reasons')), 'one trial is no habit');
    }

    public function test_a_day_is_called_a_day_the_student_comes_only_while_lessons_are_planned(): void
    {
        $said = fn (array $weeksAgo): bool => in_array('學生這天本來就會來', array_merge(...array_column(
            $this->rank([...$this->busyCampus(), ...$this->weekly(500, 99, 6, 1140, 'one_on_two', subject: 12, weeksAgo: $weeksAgo)], $this->need(['student_id' => 500]), 20), 'reasons')), true);
        $this->assertSame([true, false], [$said([2, 1, -1, -2]), $said([3, 2, 1])]);
    }

    public function test_unavailable_blocks_are_respected(): void
    {
        $blocks = [['weekday' => 2], ['weekday' => 4, 'start_min' => 1000, 'end_min' => 1300]];
        $slots = $this->rank($this->busyCampus(), $this->need(['unavailable' => $blocks]), 20);
        $this->assertNotEmpty($slots);
        foreach ($slots as $slot) {
            $this->assertNotSame(2, $slot['weekday']);
            $this->assertFalse($slot['weekday'] === 4 && $slot['start_min'] < 1300 && $slot['end_min'] > 1000);
        }
    }

    public function test_unknown_student_and_grade_still_work(): void
    {
        $slots = $this->rank($this->busyCampus(), $this->need(['student_id' => null, 'grade' => null]));
        $this->assertCount(5, $slots);
    }

    public function test_same_answer_whatever_order_the_lessons_come_in(): void
    {
        $lessons = $this->busyCampus();
        $expected = $this->rank($lessons, $this->need());
        $this->assertSame($expected, $this->rank(array_reverse($lessons), $this->need()));
        $this->assertSame($expected, $this->rank($lessons, $this->need()));
    }

    public function test_the_time_similar_students_choose_comes_first(): void
    {
        $lessons = [];
        foreach (range(1, 6) as $student) {
            $lessons = [...$lessons, ...$this->weekly($student, 20 + $student, 5, 1110, 'one_on_two')];
        }
        $lessons = [...$lessons, ...$this->weekly(9, 40, 1, 1110, 'one_on_two')];
        $slots = $this->rank($lessons, $this->need());
        $this->assertSame([5, 1110], [$slots[0]['weekday'], $slots[0]['start_min']]);
        $this->assertSame('open_seat', $slots[0]['kind']);
    }

    public function test_an_hour_nobody_starts_at_is_not_offered(): void
    {
        // 17:30 lies between two busy hours and would "cover" both, but it is one odd lesson.
        $lessons = [...$this->weekly(1, 21, 2, 1020, 'one_on_two'), ...$this->weekly(2, 22, 2, 1020, 'one_on_two'),
            ...$this->weekly(3, 24, 2, 1080, 'one_on_two'), ...$this->weekly(4, 25, 2, 1080, 'one_on_two'),
            ...$this->weekly(5, 26, 2, 1050, 'one_on_two')];
        $this->assertNotContains(1050, array_column($this->rank($lessons, $this->need()), 'start_min'));
    }

    public function test_a_trial_student_is_offered_the_trial_slot_first(): void
    {
        $lessons = [...$this->busyCampus(), ...$this->weekly(500, 21, 3, 1110, 'trial', weeksAgo: [1])];
        $slots = $this->rank($lessons, $this->need(['student_id' => 500]));
        $this->assertSame([3, 1110], [$slots[0]['weekday'], $slots[0]['start_min']]);
        $this->assertContains('學生來上過這個時間的課', $slots[0]['reasons']);
    }

    public function test_the_students_own_hour_on_another_day_beats_an_equal_time(): void
    {
        $lessons = [...$this->weekly(1, 21, 1, 1080, 'one_on_two'), ...$this->weekly(2, 21, 4, 1200, 'one_on_two')];
        $own = $this->weekly(500, 99, 3, 1200, 'one_on_two', subject: 12);
        $this->assertSame(1, $this->rank($lessons, $this->need())[0]['weekday']);
        $this->assertSame(4, $this->rank([...$lessons, ...$own], $this->need(['student_id' => 500]))[0]['weekday']);
    }

    public function test_two_campuses_in_one_building_share_teachers_but_not_habits(): void
    {
        $mine = array_map(static fn (array $l): array => $l + ['home_campus_id' => 1], $this->weekly(1, 21, 5, 1110, 'one_on_two'));
        $sister = [];
        foreach ([2, 3] as $student) {
            $sister = [...$sister, ...array_map(static fn (array $l): array => $l + ['home_campus_id' => 9], $this->weekly($student, 20 + $student, 2, 1110, 'one_on_two'))];
        }
        $slots = $this->rank([...$mine, ...$sister], $this->need(['home_campus_id' => 1]));
        $this->assertSame([5, 2], array_column($slots, 'weekday'));
    }

    public function test_one_ranker_forgets_the_old_snapshot_when_it_changes(): void
    {
        $ranker = new SeatFillRanker();
        foreach ([$this->busyCampus(), $this->weekly(1, 21, 2, 1080, 'one_on_two'), [], $this->busyCampus()] as $lessons) {
            $snapshot = ['as_of' => self::AS_OF, 'lessons' => $lessons];
            foreach ([$this->need(), $this->need(['student_id' => 100]), $this->need(['class_type' => 'trial'])] as $need) {
                $this->assertSame((new SeatFillRanker())->rankSlots($need, $snapshot), $ranker->rankSlots($need, $snapshot));
                $this->assertSame(
                    (new SeatFillRanker())->rankNeedsForSeat($this->seat(), [$need], $snapshot),
                    $ranker->rankNeedsForSeat($this->seat(), [$need], $snapshot)
                );
            }
        }
    }

    public function test_needs_for_a_seat_are_ranked_and_impossible_ones_dropped(): void
    {
        $lessons = [...$this->busyCampus(), ...$this->weekly(500, 99, 2, 1080, 'one_on_two', subject: 12)];
        $needs = [
            $this->need(['student_id' => 500]),              // already in class at that time
            $this->need(['campus_id' => 2]),                 // other campus
            $this->need(['class_type' => 'one_on_one']),     // cannot share
            $this->need(),
            $this->need(['subject_id' => 77]),               // the teacher was never seen teaching it
        ];
        $ranked = (new SeatFillRanker())->rankNeedsForSeat($this->seat(), $needs, ['as_of' => self::AS_OF, 'lessons' => $lessons]);

        $this->assertSame([3, 4], array_column($ranked, 'need_index'));
        $this->assertGreaterThan($ranked[1]['score'], $ranked[0]['score']);
        $this->assertNotEmpty($ranked[0]['reasons']);
    }

    public function test_the_reason_names_the_seats_the_lesson_itself_has_left(): void
    {
        $snapshot = ['as_of' => self::AS_OF, 'lessons' => $this->busyCampus()];
        // A trial may be the third student for the teacher, but this one-on-two lesson has one place.
        $trial = [$this->need(['class_type' => 'trial'])];
        $told = (new SeatFillRanker())->rankNeedsForSeat($this->seat() + ['seats_left' => 1], $trial, $snapshot);
        $this->assertContains('老師這堂共班課還有 1 個位子', $told[0]['reasons']);
        $this->assertSame((new SeatFillRanker())->rankNeedsForSeat($this->seat(), $trial, $snapshot)[0]['score'], $told[0]['score']);
    }

    /** @return array{teacher_id:int,campus_id:int,weekday:int,start_min:int,end_min:int} */
    private function seat(): array
    {
        return ['teacher_id' => 21, 'campus_id' => self::CAMPUS, 'weekday' => 2, 'start_min' => 1080, 'end_min' => 1200];
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function need(array $change = []): array
    {
        return $change + ['student_id' => null, 'campus_id' => self::CAMPUS, 'grade' => 8, 'subject_id' => self::MATH,
            'class_type' => 'one_on_two', 'duration_min' => 120, 'unavailable' => []];
    }

    /** One shared lesson with a free seat each day, plus a one-on-one teacher and a full class. */
    private function busyCampus(): array
    {
        $lessons = [];
        foreach ([[1, 1080], [2, 1080], [3, 1110], [4, 1080], [5, 1110], [6, 600], [6, 840], [7, 840]] as $i => [$weekday, $start]) {
            $lessons = [...$lessons,
                ...$this->weekly(100 + $i, 21, $weekday, $start, 'one_on_two'),
                ...$this->weekly(200 + $i, 22, $weekday, $start, 'one_on_one'),
                ...$this->weekly(300 + $i, 23, $weekday, $start, 'one_on_two'),
                ...$this->weekly(400 + $i, 23, $weekday, $start, 'one_on_two'),
            ];
        }

        return $lessons;
    }

    /**
     * @param list<int> $weeksAgo negative = weeks ahead
     * @return list<array<string, mixed>>
     */
    private function weekly(int $student, int $teacher, int $weekday, int $start, string $type, int $campus = self::CAMPUS, int $subject = self::MATH, array $weeksAgo = [3, 2, 1, -1, -2]): array
    {
        $lessons = [];
        foreach ($weeksAgo as $weeks) {
            $days = $weekday - 3 - 7 * $weeks;
            $lessons[] = ['student_id' => $student, 'teacher_id' => $teacher, 'campus_id' => $campus, 'subject_id' => $subject,
                'grade' => 8, 'class_type' => $type, 'date' => date('Y-m-d', strtotime(self::AS_OF." $days days")),
                'start_min' => $start, 'end_min' => $start + 120];
        }

        return $lessons;
    }

    private function weekdayOf(array $lesson): int
    {
        return (int) date('N', strtotime($lesson['date']));
    }

    private function rank(array $lessons, array $need, int $top = 5): array
    {
        return (new SeatFillRanker())->rankSlots($need, ['as_of' => self::AS_OF, 'lessons' => $lessons], $top);
    }
}
