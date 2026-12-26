<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\SchoolExamPeriod;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLearningPlan;
use App\Models\StudentPlanUnit;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Mcp\McpOAuth;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #6469 x #6223: Director read-only exam_study_plan MCP tool.
 * Synthetic data only; clock frozen at 2026-12-26 10:00:00 Asia/Taipei.
 */
final class ExamStudyPlanPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 26, 10, 0, 0, 'Asia/Taipei'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_resolves_catalogued_school_exam_sessions_review_slot_and_masks_pii(): void
    {
        $campusId = 21;
        $otherCampusId = 22;
        $this->ensureCampus($campusId, '大安測試分校');
        $this->ensureCampus($otherCampusId, '木柵測試分校');

        $director = $this->createUser('D', 'plan_dir', $campusId, admin: 1);
        $teacher = $this->createUser('T', 'plan_teacher', $campusId, name: '陳老師');
        $mathId = DB::table('Subject')->insertGetId(['Subject_Name' => '數學', 'School_id' => 1, 'Grade_no' => 7, 'CampusID' => $campusId]);
        $engId = DB::table('Subject')->insertGetId(['Subject_Name' => '英文', 'School_id' => 1, 'Grade_no' => 7, 'CampusID' => $campusId]);

        $student = $this->createStudent($campusId, '王小明', classId: 7, schoolName: '大安國中', phone: '0912345678', parentName: '王大媽');
        $otherStudent = $this->createStudent($otherCampusId, '王小華', classId: 7, schoolName: '大安國中', phone: '0987654321', parentName: '王大爸');

        SchoolExamPeriod::create([
            'campus_id' => $campusId,
            'school_name' => '大安國中',
            'academic_year' => 115,
            'semester' => 1,
            'seq' => 3,
            'label' => '三次段考',
            'start_date' => '2027-01-14',
            'end_date' => '2027-01-15',
            'grade_ids' => [7, 8],
            'grade_key' => '7,8',
        ]);
        // Other grade must not match.
        SchoolExamPeriod::create([
            'campus_id' => $campusId,
            'school_name' => '大安國中',
            'academic_year' => 115,
            'semester' => 1,
            'seq' => 3,
            'label' => '九年級模擬考',
            'start_date' => '2027-01-05',
            'end_date' => '2027-01-05',
            'grade_ids' => [9],
            'grade_key' => '9',
        ]);

        $mathCourse = $this->createCourse($teacher->id, $student->id, $mathId);
        $engCourse = $this->createCourse($teacher->id, $student->id, $engId);
        $stoppedCourse = $this->createCourse($teacher->id, $student->id, $mathId, stop: 1);

        // 3 active scheduled sessions before 2027-01-14 + 1 leave (excluded) + 1 after exam (excluded from before-exam count).
        foreach (['2026-12-29', '2027-01-05', '2027-01-12'] as $date) {
            ClassSession::create([
                'StudentClassID' => $mathCourse->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00:00',
                'EndTime' => '20:00:00',
                'Status' => 'scheduled',
            ]);
        }
        ClassSession::create([
            'StudentClassID' => $mathCourse->ID,
            'SessionDate' => '2027-01-02',
            'StartTime' => '18:00:00',
            'EndTime' => '20:00:00',
            'Status' => 'leave',
        ]);
        ClassSession::create([
            'StudentClassID' => $mathCourse->ID,
            'SessionDate' => '2027-01-19',
            'StartTime' => '18:00:00',
            'EndTime' => '20:00:00',
            'Status' => 'scheduled',
        ]);

        foreach (['2026-12-30', '2027-01-06'] as $date) {
            ClassSession::create([
                'StudentClassID' => $engCourse->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00:00',
                'EndTime' => '20:00:00',
                'Status' => 'scheduled',
            ]);
        }
        ClassSession::create([
            'StudentClassID' => $stoppedCourse->ID,
            'SessionDate' => '2026-12-28',
            'StartTime' => '18:00:00',
            'EndTime' => '20:00:00',
            'Status' => 'scheduled',
        ]);

        $plan = StudentLearningPlan::create([
            'campus_id' => $campusId,
            'student_id' => $student->id,
            'student_class_id' => $mathCourse->ID,
            'title' => '七上數學三段衝刺',
            'status' => 'active',
            'plan_start' => '2026-12-01',
            'plan_end' => '2027-01-31',
        ]);
        StudentPlanUnit::create([
            'plan_id' => $plan->id,
            'sort_order' => 1,
            'title' => 'Ch3-1 以符號列式',
            'note' => '私密老師備註不可外洩',
            'exam_sequence' => 3,
            'planned_start' => '2026-12-05',
            'planned_end' => '2026-12-10',
            'completed_at' => Carbon::create(2026, 12, 10, 19, 0, 0, 'Asia/Taipei'),
        ]);
        StudentPlanUnit::create([
            'plan_id' => $plan->id,
            'sort_order' => 2,
            'title' => 'Ch3-2 一元一次方程式解法',
            'note' => '另一個私密老師備註',
            'exam_sequence' => 3,
            'planned_start' => '2026-12-15',
            'planned_end' => '2026-12-20',
        ]);
        StudentPlanUnit::create([
            'plan_id' => $plan->id,
            'sort_order' => 3,
            'title' => 'Ch3-3 應用問題',
            'exam_sequence' => 3,
            'planned_start' => '2026-12-28',
            'planned_end' => '2027-01-10',
        ]);

        config(['ai_mcp.enabled' => true, 'ai_mcp.allowed_user_ids' => [$director->id]]);
        $token = $this->mcpToken($director);
        $res = $this->callMcpTool($token, 'exam_study_plan', ['branch_id' => $campusId, 'student_name' => '王小']);

        $this->assertFalse($res['isError']);
        $data = $res['structuredContent'];
        $this->assertSame($campusId, $data['branch_id']);
        $this->assertSame('2026-12-26', $data['as_of_date']);
        $this->assertFalse($data['truncated']);
        $this->assertCount(1, $data['students']);

        $st = $data['students'][0];
        $this->assertSame($student->id, $st['student_id']);
        $this->assertSame("王○明（#{$student->id}）", $st['masked_name']);
        $this->assertSame(7, $st['grade_id']);
        $this->assertTrue($st['school_registered']);
        $this->assertTrue($st['school_catalogued']);
        $this->assertSame('臺北市立大安國民中學', $st['school_name']);
        $this->assertSame('2027-01-14', $st['next_exam_date']);
        $this->assertSame('三次段考', $st['next_exam_label']);
        $this->assertSame(19, $st['next_exam_days_left']);
        $this->assertCount(1, $st['upcoming_exams']);
        $this->assertSame(['missing_learning_plan_for_some_courses'], $st['missing_requirements']);

        // Stopped course excluded; both active courses listed with accurate before-exam session counts.
        $this->assertCount(2, $st['active_courses']);
        $this->assertSame(3, $st['active_courses'][0]['sessions_before_next_exam']);
        $this->assertTrue($st['active_courses'][0]['has_learning_plan']);
        $this->assertSame(2, $st['active_courses'][1]['sessions_before_next_exam']);
        $this->assertFalse($st['active_courses'][1]['has_learning_plan']);

        $this->assertCount(1, $st['study_plans']);
        $p = $st['study_plans'][0];
        $this->assertSame('sessions', $p['schedule_mode']);
        $this->assertSame(3, $p['total_units']);
        $this->assertSame(1, $p['completed_units']);
        $this->assertSame(2, $p['remaining_units']);
        $this->assertSame(1, $p['units_behind']);
        $this->assertSame(0, $p['total_shortfall_sessions']);
        $this->assertCount(1, $p['segments']);
        $seg = $p['segments'][0];
        $this->assertSame('2027-01-14', $seg['exam_date']);
        $this->assertSame(3, $seg['sessions_available']);
        $this->assertSame(2, $seg['teaching_sessions']);
        $this->assertTrue($seg['review_reserved']);
        $this->assertSame('2027-01-12', $seg['review_date']);
        $this->assertSame(0, $seg['shortfall_sessions']);
        $this->assertSame([], $seg['overflow_units']);

        $this->assertCount(2, $p['upcoming_units']);
        $this->assertSame('2026-12-29', $p['upcoming_units'][0]['planned_start']);
        $this->assertSame('2027-01-05', $p['upcoming_units'][1]['planned_start']);

        // Strict PII boundary assertions.
        $serialized = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach (['王小明', '王小華', '陳老師', '0912345678', '王大媽', '私密老師備註不可外洩', '另一個私密老師備註', '九年級模擬考'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $serialized);
        }

        // Cross-campus & missing-identifier validation.
        $cross = $this->callMcpTool($token, 'exam_study_plan', ['branch_id' => $otherCampusId, 'student_id' => $otherStudent->id]);
        $this->assertTrue($cross['isError']);

        $empty = $this->callMcpTool($token, 'exam_study_plan', ['branch_id' => $campusId]);
        $this->assertTrue($empty['isError']);
    }

    public function test_reports_session_shortfall_overflow_and_preserves_manual_unit_dates(): void
    {
        $campusId = 23;
        $this->ensureCampus($campusId, '新店測試分校');
        $director = $this->createUser('D', 'short_dir', $campusId, admin: 1);
        $teacher = $this->createUser('T', 'short_teacher', $campusId, name: '林老師');
        $subjectId = DB::table('Subject')->insertGetId(['Subject_Name' => '理化', 'School_id' => 1, 'Grade_no' => 8, 'CampusID' => $campusId]);
        $student = $this->createStudent($campusId, '張小美', classId: 8, schoolName: '仁愛國中');

        SchoolExamPeriod::create([
            'campus_id' => $campusId,
            'school_name' => '仁愛國中',
            'academic_year' => 115,
            'semester' => 1,
            'seq' => 3,
            'label' => '三次段考',
            'start_date' => '2027-01-10',
            'end_date' => '2027-01-11',
            'grade_ids' => null,
            'grade_key' => 'all',
        ]);

        $course = $this->createCourse($teacher->id, $student->id, $subjectId);
        // Only 1 session available for 2 automatic unfinished units (plus 1 session occupied by a manual unit).
        foreach (['2026-12-28', '2027-01-04'] as $date) {
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00:00',
                'EndTime' => '20:00:00',
                'Status' => 'scheduled',
            ]);
        }

        $plan = StudentLearningPlan::create([
            'campus_id' => $campusId,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'title' => '八上理化',
            'status' => 'active',
            'plan_start' => '2026-12-01',
            'plan_end' => '2027-01-20',
        ]);
        StudentPlanUnit::create([
            'plan_id' => $plan->id,
            'sort_order' => 1,
            'title' => '手動鎖定單元',
            'exam_sequence' => 3,
            'planned_start' => '2026-12-28',
            'planned_end' => '2026-12-28',
            'dates_manual' => true,
        ]);
        StudentPlanUnit::create([
            'plan_id' => $plan->id,
            'sort_order' => 2,
            'title' => '第一自動單元',
            'exam_sequence' => 3,
            'planned_start' => '2026-12-29',
            'planned_end' => '2027-01-02',
        ]);
        $u3 = StudentPlanUnit::create([
            'plan_id' => $plan->id,
            'sort_order' => 3,
            'title' => '第二超額單元',
            'exam_sequence' => 3,
            'planned_start' => '2027-01-03',
            'planned_end' => '2027-01-09',
        ]);

        config(['ai_mcp.enabled' => true, 'ai_mcp.allowed_user_ids' => [$director->id]]);
        $res = $this->callMcpTool($this->mcpToken($director), 'exam_study_plan', [
            'branch_id' => $campusId,
            'student_id' => $student->id,
        ]);

        $this->assertFalse($res['isError']);
        $p = $res['structuredContent']['students'][0]['study_plans'][0];
        $this->assertSame("理化學習計畫（#{$plan->id}）", $p['title']);
        $this->assertSame(1, $p['total_shortfall_sessions']);
        $this->assertFalse($p['segments'][0]['review_reserved']);
        $this->assertSame(1, $p['segments'][0]['shortfall_sessions']);
        $this->assertSame(["第 3 單元（#{$u3->id}）"], $p['segments'][0]['overflow_units']);
        // Manual unit keeps its exact stored date.
        $this->assertTrue($p['upcoming_units'][0]['dates_manual']);
        $this->assertSame('2026-12-28', $p['upcoming_units'][0]['planned_start']);
        $this->assertSame('2027-01-04', $p['upcoming_units'][1]['planned_start']);
    }

    public function test_never_leaks_pii_placed_in_plan_unit_overflow_exam_or_subject_titles(): void
    {
        $campusId = 25;
        $this->ensureCampus($campusId, '木柵測試分校');
        $director = $this->createUser('D', 'pii_dir', $campusId, admin: 1);
        $teacher = $this->createUser('T', 'pii_teacher', $campusId, name: '周老師');
        $customSubjectId = DB::table('Subject')->insertGetId([
            'Subject_Name' => '王小明 0912345678 專班',
            'School_id' => 1,
            'Grade_no' => 8,
            'CampusID' => $campusId,
        ]);
        $student = $this->createStudent($campusId, '王小明', classId: 8, schoolName: '仁愛國中', phone: '0912345678', parentName: '王大媽');

        SchoolExamPeriod::create([
            'campus_id' => $campusId,
            'school_name' => '仁愛國中',
            'academic_year' => 115,
            'semester' => 1,
            'seq' => 3,
            'label' => '王小明 0912345678 自訂段考',
            'start_date' => '2027-01-12',
            'end_date' => '2027-01-13',
            'grade_ids' => null,
            'grade_key' => 'all',
        ]);

        $course = $this->createCourse($teacher->id, $student->id, $customSubjectId);
        ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2027-01-05',
            'StartTime' => '18:00:00',
            'EndTime' => '20:00:00',
            'Status' => 'scheduled',
        ]);

        $plan = StudentLearningPlan::create([
            'campus_id' => $campusId,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'title' => '王小明 0912345678 衝刺計畫',
            'status' => 'active',
            'plan_start' => '2026-12-01',
            'plan_end' => '2027-01-20',
        ]);
        $u1 = StudentPlanUnit::create([
            'plan_id' => $plan->id,
            'sort_order' => 1,
            'title' => '王小明 0912345678 第一單元',
            'exam_sequence' => 3,
            'planned_start' => '2026-12-28',
            'planned_end' => '2027-01-05',
        ]);
        $u2 = StudentPlanUnit::create([
            'plan_id' => $plan->id,
            'sort_order' => 2,
            'title' => '王小明 0912345678 超額單元',
            'exam_sequence' => 3,
            'planned_start' => '2027-01-06',
            'planned_end' => '2027-01-11',
        ]);

        config(['ai_mcp.enabled' => true, 'ai_mcp.allowed_user_ids' => [$director->id]]);
        $res = $this->callMcpTool($this->mcpToken($director), 'exam_study_plan', [
            'branch_id' => $campusId,
            'student_id' => $student->id,
        ]);

        $this->assertFalse($res['isError']);
        $st = $res['structuredContent']['students'][0];
        $this->assertSame('第 3 次段考', $st['next_exam_label']);
        $this->assertSame('第 3 次段考', $st['upcoming_exams'][0]['label']);
        $this->assertSame("科目（#{$customSubjectId}）", $st['active_courses'][0]['subject_name']);

        $p = $st['study_plans'][0];
        $this->assertSame("科目（#{$customSubjectId}）學習計畫（#{$plan->id}）", $p['title']);
        $this->assertSame('第 3 次段考', $p['segments'][0]['exam_label']);
        $this->assertSame(["第 2 單元（#{$u2->id}）"], $p['segments'][0]['overflow_units']);
        $this->assertSame(["第 1 單元（#{$u1->id}）", "第 2 單元（#{$u2->id}）"], array_column($p['upcoming_units'], 'title'));

        $allText = json_encode($res, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach (['王小明', '0912345678', '王大媽', '周老師', '自訂段考', '衝刺計畫', '專班', '第一單元', '超額單元'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $allText);
        }
    }

    public function test_hides_uncatalogued_school_free_text_and_reports_missing_requirements_honestly(): void
    {
        $campusId = 24;
        $this->ensureCampus($campusId, '興隆測試分校');
        $director = $this->createUser('D', 'miss_dir', $campusId, admin: 1);

        $freeTextStudent = $this->createStudent($campusId, '李小強', classId: 7, schoolName: '私密校名備註 0911222333');
        $noSchoolStudent = $this->createStudent($campusId, '李小芬', classId: 7, schoolName: '');

        config(['ai_mcp.enabled' => true, 'ai_mcp.allowed_user_ids' => [$director->id]]);
        $token = $this->mcpToken($director);

        $res = $this->callMcpTool($token, 'exam_study_plan', ['branch_id' => $campusId, 'student_name' => '李小']);
        $this->assertFalse($res['isError']);
        $data = $res['structuredContent'];
        $this->assertCount(2, $data['students']);

        $byId = collect($data['students'])->keyBy('student_id');
        $s1 = $byId[$freeTextStudent->id];
        $this->assertTrue($s1['school_registered']);
        $this->assertFalse($s1['school_catalogued']);
        $this->assertNull($s1['school_name']);
        $this->assertContains('school_not_catalogued', $s1['missing_requirements']);
        $this->assertContains('no_exam_period_registered', $s1['missing_requirements']);
        $this->assertContains('no_active_courses', $s1['missing_requirements']);

        $s2 = $byId[$noSchoolStudent->id];
        $this->assertFalse($s2['school_registered']);
        $this->assertFalse($s2['school_catalogued']);
        $this->assertNull($s2['school_name']);
        $this->assertContains('missing_school_name', $s2['missing_requirements']);
        $this->assertNull($s2['next_exam_date']);

        $serialized = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('私密校名備註', $serialized);
        $this->assertStringNotContainsString('0911222333', $serialized);
    }

    private function ensureCampus(int $id, string $name): void
    {
        if (!Campus::query()->whereKey($id)->exists()) {
            CampusFactory::new()->create(['id' => $id, 'name' => $name]);
        }
    }

    private function createUser(string $type, string $login, int $campusId, int $admin = 0, ?string $name = null): User
    {
        $user = User::create([
            'LoginName' => $login . '@example.com',
            'Name' => $name ?? $login,
            'PSW' => password_hash('pw-secret', PASSWORD_BCRYPT),
            'type' => $type,
            'phone' => '0900000000',
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['UserID' => $user->id, 'CampusID' => $campusId, 'Admin' => $admin, 'Approved' => 1]);

        return $user;
    }

    private function createStudent(
        int $campusId,
        string $name,
        int $classId = 7,
        string $schoolName = '',
        string $phone = '',
        string $parentName = '',
    ): Student {
        return Student::create([
            'name' => $name,
            'CampusID' => $campusId,
            'ClassID' => $classId,
            'SchoolName' => $schoolName,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
            'Phone' => $phone,
            'parent_name' => $parentName,
        ]);
    }

    private function createCourse(int $teacherId, int $studentId, int $subjectId, int $stop = 0): StudentClass
    {
        return StudentClass::create([
            'TeacherID' => $teacherId,
            'StudentID' => $studentId,
            'ClassType' => 'one_on_one',
            'GradeID' => 7,
            'SubjectID' => $subjectId,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-12-01',
            'TotalHours' => 16,
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 6,
            'UsedSessions' => 2,
            'Charge' => 500,
            'Pay' => 4000,
            'Paid' => 1,
            'Rate' => 500,
            'Stop' => $stop,
            'MDate' => now(),
            'ScheduleMode' => 'count',
        ]);
    }

    private function mcpToken(User $user): string
    {
        $plain = 'mcp-plan-' . Str::random(24);
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $plain,
            'scope' => McpOAuth::SCOPE,
            'device_label' => 'AI 連線',
            'expires_at' => now()->addHour(),
        ]);

        return $plain;
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function callMcpTool(string $token, string $name, array $arguments): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ], ['Authorization' => 'Bearer ' . $token])->assertOk()->json('result');
    }
}
