<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\StudentClass;
use Database\Factories\UserCampusFactory;
use App\Services\ScheduleGuardService;
use App\Services\SeasonPlan\SeasonPlanSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\AssertsQueryBudget;
use Tests\Concerns\BuildsSeasonPlan;
use Tests\TestCase;

/** 寒假加課: who is suggested, why, on which dates. Every slot is checked again with the guard the booking screens use. */
final class SeasonPlanTest extends TestCase
{
    use AssertsQueryBudget;
    use BuildsSeasonPlan;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootSeasonPlan();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_the_campus_director_and_head_office_may_read_it(): void
    {
        $other = $this->makeCampus();
        $unapproved = $this->makeStaff('D', null);
        UserCampusFactory::new()->create(['UserID' => $unapproved->id, 'CampusID' => $this->campus, 'Admin' => 1, 'Approved' => 0]);

        $this->plan()->assertOk()->assertJsonPath('enabled', true);
        $this->plan($this->makeStaff('S', null))->assertOk();
        $this->plan($this->makeStaff('D', $other))->assertForbidden();
        $this->plan($this->teacher)->assertForbidden();
        $this->plan($this->makeStaff('D', null))->assertForbidden();
        $this->plan($unapproved)->assertForbidden();
        $this->plan($this->director, 0)->assertUnprocessable();
    }

    public function test_a_campus_that_is_not_switched_on_gets_an_empty_plan(): void
    {
        $this->makeStuckCourse();
        foreach (['', '0', (string) ($this->campus + 1)] as $list) {
            config(['season_plan.campus_ids' => $list]);
            $this->plan()->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('items', [])->assertJsonPath('counts.students', 0)
                ->assertJsonPath('season.key', 'winter-2027')->assertJsonPath('season.starts_on', '2027-01-21');
        }
        config(['season_plan.campus_ids' => '*']);
        $this->plan()->assertOk()->assertJsonPath('enabled', true)->assertJsonCount(1, 'items');
    }

    public function test_each_kind_of_reason_points_at_a_real_record(): void
    {
        $stuck = $this->makeStuckCourse();
        $overdue = $this->makeCourse($this->makeStudent());
        $this->makeUnit($overdue, '二次函數', '2026-12-15', ['note' => '內部備註不可外流']);
        $this->makeUnit($overdue, '已上完單元', '2026-12-10', ['completed_at' => '2026-12-09 20:00:00']);
        $this->makeUnit($overdue, '還沒到期單元', '2027-01-20');
        $score = $this->makeCourse($this->makeStudent());
        $this->makeScore($score, '第一次段考', '2026-10-15', 82);
        $this->makeScore($score, '第二次段考', '2026-12-01', 65);
        $steady = $this->makeCourse($this->makeStudent());
        $this->makeScore($steady, '第一次段考', '2026-10-16', 82);
        $this->makeScore($steady, '第二次段考', '2026-12-02', 80);
        $unsure = $this->makeCourse($this->makeStudent());
        $this->makeScore($unsure, '第一次段考', '2026-10-17', 82);
        $this->makeScore($unsure, '第二次段考', '2026-12-03', 40, ['needs_check' => true]);
        $exam = $this->makeCourse($this->makeStudent(9), ['TeacherID' => $this->makeStaff('T', $this->campus)->id]);
        $nothing = $this->makeCourse($this->makeStudent());

        $body = $this->plan()->assertOk()->json();
        $items = array_column($body['items'], null, 'course_id');
        $reasons = fn (StudentClass $c) => array_map(fn ($r) => [$r['kind'], $r['on']], $items[$c->ID]['reasons'] ?? []);

        $this->assertSame([['stuck', '2026-12-22']], $reasons($stuck));
        $this->assertStringContainsString('通分時分母直接相加', $items[$stuck->ID]['reasons'][0]['text']);
        $this->assertSame([['overdue', '2026-12-15']], $reasons($overdue));
        $this->assertStringContainsString('二次函數', $items[$overdue->ID]['reasons'][0]['text']);
        $this->assertSame([['score', '2026-12-01']], $reasons($score));
        $this->assertStringContainsString('82', $items[$score->ID]['reasons'][0]['text']);
        $this->assertStringContainsString('65', $items[$score->ID]['reasons'][0]['text']);
        $this->assertSame([['exam', null]], $reasons($exam));
        $this->assertSame('國三', $items[$exam->ID]['grade_label']);
        foreach ([$steady, $unsure, $nothing] as $course) {
            $this->assertArrayNotHasKey($course->ID, $items);
        }
        $this->assertSame(7, $body['counts']['students']);
        $this->assertSame(3, $body['counts']['no_reason']);
        $this->assertSame(4, $body['counts']['suggested']);
    }

