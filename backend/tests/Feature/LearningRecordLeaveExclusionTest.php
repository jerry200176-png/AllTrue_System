<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 守護 LearningRecord::scopeExcludeLeaveSessionPendingReview
 * 請假類堂次（leave / leave_adjusted / excused）上的 pending / changes_requested
 * 評量不應出現在待填／待審列表；已核准者仍可查詢。
 *
 * 對應 PRD「請假後不再要求填評量」FR-005。
 * 與前端 SmartCalendar / LearningRecordsPage 的 LEAVE_STATUSES 對齊。
 */
class LearningRecordLeaveExclusionTest extends TestCase
{
    use RefreshDatabase;

    public function test_paused_linked_record_can_be_rolled_back_and_rechecked_by_director(): void
    {
        [$token, $teacher, $student] = $this->bootActors('paused-rollback');
        $course = $this->seedCourse($student, $teacher);
        $session = $this->seedSession($course, 'scheduled');
        $record = $this->seedPendingLr($course, $teacher, $session);
        $record->update(['Status' => 'approved', 'ApprovedAt' => now()]);
        DB::table('StudentClass')->where('ID', $course)->update(['Stop' => 1]);

        $this->withToken($token)->postJson('/api/v1/learning-records/' . $record->id . '/rollback-approval')
            ->assertOk()->assertJsonPath('Status', 'pending');
        $this->withToken($token)->getJson('/api/v1/learning-records?for_conflict_lookup=1&class_session_id=' . $session->id)
            ->assertOk()->assertJsonPath('data.0.id', $record->id)->assertJsonPath('data.0.Status', 'pending');
    }

    public function test_pending_lr_on_leave_session_is_excluded_from_index(): void
    {
        [$token, $teacherId, $studentId] = $this->bootActors('leave-hidden');
        $courseId = $this->seedCourse($studentId, $teacherId);

        $cs = $this->seedSession($courseId, 'leave');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains((int) $record->id, $ids, '請假堂次的待審評量不應出現在列表');
    }

    public function test_pending_lr_on_leave_adjusted_session_is_excluded(): void
    {
        [$token, $teacherId, $studentId] = $this->bootActors('leave-adjusted-hidden');
        $courseId = $this->seedCourse($studentId, $teacherId);

        $cs = $this->seedSession($courseId, 'leave_adjusted');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains((int) $record->id, $ids, 'leave_adjusted 堂次的待審評量不應出現在列表');
    }

    public function test_pending_lr_on_excused_session_is_excluded(): void
    {
        // 守護 FR-005：excused 納入請假類判斷（2026-04-22 修復，Bug #5）。
        [$token, $teacherId, $studentId] = $this->bootActors('excused-hidden');
        $courseId = $this->seedCourse($studentId, $teacherId);

        $cs = $this->seedSession($courseId, 'excused');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains((int) $record->id, $ids, 'excused 堂次的待審評量不應出現在列表（FR-005 回歸守護）');
    }

    public function test_pending_lr_on_leave_requested_session_is_excluded(): void
    {
        // in-app #194 / GitHub #1099：家長請假待審核時 ClassSession.Status='leave_requested'
        // 且「沒有」StudentSingIn 簽到列。出缺勤管理把它當請假不顯示，但待填/待審清單
        // 仍列出 → 兩畫面認定不一致。統一規則：待審請假的 pending 評量不出現在清單。
        [$token, $teacherId, $studentId] = $this->bootActors('leave-requested-hidden');
        $courseId = $this->seedCourse($studentId, $teacherId);

        $cs = $this->seedSession($courseId, 'leave_requested');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains((int) $record->id, $ids, '請假待審核堂次的待審評量不應出現在清單（in-app #194）');
    }

