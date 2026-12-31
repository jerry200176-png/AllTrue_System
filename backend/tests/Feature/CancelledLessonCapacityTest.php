<?php

namespace Tests\Feature;

use App\Models\{Campus, ClassSession, CoursePackage, Schedule, StudentClass, StudentSignIn};
use App\Services\{PackageDeductionService, SessionDeductionService};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CancelledLessonFixtures;
use Tests\TestCase;

/** #6686. Restoring a cancelled lesson cannot book the last place a second time. */
final class CancelledLessonCapacityTest extends TestCase
{
    use CancelledLessonFixtures, RefreshDatabase;

    #[TestWith([false]), TestWith([true]), TestWith([false, 'reversed']), TestWith([false, 'other_plan']), TestWith([false, 'one_on_one'])]
    public function test_restoration_joins_an_already_debited_group_slot_only_at_its_target_time(bool $patch, ?string $case = null): void
    {
        [$plan, $members, $rows] = $this->groupPlan(4);
        [$cancelled, $sibling] = $rows['2027-01-01'];
        $this->seedCancellation($cancelled);
        $sibling->update(['Status' => 'attended']);
        if ($case) $this->lesson($members[0], '2027-01-29');
        if ($case === 'one_on_one') $plan->update(['class_type' => 'one_on_one']);
        if ($case === 'other_plan') {
            [$plan, , $other] = $this->groupPlan(4);
            $sibling = $other['2027-01-01'][1];
            $sibling->update(['Status' => 'attended']);
        }
        $this->assertTrue(PackageDeductionService::deductForSession($plan->id, $sibling->StudentClassID, $sibling->id));
        if ($case === 'reversed') $this->assertTrue(PackageDeductionService::reverseForSession($plan->id, $sibling->StudentClassID, $sibling->id));
        if ($case) {
            $this->restore($cancelled)->assertConflict()->assertJsonPath('code', 'restore_quota_full');
            $this->assertSame('cancelled', $cancelled->fresh()->Status);
            return;
        }
        $this->restore($cancelled, patchStatus: true, times: ['start_time' => '18:00', 'end_time' => '19:00'])
            ->assertConflict()->assertJsonPath('code', 'restore_quota_full');
        $this->restore($cancelled, patchStatus: $patch)->assertOk();
        $this->assertSame('scheduled', $cancelled->fresh()->Status);
        $this->assertSame(-1, PackageDeductionService::slotNet($plan->id, ['2027-01-01', '20:00']));
    }

    #[TestWith([false, false]), TestWith([true, false]), TestWith([false, true])]
    public function test_a_replacement_blocks_restoration_until_its_place_is_released(bool $direct, bool $past): void
    {
        [$course, $first] = $this->weekly(2);
        $this->seedCancellation($first);
        $replacement = $this->lesson($course, '2026-12-30');
        $this->assertSame(['12-30', '01-08'], $this->planned($course));
        $audit = $this->auditId($first);
        $balance = $this->numbers($course);
        $before = $first->fresh()->getAttributes();

        if ($past) Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00', 'Asia/Taipei'));
        $refused = $this->restore($first, $audit, $direct, ['start_time' => '18:00', 'end_time' => '19:00']);
        $refused->assertConflict()->assertJsonPath('code', 'restore_quota_full');
        $this->assertSame($before, $first->fresh()->getAttributes());
        $this->assertSame($balance, $this->numbers($course));
        $this->assertSame(['12-30', '01-08'], $this->planned($course));
        $this->assertSame($audit, $this->auditId($first));

        Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei'));
        $this->seedCancellation($replacement);
        $this->restore($first, $audit, $direct)->assertOk();
        $this->assertSame(['01-01', '01-08'], $this->planned($course));
    }

    #[TestWith(['student_id']), TestWith(['campus_id'])]
    public function test_a_mismatched_plan_cannot_authorize_a_restore_or_replacement(string $field): void
    {
        [$plan, $courses, $rows] = $this->groupPlan(5);
        $lesson = $rows['2027-01-01'][0];
        $this->seedCancellation($lesson);
        $audit = $this->auditId($lesson);
        $owner = $field === 'campus_id' ? Campus::factory()->make() : $this->student->replicate();
        $owner->save();
        $plan->forceFill([$field => $owner->getKey()])->save();

        $this->restore($lesson, $audit)->assertConflict();
        $this->restore($lesson, patchStatus: true)->assertConflict();
        $this->submitRequest($this->scheduleRequest($courses[0], '2027-01-03'))->assertConflict();
        $this->assertSame('cancelled', $lesson->fresh()->Status);
        $this->assertSame(['01-08', '01-15', '01-22'], $this->planned($courses[0]));
        $this->assertDatabaseMissing('schedules', ['student_course_id' => $courses[0]->ID, 'schedule_date' => '2027-01-03']);
    }