    public function test_a_stuck_point_the_student_has_since_solved_is_not_a_reason(): void
    {
        // Checked and solved.
        $solved = $this->makeCourse($this->makeStudent());
        $first = $this->makeRecord($solved, '2026-12-08', ['StuckPoints' => '移項忘記變號']);
        $second = $this->makeRecord($solved, '2026-12-15', ['CheckResult' => 'not_yet', 'CheckOfRecordID' => $first]);
        $this->makeRecord($solved, '2026-12-22', ['CheckResult' => 'independent', 'CheckOfRecordID' => $second]);
        // Checked, still needs help.
        $open = $this->makeCourse($this->makeStudent());
        $record = $this->makeRecord($open, '2026-12-08', ['StuckPoints' => '移項忘記變號']);
        $this->makeRecord($open, '2026-12-15', ['CheckResult' => 'hinted', 'CheckOfRecordID' => $record]);
        // An old check without a link, "nothing" typed in the box, a voided record.
        $legacy = $this->makeCourse($this->makeStudent());
        $this->makeRecord($legacy, '2026-12-08', ['StuckPoints' => '移項忘記變號']);
        $this->makeRecord($legacy, '2026-12-15', ['CheckResult' => 'independent', 'StuckPoints' => '沒有特別卡住。']);
        $voided = $this->makeCourse($this->makeStudent());
        $this->makeRecord($voided, '2026-12-08', ['StuckPoints' => '移項忘記變號', 'VoidedAt' => '2026-12-09 10:00:00']);

        $this->assertSame([$open->ID], array_column($this->plan()->assertOk()->json('items'), 'course_id'));
    }

    public function test_a_renewed_contract_keeps_the_records_of_the_old_one_and_a_dormant_student_is_left_out(): void
    {
        $student = $this->makeStudent();
        $old = $this->makeCourse($student);
        $this->makeRecord($old, '2026-12-22', ['StuckPoints' => '通分時分母直接相加']);
        DB::table('StudentClass')->where('ID', $old->ID)->update(['Stop' => 1, 'closed_reason' => 'completed']);
        $new = $this->makeCourse($student, [], '數學', false);

        $dormant = $this->makeCourse($this->makeStudent(9), [], '數學', false); // prepaid, no lesson for months
        $this->makeRecord($dormant, '2026-11-10', ['StuckPoints' => '通分時分母直接相加']);
        $left = $this->makeStuckCourse();
        DB::table('Student')->where('id', $left->StudentID)->update(['enable' => 0]);

        $body = $this->plan()->assertOk()->json();
        $this->assertSame([$new->ID], array_column($body['items'], 'course_id'));
        $this->assertSame(1, $body['counts']['students']);
    }

    public function test_the_same_students_are_always_held_back_and_only_counted(): void
    {
        $courses = [];
        for ($i = 0; $i < 12; $i++) {
            $courses[] = $this->makeStuckCourse(7, ['TeacherID' => $this->makeStaff('T', $this->campus)->id]);
        }
        config(['season_plan.holdout_percent' => 50]);
        $held = array_values(array_filter($courses, fn ($c) => SeasonPlanSettings::heldBack((int) $c->StudentID)));

        $body = $this->plan()->assertOk()->json();
        $this->assertSame($body, $this->plan()->json());
        $this->assertSame(count($held), $body['counts']['held_back']);
        $this->assertSame(12 - count($held), $body['counts']['suggested']);
        $this->assertSame([], array_intersect(array_column($body['items'], 'student_id'), array_map(fn ($c) => $c->StudentID, $held)));
        foreach ($held as $course) {
            $this->assertStringNotContainsString((string) DB::table('Student')->where('id', $course->StudentID)->value('name'), json_encode($body, JSON_UNESCAPED_UNICODE));
        }

        // The same draw as int(sha256("winter-2027:<id>"), 16) % 100 in Python: a list made there must hold back the same students.
        $draw = [900001 => 5, 900002 => 67, 900003 => 2, 900004 => 35, 900005 => 76, 900006 => 97, 900007 => 16];
        foreach ($draw as $id => $number) {
            config(['season_plan.holdout_percent' => $number]);
            $this->assertFalse(SeasonPlanSettings::heldBack($id));
            config(['season_plan.holdout_percent' => $number + 1]);
            $this->assertTrue(SeasonPlanSettings::heldBack($id));
        }
        config(['season_plan.holdout_percent' => 50]);
        $share = count(array_filter(range(1, 5000), fn ($id) => SeasonPlanSettings::heldBack($id))) / 50;
        $this->assertEqualsWithDelta(50, $share, 3);
        config(['season_plan.holdout_percent' => 0]);
        $this->assertFalse(SeasonPlanSettings::heldBack(1));
    }

