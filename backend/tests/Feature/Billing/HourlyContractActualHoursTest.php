<?php

// ABOUTME: #6879 an hourly count contract is priced on the hours of its own lessons, not on the stored whole-hour total.
// ABOUTME: Covers the stale and fractional shapes, contracts with money on them, untouched contract kinds and campus scope.

namespace Tests\Feature\Billing;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\PaymentReport;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\Billing\HourlyContractHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\HourlyCourseFixture;
use Tests\TestCase;

final class HourlyContractActualHoursTest extends TestCase
{
    use RefreshDatabase;
    use HourlyCourseFixture;

    private const LOOKUP = '/api/v1/admin/student-classes/lookup';

    /** 8 lessons bought at 825 an hour, 3 already taught; stored as 16 hours = 13,200. */
    private function contract(array $overrides = []): array
    {
        return $this->makeDirectorAndCourse($overrides + [
            'Rate' => 825, 'rate_unit' => 'hour', 'SessionCount' => 8, 'RemainingSessions' => 5, 'UsedSessions' => 3,
            'TotalHours' => 16, 'SessionDuration' => 120, 'Charge' => 13200, 'StartDate' => '2026-12-01',
        ]);
    }

    /**
     * @param list<array{0:string,1:string,2?:string,3?:int|null}> $shape [start, end, status, session_charge] per lesson
     * @return list<int> lesson ids
     */
    private function lessons(StudentClass $course, array $shape): array
    {
        $ids = [];
        foreach ($shape as $i => $lesson) {
            $status = $lesson[2] ?? 'scheduled';
            $ids[] = DB::table('ClassSession')->insertGetId([
                'StudentClassID' => $course->ID,
                'SessionDate' => $status === 'scheduled' ? sprintf('2030-01-%02d', $i + 1) : sprintf('2026-12-%02d', $i + 1),
                'StartTime' => $lesson[0], 'EndTime' => $lesson[1], 'Status' => $status, 'session_charge' => $lesson[3] ?? null,
            ]);
        }

        return $ids;
    }

    /** Seven two-hour lessons and one one-hour lesson: 15 hours. */
    private function fifteenHours(StudentClass $course): array
    {
        return $this->lessons($course, [
            ...array_fill(0, 3, ['19:30', '21:30', 'attended']),
            ...array_fill(0, 4, ['19:30', '21:30']),
            ['20:00', '21:00'],
        ]);
    }

    private function resave(string $token, StudentClass $course): void
    {
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/student-classes/{$course->ID}", ['rate_per_30min' => (int) $course->Rate])->assertOk();
    }

    public function test_resaving_a_partly_taught_contract_prices_the_hours_of_its_lessons(): void
    {
        [$token, $course] = $this->contract();
        $this->fifteenHours($course);

        $this->resave($token, $course);

        $course->refresh();
        $this->assertSame(12375, (int) $course->Charge); // 825 x 15, not 825 x 16
        $this->assertSame(-825, (int) $course->actual_hours_adjustment);
        $this->assertSame(16, (int) $course->TotalHours); // the sold whole-hour figure is left for its other readers

        $this->resave($token, $course); // settling twice changes nothing
        $this->assertSame(12375, (int) $course->refresh()->Charge);
    }

    public static function singleLessonPrices(): array
    {
        return [
            'switch from a per-lesson price' => ['session', 825],
            'resave an hourly price based on three whole hours' => ['hour', 2475],
        ];
    }

    #[DataProvider('singleLessonPrices')]
    public function test_saving_a_single_150_minute_lesson_prices_two_and_a_half_hours(string $unit, int $charge): void
    {
        // In-app #707: 150 minutes at 825 per hour rounds once, from 2062.50 to 2063.
        [$token, $course] = $this->contract([
            'SessionCount' => 1, 'RemainingSessions' => 1, 'UsedSessions' => 0,
            'SessionDuration' => 150, 'TotalHours' => 3, 'rate_unit' => $unit, 'Charge' => $charge,
        ]);
        $this->lessons($course, [['13:00', '15:30']]);

        foreach (['save', 'repeat'] as $step) {
            $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", [
                'rate_unit' => 'hour', 'rate_per_30min' => 825, 'sessions_purchased' => 1,
            ])->assertOk();

