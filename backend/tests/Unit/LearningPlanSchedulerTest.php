<?php

namespace Tests\Unit;

use App\Services\LearningPlanScheduler;
use PHPUnit\Framework\TestCase;

/** 學習計畫日期演算法 (#4970 step 4a). Pure: no DB. */
class LearningPlanSchedulerTest extends TestCase
{
    private function ranges(array $out): array
    {
        return array_map(fn ($r) => $r['start'] . '..' . $r['end'], $out);
    }

    private function exam(int $seq, string $start, int $semester = 0): array
    {
        return ['sequence' => $seq, 'start_date' => $start, 'academic_year' => 115, 'semester' => $semester];
    }

    /** Segments in order and never going back in time. */
    private function assertInOrder(array $out): void
    {
        $starts = array_column($out, 'start');
        $sorted = $starts;
        sort($sorted);
        $this->assertSame($sorted, $starts);
    }

    public function test_no_exams_is_one_even_segment_with_remainder_to_earlier_units(): void
    {
        $out = LearningPlanScheduler::schedule([[], [], []], '2026-09-01', '2026-09-10', []);

        $this->assertSame([0 => '2026-09-01..2026-09-04', 1 => '2026-09-05..2026-09-07', 2 => '2026-09-08..2026-09-10'], $this->ranges($out));
    }

    public function test_three_exams_split_into_segments_and_untagged_units_inherit(): void
    {
        $units = [['exam_sequence' => 1], [], ['exam_sequence' => 2], ['exam_sequence' => 3], []];
        $exams = [$this->exam(3, '2026-12-01'), $this->exam(1, '2026-10-01'), $this->exam(2, '2026-11-01')];

        $out = LearningPlanScheduler::schedule($units, '2026-09-01', '2026-12-31', $exams);

        $this->assertSame([
            0 => '2026-09-01..2026-09-15', 1 => '2026-09-16..2026-09-30',
            2 => '2026-10-01..2026-10-31',
            3 => '2026-11-01..2026-11-15', 4 => '2026-11-16..2026-11-30',
        ], $this->ranges($out));
        foreach ($out as $i => $r) { // never reaches the exam that closes its segment
            $this->assertLessThan('2026-12-01', $r['end'], "unit $i");
        }
    }

    public function test_unit_tagged_to_a_missing_exam_falls_to_nearest_later_else_last_segment(): void
    {
        $units = [['exam_sequence' => 1], ['exam_sequence' => 3]];

        $out = LearningPlanScheduler::schedule($units, '2026-09-01', '2026-12-31', [$this->exam(2, '2026-10-15')]);

        $this->assertSame([0 => '2026-09-01..2026-10-14', 1 => '2026-10-15..2026-12-31'], $this->ranges($out));
    }

    public function test_more_units_than_days_share_the_last_day(): void
    {
        $out = LearningPlanScheduler::schedule([[], [], [], [], []], '2026-09-01', '2026-09-03', []);

        $this->assertSame([
            0 => '2026-09-01..2026-09-01', 1 => '2026-09-02..2026-09-02', 2 => '2026-09-03..2026-09-03',
            3 => '2026-09-03..2026-09-03', 4 => '2026-09-03..2026-09-03',
        ], $this->ranges($out));
    }

    public function test_manual_units_are_skipped_but_still_pass_on_their_sequence(): void
    {
        $units = [[], ['exam_sequence' => 2, 'dates_manual' => true], []];

        $out = LearningPlanScheduler::schedule($units, '2026-09-01', '2026-09-10', [$this->exam(2, '2026-09-06')]);

        $this->assertArrayNotHasKey(1, $out);
        // Unit 2 inherits exam 2 from the manual unit, so both free units share the segment before the exam.
        $this->assertSame([0 => '2026-09-01..2026-09-03', 2 => '2026-09-04..2026-09-05'], $this->ranges($out));
    }

    public function test_exams_outside_the_plan_range_are_ignored(): void
    {
        $exams = [$this->exam(1, '2026-08-31'), $this->exam(3, '2026-10-01')];

        $out = LearningPlanScheduler::schedule([['exam_sequence' => 1], ['exam_sequence' => 3]], '2026-09-01', '2026-09-30', $exams);

        $this->assertSame([0 => '2026-09-01..2026-09-15', 1 => '2026-09-16..2026-09-30'], $this->ranges($out));
    }