    public function test_a_regular_lesson_on_a_closed_day_is_a_reason_unless_it_was_already_moved(): void
    {
        $weekly = $this->makeCourse($this->makeStudent(), ['week' => 5, 'time' => '18:00:00', 'week1' => 2, 'time1' => '18:00:00']);
        $onLeave = $this->makeCourse($this->makeStudent());
        $this->makeLesson($onLeave, '2027-02-06', '10:00', '11:30', 'leave');
        $moved = $this->makeCourse($this->makeStudent(), ['week' => 5, 'time' => '18:00:00']);
        DB::table('ClassSession')->where('id', $this->makeLesson($moved, '2027-01-30', '10:00', '11:30'))->update(['OriginalSessionDate' => '2027-02-05', 'OriginalStartTimeHM' => '18:00']);
        $openDay = $this->makeCourse($this->makeStudent());
        $this->makeLesson($openDay, '2027-02-03', '18:00', '19:30');
        $cancelled = $this->makeCourse($this->makeStudent());
        $this->makeLesson($cancelled, '2027-02-05', '18:00', '19:30', 'cancelled');

        $body = $this->plan()->assertOk()->json();
        $items = array_column($body['items'], null, 'course_id');
        $this->assertEqualsCanonicalizing([$weekly->ID, $onLeave->ID], array_keys($items));
        $this->assertSame([['kind' => 'closure', 'text' => '2/5（五）、2/9（二）固定的課遇到過年停課', 'on' => '2027-02-05']], $items[$weekly->ID]['reasons']);
        $this->assertSame('2/6（六）固定的課遇到過年停課', $items[$onLeave->ID]['reasons'][0]['text']);
        $this->assertStringContainsString('2/6（六）遇到過年停課', $items[$onLeave->ID]['message']);
        $this->assertSame(3, $body['counts']['no_reason']);
    }

    public function test_a_slot_is_as_long_as_the_lesson_that_booking_would_make(): void
    {
        // Usually 90 minutes on the calendar, but the contract says 120, and 60 on Tuesdays.
        $course = $this->makeStuckCourse(7, ['SessionDuration' => 120, 'week1' => 2, 'time1' => '18:00:00', 'duration1' => 60]);
        $item = $this->plan()->assertOk()->json('items.0');
        $this->assertNotSame([], $item['slots']);
        $booking = app(\App\Services\ManualSessionBookingService::class);
        foreach ($item['slots'] as $slot) {
            $minutes = (strtotime($slot['end_time']) - strtotime($slot['start_time'])) / 60;
            $this->assertSame(Carbon::parse($slot['date'])->dayOfWeekIso === 2 ? 60 : 120, $minutes);
            $check = $booking->check($course, $slot['date'], $slot['start_time'], $this->campus);
            $this->assertSame($slot['end_time'], $check['end_time']);
        }
    }