    #[TestWith([false, false]), TestWith([false, true]), TestWith([true, false]), TestWith([true, true])]
    public function test_restore_uses_the_other_release_and_reopens_a_place_after_cancellation(bool $direct, bool $undoBooking): void
    {
        [$course, $a, $b] = $this->weekly(2);
        $balance = $this->numbers($course);
        $this->cancel($a)->assertOk();
        $this->cancel($b)->assertOk();
        $auditA = $this->auditId($a);
        $auditB = $this->auditId($b);
        $booking = $this->submitRequest($this->scheduleRequest($course, '2026-12-30'))->assertCreated()->json('id');
        $this->assertSame([$b->id], $this->held($course));
        $this->assertSame(['12-30'], $this->planned($course, reload: true));

        $this->restore($a, $auditA, $direct)->assertOk();
        $this->assertSame(['12-30', '01-01'], $this->planned($course, reload: true));
        $this->assertSame([], $this->held($course));
        $this->restore($b, $auditB, $direct)->assertConflict()->assertJsonPath('code', 'restore_quota_full');
        $this->assertSame('cancelled', $b->refresh()->Status);
        ($undoBooking ? $this->http()->postJson("/api/v1/schedules/{$booking}/cancel-makeup") : $this->cancel($a))->assertOk();
        $remaining = $undoBooking ? '01-01' : '12-30';
        $this->assertSame([$remaining], $this->planned($course, reload: true));
        $this->assertCount(1, $this->held($course));
        $this->restore($b, $auditB, $direct)->assertOk();
        $this->assertSame([$remaining, '01-08'], $this->planned($course, reload: true));
        $this->assertSame([], $this->held($course));
        $this->assertSame($balance, $this->numbers($course));
    }

    #[TestWith([false]), TestWith([true]), TestWith([false, 'rescheduled']), TestWith([true, 'leave_requested'])]
    public function test_attendance_cannot_spend_the_same_place_after_restore(bool $direct, string $state = 'scheduled'): void
    {
        [$course, $lesson] = $this->weekly(1);
        $this->cancel($lesson)->assertOk();
        $this->restore($lesson, patchStatus: $direct)->assertOk();
        if ($state !== 'scheduled') $lesson->refresh()->update(['Status' => $state]);
        $this->submitRequest($this->attendanceRequest($course))->assertConflict()->assertJsonPath('code', 'booking_quota_full');
        $sign = $this->studySign((int) $course->StudentID);
        $this->convert($sign->id, $course)->assertConflict()->assertJsonPath('code', 'booking_quota_full');
        $this->assertSame('self_study', $sign->refresh()->Memo);
        $this->assertSame(1, (int) $course->refresh()->RemainingSessions);
        $this->assertSame($state, $lesson->refresh()->Status);
        $this->assertSame('2027-01-01', substr((string) $lesson->SessionDate, 0, 10));
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-12-24']);
    }

    #[TestWith([120, 2]), TestWith([60, 3]), TestWith([null, 2])]
    public function test_makeups_count_unlinked_attendance_once(?int $minutes, int $available): void
    {
        $course = $this->course(['SessionCount' => 2, 'RemainingSessions' => 2, 'SessionDuration' => 120]);
        if ($minutes) $this->assertTrue(SessionDeductionService::deductForSession($course->ID, null, minutes: $minutes));
        else $this->studySign($course->StudentID)->update(['StudentClassID' => $course->ID, 'SessionDeducted' => true, 'Memo' => '']);
        foreach (['2027-01-03', '2027-01-10', '2027-01-17', '2027-01-24'] as $i => $date) {
            $this->submitRequest($this->scheduleRequest($course, $date))->assertStatus($i < $available ? 201 : 409);
        }
    }

