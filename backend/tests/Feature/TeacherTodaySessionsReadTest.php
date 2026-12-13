<?php

namespace Tests\Feature;

use App\Models\{LearningRecord, UserCampus};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\AssertsQueryBudget;
use Tests\Concerns\BuildsTodayClassSessions;
use Tests\TestCase;

class TeacherTodaySessionsReadTest extends TestCase
{
    use AssertsQueryBudget;
    use BuildsTodayClassSessions;
    use RefreshDatabase;

    private const PATH = '/api/v1/me/today-attendance';

    public function test_repeat_login_reads_do_not_materialize_a_count_course_or_create_work(): void
    {
        $before = $this->state();
        for ($i = 0; $i < 2; $i++) {
            $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()->assertExactJson([
                'api_kind' => 'teacher_today_attendance', 'date' => self::DAY,
                'projected_count' => 1, 'data' => [],
            ]);
            $this->assertSame($before, $this->state());
        }
        $result = $this->withToken($this->teacher)->getJson('/api/v1/class-sessions?start=' . self::DAY . '&end=' . self::DAY);
        $id = $result->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
        $this->assertGreaterThan(0, $id);
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    }

    public function test_only_real_pending_lessons_return_personal_fields_and_utc_evening_is_tomorrow_in_taipei(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-19 17:05:00', 'UTC'));
        $id = $this->lesson('scheduled', ['Note' => 'private']);
        $this->lesson('attended', ['StartTime' => '14:00']);
        $this->lesson('cancelled', ['StartTime' => '16:00']);
        $this->lesson('scheduled', ['SessionDate' => '2026-06-21']);
        $this->scheduled(['start_time' => '16:00']);
        $response = $this->withToken($this->teacher)->getJson(self::PATH . '?start=2026-06-21&end=2026-06-21&per_page=1')
            ->assertOk()->assertJsonPath('date', self::DAY)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.student_name', '今日測試')
            ->assertJsonPath('data.0.status', 'scheduled')->assertJsonPath('data.0.session_date', self::DAY)
            ->assertJsonPath('projected_count', 0);
        $this->assertEqualsCanonicalizing(
            ['id', 'status', 'session_date', 'start_time', 'end_time', 'student_name', 'subject_name'],
            array_keys($response->json('data.0'))
        );
    }

    public function test_role_campus_and_teacher_come_from_the_login_and_include_all_authorized_teaching_campuses(): void
    {
        $this->withToken($this->director)->getJson(self::PATH)->assertForbidden();
        $this->course->forceFill(['teaching_campus_id' => 2])->save();
        $query = self::PATH . '?campus_id=2&branch_id=2&student_class_id=' . $this->course->ID . '&teacher_id=' . $this->teacherId;
        $this->withToken($this->teacher)->getJson($query)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonCount(0, 'data');
        $id = $this->lesson('scheduled');
        $this->withToken($this->teacher)->getJson($query)->assertOk()->assertJsonCount(0, 'data');
        UserCampus::create(['CampusID' => 2, 'UserID' => $this->teacherId, 'Admin' => 0, 'Approved' => 1]);
        $this->withToken($this->teacher)->getJson(self::PATH . '?branch_id=1&teacher_id=' . $this->subId)
            ->assertOk()->assertJsonPath('data.0.id', $id);
        $this->withToken($this->sub)->getJson($query)->assertOk()->assertJsonCount(0, 'data');
        UserCampus::where('UserID', $this->teacherId)->update(['Approved' => 0]);
        $this->withToken($this->teacher)->getJson(self::PATH)->assertForbidden();
    }

