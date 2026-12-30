<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Notification;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 代課 + 換時間合併操作 PRD f0cce4d5 — Feature 測試套件
 *
 * 涵蓋（FR-001~FR-009）：
 *  1. 合併代課+換時（成功）：ClassSession 時間 / LR / schedules / 通知一致更新
 *  2. 合併代課+換時（跨分校衝堂被擋 422）：新時段為準
 *  3. 合併代課+換時（同分校衝堂被擋 409）：新時段為準
 *  4. Undo 還原時間 + 老師 + 通知作廢
 *  5. 純代課回歸（無 new_date 時原路徑不變）
 *  6. 半填欄位（僅 new_date 或僅 new_start_time）→ 422
 *  7. 新日期為過去日期 → 422
 *  8. 近期代課記錄含 operation_type 欄位
 */
class SubstituteWithRescheduleTest extends TestCase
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
    // 1. 合併代課 + 換時（成功）
    // ───────────────────────────────────────────────────────────
    public function test_combined_substitute_with_reschedule_success(): void
    {
        [$dirToken, $oldId, $subId, $session, $campusId] = $this->seedScenarioSingleCampus();

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'reason' => '正班老師請假 + 教室檔期',
            'new_date' => '2026-04-20',
            'new_start_time' => '14:00',
            'new_end_time' => '16:00',
        ]);

        $res->assertOk()
            ->assertJsonFragment([
                'operation_type' => 'substitute_with_reschedule',
                'rescheduled' => true,
                'session_date' => '2026-04-20',
                'start_time' => '14:00',
                'end_time' => '16:00',
                'original_session_date' => '2026-04-19',
                'original_start_time' => '13:00',
                'original_end_time' => '15:00',
            ]);

        // ClassSession 已更新至新時段
        $session->refresh();
        $this->assertEquals('2026-04-20', \Carbon\Carbon::parse($session->SessionDate)->toDateString());
        $this->assertEquals('14:00', substr((string) $session->StartTime, 0, 5));
        $this->assertEquals('16:00', substr((string) $session->EndTime, 0, 5));

        // schedules 列已遷移到新日期（start/end 以 HH:MM 儲存）
        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-20',
            'status' => 'rescheduled',
            'start_time' => '14:00',
            'end_time' => '16:00',
        ]);
        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-20',
            'status' => 'scheduled',
            'teacher_id' => $subId,
            'start_time' => '14:00',
            'end_time' => '16:00',
        ]);

        // 通知 Title / Body 使用「課程異動通知」格式
        $notif = Notification::where('SourceType', 'ClassSession')->where('SourceID', $session->id)->first();
        $this->assertNotNull($notif);
        $this->assertStringContainsString('課程異動通知', (string) $notif->Title);
        $this->assertStringContainsString('原定 2026-04-19 13:00~15:00', (string) $notif->Body);
        $this->assertStringContainsString('已調整至 2026-04-20 14:00~16:00', (string) $notif->Body);
        $this->assertEquals('substitute_with_reschedule', $notif->Payload['operation_type'] ?? '');
        $this->assertEquals('2026-04-19', $notif->Payload['original_session_date'] ?? '');
        $this->assertEquals('13:00', $notif->Payload['original_start_time'] ?? '');
        $this->assertEquals('15:00', $notif->Payload['original_end_time'] ?? '');
    }

    // ───────────────────────────────────────────────────────────
    // 2. 合併時以「新時段」檢查跨分校衝堂 → 422
    // ───────────────────────────────────────────────────────────
    public function test_combined_blocked_by_cross_campus_conflict_on_new_slot(): void
    {
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();

        // 代課老師在另一分校 2026-04-20 14:00-16:00 已有課 → 合併新時段應被跨分校擋下
        $otherCampusId = 2;
        UserCampus::create(['CampusID' => $otherCampusId, 'UserID' => $subId, 'Admin' => 0, 'Approved' => 1]);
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
        ClassSession::create([
            'StudentClassID' => $otherSc->ID, 'SessionDate' => '2026-04-20',
            'StartTime' => '14:00', 'EndTime' => '16:00', 'Status' => 'scheduled',
        ]);

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'new_date' => '2026-04-20',
            'new_start_time' => '14:00',
            'new_end_time' => '16:00',
        ]);

        $res->assertStatus(422)->assertJsonFragment(['cross_campus' => true]);

        // 原 ClassSession 時間未被變動
        $session->refresh();
        $this->assertEquals('2026-04-19', \Carbon\Carbon::parse($session->SessionDate)->toDateString());
        $this->assertEquals('13:00', substr((string) $session->StartTime, 0, 5));
        // 未發送任何通知
        $this->assertDatabaseMissing('Notifications', [
            'Type' => 'substitute',
            'SourceType' => 'ClassSession',
            'SourceID' => (string) $session->id,
        ]);
    }

    // ───────────────────────────────────────────────────────────
    // 3. 合併時以「新時段」檢查同分校容量衝堂 → 409
    // ───────────────────────────────────────────────────────────
    public function test_combined_blocked_by_same_campus_conflict_on_new_slot(): void
    {
        [$dirToken, , $subId, $session, $campusId] = $this->seedScenarioSingleCampus();

        // 代課老師在同分校 2026-04-20 14:00-16:00 已有一堂 schedules（正班）
        Schedule::create([
            'student_id' => 999, 'teacher_id' => $subId, 'subject' => 'Math',
            'day_of_week' => 1, 'start_time' => '14:00', 'end_time' => '16:00',
            'duration_hours' => 2, 'class_type' => 'one_on_one', 'status' => 'scheduled',
            'type' => 'normal', 'deduction' => 0, 'branch_id' => $campusId,
            'schedule_date' => '2026-04-20', 'student_course_id' => 8888,
        ]);

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'new_date' => '2026-04-20',
            'new_start_time' => '14:00',
            'new_end_time' => '16:00',
        ]);

        // 注意：同分校若老師綁定目前分校，ScheduleGuardService 回 409
        // （跨分校條件會先被 array_filter 排除，不會走 422 分支）
        $res->assertStatus(409);

        // ClassSession 時間未被變動
        $session->refresh();
        $this->assertEquals('2026-04-19', \Carbon\Carbon::parse($session->SessionDate)->toDateString());
    }

    // ───────────────────────────────────────────────────────────
    // 4. Undo：還原 ClassSession 時間 + 老師 + 通知作廢
    // ───────────────────────────────────────────────────────────
    public function test_another_client_can_move_the_same_lesson_without_the_first_undo_erasing_it(): void
    {
        [$token, , $sub, $session] = $this->seedScenarioSingleCampus();
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, [
            'substitute_teacher_id' => $sub, 'new_date' => '2026-04-20',
            'new_start_time' => '14:00', 'new_end_time' => '16:00',
        ])->assertOk()->json();
        $this->travel(3)->seconds();
        $this->withAuth($token)->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $session->StudentClassID, 'old_date' => '2026-04-20', 'old_start_time' => '14:00',
            'new_date' => '2026-04-21', 'start_time' => '15:00', 'end_time' => '17:00',
            'ensure_schedule_exception' => true,
        ])->assertOk();
        $snapshot = fn () => [
            $session->fresh()->getRawOriginal(),
            LearningRecord::where('ClassSessionID', $session->id)->orderBy('id')->get()->toArray(),
            Schedule::where('student_course_id', $session->StudentClassID)->orderBy('id')->get()->toArray(),
            Notification::findOrFail($receipt['notification_id'])->getRawOriginal(),
        ];
        $now = $snapshot();
        $this->assertSame('2026-04-21', substr($now[0]['SessionDate'], 0, 10));
        $this->assertNotEmpty($now[1]);
        $this->assertNotEmpty($now[2]);
        foreach ([['substitution_revision' => $receipt['substitution_revision']], []] as $payload) {
            $this->withAuth($token)->postJson("$path/undo", $payload)
                ->assertStatus(409)->assertJsonPath('code', 'substitution_changed');
            $this->assertSame($now, $snapshot());
        }
    }

    public function test_an_end_only_or_teacher_only_change_invalidates_a_receipt(): void
    {
        [$token, , $sub, $session] = $this->seedScenarioSingleCampus();
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $sub])->assertOk()->json();
        $undo = fn () => $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']]);
        DB::table('ClassSession')->where('id', $session->id)->update(['EndTime' => '15:30']);
        $undo()->assertStatus(409)->assertJsonPath('code', 'substitution_changed');
        DB::table('ClassSession')->where('id', $session->id)->update(['EndTime' => '15:00']);
        $live = Schedule::where('student_course_id', $session->StudentClassID)->where('status', 'scheduled')->sole();
        $live->update(['teacher_id' => $sub + 100]);
        $undo()->assertStatus(409)->assertJsonPath('code', 'substitution_changed');
        $this->assertSame($sub + 100, (int) $live->fresh()->teacher_id);
        $this->assertNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['SessionDate', 'schedule_date', '2026-04-21'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['StartTime', 'start_time', '13:30'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['EndTime', 'end_time', '15:30'])]
    public function test_receipt_rejects_an_in_place_slot_change_even_when_the_assignment_agrees(string $lessonField, string $scheduleField, string $value): void
    {
        [$token, , $sub, $session] = $this->seedScenarioSingleCampus();
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $sub])->assertOk()->json();
        // Keep both ids and the assigned teacher. Only the receipt still has the previous slot.
        DB::table('ClassSession')->where('id', $session->id)->update([$lessonField => $value]);
        DB::table('schedules')->where('student_course_id', $session->StudentClassID)->update([$scheduleField => $value]);

        $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']])
            ->assertConflict()->assertJsonPath('code', 'substitution_changed');
        $this->assertDatabaseHas('schedules', ['id' => $receipt['scheduled_schedule_id'], 'teacher_id' => $sub, $scheduleField => $value]);
        $this->assertDatabaseHas('LearningRecord', ['ClassSessionID' => $session->id, 'TeacherID' => $sub]);
        $this->assertNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, true])]
    public function test_teacher_only_undo_keeps_an_existing_trial_but_rechecks_other_occupants(bool $v2, bool $versioned): void
    {
        [$token, $regular, $sub, $session, $campus] = $this->seedScenarioSingleCampus();
        config(["feature_flags.values.FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_{$campus}" => $v2]);
        $room = DB::table('rooms')->insertGetId(['name' => 'Trial room', 'campus_id' => $campus, 'capacity' => 4]);
        DB::table('StudentClass')->where('ID', $session->StudentClassID)->update(['room_id' => $room]);
        $trial = $this->addOverlap($session, $campus, 'trial');
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $sub])->assertOk()->json();
        $this->assertSame($v2, \App\Services\OccurrenceAssignmentService::handles($session->fresh(), $campus));
        $undo = fn () => $this->withAuth($token)->postJson("$path/undo", $versioned ? ['substitution_revision' => $receipt['substitution_revision']] : []);

        $other = $this->addOverlap($session, $campus, 'one_on_one');
        $undo()->assertConflict()->assertJsonPath('code', 'schedule_conflict');
        $other->update(['Status' => 'cancelled']);
        $trial->update(['EndTime' => '15:30']);
        $undo()->assertConflict()->assertJsonPath('code', 'schedule_conflict');
        $this->assertDatabaseHas('schedules', ['id' => $receipt['scheduled_schedule_id'], 'teacher_id' => $sub]);
        $this->assertNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);

        $trial->update(['EndTime' => '15:00']);
        DB::table('rooms')->where('id', $room)->update(['capacity' => 2]);
        $undo()->assertConflict()->assertJsonPath('code', 'schedule_conflict');
        DB::table('rooms')->where('id', $room)->update(['capacity' => 4]);
        $undo()->assertOk()->assertJsonPath('restored_teacher_id', $regular);
        $this->assertDatabaseHas('ClassSession', ['id' => $trial->id, 'Status' => 'scheduled']);
        $this->assertDatabaseHas('LearningRecord', ['ClassSessionID' => $session->id, 'TeacherID' => $regular]);
        $this->assertNotNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
    }

    public function test_teacher_only_undo_rejects_a_replacement_trial_at_identical_times(): void
    {
        [$token, , $sub, $session, $campus] = $this->seedScenarioSingleCampus();
        $trial = $this->addOverlap($session, $campus, 'trial');
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $sub])->assertOk()->json();
        $replacement = $trial->replicate();
        DB::table('ClassSession')->where('id', $trial->id)->update(['SessionDate' => '2026-04-21']);
        $replacement->save();

        $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']])
            ->assertConflict()->assertJsonPath('code', 'schedule_conflict');
        $this->assertDatabaseHas('ClassSession', ['id' => $replacement->id, 'Status' => 'scheduled']);
        $this->assertNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['trial'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['one_on_one'])]
    public function test_teacher_only_undo_cannot_take_a_slot_filled_after_substitution(string $classType): void
    {
        [$token, , $sub, $session, $campus] = $this->seedScenarioSingleCampus();
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $sub])->assertOk()->json();
        $this->addOverlap($session, $campus, $classType);
        $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']])
            ->assertConflict()->assertJsonPath('code', 'schedule_conflict');
        $this->assertDatabaseHas('LearningRecord', ['ClassSessionID' => $session->id, 'TeacherID' => $sub]);
        $this->assertNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_a_second_substitution_does_not_adopt_a_trial_added_after_the_first(bool $existingTrial): void
    {
        [$token, $regular, $sub, $session, $campus] = $this->seedScenarioSingleCampus();
        $next = User::create(['LoginName' => 'next-sub@example.com', 'Name' => '再次代課', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000204', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $campus, 'UserID' => $next->id, 'Admin' => 0, 'Approved' => 1]);
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $apply = fn ($id) => $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $id])->assertOk()->json();
        $undo = fn ($receipt) => $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']]);

        if ($existingTrial) $this->addOverlap($session, $campus, 'trial');
        $first = $apply($sub);
        if (!$existingTrial) $this->addOverlap($session, $campus, 'trial');
        $second = $apply($next->id);

        $undo($first)->assertConflict()->assertJsonPath('code', 'substitution_changed');
        if ($existingTrial) {
            $undo($second)->assertOk()->assertJsonPath('restored_teacher_id', $regular);
        } else {
            $undo($second)->assertConflict()->assertJsonPath('code', 'schedule_conflict');
            $this->assertDatabaseHas('LearningRecord', ['ClassSessionID' => $session->id, 'TeacherID' => $next->id]);
        }
    }

    private function addOverlap(ClassSession $session, int $campus, string $classType): ClassSession
    {
        $student = Student::create(['name' => '同時段測試生', 'CampusID' => $campus, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::findOrFail($session->StudentClassID)->replicate();
        $course->StudentID = $student->id;
        $course->ClassType = $classType;
        $course->save();

        return ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-04-19',
            'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'scheduled']);
    }

    public function test_restoring_an_occupied_teacher_slot_cannot_overwrite_a_new_lesson(): void
    {
        [$token, $regular, $sub, $session, $campus] = $this->seedScenarioSingleCampus();
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, [
            'substitute_teacher_id' => $sub, 'new_date' => '2026-04-20',
            'new_start_time' => '14:00', 'new_end_time' => '16:00',
        ])->assertOk()->json();
        $other = Schedule::create([
            'student_id' => 999, 'teacher_id' => $regular, 'subject' => 'Math',
            'day_of_week' => 7, 'start_time' => '14:30', 'end_time' => '16:00',
            'duration_hours' => 1.5, 'class_type' => 'one_on_one', 'status' => 'scheduled',
            'type' => 'normal', 'deduction' => 0, 'branch_id' => $campus,
            'schedule_date' => '2026-04-19', 'student_course_id' => 8888,
        ]);
        $undo = fn () => $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']]);
        $undo()->assertStatus(409)->assertJsonPath('code', 'schedule_conflict');
        $this->assertSame('2026-04-20', Carbon::parse($session->fresh()->SessionDate)->toDateString());
        $this->assertNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
        $other->update(['start_time' => '15:00']);
        $undo()->assertOk();
        $this->assertSame('2026-04-19', Carbon::parse($session->fresh()->SessionDate)->toDateString());
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_v2_undo_rechecks_the_room_and_the_student_on_the_proposed_date(bool $unassigned): void
    {
        [$token, $regular, $sub, $session, $campus] = $this->seedScenarioSingleCampus();
        config(["feature_flags.values.FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_{$campus}" => true]);
        $room = DB::table('rooms')->insertGetId(['name' => 'Room A', 'campus_id' => $campus, 'capacity' => 2]);
        $course = StudentClass::findOrFail($session->StudentClassID);
        $course->room_id = $room;
        $course->save();
        if ($unassigned) {
            DB::table('StudentClass')->where('ID', $course->ID)->update(['TeacherID' => 0]);
            DB::table('LearningRecord')->where('ClassSessionID', $session->id)->update(['TeacherID' => 0]);
        }
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, [
            'substitute_teacher_id' => $sub, 'new_date' => '2026-04-20',
            'new_start_time' => '14:00', 'new_end_time' => '16:00',
        ])->assertOk()->json();
        $this->assertTrue(\App\Services\OccurrenceAssignmentService::handles($session->fresh(), $campus));
        $undo = fn () => $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']]);
        $otherStudent = Student::create(['name' => '測試生', 'CampusID' => $campus, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $other = $course->replicate();
        $other->StudentID = $otherStudent->id;
        $other->TeacherID = $sub;
        $other->save();
        $lesson = ClassSession::create([
            'StudentClassID' => $other->ID, 'SessionDate' => '2026-04-19',
            'StartTime' => '14:45', 'EndTime' => '16:45', 'Status' => 'scheduled',
        ]);
        $undo()->assertStatus(409)->assertJsonPath('code', 'schedule_conflict');
        $other->room_id = null;
        $other->StudentID = $course->StudentID;
        $other->save();
        $undo()->assertStatus(409)->assertJsonPath('code', 'schedule_conflict');
        $this->assertSame('2026-04-20', Carbon::parse($session->fresh()->SessionDate)->toDateString());
        $this->assertNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
        $lesson->update(['Status' => 'cancelled']);
        $undo()->assertOk()->assertJsonPath('restored_teacher_id', $unassigned ? 0 : $regular);
        $this->assertSame('2026-04-19', Carbon::parse($session->fresh()->SessionDate)->toDateString());
    }

    public function test_later_contract_scope_changes_are_not_reverted_by_the_same_receipt(): void
    {
        [$token, , $sub, $session] = $this->seedScenarioSingleCampus();
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $sub])->assertOk()->json();
        DB::table('StudentClass')->where('ID', $session->StudentClassID)->update(['SubjectID' => 99]);
        $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']])
            ->assertStatus(409)->assertJsonPath('code', 'substitution_changed');
        $this->assertDatabaseHas('StudentClass', ['ID' => $session->StudentClassID, 'SubjectID' => 99]);
        $this->assertNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
    }

    public function test_undo_preserves_a_second_substitution_on_the_same_day_and_same_course(): void
    {
        [$token, $regular, $sub, $session, $campus] = $this->seedScenarioSingleCampus();
        config(["feature_flags.values.FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_{$campus}" => false]);
        $early = ClassSession::create([
            'StudentClassID' => $session->StudentClassID, 'SessionDate' => '2026-04-19',
            'StartTime' => '09:00', 'EndTime' => '11:00', 'Status' => 'scheduled',
        ]);
        $apply = fn ($id) => $this->withAuth($token)->postJson("/api/v1/class-sessions/{$id}/substitute",
            ['substitute_teacher_id' => $sub])->assertOk()->json();
        $a = $apply($early->id);
        $b = $apply($session->id);
        $this->assertNotSame($a['scheduled_schedule_id'], $b['scheduled_schedule_id']);
        $this->withAuth($token)->postJson("/api/v1/class-sessions/{$session->id}/substitute/undo", [
            'substitution_revision' => $b['substitution_revision'],
        ])->assertOk();
        $this->assertDatabaseHas('schedules', ['id' => $a['scheduled_schedule_id'], 'teacher_id' => $sub]);
        $this->assertDatabaseHas('schedules', ['id' => $a['rescheduled_schedule_id'], 'teacher_id' => $regular]);
        $this->assertDatabaseMissing('schedules', ['id' => $b['scheduled_schedule_id']]);
        $this->assertDatabaseMissing('schedules', ['id' => $b['rescheduled_schedule_id']]);
        $this->assertNull(Notification::findOrFail($a['notification_id'])->ResolvedAt);
    }

    /** #6716: undoing a pure substitution must keep the earlier same-day move. */
    public function test_legacy_undo_preserves_the_same_day_reschedule_anchor_and_target(): void
    {
        [$token, $regular, $sub, $session, $campus] = $this->seedScenarioSingleCampus();
        config(["feature_flags.values.FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_{$campus}" => false]);
        $moved = $this->withAuth($token)->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $session->StudentClassID, 'old_date' => '2026-04-19', 'old_start_time' => '13:00',
            'new_date' => '2026-04-19', 'start_time' => '17:00', 'end_time' => '19:00',
            'ensure_schedule_exception' => true,
        ])->assertOk()->assertJsonPath('committed', true)->json();

        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $sub])->assertOk()->json();
        $this->assertSame($moved['rescheduled_schedule_id'], $receipt['rescheduled_schedule_id']);
        $this->assertSame($moved['scheduled_schedule_id'], $receipt['scheduled_schedule_id']);

        $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']])
            ->assertOk()->assertJsonPath('restored_time', false)->assertJsonPath('restored_teacher_id', $regular);

        $anchor = Schedule::findOrFail($receipt['rescheduled_schedule_id']);
        $target = Schedule::findOrFail($receipt['scheduled_schedule_id']);
        $this->assertSame('rescheduled', $anchor->status);
        $this->assertSame('13:00', substr((string) $anchor->start_time, 0, 5));
        $this->assertSame('scheduled', $target->status);
        $this->assertSame((int) $anchor->id, (int) $target->original_schedule_id);
        $this->assertSame($regular, (int) $target->teacher_id);
        $this->assertSame('17:00', substr((string) $target->start_time, 0, 5));
        $this->assertSame('17:00', substr((string) $session->fresh()->StartTime, 0, 5));
        $this->assertDatabaseHas('LearningRecord', ['ClassSessionID' => $session->id, 'TeacherID' => $regular]);
        $this->assertNotNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_6716_undo_restores_an_unassigned_teacher_and_preserves_later_assignments(bool $v2): void
    {
        [$token, $regular, $sub, $session, $campus] = $this->seedScenarioSingleCampus();
        config(["feature_flags.values.FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_{$campus}" => $v2]);
        $course = DB::table('StudentClass')->where('ID', $session->StudentClassID);
        $record = DB::table('LearningRecord')->where('ClassSessionID', $session->id);
        $course->update(['TeacherID' => 0]);
        $record->update(['TeacherID' => 0]);

        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $sub])->assertOk()->json();
        $undo = fn () => $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']]);

        $course->update(['TeacherID' => $regular]);
        $undo()->assertConflict()->assertJsonPath('code', 'substitution_changed');
        $this->assertSame($regular, (int) $course->value('TeacherID'));
        $course->update(['TeacherID' => 0]);

        $record->update(['TeacherID' => $regular]);
        $undo()->assertConflict()->assertJsonPath('code', 'substitution_changed');
        $this->assertSame($regular, (int) $record->value('TeacherID'));
        $this->assertDatabaseHas('schedules', ['id' => $receipt['scheduled_schedule_id'], 'teacher_id' => $sub]);
        $this->assertNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
        $record->update(['TeacherID' => $sub]);

        $undo()->assertOk()->assertJsonPath('restored_teacher_id', 0);
        $this->assertSame(0, (int) $course->value('TeacherID'));
        $this->assertDatabaseHas('LearningRecord', ['ClassSessionID' => $session->id, 'TeacherID' => 0]);
        $this->assertDatabaseHas('learning_record_teacher_changes', [
            'learning_record_id' => $record->value('id'), 'old_teacher_id' => $sub, 'new_teacher_id' => 0,
        ]);
        $this->assertDatabaseMissing('schedules', ['id' => $receipt['scheduled_schedule_id']]);
        $this->assertDatabaseMissing('schedules', ['id' => $receipt['rescheduled_schedule_id']]);
        $this->assertNotNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
    }

    public function test_a_receipt_does_not_own_a_new_schedule_at_identical_times(): void
    {
        [$token, , $sub, $session] = $this->seedScenarioSingleCampus();
        $path = "/api/v1/class-sessions/{$session->id}/substitute";
        $receipt = $this->withAuth($token)->postJson($path, ['substitute_teacher_id' => $sub])->assertOk()->json();
        $prior = Schedule::findOrFail($receipt['scheduled_schedule_id']);
        $replacement = $prior->replicate();
        $prior->delete();
        $replacement->save();
        $this->withAuth($token)->postJson("$path/undo", ['substitution_revision' => $receipt['substitution_revision']])
            ->assertStatus(409)->assertJsonPath('code', 'substitution_changed');
        $this->assertDatabaseHas('schedules', ['id' => $replacement->id, 'teacher_id' => $sub]);
        $this->assertNull(Notification::findOrFail($receipt['notification_id'])->ResolvedAt);
    }

    public function test_undo_restores_class_session_time_after_combined_op(): void
    {
        [$dirToken, $oldId, $subId, $session] = $this->seedScenarioSingleCampus();

        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'new_date' => '2026-04-20',
            'new_start_time' => '14:00',
            'new_end_time' => '16:00',
        ])->assertOk();

        // 確認已搬到新時段
        $session->refresh();
        $this->assertEquals('2026-04-20', \Carbon\Carbon::parse($session->SessionDate)->toDateString());

        // 執行 Undo
        $undo = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute/undo");
        $undo->assertOk()
            ->assertJsonFragment([
                'restored_time' => true,
                'restored_session_date' => '2026-04-19',
                'restored_start_time' => '13:00',
                'restored_end_time' => '15:00',
                'restored_teacher_id' => $oldId,
            ]);

        // ClassSession 時間還原
        $session->refresh();
        $this->assertEquals('2026-04-19', \Carbon\Carbon::parse($session->SessionDate)->toDateString());
        $this->assertEquals('13:00', substr((string) $session->StartTime, 0, 5));
        $this->assertEquals('15:00', substr((string) $session->EndTime, 0, 5));

        // LearningRecord 老師與時間還原
        $lr = LearningRecord::where('ClassSessionID', $session->id)->first();
        $this->assertNotNull($lr);
        $this->assertEquals($oldId, (int) $lr->TeacherID);
        $this->assertEquals('2026-04-19', \Carbon\Carbon::parse($lr->SessionDate)->toDateString());

        // 通知 Payload 標記為 voided
        $notif = Notification::where('SourceType', 'ClassSession')->where('SourceID', $session->id)->first();
        $this->assertNotNull($notif->ResolvedAt);
        $this->assertTrue((bool) ($notif->Payload['voided'] ?? false));

        // schedules 代課列已刪除
        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-20',
            'status' => 'scheduled',
            'teacher_id' => $subId,
        ]);
    }

    // ───────────────────────────────────────────────────────────
    // 5. 純代課回歸：未提供 new_date 時行為與現行一致
    // ───────────────────────────────────────────────────────────
    public function test_pure_substitute_regression_no_reschedule_fields(): void
    {
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'reason' => '純代課',
        ]);

        $res->assertOk()
            ->assertJsonFragment([
                'operation_type' => 'substitute',
                'rescheduled' => false,
                'session_date' => '2026-04-19',
                'start_time' => '13:00',
                'end_time' => '15:00',
            ]);

        // ClassSession 時間未被變更（回歸保護）
        $session->refresh();
        $this->assertEquals('2026-04-19', \Carbon\Carbon::parse($session->SessionDate)->toDateString());
        $this->assertEquals('13:00', substr((string) $session->StartTime, 0, 5));

        // 通知使用舊有「代課通知」Title
        $notif = Notification::where('SourceType', 'ClassSession')->where('SourceID', $session->id)->first();
        $this->assertNotNull($notif);
        $this->assertStringContainsString('代課通知', (string) $notif->Title);
        $this->assertStringNotContainsString('課程異動通知', (string) $notif->Title);
        $this->assertEquals('substitute', $notif->Payload['operation_type'] ?? '');
    }

    public function test_substitute_repairs_unanchored_scheduled_row_after_prior_reschedule(): void
    {
        [$dirToken, $oldId, $subId, $session] = $this->seedScenarioSingleCampus();
        $courseId = (int) $session->StudentClassID;
        $studentId = (int) StudentClass::where('ID', $courseId)->value('StudentID');

        $session->SessionDate = '2026-04-19';
        $session->StartTime = '10:00';
        $session->EndTime = '12:00';
        $session->save();

        $anchor = Schedule::create([
            'student_id' => $studentId,
            'teacher_id' => $oldId,
            'subject' => 'Math',
            'day_of_week' => 7,
            'start_time' => '15:00',
            'end_time' => '17:00',
            'duration_hours' => 2,
            'class_type' => 'one_on_one',
            'status' => 'rescheduled',
            'type' => 'normal',
            'deduction' => 0,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $courseId,
        ]);
        $ghost = Schedule::create([
            'student_id' => $studentId,
            'teacher_id' => $subId,
            'subject' => 'Math',
            'day_of_week' => 7,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'duration_hours' => 2,
            'class_type' => 'one_on_one',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $courseId,
            'original_schedule_id' => null,
        ]);

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'reason' => 'repair existing chained substitute row',
        ]);

        $res->assertOk();
        $this->assertDatabaseHas('schedules', [
            'id' => $ghost->id,
            'student_course_id' => $courseId,
            'status' => 'scheduled',
            'teacher_id' => $subId,
            'start_time' => '10:00',
            'original_schedule_id' => $anchor->id,
        ]);
        $this->assertSame(0, Schedule::where('student_course_id', $courseId)
            ->where('status', 'scheduled')
            ->whereNull('original_schedule_id')
            ->count());
        $this->assertSame(1, Schedule::where('student_course_id', $courseId)
            ->where('status', 'rescheduled')
            ->where('teacher_id', $oldId)
            ->count());
    }

    public function test_backfill_substitute_anchors_repairs_historical_null_anchor_rows(): void
    {
        [, $oldId, $subId, $session] = $this->seedScenarioSingleCampus();
        $courseId = (int) $session->StudentClassID;
        $studentId = (int) StudentClass::where('ID', $courseId)->value('StudentID');

        $anchor = Schedule::create([
            'student_id' => $studentId,
            'teacher_id' => $oldId,
            'subject' => 'Math',
            'day_of_week' => 7,
            'start_time' => '15:00',
            'end_time' => '17:00',
            'duration_hours' => 2,
            'class_type' => 'one_on_one',
            'status' => 'rescheduled',
            'type' => 'normal',
            'deduction' => 0,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $courseId,
        ]);
        $ghostAnchor = Schedule::create([
            'student_id' => $studentId,
            'teacher_id' => $subId,
            'subject' => 'Math',
            'day_of_week' => 7,
            'start_time' => '15:00',
            'end_time' => '17:00',
            'duration_hours' => 2,
            'class_type' => 'one_on_one',
            'status' => 'rescheduled',
            'type' => 'normal',
            'deduction' => 0,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $courseId,
        ]);
        $scheduled = Schedule::create([
            'student_id' => $studentId,
            'teacher_id' => $subId,
            'subject' => 'Math',
            'day_of_week' => 7,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'duration_hours' => 2,
            'class_type' => 'one_on_one',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $courseId,
            'original_schedule_id' => null,
        ]);

        $this->artisan('schedules:backfill-substitute-anchors', ['--date' => '2026-04-19'])
            ->assertExitCode(0);
        $this->assertDatabaseHas('schedules', [
            'id' => $scheduled->id,
            'original_schedule_id' => null,
        ]);
        $this->assertDatabaseHas('schedules', [
            'id' => $ghostAnchor->id,
            'status' => 'rescheduled',
        ]);

        $this->artisan('schedules:backfill-substitute-anchors', [
            '--date' => '2026-04-19',
            '--apply' => true,
        ])->assertExitCode(0);

        $this->assertDatabaseHas('schedules', [
            'id' => $scheduled->id,
            'original_schedule_id' => $anchor->id,
        ]);
        $this->assertDatabaseMissing('schedules', [
            'id' => $ghostAnchor->id,
        ]);
    }

    // ───────────────────────────────────────────────────────────
    // 6. 半填欄位 → 422（FR-003）
    // ───────────────────────────────────────────────────────────
    public function test_partial_reschedule_fields_rejected(): void
    {
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();

        // 只填 new_date，缺 new_start_time / new_end_time
        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'new_date' => '2026-04-20',
        ]);
        $res->assertStatus(422);

        // 只填 new_start_time，缺 new_date
        $res2 = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'new_start_time' => '14:00',
            'new_end_time' => '16:00',
        ]);
        $res2->assertStatus(422);
    }

    // ───────────────────────────────────────────────────────────
    // 7. 新日期為過去 → 422（資安/防呆）
    // ───────────────────────────────────────────────────────────
    public function test_new_date_in_past_rejected(): void
    {
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'new_date' => '2020-01-01',
            'new_start_time' => '14:00',
            'new_end_time' => '16:00',
        ]);
        $res->assertStatus(422);
    }

    public function test_past_session_allows_same_date_time_and_teacher_correction(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-04-20 08:00:00', 'Asia/Taipei'));
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();

        $res = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'reason' => '補正歷史授課老師與同日時間',
            'new_date' => '2026-04-19',
            'new_start_time' => '14:00',
            'new_end_time' => '16:00',
        ]);

        $res->assertOk()->assertJsonFragment([
            'operation_type' => 'substitute_with_reschedule',
            'session_date' => '2026-04-19',
            'start_time' => '14:00',
            'end_time' => '16:00',
            'substitute_teacher_id' => $subId,
        ]);

        $session->refresh();
        $this->assertSame('2026-04-19', Carbon::parse($session->SessionDate)->toDateString());
        $this->assertSame('14:00', substr((string) $session->StartTime, 0, 5));
        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $subId,
            'start_time' => '14:00',
        ]);
        $this->assertSame(
            $subId,
            (int) LearningRecord::where('ClassSessionID', $session->id)->value('TeacherID')
        );
    }

    /**
     * in-app #276: after substitute_with_reschedule (same-day time move), durable
     * 「回復正班老師」 must clear schedules + LR even when the undo window has expired.
     * Production logs showed restore returning success with scheduled_deleted=0 while
     * leaving the substitute chain, which kept effective instructor on the sub teacher.
     */
    public function test_restore_after_combined_substitute_clears_stale_schedule_chain(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-04-20 08:00:00', 'Asia/Taipei'));
        [$dirToken, $oldId, $subId, $session] = $this->seedScenarioSingleCampus();

        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'reason' => '同日換時+代課',
            'new_date' => '2026-04-19',
            'new_start_time' => '17:00',
            'new_end_time' => '19:00',
        ])->assertOk();

        $session->refresh();
        $this->assertSame('17:00', substr((string) $session->StartTime, 0, 5));
        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $subId,
        ]);
        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'rescheduled',
            'teacher_id' => $oldId,
        ]);

        // Expire undo window; directors must use durable restore.
        Carbon::setTestNow(Carbon::parse('2026-04-20 12:00:00', 'Asia/Taipei'));
        $session->Status = 'attended';
        $session->save();

        // Simulate TIME-column style storage that previously broke SUBSTRING matching.
        DB::table('schedules')
            ->where('student_course_id', $session->StudentClassID)
            ->whereDate('schedule_date', '2026-04-19')
            ->where('status', 'scheduled')
            ->whereNotNull('original_schedule_id')
            ->update(['start_time' => '17:00:00', 'end_time' => '19:00:00']);

        $restore = $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $oldId,
            'reason' => '回復正班老師',
        ]);
        $restore->assertOk()
            ->assertJsonFragment([
                'restored_teacher_id' => $oldId,
                'substitute_cleared' => true,
            ]);
        $this->assertGreaterThan(0, (int) $restore->json('deleted_scheduled_count'));

        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $subId,
        ]);
        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'rescheduled',
        ]);
        $this->assertSame(
            $oldId,
            (int) LearningRecord::where('ClassSessionID', $session->id)->value('TeacherID')
        );

        $this->assertNull(
            \App\Services\SubstituteScheduleService::resolveSubstituteUserId(
                (int) $session->StudentClassID,
                '2026-04-19',
                '17:00'
            )
        );
    }

    // ───────────────────────────────────────────────────────────
    // 8. 近期代課記錄 API 回傳 operation_type 欄位
    // ───────────────────────────────────────────────────────────
    public function test_recent_substitutes_returns_operation_type(): void
    {
        [$dirToken, , $subId, $session] = $this->seedScenarioSingleCampus();

        $this->withAuth($dirToken)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subId,
            'new_date' => '2026-04-20',
            'new_start_time' => '14:00',
            'new_end_time' => '16:00',
        ])->assertOk();

        $res = $this->withAuth($dirToken)->getJson('/api/v1/substitutes/recent');
        $res->assertOk();

        $items = $res->json('items');
        $this->assertGreaterThanOrEqual(1, count($items));
        $target = collect($items)->firstWhere('class_session_id', $session->id);
        $this->assertNotNull($target);
        $this->assertEquals('substitute_with_reschedule', $target['operation_type']);
        $this->assertEquals('2026-04-19', $target['original_session_date']);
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
            'LoginName' => 'dir-combo@example.com', 'Name' => '主任合併', 'PSW' => 'x',
            'type' => 'A', 'phone' => '0900000201', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $dirToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $dirToken, 'expires_at' => now()->addDay()]);

        $regular = User::create([
            'LoginName' => 'regular-combo@example.com', 'Name' => '正班合併', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000202', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $regular->id, 'Admin' => 0, 'Approved' => 1]);

        $sub = User::create([
            'LoginName' => 'sub-combo@example.com', 'Name' => '代課合併', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000203', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $sub->id, 'Admin' => 0, 'Approved' => 1]);

        $student = Student::create([
            'name' => '合併測試生', 'CampusID' => $campusId, 'ClassID' => 1,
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
