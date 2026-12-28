<?php

namespace Tests\Feature;

use App\Models\{ClassSession, CoursePackage, ScheduleAuditLog, StudentClass};
use App\Services\Scheduling\{CancelledLessonCapacity, ContractSessionSchedule, LessonNotHeld};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CancelledLessonFixtures;
use Tests\TestCase;

final class CancelOnlyReleasesLessonTest extends TestCase
{
    use CancelledLessonFixtures;
    use RefreshDatabase;

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_cancel_and_retry_do_not_book_a_replacement(bool $paused): void
    {
        [$course, $first, $second] = $this->weekly(2);
        $before = $this->numbers($course);
        foreach ([[$first, ['01-08']], [$second, []]] as [$lesson, $dates]) {
            $course->update(['Stop' => (int) $paused]);
            $this->cancel($lesson)->assertOk()->assertJsonPath('message', '已取消這堂課。系統不會自動補排。');
            $this->assertSame($dates, $this->planned($course));
            $snapshot = ClassSession::orderBy('id')->get(['id', 'Status', 'SessionDate'])->toArray();
            $course->update(['Stop' => 0]);
            $this->reload();
            foreach ([1, 2] as $attempt) {
                $this->assertStringNotContainsString('cancelled', $this->cancel($lesson)->assertOk()->json('message'));
                $this->reload();
            }
            $this->assertSame($snapshot, ClassSession::orderBy('id')->get(['id', 'Status', 'SessionDate'])->toArray());
            $this->assertSame(1, ScheduleAuditLog::where('session_id', $lesson->id)->where('new_data->source', 'released')->count());
        }
        $this->assertSame(2, ClassSession::where('StudentClassID', $course->ID)->count());
        $this->assertSame($before, $this->numbers($course));
    }

    public function test_leave_and_cancel_use_separate_replacement_rules(): void
    {
        [$course, $first, $second, $third, $fourth] = $this->weekly(4);
        $this->cancelLessons($first);
        $this->http()->patchJson("/api/v1/class-sessions/{$second->id}", ['status' => 'leave'])->assertOk();
        $this->assertSame(['01-15', '01-22', '01-29'], $this->planned($course));
        $this->http()->postJson('/api/v1/schedules/leave-by-session', ['class_session_id' => $third->id])->assertOk();
        $this->reload();
        $expected = ['01-22', '01-29', '02-05'];
        $this->assertSame($expected, $this->planned($course));
        $this->cancelLessons($second);
        $this->reload();
        $this->assertSame($expected, $this->planned($course));
        $this->assertSame([$first->id], $this->held($course));
        $this->assertSame('scheduled', $fourth->refresh()->Status);

        $this->book($course, '2026-12-30');
        $this->assertSame(['12-30', ...$expected], $this->planned($course));
        $this->assertSame([], $this->held($course));
    }

    public function test_booking_uses_the_release_then_moves_the_tail_and_renewal_fills_new_capacity(): void
    {
        [$course, $first] = $this->weekly(3);
        $this->cancelLessons($first);
        $this->book($course, '2026-12-30');
        $this->assertSame(['12-30', '01-08', '01-15'], $this->planned($course));
        $this->assertSame([], $this->held($course));
        $this->book($course, '2026-12-31');
        $this->assertSame(['12-30', '12-31', '01-08'], $this->planned($course));
        $this->http()->putJson("/api/v1/student-classes/{$course->ID}", ['sessions_purchased' => 5])->assertOk();
        $this->assertCount(5, $this->planned($course));
        $this->reload();
        $this->assertCount(5, $this->planned($course));
    }

    public function test_a_restore_at_a_new_time_takes_the_original_group_release(): void
    {
        [$plan, $members, $rows] = $this->groupPlan(5);
        $this->cancelLessons(...$rows['2027-01-01']);
        $this->restore($rows['2027-01-01'][0], patchStatus: true, times: ['start_time' => '17:00', 'end_time' => '18:00'])->assertOk();
        $this->assertSame(0, LessonNotHeld::inPool($plan));
        $this->fillPool($plan, $members, 5);
        $this->assertCount(5, $this->groupSlots($members));
    }

