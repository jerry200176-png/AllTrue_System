<?php

namespace Tests\Feature;

use App\Models\{ClassSession, PendingSwipe, SessionDeductionLedger, StudentClass};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CancelledLessonFixtures;
use Tests\TestCase;

/** Recording a taught lesson must bind the right student and debit it once. */
final class AttendancePostingIntegrityTest extends TestCase
{
    use CancelledLessonFixtures;
    use RefreshDatabase;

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
    public function test_an_ended_lesson_can_be_marked_on_a_fully_planned_uncancelled_course(bool $shared, bool $convert): void
    {
        if ($shared) {
            [$plan, $members] = $this->groupPlan(4);
            $course = $members[0];
        } else {
            [$course] = $this->weekly(4);
            $members = [$course];
        }
        $future = fn () => ClassSession::whereIn('StudentClassID', array_column($members, 'ID'))
            ->whereDate('SessionDate', '>', '2026-12-25')->orderBy('id')
            ->get(['id', 'SessionDate', 'StartTime', 'EndTime', 'Status'])->toArray();
        $before = $future();
        if ($convert) {
            $sign = $this->studySign((int) $course->StudentID);
            $this->convert($sign->id, $course)->assertOk();
            $this->assertNull($sign->refresh()->Memo);
            $this->convert($sign->id, $course)->assertUnprocessable();
            $this->http()->patchJson("/api/v1/attendance/{$sign->id}", ['status' => 'absent'])->assertConflict();
            $this->http()->patchJson("/api/v1/attendance/{$sign->id}", ['status' => 'leave'])
                ->assertUnprocessable()->assertJsonPath('code', 'leave_requires_session_workflow');
            $this->assertSame('present', $sign->refresh()->Status);
        } else {
            $this->markExtra($course, '2026-12-24')->assertCreated();
            $this->markExtra($course, '2026-12-24')->assertConflict();
        }
        $lesson = ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-12-24')->sole();
        $this->assertSame('attended', $lesson->Status);
        $this->assertDatabaseHas('StudentSingIn', ['ClassSessionID' => $lesson->id, 'SessionDeducted' => 1]);
        $this->assertSame(1, SessionDeductionLedger::where('student_class_id', $course->ID)
            ->where('class_session_id', $lesson->id)->where('event_type', 'deduct')->count());
        $this->assertSame(4, (int) $course->refresh()->SessionCount);
        $this->assertSame(3, (int) $course->RemainingSessions);
        if ($shared) $this->assertSame(3, $plan->refresh()->computeRemainingFromLedger());
        $this->assertSame($before, $future());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_late_self_study_keeps_one_debit_through_corrections_until_retro_leave(bool $scheduled): void
    {
        [$course] = $this->weekly(4);
        $existing = $scheduled ? $this->lesson($course, '2026-12-24') : null;
        $sign = $this->studySign((int) $course->StudentID);
        $this->http()->patchJson("/api/v1/attendance/{$sign->id}", ['status' => 'late'])->assertOk();
        $this->convert($sign->id, $course)->assertOk();
        $session = ClassSession::findOrFail($sign->refresh()->ClassSessionID);
        if ($existing) $this->assertSame($existing->id, $session->id);
        $this->assertSame('late', $sign->Status);
        $this->assertSame('late', $session->Status);
        $this->assertSame(3, (int) $course->refresh()->RemainingSessions);

        // These are the correction routes used by the attendance page for a linked lesson.
        foreach (['attended' => 'present', 'late' => 'late'] as $sessionStatus => $signStatus) {
            $this->http()->patchJson("/api/v1/class-sessions/{$session->id}", ['status' => $sessionStatus])->assertOk();
            $this->assertSame($sessionStatus, $session->refresh()->Status);
            $this->assertSame($signStatus, $sign->refresh()->Status);
            $this->assertTrue((bool) $sign->SessionDeducted);
            $this->assertSame(1, SessionDeductionLedger::where('student_class_id', $course->ID)->count());
        }
        $this->http()->postJson('/api/v1/schedules/retro-leave', [
            'student_course_id' => $course->ID, 'class_session_id' => $session->id,
            'session_date' => '2026-12-24', 'reason' => '補請假',
        ])->assertOk();
        $this->assertSame('leave_adjusted', $session->refresh()->Status);
        $this->assertNotNull($sign->refresh()->VoidedAt);
        $this->assertSame(1, SessionDeductionLedger::where('student_class_id', $course->ID)
            ->where('class_session_id', $session->id)->where('event_type', 'reverse')->count());
        $this->assertSame(0, SessionDeductionLedger::netCount($course->ID));
        $this->assertSame(4, (int) $course->refresh()->RemainingSessions);
    }

    #[TestWith([null])]
    #[TestWith(['late'])]
    #[TestWith(['attended'])]
    public function test_package_rebuild_preserves_a_converted_late_lesson_until_retro_leave(?string $selfStudyStatus): void
    {
        [$package, $members] = $this->groupPlan(4);
        $course = $members[0];
        $course->update(['StartDate' => '2026-12-01']);
        if ($selfStudyStatus !== null) {
            $sibling = $members[1];
            $sibling->update(['StartDate' => '2026-12-01']);
            $swipe = PendingSwipe::create(['RFID' => 'synthetic', 'StudentID' => $sibling->StudentID,
                'CampusID' => $this->campus->id, 'SwipeAt' => '2026-12-24 20:00:00', 'Reason' => 'no_course']);
            $this->http()->postJson("/api/v1/pending-swipes/{$swipe->id}/match", ['StudentClassID' => $sibling->ID])->assertCreated();
            $study = ClassSession::where('StudentClassID', $sibling->ID)->where('Note', 'manual-match')->sole();
            if ($selfStudyStatus === 'late') {
                $this->http()->patchJson("/api/v1/class-sessions/{$study->id}", ['status' => 'late'])->assertOk();
            }
            $this->assertSame($selfStudyStatus, $study->refresh()->Status);
            $this->assertSame(0, SessionDeductionLedger::netCount($sibling->ID));
            $this->assertSame(4, $package->refresh()->computeRemainingFromLedger());
            $this->http()->postJson("/api/v1/course-packages/{$package->id}/rebuild-ledger", ['dry_run' => true])
                ->assertOk()->assertJsonPath('rebuilt_entries', 0);
        }
        $lesson = $this->lesson($course, '2026-12-24');
        if ($selfStudyStatus === 'late') {
            // A lesson retaining this marker still counts once a real conversion debits its own course.
            $lesson->update(['Note' => 'manual-match']);
        }
        $sign = $this->studySign((int) $course->StudentID);
        $this->http()->patchJson("/api/v1/attendance/{$sign->id}", ['status' => 'late'])->assertOk();
        $this->convert($sign->id, $course)->assertOk();

        $this->assertSame('late', $lesson->refresh()->Status);
        $this->assertSame(1, SessionDeductionLedger::netCount($course->ID));
        $this->assertSame(3, $package->refresh()->computeRemainingFromLedger());
        $rebuild = fn (bool $preview) => $this->http()->postJson("/api/v1/course-packages/{$package->id}/rebuild-ledger", ['dry_run' => $preview]);
        foreach ([true, false] as $preview) {
            $rebuild($preview)->assertOk()->assertJsonPath('rebuilt_entries', 1)->assertJsonPath('remaining_sessions', 3);
        }
        $this->assertSame(3, $package->refresh()->computeRemainingFromLedger());
        $this->assertDatabaseHas('package_session_ledger', [
            'package_id' => $package->id, 'class_session_id' => $lesson->id, 'delta' => -1,
        ]);

        $leave = fn () => $this->http()->postJson('/api/v1/schedules/retro-leave', [
            'student_course_id' => $course->ID, 'class_session_id' => $lesson->id, 'session_date' => '2026-12-24',
        ]);
        $leave()->assertOk();
        $leave()->assertUnprocessable();
        $this->assertSame('leave_adjusted', $lesson->refresh()->Status);
        $this->assertSame(0, SessionDeductionLedger::netCount($course->ID));
        $this->assertSame(4, $package->refresh()->computeRemainingFromLedger());
        foreach ([true, false] as $preview) {
            $rebuild($preview)->assertOk()->assertJsonPath('rebuilt_entries', 0)->assertJsonPath('remaining_sessions', 4);
        }
        $this->assertSame(4, $package->refresh()->computeRemainingFromLedger());
    }

    #[TestWith(['leave'])]
    #[TestWith(['absent'])]
    public function test_a_self_study_record_marked_not_attended_cannot_spend_a_lesson(string $status): void
    {
        [$course] = $this->weekly(4);
        $sign = $this->studySign((int) $course->StudentID);
        $this->http()->patchJson("/api/v1/attendance/{$sign->id}", ['status' => $status])->assertOk();
        $before = $sign->refresh()->getAttributes();
        $this->convert($sign->id, $course)->assertUnprocessable();
        $this->assertSame($before, $sign->refresh()->getAttributes());
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-12-24']);
        $this->assertSame(0, SessionDeductionLedger::where('student_class_id', $course->ID)->count());
        $this->assertSame(4, (int) $course->refresh()->RemainingSessions);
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