    #[TestWith(['extra', false]), TestWith(['normal', true]), TestWith(['normal', false])]
    public function test_half_length_lessons_follow_the_course_billing_mode(string $type, bool $actual): void
    {
        config(['perfflags.actual_duration_deduction_enabled' => $actual]);
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1, 'SessionDuration' => 120,
            'deduction_basis' => 'actual_duration', 'standard_lesson_minutes' => 120]);
        $this->submitRequest($this->scheduleRequest($course, '2026-12-24', $type))->assertCreated();
        $this->submitRequest($this->attendanceRequest($course))->assertCreated();
        if ($actual || $type === 'extra') $this->submitRequest($this->scheduleRequest($course, '2027-01-03', $type))->assertCreated();
        $this->submitRequest($this->scheduleRequest($course, '2027-01-10', $type))->assertConflict()->assertJsonPath('code', 'booking_quota_full');
        if ($type === 'normal') $this->assertDatabaseMissing('schedules', ['student_course_id' => $course->ID, 'type' => 'extra']);
    }

    #[TestWith([false]), TestWith([true])]
    public function test_ended_lesson_on_a_full_plan(bool $convert): void
    {
        [$course] = $this->weekly(4);
        $before = $this->planned($course);
        if ($convert) $this->convert($this->studySign($course->StudentID)->id, $course)->assertOk();
        else $this->submitRequest($this->attendanceRequest($course))->assertCreated();
        $this->assertSame(3, (int) $course->refresh()->RemainingSessions);
        $this->assertSame($before, $this->planned($course));
    }

    #[TestWith([false]), TestWith([true])]
    public function test_a_pending_parent_leave_keeps_only_the_minutes_of_the_makeup(bool $restored): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1, 'SessionDuration' => 120]);
        $id = $this->submitRequest($this->scheduleRequest($course, '2027-01-03'))->assertCreated()->json('id');
        $lesson = ClassSession::whereDate('SessionDate', '2027-01-03')->firstOrFail();
        if ($restored) {
            $this->http()->postJson("/api/v1/schedules/{$id}/cancel-makeup")->assertOk();
            $this->restore($lesson)->assertOk();
        }
        $this->student->update(['Phone' => '0912111001']);
        $token = $this->flushHeaders()->postJson('/api/v1/parent/login', [
            'Name' => $this->student->name, 'Phone' => $this->student->Phone,
        ])->assertOk()->json('token');
        $this->http($token)->postJson("/api/v1/parent/sessions/{$lesson->id}/leave")->assertOk();

        if (!$restored) $this->http()->postJson("/api/v1/schedules/{$id}/cancel-makeup")->assertConflict();
        $this->assertSame('leave_requested', $lesson->refresh()->Status);
        $this->assertDatabaseHas('schedules', ['id' => $id, 'status' => $restored ? 'cancelled' : 'scheduled']);
        $this->assertDatabaseHas('exception_workflows', ['class_session_id' => $lesson->id, 'status' => 'open']);
        $this->assertSame([], $this->held($course));
        $this->submitRequest($this->scheduleRequest($course, '2027-01-10'))->assertCreated();
        $this->submitRequest($this->scheduleRequest($course, '2027-01-17'))->assertConflict()->assertJsonPath('code', 'booking_quota_full');
        $this->assertSame(1, (int) $course->refresh()->RemainingSessions);
    }

    #[TestWith([false]), TestWith([true])]
    public function test_a_rescheduled_half_lesson_with_unmatched_attendance_still_holds_a_full_place(bool $signed): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1, 'SessionDuration' => 120]);
        $this->submitRequest($this->scheduleRequest($course, '2027-01-03'))->assertCreated();
        $lesson = ClassSession::whereDate('SessionDate', '2027-01-03')->firstOrFail();
        $lesson->update(['Status' => 'rescheduled']);
        if ($signed) {
            $this->studySign((int) $course->StudentID)->update([
                'StudentClassID' => $course->ID, 'ClassSessionID' => $lesson->id, 'SessionDeducted' => true,
                'Memo' => '', 'SignInDT' => '2027-01-03 15:00:00',
            ]);
        }
        $this->submitRequest($this->scheduleRequest($course, '2027-01-10'))->assertStatus($signed ? 409 : 201);
    }

    public function test_cancel_makeup_releases_the_place_only_when_the_lesson_still_matches(): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $id = $this->submitRequest($this->scheduleRequest($course, '2027-01-03'))->assertCreated()->json('id');
        $this->assertSame(['01-03'], $this->planned($course));
        $lesson = ClassSession::whereDate('SessionDate', '2027-01-03')->firstOrFail();
        $end = $lesson->EndTime;
        $lesson->update(['EndTime' => '17:00:00']);
        $this->http()->postJson("/api/v1/schedules/{$id}/cancel-makeup")->assertConflict();
        $this->assertSame('scheduled', $lesson->refresh()->Status);
        $this->assertDatabaseHas('schedules', ['id' => $id, 'status' => 'scheduled']);
        $this->assertSame([], $this->held($course));

        $lesson->update(['EndTime' => $end, 'Status' => 'rescheduled']);
        $this->http()->postJson("/api/v1/schedules/{$id}/cancel-makeup")->assertConflict();
        $this->assertSame('rescheduled', $lesson->refresh()->Status);
        $this->assertDatabaseHas('schedules', ['id' => $id, 'status' => 'scheduled']);

        $lesson->update(['Status' => 'scheduled']);
        $this->http()->postJson("/api/v1/schedules/{$id}/cancel-makeup")->assertOk();
        $this->assertCount(1, $this->held($course));
        $this->assertSame([], $this->planned($course, reload: true));
        $this->assertSame(1, (int) $course->refresh()->RemainingSessions);
    }

    #[TestWith([false]), TestWith([true]), TestWith([false, 'student_id']), TestWith([true, 'branch_id'])]
    public function test_only_the_original_partial_makeup_can_be_restored_as_half_a_lesson(bool $patch, ?string $foreign = null): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1, 'SessionDuration' => 120]);
        $id = $this->submitRequest($this->scheduleRequest($course, '2027-01-03'))->assertCreated()->json('id');
        $this->submitRequest($this->scheduleRequest($course, '2027-01-10'))->assertCreated();
        $lesson = ClassSession::whereDate('SessionDate', '2027-01-03')->firstOrFail();
        $this->http()->postJson("/api/v1/schedules/{$id}/cancel-makeup")->assertOk();
        // Even if someone edits the cancelled schedule too, the audit still says the lesson lasted an hour.
        if ($patch) Schedule::whereKey($id)->update(['end_time' => '15:30']);
        $this->restore($lesson, patchStatus: true, times: ['end_time' => '15:30'])->assertConflict()->assertJsonPath('code', 'restore_quota_full');
        if ($patch) Schedule::whereKey($id)->update(['end_time' => '16:00']);
        $this->submitRequest($this->scheduleRequest($course, '2027-01-03', 'normal'))->assertConflict()->assertJsonPath('code', 'booking_quota_full');
        if ($foreign) {
            $owner = $foreign === 'branch_id' ? Campus::factory()->createOne() : tap($this->student->replicate())->save();
            Schedule::whereKey($id)->update([$foreign => $owner->getKey()]);
        }
        $this->restore($lesson, patchStatus: $patch)->assertStatus($foreign ? 409 : 200);
        $this->assertSame($foreign ? 'cancelled' : 'scheduled', $lesson->refresh()->Status);
    }

    #[TestWith([false]), TestWith([true]), TestWith([false, true])]
    public function test_partial_makeup_survives_a_second_cancellation_only_at_its_original_time(bool $changed, bool $sendTime = false): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1, 'SessionDuration' => 120]);
        $id = $this->submitRequest($this->scheduleRequest($course, '2027-01-03'))->assertCreated()->json('id');
        $this->submitRequest($this->scheduleRequest($course, '2027-01-10'))->assertCreated();
        $lesson = ClassSession::whereDate('SessionDate', '2027-01-03')->firstOrFail();
        $this->http()->postJson("/api/v1/schedules/{$id}/cancel-makeup")->assertOk();
        $this->restore($lesson)->assertOk();
        if ($changed) {
            $lesson->refresh()->update(['EndTime' => '15:30:00']);
            Schedule::whereKey($id)->update(['end_time' => '15:30:00']);
        }
        $times = $sendTime ? ['start_time' => '15:00', 'end_time' => '16:00'] : [];
        $this->http()->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'cancelled'] + $times)->assertOk();
        $this->restore($lesson, patchStatus: true)->assertStatus($changed ? 409 : 200);
        $this->assertSame($changed ? 'cancelled' : 'scheduled', $lesson->refresh()->Status);
    }

    #[TestWith([false, 201, 409]), TestWith([true, 200, 422])]
    public function test_a_new_attendance_spends_only_one_release(bool $convert, int $created, int $duplicate): void
    {
        [$course, $first, $second] = $this->weekly(3);
        $this->cancel($first)->assertOk();
        $this->submitRequest($this->attendanceRequest($course, '2027-01-03'))->assertStatus(422);
        $this->assertSame(['01-08', '01-15'], $this->planned($course));
        $this->assertSame([$first->id], $this->held($course));
        $this->assertSame(3, (int) $course->refresh()->RemainingSessions);

        $this->cancel($second)->assertOk();
        $sign = $convert ? $this->studySign((int) $course->StudentID) : null;
        $mark = fn () => $sign ? $this->convert($sign->id, $course) : $this->submitRequest($this->attendanceRequest($course));
        $mark()->assertStatus($created);
        $this->assertSame([$second->id], $this->held($course));
        $mark()->assertStatus($duplicate);
        $this->assertSame([$second->id], $this->held($course));
        $this->assertSame(2, (int) $course->refresh()->RemainingSessions);
    }

    #[TestWith([['15:00' => 'cancelled'], false, 409]), TestWith([['10:00' => 'scheduled', '20:00' => 'scheduled'], false, 409])]
    #[TestWith([[], true, 422])]
    public function test_refused_study_sign_conversion_preserves_lessons_and_balance(array $slots, bool $foreign, int $status): void
    {
        $total = $foreign ? 1 : 2;
        $expected = [];
        $course = $this->course(['SessionCount' => $total, 'RemainingSessions' => $total]);
        foreach ($slots as $time => $state) {
            $lesson = $this->lesson($course, '2026-12-24');
            $lesson->update(['StartTime' => $time, 'EndTime' => Carbon::parse($time)->addHour()->format('H:i')]);
            $expected[$lesson->id] = $state;
            if ($state === 'cancelled') $this->seedCancellation($lesson);
        }
        $owner = $foreign ? tap($this->student->replicate())->save() : $this->student;
        $sign = $this->studySign($owner->id);
        $this->convert($sign->id, $course)->assertStatus($status);
        $lessons = ClassSession::where('StudentClassID', $course->ID)->orderBy('id')->pluck('Status', 'id')->all();
        $this->assertSame($expected, $lessons);
        $this->assertSame('self_study', $sign->refresh()->Memo);
        $this->assertFalse((bool) $sign->SessionDeducted);
        $this->assertSame($total, (int) $course->refresh()->RemainingSessions);
    }

    /** #6911: the other subject of a one-lesson plan took the place, so the first one cannot be debited again. */
    #[TestWith(['one_on_one']), TestWith(['one_on_three'])]
    public function test_a_taught_lesson_is_not_restored_after_another_subject_used_the_plan(string $classType): void
    {
        [$plan, $first, $second] = $this->oneLessonPlan($classType);
        $lesson = $this->teachThenCancel($first, '2026-12-23');
        $other = $this->lesson($second, '2026-12-24');
        $this->mark($other);
        $this->assertSame([1, 0], $this->planBalance($plan));

        $this->assertTaughtRestoreRefused($lesson);
        $this->assertSame([1, 0], $this->planBalance($plan));
        $this->assertSame('attended', $other->refresh()->Status);

        // The place comes back once the other subject gives it up.
        $this->cancel($other)->assertOk();
        $this->restore($lesson)->assertOk();
        $this->assertSame('attended', $lesson->refresh()->Status);
        $this->assertSame([1, 0], $this->planBalance($plan));
    }

    /** #6911: the released place was booked for another day, so the taught lesson would be a second one. */
    public function test_a_taught_lesson_is_not_restored_after_its_place_was_rebooked(): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $lesson = $this->teachThenCancel($course, '2026-12-23');
        $booking = $this->submitRequest($this->scheduleRequest($course, '2027-01-03'))->assertCreated()->json('id');
        $balance = $this->numbers($course);

        $this->assertTaughtRestoreRefused($lesson);
        $this->assertSame(['01-03'], $this->planned($course));
        $this->assertSame($balance, $this->numbers($course));

        $this->http()->postJson("/api/v1/schedules/{$booking}/cancel-makeup")->assertOk();
        $this->restore($lesson)->assertOk();
        $this->assertSame('attended', $lesson->refresh()->Status);
        $this->assertSame([], $this->planned($course, reload: true));
        $this->assertSame(0, (int) $course->refresh()->RemainingSessions);
    }

    /** #6911: a lesson taught on top of a full timetable needs one planned lesson given up before it returns. */
    public function test_a_taught_lesson_beyond_a_full_timetable_returns_after_a_planned_one_is_cancelled(): void
    {
        [$course, $planned] = $this->weekly(4);
        $this->submitRequest($this->attendanceRequest($course))->assertCreated();
        $lesson = ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-12-24')->firstOrFail();
        $this->cancel($lesson)->assertOk();
        $this->assertTaughtRestoreRefused($lesson);

        $this->cancel($planned)->assertOk();
        $this->restore($lesson)->assertOk();
        $this->assertSame('attended', $lesson->refresh()->Status);
        $this->assertSame(['01-08', '01-15', '01-22'], $this->planned($course, reload: true));
        $this->assertSame(3, (int) $course->refresh()->RemainingSessions);
    }

    /** #6911: both subjects taught at one group slot are one lesson of the plan. */
    public function test_a_taught_lesson_rejoins_the_group_slot_its_sibling_already_paid(): void
    {
        [$plan, $first, $second] = $this->oneLessonPlan('one_on_three');
        $sibling = (new ClassSession(['StudentClassID' => $second->ID, 'SessionDate' => '2026-12-23', 'StartTime' => '20:00:00',
            'EndTime' => '21:00:00', 'Status' => 'scheduled']))->setAllowStudentOverlap();
        $lesson = $this->lesson($first, '2026-12-23');
        $sibling->save();
        $this->mark($lesson);
        $this->mark($sibling);
        $this->cancel($lesson)->assertOk();
        $this->assertSame([1, 0], $this->planBalance($plan));

        $this->restore($lesson)->assertOk();
        $this->assertSame('attended', $lesson->refresh()->Status);
        $this->assertSame([1, 0], $this->planBalance($plan));
    }

    /** #6911: a wrong plan link must not trap a makeup. The single-lesson cancellation already allows it. */
    #[TestWith(['student_id']), TestWith(['campus_id'])]
    public function test_a_makeup_on_a_mismatched_plan_can_still_be_cancelled(string $field): void
    {
        [$plan, $course] = $this->oneLessonPlan('one_on_one');
        $id = $this->submitRequest($this->scheduleRequest($course, '2027-01-03'))->assertCreated()->json('id');
        $lesson = ClassSession::where('StudentClassID', $course->ID)->firstOrFail();
        $owner = $field === 'campus_id' ? Campus::factory()->make() : $this->student->replicate();
        $owner->save();
        $plan->forceFill([$field => $owner->getKey()])->save();
        $before = $plan->fresh()->getAttributes();

        $this->http()->postJson("/api/v1/schedules/{$id}/cancel-makeup")->assertOk();
        $this->assertSame('cancelled', $lesson->refresh()->Status);
        $this->assertDatabaseHas('schedules', ['id' => $id, 'status' => 'cancelled']);
        $this->assertSame([], $this->held($course));
        $this->assertSame($before, $plan->fresh()->getAttributes());
    }

    /** @return array{0: CoursePackage, 1: StudentClass, 2: StudentClass} two subjects sharing one bought lesson, nothing planned */
    private function oneLessonPlan(string $classType): array
    {
        [$plan, $members] = $this->groupPlan(1);
        ClassSession::whereIn('StudentClassID', array_column($members, 'ID'))->delete();
        $plan->update(['class_type' => $classType]);
        foreach ($members as $course) $course->update(['ClassType' => $classType]);
        return [$plan, ...$members];
    }

    private function mark(ClassSession $lesson): void
    {
        $this->http()->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'attended'])->assertOk();
    }

    private function teachThenCancel(StudentClass $course, string $date): ClassSession
    {
        $lesson = $this->lesson($course, $date);
        $this->mark($lesson);
        $this->cancel($lesson)->assertOk();
        return $lesson->refresh();
    }

    private function assertTaughtRestoreRefused(ClassSession $lesson): void
    {
        $before = $lesson->fresh()->getAttributes();
        $audit = $this->auditId($lesson);
        $this->restore($lesson, $audit)->assertConflict()->assertJsonPath('code', 'restore_quota_full')
            ->assertJsonPath('message', '復原後會超過可排堂數，請先核對已排的課，再決定是否復原。');
        $this->assertSame($before, $lesson->fresh()->getAttributes());
        $this->assertSame($audit, $this->auditId($lesson));
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $lesson->id)->active()->count());
    }

    /** @return array{0: int, 1: int} lessons used and left */
    private function planBalance(CoursePackage $plan): array
    {
        $plan->refresh();
        return [(int) $plan->used_sessions, (int) $plan->remaining_sessions];
    }
}