    public function test_exam_grades_come_first_then_records_then_fewer_lessons_and_a_closed_day_alone_comes_last(): void
    {
        $own = fn (array $with = []) => $with + ['TeacherID' => $this->makeStaff('T', $this->campus)->id];
        $closure = $this->makeCourse($this->makeStudent(), $own(['week' => 5, 'time' => '18:00:00']));
        $alsoMany = $this->makeStuckCourse(7, $own());
        $this->makeLesson($alsoMany, '2026-11-20', '18:00', '19:30', 'attended'); // inside eight weeks, outside the active days
        $many = $this->makeStuckCourse(7, $own());
        $this->makeLesson($many, '2026-11-20', '18:00', '19:30', 'attended');
        $few = $this->makeStuckCourse(8, $own());
        $fewButMoreReasons = $this->makeStuckCourse(8, $own());
        $this->makeUnit($fewButMoreReasons, '二次函數', '2026-12-15');
        $ninth = $this->makeStuckCourse(9, $own());
        $twelfth = $this->makeCourse($this->makeStudent(12), $own(['week' => 5, 'time' => '18:00:00']));

        $body = $this->plan()->assertOk()->json();
        $this->assertSame([$twelfth->ID, $ninth->ID, $fewButMoreReasons->ID, $few->ID, $alsoMany->ID, $many->ID, $closure->ID], array_column($body['items'], 'course_id'));
        $this->assertSame([$closure->ID], array_column(array_filter($body['items'], fn ($i) => $i['only_closure']), 'course_id'));
        $this->assertSame([6, 1], [$body['counts']['open'], $body['counts']['closure_only']]);
    }

    public function test_a_closed_day_is_lost_once_wherever_its_lesson_went(): void
    {
        $own = fn (array $with = []) => $with + ['TeacherID' => $this->makeStaff('T', $this->campus)->id];
        $move = fn (StudentClass $c, string $from, string $to) => DB::table('ClassSession')->where('id', $this->makeLesson($c, $to, '18:00', '19:30'))->update(['OriginalSessionDate' => $from]);
        $fridays = ['week' => 5, 'time' => '18:00:00'];
        $toClosed = $this->makeCourse($this->makeStudent(), $own($fridays));
        $move($toClosed, '2027-02-05', '2027-02-06');
        $intoClosed = $this->makeCourse($this->makeStudent(), $own());
        $move($intoClosed, '2027-01-29', '2027-02-06');
        $toOpen = $this->makeCourse($this->makeStudent(), $own($fridays));
        $move($toOpen, '2027-02-05', '2027-02-12');
        // The next contract with the same weekly time is bought already: the one lesson that moved is still not lost.
        $this->makeCourse(Student::findOrFail($toOpen->StudentID), ['TeacherID' => $toOpen->TeacherID, 'StartDate' => '2027-01-15'] + $fridays, '數學', false);
        // This one starts after the closed days, so its weekly time says nothing about them.
        $later = $this->makeCourse($this->makeStudent(), $own());
        $this->makeCourse(Student::findOrFail($later->StudentID), ['TeacherID' => $later->TeacherID, 'StartDate' => '2027-02-12'] + $fridays, '數學', false);

        $items = array_column($this->plan()->assertOk()->json('items'), 'reasons', 'student_id');
        $this->assertSame([$toClosed->StudentID => ['2/5（五）固定的課遇到過年停課'], $intoClosed->StudentID => ['2/6（六）固定的課遇到過年停課']],
            array_map(fn ($r) => array_column($r, 'text'), $items));
    }

    public function test_slots_stay_inside_the_open_season_days_and_keep_the_usual_length(): void
    {
        $course = $this->makeStuckCourse(12);
        $item = $this->plan()->assertOk()->json('items.0');

        $this->assertCount(4, $item['slots']);
        $dates = array_column($item['slots'], 'date');
        $this->assertSame($dates, array_unique($dates), 'at most one added lesson a day');
        foreach ($item['slots'] as $slot) {
            $this->assertGreaterThanOrEqual('2027-01-21', $slot['date']);
            $this->assertLessThan('2027-02-04', $slot['date'], 'closed for New Year');
            $this->assertNotContains($slot['date'], ['2027-01-22', '2027-01-23', '2027-01-24'], 'the grade 12 exam days');
            $this->assertGreaterThanOrEqual('09:00', $slot['start_time']);
            $this->assertLessThanOrEqual('21:30', $slot['end_time']);
            $this->assertSame(90, (strtotime($slot['end_time']) - strtotime($slot['start_time'])) / 60);
            $this->assertFalse($slot['shared']);
        }
        $this->assertPassesTheGuard($course, $item['slots']);

        Carbon::setTestNow(Carbon::parse('2027-02-02 10:00:00', 'Asia/Taipei'));
        $this->makeLesson($course, '2027-01-26', '18:00', '19:30', 'attended');
        $this->assertSame(['2027-02-03'], array_column($this->plan()->json('items.0.slots'), 'date'), 'never today or a past day');
        Carbon::setTestNow(Carbon::parse('2027-02-03 10:00:00', 'Asia/Taipei'));
        $this->plan()->assertOk()->assertJsonPath('items', [])->assertJsonPath('counts.no_slot', 1);
    }

