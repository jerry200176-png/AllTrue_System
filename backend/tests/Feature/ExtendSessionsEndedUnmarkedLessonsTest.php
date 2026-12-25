<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractSessionSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** In-app #524 (issue #5133): a start-date edit on a fully-planned count course planned lessons it never bought. */
class ExtendSessionsEndedUnmarkedLessonsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-08 16:30:00', 'Asia/Taipei'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function course(string $startDate, array $lessonDates): StudentClass
    {
        $student = Student::create(['name' => 'T', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 2,
            'StartDate' => $startDate, 'TotalHours' => 4, 'Charge' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => 2, 'SessionDuration' => 120, 'RemainingSessions' => 2, 'UsedSessions' => 0,
            'ClassType' => 'one_on_one', 'week' => 3, 'time' => '19:00:00',
        ]);
        foreach ($lessonDates as $date) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '19:00:00', 'EndTime' => '21:00:00', 'Status' => 'scheduled']);
        }

        return $course;
    }

    public function test_ended_unmarked_lessons_are_not_swapped_for_lessons_at_the_new_start_date(): void
    {
        $course = $this->course('2027-04-07', ['2026-09-02', '2026-09-09']);

        app(ContractSessionSchedule::class)->extendSessionsIfNeeded($course, 2);

        $rows = ClassSession::where('StudentClassID', $course->ID)->orderBy('SessionDate')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['scheduled', 'scheduled'], $rows->pluck('Status')->all());
    }

    /** #6576: a lesson used through a sign-in without a lesson row is missing from the row count, so the fill saw a free lesson. */
    public function test_a_contract_used_up_by_a_sign_in_without_a_lesson_row_gets_no_future_lesson(): void
    {
        foreach ([[1, 0], [0, 1]] as [$looseSignIns, $expectedFuture]) {
            $course = $this->course('2026-10-28', ['2026-10-28']);
            ClassSession::where('StudentClassID', $course->ID)->update(['Status' => 'attended']);
            for ($i = 0; $i < 2 * $looseSignIns; $i++) {
                \App\Models\StudentSignIn::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
                    'SignInDT' => '2026-11-0' . (4 + $i) . ' 19:00:00', 'Status' => 'attended', 'SessionDeducted' => true]);
            }

            app(ContractSessionSchedule::class)->extendSessionsIfNeeded($course, 2);

            $this->assertSame($expectedFuture, ClassSession::where('StudentClassID', $course->ID)
                ->where('SessionDate', '>=', '2026-11-08')->count(), "loose sign-ins: {$looseSignIns}");
        }
    }

    /** #6576 review: 3 bought, 1 taught, 1 used by a sign-in only; the lesson already on the calendar holds the last one. */
    public function test_a_lesson_already_on_the_calendar_holds_the_last_one_left(): void
    {
        foreach (['2026-11-18' => 0, '2026-11-04' => 0, null => 1] as $held => $expectedNew) { // coming; past and unmarked; none
            $course = $this->course('2026-10-28', array_filter(['2026-10-28', $held]));
            $course->update(['SessionCount' => 3]);
            ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '2026-10-28')->update(['Status' => 'attended']);
            $taught = ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '2026-10-28')->value('id');
            foreach (['2026-10-28 19:00:00' => $taught, '2026-11-05 19:00:00' => null] as $at => $sessionId) {
                \App\Models\StudentSignIn::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
                    'ClassSessionID' => $sessionId, 'SignInDT' => $at, 'Status' => 'attended', 'SessionDeducted' => true]);
            }
            $before = ClassSession::where('StudentClassID', $course->ID)->count();

            app(ContractSessionSchedule::class)->extendSessionsIfNeeded($course, 3);

            $this->assertSame($expectedNew, ClassSession::where('StudentClassID', $course->ID)->count() - $before, "held: {$held}");
        }
    }

    /**
     * #6576 second review: the taught lesson has no sign-in or debit of its own, and a sign-in on another day has no
     * lesson. The recount reads max(1, 1) = 1 used; with the coming lesson all 3 are taken. Same day = the same lesson.
     */
    public function test_a_taught_lesson_and_a_sign_in_on_another_day_are_two_lessons(): void
    {
        foreach (['2026-11-05' => 0, '2026-10-28' => 1] as $signedOn => $expectedNew) {
            $course = $this->course('2026-10-28', ['2026-10-28', '2026-11-18']);
            $course->update(['SessionCount' => 3]);
            ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '2026-10-28')->update(['Status' => 'attended']);
            \App\Models\StudentSignIn::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
                'SignInDT' => $signedOn . ' 19:00:00', 'Status' => 'attended', 'SessionDeducted' => true]);

            app(ContractSessionSchedule::class)->extendSessionsIfNeeded($course, 3);

            $this->assertSame(2 + $expectedNew, ClassSession::where('StudentClassID', $course->ID)->count(), "signed in on {$signedOn}");
        }
    }

    public function test_one_future_lesson_off_the_new_start_date_is_replaced_by_exactly_one(): void
    {
        $course = $this->course('2026-12-02', ['2026-11-18', '2026-11-25']);
        $course->update(['SessionCount' => 2]);

        app(ContractSessionSchedule::class)->extendSessionsIfNeeded($course, 2);

        $live = ClassSession::where('StudentClassID', $course->ID)->where('Status', '!=', 'cancelled')->count();
        $this->assertSame(2, $live);
    }

    /** In-app #619 (#5803): a raise filled the empty past weekly slots of a course with history as completed lessons. */
    public function test_a_raise_never_fills_an_ended_slot_on_a_course_that_has_lessons(): void
    {
        $course = $this->course('2026-09-02', ['2026-09-02', '2026-09-10']); // the 09-09 lesson was moved to Thursday

        app(ContractSessionSchedule::class)->extendSessionsIfNeeded($course, 4);

        $added = ClassSession::where('StudentClassID', $course->ID)->orderBy('SessionDate')->get()
            ->reject(fn ($r) => in_array(substr((string) $r->SessionDate, 0, 10), ['2026-09-02', '2026-09-10'], true))->values();
        $this->assertSame(['2026-11-11', '2026-11-18'], $added->map(fn ($r) => substr((string) $r->SessionDate, 0, 10))->all());
        $this->assertSame(['scheduled', 'scheduled'], $added->pluck('Status')->all());
    }

    /** #5821 review: the contract dates straddle today, so the lessons the skipped past gaps would have held go on the tail. */
    public function test_a_raise_whose_contract_dates_straddle_today_still_plans_every_bought_lesson(): void
    {
        $course = $this->course('2026-09-02', ['2026-09-02', '2026-09-10']);

        app(ContractSessionSchedule::class)->extendSessionsIfNeeded($course, 12);

        $rows = ClassSession::where('StudentClassID', $course->ID)->orderBy('SessionDate')->get();
        $this->assertCount(12, $rows);
        $this->assertSame(0, $rows->where('Status', 'completed')->count());
        $this->assertSame(10, $rows->filter(fn ($r) => substr((string) $r->SessionDate, 0, 10) > '2026-11-08')->count());
        $this->assertSame(12, $rows->map(fn ($r) => substr((string) $r->SessionDate, 0, 10))->unique()->count());
    }

    /** #5821 review: raised after today's lesson time is over, the bought lesson lands on next week, not nowhere. */
    public function test_a_raise_after_todays_slot_ended_plans_the_lesson_next_week(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-11 21:30:00', 'Asia/Taipei'));
        $course = $this->course('2026-09-02', ['2026-09-02', '2026-09-10']);

        app(ContractSessionSchedule::class)->extendSessionsIfNeeded($course, 3);

        $dates = ClassSession::where('StudentClassID', $course->ID)->orderBy('SessionDate')->get()
            ->map(fn ($r) => substr((string) $r->SessionDate, 0, 10))->all();
        $this->assertSame(['2026-09-02', '2026-09-10', '2026-11-18'], $dates);
    }
}
