<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Services\Scheduling\TeacherCapacityCensus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeacherCapacityCensusTest extends TestCase
{
    use RefreshDatabase;

    private int $home;
    private string $tomorrow;
    private int $serial = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['perfflags.clash_exempt_campus_pairs' => '']);
        $this->travelTo(CarbonImmutable::parse('2032-03-15 00:15:00', 'Asia/Taipei'));
        $this->tomorrow = '2032-03-16';
        $this->home = Campus::factory()->create()->id;
    }

    private function lesson(string $start = '15:00', string $end = '16:00', string $type = 'one_on_one', int $teacher = 71,
        ?int $site = null, ?int $student = null, string $status = 'scheduled', ?string $day = null, ?string $target = null): int
    {
        $student ??= Student::create([
            'name' => 'seat' . ++$this->serial, 'CampusID' => $this->home, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ])->id;
        $id = DB::table('StudentClass')->insertGetId([
            'StudentID' => $student, 'GradeID' => 1, 'SubjectID' => 66, 'TeacherID' => $teacher,
            'by1' => 1, 'Period' => 4, 'StartDate' => now(), 'TotalHours' => 8,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'teaching_campus_id' => $site,
            'ClassType' => $type, 'trial_target_class_type' => $target,
        ]);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $id, 'SessionDate' => $day ?? $this->tomorrow,
            'StartTime' => $start, 'EndTime' => $end, 'Status' => $status,
        ]);

        return $id;
    }

    private function exception(int $course, int $teacher, string $status = 'scheduled', ?int $parent = null): int
    {
        return DB::table('schedules')->insertGetId([
            'student_id' => DB::table('StudentClass')->where('ID', $course)->value('StudentID'),
            'teacher_id' => $teacher, 'subject' => 'Math', 'day_of_week' => 2,
            'start_time' => '15:00', 'end_time' => '16:00', 'duration_hours' => 1,
            'class_type' => 'one_on_one', 'status' => $status, 'type' => 'normal', 'deduction' => 1,
            'branch_id' => $this->home, 'schedule_date' => $this->tomorrow,
            'student_course_id' => $course, 'original_schedule_id' => $parent,
        ]);
    }

    private function countClashes(int $expected): void
    {
        $result = app(TeacherCapacityCensus::class)->run();
        $this->assertSame([$expected, false, 0], [$result['mismatch_count'], $result['truncated'], $result['unevaluated']]);
    }

    public function test_tomorrow_counts_each_teacher_once_including_identical_times_and_class_sessions_only(): void
    {
        $this->lesson();
        $this->lesson('16:00', '18:00');
        $this->lesson(status: 'cancelled');
        $this->lesson(status: 'leave');
        $this->lesson(day: '2032-03-15');
        $this->lesson(day: '2032-03-17');
        $this->lesson(teacher: 72);
        $this->countClashes(0);
        $this->lesson();
        $this->lesson('15:01', '17:00');
        $this->countClashes(1);
        $this->lesson('15:59', '17:00', teacher: 72);
        $this->countClashes(2);
    }

    public function test_legal_staggered_group_and_same_student_are_not_extra_seats(): void
    {
        $c = $this->lesson('15:00', '17:00', 'one_on_three');
        $this->lesson('15:00', '17:00', 'one_on_three', student: DB::table('StudentClass')->where('ID', $c)->value('StudentID'));
        $this->lesson('15:00', '17:00', 'one_on_three');
        $this->lesson('14:00', '16:00', 'one_on_three');
        $this->lesson('16:00', '18:00', 'one_on_three');
        $this->countClashes(0);
        $this->lesson('15:30', '16:30', 'one_on_three');
        $this->countClashes(1);
    }

    public function test_cross_site_overlap_uses_teaching_location_and_same_site_exemption(): void
    {
        $other = Campus::factory()->create()->id;
        $this->lesson(type: 'one_on_two');
        $this->lesson('15:30', '16:30', 'one_on_two', site: $other);
        $this->countClashes(1);
        config(['perfflags.clash_exempt_campus_pairs' => $this->home . '-' . $other]);
        $this->countClashes(0);
        $this->lesson(type: 'one_on_two');
        $this->countClashes(1);
    }

    public function test_substitute_is_busy_instead_of_contract_teacher_and_stale_exception_stays_out(): void
    {
        DB::table('UserCampus')->insert(['CampusID' => $this->home, 'UserID' => 72, 'Admin' => 0, 'Approved' => 1]);
        $course = $this->lesson();
        $this->exception($course, 72, parent: $this->exception($course, 71, 'rescheduled'));
        $this->lesson();
        $this->exception($this->lesson(status: 'cancelled'), 72);
        $this->countClashes(0);
        $this->lesson(teacher: 72);
        $this->countClashes(1);
    }

    public function test_makeup_uses_the_booking_duration_for_the_teacher_on_the_evaluation(): void
    {
        config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2' => true]]);
        DB::table('UserCampus')->insert(['CampusID' => $this->home, 'UserID' => 72, 'Admin' => 0, 'Approved' => 1]);
        $course = $this->lesson('15:00', '16:00');
        $makeup = $this->exception($course, 71);
        DB::table('schedules')->where('id', $makeup)->update(['type' => 'extra', 'end_time' => '17:00', 'duration_hours' => 2]);
        $record = LearningRecord::create([
            'StudentClassID' => $course, 'ClassSessionID' => DB::table('ClassSession')->where('StudentClassID', $course)->value('id'),
            'TeacherID' => 72, 'Status' => 'pending', 'Content' => '', 'SessionDate' => $this->tomorrow,
            'StartTime' => '15:00', 'EndTime' => '16:00',
        ]);
        $this->lesson('16:00', '17:00', teacher: 72);
        $this->countClashes(1);
        DB::table('schedules')->where('id', $makeup)->update(['end_time' => '16:00', 'duration_hours' => 1]);
        $this->countClashes(0);
        DB::table('schedules')->where('id', $makeup)->update(['end_time' => '17:00', 'duration_hours' => 2]);
        DB::table('LearningRecord')->where('id', $record->id)->update(['VoidedAt' => now()]);
        $this->countClashes(0);
    }

    public function test_independent_schedule_only_and_stale_override_of_concrete_lesson(): void
    {
        $first = $this->lesson('10:00', '12:00');
        $this->exception($first, 71);
        $this->lesson();
        $this->countClashes(0);
        DB::table('ClassSession')->where('StudentClassID', $first)->delete();
        $this->countClashes(1);
    }

    public function test_adding_trial_to_regular_lesson_is_legal_but_two_trial_holds_are_not(): void
    {
        $this->lesson();
        $hold = ['campus_id' => $this->home, 'teacher_id' => 71, 'hold_date' => $this->tomorrow,
            'start_time' => '15:00', 'end_time' => '16:00'];
        DB::table('trial_holds')->insert($hold);
        $this->countClashes(0);
        DB::table('trial_holds')->insert($hold);
        $this->countClashes(1);
    }

    public function test_two_untargeted_trials_no_longer_fit_when_the_three_seat_lesson_ends(): void
    {
        $this->lesson('15:00', '16:00', 'one_on_three');
        $hold = ['campus_id' => $this->home, 'teacher_id' => 71, 'hold_date' => $this->tomorrow,
            'start_time' => '15:00', 'end_time' => '17:00'];
        DB::table('trial_holds')->insert([$hold, $hold]);
        $this->countClashes(1);
        // The next regular lesson starts exactly at the handoff. The period is fully covered.
        $this->lesson('16:00', '17:00', 'one_on_three');
        $this->countClashes(0);
    }

    public function test_one_student_counts_once_but_all_live_trial_targets_matter_in_both_orders(): void
    {
        foreach ([71 => ['one_on_three', null], 72 => [null, 'one_on_three']] as $teacher => [$first, $second]) {
            $course = $this->lesson(type: 'trial', teacher: $teacher, target: $first);
            $student = DB::table('StudentClass')->where('ID', $course)->value('StudentID');
            $this->lesson(type: 'trial', teacher: $teacher, student: $student, target: $second);
            $this->lesson(type: 'trial', teacher: $teacher);
            $this->countClashes(0);
            $this->lesson(type: 'trial', teacher: $teacher);
            $this->countClashes(0);
        }
        $this->lesson(type: 'trial');
        $this->countClashes(1);
    }

    public function test_a_short_trial_target_cannot_cover_the_rest_of_the_same_students_long_trial(): void
    {
        $c = $this->lesson('15:00', '17:00', 'trial');
        $student = DB::table('StudentClass')->where('ID', $c)->value('StudentID');
        $this->lesson(type: 'trial', student: $student, target: 'one_on_three');
        $this->lesson('15:00', '17:00', 'trial');
        $this->countClashes(1);
    }

    public function test_targeted_trials_may_share_a_three_seat_slot(): void
    {
        $this->lesson(type: 'one_on_three');
        $this->lesson(type: 'trial', target: 'one_on_three');
        $this->lesson(type: 'trial', target: 'one_on_three');
        $this->countClashes(0);
        $this->lesson(type: 'trial', target: 'one_on_three');
        $this->countClashes(1);
    }

    public function test_overlarge_teacher_load_is_unmeasured_and_never_clears_the_condition(): void
    {
        $course = $this->lesson();
        DB::table('ClassSession')->insert(array_fill(0, 81, [
            'StudentClassID' => $course, 'SessionDate' => $this->tomorrow, 'Status' => 'scheduled',
            'StartTime' => '15:00', 'EndTime' => '16:00',
        ]));
        $this->assertSame(0, Artisan::call('bugs:verify-reproductions', ['--json' => true]));
        $conditions = json_decode(Artisan::output(), true, 32, JSON_THROW_ON_ERROR)['conditions'];
        $row = collect($conditions)->firstWhere('key', 'teacher_tomorrow_capacity_conflict');
        $this->assertSame([false, 1, 'INCOMPLETE'], [$row['enforced'], $row['unevaluated'], $row['state']]);
    }

    public function test_a_partial_day_never_claims_zero_or_exposes_an_identity(): void
    {
        $course = $this->lesson();
        $row = ['StudentClassID' => $course, 'SessionDate' => $this->tomorrow,
            'Status' => 'scheduled', 'StartTime' => '15:00', 'EndTime' => '16:00'];
        foreach (array_chunk(array_fill(0, 4096, $row), 512) as $batch) {
            DB::table('ClassSession')->insert($batch);
        }
        $result = app(TeacherCapacityCensus::class)->run();
        $this->assertTrue($result['truncated']);
        $this->assertSame(0, $result['checked']);
    }

    public function test_unknown_end_time_is_not_a_clean_day(): void
    {
        $this->lesson('15:00', '15:00');
        $result = app(TeacherCapacityCensus::class)->run();
        $this->assertSame(1, $result['unevaluated']);
    }

    public function test_no_overlaps_only_reads_bounded_candidate_queries(): void
    {
        for ($i = 0; $i < 15; $i++) {
            $this->lesson(teacher: 100 + $i);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $result = app(TeacherCapacityCensus::class)->run();
            $this->assertSame(0, $result['checked']);
            $this->assertCount(4, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_observation_is_read_only_aggregated_and_does_not_block_other_checks(): void
    {
        $this->lesson();
        $this->lesson();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $result = app(TeacherCapacityCensus::class)->run();
            foreach (DB::getQueryLog() as $row) {
                // Laravel wraps each SELECT in parentheses when compiling UNION ALL.
                $this->assertMatchesRegularExpression('/^\s*\(?\s*select\b/i', $row['query']);
                $this->assertDoesNotMatchRegularExpression('/\b(?:insert|replace|update|delete|truncate|alter|drop|call|lock)\b/i', $row['query']);
            }
        } finally {
            DB::disableQueryLog();
        }
        $this->assertSame(1, $result['mismatch_count']);
        $this->assertSame([], array_diff(array_keys($result), ['mismatch_count', 'checked', 'unevaluated', 'truncated']));
        $this->assertSame(0, Artisan::call('bugs:verify-reproductions', ['--json' => true]));
        $conditions = json_decode(Artisan::output(), true, 32, JSON_THROW_ON_ERROR)['conditions'];
        $row = collect($conditions)->firstWhere('key', 'teacher_tomorrow_capacity_conflict');
        $this->assertSame([false, 1, 'OPEN'], [$row['enforced'], $row['count'], $row['state']]);
    }
}
