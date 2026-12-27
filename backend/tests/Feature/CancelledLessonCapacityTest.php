<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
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

        if ($past) {
            Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00', 'Asia/Taipei'));
        }
        $refused = $direct
            ? $this->reschedule($first, ['start_time' => '18:00', 'end_time' => '19:00'])
            : $this->restore($first, $audit);
        $refused->assertConflict()->assertJsonPath('code', 'restore_quota_full');
        $this->assertSame($before, $first->fresh()->getAttributes());
        $this->assertSame($balance, $this->numbers($course));
        $this->assertSame(['12-30', '01-08'], $this->planned($course));
        $this->assertSame($audit, $this->auditId($first));

        Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei'));
        $this->seedCancellation($replacement);
        ($direct ? $this->reschedule($first) : $this->restore($first, $audit))->assertOk();
        $this->assertSame(['01-01', '01-08'], $this->planned($course));
    }

    private function reschedule(ClassSession $lesson, array $times = []): TestResponse
    {
        return $this->http()->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'scheduled'] + $times);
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
        $this->reschedule($lesson)->assertConflict();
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

    public function test_the_calendar_may_replace_a_release_once(): void
    {
        [$course, $first] = $this->weekly(2);
        $before = $this->numbers($course);
        $this->cancel($first)->assertOk();
        $this->assertCount(1, $this->held($course));
        $bookingId = $this->scheduleExtra($course, '2027-01-03')->assertCreated()->json('id');
        $this->assertSame([], $this->held($course));
        $this->reload();
        $this->assertSame(['01-03', '01-08'], $this->planned($course));
        $this->assertSame($before, $this->numbers($course));
        $this->cancelMakeup($bookingId)->assertOk();
        $this->assertCount(1, $this->held($course));
        $this->reload();
        $this->assertSame(['01-08'], $this->planned($course));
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

    public function test_a_failed_attendance_must_not_create_a_future_lesson(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->cancel($first)->assertOk();
        $this->markExtra($course, '2027-01-03')->assertStatus(422);
        $this->assertSame(['01-08'], $this->planned($course));
        $this->assertSame([$first->id], $this->held($course));
        $this->assertSame(2, (int) $course->refresh()->RemainingSessions);
    }

    #[TestWith([false, 201, 409])]
    #[TestWith([true, 200, 422])]
    public function test_a_new_attendance_spends_only_one_release(bool $convert, int $created, int $duplicate): void
    {
        [$course, $first, $second] = $this->weekly(3);
        $this->cancel($first)->assertOk();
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

    public function test_converting_a_study_sign_cannot_spend_a_cancelled_lesson_at_the_same_time(): void
    {
        $course = $this->course(['SessionCount' => 2, 'RemainingSessions' => 2]);
        $lesson = $this->lesson($course, '2026-12-24');
        $lesson->update(['StartTime' => '15:00:00', 'EndTime' => '16:00:00']);
        $this->seedCancellation($lesson);
        $sign = $this->studySign((int) $course->StudentID);
        $this->convert($sign->id, $course)->assertConflict();
        $this->assertSame('cancelled', $lesson->refresh()->Status);
        $this->assertSame('self_study', $sign->refresh()->Memo);
        $this->assertFalse((bool) $sign->SessionDeducted);
        $this->assertSame(2, (int) $course->refresh()->RemainingSessions);
    }

    public function test_a_conversion_does_not_guess_between_two_planned_lessons_on_the_day(): void
    {
        $course = $this->course(['SessionCount' => 2, 'RemainingSessions' => 2]);
        $first = $this->lesson($course, '2026-12-24');
        $first->update(['StartTime' => '10:00:00', 'EndTime' => '11:00:00']);
        $second = $this->lesson($course, '2026-12-24');
        $sign = $this->studySign((int) $course->StudentID);
        $this->convert($sign->id, $course)->assertConflict();
        $this->assertSame('scheduled', $first->refresh()->Status);
        $this->assertSame('scheduled', $second->refresh()->Status);
        $this->assertSame('self_study', $sign->refresh()->Memo);
        $this->assertSame(2, (int) $course->refresh()->RemainingSessions);
    }

    public function test_conversion_must_hold_the_actual_owner_of_the_study_sign(): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $other = Student::create(['name' => '其他合成學生', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $sign = $this->studySign((int) $other->id);
        $this->convert($sign->id, $course)->assertStatus(422);
        $this->assertSame('self_study', $sign->refresh()->Memo);
        $this->assertFalse((bool) $sign->SessionDeducted);
        $this->assertSame(1, (int) $course->refresh()->RemainingSessions);
        $this->assertFalse(ClassSession::where('StudentClassID', $course->ID)->exists());
    }
}
