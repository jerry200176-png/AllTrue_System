<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\StudentClass;
use App\Services\ScheduleGuardService;
use App\Services\SeatFill\SeatFillPlanner;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\InventedTimetable;
use Tests\TestCase;

/**
 * ABOUTME: Invented timetables that check who the seat-fill engine offers for an open shared seat, and who it must not.
 * ABOUTME: Every suggestion is checked again by a fresh schedule guard and by an overlap checker written only here.
 */
class SeatFillPlannerTest extends TestCase
{
    use InventedTimetable, RefreshDatabase;

    public function test_open_seat_goes_to_a_student_who_does_not_take_the_subject_yet(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();

        $report = $this->plan();
        $offer = $this->offerFor($report, $newcomer);

        $this->assertNotNull($offer);
        $this->assertSame($teacher, $offer['teacher_id']);
        $this->assertSame(['2026-06-10', 3, '18:00', '20:00'], [$offer['date'], $offer['weekday'], $offer['start_time'], $offer['end_time']]);
        $this->assertSame(['add_subject', 'paid_new', true, self::MATH], [$offer['kind'], $offer['income'], $offer['weekly'], $offer['subject_id']]);
        $this->assertNotEmpty($offer['reasons']);
        $this->assertPassesGuard($report['suggestions']);
    }

    public function test_switched_off_or_campus_not_listed_returns_nothing_and_reads_nothing(): void
    {
        $this->openMathSeat();
        foreach ([['seat_fill.enabled' => false], ['seat_fill.enabled' => true, 'seat_fill.campus_ids' => []]] as $settings) {
            config($settings);
            DB::enableQueryLog();
            DB::flushQueryLog();
            $report = $this->plan();
            $this->assertSame([], DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame([false, [], 0], [$report['enabled'], $report['suggestions'], $report['refused']]);
        }
    }

    public function test_defaults_are_off_with_no_campus(): void
    {
        $settings = require config_path('seat_fill.php');
        $this->assertFalse($settings['enabled']);
        $this->assertSame([], $settings['campus_ids']);
        $this->assertFalse($settings['allow_one_on_two_in_three']);
        $this->assertSame([1, 2, 14, 16], [$settings['max_stage_gap'], $settings['agreed_per_day'], $settings['after_trial_days'], $settings['repeat_days']]);
    }

    public function test_every_usual_way_to_write_off_keeps_the_switches_off(): void
    {
        $switches = ['SEAT_FILL_ENABLED' => 'enabled', 'SEAT_FILL_ALLOW_ONE_ON_TWO_IN_THREE' => 'allow_one_on_two_in_three'];
        foreach (['off' => false, 'no' => false, '0' => false, 'false' => false, 'nonsense' => false, 'on' => true, 'true' => true, '1' => true] as $value => $expected) {
            foreach ($switches as $variable => $key) {
                $_ENV[$variable] = $_SERVER[$variable] = (string) $value;
                $settings = require config_path('seat_fill.php');
                unset($_ENV[$variable], $_SERVER[$variable]);
                $this->assertSame($expected, $settings[$key], "$variable=$value");
            }
        }
    }

    public function test_full_lesson_is_never_offered(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH);

        $report = $this->plan();
        $this->assertNull($this->offerFor($report, $newcomer));
        $this->assertNotContains($teacher, array_column($report['suggestions'], 'teacher_id'));
    }

    public function test_mixed_lesson_offers_the_third_seat_only_to_a_one_on_three_student(): void
    {
        [$teacher, , $two] = $this->openMathSeat();
        $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH, 'one_on_three');
        $this->assertNull($this->offerFor($this->plan(), $two), 'a one-on-two newcomer would make three');

        $three = $this->student();
        $this->weekly($three, $this->teacher(), 5, '16:00', self::ENGLISH, 'one_on_three');
        $offers = fn () => array_values(array_column(array_filter($this->plan()['suggestions'], fn ($s) => $s['teacher_id'] === $teacher), 'student_id'));
        $this->assertSame([], $offers(), 'by default nobody makes a one-on-two student one of three');

