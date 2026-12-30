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
use App\Services\Scheduling\FixedWeekdayHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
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
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addWeeks(2)]);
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
            'courses' => [['id' => $course->ID, 'first_class_date' => substr((string) $course->StartDate, 0, 10), 'sessions_purchased' => (int) $course->SessionCount, 'days_of_week' => array_values(array_filter([(int) $course->week, (int) $course->week1]))]],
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

    private function history(StudentClass $course): array
    {
        FixedWeekdayHistory::load(collect([$course]));
        return $course->fixedWeekdayHistory;
    }

    /** Course settings sends the unchanged first date; the time-only editor omits it. */
    private function editWeekdays(StudentClass $course, array $days, bool $withStart = true): void
    {
        $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
            'days_of_week' => $days, 'start_time' => '10:00', 'end_time' => '12:00',
            'day_time_slots' => array_map(fn ($day) => ['day' => $day, 'start_time' => '10:00', 'duration_minutes' => 120], $days),
            'force_rebuild_if_mismatch' => true,
        ] + ($withStart ? ['first_class_date' => substr((string) $course->StartDate, 0, 10)] : []))->assertOk()->assertJsonMissingPath('fixed_weekday_history');
        $course->refresh();
    }

    /** #6802 / in-app #698: the new Wednesday must not displace earlier, genuinely unmarked Mondays. */
    #[TestWith(['date'])]
    #[TestWith(['count'])]
    public function test_added_weekday_starts_on_the_edit_date_in_both_contract_modes(string $mode): void
    {
        $course = $this->course($mode, ['RemainingSessions' => 3]);
        $held = $this->lesson($course, '2026-04-06', '2026-04-06');
        $this->editWeekdays($course, [1, 3]);
        $this->editWeekdays($course, [1, 3]);
        $this->assertSame('attended', $held->fresh()->Status);
        $this->assertSame(3, (int) $course->RemainingSessions);
        $this->assertDatabaseMissing('session_deduction_ledger', ['student_class_id' => $course->ID]);
        $expected = $mode === 'count' ? ['2026-04-13', '2026-04-20', '2026-04-22'] : ['2026-04-13', '2026-04-20'];
        $this->assertSame($expected, $this->posted($course));
        $this->assertSame($expected, $this->listed($course));
        $this->assertSame($expected, $this->rosterPlanned($course));
        if ($mode === 'date') {
            $this->assertSame($expected, $this->indexed($course));
            $this->assertSame(['2026-04-06', '2026-04-22', '2026-04-27', '2026-04-29'], $this->listed($course, 'materialized'));
        }
    }

    /** Both forms previously rebuilt the entire period when an unmarked course lacked its first lesson. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_added_weekday_preserves_unmarked_and_cancelled_rows_with_no_protected_history(bool $withStart): void
    {
        $course = $this->course('date');
        $old = $this->lesson($course, '2026-04-13', '2026-04-13', 'scheduled');
        $cancelled = $this->lesson($course, '2026-04-29', '2026-04-29', 'cancelled');
        $this->editWeekdays($course, [1, 3], $withStart);
        $this->assertSame(['2026-04-13', '2026-04-22', '2026-04-27'], $this->listed($course, 'materialized'));
        $this->assertSame('scheduled', $old->fresh()->Status);
        $this->assertSame('cancelled', $cancelled->fresh()->Status);
        $this->assertSame(['2026-04-06', '2026-04-20'], $this->posted($course));
        $this->assertDatabaseMissing('LearningRecord', ['StudentClassID' => $course->ID]);
        $this->assertSame('2026-04-06', substr((string) $course->StartDate, 0, 10));
        $this->assertSame(self::TO, substr((string) $course->EndDate, 0, 10));
    }

    public function test_same_day_reversal_and_later_weekday_changes_preserve_the_effective_periods(): void
    {
        $course = $this->course('count', ['SessionCount' => 12, 'RemainingSessions' => 12]);
        $this->editWeekdays($course, [1, 3]);
        $this->editWeekdays($course, [1]);
        $this->assertSame([], $this->history($course));
        $this->editWeekdays($course, [1, 3]);
        $this->travelTo('2026-04-28 08:00:00');
        $this->editWeekdays($course, [1, 5]);
        $this->assertSame(['2026-04-06', '2026-04-13', '2026-04-20', '2026-04-22', '2026-04-27'], $this->posted($course));
        $this->editWeekdays($course, [1, 3]);
        $this->assertSame(['2026-04-22'], array_keys($this->history($course)));
        $this->assertSame(['2026-04-06', '2026-04-13', '2026-04-20', '2026-04-22', '2026-04-27', '2026-04-29'], $this->posted($course));
        $this->assertSame(12, (int) $course->RemainingSessions);
    }

    public function test_adding_a_weekday_keeps_a_previously_moved_second_slot_and_its_first_slot(): void
    {
        $course = $this->course('date', ['week1' => 1, 'time1' => '15:00:00']);
        $this->lesson($course, '2026-04-15', '2026-04-13', 'attended', '15:00');
        $this->editWeekdays($course, [1, 3]);
        $this->assertContains('2026-04-13', $this->posted($course));
        $this->lesson($course, '2026-04-16', '2026-04-13');
        $this->assertNotContains('2026-04-13', $this->posted($course));
    }

    public function test_another_time_on_an_existing_weekday_keeps_its_unmarked_dates(): void
    {
        $course = $this->course('date');
        $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
            'first_class_date' => '2026-04-06', 'force_rebuild_if_mismatch' => true,
            'day_time_slots' => [
                ['day' => 1, 'start_time' => '10:00', 'duration_minutes' => 120],
                ['day' => 1, 'start_time' => '15:00', 'duration_minutes' => 60],
            ],
        ])->assertOk();
        $this->assertEquals(['2026-04-22' => [1 => [['start' => '10:00', 'end' => '12:00']]]], $this->history($course));
        $this->assertSame(['2026-04-06', '2026-04-13', '2026-04-20'], $this->posted($course->fresh()));
        $this->assertSame(['10:00:00', '15:00:00'], ClassSession::where('StudentClassID', $course->ID)
            ->whereDate('SessionDate', '2026-04-27')->orderBy('StartTime')->pluck('StartTime')->all());
    }

    public function test_a_weekday_edit_cannot_write_a_course_on_another_campus(): void
    {
        $course = $this->course('count');
        $course->student->update(['CampusID' => 2]);
        $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
            'days_of_week' => [1, 3], 'start_time' => '10:00', 'first_class_date' => '2026-04-06',
        ])->assertForbidden();
        $this->assertNull($course->fresh()->week1);
        $this->assertSame([], $this->history($course));
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID]);
    }

    public function test_added_weekday_projects_only_inside_the_monthly_contract(): void
    {
        $course = $this->course('date', ['EndDate' => '2026-04-21']);
        $this->editWeekdays($course, [1, 3]);
        $this->assertSame([], $this->posted($course, 'projected', '2026-04-22'));
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID]);
        $this->assertSame(['2026-04-06', '2026-04-13', '2026-04-20'], $this->posted($course));
    }

    /** #512: replacing a capped monthly rebuild must not turn it into an unlimited monthly top-up. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_preserving_elapsed_dates_keeps_the_monthly_rebuild_limit(bool $withStart): void
    {
        $course = $this->course('date', ['SessionCount' => 2]);
        $old = $this->lesson($course, '2026-04-13', null, 'scheduled');
        $this->lesson($course, '2026-04-20', null, 'cancelled');
        $this->editWeekdays($course, [1, 3], $withStart);
        $this->editWeekdays($course, [1, 3], $withStart);
        $this->assertSame('scheduled', $old->fresh()->Status);
        $this->assertSame(['2026-04-13', '2026-04-22'], $this->listed($course, 'materialized'));
        $this->assertSame(2, (int) $course->SessionCount);
    }

    /** A running course that never had a weekly slot also has a real, empty historical pattern. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_existing_empty_course_gets_its_first_weekday_from_today(bool $withStart): void
    {
        $course = $this->course('date', ['StartDate' => '2026-04-01', 'week' => null, 'time' => null]);
        $old = $this->lesson($course, '2026-04-13', null, 'scheduled');
        $this->editWeekdays($course, [3], $withStart);
        $this->assertSame('scheduled', $old->fresh()->Status);
        $this->assertSame([], $this->posted($course));
        $this->assertSame(['2026-04-13', '2026-04-22', '2026-04-29'], $this->listed($course, 'materialized'));
    }

    public function test_clear_then_set_a_weekday_preserves_the_gap(): void
    {
        $course = $this->course('count', ['SessionCount' => 12]);
        $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
            'StudentID' => $course->StudentID, 'week' => null, 'time' => null,
        ])->assertOk();
        $course->refresh();
        $this->assertSame(['2026-04-06', '2026-04-13', '2026-04-20'], $this->posted($course));
        $this->travelTo('2026-04-28 09:00:00');
        $this->editWeekdays($course, [3]);
        $this->assertSame(['2026-04-06', '2026-04-13', '2026-04-20', '2026-04-29'], $this->posted($course));
        $this->assertSame($this->posted($course), $this->listed($course));
    }

    public function test_setting_a_weekday_on_a_manual_course_preserves_its_booked_lessons_only(): void
    {
        $course = $this->course('count', ['week' => null, 'time' => null, 'scheduling_policy' => 'manual_occurrence']);
        $lesson = $this->lesson($course, '2026-04-13', null, 'scheduled');
        $this->editWeekdays($course, [3], false);
        $this->assertSame([], $this->history($course));
        $this->assertSame(['2026-04-13'], $this->listed($course, 'materialized'));
        $this->assertSame([], $this->posted($course));
        $this->assertSame('scheduled', $lesson->fresh()->Status);
    }

    public function test_removing_the_first_of_two_monday_times_preserves_the_past_morning(): void
    {
        $course = $this->course('date', ['week1' => 1, 'time1' => '15:00:00', 'duration1' => 60]);
        $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
            'first_class_date' => '2026-04-06', 'force_rebuild_if_mismatch' => true,
            'day_time_slots' => [['day' => 1, 'start_time' => '15:00', 'duration_minutes' => 60]],
        ])->assertOk();
        $slots = $this->withHeaders($this->headers)->getJson('/api/v1/student-classes/session-dates?branch_id=1&range_start=2026-04-01&range_end=2026-04-30')
            ->assertOk()->json("{$course->ID}.projected");
        $old = collect($slots)->firstWhere('session_date', '2026-04-13');
        $this->assertSame('10:00', $old['start_time']);
        $this->assertSame('12:00', $old['end_time']);
        $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-04-27', 'StartTime' => '15:00:00']);
    }

    public function test_history_reads_batch_only_authorized_courses_and_stay_private_after_rollback(): void
    {
        $first = $this->course('date');
        $this->editWeekdays($first, [1, 3]);
        $second = $this->course('date');
        $other = $this->course('date');
        $other->student->update(['CampusID' => 2]);
        $this->assertNotEmpty($this->history($first));
        $this->assertArrayNotHasKey('fixedWeekdayHistory', $first->toArray());
        $this->assertArrayNotHasKey('periods', (array) DB::table('StudentClass')->where('ID', $first->ID)->first());
        $batches = [];
        DB::listen(function ($query) use (&$batches) {
            if (str_contains($query->sql, 'from `' . FixedWeekdayHistory::TABLE . '`')) {
                $batches[] = array_map('intval', $query->bindings);
            }
        });
        $ids = [$first->ID, $second->ID, $other->ID];
        $url = '/api/v1/class-sessions?branch_id=1&start=2026-04-01&end=2026-04-30&' . http_build_query(['student_class_ids' => implode(',', $ids)]);
        $this->withHeaders($this->headers)->getJson($url)->assertOk()->assertJsonMissingPath("projected.by_class.{$other->ID}");
        $this->assertSame([[$first->ID, $second->ID]], $batches);
        $batches = [];
        $this->withHeaders($this->headers)->postJson('/api/v1/student-classes/session-dates', [
            'branch_id' => 1, 'range_start' => self::FROM, 'range_end' => self::TO,
            'courses' => array_map(fn ($id) => ['id' => $id], $ids),
        ])->assertOk()->assertJsonMissingPath((string) $other->ID);
        $this->assertSame([[$first->ID, $second->ID]], $batches);
        $first->delete();
        $this->assertDatabaseMissing(FixedWeekdayHistory::TABLE, ['student_class_id' => $first->ID]);
    }

    public function test_missing_history_storage_preserves_legacy_reads_and_rolls_back_the_complete_edit(): void
    {
        $schema = \Illuminate\Support\Facades\Schema::getFacadeRoot();
        if ($schema->hasTable(FixedWeekdayHistory::TABLE)) {
            $missing = \Mockery::mock($schema);
            $missing->shouldReceive('hasTable')->andReturnUsing(fn ($table) => $table !== FixedWeekdayHistory::TABLE && $schema->hasTable($table));
            \Illuminate\Support\Facades\Schema::swap($missing);
        }
        try {
            $course = $this->course('date');
            $old = $this->lesson($course, '2026-04-13', null, 'scheduled');
            $before = $course->fresh()->getRawOriginal();
            $oldValues = $old->fresh()->getRawOriginal();
            $rolledBack = false;
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class, function () use (&$rolledBack) { $rolledBack = true; });
            $this->assertSame(['2026-04-06', '2026-04-20', '2026-04-27'], $this->listed($course));
            $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
                'first_class_date' => '2026-04-06', 'force_rebuild_if_mismatch' => true,
                'memo' => 'changed together with weekdays', 'days_of_week' => [1, 3], 'start_time' => '10:00',
            ])->assertStatus(503);
            $this->assertTrue($rolledBack);
            $this->assertSame($before, $course->fresh()->getRawOriginal());
            $this->assertSame([$old->id], ClassSession::where('StudentClassID', $course->ID)->pluck('id')->all());
            $this->assertSame($oldValues, $old->fresh()->getRawOriginal());
            $this->assertSame($this->listed($course), $this->posted($course));
            $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
                'StudentID' => $course->StudentID, 'memo' => 'saved',
            ])->assertOk();

        } finally {
            \Illuminate\Support\Facades\Schema::swap($schema);
        }
    }

    public function test_daily_attendance_does_not_backfill_a_new_count_weekday_for_an_empty_existing_course(): void
    {
        $course = $this->course('count', ['week' => null, 'time' => null, 'StartDate' => '2026-04-01', 'RemainingSessions' => 4]);
        $this->editWeekdays($course, [3]);
        $this->withHeaders($this->headers)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-04-15&end=2026-04-15')->assertOk();
        $this->assertFalse(ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '<', '2026-04-22')->exists());
        $this->assertDatabaseMissing('session_deduction_ledger', ['student_class_id' => $course->ID]);
        $this->assertSame(4, (int) $course->fresh()->RemainingSessions);
    }

    /** #6802: merely opening attendance must not displace a past projection with a new lesson. */
    #[TestWith([4, ['2026-04-22']])]
    #[TestWith([3, []])]
    public function test_daily_attendance_reserves_the_unmarked_dates_before_a_weekday_edit(int $bought, array $future): void
    {
        $course = $this->course('count', ['SessionCount' => $bought, 'RemainingSessions' => $bought]);
        $this->editWeekdays($course, [1, 3]);
        $past = ['2026-04-06', '2026-04-13', '2026-04-20'];
        $this->assertSame([...$past, ...$future], $this->listed($course));
        foreach (['2026-04-22', '2026-04-27'] as $day) {
            $this->withHeaders($this->headers)->getJson("/api/v1/class-sessions?branch_id=1&start={$day}&end={$day}")->assertOk();
            $this->assertSame($past, $this->listed($course));
            $this->assertSame($past, $this->posted($course));
            $this->assertSame($future, ClassSession::where('StudentClassID', $course->ID)->pluck('SessionDate')->all());
        }
        $this->assertDatabaseMissing('LearningRecord', ['StudentClassID' => $course->ID]);
        $this->assertDatabaseMissing('session_deduction_ledger', ['student_class_id' => $course->ID]);
        $this->assertSame($bought, (int) $course->fresh()->RemainingSessions);
    }

    /** Opening attendance later must not push an already-ended Wednesday off the purchased schedule. */
    #[TestWith(['2026-04-27 09:00:00', 4, []])]
    #[TestWith(['2026-04-27 09:00:00', 5, ['2026-04-27']])]
    #[TestWith(['2026-04-22 12:00:00', 4, []])]
    #[TestWith(['2026-04-22 11:59:59', 4, ['2026-04-22']])]
    public function test_attendance_first_opened_after_edit_reserves_lessons_as_they_end(string $opened, int $bought, array $actual): void
    {
        $course = $this->course('count', ['SessionCount' => $bought, 'RemainingSessions' => $bought]);
        $this->editWeekdays($course, [1, 3]);
        $expected = array_slice(['2026-04-06', '2026-04-13', '2026-04-20', '2026-04-22', '2026-04-27'], 0, $bought);
        $this->assertSame($expected, $this->listed($course));
        $this->travelTo($opened);
        $day = substr($opened, 0, 10);
        $this->withHeaders($this->headers)->getJson("/api/v1/class-sessions?branch_id=1&start={$day}&end={$day}")->assertOk();
        $unmarked = array_values(array_diff($expected, $actual));
        $this->assertSame($unmarked, $this->listed($course));
        $this->assertSame($unmarked, $this->posted($course));
        $this->assertSame($actual, ClassSession::where('StudentClassID', $course->ID)->pluck('SessionDate')->all());
        $this->assertDatabaseMissing('session_deduction_ledger', ['student_class_id' => $course->ID]);
        $this->assertSame($bought, (int) $course->fresh()->RemainingSessions);
    }

    public function test_director_preview_and_attendance_use_the_added_weekdays_own_end_time(): void
    {
        $course = $this->course('count', ['RemainingSessions' => 4]);
        $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
            'days_of_week' => [1, 3], 'start_time' => '10:00', 'end_time' => '12:00',
            'day_time_slots' => [
                ['day' => 1, 'start_time' => '10:00', 'duration_minutes' => 120],
                ['day' => 3, 'start_time' => '14:30', 'duration_minutes' => 60],
            ],
        ])->assertOk();
        $this->travelTo('2026-04-22 15:29:59');
        $this->withHeaders($this->headers)->getJson('/api/v1/director/today-sessions?branch_id=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.start_time', '14:30')->assertJsonPath('data.0.end_time', '15:30');
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID]);
        $this->travelTo('2026-04-22 15:30:00');
        $plan = ContractSessionSchedule::previewAttendanceExtension($course->fresh(), collect(), []);
        $this->assertSame([], $plan['sessions']);
        $this->withHeaders($this->headers)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-04-22&end=2026-04-22')->assertOk();
        $this->assertSame(['2026-04-06', '2026-04-13', '2026-04-20', '2026-04-22'], $this->listed($course));
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID]);
    }

    public function test_edited_count_preview_reserves_only_still_projected_dates(): void
    {
        $course = $this->course('count', ['RemainingSessions' => 3]);
        $this->lesson($course, '2026-04-14', '2026-04-13');
        $this->lesson($course, '2026-04-06', null, 'cancelled');
        $this->editWeekdays($course, [1, 3]);
        $rows = ClassSession::where('StudentClassID', $course->ID)->get();
        $this->assertSame(['2026-04-20', '2026-04-22', '2026-04-27'], $this->posted($course));
        $plan = ContractSessionSchedule::previewAttendanceExtension($course, $rows, []);
        $this->assertSame(['2026-04-22', '2026-04-27'], array_column($plan['sessions'], 'SessionDate'));
        $this->scheduleRow($course, '2026-04-20', 'leave');
        $plan = ContractSessionSchedule::previewAttendanceExtension($course, $rows, []);
        $this->assertSame(['2026-04-22', '2026-04-27', '2026-04-29'], array_column($plan['sessions'], 'SessionDate'));
        $this->assertSame(2, ClassSession::where('StudentClassID', $course->ID)->count());
    }

    public function test_an_attended_lesson_and_a_pending_calendar_repair_each_hold_only_one_place(): void
    {
        $course = $this->course('count', ['RemainingSessions' => 3]);
        $attended = $this->lesson($course, '2026-04-06', null);
        $this->editWeekdays($course, [1, 3]);
        $this->scheduleRow($course, '2026-04-13', 'scheduled');
        $pending = \App\Services\TeacherClassCalendar::pendingCountReservations([$course->ID]);
        $this->assertCount(1, $pending[$course->ID]);
        $plan = ContractSessionSchedule::previewAttendanceExtension($course, collect([$attended]), $pending[$course->ID]);
        $this->assertSame(['2026-04-22'], array_column($plan['sessions'], 'SessionDate'));
        $this->withHeaders($this->headers)->getJson('/api/v1/class-sessions?branch_id=1&start=2026-04-22&end=2026-04-22')->assertOk();
        $this->assertSame(['2026-04-13', '2026-04-20'], $this->posted($course));
        $this->assertSame(['2026-04-06', '2026-04-22'], $this->listed($course, 'materialized'));
        $this->assertSame('attended', $attended->fresh()->Status);
    }

    public function test_past_count_reservations_load_calendar_exceptions_in_one_campus_checked_batch(): void
    {
        $first = $this->course('count', ['RemainingSessions' => 4]);
        $second = $this->course('count', ['TeacherID' => 88, 'RemainingSessions' => 4]);
        $this->editWeekdays($first, [1, 3]);
        $this->editWeekdays($second, [1, 3]);
        $this->scheduleRow($first, '2026-04-13', 'leave');
        $this->scheduleRow($second, '2026-04-13', 'leave');
        Schedule::where('student_course_id', $second->ID)->update(['branch_id' => 2]);
        $courses = collect([$first, $second]);
        FixedWeekdayHistory::load($courses);
        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'from `schedules`')) {
                $queries++;
            }
        });
        $this->assertSame([$first->ID => 2, $second->ID => 3], FixedWeekdayHistory::elapsedProjectionCounts($courses, [], [], now()));
        $this->assertSame(1, $queries);
    }

    #[TestWith(['date'])]
    #[TestWith(['count'])]
    public function test_opening_date_rebuild_retires_the_old_weekday_cutoffs(string $mode): void
    {
        $course = $this->course($mode, ['RemainingSessions' => 4]);
        $this->editWeekdays($course, [3]);
        $this->assertNotEmpty($this->history($course));
        $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
            'first_class_date' => '2026-04-01', 'force_rebuild_if_mismatch' => true,
        ])->assertOk();
        $course->refresh();
        $this->assertSame([], $this->history($course));
        $this->assertSame([], $this->listed($course));
        $this->assertSame([], $this->posted($course));
        $this->assertSame(array_slice(['2026-04-01', '2026-04-08', '2026-04-15', '2026-04-22', '2026-04-29'], 0, $mode === 'date' ? 5 : 4), $this->listed($course, 'materialized'));
    }

    public function test_opening_date_partial_sync_keeps_the_cutoffs_for_protected_history(): void
    {
        $course = $this->course('date');
        $old = $this->lesson($course, '2026-04-06', null);
        $this->editWeekdays($course, [3]);
        $prior = $this->history($course);
        $this->assertNotEmpty($prior);
        $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
            'first_class_date' => '2026-04-01', 'force_rebuild_if_mismatch' => true,
        ])->assertOk();
        $course->refresh();
        $this->assertSame($prior, $this->history($course));
        $this->assertSame('attended', $old->fresh()->Status);
        $this->assertSame(['2026-04-13', '2026-04-20'], $this->listed($course));
    }

    public function test_a_past_monthly_slot_can_be_booked_only_at_the_pre_edit_time(): void
    {
        $course = $this->course('date', ['week1' => 1, 'time1' => '15:00:00']);
        $this->withHeaders($this->headers)->putJson("/api/v1/student-classes/{$course->ID}", [
            'day_time_slots' => [['day' => 1, 'start_time' => '15:00', 'duration_minutes' => 60]],
        ])->assertOk();
        $this->withHeaders($this->headers)->postJson('/api/v1/class-sessions/ensure-projected', [
            'student_class_id' => $course->ID, 'branch_id' => 1, 'session_date' => '2026-04-13', 'start_time' => '10:00',
        ])->assertSuccessful();
        $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-04-13', 'StartTime' => '10:00:00']);
        $this->editWeekdays($course, [1, 3]);
        $this->withHeaders($this->headers)->postJson('/api/v1/class-sessions/ensure-projected', [
            'student_class_id' => $course->ID, 'branch_id' => 1, 'session_date' => '2026-04-15', 'start_time' => '10:00',
        ])->assertUnprocessable();
    }

    public function test_teacher_daily_monthly_attendance_materializes_only_the_slots_for_that_historical_date(): void
    {
        $teacher = User::create(['LoginName' => 'qa-monthly-history@example.test', 'Name' => '測試', 'PSW' => 'secret', 'type' => 'T', 'MustChangePassword' => false, 'phone' => 900000001]);
        UserCampus::create(['UserID' => $teacher->id, 'CampusID' => 1, 'Admin' => 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $teacher->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $course = $this->course('date', ['TeacherID' => $teacher->id]);
        $this->editWeekdays($course, [1, 3]);
        foreach (['2026-04-15', '2026-04-13'] as $date) {
            $this->withHeaders(['Authorization' => "Bearer {$token}"])
                ->getJson("/api/v1/class-sessions?branch_id=1&start={$date}&end={$date}")->assertOk();
        }
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-04-15']);
        $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-04-13', 'StartTime' => '10:00:00']);
    }

    public function test_first_explicit_weekday_preserves_a_count_package_members_prior_sibling_fallback(): void
    {
        $course = $this->course('count', ['week' => null, 'time' => null, 'PackageID' => 6582, 'SessionCount' => 8]);
        StudentClass::whereKey($this->course('count', ['PackageID' => 6582, 'TeacherID' => 88])->ID)->update(['StudentID' => $course->StudentID]);
        $this->editWeekdays($course, [3]);
        $this->assertContains('2026-04-13', $this->listed($course));
        $this->assertNotContains('2026-04-15', $this->listed($course));
        $this->assertSame('16:00', $this->history($course)['2026-04-22'][1][0]['start']);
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
