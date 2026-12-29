<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Notification;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 代課流程 UX 優化 PRD 9c058f19 — Feature 測試套件
 *
 * 涵蓋（FR-001~FR-012）：
 *  1. 單堂代課成功 + 建立家長通知（FR-001/FR-002/FR-010）
 *  2. 同分校時段衝突 → 409（回歸保護）
 *  3. 跨分校（物理不可分身）衝堂 → 422 + conflicts[]（FR-004a）
 *  4. Undo 單堂代課：回復 schedules / LearningRecord + voided 通知（FR-005/FR-011）
 *  5. 老師請假 Preview：回傳區間內受影響堂次（FR-006）
 *  6. 老師請假批次代課：全成功 summary（FR-007~FR-009）
 *  7. 批次含有衝堂堂次（atomic=true） → 422 整批回滾（FR-009）
 *  8. GET /teachers/{id}/availability → 跨分校 busy_slots 僅含 time+campus（第 9 節 Info Disclosure）
 *  9. GET /substitutes/recent?branch_id= → 分校隔離（FR-012 / US-05）
 */
class SubstituteUxV2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-04-18 08:00:00', 'Asia/Taipei'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ───────────────────────────────────────────────────────────
    // 1. 單堂代課成功 + 家長 Notification 於同一交易建立
    // ───────────────────────────────────────────────────────────
    public function test_single_substitute_creates_parent_notification(): void
    {
        [$dirToken, $oldId, $subId, $session, $campusId] = $this->seedScenarioSingleCampus();

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'reason' => '正班老師請假',
        ]);

        $res->assertOk()
            ->assertJsonStructure(['notification_id', 'undo_deadline_ms', 'cross_campus', 'substitute_teacher_id'])
            ->assertJsonFragment(['substitute_teacher_id' => $subId, 'cross_campus' => false]);

        $this->assertDatabaseHas('Notifications', [
            'Type' => 'substitute',
            'SourceType' => 'ClassSession',
            'SourceID' => (string) $session->id,
            'CampusID' => $campusId,
        ]);

        $notif = Notification::where('SourceType', 'ClassSession')->where('SourceID', $session->id)->first();
        $this->assertNotNull($notif);
        $this->assertNull($notif->ResolvedAt);
        $this->assertEquals($oldId, (int) ($notif->Payload['old_teacher_id'] ?? 0));
        $this->assertEquals($subId, (int) ($notif->Payload['new_teacher_id'] ?? 0));
        $this->assertEquals('正班老師請假', (string) ($notif->Payload['reason'] ?? ''));
    }

    public function test_same_day_multiple_sessions_keep_independent_substitutes(): void
    {
        [$dirToken, , $subId, $firstSession] = $this->seedScenarioSingleCampus();
        $courseId = (int) $firstSession->StudentClassID;

        $secondSession = ClassSession::create([
            'StudentClassID' => $courseId,
            'SessionDate' => '2026-04-19',
            'StartTime' => '16:00',
            'EndTime' => '18:00',
            'Status' => 'scheduled',
        ]);
        LearningRecord::create([
            'StudentClassID' => $courseId,
            'ClassSessionID' => $secondSession->id,
            'TeacherID' => StudentClass::find($courseId)->TeacherID,
            'Status' => 'pending',
            'Content' => '',
            'SessionDate' => '2026-04-19',
            'StartTime' => '16:00',
            'EndTime' => '18:00',
        ]);

        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$firstSession->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'reason' => '第一堂代課',
        ])->assertOk();

        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$secondSession->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'reason' => '第二堂代課',
        ])->assertOk();

        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $courseId,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $subId,
            'start_time' => '13:00',
            'end_time' => '15:00',
        ]);
        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $courseId,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $subId,
            'start_time' => '16:00',
            'end_time' => '18:00',
        ]);

        $this->assertSame(
            2,
            Schedule::where('student_course_id', $courseId)
                ->whereDate('schedule_date', '2026-04-19')
                ->where('status', 'scheduled')
                ->where('teacher_id', $subId)
                ->whereNotNull('original_schedule_id')
                ->count()
        );
    }

    // ───────────────────────────────────────────────────────────
    // 2. 跨分校（物理不可分身）衝堂 → 422 + conflicts[]
    // ───────────────────────────────────────────────────────────
    public function test_cross_campus_conflict_blocks_substitute(): void
    {
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();

        // 讓 $subId 在「另一分校」同時段已有一堂正班課 → detectCrossCampusConflict 應阻擋
        $otherCampusId = 2;
        UserCampus::create(['CampusID' => $otherCampusId, 'UserID' => $subId, 'Admin' => 0, 'Approved' => 1]);
        $otherStudent = Student::create([
            'name' => '他校學生', 'CampusID' => $otherCampusId, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $otherSc = StudentClass::create([
            'StudentID' => $otherStudent->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $subId, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 16,
            'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 6, 'UsedSessions' => 2,
            'Charge' => 1600, 'Pay' => 12800, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
        ClassSession::create([
            'StudentClassID' => $otherSc->ID, 'SessionDate' => '2026-04-19',
            'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'scheduled',
        ]);

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
        ]);

        $res->assertStatus(422)
            ->assertJsonFragment(['cross_campus' => true])
            ->assertJsonStructure(['conflicts' => [['start_time', 'end_time', 'campus_id']]]);

        // 未發送任何 Notification
        $this->assertDatabaseMissing('Notifications', [
            'Type' => 'substitute',
            'SourceType' => 'ClassSession',
            'SourceID' => (string) $session->id,
        ]);
    }

    // ───────────────────────────────────────────────────────────
    // 3. Undo：回復 schedules / LearningRecord + voided 通知
    // ───────────────────────────────────────────────────────────
    public function test_undo_is_bound_to_the_substitution_that_offered_the_action(): void
    {
        [$token, , $teacher, $session] = $this->seedScenarioSingleCampus();
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $apply = fn () => $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $teacher])->assertOk()->json();
        $undo = fn ($revision) => $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $revision]);
        $first = $apply();
        $undo($first['substitution_revision'])->assertOk();
        $this->travel(120)->seconds();
        $next = $apply();
        $this->assertSame($first['notification_id'], $next['notification_id']);
        $undo($first['substitution_revision'])->assertStatus(409)->assertJsonPath('code', 'substitution_changed');
        $this->assertNotSame($first['substitution_revision'], $next['substitution_revision']);
        $undo(null)->assertStatus(422);
        $this->assertDatabaseHas('schedules', ['student_course_id' => $session->StudentClassID,
            'status' => 'scheduled', 'teacher_id' => $teacher]);
        $row = Notification::findOrFail($next['notification_id']);
        $this->assertArrayNotHasKey('voided', $row->Payload);
        $undo($next['substitution_revision'])->assertOk()
            ->assertJsonPath('substitution_revision', $next['substitution_revision'])
            ->assertJsonPath('voided_notification_id', $next['notification_id']);
        $undo($next['substitution_revision'])->assertStatus(409);
    }

    public function test_undo_rechecks_a_revision_that_changed_after_the_first_read(): void
    {
        [$token, , $teacher, $session] = $this->seedScenarioSingleCampus();
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $applied = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $teacher])->assertOk()->json();
        $replaced = false;
        $replacement = (string) \Illuminate\Support\Str::uuid();
        Notification::retrieved(function (Notification $row) use (&$replaced, $replacement, $applied): void {
            if ($replaced || (int) $row->id !== $applied['notification_id']) return;
            $replaced = true;
            DB::table($row->getTable())->where('id', $row->id)->update([
                'Payload' => json_encode(array_replace($row->Payload, ['substitution_revision' => $replacement]), JSON_THROW_ON_ERROR),
            ]);
        });

        $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $applied['substitution_revision']])
            ->assertConflict()->assertJsonPath('code', 'substitution_changed');
        $this->assertTrue($replaced);
        $current = Notification::findOrFail($applied['notification_id']);
        $this->assertSame($replacement, $current->Payload['substitution_revision']);
        $this->assertNull($current->ResolvedAt);
        $this->assertDatabaseHas('schedules', ['student_course_id' => $session->StudentClassID,
            'status' => 'scheduled', 'teacher_id' => $teacher]);
    }

    public function test_an_exact_revision_still_expires(): void
    {
        [$token, , $teacher, $session] = $this->seedScenarioSingleCampus();
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $applied = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $teacher])->assertOk()->json();
        $this->travel(66)->seconds();
        $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $applied['substitution_revision']])
            ->assertStatus(410);
    }

    public function test_undo_restores_state_and_voids_notification(): void
    {
        [$dirToken, $oldId, $subId, $session] = $this->seedScenarioSingleCampus();

        // 先做一次代課
        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'reason' => '測試 Undo',
        ])->assertOk();

        // schedules 應存在 rescheduled + scheduled pair
        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'rescheduled',
        ]);
        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $subId,
        ]);

        // Undo
        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute/undo", []);
        $res->assertOk()
            ->assertJsonFragment([
                'class_session_id' => $session->id,
                'restored_teacher_id' => $oldId,
            ])
            ->assertJsonStructure(['voided_notification_id']);

        // schedules 已被清掉
        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'rescheduled',
        ]);
        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $subId,
        ]);

        // LearningRecord 回復到正班
        $lr = LearningRecord::where('ClassSessionID', $session->id)->first();
        $this->assertNotNull($lr);
        $this->assertEquals($oldId, (int) $lr->TeacherID);

        // 通知 voided
        $notif = Notification::where('SourceType', 'ClassSession')->where('SourceID', $session->id)->first();
        $this->assertNotNull($notif);
        $this->assertNotNull($notif->ResolvedAt);
        $this->assertTrue((bool) ($notif->Payload['voided'] ?? false));
    }

    public function test_restore_original_teacher_clears_stale_substitute_after_contract_teacher_changed(): void
    {
        [$dirToken, $oldTeacherId, $subId, $session, $campusId] = $this->seedScenarioSingleCampus();

        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'reason' => '測試切換正班老師',
        ])->assertOk();

        $newContractTeacher = User::create([
            'LoginName' => 'new-contract-uxv2@example.com',
            'Name' => 'Coco老師',
            'PSW' => 'x',
            'type' => 'T',
            'phone' => '0900000109',
            'MustChangePassword' => false,
        ]);
        UserCampus::create([
            'CampusID' => $campusId,
            'UserID' => $newContractTeacher->id,
            'Admin' => 0,
            'Approved' => 1,
        ]);

        StudentClass::where('ID', $session->StudentClassID)->update([
            'TeacherID' => $newContractTeacher->id,
        ]);

        // Simulate historical stale rows: substitute still points to old contract teacher.
        Schedule::where('student_course_id', $session->StudentClassID)
            ->whereDate('schedule_date', '2026-04-19')
            ->where('status', 'scheduled')
            ->whereNotNull('original_schedule_id')
            ->update(['teacher_id' => $oldTeacherId]);

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => (int) $newContractTeacher->id,
            'reason' => '回正班老師',
        ]);

        $res->assertOk()
            ->assertJsonFragment([
                'restored_teacher_id' => (int) $newContractTeacher->id,
                'substitute_cleared' => true,
            ]);

        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $oldTeacherId,
        ]);
        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'rescheduled',
        ]);
    }

    // ───────────────────────────────────────────────────────────
    // 4. 老師請假 Preview
    // ───────────────────────────────────────────────────────────
    public function test_teacher_leave_preview_returns_affected_sessions(): void
    {
        [$dirToken, $oldId, , $session, $campusId] = $this->seedScenarioSingleCampus();
        // 另外多建一堂同老師的課
        $sc = StudentClass::find($session->StudentClassID);
        ClassSession::create([
            'StudentClassID' => $sc->ID, 'SessionDate' => '2026-04-20',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);

        $res = $this->withAuth($dirToken)->postJson('/api/v1/teacher-leaves/preview', [
            'teacher_id' => $oldId,
            'date_start' => '2026-04-19',
            'date_end' => '2026-04-25',
        ]);

        $res->assertOk()
            ->assertJsonStructure(['sessions' => [['class_session_id', 'student_name', 'campus_id', 'session_date', 'start_time', 'end_time']], 'total', 'truncated']);
        $sessions = $res->json('sessions');
        $this->assertGreaterThanOrEqual(2, count($sessions));
        foreach ($sessions as $s) {
            $this->assertEquals($campusId, (int) $s['campus_id']);
        }
    }

    // ───────────────────────────────────────────────────────────
    // 5. 批次代課：全部成功 summary
    // ───────────────────────────────────────────────────────────
    public function test_batch_substitute_success_summary(): void
    {
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();
        // 再開一堂正班課（同正班老師），要一起被代課
        $sc = StudentClass::find($session->StudentClassID);
        $session2 = ClassSession::create([
            'StudentClassID' => $sc->ID, 'SessionDate' => '2026-04-20',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
        ]);
        LearningRecord::create([
            'StudentClassID' => $sc->ID, 'ClassSessionID' => $session2->id,
            'TeacherID' => $sc->TeacherID, 'Status' => 'pending', 'Content' => '',
            'SessionDate' => '2026-04-20', 'StartTime' => '16:00', 'EndTime' => '18:00',
        ]);

        $res = $this->withAuth($dirToken)->postJson('/api/v1/teacher-leaves/batch-substitute', [
            'assignments' => [
                ['class_session_id' => $session->id, 'substitute_teacher_id' => $subId, 'reason' => '請假 Day1'],
                ['class_session_id' => $session2->id, 'substitute_teacher_id' => $subId, 'reason' => '請假 Day2'],
            ],
            'atomic' => true,
        ]);

        $res->assertOk()
            ->assertJsonStructure(['summary' => ['total', 'success', 'fail', 'cross_campus'], 'results'])
            ->assertJsonFragment(['total' => 2, 'success' => 2, 'fail' => 0]);

        $this->assertEquals(2, Notification::where('Type', 'substitute')->count());
    }

    // ───────────────────────────────────────────────────────────
    // 6. 批次代課：內含衝堂 → atomic 整批回滾（422）
    // ───────────────────────────────────────────────────────────
    public function test_batch_substitute_rolls_back_on_cross_campus_conflict(): void
    {
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();

        // 在另一分校同時段替 $subId 建立一堂衝堂課
        $otherCampusId = 2;
        UserCampus::create(['CampusID' => $otherCampusId, 'UserID' => $subId, 'Admin' => 0, 'Approved' => 1]);
        $st = Student::create([
            'name' => '他校學生B', 'CampusID' => $otherCampusId, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $sc = StudentClass::create([
            'StudentID' => $st->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $subId, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 16,
            'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 6, 'UsedSessions' => 2,
            'Charge' => 1600, 'Pay' => 12800, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
        ClassSession::create([
            'StudentClassID' => $sc->ID, 'SessionDate' => '2026-04-19',
            'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'scheduled',
        ]);

        $res = $this->withAuth($dirToken)->postJson('/api/v1/teacher-leaves/batch-substitute', [
            'assignments' => [
                ['class_session_id' => $session->id, 'substitute_teacher_id' => $subId],
            ],
            'atomic' => true,
        ]);

        $res->assertStatus(422)
            ->assertJsonStructure(['results' => [['index', 'ok', 'error']]]);

        // 整批回滾：無任何新通知/新 schedules
        $this->assertDatabaseMissing('Notifications', [
            'Type' => 'substitute',
            'SourceType' => 'ClassSession',
            'SourceID' => (string) $session->id,
        ]);
        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $session->StudentClassID,
            'status' => 'rescheduled',
            'schedule_date' => '2026-04-19',
        ]);
    }

    // ───────────────────────────────────────────────────────────
    // 7. GET /teachers/{id}/availability 跨分校聚合
    // ───────────────────────────────────────────────────────────
    public function test_availability_returns_cross_campus_busy_slots(): void
    {
        [$dirToken, , $subId] = $this->seedScenarioSingleCampus();

        // 於另一分校再建一堂正班課
        $otherCampusId = 2;
        UserCampus::create(['CampusID' => $otherCampusId, 'UserID' => $subId, 'Admin' => 0, 'Approved' => 1]);
        $st = Student::create([
            'name' => '他校A', 'CampusID' => $otherCampusId, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $sc = StudentClass::create([
            'StudentID' => $st->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $subId, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 16,
            'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 6, 'UsedSessions' => 2,
            'Charge' => 1600, 'Pay' => 12800, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
        ClassSession::create([
            'StudentClassID' => $sc->ID, 'SessionDate' => '2026-04-19',
            'StartTime' => '09:00', 'EndTime' => '10:30', 'Status' => 'scheduled',
        ]);

        // Director 需同時綁定另一分校才能查詢該老師跨分校 availability
        $dirUser = AuthToken::where('token', $dirToken)->first()->user_id;
        UserCampus::firstOrCreate(
            ['CampusID' => $otherCampusId, 'UserID' => $dirUser],
            ['Admin' => 1, 'Approved' => 1]
        );

        $res = $this->withAuth($dirToken)->getJson("/api/v1/teachers/{$subId}/availability?date=2026-04-19");

        $res->assertOk()
            ->assertJsonStructure(['teacher_id', 'date', 'busy_slots' => [['start_time', 'end_time', 'campus_id']]]);

        $slots = $res->json('busy_slots');
        $this->assertGreaterThanOrEqual(1, count($slots));
        foreach ($slots as $slot) {
            // FR-005: 必須包含 start_time / end_time / campus_id / class_type / remaining_capacity
            $this->assertArrayHasKey('start_time', $slot);
            $this->assertArrayHasKey('end_time', $slot);
            $this->assertArrayHasKey('campus_id', $slot);
            $this->assertArrayHasKey('class_type', $slot);
            $this->assertArrayHasKey('remaining_capacity', $slot);
            // STRIDE：不得夾帶學生姓名、學生 ID、課程 ID 等 PII
            $this->assertArrayNotHasKey('student_name', $slot);
            $this->assertArrayNotHasKey('student_id', $slot);
            $this->assertArrayNotHasKey('course_id', $slot);
            $this->assertArrayNotHasKey('class_session_id', $slot);
            $this->assertIsInt($slot['remaining_capacity']);
        }
    }

    // ───────────────────────────────────────────────────────────
    // 8a. 合約老師的課已有代課 → availability 不應標為忙碌（Issue #275 false positive）
    // ───────────────────────────────────────────────────────────

    /**
     * 若老師 B 是他校（Campus 2）某課的合約老師，但該堂已指派代課老師 C，
     * 則查 B 的 availability 時，那個時段不應出現在 busy_slots（B 實際不用去）。
     * 且嘗試指派 B 為本校（Campus 1）同時段代課時，不應被跨分校衝堂阻擋。
     */
    public function test_availability_excludes_sessions_where_substitute_is_already_assigned(): void
    {
        [$dirToken, , $subId, $session, $campusId] = $this->seedScenarioSingleCampus();
        // $session: Campus 1, 2026-04-19 13:00~15:00, contract teacher = regular, sub candidate = $subId

        // 在 Campus 2 建立一堂「合約老師 = $subId」的課，同日同時段
        $otherCampusId = 2;
        UserCampus::firstOrCreate(
            ['CampusID' => $otherCampusId, 'UserID' => $subId],
            ['Admin' => 0, 'Approved' => 1]
        );
        $otherStudent = Student::create([
            'name' => '他校學生B', 'CampusID' => $otherCampusId, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $otherSc = StudentClass::create([
            'StudentID' => $otherStudent->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $subId, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 16,
            'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 6, 'UsedSessions' => 2,
            'Charge' => 1600, 'Pay' => 12800, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
        $otherSession = ClassSession::create([
            'StudentClassID' => $otherSc->ID, 'SessionDate' => '2026-04-19',
            'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'scheduled',
        ]);

        // 幫 $otherSession 建立代課安排（另一位老師 C 代課）
        $teacherC = User::create([
            'LoginName' => 'teacher-c@example.com', 'Name' => '代課老師C', 'PSW' => 'x',
            'type' => 'B', 'phone' => '0988888888', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $otherCampusId, 'UserID' => $teacherC->id, 'Admin' => 0, 'Approved' => 1]);

        // schedules: rescheduled（原老師 = $subId 的槽位被標記為已調動）
        $rescheduled = Schedule::create([
            'student_id' => $otherStudent->id,
            'teacher_id' => $subId,
            'subject' => '數學',
            'day_of_week' => 7,
            'start_time' => '13:00',
            'end_time' => '15:00',
            'duration_hours' => 2,
            'class_type' => 'one_on_one',
            'status' => 'rescheduled',
            'type' => 'normal',
            'deduction' => 0,
            'branch_id' => $otherCampusId,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $otherSc->ID,
        ]);
        // schedules: scheduled（老師 C 代課）
        Schedule::create([
            'student_id' => $otherStudent->id,
            'teacher_id' => $teacherC->id,
            'subject' => '數學',
            'day_of_week' => 7,
            'start_time' => '13:00',
            'end_time' => '15:00',
            'duration_hours' => 2,
            'class_type' => 'one_on_one',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => $otherCampusId,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $otherSc->ID,
            'original_schedule_id' => $rescheduled->id,
        ]);

        // Director 也需綁定 Campus 2 才能查詢跨分校 availability
        $dirUserId = AuthToken::where('token', $dirToken)->first()->user_id;
        UserCampus::firstOrCreate(
            ['CampusID' => $otherCampusId, 'UserID' => $dirUserId],
            ['Admin' => 1, 'Approved' => 1]
        );

        // availability 查詢：$subId 在 2026-04-19 的忙碌時段
        // Bug 修前：13:00~15:00 會出現（Campus 2 的合約課誤標為忙碌）
        // Bug 修後：13:00~15:00 不應出現（已有代課老師 C 代替）
        $avail = $this->withAuth($dirToken)->getJson("/api/v1/teachers/{$subId}/availability?date=2026-04-19");
        $avail->assertOk();
        $slots = $avail->json('busy_slots');
        $conflictingSlots = array_filter($slots, function ($s) {
            return $s['start_time'] <= '13:00' && $s['end_time'] >= '15:00';
        });
        $this->assertEmpty($conflictingSlots, '合約老師的課已有代課指派，availability 不應標為忙碌');

        // 指派 $subId 為 Campus 1 同時段代課 → 不應被跨分校衝堂阻擋
        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
        ]);
        $res->assertOk();
    }

    // ───────────────────────────────────────────────────────────
    // 8. GET /substitutes/recent 分校隔離
    // ───────────────────────────────────────────────────────────
    public function test_recent_substitutes_are_scoped_to_managed_campus(): void
    {
        [$dirToken, , $subId, $session, $campusId] = $this->seedScenarioSingleCampus();

        // 建立一次代課以產生近 7 天通知
        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
        ])->assertOk();

        // 另一分校的主任不應看到這筆
        $otherCampusId = 99;
        $otherDir = User::create([
            'LoginName' => 'dir-other@example.com', 'Name' => '他校主任', 'PSW' => 'x',
            'type' => 'A', 'phone' => '0911111111', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $otherCampusId, 'UserID' => $otherDir->id, 'Admin' => 1, 'Approved' => 1]);
        $otherToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $otherDir->id, 'token' => $otherToken, 'expires_at' => now()->addDay()]);

        $res = $this->withAuth($otherToken)->getJson('/api/v1/substitutes/recent');
        $res->assertOk();
        $this->assertEquals(0, $res->json('total'));

        // 原分校主任應看得到
        $res2 = $this->withAuth($dirToken)->getJson('/api/v1/substitutes/recent');
        $res2->assertOk();
        $this->assertGreaterThanOrEqual(1, $res2->json('total'));
        $items = $res2->json('items');
        $this->assertEquals($campusId, (int) $items[0]['campus_id']);
        $this->assertArrayHasKey('cross_campus', $items[0]);
    }

    // ───────────────────────────────────────────────────────────
    // 9. GET /system/settings/substitute-undo — 預設 5 秒，所有授權角色可讀
    // ───────────────────────────────────────────────────────────
    public function test_undo_setting_get_returns_defaults(): void
    {
        [$dirToken] = $this->seedScenarioSingleCampus();

        $res = $this->withAuth($dirToken)->getJson('/api/v1/system/settings/substitute-undo');
        $res->assertOk()
            ->assertJsonFragment([
                'undo_window_seconds' => 5,
                'default' => 5,
                'allowed_values' => [5, 10, 20, 30],
            ])
            ->assertJsonPath('server_window_seconds', 65);
    }

    // ───────────────────────────────────────────────────────────
    // 10. PUT — 僅 super_admin 可寫 & value 必須為允許清單
    // ───────────────────────────────────────────────────────────
    public function test_undo_setting_put_super_admin_only(): void
    {
        [$dirToken] = $this->seedScenarioSingleCampus();

        // director → 403
        $this->withAuth($dirToken)->putJson('/api/v1/system/settings/substitute-undo', [
            'undo_window_seconds' => 10,
        ])->assertStatus(403);

        // super_admin → 200
        $super = User::create([
            'LoginName' => 'root@example.com', 'Name' => 'root', 'PSW' => 'x',
            'type' => 'S', 'phone' => '0900000999', 'MustChangePassword' => false,
        ]);
        $superToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $super->id, 'token' => $superToken, 'expires_at' => now()->addDay()]);

        $this->withAuth($superToken)->putJson('/api/v1/system/settings/substitute-undo', [
            'undo_window_seconds' => 30,
        ])->assertOk()
          ->assertJsonFragment(['undo_window_seconds' => 30, 'server_window_seconds' => 90]);

        $this->assertEquals('30', SystemSetting::get('substitute.undo_window_seconds'));

        // 非允許值 → 422
        $this->withAuth($superToken)->putJson('/api/v1/system/settings/substitute-undo', [
            'undo_window_seconds' => 7,
        ])->assertStatus(422);
    }

    // ───────────────────────────────────────────────────────────
    // 11. substitute 回應 undo_window_seconds 隨設定即時變動；
    //     Undo 逾越伺服器窗（value+60s）後回 410。
    // ───────────────────────────────────────────────────────────
    public function test_substitute_response_reflects_undo_setting_and_expiry(): void
    {
        SystemSetting::set('substitute.undo_window_seconds', '10');
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
        ]);
        $res->assertOk()->assertJsonFragment(['undo_window_seconds' => 10]);

        // 將該通知的建立時間往前推 71 秒 → 超過 10 + 60 的 server window
        $notif = \App\Models\Notification::where('SourceType', 'ClassSession')
            ->where('SourceID', $session->id)->first();
        $this->assertNotNull($notif);
        $notif->created_at = now()->subSeconds(71);
        $notif->save();

        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute/undo")
            ->assertStatus(410)
            ->assertJsonFragment(['server_window_seconds' => 70]);
    }

    /** #977: the existing 65-second window compares complete seconds. */
    public function test_undo_window_preserves_fractional_second_boundary(): void
    {
        $start = Carbon::parse('2026-04-19 10:00:00');
        Carbon::setTestNow($start);
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();
        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", ['substitute_teacher_id' => $subId])->assertOk();
        Carbon::setTestNow($start->copy()->addSeconds(65)->addMilliseconds(500));
        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute/undo")->assertOk();
        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", ['substitute_teacher_id' => $subId])->assertOk();
        $notification = \App\Models\Notification::where('SourceType', 'ClassSession')->where('SourceID', $session->id)->latest('id')->firstOrFail();
        $notification->created_at = $start;
        $notification->save();
        Carbon::setTestNow($start->copy()->addSeconds(66));
        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute/undo")->assertStatus(410);
    }

    // ──────────── helpers ────────────

    private function withAuth(string $token)
    {
        return $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ]);
    }

    /**
     * 回傳：[$dirToken, $regularTeacherId, $subTeacherId, ClassSession, $campusId]
     * - 正班/代課老師皆綁在 campus 1
     * - 代課 session 於 2026-04-19 13:00-15:00
     */
    private function seedScenarioSingleCampus(): array
    {
        $campusId = 1;

        $director = User::create([
            'LoginName' => 'dir-uxv2@example.com', 'Name' => '主任UXv2', 'PSW' => 'x',
            'type' => 'A', 'phone' => '0900000101', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $dirToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $dirToken, 'expires_at' => now()->addDay()]);

        $regular = User::create([
            'LoginName' => 'regular-uxv2@example.com', 'Name' => '正班UXv2', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000102', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $regular->id, 'Admin' => 0, 'Approved' => 1]);

        $sub = User::create([
            'LoginName' => 'sub-uxv2@example.com', 'Name' => '代課UXv2', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000103', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $sub->id, 'Admin' => 0, 'Approved' => 1]);

        $student = Student::create([
            'name' => 'UXv2 測試生', 'CampusID' => $campusId, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $sc = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $regular->id, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 16,
            'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 6, 'UsedSessions' => 2,
            'Charge' => 1600, 'Pay' => 12800, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
        $session = ClassSession::create([
            'StudentClassID' => $sc->ID, 'SessionDate' => '2026-04-19',
            'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'scheduled',
        ]);
        LearningRecord::create([
            'StudentClassID' => $sc->ID, 'ClassSessionID' => $session->id,
            'TeacherID' => $regular->id, 'Status' => 'pending', 'Content' => '',
            'SessionDate' => '2026-04-19', 'StartTime' => '13:00', 'EndTime' => '15:00',
        ]);

        return [$dirToken, (int) $regular->id, (int) $sub->id, $session, $campusId];
    }
}