    public function test_a_free_seat_in_a_running_class_of_the_same_type_comes_first_and_is_never_given_twice(): void
    {
        // A one-on-three class with two students: one seat left. Two students want in.
        for ($i = 0; $i < 2; $i++) {
            $this->makeLesson($this->makeCourse($this->makeStudent(), ['ClassType' => 'one_on_three']), '2027-01-26', '18:30', '20:00');
        }
        $a = $this->makeStuckCourse(7, ['ClassType' => 'one_on_three']);
        $b = $this->makeStuckCourse(7, ['ClassType' => 'one_on_three']);
        $one = $this->makeStuckCourse();

        $items = array_column($this->plan()->assertOk()->json('items'), null, 'course_id');
        $shared = fn (StudentClass $c) => array_values(array_filter($items[$c->ID]['slots'], fn ($s) => $s['shared']));
        $this->assertSame([['date' => '2027-01-26', 'start_time' => '18:30', 'end_time' => '20:00', 'shared' => true, 'booked' => false]],
            array_merge($shared($a), $shared($b)));
        $this->assertSame([], $shared($one));
        $this->assertNoTeacherHourTwice($items);
        foreach ([$a, $b, $one] as $course) {
            $this->assertPassesTheGuard($course, $items[$course->ID]['slots']);
        }
    }

