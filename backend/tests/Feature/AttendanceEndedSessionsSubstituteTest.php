<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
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
 * B1/B2 Regression — endedSessions (2026-04-21)
 *
 * Bug：補點名 (GET /api/v1/attendance/ended-sessions) 在 teacher role 時，
 * 原老師仍看到被代課的已結束堂；代課老師可能看到同課程其他非代課堂。
 *
 * 修正：追加堂次級 whereExists/whereNotExists 精確過濾。
 */
class AttendanceEndedSessionsSubstituteTest extends TestCase
{
    use RefreshDatabase;

    public function test_original_teacher_cannot_see_substituted_ended_session(): void
    {
        [$t1Token, , , , $subSession] = $this->seedEndedSubstitutedSession();

        $res = $this->callEndedSessions($t1Token);
        $res->assertOk();
        $ids = $this->extractIds($res);
        $this->assertNotContains((int) $subSession->id, $ids,
            '原老師不應在補點名看到被代課的已結束堂（AC-B1）');
    }

    public function test_substitute_teacher_can_see_substituted_ended_session(): void
    {
        [, $t2Token, , $t2Id, $subSession] = $this->seedEndedSubstitutedSession();

        $res = $this->callEndedSessions($t2Token);
        $res->assertOk();
        $ids = $this->extractIds($res);
        $this->assertContains((int) $subSession->id, $ids,
            '代課老師應在補點名看到被代課的已結束堂（AC-B2）');

        $row = collect($res->json('data'))->firstWhere('class_session_id', (int) $subSession->id);
        $this->assertNotNull($row);
        $this->assertSame($t2Id, (int) ($row['teacher_id'] ?? 0),
            'ended-sessions row.teacher_id 應指向代課老師');
    }

    public function test_original_teacher_still_sees_non_substituted_ended_session(): void
    {
        [$t1Token, , $t1Id, , , $normalSession] = $this->seedEndedSubstitutedSession();

        $res = $this->callEndedSessions($t1Token);
        $res->assertOk();
        $ids = $this->extractIds($res);
        $this->assertContains((int) $normalSession->id, $ids,
            '原老師無代課的已結束堂仍應出現在補點名（AC-B3 防過度排除）');
    }

    public function test_substitute_teacher_does_not_see_other_contract_sessions(): void
    {
        [, $t2Token, , , , $normalSession] = $this->seedEndedSubstitutedSession();

        $res = $this->callEndedSessions($t2Token);
        $res->assertOk();
        $ids = $this->extractIds($res);
        $this->assertNotContains((int) $normalSession->id, $ids,
            '代課老師不應因代過某課程而看到同課程其他非代課堂（AC-B4）');
    }

    public function test_original_teacher_cannot_mark_substituted_session_attendance(): void
    {
        [$t1Token, , , , $subSession] = $this->seedEndedSubstitutedSession();

        $this->postAttendance($t1Token, $subSession)
            ->assertStatus(403)
            ->assertJson(['message' => '非該堂的授課老師，無法操作']);
    }

    public function test_substitute_teacher_can_mark_substituted_session_attendance(): void
    {
        [, $t2Token, , $t2Id, $subSession] = $this->seedEndedSubstitutedSession();

        $this->postAttendance($t2Token, $subSession)
            ->assertCreated();

        $this->assertDatabaseHas('StudentSingIn', [
            'ClassSessionID' => $subSession->id,
            'TeacherID' => $t2Id,
            'Status' => 'present',
        ]);
    }

    public function test_original_teacher_can_still_mark_same_day_non_substituted_session(): void
    {
        [$t1Token, , $t1Id, , , $normalSession] = $this->seedEndedSubstitutedSession();

        $this->postAttendance($t1Token, $normalSession)
            ->assertCreated();

        $this->assertDatabaseHas('StudentSingIn', [
            'ClassSessionID' => $normalSession->id,
            'TeacherID' => $t1Id,
            'Status' => 'present',
        ]);
    }