    public function test_exam_on_plan_start_is_a_boundary_and_its_unit_shares_the_first_day(): void
    {
        $units = [['exam_sequence' => 1], ['exam_sequence' => 2]];

        $out = LearningPlanScheduler::schedule($units, '2026-09-01', '2026-09-10', [$this->exam(1, '2026-09-01')]);

        $this->assertSame([0 => '2026-09-01..2026-09-01', 1 => '2026-09-01..2026-09-10'], $this->ranges($out));
    }

    public function test_exam_on_plan_end_ends_its_unit_the_day_before(): void
    {
        $units = [['exam_sequence' => 1], ['exam_sequence' => 2]];

        $out = LearningPlanScheduler::schedule($units, '2026-09-01', '2026-09-10', [$this->exam(1, '2026-09-10')]);

        $this->assertSame([0 => '2026-09-01..2026-09-09', 1 => '2026-09-10..2026-09-10'], $this->ranges($out));
    }

    public function test_one_term_template_with_exams_of_other_terms_stays_before_the_first_exam(): void
    {
        $units = [['exam_sequence' => 1], ['exam_sequence' => 1], ['exam_sequence' => 2], ['exam_sequence' => 3]];
        $exams = [$this->exam(3, '2027-01-15', 1), $this->exam(1, '2027-03-25', 2)];

        $out = LearningPlanScheduler::schedule($units, '2026-12-05', '2027-04-10', $exams);

        $this->assertSame([
            0 => '2026-12-05..2026-12-15', 1 => '2026-12-16..2026-12-25', 2 => '2026-12-26..2027-01-04', 3 => '2027-01-05..2027-01-14',
        ], $this->ranges($out));
        $this->assertInOrder($out);
    }

    public function test_two_term_template_with_the_first_exam_already_past(): void
    {
        $units = array_map(fn ($k) => ['exam_sequence' => $k], [1, 2, 3, 1, 2, 3]);
        $exams = [$this->exam(2, '2026-12-01', 1), $this->exam(3, '2027-01-04', 1), $this->exam(1, '2027-03-20', 2),
            $this->exam(2, '2027-04-25', 2), $this->exam(3, '2027-06-10', 2)];

        $out = LearningPlanScheduler::schedule($units, '2026-11-01', '2027-06-30', $exams);

        $this->assertSame([
            0 => '2026-11-01..2026-11-15', 1 => '2026-11-16..2026-11-30', 2 => '2026-12-01..2027-01-03',
            3 => '2027-01-04..2027-03-19', 4 => '2027-03-20..2027-04-24', 5 => '2027-04-25..2027-06-09',
        ], $this->ranges($out));
        $this->assertInOrder($out);
    }

    public function test_two_term_template_over_two_full_terms_uses_six_segments_in_order(): void
    {
        $units = array_map(fn ($k) => ['exam_sequence' => $k], [1, 2, 3, 1, 2, 3]);
        $exams = [$this->exam(1, '2026-10-20', 1), $this->exam(2, '2026-12-01', 1), $this->exam(3, '2027-01-04', 1),
            $this->exam(1, '2027-03-20', 2), $this->exam(2, '2027-04-25', 2), $this->exam(3, '2027-06-10', 2)];

        $out = LearningPlanScheduler::schedule($units, '2026-09-01', '2027-06-30', $exams);

        $this->assertSame([
            0 => '2026-09-01..2026-10-19', 1 => '2026-10-20..2026-11-30', 2 => '2026-12-01..2027-01-03',
            3 => '2027-01-04..2027-03-19', 4 => '2027-03-20..2027-04-24', 5 => '2027-04-25..2027-06-09',
        ], $this->ranges($out));
        $this->assertInOrder($out);
    }

    public function test_one_term_plan_starting_after_exam_one(): void
    {
        $units = [['exam_sequence' => 1], ['exam_sequence' => 2], ['exam_sequence' => 3]];
        $exams = [$this->exam(1, '2026-10-20', 1), $this->exam(2, '2026-12-01', 1), $this->exam(3, '2027-01-04', 1)];

        $out = LearningPlanScheduler::schedule($units, '2026-11-01', '2027-02-01', $exams);

        $this->assertSame([0 => '2026-11-01..2026-11-15', 1 => '2026-11-16..2026-11-30', 2 => '2026-12-01..2027-01-03'], $this->ranges($out));
        $this->assertInOrder($out);
    }

