<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClassSessionUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduled_to_attended_succeeds_and_deducts(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('scheduled');

        $this->patchSession($token, $session->id, ['status' => 'attended'])
            ->assertOk()
            ->assertJsonPath('session.status', 'attended');

        $session->refresh();
        $this->assertSame('attended', $session->Status);

        $this->assertTrue(
            SessionDeductionLedger::where('student_class_id', $courseId)
                ->where('class_session_id', $session->id)
                ->where('event_type', 'deduct')
                ->exists()
        );

        $this->assertDatabaseHas('LearningRecord', [
            'ClassSessionID' => $session->id,
            'Status' => 'pending',
            'VoidedAt' => null,
        ]);
    }

    public function test_scheduled_to_leave_does_not_create_learning_record(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('scheduled');

        $this->patchSession($token, $session->id, ['status' => 'leave'])
            ->assertOk();

        $this->assertDatabaseMissing('LearningRecord', [
            'ClassSessionID' => $session->id,
        ]);
    }

    public function test_scheduled_to_leave_succeeds(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('scheduled');

        $this->patchSession($token, $session->id, ['status' => 'leave'])
            ->assertOk()
            ->assertJsonPath('session.status', 'leave');
    }

    public function test_cancelling_session_voids_pending_learning_record(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('scheduled');
        $recordId = DB::table('LearningRecord')->insertGetId([
            'StudentClassID' => $courseId,
            'ClassSessionID' => $session->id,
            'TeacherID' => 1,
            'Content' => '',
            'Subject' => '數學',
            'SessionDate' => $session->SessionDate,
            'StartTime' => $session->StartTime,
            'EndTime' => $session->EndTime,
            'Status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->patchSession($token, $session->id, ['status' => 'cancelled'])
            ->assertOk()
            ->assertJsonPath('session.status', 'cancelled');

        $this->assertNotNull(DB::table('LearningRecord')->where('id', $recordId)->value('VoidedAt'));
        $this->assertSame('課堂已取消', DB::table('LearningRecord')->where('id', $recordId)->value('VoidReason'));
    }

    public function test_repeating_cancelled_status_also_clears_a_stale_learning_record(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('cancelled');
        $recordId = DB::table('LearningRecord')->insertGetId([
            'StudentClassID' => $courseId, 'ClassSessionID' => $session->id, 'TeacherID' => 1,
            'Content' => '', 'Subject' => '數學', 'SessionDate' => $session->SessionDate,
            'StartTime' => $session->StartTime, 'EndTime' => $session->EndTime,
            'Status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->patchSession($token, $session->id, ['status' => 'cancelled'])
            ->assertOk();

        $this->assertNotNull(DB::table('LearningRecord')->where('id', $recordId)->value('VoidedAt'));
    }

    public function test_director_can_restore_the_last_cancelled_session_with_a_reason(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('scheduled');

        $this->patchSession($token, $session->id, ['status' => 'cancelled'])
            ->assertOk();

        $recovery = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/class-sessions/{$session->id}/recovery")
            ->assertOk()
            ->assertJsonPath('available', true);

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/class-sessions/{$session->id}/restore", [
                'expected_audit_id' => $recovery->json('audit_id'),
                'reason' => '主任誤取消',
            ])->assertOk()->assertJsonPath('session.status', 'scheduled');

        $this->assertDatabaseHas('ClassSession', [
            'id' => $session->id,
            'Status' => 'scheduled',
        ]);
        $this->assertDatabaseHas('schedule_audit_logs', [
            'session_id' => $session->id,
            'action_type' => 'update',
        ]);
    }

    public static function partnerBookingOrder(): array { return [[true], [false]]; }

    /** @dataProvider partnerBookingOrder */
    public function test_restore_and_retime_refuse_an_occupied_partner_room_or_teacher(bool $incomingPartner): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('scheduled');
        $course = StudentClass::findOrFail($courseId);
        $location = $incomingPartner ? 3 : 1;
        $room = DB::table('rooms')->insertGetId(['name' => 'Small room', 'capacity' => 2, 'campus_id' => $location, 'is_active' => true]);
        $course->forceFill(['teaching_campus_id' => $incomingPartner ? 3 : null, 'room_id' => $room])->save();
        $this->patchSession($token, $session->id, ['status' => 'cancelled'])->assertOk();
        $path = "/api/v1/class-sessions/{$session->id}";
        $audit = $this->withToken($token)->getJson("$path/recovery")->assertOk()->json('audit_id');
        $other = $course->replicate();
        $other->StudentID = $this->createStudent(3, 'Other student')->id;
        $other->TeacherID = $this->createTeacher($location, 'room-owner@example.test');
        $other->teaching_campus_id = $incomingPartner ? null : 1;
        foreach (['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'] as $day) {
            $other->{$day} = null;
        }
        $other->save();
        $busy = ClassSession::create(['StudentClassID' => $other->ID, 'SessionDate' => $session->SessionDate,
            'StartTime' => $session->StartTime, 'EndTime' => $session->EndTime, 'Status' => 'scheduled']);
        $payload = ['expected_audit_id' => $audit, 'reason' => '恢復原排課'];
        $this->withToken($token)->postJson("$path/restore", $payload)->assertConflict()->assertJsonPath('conflicts.0.type', 'room_capacity');
        $this->assertSame('cancelled', $session->fresh()->Status);
        $busy->update(['StartTime' => '18:00', 'EndTime' => '20:00']);
        $result = $this->withToken($token)->postJson("$path/restore", $payload);
        $this->assertSame(200, $result->status(), $result->getContent());
        $other->update(['TeacherID' => $course->TeacherID]);
        // A different lesson of this course was on leave that morning. The evening teacher is still occupied.
        DB::table('schedules')->insert([
            'student_id' => $other->StudentID, 'student_course_id' => $other->ID,
            'teacher_id' => $course->TeacherID, 'branch_id' => $location,
            'schedule_date' => substr((string) $session->SessionDate, 0, 10), 'day_of_week' => 1, 'subject' => 'synthetic',
            'start_time' => '10:00', 'end_time' => '12:00', 'duration_hours' => 2, 'class_type' => 'one_on_one',
            'status' => 'leave', 'type' => 'normal', 'deduction' => 0,
        ]);
        $date = Carbon::parse($session->SessionDate);
        $conflicts = app(\App\Services\ScheduleGuardService::class)->validateRecurringCourse([
            'teacher_id' => $course->TeacherID, 'branch_id' => $location, 'class_type' => 'one_on_one',
            'start_date' => $date->toDateString(), 'end_date' => $date->toDateString(),
            'partner_capacity_only' => !$incomingPartner, 'exclude_student_id' => $course->StudentID,
            'slots' => [['day_of_week' => $date->dayOfWeekIso, 'start_time' => '18:00', 'end_time' => '20:00']],
        ]);
        $this->assertSame('teacher_capacity', $conflicts[0]['type'] ?? null);
        $this->patchSession($token, $session->id, ['status' => 'scheduled', 'start_time' => '18:00', 'end_time' => '20:00'])
            ->assertConflict()->assertJsonPath('conflicts.0.type', 'teacher_capacity');
        $this->assertSame('16:00', substr((string) $session->fresh()->StartTime, 0, 5));
    }

    /** Restore is offered to directors only (CalendarSessionEditModal); the course's own teacher cannot call it either. */
    public function test_a_teacher_cannot_restore_a_cancelled_session(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('scheduled');
        $this->patchSession($token, $session->id, ['status' => 'cancelled'])->assertOk();
        $teacherToken = $this->createTeacherToken((int) \App\Models\StudentClass::findOrFail($courseId)->TeacherID);

        $this->withHeaders(['Authorization' => "Bearer {$teacherToken}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/class-sessions/{$session->id}/restore", ['reason' => '老師誤按'])
            ->assertForbidden();
        $this->assertDatabaseHas('ClassSession', ['id' => $session->id, 'Status' => 'cancelled']);
    }

    public function test_attended_to_leave_adjusted_succeeds(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('attended');

        SessionDeductionLedger::create([
            'student_class_id' => $courseId,
            'class_session_id' => $session->id,
            'event_type'       => 'deduct',
            'source'           => 'attendance',
        ]);

        $this->patchSession($token, $session->id, ['status' => 'leave_adjusted', 'reason' => 'test retro'])
            ->assertOk()
            ->assertJsonPath('session.status', 'leave_adjusted');

        $this->assertDatabaseHas('session_deduction_ledger', [
            'student_class_id' => $courseId,
            'class_session_id' => $session->id,
            'event_type'       => 'reverse',
        ]);

        $this->assertSame(0, SessionDeductionLedger::netCount($courseId));
    }

    public function test_attended_to_scheduled_voids_attendance_and_evaluation_as_one_transition(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('attended');

        DB::table('LearningRecord')->insert([
            'StudentClassID' => $courseId,
            'ClassSessionID' => $session->id,
            'TeacherID' => 1,
            'Content' => '',
            'Subject' => '數學',
            'SessionDate' => $session->SessionDate,
            'StartTime' => $session->StartTime,
            'EndTime' => $session->EndTime,
            'Status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        StudentSignIn::create([
            'StudentClassID' => $courseId,
            'StudentID' => (int) DB::table('StudentClass')->where('ID', $courseId)->value('StudentID'),
            'TeacherID' => 1,
            'GradeID' => 1,
            'SubjectID' => 1,
            'Hours' => 2,
            'SignInDT' => now()->subHours(2),
            'SignOutDT' => now(),
            'MDT' => now(),
            'ClassSessionID' => $session->id,
            'Status' => 'present',
            'CampusID' => 1,
            'PersonType' => 'student',
            'SessionDeducted' => 1,
        ]);
        SessionDeductionLedger::create([
            'student_class_id' => $courseId,
            'class_session_id' => $session->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
        ]);

        $this->patchSession($token, $session->id, [
            'status' => 'scheduled',
            'reason' => '主任確認該堂未上課',
        ])->assertOk()->assertJsonPath('session.status', 'scheduled');

        $this->assertDatabaseHas('ClassSession', ['id' => $session->id, 'Status' => 'scheduled']);
        $this->assertDatabaseHas('LearningRecord', [
            'ClassSessionID' => $session->id,
            'VoidReason' => '主任確認該堂未上課',
        ]);
        $this->assertDatabaseHas('StudentSingIn', [
            'ClassSessionID' => $session->id,
            'VoidReason' => '主任確認該堂未上課',
        ]);
        $this->assertDatabaseHas('session_deduction_ledger', [
            'student_class_id' => $courseId,
            'class_session_id' => $session->id,
            'event_type' => 'reverse',
            'source' => 'status_adjust',
        ]);
        $this->assertSame(0, SessionDeductionLedger::netCount($courseId));
    }

    public function test_manual_attendance_cannot_revive_a_leave_session(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('scheduled');
        $studentId = (int) DB::table('StudentClass')->where('ID', $courseId)->value('StudentID');

        $this->patchSession($token, $session->id, ['status' => 'leave'])->assertOk();

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/attendance', [
            'StudentID' => $studentId,
            'StudentClassID' => $courseId,
            'ClassSessionID' => $session->id,
            'Status' => 'present',
            'mark_mode' => 'arrival',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('StudentSingIn', [
            'StudentID' => $studentId,
            'ClassSessionID' => $session->id,
        ]);
    }

    public function test_invalid_transition_returns_422(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('scheduled');

        $this->patchSession($token, $session->id, ['status' => 'leave_adjusted'])
            ->assertStatus(422);
    }

    public function test_leave_adjusted_requires_director(): void
    {
        $dirToken = $this->createDirectorToken([1], 'dir-perm-cs@example.com');
        $teacherId = $this->createTeacher(1, 'teacher-perm-cs@example.com');
        $teacherToken = $this->createTeacherToken($teacherId);
        $student = $this->createStudent(1, '權限CS學生');

        $courseId = $this->createCourseWithSessions($dirToken, $student->id, $teacherId);
        $session = ClassSession::where('StudentClassID', $courseId)->first();
        $session->Status = 'attended';
        $session->save();

        $this->patchSession($teacherToken, $session->id, ['status' => 'leave_adjusted'])
            ->assertForbidden();
    }

    public function test_teacher_can_only_mark_attendance(): void
    {
        $dirToken = $this->createDirectorToken([1], 'dir-ta-cs@example.com');
        $teacherId = $this->createTeacher(1, 'teacher-ta-cs@example.com');
        $teacherToken = $this->createTeacherToken($teacherId);
        $student = $this->createStudent(1, '老師限制CS學生');

        $courseId = $this->createCourseWithSessions($dirToken, $student->id, $teacherId);
        $session = ClassSession::where('StudentClassID', $courseId)->first();

        // Teacher can mark attended
        $this->patchSession($teacherToken, $session->id, ['status' => 'attended'])
            ->assertOk();

        // Teacher cannot cancel
        $this->patchSession($teacherToken, $session->id, ['status' => 'cancelled'])
            ->assertForbidden();
    }

    public function test_a_teacher_marks_only_lessons_they_teach_or_cover(): void
    {
        $dirToken = $this->createDirectorToken([1], 'dir-own-cs@example.com');
        $ownerId = $this->createTeacher(1, 'teacher-own-cs@example.com');
        $otherId = $this->createTeacher(1, 'teacher-other-cs@example.com');
        $student = $this->createStudent(1, '授課限制CS學生');
        $courseId = $this->createCourseWithSessions($dirToken, $student->id, $ownerId);
        $session = ClassSession::where('StudentClassID', $courseId)->first();
        $before = $session->only(['Status', 'StartTime', 'EndTime', 'Note']);

        // Same campus, not the course's teacher: neither attendance nor a same-status time edit goes through.
        $other = $this->createTeacherToken($otherId);
        $this->patchSession($other, $session->id, ['status' => 'attended'])->assertForbidden();
        $this->patchSession($other, $session->id, ['status' => $before['Status'], 'start_time' => '07:00', 'note' => 'x'])->assertForbidden();
        $this->assertSame($before, $session->fresh()->only(['Status', 'StartTime', 'EndTime', 'Note']));

        // Once they cover a lesson of it (a substitute schedule row), they can mark it.
        $assignment = DB::table('schedules')->insertGetId([
            'student_id' => $student->id, 'student_course_id' => $courseId, 'teacher_id' => $ownerId, 'branch_id' => 1,
            'schedule_date' => substr((string) $session->SessionDate, 0, 10), 'day_of_week' => 1, 'subject' => 'synthetic',
            'start_time' => '19:00', 'end_time' => '21:00', 'duration_hours' => 2, 'class_type' => 'one_on_one',
            'status' => 'scheduled', 'type' => 'normal', 'deduction' => 0,
        ]);
        $row = (array) DB::table('schedules')->where('id', $assignment)->first();
        unset($row['id']);
        DB::table('schedules')->insert(array_replace($row, ['teacher_id' => $otherId, 'original_schedule_id' => $assignment]));
        $this->patchSession($other, $session->id, ['status' => 'attended'])->assertOk();
    }

    /** in-app #690: someone retimes/reassigns the lesson while the confirm is open; blank or partial expected fails 422, mismatch fails 409. */
    public function test_a_cancel_is_refused_when_the_lesson_is_not_what_the_confirm_showed(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('scheduled');
        $seen = [
            'session_date' => substr((string) $session->SessionDate, 0, 10),
            'start_time' => substr((string) $session->StartTime, 0, 5),
            'end_time' => substr((string) $session->EndTime, 0, 5),
            'status' => 'scheduled',
            'student_class_id' => (int) $courseId,
        ];
        $before = $session->fresh()->getAttributes();

        foreach ([
            ['start_time' => '06:00'],
            ['end_time' => '23:30'],
            ['start_time' => ''],
            ['end_time' => null],
            ['session_date' => '2000-01-01'],
            ['status' => 'attended'],
            ['student_class_id' => $courseId + 999],
        ] as $stale) {
            $this->patchSession($token, $session->id, ['status' => 'cancelled', 'expected' => $stale + $seen])
                ->assertStatus(409)->assertJsonPath('code', 'lesson_changed_since_confirm');
            $this->assertSame($before, $session->fresh()->getAttributes(), 'a refused cancel changes nothing');
        }

        // Blank, null, or incomplete expected payload must return 422 (never 500).
        foreach ([
            [],
            null,
            ['status' => 'scheduled'],
            ['session_date' => $seen['session_date'], 'status' => 'scheduled', 'student_class_id' => $courseId],
            ['session_date' => $seen['session_date'], 'start_time' => $seen['start_time'], 'end_time' => $seen['end_time'], 'status' => 'scheduled'],
        ] as $invalid) {
            $this->patchSession($token, $session->id, ['status' => 'cancelled', 'expected' => $invalid])
                ->assertStatus(422);
            $this->assertSame($before, $session->fresh()->getAttributes(), 'invalid expected changes nothing');
        }

        $this->patchSession($token, $session->id, ['status' => 'cancelled', 'expected' => $seen])->assertOk();
        $this->assertSame('cancelled', $session->fresh()->Status);
    }

    public function test_idempotent_same_status(): void
    {
        [$token, $courseId, $session] = $this->setupCourseWithSession('attended');

        $this->patchSession($token, $session->id, ['status' => 'attended'])
            ->assertOk();
    }

    // ─── Helpers ──────────────────────────────────────────────────

    private function setupCourseWithSession(string $initialStatus): array
    {
        $token = $this->createDirectorToken([1], 'dir-cs-' . uniqid() . '@example.com');
        $teacherId = $this->createTeacher(1, 'teacher-cs-' . uniqid() . '@example.com');
        $student = $this->createStudent(1, 'CS學生' . uniqid());

        $courseId = $this->createCourseWithSessions($token, $student->id, $teacherId);
        $session = ClassSession::where('StudentClassID', $courseId)->first();
        $session->Status = $initialStatus;
        $session->save();

        return [$token, $courseId, $session];
    }

    private function createCourseWithSessions(string $token, int $studentId, int $teacherId): int
    {
        $firstWednesday = Carbon::now()->next(Carbon::WEDNESDAY);
        $futureDates = [];
        for ($i = 0; $i < 4; $i++) {
            $futureDates[] = $firstWednesday->copy()->addWeeks($i)->toDateString();
        }

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/class-sessions/batch', [
            'branch_id'        => 1,
            'student_id'       => $studentId,
            'teacher_id'       => $teacherId,
            'subject'          => 'Math',
            'class_type'       => 'one_on_one',
            'total_classes'    => 4,
            'confirmed_dates'  => [],
            'future_dates'     => $futureDates,
            'days_of_week'     => [3],
            'duration_minutes' => 120,
            'price_per_session' => 500,
            'payment_type'     => 'session',
            'start_time'       => '16:00',
        ])->assertCreated();

        return (int) DB::table('StudentClass')
            ->where('StudentID', $studentId)
            ->where('TeacherID', $teacherId)
            ->max('ID');
    }

    private function patchSession(string $token, int $sessionId, array $data)
    {
        return $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->patchJson("/api/v1/class-sessions/{$sessionId}", $data);
    }

    private function createDirectorToken(array $campusIds, string $loginName): string
    {
        $user = User::create([
            'LoginName' => $loginName,
            'Name' => '主任測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0912345678',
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

    private function createTeacher(int $campusId, string $loginName): int
    {
        $teacher = User::create([
            'LoginName' => $loginName,
            'Name' => '老師測試',
            'PSW' => 'secret',
            'type' => 'T',
            'phone' => '0922000000',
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

    private function createTeacherToken(int $teacherId): string
    {
        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $teacherId,
            'token' => $token,
            'expires_at' => now()->addDay(),
        ]);
        return $token;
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
}
