<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\ExceptionWorkflow;
use App\Models\ExceptionWorkflowCandidate;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\CourseLeaveCascadeService;
use App\Services\ExceptionWorkflowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExceptionWorkflowApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-05-01 10:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_parent_leave_request_creates_idempotent_workflow_and_marks_session_requested(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '請假學生', '0912000001');
        $token = $this->parentLogin('請假學生', '0912000001');

        $first = $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [
            'reason' => '感冒請假',
        ], [
            'Authorization' => "Bearer {$token}",
        ]);

        $first->assertOk()
            ->assertJsonPath('workflow.type', 'student_leave')
            ->assertJsonPath('workflow.status', 'open')
            ->assertJsonPath('session.status', 'leave_requested');

        $workflowId = (int) $first->json('workflow.id');
        $this->assertDatabaseHas('exception_workflows', [
            'id' => $workflowId,
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'source_type' => 'parent_portal',
            'source_id' => (string) $session->id,
        ]);
        $this->assertDatabaseHas('ClassSession', [
            'id' => $session->id,
            'Status' => 'leave_requested',
        ]);

        $second = $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [
            'reason' => '重送',
        ], [
            'Authorization' => "Bearer {$token}",
        ]);

        $second->assertOk();
        $this->assertSame($workflowId, (int) $second->json('workflow.id'));
        $this->assertDatabaseCount('exception_workflows', 1);
    }

    public function test_parent_leave_request_rejects_cross_student_session(): void
    {
        $this->makeStudentCourseSession(1, '本人學生', '0912000002');
        [, , $otherSession] = $this->makeStudentCourseSession(1, '別人學生', '0912000003');
        $token = $this->parentLogin('本人學生', '0912000002');

        $res = $this->postJson("/api/v1/parent/sessions/{$otherSession->id}/leave", [
            'reason' => '嘗試越權',
        ], [
            'Authorization' => "Bearer {$token}",
        ]);

        $res->assertStatus(403);
        $this->assertDatabaseCount('exception_workflows', 0);
    }

    public function test_director_workflow_inbox_is_scoped_by_campus(): void
    {
        [$studentA, , $sessionA] = $this->makeStudentCourseSession(1, '大安學生', '0912000004');
        [$studentB, , $sessionB] = $this->makeStudentCourseSession(2, '木柵學生', '0912000005');
        ExceptionWorkflow::create([
            'source_key' => "parent_leave:class_session:{$sessionA->id}",
            'campus_id' => 1,
            'student_id' => $studentA->id,
            'class_session_id' => $sessionA->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        ExceptionWorkflow::create([
            'source_key' => "parent_leave:class_session:{$sessionB->id}",
            'campus_id' => 2,
            'student_id' => $studentB->id,
            'class_session_id' => $sessionB->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        $token = $this->createDirectorToken([1]);

        $res = $this->getJson('/api/v1/exception-workflows?branch_id=1', [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ]);

        $res->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($studentA->id, (int) $res->json('data.0.student.id'));

        $this->getJson('/api/v1/exception-workflows?branch_id=2', [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->assertStatus(403);
    }

    public function test_director_can_generate_makeup_candidates_for_leave_workflow(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '候選學生', '0912000006');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        [$otherStudent, $otherCourse] = $this->makeStudentCourseSession(1, '佔用學生', '0912000007');
        ClassSession::create([
            'StudentClassID' => $otherCourse->ID,
            'SessionDate' => '2026-05-07',
            'StartTime' => '09:00',
            'EndTime' => '11:00',
            'Status' => 'scheduled',
        ]);
        $token = $this->createDirectorToken([1]);

        $res = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07',
            'end_date' => '2026-05-07',
            'limit' => 3,
        ], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ]);

        $res->assertOk()
            ->assertJsonPath('data.workflow_id', $workflow->id)
            ->assertJsonPath('data.generated_count', 3)
            ->assertJsonPath('data.candidates.0.candidate_date', '2026-05-07');

        $starts = collect($res->json('data.candidates'))->pluck('start_time')->all();
        $this->assertNotContains('09:00:00', $starts);
        $this->assertDatabaseCount('exception_workflow_candidates', 3);
        $this->assertDatabaseHas('exception_workflows', [
            'id' => $workflow->id,
            'status' => 'candidate_ready',
        ]);
    }

    public function test_candidate_generation_spreads_options_across_available_dates(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, 'Date spread student', '0912000015');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        [, $otherCourse] = $this->makeStudentCourseSession(2, 'Another campus', '0912004215');
        ClassSession::create([
            'StudentClassID' => $otherCourse->ID, 'SessionDate' => '2026-05-07',
            'StartTime' => '09:00', 'EndTime' => '11:00', 'Status' => 'scheduled',
        ]);
        $token = $this->createDirectorToken([1], 'director-date-spread@example.com');

        $res = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07',
            'end_date' => '2026-05-09',
            'limit' => 3,
        ], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ]);

        $res->assertOk();
        $dates = collect($res->json('data.candidates'))->pluck('candidate_date')->all();
        $this->assertSame(['2026-05-07', '2026-05-08', '2026-05-09'], $dates);
    }

    public function test_candidate_generation_excludes_same_student_slot_from_another_contract(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '跨合約候選學生', '0912000016');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1, 'student_id' => $student->id, 'student_class_id' => $course->ID,
            'class_session_id' => $session->id, 'type' => 'student_leave', 'status' => 'open',
        ]);

        $otherCourse = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 2, 'TeacherID' => 2,
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-05-01', 'EndDate' => '2026-06-30',
            'TotalHours' => 8, 'Charge' => 8800, 'Paid' => 1, 'Rate' => 1100,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8,
            'SessionDuration' => 120, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
        ]);
        // Bypassing model events represents a legacy/materialized row already
        // in the database; the preview must still treat it as occupied.
        DB::table('ClassSession')->insert([
            'StudentClassID' => $otherCourse->ID, 'SessionDate' => '2026-05-07',
            'StartTime' => '09:00:00', 'EndTime' => '11:00:00', 'Status' => 'scheduled',
            'Note' => '', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $token = $this->createDirectorToken([1], 'director-cross-contract-preview@example.com');
        $res = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07', 'end_date' => '2026-05-07', 'limit' => 3,
        ], [
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ]);

        $res->assertOk();
        $starts = collect($res->json('data.candidates'))->pluck('start_time')->all();
        $this->assertNotContains('09:00', $starts);
        $this->assertNotContains('09:30', $starts);
    }

    public function test_candidate_generation_keeps_stopped_contract_with_remaining_sessions_as_occupied(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '剩餘堂次衝堂學生', '0912000018');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1, 'student_id' => $student->id, 'student_class_id' => $course->ID,
            'class_session_id' => $session->id, 'type' => 'student_leave', 'status' => 'open',
        ]);

        $otherCourse = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 2, 'TeacherID' => 2,
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-05-01', 'EndDate' => '2026-06-30',
            'TotalHours' => 8, 'Charge' => 8800, 'Paid' => 1, 'Rate' => 1100,
            'MDate' => now(), 'Stop' => 1, 'ScheduleMode' => 'count', 'SessionCount' => 8,
            'SessionDuration' => 120, 'RemainingSessions' => 2, 'ClassType' => 'one_on_one',
            'UsedSessions' => 6,
        ]);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $otherCourse->ID, 'SessionDate' => '2026-05-07',
            'StartTime' => '09:00:00', 'EndTime' => '11:00:00', 'Status' => 'scheduled',
            'Note' => '', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $token = $this->createDirectorToken([1], 'director-stopped-contract-preview@example.com');
        $res = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07', 'end_date' => '2026-05-07', 'limit' => 3,
        ], [
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ]);

        $res->assertOk();
        $starts = collect($res->json('data.candidates'))->pluck('start_time')->all();
        $this->assertNotContains('09:00', $starts);
        $this->assertNotContains('09:30', $starts);
    }

    public function test_confirm_candidate_rolls_back_when_new_cross_contract_conflict_appears(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '補課競態學生', '0912000017');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1, 'student_id' => $student->id, 'student_class_id' => $course->ID,
            'class_session_id' => $session->id, 'type' => 'student_leave', 'status' => 'open',
        ]);
        $token = $this->createDirectorToken([1], 'director-cross-contract-race@example.com');
        $generated = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07', 'end_date' => '2026-05-07', 'limit' => 1,
        ], [
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->assertOk();
        $candidate = $generated->json('data.candidates.0');

        $otherCourse = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 2, 'TeacherID' => 2,
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-05-01', 'EndDate' => '2026-06-30',
            'TotalHours' => 8, 'Charge' => 8800, 'Paid' => 1, 'Rate' => 1100,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8,
            'SessionDuration' => 120, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
        ]);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $otherCourse->ID, 'SessionDate' => $candidate['candidate_date'],
            'StartTime' => $candidate['start_time'], 'EndTime' => $candidate['end_time'],
            'Status' => 'scheduled', 'Note' => '', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $res = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", [
            'candidate_id' => $candidate['id'],
        ], [
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ]);

        $res->assertStatus(422)->assertJsonPath('code', 'student_slot_conflict');
        $this->assertDatabaseHas('exception_workflows', ['id' => $workflow->id, 'status' => 'candidate_ready']);
        $this->assertDatabaseHas('ClassSession', ['id' => $session->id, 'Status' => 'scheduled']);
        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $course->ID, 'schedule_date' => $candidate['candidate_date'],
            'start_time' => $candidate['start_time'], 'type' => 'extra',
        ]);
    }

    public static function newTeacherBookingCases(): array
    {
        return [
            'substitute at this campus' => [1, 2],
            'original teacher at another campus' => [2, 1],
        ];
    }

    /** @dataProvider newTeacherBookingCases */
    public function test_confirm_candidate_rechecks_the_selected_teacher_before_writing(int $campus, int $teacher): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '代課確認學生', '0912004368');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}", 'campus_id' => 1,
            'student_id' => $student->id, 'student_class_id' => $course->ID, 'class_session_id' => $session->id,
            'type' => 'student_leave', 'status' => 'open',
        ]);
        $token = $this->createDirectorToken([1], 'director-selected-teacher-race@example.com');
        $candidate = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07', 'end_date' => '2026-05-07', 'limit' => 1,
        ], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->assertOk()->json('data.candidates.0');

        $candidateModel = ExceptionWorkflowCandidate::findOrFail($candidate['id']);
        $candidateModel->teacher_id = $teacher;
        $candidateModel->save();
        [, $otherCourse] = $this->makeStudentCourseSession($campus, '代課既有學生', '0912004369');
        $otherCourse->TeacherID = $teacher;
        $otherCourse->save();
        ClassSession::create([
            'StudentClassID' => $otherCourse->ID, 'SessionDate' => $candidate['candidate_date'],
            'StartTime' => $candidate['start_time'], 'EndTime' => $candidate['end_time'], 'Status' => 'scheduled',
        ]);

        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", [
            'candidate_id' => $candidate['id'],
        ], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->assertStatus(409);
        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $course->ID, 'schedule_date' => $candidate['candidate_date'], 'type' => 'extra',
        ]);
        $this->assertDatabaseHas('ClassSession', ['id' => $session->id, 'Status' => 'scheduled']);
    }

    public function test_makeup_candidates_start_after_original_session_even_when_requested_window_starts_earlier(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '日期邊界學生', '0912000010');
        $session->update(['SessionDate' => '2026-08-20']);
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        $token = $this->createDirectorToken([1], 'director-date-boundary@example.com');

        $res = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-08-09',
            'end_date' => '2026-08-23',
            'limit' => 5,
        ], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ]);

        $res->assertOk()->assertJsonPath('data.candidates.0.candidate_date', '2026-08-21');
        $dates = collect($res->json('data.candidates'))->pluck('candidate_date')->all();
        $this->assertNotEmpty($dates);
        $this->assertTrue(collect($dates)->every(fn (string $date) => $date > '2026-08-20'));
    }

    public function test_generate_candidates_rejects_cross_campus_director(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(2, '跨校候選學生', '0912000008');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 2,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        $token = $this->createDirectorToken([1]);

        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07',
            'end_date' => '2026-05-07',
        ], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->assertStatus(403);

        $this->assertDatabaseCount('exception_workflow_candidates', 0);
    }

    public function test_director_can_confirm_candidate_to_create_makeup_schedule_and_class_session(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '確認補課學生', '0912000009');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        $token = $this->createDirectorToken([1]);
        $generated = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07',
            'end_date' => '2026-05-07',
            'limit' => 1,
        ], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->assertOk();
        $candidateId = (int) $generated->json('data.candidates.0.id');

        $confirmed = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", [
            'candidate_id' => $candidateId,
        ], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ]);

        $confirmed->assertOk()
            ->assertJsonPath('data.workflow.status', 'confirmed')
            ->assertJsonPath('data.schedule.status', 'scheduled')
            ->assertJsonPath('data.class_session.status', 'scheduled');

        $this->assertDatabaseHas('ClassSession', [
            'id' => $session->id,
            'Status' => 'leave',
        ]);

        $this->assertDatabaseHas('schedules', [
            'student_id' => $student->id,
            'teacher_id' => 1,
            'branch_id' => 1,
            'student_course_id' => $course->ID,
            'schedule_date' => '2026-05-07',
            'status' => 'scheduled',
            'type' => 'extra',
        ]);
        $this->assertDatabaseHas('ClassSession', [
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-05-07',
            'Status' => 'scheduled',
            'IsContractException' => 1,
        ]);
        $this->assertDatabaseHas('exception_workflows', [
            'id' => $workflow->id,
            'status' => 'confirmed',
        ]);
    }

    /**
     * #170 regression: if the original session already picked up a `pending`
     * LearningRecord before the parent's leave request was confirmed (e.g. the
     * nightly learning-records:backfill-missing swept it while it was still
     * 'scheduled' and already past), confirmCandidate() must void it — same as
     * CourseLeaveCascadeService's interactive leave path — or bugs:verify-reproductions'
     * enforced `leave_session_with_live_learning_record` (#170) condition regresses
     * nightly with a stale pending evaluation stuck on a leave session.
     */
    public function test_director_confirming_candidate_voids_stale_pending_learning_record_on_original_session(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '確認補課學生留評量', '0912000011');
        $record = LearningRecord::create([
            'StudentClassID' => $course->ID,
            'ClassSessionID' => $session->id,
            'TeacherID' => 1,
            'Content' => '',
            'Subject' => '測試科目',
            'SessionDate' => $session->SessionDate,
            'StartTime' => $session->StartTime,
            'EndTime' => $session->EndTime,
            'Status' => 'pending',
        ]);

        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        $token = $this->createDirectorToken([1]);
        $candidateId = (int) $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07',
            'end_date' => '2026-05-07',
            'limit' => 1,
        ], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->assertOk()->json('data.candidates.0.id');

        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", [
            'candidate_id' => $candidateId,
        ], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->assertOk();

        $this->assertDatabaseHas('ClassSession', [
            'id' => $session->id,
            'Status' => 'leave',
        ]);

        $record->refresh();
        $this->assertNotNull($record->VoidedAt, 'stale pending LearningRecord on the original leave session must be voided');
        $this->assertSame(CourseLeaveCascadeService::VOID_REASON_LEAVE, $record->VoidReason);
    }

    public function test_confirm_candidate_is_idempotent_and_rejects_cross_campus(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(2, '確認跨校學生', '0912000010');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 2,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        $allowedToken = $this->createDirectorToken([2], 'director-workflow-allowed@example.com');
        $candidateId = (int) $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07',
            'end_date' => '2026-05-07',
            'limit' => 1,
        ], [
            'Authorization' => "Bearer {$allowedToken}",
            'Accept' => 'application/json',
        ])->assertOk()->json('data.candidates.0.id');
        $blockedToken = $this->createDirectorToken([1], 'director-workflow-blocked@example.com');

        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", [
            'candidate_id' => $candidateId,
        ], [
            'Authorization' => "Bearer {$blockedToken}",
            'Accept' => 'application/json',
        ])->assertStatus(403);

        $first = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", [
            'candidate_id' => $candidateId,
        ], [
            'Authorization' => "Bearer {$allowedToken}",
            'Accept' => 'application/json',
        ])->assertOk();
        $second = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", [
            'candidate_id' => $candidateId,
        ], [
            'Authorization' => "Bearer {$allowedToken}",
            'Accept' => 'application/json',
        ])->assertOk();

        $this->assertSame((int) $first->json('data.schedule.id'), (int) $second->json('data.schedule.id'));
        $this->assertDatabaseCount('schedules', 1);
        $this->assertSame(2, ClassSession::where('StudentClassID', $course->ID)->count());
    }

    public function test_director_can_waive_makeup_workflow_without_scheduling_or_deduction(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '不補課學生', '0912000011');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        $remainingBefore = (int) StudentClass::where('ID', $course->ID)->value('RemainingSessions');
        $sessionCountBefore = ClassSession::where('StudentClassID', $course->ID)->count();
        $token = $this->createDirectorToken([1]);

        $res = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/waive", [
            'reason' => '家長表示不需補課',
        ], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ]);

        $res->assertOk()->assertJsonPath('data.workflow.status', 'waived');

        $this->assertDatabaseHas('ClassSession', [
            'id' => $session->id,
            'Status' => 'leave',
        ]);

        $this->assertDatabaseHas('exception_workflows', [
            'id' => $workflow->id,
            'status' => 'waived',
            'closed_reason' => 'no_makeup_needed',
        ]);
        // 不安排補課：不得新增 schedule / class session。
        $this->assertDatabaseCount('schedules', 0);
        $this->assertSame($sessionCountBefore, ClassSession::where('StudentClassID', $course->ID)->count());
        // 不額外扣堂：RemainingSessions 不變。
        $this->assertSame($remainingBefore, (int) StudentClass::where('ID', $course->ID)->value('RemainingSessions'));
    }

    public function test_monthly_parent_leave_waive_is_leave_only_and_voids_live_evidence(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(
            1,
            '月結家長請假學生',
            '0912000021',
            scheduleMode: 'date'
        );
        $future = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-06-03',
            'StartTime' => '18:30',
            'EndTime' => '20:30',
            'Status' => 'scheduled',
        ]);
        $record = LearningRecord::create([
            'StudentClassID' => $course->ID,
            'ClassSessionID' => $session->id,
            'TeacherID' => 1,
            'Content' => '',
            'Subject' => '測試科目',
            'SessionDate' => $session->SessionDate,
            'StartTime' => $session->StartTime,
            'EndTime' => $session->EndTime,
            'Status' => 'pending',
        ]);
        $token = $this->parentLogin('月結家長請假學生', '0912000021');
        $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [
            'reason' => '月結請假',
        ], ['Authorization' => "Bearer {$token}"])->assertOk();

        $workflow = ExceptionWorkflow::where('class_session_id', $session->id)->firstOrFail();
        $directorToken = $this->createDirectorToken([1], 'director-monthly-waive@example.com');
        $res = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/waive", [], [
            'Authorization' => "Bearer {$directorToken}",
            'Accept' => 'application/json',
        ]);

        $res->assertOk()->assertJsonPath('data.workflow.status', 'waived');
        $session->refresh();
        $course->refresh();
        $record->refresh();
        $this->assertSame('leave', strtolower((string) $session->Status));
        $this->assertSame('2026-06-30', Carbon::parse($course->EndDate)->toDateString());
        $this->assertSame(8, (int) $course->SessionCount, 'legacy SessionCount is not used to append monthly tail');
        $this->assertSame('2026-06-03', Carbon::parse($future->fresh()->SessionDate)->toDateString());
        $this->assertNotNull($record->VoidedAt);
        $this->assertDatabaseCount('schedules', 0);
        $this->assertSame(2, ClassSession::where('StudentClassID', $course->ID)->count());
    }

    public function test_monthly_exception_workflow_cannot_generate_or_confirm_makeup_candidate(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(
            1,
            '月結候選阻擋學生',
            '0912000022',
            scheduleMode: 'date'
        );
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        $token = $this->createDirectorToken([1], 'director-monthly-candidate@example.com');

        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07', 'end_date' => '2026-05-07', 'limit' => 1,
        ], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'monthly_leave_no_makeup')
            ->assertJsonPath('next_step', 'waive_without_makeup');
        $this->assertDatabaseCount('exception_workflow_candidates', 0);

        $candidate = ExceptionWorkflowCandidate::create([
            'workflow_id' => $workflow->id,
            'rank' => 1,
            'candidate_date' => '2026-05-07',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'status' => 'available',
            'score' => 1,
            'expires_at' => now()->addHour(),
        ]);
        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", [
            'candidate_id' => $candidate->id,
        ], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'monthly_leave_no_makeup');
        $this->assertDatabaseCount('schedules', 0);
        $this->assertSame(1, ClassSession::where('StudentClassID', $course->ID)->count());
    }

    public function test_director_can_reject_pending_parent_leave_and_restore_session(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '退回請假學生', '0912000014');
        $parentToken = $this->parentLogin('退回請假學生', '0912000014');
        $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", [
            'reason' => '臨時請假',
        ], ['Authorization' => "Bearer {$parentToken}"])->assertOk();

        $workflow = ExceptionWorkflow::where('class_session_id', $session->id)->firstOrFail();
        $directorToken = $this->createDirectorToken([1], 'director-reject@example.com');
        $response = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/reject", [
            'reason' => '當日仍需到課，請與櫃台聯繫',
        ], [
            'Authorization' => "Bearer {$directorToken}",
            'Accept' => 'application/json',
        ]);

        $response->assertOk()->assertJsonPath('data.workflow.status', 'rejected');
        $this->assertDatabaseHas('ClassSession', ['id' => $session->id, 'Status' => 'scheduled']);
        $this->assertDatabaseHas('exception_workflows', [
            'id' => $workflow->id,
            'status' => 'rejected',
            'closed_reason' => 'parent_leave_rejected',
        ]);
        $this->assertSame('當日仍需到課，請與櫃台聯繫', ExceptionWorkflow::find($workflow->id)->payload['rejection_reason']);

        $this->getJson('/api/v1/parent/dashboard', [
            'Authorization' => "Bearer {$parentToken}",
            'Accept' => 'application/json',
        ])->assertOk()
            ->assertJsonPath('upcoming_sessions.0.LeaveWorkflowStatus', 'rejected')
            ->assertJsonPath('upcoming_sessions.0.LeaveWorkflowReason', '當日仍需到課，請與櫃台聯繫');

        // Asked again after the rejection: the same case is back on the director's list, not silently closed.
        $this->postJson("/api/v1/parent/sessions/{$session->id}/leave", ['reason' => '還是發燒'], ['Authorization' => "Bearer {$parentToken}"])->assertOk();
        $this->getJson('/api/v1/exception-workflows?branch_id=1', ['Authorization' => "Bearer {$directorToken}", 'Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.0.id', $workflow->id)->assertJsonPath('data.0.status', 'open');
        $again = $workflow->fresh();
        $this->assertNull($again->closed_at);
        $this->assertSame(['還是發燒', 'rejected'], [$again->payload['reason'], $again->payload['previous']['status']]);
    }

    public function test_the_director_list_is_not_filled_up_by_closed_cases(): void
    {
        [$student, $course] = $this->makeStudentCourseSession(1, '很多請假學生', '0912000033');
        $case = fn (int $n, string $status) => ExceptionWorkflow::create([
            'source_key' => "parent_leave:class_session:90{$n}", 'campus_id' => 1, 'student_id' => $student->id,
            'student_class_id' => $course->ID, 'type' => 'student_leave', 'status' => $status, 'due_at' => now()->addDays($n),
        ]);
        foreach (range(1, 201) as $n) {
            $case($n, $n % 2 ? 'waived' : 'confirmed');
        }
        $new = $case(300, 'open');

        $res = $this->getJson('/api/v1/exception-workflows?branch_id=1', [
            'Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json',
        ]);
        $this->assertSame([$new->id], array_column($res->assertOk()->json('data'), 'id'));
    }

    /** Older code could regenerate a closed case into candidate_ready and leave closed_at behind: still finishable. */
    public function test_an_old_reopened_case_can_still_be_arranged(): void
    {
        [, , , $workflow] = $this->openLeaveCase('舊重開學生', '0912000034');
        $workflow->update(['status' => 'candidate_ready', 'closed_at' => now()]);

        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", ['start_date' => '2026-05-07', 'end_date' => '2026-05-07'],
            ['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'])->assertOk();
    }

    public function test_waive_rejects_already_closed_workflow(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '已結案學生', '0912000012');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        $workflow->update(['status' => 'confirmed', 'closed_at' => now(), 'closed_reason' => 'candidate_confirmed']);
        $token = $this->createDirectorToken([1]);

        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/waive", [], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->assertStatus(422);
    }

    /** The director's screen was opened before the parent booked: the locked row decides, not the stale copy. */
    public function test_waive_from_a_stale_copy_keeps_the_booked_makeup(): void
    {
        [, , $session, $stale] = $this->openLeaveCase('舊畫面學生', '0912000031');
        ExceptionWorkflow::whereKey($stale->id)->update(['status' => 'confirmed', 'closed_at' => now(), 'closed_reason' => 'candidate_confirmed']);

        try {
            app(ExceptionWorkflowService::class)->approveLeave($stale, 'no_makeup_needed');
            $this->fail('a booked case must not be waived');
        } catch (\InvalidArgumentException) {
            $this->assertSame('confirmed', $stale->fresh()->status);
            $this->assertSame('scheduled', $session->fresh()->Status);
        }
    }

    public static function caseTheDirectorCannotArrange(): array
    {
        return [
            'waived' => ['waived', true], 'rejected' => ['rejected', true], 'closed' => ['closed', true],
            'teacher stage' => ['teacher_pending', false], 'parent choosing' => ['parent_choosing', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('caseTheDirectorCannotArrange')]
    public function test_a_stale_screen_cannot_regenerate_or_confirm(string $status, bool $closed): void
    {
        [, $course, , $workflow] = $this->openLeaveCase('舊分頁學生', '0912000032');
        $headers = ['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'];
        $range = ['start_date' => '2026-05-07', 'end_date' => '2026-05-07', 'limit' => 1];
        $slot = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", $range, $headers)
            ->assertOk()->json('data.candidates.0.id');
        ExceptionWorkflow::whereKey($workflow->id)->update(['status' => $status, 'closed_at' => $closed ? now() : null]);

        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", $range, $headers)
            ->assertStatus(409)->assertJsonPath('code', 'case_not_open');
        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", ['candidate_id' => $slot], $headers)
            ->assertStatus(409);

        $this->assertSame($status, $workflow->fresh()->status);
        $this->assertSame([$slot], $workflow->candidates()->pluck('id')->all(), 'the offered slots are untouched');
        $this->assertDatabaseMissing('schedules', ['student_course_id' => $course->ID, 'type' => 'extra']);
    }

    /** @return array{0: Student, 1: StudentClass, 2: ClassSession, 3: ExceptionWorkflow} */
    /** #6530: a makeup taught by the shared pool's other teacher is booked on that teacher's course, or refused when unclear. */
    #[\PHPUnit\Framework\Attributes\DataProvider('poolMakeups')]
    public function test_a_makeup_with_the_pools_other_teacher_is_booked_on_their_course(bool $clear): void
    {
        [$student, $course, $session, $workflow] = $this->openLeaveCase('共用方案補課學生', '0912000653');
        foreach ([[8301, '國文'], [8302, '物理'], [8303, '化學']] as [$id, $name]) {
            DB::table('Subject')->updateOrInsert(['id' => $id], ['Subject_Name' => $name, 'School_id' => 1, 'Grade_no' => 1]);
        }
        $pool = DB::table('course_packages')->insertGetId(['student_id' => $student->id, 'campus_id' => 1, 'name' => 'Two subjects',
            'total_sessions' => 10, 'remaining_sessions' => 10, 'used_sessions' => 0, 'class_type' => 'one_on_one', 'billing_mode' => 'count', 'enabled' => 1, 'stop' => 0]);
        DB::table('StudentClass')->where('ID', $course->ID)->update(['PackageID' => $pool, 'SubjectID' => 8301, 'ScheduleMode' => 'count']);
        $other = $course->fresh()->replicate()->forceFill(['SubjectID' => 8302, 'TeacherID' => 777]);
        $other->save();
        if (!$clear) {
            $other->replicate()->forceFill(['SubjectID' => 8303])->save();
        }
        $candidate = \App\Models\ExceptionWorkflowCandidate::create(['workflow_id' => $workflow->id, 'rank' => 1, 'candidate_date' => '2026-05-20',
            'start_time' => '10:00', 'end_time' => '12:00', 'teacher_id' => 777, 'status' => 'available', 'reasons' => [], 'expires_at' => '2026-05-20 09:00:00']);

        $res = $this->withHeaders(['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'])
            ->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", ['candidate_id' => $candidate->id]);

        if ($clear) {
            $res->assertOk();
            $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $other->ID, 'SessionDate' => '2026-05-20', 'SubjectID' => 8302]);
            $this->assertDatabaseHas('schedules', ['student_course_id' => $other->ID, 'teacher_id' => 777, 'type' => 'extra']);
        } else {
            $res->assertUnprocessable();
            $this->assertDatabaseMissing('ClassSession', ['id' => $session->id, 'Status' => 'leave']);
        }
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $course->ID, 'SessionDate' => '2026-05-20']);
    }

    public static function poolMakeups(): array
    {
        return ['one course' => [true], 'two courses' => [false]];
    }

    private function openLeaveCase(string $name, string $phone): array
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, $name, $phone);
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}", 'campus_id' => 1, 'student_id' => $student->id,
            'student_class_id' => $course->ID, 'class_session_id' => $session->id, 'type' => 'student_leave', 'status' => 'open',
        ]);

        return [$student, $course, $session, $workflow];
    }

    public function test_waive_rejects_cross_campus_director(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(2, '跨校不補課學生', '0912000013');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 2,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);
        $token = $this->createDirectorToken([1], 'director-waive-blocked@example.com');

        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/waive", [], [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->assertStatus(403);

        $this->assertDatabaseHas('exception_workflows', [
            'id' => $workflow->id,
            'status' => 'open',
        ]);
    }

    /** #3639: candidate occupancy follows ScheduleGuardService, not its own rules. */
    private function candidateStartsWithOtherOccupant(string $status, int $stop = 0, int $otherCampus = 1, int $otherTeacher = 1): array
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '守衛候選學生', '0912003639');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}",
            'campus_id' => 1, 'student_id' => $student->id, 'student_class_id' => $course->ID,
            'class_session_id' => $session->id, 'type' => 'student_leave', 'status' => 'open',
        ]);
        [$other, $otherCourse] = $this->makeStudentCourseSession($otherCampus, '守衛佔用學生', '0912003640');
        $otherCourse->update(['Stop' => $stop, 'TeacherID' => $otherTeacher]);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $otherCourse->ID, 'SessionDate' => '2026-05-07',
            'StartTime' => '09:00:00', 'EndTime' => '11:00:00', 'Status' => $status,
            'Note' => '', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $token = $this->createDirectorToken([1], 'director-guard-occupancy@example.com');
        $res = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07', 'end_date' => '2026-05-07', 'limit' => 4,
        ], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
        $res->assertOk();

        return collect($res->json('data.candidates'))->pluck('start_time')->map(fn ($t) => substr($t, 0, 5))->all();
    }

    public function test_candidates_treat_voided_session_as_free_like_the_guard(): void
    {
        $this->assertContains('09:00', $this->candidateStartsWithOtherOccupant('voided'));
    }

    public function test_candidates_treat_leave_requested_session_as_busy_like_the_guard(): void
    {
        $this->assertNotContains('09:00', $this->candidateStartsWithOtherOccupant('leave_requested'));
    }

    public function test_candidates_ignore_stopped_course_sessions_like_the_guard(): void
    {
        $this->assertContains('09:00', $this->candidateStartsWithOtherOccupant('scheduled', 1));
    }

    public function test_candidates_skip_same_teacher_at_another_branch_and_offer_next_free_slot(): void
    {
        $starts = $this->candidateStartsWithOtherOccupant('scheduled', 0, 2);
        $this->assertNotContains('09:00', $starts);
        $this->assertSame('11:00', $starts[0]);
    }

    public function test_candidates_allow_a_different_teacher_at_another_branch(): void
    {
        $this->assertContains('09:00', $this->candidateStartsWithOtherOccupant('scheduled', 0, 2, 2));
    }

    public function test_candidate_generation_excludes_a_short_one_on_one_overlap(): void
    {
        [$student, $course, $session] = $this->makeStudentCourseSession(1, '短衝突補課學生', '0912004370');
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$session->id}", 'campus_id' => 1,
            'student_id' => $student->id, 'student_class_id' => $course->ID, 'class_session_id' => $session->id,
            'type' => 'student_leave', 'status' => 'open',
        ]);
        [, $otherCourse] = $this->makeStudentCourseSession(1, '短衝突既有學生', '0912004371');
        ClassSession::create([
            'StudentClassID' => $otherCourse->ID, 'SessionDate' => '2026-05-07',
            'StartTime' => '09:10', 'EndTime' => '09:20', 'Status' => 'scheduled',
        ]);
        $token = $this->createDirectorToken([1], 'director-short-overlap@example.com');

        $response = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07', 'end_date' => '2026-05-07', 'limit' => 20,
        ], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])->assertOk();

        $this->assertNotContains('09:00', collect($response->json('data.candidates'))->pluck('start_time')->all());
    }

    /** @dataProvider trialCandidateCapacityCases */
    public function test_trial_makeup_candidates_use_the_full_span_capacity(?string $target, array $occupants, bool $available): void
    {
        [$workflow, , , $token] = $this->trialMakeupFixture($target, $occupants);
        $response = $this->postJson("/api/v1/exception-workflows/{$workflow->id}/generate-candidates", [
            'start_date' => '2026-05-07', 'end_date' => '2026-05-07', 'limit' => 20,
        ], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])->assertOk();
        $starts = collect($response->json('data.candidates'))->pluck('start_time')
            ->map(fn ($time) => substr($time, 0, 5))->all();

        $this->assertSame($available, in_array('09:00', $starts, true));
    }

    public static function trialCandidateCapacityCases(): array
    {
        return [
            'second targeted trial without regulars' => ['one_on_three', [['trial', 'one_on_three', 1]], true],
            'third targeted trial without regulars' => ['one_on_three', [['trial', 'one_on_three', 1], ['trial', 'one_on_three', 2]], true],
            'fourth targeted trial is full' => ['one_on_three', [['trial', 'one_on_three', 1], ['trial', 'one_on_three', 2], ['trial', 'one_on_three', 3]], false],
            'duplicate rows do not take another seat' => ['one_on_three', [['trial', 'one_on_three', 1], ['trial', 'one_on_three', 1], ['trial', 'one_on_three', 2]], true],
            'ordinary second trial stays blocked' => [null, [['trial', null, 1]], false],
            'one on two second trial stays blocked' => ['one_on_two', [['trial', 'one_on_two', 1]], false],
            'first ordinary trial may audit one on one' => [null, [['one_on_one', null, 1]], true],
            'full regular context allows another trial' => [null, [['one_on_three', null, 1], ['trial', null, 2]], true],
            'partial regular context cannot lift the trial limit' => [null, [
                ['one_on_three', null, 1, '09:00', '10:00'],
                ['trial', null, 2, '09:00', '10:00'], ['trial', null, 3, '10:00', '11:00'],
            ], false],
        ];
    }

    /** @dataProvider trialConfirmationCapacityCases */
    public function test_trial_makeup_confirmation_checks_current_capacity(int $existing, int $expectedStatus): void
    {
        $occupants = array_map(fn ($id) => ['trial', 'one_on_three', $id], range(1, $existing));
        [$workflow, $course, $source, $token] = $this->trialMakeupFixture('one_on_three', $occupants);
        // A stored recommendation may predate the current occupancy; confirmation must re-read it.
        $candidate = ExceptionWorkflowCandidate::create([
            'workflow_id' => $workflow->id, 'rank' => 1, 'candidate_date' => '2026-05-07',
            'start_time' => '09:00', 'end_time' => '11:00', 'teacher_id' => 1,
            'status' => 'warning', 'score' => 80, 'reasons' => ['合成候選'],
            'expires_at' => '2026-05-07 08:50:00',
        ]);
        $this->postJson("/api/v1/exception-workflows/{$workflow->id}/confirm-candidate", [
            'candidate_id' => $candidate->id,
        ], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])->assertStatus($expectedStatus);

        $written = $expectedStatus === 200 ? 1 : 0;
        $this->assertSame($written, ClassSession::where('StudentClassID', $course->ID)
            ->whereDate('SessionDate', '2026-05-07')->count());
        $this->assertSame($written, DB::table('schedules')->where('student_course_id', $course->ID)
            ->whereDate('schedule_date', '2026-05-07')->count());
        if ($written === 0) {
            $this->assertSame('scheduled', $source->fresh()->Status);
            $this->assertSame('open', $workflow->fresh()->status);
        }
    }

    public static function trialConfirmationCapacityCases(): array
    {
        return ['second trial' => [1, 200], 'third trial' => [2, 200], 'late fourth trial' => [3, 409]];
    }

    private function trialMakeupFixture(?string $target, array $occupants): array
    {
        [$student, $course, $source] = $this->makeStudentCourseSession(1, '試聽補課合成學生', '0912004380');
        $course->forceFill(['ClassType' => 'trial', 'trial_target_class_type' => $target])->save();
        $others = [];
        foreach ($occupants as $row) {
            [$type, $otherTarget, $identity] = $row;
            if (!isset($others[$identity])) {
                [, $other] = $this->makeStudentCourseSession(1, '佔位合成學生' . $identity, '091200438' . $identity);
                $other->forceFill(['ClassType' => $type, 'trial_target_class_type' => $otherTarget])->save();
                $others[$identity] = $other;
            }
            ClassSession::create([
                'StudentClassID' => $others[$identity]->ID, 'SessionDate' => '2026-05-07',
                'StartTime' => $row[3] ?? '09:00', 'EndTime' => $row[4] ?? '11:00', 'Status' => 'scheduled',
            ]);
        }
        $workflow = app(ExceptionWorkflowService::class)->createOrGet([
            'source_key' => "parent_leave:class_session:{$source->id}", 'campus_id' => 1,
            'student_id' => $student->id, 'student_class_id' => $course->ID, 'class_session_id' => $source->id,
            'type' => 'student_leave', 'status' => 'open',
        ]);

        return [$workflow, $course, $source, $this->createDirectorToken([1])];
    }

    private function makeStudentCourseSession(
        int $campusId,
        string $name,
        string $phone,
        string $scheduleMode = 'count'
    ): array
    {
        $student = Student::create([
            'name' => $name,
            'CampusID' => $campusId,
            'ClassID' => 1,
            'SchoolName' => '測試學校',
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
            'Phone' => $phone,
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 1,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-05-01',
            'EndDate' => '2026-06-30',
            'TotalHours' => 8,
            'Charge' => 8800,
            'Paid' => 1,
            'Rate' => 1100,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => $scheduleMode,
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 8,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
        ]);
        $session = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-05-06',
            'StartTime' => '18:30',
            'EndTime' => '20:30',
            'Status' => 'scheduled',
        ]);

        return [$student, $course, $session];
    }

    private function parentLogin(string $name, string $phone): string
    {
        $res = $this->postJson('/api/v1/parent/login', [
            'Name' => $name,
            'Phone' => $phone,
        ]);
        $res->assertOk();
        return $res->json('token');
    }

    private function createDirectorToken(array $campusIds, string $loginName = 'director-workflow@example.com'): string
    {
        $user = User::create([
            'LoginName' => $loginName,
            'Name' => '主任測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => 912345678,
        ]);
        foreach ($campusIds as $campusId) {
            UserCampus::create([
                'CampusID' => $campusId,
                'UserID' => $user->id,
                'Admin' => 1,
                'Approved' => 1,
            ]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addDay(),
        ]);

        return $token;
    }
}