    #[TestWith(['2027-01-01'])]
    #[TestWith(['2027-01-08'])]
    public function test_booking_a_new_subject_in_a_released_group_slot_leaves_the_other_slot_free(string $date): void
    {
        [$plan, $members, $rows] = $this->groupPlan(4);
        $this->cancelLessons(...$rows['2027-01-01'], ...$rows['2027-01-08']);
        $this->assertSame(2, LessonNotHeld::inPool($plan));

        $third = $this->course(['PackageID' => $plan->id, 'ClassType' => 'one_on_three', 'SubjectID' => 3,
            'SessionCount' => 4, 'RemainingSessions' => 4, 'StartDate' => '2026-12-28']);
        $this->book($third, $date);
        $this->assertSame(1, LessonNotHeld::inPool($plan->fresh()));
        $this->fillPool($plan, [...$members, $third], 4);
        $this->assertCount(3, $this->groupSlots([...$members, $third]));

        $this->cancelLessons(ClassSession::where('StudentClassID', $third->ID)->whereDate('SessionDate', $date)->sole());
        $this->assertSame(2, LessonNotHeld::inPool($plan->fresh()));
    }

    public function test_new_attendance_in_a_released_group_slot_does_not_claim_a_second_slot(): void
    {
        [$plan, , $rows] = $this->groupPlan(4);
        $this->cancelLessons(...$rows['2027-01-01'], ...$rows['2027-01-08']);
        $third = $this->course(['PackageID' => $plan->id, 'ClassType' => 'one_on_three', 'SubjectID' => 3,
            'SessionCount' => 4, 'RemainingSessions' => 4, 'StartDate' => '2026-12-28']);
        $fits = CancelledLessonCapacity::fitsAttendance($third, $plan, '2027-01-08', '20:00');
        $this->assertTrue($fits);
        $lesson = ClassSession::create(['StudentClassID' => $third->ID, 'SessionDate' => '2027-01-08',
            'StartTime' => '20:00:00', 'EndTime' => '21:00:00', 'Status' => 'attended']);
        CancelledLessonCapacity::takeAttendance($third, $lesson, $fits);
        $this->assertSame(1, LessonNotHeld::inPool($plan->fresh()));
    }

    #[TestWith([4, 0])]
    #[TestWith([6, 0])]
    #[TestWith([6, 1])]
    public function test_group_releases_follow_whole_slots(int $purchased, int $firstToCancel): void
    {
        [$plan, $members, $rows] = $this->groupPlan($purchased);
        $this->cancelLessons(...$rows['2027-01-01'], ...$rows['2027-01-08']);
        $this->assertSame(2, LessonNotHeld::inPool($plan));

        $rows['2027-01-22'][1]->delete();
        $this->book($members[1], '2027-01-22');
        $this->assertSame(2, LessonNotHeld::inPool($plan), 'joining an existing slot costs no release');
        foreach ($members as $course) $this->book($course, '2026-12-30');
        $this->assertSame(1, LessonNotHeld::inPool($plan));
        if ($purchased === 4) {
            $this->fillPool($plan, $members, 4);
            $this->assertSame(['12-30', '01-15', '01-22'], $this->planned($members[0]));
        }
        $again = ClassSession::whereDate('SessionDate', '2026-12-30')->orderBy('id')->get();
        $this->assertCount(2, $again);
        $this->cancelLessons($again[$firstToCancel]);
        $this->assertSame(1, LessonNotHeld::inPool($plan));
        $this->cancelLessons($again[1 - $firstToCancel]);
        $this->assertSame(2, LessonNotHeld::inPool($plan));
    }