    public function test_leap_day_counts_as_a_day(): void
    {
        $units = [['exam_sequence' => 1], ['exam_sequence' => 1], ['exam_sequence' => 3]];

        $out = LearningPlanScheduler::schedule($units, '2028-02-20', '2028-03-02', [$this->exam(1, '2028-03-01')]);

        $this->assertSame([0 => '2028-02-20..2028-02-24', 1 => '2028-02-25..2028-02-29', 2 => '2028-03-01..2028-03-02'], $this->ranges($out));
    }

    public function test_range_crossing_a_year_boundary(): void
    {
        $out = LearningPlanScheduler::schedule([[], []], '2026-12-28', '2027-01-03', []);

        $this->assertSame([0 => '2026-12-28..2026-12-31', 1 => '2027-01-01..2027-01-03'], $this->ranges($out));
    }

    public function test_inverted_range_or_no_units_gives_nothing(): void
    {
        $this->assertSame([], LearningPlanScheduler::schedule([[]], '2026-09-10', '2026-09-01', []));
        $this->assertSame([], LearningPlanScheduler::schedule([], '2026-09-01', '2026-09-10', []));
        $this->assertSame(['dates' => [], 'segments' => []], LearningPlanScheduler::scheduleBySessions([[]], '2026-09-10', '2026-09-01', [], ['2026-09-05']));
    }

    public function test_schedule_by_sessions_reserves_last_pre_exam_lesson_for_review_when_room_exists(): void
    {
        // 2 units before exam 1 (2026-10-20), 4 scheduled lessons -> 3 teaching slots (2+1) + 1 review lesson on 10-16.
        $units = [['exam_sequence' => 1], ['exam_sequence' => 1]];
        $exams = [$this->exam(1, '2026-10-20') + ['label' => '第一次段考']];
        $sessions = ['2026-09-25', '2026-10-02', '2026-10-09', '2026-10-16'];

        $res = LearningPlanScheduler::scheduleBySessions($units, '2026-09-01', '2026-10-31', $exams, $sessions);

        $this->assertSame([
            0 => '2026-09-25..2026-10-02',
            1 => '2026-10-09..2026-10-09',
        ], $this->ranges($res['dates']));
        $this->assertCount(1, $res['segments']);
        $seg = $res['segments'][0];
        $this->assertTrue($seg['review_reserved']);
        $this->assertSame('2026-10-16', $seg['review_date']);
        $this->assertSame(4, $seg['sessions_available']);
        $this->assertSame(3, $seg['teaching_sessions']);
        $this->assertSame(0, $seg['shortfall_sessions']);
        $this->assertSame([], $seg['overflow_unit_indexes']);
        $this->assertFalse($seg['used_calendar_fallback']);
    }

    public function test_schedule_by_sessions_exact_fit_uses_all_lessons_with_no_review_and_zero_shortfall(): void
    {
        $units = [['exam_sequence' => 1], ['exam_sequence' => 1]];
        $exams = [$this->exam(1, '2026-10-20')];
        $sessions = ['2026-10-02', '2026-10-16'];

        $res = LearningPlanScheduler::scheduleBySessions($units, '2026-09-01', '2026-10-31', $exams, $sessions);

        $this->assertSame([0 => '2026-10-02..2026-10-02', 1 => '2026-10-16..2026-10-16'], $this->ranges($res['dates']));
        $this->assertFalse($res['segments'][0]['review_reserved']);
        $this->assertNull($res['segments'][0]['review_date']);
        $this->assertSame(0, $res['segments'][0]['shortfall_sessions']);
        $this->assertSame([], $res['segments'][0]['overflow_unit_indexes']);
    }

