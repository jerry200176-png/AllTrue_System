<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClassSessionApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_director_can_fetch_class_sessions_with_learning_record_status(): void
    {
        $token = $this->createDirectorToken([1], 'director-class-session-a@example.com');
        $teacherId = $this->createTeacher(1, 'teacher-class-session-a@example.com');
        $student = $this->createStudent(1, '課堂來源測試A');
        $courseRes = $this->createCourseViaApi($token, $student->id, $teacherId)->assertCreated();
        $courseId = $this->resolveCourseId($courseRes, $student->id, $teacherId);

        $classSession = $this->lessonFromBeforeHeldGuard([
            'StudentClassID' => $courseId,
            'SessionDate' => now()->subDay()->toDateString(),
            'StartTime' => '16:00',
            'EndTime' => '18:00',
            'Status' => 'completed',
            'Note' => '',
        ]);

        $record = LearningRecord::create([
            'StudentClassID' => $courseId,
            'ClassSessionID' => $classSession->id,
            'TeacherID' => $teacherId,
            'Content' => '測試評量',
            'Status' => 'pending',
            'SessionDate' => $classSession->SessionDate,
            'StartTime' => $classSession->StartTime,
            'EndTime' => $classSession->EndTime,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/class-sessions?branch_id=1&student_class_id={$courseId}&per_page=100");

        $res->assertOk();
        $items = $res->json('data') ?? [];
        $this->assertNotEmpty($items);

        $hit = collect($items)->firstWhere('id', $classSession->id);
        $this->assertNotNull($hit);
        $this->assertSame($courseId, (int) ($hit['student_class_id'] ?? 0));
        $this->assertSame($record->id, (int) ($hit['learning_record_id'] ?? 0));
        $this->assertSame('pending', $hit['learning_record_status'] ?? null);
        $this->assertSame(substr((string) $classSession->SessionDate, 0, 10), $hit['session_date'] ?? null);
    }

    public function test_class_sessions_index_keeps_stable_response_envelope_and_row_contract(): void
    {
        $token = $this->createDirectorToken([1], 'director-class-session-envelope@example.com');
        $teacherId = $this->createTeacher(1, 'teacher-class-session-envelope@example.com');
        $student = $this->createStudent(1, '課堂回應契約測試');
        $courseRes = $this->createCourseViaApi($token, $student->id, $teacherId)->assertCreated();
        $courseId = $this->resolveCourseId($courseRes, $student->id, $teacherId);
        $classSession = ClassSession::where('StudentClassID', $courseId)->firstOrFail();

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/class-sessions?branch_id=1&student_class_id={$courseId}&per_page=1");

        $response->assertOk();
        $payload = $response->json();

        $this->assertSame(
            ['materialized', 'projected', 'data', 'by_class', 'current_page', 'last_page', 'per_page', 'total'],
            array_keys($payload)
        );
        $this->assertSame(
            ['data', 'by_class', 'current_page', 'last_page', 'per_page', 'total'],
            array_keys($payload['materialized'])
        );
        $this->assertSame(['by_class'], array_keys($payload['projected']));
        $this->assertSame($payload['materialized']['data'], $payload['data']);
        $this->assertSame($payload['materialized']['by_class'], $payload['by_class']);
        foreach (['current_page', 'last_page', 'per_page', 'total'] as $paginationKey) {
            $this->assertSame($payload['materialized'][$paginationKey], $payload[$paginationKey]);
            $this->assertIsInt($payload[$paginationKey]);
        }

        $row = collect($payload['data'])->firstWhere('id', $classSession->id);
        $this->assertIsArray($row);
        foreach ([
            'id', 'student_class_id', 'student_id', 'branch_id', 'teacher_id',
            'substitute_teacher_id', 'student_name', 'teacher_name', 'subject_name',
            'session_date', 'start_time', 'end_time', 'status', 'course_stop',
            'course_session_count', 'is_contract_exception', 'learning_record_id',
            'learning_record_status', 'learning_record_body_filled',
            'learning_record_teacher_id', 'has_learning_record_history',
            'has_attendance_history', 'recoverable_cancelled', 'attendance_sign_in_at',
            'attendance_memo', 'recorded_by_name', 'note', 'session_charge',
            'contract_rate', 'contract_session_duration', 'contract_rate_unit',
        ] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        foreach (['id', 'student_class_id', 'student_id', 'branch_id', 'teacher_id', 'course_stop', 'course_session_count'] as $key) {
            $this->assertIsInt($row[$key]);
        }
        foreach (['is_contract_exception', 'learning_record_body_filled', 'has_learning_record_history', 'has_attendance_history', 'recoverable_cancelled'] as $key) {
            $this->assertIsBool($row[$key]);
        }
        $this->assertIsString($row['session_date']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $row['session_date']);
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $row['start_time']);
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $row['end_time']);
        $this->assertSame($row, $payload['by_class'][(string) $courseId][0]);
    }

    public function test_class_sessions_index_marks_cancelled_rows_with_historical_evidence(): void
    {
        $token = $this->createDirectorToken([1], 'director-class-session-history@example.com');
        $teacherId = $this->createTeacher(1, 'teacher-class-session-history@example.com');
        $student = $this->createStudent(1, '取消堂次歷史證據測試');
        $courseRes = $this->createCourseViaApi($token, $student->id, $teacherId)->assertCreated();
        $courseId = $this->resolveCourseId($courseRes, $student->id, $teacherId);

        $withHistory = ClassSession::create([
            'StudentClassID' => $courseId,
            'SessionDate' => '2026-08-08',
            'StartTime' => '13:00',
            'EndTime' => '15:00',
            'Status' => 'cancelled',
        ]);
        LearningRecord::create([
            'StudentClassID' => $courseId,
            'ClassSessionID' => $withHistory->id,
            'TeacherID' => $teacherId,
            'Content' => '已作廢但可追溯的評量',
            'Status' => 'pending',
            'VoidedAt' => now(),
            'VoidedByUserID' => $teacherId,
            'VoidReason' => '由已上調整狀態',
        ]);
        $withoutHistory = ClassSession::create([
            'StudentClassID' => $courseId,
            'SessionDate' => '2026-08-15',
            'StartTime' => '13:00',
            'EndTime' => '15:00',
            'Status' => 'cancelled',
        ]);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/class-sessions?branch_id=1&student_class_id={$courseId}&per_page=100");

        $response->assertOk();
        $rows = collect($response->json('data'));
        $historyRow = $rows->firstWhere('id', $withHistory->id);
        $plainRow = $rows->firstWhere('id', $withoutHistory->id);
        $this->assertTrue((bool) ($historyRow['has_learning_record_history'] ?? false));
        $this->assertTrue((bool) ($historyRow['recoverable_cancelled'] ?? false));
        $this->assertFalse((bool) ($plainRow['recoverable_cancelled'] ?? false));
    }

    public function test_class_sessions_index_shows_the_filling_author_over_the_current_course_teacher(): void
    {
        $token = $this->createDirectorToken([1], 'director-class-session-teacher-name@example.com');
        $oldTeacherId = $this->createTeacher(1, 'teacher-old-class-session@example.com', '陳暉諺');
        $newTeacherId = $this->createTeacher(1, 'teacher-new-class-session@example.com', '邱御碩');
        $student = $this->createStudent(1, '王泓曄');
        $courseRes = $this->createCourseViaApi($token, $student->id, $oldTeacherId)->assertCreated();
        $courseId = $this->resolveCourseId($courseRes, $student->id, $oldTeacherId);

        $classSession = ClassSession::where('StudentClassID', $courseId)->firstOrFail();

        LearningRecord::where('ClassSessionID', $classSession->id)->update([
            'TeacherID' => $oldTeacherId,
            'Content' => '舊老師已填評量',
            'Status' => 'approved',
        ]);

        DB::table('StudentClass')
            ->where('ID', $courseId)
            ->update(['TeacherID' => $newTeacherId]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/class-sessions?branch_id=1&student_class_id={$courseId}&per_page=100");

        $res->assertOk();
        $hit = collect($res->json('data'))->firstWhere('id', $classSession->id);
        $this->assertNotNull($hit);
        // in-app #499: the author of a teacher-filled assessment is the lesson's teacher, not the new contract teacher
        $this->assertSame($oldTeacherId, (int) ($hit['teacher_id'] ?? 0));
        $this->assertSame('陳暉諺', $hit['teacher_name'] ?? '');
        $this->assertSame($oldTeacherId, (int) ($hit['learning_record_teacher_id'] ?? 0));
        $this->assertTrue((bool) ($hit['teacher_locked_to_author'] ?? false));
    }

    public function test_class_sessions_index_exposes_substitute_teacher_contract(): void
    {
        $token = $this->createDirectorToken([1], 'director-class-session-sub-contract@example.com');
        $regularTeacherId = $this->createTeacher(1, 'teacher-regular-sub-contract@example.com', '正班老師');
        $subTeacherId = $this->createTeacher(1, 'teacher-sub-contract@example.com', '代課老師');
        $student = $this->createStudent(1, '代課契約測試');
        $courseRes = $this->createCourseViaApi($token, $student->id, $regularTeacherId)->assertCreated();
        $courseId = $this->resolveCourseId($courseRes, $student->id, $regularTeacherId);
        $classSession = ClassSession::where('StudentClassID', $courseId)->firstOrFail();

        DB::table('schedules')->insert([
            'student_id' => $student->id,
            'teacher_id' => $subTeacherId,
            'subject' => 'Math',
            'day_of_week' => 1,
            'start_time' => substr((string) $classSession->StartTime, 0, 5),
            'end_time' => substr((string) $classSession->EndTime, 0, 5),
            'duration_hours' => 2,
            'class_type' => 'one_on_one',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => 1,
            'schedule_date' => substr((string) $classSession->SessionDate, 0, 10),
            'student_course_id' => $courseId,
            'original_schedule_id' => 999001,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/class-sessions?branch_id=1&student_class_id={$courseId}&per_page=100");

        $res->assertOk();
        $hit = collect($res->json('data'))->firstWhere('id', $classSession->id);
        $this->assertNotNull($hit);
        $this->assertSame($subTeacherId, (int) ($hit['teacher_id'] ?? 0));
        $this->assertSame($subTeacherId, (int) ($hit['substitute_teacher_id'] ?? 0));
        $this->assertSame('代課老師', $hit['teacher_name'] ?? '');
    }

    public function test_director_cannot_query_unassigned_branch(): void
    {
        $token = $this->createDirectorToken([1], 'director-class-session-b@example.com');
        $creatorToken = $this->createDirectorToken([2], 'director-class-session-c@example.com');
        $teacherId = $this->createTeacher(2, 'teacher-class-session-b@example.com');
        $student = $this->createStudent(2, '課堂來源測試B');
        $courseRes = $this->createCourseViaApi($creatorToken, $student->id, $teacherId)->assertCreated();
        $courseId = $this->resolveCourseId($courseRes, $student->id, $teacherId);

        $this->lessonFromBeforeHeldGuard([
            'StudentClassID' => $courseId,
            'SessionDate' => now()->subDay()->toDateString(),
            'StartTime' => '17:00',
            'EndTime' => '19:00',
            'Status' => 'completed',
            'Note' => '',
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/class-sessions?branch_id=2')
            ->assertStatus(403);
    }

    /**
     * @param array<int> $campusIds
     */
    private function createDirectorToken(array $campusIds, string $loginName): string
    {
        $user = User::create([
            'LoginName' => $loginName,
            'Name' => '主任測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0911111111',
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

    private function createTeacher(int $campusId, string $loginName, string $name = '老師測試'): int
    {
        $teacher = User::create([
            'LoginName' => $loginName,
            'Name' => $name,
            'PSW' => 'secret',
            'type' => 'T',
            'phone' => '0922111111',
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

    private function createCourseViaApi(string $token, int $studentId, int $teacherId): \Illuminate\Testing\TestResponse
    {
        $branchId = (int) (Student::where('id', $studentId)->value('CampusID') ?? 0);
        return $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/class-sessions/batch', [
            'branch_id' => $branchId > 0 ? $branchId : 1,
            'student_id' => $studentId,
            'teacher_id' => $teacherId,
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'total_classes' => 1,
            'confirmed_dates' => [now()->subDay()->toDateString()],
            'future_dates' => [],
            'days_of_week' => [1],
            'start_time' => '16:00',
            'duration_minutes' => 120,
            'price_per_session' => 500,
            'payment_type' => 'session',
        ]);
    }

    private function resolveCourseId(\Illuminate\Testing\TestResponse $courseRes, int $studentId, int $teacherId): int
    {
        $courseId = (int) ($courseRes->json('student_class_id') ?? 0);
        if ($courseId <= 0) {
            $courseId = (int) (DB::table('StudentClass')
                ->where('StudentID', $studentId)
                ->where('TeacherID', $teacherId)
                ->max('ID') ?? 0);
        }
        $this->assertTrue($courseId > 0, 'Course ID should be available.');
        return $courseId;
    }
}
