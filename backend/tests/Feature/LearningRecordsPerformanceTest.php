<?php

namespace Tests\Feature;

use App\Http\Controllers\LearningRecordController;
use App\Models\AuthToken;
use App\Models\LearningRecord;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * QA Baseline: Learning Records Performance & Correctness
 *
 * Exercises the teacher learning-records flow:
 *   login -> fetch records -> filter -> verify structure
 *
 * Blocking criteria:
 *   - learning-records index must return 200 within per_page cap
 *   - teacher can only see own records
 *   - status filters must work correctly
 */
class LearningRecordsPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_learning_records_within_per_page_cap(): void
    {
        [$token, $setup] = $this->createTeacherWithRecords(5);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?per_page=20');

        $response->assertOk();
        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertLessThanOrEqual(20, count($data));
        $this->assertCount(5, $data);
    }

    /** #3059: the list reads teacher-comment presence for the ownership check in one query, not one exists() per record. */
    public function test_list_does_not_check_teacher_comments_once_per_record(): void
    {
        [$token] = $this->createTeacherWithRecords(5);
        $perRecord = 0;
        DB::listen(function ($query) use (&$perRecord): void {
            if (preg_match('/^select exists\s*\(select \* from [`"]?learning_record_teacher_comments/i', $query->sql)) {
                $perRecord++;
            }
        });

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson('/api/v1/learning-records?per_page=20')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.teacher_comment', null);
        $this->assertSame(0, $perRecord);
    }

    public static function occurrenceFlag(): array
    {
        return ['legacy (flag off)' => [false], 'occurrence v2 (flag on)' => [true]];
    }

    /** #5061: the list resolves substitutes and reads ClassSession once per page, and each row keeps the per-record answer. */
    #[DataProvider('occurrenceFlag')]
    public function test_list_substitute_and_session_lookups_do_not_grow_with_rows(bool $flagOn): void
    {
        config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2' => false, 'FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_1' => $flagOn]]);
        $director = User::create(['LoginName' => 'n1-dir-' . uniqid() . '@test.com', 'Name' => 'N1Director', 'PSW' => 'secret', 'type' => 'D', 'phone' => '0900000002']);
        UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        [$small, $smallSetup] = $this->listWithSubstitute($token, 3);
        [$large, $largeSetup] = $this->listWithSubstitute($token, 9);

        $this->assertSame($small['lookups'], $large['lookups'], 'schedules / ClassSession queries must not grow with the page');
        foreach ([[$small, $smallSetup], [$large, $largeSetup]] as [$list, $setup]) {
            $expected = [$setup['record_ids'][0] => $setup['sub_id'], $setup['record_ids'][1] => $setup['teacher_id']];
            $resolve = new \ReflectionMethod(LearningRecordController::class, 'resolveEffectiveInstructorUserId');
            foreach ($list['rows'] as $row) {
                $single = $resolve->invoke(app(LearningRecordController::class), LearningRecord::findOrFail($row['id']));
                $this->assertSame($single, $row['effective_teacher_id'], "record {$row['id']} matches the per-record resolver");
                $this->assertSame($expected[$row['id']] ?? $setup['author_id'], $row['effective_teacher_id']);
                $this->assertArrayNotHasKey(\App\Support\LearningRecordMutableOwnership::PRELOADED_SESSION, $row);
            }
        }
    }

    /** Record 0 has a substitute, record 1 is mutable (session not taught), the rest are taught and keep their author. */
    private function listWithSubstitute(string $token, int $count): array
    {
        [, $setup] = $this->createTeacherWithRecords($count, 'n1_' . $count);
        $teacher = fn (string $name) => tap(User::create(['LoginName' => "{$name}-" . uniqid() . '@test.com', 'Name' => $name, 'PSW' => 'secret', 'type' => 'T', 'phone' => '0900000003']),
            fn (User $u) => UserCampus::create(['CampusID' => 1, 'UserID' => $u->id, 'Admin' => 0, 'Approved' => 1]))->id;
        $setup['sub_id'] = $teacher('N1Sub');
        $setup['author_id'] = $teacher('N1Author');
        DB::table('LearningRecord')->whereIn('id', array_slice($setup['record_ids'], 2))->update(['TeacherID' => $setup['author_id']]);
        DB::table('LearningRecord')->where('id', $setup['record_ids'][1])->update(['TeacherID' => $setup['author_id']]);
        DB::table('ClassSession')->where('id', DB::table('LearningRecord')->where('id', $setup['record_ids'][1])->value('ClassSessionID'))->update(['Status' => 'scheduled']);
        $date = DB::table('LearningRecord')->where('id', $setup['record_ids'][0])->value('SessionDate');
        $row = ['student_id' => $setup['student_id'], 'day_of_week' => 1, 'type' => 'normal', 'deduction' => 1, 'branch_id' => 1,
            'student_course_id' => $setup['student_class_id'], 'schedule_date' => $date, 'start_time' => '14:00', 'end_time' => '15:00',
            'created_at' => now(), 'updated_at' => now()];
        $anchor = DB::table('schedules')->insertGetId($row + ['teacher_id' => $setup['teacher_id'], 'status' => 'rescheduled', 'original_schedule_id' => null]);
        DB::table('schedules')->insert($row + ['teacher_id' => $setup['sub_id'], 'status' => 'scheduled', 'original_schedule_id' => $anchor]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/learning-records?student_class_ids={$setup['student_class_id']}&per_page=50")
            ->assertOk()->assertJsonCount($count, 'data')->json('data');
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        $counted = collect($log)->filter(fn ($q) => preg_match('/from\s+[`"]?(schedules|ClassSession)\b/i', $q['query']) === 1)->count();

        return [['lookups' => $counted, 'rows' => $rows], $setup];
    }

    public function test_filters_records_by_status_correctly(): void
    {
        [$token, $setup] = $this->createTeacherWithRecords(5);

        DB::table('LearningRecord')
            ->whereIn('id', array_slice($setup['record_ids'], 0, 2))
            ->update(['Status' => 'approved']);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?status=pending&per_page=20');

        $response->assertOk();
        $this->assertCount(3, $response->json('data'));
    }

    public function test_respects_per_page_cap(): void
    {
        [$token] = $this->createTeacherWithRecords(3);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?per_page=999');

        $response->assertOk();
        $this->assertLessThanOrEqual(200, $response->json('per_page'));
    }

    public function test_teacher_cannot_see_another_teachers_records(): void
    {
        [$token1, $setup1] = $this->createTeacherWithRecords(3, 'teacher_a_perf');
        [$token2, $setup2] = $this->createTeacherWithRecords(2, 'teacher_b_perf');

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token1}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?per_page=50');

        $response->assertOk();
        $returnedIds = collect($response->json('data'))->pluck('id')->toArray();
        $overlap = array_intersect($returnedIds, $setup2['record_ids']);
        $this->assertEmpty($overlap, 'Teacher A should not see Teacher B records');
    }

    public function test_response_includes_required_frontend_fields(): void
    {
        [$token] = $this->createTeacherWithRecords(1);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?per_page=5');

        $response->assertOk();
        $record = $response->json('data.0');
        $this->assertNotNull($record);
        $this->assertArrayHasKey('id', $record);
        $this->assertArrayHasKey('Status', $record);
        $this->assertArrayHasKey('SessionDate', $record);
        $this->assertArrayHasKey('student_name', $record);
        $this->assertArrayHasKey('student_class_label', $record);
        $this->assertArrayHasKey('teacher_name', $record);
    }

    public function test_health_endpoint_returns_perf_flags(): void
    {
        // SEC-F3: perf_flags moved to /health/detailed (auth required).
        [$token] = $this->createTeacherWithRecords(1, 'perf_health_test');
        $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/health/detailed');
        $response->assertOk();
        $response->assertJsonStructure(['status', 'timestamp', 'perf_flags']);
        $this->assertEquals('ok', $response->json('status'));
    }

    /**
     * PRD 評量表日期可視性改善 — FR-003 日期 range 篩選 edge case：
     * start_date > end_date 時後端回傳空集合，不應 5xx。
     * 前端已有 dateRangeError 防呆避免送出此類參數，但後端仍須穩定處理。
     */
    public function test_date_range_with_start_greater_than_end_returns_empty_result(): void
    {
        [$token] = $this->createTeacherWithRecords(3);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?start_date=2099-12-31&end_date=2000-01-01&per_page=20');

        $response->assertOk();
        $this->assertCount(0, $response->json('data'));
    }

    /**
     * PRD 評量表日期可視性改善 — FR-003 日期 range 篩選 Happy Path：
     * 指定合法的 start_date ～ end_date 僅回傳區間內記錄。
     */
    public function test_date_range_filter_returns_only_records_in_range(): void
    {
        [$token, $setup] = $this->createTeacherWithRecords(3);
        // 將其中一筆改成 2020-01-01 以外範圍
        DB::table('LearningRecord')
            ->whereIn('id', array_slice($setup['record_ids'], 0, 1))
            ->update(['SessionDate' => '2020-01-01']);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?start_date=2019-12-01&end_date=2020-01-31&per_page=20');

        $response->assertOk();
        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertEquals('2020-01-01', $data[0]['SessionDate']);
    }

    public function test_server_timing_header_is_present(): void
    {
        [$token] = $this->createTeacherWithRecords(1);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/learning-records?per_page=5');

        $response->assertOk();
        $this->assertTrue($response->headers->has('Server-Timing'));
        $this->assertTrue($response->headers->has('X-Trace-Id'));
    }

    // ──────────────────────────────────────────────

    private function createTeacherWithRecords(int $count, string $prefix = 'perf_teacher'): array
    {
        $email = "{$prefix}_" . uniqid() . '@test.com';

        $user = User::create([
            'LoginName' => $email,
            'Name' => 'PerfTeacher',
            'PSW' => 'secret',
            'type' => 'T',
            'phone' => '0900000001',
            'MustChangePassword' => false,
        ]);

        UserCampus::create([
            'CampusID' => 1,
            'UserID' => $user->id,
            'Admin' => 0,
            'Approved' => 1,
        ]);

        // AttachAuthUser 中 auth_teacher_id = $user->id（不是 Teacher.id），
        // controller 的 StudentClass.TeacherID / LR.TeacherID 都會拿 user.id 比對。
        $teacherId = $user->id;

        $user->update(['teacher_id' => $teacherId]);

        $student = DB::table('Student')->insertGetId([
            'name' => 'PerfStudent',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
        ]);

        $studentClass = DB::table('StudentClass')->insertGetId([
            'StudentID' => $student,
            'TeacherID' => $teacherId,
            'SubjectID' => 1,
            'GradeID' => 1,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => now()->subDays(30)->toDateTimeString(),
            'TotalHours' => 20,
            'Charge' => 1000,
            'Pay' => 500,
            'Paid' => 0,
            'Stop' => 0,
            'RemainingSessions' => 10,
            'UsedSessions' => 0,
            'SessionCount' => 10,
            'SessionDuration' => 60,
        ]);

        $recordIds = [];
        for ($i = 0; $i < $count; $i++) {
            $date = now()->subDays($i)->format('Y-m-d');
            $sessionId = DB::table('ClassSession')->insertGetId([
                'StudentClassID' => $studentClass,
                'SessionDate' => $date,
                'StartTime' => '14:00',
                'EndTime' => '15:00',
                'Status' => 'attended',
            ]);

            $recordIds[] = DB::table('LearningRecord')->insertGetId([
                'StudentClassID' => $studentClass,
                'ClassSessionID' => $sessionId,
                'TeacherID' => $teacherId,
                'Subject' => 'Math',
                'SessionDate' => $date,
                'StartTime' => '14:00',
                'EndTime' => '15:00',
                'Content' => '',
                'Status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $tokenPlain = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $tokenPlain,
            'expires_at' => now()->addDay(),
        ]);

        return [
            $tokenPlain,
            [
                'user_id' => $user->id,
                'teacher_id' => $teacherId,
                'student_id' => $student,
                'student_class_id' => $studentClass,
                'record_ids' => $recordIds,
            ],
        ];
    }
}
