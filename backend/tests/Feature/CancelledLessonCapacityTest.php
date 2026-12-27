<?php

namespace Tests\Feature;

use App\Models\{Campus, ClassSession, StudentClass};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CancelledLessonFixtures;
use Tests\TestCase;

/** #6686. Restoring a cancelled lesson cannot book the last place a second time. */
final class CancelledLessonCapacityTest extends TestCase
{
    use CancelledLessonFixtures;
    use RefreshDatabase;

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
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

    #[TestWith(['student_id'])]
    #[TestWith(['campus_id'])]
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
        $this->scheduleExtra($courses[0], '2027-01-03')->assertConflict();
        $this->assertSame('cancelled', $lesson->fresh()->Status);
        $this->assertSame(['01-08', '01-15', '01-22'], $this->planned($courses[0]));
        $this->assertDatabaseMissing('schedules', ['student_course_id' => $courses[0]->ID, 'schedule_date' => '2027-01-03']);
    }

    private function markExtra(StudentClass $course, string $date): TestResponse
    {
        return $this->http()->postJson('/api/v1/attendance', [
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
            'SessionDate' => $date, 'StartTime' => '15:00', 'EndTime' => '16:00', 'Status' => 'present',
        ]);
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function test_restore_uses_the_other_release_and_reopens_a_place_after_cancellation(bool $direct, bool $undoBooking): void
    {
        [$course, $a, $b] = $this->weekly(2);
        $balance = $this->numbers($course);
        $this->cancel($a)->assertOk();
        $this->cancel($b)->assertOk();
        $auditA = $this->auditId($a);
        $auditB = $this->auditId($b);
        $booking = $this->scheduleExtra($course, '2026-12-30')->assertCreated()->json('id');
        $this->assertSame([$b->id], $this->held($course));
        $this->reload();
        $this->assertSame(['12-30'], $this->planned($course));

        $this->restore($a, $auditA, $direct)->assertOk();
        $this->reload();
        $this->assertSame(['12-30', '01-01'], $this->planned($course));
        $this->assertSame([], $this->held($course));
        $this->restore($b, $auditB, $direct)->assertConflict()->assertJsonPath('code', 'restore_quota_full');
        $this->assertSame('cancelled', $b->refresh()->Status);
        ($undoBooking ? $this->cancelMakeup($booking) : $this->cancel($a))->assertOk();
        $remaining = $undoBooking ? '01-01' : '12-30';
        $this->reload();
        $this->assertSame([$remaining], $this->planned($course));
        $this->assertCount(1, $this->held($course));
        $this->restore($b, $auditB, $direct)->assertOk();
        $this->reload();
        $this->assertSame([$remaining, '01-08'], $this->planned($course));
        $this->assertSame([], $this->held($course));
        $this->assertSame($balance, $this->numbers($course));
    }

    public function test_two_half_length_makeups_use_exactly_one_paid_lesson(): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1, 'SessionDuration' => 120]);
        $this->scheduleExtra($course, '2026-12-24')->assertCreated();
        $this->markExtra($course, '2026-12-24')->assertCreated();
        $this->scheduleExtra($course, '2027-01-03')->assertCreated();
        $this->scheduleExtra($course, '2027-01-10')->assertConflict()->assertJsonPath('code', 'booking_quota_full');
    }

    public function test_cancel_makeup_releases_the_place_only_when_the_lesson_still_matches(): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $id = $this->scheduleExtra($course, '2027-01-03')->assertCreated()->json('id');
        $this->assertSame(['01-03'], $this->planned($course));
        $lesson = ClassSession::whereDate('SessionDate', '2027-01-03')->firstOrFail();
        $end = $lesson->EndTime;
        $lesson->update(['EndTime' => '17:00:00']);
        $this->cancelMakeup($id)->assertConflict();
        $this->assertSame('scheduled', $lesson->refresh()->Status);
        $this->assertDatabaseHas('schedules', ['id' => $id, 'status' => 'scheduled']);
        $this->assertSame([], $this->held($course));

        $lesson->update(['EndTime' => $end]);
        $this->cancelMakeup($id)->assertOk();
        $this->assertCount(1, $this->held($course));
        $this->reload();
        $this->assertSame([], $this->planned($course));
        $this->assertSame(1, (int) $course->refresh()->RemainingSessions);
    }

    #[TestWith([false, 201, 409])]
    #[TestWith([true, 200, 422])]
    public function test_a_new_attendance_spends_only_one_release(bool $convert, int $created, int $duplicate): void
    {
        [$course, $first, $second] = $this->weekly(3);
        $this->cancel($first)->assertOk();
        $this->markExtra($course, '2027-01-03')->assertStatus(422);
        $this->assertSame(['01-08', '01-15'], $this->planned($course));
        $this->assertSame([$first->id], $this->held($course));
        $this->assertSame(3, (int) $course->refresh()->RemainingSessions);

        $this->cancel($second)->assertOk();
        if ($convert) {
            $sign = $this->studySign((int) $course->StudentID);
            $mark = fn () => $this->convert($sign->id, $course);
        } else {
            $mark = fn () => $this->markExtra($course, '2026-12-24');
        }
        $mark()->assertStatus($created);
        $this->assertSame([$second->id], $this->held($course));
        $mark()->assertStatus($duplicate);
        $this->assertSame([$second->id], $this->held($course));
        $this->assertSame(2, (int) $course->refresh()->RemainingSessions);
    }

    private function convert(int $signId, StudentClass $course): TestResponse
    {
        return $this->http()->postJson("/api/v1/attendance/{$signId}/convert-to-attended", ['student_class_id' => $course->ID]);
    }

    #[TestWith([['15:00' => 'cancelled'], false, 409])]
    #[TestWith([['10:00' => 'scheduled', '20:00' => 'scheduled'], false, 409])]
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
            if ($state === 'cancelled') {
                $this->seedCancellation($lesson);
            }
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
}
