<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Mcp\McpOAuth;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** #6223 director AI upgrade: director_briefing and find_available_slots (zero student PII, strict campus scope). */
final class DirectorBriefingAndSlotsToolTest extends TestCase
{
    use RefreshDatabase;

    public function test_director_briefing_returns_campus_summary_and_links_without_student_pii(): void
    {
        $campusId = 15;
        $otherCampusId = 16;
        $this->ensureCampus($campusId, '大安分校');
        $this->ensureCampus($otherCampusId, '木柵分校');

        $director = $this->createUser('D', 'briefing_daan', $campusId, admin: 1);
        $teacher = $this->createUser('T', 'briefing_teacher', $campusId, name: '林老師');
        $student = $this->createStudent($campusId, '敏感學生全名測試');
        $course = $this->createCourse($teacher->id, $student->id, paid: 0);
        Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => now()->toDateString(),
            'TotalAmount' => 500, 'PaidAmount' => 0, 'Status' => 'unpaid', 'Note' => '']);
        $this->createCourse($teacher->id, $student->id, paid: 1); // paid by the old flag only: 需核對, not 未繳

        $today = Carbon::today('Asia/Taipei')->toDateString();
        ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => $today,
            'StartTime' => '18:00:00',
            'EndTime' => '20:00:00',
            'Status' => 'scheduled',
        ]);

        $token = $this->mcpToken($director);
        $res = $this->callMcpTool($token, 'director_briefing', ['branch_id' => $campusId]);

        $this->assertFalse($res['isError']);
        $data = $res['structuredContent'];
        $this->assertSame($campusId, $data['branch_id']);
        $this->assertSame($today, $data['date']);
        $this->assertSame(1, $data['today_roll_call']['roll_call_total']);
        $this->assertSame(1, $data['today_roll_call']['pending']);
        $this->assertGreaterThanOrEqual(1, $data['sessions_next_7d']);
        $this->assertSame(1, $data['unpaid_bills']);
        $this->assertSame(0, $data['awaiting_confirmation_bills']);
        // A connection may keep the pre-#6680 tools/list. Its required integer must still validate.
        $this->assertSame($data['unpaid_bills'], $data['unpaid_active_courses']);
        $this->assertStringContainsString('清單的列數', $data['billing_count_note']);
        $this->assertStringNotContainsString('帳單筆數', $data['billing_count_note']);
        $this->assertStringEndsWith('/?app_page=attendance', $data['links']['attendance']);
        $this->assertStringEndsWith('/?app_page=calendar', $data['links']['calendar']);
        $this->assertStringEndsWith('/?app_page=tuition-collect', $data['links']['billing']);
        $this->assertStringEndsWith('/?app_page=course-mgmt', $data['links']['courses']);

        // Zero student PII leaks anywhere in the briefing payload.
        $serialized = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('敏感學生全名測試', $serialized);

        // Cross-campus briefing is denied (fail closed).
        $denied = $this->callMcpTool($token, 'director_briefing', ['branch_id' => $otherCampusId]);
        $this->assertTrue($denied['isError']);
    }

    public function test_finding_slots_does_not_repeat_queries_per_teacher_or_include_the_overflow_teacher(): void
    {
        $this->ensureCampus(15, '大安分校');
        $director = $this->createUser('D', 'slot_batch', 15, admin: 1);
        $token = $this->mcpToken($director);
        $date = '2026-12-17';
        $ids = [];
        foreach (range(1, 26) as $number) {
            $label = sprintf('範例%02d', $number);
            $teacher = $this->createUser('T', 'slot_teacher_'.$number, 15, name: $label);
            $ids[] = $teacher->id;
            if ($number === 26 || $number % 5 === 0) {
                continue;
            }
            $student = $this->createStudent(15, '範例學生'.$number);
            $course = $this->createCourse($teacher->id, $student->id, paid: 1);
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '14:00:00', 'EndTime' => '15:00:00', 'Status' => 'scheduled',
            ]);
        }

        $lookup = function (string $name) use ($token, $date): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $response = $this->callMcpTool($token, 'find_available_slots', [
                    'branch_id' => 15, 'date' => $date, 'teacher_name' => $name,
                    'start_time' => '14:00', 'end_time' => '16:00',
                ]);
                $this->assertFalse($response['isError']);

                return [$response['structuredContent'], count(DB::getQueryLog())];
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        };

        foreach ([false, true] as $v2) {
            config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_15' => $v2]]);
            [$one, $cost] = $lookup('範例01');
            [$all, $total] = $lookup('範例');
            $this->assertFalse($one['truncated']);
            $this->assertTrue($all['truncated']);
            $this->assertCount(25, $all['teachers']);
            $byId = array_column($all['teachers'], null, 'teacher_id');
            $this->assertSame($one['teachers'][0], $byId[$ids[0]]);
            $this->assertArrayNotHasKey($ids[25], $byId);
            $this->assertSame([$ids[4], $ids[9], $ids[14], $ids[19], $ids[24]], array_column(
                array_filter($all['teachers'], static fn ($teacher) => $teacher['window_available']), 'teacher_id'
            ));
            $this->assertLessThanOrEqual($cost, $total, 'The same sources must be read once for the whole set');
        }
        [$absent] = $lookup('沒有符合的老師');
        $this->assertSame([], $absent['teachers']);
        $this->assertFalse($absent['truncated']);
    }

    public function test_find_available_slots_computes_free_windows_respects_cross_campus_busy_and_hides_pii(): void
    {
        $campusA = 15;
        $campusB = 16;
        $this->ensureCampus($campusA, '大安分校');
        $this->ensureCampus($campusB, '木柵分校');

        $director = $this->createUser('D', 'slots_daan', $campusA, admin: 1);
        $teacherBusy = $this->createUser('T', 'slots_t1', $campusA, name: '張老師');
        UserCampus::create(['UserID' => $teacherBusy->id, 'CampusID' => $campusB, 'Admin' => 0, 'Approved' => 1]);
        $teacherFree = $this->createUser('T', 'slots_t2', $campusA, name: '王老師');

        $targetDate = Carbon::today('Asia/Taipei')->addDays(3)->toDateString();

        // 張老師 teaches at campusA 14:00-16:00 AND at campusB 18:00-20:00 (cross-campus physical busy).
        $studentA = $this->createStudent($campusA, '機密學生甲');
        $courseA = $this->createCourse($teacherBusy->id, $studentA->id, paid: 1);
        ClassSession::create([
            'StudentClassID' => $courseA->ID,
            'SessionDate' => $targetDate,
            'StartTime' => '14:00:00',
            'EndTime' => '16:00:00',
            'Status' => 'scheduled',
        ]);

        $studentB = $this->createStudent($campusB, '機密跨校生乙');
        $courseB = $this->createCourse($teacherBusy->id, $studentB->id, paid: 1);
        ClassSession::create([
            'StudentClassID' => $courseB->ID,
            'SessionDate' => $targetDate,
            'StartTime' => '18:00:00',
            'EndTime' => '20:00:00',
            'Status' => 'scheduled',
        ]);

        $token = $this->mcpToken($director);

        // Query specific teacher across requested 14:00-16:00 window -> window_available = false; free windows exclude 14-16 & 18-20.
        $res = $this->callMcpTool($token, 'find_available_slots', [
            'branch_id' => $campusA,
            'date' => $targetDate,
            'teacher_name' => '張老師',
            'start_time' => '14:00',
            'end_time' => '16:00',
        ]);
        $this->assertFalse($res['isError']);
        $data = $res['structuredContent'];
        $this->assertSame('14:00-16:00', $data['requested_window']);
        $this->assertCount(1, $data['teachers']);
        $zhang = $data['teachers'][0];
        $this->assertSame("張○師（#{$teacherBusy->id}）", $zhang['teacher_name']);
        $this->assertSame($data, json_decode($res['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('張老師', $res['content'][0]['text']);
        $this->assertFalse($zhang['window_available']);
        $this->assertSame([
            ['start_time' => '09:00', 'end_time' => '14:00'],
            ['start_time' => '16:00', 'end_time' => '18:00'],
            ['start_time' => '20:00', 'end_time' => '21:30'],
        ], $zhang['free_windows']);

        // Cross-campus slot is flagged same_campus=false with remaining_capacity=0 and no student/campus leak.
        $serialized = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('機密學生甲', $serialized);
        $this->assertStringNotContainsString('機密跨校生乙', $serialized);
        $crossSlot = collect($zhang['busy_slots'])->firstWhere('start_time', '18:00');
        $this->assertNotNull($crossSlot);
        $this->assertFalse($crossSlot['same_campus']);
        $this->assertSame(0, $crossSlot['remaining_capacity']);

        // Query all teachers for 14:00-16:00 -> 王老師 (available) sorts before 張老師 (busy).
        $all = $this->callMcpTool($token, 'find_available_slots', [
            'branch_id' => $campusA,
            'date' => $targetDate,
            'start_time' => '14:00',
            'end_time' => '16:00',
        ]);
        $this->assertFalse($all['isError']);
        $byId = collect($all['structuredContent']['teachers'])->keyBy('teacher_id');
        $this->assertTrue($byId[$teacherFree->id]['window_available']);
        $this->assertFalse($byId[$teacherBusy->id]['window_available']);
        $this->assertSame("王○師（#{$teacherFree->id}）", $byId[$teacherFree->id]['teacher_name']);
        $this->assertSame($teacherFree->id, $all['structuredContent']['teachers'][0]['teacher_id']);

        // Cross-campus query & invalid half-window fail closed.
        $this->assertTrue($this->callMcpTool($token, 'find_available_slots', [
            'branch_id' => $campusB,
            'date' => $targetDate,
        ])['isError']);
        $this->assertTrue($this->callMcpTool($token, 'find_available_slots', [
            'branch_id' => $campusA,
            'date' => $targetDate,
            'start_time' => '14:00',
        ])['isError']);
    }

    public function test_slots_keep_two_teachers_with_the_same_masked_name_distinct(): void
    {
        $this->ensureCampus(15, '大安分校');
        $director = $this->createUser('D', 'same_name_director', 15, admin: 1);
        $first = $this->createUser('T', 'first_teacher', 15, name: '陳小文');
        $second = $this->createUser('T', 'second_teacher', 15, name: '陳可文');

        $res = $this->callMcpTool($this->mcpToken($director), 'find_available_slots', [
            'branch_id' => 15,
            'date' => Carbon::today('Asia/Taipei')->addDay()->toDateString(),
            'teacher_name' => '陳',
        ]);
        $this->assertFalse($res['isError']);
        $byId = array_column($res['structuredContent']['teachers'], 'teacher_name', 'teacher_id');
        $this->assertSame("陳○文（#{$first->id}）", $byId[$first->id]);
        $this->assertSame("陳○文（#{$second->id}）", $byId[$second->id]);
        foreach (['陳小文', '陳可文'] as $name) {
            $this->assertStringNotContainsString($name, $res['content'][0]['text']);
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

    private function createStudent(int $campusId, string $name): Student
    {
        return Student::create([
            'CampusID' => $campusId,
            'name' => $name,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
    }

    private function createCourse(int $teacherId, int $studentId, int $paid): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $studentId,
            'TeacherID' => $teacherId,
            'ClassType' => 'one_on_one',
            'GradeID' => 1,
            'SubjectID' => 1,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => Carbon::today('Asia/Taipei')->toDateString(),
            'TotalHours' => 16,
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 8,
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
        $token = 'mcp-' . Str::random(32);
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'scope' => McpOAuth::SCOPE,
            'expires_at' => now()->addHour(),
        ]);

        return $token;
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function callMcpTool(string $token, string $name, array $arguments): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ], ['Authorization' => 'Bearer ' . $token])
            ->assertOk()
            ->json('result');
    }
}