    public function test_schedule_by_sessions_does_not_reserve_review_without_closing_exam(): void
    {
        // No exams at all: 1 unit with 2 sessions uses both sessions for teaching, never reserving a review slot.
        $noExams = LearningPlanScheduler::scheduleBySessions(
            [[]],
            '2026-12-01',
            '2026-12-31',
            [],
            ['2026-12-10', '2026-12-24'],
        );
        $this->assertSame([0 => '2026-12-10..2026-12-24'], $this->ranges($noExams['dates']));
        $this->assertFalse($noExams['segments'][0]['review_reserved']);
        $this->assertNull($noExams['segments'][0]['review_date']);
        $this->assertSame(2, $noExams['segments'][0]['teaching_sessions']);

        // Trailing segment after the last exam: exam 1 reserves review, trailing unit after exam 1 does not.
        $trailing = LearningPlanScheduler::scheduleBySessions(
            [['exam_sequence' => 1], ['exam_sequence' => 2]],
            '2026-10-01',
            '2026-11-30',
            [$this->exam(1, '2026-10-20') + ['label' => '第一次段考']],
            ['2026-10-05', '2026-10-12', '2026-11-05', '2026-11-19'],
        );
        $this->assertSame([0 => '2026-10-05..2026-10-05', 1 => '2026-11-05..2026-11-19'], $this->ranges($trailing['dates']));
        $this->assertTrue($trailing['segments'][0]['review_reserved']);
        $this->assertSame('2026-10-12', $trailing['segments'][0]['review_date']);
        $this->assertFalse($trailing['segments'][1]['review_reserved']);
        $this->assertNull($trailing['segments'][1]['review_date']);
        $this->assertSame(2, $trailing['segments'][1]['teaching_sessions']);
    }

    public function test_schedule_by_sessions_excludes_slots_occupied_by_unfinished_manual_units(): void
    {
        // Lessons on Oct 5 and Oct 12 before exam on Oct 20; unit 1 is unfinished manual on Oct 12 ->
        // Oct 12 is occupied by the manual unit, so unit 0 gets Oct 5 and Oct 12 is NOT advertised as review.
        $units = [
            ['exam_sequence' => 1],
            ['exam_sequence' => 1, 'dates_manual' => true, 'planned_start' => '2026-10-12', 'planned_end' => '2026-10-12'],
        ];
        $exams = [$this->exam(1, '2026-10-20') + ['label' => '第一次段考']];
        $res = LearningPlanScheduler::scheduleBySessions($units, '2026-10-01', '2026-10-31', $exams, ['2026-10-05', '2026-10-12']);

        $this->assertSame([0 => '2026-10-05..2026-10-05'], $this->ranges($res['dates']));
        $this->assertSame(1, $res['segments'][0]['sessions_available']);
        $this->assertFalse($res['segments'][0]['review_reserved']);
        $this->assertNull($res['segments'][0]['review_date']);
        $this->assertSame(0, $res['segments'][0]['shortfall_sessions']);

        // Completed manual unit on Oct 12 does NOT consume a future lesson slot.
        $units[1]['completed'] = true;
        $afterDone = LearningPlanScheduler::scheduleBySessions($units, '2026-10-01', '2026-10-31', $exams, ['2026-10-05', '2026-10-12']);
        $this->assertSame(2, $afterDone['segments'][0]['sessions_available']);
        $this->assertTrue($afterDone['segments'][0]['review_reserved']);
        $this->assertSame('2026-10-12', $afterDone['segments'][0]['review_date']);
    }

    public function test_schedule_by_sessions_reports_honest_shortfall_and_overflow_when_lessons_are_short(): void
    {
        // 4 units before exam 1, but student took leave leaving only 2 lessons -> shortfall 2, overflow indexes [2, 3].
        $units = [['exam_sequence' => 1], ['exam_sequence' => 1], ['exam_sequence' => 1], ['exam_sequence' => 1]];
        $exams = [$this->exam(1, '2026-10-20')];
        $sessions = ['2026-10-05', '2026-10-12'];

        $res = LearningPlanScheduler::scheduleBySessions($units, '2026-09-01', '2026-10-31', $exams, $sessions);

        $this->assertSame([
            0 => '2026-10-05..2026-10-05',
            1 => '2026-10-12..2026-10-12',
            2 => '2026-10-12..2026-10-12',
            3 => '2026-10-12..2026-10-12',
        ], $this->ranges($res['dates']));
        $seg = $res['segments'][0];
        $this->assertFalse($seg['review_reserved']);
        $this->assertSame(2, $seg['shortfall_sessions']);
        $this->assertSame([2, 3], $seg['overflow_unit_indexes']);
    }