    public function test_teaching_campus_teachers_can_list_and_mark_their_own_partner_lessons(): void
    {
        [$contract, $sub, $teacher, $subTeacher, $covered, $normal] = $this->seedEndedSubstitutedSession();
        UserCampus::whereIn('UserID', [$teacher, $subTeacher])->update(['CampusID' => 13]);
        $course = StudentClass::findOrFail($covered->StudentClassID);
        Student::whereKey($course->StudentID)->update(['CampusID' => 11]);
        $course->forceFill(['teaching_campus_id' => 13])->save();
        Schedule::where('student_course_id', $course->ID)->update(['branch_id' => 11]);

        $this->assertSame([(int) $normal->id], $this->extractIds($this->callEndedSessions($contract, 13)->assertOk()));
        $this->assertSame([(int) $covered->id], $this->extractIds($this->callEndedSessions($sub, 13)->assertOk()));
        $markId = (int) $this->postAttendance($sub, $covered)->assertCreated()->json('id');
        // The teacher sees and can take back their own just-made mark for a lesson taught at their campus (row campus = 11).
        $listed = collect($this->withToken($sub)->getJson('/api/v1/attendance?branch_id=13&per_page=100&start_date=2000-01-01&end_date=2100-01-01')->assertOk()->json('data'))->firstWhere('id', $markId);
        $this->assertTrue($listed['can_undo_own'] ?? false);
        $this->withToken($sub)->deleteJson("/api/v1/attendance/{$markId}")->assertOk();
        $this->assertNotNull(\Illuminate\Support\Facades\DB::table('StudentSingIn')->where('id', $markId)->value('VoidedAt'));
        $this->withToken($contract)->postJson('/api/v1/attendance', ['ClassSessionID' => $normal->id,
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'Status' => 'leave'])->assertCreated();
        $this->assertDatabaseHas('schedules', ['student_course_id' => $course->ID, 'branch_id' => 11, 'status' => 'leave']);
        $this->assertDatabaseHas('StudentSingIn', ['ClassSessionID' => $normal->id, 'CampusID' => 11, 'Status' => 'leave']);
    }

    public function test_makeup_assessment_teacher_is_resolved_before_pagination_and_at_roll_call(): void
    {
        [$contract, $sub, $teacher, $subTeacher, $covered, $normal] = $this->seedEndedSubstitutedSession();
        $course = StudentClass::findOrFail($covered->StudentClassID);
        Student::whereKey($course->StudentID)->update(['CampusID' => 11]);
        UserCampus::whereIn('UserID', [$teacher, $subTeacher])->update(['CampusID' => 13]);
        $course->forceFill(['teaching_campus_id' => 13])->save();
        config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_11' => true]]);
        $row = Schedule::where('student_course_id', $course->ID)->where('status', 'scheduled')->sole();
        $row->update(['type' => 'extra', 'original_schedule_id' => null, 'teacher_id' => $teacher, 'branch_id' => 13]);
        \App\Models\LearningRecord::create(['ClassSessionID' => $covered->id, 'StudentClassID' => $course->ID,
            'TeacherID' => $subTeacher, 'Status' => 'pending', 'Content' => '']);
        $uri = '/api/v1/attendance/ended-sessions?branch_id=13&per_page=1';
        foreach ([[$contract, $normal, $teacher], [$sub, $covered, $subTeacher]] as [$token, $lesson, $assigned]) {
            $this->withToken($token)->getJson($uri)->assertOk()->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.class_session_id', (int) $lesson->id)->assertJsonPath('data.0.teacher_id', $assigned);
            $this->withToken($token)->getJson($uri.'&page=2')->assertOk()->assertJsonCount(0, 'data');
        }
        $this->postAttendance($contract, $covered)->assertForbidden();
        $this->postAttendance($sub, $covered)->assertCreated();
    }

    // ── Helpers ──────────────────────────────────────────────────

