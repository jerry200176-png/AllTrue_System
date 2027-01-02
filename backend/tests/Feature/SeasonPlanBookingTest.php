<?php

namespace Tests\Feature;

use App\Models\CoursePackage;
use App\Models\SeasonPlanDecision;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\ManualSessionBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\AssertsQueryBudget;
use Tests\Concerns\BuildsSeasonPlan;
use Tests\TestCase;

/** 寒假加課 and 排課 must agree: what the page says can still be booked is what the booking check allows. */
final class SeasonPlanBookingTest extends TestCase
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

    public function test_open_lessons_is_what_booking_still_allows(): void
    {
        $own = fn (array $with = []) => $with + ['TeacherID' => $this->makeStaff('T', $this->campus)->id];
        $full = $this->makeStuckCourse(7, $own(['RemainingSessions' => 3]));
        $this->planLessons($full, 3);
        $some = $this->makeStuckCourse(7, $own(['RemainingSessions' => 5]));
        $this->planLessons($some, 3);
        $monthly = $this->makeStuckCourse(7, $own(['ScheduleMode' => 'date', 'EndDate' => '2027-01-31', 'RemainingSessions' => 0]));
        [$poolFull, $poolMate] = $this->makePackage(4);
        $this->planLessons($poolFull, 2);
        $this->planLessons($poolMate, 2, 1);
        [$poolOpen] = $this->makePackage(6);
        $this->planLessons($poolOpen, 2);
        [$single] = $this->makePackage(5, 1);
        $this->planLessons($single, 1);

        $items = array_column($this->plan()->assertOk()->json('items'), null, 'course_id');
        $expected = [$full->ID => 0, $some->ID => 2, $monthly->ID => null, $poolFull->ID => 0, $poolOpen->ID => 4, $single->ID => 4];
        foreach ($expected as $id => $open) {
            $item = $items[$id];
            $this->assertSame($open, $item['open_lessons'], "contract $id");
            $slot = $item['slots'][0];
            $check = app(ManualSessionBookingService::class)->check(StudentClass::findOrFail($id), $slot['date'], $slot['start_time'], $this->campus);
            $this->assertSame($open, $check['available_sessions'], "booking says something else about contract $id");
            // A full shared package may still book, but only by giving up its farthest lesson: nothing extra is held.
            $this->assertSame($open !== 0, $check['can_add'] && empty($check['gives_up_slots']), json_encode($check, JSON_UNESCAPED_UNICODE));
            $this->assertStringContainsString('堂數怎麼算，我們再跟您說明。', $item['message']);
            $this->assertDoesNotMatchRegularExpression('/加購|平常課程以外|續課/u', $item['message']);
        }
        $this->assertSame('RESERVATION_LIMIT', app(ManualSessionBookingService::class)->check($full, $items[$full->ID]['slots'][0]['date'], '14:00', $this->campus)['error_code']);
        foreach ($items[$monthly->ID]['slots'] as $slot) {
            $this->assertLessThanOrEqual('2027-01-31', $slot['date'], 'booking refuses a day after the monthly contract ends');
        }
    }

    public function test_open_lessons_are_read_for_all_rows_at_once(): void
    {
        $add = function (int $n): void {
            for ($i = 0; $i < $n; $i++) {
                [$pool, $mate] = $this->makePackage(6); // open
                $this->planLessons($pool, 1);
                $this->planLessons($mate, 1, 1);
                [$pool, $mate] = $this->makePackage(8); // full: swaps a lesson of the other subject
                $this->planLessons($mate, 8, 1);
                DB::table('StudentClass')->where('ID', $mate->ID)->update(['week' => 4, 'time' => '18:00:00']);
                $this->planLessons($this->makeStuckCourse(7, ['RemainingSessions' => 8, 'SessionCount' => 10]), 8); // full
            }
        };
        $add(2);
        $this->as($this->director);
        $url = '/api/v1/season-plan?branch_id=' . $this->campus;
        $few = $this->assertQueryCountAtMost(250, fn () => $this->getJson($url)->assertOk());
        $add(5);
        $this->assertQueryCountAtMost($few + 3, function () use ($url): void {
            $ways = array_count_values(array_column($this->getJson($url)->assertOk()->json('items'), 'book_via'));
            $this->assertSame([7, 14], [$ways['add-session'] ?? 0, $ways['manual-sessions'] ?? 0]);
        });
    }

    public function test_after_a_purchase_that_settles_the_old_contract_the_decision_is_on_the_new_one_and_can_be_booked(): void
    {
        $old = $this->makeStuckCourse(7, ['RemainingSessions' => 0, 'SessionCount' => 2, 'Rate' => 1000, 'Charge' => 20000, 'Paid' => 1, 'week' => 3, 'time' => '18:00:00']);
        $item = $this->onlyItem();
        $this->assertSame([0, 'renew', []], [$item['open_lessons'], $item['book'], $item['pulls']]);
        $slots = $this->approve($old)->json('slots');
        $new = $this->purchase($old, 8);
        $this->assertSame(1, (int) $old->fresh()->Stop);

        $item = $this->onlyItem();
        $this->assertSame([$new, 'approved', $slots], [$item['course_id'], $item['decision'], $item['slots']]);
        // Buying plans every bought lesson on the weekly day at once, so there is still nothing left to book ...
        $this->assertSame([0, 'pull', 'add-session'], [$item['open_lessons'], $item['book'], $item['book_via']]);
        $this->assertSame('RESERVATION_LIMIT', $this->check($item)['error_code']);

        // ... until one planned lesson is taken off the calendar.
        DB::table('ClassSession')->where('StudentClassID', $new)->orderByDesc('SessionDate')->limit(1)->update(['Status' => 'cancelled']);
        $item = $this->onlyItem();
        $this->assertSame([$new, 1, $slots], [$item['course_id'], $item['open_lessons'], $item['slots']]);
        $booked = app(ManualSessionBookingService::class)->create(StudentClass::findOrFail($new), $slots[0]['date'], $slots[0]['start_time'], $this->campus);
        $this->assertTrue($booked['created'] ?? false, json_encode($booked, JSON_UNESCAPED_UNICODE));
        $slots[0]['booked'] = true;
        $item = $this->onlyItem();
        $this->assertSame([$new, 'approved', 0, $slots], [$item['course_id'], $item['decision'], $item['open_lessons'], $item['slots']]);
    }

    public function test_a_purchase_that_starts_after_the_season_leaves_the_row_on_the_running_contract(): void
    {
        $old = $this->makeStuckCourse(7, ['RemainingSessions' => 8, 'SessionCount' => 10, 'Rate' => 1000, 'Charge' => 20000, 'week' => 3, 'time' => '18:00:00']);
        $this->planLessons($old, 8);
        $slots = $this->approve($old)->json('slots');
        $new = $this->purchase($old, 6);
        $this->assertGreaterThan('2027-02-10', substr((string) StudentClass::findOrFail($new)->StartDate, 0, 10));

        $item = $this->onlyItem();
        $this->assertSame([$old->ID, 'approved', 0, $slots], [$item['course_id'], $item['decision'], $item['open_lessons'], $item['slots']]);
        $this->assertSame('BEFORE_COURSE_START', $this->check(['course_id' => $new] + $item)['error_code']);
    }

    public function test_the_row_goes_to_the_contract_that_has_open_lessons(): void
    {
        $old = $this->makeStuckCourse(7, ['RemainingSessions' => 2, 'SessionCount' => 4]);
        $this->planLessons($old, 2);
        $slots = $this->approve($old)->json('slots');
        $student = Student::findOrFail($old->StudentID);
        $this->makeCourse($student, ['TeacherID' => $this->makeStaff('T', $this->campus)->id], '數學', false); // another teacher: not what was approved
        $this->makeCourse($student, ['StartDate' => '2027-02-02'], '數學', false); // starts after the first approved date
        $this->assertSame($old->ID, $this->onlyItem()['course_id']);
        $open = $this->makeCourse($student, ['RemainingSessions' => 4], '數學', false);

        $item = $this->onlyItem();
        $this->assertSame([$open->ID, 'approved', 4, $slots], [$item['course_id'], $item['decision'], $item['open_lessons'], $item['slots']]);
        $this->assertTrue($this->check($item)['can_add']);
        $this->approve($open, 'yes')->assertJsonPath('slots', $slots);
        $this->assertDatabaseCount('season_plan_decisions', 1);
        $this->as($this->director)->putJson('/api/v1/season-plan/decision', $this->body($open, null))->assertOk();
        $this->assertNull($this->onlyItem()['decision']);
    }

    public function test_a_full_ordinary_course_uses_its_farthest_planned_lessons_through_the_calendar(): void
    {
        $course = $this->makeStuckCourse(7, ['RemainingSessions' => 9, 'SessionCount' => 11]);
        $this->planLessons($course, 9); // weekly to 3/3; 2/17, 2/24 and 3/3 come after the season
        $farthest = (int) DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('SessionDate', '2027-03-03')->value('id');
        $this->makeRecord($course, '2026-12-15', []); // the farthest lesson has an approved record: locked
        DB::table('LearningRecord')->where('SessionDate', '2026-12-15')->update(['ClassSessionID' => $farthest]);
        DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('SessionDate', '2026-12-15')->delete();

        $item = $this->onlyItem();
        $this->assertSame(['pull', 'add-session', 0], [$item['book'], $item['book_via'], $item['open_lessons']]);
        $this->assertSame([['date' => '2027-02-24', 'start_time' => '18:00', 'subject' => '數學'], ['date' => '2027-02-17', 'start_time' => '18:00', 'subject' => '數學']], $item['pulls']);
        $this->assertCount(4, $item['slots']);
        $approved = $this->approve($course)->json('slots');
        $this->assertSame([false, false, false, false], array_column($approved, 'booked'));

        foreach ($item['pulls'] as $n => $pull) {
            $before = $this->totals($course);
            $this->assertSame($pull, $this->onlyItem()['pulls'][0]);
            $this->addSession($course, $approved[$n])->assertCreated()->assertJsonPath('moved_from_date', $pull['date'])
                ->assertJsonPath('end_time', $approved[$n]['end_time']);
            $this->assertSame($before, $this->totals($course));
            $this->assertSame(range(0, $n), array_keys(array_filter(array_column($this->onlyItem()['slots'], 'booked'))));
        }
        $this->assertNoClash($course);
        // The rest is planned in or before the season, or already placed by hand: nothing left to use.
        $item = $this->onlyItem();
        $this->assertSame(['renew', null, []], [$item['book'], $item['book_via'], $item['pulls']]);
        $this->assertSame(array_column($approved, 'date'), array_column($item['slots'], 'date'));
        // An answer from the parent keeps the marks.
        $this->assertSame([true, true, false, false], array_column($this->approve($course, 'yes')->json('slots'), 'booked'));
    }

    public function test_a_full_shared_package_uses_the_farthest_lesson_of_the_same_subject_through_the_calendar(): void
    {
        [$course, $mate] = $this->makePackage(12);
        $this->planLessons($course, 8);
        $this->planLessons($mate, 4, 1);

        $item = $this->onlyItem();
        $this->assertSame(['pull', 'add-session', 0], [$item['book'], $item['book_via'], $item['open_lessons']]);
        $this->assertSame(['2027-02-24', '2027-02-17'], array_column($item['pulls'], 'date'));
        $slots = $this->approve($course)->json('slots');
        $before = $this->totals($course, $mate);
        $this->addSession($course, $slots[0])->assertCreated()->assertJsonPath('moved_from_date', '2027-02-24');
        $this->assertSame($before, $this->totals($course, $mate));
        $this->assertTrue($this->onlyItem()['slots'][0]['booked']);
        $this->assertNoClash($course, $mate);
    }

    public function test_a_full_shared_package_swaps_a_lesson_of_another_subject_through_manual_booking(): void
    {
        [$course, $mate] = $this->makePackage(10);
        $this->planLessons($course, 2);
        $this->planLessons($mate, 8, 1); // weekly on Thursday to 2/25
        DB::table('StudentClass')->where('ID', $mate->ID)->update(['week' => 4, 'time' => '18:00:00']);

        $item = $this->onlyItem();
        $this->assertSame(['pull', 'manual-sessions'], [$item['book'], $item['book_via']]);
        $this->assertSame(['2027-02-25', '2027-02-18', '2027-02-11'], array_column($item['pulls'], 'date'));
        $this->assertSame(['英文'], array_unique(array_column($item['pulls'], 'subject')), 'the lesson used is one of the other subject');
        // Not through the calendar: it only knows this subject, whose planned lessons are all before the season.
        $before = $this->totals($course, $mate);
        $check = $this->manual($course, $item['slots'][0], '/check')->assertOk();
        $this->assertSame('2027-02-25', $check->json('gives_up_slots.0.session_date'));
        $this->manual($course, $item['slots'][0], '', ['expected_gives_up' => $check->json('gives_up_slots')])->assertCreated();
        $this->assertSame($before, $this->totals($course, $mate));
        $this->assertNoClash($course, $mate);
    }

    public function test_a_group_lesson_that_two_subjects_share_is_swapped_as_one(): void
    {
        [$course, $mate] = $this->makePackage(8);
        DB::table('course_packages')->update(['class_type' => 'one_on_three']);
        DB::table('StudentClass')->whereIn('ID', [$course->ID, $mate->ID])->update(['week' => 3, 'time' => '18:00:00', 'ClassType' => 'one_on_three']);
        $this->planLessons($course, 8);
        $this->planLessons($mate, 8);

        $item = $this->onlyItem();
        $this->assertSame([0, 'pull', 'manual-sessions', ['2027-02-24' => '數學、英文', '2027-02-17' => '數學、英文']],
            [$item['open_lessons'], $item['book'], $item['book_via'], array_column($item['pulls'], 'subject', 'date')]);
        $this->addSession($course, $item['slots'][0])->assertStatus(409)->assertJsonPath('error_code', 'SESSIONS_FULL');
        $check = $this->manual($course, $item['slots'][0], '/check')->assertOk();
        $this->assertSame(['2027-02-24', '2027-02-24'], array_column($check->json('gives_up_slots'), 'session_date'));
    }

    public function test_an_open_course_gets_a_lesson_more(): void
    {
        $course = $this->makeStuckCourse(7, ['RemainingSessions' => 9, 'SessionCount' => 11]);
        $this->planLessons($course, 7); // to 2/17
        $item = $this->onlyItem();
        $this->assertSame(['open', 'manual-sessions', 2, []], [$item['book'], $item['book_via'], $item['open_lessons'], $item['pulls']]);
        $slots = $this->approve($course)->json('slots');
        [$bought, $lessons] = $this->totals($course);
        // An ordinary course may use either entry.
        $this->addSession($course, $slots[0])->assertCreated()->assertJsonPath('moved_from_date', null);
        $this->manual($course, $slots[1])->assertCreated();
        $this->assertSame([$bought, $lessons + 2], $this->totals($course));
        $item = $this->onlyItem();
        $this->assertSame([true, true, false, false], array_column($item['slots'], 'booked'));
        $this->assertSame(['pull', 'add-session', 0, ['2027-02-17']], [$item['book'], $item['book_via'], $item['open_lessons'], array_column($item['pulls'], 'date')]);
        $this->assertNoClash($course);
    }

    public function test_an_open_shared_package_books_through_manual_booking_because_the_calendar_entry_would_move_a_lesson(): void
    {
        [$course] = $this->makePackage(10);
        $this->planLessons($course, 7);
        $item = $this->onlyItem();
        $this->assertSame(['open', 'manual-sessions', 3], [$item['book'], $item['book_via'], $item['open_lessons']]);
        [$bought, $lessons] = $this->totals($course);
        $this->manual($course, $item['slots'][0])->assertCreated();
        $this->assertSame([$bought, $lessons + 1], $this->totals($course));
        $this->addSession($course, $item['slots'][1])->assertCreated()->assertJsonPath('moved_from_date', '2027-02-17');
        $this->assertSame([$bought, $lessons + 1], $this->totals($course));
    }

    public function test_two_subjects_of_one_package_are_not_promised_the_same_lesson(): void
    {
        [$first, $second] = $this->makePackage(8);
        $student = Student::findOrFail($first->StudentID);
        $third = $this->makeCourse($student, ['TeacherID' => $first->TeacherID, 'RemainingSessions' => 0, 'PackageID' => $first->PackageID], '物理', false);
        DB::table('StudentClass')->where('ID', $first->ID)->update(['week' => 3, 'time' => '18:00:00']);
        $this->planLessons($first, 8); // only 2/17 and 2/24 are after the season
        foreach ([$second, $third] as $n => $course) { // no planned lesson of their own: they need one of the first subject
            $id = $this->makeRecord($course, '2026-12-' . (23 + $n), ['StuckPoints' => '範例卡點']);
            DB::table('package_session_ledger')->insert(['package_id' => $first->PackageID, 'student_class_id' => $course->ID,
                'class_session_id' => DB::table('LearningRecord')->where('id', $id)->value('ClassSessionID'), 'delta' => -1]);
        }
        DB::table('course_packages')->increment('total_sessions', 2);

        $pulls = fn () => array_map(fn ($i) => array_column($i['pulls'], 'date'), array_column($this->plan()->assertOk()->assertJsonCount(3, 'items')->json('items'), null, 'course_id'));
        $before = $pulls();
        $this->assertSame(['pull', 'pull', 'pull'], array_column($this->plan()->json('items'), 'book'));
        $this->assertSame([['2027-02-24', '2027-02-17'], [], []], array_values($before), 'each lesson is promised once, in row order');

        // A row the director turned down keeps no lesson from the others.
        $one = array_key_first($before);
        $this->as($this->director)->putJson('/api/v1/season-plan/decision', $this->body(StudentClass::findOrFail($one), 'skipped'))->assertOk();
        $after = $pulls();
        $this->assertSame([], $after[$one]);
        $this->assertSame(['2027-02-24', '2027-02-17'], array_merge(...array_values($after)));
    }

    public function test_an_approved_date_is_dropped_when_its_lesson_is_put_on_leave(): void
    {
        $course = $this->makeStuckCourse();
        $slots = $this->approve($course)->json('slots');
        $this->manual($course, $slots[1])->assertCreated();
        $this->assertTrue($this->onlyItem()['slots'][1]['booked']);
        $lesson = DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('SessionDate', $slots[1]['date']);
        (clone $lesson)->update(['Status' => 'cancelled']); // a cancelled lesson can be booked again
        $this->assertSame($slots, $this->onlyItem()['slots']);
        $lesson->update(['Status' => 'leave']);
        $this->manual($course, $slots[1])->assertOk(); // booking it again adds nothing
        unset($slots[1]);
        $slots = array_values($slots);
        $this->assertSame($slots, $this->onlyItem()['slots']);
        // A page loaded before the leave cannot bring the date back.
        $this->makeLesson($course, $slots[0]['date'], $slots[0]['start_time'], $slots[0]['end_time'], 'leave');
        $this->as($this->director)->putJson('/api/v1/season-plan/decision', $this->body($course, 'approved', 'yes') + ['slots' => $slots])
            ->assertStatus(409)->assertJsonPath('item.slots', array_slice($slots, 1));
    }

    public function test_a_booked_date_that_was_moved_is_not_to_book_again_and_is_free_for_another_campus(): void
    {
        $campus = $this->makeCampus();
        config(['season_plan.campus_ids' => "{$this->campus},$campus"]);
        $course = $this->makeStuckCourse();
        $slots = $this->approve($course)->json('slots');
        $there = $this->makeCourse($this->makeStudent(7, $campus));
        $this->makeRecord($there, '2026-12-22', ['StuckPoints' => '通分時分母直接相加']);
        $director = $this->makeStaff('D', $campus);
        $approveThere = fn (array $slot) => $this->as($director)->putJson('/api/v1/season-plan/decision', ['branch_id' => $campus, 'slots' => [$slot]] + $this->body($there, 'approved'));
        $this->manual($course, $slots[1])->assertCreated();
        $approveThere($slots[1])->assertStatus(409);

        $this->as($this->director)->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $course->ID, 'old_date' => $slots[1]['date'], 'old_start_time' => $slots[1]['start_time'],
            'new_date' => '2027-02-17', 'start_time' => '10:00', 'end_time' => '11:30', 'ensure_schedule_exception' => true,
        ])->assertOk();
        $left = $slots;
        unset($left[1]);
        $this->assertSame(array_values($left), $this->onlyItem()['slots']);
        $approveThere($slots[0])->assertStatus(409);
        $approveThere($slots[1])->assertOk();
    }

    public function test_a_lesson_of_the_same_subject_with_another_teacher_counts_as_booked(): void
    {
        $course = $this->makeStuckCourse();
        $slots = $this->approve($course)->json('slots');
        $student = Student::findOrFail($course->StudentID);
        foreach (['one_on_one', 'tutoring'] as $n => $type) {
            $other = $this->makeCourse($student, ['TeacherID' => $this->makeStaff('T', $this->campus)->id, 'ClassType' => $type], '數學', false);
            $this->makeLesson($other, $slots[$n]['date'], $slots[$n]['start_time'], $slots[$n]['end_time']);
        }
        $this->assertSame([true, true, false, false], array_column($this->onlyItem()['slots'], 'booked'));

        // Another subject at that time is not this lesson: the date is taken.
        $english = $this->makeCourse($student, ['TeacherID' => $this->makeStaff('T', $this->campus)->id], '英文', false);
        $this->makeLesson($english, $slots[2]['date'], $slots[2]['start_time'], $slots[2]['end_time']);
        $this->assertSame([$slots[0]['date'], $slots[1]['date'], $slots[3]['date']], array_column($this->onlyItem()['slots'], 'date'));
    }

    public function test_an_approved_date_that_passed_unbooked_is_no_longer_to_book(): void
    {
        $course = $this->makeStuckCourse(7, ['RemainingSessions' => 12, 'SessionCount' => 14]);
        $this->planLessons($course, 12);
        $slots = $this->approve($course)->json('slots');
        $this->assertCount(4, $this->onlyItem()['pulls']);
        Carbon::setTestNow(Carbon::parse($slots[1]['date'] . ' 10:00:00', 'Asia/Taipei'));
        $held = DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('Status', 'scheduled')->where('SessionDate', '<', $slots[1]['date'])->update(['Status' => 'attended']);
        DB::table('StudentClass')->where('ID', $course->ID)->update(['RemainingSessions' => 12 - $held]);
        $item = $this->onlyItem();
        $this->assertSame($slots, $item['slots']);
        $this->assertSame(['2027-03-24', '2027-03-17'], array_column($item['pulls'], 'date'));
    }

    public function test_only_starts_on_the_half_hour_are_offered(): void
    {
        $course = $this->makeStuckCourse(7, ['SessionDuration' => 75, 'ClassType' => 'one_on_three']);
        $busy = $this->makeCourse($this->makeStudent(), ['SessionDuration' => 75, 'ClassType' => 'one_on_three'], '數學', false);
        for ($day = Carbon::parse('2027-01-21'); $day->lt('2027-02-04'); $day->addDay()) {
            $this->makeLesson($busy, $day->toDateString(), '17:15', '18:30'); // one seat free, but off the grid
        }
        $slots = $this->onlyItem()['slots'];
        $this->assertCount(4, $slots);
        foreach ($slots as $slot) {
            $this->assertMatchesRegularExpression('/:[03]0$/', $slot['start_time']);
        }
        // Approved before this rule: refused, and no longer shown.
        $off = [['date' => $slots[0]['date'], 'start_time' => '14:15', 'end_time' => '15:30', 'shared' => false]];
        $this->approve($course);
        DB::table('season_plan_decisions')->update(['slots' => json_encode($off)]);
        $this->as($this->director)->putJson('/api/v1/season-plan/decision', $this->body($course, 'approved', 'yes') + ['slots' => $off])
            ->assertStatus(409)->assertJsonPath('item.slots', []);
    }

    public function test_a_time_the_same_course_had_on_leave_is_not_offered(): void
    {
        $course = $this->makeStuckCourse();
        $slot = $this->onlyItem()['slots'][0];
        $this->makeLesson($course, $slot['date'], $slot['start_time'], $slot['end_time'], 'leave');
        foreach ($this->onlyItem()['slots'] as $other) {
            $this->assertNotSame([$slot['date'], $slot['start_time']], [$other['date'], $other['start_time']]);
            $this->addSession($course, $other)->assertCreated();
        }
    }

    public function test_dates_that_share_a_class_can_be_booked_in_any_order(): void
    {
        // A one-on-three lesson with one student. A one-on-two student may join it, and then a one-on-three student too (§R116),
        // but with the last one booked first the one-on-two student would be refused.
        $this->makeLesson($this->makeCourse($this->makeStudent(), ['ClassType' => 'one_on_three'], '英文', false), '2027-01-26', '17:00', '18:30');
        $pair = $this->makeStuckCourse(9, ['ClassType' => 'one_on_two']);
        $trio = $this->makeStuckCourse(7, ['ClassType' => 'one_on_three']);

        $slots = array_column($this->plan()->assertOk()->assertJsonCount(2, 'items')->json('items'), 'slots', 'course_id');
        $this->assertSame([$pair->ID, $trio->ID], array_keys($slots));
        $this->assertContains(['2027-01-26', '17:00', true], array_map(fn ($s) => [$s['date'], $s['start_time'], $s['shared']], $slots[$pair->ID]));
        foreach ([$trio, $pair] as $course) {
            foreach ($slots[$course->ID] as $slot) {
                $this->manual($course, $slot)->assertCreated();
            }
        }
    }

    public function test_an_approval_at_another_campus_keeps_its_seat_open_only_until_it_is_booked(): void
    {
        $campus = $this->makeCampus();
        config(['season_plan.campus_ids' => "{$this->campus},$campus"]);
        $this->makeLesson($this->makeCourse($this->makeStudent(), ['ClassType' => 'one_on_three'], '英文', false), '2027-01-26', '17:00', '18:30');
        // A one-on-two student of the other campus, taught here, is approved into the same class.
        $pair = $this->makeCourse($this->makeStudent(7, $campus), ['ClassType' => 'one_on_two', 'teaching_campus_id' => $this->campus]);
        $slot = ['date' => '2027-01-26', 'start_time' => '17:00', 'end_time' => '18:30', 'shared' => true];
        SeasonPlanDecision::create(['campus_id' => $campus, 'season_key' => 'winter-2027', 'student_id' => $pair->StudentID,
            'student_class_id' => $pair->ID, 'decision' => 'approved', 'decided_by' => $this->director->id, 'slots' => [$slot]]);
        $this->makeStuckCourse(7, ['ClassType' => 'one_on_three']);
        $joins = fn (): bool => in_array($slot + ['booked' => false], $this->onlyItem()['slots'], true);

        $this->assertFalse($joins());
        $this->makeLesson($pair, '2027-01-26', '17:00', '18:30');
        $this->assertTrue($joins());
    }

    public function test_the_row_goes_only_to_a_contract_that_covers_every_approved_date(): void
    {
        $old = $this->makeStuckCourse(7, ['RemainingSessions' => 2, 'SessionCount' => 4]);
        $this->planLessons($old, 2);
        $slots = $this->approve($old)->json('slots');
        $this->assertGreaterThan($slots[0]['date'], end($slots)['date']);
        $monthly = $this->makeCourse(Student::findOrFail($old->StudentID), ['ScheduleMode' => 'date', 'StartDate' => '2026-12-01', 'EndDate' => $slots[0]['date']], '數學', false);

        // Too short a period, then another length, class type, room or campus: the approved dates would not fit that contract.
        $covers = ['EndDate' => end($slots)['date'], 'SessionDuration' => 90, 'ClassType' => 'one_on_one', 'room_id' => null, 'teaching_campus_id' => null];
        $room = DB::table('rooms')->insertGetId(['campus_id' => $this->campus, 'name' => '範例教室', 'capacity' => 2]);
        foreach ([[], ['SessionDuration' => 120], ['ClassType' => 'one_on_three'], ['room_id' => $room], ['teaching_campus_id' => $this->makeCampus()]] as $other) {
            DB::table('StudentClass')->where('ID', $monthly->ID)->update($other === [] ? ['EndDate' => $slots[0]['date']] : $other + $covers);
            $item = $this->onlyItem();
            $this->assertSame([$old->ID, $slots], [$item['course_id'], $item['slots']], json_encode($other));
        }
        DB::table('StudentClass')->where('ID', $monthly->ID)->update($covers);
        $item = $this->onlyItem();
        $this->assertSame([$monthly->ID, $slots], [$item['course_id'], $item['slots']]);
    }

    private function addSession(StudentClass $course, array $slot)
    {
        return $this->as($this->director)->postJson("/api/v1/student-classes/{$course->ID}/add-session", ['session_date' => $slot['date'], 'start_time' => $slot['start_time']]);
    }

    private function manual(StudentClass $course, array $slot, string $path = '', array $with = [])
    {
        return $this->as($this->director)->postJson("/api/v1/student-classes/{$course->ID}/manual-sessions$path", $with + ['session_date' => $slot['date'], 'start_time' => $slot['start_time']]);
    }

    /** @return array{list<int>,int} lessons bought, and lessons on the calendar */
    private function totals(StudentClass ...$courses): array
    {
        $ids = array_column($courses, 'ID');

        return [DB::table('StudentClass')->whereIn('ID', $ids)->orderBy('ID')->pluck('SessionCount')->all(),
            DB::table('ClassSession')->whereIn('StudentClassID', $ids)->where('Status', '!=', 'cancelled')->count()];
    }

    private function assertNoClash(StudentClass ...$courses): void
    {
        $rows = DB::table('ClassSession')->whereIn('StudentClassID', array_column($courses, 'ID'))->where('Status', '!=', 'cancelled')
            ->orderBy('SessionDate')->orderBy('StartTime')->get();
        foreach ($rows->groupBy('SessionDate') as $day) {
            foreach ($day->sliding(2) as $pair) {
                $this->assertLessThanOrEqual($pair->last()->StartTime, $pair->first()->EndTime);
            }
        }
    }

    private function onlyItem(): array
    {
        return $this->plan()->assertOk()->assertJsonCount(1, 'items')->json('items.0');
    }

    private function check(array $item): array
    {
        return app(ManualSessionBookingService::class)->check(StudentClass::findOrFail($item['course_id']), $item['slots'][0]['date'], $item['slots'][0]['start_time'], $this->campus);
    }

    private function body(StudentClass $course, ?string $decision, ?string $answer = null): array
    {
        return ['branch_id' => $this->campus, 'season_key' => 'winter-2027', 'student_id' => $course->StudentID, 'course_id' => $course->ID,
            'decision' => $decision, 'parent_answer' => $answer];
    }

    private function approve(StudentClass $course, ?string $answer = null)
    {
        $slots = $this->onlyItem()['slots'];

        return $this->as($this->director)->putJson('/api/v1/season-plan/decision', $this->body($course, 'approved', $answer) + ['slots' => $slots])->assertOk();
    }

    private function purchase(StudentClass $course, int $sessions): int
    {
        return (int) $this->as($this->director)->postJson("/api/v1/student-classes/{$course->ID}/purchase-batch",
            ['sessions' => $sessions, 'start_date' => '2027-01-06', 'mode' => 'new_purchase'])->assertCreated()->json('new_course.id');
    }

    /** Weekly lessons from 1/6 (a Wednesday) at 18:00. */
    private function planLessons(StudentClass $course, int $count, int $dayOffset = 0): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->makeLesson($course, Carbon::parse('2027-01-06')->addDays($dayOffset + 7 * $i)->toDateString(), '18:00', '19:30');
        }
    }

    /** @return list<StudentClass> the first one has a reason, the others are the other subjects of the package */
    private function makePackage(int $total, int $members = 2): array
    {
        $teacher = $this->makeStaff('T', $this->campus)->id;
        $first = $this->makeStuckCourse(7, ['TeacherID' => $teacher, 'RemainingSessions' => 0]);
        $courses = [$first];
        if ($members > 1) {
            $courses[] = $this->makeCourse(Student::findOrFail($first->StudentID), ['TeacherID' => $teacher, 'RemainingSessions' => 0], '英文', false);
        }
        $package = CoursePackage::create(['student_id' => $first->StudentID, 'campus_id' => $this->campus, 'name' => '範例方案', 'total_sessions' => $total,
            'remaining_sessions' => $total, 'used_sessions' => 0, 'class_type' => 'one_on_one', 'billing_mode' => CoursePackage::BILLING_MODE_SESSION, 'enabled' => 1]);
        foreach ($courses as $course) {
            DB::table('StudentClass')->where('ID', $course->ID)->update(['PackageID' => $package->id]);
        }
        // The two lessons already held are on the package's account.
        foreach (DB::table('ClassSession')->whereIn('StudentClassID', array_column($courses, 'ID'))->pluck('StudentClassID', 'id') as $session => $course) {
            DB::table('package_session_ledger')->insert(['package_id' => $package->id, 'student_class_id' => $course, 'class_session_id' => $session, 'delta' => -1]);
        }
        DB::table('course_packages')->where('id', $package->id)->update(['total_sessions' => $total + 2]);

        return array_map(fn ($c) => $c->fresh(), $courses);
    }
}