    #[TestWith(['one_on_three', [], 5, null])]
    #[TestWith(['one_on_three', [0], 6, 1])]
    #[TestWith(['one_on_three', [1], 6, 1])]
    #[TestWith(['one_on_three', [0, 1], 6, 0])]
    #[TestWith(['one_on_one', [], 8, null])]
    #[TestWith(['one_on_one', [0], 9, 2])]
    public function test_restored_subjects_count_toward_the_plan(string $classType, array $restored, int $planned, ?int $releasedAgain): void
    {
        $isGroup = $classType !== 'one_on_one';
        [$plan, $members, $rows] = $this->groupPlan($isGroup ? 6 : 10);
        $plan->update(['class_type' => $classType]);
        $slot = $rows['2027-01-01'];
        $this->cancelLessons(...$slot);
        foreach ($restored as $i) {
            $this->restore($slot[$i])->assertOk();
        }
        $this->fillPool($plan, $members, 10);
        $this->assertCount($planned, $isGroup ? $this->groupSlots($members) : [...$this->planned($members[0]), ...$this->planned($members[1])]);
        if ($restored !== []) {
            $this->cancelLessons($slot[$restored[0]]);
            $this->assertSame($releasedAgain, LessonNotHeld::inPool($plan->fresh()));
        }
    }

    public function test_cancelling_a_group_replacement_after_one_subject_is_restored_keeps_its_place_free(): void
    {
        [$plan, $members, $rows] = $this->groupPlan(5);
        [$first, $second] = $rows['2027-01-01'];
        $this->cancelLessons($first, $second);
        $this->book($members[0], '2026-12-30');
        $replacement = ClassSession::whereDate('SessionDate', '2026-12-30')->sole();
        $this->restore($first)->assertOk();
        $this->assertSame('cancelled', $second->refresh()->Status);
        $this->assertDatabaseHas('schedule_audit_logs', ['session_id' => $second->id, 'new_data->rebooked_by' => $replacement->id]);
        $this->assertCount(5, $this->groupSlots($members));
        $this->cancelLessons($replacement);
        $this->assertSame(1, LessonNotHeld::inPool($plan->fresh()));
        $this->reload();
        $this->fillPool($plan, $members, 5);
        $this->assertSame(['01-01', '01-08', '01-15', '01-22'], $this->planned($members[0]));
        $this->assertSame(['01-08', '01-15', '01-22'], $this->planned($members[1]));
        $this->assertCount(4, $this->groupSlots($members));
    }

    #[TestWith([['duration_minutes' => 120], false])]
    #[TestWith([['end_time' => '20:00'], false])]
    #[TestWith([[], false])]
    #[TestWith([['duration_minutes' => 60], true])]
    public function test_a_lesson_still_running_is_a_planned_one_in_a_full_group_plan(array $length, bool $ended): void
    {
        [, $members] = $this->groupPlan(4);
        $members[0]->update(['week1' => 1, 'duration1' => 120]); // 2026-12-28 is a Monday
        Carbon::setTestNow(Carbon::parse('2026-12-28 19:15:00', 'Asia/Taipei'));
        $before = ClassSession::orderBy('id')->get()->toArray();
        $body = ['session_date' => '2026-12-28', 'start_time' => '18:00'] + $length;
        $url = "/api/v1/student-classes/{$members[0]->ID}/add-session";

        $this->http()->postJson("{$url}/check", $body)->assertOk()->assertJsonPath('can_add', $ended)->assertJsonPath('is_ended', $ended);
        $saved = $this->http()->postJson($url, $body)->assertStatus($ended ? 201 : 409);
        if (!$ended) {
            $saved->assertJsonPath('error_code', 'SESSIONS_FULL');
            $this->assertSame($before, ClassSession::orderBy('id')->get()->toArray());
        }
        $this->assertCount(4, $this->groupSlots($members));
        $this->assertCount(4, $this->planned($members[0]));
    }

    private function cancelLessons(ClassSession ...$lessons): void
    {
        foreach ($lessons as $lesson) $this->cancel($lesson)->assertOk();
    }

    private function fillPool(CoursePackage $plan, array $members, int $count): void
    {
        $members = array_map(static fn (StudentClass $course) => $course->fresh(), $members);
        app(ContractSessionSchedule::class)->fillSharedPool($plan->fresh(), $members, $count);
    }

    private function book(StudentClass $course, string $date): void
    {
        $this->http()->postJson("/api/v1/student-classes/{$course->ID}/add-session", [
            'session_date' => $date, 'start_time' => '20:00', 'duration_minutes' => 60,
        ])->assertCreated();
    }
}