    /**
     * @return array{0:string,1:string,2:int,3:int,4:ClassSession,5:ClassSession}
     *         [t1Token, t2Token, t1Id, t2Id, substitutedSession, normalSession]
     */
    private function seedEndedSubstitutedSession(): array
    {
        $campusId = 1;
        $pastDate = Carbon::now()->subDays(2)->toDateString();

        $t1 = User::create([
            'LoginName' => 't1-ended@example.com', 'Name' => '契約老師T1', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0911003001', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $t1->id, 'Admin' => 0, 'Approved' => 1]);
        $t1Token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $t1->id, 'token' => $t1Token, 'expires_at' => now()->addDay()]);

        $t2 = User::create([
            'LoginName' => 't2-ended@example.com', 'Name' => '代課老師T2', 'PSW' => 'x',
            'type' => 'T', 'phone' => '0911004002', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $t2->id, 'Admin' => 0, 'Approved' => 1]);
        $t2Token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $t2->id, 'token' => $t2Token, 'expires_at' => now()->addDay()]);

        $student = Student::create([
            'name' => '補點名代課測試生', 'CampusID' => $campusId, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $sc = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $t1->id, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 20,
            'SessionCount' => 10, 'SessionDuration' => 120,
            'RemainingSessions' => 10, 'UsedSessions' => 0,
            'Charge' => 1600, 'Pay' => 16000, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);

        // 被代課的已結束堂（pastDate 14:00–16:00, status=scheduled, 無 SignIn）
        $subSession = ClassSession::create([
            'StudentClassID' => $sc->ID, 'SessionDate' => $pastDate,
            'StartTime' => '14:00', 'EndTime' => '16:00', 'Status' => 'scheduled',
        ]);

        // 無代課的已結束堂（pastDate 18:00–20:00, 同課程不同時段）
        $normalSession = ClassSession::create([
            'StudentClassID' => $sc->ID, 'SessionDate' => $pastDate,
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'scheduled',
        ]);

        // 代課記錄：只代 14:00 那堂
        $anchor = Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $t1->id,
            'day_of_week' => (int) Carbon::parse($pastDate)->dayOfWeekIso,
            'start_time' => '14:00',
            'end_time' => '16:00',
            'status' => 'rescheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => $campusId,
            'schedule_date' => $pastDate,
            'student_course_id' => $sc->ID,
        ]);

        Schedule::create([
            'student_id' => $student->id,
            'teacher_id' => $t2->id,
            'day_of_week' => (int) Carbon::parse($pastDate)->dayOfWeekIso,
            'start_time' => '14:00',
            'end_time' => '16:00',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => $campusId,
            'schedule_date' => $pastDate,
            'student_course_id' => $sc->ID,
            'original_schedule_id' => $anchor->id,
        ]);

        return [$t1Token, $t2Token, (int) $t1->id, (int) $t2->id, $subSession, $normalSession];
    }

    /** A moved lesson still belongs to its original subject even with another teacher. */
    private function sharedConflict(): array
    {
        [$original, $cover, $from, $to, $session, $other] = $this->seedEndedSubstitutedSession();
        $course = StudentClass::findOrFail($session->StudentClassID);
        $day = Carbon::parse($session->SessionDate);
        foreach ([[8301, '國文'], [8302, '物理']] as [$id, $name]) {
            DB::table('Subject')->updateOrInsert(['id' => $id], ['Subject_Name' => $name, 'School_id' => 1, 'Grade_no' => 1]);
        }
        $group = DB::table('course_packages')->insertGetId([
            'student_id' => $course->StudentID, 'campus_id' => 1, 'name' => 'Two subjects',
            'total_sessions' => 10, 'remaining_sessions' => 10, 'used_sessions' => 0,
            'class_type' => $course->ClassType, 'billing_mode' => 'count', 'enabled' => 1, 'stop' => 0,
        ]);
        $course->forceFill(['PackageID' => $group, 'SubjectID' => 8301,
            'week' => $day->copy()->subDay()->dayOfWeekIso, 'time' => '13:00:00',
            'StartDate' => $day->copy()->subMonth()->toDateString()])->save();
        $target = $course->replicate()->forceFill(['SubjectID' => 8302, 'TeacherID' => $to,
            'week' => $day->dayOfWeekIso, 'time' => '14:00:00']);
        $target->forceFill(['EndDate' => $day->copy()->subWeek()->toDateString()])->save();
        $session->forceFill(['SubjectID' => 8301])->save();
        DB::table('teacher_subject_levels')->insert(['teacher_id' => $to, 'subject_id' => 8302, 'level' => 'elementary']);
        return [$original, $cover, $to, $session, $target, $course];
    }

    public function test_shared_plan_conflict_is_visible_and_direct_or_batch_attendance_cannot_charge(): void
    {
        [$original, $token, $to, $session, $target, $course] = $this->sharedConflict();
        $this->secondPoolCourse($target);
        $d = Carbon::parse($session->SessionDate)->toDateString();
        $list = $this->withToken($token)->getJson("/api/v1/class-sessions?start=$d&end=$d&per_page=500")->assertOk()->json('data');
        $item = collect($list)->firstWhere('id', $session->id);
        self::assertSame('國文', $item['subject_name']);
        self::assertSame($to, $item['teacher_id']);
        self::assertTrue(app(\App\Services\ContractScheduleMatcher::class)->matchesContract($d, '14:00', '16:00', $target));
        self::assertTrue($item['subject_review_required']);
        $ended = $this->callEndedSessions($token)->assertOk()->json('data');
        self::assertTrue(collect($ended)->firstWhere('id', $session->id)['subject_review_required']);
        $this->postAttendance($original, $session)->assertForbidden();
        $this->postAttendance($token, $session)->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
        $payload = ['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
            'TeacherID' => $course->TeacherID, 'Status' => 'late', 'mark_mode' => 'ended'];
        $this->withToken($token)->postJson('/api/v1/attendance/batch-mark', ['items' => [$payload]])
            ->assertUnprocessable()->assertJsonPath('success_count', 0)->assertJsonPath('results.0.data.code', 'lesson_subject_conflict');
        $this->withToken($token)->postJson('/api/v1/attendance', ['Status' => 'absent'] + $payload)->assertUnprocessable();
        foreach (['attended', 'late', 'absent', 'leave'] as $status) {
            $this->withToken($token)->patchJson("/api/v1/class-sessions/{$session->id}", ['status' => $status])
                ->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
        }
        $this->assertDatabaseHas('ClassSession', ['id' => $session->id, 'Status' => 'scheduled', 'StudentClassID' => $course->ID]);
        foreach (['StudentSingIn', 'LearningRecord'] as $table) {
            $this->assertDatabaseMissing($table, ['ClassSessionID' => $session->id]);
        }
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $session->id]);
        $this->assertDatabaseMissing('package_session_ledger', ['package_id' => $course->PackageID]);
        $this->assertDatabaseHas('course_packages', ['id' => $course->PackageID, 'remaining_sessions' => 10]);
    }

    /** The teacher has two courses in the plan: nobody can tell which subject the lesson is, so it still needs a director. */
    private function secondPoolCourse(StudentClass $target): void
    {
        DB::table('Subject')->updateOrInsert(['id' => 8304], ['Subject_Name' => '化學', 'School_id' => 1, 'Grade_no' => 1]);
        $target->replicate()->forceFill(['SubjectID' => 8304])->save();
    }

    /** #6530 S2: roll call by the pool's other teacher (or a director, for them) files the lesson under their own course. */
    #[\PHPUnit\Framework\Attributes\DataProvider('rollCalls')]
    public function test_marking_a_pool_lesson_taught_by_the_other_teacher_moves_it_to_their_course(string $via, string $status, bool $scoped): void
    {
        [$original, $token, $to, $session, $target, $course] = $this->sharedConflict();
        if (!$scoped) {
            DB::table('teacher_subject_levels')->where('teacher_id', $to)->delete();
        }
        $list = collect($this->callEndedSessions($token)->assertOk()->json('data'))->firstWhere('id', $session->id);
        self::assertFalse($list['subject_review_required'], 'the teacher can mark it now');
        $this->postAttendance($original, $session)->assertForbidden();
        self::assertSame((int) $course->ID, (int) $session->fresh()->StudentClassID, 'a refused mark moves nothing');

        $by = $via === 'director' ? $this->directorToken() : $token;
        $item = ['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id, 'Status' => $status, 'mark_mode' => 'ended'];
        match ($via) {
            'batch' => $this->withToken($by)->postJson('/api/v1/attendance/batch-mark', ['items' => [$item]])->assertOk()->assertJsonPath('success_count', 1),
            'status' => $this->withToken($by)->patchJson("/api/v1/class-sessions/{$session->id}", ['status' => $status])->assertOk(),
            'slot' => $this->withToken($by)->postJson('/api/v1/attendance', ['ClassSessionID' => null, 'StartTime' => '14:00', 'EndTime' => '16:00',
                'SessionDate' => Carbon::parse($session->SessionDate)->toDateString()] + $item)->assertCreated(),
            default => $this->withToken($by)->postJson('/api/v1/attendance', $item)->assertCreated(),
        };

        self::assertSame((int) $target->ID, (int) $session->fresh()->StudentClassID);
        self::assertSame(8302, (int) $session->fresh()->SubjectID);
        $signIns = DB::table('StudentSingIn')->where('ClassSessionID', $session->id)->whereNull('VoidedAt')->get();
        self::assertCount($via === 'status' && $status === 'leave' ? 0 : 1, $signIns);
        foreach ($signIns as $signIn) {
            self::assertSame([(int) $target->ID, 8302, $to], [(int) $signIn->StudentClassID, (int) $signIn->SubjectID, (int) $signIn->TeacherID]);
        }
        self::assertSame(0, DB::table('LearningRecord')->where('ClassSessionID', $session->id)->whereNull('VoidedAt')
            ->where(fn ($q) => $q->where('TeacherID', '<>', $to)->orWhere('StudentClassID', '<>', $target->ID))->count());
        self::assertSame($status === 'leave' ? 0 : -1, (int) DB::table('package_session_ledger')->where('package_id', $course->PackageID)->sum('delta'));
        self::assertSame(0, (int) DB::selectOne(\App\Services\SubstituteScheduleService::POOL_OTHER_SUBJECT_SUBSTITUTE_SQL)->c);
        $this->assertDatabaseHas('class_session_reassignments', ['class_session_id' => $session->id, 'new_student_class_id' => $target->ID]);
    }

    /** The phone lost the first response. A retry names the original course even though the substitute pair is retired. */
    #[\PHPUnit\Framework\Attributes\DataProvider('poolRetries')]
    public function test_quick_pool_retry_cannot_materialize_a_second_lesson(string $first, string $again, bool $director): void
    {
        [, $teacher, , $lesson, $target, $source] = $this->sharedConflict();
        $token = $director ? $this->directorToken() : $teacher;
        $day = Carbon::parse($lesson->SessionDate)->toDateString();
        $slot = ['StudentID' => $source->StudentID, 'StudentClassID' => $source->ID, 'SessionDate' => $day,
            'StartTime' => '14:00', 'EndTime' => '16:00', 'mark_mode' => 'arrival'];
        $send = fn (string $status) => $this->withToken($token)->postJson('/api/v1/attendance', $slot + ['Status' => $status]);
        $send($first)->assertCreated();
        self::assertSame((int) $target->ID, (int) $lesson->fresh()->StudentClassID);
        $snapshot = static fn () => array_map(static fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(),
            ['ClassSession', 'StudentSingIn', 'package_session_ledger', 'session_deduction_ledger', 'class_session_reassignments']);
        $before = $snapshot();

        $retry = $send($again);
        if ($director) {
            $retry->assertStatus(409)->assertJsonPath('code', 'attendance_slot_reassigned');
        } else {
            $retry->assertForbidden(); // The original substitute no longer has access to this course.
        }
        self::assertSame($before, $snapshot());
        self::assertSame($first, DB::table('StudentSingIn')->where('ClassSessionID', $lesson->id)->whereNull('VoidedAt')->value('Status'));
    }

    public static function poolRetries(): array
    {
        return [['leave', 'leave', true], ['present', 'present', true], ['present', 'leave', true], ['leave', 'present', true],
            ['leave', 'leave', false], ['present', 'present', false]];
    }

    /** Quick attendance names the original course and a clock slot, without a ClassSessionID. */
    #[\PHPUnit\Framework\Attributes\DataProvider('quickMarks')]
    public function test_quick_pool_mark_returns_the_actual_lesson_and_both_courses(string $status, bool $director): void
    {
        [, $teacher, , $session, $target, $course] = $this->sharedConflict();
        $date = Carbon::parse($session->SessionDate)->toDateString();
        $this->withToken($director ? $this->directorToken() : $teacher)->postJson('/api/v1/attendance', [
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
            'StartTime' => '14:00', 'EndTime' => '16:00', 'SessionDate' => $date,
            'mark_mode' => 'arrival', 'Status' => $status,
        ])->assertCreated()->assertJson(['pool_reassignment' => [
            'from' => (int) $course->ID, 'StudentClassID' => (int) $target->ID,
            'StudentID' => (int) $course->StudentID, 'ClassSessionID' => (int) $session->id,
            'SessionDate' => $date, 'StartTime' => '14:00', 'EndTime' => '16:00', 'Status' => $status,
        ]]);
        self::assertSame((int) $target->ID, (int) $session->fresh()->StudentClassID);
        self::assertSame(1, DB::table('StudentSingIn')->where('ClassSessionID', $session->id)
            ->where('StudentClassID', $target->ID)->where('Status', $status)->whereNull('VoidedAt')->count());
        self::assertSame($status === 'leave' ? 0 : -1, (int) DB::table('package_session_ledger')
            ->where('package_id', $course->PackageID)->where('class_session_id', $session->id)->sum('delta'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('quickMarks')]
    public function test_quick_pool_mark_rejects_a_different_end_time_without_moving_or_charging(string $status, bool $director): void
    {
        [, $teacher, , $session, , $course] = $this->sharedConflict();
        $this->withToken($director ? $this->directorToken() : $teacher)->postJson('/api/v1/attendance', [
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
            'StartTime' => '14:00', 'EndTime' => '15:00', 'SessionDate' => Carbon::parse($session->SessionDate)->toDateString(),
            'mark_mode' => 'arrival', 'Status' => $status,
        ])->assertConflict()->assertJsonPath('code', 'attendance_slot_changed');
        self::assertSame((int) $course->ID, (int) $session->fresh()->StudentClassID);
        $this->assertDatabaseMissing('StudentSingIn', ['ClassSessionID' => $session->id]);
        $this->assertDatabaseMissing('package_session_ledger', ['package_id' => $course->PackageID]);
        $this->assertDatabaseMissing('class_session_reassignments', ['class_session_id' => $session->id]);
    }

    public static function quickMarks(): array
    {
        return [['present', true], ['present', false], ['leave', true], ['leave', false]];
    }

    public static function rollCalls(): array
    {
        return ['teacher' => ['teacher', 'present', true], 'teacher without subject settings' => ['teacher', 'late', false],
            'teacher marks leave' => ['teacher', 'leave', true], 'batch' => ['batch', 'present', true], 'by slot' => ['slot', 'present', true],
            'director for them' => ['director', 'present', true], 'status change' => ['status', 'attended', true],
            'status change to leave' => ['status', 'leave', false]];
    }

    /** Review of d8d234b23: an unclear target must refuse, not fall back to recording the old subject. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unclearRollCalls')]
    public function test_roll_call_is_refused_when_the_course_is_unclear_even_without_subject_settings(string $case, string $by): void
    {
        [$original, $token, $to, $session, $target, $course] = $this->sharedConflict();
        DB::table('teacher_subject_levels')->where('teacher_id', $to)->delete();
        $case === 'ended' ? $target->forceFill(['Stop' => 1])->save() : $this->secondPoolCourse($target);
        $by = $by === 'director' ? $this->directorToken() : $token;
        $item = ['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id, 'Status' => 'present', 'mark_mode' => 'ended'];

        $this->withToken($by)->postJson('/api/v1/attendance', $item)->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
        $this->withToken($by)->postJson('/api/v1/attendance/batch-mark', ['items' => [$item]])->assertUnprocessable()->assertJsonPath('success_count', 0);
        foreach (['attended', 'absent', 'leave'] as $status) {
            $this->withToken($by)->patchJson("/api/v1/class-sessions/{$session->id}", ['status' => $status])->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
        }
        $this->assertDatabaseMissing('StudentSingIn', ['ClassSessionID' => $session->id]);
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $session->id]);
        $this->assertDatabaseMissing('package_session_ledger', ['package_id' => $course->PackageID]);
        self::assertSame('scheduled', $session->fresh()->Status);
        // The list says so before the teacher tries.
        self::assertTrue(collect($this->callEndedSessions($token)->assertOk()->json('data'))->firstWhere('id', $session->id)['subject_review_required']);
    }

    public static function unclearRollCalls(): array
    {
        return [['two courses', 'teacher'], ['two courses', 'director'], ['ended', 'teacher'], ['ended', 'director']];
    }

    /** The course's own teacher cannot mark, by any door, a lesson the timetable gives to the other teacher. */
    public function test_the_first_teacher_cannot_record_a_lesson_given_to_the_other_teacher(): void
    {
        [$original, , , $session, , $course] = $this->sharedConflict();
        $this->withToken($original)->patchJson("/api/v1/class-sessions/{$session->id}", ['status' => 'attended'])->assertForbidden();
        self::assertSame([(int) $course->ID, 'scheduled'], [(int) $session->fresh()->StudentClassID, $session->fresh()->Status]);
    }

    /** Review of d8d234b23: the timetable changes between the decision and the locks. Roll call never undoes that change. */
    #[\PHPUnit\Framework\Attributes\DataProvider('changesBeforeTheLock')]
    public function test_roll_call_follows_the_timetable_as_it_is_under_the_locks(string $change, string $by, bool $bySlot): void
    {
        [$original, $token, $to, $session, $target, $course] = $this->sharedConflict();
        DB::table('teacher_subject_levels')->where('teacher_id', $to)->delete();
        $rows = DB::table('schedules')->where('student_course_id', $course->ID)->where('status', 'scheduled');
        $given = $change !== 'given to the other teacher';
        if (!$given) {
            (clone $rows)->update(['teacher_id' => $course->TeacherID]);
        }
        $third = (int) User::create(['LoginName' => 'third-6530@example.com', 'Name' => 'third', 'PSW' => 'x', 'type' => 'T',
            'phone' => '0900653001', 'MustChangePassword' => false])->id;
        UserCampus::create(['CampusID' => 1, 'UserID' => $third, 'Admin' => 0, 'Approved' => 1]);
        $before = DB::transactionLevel();
        $done = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class,
            function ($event) use (&$done, $before, $change, $rows, $target, $to, $course, $third) {
                if ($done || $event->connection->transactionLevel() !== $before + 1) {
                    return;
                }
                $done = true;
                match ($change) {
                    'taken back' => (clone $rows)->update(['teacher_id' => $course->TeacherID]),
                    'second course' => $this->secondPoolCourse($target),
                    // Both the course and the lesson went to a third teacher: they agree with each other, not with the request.
                    'course and lesson to a third teacher' => [
                        (clone $rows)->update(['teacher_id' => $third]),
                        DB::table('StudentClass')->where('ID', $target->ID)->update(['TeacherID' => $third]),
                    ],
                    default => (clone $rows)->update(['teacher_id' => $to]),
                };
            });

        $by = $by === 'teacher' ? $token : $this->directorToken();
        $lesson = $bySlot ? ['SessionDate' => Carbon::parse($session->SessionDate)->toDateString(), 'StartTime' => '14:00', 'EndTime' => '16:00']
            : ['ClassSessionID' => $session->id];
        $res = $this->withToken($by)->postJson('/api/v1/attendance', $lesson + ['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
            'Status' => 'present', 'mark_mode' => 'ended']);

        self::assertTrue($done);
        $res->assertStatus($given ? 422 : 409)->assertJsonPath('code', 'lesson_subject_conflict');
        self::assertSame((int) $course->ID, (int) $session->fresh()->StudentClassID);
        $this->assertDatabaseCount('class_session_reassignments', 0);
        $this->assertDatabaseMissing('StudentSingIn', ['ClassSessionID' => $session->id]);
    }

    public static function changesBeforeTheLock(): array
    {
        $out = [];
        foreach ([false, true] as $bySlot) {
            foreach (['taken back', 'second course', 'course and lesson to a third teacher'] as $change) {
                $out[] = [$change, 'teacher', $bySlot];
                $out[] = [$change, 'director', $bySlot];
            }
            $out[] = ['given to the other teacher', 'director', $bySlot];
        }

        return $out;
    }

    /** All or nothing: roll call that is refused after the move leaves the lesson where it was. */
    public function test_a_refused_roll_call_undoes_the_move(): void
    {
        [, $token, , $session, , $course] = $this->sharedConflict();
        DB::table('course_packages')->where('id', $course->PackageID)->update(['total_sessions' => 0, 'remaining_sessions' => 0]);
        $before = DB::table('schedules')->orderBy('id')->get()->toJson();

        $this->postAttendance($token, $session)->assertUnprocessable()->assertJsonPath('code', 'package_used_up');
        $this->withToken($token)->patchJson("/api/v1/class-sessions/{$session->id}", ['status' => 'attended'])
            ->assertUnprocessable()->assertJsonPath('code', 'package_used_up');

        self::assertSame((int) $course->ID, (int) $session->fresh()->StudentClassID);
        self::assertSame($before, DB::table('schedules')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('class_session_reassignments', 0);
        $this->assertDatabaseMissing('StudentSingIn', ['ClassSessionID' => $session->id]);
    }

    /** The move takes its locks in the reassigner's order: lesson, courses, package. */
    public function test_roll_call_that_moves_a_lesson_locks_like_the_reassigner(): void
    {
        [, $token, , $session] = $this->sharedConflict();
        $order = [];
        $outer = DB::transactionLevel();
        DB::listen(static function ($event) use (&$order, $outer) {
            $sql = strtolower(str_replace(['`', '"'], '', $event->sql));
            if ($event->connection->transactionLevel() > $outer && str_contains($sql, 'for update')
                && preg_match('/ from (classsession|studentclass|course_packages)\b/', $sql, $m)) {
                $order[$m[1]] = true;
            }
        });
        $this->postAttendance($token, $session)->assertCreated();
        self::assertSame(['classsession', 'studentclass', 'course_packages'], array_keys($order));
    }

    private function directorToken(): string
    {
        $director = User::create(['LoginName' => 'dir-6530@example.com', 'Name' => '主任', 'PSW' => 'x', 'type' => 'A',
            'phone' => '0900653000', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    /** Founder 2026-12-23: the lesson follows who teaches it, also when that teacher is set up for both subjects. */
    public function test_a_pool_teacher_qualified_for_both_subjects_writes_one_record_and_debit_under_their_own_course(): void
    {
        [, $token, $to, $session, $target, $course] = $this->sharedConflict();
        DB::table('Subject')->updateOrInsert(['id' => 8303], ['Subject_Name' => 'Chinese', 'School_id' => 1, 'Grade_no' => 1]);
        DB::table('teacher_subject_levels')->insert(['teacher_id' => $to, 'subject_id' => 8303, 'level' => 'elementary']);
        $this->postAttendance($token, $session)->assertCreated();
        $this->postAttendance($token, $session->fresh())->assertStatus(409);
        $this->assertDatabaseHas('StudentSingIn', ['ClassSessionID' => $session->id, 'TeacherID' => $to, 'SubjectID' => 8302, 'StudentClassID' => $target->ID]);
        $this->assertDatabaseHas('LearningRecord', ['ClassSessionID' => $session->id, 'TeacherID' => $to, 'Subject' => '物理']);
        self::assertSame(1, DB::table('session_deduction_ledger')->where('class_session_id', $session->id)->count());
        self::assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $course->PackageID)->sum('delta'));
    }

    public function test_legacy_scope_is_recognized_without_relying_on_other_students_or_campuses(): void
    {
        [, , $to, , $target, $course] = $this->sharedConflict();
        DB::table('teacher_subject_levels')->where('teacher_id', $to)->delete();
        DB::table('teacher_subjects')->insert(['teacher_id' => $to, 'subject_id' => 8302]);
        $conflict = fn () => \App\Services\AttendanceSubjectGuard::incompatible($course, $to);
        self::assertTrue($conflict());
        $target->forceFill(['teaching_campus_id' => 2])->save();
        self::assertFalse($conflict());
        $target->forceFill(['teaching_campus_id' => null, 'StudentID' => (int) $course->StudentID + 1])->save();
        self::assertFalse($conflict());
        $target->forceFill(['StudentID' => $course->StudentID, 'Stop' => 1])->save();
        self::assertFalse($conflict());
    }

    public function test_a_correctly_scheduled_peer_can_be_marked_once_while_a_conflicting_lesson_is_on_hold(): void
    {
        [, $token, $to, $hold, $peer, $course] = $this->sharedConflict();
        $this->secondPoolCourse($peer);
        $date = Carbon::parse($hold->SessionDate)->subDay()->toDateString();
        $peer->forceFill(['EndDate' => null])->save();
        $valid = ClassSession::create(['StudentClassID' => $peer->ID, 'SessionDate' => $date,
            'StartTime' => '14:00', 'EndTime' => '16:00', 'SubjectID' => 8302, 'Status' => 'scheduled']);
        $this->postAttendance($token, $hold)->assertUnprocessable();
        $this->postAttendance($token, $valid)->assertCreated();
        $this->postAttendance($token, $valid)->assertStatus(409);
        $this->assertDatabaseMissing('LearningRecord', ['ClassSessionID' => $hold->id]);
        $this->assertDatabaseHas('LearningRecord', ['ClassSessionID' => $valid->id, 'TeacherID' => $to, 'Subject' => '物理']);
        self::assertSame(1, DB::table('session_deduction_ledger')->where('class_session_id', $valid->id)->count());
        self::assertSame(-1, (int) DB::table('package_session_ledger')->where('package_id', $course->PackageID)->sum('delta'));
    }

    public function test_every_ended_unmarked_status_checks_the_subject_before_backfill(): void
    {
        [, $token, , $session, $target, $course] = $this->sharedConflict();
        $this->secondPoolCourse($target);
        foreach (ClassSession::ENDED_UNMARKED_STATUSES as $state) {
            DB::table('ClassSession')->where('id', $session->id)->update(['Status' => $state]);
            $this->postAttendance($token, $session)->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
            $item = collect($this->callEndedSessions($token)->assertOk()->json('data'))->firstWhere('id', $session->id);
            self::assertSame($state, $item['session_status']);
            self::assertTrue($item['subject_review_required']);
            self::assertSame($state, $session->fresh()->Status);
        }
        foreach (['StudentSingIn', 'LearningRecord'] as $table) {
            $this->assertDatabaseMissing($table, ['ClassSessionID' => $session->id]);
        }
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $session->id]);
        $this->assertDatabaseMissing('package_session_ledger', ['package_id' => $course->PackageID]);
        self::assertSame(10, (int) DB::table('course_packages')->where('id', $course->PackageID)->value('remaining_sessions'));
    }

    public function test_unconfigured_teacher_is_not_a_conflict(): void
    {
        [, $token, $to, $session] = $this->sharedConflict();
        DB::table('teacher_subject_levels')->where('teacher_id', $to)->delete();
        $this->postAttendance($token, $session)->assertCreated();
    }

    private function callEndedSessions(string $token, int $campus = 1): \Illuminate\Testing\TestResponse
    {
        $start = Carbon::now()->subDays(7)->toDateString();
        $end = Carbon::now()->toDateString();
        return $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/attendance/ended-sessions?branch_id={$campus}&start_date={$start}&end_date={$end}&per_page=100");
    }

    private function postAttendance(string $token, ClassSession $session): \Illuminate\Testing\TestResponse
    {
        $studentClass = StudentClass::findOrFail($session->StudentClassID);

        return $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/attendance', [
            'ClassSessionID' => $session->id,
            'StudentID' => (int) $studentClass->StudentID,
            'StudentClassID' => (int) $studentClass->ID,
            'Status' => 'present',
            'mark_mode' => 'arrival',
        ]);
    }

    private function extractIds(\Illuminate\Testing\TestResponse $res): array
    {
        return collect($res->json('data'))
            ->pluck('class_session_id')
            ->map(fn ($i) => (int) $i)
            ->all();
    }
}