            $course->refresh();
            $this->assertSame('hour', $course->rate_unit);
            $this->assertSame(2063, (int) $course->Charge, $step);
            $this->assertSame(-412, (int) $course->actual_hours_adjustment);
            $this->assertSame(3, (int) $course->TotalHours);
        }

        $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")->assertOk()
            ->assertJsonPath('estimated_amount', 2063)->assertJsonPath('charged_sessions', 1);
        $this->assertFalse(Invoice::query()->where('StudentClassID', $course->ID)->exists());
    }

    public function test_saving_an_unchanged_rate_after_settlement_and_billing_preserves_the_exact_fee(): void
    {
        [$token, $course] = $this->contract();
        $this->fifteenHours($course);
        app(HourlyContractHours::class)->settle((int) $course->ID);
        $this->assertSame([12375, -825], [(int) $course->refresh()->Charge, (int) $course->actual_hours_adjustment]);
        $invoice = Invoice::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
            'IssueDate' => '2026-12-01', 'TotalAmount' => 12375, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $before = $invoice->fresh()->getRawOriginal();

        $this->resave($token, $course);
        $this->assertSame(12375, (int) $course->refresh()->Charge);
        $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", [
            'rate_unit' => 'hour', 'rate_per_30min' => 825, 'sessions_purchased' => 8,
        ])->assertOk()->assertJsonPath('Charge', 12375);
        $this->assertSame(-825, (int) $course->refresh()->actual_hours_adjustment);
        $this->assertSame($before, $invoice->fresh()->getRawOriginal());
        $state = app(HourlyContractHours::class)->forCourses([$course])[$course->ID];
        $this->assertSame([true, false], [$state['locked'], $state['differs']]);
    }

    public function test_saving_unchanged_terms_after_an_exact_fractional_enrollment_and_payment_keeps_the_fee(): void
    {
        [$token, $course] = $this->contract(['SessionCount' => 3, 'RemainingSessions' => 3, 'UsedSessions' => 0,
            'TotalHours' => 8, 'SessionDuration' => 150, 'Charge' => 6188, 'Paid' => 1]);
        $this->lessons($course, array_fill(0, 3, ['18:00', '20:30']));
        $this->resave($token, $course);
        $this->assertSame(6188, (int) $course->refresh()->Charge);
        $this->assertNull($course->actual_hours_adjustment);
    }

    public function test_shortening_a_lesson_in_the_lesson_editor_ends_on_the_same_amount(): void
    {
        [$token, $course] = $this->contract();
        $ids = $this->lessons($course, [...array_fill(0, 3, ['19:30', '21:30', 'attended']), ...array_fill(0, 5, ['19:30', '21:30'])]);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])->patchJson('/api/v1/class-sessions/' . end($ids), [
            'status' => 'scheduled', 'start_time' => '20:00', 'end_time' => '21:00',
        ])->assertOk();

        $this->assertSame(12375, (int) $course->refresh()->Charge);
        $this->resave($token, $course);
        $this->assertSame(12375, (int) $course->refresh()->Charge);
    }

    /** #6879: the reschedule endpoint must recognize both a precise enrollment fee and an editor-generated fee. */
    private function moveLastLesson(string $token, StudentClass $course, string $end): void
    {
        $this->withToken($token)->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $course->ID, 'old_date' => sprintf('2030-01-%02d', $course->SessionCount),
            'old_start_time' => '18:00', 'new_date' => '2030-01-09', 'start_time' => '18:00', 'end_time' => $end,
        ])->assertOk();
        $course->refresh();
    }

    public function test_first_move_of_an_exact_fractional_enrollment_reprices_the_aggregate(): void
    {
        [$token, $course] = $this->contract(['SessionCount' => 3, 'RemainingSessions' => 3, 'UsedSessions' => 0,
            'TotalHours' => 8, 'SessionDuration' => 150, 'Charge' => 6188]);
        $this->lessons($course, array_fill(0, 3, ['18:00', '20:30']));

        $this->moveLastLesson($token, $course, '20:00');
        $this->assertSame(5775, (int) $course->Charge); // 2.5 + 2.5 + 2 hours
        $this->assertSame(-825, (int) $course->actual_hours_adjustment);
        app(HourlyContractHours::class)->settleAndRefresh($course);
        $this->assertSame(5775, (int) $course->Charge);
    }

    public function test_returning_an_editor_shortened_lesson_to_two_hours_by_rescheduling_reprices_it(): void
    {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $ids = $this->lessons($course, array_fill(0, 8, ['18:00', '20:00']));
        $this->withToken($token)->patchJson('/api/v1/class-sessions/' . end($ids), [
            'status' => 'scheduled', 'end_time' => '19:00',
        ])->assertOk();
        $this->assertSame(12375, (int) $course->refresh()->Charge);

        $this->moveLastLesson($token, $course, '20:00');
        $this->assertSame(13200, (int) $course->Charge);
        $this->assertSame(1650, (int) DB::table('ClassSession')->where('id', end($ids))->value('session_charge'));
        $state = app(HourlyContractHours::class)->forCourses([$course])[$course->ID];
        $this->assertFalse($state['review']);
        $this->assertFalse($state['differs']);
    }

    public function test_move_does_not_turn_a_manually_priced_lesson_into_an_automatic_edit(): void
    {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8, 'Charge' => 12800]);
        $shape = array_fill(0, 8, ['18:00', '20:00']);
        $shape[7] = ['18:00', '20:00', 'scheduled', 1250];
        $ids = $this->lessons($course, $shape);
        $this->moveLastLesson($token, $course, '19:00');
        $this->assertSame(12800, (int) $course->Charge);
        $this->assertNull($course->actual_hours_adjustment);
        $this->assertSame(1250, (int) DB::table('ClassSession')->where('id', end($ids))->value('session_charge'));
    }

    public function test_moving_a_billed_lesson_keeps_the_contract_and_invoice_intact(): void
    {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $this->lessons($course, array_fill(0, 8, ['18:00', '20:00']));
        $invoice = Invoice::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
            'IssueDate' => '2026-12-01', 'TotalAmount' => 13200, 'PaidAmount' => 0, 'Status' => 'unpaid']);

        $this->moveLastLesson($token, $course, '19:00');
        $this->assertSame(13200, (int) $course->Charge);
        $this->assertSame(13200, (int) $invoice->refresh()->TotalAmount);
    }

    public function test_first_editor_change_of_an_exact_fractional_enrollment_reprices_the_aggregate(): void
    {
        [$token, $course] = $this->contract(['SessionCount' => 3, 'RemainingSessions' => 3, 'UsedSessions' => 0,
            'TotalHours' => 8, 'SessionDuration' => 150, 'Charge' => 6188]);
        $ids = $this->lessons($course, array_fill(0, 3, ['18:00', '20:30']));

        $this->withToken($token)->patchJson('/api/v1/class-sessions/' . end($ids), [
            'status' => 'scheduled', 'end_time' => '20:00',
        ])->assertOk();
        $this->assertSame(5775, (int) $course->refresh()->Charge);
    }

    public function test_moving_a_lesson_to_a_shorter_slot_reprices_the_contract(): void
    {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $this->lessons($course, array_fill(0, 8, ['19:30', '21:30']));

        $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $course->ID, 'old_date' => '2030-01-08', 'old_start_time' => '19:30',
            'new_date' => '2030-01-09', 'start_time' => '20:00', 'end_time' => '21:00',
        ])->assertOk();

        $this->assertSame(12375, (int) $course->refresh()->Charge);
    }

    public function test_ninety_minute_lessons_are_not_rounded_to_whole_hours(): void
    {
        // 3 x 1.5 h = 4.5 h was stored as 5 h (4,125). 825 x 4.5 = 3,712.5, rounded once on the total.
        [$token, $course] = $this->contract(['SessionCount' => 3, 'RemainingSessions' => 3, 'UsedSessions' => 0,
            'TotalHours' => 5, 'SessionDuration' => 90, 'Charge' => 4125]);
        $this->lessons($course, array_fill(0, 3, ['18:00', '19:30']));

        $this->resave($token, $course);

        $this->assertSame(3713, (int) $course->refresh()->Charge);
    }

    public function test_a_fee_that_is_not_rate_times_stored_hours_is_left_for_a_person(): void
    {
        [, $course] = $this->contract(['Charge' => 12700]); // 500 off, or old wrong data: the system cannot tell which
        $this->fifteenHours($course);

        $state = app(HourlyContractHours::class)->settle((int) $course->ID);

        $this->assertSame([true, false, -825], [$state['review'], $state['locked'], $state['adjustment']]);
        $this->assertSame(12700, (int) $course->refresh()->Charge);
        $row = $this->getJson(self::LOOKUP . "?ids={$course->ID}", $this->superAdmin())->assertOk()->json('data.0');
        $this->assertStringContainsString('實際上課時數與合約金額不同', $row['money_note']);
    }

    public function test_cancelled_and_leave_lessons_are_not_hours_and_their_replacement_is(): void
    {
        [, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $this->lessons($course, [
            ...array_fill(0, 7, ['19:30', '21:30']),
            ['19:30', '21:30', 'leave'], ['19:30', '21:30', 'cancelled'],
            ['20:00', '21:00'], // the lesson appended after the leave
        ]);

        app(HourlyContractHours::class)->settle((int) $course->ID);

        $this->assertSame(12375, (int) $course->refresh()->Charge);
    }

    public function test_a_lesson_not_scheduled_yet_keeps_the_length_it_was_sold_at(): void
    {
        [, $course] = $this->contract();
        $this->lessons($course, [...array_fill(0, 3, ['19:30', '21:30', 'attended']), ['20:00', '21:00']]); // 4 of 8 exist

        app(HourlyContractHours::class)->settle((int) $course->ID);

        $this->assertSame(12375, (int) $course->refresh()->Charge); // 3 x 2 h + 1 h + 4 unscheduled x 2 h
    }

    public function test_unscheduled_ninety_minute_lessons_count_as_ninety_minutes(): void
    {
        // Stored 5 h for 3 x 1.5 h: one lesson exists; the two not scheduled yet are 90 minutes each, not 5 h / 3.
        [, $course] = $this->contract(['SessionCount' => 3, 'RemainingSessions' => 3, 'UsedSessions' => 0,
            'TotalHours' => 5, 'SessionDuration' => 90, 'Charge' => 4125]);
        $this->lessons($course, [['18:00', '19:30']]);

        app(HourlyContractHours::class)->settle((int) $course->ID);

        $this->assertSame(3713, (int) $course->refresh()->Charge);
    }

    public function test_unscheduled_lessons_of_an_unknown_length_are_left_for_a_person(): void
    {
        // Stored 16 h for 8 lessons, but the contract now says 90-minute lessons: what the missing four were sold at is unknown.
        [, $course] = $this->contract(['SessionDuration' => 90]);
        $this->lessons($course, [...array_fill(0, 3, ['19:30', '21:30', 'attended']), ['20:00', '21:00']]);

        $state = app(HourlyContractHours::class)->settle((int) $course->ID);

        $this->assertTrue($state['review']);
        $this->assertSame(13200, (int) $course->refresh()->Charge);
    }

    public function test_switching_to_a_price_per_lesson_drops_the_hours_adjustment(): void
    {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $this->lessons($course, [...array_fill(0, 7, ['19:30', '21:30']), ['20:00', '21:00']]);
        app(HourlyContractHours::class)->settle((int) $course->ID);
        $this->assertSame(12375, (int) $course->refresh()->Charge);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])->putJson("/api/v1/student-classes/{$course->ID}", [
            'rate_per_30min' => 1000, 'rate_unit' => 'session', 'sessions_purchased' => 8,
        ])->assertOk();

        $course->refresh();
        $this->assertSame(8000, (int) $course->Charge);
        $this->assertNull($course->actual_hours_adjustment);
    }

    public static function excludedEditorFees(): array
    {
        return [['20:00', '21:00', 825, 825], ['18:30', '21:30', 2475, -825]];
    }

    #[DataProvider('excludedEditorFees')]
    public function test_switch_to_per_session_removes_both_sides_of_the_leave_compensation(
        string $start, string $end, int $lessonFee, int $offset
    ): void {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $ids = $this->lessons($course, array_fill(0, 8, ['19:30', '21:30']));
        $url = '/api/v1/class-sessions/' . end($ids);
        $this->withToken($token)->patchJson($url, ['status' => 'scheduled', 'start_time' => $start, 'end_time' => $end])
            ->assertOk()->assertJsonPath('session.session_charge', $lessonFee);
        $this->assertSame(13200 - $offset, (int) $course->refresh()->Charge);
        $this->withToken($token)->patchJson($url, ['status' => 'leave'])->assertOk();
        $this->assertSame([13200, $offset], [(int) $course->refresh()->Charge, (int) $course->actual_hours_adjustment]);
        $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", [
            'rate_per_30min' => 1000, 'rate_unit' => 'session', 'sessions_purchased' => 8,
        ])->assertOk();
        $this->assertSame(8000, (int) $course->refresh()->Charge);
        $this->assertNull($course->actual_hours_adjustment);
    }

    public function test_a_much_lower_rate_reprices_a_settled_contract_instead_of_zeroing_it(): void
    {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $this->lessons($course, [...array_fill(0, 7, ['19:30', '21:30']), ['20:00', '21:00']]);
        app(HourlyContractHours::class)->settle((int) $course->ID);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/student-classes/{$course->ID}", ['rate_per_30min' => 50])->assertOk();

        $course->refresh();
        $this->assertSame([750, -50], [(int) $course->Charge, (int) $course->actual_hours_adjustment]); // 50 x 15
    }

    public function test_marking_the_short_lesson_as_leave_reprices_the_contract(): void
    {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $ids = $this->lessons($course, [...array_fill(0, 7, ['19:30', '21:30']), ['20:00', '21:00']]);
        app(HourlyContractHours::class)->settle((int) $course->ID);
        $this->assertSame(12375, (int) $course->refresh()->Charge);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson('/api/v1/class-sessions/' . end($ids), ['status' => 'leave'])->assertOk();

        // The one-hour lesson no longer counts; its replacement (or the lesson still to schedule) is a two-hour one.
        $this->assertSame(13200, (int) $course->refresh()->Charge);
        $this->withToken($token)->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => end($ids)])->assertOk();
        $this->assertRestoredShortLesson($course);
    }

    private function assertRestoredShortLesson(StudentClass $course): void
    {
        $course->refresh();
        $this->assertSame(12375, (int) $course->Charge);
        $state = app(HourlyContractHours::class)->forCourses([$course])[$course->ID];
        $this->assertSame([900, false, false], [$state['actual_minutes'], $state['review'], $state['differs']]);
        $this->assertSame(8, DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('Status', 'scheduled')->count());
    }

    public function test_undoing_leave_after_billing_preserves_the_invoice_and_flags_the_difference(): void
    {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $ids = $this->lessons($course, [...array_fill(0, 7, ['19:30', '21:30']), ['20:00', '21:00']]);
        app(HourlyContractHours::class)->settle((int) $course->ID);
        $this->withToken($token)->patchJson('/api/v1/class-sessions/' . end($ids), ['status' => 'leave'])->assertOk();
        $this->assertSame(13200, (int) $course->refresh()->Charge);
        $invoice = Invoice::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
            'IssueDate' => '2026-12-01', 'TotalAmount' => 13200, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $before = $invoice->fresh()->getRawOriginal();
        $this->withToken($token)->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => end($ids)])->assertOk();
        $this->assertSame(13200, (int) $course->refresh()->Charge);
        $this->assertSame($before, $invoice->fresh()->getRawOriginal());
        $state = app(HourlyContractHours::class)->forCourses([$course])[$course->ID];
        $this->assertSame([900, true, true], [$state['actual_minutes'], $state['locked'], $state['differs']]);
    }

    public function test_leave_after_a_lesson_editor_retime_releases_the_recorded_delta_exactly_once(): void
    {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $ids = $this->lessons($course, array_fill(0, 8, ['19:30', '21:30']));
        $url = '/api/v1/class-sessions/' . end($ids);
        $this->withToken($token)->patchJson($url, ['status' => 'scheduled', 'start_time' => '20:00', 'end_time' => '21:00'])
            ->assertOk()->assertJsonPath('session.session_charge', 825);
        $this->assertSame(12375, (int) $course->refresh()->Charge);

        $this->withToken($token)->patchJson($url, ['status' => 'leave'])->assertOk();
        $this->assertSame(13200, (int) $course->refresh()->Charge);
        $state = app(HourlyContractHours::class)->settle((int) $course->ID);
        $this->assertSame([960, false, false], [$state['actual_minutes'], $state['review'], $state['differs']]);
        $this->assertSame(13200, (int) $course->refresh()->Charge);
        $this->withToken($token)->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => end($ids)])->assertOk();
        $this->assertRestoredShortLesson($course);
    }

    public function test_calendar_leave_and_undo_settle_the_short_lesson_through_the_marker(): void
    {
        [$token, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $ids = $this->lessons($course, [...array_fill(0, 7, ['19:30', '21:30']), ['20:00', '21:00']]);
        app(HourlyContractHours::class)->settle((int) $course->ID);
        $this->assertRestoredShortLesson($course);
        $this->withToken($token)->postJson('/api/v1/schedules/leave-by-session', ['class_session_id' => end($ids)])->assertOk();
        $this->assertSame(13200, (int) $course->refresh()->Charge);
        $marker = \App\Models\Schedule::where('student_course_id', $course->ID)->where('status', 'leave')->sole();
        $this->withToken($token)->postJson("/api/v1/schedules/{$marker->id}/undo-leave")->assertOk();
        $this->assertRestoredShortLesson($course);
    }

    public function test_variable_replacement_hours_and_leave_delta_agree_on_the_slip_and_lookup(): void
    {
        [$token, $course] = $this->contract(['Charge' => 12375]);
        $this->lessons($course, [...array_fill(0, 7, ['19:30', '21:30']), ['20:00', '21:00', 'leave', 825], ['18:00', '19:30']]);
        $hours = app(HourlyContractHours::class);
        $hours->settle((int) $course->ID);
        $this->assertSame(12788, (int) $course->refresh()->Charge); // 825 x 15.5
        $this->assertFalse($hours->settle((int) $course->ID)['differs']);
        $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
            ->assertOk()->assertJsonPath('estimated_amount', 12788)->assertJsonPath('charged_sessions', 8);
        $row = $this->getJson(self::LOOKUP . "?ids={$course->ID}", $this->superAdmin())->assertOk()->json('data.0');
        $this->assertSame([12788, 15.5, 12788, '尚未開帳單'], [$row['charge'], $row['quantity'], $row['rate_x_sessions'], $row['money_note']]);
    }

    public function test_a_hand_typed_fee_on_a_cancelled_lesson_cannot_explain_a_discount(): void
    {
        [, $course] = $this->contract(['Charge' => 12450]);
        $this->lessons($course, [...array_fill(0, 8, ['19:30', '21:30']), ['20:00', '21:00', 'cancelled', 900]]);
        $state = app(HourlyContractHours::class)->settle((int) $course->ID);
        $this->assertTrue($state['review']);
        $this->assertSame(12450, (int) $course->refresh()->Charge);
    }

    public function test_excluded_short_lesson_with_a_billed_delta_is_visible_to_the_audit_and_not_repriced(): void
    {
        [, $course] = $this->contract(['Charge' => 12375, 'Paid' => 1]);
        $this->lessons($course, [...array_fill(0, 8, ['19:30', '21:30']), ['20:00', '21:00', 'leave', 825]]);
        $state = app(HourlyContractHours::class)->settle((int) $course->ID);
        $this->assertSame([960, true, true], [$state['actual_minutes'], $state['locked'], $state['differs']]);
        $this->assertSame(12375, (int) $course->refresh()->Charge);
        $this->artisan('billing:hourly-hours-audit', ['--json' => true])
            ->expectsOutputToContain('"amount_difference":825,"money_on_it":true')->assertSuccessful();
    }

    public function test_fractional_hour_slip_keeps_the_full_purchased_count_after_settlement(): void
    {
        [$token, $course] = $this->contract(['SessionCount' => 3, 'RemainingSessions' => 1, 'UsedSessions' => 2,
            'TotalHours' => 8, 'SessionDuration' => 150, 'Charge' => 6188]);
        $this->lessons($course, [['18:00', '20:30', 'attended'], ['18:00', '20:30', 'attended'], ['18:00', '20:30']]);
        $url = "/api/v1/alerts/tuition-slip/{$course->ID}";
        foreach (['before', 'after'] as $when) {
            if ($when === 'after') {
                app(HourlyContractHours::class)->settle((int) $course->ID);
                $this->assertSame(-412, (int) $course->refresh()->actual_hours_adjustment);
            }
            $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('estimated_amount', 6188)
                ->assertJsonPath('charged_sessions', 3)->assertJsonPath('remaining_sessions', 1);
        }
    }

    public function test_unscheduled_lessons_on_slots_of_different_lengths_are_left_for_a_person(): void
    {
        // Monday 2 h, Wednesday 1 h, Monday 2 h = 5 h (4,125). The missing Monday is not the 90-minute average.
        [, $course] = $this->contract(['SessionCount' => 3, 'RemainingSessions' => 3, 'UsedSessions' => 0, 'TotalHours' => 5,
            'Charge' => 4125, 'SessionDuration' => 120, 'week1' => 1, 'duration1' => 120, 'week2' => 3, 'duration2' => 60]);
        $this->lessons($course, [['18:00', '20:00'], ['18:00', '19:00']]);

        $state = app(HourlyContractHours::class)->settle((int) $course->ID);

        $this->assertTrue($state['review']);
        $this->assertSame(4125, (int) $course->refresh()->Charge);
    }

    public function test_a_new_contract_created_with_the_exact_fee_is_already_right(): void
    {
        // Enrollment stores the exact fee and whole hours: 825 x 3 x 2.5 h = 6,187.5 -> 6,188, TotalHours 8.
        [$token, $course] = $this->contract(['SessionCount' => 3, 'RemainingSessions' => 3, 'UsedSessions' => 0,
            'TotalHours' => 8, 'SessionDuration' => 150, 'Charge' => 6188]);
        $this->lessons($course, array_fill(0, 3, ['18:00', '20:30']));

        $state = app(HourlyContractHours::class)->forCourses([$course])[$course->ID];
        $this->assertSame([false, false], [$state['review'], $state['differs']]);
        $this->artisan('billing:hourly-hours-audit', ['--json' => true])
            ->expectsOutput(json_encode(['read_only' => true, 'campus_id' => null, 'rows' => []]))->assertSuccessful();

        $row = $this->getJson(self::LOOKUP . "?ids={$course->ID}", $this->superAdmin())->assertOk()->json('data.0');
        $this->assertSame([6188, 7.5, 6188, '尚未開帳單'], [$row['charge'], $row['quantity'], $row['rate_x_sessions'], $row['money_note']]);

        $this->resave($token, $course);
        $this->assertSame(6188, (int) $course->refresh()->Charge);

        // Shortening one lesson by an hour afterwards moves the fee by that hour: 825 x 6.5 = 5,362.5.
        $id = (int) DB::table('ClassSession')->where('StudentClassID', $course->ID)->max('id');
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/class-sessions/{$id}", ['status' => 'scheduled', 'end_time' => '19:30'])->assertOk();
        $this->assertSame(5363, (int) $course->refresh()->Charge);
    }

    public function test_a_fee_typed_for_one_lesson_is_left_alone(): void
    {
        [, $course] = $this->contract(['Charge' => 12450]); // one lesson priced by hand at 900 instead of 1,650
        $this->lessons($course, [...array_fill(0, 7, ['19:30', '21:30']), ['20:00', '21:00', 'scheduled', 900]]);

        $state = app(HourlyContractHours::class)->settle((int) $course->ID);

        $this->assertSame([0, true, true], [$state['adjustment'], $state['review'], $state['differs']]);
        $this->assertSame(12450, (int) $course->refresh()->Charge);
        // 15 hours on a fee the system will not touch: still listed for a person, and noted in the lookup.
        $this->artisan('billing:hourly-hours-audit', ['--json' => true])->expectsOutputToContain('"student_class_id":' . $course->ID . ',')->assertSuccessful();
        $row = $this->getJson(self::LOOKUP . "?ids={$course->ID}", $this->superAdmin())->assertOk()->json('data.0');
        $this->assertStringContainsString('實際上課時數與合約金額不同', $row['money_note']);
    }

    public static function terminalClosures(): array
    {
        return [['waived'], ['refunded']];
    }

    #[DataProvider('terminalClosures')]
    public function test_a_memo_edit_cannot_reprice_a_terminal_course_without_payment_records(string $reason): void
    {
        [$token, $course] = $this->contract(['Stop' => 1, 'closed_reason' => $reason]);
        $this->fifteenHours($course);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/student-classes/{$course->ID}", ['memo' => '更新備註'])->assertOk();

        $course->refresh();
        $this->assertSame(['更新備註', $reason, 1, 13200, null],
            [$course->Memo, $course->closed_reason, (int) $course->Stop, (int) $course->Charge, $course->actual_hours_adjustment]);
        $state = app(HourlyContractHours::class)->forCourses([$course])[$course->ID];
        $this->assertSame([true, true], [$state['locked'], $state['differs']]);
    }

    public function test_settlement_preserves_the_historical_adjustment_on_a_waived_per_lesson_course(): void
    {
        [, $course] = $this->contract(['rate_unit' => 'session', 'Stop' => 1, 'closed_reason' => 'waived']);
        $course->forceFill(['actual_hours_adjustment' => -825])->save();

        $this->assertNull(app(HourlyContractHours::class)->settle((int) $course->ID));
        $this->assertSame(-825, (int) $course->refresh()->actual_hours_adjustment);
    }

    public static function moneyOnIt(): array
    {
        return [['open_invoice'], ['void_invoice'], ['paid_flag'], ['pending_report']];
    }

    #[DataProvider('moneyOnIt')]
    public function test_a_contract_with_money_on_it_keeps_its_fee_and_says_the_hours_differ(string $state): void
    {
        [$token, $course] = $this->contract(['Paid' => $state === 'paid_flag' ? 1 : 0]);
        $this->fifteenHours($course);
        if (str_ends_with($state, 'invoice')) {
            Invoice::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-12-01',
                'TotalAmount' => 13200, 'PaidAmount' => 0, 'Status' => $state === 'void_invoice' ? 'void' : 'unpaid']);
        }
        if ($state === 'pending_report') {
            PaymentReport::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
                'reported_by_name' => 'Synthetic payer', 'payment_date' => '2026-12-01', 'payment_method' => 'cash',
                'reported_amount' => 13200, 'status' => 'pending', 'report_token_hash' => hash('sha256', $state),
                'token_expires_at' => now()->addDay()]);
        }

        $this->resave($token, $course);

        $course->refresh();
        $this->assertSame(13200, (int) $course->Charge);
        $this->assertNull($course->actual_hours_adjustment);
        $row = $this->getJson(self::LOOKUP . "?ids={$course->ID}", $this->superAdmin())->assertOk()->json('data.0');
        $this->assertStringContainsString('實際上課時數與帳單不同', $row['money_note']);
        $this->assertStringNotContainsString('單價×堂數不同', $row['money_note']);
    }

    public function test_the_lookup_shows_the_hours_the_fee_now_stands_on(): void
    {
        [, $course] = $this->contract();
        $this->fifteenHours($course);
        app(HourlyContractHours::class)->settle((int) $course->ID);

        $row = $this->getJson(self::LOOKUP . "?ids={$course->ID}", $this->superAdmin())->assertOk()->json('data.0');

        // The screen prints rate x quantity = rate_x_sessions: 825 x 15 = 12,375.
        $this->assertSame([12375, 15, 12375, '尚未開帳單'], [$row['charge'], $row['quantity'], $row['rate_x_sessions'], $row['money_note']]);
    }

    public static function notHourlyCountContracts(): array
    {
        return [['package'], ['manual'], ['per_session'], ['monthly'], ['actual_duration']];
    }

    #[DataProvider('notHourlyCountContracts')]
    public function test_other_kinds_of_contract_are_not_touched(string $kind): void
    {
        [$token, $course] = $this->contract([
            'rate_unit' => $kind === 'per_session' ? 'session' : 'hour',
            'scheduling_policy' => $kind === 'manual' ? 'manual_occurrence' : 'auto_recurrence',
            'ScheduleMode' => $kind === 'monthly' ? 'date' : 'count',
            'deduction_basis' => $kind === 'actual_duration' ? 'actual_duration' : 'fixed_session',
            'UsedSessions' => 0, 'RemainingSessions' => 8,
        ]);
        if ($kind === 'package') {
            $package = CoursePackage::create(['student_id' => $course->StudentID, 'campus_id' => 1, 'name' => 'Synthetic shared package',
                'billing_mode' => 'count', 'total_sessions' => 8, 'remaining_sessions' => 8, 'used_sessions' => 0, 'rate' => 825,
                'rate_unit' => 'hour', 'class_type' => 'one_on_one', 'paid' => false, 'stop' => false, 'enabled' => true]);
            $course->update(['PackageID' => $package->id]);
        }
        $this->lessons($course, [...array_fill(0, 7, ['19:30', '21:30']), ['20:00', '21:00']]);

        $this->assertNull(app(HourlyContractHours::class)->settle((int) $course->ID));
        $this->assertSame([], app(HourlyContractHours::class)->forCourses([$course->fresh()]));

        $course->refresh();
        $this->assertSame(13200, (int) $course->Charge);
        $this->assertNull($course->actual_hours_adjustment);
    }

    public function test_more_lessons_than_were_bought_is_listed_and_not_charged(): void
    {
        [, $course] = $this->contract(['UsedSessions' => 0, 'RemainingSessions' => 8]);
        $this->lessons($course, array_fill(0, 9, ['19:30', '21:30']));

        $state = app(HourlyContractHours::class)->settle((int) $course->ID);

        $this->assertTrue($state['review']);
        $this->assertSame(13200, (int) $course->refresh()->Charge);
    }

    public function test_the_inventory_lists_ids_and_numbers_for_one_campus_and_writes_nothing(): void
    {
        [, $stale] = $this->contract();
        $this->fifteenHours($stale);
        [, $exact] = $this->contract(['TotalHours' => 16, 'UsedSessions' => 0, 'RemainingSessions' => 8]);
        $this->lessons($exact, array_fill(0, 8, ['19:30', '21:30']));
        [, $elsewhere] = $this->contract();
        $this->fifteenHours($elsewhere);
        $other = Campus::factory()->create();
        $elsewhere->student->update(['CampusID' => $other->id]);

        $this->artisan('billing:hourly-hours-audit', ['--campus' => 1, '--json' => true])
            ->expectsOutput(json_encode(['read_only' => true, 'campus_id' => 1, 'rows' => [[
                'student_class_id' => (int) $stale->ID, 'campus_id' => 1, 'stored_hours' => 16, 'actual_hours' => 15.0,
                'amount_difference' => -825, 'money_on_it' => false, 'review' => false,
            ]]]))->assertSuccessful();

        $this->assertSame([13200, 13200, 13200], [(int) $stale->refresh()->Charge, (int) $exact->refresh()->Charge, (int) $elsewhere->refresh()->Charge]);
        $this->assertNull($stale->actual_hours_adjustment);
    }

    public function test_a_director_of_another_campus_cannot_reprice_the_contract(): void
    {
        [$token, $course] = $this->contract();
        $this->fifteenHours($course);
        $course->student->update(['CampusID' => Campus::factory()->create()->id]);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/student-classes/{$course->ID}", ['rate_per_30min' => 825])->assertForbidden();
        $this->getJson(self::LOOKUP . "?ids={$course->ID}", ['Authorization' => "Bearer {$token}"])->assertForbidden();

        $this->assertSame(13200, (int) $course->refresh()->Charge);
    }

    /** @return array<string, string> */
    private function superAdmin(): array
    {
        $user = User::create(['LoginName' => 'hours-s-' . uniqid() . '@test.com', 'Name' => 'Synthetic S', 'PSW' => 'secret',
            'type' => 'S', 'phone' => '09' . random_int(100000000, 999999999), 'MustChangePassword' => false]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return ['Authorization' => "Bearer {$token}"];
    }
}
