<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SubstituteTeacherTest extends TestCase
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

    public function test_substitute_creates_schedules_and_updates_lr(): void
    {
        [$dirToken, $regularTeacherId, $subTeacherId, $session, $lr] = $this->seedSubstituteScenario();

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
            'reason' => '正班老師請假',
        ]);

        $res->assertOk()
            ->assertJsonFragment(['substitute_teacher_id' => $subTeacherId]);

        // schedules: rescheduled + scheduled pair
        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'rescheduled',
        ]);
        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $subTeacherId,
        ]);

        // LearningRecord updated to sub teacher
        $lr->refresh();
        $this->assertEquals($subTeacherId, (int) $lr->TeacherID);

        // Audit row
        $this->assertDatabaseHas('learning_record_teacher_changes', [
            'learning_record_id' => $lr->id,
            'old_teacher_id' => $regularTeacherId,
            'new_teacher_id' => $subTeacherId,
        ]);
    }

    public function test_substitute_is_idempotent(): void
    {
        [$dirToken, , $subTeacherId, $session] = $this->seedSubstituteScenario();

        $call = fn () => $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
        ]);

        $call()->assertOk();
        $call()->assertOk();

        // Only one pair of schedules
        $this->assertEquals(1, Schedule::where('student_course_id', $session->StudentClassID)
            ->where('schedule_date', '2026-04-19')->where('status', 'rescheduled')->count());
        $this->assertEquals(1, Schedule::where('student_course_id', $session->StudentClassID)
            ->where('schedule_date', '2026-04-19')->where('status', 'scheduled')->count());
    }

    public function test_substitute_teacher_can_see_learning_record(): void
    {
        [$dirToken, , $subTeacherId, $session, $lr] = $this->seedSubstituteScenario();

        // Apply substitute
        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
        ])->assertOk();

        // Now query learning-records as the substitute teacher
        $subToken = $this->createTeacherToken($subTeacherId);
        $res = $this->withHeaders([
            'Authorization' => "Bearer {$subToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertContains((int) $lr->id, $ids, 'Substitute teacher should see the LR assigned to them');
    }

    public function test_substituted_session_can_restore_original_teacher(): void
    {
        [$dirToken, $regularTeacherId, $subTeacherId, $session, $lr] = $this->seedSubstituteScenario();

        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
            'reason' => '正班老師請假',
        ])->assertOk();

        $this->assertDatabaseHas('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $subTeacherId,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $regularTeacherId,
            'reason' => '回復正班老師',
        ]);

        $res->assertOk()
            ->assertJsonFragment([
                'restored_teacher_id' => $regularTeacherId,
                'substitute_cleared' => true,
            ]);

        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'scheduled',
            'teacher_id' => $subTeacherId,
        ]);
        $this->assertDatabaseMissing('schedules', [
            'student_course_id' => $session->StudentClassID,
            'schedule_date' => '2026-04-19',
            'status' => 'rescheduled',
        ]);

        $lr->refresh();
        $this->assertEquals($regularTeacherId, (int) $lr->TeacherID);
    }

    /** 代課後即使 LR.TeacherID 被還原成正班，列表仍應讓代課老師看到；ensure-past 會自癒回代課。 */
    public function test_substitute_teacher_sees_learning_record_and_ensure_past_heals_teacher_id(): void
    {
        Carbon::setTestNow('2026-04-20 12:00:00');
        try {
            [$dirToken, $regularTeacherId, $subTeacherId, $session, $lr] = $this->seedSubstituteScenario();

            $this->withHeaders([
                'Authorization' => "Bearer {$dirToken}",
                'Accept' => 'application/json',
            ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
                'substitute_teacher_id' => $subTeacherId,
            ])->assertOk();

            DB::table('LearningRecord')->where('id', $lr->id)->update([
                'TeacherID' => $regularTeacherId,
            ]);

            $subToken = $this->createTeacherToken($subTeacherId);
            $list = $this->withHeaders([
                'Authorization' => "Bearer {$subToken}",
                'Accept' => 'application/json',
            ])->getJson('/api/v1/learning-records?per_page=50');
            $list->assertOk();
            $ids = collect($list->json('data'))->pluck('id')->map(fn ($v) => (int) $v)->all();
            $this->assertContains((int) $lr->id, $ids);

            $this->withHeaders([
                'Authorization' => "Bearer {$dirToken}",
                'Accept' => 'application/json',
            ])->postJson('/api/v1/learning-records/ensure-past', ['branch_id' => 1])->assertOk();

            $lr->refresh();
            $this->assertEquals($subTeacherId, (int) $lr->TeacherID);
        } finally {
            Carbon::setTestNow();
        }
    }

    /** Precedence #1：無代課且 LR 與課程正班一致 → 顯示正班老師。 */
    public function test_director_learning_records_list_shows_contract_teacher_when_aligned(): void
    {
        [$dirToken, $regularTeacherId, , , $lr] = $this->seedSubstituteScenario();

        $list = $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');
        $list->assertOk();
        $hit = collect($list->json('data'))->firstWhere('id', $lr->id);
        $this->assertNotNull($hit);
        $this->assertSame($regularTeacherId, (int) ($hit['effective_teacher_id'] ?? 0));
        $this->assertSame('正班老師', $hit['teacher_name'] ?? '');
        $this->assertSame($regularTeacherId, (int) ($hit['TeacherID'] ?? 0));
        $this->assertSame(
            $regularTeacherId,
            (int) DB::table('StudentClass')->where('ID', $lr->StudentClassID)->value('TeacherID')
        );
    }

    /** Precedence #2 / in-app #276：無代課、已有授課證據的 LR 單堂老師與課程正班不同 → 顯示 LR 老師，不改 StudentClass。 */
    public function test_director_learning_records_list_prefers_lr_teacher_when_no_substitute_schedule(): void
    {
        [$dirToken, $regularTeacherId, $replacementTeacherId, $session, $lr] = $this->seedSubstituteScenario();

        // Historical single-occurrence truth (#276): attended evidence makes LR.TeacherID
        // authoritative even when the contract teacher differs (#314 must not regress this).
        $session->Status = 'attended';
        $session->save();
        DB::table('StudentSingIn')->insert([
            'StudentClassID' => (int) $lr->StudentClassID,
            'StudentID' => (int) DB::table('StudentClass')->where('ID', $lr->StudentClassID)->value('StudentID'),
            'TeacherID' => $replacementTeacherId,
            'GradeID' => 1,
            'SubjectID' => 1,
            'CampusID' => 1,
            'SignInDT' => '2026-04-19 13:05:00',
            'MDT' => now(),
            'ClassSessionID' => $session->id,
            'Status' => 'present',
            'SessionDeducted' => 1,
        ]);
        DB::table('LearningRecord')->where('id', $lr->id)->update([
            'TeacherID' => $replacementTeacherId,
        ]);

        $list = $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');
        $list->assertOk();
        $hit = collect($list->json('data'))->firstWhere('id', $lr->id);
        $this->assertNotNull($hit);
        $this->assertSame($replacementTeacherId, (int) ($hit['effective_teacher_id'] ?? 0));
        $this->assertSame('代課老師', $hit['teacher_name'] ?? '');
        $this->assertSame($replacementTeacherId, (int) ($hit['TeacherID'] ?? 0));
        $this->assertSame(
            $regularTeacherId,
            (int) DB::table('StudentClass')->where('ID', $lr->StudentClassID)->value('TeacherID')
        );
    }

    /** Precedence #3：正式 substitute schedule 優先於 LR.TeacherID 漂移。 */
    public function test_director_learning_records_list_shows_substitute_when_lr_teacher_id_drifts(): void
    {
        [$dirToken, $regularTeacherId, $subTeacherId, $session, $lr] = $this->seedSubstituteScenario();

        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
        ])->assertOk();

        DB::table('LearningRecord')->where('id', $lr->id)->update([
            'TeacherID' => $regularTeacherId,
        ]);

        $list = $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?branch_id=1&per_page=50');
        $list->assertOk();
        $hit = collect($list->json('data'))->firstWhere('id', $lr->id);
        $this->assertNotNull($hit);
        $this->assertSame($subTeacherId, (int) ($hit['effective_teacher_id'] ?? 0));
        $this->assertSame('代課老師', $hit['teacher_name'] ?? '');
        $this->assertSame($regularTeacherId, (int) ($hit['TeacherID'] ?? 0));
    }

    public function test_learning_record_teacher_name_search_matches_displayed_substitute_not_stale_teacher_id(): void
    {
        [$dirToken, $regularTeacherId, $subTeacherId, $session, $lr] = $this->seedSubstituteScenario();
        $headers = ['Authorization' => "Bearer {$dirToken}", 'Accept' => 'application/json'];
        $before = $this->withHeaders($headers)->getJson('/api/v1/learning-records?branch_id=1&teacher_name=' . urlencode('正班') . '&per_page=50');
        $before->assertOk();
        $this->assertTrue(collect($before->json('data'))->pluck('id')->contains($lr->id));

        $this->withHeaders($headers)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
        ])->assertOk();
        DB::table('LearningRecord')->where('id', $lr->id)->update(['TeacherID' => $regularTeacherId]);

        $sameNameTeacher = User::create([
            'LoginName' => 'another-sub@example.com', 'Name' => '代課老師', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000034', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $sameNameTeacher->id, 'Admin' => 0, 'Approved' => 1]);
        $historicalSession = ClassSession::create([
            'StudentClassID' => $session->StudentClassID, 'SessionDate' => '2026-04-20',
            'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'attended',
        ]);
        $sameNameRecord = LearningRecord::create([
            'StudentClassID' => $session->StudentClassID, 'ClassSessionID' => $historicalSession->id,
            'TeacherID' => $sameNameTeacher->id, 'Status' => 'approved', 'Content' => '已授課',
            'SessionDate' => '2026-04-20', 'StartTime' => '13:00', 'EndTime' => '15:00',
        ]);

        $matching = $this->withHeaders($headers)->getJson('/api/v1/learning-records?branch_id=1&teacher_name=' . urlencode('代課') . '&per_page=50');
        $matching->assertOk();
        $this->assertEqualsCanonicalizing([$lr->id, $sameNameRecord->id], collect($matching->json('data'))->pluck('id')->all());
        $this->assertSame('代課老師', $matching->json('data.0.teacher_name'));

        $oldTeacher = $this->withHeaders($headers)->getJson('/api/v1/learning-records?branch_id=1&teacher_name=' . urlencode('正班') . '&per_page=50');
        $oldTeacher->assertOk();
        $this->assertFalse(collect($oldTeacher->json('data'))->pluck('id')->contains($lr->id));

        $unknown = $this->withHeaders($headers)->getJson('/api/v1/learning-records?branch_id=1&teacher_name=' . urlencode('找不到的老師') . '&per_page=50');
        $unknown->assertOk()->assertJsonPath('total', 0);
        $this->withHeaders($headers)->getJson('/api/v1/learning-records?branch_id=2&teacher_name=' . urlencode('代課'))
            ->assertStatus(403);

        $byId = $this->withHeaders($headers)->getJson("/api/v1/learning-records?branch_id=1&teacher_id={$subTeacherId}&per_page=50");
        $byId->assertOk();
        $this->assertTrue(collect($byId->json('data'))->pluck('id')->contains($lr->id));
    }

    public function test_latest_approved_summary_uses_effective_substitute_teacher(): void
    {
        [$dirToken, $regularTeacherId, $subTeacherId, $session, $lr] = $this->seedSubstituteScenario();

        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
        ])->assertOk();

        // 模擬歷史漂移：LR.TeacherID 被還原成正班，摘要仍必須顯示 effective 代課老師。
        DB::table('LearningRecord')->where('id', $lr->id)->update([
            'TeacherID' => $regularTeacherId,
            'Status' => 'approved',
            'Progress' => '第 5 課複習',
            'NextHomework' => '習作 p.42-45',
            'HomeworkStatus' => 'completed',
            'QuizScore' => '95',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records/latest-approved-summary?student_class_id=' . $session->StudentClassID . '&session_date=2026-04-19');

        $res->assertOk()
            ->assertJsonPath('summary.id', (int) $lr->id)
            ->assertJsonPath('summary.teacher_name', '代課老師')
            ->assertJsonPath('summary.is_substitute', true)
            ->assertJsonPath('summary.homework_status', 'completed')
            ->assertJsonPath('summary.quiz_score', '95')
            ->assertJsonPath('summary.progress', '第 5 課複習')
            ->assertJsonPath('summary.next_homework', '習作 p.42-45');
    }

    /** 核准後科目數（subject-units）依 LearningRecord.TeacherID 歸代課老師。 */
    public function test_subject_units_credits_substitute_teacher_after_approve(): void
    {
        [$dirToken, $regularTeacherId, $subTeacherId, $session, $lr] = $this->seedSubstituteScenario();
        $directorId = (int) User::where('LoginName', 'dir-sub@example.com')->value('id');

        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
        ])->assertOk();

        $lr->refresh();
        $this->assertEquals($subTeacherId, (int) $lr->TeacherID);

        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/learning-records/{$lr->id}/approve", ['DirectorID' => $directorId])
            ->assertOk();

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/finance/subject-units?branch_id=1&start=2026-04-19&end=2026-04-19');
        $res->assertOk();
        $teachers = collect($res->json('teachers'));
        $subRow = $teachers->firstWhere('teacher_id', $subTeacherId);
        $this->assertNotNull($subRow, '代課老師應出現在科目數統計');
        $this->assertGreaterThan(0, (float) ($subRow['total_hours'] ?? 0));
        $regRow = $teachers->firstWhere('teacher_id', $regularTeacherId);
        $this->assertTrue(
            $regRow === null || (float) ($regRow['total_hours'] ?? 0) < 0.01,
            '正班老師不應因該筆已核可評量而計入同一堂之時數'
        );
    }

    /** 與正式環境一致：該堂尚無 LearningRecord 時仍應完成代課（只寫 schedules）。 */
    public function test_substitute_ok_when_no_learning_record_row(): void
    {
        [$dirToken, , $subTeacherId, $session] = $this->seedSubstituteScenarioWithoutLearningRecord();

        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
            'reason' => '無評量列',
        ])->assertOk()
            ->assertJsonFragment(['substitute_teacher_id' => $subTeacherId, 'learning_record_id' => null]);

        $this->assertEquals(0, DB::table('LearningRecord')->where('ClassSessionID', $session->id)->count());
    }

    /** 點名列表：teacher_id / teacher_name 應為代課老師；代課老師可查到此堂。 */
    public function test_class_sessions_index_reflects_substitute_for_roll_call(): void
    {
        [$dirToken, $regularTeacherId, $subTeacherId, $session] = $this->seedSubstituteScenarioWithoutLearningRecord();

        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
        ])->assertOk();

        $subToken = $this->createTeacherToken($subTeacherId);
        $idx = $this->withHeaders([
            'Authorization' => "Bearer {$subToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/class-sessions?start=2026-04-20&end=2026-04-20&per_page=100');

        $idx->assertOk();
        $row = collect($idx->json('data'))->firstWhere('id', $session->id);
        $this->assertNotNull($row, 'Substitute teacher should see the session in class-sessions index');
        $this->assertSame($subTeacherId, (int) ($row['teacher_id'] ?? 0));
        $this->assertSame('代課2', $row['teacher_name'] ?? '');

        // After the 2026-04-21 bug fix, the regular teacher should NO LONGER
        // see a session that has been substituted.  Only the substitute teacher
        // is shown the session in their roll-call list.
        $regToken = $this->createTeacherToken($regularTeacherId);
        $idxReg = $this->withHeaders([
            'Authorization' => "Bearer {$regToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/class-sessions?start=2026-04-20&end=2026-04-20&per_page=100');
        $idxReg->assertOk();
        $rowReg = collect($idxReg->json('data'))->firstWhere('id', $session->id);
        $this->assertNull($rowReg, 'Regular teacher must NOT see a substituted session');
    }

    public function test_class_sessions_index_prefers_substitute_when_duplicate_scheduled_rows_exist(): void
    {
        [$dirToken, $regularTeacherId, $subTeacherId, $session] = $this->seedSubstituteScenarioWithoutLearningRecord();

        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
        ])->assertOk();

        $substituteRow = Schedule::where('student_course_id', $session->StudentClassID)
            ->whereDate('schedule_date', '2026-04-20')
            ->where('status', 'scheduled')
            ->whereNotNull('original_schedule_id')
            ->firstOrFail();

        // Simulate stale frontend/history data: a newer scheduled row points
        // back to the regular teacher for the same reschedule anchor and slot.
        Schedule::create([
            'student_id' => $substituteRow->student_id,
            'teacher_id' => $regularTeacherId,
            'subject' => $substituteRow->subject,
            'day_of_week' => $substituteRow->day_of_week,
            'start_time' => $substituteRow->start_time,
            'end_time' => $substituteRow->end_time,
            'duration_hours' => $substituteRow->duration_hours,
            'class_type' => $substituteRow->class_type,
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => $substituteRow->branch_id,
            'schedule_date' => $substituteRow->schedule_date,
            'student_course_id' => $substituteRow->student_course_id,
            'original_schedule_id' => $substituteRow->original_schedule_id,
        ]);

        $idx = $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/class-sessions?start=2026-04-20&end=2026-04-20&per_page=100');

        $idx->assertOk();
        $row = collect($idx->json('data'))->firstWhere('id', $session->id);
        $this->assertNotNull($row);
        $this->assertSame($subTeacherId, (int) ($row['teacher_id'] ?? 0));
        $this->assertSame('代課2', $row['teacher_name'] ?? '');
    }

    /** 學習評量頁老師課表：依 GET student-classes 建 classIds；代課-only 課程須列入。 */
    public function test_substitute_teacher_student_classes_index_includes_substitute_course(): void
    {
        [$dirToken, , $subTeacherId, $session] = $this->seedSubstituteScenarioWithoutLearningRecord();
        $courseId = (int) $session->StudentClassID;

        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
        ])->assertOk();

        $subToken = $this->createTeacherToken($subTeacherId);
        $res = $this->withHeaders([
            'Authorization' => "Bearer {$subToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/student-classes?status=active&per_page=200');

        $res->assertOk();
        $ids = collect($res->json('data'))
            ->map(fn ($row) => (int) ($row['id'] ?? $row['ID'] ?? 0))
            ->filter(fn ($id) => $id > 0)
            ->values()
            ->all();
        $this->assertContains($courseId, $ids, 'Substitute-only course should appear in student-classes index for teacher');
    }

    public function test_learning_record_substitute_scope_matches_same_day_start_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-04-27 12:00:00', 'Asia/Taipei'));
        [$regularTeacherId, , $subToken, $regularRecord, $subRecord] = $this->seedSameDayMixedSubstituteLearningRecords();

        $list = $this->withHeaders([
            'Authorization' => "Bearer {$subToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?start_date=2026-04-26&end_date=2026-04-26&per_page=50');
        $list->assertOk();

        $visibleIds = collect($list->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains((int) $regularRecord->id, $visibleIds, '代課老師不應看到同日不同時段的正班評量');
        $this->assertContains((int) $subRecord->id, $visibleIds, '代課老師應看到同日同時段的代課評量');

        $this->withHeaders([
            'Authorization' => "Bearer {$subToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/learning-records/{$regularRecord->id}", [
            'Progress' => '不應可修改',
        ])->assertStatus(403);

        $this->withHeaders([
            'Authorization' => "Bearer {$subToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/learning-records/{$subRecord->id}", [
            'Progress' => '代課老師可修改同時段評量',
        ])->assertOk();

        $this->assertDatabaseHas('LearningRecord', [
            'id' => $subRecord->id,
            'Progress' => '代課老師可修改同時段評量',
        ]);
        $this->assertDatabaseHas('LearningRecord', [
            'id' => $regularRecord->id,
            'TeacherID' => $regularTeacherId,
        ]);
    }

    public function test_learning_record_index_hides_substituted_slot_from_regular_teacher(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-04-27 12:00:00', 'Asia/Taipei'));
        [$regularTeacherId, , , $regularRecord, $subRecord] = $this->seedSameDayMixedSubstituteLearningRecords();
        $regularToken = $this->createTeacherToken($regularTeacherId);

        $list = $this->withHeaders([
            'Authorization' => "Bearer {$regularToken}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?start_date=2026-04-26&end_date=2026-04-26&per_page=50');
        $list->assertOk();

        $visibleIds = collect($list->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains((int) $regularRecord->id, $visibleIds, '正班老師仍應看到自己實際授課時段');
        $this->assertNotContains((int) $subRecord->id, $visibleIds, '已代課時段不應再出現在原老師待填清單');
    }

    /** 智慧排課老師端會帶 teacher_id=自己；不得與「僅代課」之 StudentClass.TeacherID（正班）衝突而漏列。 */
    public function test_teacher_student_classes_index_with_teacher_id_param_includes_substitute_only_course(): void
    {
        [$dirToken, , $subTeacherId, $session] = $this->seedSubstituteScenarioWithoutLearningRecord();
        $courseId = (int) $session->StudentClassID;

        $this->withHeaders([
            'Authorization' => "Bearer {$dirToken}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $subTeacherId,
        ])->assertOk();

        $subToken = $this->createTeacherToken($subTeacherId);
        $res = $this->withHeaders([
            'Authorization' => "Bearer {$subToken}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/student-classes?teacher_id={$subTeacherId}&status=active&per_page=200");

        $res->assertOk();
        $ids = collect($res->json('data'))
            ->map(fn ($row) => (int) ($row['id'] ?? $row['ID'] ?? 0))
            ->filter(fn ($id) => $id > 0)
            ->values()
            ->all();
        $this->assertContains($courseId, $ids);
    }

    /** 歷史堂次（已上）即使代課老師同時段有既有一對一占用，仍應可代課（bypass guard）。 */
    public function test_substitute_allows_past_session_even_when_capacity_would_conflict(): void
    {
        Carbon::setTestNow('2026-04-15 12:00:00');
        try {
            [$dirToken, $regularTeacherId, $subTeacherId, $scId] = $this->seedCapacityConflictScenario();

            $pastSession = ClassSession::create([
                'StudentClassID' => $scId,
                'SessionDate' => '2026-04-12',
                'StartTime' => '16:30',
                'EndTime' => '18:30',
                'Status' => 'attended',
            ]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$dirToken}",
                'Accept' => 'application/json',
            ])->postJson("/api/v1/class-sessions/{$pastSession->id}/substitute", [
                'substitute_teacher_id' => $subTeacherId,
                'reason' => '歷史堂次換代課',
            ]);

            $res->assertOk()
                ->assertJsonFragment(['substitute_teacher_id' => $subTeacherId]);
        } finally {
            Carbon::setTestNow();
        }
    }

    /** 未來堂次遇到容量衝突時，仍應被擋（409），且回傳含 conflicts 明細。 */
    public function test_substitute_future_session_still_blocked_on_capacity_conflict(): void
    {
        Carbon::setTestNow('2026-04-15 12:00:00');
        try {
            [$dirToken, $regularTeacherId, $subTeacherId, $scId] = $this->seedCapacityConflictScenario();

            $futureSession = ClassSession::create([
                'StudentClassID' => $scId,
                'SessionDate' => '2026-04-19',
                'StartTime' => '16:30',
                'EndTime' => '18:30',
                'Status' => 'scheduled',
            ]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$dirToken}",
                'Accept' => 'application/json',
            ])->postJson("/api/v1/class-sessions/{$futureSession->id}/substitute", [
                'substitute_teacher_id' => $subTeacherId,
            ]);

            $res->assertStatus(409)
                ->assertJsonStructure(['message', 'conflicts']);
        } finally {
            Carbon::setTestNow();
        }
    }

    /** 未來堂次無衝突時，代課應正常成功（不誤傷）。 */
    public function test_substitute_future_session_without_conflict_succeeds(): void
    {
        Carbon::setTestNow('2026-04-15 12:00:00');
        try {
            [$dirToken, , $subTeacherId, $scId] = $this->seedCapacityConflictScenario();

            // Remove the conflicting other-student session so substitute teacher has no occupancy
            DB::table('ClassSession')
                ->where('StudentClassID', '!=', $scId)
                ->where('SessionDate', '2026-04-19')
                ->delete();
            DB::table('schedules')
                ->where('schedule_date', '2026-04-19')
                ->delete();

            $futureSession = ClassSession::create([
                'StudentClassID' => $scId,
                'SessionDate' => '2026-04-19',
                'StartTime' => '16:30',
                'EndTime' => '18:30',
                'Status' => 'scheduled',
            ]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$dirToken}",
                'Accept' => 'application/json',
            ])->postJson("/api/v1/class-sessions/{$futureSession->id}/substitute", [
                'substitute_teacher_id' => $subTeacherId,
            ]);

            $res->assertOk()
                ->assertJsonFragment(['substitute_teacher_id' => $subTeacherId]);
        } finally {
            Carbon::setTestNow();
        }
    }

    /** 409 回應應包含 overlap_details 讓 PM/客服可追查來源。 */
    public function test_substitute_conflict_response_contains_overlap_details(): void
    {
        Carbon::setTestNow('2026-04-15 12:00:00');
        try {
            [$dirToken, , $subTeacherId, $scId] = $this->seedCapacityConflictScenario();

            $futureSession = ClassSession::create([
                'StudentClassID' => $scId,
                'SessionDate' => '2026-04-19',
                'StartTime' => '16:30',
                'EndTime' => '18:30',
                'Status' => 'scheduled',
            ]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$dirToken}",
                'Accept' => 'application/json',
            ])->postJson("/api/v1/class-sessions/{$futureSession->id}/substitute", [
                'substitute_teacher_id' => $subTeacherId,
            ]);

            $res->assertStatus(409);
            $json = $res->json();
            $this->assertArrayHasKey('conflicts', $json);
            $this->assertNotEmpty($json['conflicts']);
            $first = $json['conflicts'][0];
            $this->assertArrayHasKey('overlap_details', $first);
            $this->assertNotEmpty($first['overlap_details']);
        } finally {
            Carbon::setTestNow();
        }
    }

    // ──────────────────────────────────────────────────────────

    /**
     * Seed a scenario where the substitute teacher already has a one_on_one student
     * at 16:30-18:30 on 2026-04-19 (and 2026-04-12 in the past), creating a capacity conflict.
     *
     * @return array{0: string, 1: int, 2: int, 3: int}  [dirToken, regularTeacherId, subTeacherId, targetStudentClassId]
     */
    /** #6530: [dirToken, regularTeacherId, poolTeacherId, session, targetCourse] — a count pool whose other teacher teaches physics only. */
    private function seedPoolWithAnotherSubjectsTeacher(): array
    {
        [$dirToken, $regularTeacherId, $subTeacherId, $session] = $this->seedSubstituteScenario();
        $course = StudentClass::findOrFail($session->StudentClassID);
        foreach ([[8301, '國文'], [8302, '物理']] as [$id, $name]) {
            DB::table('Subject')->updateOrInsert(['id' => $id], ['Subject_Name' => $name, 'School_id' => 1, 'Grade_no' => 1]);
        }
        $pool = DB::table('course_packages')->insertGetId([
            'student_id' => $course->StudentID, 'campus_id' => 1, 'name' => 'Two subjects',
            'total_sessions' => 10, 'remaining_sessions' => 10, 'used_sessions' => 0,
            'class_type' => $course->ClassType, 'billing_mode' => 'count', 'enabled' => 1, 'stop' => 0,
        ]);
        $course->forceFill(['PackageID' => $pool, 'SubjectID' => 8301, 'Paid' => 1])->save();
        $target = $course->replicate()->forceFill(['SubjectID' => 8302, 'TeacherID' => $subTeacherId]);
        $target->save();
        DB::table('teacher_subject_levels')->insert(['teacher_id' => $subTeacherId, 'subject_id' => 8302, 'level' => 'elementary']);

        return [$dirToken, $regularTeacherId, $subTeacherId, $session, $target];
    }

    public function test_assigning_the_pools_other_subject_teacher_makes_the_lesson_that_subjects_own_lesson(): void
    {
        [$dirToken, , $poolTeacherId, $session, $target] = $this->seedPoolWithAnotherSubjectsTeacher();
        $headers = ['Authorization' => "Bearer {$dirToken}", 'Accept' => 'application/json'];

        $this->withHeaders($headers)->postJson("/api/v1/class-sessions/{$session->id}/substitute", ['substitute_teacher_id' => $poolTeacherId])
            ->assertOk()->assertJson(['subject_moved' => true, 'new_student_class_id' => (int) $target->ID]);

        $this->assertSame((int) $target->ID, (int) $session->fresh()->StudentClassID);
        $this->assertSame(0, DB::table('schedules')->where('schedule_date', '2026-04-19')->whereNotNull('original_schedule_id')->count(), 'no substitute rows: it is their own lesson now');
        $this->assertDatabaseMissing('Notifications', ['Type' => 'substitute', 'SourceID' => (string) $session->id]);
        $this->assertSame($poolTeacherId, (int) LearningRecord::query()->where('ClassSessionID', $session->id)->value('TeacherID'));
        $this->assertDatabaseHas('class_session_reassignments', ['class_session_id' => $session->id, 'new_student_class_id' => $target->ID]);
        // Nothing to undo as a substitution.
        $this->withHeaders($headers)->postJson("/api/v1/class-sessions/{$session->id}/substitute/undo")->assertStatus(404);
    }

    /** #6534: the refusal is also hit when two contracts were switched by hand, so it must not claim "the other subject". */
    public function test_undo_refused_after_a_contract_move_uses_neutral_wording(): void
    {
        [$dirToken, , $subId, $session] = $this->seedSubstituteScenario();
        $headers = ['Authorization' => "Bearer {$dirToken}", 'Accept' => 'application/json'];

        $this->withHeaders($headers)->postJson("/api/v1/class-sessions/{$session->id}/substitute", ['substitute_teacher_id' => $subId])->assertOk();
        DB::table('class_session_reassignments')->insert([
            'class_session_id' => $session->id, 'old_student_class_id' => $session->StudentClassID,
            'new_student_class_id' => $session->StudentClassID, 'reason' => 'test', 'created_at' => now()->addSecond(),
        ]);

        $res = $this->withHeaders($headers)->postJson("/api/v1/class-sessions/{$session->id}/substitute/undo")->assertStatus(409);
        $this->assertStringNotContainsString('另一科', (string) $res->json('message'));
        $this->assertStringContainsString('科目已被調整過', (string) $res->json('message'));
    }

    /** #6783: keep both lessons. The director can check the conflicting row without guessing which one to cancel. */
    public function test_pool_substitution_links_only_the_existing_non_cancelled_lesson_and_writes_nothing(): void
    {
        [$token, $original, $teacher, $source, $target] = $this->seedPoolWithAnotherSubjectsTeacher();
        $cancelled = $source->replicate()->forceFill(['StudentClassID' => $target->ID, 'Status' => 'cancelled']);
        $cancelled->save();
        $existing = $source->replicate()->forceFill(['StudentClassID' => $target->ID, 'EndTime' => '14:30:00']);
        $existing->save();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/class-sessions/{$source->id}/substitute", ['substitute_teacher_id' => $teacher])
            ->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict')
            ->assertJsonPath('existing_lesson', ['course_id' => (int) $target->ID, 'session_id' => (int) $existing->id])
            ->assertJsonPath('message', '同方案的物理在 2026-04-19 13:00 已有堂次。這次沒有換老師，請先核對原課。');

        $this->assertSame((int) $source->StudentClassID, (int) $source->fresh()->StudentClassID);
        $this->assertSame('scheduled', $existing->fresh()->Status);
        $this->assertSame('cancelled', $cancelled->fresh()->Status);
        $this->assertSame($original, (int) LearningRecord::where('ClassSessionID', $source->id)->value('TeacherID'));
        $this->assertSame(0, DB::table('class_session_reassignments')->where('class_session_id', $source->id)->count());
        $this->assertSame(10, (int) DB::table('course_packages')->where('id', $target->PackageID)->value('remaining_sessions'));
        $this->assertDatabaseMissing('Notifications', ['Type' => 'substitute', 'SourceID' => (string) $source->id]);
    }

    public function test_duplicate_target_rows_open_the_course_without_picking_one_for_the_director(): void
    {
        [$token, , $teacher, $source, $target] = $this->seedPoolWithAnotherSubjectsTeacher();
        foreach (['scheduled', 'leave'] as $status) {
            $source->replicate()->forceFill(['StudentClassID' => $target->ID, 'Status' => $status])->save();
        }
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/class-sessions/{$source->id}/substitute", ['substitute_teacher_id' => $teacher])
            ->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict')
            ->assertJsonPath('existing_lesson', ['course_id' => (int) $target->ID, 'session_id' => null]);
        $this->assertSame((int) $source->StudentClassID, (int) $source->fresh()->StudentClassID);
    }

    public function test_cancelled_target_on_its_own_still_allows_the_original_pool_substitution(): void
    {
        [$token, , $teacher, $source, $target] = $this->seedPoolWithAnotherSubjectsTeacher();
        $cancelled = $source->replicate()->forceFill(['StudentClassID' => $target->ID, 'Status' => 'cancelled']);
        $cancelled->save();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/class-sessions/{$source->id}/substitute", ['substitute_teacher_id' => $teacher])
            ->assertOk()->assertJsonPath('subject_moved', true)->assertJsonMissingPath('existing_lesson');
        $this->assertSame('cancelled', $cancelled->fresh()->Status);
    }

    public function test_a_pool_teacher_with_two_courses_is_refused_with_or_without_a_time_change_and_nothing_is_written(): void
    {
        [$dirToken, , $poolTeacherId, $session, $target] = $this->seedPoolWithAnotherSubjectsTeacher();
        $headers = ['Authorization' => "Bearer {$dirToken}", 'Accept' => 'application/json'];

        DB::table('Subject')->updateOrInsert(['id' => 8303], ['Subject_Name' => '化學', 'School_id' => 1, 'Grade_no' => 1]);
        $target->replicate()->forceFill(['SubjectID' => 8303])->save();
        $this->withHeaders($headers)->postJson("/api/v1/class-sessions/{$session->id}/substitute", [
            'substitute_teacher_id' => $poolTeacherId, 'new_date' => '2026-04-20', 'new_start_time' => '13:00', 'new_end_time' => '15:00',
        ])->assertStatus(422)->assertJsonPath('code', 'lesson_subject_conflict');
        $this->withHeaders($headers)->postJson("/api/v1/class-sessions/{$session->id}/substitute", ['substitute_teacher_id' => $poolTeacherId])
            ->assertStatus(422)->assertJsonPath('code', 'lesson_subject_conflict');

        $this->assertNotSame((int) $target->ID, (int) $session->fresh()->StudentClassID);
        $this->assertSame(0, DB::table('class_session_reassignments')->where('class_session_id', $session->id)->count());
    }

    public function test_a_pool_lesson_that_was_moved_or_is_on_leave_is_not_auto_changed_to_the_other_subject(): void
    {
        [$dirToken, , $poolTeacherId, $session, $target] = $this->seedPoolWithAnotherSubjectsTeacher();
        $course = StudentClass::findOrFail($session->StudentClassID);
        // A lesson dragged onto this slot leaves a live timetable row on the old course.
        Schedule::create([
            'student_id' => $course->StudentID, 'teacher_id' => $course->TeacherID, 'student_course_id' => $course->ID,
            'day_of_week' => 7, 'schedule_date' => '2026-04-19', 'start_time' => '13:00', 'end_time' => '15:00',
            'duration_hours' => 2, 'subject' => '國文', 'class_type' => '1對1', 'branch_id' => 1, 'status' => 'scheduled', 'type' => 'normal',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$dirToken}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/class-sessions/{$session->id}/substitute", ['substitute_teacher_id' => $poolTeacherId])
            ->assertStatus(422)->assertJsonPath('code', 'lesson_subject_conflict');
        $this->assertSame((int) $course->ID, (int) $session->fresh()->StudentClassID);
        $this->assertSame(1, DB::table('schedules')->count());
    }

    private function seedCapacityConflictScenario(): array
    {
        $campusId = 1;

        $director = User::create([
            'LoginName' => 'dir-cap@example.com', 'Name' => '主任Cap', 'PSW' => 'x',
            'type' => 'A', 'phone' => '0900100001', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $dirToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $dirToken, 'expires_at' => now()->addDay()]);

        $regular = User::create([
            'LoginName' => 'regular-cap@example.com', 'Name' => '正班Cap', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900100002', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $regular->id, 'Admin' => 0, 'Approved' => 1]);

        $sub = User::create([
            'LoginName' => 'sub-cap@example.com', 'Name' => '代課Cap', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900100003', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $sub->id, 'Admin' => 0, 'Approved' => 1]);

        // The student whose session we want to substitute
        $studentA = Student::create([
            'name' => '目標學生', 'CampusID' => $campusId, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $scA = StudentClass::create([
            'StudentID' => $studentA->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $regular->id, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 16,
            'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 6, 'UsedSessions' => 2,
            'Charge' => 1600, 'Pay' => 12800, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);

        // Another student already taught by the substitute teacher at the same time slot
        $studentB = Student::create([
            'name' => '占用學生', 'CampusID' => $campusId, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $scB = StudentClass::create([
            'StudentID' => $studentB->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $sub->id, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 16,
            'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 6, 'UsedSessions' => 2,
            'Charge' => 1600, 'Pay' => 12800, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
        // The occupying sessions at the conflicting time
        ClassSession::create([
            'StudentClassID' => $scB->ID, 'SessionDate' => '2026-04-19',
            'StartTime' => '16:30', 'EndTime' => '18:30', 'Status' => 'scheduled',
        ]);
        ClassSession::create([
            'StudentClassID' => $scB->ID, 'SessionDate' => '2026-04-12',
            'StartTime' => '16:30', 'EndTime' => '18:30', 'Status' => 'attended',
        ]);

        return [$dirToken, (int) $regular->id, (int) $sub->id, (int) $scA->ID];
    }

    private function seedSubstituteScenario(): array
    {
        $campusId = 1;

        // Director
        $director = User::create([
            'LoginName' => 'dir-sub@example.com', 'Name' => '主任', 'PSW' => 'x',
            'type' => 'A', 'phone' => '0900000001', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $dirToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $dirToken, 'expires_at' => now()->addDay()]);

        // Regular teacher
        $regular = User::create([
            'LoginName' => 'regular@example.com', 'Name' => '正班老師', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000002', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $regular->id, 'Admin' => 0, 'Approved' => 1]);

        // Substitute teacher
        $sub = User::create([
            'LoginName' => 'sub@example.com', 'Name' => '代課老師', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000003', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $sub->id, 'Admin' => 0, 'Approved' => 1]);

        // Student + Course
        $student = Student::create([
            'name' => '代課測試生', 'CampusID' => $campusId, 'ClassID' => 1,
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
        $lr = LearningRecord::create([
            'StudentClassID' => $sc->ID, 'ClassSessionID' => $session->id,
            'TeacherID' => $regular->id, 'Status' => 'pending', 'Content' => '',
            'SessionDate' => '2026-04-19', 'StartTime' => '13:00', 'EndTime' => '15:00',
        ]);

        return [$dirToken, (int) $regular->id, (int) $sub->id, $session, $lr];
    }

    private function seedSameDayMixedSubstituteLearningRecords(): array
    {
        $campusId = 1;

        $regular = User::create([
            'LoginName' => 'regular-same-day@example.com', 'Name' => '同日正班', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000102', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $regular->id, 'Admin' => 0, 'Approved' => 1]);

        $sub = User::create([
            'LoginName' => 'sub-same-day@example.com', 'Name' => '同日代課', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000103', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $sub->id, 'Admin' => 0, 'Approved' => 1]);
        $subToken = $this->createTeacherToken((int) $sub->id);

        $student = Student::create([
            'name' => '同日多時段測試生', 'CampusID' => $campusId, 'ClassID' => 1,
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

        $regularSession = ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-04-26',
            'StartTime' => '15:00',
            'EndTime' => '17:00',
            'Status' => 'attended',
        ]);
        $subSession = ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-04-26',
            'StartTime' => '20:00',
            'EndTime' => '22:00',
            'Status' => 'completed',
        ]);

        $subAnchor = Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $regular->id,
            'day_of_week' => 7,
            'start_time' => '20:00',
            'end_time' => '22:00',
            'status' => 'rescheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => $campusId,
            'schedule_date' => '2026-04-26',
            'student_course_id' => $sc->ID,
        ]);

        Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $sub->id,
            'day_of_week' => 7,
            'start_time' => '20:00',
            'end_time' => '22:00',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => $campusId,
            'schedule_date' => '2026-04-26',
            'student_course_id' => $sc->ID,
            'original_schedule_id' => $subAnchor->id,
        ]);

        $regularAnchor = Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $regular->id,
            'day_of_week' => 7,
            'start_time' => '15:00',
            'end_time' => '17:00',
            'status' => 'rescheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => $campusId,
            'schedule_date' => '2026-04-26',
            'student_course_id' => $sc->ID,
        ]);

        Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $regular->id,
            'day_of_week' => 7,
            'start_time' => '15:00',
            'end_time' => '17:00',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => $campusId,
            'schedule_date' => '2026-04-26',
            'student_course_id' => $sc->ID,
            'original_schedule_id' => $regularAnchor->id,
        ]);

        $regularRecord = LearningRecord::create([
            'StudentClassID' => $sc->ID,
            'ClassSessionID' => $regularSession->id,
            'TeacherID' => $regular->id,
            'Status' => 'pending',
            'Content' => '',
            'SessionDate' => '2026-04-26',
            'StartTime' => '15:00',
            'EndTime' => '17:00',
        ]);
        $subRecord = LearningRecord::create([
            'StudentClassID' => $sc->ID,
            'ClassSessionID' => $subSession->id,
            'TeacherID' => $regular->id,
            'Status' => 'pending',
            'Content' => '',
            'SessionDate' => '2026-04-26',
            'StartTime' => '20:00',
            'EndTime' => '22:00',
        ]);

        return [(int) $regular->id, (int) $sub->id, $subToken, $regularRecord, $subRecord];
    }

    /**
     * @return array{0: string, 1: int, 2: int, 3: ClassSession}
     */
    private function seedSubstituteScenarioWithoutLearningRecord(): array
    {
        $campusId = 1;

        $director = User::create([
            'LoginName' => 'dir-sub2@example.com', 'Name' => '主任2', 'PSW' => 'x',
            'type' => 'A', 'phone' => '0900000011', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $dirToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $dirToken, 'expires_at' => now()->addDay()]);

        $regular = User::create([
            'LoginName' => 'regular2@example.com', 'Name' => '正班2', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000012', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $regular->id, 'Admin' => 0, 'Approved' => 1]);

        $sub = User::create([
            'LoginName' => 'sub2@example.com', 'Name' => '代課2', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0900000013', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $sub->id, 'Admin' => 0, 'Approved' => 1]);

        $student = Student::create([
            'name' => '代課測無評量', 'CampusID' => $campusId, 'ClassID' => 1,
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
            'StudentClassID' => $sc->ID, 'SessionDate' => '2026-04-20',
            'StartTime' => '14:00', 'EndTime' => '16:00', 'Status' => 'scheduled',
        ]);

        return [$dirToken, (int) $regular->id, (int) $sub->id, $session];
    }

    private function createTeacherToken(int $userId): string
    {
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $userId, 'token' => $token, 'expires_at' => now()->addDay()]);
        return $token;
    }
}
