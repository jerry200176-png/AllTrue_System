<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\ExceptionWorkflow;
use App\Models\Invoice;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Mcp\McpOAuth;
use App\Services\StaffReads\PersonNameMasker;
use App\Services\StaffReads\StudentNameMasker;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #6223 / FSD-2026-12-15-MCP-MASKED-STUDENT:
 * Verifies student_snapshot, leave_and_makeup_list, billing_status_lookup:
 * masked names, zero contact/bank PII, #5187 pending != paid, campus & role guards.
 */
final class DirectorMaskedStudentToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_name_masker_handles_chinese_ascii_and_blank_names(): void
    {
        $this->assertSame('王○明（#101）', StudentNameMasker::mask('王小明', 101));
        $this->assertSame('王○（#102）', StudentNameMasker::mask('王明', 102));
        $this->assertSame('歐○○德（#103）', StudentNameMasker::mask('歐陽修德', 103));
        $this->assertSame('○（#104）', StudentNameMasker::mask('王', 104));
        $this->assertSame('A***（#105）', StudentNameMasker::mask('Amy Lin', 105));
        $this->assertSame('學生（#106）', StudentNameMasker::mask('   ', 106));
    }

    public function test_teacher_labels_require_a_joined_teacher_and_do_not_invent_an_id(): void
    {
        $this->assertSame('A***（#105）', PersonNameMasker::teacher('Amy Lin', 105));
        $this->assertSame('王○（#102）', PersonNameMasker::teacher('王明', 102));
        $this->assertSame('歐○○德（#103）', PersonNameMasker::teacher('歐陽修德', 103));
        $this->assertSame('○（#104）', PersonNameMasker::teacher('王', 104));
        $this->assertSame('老師（#106）', PersonNameMasker::teacher('   ', 106));
        $this->assertSame('老師（#107）', PersonNameMasker::teacher(null, 107));
        $this->assertSame('未指定老師', PersonNameMasker::teacher(null, null, '未指定老師'));
        $this->assertSame('', PersonNameMasker::teacher('測試原名', null));
        $this->assertSame('', PersonNameMasker::teacher('測試原名', 0));
    }

    public function test_student_snapshot_masks_name_and_never_leaks_contact_or_bank_pii(): void
    {
        $campusId = 15;
        $otherCampusId = 16;
        $this->ensureCampus($campusId, '大安分校');
        $this->ensureCampus($otherCampusId, '木柵分校');

        $director = $this->createUser('D', 'snap_daan', $campusId, admin: 1);
        $teacher = $this->createUser('T', 'snap_teacher', $campusId, name: '陳老師');
        $subjectId = DB::table('Subject')->insertGetId(['Subject_Name' => '數學', 'School_id' => 1, 'Grade_no' => 1, 'CampusID' => $campusId]);

        $student = $this->createStudent($campusId, '王小明', phone: '0912345678', parentName: '王大媽');
        $otherStudent = $this->createStudent($otherCampusId, '王小華', phone: '0987654321', parentName: '王大爸');

        $course = $this->createCourse($teacher->id, $student->id, $subjectId, paid: 0, remaining: 6);
        $today = Carbon::today('Asia/Taipei');

        ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => $today->copy()->addDay()->toDateString(),
            'StartTime' => '18:00:00',
            'EndTime' => '20:00:00',
            'Status' => 'scheduled',
        ]);
        ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => $today->copy()->subDays(2)->toDateString(),
            'StartTime' => '18:00:00',
            'EndTime' => '20:00:00',
            'Status' => 'leave',
        ]);

        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $course->ID,
            'IssueDate' => $today->toDateString(),
            'DueDate' => $today->copy()->addDays(7)->toDateString(),
            'TotalAmount' => 4800,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
            'Note' => '',
            'billing_period' => $today->format('Y-m'),
        ]);
        PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $course->ID,
            'InvoiceID' => $invoice->id,
            'billing_period' => $today->format('Y-m'),
            'reported_by_name' => '秘密匯款人',
            'payment_date' => $today->toDateString(),
            'payment_method' => 'transfer',
            'reported_amount' => 4800,
            'account_last5' => '99887',
            'note' => '秘密備註內容',
            'report_token_hash' => hash('sha256', Str::random(16)),
            'token_expires_at' => now()->addDays(7),
            'status' => 'pending',
        ]);

        $token = $this->mcpToken($director);
        $res = $this->callMcpTool($token, 'student_snapshot', ['branch_id' => $campusId, 'student_name' => '王小']);

        $this->assertFalse($res['isError']);
        $data = $res['structuredContent'];
        $this->assertCount(1, $data['students']);
        $st = $data['students'][0];
        $this->assertSame($student->id, $st['student_id']);
        $this->assertSame("王○明（#{$student->id}）", $st['masked_name']);
        $this->assertCount(1, $st['active_courses']);
        $this->assertFalse($st['active_courses'][0]['paid_confirmed']);
        $this->assertTrue($st['active_courses'][0]['has_pending_payment_report']);
        $this->assertSame(6, $st['active_courses'][0]['remaining_sessions']);
        $this->assertCount(1, $st['upcoming_sessions']);
        $teacherLabel = "陳○師（#{$teacher->id}）";
        $this->assertSame([$teacherLabel, $teacherLabel], [
            $st['active_courses'][0]['teacher_name'], $st['upcoming_sessions'][0]['teacher_name'],
        ]);
        $this->assertSame($data, json_decode($res['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('陳老師', $res['content'][0]['text']);
        $this->assertCount(1, $st['recent_leaves']);
        $this->assertSame(1, $st['billing_summary']['unpaid_invoices']);
        $this->assertSame(1, $st['billing_summary']['pending_payment_reports']);
        $this->assertSame(4800, $st['billing_summary']['unpaid_amount']);

        // Strict PII boundary assertions.
        $serialized = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach (['王小明', '王小華', '0912345678', '王大媽', '秘密匯款人', '99887', '秘密備註內容'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $serialized);
        }

        // Cross-campus & missing-identifier validation.
        $cross = $this->callMcpTool($token, 'student_snapshot', ['branch_id' => $otherCampusId, 'student_id' => $otherStudent->id]);
        $this->assertTrue($cross['isError']);

        $empty = $this->callMcpTool($token, 'student_snapshot', ['branch_id' => $campusId]);
        $this->assertTrue($empty['isError']);
    }

    public function test_leave_and_makeup_list_categorizes_and_masks_leaves(): void
    {
        $campusId = 15;
        $otherCampusId = 16;
        $this->ensureCampus($campusId, '大安分校');
        $this->ensureCampus($otherCampusId, '木柵分校');

        $director = $this->createUser('D', 'leave_daan', $campusId, admin: 1);
        $teacher = $this->createUser('T', 'leave_teacher', $campusId, name: '林老師');
        $subjectId = DB::table('Subject')->insertGetId(['Subject_Name' => '英文', 'School_id' => 1, 'Grade_no' => 1, 'CampusID' => $campusId]);
        $student = $this->createStudent($campusId, '李美玲');
        $course = $this->createCourse($teacher->id, $student->id, $subjectId, paid: 1, remaining: 4);

        $today = Carbon::today('Asia/Taipei');
        $s1 = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => $today->toDateString(),
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => SessionStatus::LEAVE_REQUESTED,
        ]);
        $s2 = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => $today->copy()->addDay()->toDateString(),
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => SessionStatus::LEAVE_REQUESTED,
        ]);
        $s3 = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => $today->copy()->addDays(2)->toDateString(),
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'leave',
        ]);
        ExceptionWorkflow::create([
            'source_key' => 'leave-test-' . $s2->id,
            'campus_id' => $campusId,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $s2->id,
            'type' => 'student_leave',
            'status' => ExceptionWorkflow::TEACHER_PENDING,
        ]);

        $case = ExceptionWorkflow::create([
            'source_key' => 'leave-test-' . $s1->id,
            'campus_id' => $campusId,
            'student_id' => $student->id,
            'student_class_id' => $course->ID,
            'class_session_id' => $s1->id,
            'type' => 'student_leave',
            'status' => 'open',
        ]);

        $token = $this->mcpToken($director);
        $res = $this->callMcpTool($token, 'leave_and_makeup_list', ['branch_id' => $campusId]);
        $this->assertFalse($res['isError']);
        $data = $res['structuredContent'];
        $this->assertSame(['leave_requested' => 1, 'teacher_pending' => 1, 'needs_makeup' => 1], $data['counts']);
        $this->assertCount(3, $data['items']);
        $this->assertSame(array_fill(0, 3, "林○師（#{$teacher->id}）"), array_column($data['items'], 'teacher_name'));
        $this->assertSame($data, json_decode($res['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('林老師', $res['content'][0]['text']);
        $this->assertSame("李○玲（#{$student->id}）", $data['items'][0]['masked_name']);
        $this->assertStringNotContainsString('李美玲', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        // A case the director can act on links to itself; the others open the roll-call page, never a bare path.
        $this->assertStringEndsWith("/?page=director&section=exception-workflows&workflow_id={$case->id}&branch_id={$campusId}", $data['items'][0]['link']);
        $this->assertStringEndsWith('/?app_page=attendance', $data['items'][1]['link']);
        $this->assertStringEndsWith('/?app_page=attendance', $data['items'][2]['link']);
        $this->assertStringEndsWith('/?app_page=calendar', $data['links']['calendar']);

        // Status filter returns only matching items while keeping full counts.
        $filtered = $this->callMcpTool($token, 'leave_and_makeup_list', ['branch_id' => $campusId, 'status' => 'teacher_pending']);
        $this->assertFalse($filtered['isError']);
        $this->assertCount(1, $filtered['structuredContent']['items']);
        $this->assertSame('teacher_pending', $filtered['structuredContent']['items'][0]['category']);

        // Cross-campus blocked.
        $cross = $this->callMcpTool($token, 'leave_and_makeup_list', ['branch_id' => $otherCampusId]);
        $this->assertTrue($cross['isError']);
    }

    public function test_billing_status_lookup_enforces_5187_pending_is_not_paid_and_excludes_estimates(): void
    {
        $campusId = 15;
        $otherCampusId = 16;
        $this->ensureCampus($campusId, '大安分校');
        $this->ensureCampus($otherCampusId, '木柵分校');

        $director = $this->createUser('D', 'bill_daan', $campusId, admin: 1);
        $teacher = $this->createUser('T', 'bill_teacher', $campusId, name: '張老師');
        $subjectId = DB::table('Subject')->insertGetId(['Subject_Name' => '物理', 'School_id' => 1, 'Grade_no' => 1, 'CampusID' => $campusId]);
        $studentA = $this->createStudent($campusId, '陳志豪');
        $studentB = $this->createStudent($campusId, '張怡君');
        $courseA = $this->createCourse($teacher->id, $studentA->id, $subjectId, paid: 1, remaining: 4);
        $courseB = $this->createCourse($teacher->id, $studentB->id, $subjectId, paid: 0, remaining: 4);
        $period = '2026-12';

        // 1. Confirmed paid invoice.
        Invoice::create([
            'StudentID' => $studentA->id, 'StudentClassID' => $courseA->ID, 'IssueDate' => '2026-12-01', 'DueDate' => '2026-12-10',
            'TotalAmount' => 5000, 'PaidAmount' => 5000, 'Status' => 'paid', 'Note' => '', 'billing_period' => $period,
        ]);
        // 2. Unpaid invoice WITH pending payment report -> MUST be pending_reconciliation, NOT paid (#5187).
        $pendingInv = Invoice::create([
            'StudentID' => $studentB->id, 'StudentClassID' => $courseB->ID, 'IssueDate' => '2026-12-02', 'DueDate' => '2026-12-12',
            'TotalAmount' => 3000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'Note' => '', 'billing_period' => $period,
        ]);
        PaymentReport::create([
            'StudentID' => $studentB->id, 'StudentClassID' => $courseB->ID, 'InvoiceID' => $pendingInv->id, 'billing_period' => $period,
            'reported_by_name' => '張媽媽', 'payment_date' => '2026-12-05', 'payment_method' => 'transfer',
            'reported_amount' => 3000, 'account_last5' => '12345',
            'report_token_hash' => hash('sha256', Str::random(16)),
            'token_expires_at' => now()->addDays(7),
            'status' => 'pending',
        ]);
        // 3. Second truly unpaid invoice for SAME studentB -> must remain unpaid, NOT tainted by pendingInv's report.
        Invoice::create([
            'StudentID' => $studentB->id, 'StudentClassID' => $courseB->ID, 'IssueDate' => '2026-12-03', 'DueDate' => '2026-12-15',
            'TotalAmount' => 2000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'Note' => '', 'billing_period' => $period,
        ]);
        // 4. Estimate and void invoices -> MUST be excluded completely.
        Invoice::create([
            'StudentID' => $studentA->id, 'StudentClassID' => $courseA->ID, 'IssueDate' => '2026-12-04', 'DueDate' => '2026-12-20',
            'TotalAmount' => 9999, 'PaidAmount' => 0, 'Status' => Invoice::STATUS_ESTIMATE, 'Note' => '', 'billing_period' => $period,
        ]);
        Invoice::create([
            'StudentID' => $studentA->id, 'StudentClassID' => $courseA->ID, 'IssueDate' => '2026-12-04', 'DueDate' => '2026-12-20',
            'TotalAmount' => 8888, 'PaidAmount' => 0, 'Status' => 'void', 'Note' => '', 'billing_period' => $period,
        ]);

        $token = $this->mcpToken($director);
        $res = $this->callMcpTool($token, 'billing_status_lookup', ['branch_id' => $campusId, 'billing_period' => $period]);
        $this->assertFalse($res['isError']);
        $data = $res['structuredContent'];
        $this->assertSame(['paid' => 1, 'pending_reconciliation' => 1, 'unpaid' => 1], $data['counts']);
        $this->assertSame(['total_amount' => 10000, 'paid_amount' => 5000, 'unpaid_amount' => 5000], $data['totals']);

        $serialized = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach (['陳志豪', '張怡君', '張媽媽', '12345'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $serialized);
        }

        // Cross-campus blocked.
        $cross = $this->callMcpTool($token, 'billing_status_lookup', ['branch_id' => $otherCampusId, 'billing_period' => $period]);
        $this->assertTrue($cross['isError']);
    }

    public function test_billing_status_lookup_reports_settled_amount_when_month_settles_lower_6984(): void
    {
        $campusId = 15;
        $this->ensureCampus($campusId, '大安分校');
        $director = $this->createUser('D', 'bill_settle', $campusId, admin: 1);
        $teacher = $this->createUser('T', 'bill_settle_t', $campusId, name: '張老師');
        $subjectId = DB::table('Subject')->insertGetId(['Subject_Name' => '物理', 'School_id' => 1, 'Grade_no' => 1, 'CampusID' => $campusId]);
        $student = $this->createStudent($campusId, '陳志豪');
        $course = $this->createCourse($teacher->id, $student->id, $subjectId, paid: 0, remaining: 0);
        $course->update(['ScheduleMode' => 'date', 'StartDate' => '2026-07-01', 'EndDate' => '2026-07-31', 'Charge' => 6000, 'Rate' => 1500]);
        foreach ([1, 2, 3] as $day) {
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => sprintf('2026-07-%02d', $day),
                'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended', 'Note' => '',
            ]);
        }
        Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-07-17', 'DueDate' => '2026-07-17',
            'TotalAmount' => 6000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'Note' => '', 'billing_period' => '2026-07',
        ]);

        $res = $this->callMcpTool($this->mcpToken($director), 'billing_status_lookup', ['branch_id' => $campusId, 'billing_period' => '2026-07']);
        $this->assertFalse($res['isError']);
        $data = $res['structuredContent'];
        $this->assertSame(['total_amount' => 4500, 'paid_amount' => 0, 'unpaid_amount' => 4500], $data['totals']);
        $this->assertSame(4500, $data['items'][0]['total_amount']);
    }

    public function test_teacher_cannot_call_new_director_student_tools(): void
    {
        $campusId = 15;
        $this->ensureCampus($campusId, '大安分校');
        $teacher = $this->createUser('T', 'masked_teacher_denied', $campusId);
        config(['ai_mcp.enabled' => true, 'ai_mcp.allowed_user_ids' => [$teacher->id]]);
        $token = $this->mcpToken($teacher);

        $listed = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer ' . $token])
            ->assertOk()
            ->json('result.tools');
        $this->assertSame(['whoami', 'search_help', 'my_reports'], array_column($listed, 'name'));

        foreach (['student_snapshot', 'leave_and_makeup_list', 'billing_status_lookup', 'exam_study_plan', 'director_secretary'] as $tool) {
            $resp = $this->postJson('/mcp', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => ['branch_id' => $campusId]],
            ], ['Authorization' => 'Bearer ' . $token]);
            $this->assertSame(-32602, $resp->json('error.code'), $tool);
        }
    }

    private function ensureCampus(int $id, string $name): void
    {
        if (!Campus::query()->whereKey($id)->exists()) {
            DB::table('Campus')->insert(['id' => $id, 'name' => $name]);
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

    private function createStudent(int $campusId, string $name, string $phone = '', string $parentName = ''): Student
    {
        return Student::create([
            'name' => $name,
            'CampusID' => $campusId,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
            'Phone' => $phone,
            'parent_name' => $parentName,
        ]);
    }

    private function createCourse(int $teacherId, int $studentId, int $subjectId, int $paid = 1, int $remaining = 4): StudentClass
    {
        return StudentClass::create([
            'TeacherID' => $teacherId,
            'StudentID' => $studentId,
            'ClassType' => 'one_on_one',
            'GradeID' => 1,
            'SubjectID' => $subjectId,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => Carbon::today('Asia/Taipei')->subDays(7)->toDateString(),
            'TotalHours' => 16,
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => $remaining,
            'UsedSessions' => 0,
            'Charge' => 500,
            'Pay' => $paid ? 4000 : 0,
            'Paid' => $paid,
            'Rate' => 500,
            'Stop' => 0,
            'MDate' => now(),
            'ScheduleMode' => 'count',
        ]);
    }

    private function mcpToken(User $user): string
    {
        $plain = 'mcp-masked-' . Str::random(24);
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
