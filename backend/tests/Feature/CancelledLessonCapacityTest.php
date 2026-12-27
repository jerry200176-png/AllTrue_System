<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Scheduling\LessonNotHeld;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** #6686. Restoring a cancelled lesson cannot book the last place a second time. */
final class CancelledLessonCapacityTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private Student $student;
    private User $teacher;
    private string $director;
    private string $teacherToken;
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei')); // Friday
        $this->campus = Campus::factory()->create();
        $this->student = Student::create(['name' => '合成學生', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        [$this->operator, $this->director] = $this->user('A');
        [$this->teacher, $this->teacherToken] = $this->user('T');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_replacement_fills_the_last_place_and_a_refused_restore_can_be_retried(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->seedCancellation($first);
        $replacement = $this->lesson($course, '2026-12-30');
        $this->assertSame(['12-30', '01-08'], $this->planned($course));
        $audit = $this->auditId($first);
        $balance = $this->numbers($course);
        $before = $first->fresh()->getAttributes();

        $this->restore($first, $audit)->assertStatus(409)->assertJsonPath('code', 'restore_quota_full');
        $this->assertSame($before, $first->fresh()->getAttributes());
        $this->assertSame($balance, $this->numbers($course));
        $this->assertSame(['12-30', '01-08'], $this->planned($course));
        $this->assertSame($audit, $this->auditId($first));

        $this->seedCancellation($replacement);
        $this->restore($first, $audit)->assertOk();
        $this->assertSame(['01-01', '01-08'], $this->planned($course));
    }

    public function test_direct_status_change_cannot_bypass_recovery_capacity(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->seedCancellation($first);
        $replacement = $this->lesson($course, '2026-12-30');
        $before = $this->numbers($course);
        $this->http()->patchJson("/api/v1/class-sessions/{$first->id}", ['status' => 'scheduled', 'start_time' => '18:00', 'end_time' => '19:00'])
            ->assertStatus(409)->assertJsonPath('code', 'restore_quota_full');
        $this->assertSame('cancelled', $first->fresh()->Status);
        $this->assertSame('20:00', substr((string) $first->fresh()->StartTime, 0, 5));
        $this->assertSame($before, $this->numbers($course));

        $this->seedCancellation($replacement);
        $this->http()->patchJson("/api/v1/class-sessions/{$first->id}", ['status' => 'scheduled'])->assertOk();
        $this->assertSame(['01-01', '01-08'], $this->planned($course));
    }

    public function test_direct_retime_cannot_borrow_an_existing_group_place(): void
    {
        [, $courses, $rows] = $this->groupPlan(4);
        $lesson = $rows['2027-01-01'][0];
        $this->seedCancellation($lesson);
        $this->http()->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'scheduled', 'start_time' => '18:00', 'end_time' => '19:00'])
            ->assertStatus(409)->assertJsonPath('code', 'restore_quota_full');
        $this->assertSame('cancelled', $lesson->fresh()->Status);
        $this->assertSame(['01-08', '01-15', '01-22'], $this->planned($courses[0]));
        $this->assertCount(4, $this->planned($courses[1]));
    }

    public function test_past_unmarked_reservations_count_even_if_the_slot_is_over(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->seedCancellation($first);
        $this->lesson($course, '2026-12-30');
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00', 'Asia/Taipei'));
        $this->restore($first, $this->auditId($first))->assertStatus(409)->assertJsonPath('code', 'restore_quota_full');
        $this->assertSame('cancelled', $first->fresh()->Status);
        $this->assertSame(['12-30', '01-08'], $this->planned($course));
    }

    public function test_a_different_students_plan_cannot_authorize_a_restore(): void
    {
        [$plan, $courses, $rows] = $this->groupPlan(5);
        $lesson = $rows['2027-01-01'][0];
        $this->seedCancellation($lesson);
        $other = $this->student->replicate();
        $other->save();
        $plan->forceFill(['student_id' => $other->getKey()])->save();
        $this->restore($lesson, $this->auditId($lesson))->assertStatus(409);
        $this->assertSame('cancelled', $lesson->fresh()->Status);
        $this->assertCount(3, $this->planned($courses[0]));
    }

    public function test_same_student_with_a_plan_from_the_wrong_campus_is_not_available(): void
    {
        [$plan, $courses, $rows] = $this->groupPlan(5);
        $lesson = $rows['2027-01-01'][0];
        $this->seedCancellation($lesson);
        $audit = $this->auditId($lesson);
        $plan->forceFill(['campus_id' => Campus::factory()->create()->getKey()])->save();

        $this->restore($lesson, $audit)->assertConflict();
        $this->http()->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'scheduled'])->assertConflict();
        $this->scheduleExtra($courses[0], '2027-01-03')->assertConflict();
        $this->assertSame('cancelled', $lesson->fresh()->Status);
        $this->assertSame(['01-08', '01-15', '01-22'], $this->planned($courses[0]));
        $this->assertDatabaseMissing('schedules', ['student_course_id' => $courses[0]->ID, 'schedule_date' => '2027-01-03']);
    }

    public function test_restore_without_replacement_is_still_allowed(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->seedCancellation($first);
        $this->restore($first, $this->auditId($first))->assertOk();
        $this->assertSame(['01-01', '01-08'], $this->planned($course));
    }

    public function test_a_monthly_course_is_not_capped_by_a_count(): void
    {
        [$course, $first] = $this->weekly(2);
        $course->forceFill(['ScheduleMode' => 'date', 'EndDate' => '2027-01-31'])->save();
        $this->seedCancellation($first);
        $this->lesson($course, '2026-12-30');
        $this->restore($first, $this->auditId($first))->assertOk();
        $this->assertCount(3, $this->planned($course));
    }

    public function test_a_new_slot_in_the_last_place_on_another_subject_blocks_the_restore(): void
    {
        [$plan, $courses, $rows] = $this->groupPlan(4);
        [$first, $other] = $rows['2027-01-01'];
        $this->seedCancellation($first);
        $this->seedCancellation($other);
        $this->lesson($courses[1], '2026-12-30');
        $before = $plan->fresh()->getAttributes();

        $this->restore($first, $this->auditId($first))->assertStatus(409)->assertJsonPath('code', 'restore_quota_full');
        $this->assertSame('cancelled', $first->fresh()->Status);
        $this->assertSame(['12-30', '01-08', '01-15', '01-22'], $this->planned($courses[1]));
        $this->assertSame($before, $plan->fresh()->getAttributes());
    }

    public function test_restoring_a_member_into_an_existing_group_slot_uses_no_extra_place(): void
    {
        [, $courses, $rows] = $this->groupPlan(4);
        $first = $rows['2027-01-01'][0];
        $this->seedCancellation($first);
        $this->restore($first, $this->auditId($first))->assertOk();
        $this->assertSame($this->planned($courses[1]), $this->planned($courses[0]));
    }

    private function scheduleExtra(StudentClass $course, string $date, string $type = 'extra'): TestResponse
    {
        return $this->http()->postJson('/api/v1/schedules', [
            'student_id' => $course->StudentID, 'teacher_id' => $course->TeacherID, 'student_course_id' => $course->ID,
            'subject' => 'Math', 'day_of_week' => Carbon::parse($date)->dayOfWeekIso, 'start_time' => '15:00', 'end_time' => '16:00',
            'duration_hours' => 1, 'class_type' => $course->ClassType, 'status' => 'scheduled', 'type' => $type, 'deduction' => 0,
            'branch_id' => $this->campus->id, 'schedule_date' => $date,
        ]);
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
        $created = $this->scheduleExtra($course, '2027-01-03')->assertCreated();
        $this->assertSame([], $this->held($course));
        $this->reload();
        $this->assertSame(['01-03', '01-08'], $this->planned($course));
        $this->assertSame($before, $this->numbers($course));
        $this->http()->postJson('/api/v1/schedules/'.$created->json('id').'/cancel-makeup')->assertOk();
        $this->assertCount(1, $this->held($course));
        $this->reload();
        $this->assertSame(['01-08'], $this->planned($course));
    }

    public function test_cancel_makeup_keeps_the_vacancy_on_a_purchased_lesson(): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $id = $this->scheduleExtra($course, '2027-01-03')->assertCreated()->json('id');
        $this->assertSame(['01-03'], $this->planned($course));
        $this->http()->postJson('/api/v1/schedules/'.$id.'/cancel-makeup')->assertOk();
        $this->assertCount(1, $this->held($course));
        $this->reload();
        $this->assertSame([], $this->planned($course));
        $this->assertSame(1, (int) $course->refresh()->RemainingSessions);
    }

    public function test_a_completed_ad_hoc_lesson_takes_one_release_without_filling_another(): void
    {
        [$course, $first, $second] = $this->weekly(3);
        $this->cancel($first)->assertOk();
        $this->cancel($second)->assertOk();
        $this->markExtra($course, '2026-12-24')->assertCreated();
        $this->assertSame([$second->id], $this->held($course));
        $this->markExtra($course, '2026-12-24')->assertConflict();
        $this->assertSame([$second->id], $this->held($course));
        $this->assertSame(2, (int) $course->refresh()->RemainingSessions);
    }

    public function test_cancelling_a_calendar_copy_with_a_changed_end_rolls_back_both_rows(): void
    {
        $course = $this->course(['SessionCount' => 2, 'RemainingSessions' => 2]);
        $id = $this->scheduleExtra($course, '2027-01-03')->assertCreated()->json('id');
        $lesson = ClassSession::whereDate('SessionDate', '2027-01-03')->firstOrFail();
        $lesson->update(['EndTime' => '17:00:00']);
        $this->http()->postJson('/api/v1/schedules/'.$id.'/cancel-makeup')->assertConflict();
        $this->assertSame('scheduled', $lesson->refresh()->Status);
        $this->assertDatabaseHas('schedules', ['id' => $id, 'status' => 'scheduled']);
        $this->assertSame([], $this->held($course));
    }

    public function test_only_the_second_vacancy_is_taken_when_a_cancelled_time_is_booked_again(): void
    {
        $course = $this->course(['SessionCount' => 2, 'RemainingSessions' => 2]);
        $a = $this->scheduleExtra($course, '2027-01-03')->assertCreated()->json('id');
        $b = $this->scheduleExtra($course, '2027-01-04')->assertCreated()->json('id');
        $this->http()->postJson('/api/v1/schedules/'.$a.'/cancel-makeup')->assertOk();
        $open = $this->held($course);
        $this->assertCount(1, $open);
        $this->http()->postJson('/api/v1/schedules/'.$b.'/cancel-makeup')->assertOk();
        $this->assertCount(2, $this->held($course));
        $this->scheduleExtra($course, '2027-01-04')->assertCreated();
        $this->reload();
        $this->assertSame($open, $this->held($course));
        $this->assertSame(['01-04'], $this->planned($course));
    }

    public function test_marking_an_existing_booking_does_not_also_use_a_release(): void
    {
        [$course, $first, $second, $last] = $this->weekly(3);
        $this->cancel($first)->assertOk();
        $this->cancel($second)->assertOk();
        $last->update(['SessionDate' => '2026-12-24', 'StartTime' => '15:00:00', 'EndTime' => '16:00:00']);
        $this->markExtra($course, '2026-12-24')->assertCreated();
        $this->assertCount(2, $this->held($course));
        $this->assertSame(2, (int) $course->refresh()->RemainingSessions);
        $this->assertSame('attended', $last->refresh()->Status);
    }

    public function test_converting_self_study_takes_a_vacancy_only_if_a_slot_was_created(): void
    {
        [$course, $first, $second] = $this->weekly(3);
        $this->cancel($first)->assertOk();
        $this->cancel($second)->assertOk();
        $sign = \App\Models\StudentSignIn::create([
            'StudentID' => $course->StudentID, 'SignInDT' => '2026-12-24 15:00:00', 'Status' => 'present',
            'Memo' => 'self_study', 'CampusID' => $this->campus->id, 'PersonType' => 'student',
            'SessionDeducted' => false, 'MDT' => now(),
        ]);
        $url = '/api/v1/attendance/'.$sign->id.'/convert-to-attended';
        $this->http()->postJson($url, ['student_class_id' => $course->ID])->assertOk();
        $this->assertSame([$second->id], $this->held($course));
        $this->http()->postJson($url, ['student_class_id' => $course->ID])->assertStatus(422);
        $this->assertSame(2, (int) $course->refresh()->RemainingSessions);
    }

    public function test_a_full_plan_must_not_regain_its_old_cancelled_time_as_a_new_calendar_booking(): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $id = $this->scheduleExtra($course, '2027-01-03')->assertCreated()->json('id');
        $this->http()->postJson('/api/v1/schedules/'.$id.'/cancel-makeup')->assertOk();
        $this->scheduleExtra($course, '2027-01-04')->assertCreated();
        $this->scheduleExtra($course, '2027-01-03')->assertConflict();
        $this->assertSame(['01-04'], $this->planned($course));
        $this->assertSame([], $this->held($course));
    }

    public function test_another_new_slot_cannot_take_the_same_released_credit_twice(): void
    {
        $course = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $id = $this->scheduleExtra($course, '2027-01-03')->assertCreated()->json('id');
        $this->http()->postJson('/api/v1/schedules/'.$id.'/cancel-makeup')->assertOk();
        $this->scheduleExtra($course, '2027-01-04')->assertCreated();
        $this->scheduleExtra($course, '2027-01-05')->assertConflict();
        $this->assertSame(['01-04'], $this->planned($course));
        $this->assertSame([], $this->held($course));
    }

    public function test_cancelling_an_unpaid_excess_lesson_does_not_create_an_extra_release(): void
    {
        [$course] = $this->weekly(1);
        $course->update(['SessionCount' => 2, 'RemainingSessions' => 2]);
        $id = $this->scheduleExtra($course, '2027-01-03')->assertCreated()->json('id');
        $course->update(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $this->http()->postJson('/api/v1/schedules/'.$id.'/cancel-makeup')->assertOk();
        $this->assertSame([], $this->held($course));
        $this->assertSame(['01-01'], $this->planned($course));
        $this->assertSame(1, (int) $course->refresh()->RemainingSessions);
    }

    public function test_calendar_booking_checks_the_whole_group_and_reuses_one_slot_only(): void
    {
        [$plan, $members, $rows] = $this->groupPlan(4);
        [$a, $b] = $members;
        $this->scheduleExtra($a, '2027-01-03')->assertConflict();
        foreach ($rows['2027-01-01'] as $lesson) {
            $this->cancel($lesson)->assertOk();
        }
        $this->scheduleExtra($a, '2027-01-03')->assertCreated();
        $this->scheduleExtra($b, '2027-01-03')->assertCreated();
        $this->assertCount(4, $this->groupSlots($members));
        $this->scheduleExtra($b, '2027-01-04')->assertConflict();
        $this->assertSame(4, (int) $plan->refresh()->remaining_sessions);
    }

    public function test_a_normal_dated_occurrence_fills_only_one_vacancy(): void
    {
        [$course, $first, $second] = $this->weekly(3);
        $this->cancel($first)->assertOk();
        $this->cancel($second)->assertOk();
        $this->scheduleExtra($course, '2027-01-05', 'normal')->assertCreated();
        $this->reload();
        $this->assertSame([$second->id], $this->held($course));
        $this->assertSame(['01-05', '01-15'], $this->planned($course));
    }
    private function cancel(ClassSession $lesson): TestResponse
    {
        return $this->http()->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'cancelled']);
    }

    /**
     * @param list<StudentClass> $members
     * @return list<string> the different dates and times on which any subject has a lesson
     */
    private function groupSlots(array $members): array
    {
        return array_values(ClassSession::whereIn('StudentClassID', array_column($members, 'ID'))->where('Status', 'scheduled')->get()
            ->map(static fn (ClassSession $row): string => $row->SessionDate . ' ' . $row->StartTime)->unique()->all());
    }

    /** @return list<int> the lessons automatic planning holds back */
    private function held(StudentClass $course): array
    {
        return LessonNotHeld::rowsOf([(int) $course->ID])->pluck('id')->all();
    }

    /** The teacher's roll-call page, twice, and the director's list: the reads that refill a contract. */
    private function reload(): void
    {
        foreach ([$this->teacherToken, $this->teacherToken, $this->director] as $token) {
            $this->http($token)->getJson('/api/v1/class-sessions?start=2026-12-25&end=2026-12-25&per_page=100')->assertOk();
        }
    }

    private function auditId(ClassSession $lesson): int
    {
        $id = $this->http()->getJson("/api/v1/class-sessions/{$lesson->id}/recovery")->assertOk()->json('audit_id');
        $this->assertGreaterThan(0, $id);

        return (int) $id;
    }

    private function restore(ClassSession $lesson, int $audit): TestResponse
    {
        return $this->http()->postJson("/api/v1/class-sessions/{$lesson->id}/restore", [
            'expected_audit_id' => $audit,
            'reason' => '恢復誤取消的原時段',
        ]);
    }

    /** Existing, audited cancellation. Do not depend on the policy for automatically booking a replacement. */
    private function seedCancellation(ClassSession $lesson): void
    {
        $before = $lesson->getAttributes();
        $lesson->update(['Status' => 'cancelled']);
        ScheduleAuditLog::create([
            'action_type' => 'update', 'session_id' => $lesson->id,
            'operator_id' => $this->operator->id, 'branch_id' => $this->campus->id,
            'old_data' => $before, 'new_data' => $lesson->getAttributes(), 'description' => '取消原課',
        ]);
    }

    private function book(StudentClass $course, string $date): void
    {
        $this->http()->postJson("/api/v1/student-classes/{$course->ID}/add-session", ['session_date' => $date, 'start_time' => '20:00', 'duration_minutes' => 60])
            ->assertSuccessful();
    }

    /** @return array{0: CoursePackage, 1: list<StudentClass>, 2: array<string, list<ClassSession>>} two subjects, together on four Fridays */
    private function groupPlan(int $total): array
    {
        $plan = CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '團班方案', 'billing_mode' => 'count',
            'total_sessions' => $total, 'used_sessions' => 0, 'remaining_sessions' => $total, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_three',
            'paid' => true, 'stop' => false, 'enabled' => true]);
        $member = ['PackageID' => $plan->id, 'ClassType' => 'one_on_three', 'SessionCount' => $total, 'RemainingSessions' => $total, 'StartDate' => '2026-12-28'];
        $members = [$this->course($member), $this->course($member + ['SubjectID' => 2])];
        $rows = [];
        foreach (['2027-01-01', '2027-01-08', '2027-01-15', '2027-01-22'] as $day) {
            foreach ($members as $course) {
                $rows[$day][] = (new ClassSession(['StudentClassID' => $course->ID, 'SessionDate' => $day, 'StartTime' => '20:00:00', 'EndTime' => '21:00:00',
                    'Status' => 'scheduled']))->setAllowStudentOverlap();
                end($rows[$day])->save();
            }
        }

        return [$plan, $members, $rows];
    }

    private function http(?string $token = null): static
    {
        return $this->flushHeaders()->withToken($token ?? $this->director);
    }

    /** @return list<string> the scheduled lessons, "m-d" */
    private function planned(StudentClass $course): array
    {
        return ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->orderBy('SessionDate')->pluck('SessionDate')
            ->map(static fn ($date): string => substr((string) $date, 5, 5))->all();
    }

    /** @return array<string, mixed> */
    private function numbers(StudentClass $course): array
    {
        return $course->refresh()->only(['UsedSessions', 'RemainingSessions', 'SessionCount', 'Charge', 'Paid', 'Stop', 'EndDate']);
    }

    /** @return array<int, StudentClass|ClassSession> a Friday contract and its lessons from 2027-01-01 on, all bought ones planned */
    private function weekly(int $count): array
    {
        $course = $this->course(['SessionCount' => $count, 'RemainingSessions' => $count]);

        return [$course, ...array_map(fn (int $i): ClassSession => $this->lesson($course, Carbon::parse('2027-01-01')->addWeeks($i)->toDateString()), range(0, $count - 1))];
    }

    private function course(array $overrides = []): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-12-11', 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionDuration' => 60, 'UsedSessions' => 0, 'ClassType' => 'one_on_one', 'week' => 5, 'time' => '20:00',
        ]);
    }

    private function lesson(StudentClass $course, string $date): ClassSession
    {
        return ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '20:00:00', 'EndTime' => '21:00:00', 'Status' => 'scheduled']);
    }

    /** @return array{0: User, 1: string} */
    private function user(string $type): array
    {
        $user = User::create(['LoginName' => 'restore-' . uniqid() . '@example.test', 'Name' => 'Q', 'PSW' => 'secret', 'type' => $type, 'phone' => 912000003]);
        UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addYear()]);

        return [$user, $raw];
    }
}