    public function test_approved_lr_on_leave_session_is_still_visible(): void
    {
        [$token, $teacherId, $studentId] = $this->bootActors('leave-approved-visible');
        $courseId = $this->seedCourse($studentId, $teacherId);

        $cs = $this->seedSession($courseId, 'leave');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);
        $record->Status = 'approved';
        $record->ApprovedAt = now();
        $record->save();

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains((int) $record->id, $ids, '已核准評量即使堂次為請假狀態仍應可查');
    }

    public function test_teacher_index_excludes_lr_bound_to_cancelled_session(): void
    {
        $teacherId = $this->createTeacher(1, 'teacher-cancelled-lr@example.com');
        $student = $this->createStudent(1, '學生-取消堂評量');
        $courseId = $this->seedCourse($student->id, $teacherId);
        $cs = $this->seedSession($courseId, 'cancelled');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);

        $teacherToken = $this->createTeacherToken($teacherId);
        $resTeacher = $this->withHeaders([
            'Authorization' => "Bearer {$teacherToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $resTeacher->assertOk();
        $teacherIds = collect($resTeacher->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains((int) $record->id, $teacherIds, '老師不應看到已取消堂次之評量列');

        $directorToken = $this->createDirectorToken([1], 'director-cancelled-lr-visible@example.com');
        $resDirector = $this->withHeaders([
            'Authorization' => "Bearer {$directorToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $resDirector->assertOk();
        $dirIds = collect($resDirector->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains((int) $record->id, $dirIds, '主任仍應可查已取消堂次之評量（行政追蹤）');
    }

    public function test_pending_lr_on_attended_session_remains_visible_regression(): void
    {
        // 回歸：leave → attended 恢復路徑，評量必須仍可顯示／待審。
        [$token, $teacherId, $studentId] = $this->bootActors('attended-still-visible');
        $courseId = $this->seedCourse($studentId, $teacherId);

        $cs = $this->seedSession($courseId, 'attended');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains((int) $record->id, $ids, '已上（attended）堂次的待審評量必須正常顯示（回歸守護）');
    }

    public function test_pending_lr_on_attended_session_remains_visible_after_course_stopped(): void
    {
        [$token, $teacherId, $studentId] = $this->bootActors('attended-stopped-visible');
        $courseId = $this->seedCourse($studentId, $teacherId);
        $cs = $this->seedSession($courseId, 'attended');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);

        StudentClass::where('ID', $courseId)->update(['Stop' => 1]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains((int) $record->id, $ids, '已上課的歷史評量不可因課程後來停用而消失');
    }

    public function test_ensure_past_creates_pending_lr_for_attended_stopped_course(): void
    {
        [$token, $teacherId, $studentId] = $this->bootActors('ensure-attended-stopped');
        $courseId = $this->seedCourse($studentId, $teacherId);
        $cs = $this->seedSession($courseId, 'attended');

        StudentClass::where('ID', $courseId)->update(['Stop' => 1]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/learning-records/ensure-past', ['branch_id' => 1]);

        $res->assertOk()
            ->assertJsonPath('created', 1);

        $this->assertDatabaseHas('LearningRecord', [
            'ClassSessionID' => $cs->id,
            'StudentClassID' => $courseId,
            'Status' => 'pending',
        ]);
    }

    public function test_batch_approve_allows_pending_on_attended_stopped_course(): void
    {
        [$token, $teacherId, $studentId] = $this->bootActors('batch-stopped-attended');
        $courseId = $this->seedCourse($studentId, $teacherId);
        $cs = $this->seedSession($courseId, 'attended');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);

        StudentClass::where('ID', $courseId)->update(['Stop' => 1]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/learning-records/batch-approve', [
            'DirectorID' => 1,
            'branch_id' => 1,
            'ids' => [(int) $record->id],
        ]);

        $res->assertOk()->assertJsonPath('approved', 1);
        $this->assertSame('approved', $record->fresh()->Status);
    }

    public function test_batch_approve_includes_a_completed_lesson_from_a_stopped_course(): void
    {
        [$token, $teacher, $student] = $this->bootActors('batch-stopped-completed');
        $stopped = $this->seedCourse($student, $teacher);
        $active = $this->seedCourse($student, $teacher);
        $historical = $this->seedPendingLr($stopped, $teacher, $this->seedSession($stopped, 'completed'));
        $ordinary = $this->seedPendingLr($active, $teacher, $this->seedSession($active, 'attended'));
        StudentClass::where('ID', $stopped)->update(['Stop' => 1]);

        $this->withToken($token)->postJson('/api/v1/learning-records/batch-approve', [
            'branch_id' => 1, 'ids' => [$historical->id, $ordinary->id],
        ])->assertOk()->assertJsonPath('approved', 2);
        $this->assertSame('approved', $historical->fresh()->Status);
        $this->assertSame('approved', $ordinary->fresh()->Status);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['trial'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['tutoring_attend'])]
    public function test_approving_non_deductible_attendance_preserves_credit_without_a_sign_in(string $status): void
    {
        [$token, $teacher, $student] = $this->bootActors('batch-no-debit');
        $course = $this->seedCourse($student, $teacher);
        $session = $this->seedSession($course, $status);
        $record = $this->seedPendingLr($course, $teacher, $session);
        StudentClass::where('ID', $course)->update(['Stop' => 1]);
        $remaining = StudentClass::whereKey($course)->value('RemainingSessions');

        $this->withToken($token)->postJson('/api/v1/learning-records/batch-approve', ['branch_id' => 1, 'ids' => [$record->id]])
            ->assertOk()->assertJsonPath('approved', 1);
        $this->assertSame('approved', $record->fresh()->Status);
        $this->assertSame($status, $session->fresh()->Status);
        $this->assertSame($remaining, StudentClass::whereKey($course)->value('RemainingSessions'));
        $this->assertDatabaseMissing('StudentSingIn', ['ClassSessionID' => $session->id]);
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $session->id]);
    }

    public function test_ensure_past_ignores_sessions_outside_default_window(): void
    {
        \Illuminate\Support\Facades\Config::set('perfflags.learning_records_default_window_days', 90);

        [$token, $teacherId, $studentId] = $this->bootActors('ensure-window');
        $courseId = $this->seedCourse($studentId, $teacherId);
        $old = ClassSession::create([
            'StudentClassID' => $courseId,
            'SessionDate' => now()->subDays(200)->toDateString(),
            'StartTime' => '16:00',
            'EndTime' => '18:00',
            'Status' => 'attended',
            'Note' => '',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/learning-records/ensure-past', ['branch_id' => 1]);

        $res->assertOk()->assertJsonPath('created', 0);
        $this->assertDatabaseMissing('LearningRecord', [
            'ClassSessionID' => $old->id,
        ]);
    }

    public function test_pending_lr_excluded_when_active_leave_signin_even_if_classsession_not_leave(): void
    {
        // in-app #170：請假其實是用 StudentSingIn.Status='leave' 記的，部分路徑沒同步把
        // ClassSession.Status 改成 leave（殘留非 leave）。此時 pending 評量仍不該出現在待審清單。
        // 用 attended 堂次（平常可見）+ 一筆未作廢、已封閉區間的 leave 簽到，
        // 隔離驗證「依簽到排除」這條新條件。
        [$token, $teacherId, $studentId] = $this->bootActors('leave-signin-desync');
        $courseId = $this->seedCourse($studentId, $teacherId);

        $cs = $this->seedSession($courseId, 'attended');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);
        $this->seedSignIn($courseId, $studentId, $cs, 'leave');

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains((int) $record->id, $ids, '有未作廢請假簽到的待審評量不應出現（即使 ClassSession 非 leave）— #170');
    }

    public function test_pending_lr_visible_when_signin_is_present_regression(): void
    {
        // 回歸守護：到班(present)簽到不可被新的「依簽到排除」條件誤殺。
        [$token, $teacherId, $studentId] = $this->bootActors('present-signin-visible');
        $courseId = $this->seedCourse($studentId, $teacherId);

        $cs = $this->seedSession($courseId, 'attended');
        $record = $this->seedPendingLr($courseId, $teacherId, $cs);
        $this->seedSignIn($courseId, $studentId, $cs, 'present');

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains((int) $record->id, $ids, '到班(present)簽到的待審評量必須仍可顯示（回歸守護）');
    }

    // ── helpers ──

    private function seedSignIn(int $courseId, int $studentId, ClassSession $cs, string $status): void
    {
        \App\Models\StudentSignIn::create([
            'StudentClassID'  => $courseId,
            'StudentID'       => $studentId,
            'TeacherID'       => 1,
            'SubjectID'       => 1,
            'GradeID'         => 1,
            'Memo'            => 'leave-desync-test',
            'SignInDT'        => $cs->SessionDate . ' ' . $cs->StartTime,
            'SignOutDT'       => $status === 'leave'
                ? $cs->SessionDate . ' ' . $cs->EndTime
                : null,
            'MDT'             => now(),
            'ClassSessionID'  => $cs->id,
            'Status'          => $status,
            'CampusID'        => 1,
            'PersonType'      => 'student',
            'SessionDeducted' => false,
        ]);
    }

    /**
     * @return array{0:string,1:int,2:int} [directorToken, teacherId, studentId]
     */
    private function bootActors(string $slug): array
    {
        $directorToken = $this->createDirectorToken([1], "director-{$slug}@example.com");
        $teacherId = $this->createTeacher(1, "teacher-{$slug}@example.com");
        $student = $this->createStudent(1, "測試學生-{$slug}");
        return [$directorToken, $teacherId, (int) $student->id];
    }

    private function seedCourse(int $studentId, int $teacherId): int
    {
        $course = StudentClass::create([
            'StudentID' => $studentId,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => $teacherId,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'EndDate' => null,
            'TotalHours' => 40,
            'Memo' => '請假排除評量測試',
            'Charge' => null,
            'Pay' => null,
            'PayDate' => null,
            'Paid' => 0,
            'Disconunt' => null,
            'Rate' => 500,
            'LearnTimeID' => null,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'RemainingSessions' => 8,
            'UsedSessions' => 0,
            'SessionDuration' => 120,
            'ClassType' => 'one_on_one',
        ]);
        $this->assertTrue((int) $course->ID > 0);
        return (int) $course->ID;
    }

    private function seedSession(int $courseId, string $status): ClassSession
    {
        return $this->lessonFromBeforeHeldGuard([
            'StudentClassID' => $courseId,
            'SessionDate' => now()->subDay()->toDateString(),
            'StartTime' => '16:00',
            'EndTime' => '18:00',
            'Status' => $status,
            'Note' => '',
        ]);
    }

    private function seedPendingLr(int $courseId, int $teacherId, ClassSession $cs): LearningRecord
    {
        return LearningRecord::create([
            'StudentClassID' => $courseId,
            'ClassSessionID' => $cs->id,
            'TeacherID' => $teacherId,
            'Content' => '待審評量',
            'Status' => 'pending',
            'SessionDate' => $cs->SessionDate,
            'StartTime' => $cs->StartTime,
            'EndTime' => $cs->EndTime,
        ]);
    }

    /**
     * @param  array<int>  $campusIds
     */
    private function createDirectorToken(array $campusIds, string $loginName): string
    {
        $user = User::create([
            'LoginName' => $loginName,
            'Name' => '主任測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0912345678',
            'MustChangePassword' => false,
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

    private function createTeacher(int $campusId, string $loginName): int
    {
        $teacher = User::create([
            'LoginName' => $loginName,
            'Name' => '老師測試',
            'PSW' => 'secret',
            'type' => 'T',
            'phone' => '0922000000',
            'MustChangePassword' => false,
        ]);
        UserCampus::create([
            'CampusID' => $campusId,
            'UserID' => $teacher->id,
            'Admin' => 0,
            'Approved' => 1,
        ]);
        return (int) $teacher->id;
    }

    private function createTeacherToken(int $teacherUserId): string
    {
        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $teacherUserId,
            'token' => $token,
            'expires_at' => now()->addDay(),
        ]);

        return $token;
    }

    private function createStudent(int $campusId, string $name): Student
    {
        return Student::create([
            'name' => $name,
            'CampusID' => $campusId,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
    }
}
