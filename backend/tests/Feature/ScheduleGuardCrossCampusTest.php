<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ScheduleGuardService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** One teacher cannot teach at two campuses at the same time: every guarded write sees the other campus. */
class ScheduleGuardCrossCampusTest extends TestCase
{
    use RefreshDatabase;

    public function test_guard_scopes_student_campus_only_to_courses_without_an_explicit_teaching_campus(): void
    {
        $source = file_get_contents(app_path('Services/ScheduleGuardService.php'));
        // Locked queries use disjoint indexed reads instead of COALESCE.
        $paired = "->whereIn('st.CampusID', ".'$site'.")->whereNull('sc.teaching_campus_id')";
        $remaining = str_replace($paired, '', $source, $count);
        $this->assertSame(1, $count);
        $this->assertStringNotContainsString('st.campusid', strtolower($remaining));
    }

    public function test_a_future_lesson_at_another_campus_blocks_an_overlapping_lesson(): void
    {
        $teacher = $this->teacher();
        $date = Carbon::today()->addDays(7)->toDateString();
        $other = $this->course($teacher, 2, '甲');
        $this->lesson($other, $date, '18:00', '20:00');
        $mine = $this->course($teacher, 1, '乙');
        $guard = app(ScheduleGuardService::class);

        $conflicts = $guard->validateCourseOccurrence($mine, 1, $date, '19:00', '21:00');
        $this->assertSame(['cross_campus'], array_column($conflicts, 'type'));
        $this->assertSame(2, $conflicts[0]['campus_id']);
        $this->assertSame('18:00', $conflicts[0]['start_time']);
        $this->assertStringContainsString('不能排在兩個分校', $conflicts[0]['message']);
        $this->assertStringNotContainsString('甲', $conflicts[0]['message'], 'other campus student names stay private');

        // Back to back is fine.
        $this->assertSame([], $guard->validateCourseOccurrence($mine, 1, $date, '20:00', '22:00'));
    }

    public function test_partner_lesson_occupies_only_the_teaching_campus_on_preview_and_locked_reads(): void
    {
        $teacher = $this->teacher();
        foreach ([11, 13] as $campusId) {
            UserCampus::create(['CampusID' => $campusId, 'UserID' => $teacher, 'Admin' => 0, 'Approved' => 1]);
        }
        $course = $this->course($teacher, 11, '跨校生', extra: ['teaching_campus_id' => 13]);
        $date = Carbon::today()->addDays(7)->toDateString();
        $this->lesson($course, $date, '18:00', '20:00');
        $guard = app(ScheduleGuardService::class);

        foreach ([false, true] as $lock) {
            $atTeachingCampus = $guard->buildTeacherDateOccupancyEntries($teacher, 13, $date, lock: $lock);
            $atBillingCampus = $guard->buildTeacherDateOccupancyEntries($teacher, 11, $date, lock: $lock);
            $this->assertSame([(int) $course->ID], array_column($atTeachingCampus, 'source_id'));
            $this->assertSame([], $atBillingCampus);
        }
    }

    public function test_partner_weekly_slot_uses_teaching_campus_for_local_capacity_and_other_campus_conflict(): void
    {
        $teacher = $this->teacher();
        $partnerCourse = $this->course($teacher, 1, '跨校生', extra: [
            'teaching_campus_id' => 2, 'week' => 7, 'time' => '10:00',
        ]);
        $guard = app(ScheduleGuardService::class);
        $proposal = [
            'teacher_id' => $teacher, 'class_type' => 'one_on_one',
            'start_date' => Carbon::today()->toDateString(),
            'slots' => [['day_of_week' => 7, 'start_time' => '10:00', 'end_time' => '12:00']],
        ];

        $same = $guard->validateRecurringCourse($proposal + ['branch_id' => 2]);
        $this->assertContains('teacher_capacity', array_column($same, 'type'));
        $this->assertNotContains('cross_campus', array_column($same, 'type'));

        $other = $guard->validateRecurringCourse($proposal + ['branch_id' => 1]);
        $this->assertSame(['cross_campus'], array_column($other, 'type'));
        $this->assertSame($partnerCourse->teachingCampusId(), $other[0]['campus_id']);
    }