        config(['seat_fill.allow_one_on_two_in_three' => true]);
        $this->assertSame([$three], $offers());
    }

    public function test_weekly_place_that_makes_a_one_on_two_student_one_of_three_only_next_week_needs_the_switch(): void
    {
        $teacher = $this->teacher();
        $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH, 'one_on_three');
        $pair = $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH);
        DB::table('ClassSession')->where(['StudentClassID' => $pair, 'SessionDate' => '2026-06-10'])->update(['Status' => 'cancelled']);
        $newcomer = $this->student();
        $this->weekly($newcomer, $this->teacher(), 5, '18:00', self::ENGLISH, 'one_on_three');

        $this->assertNull($this->offerFor($this->plan(), $newcomer));
        config(['seat_fill.allow_one_on_two_in_three' => true]);
        $this->assertSame($teacher, $this->offerFor($this->plan(), $newcomer)['teacher_id'] ?? null);
    }

    public function test_student_with_another_lesson_then_is_not_offered(): void
    {
        [, , $newcomer] = $this->openMathSeat();
        $this->weekly($newcomer, $this->teacher(), 3, '19:00', self::ENGLISH);
        $this->assertNull($this->offerFor($this->plan(), $newcomer));
    }

    public function test_lesson_known_only_as_a_dated_schedule_row_also_blocks_the_student(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        foreach (['2026-06-10', '2026-06-17'] as $date) {
            DB::table('schedules')->insert([
                'student_id' => $newcomer, 'day_of_week' => 3, 'branch_id' => $this->campus, 'teacher_id' => $this->teacher(),
                'schedule_date' => $date, 'start_time' => '19:00', 'end_time' => '21:00', 'class_type' => 'one_on_two',
                'status' => 'scheduled', 'type' => 'extra', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $report = $this->plan();
        $this->assertNull($this->offerFor($report, $newcomer));
        $this->assertGreaterThan(0, $report['refused_by']['student_overlap']);
        $this->assertNotContains($teacher, array_column($report['suggestions'], 'teacher_id'));
    }

    public function test_teacher_due_at_another_campus_then_is_not_offered(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        $elsewhere = $this->campus();
        $this->weekly($this->student($elsewhere), $teacher, 3, '19:00', self::MATH, 'one_on_three', $elsewhere);

        $this->assertNull($this->offerFor($this->plan(), $newcomer));
    }

    public function test_one_on_one_is_never_shared(): void
    {
        $teacher = $this->teacher();
        $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH, 'one_on_one');
        $newcomer = $this->student();
        $this->weekly($newcomer, $this->teacher(), 5, '18:00', self::ENGLISH);
        $this->assertNull($this->offerFor($this->plan(), $newcomer));

        // A family that only ever bought one-on-one is not offered a shared seat either.
        $this->openMathSeat();
        $alone = $this->student();
        $this->weekly($alone, $this->teacher(), 2, '18:00', self::ENGLISH, 'one_on_one');
        $report = $this->plan();
        $this->assertNull($this->offerFor($report, $alone));
        $this->assertNotContains($teacher, array_column($report['suggestions'], 'teacher_id'));
        $this->assertNotEmpty($report['suggestions'], 'the shared seat itself is still offered');
    }

    public function test_trial_hold_takes_the_seat(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        foreach (['2026-06-10', '2026-06-17'] as $date) {
            DB::table('trial_holds')->insert(['campus_id' => $this->campus, 'teacher_id' => $teacher, 'hold_date' => $date,
                'start_time' => '18:00', 'end_time' => '20:00', 'status' => 'held', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertNull($this->offerFor($this->plan(), $newcomer));

        DB::table('trial_holds')->update(['status' => 'cancelled']);
        $this->assertNotNull($this->offerFor($this->plan(), $newcomer), 'a cancelled hold frees the seat');
    }

    public function test_director_notes_are_obeyed(): void
    {
        [, , $newcomer] = $this->openMathSeat();
        $note = ['campus_id' => $this->campus, 'student_id' => $newcomer];
        $id = DB::table('scheduling_notes')->insertGetId($note + ['kind' => 'unavailable', 'weekday' => 3, 'start_time' => '19:30', 'end_time' => '21:00']);
        $this->assertNull($this->offerFor($this->plan(), $newcomer));

        DB::table('scheduling_notes')->where('id', $id)->update(['removed_at' => now()]);
        $this->assertNotNull($this->offerFor($this->plan(), $newcomer), 'a removed note no longer counts');

        DB::table('scheduling_notes')->insert($note + ['kind' => 'fixed']);
        $this->assertNull($this->offerFor($this->plan(), $newcomer));
    }

    public function test_makeup_is_marked_as_owed_and_gone_once_the_lesson_was_replaced(): void
    {
        $teacher = $this->teacher();
        $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH);
        $student = $this->student();
        $course = $this->weekly($student, $this->teacher(), 1, '16:00', self::MATH);
        $leave = $this->lesson($course, '2026-06-05', '16:00', '18:00', 'leave');

        $offer = $this->offerFor($this->plan(), $student);
        $this->assertNotNull($offer);
        $this->assertSame(['makeup', 'owed', false, $teacher, $leave], [$offer['kind'], $offer['income'], $offer['weekly'], $offer['teacher_id'], $offer['source_id']]);

        // The system already added a lesson at the end of the course for this leave: nothing is owed.
        DB::table('ClassSession')->insert(['StudentClassID' => $course, 'SessionDate' => '2026-08-03', 'StartTime' => '16:00', 'EndTime' => '18:00',
            'Status' => 'scheduled', 'Note' => 'auto-extended-after-leave:ld=2026-06-05:ls='.$leave]);
        $this->assertSame(0, $this->plan()['needs']['makeup']);
    }

    public function test_paid_but_unscheduled_lessons_are_owed_and_only_for_students_still_coming(): void
    {
        $this->weekly($this->student(), $this->teacher(), 3, '18:00', self::MATH);
        $coming = $this->student();
        $this->weekly($coming, $this->teacher(), 5, '16:00', self::ENGLISH);
        $this->course($coming, $this->teacher(), self::MATH);
        $gone = $this->student();
        $this->course($gone, $this->teacher(), self::MATH);

        $report = $this->plan();
        $offer = $this->offerFor($report, $coming);
        $this->assertNotNull($offer);
        $this->assertSame(['unscheduled', 'owed', false], [$offer['kind'], $offer['income'], $offer['weekly']]);
        $this->assertNull($this->offerFor($report, $gone));
        $this->assertSame(1, $report['needs']['unscheduled']);
    }

    public function test_inquiry_is_offered_a_trial_only_at_a_time_the_family_asked_for(): void
    {
        [$teacher] = $this->openMathSeat();
        $inquiry = $this->inquiry();

        $trials = fn () => array_values(array_filter($this->plan()['suggestions'], fn ($s) => $s['kind'] === 'trial'));
        $found = $trials();
        $this->assertCount(1, $found);
        $this->assertSame(1, $found[0]['seats_left']);
        $this->assertContains('老師這堂共班課還有 1 個位子', $found[0]['reasons']);
        $this->assertSame([$teacher, 'trial', 'trial', null, $inquiry->id], [$found[0]['teacher_id'], $found[0]['class_type'], $found[0]['income'], $found[0]['student_id'], $found[0]['source_id']]);

        $inquiry->update(['preferred_slots' => ['週日上午']]);
        $this->assertSame([], $trials());
        $inquiry->update(['preferred_slots' => ['平日晚上'], 'status' => 'lost']);
        $this->assertSame([], $trials());
    }

    public function test_enrolling_after_a_trial_is_a_paid_weekly_seat_not_another_trial(): void
    {
        [$teacher] = $this->openMathSeat();
        $student = $this->student();
        $trial = $this->course($student, $this->teacher(), self::MATH, 'trial', ['trial_target_class_type' => 'one_on_two']);
        $this->lesson($trial, '2026-06-01', '18:00', '20:00', 'attended');

        $offer = $this->offerFor($this->plan(), $student);
        $this->assertNotNull($offer);
        $this->assertSame([$teacher, 'after_trial', 'one_on_two', true, 'paid_new'], [$offer['teacher_id'], $offer['kind'], $offer['class_type'], $offer['weekly'], $offer['income']]);
    }

    public function test_other_campuses_and_stopped_students_are_never_offered(): void
    {
        [, , $newcomer] = $this->openMathSeat();
        $elsewhere = $this->campus();
        $foreign = $this->student($elsewhere);
        $this->weekly($foreign, $this->teacher($elsewhere), 5, '18:00', self::ENGLISH, 'one_on_two', $elsewhere);
        $this->assertNull($this->offerFor($this->plan(), $foreign));

        foreach ([['status' => 'inactive'], ['status' => 'active', 'enable' => 0]] as $stopped) {
            $this->assertNotNull($this->offerFor($this->plan(), $newcomer));
            Student::query()->whereKey($newcomer)->update($stopped);
            $this->assertNull($this->offerFor($this->plan(), $newcomer));
            Student::query()->whereKey($newcomer)->update(['status' => 'active', 'enable' => 1]);
        }
    }

    public function test_campuses_of_one_site_share_students_and_no_student_is_offered_twice(): void
    {
        [, , $newcomer] = $this->openMathSeat();
        $twin = $this->campus();
        config(['perfflags.clash_exempt_campus_pairs' => $this->campus.'-'.$twin, 'seat_fill.campus_ids' => [$this->campus, $twin]]);
        $this->weekly($this->student($twin), $this->teacher($twin), 2, '18:00', self::MATH, 'one_on_two', $twin);

        $reports = app(SeatFillPlanner::class)->planCampuses([$this->campus, $twin], self::TODAY);
        $students = array_merge(...array_map(fn ($r) => array_column($r['suggestions'], 'student_id'), $reports));
        $this->assertContains($newcomer, $students);
        $this->assertSame(array_values(array_unique($students)), $students);
    }

    public function test_last_seat_of_a_teacher_shared_by_two_campuses_of_one_site_is_offered_once(): void
    {
        $twin = $this->campus();
        config(['perfflags.clash_exempt_campus_pairs' => $this->campus.'-'.$twin, 'seat_fill.campus_ids' => [$this->campus, $twin]]);
        $teacher = $this->teacher();
        $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH, 'one_on_three');
        $this->weekly($this->student($twin), $teacher, 3, '18:00', self::MATH, 'one_on_three', $twin);
        foreach (range(1, 4) as $ignored) {
            $this->weekly($this->student(), $this->teacher(), 5, '18:00', self::ENGLISH, 'one_on_three');
        }

        $reports = app(SeatFillPlanner::class)->planCampuses([$this->campus, $twin], self::TODAY);
        $offers = array_filter(array_merge(...array_column($reports, 'suggestions')), fn ($s) => $s['teacher_id'] === $teacher);
        $this->assertCount(1, $offers);
    }

    public function test_refused_proposal_is_dropped_and_counted(): void
    {
        $room = (int) DB::table('rooms')->insertGetId(['campus_id' => $this->campus, 'name' => 'R1', 'capacity' => 4, 'created_at' => now(), 'updated_at' => now()]);
        [$teacher, , $newcomer] = $this->openMathSeat($room);
        // Another teacher with one student in the same room: two teachers and two students fill four places.
        $this->weekly($this->student(), $this->teacher(), 3, '18:00', self::MATH, 'one_on_one', null, $room);

        $report = $this->plan();
        $this->assertNull($this->offerFor($report, $newcomer));
        $this->assertGreaterThan(0, $report['refused_by']['room_capacity']);
        $this->assertGreaterThan(0, $report['refused']);

        DB::table('rooms')->where('id', $room)->update(['capacity' => 5]);
        $offer = $this->offerFor($this->plan(), $newcomer);
        $this->assertNotNull($offer);
        $this->assertSame([$teacher, $room, true], [$offer['teacher_id'], $offer['room_id'], $offer['room_checked']]);
    }

    public function test_at_most_five_a_lesson_day_with_one_per_student_and_one_per_seat(): void
    {
        foreach ([2 => self::MATH, 4 => self::ENGLISH] as $weekday => $subject) {
            foreach (['13:00', '15:00', '17:00', '19:00', '13:00', '15:00', '17:00', '19:00'] as $start) {
                $this->weekly($this->student(), $this->teacher(), $weekday, $start, $subject, 'one_on_three');
            }
        }
        $report = $this->plan();
        $suggestions = $report['suggestions'];
        $this->assertSame(['2026-06-09', '2026-06-11', '2026-06-16'], $report['lesson_days']);
        $this->assertSame(['2026-06-09' => 5, '2026-06-11' => 5], array_count_values(array_column($suggestions, 'date')));
        $this->assertCount(10, array_unique(array_column($suggestions, 'student_id')));
        $this->assertCount(10, array_unique(array_map(fn ($s) => $s['teacher_id'].'|'.$s['weekday'].'|'.$s['start_time'], $suggestions)));
        $this->assertPassesGuard($suggestions);

        $tomorrow = app(SeatFillPlanner::class)->plan($this->campus, self::TODAY, [], 1);
        $this->assertSame(['2026-06-09'], $tomorrow['lesson_days']);
        $this->assertSame(['2026-06-09' => 5], array_count_values(array_column($tomorrow['suggestions'], 'date')));
    }

    public function test_recent_trials_come_first_newest_first_and_older_ones_are_dropped(): void
    {
        [, , $newcomer] = $this->openMathSeat(); // one seat a week, and a classmate who could add maths
        $trials = [];
        foreach (['2026-06-01', '2026-06-05'] as $date) {
            $course = $this->course($this->student(), $this->teacher(), self::MATH, 'trial', ['trial_target_class_type' => 'one_on_two']);
            $trials[$date] = [(int) DB::table('StudentClass')->where('ID', $course)->value('StudentID'), $this->lesson($course, $date, '10:00', '12:00', 'attended')];
        }
        $asked = $this->inquiry(); // a family that would like the very same evening
        $first = fn (): ?int => $this->plan()['suggestions'][0]['student_id'] ?? null;
        $this->assertSame($trials['2026-06-05'][0], $first());
        DB::table('ClassSession')->where('id', $trials['2026-06-05'][1])->update(['SessionDate' => '2026-05-24']);
        $this->assertSame($trials['2026-06-01'][0], $first());
        DB::table('ClassSession')->where('id', $trials['2026-06-01'][1])->update(['SessionDate' => '2026-05-24']);
        $this->assertSame([null, $asked->id], [$first(), $this->plan()['suggestions'][0]['source_id']]);
        $asked->delete();
        $this->assertSame($newcomer, $first());
        $this->assertSame(0, $this->plan()['needs']['after_trial']);
    }

    public function test_lessons_already_agreed_on_take_at_most_two_of_the_five(): void
    {
        foreach (['13:00', '15:00', '17:00', '19:00', '13:00', '15:00'] as $start) {
            $this->weekly($this->student(null, 9), $this->teacher(), 2, $start, self::MATH, 'one_on_three');
        }
        foreach (range(1, 6) as $n) {
            $student = $this->student(null, 9);
            $this->weekly($student, $this->teacher(), 6, '18:00', self::MATH, 'one_on_one');
            $n > 3 ? $this->lesson($this->course($student, $this->teacher(), self::MATH, 'one_on_three', ['ScheduleMode' => 'count']), '2026-06-04', '10:00', '12:00', 'leave')
                : $this->course($student, $this->teacher(), self::MATH, 'one_on_three', ['Charge' => $n * 1000]);
        }
        $agreed = fn (): int => count(array_filter(app(SeatFillPlanner::class)->plan($this->campus, self::TODAY, [], 1)['suggestions'], fn ($s) => in_array($s['kind'], ['makeup', 'unscheduled'], true)));
        $this->assertSame(2, $agreed());
        config(['seat_fill.agreed_per_day' => 4]);
        $this->assertSame(4, $agreed());
    }

    public function test_night_after_night_nobody_is_called_again_too_soon(): void
    {
        config(['seat_fill.repeat_days' => 14]);
        foreach (range(1, 6) as $weekday) {
            $this->weekly($this->student(), $this->teacher(), $weekday, '18:00', $weekday % 2 ? self::MATH : self::ENGLISH, 'one_on_three');
            foreach ([self::MATH, self::ENGLISH] as $subject) {
                $this->weekly($this->student(), $this->teacher(), $weekday, '14:00', $subject, 'one_on_three');
                $this->weekly($this->student(), $this->teacher(), $weekday, '16:00', $subject);
            }
        }
        // Six packages that ran out last week, and three students who tried maths in the first days of the run.
        foreach (range(1, 6) as $weekday) {
            $teacher = $this->teacher();
            $this->weekly($this->student(), $teacher, $weekday, '16:00', self::MATH);
            $course = $this->weekly($this->student(), $teacher, $weekday, '16:00', self::MATH);
            $this->runOut($course, '2026-06-14');
        }
        $tried = [];
        foreach (['2026-06-05', '2026-06-09', '2026-06-12'] as $date) {
            $tried[] = $student = $this->student();
            $course = $this->course($student, $this->teacher(), self::MATH, 'trial', ['trial_target_class_type' => 'one_on_three']);
            $this->lesson($course, $date, '10:00', '12:00', 'attended');
        }
        $this->inquiry(['created_at' => '2026-06-09 12:00:00']);

        $last = $kinds = $renewals = [];
        foreach (range(0, 24) as $night) {
            $asOf = Carbon::parse(self::TODAY)->addDays($night)->toDateString();
            Carbon::setTestNow(Carbon::parse($asOf.' 05:00:00', 'Asia/Taipei'));
            foreach (app(SeatFillPlanner::class)->plan($this->campus, $asOf)['suggestions'] as $s) {
                $kinds[$s['kind']] = ($kinds[$s['kind']] ?? 0) + 1;
                foreach (array_filter(['s'.$s['student_id'], $s['ask_first_student_id'] ? 's'.$s['ask_first_student_id'] : null, $s['student_id'] ? null : 'i'.$s['source_id']], fn ($who) => $who !== null && $who !== 's') as $who) {
                    if ($who === 's'.$s['ask_first_student_id']) {
                        // The one call about renewing goes by the last lesson, not by the ordinary turns.
                        $this->assertArrayNotHasKey($who, $renewals, "$who on $asOf");
                        $renewals[$who] = $night;
                        continue;
                    }
                    $this->assertGreaterThanOrEqual($s['kind'] === 'after_trial' ? 2 : 14, $night - ($last[$who] ?? -99), "$who on $asOf");
                    $last[$who] = $night;
                }
            }
        }
        $this->assertGreaterThan(5, $kinds['after_trial']);
        $this->assertGreaterThan(5, $kinds['add_subject']);
        $this->assertSame(2, $kinds['trial'], 'the day after the family asked, and two weeks later');
        foreach ($tried as $student) {
            $this->assertArrayHasKey('s'.$student, $last);
        }
    }

    public function test_student_who_may_renew_two_places_is_asked_once(): void
    {
        $lapsed = $this->student();
        foreach ([3, 4] as $weekday) {
            $teacher = $this->teacher();
            $this->weekly($this->student(), $teacher, $weekday, '18:00', self::MATH);
            $course = $this->weekly($lapsed, $teacher, $weekday, '18:00', self::MATH);
            DB::table('ClassSession')->where('StudentClassID', $course)->where('SessionDate', '>=', self::TODAY)->delete();
            DB::table('StudentClass')->where('ID', $course)->update(['Stop' => 1, 'RemainingSessions' => 0]);
            $this->weekly($this->student(), $this->teacher(), 5, '18:00', self::ENGLISH);
        }
        $this->assertSame([$lapsed], array_values(array_filter(array_column($this->plan()['suggestions'], 'ask_first_student_id'))));
    }

    public function test_seat_waiting_for_a_renewal_is_listed_only_on_the_morning_that_student_is_to_be_asked(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        $lapsed = $this->student();
        $this->runOut($this->weekly($lapsed, $teacher, 3, '18:00', self::MATH)); // last lesson on 06-03
        config(['seat_fill.repeat_days' => 16]);
        $asked = [];
        foreach (range(0, 7) as $days) {
            $newcomer = $this->withTurnAfter($newcomer, $days);
            $date = Carbon::parse(self::TODAY)->addDays($days)->toDateString();
            Carbon::setTestNow(Carbon::parse($date.' 05:00:00', 'Asia/Taipei'));
            $report = app(SeatFillPlanner::class)->plan($this->campus, $date);
            $asked[$date] = $this->offerFor($report, $newcomer)['ask_first_student_id'] ?? null;
            $this->assertNull($this->offerFor($report, $lapsed), 'asked about renewing, not about one more subject');
        }
        $this->assertSame(['2026-06-09' => $lapsed], array_filter($asked));
    }

    public function test_place_of_a_student_who_renewed_or_is_fixed_is_not_given_away(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        $regular = $this->student();
        $this->runOut($this->weekly($regular, $teacher, 3, '18:00', self::MATH));
        $this->assertSame($regular, $this->offerFor($this->plan(), $newcomer)['ask_first_student_id'] ?? null);
        DB::table('scheduling_notes')->insert(['campus_id' => $this->campus, 'student_id' => $regular, 'kind' => 'fixed']);
        $this->assertNull($this->offerFor($this->plan(), $newcomer));
        DB::table('scheduling_notes')->delete();

        $renewed = $this->course($regular, $teacher, self::MATH, 'one_on_two', ['Charge' => 20000, 'Paid' => 1]);
        $this->assertNull($this->offerFor($this->plan(), $newcomer));
        $back = $this->offerFor($this->plan(), $regular);
        $this->assertSame(['unscheduled', $teacher, null], [$back['kind'] ?? null, $back['teacher_id'] ?? null, $back['ask_first_student_id'] ?? null], 'the regular may have the old place back');
        config(['seat_fill.allow_one_on_two_in_three' => true]);
        $this->assertNull($this->offerFor($this->plan(), $newcomer), 'a lesson for two has no third place, whatever the switch says');
        DB::table('StudentClass')->where('StudentID', $newcomer)->update(['ClassType' => 'one_on_three']);
        $this->assertNotNull($this->offerFor($this->plan(), $newcomer));
        config(['seat_fill.allow_one_on_two_in_three' => false]);
        $this->assertNull($this->offerFor($this->plan(), $newcomer), 'the two who bought one-on-two would become three');

        // In a group of three there is room for both.
        DB::table('StudentClass')->whereIn('StudentID', [$regular, $newcomer, DB::table('StudentClass')->where('TeacherID', $teacher)->orderBy('ID')->value('StudentID')])->update(['ClassType' => 'one_on_three']);
        DB::table('StudentClass')->where('ID', $renewed)->update(['ClassType' => 'one_on_one']); // so that only the newcomer is looked for
        $offer = $this->offerFor($this->plan(), $newcomer);
        $this->assertSame([$teacher, false], [$offer['teacher_id'] ?? null, $offer['held_for_renewal'] ?? null]);
    }

    public function test_a_former_regular_with_lessons_left_can_take_the_old_seat_back(): void
    {
        [$teacher] = $this->openMathSeat();
        $former = $this->student();
        $course = $this->weekly($former, $teacher, 3, '18:00', self::MATH);
        DB::table('ClassSession')->where('StudentClassID', $course)->where('SessionDate', '>=', self::TODAY)->delete();
        DB::table('StudentClass')->where('ID', $course)->update(['week' => null, 'time' => null]); // no standing time any more
        Student::query()->whereKeyNot($former)->update(['enable' => 0]);
        $offer = $this->offerFor($this->plan(), $former);
        $this->assertSame(['unscheduled', $teacher, false, null], [$offer['kind'] ?? null, $offer['teacher_id'] ?? null, $offer['held_for_renewal'] ?? null, $offer['ask_first_student_id'] ?? null]);
    }

    public function test_seat_freed_by_one_leave_goes_only_to_a_one_off_lesson(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        $absent = $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH);
        $this->assertNull($this->offerFor($this->plan(), $newcomer), 'the lesson is full');

        DB::table('ClassSession')->where(['StudentClassID' => $absent, 'SessionDate' => '2026-06-10'])->update(['Status' => 'leave']);
        $this->assertNull($this->offerFor($this->plan(), $newcomer), 'a weekly place is not free, only one evening is');

        $owed = $this->student();
        $course = $this->weekly($owed, $this->teacher(), 4, '16:00', self::MATH, 'one_on_two');
        $this->lesson($course, '2026-06-05', '16:00', '18:00', 'leave');
        // Fill the other maths lessons, so only the freed evening is left for the makeup.
        $other = (int) DB::table('StudentClass')->where('ID', $course)->value('TeacherID');
        $this->weekly($this->student(), $other, 4, '16:00', self::MATH);
        $report = $this->plan();
        $offer = $this->offerFor($report, $owed);
        $this->assertNotNull($offer);
        $this->assertSame([$teacher, '2026-06-10', 'makeup', 'owed', false, true],
            [$offer['teacher_id'], $offer['date'], $offer['kind'], $offer['income'], $offer['weekly'], $offer['freed_by_leave']]);
        $this->assertPassesGuard($report['suggestions']);
    }

    public function test_seat_of_a_student_who_has_not_renewed_yet_comes_last_and_says_to_ask_first(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        $lapsed = $this->student();
        $course = $this->weekly($lapsed, $teacher, 3, '18:00', self::MATH);
        // The package ran out last week: nothing booked any more, and the contract is already stopped.
        DB::table('ClassSession')->where('StudentClassID', $course)->where('SessionDate', '>=', self::TODAY)->delete();
        DB::table('StudentClass')->where('ID', $course)->update(['Stop' => 1, 'RemainingSessions' => 0]);

        $offer = $this->offerFor($this->plan(), $newcomer);
        $this->assertNotNull($offer);
        $this->assertSame([$teacher, true, [$lapsed]], [$offer['teacher_id'], $offer['held_for_renewal'], $offer['renewal_student_ids']]);
        $this->assertStringContainsString('續課', implode('', $offer['reasons']));
        $this->assertSame($lapsed, $offer['ask_first_student_id']);
        Artisan::call('seat-fill:plan');
        $this->assertStringContainsString("先問學生 #$lapsed 續課，不續再問 學生 #$newcomer", Artisan::output());

        // A student who left is not asked at all; the seat is simply free.
        Student::query()->whereKey($lapsed)->update(['status' => 'inactive']);
        $offer = $this->offerFor($this->plan(), $newcomer);
        $this->assertSame([$teacher, false, null], [$offer['teacher_id'] ?? null, $offer['held_for_renewal'], $offer['ask_first_student_id']]);
        Student::query()->whereKey($lapsed)->update(['status' => 'active']);

        // A seat nobody is waiting for goes first, even though it is a day later.
        $free = $this->teacher();
        $this->weekly($this->student(), $free, 4, '18:00', self::MATH);
        $offer = $this->offerFor($this->plan(), $newcomer);
        $this->assertSame([$free, false, []], [$offer['teacher_id'], $offer['held_for_renewal'], $offer['renewal_student_ids']]);

        // Someone who left more than two weeks ago is not waited for.
        DB::table('ClassSession')->where('StudentClassID', $course)->where('SessionDate', '>', '2026-05-20')->delete();
        $held = array_filter($this->plan()['suggestions'], fn ($s) => $s['held_for_renewal']);
        $this->assertSame([], $held);
    }

    public function test_lesson_given_to_a_substitute_is_no_open_seat_with_the_usual_teacher(): void
    {
        [$teacher, $regular, $newcomer] = $this->openMathSeat();
        $course = (int) DB::table('StudentClass')->where(['StudentID' => $regular, 'TeacherID' => $teacher])->value('ID');
        $substitute = $this->teacher();
        foreach (['2026-06-10', '2026-06-17'] as $date) {
            $row = ['student_id' => $regular, 'student_course_id' => $course, 'teacher_id' => $teacher, 'branch_id' => $this->campus, 'schedule_date' => $date,
                'day_of_week' => 3, 'start_time' => '18:00', 'end_time' => '20:00', 'class_type' => 'one_on_two', 'status' => 'scheduled', 'type' => 'normal'];
            $anchor = DB::table('schedules')->insertGetId($row);
            DB::table('schedules')->insert(['teacher_id' => $substitute, 'original_schedule_id' => $anchor, 'original_schedule_date' => $date, 'original_start_time' => '18:00'] + $row);
        }
        $report = $this->plan();
        $this->assertNotContains($teacher, array_column($report['suggestions'], 'teacher_id'));
        $this->assertNull($this->offerFor($report, $newcomer), 'a substitute is no weekly teacher');
    }

    public function test_lesson_moved_there_once_is_no_weekly_place(): void
    {
        $teacher = $this->teacher();
        $course = $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH);
        DB::table('ClassSession')->where('StudentClassID', $course)->where('SessionDate', '>', '2026-06-10')->update(['StartTime' => '13:00', 'EndTime' => '15:00']);
        DB::table('ClassSession')->where('StudentClassID', $course)->where('SessionDate', '<', '2026-06-10')->update(['StartTime' => '13:00', 'EndTime' => '15:00']);
        $newcomer = $this->student();
        $this->weekly($newcomer, $this->teacher(), 5, '18:00', self::ENGLISH);

        $offer = $this->offerFor($this->plan(), $newcomer);
        $this->assertNotNull($offer);
        $this->assertSame(['2026-06-17', '13:00'], [$offer['date'], $offer['start_time']]);
    }

    public function test_student_who_moved_to_another_weekday_is_not_waited_for(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        $student = $this->student();
        $moved = $this->weekly($student, $teacher, 3, '18:00', self::MATH);
        // From this week on the family comes on Saturdays: those lessons are booked.
        DB::table('ClassSession')->where('StudentClassID', $moved)->where('SessionDate', '>=', self::TODAY)->update(['SessionDate' => DB::raw('DATE_ADD(SessionDate, INTERVAL 3 DAY)')]);
        DB::table('StudentClass')->where('ID', $moved)->update(['week' => 6]);
        DB::table('scheduling_notes')->insert(['campus_id' => $this->campus, 'student_id' => $newcomer, 'kind' => 'unavailable', 'weekday' => 6]);

        $offer = $this->offerFor($this->plan(), $newcomer);
        $this->assertNotNull($offer);
        $this->assertSame([$teacher, 3, false, []], [$offer['teacher_id'], $offer['weekday'], $offer['held_for_renewal'], $offer['renewal_student_ids']]);
        $this->assertStringNotContainsString('續課', implode('', $offer['reasons']));

        // Booked Saturdays of another subject say nothing about maths on Wednesdays.
        $maths = $this->course($student, $teacher, self::MATH, 'one_on_two', ['Stop' => 1]);
        DB::table('ClassSession')->where('StudentClassID', $moved)->where('SessionDate', '<', self::TODAY)->update(['StudentClassID' => $maths]);
        DB::table('StudentClass')->where('ID', $moved)->update(['SubjectID' => self::ENGLISH]);
        $this->assertSame([$student], $this->offerFor($this->plan(), $newcomer)['renewal_student_ids'] ?? null);
    }

    public function test_last_lesson_of_the_only_classmate_is_no_weekly_place(): void
    {
        [$teacher, $regular, $newcomer] = $this->openMathSeat();
        $course = (int) DB::table('StudentClass')->where('StudentID', $regular)->value('ID');
        DB::table('ClassSession')->where('StudentClassID', $course)->where('SessionDate', '>', '2026-06-10')->delete();
        $this->assertNull($this->offerFor($this->plan(), $newcomer), 'from next week on the newcomer would sit alone');

        $asked = $this->inquiry();
        $trial = collect($this->plan()['suggestions'])->firstWhere('source_id', $asked->id);
        $this->assertSame([$teacher, '2026-06-10', false], [$trial['teacher_id'] ?? null, $trial['date'] ?? null, $trial['weekly'] ?? null], 'one evening is still free');
    }

    public function test_teacher_must_have_taught_the_subject_at_that_school_stage(): void
    {
        $teacher = $this->teacher();
        $this->weekly($this->student(null, 8), $teacher, 3, '18:00', self::ENGLISH);
        $newcomer = $this->student(null, 8);
        $this->weekly($newcomer, $this->teacher(), 5, '18:00', self::ENGLISH);
        $this->weekly($this->student(null, 8), $this->teacher(), 4, '18:00', self::MATH, 'one_on_one');
        $this->assertNull($this->offerFor($this->plan(), $newcomer), 'never taught maths');

        $pupil = $this->student(null, 2);
        $this->weekly($pupil, $teacher, 1, '18:00', self::MATH, 'one_on_one');
        $this->assertNull($this->offerFor($this->plan(), $newcomer), 'taught maths to 小二 only');

        Student::query()->whereKey($pupil)->update(['ClassID' => 7]);
        $offer = $this->offerFor($this->plan(), $newcomer);
        $this->assertSame([$teacher, self::MATH], [$offer['teacher_id'] ?? null, $offer['subject_id'] ?? null]);
    }

    public function test_primary_and_senior_high_do_not_share_a_lesson_unless_allowed(): void
    {
        $teacher = $this->teacher();
        $child = $this->student(null, 4);
        $this->weekly($child, $teacher, 3, '18:00', self::MATH);
        foreach ([8, 11] as $grade) {
            $this->weekly($this->student(null, $grade), $teacher, 1, '18:00', self::MATH, 'one_on_one');
        }
        $newcomer = $this->student(null, 11);
        $this->weekly($newcomer, $this->teacher(), 5, '18:00', self::ENGLISH);
        $offered = fn () => $this->offerFor($this->plan(), $newcomer)['teacher_id'] ?? null;
        $this->assertNull($offered(), '高二 beside 小四');

        config(['seat_fill.max_stage_gap' => 2]);
        $this->assertSame($teacher, $offered());

        config(['seat_fill.max_stage_gap' => 1]);
        Student::query()->whereKey($child)->update(['ClassID' => 9]);
        $this->assertSame($teacher, $offered(), '高二 beside 國三');
        Student::query()->whereKey($child)->update(['ClassID' => 4]);
        Student::query()->whereKey($newcomer)->update(['ClassID' => 8]);
        // English is what this student takes; a peer has to take maths for it to be suggested.
        $this->assertSame($teacher, $offered(), '國二 beside 小四');
    }

    public function test_classmate_who_only_misses_this_week_still_counts_for_the_stage_rule(): void
    {
        $teacher = $this->teacher();
        $this->weekly($this->student(null, 11), $teacher, 3, '18:00', self::MATH, 'one_on_three');
        $child = $this->student(null, 4);
        $course = $this->weekly($child, $teacher, 3, '18:00', self::MATH, 'one_on_three');
        $newcomer = $this->student(null, 11);
        $this->weekly($newcomer, $this->teacher(), 5, '18:00', self::ENGLISH, 'one_on_three');
        DB::table('ClassSession')->where(['StudentClassID' => $course, 'SessionDate' => '2026-06-10'])->update(['Status' => 'cancelled']);
        $this->assertNull($this->offerFor($this->plan(), $newcomer));
        Student::query()->whereKey($child)->update(['ClassID' => 10]);
        $this->assertSame($teacher, $this->offerFor($this->plan(), $newcomer)['teacher_id'] ?? null);
    }

    public function test_makeup_is_not_offered_on_the_day_of_the_leave_itself(): void
    {
        $this->weekly($this->student(), $this->teacher(), 3, '18:00', self::MATH);
        $student = $this->student();
        $course = $this->weekly($student, $this->teacher(), 1, '16:00', self::MATH, 'one_on_two', null, null, 90);
        $this->lesson($course, '2026-06-10', '14:00', '16:00', 'leave');
        $offer = $this->offerFor($this->plan(), $student);
        $this->assertSame(['makeup', '2026-06-17'], [$offer['kind'] ?? null, $offer['date'] ?? null]);
    }

    public function test_note_without_hours_blocks_the_whole_day_and_one_until_midnight_the_evening(): void
    {
        [, , $newcomer] = $this->openMathSeat();
        $id = DB::table('scheduling_notes')->insertGetId(['campus_id' => $this->campus, 'student_id' => $newcomer, 'kind' => 'unavailable', 'weekday' => 3]);
        $this->assertNull($this->offerFor($this->plan(), $newcomer));
        DB::table('scheduling_notes')->where('id', $id)->update(['start_time' => '19:00', 'end_time' => '00:00']);
        $this->assertNull($this->offerFor($this->plan(), $newcomer));
        DB::table('scheduling_notes')->where('id', $id)->update(['start_time' => '00:00', 'end_time' => '17:00']);
        $this->assertNotNull($this->offerFor($this->plan(), $newcomer));
    }

    public function test_lessons_that_run_until_midnight_still_block_and_are_never_offered(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        $dates = fn (): array => array_column($this->plan()['suggestions'], 'date', 'student_id');
        $this->assertSame('2026-06-10', $dates()[$newcomer] ?? null);

        $lesson = $this->lesson($this->course($newcomer, $this->teacher(), self::ENGLISH), '2026-06-10', '19:00', '00:00', 'scheduled');
        $this->assertNotSame('2026-06-10', $dates()[$newcomer] ?? null, 'the student is busy that evening');
        DB::table('ClassSession')->where('id', $lesson)->delete();

        $lesson = $this->lesson($this->course($this->student(), $teacher, self::ENGLISH, 'one_on_one'), '2026-06-10', '19:00', '00:00', 'scheduled');
        $this->assertNotContains('2026-06-10', $dates(), 'the teacher is alone with another student');
        DB::table('ClassSession')->where('id', $lesson)->delete();

        DB::table('ClassSession')->where('StartTime', '18:00')->update(['StartTime' => '22:00', 'EndTime' => '00:00']);
        $this->assertSame([0, []], [$this->plan()['open_seats'], $dates()]);
    }

    public function test_one_on_two_student_who_may_renew_is_asked_before_a_third_student_comes(): void
    {
        [$teacher] = $this->openMathSeat();
        $former = $this->student();
        $lapsed = $this->weekly($former, $teacher, 3, '18:00', self::MATH);
        DB::table('ClassSession')->where('StudentClassID', $lapsed)->where('SessionDate', '>=', self::TODAY)->delete();
        DB::table('StudentClass')->where('ID', $lapsed)->update(['Stop' => 1]);
        $three = $this->student();
        $this->weekly($three, $this->teacher(), 4, '16:00', self::ENGLISH, 'one_on_three');
        Student::query()->whereKeyNot([$three, $former])->update(['enable' => 0]);

        $this->assertTrue($this->offerFor($this->plan(), $three)['held_for_renewal'] ?? null);
        config(['seat_fill.allow_one_on_two_in_three' => true]);
        $this->assertFalse($this->offerFor($this->plan(), $three)['held_for_renewal'] ?? null);
    }

    public function test_one_seat_seen_through_two_staggered_lessons_is_offered_once(): void
    {
        $teacher = $this->teacher();
        $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH, 'one_on_three');
        $this->weekly($this->student(), $teacher, 3, '18:30', self::MATH, 'one_on_three');
        foreach (range(1, 4) as $ignored) {
            $this->weekly($this->student(), $this->teacher(), 5, '18:00', self::ENGLISH, 'one_on_three');
        }
        $suggestions = $this->plan()['suggestions'];
        $this->assertCount(1, array_filter($suggestions, fn ($s) => $s['teacher_id'] === $teacher));
        $this->assertNoClash($suggestions, 'staggered');
    }

    public function test_command_is_read_only_and_quiet_when_switched_off(): void
    {
        [, , $newcomer] = $this->openMathSeat();
        $written = [];
        DB::listen(function ($query) use (&$written): void {
            if (preg_match('/^\s*\(?\s*(select|show|set)\b/i', $query->sql) !== 1) {
                $written[] = $query->sql;
            }
        });
        $this->assertSame(0, Artisan::call('seat-fill:plan', ['--campus' => $this->campus, '--date' => self::TODAY, '--json' => true]));
        $reports = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $reports);
        $this->assertContains($newcomer, array_column($reports[0]['suggestions'], 'student_id'));
        $this->assertSame([], $written);
        $this->assertSame(0, Artisan::call('seat-fill:plan', ['--days' => 1, '--json' => true]));
        $this->assertCount(1, json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)[0]['lesson_days']);
        $this->assertSame(2, Artisan::call('seat-fill:plan', ['--days' => 0]));

        $this->assertSame(2, Artisan::call('seat-fill:plan', ['--date' => '2026-06-01']));
        config(['seat_fill.enabled' => false]);
        $this->assertSame(0, Artisan::call('seat-fill:plan', ['--json' => true]));
        $this->assertSame([], json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_plain_text_names_each_kind_of_income_and_never_calls_an_unpaid_lesson_repayment(): void
    {
        $this->weekly($this->student(), $this->teacher(), 3, '18:00', self::MATH);
        $student = $this->student();
        $this->weekly($student, $this->teacher(), 5, '16:00', self::ENGLISH);
        $course = $this->course($student, $this->teacher(), self::MATH, 'one_on_two', ['Charge' => 20000]);
        $line = function () use ($student): string {
            $this->assertSame(0, Artisan::call('seat-fill:plan'));

            return (string) collect(explode("\n", Artisan::output()))->first(fn (string $text) => str_contains($text, "學生 #$student"));
        };
        $this->assertStringContainsString('（還沒入帳）', $line());
        $this->assertStringNotContainsString('還課', $line());
        DB::table('StudentClass')->where('ID', $course)->update(['Paid' => 1]);
        $this->assertStringContainsString('（還課）', $line());
    }

    public function test_night_run_is_registered_only_when_switched_on(): void
    {
        $registered = function (): bool {
            $schedule = new Schedule('Asia/Taipei');
            $kernel = app(\App\Console\Kernel::class);
            (new \ReflectionMethod($kernel, 'schedule'))->invoke($kernel, $schedule);

            return collect($schedule->events())->contains(fn ($event) => str_contains((string) $event->command, 'seat-fill:plan'));
        };
        $this->assertTrue($registered());
        config(['seat_fill.enabled' => false]);
        $this->assertFalse($registered());
    }

    public function test_random_timetables_never_yield_a_clash(): void
    {
        $offered = 0;
        foreach (range(1, 20) as $seed) {
            mt_srand($seed);
            $this->lessons = [];
            $this->campus = $this->campus();
            $elsewhere = $this->campus();
            $this->turnOn($this->campus);
            $teachers = array_map(fn () => $this->teacher(), range(1, 4));
            $rooms = [null, (int) DB::table('rooms')->insertGetId(['campus_id' => $this->campus, 'name' => 'S'.$seed, 'capacity' => mt_rand(3, 6), 'created_at' => now(), 'updated_at' => now()])];
            foreach (range(1, 14) as $ignored) {
                $away = mt_rand(1, 10) === 1;
                $student = $this->student($away ? $elsewhere : $this->campus, mt_rand(7, 9));
                foreach (range(1, mt_rand(1, 2)) as $subject) {
                    $type = ['one_on_one', 'one_on_two', 'one_on_two', 'one_on_three', 'one_on_three'][mt_rand(0, 4)];
                    $start = sprintf('%02d:%s', mt_rand(13, 19), mt_rand(0, 1) ? '00' : '30');
                    $this->weekly($student, $teachers[mt_rand(0, 3)], mt_rand(1, 6), $start, $subject, $type,
                        $away ? $elsewhere : $this->campus, $away ? null : $rooms[mt_rand(0, 1)], [90, 120][mt_rand(0, 1)]);
                }
            }
            $this->randomLeaves(12);

            $suggestions = $this->plan()['suggestions'];
            $offered += count($suggestions);
            $this->assertPassesGuard($suggestions);
            $this->assertNoClash($suggestions, "seed $seed");
        }
        $this->assertGreaterThan(60, $offered, 'the run must really offer seats, or it proves nothing');
    }

    private function randomLeaves(int $count): void
    {
        foreach ((array) array_rand($this->lessons, $count) as $i) {
            $lesson = $this->lessons[$i];
            DB::table('ClassSession')->where(['StudentClassID' => $lesson['course'], 'SessionDate' => $lesson['date']])->update(['Status' => 'leave']);
            unset($this->lessons[$i]);
        }
    }

    /** @param list<array<string, mixed>> $suggestions */
    private function assertPassesGuard(array $suggestions): void
    {
        foreach ($suggestions as $s) {
            $guard = new ScheduleGuardService();
            $payload = ['teacher_id' => $s['teacher_id'], 'branch_id' => $s['campus_id'], 'class_type' => $s['class_type'], 'room_id' => $s['room_id']];
            $time = ['start_time' => $s['start_time'], 'end_time' => $s['end_time']];
            $this->assertSame([], $guard->validateScheduleOccurrence($payload + $time + ['schedule_date' => $s['date']]));
            if ($s['weekly']) {
                $this->assertSame([], $guard->validateRecurringCourse($payload + ['start_date' => $s['date'], 'slots' => [$time + ['day_of_week' => $s['weekday']]]]));
            }
            if ($s['student_id'] !== null) {
                $course = new StudentClass(['StudentID' => $s['student_id']]);
                $this->assertNull($guard->studentOverlapConflict($course, $s['date'], $s['start_time'], $s['end_time']));
            }
        }
    }

    /**
     * Knows nothing of the guard: puts all suggestions into the invented timetable together and looks at who is present when.
     *
     * @param list<array<string, mixed>> $suggestions
     */
    private function assertNoClash(array $suggestions, string $label): void
    {
        $all = $this->lessons;
        foreach ($suggestions as $s) {
            foreach ($s['weekly'] ? range(0, 2) : [0] as $week) {
                $all[] = ['course' => 0, 'first' => $week === 0, 'student' => $s['student_id'], 'teacher' => $s['teacher_id'], 'campus' => $s['campus_id'], 'type' => $s['class_type'],
                    'date' => Carbon::parse($s['date'])->addWeeks($week)->toDateString(), 'start' => $s['start_time'], 'end' => $s['end_time']];
            }
        }
        $limits = ['one_on_one' => 1, 'one_on_two' => 2, 'one_on_three' => 3];
        foreach (array_filter($all, fn ($l) => $l['course'] === 0) as $new) {
            $sameTime = array_filter($all, fn ($l) => $l['date'] === $new['date'] && $l['start'] < $new['end'] && $l['end'] > $new['start']);
            $this->assertCount(1, array_filter($sameTime, fn ($l) => $l['student'] === $new['student']), "$label: student in two places");
            $beside = array_filter($sameTime, fn ($l) => $l['teacher'] === $new['teacher']);
            if ($new['first']) {
                $this->assertGreaterThan(1, count($beside), "$label: the newcomer sits alone, so this was no open seat");
            }
            $this->assertSame([$new['campus']], array_values(array_unique(array_column($beside, 'campus'))), "$label: teacher in two campuses");
            $this->assertNotContains('one_on_one', array_column($beside, 'type'), "$label: one-on-one shared");
            foreach (array_column($beside, 'start') as $begins) {
                $moment = max($begins, $new['start']);
                $present = array_filter($beside, fn ($l) => $l['start'] <= $moment && $l['end'] > $moment);
                $people = count(array_unique(array_column($present, 'student')));
                $this->assertLessThanOrEqual($limits[$new['type']], $people, "$label: too many students");
                $this->assertFalse($people > 2 && in_array('one_on_two', array_column($present, 'type'), true), "$label: a one-on-two student in a group of three");
            }
        }
    }

    /** @return array<string, mixed> */
    private function plan(): array
    {
        return app(SeatFillPlanner::class)->plan($this->campus, self::TODAY);
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>|null
     */
    private function offerFor(array $report, int $student): ?array
    {
        return collect($report['suggestions'])->firstWhere('student_id', $student);
    }
}