    public function test_only_the_substitute_sees_the_dated_preview_or_real_lesson(): void
    {
        $anchor = $this->scheduled(['status' => 'rescheduled']);
        $this->scheduled(['teacher_id' => $this->subId, 'original_schedule_id' => $anchor->id]);
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonCount(0, 'data');
        $this->withToken($this->sub)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 1)->assertJsonCount(0, 'data');
        $id = $this->lesson('scheduled');
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonCount(0, 'data');
        $this->withToken($this->sub)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonPath('data.0.id', $id);
    }

    public function test_assessment_author_owns_the_lesson_and_the_contract_teacher_gets_no_preview(): void
    {
        $id = $this->lesson('scheduled');
        LearningRecord::create([
            'StudentClassID' => $this->course->ID, 'ClassSessionID' => $id, 'TeacherID' => $this->subId,
            'Status' => 'approved', 'Content' => 'filled', 'Progress' => 'p',
            'SessionDate' => self::DAY, 'StartTime' => '10:00', 'EndTime' => '12:00',
        ]);
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonCount(0, 'data');
        $this->withToken($this->sub)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonPath('data.0.id', $id);
    }

    public function test_monthly_slots_are_checked_individually_and_only_materialized_on_the_old_entry(): void
    {
        $this->course->forceFill(['ScheduleMode' => 'date', 'week1' => 6, 'time1' => '14:00', 'duration1' => 60])->save();
        $id = $this->lesson('scheduled');
        $before = $this->state();
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()->assertJsonPath('projected_count', 1)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->assertSame($before, $this->state());
        $this->withToken($this->teacher)->getJson('/api/v1/class-sessions?start=' . self::DAY . '&end=' . self::DAY)
            ->assertOk()->assertJsonCount(2, 'data');
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()->assertJsonPath('projected_count', 0)
            ->assertJsonCount(2, 'data');
    }

    public function test_monthly_leave_and_original_time_of_a_move_suppress_recurrence(): void
    {
        $this->course->forceFill(['ScheduleMode' => 'date', 'week1' => 6, 'time1' => '14:00'])->save();
        $this->scheduled(['status' => 'leave', 'start_time' => '14:00']);
        $id = $this->lesson('scheduled', [
            'StartTime' => '16:00', 'EndTime' => '18:00',
            'OriginalSessionDate' => self::DAY, 'OriginalStartTimeHM' => '10:00',
        ]);
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonPath('data.0.id', $id);
    }

    public function test_cancelled_and_fully_reserved_courses_cannot_gain_phantom_tasks(): void
    {
        $this->course->update(['SessionCount' => 1]);
        $this->lesson('scheduled', ['SessionDate' => '2026-06-27']);
        $this->scheduled();
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonCount(0, 'data');
        $this->lesson('cancelled');
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonCount(0, 'data');
    }

    public function test_pending_calendar_booking_on_another_date_holds_the_last_session_for_both_homepages(): void
    {
        $this->course->update(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $this->scheduled(['schedule_date' => '2026-06-23']);
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonCount(0, 'data');
        $this->withToken($this->director)->getJson('/api/v1/director/today-sessions?branch_id=1')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('ClassSession', 0);
    }

    #[TestWith(['11:30', 1])]
    #[TestWith(['12:00', 2])]
    public function test_teacher_only_sees_compatible_extensions_for_different_students(string $nextTime, int $expected): void
    {
        $this->course->forceFill(['StartDate' => '2026-06-13', 'Paid' => 0, 'SessionCount' => 2,
            'UsedSessions' => 1, 'RemainingSessions' => 1, 'PurchasedMinutes' => 240, 'RemainingMinutes' => 120])->save();
        $this->lesson('attended', ['SessionDate' => '2026-06-13']);
        $other = $this->course->student()->firstOrFail()->replicate();
        $other->save();
        $second = $this->course->replicate()->forceFill(['StudentID' => $other->id, 'time' => $nextTime]);
        $second->save();
        $this->lesson('attended', ['StudentClassID' => $second->ID, 'SessionDate' => '2026-06-13',
            'StartTime' => '14:00', 'EndTime' => '16:00']);
        $preview = $this->withToken($this->director)->getJson('/api/v1/director/today-sessions?branch_id=1')->assertOk();
        $this->assertTeacherPreviewMatchesAttendance($expected);
        $preview->assertJsonCount($expected, 'data');
    }

    public function test_started_sparse_contracts_share_one_read_budget(): void
    {
        $read = fn (int $size) => $this->assertQueryCountAtMost(42, function () use ($size) {
            $this->withToken($this->director)->getJson('/api/v1/director/today-sessions?branch_id=1')
                ->assertOk()->assertJsonCount($size, 'data');
        });
        $course = $this->course;
        $course->forceFill(['StartDate' => '2026-06-13', 'Paid' => 0, 'SessionCount' => 2,
            'UsedSessions' => 1, 'RemainingSessions' => 1, 'PurchasedMinutes' => 240, 'RemainingMinutes' => 120])->save();
        $this->lesson('attended', ['SessionDate' => '2026-06-13']);
        $owner = $course->student()->firstOrFail();
        $read(1);
        for ($i = 2; $i <= 12; $i++) {
            $student = $owner->replicate();
            $student->save();
            [$teacher] = $this->staff('排課測試', 10 + $i);
            $other = $course->replicate()->forceFill(['StudentID' => $student->id, 'TeacherID' => $teacher]);
            $other->save();
            $this->lesson('attended', ['StudentClassID' => $other->ID, 'SessionDate' => '2026-06-13']);
            if ($i === 2) $pair = $read($i);
        }
        $this->assertLessThanOrEqual($pair, $read(12));
        $this->assertSame(12, DB::table('ClassSession')->count());
        $this->assertSame(0, LearningRecord::count());
    }

    public function test_mixed_course_previews_have_a_constant_query_budget(): void
    {
        $read = fn (int $size) => $this->assertQueryCountAtMost(40, function () use ($size) {
            $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
                ->assertJsonPath('projected_count', $size)->assertJsonCount(0, 'data');
        });
        $owner = $this->course->student()->firstOrFail();
        $this->course->update(['ScheduleMode' => 'date']);
        $read(1);
        for ($i = 1; $i < 40; $i++) {
            $student = $owner->replicate();
            $student->save();
            $this->course->replicate()->forceFill([
                'StudentID' => $student->id, 'ScheduleMode' => $i % 2 ? 'count' : 'date',
            ])->save();
            if ($i === 1) {
                $pair = $read(2);
            }
        }
        $this->assertLessThanOrEqual($pair, $read(40));
        $this->assertSame(0, LearningRecord::count());
    }

    public function test_off_weekday_opening_is_not_an_actionable_teacher_task_until_the_lesson_exists(): void
    {
        $this->course->forceFill(['week' => 1])->save();
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('projected_count', 0);
        $this->withToken($this->teacher)->getJson('/api/v1/class-sessions?start=' . self::DAY . '&end=' . self::DAY)
            ->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($this->director)->getJson('/api/v1/director/today-sessions?branch_id=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'projected');
        $id = $this->lesson('scheduled');
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()->assertJsonPath('data.0.id', $id);
    }

    public function test_only_reachable_previews_are_counted_but_real_partner_lessons_remain_visible(): void
    {
        $this->course->student()->update(['CampusID' => 2]);
        $this->course->forceFill(['teaching_campus_id' => 1])->save();
        $old = '/api/v1/class-sessions?start=' . self::DAY . '&end=' . self::DAY;
        foreach (['count', 'date'] as $mode) {
            $this->course->forceFill(['ScheduleMode' => $mode])->save();
            $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
                ->assertJsonCount(0, 'data')->assertJsonPath('projected_count', 0);
            $this->withToken($this->teacher)->getJson($old)->assertOk()->assertJsonCount(0, 'data');
        }
        // A dated lesson at the teaching campus is eligible independently of weekly generation.
        $this->scheduled();
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()->assertJsonPath('projected_count', 1);
        $id = $this->withToken($this->teacher)->getJson($old)->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('projected_count', 0)->assertJsonPath('data.0.id', $id);
    }

    public function test_trial_overlap_is_allowed_only_at_the_same_site_for_unmaterialized_courses(): void
    {
        UserCampus::create(['CampusID' => 2, 'UserID' => $this->teacherId, 'Admin' => 0, 'Approved' => 1]);
        $this->course->replicate()->forceFill(['teaching_campus_id' => 2, 'ClassType' => 'trial'])->save();
        foreach (['' => 1, '1-2' => 2] as $pairs => $count) {
            config(['perfflags.clash_exempt_campus_pairs' => $pairs]);
            $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data')
                ->assertJsonPath('projected_count', $count);
        }
        $this->assertSame(0, LearningRecord::count());
    }

    #[TestWith([['week' => 1], 2], 'repair only after weekly generation')]
    #[TestWith([['ScheduleMode' => 'date', 'time' => '11:00'], 1], 'monthly lesson already occupies the moved time')]
    #[TestWith([['ScheduleMode' => 'date', 'time' => '08:00'], 2], 'moved original does not occupy the old time')]
    public function test_monthly_generation_precedes_weekly_but_a_moved_marker_alone_does_not(array $settings, int $expected): void
    {
        $moved = $this->course->replicate()->forceFill($settings);
        $moved->save();
        $anchor = $this->scheduled(['student_course_id' => $moved->ID, 'status' => 'rescheduled',
            'start_time' => '08:00', 'end_time' => '10:00']);
        $this->scheduled(['student_course_id' => $moved->ID, 'original_schedule_id' => $anchor->id,
            'original_schedule_date' => self::DAY, 'start_time' => '11:00', 'end_time' => '13:00']);
        $this->assertTeacherPreviewMatchesAttendance($expected);
    }

    #[TestWith([true, null, 0], 'first conflict stops later weekly extension')]
    #[TestWith([true, '10:00', 1], 'repair the conflicting slot only')]
    #[TestWith([true, '14:00', 1], 'repair the later slot independently')]
    #[TestWith([false, '10:00', 2], 'successful weekly and dated slot count once')]
    public function test_weekly_generation_precedes_dated_repair(bool $busy, ?string $repairAt, int $expected): void
    {
        $this->course->forceFill(['week1' => 6, 'time1' => '14:00', 'duration1' => 60])->save();
        if ($busy) {
            $other = $this->course->replicate()->forceFill(['TeacherID' => $this->subId]);
            $other->save();
            $this->lesson('scheduled', ['StudentClassID' => $other->ID]);
        }
        if ($repairAt !== null) {
            $this->scheduled(['start_time' => $repairAt, 'end_time' => $repairAt === '10:00' ? '12:00' : '15:00']);
        }
        // Repairing the first slot leaves the next weekly extension free to skip that existing row.
        $this->assertTeacherPreviewMatchesAttendance($expected, (int) ($busy && $repairAt === '10:00'));
    }

    private function assertTeacherPreviewMatchesAttendance(int $expected, int $next = 0): void
    {
        $before = $this->state();
        $preview = $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame($before, $this->state());
        $attendance = '/api/v1/class-sessions?start=' . self::DAY . '&end=' . self::DAY;
        $this->withToken($this->teacher)->getJson($attendance)
            ->assertOk()->assertJsonCount($expected, 'data');
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonCount($expected, 'data')->assertJsonPath('projected_count', $next);
        $this->withToken($this->teacher)->getJson($attendance)->assertOk()->assertJsonCount($expected + $next, 'data');
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonCount($expected + $next, 'data')->assertJsonPath('projected_count', 0);
        $preview->assertJsonPath('projected_count', $expected);
    }

    public function test_monthly_and_dated_repairs_remain_visible_across_an_existing_student_overlap(): void
    {
        $other = $this->course->replicate()->forceFill(['TeacherID' => $this->subId]);
        $other->save();
        $this->lesson('scheduled', ['StudentClassID' => $other->ID]);
        $this->course->forceFill(['ScheduleMode' => 'date'])->save();
        $secondMonthly = $this->course->replicate();
        $secondMonthly->save();
        $dated = $this->course->replicate()->forceFill(['ScheduleMode' => 'count', 'week' => 1]);
        $dated->save();
        $this->scheduled(['student_course_id' => $dated->ID]);

        $before = $this->state();
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('projected_count', 3);
        $this->assertSame($before, $this->state());
        $this->withToken($this->teacher)->getJson('/api/v1/class-sessions?start=' . self::DAY . '&end=' . self::DAY)
            ->assertOk()->assertJsonCount(3, 'data');
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonCount(3, 'data')->assertJsonPath('projected_count', 0);
    }

    public function test_a_count_backfill_at_lesson_end_is_completed_instead_of_pending(): void
    {
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 11:59:59', 'Asia/Taipei'));
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()->assertJsonPath('projected_count', 1);
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 12:00:00', 'Asia/Taipei'));
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('projected_count', 0);
        $this->withToken($this->director)->getJson('/api/v1/director/today-sessions?branch_id=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'projected');
        $this->assertSame(0, LearningRecord::count());
        $this->withToken($this->teacher)->getJson('/api/v1/class-sessions?start=' . self::DAY . '&end=' . self::DAY)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'completed');
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('projected_count', 0);
    }

    public function test_a_dated_row_does_not_reopen_a_finished_count_backfill_at_the_same_time(): void
    {
        $this->scheduled();
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 13:00:00', 'Asia/Taipei'));
        $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('projected_count', 0);
        $this->withToken($this->teacher)->getJson('/api/v1/class-sessions?start=' . self::DAY . '&end=' . self::DAY)
            ->assertOk()->assertJsonPath('data.0.status', 'completed');
    }

    public function test_pending_tasks_after_the_old_first_page_are_loaded_in_one_batch(): void
    {
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = [
                'StudentClassID' => $this->course->ID, 'SessionDate' => self::DAY,
                'StartTime' => sprintf('%02d:%02d', 8 + intdiv($i, 60), $i % 60),
                'EndTime' => '18:00', 'Status' => $i === 500 ? 'scheduled' : 'attended', 'Note' => '',
            ];
        }
        DB::table('ClassSession')->insert($rows);
        $this->assertQueryCountAtMost(30, function () {
            $this->withToken($this->teacher)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.start_time', '16:20')->assertJsonPath('projected_count', 0);
        });
        $this->assertSame(0, LearningRecord::count());
    }
}
