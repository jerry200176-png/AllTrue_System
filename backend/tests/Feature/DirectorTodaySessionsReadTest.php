<?php

namespace Tests\Feature;

use App\Models\{AuthToken, ClassSession, LearningRecord, Schedule, ScheduleAuditLog, Student, StudentClass, User, UserCampus};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\AssertsQueryBudget;
use Tests\TestCase;

class DirectorTodaySessionsReadTest extends TestCase
{
    use AssertsQueryBudget;
    use RefreshDatabase;

    private const DAY = '2026-06-20';
    private const PATH = '/api/v1/director/today-sessions?branch_id=1';

    private string $director;
    private string $teacher;
    private int $teacherId;
    private int $subId;
    private StudentClass $course;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 09:00:00', 'Asia/Taipei'));
        [, $this->director] = $this->staff('主任', 1, true);
        [$this->teacherId, $this->teacher] = $this->staff('原任', 2);
        [$this->subId] = $this->staff('代課', 3);
        $student = Student::create([
            'name' => '今日測試', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $this->course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacherId,
            'by1' => 1, 'Period' => 4, 'StartDate' => self::DAY, 'TotalHours' => 0, 'Charge' => 0,
            'Paid' => 1, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
            'SessionCount' => 4, 'SessionDuration' => 120, 'RemainingSessions' => 4, 'UsedSessions' => 0,
            'ClassType' => 'one_on_one', 'week' => 6, 'time' => '10:00:00',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_repeat_reads_preview_the_same_missing_lesson_without_creating_history_or_using_credit(): void
    {
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 19:00:00', 'Asia/Taipei'));
        $before = $this->state();
        DB::enableQueryLog();
        for ($i = 0; $i < 2; $i++) {
            $this->withToken($this->director)->getJson(self::PATH)->assertOk()
                ->assertJsonPath('date', self::DAY)->assertJsonPath('branch_id', 1)
                ->assertJsonPath('completeness', 'full')->assertJsonPath('api_kind', 'director_today')
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', null)
                ->assertJsonPath('data.0.start_time', '10:00')->assertJsonPath('data.0.teacher_name', '原任')
                ->assertJsonPath('data.0.status', 'projected');
        }
        $this->assertSame($before, $this->state());
        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(update|insert|delete|replace)\b.*\b(ClassSession|LearningRecord|StudentClass|StudentSingIn|schedules)\b/i', $query['query']);
        }
        DB::disableQueryLog();
        // Positive control: the old single-day GET on this exact fixture creates business rows.
        $this->withToken($this->director)->getJson('/api/v1/class-sessions?branch_id=1&start=' . self::DAY . '&end=' . self::DAY)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.start_time', '10:00');
        $this->assertGreaterThan(0, ClassSession::count());
        $this->assertGreaterThan(0, LearningRecord::count());
    }

    public function test_branch_and_role_are_required_and_billing_campus_cannot_expand_the_teaching_day(): void
    {
        $this->withToken($this->teacher)->getJson(self::PATH)->assertForbidden();
        $this->withToken($this->director)->getJson('/api/v1/director/today-sessions?branch_id=2')->assertForbidden();
        $this->withToken($this->director)->getJson('/api/v1/director/today-sessions')->assertUnprocessable();
        $this->course->forceFill(['teaching_campus_id' => 2])->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
        $this->lesson('scheduled');
        $this->withToken($this->director)->getJson(self::PATH . '&student_class_id=' . $this->course->ID)
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_actual_lesson_wins_and_dashboard_does_not_receive_notes_charges_or_record_details(): void
    {
        $id = $this->lesson('attended');
        $this->scheduled();
        $data = $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'attended')->json('data.0');
        $this->assertEqualsCanonicalizing(['id', 'student_class_id', 'student_name', 'teacher_name',
            'subject_name', 'start_time', 'end_time', 'status'], array_keys($data));
    }

    public function test_head_office_can_read_another_teaching_campus_only_when_that_campus_is_selected(): void
    {
        $user = User::create(['LoginName' => 'day-hq@example.com', 'Name' => '總部', 'PSW' => 'secret',
            'type' => 'S', 'phone' => '0911000554', 'MustChangePassword' => false]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $this->course->forceFill(['teaching_campus_id' => 2])->save();
        $path = '/api/v1/director/today-sessions?branch_id=2';
        $this->withToken($token)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($token)->getJson($path)->assertOk()->assertJsonPath('data.0.status', 'projected');
        $id = $this->lesson('scheduled');
        $this->withToken($token)->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    }

    public function test_monthly_course_needs_a_real_or_dated_lesson_and_no_caller_supplied_date_is_used(): void
    {
        $this->course->forceFill(['ScheduleMode' => 'date', 'EndDate' => '2026-06-30'])->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
        $this->scheduled();
        $this->withToken($this->director)->getJson(self::PATH . '&start=2026-06-21&end=2026-06-21')
            ->assertOk()->assertJsonPath('date', self::DAY)->assertJsonPath('data.0.status', 'projected');
        $this->assertSame(0, ClassSession::count());
    }

    public function test_explicit_slots_at_different_times_do_not_collapse_one_another_and_repeat_rows_are_deduplicated(): void
    {
        $this->lesson('attended');
        $this->scheduled(['start_time' => '14:00', 'end_time' => '16:00']);
        $this->scheduled(['start_time' => '14:00', 'end_time' => '16:00']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'attended')->assertJsonPath('data.1.start_time', '14:00')
            ->assertJsonPath('data.1.status', 'projected');
    }

    public function test_a_cancelled_lesson_cannot_be_revived_by_either_schedule_or_recurrence(): void
    {
        $this->lesson('cancelled');
        $this->scheduled();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_moving_the_only_paid_lesson_off_today_does_not_preview_an_extra_lesson(): void
    {
        $this->course->forceFill(['SessionCount' => 1, 'RemainingSessions' => 1])->save();
        ClassSession::create([
            'StudentClassID' => $this->course->ID, 'SessionDate' => '2026-06-24', 'SubjectID' => 1,
            'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => 'scheduled', 'IsContractException' => 1,
        ]);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_newer_decisions_suppress_old_dated_slots_even_if_the_new_time_is_already_real(): void
    {
        $this->scheduled();
        $anchor = $this->scheduled(['status' => 'rescheduled']);
        $this->scheduled(['original_schedule_id' => $anchor->id, 'start_time' => '19:00', 'end_time' => '21:00']);
        $this->scheduled(['start_time' => '14:00', 'end_time' => '16:00']);
        $this->scheduled(['start_time' => '14:00', 'end_time' => '16:00', 'status' => 'leave']);
        $this->scheduled(['start_time' => '16:00', 'end_time' => '18:00']);
        $this->scheduled(['start_time' => '16:00', 'end_time' => '18:00', 'status' => 'cancelled']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.start_time', '19:00')->assertJsonPath('data.0.status', 'projected');
        $id = $this->lesson('scheduled', ['StartTime' => '19:00', 'EndTime' => '21:00']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_a_dated_lesson_must_belong_to_the_same_campus_and_student(): void
    {
        $this->course->forceFill(['ScheduleMode' => 'date'])->save();
        $this->scheduled(['branch_id' => 2]);
        $other = $this->course->student()->firstOrFail()->replicate();
        $other->save();
        $this->scheduled(['student_id' => $other->id, 'start_time' => '14:00']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_same_day_contract_slots_keep_their_own_duration_and_quota_even_with_one_real_lesson(): void
    {
        $this->course->forceFill(['week1' => 6, 'time1' => '14:00', 'duration1' => 90])->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.start_time', '10:00')->assertJsonPath('data.1.start_time', '14:00')
            ->assertJsonPath('data.1.end_time', '15:30');
        $id = $this->lesson('scheduled');
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.1.start_time', '14:00');
        $this->course->forceFill(['SessionCount' => 1, 'RemainingSessions' => 1])->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_opening_lesson_uses_the_contract_start_day_even_outside_the_weekly_pattern(): void
    {
        // Saturday opening, then Wednesdays. StartDate is a DATETIME, not always midnight.
        $this->course->forceFill(['week' => 3, 'StartDate' => self::DAY . ' 10:00:00'])->save();
        $before = $this->state();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.start_time', '10:00')
            ->assertJsonPath('data.0.status', 'projected')->assertJsonPath('data.0.id', null);
        $this->assertSame($before, $this->state());

        $this->course->forceFill(['week' => 6, 'StartDate' => '2026-06-21 00:00:00'])->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_unspent_count_contract_can_replace_a_cancelled_lesson_beyond_its_original_end_date(): void
    {
        $this->course->forceFill([
            'StartDate' => '2026-06-13', 'EndDate' => '2026-06-13',
            'SessionCount' => 1, 'RemainingSessions' => 1,
        ])->save();
        $this->lesson('cancelled', ['SessionDate' => '2026-06-13']);
        $before = $this->state();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.start_time', '10:00')
            ->assertJsonPath('data.0.status', 'projected')->assertJsonPath('data.0.id', null);
        $this->assertSame($before, $this->state());

        $this->course->forceFill(['Stop' => 1])->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_ended_slot_cannot_reappear_on_a_course_with_history(): void
    {
        $this->course->forceFill(['StartDate' => '2026-06-13'])->save();
        $this->lesson('attended', ['SessionDate' => '2026-06-13']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data');
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 19:00:00', 'Asia/Taipei'));
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(1, ClassSession::count());
    }

    public function test_other_course_blocks_only_the_overlapping_slot_and_no_other_campus_data_is_returned(): void
    {
        $other = $this->course->replicate()->forceFill(['teaching_campus_id' => 2, 'ScheduleMode' => 'date']);
        $other->save();
        $this->lesson('scheduled', ['StudentClassID' => $other->ID, 'StartTime' => '11:00', 'EndTime' => '14:00']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
        $this->scheduled();
        $this->scheduled(['start_time' => '14:00', 'end_time' => '16:00']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.student_class_id', $this->course->ID)->assertJsonPath('data.0.start_time', '14:00');
    }

    public function test_dated_conflict_blocks_another_course_but_keeps_the_same_site_trial_exception(): void
    {
        $other = $this->course->replicate()->forceFill(['ScheduleMode' => 'date']);
        $other->save();
        $this->scheduled(['student_course_id' => $other->ID]);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.student_class_id', $other->ID);
        $this->course->forceFill(['ClassType' => 'trial'])->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_dated_decisions_and_retired_rows_only_affect_their_own_minutes(): void
    {
        $this->course->forceFill(['week1' => 6, 'time1' => '14:00', 'duration1' => 90])->save();
        $this->scheduled(['status' => 'cancelled']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.start_time', '14:00');
        $anchor = $this->scheduled(['status' => 'rescheduled']);
        $this->scheduled(['teacher_id' => $this->subId, 'original_schedule_id' => $anchor->id, 'end_time' => '11:00']);
        $this->scheduled(['status' => Schedule::STATUS_SUPERSEDED]);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.teacher_name', '代課')->assertJsonPath('data.0.end_time', '11:00')
            ->assertJsonPath('data.1.teacher_name', '原任')->assertJsonPath('data.1.start_time', '14:00');
    }

    public function test_two_weekly_templates_do_not_double_book_a_student_but_allow_trials_and_adjacent_lessons(): void
    {
        $other = $this->course->replicate()->forceFill(['time' => '11:00']);
        $other->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.student_class_id', $this->course->ID);
        $other->forceFill(['ClassType' => 'trial'])->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(2, 'data');
        $other->forceFill(['ClassType' => 'one_on_one', 'time' => '12:00'])->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(0, ClassSession::count());
    }

    public function test_one_remaining_credit_cannot_fund_both_a_dated_lesson_and_an_unrelated_template_slot(): void
    {
        $this->course->forceFill(['SessionCount' => 1, 'RemainingSessions' => 1])->save();
        $this->scheduled(['start_time' => '14:00', 'end_time' => '16:00']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.start_time', '14:00');
        $this->lesson('scheduled');
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.start_time', '10:00');
    }

    public function test_unmaterialized_weekly_lessons_are_loaded_in_batches(): void
    {
        $read = fn (int $size) => $this->assertQueryCountAtMost(35, function () use ($size) {
            $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount($size, 'data');
        });
        $single = $read(1);
        $owner = $this->course->student()->firstOrFail();
        for ($i = 1; $i < 40; $i++) {
            $student = $owner->replicate();
            $student->save();
            $this->course->replicate()->forceFill(['StudentID' => $student->id])->save();
        }
        $this->assertLessThanOrEqual($single, $read(40));
        $this->assertSame(0, ClassSession::count());
    }

    public function test_today_is_not_truncated_at_the_legacy_page_size(): void
    {
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = [
                'StudentClassID' => $this->course->ID, 'SessionDate' => self::DAY,
                'StartTime' => sprintf('%02d:%02d', 8 + intdiv($i, 60), $i % 60),
                'EndTime' => '18:00', 'Status' => 'attended', 'Note' => '',
            ];
        }
        DB::table('ClassSession')->insert($rows);
        $this->assertQueryCountAtMost(25, function () {
            $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(501, 'data')
                ->assertJsonPath('data.500.start_time', '16:20');
        });
    }

    public function test_same_day_substitution_without_a_lesson_is_visible_once_as_a_preview(): void
    {
        $anchor = $this->scheduled(['status' => 'rescheduled']);
        $this->scheduled(['teacher_id' => $this->subId, 'original_schedule_id' => $anchor->id]);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.teacher_name', '代課')->assertJsonPath('data.0.status', 'projected');
        $this->assertSame(0, ClassSession::count());
    }

    public function test_other_day_reschedule_and_unbacked_extra_do_not_turn_into_lessons(): void
    {
        $anchor = $this->scheduled(['status' => 'rescheduled', 'schedule_date' => '2026-06-13']);
        $this->scheduled(['original_schedule_id' => $anchor->id]);
        $this->scheduled(['type' => 'extra', 'start_time' => '14:00', 'end_time' => '16:00']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_no_template_guess_for_manual_shared_or_stopped_courses(): void
    {
        foreach ([['Stop' => 1], ['Stop' => 0, 'PackageID' => 9], ['PackageID' => null, 'scheduling_policy' => 'manual_occurrence']] as $fields) {
            $this->course->forceFill($fields)->save();
            $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
        }
    }

    private function staff(string $name, int $index, bool $director = false): array
    {
        $user = User::create([
            'LoginName' => 'day-' . $index . '@example.com', 'Name' => $name, 'PSW' => 'secret',
            'type' => $director ? 'A' : 'T', 'phone' => '091100055' . $index, 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => (int) $director, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return [(int) $user->id, $token];
    }

    private function scheduled(array $override = []): Schedule
    {
        return Schedule::create($override + [
            'student_id' => $this->course->StudentID, 'teacher_id' => $this->teacherId, 'subject' => '數學',
            'day_of_week' => 6, 'start_time' => '10:00', 'end_time' => '12:00', 'duration_hours' => 2,
            'class_type' => 'one_on_one', 'status' => 'scheduled', 'type' => 'normal', 'deduction' => 1,
            'branch_id' => 1, 'schedule_date' => self::DAY, 'student_course_id' => $this->course->ID,
        ]);
    }

    private function lesson(string $status, array $override = []): int
    {
        return (int) ClassSession::create($override + [
            'StudentClassID' => $this->course->ID, 'SessionDate' => self::DAY, 'SubjectID' => 1,
            'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => $status,
        ])->id;
    }

    private function state(): array
    {
        return [ClassSession::count(), Schedule::count(), LearningRecord::count(), ScheduleAuditLog::count(),
            DB::table('StudentSingIn')->count(), $this->course->fresh()->getAttributes()];
    }
}
