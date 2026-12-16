<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\ExceptionWorkflow;
use App\Models\Notification;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ExceptionWorkflowCandidateGenerator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #6224 v1: teacher stage of the parent leave case, parent slot pick, escalation, campus flag. */
class LeaveTeacherStageTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-05-01 10:00:00'));
        config(['leave_teacher.campus_ids' => [1]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_happy_path_teacher_offers_slots_parent_picks_and_director_gets_nothing(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);

        $leave = $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", ['reason' => '感冒'], $this->bearer($parent));
        $leave->assertOk()->assertJsonPath('workflow.status', 'teacher_pending');
        $id = (int) $leave->json('workflow.id');
        $this->assertSame($teacher->id, (int) ExceptionWorkflow::find($id)->teacher_user_id);
        $this->assertDatabaseHas('notification_deliveries', ['workflow_id' => $id, 'recipient_type' => 'teacher', 'recipient_id' => $teacher->id, 'provider_status' => 'noop']);

        $this->getJson('/api/v1/leave-cases/pending', $this->bearer($teacherToken))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", [
            'request_key' => 'k1',
            'slots' => [$this->slot('2026-05-07'), $this->slot('2026-05-08')],
        ], $this->bearer($teacherToken))->assertOk()->assertJsonPath('data.status', 'parent_choosing');

        $slots = $this->getJson("/api/v1/parent/leave-cases/{$id}/slots", $this->bearer($parent))
            ->assertOk()->assertJsonCount(2, 'data.slots')->json('data.slots');

        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", ['request_key' => 'p1', 'slot_id' => $slots[0]['id']], $this->bearer($parent))
            ->assertOk()->assertJsonPath('data.case.status', 'confirmed');

        $this->assertSame('leave', ClassSession::find($session->id)->Status);
        $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-05-07', 'IsContractException' => 1]);
        $this->assertSame(1, Schedule::where('student_course_id', $course->ID)->where('type', 'extra')->count());

        $this->artisan('leave:escalate')->assertSuccessful();
        $this->assertSame(0, Notification::where('Type', 'leave_escalation')->count());
    }

    public function test_parent_can_choose_after_midnight_until_the_offer_is_resolved(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-05 12:00:00'));
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        $headers = $this->bearer($this->parentLogin($student->name, $phone));
        $dashboard = fn () => $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk();
        $id = $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $headers)
            ->assertOk()->assertJsonPath('workflow.status', 'teacher_pending')->json('workflow.id');
        $dashboard()->assertJsonPath('pending_makeups', []);

        Carbon::setTestNow(Carbon::parse('2026-05-06 04:30:00'));
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", [
            'request_key' => 'before-midnight', 'slots' => [$this->slot('2026-05-08')],
        ], $this->bearer($teacherToken))->assertOk()->assertJsonPath('data.status', 'parent_choosing');
        $before = $dashboard()->assertJsonCount(1, 'upcoming_sessions')
            ->assertJsonPath('upcoming_sessions.0.LeaveWorkflowId', $id)
            ->assertJsonCount(1, 'pending_makeups');
        $expected = [
            'id' => $id, 'session_id' => $session->id,
            'campus_id' => 1, 'campus_name' => $before->json('classes.0.campus_name'),
            'subject' => $before->json('classes.0.subject'),
            'session_date' => '2026-05-06', 'start_time' => '18:30', 'end_time' => '20:30',
        ];
        $this->assertSame($expected, $before->json('pending_makeups.0'));
        $deliveries = DB::table('notification_deliveries')->count();
        foreach (['2026-05-07 00:01:00', '2026-05-08 04:29:00'] as $now) {
            Carbon::setTestNow(Carbon::parse($now));
            $this->artisan('leave:escalate')->assertSuccessful();
            $after = $dashboard()->assertJsonPath('upcoming_sessions', []);
            $this->assertSame([$expected], $after->json('pending_makeups'));
            $this->assertSame($before->json('remaining_sessions_total'), $after->json('remaining_sessions_total'));
        }
        $this->assertSame($deliveries, DB::table('notification_deliveries')->count());
        $this->assertSame(0, Schedule::where('student_course_id', $course->ID)->where('type', 'extra')->count());
        $slot = $this->getJson("/api/v1/parent/leave-cases/{$id}/slots", $headers)->assertOk()->json('data.slots.0.id');
        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", ['request_key' => 'after-midnight', 'slot_id' => $slot], $headers)
            ->assertOk()->assertJsonPath('data.case.status', 'confirmed');
        $dashboard()->assertJsonPath('pending_makeups', []);
        $this->assertSame(1, Schedule::where('student_course_id', $course->ID)->where('type', 'extra')->count());
    }

    public function test_parent_choosing_is_not_cut_off_by_the_twenty_upcoming_rows_and_exits_on_escalation(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        $headers = $this->bearer($this->parentLogin($student->name, $phone));
        $id = $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $headers)
            ->assertOk()->json('workflow.id');
        $course->update(['SessionCount' => 24, 'RemainingSessions' => 24]);
        for ($i = 0; $i < 20; ++$i) {
            $time = Carbon::parse('2026-05-01 10:15')->addDays(intdiv($i, 4))->addHours(($i % 4) * 3);
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $time->toDateString(),
                'StartTime' => $time->format('H:i'), 'EndTime' => $time->addHours(2)->format('H:i'), 'Status' => 'scheduled',
            ]);
        }
        $dashboard = fn () => $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk();
        $original = $dashboard()->assertJsonCount(20, 'upcoming_sessions');
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", [
            'request_key' => 'ahead', 'slots' => [$this->slot('2026-05-08')],
        ], $this->bearer($teacherToken))->assertOk();
        $after = $dashboard()->assertJsonCount(1, 'pending_makeups')->assertJsonPath('pending_makeups.0.id', $id);
        $this->assertSame($original->json('upcoming_sessions'), $after->json('upcoming_sessions'));
        $this->assertSame($original->json('remaining_sessions_total'), $after->json('remaining_sessions_total'));

        Carbon::setTestNow(now()->addHours(48)->addMinute());
        $this->artisan('leave:escalate')->assertSuccessful();
        $this->assertSame('escalated', ExceptionWorkflow::findOrFail($id)->status);
        $dashboard()->assertJsonPath('pending_makeups', []);
    }

    public function test_duplicate_submits_are_not_processed_twice(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);

        $a = $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))->assertOk();
        $b = $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))->assertOk();
        $id = (int) $a->json('workflow.id');
        $this->assertSame($id, (int) $b->json('workflow.id'));
        $this->assertSame(1, DB::table('notification_deliveries')->where('workflow_id', $id)->where('recipient_type', 'teacher')->count());

        $body = ['request_key' => 'same', 'slots' => [$this->slot('2026-05-07')]];
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", $body, $this->bearer($teacherToken))->assertOk();
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", $body, $this->bearer($teacherToken))->assertOk();
        $this->assertSame(1, DB::table('exception_workflow_candidates')->where('workflow_id', $id)->count());
        $this->assertSame(1, DB::table('notification_deliveries')->where('workflow_id', $id)->where('recipient_type', 'parent')->count());
        // A different key after the case moved on is refused, not re-run.
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'other'] + $body, $this->bearer($teacherToken))
            ->assertStatus(409);

        $slot = $this->getJson("/api/v1/parent/leave-cases/{$id}/slots", $this->bearer($parent))->json('data.slots.0.id');
        $pick = ['request_key' => 'pick', 'slot_id' => $slot];
        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", $pick, $this->bearer($parent))->assertOk();
        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", $pick, $this->bearer($parent))->assertOk();
        $this->assertSame(1, Schedule::where('student_course_id', $course->ID)->where('type', 'extra')->count());
        $this->assertSame(1, ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '2026-05-07')->count());
    }

    public function test_slot_taken_between_offer_and_pick_is_409_and_other_slot_still_works(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);
        $id = (int) $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))->json('workflow.id');
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", [
            'request_key' => 'k', 'slots' => [$this->slot('2026-05-07'), $this->slot('2026-05-08')],
        ], $this->bearer($teacherToken))->assertOk();
        $slots = $this->getJson("/api/v1/parent/leave-cases/{$id}/slots", $this->bearer($parent))->json('data.slots');

        // The teacher gets another lesson in slot 1 after the offer.
        $this->occupyTeacher($teacher->id, '2026-05-07');

        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", ['request_key' => 'a', 'slot_id' => $slots[0]['id']], $this->bearer($parent))
            ->assertStatus(409)->assertJsonPath('code', 'slot_taken');
        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", ['request_key' => 'a', 'slot_id' => $slots[0]['id']], $this->bearer($parent))
            ->assertStatus(409);
        $this->assertSame(1, (int) ExceptionWorkflow::find($id)->failed_picks); // same retry counts once
        $this->getJson("/api/v1/parent/leave-cases/{$id}/slots", $this->bearer($parent))->assertJsonCount(1, 'data.slots');

        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", ['request_key' => 'b', 'slot_id' => $slots[1]['id']], $this->bearer($parent))
            ->assertOk()->assertJsonPath('data.case.status', 'confirmed');
    }

    public function test_a_leave_asked_again_after_a_rejection_goes_back_to_the_teacher(): void
    {
        [$teacher] = $this->makeTeacher();
        [$student, , $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);
        $leave = fn () => $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))->assertOk()->json('workflow.id');
        $id = (int) $leave();
        app(\App\Services\ExceptionWorkflowService::class)->rejectLeave(ExceptionWorkflow::find($id), '請到課');

        $this->assertSame($id, (int) $leave());

        $case = ExceptionWorkflow::find($id);
        $this->assertSame(['teacher_pending', $teacher->id, null], [$case->status, (int) $case->teacher_user_id, $case->closed_at]);
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('notification_deliveries')->where('workflow_id', $id)->where('recipient_type', 'teacher')->count());
    }

    /** 撤銷請假 keeps the booked makeup: a new leave for the same lesson must not let the family book a second one. */
    public function test_a_leave_asked_again_while_the_makeup_stands_goes_to_the_director(): void
    {
        [$teacher] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);
        $leave = fn () => (int) $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))->assertOk()->json('workflow.id');
        $id = $leave();
        $makeup = \App\Models\ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => '2026-05-07', 'StartTime' => '18:30', 'EndTime' => '20:30', 'Status' => 'scheduled',
        ]);
        $book = fn () => ExceptionWorkflow::find($id)->update(['status' => 'confirmed', 'closed_at' => now(), 'payload' => ['confirmed_class_session_id' => $makeup->id]]);
        $book();
        $session->fresh()->update(['Status' => 'scheduled']);
        $leave();

        $case = ExceptionWorkflow::find($id);
        $this->assertSame(['open', null], [$case->status, $case->teacher_user_id]);
        $this->assertEquals(['class_session_id' => $makeup->id, 'date' => '2026-05-07', 'start_time' => '18:30'], $case->payload['existing_makeup']);

        // Once that makeup is cancelled the normal flow applies again.
        $book();
        $makeup->update(['Status' => 'cancelled']);
        $session->fresh()->update(['Status' => 'scheduled']);
        $leave();
        $this->assertSame('teacher_pending', ExceptionWorkflow::find($id)->status);
    }

    public function test_teacher_confirm_refuses_a_conflicting_or_too_many_slots(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);
        $id = (int) $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))->json('workflow.id');
        $this->occupyTeacher($teacher->id, '2026-05-07');

        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'x', 'slots' => [$this->slot('2026-05-07')]], $this->bearer($teacherToken))
            ->assertStatus(422)->assertJsonPath('code', 'slot_unavailable');
        $six = array_map(fn ($d) => $this->slot("2026-05-1{$d}"), range(0, 5));
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'y', 'slots' => $six], $this->bearer($teacherToken))
            ->assertStatus(422);
        $this->assertSame('teacher_pending', ExceptionWorkflow::find($id)->status);
    }

    public function test_students_own_other_lesson_blocks_offer_and_pick(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);
        $id = (int) $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))->json('workflow.id');

        // Offer time: the student already has a lesson in slot 1.
        $busy = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-05-07', 'StartTime' => '18:30', 'EndTime' => '20:30', 'Status' => 'scheduled']);
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'a', 'slots' => [$this->slot('2026-05-07')]], $this->bearer($teacherToken))
            ->assertStatus(422)->assertJsonPath('code', 'slot_unavailable');

        // Pick time: the lesson appears after the offer.
        $busy->delete();
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'b', 'slots' => [$this->slot('2026-05-07'), $this->slot('2026-05-08')]], $this->bearer($teacherToken))->assertOk();
        $slots = $this->getJson("/api/v1/parent/leave-cases/{$id}/slots", $this->bearer($parent))->json('data.slots');
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-05-07', 'StartTime' => '19:00', 'EndTime' => '21:00', 'Status' => 'scheduled']);
        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", ['request_key' => 'p', 'slot_id' => $slots[0]['id']], $this->bearer($parent))
            ->assertStatus(409)->assertJsonPath('code', 'slot_taken');
        $this->assertSame(0, Schedule::where('student_course_id', $course->ID)->where('type', 'extra')->count());
        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", ['request_key' => 'q', 'slot_id' => $slots[1]['id']], $this->bearer($parent))->assertOk();
    }

    public function test_other_teacher_and_other_parent_are_refused(): void
    {
        [$teacher] = $this->makeTeacher();
        [, $otherTeacherToken] = $this->makeTeacher();
        [$student, , $session, $phone] = $this->makeCase($teacher->id);
        [$otherStudent, , , $otherPhone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);
        $otherParent = $this->parentLogin($otherStudent->name, $otherPhone);
        $id = (int) $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))->json('workflow.id');

        $this->getJson('/api/v1/leave-cases/pending', $this->bearer($otherTeacherToken))->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'k'], $this->bearer($otherTeacherToken))->assertStatus(403);
        $this->getJson("/api/v1/parent/leave-cases/{$id}/slots", $this->bearer($otherParent))->assertStatus(403);
        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", ['request_key' => 'k', 'slot_id' => 1], $this->bearer($otherParent))->assertStatus(403);
        $this->getJson("/api/v1/parent/leave-cases/{$id}/slots")->assertStatus(401);
        $this->assertSame('teacher_pending', ExceptionWorkflow::find($id)->status);
    }

    public function test_director_of_the_campus_may_confirm_for_the_teacher(): void
    {
        [$teacher] = $this->makeTeacher();
        [$student, , $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);
        $id = (int) $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))->json('workflow.id');

        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'd'], $this->bearer($this->makeStaff('A', 2)))->assertStatus(403);
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'd'], $this->bearer($this->makeStaff('A', 1)))
            ->assertOk()->assertJsonPath('data.status', 'teacher_confirmed');
    }

    public function test_late_leave_stays_with_the_director_and_teacher_stage_refuses_it(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        ClassSession::whereKey($session->id)->update(['SessionDate' => '2026-05-01', 'StartTime' => '23:00', 'EndTime' => '23:59']);
        $parent = $this->parentLogin($student->name, $phone);

        $res = $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))
            ->assertOk()->assertJsonPath('is_late', true)->assertJsonPath('workflow.status', 'open');
        $id = (int) $res->json('workflow.id');
        $this->assertNull(ExceptionWorkflow::find($id)->teacher_user_id);

        // Defence in depth: even a late case forced into the teacher stage cannot be confirmed or booked.
        ExceptionWorkflow::whereKey($id)->update(['status' => 'teacher_pending', 'teacher_user_id' => $teacher->id]);
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'k'], $this->bearer($teacherToken))
            ->assertStatus(409)->assertJsonPath('code', 'late_leave');
        ExceptionWorkflow::whereKey($id)->update(['status' => 'parent_choosing']);
        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", ['request_key' => 'k', 'slot_id' => 1], $this->bearer($parent))
            ->assertStatus(409)->assertJsonPath('code', 'late_leave');
    }

    public function test_monthly_course_never_enters_the_teacher_stage(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id, 'date');
        $parent = $this->parentLogin($student->name, $phone);

        $id = (int) $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))
            ->assertOk()->assertJsonPath('workflow.status', 'open')->json('workflow.id');

        ExceptionWorkflow::whereKey($id)->update(['status' => 'teacher_pending', 'teacher_user_id' => $teacher->id]);
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'k', 'slots' => [$this->slot('2026-05-07')]], $this->bearer($teacherToken))
            ->assertStatus(422)->assertJsonPath('code', 'monthly_leave_no_makeup');
        ExceptionWorkflow::whereKey($id)->update(['status' => 'parent_choosing']);
        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", ['request_key' => 'k', 'slot_id' => 1], $this->bearer($parent))
            ->assertStatus(422)->assertJsonPath('code', 'monthly_leave_no_makeup');
        $this->assertSame(0, Schedule::where('student_course_id', $course->ID)->where('type', 'extra')->count());
    }

    public function test_director_cannot_book_while_teacher_or_parent_is_choosing_and_resolving_clears_the_notice(): void
    {
        [$teacher] = $this->makeTeacher();
        [$student, $course, $session] = $this->makeCase($teacher->id);
        $director = $this->makeStaff('A', 1);
        $w = ExceptionWorkflow::create([
            'source_key' => "d:{$session->id}", 'campus_id' => 1, 'student_id' => $student->id, 'student_class_id' => $course->ID,
            'class_session_id' => $session->id, 'type' => 'student_leave', 'status' => 'parent_choosing', 'teacher_user_id' => $teacher->id,
            'offered_at' => now(), 'payload' => ['session_start_at' => '2026-05-06T18:30:00+08:00'],
        ]);
        $c = $w->candidates()->create(['rank' => 1, 'candidate_date' => '2026-05-07', 'start_time' => '18:30', 'end_time' => '20:30',
            'teacher_id' => $teacher->id, 'status' => 'available', 'expires_at' => '2026-05-06 18:30:00']);

        foreach (['parent_choosing', 'teacher_pending'] as $status) {
            $w->update(['status' => $status]);
            $this->postJson("/api/v1/exception-workflows/{$w->id}/confirm-candidate", ['candidate_id' => $c->id], $this->bearer($director))->assertStatus(409);
        }
        $this->assertSame(0, Schedule::where('student_course_id', $course->ID)->where('type', 'extra')->count());

        // Escalated: the director may act, and closing the case resolves the escalation notice.
        $w->update(['status' => 'escalated']);
        Notification::create(['CampusID' => 1, 'Type' => 'leave_escalation', 'Severity' => 'high', 'Title' => 't', 'SourceKey' => "leave-escalation:{$w->id}", 'OccurredAt' => now()]);
        $this->postJson("/api/v1/exception-workflows/{$w->id}/confirm-candidate", ['candidate_id' => $c->id], $this->bearer($director))->assertOk();
        $this->assertNotNull(Notification::where('SourceKey', "leave-escalation:{$w->id}")->value('ResolvedAt'));
    }

    public function test_flag_off_keeps_the_director_flow(): void
    {
        config(['leave_teacher.campus_ids' => []]);
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, , $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);

        $res = $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))
            ->assertOk()->assertJsonPath('workflow.status', 'open');
        $id = (int) $res->json('workflow.id');
        $this->assertNull(ExceptionWorkflow::find($id)->teacher_user_id);
        $this->assertSame(0, DB::table('notification_deliveries')->count());
        $this->getJson('/api/v1/leave-cases/pending', $this->bearer($teacherToken))->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", ['request_key' => 'k'], $this->bearer($teacherToken))->assertStatus(403);
        $this->artisan('leave:escalate')->assertSuccessful();
        $this->assertSame('open', ExceptionWorkflow::find($id)->status);
    }

    public function test_four_pilot_campuses_are_enabled_in_default_config(): void
    {
        $cfg = require base_path('config/leave_teacher.php');
        foreach ([9, 15, 16, 17] as $pilotCampusId) {
            $this->assertContains($pilotCampusId, $cfg['campus_ids']);
        }
        $this->assertNotContains(1, $cfg['campus_ids']);
    }

    public function test_unavailable_suggestions_are_distinct_from_no_slots_and_retry_never_confirms_the_leave(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$student, , $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);
        $id = $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))
            ->assertOk()->json('workflow.id');
        $url = "/api/v1/leave-cases/{$id}/suggested-slots";
        $deliveries = DB::table('notification_deliveries')->where('workflow_id', $id)->count();

        $generator = $this->mock(ExceptionWorkflowCandidateGenerator::class);
        $generator->shouldReceive('preview')->once()->andThrow(new \RuntimeException('synthetic private detail'));
        $generator->shouldReceive('preview')->once()->andReturn([]);
        $this->getJson($url, $this->bearer($teacherToken))
            ->assertStatus(503)->assertJsonPath('code', 'suggestions_unavailable')
            ->assertDontSee('synthetic private detail')->assertJsonMissingPath('data.suggested_slots');
        $this->getJson($url, $this->bearer($teacherToken))->assertOk()->assertJsonPath('data.suggested_slots', []);
        $this->assertSame('teacher_pending', ExceptionWorkflow::findOrFail($id)->status);
        $this->assertSame(0, DB::table('exception_workflow_candidates')->where('workflow_id', $id)->count());
        $this->assertSame($deliveries, DB::table('notification_deliveries')->where('workflow_id', $id)->count());
    }

    public function test_suggested_slots_endpoint_returns_conflict_free_slots_read_only_and_enforces_ownership(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [, $otherTeacherToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        $parent = $this->parentLogin($student->name, $phone);
        $id = (int) $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))
            ->assertOk()->json('workflow.id');

        // Pending list stays lightweight (no eager suggested_slots payload).
        $pending = $this->getJson('/api/v1/leave-cases/pending', $this->bearer($teacherToken))->assertOk();
        $this->assertArrayNotHasKey('suggested_slots', $pending->json('data.0'));

        // Another teacher is refused on the on-demand suggested-slots endpoint.
        $this->getJson("/api/v1/leave-cases/{$id}/suggested-slots", $this->bearer($otherTeacherToken))->assertStatus(403);

        // Revoking the teacher's access to the case's campus (moving them to campus 2) must refuse suggestions too.
        UserCampus::where('UserID', $teacher->id)->update(['CampusID' => 2]);
        $this->getJson("/api/v1/leave-cases/{$id}/suggested-slots", $this->bearer($teacherToken))->assertStatus(403);
        UserCampus::where('UserID', $teacher->id)->update(['CampusID' => 1]);

        // Block teacher on 2026-05-07 18:30-20:30 and student on 2026-05-08 18:30-20:30.
        $this->occupyTeacher($teacher->id, '2026-05-07');
        ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => '2026-05-08',
            'StartTime' => '18:30', 'EndTime' => '20:30', 'Status' => 'scheduled',
        ]);

        $suggested = $this->getJson("/api/v1/leave-cases/{$id}/suggested-slots", $this->bearer($teacherToken))
            ->assertOk()->json('data.suggested_slots');
        $this->assertIsArray($suggested);
        $this->assertNotEmpty($suggested);
        $this->assertLessThanOrEqual(5, count($suggested));
        // Strictly read-only: fetching suggestions must not create candidate rows or advance status.
        $this->assertSame(0, DB::table('exception_workflow_candidates')->where('workflow_id', $id)->count());
        $this->assertSame('teacher_pending', ExceptionWorkflow::find($id)->status);

        foreach ($suggested as $slot) {
            $this->assertNotSame('2026-05-07|18:30|20:30', "{$slot['date']}|{$slot['start_time']}|{$slot['end_time']}");
            $this->assertNotSame('2026-05-08|18:30|20:30', "{$slot['date']}|{$slot['start_time']}|{$slot['end_time']}");
        }

        // Teacher confirms directly with two of the system-suggested slots without typing anything.
        $chosen = array_map(
            fn (array $s) => ['date' => $s['date'], 'start_time' => $s['start_time'], 'end_time' => $s['end_time']],
            array_slice($suggested, 0, 2),
        );
        $this->postJson("/api/v1/leave-cases/{$id}/teacher-confirm", [
            'request_key' => 'auto-sugg-1',
            'slots' => $chosen,
        ], $this->bearer($teacherToken))->assertOk()->assertJsonPath('data.status', 'parent_choosing');

        $parentSlots = $this->getJson("/api/v1/parent/leave-cases/{$id}/slots", $this->bearer($parent))
            ->assertOk()->assertJsonCount(count($chosen), 'data.slots')->json('data.slots');
        $this->postJson("/api/v1/parent/leave-cases/{$id}/pick", [
            'request_key' => 'auto-pick-1',
            'slot_id' => $parentSlots[0]['id'],
        ], $this->bearer($parent))->assertOk()->assertJsonPath('data.case.status', 'confirmed');
    }

    public function test_suggested_slots_preserve_non_30min_lesson_duration_and_skip_room_conflicts_before_limit(): void
    {
        [$teacher, $teacherToken] = $this->makeTeacher();
        [$otherTeacher] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($teacher->id);
        // 45-minute lesson (not a multiple of 30 minutes) in a shared room.
        $roomId = DB::table('rooms')->insertGetId([
            'campus_id' => 1, 'name' => 'A教室', 'capacity' => 2, 'is_active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $course->update(['room_id' => $roomId, 'SessionDuration' => 45]);
        $session->update(['StartTime' => '18:30', 'EndTime' => '19:15']);

        // Occupy that room every evening (17:00-21:00) across the entire 14-day window with another teacher.
        [$otherStudent, $otherCourse] = $this->makeCase($otherTeacher->id);
        $otherCourse->update(['room_id' => $roomId]);
        for ($d = 0; $d < 14; $d += 1) {
            $date = Carbon::parse('2026-05-07')->addDays($d)->toDateString();
            Schedule::create([
                'student_id' => $otherStudent->id, 'teacher_id' => $otherTeacher->id,
                'room_id' => $roomId, 'day_of_week' => Carbon::parse($date)->dayOfWeekIso,
                'branch_id' => 1, 'schedule_date' => $date, 'start_time' => '17:00', 'end_time' => '21:00',
                'student_course_id' => $otherCourse->ID, 'status' => 'scheduled', 'type' => 'regular',
            ]);
        }

        $parent = $this->parentLogin($student->name, $phone);
        $id = (int) $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))
            ->assertOk()->json('workflow.id');

        $suggested = $this->getJson("/api/v1/leave-cases/{$id}/suggested-slots", $this->bearer($teacherToken))
            ->assertOk()->json('data.suggested_slots');

        $this->assertCount(5, $suggested);
        foreach ($suggested as $slot) {
            $dur = (int) Carbon::parse($slot['start_time'])->diffInMinutes(Carbon::parse($slot['end_time']));
            $this->assertSame(45, $dur, 'Suggested slot must preserve exact 45-minute lesson duration');
            $this->assertLessThanOrEqual('17:00', $slot['end_time'], 'Suggested slot must avoid room-occupied evening hours');
        }
    }

    public function test_substitute_counts_as_the_lessons_teacher(): void
    {
        [$regular] = $this->makeTeacher();
        [$sub, $subToken] = $this->makeTeacher();
        [$student, $course, $session, $phone] = $this->makeCase($regular->id);
        $row = ['student_id' => $student->id, 'day_of_week' => 3, 'branch_id' => 1, 'schedule_date' => '2026-05-06',
            'start_time' => '18:30', 'end_time' => '20:30', 'student_course_id' => $course->ID, 'status' => 'scheduled', 'type' => 'regular'];
        $original = Schedule::create($row + ['teacher_id' => $regular->id]);
        Schedule::create($row + ['teacher_id' => $sub->id, 'original_schedule_id' => $original->id]);
        $parent = $this->parentLogin($student->name, $phone);

        $id = (int) $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [], $this->bearer($parent))->json('workflow.id');

        $this->assertSame($sub->id, (int) ExceptionWorkflow::find($id)->teacher_user_id);
        $this->getJson('/api/v1/leave-cases/pending', $this->bearer($subToken))->assertJsonCount(1, 'data');
    }

    /** @dataProvider escalationCases */
    public function test_escalation_rules(string $status, array $attrs, array $payload, ?string $reason): void
    {
        [$teacher] = $this->makeTeacher();
        [$student, $course, $session] = $this->makeCase($teacher->id);
        $noSlots = (bool) ($attrs['no_slots'] ?? false);
        unset($attrs['no_slots']);
        $w = ExceptionWorkflow::create(array_merge([
            'source_key' => "t:{$session->id}", 'campus_id' => 1, 'student_id' => $student->id,
            'student_class_id' => $course->ID, 'class_session_id' => $session->id, 'type' => 'student_leave',
            'status' => $status, 'teacher_user_id' => $teacher->id,
            'payload' => $payload + ['session_start_at' => '2026-05-06T18:30:00+08:00'],
        ], $attrs));
        if ($status === 'parent_choosing' && !$noSlots) {
            $w->candidates()->create(['rank' => 1, 'candidate_date' => '2026-05-07', 'start_time' => '18:30', 'end_time' => '20:30',
                'teacher_id' => $teacher->id, 'status' => 'available', 'expires_at' => '2026-05-06 18:30:00']);
        }

        $this->artisan('leave:escalate')->assertSuccessful();
        $this->artisan('leave:escalate')->assertSuccessful();

        $w->refresh();
        if ($reason === null) {
            $this->assertSame($status, $w->status);
            $this->assertSame(0, Notification::where('Type', 'leave_escalation')->count());
            return;
        }
        $this->assertSame('escalated', $w->status);
        $this->assertSame($reason, $w->escalation_reason);
        $this->assertSame(1, Notification::where('SourceKey', "leave-escalation:{$w->id}")->where('CampusID', 1)->count());
    }

    public static function escalationCases(): array
    {
        return [
            'normal pending' => ['teacher_pending', [], [], null],
            'lesson within 12h, teacher silent' => ['teacher_pending', [], ['session_start_at' => '2026-05-01T20:00:00+08:00'], 'teacher_unconfirmed'],
            'late leave' => ['teacher_pending', [], ['is_late' => true], 'late_leave'],
            'parent silent 49h' => ['parent_choosing', ['offered_at' => '2026-04-29 08:00:00'], [], 'parent_no_choice'],
            'parent offered 1h ago' => ['parent_choosing', ['offered_at' => '2026-05-01 09:00:00', 'failed_picks' => 1], [], null],
            'no teacher on the case' => ['teacher_pending', ['teacher_user_id' => null], [], 'no_teacher'],
            'no slot left to pick' => ['parent_choosing', ['offered_at' => '2026-05-01 09:00:00', 'no_slots' => true], [], 'no_slots_left'],
            'two failed picks' => ['parent_choosing', ['offered_at' => '2026-05-01 09:00:00', 'failed_picks' => 2], [], 'failed_picks'],
        ];
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** Another student's lesson with the teacher in the 18:30 slot of that day. */
    private function occupyTeacher(int $teacherId, string $date): void
    {
        [$other, $otherCourse] = $this->makeCase($teacherId);
        Schedule::create([
            'student_id' => $other->id, 'teacher_id' => $teacherId, 'day_of_week' => Carbon::parse($date)->dayOfWeekIso, 'branch_id' => 1,
            'schedule_date' => $date, 'start_time' => '18:30', 'end_time' => '20:30', 'student_course_id' => $otherCourse->ID,
            'status' => 'scheduled', 'type' => 'regular',
        ]);
    }

    private function slot(string $date): array
    {
        return ['date' => $date, 'start_time' => '18:30', 'end_time' => '20:30'];
    }

    private function bearer(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    /** @return array{0: User, 1: string} */
    private function makeTeacher(): array
    {
        $user = User::create(['LoginName' => 'teacher' . (++$this->seq) . '@example.com', 'Name' => '老師', 'PSW' => 'secret', 'type' => 'T', 'phone' => 912000000 + $this->seq]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 0, 'Approved' => 1]);

        return [$user, $this->tokenFor($user)];
    }

    private function makeStaff(string $type, int $campusId): string
    {
        $user = User::create(['LoginName' => 'staff' . (++$this->seq) . '@example.com', 'Name' => '主任', 'PSW' => 'secret', 'type' => $type, 'phone' => 913000000 + $this->seq]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);

        return $this->tokenFor($user);
    }

    private function tokenFor(User $user): string
    {
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    private function makeCase(int $teacherId, string $mode = 'count'): array
    {
        $n = ++$this->seq;
        $phone = '09120' . str_pad((string) (100 + $n), 5, '0', STR_PAD_LEFT);
        $student = Student::create([
            'name' => "請假學生{$n}", 'CampusID' => 1, 'ClassID' => 1, 'SchoolName' => '測試學校', 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'Phone' => $phone,
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $teacherId, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-05-01', 'EndDate' => '2026-06-30', 'TotalHours' => 8, 'Charge' => 8800, 'Paid' => 1,
            'Rate' => 1100, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => $mode, 'SessionCount' => 8,
            'SessionDuration' => 120, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one', 'UsedSessions' => 0,
        ]);
        $session = ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => '2026-05-06', 'StartTime' => '18:30', 'EndTime' => '20:30', 'Status' => 'scheduled',
        ]);

        return [$student, $course, $session, $phone];
    }

    private function parentLogin(string $name, string $phone): string
    {
        $res = $this->postJson('/api/v1/parent/login', ['Name' => $name, 'Phone' => $phone]);
        $res->assertOk();

        return $res->json('token');
    }
}