    public function test_only_the_newest_running_plan_of_the_subject_is_read_for_overdue_units(): void
    {
        $old = $this->makeStuckCourse(7, ['Stop' => 1]);
        $this->makeUnit($old, '舊計畫單元', '2026-12-01');
        $new = $this->makeCourse(Student::findOrFail($old->StudentID));
        $this->makeUnit($new, '新計畫單元', '2027-01-25'); // nothing overdue

        $item = $this->plan()->assertOk()->assertJsonCount(1, 'items')->json('items.0');
        $this->assertSame([$new->ID, ['stuck']], [$item['course_id'], array_column($item['reasons'], 'kind')]);
        $this->assertStringNotContainsString('舊計畫單元', json_encode($item, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_busy_teacher_gives_no_slot_and_other_campuses_and_weekly_lessons_count_as_busy(): void
    {
        $other = $this->makeCampus();
        // Full day at another campus on every open day but 1/26 (until 19:00) and 1/28 (all day free of real lessons).
        $busy = $this->makeCourse($this->makeStudent(7, $other), [], '數學', false);
        for ($day = Carbon::parse('2027-01-21'); $day->lt('2027-02-04'); $day->addDay()) {
            if ($day->toDateString() !== '2027-01-28') {
                $this->makeLesson($busy, $day->toDateString(), '09:00', $day->toDateString() === '2027-01-26' ? '19:00' : '21:30');
            }
        }
        // Thursdays 18:00: a weekly lesson whose January lessons are not on the calendar yet.
        $this->makeCourse($this->makeStudent(7, $other), ['week' => 4, 'time' => '18:00:00']);
        $course = $this->makeStuckCourse();

        $slots = $this->plan()->assertOk()->json('items.0.slots');
        $this->assertSame(['2027-01-26', '2027-01-28'], array_column($slots, 'date'));
        $this->assertGreaterThanOrEqual('19:00', $slots[0]['start_time']);
        $this->assertTrue($slots[1]['end_time'] <= '18:00' || $slots[1]['start_time'] >= '19:30');
        $this->assertPassesTheGuard($course, $slots);

        $this->makeLesson($busy, '2027-01-28', '09:00', '21:30');
        $this->makeLesson($busy, '2027-01-26', '19:00', '21:30');
        $body = $this->plan()->assertOk()->json();
        $this->assertSame([], $body['items']);
        $this->assertSame(1, $body['counts']['no_slot']);
    }

    public function test_the_weekly_time_stays_taken_after_the_last_live_lesson_when_later_ones_were_cancelled(): void
    {
        $busy = $this->makeCourse($this->makeStudent(), [], '英文', false);
        for ($day = Carbon::parse('2027-01-21'); $day->lt('2027-02-04'); $day->addDay()) {
            $this->makeLesson($busy, $day->toDateString(), '09:00', $day->toDateString() === '2027-01-28' ? '18:00' : '21:30');
        }
        $weekly = $this->makeCourse($this->makeStudent(), ['week' => 4, 'time' => '18:00:00']); // 18:00-19:30
        $this->makeLesson($weekly, '2027-01-28', '18:00', '19:30', 'cancelled');
        $this->makeLesson($weekly, '2027-02-11', '18:00', '19:30', 'voided');
        $course = $this->makeStuckCourse();

        $slots = $this->plan()->assertOk()->json('items.0.slots');
        $this->assertSame([['2027-01-28', '19:30']], array_map(fn ($s) => [$s['date'], $s['start_time']], $slots));
        $this->assertPassesTheGuard($course, $slots);
    }

    public function test_a_moved_lesson_does_not_free_the_weekly_time_before_it(): void
    {
        $busy = $this->makeCourse($this->makeStudent(), [], '英文', false);
        for ($day = Carbon::parse('2027-01-21'); $day->lt('2027-02-04'); $day->addDay()) {
            $this->makeLesson($busy, $day->toDateString(), '09:00', $day->toDateString() === '2027-01-28' ? '18:00' : '21:30');
        }
        $weekly = $this->makeCourse($this->makeStudent(), ['week' => 4, 'time' => '18:00:00']);
        // Its calendar ends on 1/14; that lesson was moved to 2/2.
        DB::table('ClassSession')->where('id', $this->makeLesson($weekly, '2027-02-02', '21:30', '23:00'))->update(['OriginalSessionDate' => '2027-01-14']);
        $this->makeStuckCourse();

        $this->assertSame([['2027-01-28', '19:30']], array_map(fn ($s) => [$s['date'], $s['start_time']], $this->plan()->assertOk()->json('items.0.slots')));
    }

    public function test_a_class_of_mixed_types_follows_the_capacity_rule_of_booking(): void
    {
        // One teacher: a one-on-two and a one-on-three student together (one seat left for a one-on-three, §R116), and a one-on-one lesson.
        foreach (['one_on_two' => '2027-01-26', 'one_on_three' => '2027-01-26', 'one_on_one' => '2027-01-27'] as $type => $date) {
            $this->makeLesson($this->makeCourse($this->makeStudent(), ['ClassType' => $type], '英文', false), $date, '17:00', '18:30');
        }
        $courses = [];
        foreach (['one_on_one', 'one_on_two', 'one_on_three'] as $type) {
            $courses[$type] = $this->makeStuckCourse(7, ['ClassType' => $type]);
        }

        $items = array_column($this->plan()->assertOk()->assertJsonCount(3, 'items')->json('items'), 'slots', 'course_id');
        foreach ($courses as $type => $course) {
            $this->assertPassesTheGuard($course, $items[$course->ID]);
            $met = array_values(array_filter($items[$course->ID], fn ($s) => $s['shared']
                || (in_array($s['date'], ['2027-01-26', '2027-01-27'], true) && $s['start_time'] < '18:30' && $s['end_time'] > '17:00')));
            $seat = ['date' => '2027-01-26', 'start_time' => '17:00', 'end_time' => '18:30', 'shared' => true, 'booked' => false];
            $this->assertSame($type === 'one_on_three' ? [$seat] : [], $met, $type);
        }
        $book = fn (StudentClass $c) => $this->as($this->director)->postJson("/api/v1/student-classes/{$c->ID}/manual-sessions", ['session_date' => '2027-01-26', 'start_time' => '17:00']);
        $book($courses['one_on_one'])->assertStatus(409);
        $book($courses['one_on_two'])->assertStatus(409);
        $book($courses['one_on_three'])->assertCreated();
    }

    public function test_the_students_own_lessons_at_any_campus_are_never_overlapped(): void
    {
        $course = $this->makeStuckCourse();
        $far = $this->makeStudent(7, $this->makeCampus()); // the same child, enrolled at a second campus
        $group = DB::table('student_identity_groups')->insertGetId(['status' => 'active']);
        foreach ([[$course->StudentID, $this->campus], [$far->id, $far->CampusID]] as [$id, $campus]) {
            DB::table('student_identity_members')->insert(['identity_group_id' => $group, 'student_id' => $id, 'campus_id' => $campus]);
        }
        $elsewhere = $this->makeCourse($far, ['TeacherID' => $this->makeStaff('T', (int) $far->CampusID)->id], '英文', false);
        $english = $this->makeCourse(\App\Models\Student::find($course->StudentID), ['TeacherID' => $this->makeStaff('T', $this->campus)->id], '英文', false);
        for ($day = Carbon::parse('2027-01-21'); $day->lt('2027-02-04'); $day->addDay()) {
            $this->makeLesson($elsewhere, $day->toDateString(), '09:00', '15:00');
            $this->makeLesson($english, $day->toDateString(), '16:00', '20:00');
        }
        $slots = $this->plan()->assertOk()->json('items.0.slots');
        $this->assertNotSame([], $slots);
        foreach ($slots as $slot) {
            $this->assertGreaterThanOrEqual('20:00', $slot['start_time']);
        }
        $this->assertPassesTheGuard($course, $slots);
    }

    public function test_a_full_room_is_not_offered(): void
    {
        $room = DB::table('rooms')->insertGetId(['campus_id' => $this->campus, 'name' => '範例教室', 'capacity' => 2]); // a teacher and one student
        $colleague = $this->makeStaff('T', $this->campus);
        $inRoom = $this->makeCourse($this->makeStudent(), ['TeacherID' => $colleague->id, 'room_id' => $room]);
        for ($day = Carbon::parse('2027-01-21'); $day->lt('2027-02-04'); $day->addDay()) {
            $this->makeLesson($inRoom, $day->toDateString(), '09:00', '19:00');
        }
        $course = $this->makeStuckCourse(7, ['room_id' => $room]);
        $slots = $this->plan()->assertOk()->json('items.0.slots');
        $this->assertNotSame([], $slots);
        foreach ($slots as $slot) {
            $this->assertGreaterThanOrEqual('19:00', $slot['start_time']);
        }
        $this->assertPassesTheGuard($course, $slots);
    }

    public function test_the_parent_message_never_carries_internal_text(): void
    {
        $course = $this->makeCourse($this->makeStudent());
        $this->makeRecord($course, '2026-12-22', ['StuckPoints' => '卡點原文甲', 'Remedy' => '補救原文乙', 'NextCheck' => '檢查原文丙', 'Comment' => '評語原文丁']);
        $this->makeUnit($course, '二次函數', '2026-12-15', ['note' => '備註原文戊']);
        $this->makeScore($course, '第一次段考', '2026-10-15', 88);
        $this->makeScore($course, '第二次段考', '2026-12-01', 61);

        $item = $this->plan()->assertOk()->json('items.0');
        $this->assertSame(['stuck', 'overdue', 'score'], array_column($item['reasons'], 'kind'));
        $this->assertStringContainsString('卡點原文甲', $item['reasons'][0]['text']);
        foreach (['卡點原文甲', '補救原文乙', '檢查原文丙', '評語原文丁', '備註原文戊', '88', '61', '保證', '優惠', '折扣', '限時'] as $never) {
            $this->assertStringNotContainsString($never, $item['message']);
        }
        foreach (['補救原文乙', '檢查原文丙', '備註原文戊'] as $never) {
            $this->assertStringNotContainsString($never, json_encode($item, JSON_UNESCAPED_UNICODE));
        }
        $this->assertStringContainsString('數學', $item['message']);
        $this->assertStringContainsString('二次函數', $item['message']);
        foreach ($item['slots'] as $slot) {
            $this->assertStringContainsString($slot['start_time'] . '–' . $slot['end_time'], $item['message']);
        }
    }

    public function test_grade_12_without_another_record_is_asked_about_the_next_exam_after_the_first_one(): void
    {
        $own = fn () => ['TeacherID' => $this->makeStaff('T', $this->campus)->id];
        $exam = $this->makeCourse($this->makeStudent(12), $own());
        $closure = $this->makeCourse($this->makeStudent(12), ['week' => 5, 'time' => '18:00:00'] + $own());
        $stuck = $this->makeStuckCourse(12, $own());
        $ninth = $this->makeCourse($this->makeStudent(9), $own());

        $items = array_column($this->plan()->assertOk()->json('items'), null, 'course_id');
        $this->assertSame(['closure', 'exam'], array_column($items[$closure->ID]['reasons'], 'kind'));
        $this->assertSame('2027-07-10', $items[$exam->ID]['reasons'][0]['on']);
        foreach ([$exam, $closure] as $course) {
            $item = $items[$course->ID];
            $this->assertStringContainsString("學測 1/24 結束後，如果{$item['student_name']}接著準備分科測驗", $item['message']);
            $this->assertNotSame([], $item['slots']);
            foreach ($item['slots'] as $slot) {
                $this->assertGreaterThan('2027-01-24', $slot['date'], 'the message is about the time after the exam');
            }
        }
        $this->assertStringNotContainsString('分科測驗', $items[$stuck->ID]['message']);
        $this->assertStringNotContainsString('學測', $items[$ninth->ID]['message']);
    }

    public function test_reading_the_plan_writes_nothing_and_a_large_branch_needs_no_more_queries(): void
    {
        $teachers = array_map(fn () => $this->makeStaff('T', $this->campus)->id, range(1, 6));
        $add = function (int $n) use ($teachers): void {
            for ($i = 0; $i < $n; $i++) {
                $course = $this->makeStuckCourse(7 + $i % 6, ['TeacherID' => $teachers[$i % 6], 'ClassType' => ['one_on_one', 'one_on_three'][$i % 2]]);
                $this->makeLesson($course, Carbon::parse('2027-01-21')->addDays($i % 14)->toDateString(), sprintf('%02d:00', 9 + $i % 10), sprintf('%02d:30', 10 + $i % 10));
            }
        };
        $add(12);
        $this->as($this->director);
        $url = '/api/v1/season-plan?branch_id=' . $this->campus;
        $small = $this->assertQueryCountAtMost(200, fn () => $this->getJson($url)->assertOk());
        $add(138);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $body = $this->getJson($url)->assertOk()->json();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame(150, $body['counts']['students']);
        $this->assertGreaterThan(100, $body['counts']['suggested']);
        $this->assertLessThanOrEqual($small + 5, count($queries), 'the number of queries must not follow the number of students');
        $this->assertSame([], preg_grep('/^\s*(insert|update|delete|replace)\b(?!.*(auth_token|AuthToken))/i', $queries));
        $this->assertNoTeacherHourTwice($body['items']);
        foreach (array_slice($body['items'], 0, 15) as $item) {
            $this->assertPassesTheGuard(StudentClass::findOrFail($item['course_id']), $item['slots']);
        }
    }

    private function assertPassesTheGuard(StudentClass $course, array $slots): void
    {
        $guard = app(ScheduleGuardService::class);
        foreach ($slots as $slot) {
            $this->assertSame([], $guard->validateCourseOccurrence($course, $this->campus, $slot['date'], $slot['start_time'], $slot['end_time']));
            $this->assertNull($guard->studentOverlapConflict($course, $slot['date'], $slot['start_time'], $slot['end_time']));
        }
    }

    /** Two suggestions may only meet at the same teacher hour when both join the same running class. */
    private function assertNoTeacherHourTwice(array $items): void
    {
        $taken = $days = [];
        foreach ($items as $item) {
            foreach ($item['slots'] as $slot) {
                $this->assertArrayNotHasKey($item['student_id'] . $slot['date'], $days);
                $days[$item['student_id'] . $slot['date']] = true;
                foreach ($taken[$item['teacher_name'] . $slot['date']] ?? [] as $other) {
                    $overlap = $slot['start_time'] < $other['end_time'] && $other['start_time'] < $slot['end_time'];
                    $this->assertFalse($overlap && !($slot['shared'] && $other['shared']), json_encode([$slot, $other]));
                }
                $taken[$item['teacher_name'] . $slot['date']][] = $slot;
            }
        }
    }
}
