<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Scheduling\ContractSessionSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * #6582: a lesson moved to another day leaves no row on its original day. That day must not be planned again,
 * and the planned total must stay the purchased count.
 */
class MovedLessonOriginProjectionTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-04-01';

    private const TO = '2026-04-30';

    private array $headers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-04-22 09:00:00');
        $user = User::create([
            'LoginName' => 'dir-6582@example.com', 'Name' => '測試主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => '0912345678',
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $this->headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    /** Mondays 10:00: 04-06, 04-13, 04-20, 04-27. */
    private function course(string $mode, array $extra = []): StudentClass
    {
        $student = Student::create(['name' => '調課測試', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);

        return StudentClass::create($extra + [
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-04-06', 'EndDate' => $mode === 'date' ? self::TO : null, 'TotalHours' => 8, 'Charge' => 0, 'Paid' => 0, 'Rate' => 0,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => $mode, 'SessionCount' => $mode === 'count' ? 4 : 0, 'SessionDuration' => 120,
            'RemainingSessions' => 0, 'ClassType' => 'one_on_one', 'UsedSessions' => 0, 'week' => 1, 'time' => '10:00:00',
        ]);
    }

    private function lesson(StudentClass $course, string $date, ?string $original, string $status = 'attended', ?string $originalTime = '10:00'): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $course->ID, 'SubjectID' => 1, 'SessionDate' => $date, 'StartTime' => '10:00:00', 'EndTime' => '12:00:00',
            'Status' => $status, 'Note' => '', 'OriginalSessionDate' => $original, 'OriginalStartTimeHM' => $original ? $originalTime : null,
        ]);
    }

    /** @return list<string> */
    private function listed(StudentClass $course, string $kind = 'projected', string $from = self::FROM): array
    {
        $json = $this->withHeaders($this->headers)
            ->getJson("/api/v1/student-classes/session-dates?branch_id=1&class_ids={$course->ID}&range_start={$from}&range_end=" . self::TO)
            ->assertOk()->json("{$course->ID}.{$kind}");

        return array_column($json ?? [], 'session_date');
    }

    /** The request the course-management page sends. @return list<string> */
    private function posted(StudentClass $course, string $kind = 'projected', string $from = self::FROM): array
    {
        $json = $this->withHeaders($this->headers)->postJson('/api/v1/student-classes/session-dates', [
            'branch_id' => 1, 'range_start' => $from, 'range_end' => self::TO,
            'courses' => [['id' => $course->ID, 'first_class_date' => '2026-04-06', 'sessions_purchased' => (int) $course->SessionCount, 'days_of_week' => array_values(array_filter([(int) $course->week, (int) $course->week1]))]],
        ])->assertOk()->json("{$course->ID}.{$kind}");

        return array_column($json ?? [], 'session_date');
    }

    /** @return list<string> */
    private function indexed(StudentClass $course): array
    {
        $json = $this->withHeaders($this->headers)
            ->getJson("/api/v1/class-sessions?branch_id=1&start=" . self::FROM . '&end=' . self::TO . "&student_class_id={$course->ID}")
            ->assertOk()->json("projected.by_class.{$course->ID}");

        return array_column($json ?? [], 'session_date');
    }

    /** @return list<string> */
    private function rosterPlanned(StudentClass $course): array
    {
        $courses = collect($this->withHeaders($this->headers)->getJson('/api/v1/accounting/monthly-roster?year=2026&month=4&branch_id=1')
            ->assertOk()->json('data'))->flatMap(fn ($s) => $s['courses']);

        return collect($courses->firstWhere('course_id', (int) $course->ID)['lessons'] ?? [])
            ->where('status', 'projected')->pluck('date')->values()->all();
    }

    public function test_untouched_courses_keep_every_planned_date(): void
    {
        $all = ['2026-04-06', '2026-04-13', '2026-04-20', '2026-04-27'];
        foreach (['count', 'date'] as $mode) {
            $course = $this->course($mode);
            $this->assertSame($all, $this->listed($course), $mode);
            $this->assertSame($all, $this->posted($course), $mode);
            $this->assertSame($all, $this->rosterPlanned($course), $mode);
        }
        $this->assertSame($all, $this->indexed($course)); // monthly: the index projects only these
    }

    public function test_monthly_course_does_not_plan_the_day_a_lesson_was_moved_from(): void
    {
        $course = $this->course('date');
        $this->lesson($course, '2026-04-06', '2026-04-06');
        $this->lesson($course, '2026-04-15', '2026-04-13');

        foreach ([$this->listed($course), $this->posted($course), $this->indexed($course), $this->rosterPlanned($course)] as $dates) {
            $this->assertSame(['2026-04-20', '2026-04-27'], $dates);
        }
    }

    public function test_count_course_keeps_its_purchased_total(): void
    {
        $course = $this->course('count');
        $this->lesson($course, '2026-04-06', '2026-04-06');
        $this->lesson($course, '2026-04-15', '2026-04-13');

        foreach ([$this->listed($course), $this->posted($course), $this->rosterPlanned($course)] as $dates) {
            $this->assertSame(['2026-04-20', '2026-04-27'], $dates); // 2 real + 2 planned = 4 bought
        }
        // The moved lesson lies outside the window: its original day stays free and no fifth lesson appears.
        $this->assertSame(['2026-04-20', '2026-04-27'], $this->posted($course, 'projected', '2026-04-16'));
        $early = $this->course('count');
        $this->lesson($early, '2026-04-07', '2026-04-20');
        $this->assertSame(['2026-04-27'], $this->posted($early, 'projected', '2026-04-14'));
    }

    public function test_one_exception_with_only_its_original_date_still_counts_once(): void
    {
        $course = $this->course('count');
        $this->lesson($course, '2026-04-06', '2026-04-06');
        $moved = $this->lesson($course, '2026-04-15', '2026-04-13', 'attended', null);
        $moved->update(['IsContractException' => true]);
        $this->assertSame(['2026-04-13' => '2026-04-15'], ContractSessionSchedule::movedAwayDatesByClass([$course], [])[$course->ID] ?? []);
        foreach ([$this->listed($course), $this->posted($course), $this->rosterPlanned($course)] as $dates) {
            $this->assertSame(['2026-04-20', '2026-04-27'], $dates);
        }
        $this->assertNull($moved->fresh()->OriginalStartTimeHM);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['two slots'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['two origins'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['not exception'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['different time'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['schedule'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['changed weekday'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['monthly'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['package'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['cancelled'])]
    public function test_uncertain_original_minute_cannot_remove_a_replacement(string $case): void
    {
        $course = $this->course($case === 'monthly' ? 'date' : 'count', match ($case) {
            'two slots' => ['week1' => 1, 'time1' => '14:00:00'],
            'package' => ['PackageID' => 6582],
            default => [],
        });
        $day = '2026-04-13';
        $target = $case === 'changed weekday' ? '2026-04-20' : '2026-04-15';
        $originalTime = $case === 'different time' ? '14:00' : null;
        $this->lesson($course, $target, $day, $case === 'cancelled' ? 'cancelled' : 'scheduled', $originalTime)
            ->update(['IsContractException' => $case !== 'not exception']);
        if ($case === 'two origins') {
            $this->lesson($course, '2026-04-17', $day, 'attended', null)->update(['IsContractException' => true]);
        }
        if ($case === 'schedule') {
            $this->scheduleRow($course, $day, 'scheduled');
        }
        $this->assertContains($day, $this->listed($course));
        $this->assertContains($day, $this->posted($course));
    }

    public function test_cancelled_or_same_day_changes_keep_the_date(): void
    {
        $course = $this->course('date');
        $this->lesson($course, '2026-04-15', '2026-04-13', 'cancelled'); // moved, then cancelled
        $this->assertContains('2026-04-13', $this->listed($course));
        $this->assertContains('2026-04-13', $this->indexed($course));

        $timeOnly = $this->course('date');
        $this->lesson($timeOnly, '2026-04-13', '2026-04-13', 'attended', '08:00');
        $this->assertSame(['2026-04-13'], $this->listed($timeOnly, 'materialized'));
        $this->assertSame(['2026-04-06', '2026-04-20', '2026-04-27'], $this->listed($timeOnly));
    }

    public function test_second_lesson_of_the_same_day_is_still_planned(): void
    {
        $course = $this->course('date', ['week1' => 1, 'time1' => '15:00:00']);
        $this->lesson($course, '2026-04-15', '2026-04-13', 'attended', '15:00');
        $this->assertContains('2026-04-13', $this->listed($course));

        $this->lesson($course, '2026-04-16', '2026-04-13');
        $this->assertNotContains('2026-04-13', $this->listed($course));
        $this->assertNotContains('2026-04-13', $this->indexed($course));
    }

    /** R165: adding a weekday re-dates lessons in place and keeps their original day. Nobody moved them. */
    public function test_lessons_re_dated_by_a_weekday_edit_do_not_hide_planned_dates(): void
    {
        foreach (['count', 'date'] as $mode) {
            // Was Mondays only; Wednesday was added, so 04-13, 04-20, 04-27 slid to 04-08, 04-13, 04-15.
            $course = $this->course($mode, ['week1' => 3, 'time1' => '10:00:00', 'SessionCount' => $mode === 'count' ? 7 : 0]);
            foreach (['2026-04-06' => '2026-04-06', '2026-04-08' => '2026-04-13', '2026-04-13' => '2026-04-20', '2026-04-15' => '2026-04-27'] as $date => $original) {
                $this->lesson($course, $date, $original, 'scheduled');
            }
            $planned = $mode === 'count' ? ['2026-04-20', '2026-04-22', '2026-04-27'] : ['2026-04-20', '2026-04-22', '2026-04-27', '2026-04-29'];
            $this->assertSame($planned, $this->listed($course), $mode);
            $this->assertSame($planned, $this->posted($course), $mode);
            $this->assertSame($planned, $this->rosterPlanned($course), $mode);
        }
    }

    /** The old lesson was at 10:00; the course now has 11:00 and 15:00 that day. Neither of those was moved. */
    public function test_moves_from_former_times_do_not_hide_the_current_slots(): void
    {
        $course = $this->course('date', ['time' => '11:00:00', 'week1' => 1, 'time1' => '15:00:00']);
        $this->lesson($course, '2026-04-15', '2026-04-13', 'attended', '09:00');
        $this->lesson($course, '2026-04-16', '2026-04-13', 'attended', '10:00');
        $this->assertContains('2026-04-13', $this->listed($course));
        $this->assertContains('2026-04-13', $this->indexed($course));
    }

    private function scheduleRow(StudentClass $course, string $date, string $status): void
    {
        Schedule::create([
            'student_id' => $course->StudentID, 'teacher_id' => 99, 'subject' => '數學', 'day_of_week' => (int) date('N', strtotime($date)),
            'start_time' => '10:00', 'end_time' => '12:00', 'branch_id' => 1, 'schedule_date' => $date, 'status' => $status,
            'type' => 'normal', 'student_course_id' => $course->ID,
        ]);
    }

    /** The purchased total holds however the move was recorded: 4 bought = the moved lesson + 3 planned. */
    public function test_count_course_total_with_a_schedule_row_on_the_new_day(): void
    {
        $cases = [
            'new day only' => [['2026-04-15', 'scheduled']],
            'both markers' => [['2026-04-13', 'rescheduled'], ['2026-04-15', 'scheduled']],
        ];
        foreach ($cases as $name => $rows) {
            $course = $this->course('count');
            $this->lesson($course, '2026-04-15', '2026-04-13');
            foreach ($rows as [$date, $status]) {
                $this->scheduleRow($course, $date, $status);
            }
            foreach ([$this->listed($course), $this->posted($course), $this->rosterPlanned($course)] as $path => $dates) {
                $this->assertSame(['2026-04-06', '2026-04-20', '2026-04-27'], $dates, "{$name} #{$path}");
            }
        }
    }

    /** Seen in the report: two lessons share one original day. Both count, so two planned dates remain. */
    public function test_two_lessons_from_one_original_day_both_count(): void
    {
        foreach (['2026-04-14', '2026-04-15'] as $plannedDay) {
            $course = $this->course('count');
            $this->lesson($course, '2026-04-14', '2026-04-13');
            $this->lesson($course, '2026-04-15', '2026-04-13');
            $this->scheduleRow($course, $plannedDay, 'scheduled');
            foreach ([$this->listed($course), $this->posted($course), $this->rosterPlanned($course)] as $path => $dates) {
                $this->assertSame(['2026-04-06', '2026-04-20'], $dates, "{$plannedDay} #{$path}");
            }
        }
    }

    /** Every set of moved lessons, with or without a schedules row on each new day. */
    public function test_total_holds_for_every_combination_of_moves(): void
    {
        $newDays = ['2026-04-06' => '2026-04-08', '2026-04-13' => '2026-04-09', '2026-04-20' => '2026-06-02', '2026-04-27' => '2026-03-31', '2026-05-18' => '2026-04-15'];
        $days = array_keys($newDays);
        for ($movedMask = 0; $movedMask < 32; $movedMask++) {
            for ($rowMask = 0; $rowMask < 32; $rowMask++) {
                $moved = array_filter($newDays, fn ($day) => ($movedMask >> array_search($day, $days, true)) & 1, ARRAY_FILTER_USE_KEY);
                $rows = array_filter($moved, fn ($day) => ($rowMask >> array_search($day, $days, true)) & 1, ARRAY_FILTER_USE_KEY);
                $scheduled = array_fill_keys(array_values($rows), true);
                $dates = ContractSessionSchedule::computeEffectiveSessionDates('2026-04-06', 4, [1], [], $scheduled, [], $moved);
                $this->assertSame([], array_intersect($dates, array_intersect(array_keys($moved), ['2026-04-06', '2026-04-13', '2026-04-20', '2026-04-27'])));
                $total = fn (array $list) => count(array_unique(array_merge($list, array_values($moved))));
                $before = $total(ContractSessionSchedule::computeEffectiveSessionDates('2026-04-06', 4, [1], [], $scheduled));
                $name = "moved {$movedMask} rows {$rowMask}";
                $this->assertGreaterThanOrEqual(4, $total($dates), $name); // never a lesson short
                $this->assertLessThanOrEqual($before, $total($dates), $name); // never more than without the rule
                if (!isset($moved['2026-05-18'])) { // 05-18 is not one of the four purchased days
                    $this->assertSame(4, $total($dates), $name);
                }
            }
        }
    }

    /** Pulled forward from after the last purchased date: that day is not one of the four, so the total stays four. */
    public function test_count_course_total_when_the_original_day_is_past_the_contract_walk(): void
    {
        $course = $this->course('count');
        $this->lesson($course, '2026-04-15', '2026-05-18');
        $this->scheduleRow($course, '2026-04-15', 'scheduled');
        foreach ([$this->listed($course), $this->posted($course), $this->rosterPlanned($course)] as $path => $dates) {
            $this->assertSame(['2026-04-06', '2026-04-13', '2026-04-20'], $dates, "#{$path}");
        }
    }

    /** Moved onto another lesson's day at another time: one date cannot show both, so nothing is hidden. */
    public function test_a_move_onto_another_lesson_day_does_not_shorten_the_course(): void
    {
        $course = $this->course('count');
        $row = $this->lesson($course, '2026-04-20', '2026-04-13');
        $row->update(['StartTime' => '17:00:00', 'EndTime' => '19:00:00']);
        foreach ([$this->listed($course), $this->posted($course), $this->rosterPlanned($course)] as $path => $dates) {
            $this->assertSame(['2026-04-06', '2026-04-13', '2026-04-27'], $dates, "#{$path}");
        }
    }

    /** A replacement planned on the original day (schedule row only) is a real plan. */
    public function test_a_replacement_planned_on_the_original_day_stays(): void
    {
        foreach (['count', 'date'] as $mode) {
            $course = $this->course($mode);
            $this->lesson($course, '2026-04-15', '2026-04-13');
            Schedule::create([
                'student_id' => $course->StudentID, 'teacher_id' => 99, 'subject' => '數學', 'day_of_week' => 1, 'start_time' => '17:00', 'end_time' => '19:00',
                'branch_id' => 1, 'schedule_date' => '2026-04-13', 'status' => 'scheduled', 'type' => 'normal', 'student_course_id' => $course->ID,
            ]);
            foreach ([$this->listed($course), $this->posted($course), $this->rosterPlanned($course)] as $dates) {
                $this->assertContains('2026-04-13', $dates, $mode);
            }
        }
    }

    /** A replacement that already has its own lesson row is shown as that lesson, once. */
    public function test_a_replacement_lesson_on_the_original_day_stays(): void
    {
        $course = $this->course('date');
        $this->lesson($course, '2026-04-15', '2026-04-13');
        $this->lesson($course, '2026-04-13', null, 'scheduled');
        $this->assertContains('2026-04-13', $this->listed($course, 'materialized'));
        $this->assertNotContains('2026-04-13', $this->listed($course));
    }

    /** A package course without its own weekly times borrows a sibling's weekdays: no slot to match, so nothing is hidden. */
    public function test_a_course_without_its_own_slots_keeps_its_dates(): void
    {
        $course = $this->course('count', ['week' => 0, 'time' => null, 'PackageID' => 6582]);
        StudentClass::whereKey($this->course('count', ['PackageID' => 6582])->ID)->update(['StudentID' => $course->StudentID]);
        $this->lesson($course, '2026-04-15', '2026-04-13');
        $this->assertContains('2026-04-13', $this->listed($course));
    }

    /**
     * Known limit: a one-off move onto another fixed slot looks exactly like a weekday edit (R165), so the original
     * day stays listed. Showing one extra date is safer than hiding a planned lesson.
     */
    public function test_a_move_onto_another_fixed_slot_keeps_the_original_day(): void
    {
        $course = $this->course('date', ['week1' => 3, 'time1' => '10:00:00']);
        $this->lesson($course, '2026-04-15', '2026-04-13');
        $this->assertContains('2026-04-13', $this->listed($course));
    }

    public function test_another_courses_move_does_not_hide_this_courses_date(): void
    {
        $moved = $this->course('date');
        $this->lesson($moved, '2026-04-15', '2026-04-13');
        $this->assertContains('2026-04-13', $this->listed($this->course('date')));
    }
}
