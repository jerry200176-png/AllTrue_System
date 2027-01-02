<?php

namespace Tests\Feature;

use App\Models\ApiClient;
use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LearningRecord;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\CourseLeaveCascadeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddSessionConflictTest extends TestCase
{
    use RefreshDatabase;

    // --- add-session: locked by attendance ---
    public function test_add_session_returns_structured_409_when_attendance_exists(): void
    {
        [$token, $sc] = $this->seedCourseWithLockedSession('attendance');

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
            'session_date' => '2026-03-25',
            'start_time' => '19:00',
            'duration_minutes' => 120,
        ]);

        $res->assertStatus(409)
            ->assertJsonPath('error_code', 'SESSION_LOCKED')
            ->assertJsonPath('conflict_type', 'locked_existing')
            ->assertJsonPath('has_attendance', true)
            ->assertJsonStructure(['message', 'suggested_actions', 'conflict_session_id']);
    }

    // --- add-session: locked by approved learning record ---
    public function test_add_session_returns_structured_409_when_approved_lr_exists(): void
    {
        [$token, $sc] = $this->seedCourseWithLockedSession('learning_record');

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
            'session_date' => '2026-03-25',
            'start_time' => '19:00',
            'duration_minutes' => 120,
        ]);

        $res->assertStatus(409)
            ->assertJsonPath('error_code', 'SESSION_LOCKED')
            ->assertJsonPath('has_approved_learning_record', true);
    }

    // --- add-session: existing but unlocked → overwrite OK ---
    public function test_add_session_overwrites_unlocked_existing_session(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, ['SessionCount' => 4]);

        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-03-25',
            'StartTime' => '19:00:00',
            'EndTime' => '21:00:00',
            'Status' => 'scheduled',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
            'session_date' => '2026-03-25',
            'start_time' => '19:00',
            'duration_minutes' => 120,
            'auto_approve' => false,
        ]);

        $res->assertStatus(201);
    }

    /**
     * In-app #278: cancelling a historical occurrence voids its dependent
     * attendance/evaluation artifacts. Those audit rows remain queryable, but
     * must not keep the cancelled slot locked against a legitimate make-up.
     */
    public function test_add_session_reuses_cancelled_slot_when_only_voided_artifacts_exist(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, ['SessionCount' => 4]);
        $session = ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-03-25',
            'StartTime' => '19:00:00',
            'EndTime' => '21:00:00',
            'Status' => 'cancelled',
        ]);

        StudentSignIn::create([
            'StudentClassID' => $sc->ID,
            'StudentID' => $student->id,
            'ClassSessionID' => $session->id,
            'SignInDT' => now(),
            'MDT' => now(),
            'Status' => 'present',
            'CampusID' => 1,
            'VoidedAt' => now(),
            'VoidReason' => CourseLeaveCascadeService::VOID_REASON_CANCELLED,
        ]);
        LearningRecord::create([
            'StudentClassID' => $sc->ID,
            'ClassSessionID' => $session->id,
            'TeacherID' => 99,
            'Content' => 'Cancelled evaluation',
            'Subject' => 'Math',
            'SessionDate' => '2026-03-25',
            'StartTime' => '19:00:00',
            'EndTime' => '21:00:00',
            'Status' => 'approved',
            'ApprovedAt' => now(),
            'VoidedAt' => now(),
            'VoidReason' => CourseLeaveCascadeService::VOID_REASON_CANCELLED,
        ]);

        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];
        $params = [
            'session_date' => '2026-03-25',
            'start_time' => '19:00',
        ];

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", $params)
            ->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('conflict_type', 'none')
            ->assertJsonPath('existing_session_id', $session->id);

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", array_merge($params, [
                'duration_minutes' => 120,
                'auto_approve' => false,
            ]))
            ->assertCreated()
            ->assertJsonPath('class_session_id', $session->id);

        $this->assertSame('completed', (string) $session->fresh()->Status);
        $this->assertSame(1, ClassSession::where('StudentClassID', $sc->ID)->count());
        $this->assertNull(LearningRecord::where('ClassSessionID', $session->id)->value('VoidedAt'));
    }

    #[DataProvider('originalSessionStates')]
    public function test_backfill_preserves_leave_and_director_cancellation(string $status, bool $cancel, bool $editNote): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $course = $this->createStudentClass($student->id);
        $data = ['session_date' => today()->subDay()->toDateString(), 'start_time' => '10:00'];
        $slot = [
            'StudentClassID' => $course->ID, 'SessionDate' => $data['session_date'],
            'StartTime' => '10:00', 'EndTime' => '12:00',
        ];
        // An earlier system cancellation in the same slot must not hide the original.
        ClassSession::create($slot + ['Status' => 'cancelled']);
        $original = ClassSession::create($slot + ['Status' => $status]);
        $uri = "/api/v1/class-sessions/{$original->id}";
        if ($cancel) {
            $this->withToken($token)->patchJson($uri, ['status' => 'cancelled'])->assertOk();
        }
        if ($editNote) {
            $this->withToken($token)->patchJson($uri, ['status' => 'cancelled', 'note' => '保留原取消紀錄'])->assertOk();
        }
        $auditCount = DB::table('schedule_audit_logs')->where('session_id', $original->id)->count();
        $path = "/api/v1/student-classes/{$course->ID}/add-session";
        $check = $this->withToken($token)->postJson("{$path}/check", $data)
            ->assertOk()->assertJsonPath('can_add', false)->assertJsonPath('conflict_session_id', $original->id);
        if ($cancel) {
            $canRestore = $status === 'scheduled' && !$editNote;
            $this->withToken($token)->getJson("{$uri}/recovery")->assertOk()->assertJsonPath('available', $canRestore);
            $this->assertStringContainsString($canRestore ? '可復原' : '無法直接復原', $check->json('message'));
        }
        $this->withToken($token)->postJson($path, $data + ['auto_approve' => true])
            ->assertConflict()->assertJsonPath('error_code', 'USE_ORIGINAL_SESSION');
        $this->assertSame($cancel ? 'cancelled' : $status, $original->refresh()->Status);
        $this->assertSame($auditCount, DB::table('schedule_audit_logs')->where('session_id', $original->id)->count());
        $this->assertDatabaseMissing('LearningRecord', ['ClassSessionID' => $original->id]);
        $this->assertDatabaseMissing(StudentSignIn::class, ['ClassSessionID' => $original->id]);
    }

    public function test_latest_system_cancellation_supersedes_prior_director_cancellation(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $course = $this->createStudentClass($student->id);
        $date = today()->subDay()->toDateString();
        $session = ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '10:00',
            'EndTime' => '12:00', 'Status' => 'scheduled',
        ]);
        $uri = "/api/v1/class-sessions/{$session->id}";
        $this->withToken($token)->patchJson($uri, ['status' => 'cancelled'])->assertOk();
        $auditId = $this->withToken($token)->getJson("{$uri}/recovery")->assertOk()->json('audit_id');
        $this->withToken($token)->postJson("{$uri}/restore", ['expected_audit_id' => $auditId, 'reason' => '恢復原排課'])->assertOk();
        // Background processing has no operator.
        request()->attributes->remove('auth_user');
        $session->refresh()->update(['Status' => 'cancelled']);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/add-session/check",
            ['session_date' => $date, 'start_time' => '10:00'])->assertOk()->assertJsonPath('can_add', true);
    }

    public static function originalSessionStates(): array
    {
        return [
            ['leave', false, false], ['leave_adjusted', false, false], ['excused', false, false], ['leave_requested', false, false],
            ['leave', true, false], ['leave_adjusted', true, false],
            ['scheduled', true, true], ['scheduled', true, false],
        ];
    }

    public function test_check_keeps_manually_voided_learning_record_locked(): void
    {
        [$token, $sc] = $this->seedCourseWithLockedSession('learning_record');
        $session = ClassSession::where('StudentClassID', $sc->ID)->firstOrFail();
        $session->Status = 'cancelled';
        $session->save();

        LearningRecord::where('ClassSessionID', $session->id)->update([
            'VoidedAt' => now(),
            'VoidReason' => 'manual director decision',
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
            'session_date' => '2026-03-25',
            'start_time' => '19:00',
        ])->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('conflict_type', 'locked_existing');
    }

    /**
     * #253 regression: quick-add must use the same teacher/capacity guard as
     * schedule creation, so a one-on-one occupant blocks a new shared lesson.
     */
    public function test_add_session_rejects_teacher_capacity_conflict(): void
    {
        $token = $this->createDirectorToken([1]);
        $occupiedStudent = $this->createStudent(1);
        $targetStudent = $this->createStudent(1);
        $teacherId = 99;
        $occupied = $this->createStudentClass($occupiedStudent->id, [
            'TeacherID' => $teacherId,
            'ClassType' => 'one_on_one',
        ]);
        $target = $this->createStudentClass($targetStudent->id, [
            'TeacherID' => $teacherId,
            'ClassType' => 'one_on_two',
        ]);

        ClassSession::create([
            'StudentClassID' => $occupied->ID,
            'SessionDate' => '2026-03-25',
            'StartTime' => '19:00:00',
            'EndTime' => '21:00:00',
            'Status' => 'scheduled',
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$target->ID}/add-session/check", [
            'session_date' => '2026-03-25',
            'start_time' => '19:00',
        ])->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('error_code', 'TEACHER_CAPACITY_CONFLICT')
            ->assertJsonPath('conflict_type', 'teacher_capacity');

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$target->ID}/add-session", [
            'session_date' => '2026-03-25',
            'start_time' => '19:00',
            'duration_minutes' => 120,
            'auto_approve' => false,
        ]);

        $res->assertStatus(409)
            ->assertJsonPath('error_code', 'TEACHER_CAPACITY_CONFLICT')
            ->assertJsonPath('conflict_type', 'teacher_capacity');
        $this->assertDatabaseMissing('ClassSession', [
            'StudentClassID' => $target->ID,
            'SessionDate' => '2026-03-25',
            'StartTime' => '19:00:00',
        ]);
    }

    public function test_check_endpoint_identifies_existing_scheduled_occurrence_as_idempotent(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, [
            'SessionCount' => 8,
            'RemainingSessions' => 1,
            'UsedSessions' => 7,
        ]);
        $session = ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-08-29',
            'StartTime' => '13:00:00',
            'EndTime' => '15:00:00',
            'Status' => 'scheduled',
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
            'session_date' => '2026-08-29',
            'start_time' => '13:00',
        ])->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('conflict_type', 'none')
            ->assertJsonPath('existing_session_id', $session->id);
    }

    // --- add-session: 月結 lesson outside the contract dates would never be billed ---
    public function test_monthly_add_session_is_refused_outside_the_contract_dates(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, [
            'ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0,
            'StartDate' => '2026-10-01', 'EndDate' => '2026-10-31',
        ]);
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        foreach (['2026-09-30', '2026-11-01'] as $outside) {
            $this->withHeaders($headers)->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
                'session_date' => $outside, 'start_time' => '19:00',
            ])->assertOk()->assertJsonPath('can_add', false)->assertJsonPath('conflict_type', 'outside_contract');
            $this->withHeaders($headers)->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
                'session_date' => $outside, 'start_time' => '19:00', 'duration_minutes' => 120,
            ])->assertStatus(409)->assertJsonPath('error_code', 'OUTSIDE_CONTRACT_PERIOD');
        }
        $this->assertSame(0, ClassSession::where('StudentClassID', $sc->ID)->count());

        $this->withHeaders($headers)->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
            'session_date' => '2026-10-15', 'start_time' => '19:00',
        ])->assertOk()->assertJsonPath('conflict_type', 'none');
    }

    // --- add-session: full capacity, no movable session ---
    public function test_add_session_returns_full_capacity_when_all_slots_used(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, [
            'SessionCount' => 2,
            'RemainingSessions' => 0,
            'UsedSessions' => 2,
        ]);

        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-03-20',
            'StartTime' => '19:00:00',
            'EndTime' => '21:00:00',
            'Status' => 'attended',
        ]);
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-03-22',
            'StartTime' => '19:00:00',
            'EndTime' => '21:00:00',
            'Status' => 'attended',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
            'session_date' => '2026-04-01',
            'start_time' => '10:00',
            'duration_minutes' => 60,
            'auto_approve' => false,
        ]);

        $res->assertStatus(409)
            ->assertJsonPath('error_code', 'SESSIONS_FULL')
            ->assertJsonPath('conflict_type', 'full_capacity');
    }

    public function test_date_mode_course_with_legacy_session_count_is_not_capacity_limited(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, [
            'ScheduleMode' => 'date',
            'SessionCount' => 4,
            'RemainingSessions' => 0,
            'UsedSessions' => 8,
            'StartDate' => Carbon::today()->subDays(10)->toDateString(),
            'EndDate' => Carbon::today()->addDays(10)->toDateString(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
            'session_date' => Carbon::today()->addDays(2)->toDateString(),
            'start_time' => '10:00',
            'duration_minutes' => 60,
            'auto_approve' => false,
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('student_class_id', $sc->ID);
    }

    #[DataProvider('monthlyBackfillApprovals')]
    public function test_monthly_precheck_and_submission_ignore_a_full_legacy_count(bool $approve, string $message): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $course = $this->createStudentClass($student->id, [
            'ScheduleMode' => 'date', 'SessionCount' => 1, 'RemainingSessions' => 0,
            'StartDate' => today()->subWeek(), 'EndDate' => today(),
        ]);
        ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => today()->subDays(3),
            'StartTime' => '10:00', 'EndTime' => '12:00', 'Status' => 'completed',
        ]);
        $path = "/api/v1/student-classes/{$course->ID}/add-session";
        $data = ['session_date' => today()->subDays(2)->toDateString(), 'start_time' => '10:00'];
        $this->withToken($token)->postJson("{$path}/check", $data)
            ->assertOk()->assertJsonPath('can_add', true);
        $this->withToken($token)->postJson($path, $data + ['auto_approve' => $approve])
            ->assertCreated()->assertJsonPath('message', $message)->assertJsonPath('auto_approved', $approve);
    }

    public static function monthlyBackfillApprovals(): array
    {
        return [
            [false, '已補登月結堂次，待老師填寫評量'],
            [true, '已補登月結堂次，評量已核准'],
        ];
    }

    private function sharedSubjectFixture(): array
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $package = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => 1, 'name' => 'Test plan',
            'billing_mode' => 'count', 'total_sessions' => 4, 'remaining_sessions' => 4,
            'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        foreach ([[9201, '自然'], [9202, '地理']] as [$id, $subject]) {
            DB::table('Subject')->updateOrInsert(['id' => $id], ['Subject_Name' => $subject, 'School_id' => 1, 'Grade_no' => 1]);
        }
        $member = ['PackageID' => $package->id, 'StartDate' => now()->subMonth()->toDateString()];
        $course = $this->createStudentClass($student->id, $member + ['TeacherID' => 94, 'SubjectID' => 9201]);
        $this->createStudentClass($student->id, $member + ['TeacherID' => 95, 'SubjectID' => 9202]);
        DB::table('teacher_subject_levels')->insert(['teacher_id' => 95, 'subject_id' => 9202, 'level' => 'elementary']);
        return [$token, $course, $package];
    }

    public function test_director_cannot_assign_an_incompatible_teacher_when_marking_an_ordinary_slot(): void
    {
        [$token, $course, $package] = $this->sharedSubjectFixture();
        $slot = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => now()->subDays(2)->toDateString(),
            'StartTime' => '10:00', 'EndTime' => '12:00', 'Status' => 'scheduled', 'SubjectID' => $course->SubjectID]);
        $body = ['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'ClassSessionID' => $slot->id];
        foreach (['present', 'absent'] as $status) {
            $this->withToken($token)->postJson('/api/v1/attendance', $body + ['TeacherID' => 95, 'Status' => $status])
                ->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
        }
        self::assertSame('scheduled', $slot->fresh()->Status);
        foreach (['StudentSingIn', 'LearningRecord'] as $table) {
            $this->assertDatabaseMissing($table, ['ClassSessionID' => $slot->id]);
        }
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $slot->id]);
        $this->assertDatabaseMissing('package_session_ledger', ['package_id' => $package->id]);
        $this->withToken($token)->postJson('/api/v1/attendance', $body + ['TeacherID' => 94, 'Status' => 'present'])
            ->assertCreated();
        self::assertSame(3, (int) $package->fresh()->remaining_sessions);
    }

    public function test_shared_makeup_locks_the_existing_lesson_before_the_course_and_plan_like_approval(): void
    {
        [$token, $course, $package] = $this->sharedSubjectFixture();
        $date = now()->subDays(2)->toDateString();
        $slot = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date,
            'StartTime' => '10:00', 'EndTime' => '12:00', 'Status' => 'scheduled']);
        $order = [];
        // Exclude middleware reads before the write transaction begins.
        $outer = DB::transactionLevel();
        DB::listen(static function ($event) use (&$order, $outer) {
            if ($event->connection->transactionLevel() <= $outer) return;
            $sql = strtolower(str_replace(['`', '"'], '', $event->sql));
            if (str_contains($sql, 'for update') && preg_match('/ from (classsession|studentclass|course_packages)\b/', $sql, $m)) {
                $order[$m[1]] = true;
            }
        });
        $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/add-session", [
            'session_date' => $date, 'start_time' => '10:00', 'teacher_id' => 94, 'auto_approve' => true,
        ])->assertCreated();
        self::assertSame(['classsession', 'studentclass', 'course_packages'], array_keys($order));
        $this->assertDatabaseHas('LearningRecord', ['ClassSessionID' => $slot->id, 'Status' => 'approved']);
        self::assertSame(3, (int) $package->fresh()->remaining_sessions);
    }

    public function test_new_shared_makeup_checks_selected_teacher_before_creating_a_lesson_or_approving_it(): void
    {
        [$token, $course, $package] = $this->sharedSubjectFixture();
        $path = "/api/v1/student-classes/{$course->ID}/add-session";
        $data = ['session_date' => now()->subDays(2)->toDateString(), 'start_time' => '10:00', 'end_time' => '12:00'];
        $this->withToken($token)->postJson($path.'/check', $data + ['teacher_id' => 95])->assertOk()
            ->assertJsonPath('can_add', false)->assertJsonPath('conflict_type', 'lesson_subject_conflict');
        foreach ([true, false] as $approve) {
            $this->withToken($token)->postJson($path, $data + ['teacher_id' => 95, 'auto_approve' => $approve])
                ->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
        }
        foreach (['ClassSession', 'StudentSingIn', 'LearningRecord'] as $table) {
            $this->assertDatabaseMissing($table, ['StudentClassID' => $course->ID]);
        }
        $this->assertDatabaseMissing('package_session_ledger', ['package_id' => $package->id]);
        self::assertSame(4, (int) $package->fresh()->remaining_sessions);
        // A pending evaluation created before a scope change must not bypass the same rule on approval.
        $past = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => now()->subDays(3)->toDateString(),
            'StartTime' => '10:00', 'EndTime' => '12:00', 'Status' => 'completed']);
        $draft = LearningRecord::create(['StudentClassID' => $course->ID, 'ClassSessionID' => $past->id,
            'TeacherID' => 95, 'SessionDate' => $past->SessionDate, 'StartTime' => $past->StartTime, 'EndTime' => $past->EndTime,
            'Content' => 'Example', 'Status' => 'pending']);
        $this->withToken($token)->postJson("/api/v1/learning-records/{$draft->id}/approve", [])
            ->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
        self::assertSame('pending', $draft->fresh()->Status);
        $this->assertDatabaseMissing('StudentSingIn', ['ClassSessionID' => $past->id]);
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $past->id]);
        self::assertSame(4, (int) $package->fresh()->remaining_sessions);
        $this->withToken($token)->postJson($path, $data + ['teacher_id' => 94, 'auto_approve' => true])->assertCreated();
        $this->assertDatabaseHas('LearningRecord', ['StudentClassID' => $course->ID, 'TeacherID' => 94, 'Status' => 'approved']);
        self::assertSame(3, (int) $package->fresh()->remaining_sessions);
    }

    public function test_shared_package_quick_add_uses_pool_capacity_when_member_is_full(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $package = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => 1, 'name' => '共用方案快速補課',
            'billing_mode' => 'count', 'total_sessions' => 4, 'remaining_sessions' => 4,
            'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $course = $this->createStudentClass($student->id, [
            'PackageID' => $package->id,
            'SessionCount' => 2,
            'RemainingSessions' => 2,
            'UsedSessions' => 2,
        ]);
        $sibling = $this->createStudentClass($student->id, [
            'PackageID' => $package->id,
            'SessionCount' => 2,
            'RemainingSessions' => 2,
        ]);

        foreach (['2026-03-20', '2026-03-22'] as $date) {
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '19:00:00', 'EndTime' => '21:00:00', 'Status' => 'attended',
            ]);
        }

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$course->ID}/add-session/check", [
            'session_date' => '2026-04-01', 'start_time' => '10:00',
        ]);

        $res->assertOk()->assertJsonPath('can_add', true);
        $this->assertSame(0, ClassSession::where('StudentClassID', $sibling->ID)->count());
    }

    public function test_shared_package_quick_add_refuses_a_new_future_lesson_past_the_plan(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $package = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => 1, 'name' => '共用方案超排提醒',
            'billing_mode' => 'count', 'total_sessions' => 1, 'remaining_sessions' => 1,
            'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $course = $this->createStudentClass($student->id, [
            'PackageID' => $package->id, 'SessionCount' => 1,
            'RemainingSessions' => 0, 'UsedSessions' => 1,
        ]);
        $sibling = $this->createStudentClass($student->id, [
            'PackageID' => $package->id, 'SessionCount' => 1,
            'RemainingSessions' => 0, 'UsedSessions' => 1,
        ]);

        foreach (range(1, 100) as $days) {
            ClassSession::create([
                'StudentClassID' => $sibling->ID,
                'SessionDate' => Carbon::today()->addDays($days)->toDateString(),
                'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'scheduled',
            ]);
        }

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$course->ID}/add-session/check", [
            'session_date' => Carbon::today()->addDays(101)->toDateString(), 'start_time' => '10:00',
        ]);

        // Founder 2026-12-04 (replaces "still can schedule"): the plan has nothing left to plan against, so renew first.
        $res->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('conflict_type', 'full_capacity')
            ->assertJsonPath('error_code', 'SESSIONS_FULL');
    }

    public function test_shared_package_quick_add_ignores_excused_future_occurrences(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $package = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => 1,
            'name' => 'Quick add package with excused occurrences',
            'billing_mode' => 'count', 'total_sessions' => 3, 'remaining_sessions' => 3,
            'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $course = $this->createStudentClass($student->id, [
            'PackageID' => $package->id,
            'SessionCount' => 1,
            'RemainingSessions' => 0,
            'UsedSessions' => 1,
        ]);

        foreach ([7, 9, 11] as $days) {
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => Carbon::today()->addDays($days)->toDateString(),
                'StartTime' => '19:00:00',
                'EndTime' => '20:00:00',
                'Status' => 'excused',
            ]);
        }

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$course->ID}/add-session/check", [
            'session_date' => Carbon::today()->addDays(14)->toDateString(), 'start_time' => '10:00',
        ]);

        $res->assertOk()->assertJsonPath('can_add', true);
    }

    public static function projectedGaps(): array
    {
        return [
            'first gap' => ['2027-02-26'],
            'after moving the last lesson' => ['2027-02-19'],
            'after two moves' => ['2027-02-12'],
            'legacy exception then one move' => ['2027-02-19', null],
            'legacy exception then two moves' => ['2027-02-12', null],
            'two exceptions and three shifted Fridays' => ['2027-02-05', '17:00', true],
            'two exceptions with missing origin times' => ['2027-02-05', null, true],
        ];
    }

    #[DataProvider('projectedGaps')]
    public function test_confirming_the_sixth_projected_lesson_preserves_the_other_five(
        string $gap, ?string $originTime = '17:00', bool $twoExceptions = false
    ): void
    {
        Carbon::setTestNow(Carbon::parse($twoExceptions ? '2027-01-27 10:15:00' : '2027-01-25 20:15:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $start = $twoExceptions ? '2027-01-29' : '2027-01-25';
        $sc = $this->createStudentClass($this->createStudent(1)->id, [
            'SessionCount' => 6, 'RemainingSessions' => 5, 'UsedSessions' => 1, 'ClassType' => 'one_on_three',
            'StartDate' => $start, 'week' => 5, 'time' => '17:00',
        ] + ($twoExceptions ? ['EndDate' => '2027-02-26', 'week1' => 5, 'time1' => '17:00', 'duration1' => 120] : []));
        $id = (int) $sc->ID;
        $lesson = fn (string $date, int $hour = 17, string $status = 'scheduled', string $note = '') => ClassSession::create([
            'StudentClassID' => $id, 'SessionDate' => $date, 'StartTime' => $hour . ':00:00',
            'EndTime' => ($hour + 2) . ':00:00', 'Status' => $status, 'Note' => $note,
            'IsContractException' => $hour !== 17,
        ]);
        $attended = $lesson('2027-01-25', 13, 'attended');
        $saturday = $lesson('2027-01-30', 11);
        if ($twoExceptions) {
            // #6838: both ends of the contract moved off Friday. The remaining three Fridays moved a week later.
            $attended->update(['OriginalSessionDate' => $start, 'OriginalStartTimeHM' => $originTime]);
            $saturday->update(['OriginalSessionDate' => '2027-02-26', 'OriginalStartTimeHM' => $originTime]);
            foreach (['2027-02-05', '2027-02-12', '2027-02-19'] as $origin) {
                $lesson(Carbon::parse($origin)->addWeek()->toDateString())
                    ->update(['OriginalSessionDate' => $origin, 'OriginalStartTimeHM' => $originTime]);
            }
        } else {
            $saturday->update(['OriginalSessionDate' => '2027-01-29', 'OriginalStartTimeHM' => $originTime]);
            $lesson('2027-02-05');
            foreach (['2027-02-12', '2027-02-19'] as $origin) {
                $moved = $origin >= $gap;
                $target = $moved ? Carbon::parse($origin)->addWeek()->toDateString() : $origin;
                $lesson($target, 17, 'scheduled', $moved ? "系統調整堂次（原 {$origin}）" : '')
                    ->update(['OriginalSessionDate' => $origin, 'OriginalStartTimeHM' => '17:00']);
            }
        }
        $dates = fn () => $this->withHeaders($headers)->postJson('/api/v1/student-classes/session-dates', [
            'branch_id' => 1, 'range_start' => '2027-01-25', 'range_end' => '2027-02-28',
            'courses' => [['id' => $id, 'first_class_date' => $start, 'sessions_purchased' => 6, 'days_of_week' => [5]]],
        ])->assertOk()->json((string) $id);
        $actual = fn () => ClassSession::where('StudentClassID', $id)->where('Status', '!=', 'cancelled')
            ->orderBy('SessionDate')->get()->mapWithKeys(fn ($row) => [substr((string) $row->SessionDate, 0, 10) => $row->id])->all();
        $existing = fn () => ClassSession::where('StudentClassID', $id)->where('SessionDate', '!=', $gap)
            ->orderBy('id')->get(['id', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'OriginalSessionDate', 'OriginalStartTimeHM'])->toArray();
        $before = $actual();
        $unchanged = $existing();
        $this->assertCount(5, $before);
        $this->assertSame([$gap], array_column($dates()['projected'], 'session_date'));

        $url = "/api/v1/student-classes/{$id}/add-session";
        $input = ['session_date' => $gap, 'start_time' => '17:00', 'duration_minutes' => 120];
        $this->withHeaders($headers)->postJson($url . '/check', $input)->assertOk()->assertJsonPath('can_add', true);
        $response = $this->withHeaders($headers)->postJson($url, $input)->assertCreated();
        $this->assertSame([], array_column($dates()['projected'], 'session_date'));
        $response->assertJsonPath('moved_from_date', null);
        $expected = $before + [$gap => $response->json('class_session_id')];
        ksort($expected);
        $this->assertSame($expected, $actual());
        $this->withHeaders($headers)->postJson($url, $input)->assertCreated()
            ->assertJsonPath('class_session_id', $expected[$gap])->assertJsonPath('moved_from_date', null);
        $this->assertSame($expected, $actual());
        $this->assertSame($unchanged, $existing());
        $this->assertSame(1, ClassSession::where('StudentClassID', $id)->where('SessionDate', $gap)->count());
        $sc->refresh();
        $this->assertSame(6, (int) $sc->SessionCount);
        $this->assertSame(5, (int) $sc->RemainingSessions);
        $this->assertSame(1, (int) $sc->UsedSessions);
    }

    public static function leaveAndLastLesson(): iterable
    {
        yield 'pending leave still holds its slot' => ['leave_requested', '系統加課'];
        foreach (['leave', 'leave_adjusted', 'excused'] as $status) {
            yield $status . ' with a movable lesson' => [$status, ''];
            yield $status . ' with a placed lesson' => [$status, '系統加課'];
        }
    }

    #[DataProvider('leaveAndLastLesson')]
    public function test_only_approved_leave_on_another_date_frees_a_slot(string $status, string $note): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-25 20:15:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $sc = $this->createStudentClass($this->createStudent(1)->id, [
            'SessionCount' => 2, 'RemainingSessions' => 2, 'week' => 5, 'time' => '17:00',
        ]);
        $slot = ['StudentClassID' => $sc->ID, 'StartTime' => '17:00:00', 'EndTime' => '19:00:00'];
        $leave = ClassSession::create($slot + ['SessionDate' => '2027-02-05', 'Status' => $status]);
        $last = ClassSession::create($slot + ['SessionDate' => '2027-02-12', 'Status' => 'scheduled', 'Note' => $note]);

        $url = "/api/v1/student-classes/{$sc->ID}/add-session";
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $input = ['session_date' => '2027-02-19', 'start_time' => '17:00'];
        $check = $this->withHeaders($headers)->postJson($url . '/check', $input);
        $response = $this->withHeaders($headers)->postJson($url, $input);
        if ($status === 'leave_requested') {
            $check->assertOk()->assertJsonPath('can_add', false);
            $response->assertStatus(409)->assertJsonPath('error_code', 'SESSIONS_FULL');
            $this->assertDatabaseMissing('ClassSession', $slot + ['SessionDate' => '2027-02-19']);
        } else {
            $check->assertOk()->assertJsonPath('can_add', true);
            $response->assertCreated()->assertJsonPath('moved_from_date', null);
            $this->assertDatabaseHas('ClassSession', $slot + ['SessionDate' => '2027-02-19', 'Status' => 'scheduled']);
        }
        $this->assertDatabaseHas('ClassSession', $slot + ['id' => $leave->id, 'SessionDate' => '2027-02-05', 'Status' => $status]);
        $this->assertDatabaseHas('ClassSession', $slot + ['id' => $last->id, 'SessionDate' => '2027-02-12', 'Status' => 'scheduled']);
    }

    public static function lastLessonTypes(): array
    {
        return ['movable' => [true], 'already placed' => [false]];
    }

    #[DataProvider('lastLessonTypes')]
    public function test_a_deducted_sign_in_without_a_lesson_does_not_leave_a_vacancy(bool $movable): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-25 20:15:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, [
            'SessionCount' => 2, 'RemainingSessions' => 1, 'UsedSessions' => 1, 'week' => 5, 'time' => '17:00',
        ]);
        DB::table('StudentSingIn')->insert([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'ClassSessionID' => null, 'TeacherID' => $sc->TeacherID,
            'SignInDT' => '2027-01-25 13:00:00', 'Status' => 'present', 'SessionDeducted' => 1, 'Memo' => '', 'MDT' => now(),
        ]);
        $last = ClassSession::create([
            'StudentClassID' => $sc->ID, 'SessionDate' => '2027-02-12',
            'StartTime' => '17:00:00', 'EndTime' => '19:00:00', 'Status' => 'scheduled',
            'Note' => $movable ? '' : '系統加課',
        ]);
        $url = "/api/v1/student-classes/{$sc->ID}/add-session";
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $input = ['session_date' => '2027-02-19', 'start_time' => '17:00'];
        $this->withHeaders($headers)->postJson($url . '/check', $input)->assertOk()->assertJsonPath('can_add', $movable);
        $response = $this->withHeaders($headers)->postJson($url, $input);
        if ($movable) {
            $response->assertCreated()->assertJsonPath('moved_from_date', '2027-02-12')->assertJsonPath('class_session_id', $last->id);
        } else {
            $response->assertStatus(409)->assertJsonPath('error_code', 'SESSIONS_FULL');
            $this->assertSame('2027-02-12', substr((string) $last->fresh()->SessionDate, 0, 10));
        }
        $this->assertSame(1, ClassSession::where('StudentClassID', $sc->ID)->count());
    }

    // --- add-session: movable session exists → success with moved_from_date ---
    public function test_add_session_moves_last_future_session_and_returns_moved_from(): void
    {
        // The 2026-12-30 19:00-21:00 session must still be in the future; unpinned this went red from
        // 2026-12-30 21:00 Taipei (13:00Z). Laravel's tearDown resets the test clock.
        Carbon::setTestNow(Carbon::parse('2026-10-14 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, ['SessionCount' => 2]);

        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-03-20',
            'StartTime' => '19:00:00',
            'EndTime' => '21:00:00',
            'Status' => 'attended',
        ]);
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-12-30',
            'StartTime' => '19:00:00',
            'EndTime' => '21:00:00',
            'Status' => 'scheduled',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
            'session_date' => '2026-04-05',
            'start_time' => '10:00',
            'duration_minutes' => 60,
            'auto_approve' => false,
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('moved_from_date', '2026-12-30');
    }

    // --- add-session: repeated moves must not exceed Note varchar(255) ---
    // Regression: Sentry PHP-LARAVEL-29 — repeated 系統調整堂次（原 ...） appends
    // with no cap overflowed ClassSession.Note (varchar(255)) and threw
    // "Data too long for column 'Note'" on production (daan, StudentClass 2905).
    // A moved lesson is no longer moved again (#6442), so the long history comes from older notes.
    public function test_add_session_repeated_moves_keep_note_within_column_limit(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        // The course must be full to exercise the move (and note truncation) branch.
        $sc = $this->createStudentClass($student->id, ['SessionCount' => 1, 'RemainingSessions' => 1]);

        $cs = ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => now()->addDays(20)->toDateString(),
            'StartTime' => '19:00:00',
            'EndTime' => '21:00:00',
            'Status' => 'scheduled',
            'Note' => str_repeat('舊備註', 80),
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
                'session_date' => now()->addDays(30)->toDateString(),
                'start_time' => '19:00',
                'duration_minutes' => 120,
                'auto_approve' => false,
            ])->assertStatus(201)->assertJsonPath('class_session_id', $cs->id);

        $cs->refresh();
        $this->assertLessThanOrEqual(255, mb_strlen((string) $cs->Note));
        $this->assertStringEndsWith('系統調整堂次（原 ' . now()->addDays(20)->toDateString() . '）', (string) $cs->Note);
    }

    // in-app #679 / #6442: a fixed-count course; 補排 on one planned date, then on another, must not undo the first.
    public function test_second_makeup_never_moves_the_lesson_the_first_one_placed(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-19 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $sc = $this->createStudentClass($this->createStudent(1)->id, ['SessionCount' => 3, 'week' => 2, 'time' => '19:00']);
        $lesson = fn (string $date, string $status) => ClassSession::create([
            'StudentClassID' => $sc->ID, 'SessionDate' => $date, 'StartTime' => '19:00:00', 'EndTime' => '21:00:00',
            'Status' => $status, 'OriginalSessionDate' => $date, 'OriginalStartTimeHM' => '19:00',
        ]);
        $lesson('2026-12-15', 'completed');
        $ordinary = $lesson('2026-12-22', 'scheduled');
        $last = $lesson('2027-01-12', 'scheduled');
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $makeUp = fn (string $date, string $note = '') => $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", ['session_date' => $date, 'start_time' => '19:00', 'note' => $note ?: null]);

        // 12/29 made up: the last lesson moves there and is now the latest future lesson.
        $makeUp('2026-12-29')->assertStatus(201)->assertJsonPath('moved_from_date', '2027-01-12');
        // 01/05 made up: the lesson nobody placed (12/22) moves, once; the 12/29 lesson stays.
        $makeUp('2027-01-05', '家長要求')->assertStatus(201)->assertJsonPath('moved_from_date', '2026-12-22');
        $this->assertSame('2026-12-29', substr((string) $last->fresh()->SessionDate, 0, 10));

        // Both remaining lessons were placed by a person (one with the person's own note): refuse, move nothing.
        // Every date here is a Tuesday on the fixed schedule, so the off-schedule flag cannot be what protects them.
        $this->assertSame(0, ClassSession::where('StudentClassID', $sc->ID)->where('IsContractException', true)->count());
        $makeUp('2027-01-19')->assertStatus(409)->assertJsonPath('error_code', 'SESSIONS_FULL');
        $this->withHeaders($headers)->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
            'session_date' => '2027-01-19', 'start_time' => '19:00',
        ])->assertOk()->assertJsonPath('can_add', false)->assertJsonPath('error_code', 'SESSIONS_FULL');
        $this->assertSame('2026-12-29', substr((string) $last->fresh()->SessionDate, 0, 10));
        $this->assertSame('2027-01-05', substr((string) $ordinary->fresh()->SessionDate, 0, 10));
        $this->assertSame(3, ClassSession::where('StudentClassID', $sc->ID)->count());
    }

    #[DataProvider('firstMakeUpNotes')]
    public function test_second_makeup_never_moves_a_lesson_the_first_one_added(string $note): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-19 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $sc = $this->createStudentClass($this->createStudent(1)->id, ['SessionCount' => 3, 'week' => 2, 'time' => '19:00']);
        ClassSession::create(['StudentClassID' => $sc->ID, 'SessionDate' => '2026-12-15', 'StartTime' => '19:00:00',
            'EndTime' => '21:00:00', 'Status' => 'completed']);
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $makeUp = fn (string $date, ?string $note = null) => $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", ['session_date' => $date, 'start_time' => '19:00', 'note' => $note]);

        // The form invites a note; the person's note must not erase what marks the lesson as added.
        $first = $makeUp('2026-12-22', $note ?: null)->assertStatus(201)->assertJsonPath('moved_from_date', null)->json('class_session_id');
        $makeUp('2026-12-29')->assertStatus(201)->assertJsonPath('moved_from_date', null);
        $makeUp('2027-01-05')->assertStatus(409)->assertJsonPath('error_code', 'SESSIONS_FULL');
        $this->assertSame('2026-12-22', substr((string) ClassSession::find($first)->SessionDate, 0, 10));
        $this->assertFalse((bool) ClassSession::find($first)->IsContractException);
        if ($note !== '') {
            $this->assertStringStartsWith($note, (string) ClassSession::find($first)->Note);
        }
    }

    public static function firstMakeUpNotes(): array
    {
        return ['system note' => [''], 'person\'s note' => ['家長要求']];
    }

    // #6442 review: a weekday edit re-dates lessons in place; nobody placed them, so they stay movable.
    #[DataProvider('weekdayEdits')]
    public function test_makeup_still_moves_a_lesson_a_weekday_edit_re_dated(array $days, array $redated): void
    {
        Carbon::setTestNow('2026-05-08 10:00:00');
        DB::table('Subject')->where('Subject_Name', 'Math')->where('id', '<>', 1)->update(['Subject_Name' => 'Math (legacy)']);
        DB::table('Subject')->updateOrInsert(['id' => 1], ['School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => 'Math']);
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, ['SessionCount' => 3, 'RemainingSessions' => 2, 'UsedSessions' => 1,
            'StartDate' => '2026-05-03', 'Rate' => 500, 'week' => 7, 'time' => '18:30:00']);
        $past = ClassSession::create(['StudentClassID' => $sc->ID, 'SessionDate' => '2026-05-03', 'StartTime' => '18:30:00',
            'EndTime' => '20:30:00', 'Status' => 'attended']);
        StudentSignIn::create(['StudentClassID' => $sc->ID, 'StudentID' => $student->id, 'TeacherID' => 99, 'GradeID' => 1,
            'SubjectID' => 1, 'CampusID' => 1, 'SignInDT' => '2026-05-03 18:30:00', 'MDT' => now(),
            'ClassSessionID' => $past->id, 'Status' => 'present', 'SessionDeducted' => 1]);
        foreach (['2026-05-10', '2026-05-17'] as $date) {
            ClassSession::create(['StudentClassID' => $sc->ID, 'SessionDate' => $date, 'StartTime' => '18:30:00', 'EndTime' => '20:30:00',
                'Status' => 'scheduled', 'OriginalSessionDate' => $date, 'OriginalStartTimeHM' => '18:30']);
        }
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $this->withHeaders($headers)->putJson("/api/v1/student-classes/{$sc->ID}", [
            'subject' => 'Math', 'class_type' => 'one_on_one', 'duration_hours' => 2, 'days_of_week' => $days, 'start_time' => '18:30',
            'day_time_slots' => array_map(fn ($d) => ['day' => $d, 'start_time' => '18:30'], $days), 'payment_type' => 'session',
        ])->assertOk();
        $this->assertSame($redated, ClassSession::where('StudentClassID', $sc->ID)->where('Status', 'scheduled')
            ->orderBy('SessionDate')->pluck('SessionDate')->map(fn ($d) => substr((string) $d, 0, 10))->all());

        // The course is full (3 of 3); the latest re-dated lesson moves.
        $this->withHeaders($headers)->postJson("/api/v1/student-classes/{$sc->ID}/add-session", ['session_date' => '2026-05-23', 'start_time' => '18:30'])
            ->assertStatus(201)->assertJsonPath('moved_from_date', end($redated));
    }

    public static function weekdayEdits(): array
    {
        return [
            'Sunday to Saturday' => [[6], ['2026-05-09', '2026-05-16']],
            'add Wednesday' => [[3, 7], ['2026-05-10', '2026-05-13']],
        ];
    }

    // #6442 review: a lesson moved by 補排 with the person's own note keeps the move marker, so the next 補排 leaves it.
    public function test_second_makeup_never_moves_a_lesson_the_first_one_moved_with_a_note(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-19 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $sc = $this->createStudentClass($this->createStudent(1)->id, ['SessionCount' => 3, 'week' => 2, 'time' => '19:00']);
        // Rows from before the original-slot column: nothing but the note can mark them.
        $lesson = fn (string $date, string $status) => ClassSession::create(['StudentClassID' => $sc->ID, 'SessionDate' => $date,
            'StartTime' => '19:00:00', 'EndTime' => '21:00:00', 'Status' => $status]);
        $lesson('2026-12-15', 'completed');
        $ordinary = $lesson('2026-12-22', 'scheduled');
        $last = $lesson('2027-01-12', 'scheduled');
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $makeUp = fn (string $date, ?string $note = null) => $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", ['session_date' => $date, 'start_time' => '19:00', 'note' => $note]);

        $makeUp('2026-12-29', '家長要求')->assertStatus(201)->assertJsonPath('moved_from_date', '2027-01-12');
        $this->assertStringStartsWith('家長要求; 系統調整堂次', (string) $last->fresh()->Note);
        $makeUp('2027-01-05')->assertStatus(201)->assertJsonPath('moved_from_date', '2026-12-22');
        $this->assertSame('2026-12-29', substr((string) $last->fresh()->SessionDate, 0, 10));
        $this->assertSame('2027-01-05', substr((string) $ordinary->fresh()->SessionDate, 0, 10));
    }

    // --- check endpoint: locked ---
    public function test_check_endpoint_returns_can_add_false_for_locked(): void
    {
        [$token, $sc] = $this->seedCourseWithLockedSession('attendance');

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
            'session_date' => '2026-03-25',
            'start_time' => '19:00',
        ]);

        $res->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('conflict_type', 'locked_existing')
            ->assertJsonPath('error_code', 'SESSION_LOCKED')
            ->assertJsonStructure(['suggested_actions', 'message']);
    }

    // --- check endpoint: no conflict ---
    public function test_check_endpoint_returns_can_add_true_when_no_conflict(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, ['SessionCount' => 4]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
            'session_date' => '2026-05-01',
            'start_time' => '14:00',
        ]);

        $res->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('conflict_type', 'none');
    }

    /**
     * PRODUCT_LOOP_DOGFOOD_001 Phase 1a: calendar create reuses add-session and must
     * not mutate StudentClass Charge / Paid (or invent Invoice rows).
     */
    public function test_add_session_create_does_not_mutate_charge_paid_or_invoices(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, [
            'SessionCount' => 4,
            'RemainingSessions' => 4,
            'Charge' => 2000,
            'Paid' => 500,
        ]);
        $date = Carbon::today()->addDays(5)->toDateString();
        $invoiceCountBefore = \Illuminate\Support\Facades\DB::table('Invoice')->count();

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
            'session_date' => $date,
            'start_time' => '14:00',
            'duration_minutes' => 120,
            'auto_approve' => false,
        ])->assertSuccessful();

        $after = $sc->fresh();
        $this->assertSame(2000, (int) $after->Charge);
        $this->assertSame(500, (int) ($after->Paid ?? 0));
        $this->assertSame($invoiceCountBefore, \Illuminate\Support\Facades\DB::table('Invoice')->count());
    }

    /**
     * Regression: a count contract with seven attended sessions and one
     * remaining session must still accept its eighth occurrence. Cancelled
     * leave dates are historical exceptions, not additional active sessions.
     * This mirrors the Xindian 周芮緗 8-session contract reported on 2026-08-27.
     */
    public function test_eighth_session_is_not_rejected_as_full_after_cancelled_leave_dates(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $targetDate = Carbon::today()->addDays(2)->toDateString();
        $sc = $this->createStudentClass($student->id, [
            'SessionCount' => 8,
            'RemainingSessions' => 1,
            'UsedSessions' => 7,
            'ClassType' => 'one_on_three',
        ]);

        foreach ([-23, -16, -9, -2, 5, 12, 19] as $offset) {
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate' => Carbon::parse($targetDate)->addDays($offset)->toDateString(),
                'StartTime' => '13:00:00',
                'EndTime' => '15:00:00',
                'Status' => 'attended',
            ]);
        }

        foreach ([-16, -9, -2, 5, 12] as $offset) {
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate' => Carbon::parse($targetDate)->addDays($offset)->toDateString(),
                'StartTime' => '13:00:00',
                'EndTime' => '15:00:00',
                'Status' => 'cancelled',
            ]);
        }

        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
                'session_date' => $targetDate,
                'start_time' => '13:00',
            ])
            ->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('conflict_type', 'none');

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
                'session_date' => $targetDate,
                'start_time' => '13:00',
                'duration_minutes' => 120,
                'auto_approve' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('student_class_id', $sc->ID);

        $this->assertSame(7, ClassSession::where('StudentClassID', $sc->ID)
            ->where('Status', 'attended')
            ->count());
        $this->assertSame(1, ClassSession::where('StudentClassID', $sc->ID)
            ->whereDate('SessionDate', $targetDate)
            ->where('Status', 'scheduled')
            ->count());
        $this->assertSame(1, (int) $sc->fresh()->RemainingSessions);
    }

    // --- check endpoint: full capacity ---
    public function test_check_endpoint_returns_full_capacity(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, [
            'SessionCount' => 1,
            'RemainingSessions' => 0,
            'UsedSessions' => 1,
        ]);

        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-03-20',
            'StartTime' => '10:00:00',
            'EndTime' => '12:00:00',
            'Status' => 'attended',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
            'session_date' => '2026-05-10',
            'start_time' => '10:00',
        ]);

        $res->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('conflict_type', 'full_capacity')
            ->assertJsonPath('error_code', 'SESSIONS_FULL');
    }

    /** Founder 2026-12-04: recording a past lesson is a taught lesson; a used-up contract or shared plan refuses it. */
    public function test_recording_a_past_lesson_is_refused_once_the_bought_lessons_are_used_up(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $start = Carbon::today()->subDays(10)->toDateString();
        $taught = fn (StudentClass $c) => $this->lessonFromBeforeHeldGuard(['StudentClassID' => $c->ID, 'SessionDate' => Carbon::today()->subDays(5)->toDateString(),
            'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'attended']);
        $post = fn (StudentClass $c) => $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/student-classes/{$c->ID}/add-session", ['session_date' => Carbon::today()->subDay()->toDateString(), 'start_time' => '10:00']);

        // Single contract: one lesson bought and taught; a planned lesson sits at the slot being recorded.
        $single = $this->createStudentClass($student->id, ['StartDate' => $start, 'SessionCount' => 1, 'RemainingSessions' => 0, 'UsedSessions' => 1]);
        $taught($single);
        $planned = ClassSession::create(['StudentClassID' => $single->ID, 'SessionDate' => Carbon::today()->subDay()->toDateString(),
            'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => 'scheduled']);
        $post($single)->assertStatus(422)->assertJsonPath('code', 'package_used_up');
        $this->assertSame('scheduled', $planned->fresh()->Status);

        // Shared plan: one lesson bought and debited.
        $package = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => 1, 'name' => '共用方案補登', 'billing_mode' => 'count', 'total_sessions' => 1,
            'remaining_sessions' => 0, 'used_sessions' => 1, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $member = $this->createStudentClass($student->id, ['StartDate' => $start, 'PackageID' => $package->id, 'SessionCount' => 1, 'RemainingSessions' => 0]);
        $this->createStudentClass($student->id, ['StartDate' => $start, 'PackageID' => $package->id, 'SessionCount' => 1, 'RemainingSessions' => 0]);
        \App\Services\PackageDeductionService::deductForSession($package->id, $member->ID, $taught($member)->id, 'attended');
        $post($member)->assertStatus(422)->assertJsonPath('code', 'package_used_up');
        $this->assertSame(1, ClassSession::where('StudentClassID', $member->ID)->count());
    }

    // --- check endpoint: is_ended flag for a slot already in the past ---
    // Regression: 黃奕暟 7/28 mis-add incident (2026-07-29) — quick-add defaulted
    // auto_approve=true and silently auto-approved the evaluation because the
    // picked slot had already ended. FE now needs is_ended to gate a confirm step.
    public function test_check_endpoint_returns_is_ended_true_for_past_slot(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, ['SessionCount' => 4]);

        $past = now()->subDay();

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
            'session_date' => $past->toDateString(),
            'start_time' => '10:00',
            'duration_minutes' => 60,
        ]);

        $res->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('is_ended', true);
    }

    // In-app #330: omitting auto_approve for a historical make-up must leave
    // the evaluation pending; approval is an explicit opt-in only.
    public function test_add_session_defaults_to_pending_evaluation_for_ended_slot(): void
    {
        Carbon::setTestNow('2026-09-20 12:00:00');
        try {
            $token = $this->createDirectorToken([1]);
            $student = $this->createStudent(1);
            $sc = $this->createStudentClass($student->id, ['SessionCount' => 4]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
                'session_date' => '2026-09-19',
                'start_time' => '10:00',
                'duration_minutes' => 120,
                // Deliberately omit auto_approve to cover the fail-closed default.
            ]);

            $res->assertCreated()
                ->assertJsonPath('auto_approved', false)
                ->assertJsonPath('deducted', false);

            $record = LearningRecord::where('ClassSessionID', $res->json('class_session_id'))->firstOrFail();
            $this->assertSame('pending', (string) $record->Status);
            $this->assertNull($record->ApprovedAt);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_expired_session_check_requires_confirmation_before_auto_approval(): void
    {
        Carbon::setTestNow('2026-09-20 09:55:00');
        try {
            $token = $this->createDirectorToken([1]);
            $student = $this->createStudent(1);
            $sc = $this->createStudentClass($student->id, ['SessionCount' => 4]);
            $url = "/api/v1/student-classes/{$sc->ID}/add-session";
            $form = ['session_date' => '2026-09-20', 'start_time' => '09:00', 'duration_minutes' => 60];
            $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
            $this->postJson("$url/check", $form)->assertOk()->assertJsonPath('can_add', true)->assertJsonPath('is_ended', false);
            Carbon::setTestNow('2026-09-20 10:01:00');
            $this->postJson($url, $form + ['auto_approve' => true, 'expected_is_ended' => false])
                ->assertConflict()->assertJsonPath('error_code', 'SESSION_TIME_CHANGED');
            $this->assertSame(0, ClassSession::where('StudentClassID', $sc->ID)->count());
            $this->assertSame(0, (int) $sc->refresh()->UsedSessions);
            $this->postJson("$url/check", $form)->assertOk()->assertJsonPath('is_ended', true);
            $this->postJson($url, $form + ['auto_approve' => true, 'expected_is_ended' => true])
                ->assertCreated()->assertJsonPath('auto_approved', true)->assertJsonPath('deducted', true);
            $this->assertSame(1, ClassSession::where('StudentClassID', $sc->ID)->count());
            $this->assertSame(1, (int) $sc->refresh()->UsedSessions);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_add_session_explicit_auto_approve_still_approves_ended_slot(): void
    {
        Carbon::setTestNow('2026-09-20 12:00:00');
        try {
            $token = $this->createDirectorToken([1]);
            $student = $this->createStudent(1);
            $sc = $this->createStudentClass($student->id, ['SessionCount' => 4]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
                'session_date' => '2026-09-19',
                'start_time' => '10:00',
                'duration_minutes' => 120,
                'auto_approve' => true,
            ]);

            $res->assertCreated()
                ->assertJsonPath('auto_approved', true)
                ->assertJsonPath('deducted', true);

            $record = LearningRecord::where('ClassSessionID', $res->json('class_session_id'))->firstOrFail();
            $this->assertSame('approved', (string) $record->Status);
            $this->assertNotNull($record->ApprovedAt);

            // In-app #502: an auto-approved past lesson also gets the sign-in part-time payroll reads, and one debit.
            $signIns = StudentSignIn::where('ClassSessionID', $res->json('class_session_id'))->active()->get();
            $this->assertCount(1, $signIns);
            $this->assertSame('present', (string) $signIns[0]->Status);
            $this->assertSame((int) $record->TeacherID, (int) $signIns[0]->TeacherID);
            $this->assertSame(1, \Illuminate\Support\Facades\DB::table('session_deduction_ledger')
                ->where('class_session_id', $res->json('class_session_id'))->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    // --- check endpoint: is_ended flag for a slot still in the future ---
    public function test_check_endpoint_returns_is_ended_false_for_future_slot(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, ['SessionCount' => 4]);

        // Y2: use a future date at 23:00 to avoid same-day isEnded ambiguity.
        $future = now()->addDays(2);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
            'session_date' => $future->toDateString(),
            'start_time' => '23:00',
            'duration_minutes' => 30,
        ]);

        $res->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('is_ended', false);
    }

    // --- API contract: 409 still has message field (backward compat) ---
    public function test_409_response_always_contains_message_field(): void
    {
        [$token, $sc] = $this->seedCourseWithLockedSession('attendance');

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
            'session_date' => '2026-03-25',
            'start_time' => '19:00',
            'duration_minutes' => 120,
        ]);

        $res->assertStatus(409);
        $json = $res->json();
        $this->assertArrayHasKey('message', $json, '409 response must include message for backward compat');
        $this->assertNotEmpty($json['message']);
    }

    // --- race condition: check passes but state changes before submit ---
    public function test_race_condition_check_passes_then_submit_gets_409(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, ['SessionCount' => 4]);

        $cs = ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-06-10',
            'StartTime' => '14:00:00',
            'EndTime' => '16:00:00',
            'Status' => 'scheduled',
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $checkRes = $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", [
                'session_date' => '2026-06-10', 'start_time' => '14:00',
            ]);
        $checkRes->assertOk()->assertJsonPath('can_add', true);

        StudentSignIn::create([
            'StudentClassID' => $sc->ID,
            'StudentID' => $student->id,
            'ClassSessionID' => $cs->id,
            'SignInDT' => now(), 'MDT' => now(),
            'Status' => 'present', 'CampusID' => 1,
        ]);

        $submitRes = $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
                'session_date' => '2026-06-10', 'start_time' => '14:00',
                'duration_minutes' => 120, 'auto_approve' => false,
            ]);

        $submitRes->assertStatus(409)
            ->assertJsonPath('error_code', 'SESSION_LOCKED')
            ->assertJsonStructure(['suggested_actions']);
    }

    // --- check and add-session error_code values must match ---
    public function test_preview_and_save_report_both_reasons_for_a_locked_lesson(): void
    {
        [$token, $sc] = $this->seedCourseWithLockedSession('learning_record');
        $session = ClassSession::where('StudentClassID', $sc->ID)->sole();
        StudentSignIn::create([
            'StudentClassID' => $sc->ID, 'StudentID' => $sc->StudentID, 'ClassSessionID' => $session->id,
            'SignInDT' => now(), 'MDT' => now(), 'Status' => 'present', 'CampusID' => 1,
        ]);
        $path = "/api/v1/student-classes/{$sc->ID}/add-session";
        $slot = ['session_date' => '2026-03-25', 'start_time' => '19:00'];
        foreach (["$path/check" => 200, $path => 409] as $url => $status) {
            $this->withToken($token)->postJson($url, $slot)->assertStatus($status)
                ->assertJsonPath('error_code', 'SESSION_LOCKED')
                ->assertJsonPath('conflict_session_id', $session->id)
                ->assertJsonPath('has_attendance', true)
                ->assertJsonPath('has_approved_learning_record', true);
        }
        $this->assertSame('attended', $session->fresh()->Status);
    }

    public function test_check_and_add_session_return_same_error_code_for_locked(): void
    {
        [$token, $sc] = $this->seedCourseWithLockedSession('attendance');
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $params = ['session_date' => '2026-03-25', 'start_time' => '19:00'];

        $checkJson = $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", $params)
            ->json();
        $submitJson = $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", array_merge($params, ['duration_minutes' => 120]))
            ->json();

        $this->assertSame($checkJson['error_code'], $submitJson['error_code']);
        $this->assertSame($checkJson['conflict_type'], $submitJson['conflict_type']);
    }

    // ── helpers ──

    private function seedCourseWithLockedSession(string $lockType): array
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, ['SessionCount' => 4]);

        $cs = ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-03-25',
            'StartTime' => '19:00:00',
            'EndTime' => '21:00:00',
            'Status' => 'attended',
        ]);

        if ($lockType === 'attendance') {
            StudentSignIn::create([
                'StudentClassID' => $sc->ID,
                'StudentID' => $student->id,
                'ClassSessionID' => $cs->id,
                'SignInDT' => now(),
                'MDT' => now(),
                'Status' => 'present',
                'CampusID' => 1,
            ]);
        } elseif ($lockType === 'learning_record') {
            LearningRecord::create([
                'StudentClassID' => $sc->ID,
                'ClassSessionID' => $cs->id,
                'TeacherID' => 99,
                'Content' => 'Test',
                'Subject' => 'Math',
                'SessionDate' => '2026-03-25',
                'StartTime' => '19:00:00',
                'EndTime' => '21:00:00',
                'Status' => 'approved',
                'ApprovedAt' => now(),
            ]);
        }

        return [$token, $sc];
    }

    private function createDirectorToken(array $campusIds): string
    {
        $user = User::create([
            'LoginName' => 'dir-addsess-' . uniqid() . '@test.com',
            'Name' => '主任測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0912345678',
        ]);
        foreach ($campusIds as $cid) {
            UserCampus::create(['CampusID' => $cid, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return $token;
    }

    private function createStudent(int $campusId): Student
    {
        return Student::create([
            'name' => '加課測試生-' . uniqid(),
            'CampusID' => $campusId,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
    }

    private function createStudentClass(int $studentId, array $overrides = []): StudentClass
    {
        return StudentClass::create(array_merge([
            'StudentID' => $studentId,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => now(),
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 0,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 8,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
        ], $overrides));
    }

    public function test_completed_count_course_allows_makeup_after_cancelling_attended_lesson_without_changing_count_or_charge(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createStudentClass($student->id, [
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
            'Charge' => 8000,
            'Paid' => 1,
            'Rate' => 2000,
        ]);
        foreach (['2026-12-05', '2026-12-12', '2026-12-19'] as $d) {
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate' => $d,
                'StartTime' => '15:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'attended',
            ]);
        }
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-12-26',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'cancelled',
            'Note' => 'cancelled-after-attended',
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $makeup = ['session_date' => '2027-01-09', 'start_time' => '15:00', 'duration_minutes' => 120];

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", $makeup)
            ->assertOk()
            ->assertJsonPath('conflict_type', 'none')
            ->assertJsonPath('can_add', true);

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", $makeup)
            ->assertCreated()
            ->assertJsonPath('session_date', '2027-01-09');

        $fresh = $sc->fresh();
        $this->assertSame(4, (int) $fresh->SessionCount);
        $this->assertSame(8000, (int) $fresh->Charge);
        $this->assertSame(1, (int) $fresh->Stop);
        $this->assertSame('completed', (string) $fresh->closed_reason);

        // Once the 1 owed lesson is booked, a second makeup attempt must hit SESSIONS_FULL.
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", [
                'session_date' => '2027-01-16',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'SESSIONS_FULL');
    }

    public function test_terminal_and_early_settled_closures_block_add_session_even_with_unused_sessions(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $payload = ['session_date' => '2027-01-09', 'start_time' => '15:00', 'duration_minutes' => 120];

        // Refunded courses are refused at the route middleware (RefuseTerminalClosure) before the controller.
        $refunded = $this->createStudentClass($student->id, [
            'Stop' => 1,
            'closed_reason' => 'refunded',
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 2,
            'RemainingSessions' => 2,
        ]);
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$refunded->ID}/add-session/check", $payload)
            ->assertStatus(422)
            ->assertJsonPath('code', 'course_refunded');
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$refunded->ID}/add-session", $payload)
            ->assertStatus(422)
            ->assertJsonPath('code', 'course_refunded');

        $cases = [
            ['Stop' => 1, 'closed_reason' => 'waived'],
            ['Stop' => 1, 'closed_reason' => 'settled'],
            ['Stop' => 1, 'closed_reason' => 'settled_pending'],
            ['Stop' => 1, 'closed_reason' => 'usage_settled'],
            ['Stop' => 1, 'closed_reason' => 'contract_amended'],
            ['Stop' => 1, 'closed_reason' => 'converted_trial'],
            ['Stop' => 1, 'closed_reason' => 'completed', 'settlement_locked_at' => now()],
        ];

        foreach ($cases as $overrides) {
            $sc = $this->createStudentClass($student->id, array_merge([
                'ScheduleMode' => 'count',
                'SessionCount' => 4,
                'UsedSessions' => 2,
                'RemainingSessions' => 2,
            ], $overrides));

            $this->withHeaders($headers)
                ->postJson("/api/v1/student-classes/{$sc->ID}/add-session/check", $payload)
                ->assertOk()
                ->assertJsonPath('conflict_type', 'course_closed')
                ->assertJsonPath('error_code', 'COURSE_CLOSED_NO_ADD_SESSION')
                ->assertJsonPath('can_add', false);

            $this->withHeaders($headers)
                ->postJson("/api/v1/student-classes/{$sc->ID}/add-session", $payload)
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'COURSE_CLOSED_NO_ADD_SESSION');
        }
    }

    public function test_completed_course_future_makeup_is_visible_in_attendance_index_and_accepts_rfid_swipe(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $student->RFID = 'RF-MAKEUP-6996';
        $student->enable = 1;
        $student->save();

        ApiClient::create([
            'Name' => 'Reader Campus 1',
            'CampusID' => 1,
            'ApiKeyHash' => hash('sha256', 'key-makeup-6996'),
            'Purpose' => 'attendance_device',
            'Active' => 1,
        ]);

        $completed = $this->createStudentClass($student->id, [
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
            'Charge' => 8000,
            'Paid' => 1,
            'Rate' => 2000,
        ]);
        foreach (['2026-12-05', '2026-12-12', '2026-12-19'] as $d) {
            ClassSession::create([
                'StudentClassID' => $completed->ID,
                'SessionDate' => $d,
                'StartTime' => '15:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'attended',
            ]);
        }

        // Control: a paused course's leftover scheduled row must stay hidden by default.
        $paused = $this->createStudentClass($student->id, [
            'Stop' => 1,
            'closed_reason' => null,
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 1,
            'RemainingSessions' => 3,
        ]);
        $pausedSession = ClassSession::create([
            'StudentClassID' => $paused->ID,
            'SessionDate' => '2027-01-09',
            'StartTime' => '18:00:00',
            'EndTime' => '20:00:00',
            'Status' => 'scheduled',
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $booked = $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completed->ID}/add-session", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertCreated();
        $makeupSessionId = (int) $booked->json('class_session_id');

        // #6996: staff editing or clearing the lesson note must preserve makeup provenance so visibility & swipe keep working.
        $this->withHeaders($headers)
            ->patchJson("/api/v1/class-sessions/{$makeupSessionId}", ['status' => 'scheduled', 'note' => '家長改約備註'])
            ->assertOk();
        $this->assertTrue(StudentClass::hasManualMakeupNote(ClassSession::find($makeupSessionId)?->Note));
        $this->withHeaders($headers)
            ->patchJson("/api/v1/class-sessions/{$makeupSessionId}", ['status' => 'scheduled', 'note' => ''])
            ->assertOk();
        $this->assertTrue(StudentClass::hasManualMakeupNote(ClassSession::find($makeupSessionId)?->Note));

        // Default attendance/session index (without include_stopped_scheduled) must include the completed-course makeup
        // while keeping the paused course's leftover scheduled row hidden.
        $indexRes = $this->withHeaders($headers)
            ->getJson('/api/v1/class-sessions?branch_id=1&start=2027-01-09&end=2027-01-09&exclude_history_future=1')
            ->assertOk();
        $returnedIds = collect($indexRes->json('data') ?? [])->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertContains($makeupSessionId, $returnedIds);
        $this->assertNotContains((int) $pausedSession->id, $returnedIds);

        // RFID swipe on the makeup lesson date must match the makeup session (201, not 202 no_session) and deduct once.
        Carbon::setTestNow(Carbon::parse('2027-01-09 14:55:00', 'Asia/Taipei'));
        $this->flushHeaders()
            ->withHeaders(['X-API-KEY' => 'key-makeup-6996', 'Accept' => 'application/json'])
            ->postJson('/api/v1/attendance/swipe', [
                'RFID' => 'RF-MAKEUP-6996',
                'SwipeAt' => '2027-01-09 14:55:00',
            ])
            ->assertCreated();
        $this->assertSame(1, StudentSignIn::where('ClassSessionID', $makeupSessionId)->count());
        $this->assertSame(0, (int) $completed->fresh()->RemainingSessions);
    }

    public function test_completed_course_past_backfill_pending_assessment_stays_visible_in_teacher_learning_records(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $directorToken = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $teacher = User::create([
            'LoginName' => 'teacher-6996-' . uniqid() . '@test.com',
            'Name' => '老師甲',
            'PSW' => 'secret',
            'type' => 'T',
            'phone' => '0912345678',
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        $teacherToken = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $teacher->id,
            'token' => $teacherToken,
            'expires_at' => now()->addDay(),
        ]);

        $completed = $this->createStudentClass($student->id, [
            'TeacherID' => $teacher->id,
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
        ]);
        foreach (['2026-12-05', '2026-12-12', '2026-12-19'] as $d) {
            ClassSession::create([
                'StudentClassID' => $completed->ID,
                'SessionDate' => $d,
                'StartTime' => '15:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'attended',
            ]);
        }

        // Backfill an already-ended lesson without auto-approve -> creates completed session + pending LearningRecord.
        $res = $this->withHeaders(['Authorization' => "Bearer {$directorToken}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/student-classes/{$completed->ID}/add-session", [
                'session_date' => '2026-12-28',
                'start_time' => '15:00',
                'duration_minutes' => 120,
                'auto_approve' => false,
            ])
            ->assertCreated();
        $sessionId = (int) $res->json('class_session_id');

        // Control: a paused course's stale pending assessment on a completed session without backfill marker stays excluded.
        $paused = $this->createStudentClass($student->id, [
            'TeacherID' => $teacher->id,
            'Stop' => 1,
            'closed_reason' => null,
            'ScheduleMode' => 'count',
        ]);
        $pausedCs = ClassSession::create([
            'StudentClassID' => $paused->ID,
            'SessionDate' => '2026-12-27',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'completed',
            'Note' => 'legacy-non-backfill',
        ]);
        LearningRecord::create([
            'StudentClassID' => $paused->ID,
            'ClassSessionID' => $pausedCs->id,
            'TeacherID' => $teacher->id,
            'Content' => '',
            'Subject' => '數學',
            'SessionDate' => '2026-12-27',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'pending',
        ]);

        $listRes = $this->withHeaders(['Authorization' => "Bearer {$teacherToken}", 'Accept' => 'application/json'])
            ->getJson('/api/v1/learning-records?branch_id=1&per_page=50')
            ->assertOk();
        $rows = $listRes->json('data') ?? $listRes->json();
        $returnedSessionIds = collect($rows)
            ->map(fn ($r) => (int) ($r['ClassSessionID'] ?? $r['class_session_id'] ?? 0))
            ->all();
        $this->assertContains($sessionId, $returnedSessionIds);
        $this->assertNotContains((int) $pausedCs->id, $returnedSessionIds);
    }

    public function test_completed_package_member_makeup_consumes_shared_pool_and_blocks_second_booking(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $package = CoursePackage::create([
            'student_id' => $student->id,
            'campus_id' => 1,
            'name' => '共用方案歷史補課',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 4,
            'remaining_sessions' => 1,
            'used_sessions' => 3,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        // Active two sibling subjects make this a shared package; third member is closed (completed).
        $activeA = $this->createStudentClass($student->id, ['PackageID' => $package->id, 'Stop' => 0, 'SubjectID' => 1, 'SessionCount' => 4]);
        $this->createStudentClass($student->id, ['PackageID' => $package->id, 'Stop' => 0, 'SubjectID' => 2, 'SessionCount' => 4]);
        $completedMember = $this->createStudentClass($student->id, [
            'PackageID' => $package->id,
            'Stop' => 1,
            'closed_reason' => 'completed',
            'SubjectID' => 3,
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 0,
        ]);
        // Ledger records 3 consumed lessons out of 4 purchased -> exactly 1 unused pool lesson left.
        foreach (['2026-12-05', '2026-12-12', '2026-12-19'] as $d) {
            $past = ClassSession::create([
                'StudentClassID' => $activeA->ID,
                'SessionDate' => $d,
                'StartTime' => '10:00:00',
                'EndTime' => '12:00:00',
                'Status' => 'attended',
            ]);
            PackageSessionLedger::create([
                'package_id' => $package->id,
                'student_class_id' => $activeA->ID,
                'class_session_id' => $past->id,
                'delta' => -1,
                'reason' => 'attendance_deduct',
            ]);
        }

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        // First future makeup on the completed member uses the 1 remaining pool slot -> allowed.
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedMember->ID}/add-session", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertCreated();

        // Second future makeup on the completed member exceeds pool capacity -> must hit SESSIONS_FULL.
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedMember->ID}/add-session/check", [
                'session_date' => '2027-01-16',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('error_code', 'SESSIONS_FULL');

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedMember->ID}/add-session", [
                'session_date' => '2027-01-16',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'SESSIONS_FULL');

        // Advance past the first makeup date while it remains unmarked -> overdue unmarked makeup must keep reserving the pool slot.
        Carbon::setTestNow(Carbon::parse('2027-01-10 10:00:00', 'Asia/Taipei'));
        AuthToken::where('token', $token)->update(['expires_at' => now()->addDay()]);
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedMember->ID}/add-session/check", [
                'session_date' => '2027-01-16',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('error_code', 'SESSIONS_FULL');
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedMember->ID}/add-session", [
                'session_date' => '2027-01-16',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'SESSIONS_FULL');
    }

    public function test_completed_course_future_makeup_reserves_teacher_one_on_one_capacity(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $studentA = $this->createStudent(1);
        $studentB = $this->createStudent(1);

        $completedA = $this->createStudentClass($studentA->id, [
            'TeacherID' => 99,
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'ClassType' => 'one_on_one',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
        ]);
        foreach (['2026-12-05', '2026-12-12', '2026-12-19'] as $d) {
            ClassSession::create([
                'StudentClassID' => $completedA->ID,
                'SessionDate' => $d,
                'StartTime' => '15:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'attended',
            ]);
        }

        $activeB = $this->createStudentClass($studentB->id, [
            'TeacherID' => 99,
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'ClassType' => 'one_on_one',
            'SessionCount' => 4,
            'UsedSessions' => 0,
            'RemainingSessions' => 4,
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $booked = $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedA->ID}/add-session", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertCreated();
        $makeupSessionId = (int) $booked->json('class_session_id');

        // Another student trying to book the same teacher at the same one-on-one slot must be rejected.
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$activeB->ID}/add-session/check", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('error_code', 'TEACHER_CAPACITY_CONFLICT');

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$activeB->ID}/add-session", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'TEACHER_CAPACITY_CONFLICT');

        // Recurring-booking window loader must also see the completed-course makeup session.
        $loaded = \App\Services\Scheduling\ScheduleGuardWindowLoader::loadClassSessions(
            [99],
            ['site-1' => [1]],
            '2027-01-02',
            '2027-01-31',
            null
        );
        $loadedIds = collect($loaded['sessions'][99]['site-1'] ?? [])->pluck('class_session_id')->map(fn ($v) => (int) $v)->all();
        $this->assertContains($makeupSessionId, $loadedIds);
    }

    public function test_reusing_unmarked_scheduled_slot_on_completed_course_establishes_makeup_visibility_and_rfid(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $student->RFID = 'RF-REUSE-6996';
        $student->enable = 1;
        $student->save();

        ApiClient::create([
            'Name' => 'Reader Reuse 6996',
            'CampusID' => 1,
            'ApiKeyHash' => hash('sha256', 'key-reuse-6996'),
            'Purpose' => 'attendance_device',
            'Active' => 1,
        ]);

        $completed = $this->createStudentClass($student->id, [
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
        ]);
        // Pre-existing unmarked scheduled row without any makeup marker (hidden by default on stopped course).
        $existing = ClassSession::create([
            'StudentClassID' => $completed->ID,
            'SessionDate' => '2027-01-09',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
            'Note' => '',
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $beforeIds = collect($this->withHeaders($headers)
            ->getJson('/api/v1/class-sessions?branch_id=1&start=2027-01-09&end=2027-01-09')
            ->assertOk()->json('data') ?? [])->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertNotContains((int) $existing->id, $beforeIds);

        // Booking the same slot via add-session with an empty note must reuse the row and establish makeup provenance.
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completed->ID}/add-session", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertCreated()
            ->assertJsonPath('class_session_id', (int) $existing->id);
        $this->assertTrue(StudentClass::hasManualMakeupNote($existing->fresh()->Note));

        $afterIds = collect($this->withHeaders($headers)
            ->getJson('/api/v1/class-sessions?branch_id=1&start=2027-01-09&end=2027-01-09')
            ->assertOk()->json('data') ?? [])->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertContains((int) $existing->id, $afterIds);

        Carbon::setTestNow(Carbon::parse('2027-01-09 14:55:00', 'Asia/Taipei'));
        $this->flushHeaders()
            ->withHeaders(['X-API-KEY' => 'key-reuse-6996', 'Accept' => 'application/json'])
            ->postJson('/api/v1/attendance/swipe', [
                'RFID' => 'RF-REUSE-6996',
                'SwipeAt' => '2027-01-09 14:55:00',
            ])
            ->assertCreated();
    }

    public function test_reusing_unmarked_scheduled_slot_on_completed_course_blocks_when_teacher_is_double_booked(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $studentA = $this->createStudent(1);
        $studentB = $this->createStudent(1);

        $completedA = $this->createStudentClass($studentA->id, [
            'TeacherID' => 99,
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'ClassType' => 'one_on_one',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
        ]);
        // Hidden unmarked scheduled row on completed course A.
        ClassSession::create([
            'StudentClassID' => $completedA->ID,
            'SessionDate' => '2027-01-09',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
            'Note' => '',
        ]);

        // Active one-on-one booking for student B already occupies teacher 99 at the same slot.
        $activeB = $this->createStudentClass($studentB->id, [
            'TeacherID' => 99,
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'ClassType' => 'one_on_one',
            'SessionCount' => 4,
            'UsedSessions' => 0,
            'RemainingSessions' => 4,
        ]);
        ClassSession::create([
            'StudentClassID' => $activeB->ID,
            'SessionDate' => '2027-01-09',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $payload = ['session_date' => '2027-01-09', 'start_time' => '15:00', 'duration_minutes' => 120];

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedA->ID}/add-session/check", $payload)
            ->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('error_code', 'TEACHER_CAPACITY_CONFLICT');

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedA->ID}/add-session", $payload)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'TEACHER_CAPACITY_CONFLICT');
    }

    public function test_completed_course_makeup_occupies_room_capacity_against_other_teacher(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $studentA = $this->createStudent(1);
        $studentB = $this->createStudent(1);
        // Capacity 2 = 1 teacher + 1 student; another teacher + student in the same room must be blocked.
        $roomId = DB::table('rooms')->insertGetId(['campus_id' => 1, 'name' => '小教室6996', 'capacity' => 2]);

        $completedA = $this->createStudentClass($studentA->id, [
            'TeacherID' => 99,
            'room_id' => $roomId,
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'ClassType' => 'one_on_one',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
        ]);
        foreach (['2026-12-05', '2026-12-12', '2026-12-19'] as $d) {
            ClassSession::create([
                'StudentClassID' => $completedA->ID,
                'SessionDate' => $d,
                'StartTime' => '15:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'attended',
            ]);
        }

        // Different teacher (98) with an active course sharing the same small room.
        $activeB = $this->createStudentClass($studentB->id, [
            'TeacherID' => 98,
            'room_id' => $roomId,
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'ClassType' => 'one_on_one',
            'SessionCount' => 4,
            'UsedSessions' => 0,
            'RemainingSessions' => 4,
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $slot = ['session_date' => '2027-01-09', 'start_time' => '15:00', 'duration_minutes' => 120];

        // Teacher 99 books the completed-course makeup in the small room first.
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedA->ID}/add-session", $slot)
            ->assertCreated();

        // Teacher 98 attempting to book the same small room at the same time must hit room capacity conflict.
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$activeB->ID}/add-session/check", $slot)
            ->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('error_code', 'TEACHER_CAPACITY_CONFLICT');

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$activeB->ID}/add-session", $slot)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'TEACHER_CAPACITY_CONFLICT');
    }

    public function test_activating_two_dormant_slots_on_completed_package_member_blocks_second_with_sessions_full(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $package = CoursePackage::create([
            'student_id' => $student->id,
            'campus_id' => 1,
            'name' => '共用方案休眠堂次',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 4,
            'remaining_sessions' => 1,
            'used_sessions' => 3,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $activeA = $this->createStudentClass($student->id, ['PackageID' => $package->id, 'Stop' => 0, 'SubjectID' => 1, 'SessionCount' => 4]);
        $this->createStudentClass($student->id, ['PackageID' => $package->id, 'Stop' => 0, 'SubjectID' => 2, 'SessionCount' => 4]);
        $completedMember = $this->createStudentClass($student->id, [
            'PackageID' => $package->id,
            'Stop' => 1,
            'closed_reason' => 'completed',
            'SubjectID' => 3,
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 0,
        ]);
        foreach (['2026-12-05', '2026-12-12', '2026-12-19'] as $d) {
            $past = ClassSession::create([
                'StudentClassID' => $activeA->ID,
                'SessionDate' => $d,
                'StartTime' => '10:00:00',
                'EndTime' => '12:00:00',
                'Status' => 'attended',
            ]);
            PackageSessionLedger::create([
                'package_id' => $package->id,
                'student_class_id' => $activeA->ID,
                'class_session_id' => $past->id,
                'delta' => -1,
                'reason' => 'attendance_deduct',
            ]);
        }
        // Two dormant unmarked future scheduled rows on the completed package member while pool has only 1 lesson left.
        $dormant1 = ClassSession::create([
            'StudentClassID' => $completedMember->ID,
            'SessionDate' => '2027-01-09',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
            'Note' => '',
        ]);
        ClassSession::create([
            'StudentClassID' => $completedMember->ID,
            'SessionDate' => '2027-01-16',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
            'Note' => '',
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        // Activating the 1st dormant slot succeeds and consumes the 1 remaining pool slot.
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedMember->ID}/add-session", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertCreated()
            ->assertJsonPath('class_session_id', (int) $dormant1->id);

        // Activating the 2nd dormant slot must be rejected by shared-pool capacity (SESSIONS_FULL).
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedMember->ID}/add-session/check", [
                'session_date' => '2027-01-16',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertOk()
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('error_code', 'SESSIONS_FULL');

        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedMember->ID}/add-session", [
                'session_date' => '2027-01-16',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'SESSIONS_FULL');
    }

    public function test_completed_course_makeup_blocks_overlapping_booking_for_same_student_with_different_teacher(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);

        $completed = $this->createStudentClass($student->id, [
            'TeacherID' => 99,
            'SubjectID' => 1,
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'StartDate' => '2026-12-01',
            'EndDate' => '2026-12-26',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
        ]);
        foreach (['2026-12-05', '2026-12-12', '2026-12-19'] as $d) {
            ClassSession::create([
                'StudentClassID' => $completed->ID,
                'SessionDate' => $d,
                'StartTime' => '15:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'attended',
            ]);
        }

        // Another active course for the SAME student with a DIFFERENT teacher (98) and no shared room.
        $otherCourse = $this->createStudentClass($student->id, [
            'TeacherID' => 98,
            'SubjectID' => 2,
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 0,
            'RemainingSessions' => 4,
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $slot = ['session_date' => '2027-01-09', 'start_time' => '15:00', 'duration_minutes' => 120];

        // Book the completed-course makeup first.
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completed->ID}/add-session", $slot)
            ->assertCreated();

        // Same student attempting to book an overlapping lesson on another course (different teacher) must be rejected
        // by both ClassSessionMaterializationService::assertStudentSlotAvailable() (422) and ScheduleGuardService::studentOverlapConflict().
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$otherCourse->ID}/add-session", $slot)
            ->assertStatus(422);

        $overlap = app(\App\Services\ScheduleGuardService::class)->studentOverlapConflict(
            $otherCourse,
            '2027-01-09',
            '15:00:00',
            '17:00:00'
        );
        $this->assertNotNull($overlap);
    }

    public function test_activating_dormant_note_only_slot_on_completed_course_blocks_when_student_overlaps_other_teacher(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);

        $completed = $this->createStudentClass($student->id, [
            'TeacherID' => 99,
            'SubjectID' => 1,
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
        ]);
        // Dormant unmarked scheduled row on the completed course (same 15:00-17:00 duration).
        $dormant = ClassSession::create([
            'StudentClassID' => $completed->ID,
            'SessionDate' => '2027-01-09',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
            'Note' => '',
        ]);

        // Student already has an active overlapping lesson with a different teacher (98) and no shared room.
        $otherCourse = $this->createStudentClass($student->id, [
            'TeacherID' => 98,
            'SubjectID' => 2,
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 0,
            'RemainingSessions' => 4,
        ]);
        ClassSession::create([
            'StudentClassID' => $otherCourse->ID,
            'SessionDate' => '2027-01-09',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        // Activating the dormant row with its existing duration (only Note changes) must still hit the student overlap guard (422).
        $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completed->ID}/add-session", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertStatus(422);
        $this->assertFalse(StudentClass::hasManualMakeupNote($dormant->fresh()->Note));
    }

    public function test_exclude_history_future_keeps_completed_shared_package_member_makeup_when_member_own_quota_is_full(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $package = CoursePackage::create([
            'student_id' => $student->id,
            'campus_id' => 1,
            'name' => '共用方案滿額成員可見性',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 4,
            'remaining_sessions' => 2,
            'used_sessions' => 2,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $this->createStudentClass($student->id, ['PackageID' => $package->id, 'Stop' => 0, 'SubjectID' => 1, 'SessionCount' => 4]);
        $this->createStudentClass($student->id, ['PackageID' => $package->id, 'Stop' => 0, 'SubjectID' => 2, 'SessionCount' => 4]);
        // Member's own SessionCount=2 is already exhausted by 2 attended lessons, while the shared pool still has 2 lessons left.
        $completedMember = $this->createStudentClass($student->id, [
            'PackageID' => $package->id,
            'Stop' => 1,
            'closed_reason' => 'completed',
            'SubjectID' => 3,
            'ScheduleMode' => 'count',
            'SessionCount' => 2,
            'UsedSessions' => 2,
            'RemainingSessions' => 0,
        ]);
        foreach (['2026-12-05', '2026-12-12'] as $d) {
            $past = ClassSession::create([
                'StudentClassID' => $completedMember->ID,
                'SessionDate' => $d,
                'StartTime' => '10:00:00',
                'EndTime' => '12:00:00',
                'Status' => 'attended',
            ]);
            PackageSessionLedger::create([
                'package_id' => $package->id,
                'student_class_id' => $completedMember->ID,
                'class_session_id' => $past->id,
                'delta' => -1,
                'reason' => 'attendance_deduct',
            ]);
        }

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $booked = $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedMember->ID}/add-session", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertCreated();
        $makeupId = (int) $booked->json('class_session_id');

        $indexRes = $this->withHeaders($headers)
            ->getJson("/api/v1/class-sessions?branch_id=1&student_class_id={$completedMember->ID}&start=2027-01-01&end=2027-01-31&exclude_history_future=1")
            ->assertOk();
        $ids = collect($indexRes->json('data') ?? [])->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertContains($makeupId, $ids);
    }

    public function test_orphan_scheduled_cleanup_and_digest_preserve_completed_course_makeup_while_removing_stopped_residue(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);

        $completed = $this->createStudentClass($student->id, [
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
        ]);
        foreach (['2026-12-05', '2026-12-12', '2026-12-19'] as $d) {
            ClassSession::create([
                'StudentClassID' => $completed->ID,
                'SessionDate' => $d,
                'StartTime' => '15:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'attended',
            ]);
        }

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $makeupId = (int) $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completed->ID}/add-session", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertCreated()
            ->json('class_session_id');

        // Actual stopped-course orphan residue (paused course, non-makeup scheduled row).
        $paused = $this->createStudentClass($student->id, [
            'Stop' => 1,
            'closed_reason' => null,
            'ScheduleMode' => 'count',
        ]);
        $residue = ClassSession::create([
            'StudentClassID' => $paused->ID,
            'SessionDate' => '2027-01-10',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
        ]);

        $digest = app(\App\Services\BusinessDigestService::class)->metrics(1, false);
        $this->assertSame(1, (int) ($digest['data_quality']['orphan_stop_scheduled'] ?? -1));

        \Illuminate\Support\Facades\Artisan::call('fix:orphan-scheduled-sessions');

        $this->assertSame('scheduled', (string) ClassSession::findOrFail($makeupId)->Status);
        $this->assertSame('cancelled', (string) $residue->fresh()->Status);

        $digestAfter = app(\App\Services\BusinessDigestService::class)->metrics(1, false);
        $this->assertSame(0, (int) ($digestAfter['data_quality']['orphan_stop_scheduled'] ?? -1));
    }

    public function test_shared_package_total_reduction_counts_closed_course_makeup_and_cancels_excess_active_lesson(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);

        $package = CoursePackage::create([
            'campus_id' => 1,
            'student_id' => $student->id,
            'name' => '共用方案降堂補課測試',
            'class_type' => 'one_on_one',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 4,
            'used_sessions' => 1,
            'remaining_sessions' => 3,
            'enabled' => true,
            'stop' => false,
        ]);

        $completedMember = $this->createStudentClass($student->id, [
            'PackageID' => $package->id,
            'PackageTotalSessions' => 4,
            'SessionCount' => 4,
            'UsedSessions' => 1,
            'RemainingSessions' => 3,
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'SubjectID' => 1,
        ]);
        $activeA = $this->createStudentClass($student->id, [
            'PackageID' => $package->id,
            'PackageTotalSessions' => 4,
            'SessionCount' => 4,
            'UsedSessions' => 1,
            'RemainingSessions' => 3,
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SubjectID' => 2,
        ]);
        $activeB = $this->createStudentClass($student->id, [
            'PackageID' => $package->id,
            'PackageTotalSessions' => 4,
            'SessionCount' => 4,
            'UsedSessions' => 1,
            'RemainingSessions' => 3,
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SubjectID' => 3,
        ]);

        $past = ClassSession::create([
            'StudentClassID' => $completedMember->ID,
            'SessionDate' => '2026-12-20',
            'StartTime' => '10:00:00',
            'EndTime' => '12:00:00',
            'Status' => 'attended',
        ]);
        PackageSessionLedger::create([
            'package_id' => $package->id,
            'student_class_id' => $completedMember->ID,
            'class_session_id' => $past->id,
            'delta' => -1,
            'reason' => 'attendance_deduct',
        ]);

        // Two movable active-member future lessons + one booked closed-course makeup = 3 reservations (remaining 3).
        $activeFirst = ClassSession::create([
            'StudentClassID' => $activeA->ID,
            'SessionDate' => '2027-01-11',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
        ]);
        $activeSecond = ClassSession::create([
            'StudentClassID' => $activeB->ID,
            'SessionDate' => '2027-01-18',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
        ]);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $makeupId = (int) $this->withHeaders($headers)
            ->postJson("/api/v1/student-classes/{$completedMember->ID}/add-session", [
                'session_date' => '2027-01-09',
                'start_time' => '15:00',
                'duration_minutes' => 120,
            ])
            ->assertCreated()
            ->json('class_session_id');

        // Reduce total_sessions from 4 to 3 (remaining 3 -> 2): must cancel 1 movable active lesson and keep the makeup.
        $result = app(\App\Services\PackageTotalSessionsService::class)->apply($package, 3, 1);

        $cancelledIds = array_column($result['cancelled_sessions'], 'session_id');
        $this->assertSame([$activeSecond->id], $cancelledIds);
        $this->assertSame('scheduled', (string) ClassSession::findOrFail($makeupId)->Status);
        $this->assertSame('scheduled', (string) $activeFirst->fresh()->Status);
        $this->assertSame('cancelled', (string) $activeSecond->fresh()->Status);

        $summary = app(\App\Services\SharedPackagePlanningService::class)->summarize($package->fresh());
        $this->assertSame(2, (int) $summary['remaining_sessions']);
        $this->assertSame(2, (int) $summary['future_planned_sessions']);
    }
}