    public function test_schedule_by_sessions_preserves_completed_and_manual_units_while_advancing_cursor(): void
    {
        $units = [
            ['exam_sequence' => 1, 'completed' => true],
            ['exam_sequence' => 2, 'dates_manual' => true],
            [], // inherits exam_sequence 2 from manual unit
            ['exam_sequence' => 3],
        ];
        $exams = [$this->exam(1, '2026-10-20'), $this->exam(2, '2026-12-01'), $this->exam(3, '2027-01-04')];
        $sessions = ['2026-10-25', '2026-11-15', '2026-12-10', '2026-12-24'];

        $res = LearningPlanScheduler::scheduleBySessions($units, '2026-09-01', '2027-01-10', $exams, $sessions);

        $this->assertArrayNotHasKey(0, $res['dates']);
        $this->assertArrayNotHasKey(1, $res['dates']);
        // Unit 2 in exam-2 segment (2 sessions -> 1 teach on 10-25 + 1 review on 11-15)
        // Unit 3 in exam-3 segment (2 sessions -> 1 teach on 12-10 + 1 review on 12-24)
        $this->assertSame([
            2 => '2026-10-25..2026-10-25',
            3 => '2026-12-10..2026-12-10',
        ], $this->ranges($res['dates']));
        $this->assertCount(2, $res['segments']);
        $this->assertSame('2026-11-15', $res['segments'][0]['review_date']);
        $this->assertSame('2026-12-24', $res['segments'][1]['review_date']);
    }

    public function test_schedule_by_sessions_counts_multiple_lessons_on_same_day_as_distinct_slots(): void
    {
        $units = [['exam_sequence' => 1], ['exam_sequence' => 1]];
        $exams = [$this->exam(1, '2026-10-20')];
        // Two lessons on 10-05 + one on 10-12 = 3 slots -> 2 teaching slots (both on 10-05) + 1 review on 10-12.
        $sessions = ['2026-10-05', '2026-10-05', '2026-10-12'];

        $res = LearningPlanScheduler::scheduleBySessions($units, '2026-09-01', '2026-10-31', $exams, $sessions);

        $this->assertSame([0 => '2026-10-05..2026-10-05', 1 => '2026-10-05..2026-10-05'], $this->ranges($res['dates']));
        $this->assertTrue($res['segments'][0]['review_reserved']);
        $this->assertSame('2026-10-12', $res['segments'][0]['review_date']);
    }

    public function test_schedule_by_sessions_segment_without_sessions_falls_back_to_calendar_and_flags_shortfall(): void
    {
        $units = [['exam_sequence' => 1], ['exam_sequence' => 2]];
        $exams = [$this->exam(1, '2026-10-20'), $this->exam(2, '2026-12-01')];
        // Sessions only exist before exam 2, none before exam 1.
        $sessions = ['2026-11-05', '2026-11-19'];

        $res = LearningPlanScheduler::scheduleBySessions($units, '2026-09-01', '2026-12-31', $exams, $sessions);

        $this->assertSame([
            0 => '2026-09-01..2026-10-19',
            1 => '2026-11-05..2026-11-05',
        ], $this->ranges($res['dates']));
        $this->assertTrue($res['segments'][0]['used_calendar_fallback']);
        $this->assertSame(1, $res['segments'][0]['shortfall_sessions']);
        $this->assertSame([0], $res['segments'][0]['overflow_unit_indexes']);
        $this->assertFalse($res['segments'][1]['used_calendar_fallback']);
        $this->assertTrue($res['segments'][1]['review_reserved']);
        $this->assertSame('2026-11-19', $res['segments'][1]['review_date']);

        // Estimates never start before the given day; a segment that is already over collapses onto it.
        $from = fn (string $day): array => $this->ranges(
            LearningPlanScheduler::scheduleBySessions($units, '2026-09-01', '2026-12-31', $exams, $sessions, $day)['dates'],
        );
        $this->assertSame('2026-10-05..2026-10-19', $from('2026-10-05')[0]);
        $this->assertSame('2026-10-25..2026-10-25', $from('2026-10-25')[0]);
    }
}