    public function test_weekly_room_counts_other_teachers_at_the_partner_campus(): void
    {
        $roomId = DB::table('rooms')->insertGetId(['campus_id' => 2, 'name' => 'Shared room',
            'capacity' => 3, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->course($this->teacher(), 1, '他班學生', extra: [
            'teaching_campus_id' => 2, 'week' => 7, 'time' => '10:00', 'room_id' => $roomId,
        ]);
        $proposal = ['teacher_id' => $this->teacher('second-room@example.test'), 'branch_id' => 2, 'room_id' => $roomId,
            'slots' => [['day_of_week' => 7, 'start_time' => '10:00', 'end_time' => '12:00']]];
        $guard = app(ScheduleGuardService::class);
        $conflicts = $guard->validateRecurringCourse($proposal);
        $this->assertSame(['room_capacity'], array_column($conflicts, 'type'));
        $this->assertSame(1, $conflicts[0]['current_students']);
        $this->assertStringNotContainsString('他班學生', json_encode($conflicts, JSON_UNESCAPED_UNICODE));
        $proposal['slots'][0] = ['day_of_week' => 7, 'start_time' => '12:00', 'end_time' => '14:00'];
        $this->assertSame([], $guard->validateRecurringCourse($proposal));
    }

    public function test_weekly_room_conflict_names_the_other_teachers_one_off_date(): void
    {
        $date = Carbon::today()->next(Carbon::SUNDAY);
        $roomId = DB::table('rooms')->insertGetId(['campus_id' => 2, 'name' => 'Shared room',
            'capacity' => 3, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $course = $this->course($this->teacher(), 1, '別班', extra: ['teaching_campus_id' => 2, 'room_id' => $roomId]);
        $this->lesson($course, $date->toDateString(), '10:00', '12:00');
        $proposal = ['teacher_id' => $this->teacher('weekly-room@example.test'), 'branch_id' => 2,
            'room_id' => $roomId, 'slots' => [['day_of_week' => 7, 'start_time' => '10:00', 'end_time' => '12:00']]];
        $guard = app(ScheduleGuardService::class);
        $conflicts = $guard->validateRecurringCourse($proposal);
        $this->assertSame(['room_capacity'], array_column($conflicts, 'type'));
        $this->assertStringContainsString($date->format('n/j'), $conflicts[0]['message']);
        $this->assertStringNotContainsString('每週', $conflicts[0]['message']);
        $this->assertSame([], $guard->validateRecurringCourse($proposal + ['start_date' => $date->addDay()->toDateString()]));
    }

    public function test_room_does_not_pool_weekly_classes_from_separate_contract_windows(): void
    {
        $sunday = Carbon::today()->next(Carbon::SUNDAY);
        $roomId = DB::table('rooms')->insertGetId(['campus_id' => 2, 'name' => 'Four seats',
            'capacity' => 4, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $weekly = ['teaching_campus_id' => 2, 'week' => 7, 'time' => '10:00',
            'ScheduleMode' => 'date', 'room_id' => $roomId];
        $this->course($this->teacher(), 1, '第一班', extra: $weekly + [
            'StartDate' => $sunday->toDateString(), 'EndDate' => $sunday->toDateString(),
        ]);
        $later = $this->course($this->teacher('later@example.test'), 1, '第二班', extra: $weekly + [
            'StartDate' => $sunday->copy()->addWeek()->toDateString(),
        ]);
        $proposal = ['teacher_id' => $this->teacher('proposed@example.test'), 'branch_id' => 2,
            'room_id' => $roomId, 'slots' => [['day_of_week' => 7, 'start_time' => '10:00', 'end_time' => '12:00']]];
        $guard = app(ScheduleGuardService::class);
        $this->assertSame([], $guard->validateRecurringCourse($proposal));
        $later->update(['StartDate' => $sunday->toDateString()]);
        $conflicts = $guard->validateRecurringCourse($proposal);
        $this->assertSame(['room_capacity'], array_column($conflicts, 'type'));
        $this->assertStringContainsString($sunday->format('n/j'), $conflicts[0]['message']);
    }

    public function test_locked_lesson_check_uses_the_latest_teaching_campus_after_a_course_move(): void
    {
        $teacher = $this->teacher();
        $moving = $this->course($teacher, 1, '轉校生');
        $stale = $moving->fresh();
        $date = Carbon::today()->addWeek()->toDateString();
        $this->lesson($this->course($teacher, 2, '原校生'), $date, '18:00', '20:00');
        $moving->forceFill(['teaching_campus_id' => 2])->save();
        $guard = app(ScheduleGuardService::class);

        $this->assertSame(['cross_campus'], array_column($guard->validateCourseOccurrence($stale, 1, $date, '18:00', '20:00'), 'type'));
        $this->assertSame(['teacher_capacity'], array_column($guard->validateCourseOccurrence($moving, 1, $date, '18:00', '20:00'), 'type'));
        $this->assertSame(['teacher_capacity'], array_column($guard->validateCourseOccurrence($stale, 1, $date, '18:00', '20:00', true), 'type'));
    }

    public function test_freed_or_past_lessons_never_block(): void
    {
        $teacher = $this->teacher();
        $guard = app(ScheduleGuardService::class);
        $mine = $this->course($teacher, 1, '乙');

        // Student leave at the other campus frees the teacher.
        $date = Carbon::today()->addDays(7)->toDateString();
        $this->lesson($this->course($teacher, 2, '請假生'), $date, '18:00', '20:00', 'leave');
        $this->lesson($this->course($teacher, 2, '取消生'), $date, '18:00', '20:00', 'cancelled');
        $this->assertSame([], $guard->validateCourseOccurrence($mine, 1, $date, '18:00', '20:00'));

        // A lesson that already ended can be backfilled even when it clashed.
        $past = Carbon::today()->subDays(3)->toDateString();
        $this->lesson($this->course($teacher, 2, '甲'), $past, '18:00', '20:00');
        $this->assertSame([], $guard->validateCourseOccurrence($mine, 1, $past, '18:00', '20:00'));
    }

    /** #5631 (in-app #596): a makeup taken in the teacher's class at another campus is recorded with 調課 once it is over. */
    public function test_reschedule_into_an_ended_slot_at_another_campus_saves_with_a_reminder(): void
    {
        $teacher = $this->teacher();
        $past = Carbon::today()->subDays(3)->toDateString();
        $future = Carbon::today()->addDays(7)->toDateString();
        $this->lesson($this->course($teacher, 2, '甲', 'one_on_three'), $past, '18:00', '20:00');
        $mine = $this->course($teacher, 1, '乙');
        $this->lesson($mine, $future, '19:00', '21:00');

        $director = User::create([
            'LoginName' => 'cross-campus-director@example.com', 'Name' => '主任測試', 'PSW' => 'secret',
            'type' => 'A', 'phone' => '0922000001', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        \App\Models\AuthToken::create(['user_id' => $director->id, 'token' => 'cross-campus-director-token', 'expires_at' => now()->addDay()]);

        $response = $this->withToken('cross-campus-director-token')->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => (int) $mine->ID, 'ensure_schedule_exception' => true,
            'old_date' => $future, 'old_start_time' => '19:00:00',
            'new_date' => $past, 'start_time' => '18:00:00', 'end_time' => '20:00:00',
        ]);

        $response->assertOk();
        $this->assertSame($past, substr((string) ClassSession::where('StudentClassID', $mine->ID)->value('SessionDate'), 0, 10));
        $this->assertStringContainsString('也有課', rawurldecode((string) $response->headers->get(ScheduleGuardService::PAST_CLASH_HEADER)));
    }

    public function test_same_campus_load_stays_a_capacity_question(): void
    {
        $teacher = $this->teacher();
        $date = Carbon::today()->addDays(7)->toDateString();
        $this->lesson($this->course($teacher, 1, '甲', 'one_on_three'), $date, '18:00', '20:00');
        $mine = $this->course($teacher, 1, '乙', 'one_on_three');

        $this->assertSame([], app(ScheduleGuardService::class)->validateCourseOccurrence($mine, 1, $date, '18:00', '20:00'));
    }

    public function test_a_weekly_course_at_another_campus_blocks_the_same_weekly_slot(): void
    {
        $teacher = $this->teacher();
        $this->course($teacher, 2, '甲', 'one_on_one', ['week' => 7, 'time' => '10:00']);
        $mine = $this->course($teacher, 1, '乙');
        $guard = app(ScheduleGuardService::class);
        $payload = fn (int $day, string $start) => [
            'teacher_id' => $teacher, 'class_type' => 'one_on_one', 'branch_id' => 1,
            'slots' => [['day_of_week' => $day, 'start_time' => $start, 'end_time' => Carbon::parse($start)->addHours(2)->format('H:i')]],
            'exclude_student_class_id' => (int) $mine->ID, 'exclude_student_id' => (int) $mine->StudentID,
            'start_date' => Carbon::today()->toDateString(),
        ];

        $conflicts = $guard->validateRecurringCourse($payload(7, '11:00'));
        $this->assertSame(['cross_campus'], array_column($conflicts, 'type'));
        $this->assertStringContainsString('每週日', $conflicts[0]['message']);
        $this->assertSame([], $guard->validateRecurringCourse($payload(6, '11:00')));
        $this->assertSame([], $guard->validateRecurringCourse($payload(7, '12:00')));
    }

    /** #5588 B3 (Founder 2026-12-08, option 1): a count course with no live lesson in 30 days frees its other-campus weekly slot. */
    public function test_an_idle_count_course_frees_its_weekly_slot_at_other_campuses_after_30_days(): void
    {
        $teacher = $this->teacher();
        $idle = $this->course($teacher, 2, '甲', 'one_on_one', ['week' => 7, 'time' => '10:00', 'StartDate' => Carbon::today()->subDays(90)->toDateString()]);
        $mine = $this->course($teacher, 1, '乙');
        $guard = app(ScheduleGuardService::class);
        $payload = [
            'teacher_id' => $teacher, 'class_type' => 'one_on_one', 'branch_id' => 1,
            'slots' => [['day_of_week' => 7, 'start_time' => '11:00', 'end_time' => '13:00']],
            'exclude_student_class_id' => (int) $mine->ID, 'exclude_student_id' => (int) $mine->StudentID,
            'start_date' => Carbon::today()->toDateString(),
        ];
        $lesson = fn (int $daysAgo, string $status) => ClassSession::create(['StudentClassID' => $idle->ID,
            'SessionDate' => Carbon::today()->subDays($daysAgo)->toDateString(), 'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => $status]);

        $lesson(45, 'attended');
        $lesson(10, 'cancelled'); // not a live lesson
        $this->assertSame([], $guard->validateRecurringCourse($payload), 'idle for 30+ days: slot released');

        $lesson(12, 'attended');
        $this->assertSame(['cross_campus'], array_column($guard->validateRecurringCourse($payload), 'type'), 'a lesson in the last 30 days: slot held');
    }

    /** TD-100: a one-off clash before a weekly course starts is named first; a date-mode course shows its end date. */
    public function test_same_campus_capacity_message_names_an_early_clash_and_the_course_end_date(): void
    {
        $teacher = $this->teacher();
        $first = Carbon::today()->next(Carbon::SUNDAY);
        $weeklyFrom = $first->copy()->addDays(14);
        $end = $weeklyFrom->copy()->addDays(56);
        $this->course($teacher, 1, '甲', 'one_on_one', ['week' => 7, 'time' => '10:00', 'StartDate' => $weeklyFrom->toDateString(),
            'ScheduleMode' => 'date', 'EndDate' => $end->toDateString()]);
        $this->lesson($this->course($teacher, 1, '丙'), $first->toDateString(), '10:00', '12:00');
        $mine = $this->course($teacher, 1, '乙');

        $conflicts = app(ScheduleGuardService::class)->validateRecurringCourse([
            'teacher_id' => $teacher, 'class_type' => 'one_on_one', 'branch_id' => 1,
            'slots' => [['day_of_week' => 7, 'start_time' => '10:00', 'end_time' => '12:00']],
            'exclude_student_class_id' => (int) $mine->ID, 'exclude_student_id' => (int) $mine->StudentID,
            'start_date' => Carbon::today()->toDateString(),
        ]);

        $this->assertNotSame([], $conflicts);
        $message = (string) $conflicts[0]['message'];
        $this->assertStringStartsWith($first->format('n/j') . '，從 ' . $weeklyFrom->format('n/j') . ' 起每週日 10:00–12:00 老師', $message);
        $this->assertStringContainsString('（到 ' . $end->format('n/j') . '）', $message);
    }

    public function test_weekly_room_counts_one_teacher_for_a_substituted_lesson(): void
    {
        $owner = $this->teacher();
        $sub = $this->teacher('sub-room@example.test');
        $new = $this->teacher('new-room@example.test');
        $date = Carbon::today()->next(Carbon::SUNDAY)->toDateString();
        $roomId = DB::table('rooms')->insertGetId(['campus_id' => 2, 'name' => 'Four seats', 'capacity' => 4, 'is_active' => true]);
        $course = $this->course($owner, 1, '原班', extra: ['teaching_campus_id' => 2, 'room_id' => $roomId, 'week' => 7, 'time' => '17:00']);
        $this->lesson($course, $date, '17:00', '19:00');
        $row = ['student_id' => $course->StudentID, 'student_course_id' => $course->ID, 'teacher_id' => $owner,
            'branch_id' => 2, 'schedule_date' => $date, 'day_of_week' => 7, 'start_time' => '17:00', 'end_time' => '19:00',
            'class_type' => 'one_on_one', 'status' => 'scheduled', 'type' => 'normal', 'deduction' => 0];
        $anchor = DB::table('schedules')->insertGetId($row);
        DB::table('schedules')->insert(array_replace($row, ['teacher_id' => $sub, 'original_schedule_id' => $anchor]));
        $proposal = ['teacher_id' => $new, 'branch_id' => 2, 'room_id' => $roomId,
            'slots' => [['day_of_week' => 7, 'start_time' => '17:00', 'end_time' => '19:00']]];
        $this->assertSame([], app(ScheduleGuardService::class)->validateRecurringCourse($proposal));
    }

    public function test_a_substituted_away_lesson_frees_the_contract_teacher_but_busies_the_substitute(): void
    {
        $owner = $this->teacher();
        $substitute = $this->teacher('cross-campus-substitute@example.com');
        $date = Carbon::today()->addDays(7)->toDateString();
        $course = $this->course($owner, 2, '甲');
        $this->lesson($course, $date, '17:00', '19:00');
        $row = ['student_id' => $course->StudentID, 'student_course_id' => $course->ID, 'teacher_id' => $owner, 'branch_id' => 2,
            'schedule_date' => $date, 'day_of_week' => Carbon::parse($date)->dayOfWeekIso, 'subject' => 'synthetic',
            'start_time' => '17:00', 'end_time' => '19:00', 'duration_hours' => 2, 'class_type' => 'one_on_one',
            'status' => 'scheduled', 'type' => 'normal', 'deduction' => 0];
        // A leftover contract-teacher projection stays next to the substitute row.
        $anchor = DB::table('schedules')->insertGetId($row);
        DB::table('schedules')->insert(array_replace($row, ['teacher_id' => $substitute, 'original_schedule_id' => $anchor]));
        $guard = app(ScheduleGuardService::class);
        $payload = fn (int $teacher) => ['teacher_id' => $teacher, 'branch_id' => 1, 'class_type' => 'one_on_one',
            'schedule_date' => $date, 'start_time' => '18:00', 'end_time' => '20:00'];

        $this->assertSame([], $guard->validateScheduleOccurrence($payload($owner)));
        $this->assertSame(['cross_campus'], array_column($guard->validateScheduleOccurrence($payload($substitute)), 'type'));
    }

    public function test_a_weekly_slot_is_blocked_by_a_one_off_lesson_at_another_campus(): void
    {
        $teacher = $this->teacher();
        $date = Carbon::today()->addDays(9)->toDateString();
        $this->lesson($this->course($teacher, 2, '補課生'), $date, '10:00', '12:00'); // no weekly template at campus 2
        $payload = fn (string $start) => ['teacher_id' => $teacher, 'class_type' => 'one_on_one', 'branch_id' => 1,
            'start_date' => Carbon::today()->toDateString(),
            'slots' => [['day_of_week' => Carbon::parse($date)->dayOfWeekIso, 'start_time' => $start, 'end_time' => Carbon::parse($start)->addHours(2)->format('H:i')]]];
        $guard = app(ScheduleGuardService::class);

        $conflicts = $guard->validateRecurringCourse($payload('11:00'));
        $this->assertSame(['cross_campus'], array_column($conflicts, 'type'));
        $this->assertSame($date, $conflicts[0]['schedule_date']);
        $this->assertSame([], $guard->validateRecurringCourse($payload('12:00')));
    }

    public function test_a_substitute_booking_at_an_unbound_campus_still_counts(): void
    {
        $owner = $this->teacher();
        $substitute = User::create(['LoginName' => 'unbound-sub@example.com', 'Name' => '代課', 'PSW' => 'secret',
            'type' => 'T', 'phone' => '0922000001', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $substitute->id, 'Admin' => 0, 'Approved' => 1]); // bound to campus 1 only
        $date = Carbon::today()->addDays(7)->toDateString();
        $course = $this->course($owner, 2, '甲');
        $row = ['student_id' => $course->StudentID, 'student_course_id' => $course->ID, 'teacher_id' => $owner, 'branch_id' => 2,
            'schedule_date' => $date, 'day_of_week' => Carbon::parse($date)->dayOfWeekIso, 'subject' => 'synthetic',
            'start_time' => '17:00', 'end_time' => '19:00', 'duration_hours' => 2, 'class_type' => 'one_on_one',
            'status' => 'scheduled', 'type' => 'normal', 'deduction' => 0];
        $anchor = DB::table('schedules')->insertGetId($row);
        DB::table('schedules')->insert(array_replace($row, ['teacher_id' => $substitute->id, 'original_schedule_id' => $anchor]));

        $conflicts = app(ScheduleGuardService::class)->validateScheduleOccurrence(['teacher_id' => $substitute->id, 'branch_id' => 1,
            'class_type' => 'one_on_one', 'schedule_date' => $date, 'start_time' => '18:00', 'end_time' => '20:00']);
        $this->assertSame([['cross_campus', 2]], array_map(fn ($c) => [$c['type'], $c['campus_id']], $conflicts));
    }

    /** #5855: campuses paired in perfflags.clash_exempt_campus_pairs are one place: checked together, never as "another campus". */
    public function test_paired_campuses_are_checked_as_one_place(): void
    {
        $teacher = $this->teacher();
        $date = Carbon::today()->addDays(7)->toDateString();
        $this->lesson($this->course($teacher, 2, '甲'), $date, '18:00', '20:00');
        $mine = $this->course($teacher, 1, '乙');
        // The same student: a trial at campus 1 and a lesson taught at campus 2.
        $away = $this->course($teacher, 1, '丙', 'one_on_one', ['teaching_campus_id' => 2]);
        $this->lesson($away, $date, '18:00', '20:00');
        $trial = $this->course($teacher, 1, '丙試聽', 'trial', ['StudentID' => (int) $away->StudentID]);
        $students = app(\App\Services\ClassSessionMaterializationService::class);
        $check = function () use ($mine, $trial, $date, $students): array {
            $this->app->forgetInstance(ScheduleGuardService::class);

            return [
                array_values(array_unique(array_column(app(ScheduleGuardService::class)->validateCourseOccurrence($mine, 1, $date, '19:00', '21:00'), 'type'))),
                $students->findStudentSlotConflict($trial, $date, '19:00', '21:00', outsideCampus: 1) !== null,
                $students->findStudentSlotConflict($trial, $date, '19:00', '21:00') !== null,
            ];
        };

        config(['perfflags.clash_exempt_campus_pairs' => '1-9, junk']);
        $this->assertSame([['cross_campus'], true, true], $check());

        // One place: the teacher's 1-on-1 at the other campus is an ordinary clash, no longer "another campus".
        config(['perfflags.clash_exempt_campus_pairs' => '2-1']);
        [$types, $studentFar, $studentPooled] = $check();
        $this->assertNotSame([], $types);
        $this->assertNotContains('cross_campus', $types);
        $this->assertSame([false, false], [$studentFar, $studentPooled]);
    }

    /** #5855 decision 2: a 1-on-3 slot is filled by students of both campuses together. */
    public function test_one_on_three_capacity_is_pooled_across_paired_campuses(): void
    {
        config(['perfflags.clash_exempt_campus_pairs' => '1-2']);
        $teacher = $this->teacher();
        $date = Carbon::today()->addDays(7)->toDateString();
        foreach (['甲', '乙'] as $name) {
            $this->lesson($this->course($teacher, 2, $name, 'one_on_three'), $date, '18:00', '20:00');
        }
        $mine = $this->course($teacher, 1, '丙', 'one_on_three');
        $guard = function (): ScheduleGuardService {
            $this->app->forgetInstance(ScheduleGuardService::class);

            return app(ScheduleGuardService::class);
        };

        $this->assertSame([], $guard()->validateCourseOccurrence($mine, 1, $date, '18:00', '20:00'), 'third seat is free');

        $this->lesson($this->course($teacher, 2, '丁', 'one_on_three'), $date, '18:00', '20:00');
        $types = array_column($guard()->validateCourseOccurrence($mine, 1, $date, '18:00', '20:00'), 'type');
        $this->assertNotSame([], $types, 'fourth student is refused');
        $this->assertNotContains('cross_campus', $types);
    }

    private function teacher(string $login = 'cross-campus-teacher@example.com'): int
    {
        $teacher = User::create([
            'LoginName' => $login, 'Name' => '老師測試', 'PSW' => 'secret',
            'type' => 'T', 'phone' => '0922000000', 'MustChangePassword' => false,
        ]);
        foreach ([1, 2] as $campus) {
            UserCampus::create(['CampusID' => $campus, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        }

        return (int) $teacher->id;
    }

    private function course(int $teacher, int $campus, string $student, string $type = 'one_on_one', array $extra = []): StudentClass
    {
        $studentId = Student::create([
            'name' => $student, 'CampusID' => $campus, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ])->id;
        $id = DB::table('StudentClass')->insertGetId($extra + [
            'StudentID' => $studentId, 'TeacherID' => $teacher, 'ClassType' => $type,
            'GradeID' => 1, 'SubjectID' => 1, 'by1' => 1, 'Period' => 4, 'StartDate' => Carbon::today()->subWeeks(2)->toDateString(), // recent: holds its slot with no lessons yet (#5588 B3)
            'TotalHours' => 16, 'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 8,
            'UsedSessions' => 0, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);

        return StudentClass::findOrFail($id);
    }

    public function test_updating_partner_one_on_three_course_via_api_does_not_raise_false_cross_campus_conflict(): void
    {
        \App\Models\SystemSetting::set(\App\Support\TeachingCampus::SETTING_KEY, json_encode([[1, 2]]));
        $teacher = $this->teacher('t-xc-api', [1, 2]);
        $director = \App\Models\User::create([
            'LoginName' => 'dir-xc-api@example.com', 'PSW' => 'x', 'Name' => '新莊主任', 'type' => 'A',
            'phone' => '0912345679', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['UserID' => $director->id, 'CampusID' => 1, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        $c1 = $this->course($teacher, 1, 'A生', 'one_on_three', ['teaching_campus_id' => 2, 'week' => 1, 'time' => '18:00']);
        $c2 = $this->course($teacher, 1, 'B生', 'one_on_three', ['teaching_campus_id' => 2, 'week' => 1, 'time' => '18:00']);

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->putJson("/api/v1/student-classes/{$c2->ID}", [
                'days_of_week' => [1], 'start_time' => '18:00',
                'day_time_slots' => [['day' => 1, 'start_time' => '18:00']],
                'duration_hours' => 2,
            ])
            ->assertOk();
        $this->assertSame(2, $c1->fresh()->teachingCampusId());
    }

    public function test_rescheduling_and_substituting_partner_one_on_three_lessons_use_teaching_campus(): void
    {
        \App\Models\SystemSetting::set(\App\Support\TeachingCampus::SETTING_KEY, json_encode([[1, 2]]));
        $teacher = $this->teacher('t-xc-resched@example.com');
        $subTeacher = $this->teacher('t-xc-sub@example.com');
        $director = User::create([
            'LoginName' => 'dir-xc-resched@example.com', 'PSW' => 'x', 'Name' => '新莊調課主任', 'type' => 'A',
            'phone' => '0912345680', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['UserID' => $director->id, 'CampusID' => 1, 'Admin' => 1, 'Approved' => 1]);
        UserCampus::create(['UserID' => $director->id, 'CampusID' => 2, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        $targetDate = Carbon::today()->addDays(7)->toDateString();
        $oldDate = Carbon::today()->addDays(8)->toDateString();

        // Both courses are billed at campus 1 and taught at campus 2 (one_on_three).
        $c1 = $this->course($teacher, 1, '同校生A', 'one_on_three', ['teaching_campus_id' => 2]);
        $c2 = $this->course($teacher, 1, '同校生B', 'one_on_three', ['teaching_campus_id' => 2]);
        $this->lesson($c1, $targetDate, '18:00', '20:00');
        $this->lesson($c2, $oldDate, '14:00', '16:00');

        // 1) Rescheduling c2 into c1's slot at teaching campus 2 must succeed (not false cross_campus 409).
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/v1/learning-records/reschedule-session', [
                'student_class_id' => (int) $c2->ID,
                'ensure_schedule_exception' => true,
                'old_date' => $oldDate,
                'old_start_time' => '14:00:00',
                'new_date' => $targetDate,
                'start_time' => '18:00:00',
                'end_time' => '20:00:00',
            ])
            ->assertOk();

        // 2) OccurrenceAssignmentService::futureConflicts() and substitute API for a partner one_on_three
        //    must check occupancy at teaching campus 2 (where subTeacher already has a one_on_three at campus 2).
        $cSubExisting = $this->course($subTeacher, 1, '代課同校生', 'one_on_three', ['teaching_campus_id' => 2]);
        $this->lesson($cSubExisting, $targetDate, '18:00', '20:00');
        $c2Session = ClassSession::where('StudentClassID', $c2->ID)->firstOrFail();

        $this->assertSame([], \App\Services\OccurrenceAssignmentService::futureConflicts($c2Session, $subTeacher));

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson("/api/v1/class-sessions/{$c2Session->id}/substitute", [
                'substitute_teacher_id' => $subTeacher,
                'reason' => '跨校合作分校代課測試',
            ])
            ->assertOk();

        // Substitution schedule rows keep billing campus 1 as branch_id (preserving ScheduleController authz),
        // while occupancy classifies them by teaching_campus_id 2 so assigning a second partner student
        // to subTeacher in the same one_on_three slot succeeds without a false cross_campus conflict.
        $this->assertSame(1, (int) DB::table('schedules')->where('student_course_id', $c2->ID)->where('status', 'scheduled')->orderByDesc('id')->value('branch_id'));
        $c3 = $this->course($teacher, 1, '同校生C', 'one_on_three', ['teaching_campus_id' => 2]);
        $this->lesson($c3, $targetDate, '18:00', '20:00');
        $c3Session = ClassSession::where('StudentClassID', $c3->ID)->firstOrFail();
        $this->assertSame([], \App\Services\OccurrenceAssignmentService::futureConflicts($c3Session, $subTeacher));
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson("/api/v1/class-sessions/{$c3Session->id}/substitute", [
                'substitute_teacher_id' => $subTeacher,
                'reason' => '第二位跨校學生同槽代課',
            ])
            ->assertOk();

        // 3) Teacher-only update on a partner one_on_three course must pass teaching campus (2), not billing campus (1),
        //    so switching to a teacher already teaching another campus-2 student in the same slot succeeds.
        $targetTeacher = $this->teacher('teacher-only-upd@example.com');
        $otherC2 = $this->course($targetTeacher, 2, '中平原生生', 'one_on_three');
        $this->lesson($otherC2, $targetDate, '14:00', '16:00');
        $partnerCourse = $this->course($teacher, 1, '跨校轉師生', 'one_on_three', ['teaching_campus_id' => 2]);
        $this->lesson($partnerCourse, $targetDate, '14:00', '16:00');
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->putJson("/api/v1/student-classes/{$partnerCourse->ID}", [
                'teacher_id' => $targetTeacher,
            ])
            ->assertOk();
        $this->assertSame($targetTeacher, (int) $partnerCourse->fresh()->TeacherID);

        // 4) Removing the campus partnership later must NOT hide existing schedule-only occupancy at teaching campus 2.
        \App\Models\SystemSetting::set(\App\Support\TeachingCampus::SETTING_KEY, json_encode([]));
        $schedOnlyCourse = $this->course($targetTeacher, 1, '舊合作排程生', 'one_on_one', ['teaching_campus_id' => 2]);
        DB::table('schedules')->insert([
            'branch_id' => 1, 'student_id' => $schedOnlyCourse->StudentID, 'teacher_id' => $targetTeacher,
            'student_course_id' => $schedOnlyCourse->ID, 'schedule_date' => $targetDate,
            'day_of_week' => Carbon::parse($targetDate)->dayOfWeekIso,
            'start_time' => '10:00:00', 'end_time' => '12:00:00', 'status' => 'scheduled',
            'type' => 'extra', 'class_type' => 'one_on_one', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $conflictsAfterUnpair = app(ScheduleGuardService::class)->validateScheduleOccurrence([
            'teacher_id' => $targetTeacher, 'branch_id' => 2, 'schedule_date' => $targetDate,
            'start_time' => '10:00', 'end_time' => '12:00', 'class_type' => 'one_on_one',
        ]);
        $this->assertNotEmpty($conflictsAfterUnpair, 'Existing teaching_campus_id schedule occupancy must remain enforced even after partnership is removed');

        // 5) Clearing teaching_campus_id (back to billing campus 1) — both alone AND together with weekly slot —
        //    must validate against the requested campus (1), catching a cross-campus conflict with campus-2 lesson.
        \App\Models\SystemSetting::set(\App\Support\TeachingCampus::SETTING_KEY, json_encode([[1, 2]]));
        $moveTeacher = $this->teacher('move-back@example.com');
        $stayAt2 = $this->course($moveTeacher, 1, '留中平秘密生', 'one_on_three', ['teaching_campus_id' => 2, 'week' => 3, 'time' => '18:00']);
        $moveBack = $this->course($moveTeacher, 1, '回新莊生', 'one_on_three', ['teaching_campus_id' => 2, 'week' => 3, 'time' => '18:00']);
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->putJson("/api/v1/student-classes/{$moveBack->ID}", [
                'teaching_campus_id' => null,
            ])
            ->assertStatus(409);
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->putJson("/api/v1/student-classes/{$moveBack->ID}", [
                'teaching_campus_id' => null,
                'days_of_week' => [3], 'start_time' => '18:00',
                'day_time_slots' => [['day' => 3, 'start_time' => '18:00']],
                'duration_hours' => 2,
            ])
            ->assertStatus(409);

        // 6) Campus-2-only director hitting a capacity conflict involving campus-1 partner students taught at campus 2
        //    must have campus-1 student/course identifiers redacted in the 409 overlap payload.
        $dir2 = User::create([
            'LoginName' => 'dir2-redact@example.com', 'PSW' => 'x', 'Name' => '中平獨管主任', 'type' => 'A',
            'phone' => '0912345689', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['UserID' => $dir2->id, 'CampusID' => 2, 'Admin' => 1, 'Approved' => 1]);
        $token2 = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $dir2->id, 'token' => $token2, 'expires_at' => now()->addDay()]);
        $capTeacher = $this->teacher('cap-redact@example.com');
        $partnerSecret = $this->course($capTeacher, 1, '新莊機密學生', 'one_on_one', ['teaching_campus_id' => 2, 'week' => 4, 'time' => '18:00']);
        $localC2 = $this->course($capTeacher, 2, '中平本生', 'one_on_one', ['week' => 5, 'time' => '18:00']);
        $conflictRes = $this->withHeaders(['Authorization' => 'Bearer ' . $token2])
            ->putJson("/api/v1/student-classes/{$localC2->ID}", [
                'days_of_week' => [4], 'start_time' => '18:00',
                'day_time_slots' => [['day' => 4, 'start_time' => '18:00']],
                'duration_hours' => 2,
            ])
            ->assertStatus(409);
        $rawBody = $conflictRes->getContent();
        $this->assertStringNotContainsString('新莊機密學生', $rawBody);
        $overlap = $conflictRes->json('conflicts.0.overlap_details.0');
        $this->assertSame('合作分校學生', $overlap['student_name'] ?? null);
        $this->assertSame(0, $overlap['student_id'] ?? null);
        $this->assertSame(0, $overlap['course_id'] ?? null);
        $this->assertNotSame($partnerSecret->ID, $overlap['course_id'] ?? null);

        // 7) Manual-occurrence course (no weekly template, future ClassSession) changing TeacherID + teaching_campus_id
        //    must still run concrete-occurrence conflict validation and return 409 when new teacher is busy at target campus.
        $manualNewTeacher = $this->teacher('manual-xc-teacher@example.com');
        $blockingC2 = $this->course($manualNewTeacher, 2, '中平佔位生', 'one_on_one');
        $this->lesson($blockingC2, $targetDate, '16:00', '18:00');
        $manualCourse = $this->course($teacher, 1, '手動堂次生', 'one_on_one');
        $this->lesson($manualCourse, $targetDate, '16:00', '18:00');
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->putJson("/api/v1/student-classes/{$manualCourse->ID}", [
                'teacher_id' => $manualNewTeacher,
                'teaching_campus_id' => 2,
            ])
            ->assertStatus(409);

        // 8) ExceptionWorkflow generate-candidates:
        //    (a) Campus-2-only director generating candidates for a local one_on_three course sees the partner-occupied
        //        slot as available-with-warning, with the campus-1 partner student's name redacted to '合作分校學生'.
        //    (b) Partner-taught one_on_three workflow (billed at 1, taught at 2) evaluates occupancy at campus 2
        //        so a slot shared with another campus-2 partner student is offered rather than discarded as cross-campus.
        $candTeacher = $this->teacher('cand-xc-teacher@example.com');
        $candDate = Carbon::today()->addDays(10)->toDateString();
        $partnerPeer = $this->course($candTeacher, 1, '新莊機密補課生', 'one_on_three', ['teaching_campus_id' => 2]);
        $this->lesson($partnerPeer, $candDate, '09:00', '11:00');

        $localC2Makeup = $this->course($candTeacher, 2, '中平補課生', 'one_on_three');
        $missedC2 = ClassSession::create([
            'StudentClassID' => $localC2Makeup->ID, 'SessionDate' => Carbon::today()->addDays(9)->toDateString(),
            'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => 'leave',
        ]);
        $wfLocal = \App\Models\ExceptionWorkflow::create([
            'source_key' => "test:local:{$missedC2->id}", 'campus_id' => 2,
            'student_id' => $localC2Makeup->StudentID, 'student_class_id' => $localC2Makeup->ID,
            'class_session_id' => $missedC2->id, 'type' => 'student_leave', 'status' => 'open',
        ]);
        $genRes = $this->withHeaders(['Authorization' => 'Bearer ' . $token2])
            ->postJson("/api/v1/exception-workflows/{$wfLocal->id}/generate-candidates", [
                'start_date' => $candDate, 'end_date' => $candDate, 'limit' => 20,
            ])
            ->assertOk();
        $this->assertStringNotContainsString('新莊機密補課生', $genRes->getContent());
        $slot09 = collect($genRes->json('data.candidates') ?? [])->firstWhere('start_time', '09:00');
        $this->assertNotNull($slot09);
        $this->assertStringContainsString('合作分校學生', implode(' ', $slot09['reasons'] ?? []));

        $partnerMakeup = $this->course($candTeacher, 1, '新莊跨校補課生', 'one_on_three', ['teaching_campus_id' => 2]);
        $missedPartner = ClassSession::create([
            'StudentClassID' => $partnerMakeup->ID, 'SessionDate' => Carbon::today()->addDays(9)->toDateString(),
            'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => 'leave',
        ]);
        $wfPartner = \App\Models\ExceptionWorkflow::create([
            'source_key' => "test:partner:{$missedPartner->id}", 'campus_id' => 1,
            'student_id' => $partnerMakeup->StudentID, 'student_class_id' => $partnerMakeup->ID,
            'class_session_id' => $missedPartner->id, 'type' => 'student_leave', 'status' => 'open',
        ]);
        $partnerGen = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson("/api/v1/exception-workflows/{$wfPartner->id}/generate-candidates", [
                'start_date' => $candDate, 'end_date' => $candDate, 'limit' => 20,
            ])
            ->assertOk();
        $partnerSlot09 = collect($partnerGen->json('data.candidates') ?? [])->firstWhere('start_time', '09:00');
        $this->assertNotNull($partnerSlot09, 'Partner-taught one_on_three makeup must offer shared slot at teaching campus 2');

        // 9) Combined teacher + weekly time change (18:00 -> 20:00) where the new teacher is busy ONLY at 18:00
        //    must validate the remapped 20:00 slot instead of falsely failing on the old 18:00 session time.
        $remapTeacher = $this->teacher('remap-teacher@example.com');
        $remapBusy = $this->course($remapTeacher, 1, '舊時段生', 'one_on_one');
        $remapDate = Carbon::today()->addDays(12);
        $this->lesson($remapBusy, $remapDate->toDateString(), '18:00', '20:00');
        $movingCourse = $this->course($teacher, 1, '改師改時生', 'one_on_one', ['week' => $remapDate->dayOfWeekIso, 'time' => '18:00']);
        $this->lesson($movingCourse, $remapDate->toDateString(), '18:00', '20:00');
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->putJson("/api/v1/student-classes/{$movingCourse->ID}", [
                'teacher_id' => $remapTeacher,
                'days_of_week' => [$remapDate->dayOfWeekIso],
                'start_time' => '20:00',
                'day_time_slots' => [['day' => $remapDate->dayOfWeekIso, 'start_time' => '20:00']],
                'duration_hours' => 2,
            ])
            ->assertOk();

        // 10) Shared-package student with sibling courses at different teaching campuses (campus 1 vs campus 2)
        //     must NOT be offered an overlapping cross-campus makeup candidate slot that confirm would reject.
        $pkgTeacherA = $this->teacher('pkg-ta@example.com');
        $pkgTeacherB = $this->teacher('pkg-tb@example.com');
        $pkgStudent = Student::create([
            'name' => '共享方案跨校生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $pkgId = (int) \App\Models\CoursePackage::create([
            'student_id' => $pkgStudent->id, 'campus_id' => 1, 'name' => '雙科共享',
            'billing_mode' => 'count', 'total_sessions' => 8, 'remaining_sessions' => 8,
            'rate' => 500, 'rate_unit' => 'session', 'paid' => false, 'enabled' => true,
        ])->id;
        $pkgCourseHome = StudentClass::create([
            'StudentID' => $pkgStudent->id, 'TeacherID' => $pkgTeacherA, 'ClassType' => 'one_on_one',
            'GradeID' => 1, 'SubjectID' => 1, 'by1' => 1, 'Period' => 4, 'StartDate' => Carbon::today()->subMonth()->toDateString(),
            'TotalHours' => 16, 'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 8,
            'UsedSessions' => 0, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count', 'PackageID' => $pkgId,
        ]);
        $pkgCoursePartner = StudentClass::create([
            'StudentID' => $pkgStudent->id, 'TeacherID' => $pkgTeacherB, 'ClassType' => 'one_on_one',
            'GradeID' => 1, 'SubjectID' => 2, 'by1' => 1, 'Period' => 4, 'StartDate' => Carbon::today()->subMonth()->toDateString(),
            'TotalHours' => 16, 'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 8,
            'UsedSessions' => 0, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count', 'PackageID' => $pkgId,
        ]);
        $pkgCoursePartner->forceFill(['teaching_campus_id' => 2])->save();
        $this->lesson($pkgCoursePartner, $candDate, '09:00', '11:00');
        $missedPkg = ClassSession::create([
            'StudentClassID' => $pkgCourseHome->ID, 'SessionDate' => Carbon::today()->addDays(9)->toDateString(),
            'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => 'leave',
        ]);
        $wfPkg = \App\Models\ExceptionWorkflow::create([
            'source_key' => "test:pkg:{$missedPkg->id}", 'campus_id' => 1,
            'student_id' => $pkgStudent->id, 'student_class_id' => $pkgCourseHome->ID,
            'class_session_id' => $missedPkg->id, 'type' => 'student_leave', 'status' => 'open',
        ]);
        $pkgGen = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson("/api/v1/exception-workflows/{$wfPkg->id}/generate-candidates", [
                'start_date' => $candDate, 'end_date' => $candDate, 'limit' => 20,
            ])
            ->assertOk();
        $this->assertNull(
            collect($pkgGen->json('data.candidates') ?? [])->firstWhere('start_time', '09:00'),
            'Cross-campus sibling package lesson at 09:00 must be excluded from makeup candidates'
        );

        // 11) Weekly course with a retained exception ClassSession on another day: changing teacher_id + teaching_campus_id
        //     must still validate that retained exception against the new teacher at the requested teaching campus (409).
        $excTeacher = $this->teacher('exc-retained@example.com');
        $excDay = Carbon::today()->next('Tuesday')->addWeek()->toDateString();
        $excBlocker = $this->course($excTeacher, 2, '中平週二生', 'one_on_one');
        $this->lesson($excBlocker, $excDay, '15:00', '17:00');
        $weeklyWithExc = $this->course($teacher, 1, '週一含例外生', 'one_on_one', ['week' => 1, 'time' => '18:00']);
        ClassSession::create([
            'StudentClassID' => $weeklyWithExc->ID, 'SessionDate' => $excDay,
            'StartTime' => '15:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled', 'IsContractException' => 1,
        ]);
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->putJson("/api/v1/student-classes/{$weeklyWithExc->ID}", [
                'teacher_id' => $excTeacher,
                'teaching_campus_id' => 2,
            ])
            ->assertStatus(409);
    }

    private function lesson(StudentClass $course, string $date, string $start, string $end, string $status = 'scheduled'): void
    {
        ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => $date,
            'StartTime' => $start . ':00', 'EndTime' => $end . ':00', 'Status' => $status,
        ]);
    }
}
