<?php

namespace Tests\Unit\SeatFill;

use App\Services\SeatFill\SeatFillPastEnrolments;
use App\Services\SeatFill\SeatFillRanker;
use App\Services\SeatFill\SeatFillRankerSnapshot;
use App\Services\SeatFill\SeatFillTimeModel;
use PHPUnit\Framework\TestCase;
use Tests\Support\InventedEnrolments;

/**
 * ABOUTME: Lets the seat-fill engine learn from an invented past in which everybody keeps to one hour, then asks it about new needs.
 * ABOUTME: Every person, lesson and date is made up.
 */
class SeatFillTimeModelTest extends TestCase
{
    use InventedEnrolments;

    private const TODAY = '2030-05-15'; // Wednesday
    private const EARLY = 9001;
    private const LATE = 9002;

    private static ?SeatFillTimeModel $model = null;

    public function test_learns_that_families_keep_to_their_hour(): void
    {
        foreach ([[self::EARLY, 1020, 1140], [self::LATE, 1140, 1020]] as [$student, $own, $other]) {
            $likely = $this->model()->likelihood($this->need($student), new SeatFillRankerSnapshot($this->snapshot()));
            $this->assertNotNull($likely);
            $this->assertEqualsWithDelta(1.0, array_sum(array_map('array_sum', $likely)), 1e-9);
            foreach ([3, 4] as $weekday) { // in the invented past the second subject comes two or three days after the first
                $this->assertGreaterThan(3 * $likely[$weekday][$other], $likely[$weekday][$own]);
            }
        }
    }

    public function test_the_ranker_uses_what_was_learnt_and_says_why(): void
    {
        $ranker = new SeatFillRanker();
        $ranker->useLearned($this->model());
        foreach ([self::EARLY => 1020, self::LATE => 1140] as $student => $own) {
            $slots = $ranker->rankSlots($this->need($student), $this->snapshot(), 3);
            $this->assertSame([$own, $own, $own], array_column($slots, 'start_min'));
            $this->assertContains('學生別天也在這個鐘點上課', $slots[0]['reasons']);
        }
        $seat = ['teacher_id' => 99, 'campus_id' => 1, 'weekday' => 4, 'start_min' => 1140, 'end_min' => 1260];
        $ranked = $ranker->rankNeedsForSeat($seat, [$this->need(self::EARLY), $this->need(self::LATE)], $this->snapshot());
        $this->assertSame(1, $ranked[0]['need_index'], 'the student who comes at 19:00 suits the 19:00 seat');
    }

    public function test_other_needs_and_a_ranker_without_a_model_work_as_before(): void
    {
        $plain = new SeatFillRanker();
        $learned = new SeatFillRanker();
        $learned->useLearned($this->model());
        foreach (['trial', 'makeup', 'unscheduled', 'not a kind'] as $kind) {
            $need = ['kind' => $kind] + $this->need(self::EARLY);
            $this->assertNull($this->model()->likelihood($need, new SeatFillRankerSnapshot($this->snapshot())));
            $this->assertSame($plain->rankSlots($need, $this->snapshot()), $learned->rankSlots($need, $this->snapshot()));
        }
        $learned->useLearned(null);
        $this->assertSame($plain->rankSlots($this->need(self::EARLY), $this->snapshot()), $learned->rankSlots($this->need(self::EARLY), $this->snapshot()));
    }

    public function test_too_few_enrolments_teach_nothing(): void
    {
        $this->assertNull($this->learn([]));
        $this->assertNull($this->learn($this->steadyFamilies(self::TODAY, 60)));
    }

    public function test_later_enrolments_change_nothing(): void
    {
        $later = $this->contract(99999, 8000, '2030-05-15 09:00', $this->fourWeeks('2030-05-15', 6), 600);
        $index = new SeatFillRankerSnapshot($this->snapshot());

        $again = $this->learn([...$later, ...$this->steadyFamilies(self::TODAY)]);

        $this->assertNotNull($again);
        $this->assertSame($this->model()->likelihood($this->need(self::EARLY), $index), $again->likelihood($this->need(self::EARLY), $index));
    }

    private function model(): SeatFillTimeModel
    {
        self::$model ??= $this->learn($this->steadyFamilies(self::TODAY));
        $this->assertNotNull(self::$model);

        return self::$model;
    }

    /** @param list<array<string, mixed>> $lessons */
    private function learn(array $lessons): ?SeatFillTimeModel
    {
        return SeatFillTimeModel::learn(new SeatFillPastEnrolments($lessons), (int) strtotime(self::TODAY.' UTC'));
    }

    /**
     * The invented campus today, plus one student on Monday 17:00, one on Monday 19:00, and a teacher with one seat left on Thursday 19:00.
     *
     * @return array{as_of:string, lessons:list<array<string, mixed>>}
     */
    private function snapshot(): array
    {
        $typed = '2030-04-20 10:00';
        $mondays = ['2030-05-06', '2030-05-13', '2030-05-20'];

        return ['as_of' => self::TODAY, 'lessons' => [
            ...$this->steadyFamilies(self::TODAY),
            ...$this->contract(90010, self::EARLY, $typed, $mondays, 1020),
            ...$this->contract(90020, self::LATE, $typed, $mondays, 1140),
            ...$this->contract(90030, 9003, $typed, ['2030-05-02', '2030-05-09', '2030-05-16'], 1140, ['teacher_id' => 99, 'subject_id' => 2]),
        ]];
    }

    /** @return array<string, mixed> */
    private function need(int $student): array
    {
        return ['kind' => 'add_subject', 'student_id' => $student, 'campus_id' => 1, 'home_campus_id' => 1, 'grade' => 8, 'subject_id' => 2, 'class_type' => 'one_on_two', 'duration_min' => 120];
    }
}
