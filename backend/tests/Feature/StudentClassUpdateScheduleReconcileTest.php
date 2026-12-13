<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudentClassUpdateScheduleReconcileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // in-app #489: a course's new teacher must be a teacher of the caller's campus; these fixtures switch to 91/92/100/200.
        \Illuminate\Support\Facades\DB::table('UserCampus')->insert([['UserID' => 91, 'CampusID' => 1], ['UserID' => 92, 'CampusID' => 1], ['UserID' => 100, 'CampusID' => 1], ['UserID' => 200, 'CampusID' => 1]]);
        \Illuminate\Support\Facades\DB::table('Subject')->where('Subject_Name', 'Math')->where('id', '<>', 1)->update(['Subject_Name' => 'Math (legacy)']); \Illuminate\Support\Facades\DB::table('Subject')->updateOrInsert(['id' => 1], ['School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => 'Math']); // fixtures use SubjectID 1 + subject=Math (ids are not reset between tests)
        // seedCourseWithHistory() 把「未來」sessions 放在 2026-04-19 起，
        // 若執行日期已經跨過 4/19，那筆 session 會被 sync 視為過去而不更新，
        // 導致 scheduled 集合裡仍出現舊時間。統一凍結到 4/12。
        Carbon::setTestNow(Carbon::parse('2026-04-12 08:00:00', 'Asia/Taipei'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * #253 regression: changing a course's teacher must validate its existing
     * future occurrences before StudentClass is mutated.
     */
    public function test_update_teacher_rejects_future_teacher_capacity_conflict(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();

        $occupiedStudent = Student::create([
            'name' => '更新容量既有學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $occupiedCourse = StudentClass::create([
            'StudentID' => $occupiedStudent->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 100,
            'ClassType' => 'one_on_one',
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 4,
            'UsedSessions' => 4,
            'week' => 7,
            'time' => '15:00:00',
        ]);
        ClassSession::create([
            'StudentClassID' => $occupiedCourse->ID,
            'SessionDate' => '2026-04-19',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'teacher_id' => 100,
        ]);

        $res->assertStatus(409)
            ->assertJsonPath('code', 'teacher_schedule_conflict')
            ->assertJsonPath('conflicts.0.type', 'teacher_capacity');
        $course->refresh();
        $this->assertSame(99, (int) $course->TeacherID);
    }

    /**
     * in-app #401/#402 (H1): after a student already moved to another teacher,
     * a leftover schedules.teacher_id on the old teacher must not fill one_on_two
     * capacity and block a legitimate reassignment into that slot.
     */
    public function test_update_teacher_ignores_stale_schedule_teacher_id_after_contract_move(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();
        // Under edit: count-mode one_on_two joining teacher 100's slot.
        $course->update([
            'ClassType' => 'one_on_two',
            'by1' => 2,
        ]);

        // Real occupant still on teacher 100 (1 of 2 seats).
        $liveStudent = Student::create([
            'name' => '佔位真實學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $liveCourse = StudentClass::create([
            'StudentID' => $liveStudent->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 100,
            'ClassType' => 'one_on_two',
            'by1' => 2,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 4,
            'UsedSessions' => 4,
            'week' => 7,
            'time' => '15:00:00',
        ]);
        ClassSession::create([
            'StudentClassID' => $liveCourse->ID,
            'SessionDate' => '2026-04-19',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
        ]);

        // Already switched away (TeacherID=200) but left a stale schedules row on 100.
        $movedStudent = Student::create([
            'name' => '已換老師殘留佔位',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $movedCourse = StudentClass::create([
            'StudentID' => $movedStudent->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 200,
            'ClassType' => 'one_on_two',
            'by1' => 2,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 7,
            'UsedSessions' => 1,
            'week' => 7,
            'time' => '15:00:00',
        ]);
        Schedule::create([
            'student_id' => $movedStudent->id,
            'teacher_id' => 100,
            'day_of_week' => 7,
            'start_time' => '15:00',
            'end_time' => '17:00',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $movedCourse->ID,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'teacher_id' => 100,
            'class_type' => 'one_on_two',
        ]);

        $res->assertOk();
        $course->refresh();
        $this->assertSame(100, (int) $course->TeacherID);
    }

    /**
     * #4245 review: a live substitute row (scheduled + original_schedule_id) must still
     * occupy the substitute teacher even though StudentClass.TeacherID is the contract
     * teacher. Blanket contract-TeacherID mismatch skip must not clear that seat.
     */
    public function test_update_teacher_rejects_when_slot_held_by_substitute_schedule_row(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();
        // #4835: an owner counts only when bound to a campus, as real teachers are.
        \Illuminate\Support\Facades\DB::table('UserCampus')->insert(['UserID' => 100, 'CampusID' => 1]);

        $contractStudent = Student::create([
            'name' => '合約老師學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $contractCourse = StudentClass::create([
            'StudentID' => $contractStudent->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 200, // contract teacher ≠ substitute teacher 100
            'ClassType' => 'one_on_one',
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 4,
            'UsedSessions' => 4,
            'week' => 7,
            'time' => '15:00:00',
        ]);
        // Anchor (original) + live substitute row per SubstituteScheduleService semantics.
        $anchor = Schedule::create([
            'student_id' => $contractStudent->id,
            'teacher_id' => 200,
            'day_of_week' => 7,
            'start_time' => '15:00',
            'end_time' => '17:00',
            'status' => 'rescheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $contractCourse->ID,
        ]);
        Schedule::create([
            'student_id' => $contractStudent->id,
            'teacher_id' => 100, // 代課
            'day_of_week' => 7,
            'start_time' => '15:00',
            'end_time' => '17:00',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $contractCourse->ID,
            'original_schedule_id' => $anchor->id,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'teacher_id' => 100,
        ]);

        $res->assertStatus(409)
            ->assertJsonPath('code', 'teacher_schedule_conflict')
            ->assertJsonPath('conflicts.0.type', 'teacher_capacity');
        $course->refresh();
        $this->assertSame(99, (int) $course->TeacherID);
    }

    /**
     * #4245 review: explicit extra/makeup rows keep their own teacher even when
     * original_schedule_id is empty and StudentClass.TeacherID differs. Flag off/on
     * must not matter for own-teacher extras — makeupOccurrencesTaughtBy excludes
     * rows already named for the queried teacher and cannot rescue a false skip.
     */
    #[DataProvider('explicitExtraOwnTeacherFlagProvider')]
    public function test_update_teacher_rejects_explicit_extra_own_teacher_regardless_of_v2_flag(bool $flagOn): void
    {
        config([
            'feature_flags.values' => [
                'FEATURE_SCHEDULE_OCCURRENCE_V2' => false,
                'FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_1' => $flagOn,
            ],
        ]);
        [$token, $student, $course] = $this->seedCourseWithHistory();

        // In-app #468: an owner counts only when bound to a campus, as real teachers are.
        foreach ([100] as $teacher) \Illuminate\Support\Facades\DB::table('UserCampus')->insert(['UserID' => $teacher, 'CampusID' => 1]);
        $extraStudent = Student::create([
            'name' => '補課自帶老師',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $extraCourse = StudentClass::create([
            'StudentID' => $extraStudent->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 200,
            'ClassType' => 'one_on_one',
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 4,
            'UsedSessions' => 4,
            'week' => 7,
            'time' => '15:00:00',
        ]);
        Schedule::create([
            'student_id' => $extraStudent->id,
            'teacher_id' => 100,
            'day_of_week' => 7,
            'start_time' => '15:00',
            'end_time' => '17:00',
            'status' => 'scheduled',
            'type' => 'extra',
            'deduction' => 1,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $extraCourse->ID,
            // intentionally null original_schedule_id — extra keeps own teacher
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'teacher_id' => 100,
        ]);

        $res->assertStatus(409)
            ->assertJsonPath('code', 'teacher_schedule_conflict')
            ->assertJsonPath('conflicts.0.type', 'teacher_capacity');
        $course->refresh();
        $this->assertSame(99, (int) $course->TeacherID);
    }

    public static function explicitExtraOwnTeacherFlagProvider(): array
    {
        return [
            'v2 flag off' => [false],
            'v2 flag on' => [true],
        ];
    }

    /**
     * #4245 review: teacher+time/day edits use StudentClassController →
     * collectConcreteRecurringOverlaps. Shared provenance must skip stale normal
     * leftovers there too, while still counting substitute destinations.
     */
    public function test_update_teacher_and_time_ignores_stale_normal_but_keeps_substitute(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();
        // #4835: an owner counts only when bound to a campus, as real teachers are.
        \Illuminate\Support\Facades\DB::table('UserCampus')->insert(['UserID' => 100, 'CampusID' => 1]);
        $course->update([
            'ClassType' => 'one_on_two',
            'by1' => 2,
        ]);

        $liveStudent = Student::create([
            'name' => '合併路徑真實佔位',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $liveCourse = StudentClass::create([
            'StudentID' => $liveStudent->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 100,
            'ClassType' => 'one_on_two',
            'by1' => 2,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 4,
            'UsedSessions' => 4,
            'week' => 7,
            'time' => '13:00:00',
        ]);
        ClassSession::create([
            'StudentClassID' => $liveCourse->ID,
            'SessionDate' => '2026-04-19',
            'StartTime' => '13:00:00',
            'EndTime' => '15:00:00',
            'Status' => 'scheduled',
        ]);

        // Stale normal leftover on teacher 100 after contract moved to 200 — must not fill seat 2.
        $movedStudent = Student::create([
            'name' => '合併路徑殘留',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $movedCourse = StudentClass::create([
            'StudentID' => $movedStudent->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 200,
            'ClassType' => 'one_on_two',
            'by1' => 2,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 7,
            'UsedSessions' => 1,
            'week' => 7,
            'time' => '13:00:00',
        ]);
        Schedule::create([
            'student_id' => $movedStudent->id,
            'teacher_id' => 100,
            'day_of_week' => 7,
            'start_time' => '13:00',
            'end_time' => '15:00',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $movedCourse->ID,
        ]);

        $ok = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'teacher_id' => 100,
            'class_type' => 'one_on_two',
            'duration_hours' => 2,
            'days_of_week' => [7],
            'start_time' => '13:00',
            'day_time_slots' => [['day' => 7, 'start_time' => '13:00', 'duration_minutes' => 120]],
            'payment_type' => 'session',
        ]);
        $ok->assertOk();
        // API mutated DB; sync local model so the reset below is actually dirty (#4245 fixture).
        $course->refresh();
        $this->assertSame(100, (int) $course->TeacherID);
        $this->assertStringStartsWith('13:00', (string) $course->time);

        // Reset for the substitute conflict path. Without refresh(), Eloquent still held
        // TeacherID=99/time=15 and skipped writing those columns.
        $course->update([
            'TeacherID' => 99,
            'time' => '15:00:00',
            'week' => 7,
            'ClassType' => 'one_on_one',
            'by1' => 1,
        ]);
        $course->refresh();
        $this->assertSame(99, (int) $course->TeacherID, 'reset must land in DB before second PUT');
        $this->assertSame('15:00:00', (string) $course->time);

        $contractStudent = Student::create([
            'name' => '合併路徑代課合約',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $contractCourse = StudentClass::create([
            'StudentID' => $contractStudent->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 200,
            'ClassType' => 'one_on_one',
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 4,
            'UsedSessions' => 4,
            'week' => 7,
            'time' => '16:00:00',
        ]);
        $anchor = Schedule::create([
            'student_id' => $contractStudent->id,
            'teacher_id' => 200,
            'day_of_week' => 7,
            'start_time' => '16:00',
            'end_time' => '18:00',
            'status' => 'rescheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $contractCourse->ID,
        ]);
        Schedule::create([
            'student_id' => $contractStudent->id,
            'teacher_id' => 100,
            'day_of_week' => 7,
            'start_time' => '16:00',
            'end_time' => '18:00',
            'status' => 'scheduled',
            'type' => 'normal',
            'deduction' => 1,
            'branch_id' => 1,
            'schedule_date' => '2026-04-19',
            'student_course_id' => $contractCourse->ID,
            'original_schedule_id' => $anchor->id,
        ]);

        $blocked = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'teacher_id' => 100,
            'class_type' => 'one_on_one',
            'duration_hours' => 2,
            'days_of_week' => [7],
            'start_time' => '16:00',
            'day_time_slots' => [['day' => 7, 'start_time' => '16:00', 'duration_minutes' => 120]],
            'payment_type' => 'session',
        ]);
        $blocked->assertStatus(409)
            ->assertJsonPath('code', 'teacher_schedule_conflict')
            ->assertJsonPath('conflicts.0.type', 'teacher_capacity');
        $course->refresh();
        $this->assertSame(99, (int) $course->TeacherID, 'rejected teacher+time edit must not mutate contract teacher');
    }

    /**
     * When immutable history exists and future sessions ARE scheduled,
     * syncFutureScheduledSessionTimes should update them, and reconcile
     * should run normally (times match the new value).
     */
    public function test_update_time_slot_syncs_future_scheduled_sessions(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'duration_hours' => 2,
            'days_of_week' => [7],
            'start_time' => '13:00',
            'day_time_slots' => [['day' => 7, 'start_time' => '13:00']],
            'sessions_purchased' => 8,
            'remaining_sessions' => 4,
            'payment_type' => 'session',
        ]);

        $res->assertOk();
        $sync = $res->json('session_sync');
        $this->assertSame('history_exists', $sync['reason'] ?? '');
        $this->assertGreaterThan(0, (int) ($sync['updated_future_sessions'] ?? 0));
        $this->assertArrayNotHasKey('reconcile_skipped', $sync);

        $course->refresh();
        $this->assertSame('13:00:00', (string) $course->time);

        $futureSessions = ClassSession::where('StudentClassID', $course->ID)
            ->where('Status', 'scheduled')
            ->get();
        foreach ($futureSessions as $session) {
            $this->assertStringStartsWith('13:00', (string) $session->StartTime);
        }
    }

    public function test_fixed_time_edit_with_start_date_mismatch_syncs_future_and_adopts_matching_exception(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();

        // The first actual lesson is later than StartDate. A prior one-off
        // adjustment already has the requested new time, but the series does not.
        $exception = ClassSession::where('StudentClassID', $course->ID)
            ->whereDate('SessionDate', '2026-04-19')
            ->firstOrFail();
        $exception->update([
            'StartTime' => '13:00:00',
            'EndTime' => '15:00:00',
            'IsContractException' => true,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'duration_hours' => 2,
            'days_of_week' => [7],
            'start_time' => '13:00',
            'day_time_slots' => [['day' => 7, 'start_time' => '13:00', 'duration_minutes' => 120]],
            'payment_type' => 'session',
            'first_class_date' => '2026-03-01',
            'force_rebuild_if_mismatch' => true,
        ]);

        $res->assertOk();
        $this->assertGreaterThan(0, (int) $res->json('session_sync.updated_future_sessions'));
        $this->assertSame('13:00:00', (string) $course->fresh()->time);
        $this->assertFalse((bool) $exception->fresh()->IsContractException);
        $this->assertSame('15:00:00', (string) ClassSession::where('StudentClassID', $course->ID)
            ->whereDate('SessionDate', '2026-03-08')->value('StartTime'));
        foreach (ClassSession::where('StudentClassID', $course->ID)
            ->where('Status', 'scheduled')->get() as $session) {
            $this->assertSame('13:00:00', (string) $session->StartTime);
            $this->assertSame('15:00:00', (string) $session->EndTime);
        }
    }

    public function test_fixed_time_edit_reports_partially_locked_future_occurrences(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();
        $locked = ClassSession::where('StudentClassID', $course->ID)
            ->whereDate('SessionDate', '2026-04-19')->firstOrFail();
        StudentSignIn::create([
            'StudentClassID' => $course->ID,
            'StudentID' => $student->id,
            'TeacherID' => 99,
            'GradeID' => 1,
            'SubjectID' => 1,
            'CampusID' => 1,
            'SignInDT' => '2026-04-19 15:00:00',
            'MDT' => now(),
            'ClassSessionID' => $locked->id,
            'Status' => 'present',
            'SessionDeducted' => 0,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'duration_hours' => 2,
            'days_of_week' => [7],
            'start_time' => '13:00',
            'day_time_slots' => [['day' => 7, 'start_time' => '13:00', 'duration_minutes' => 120]],
            'payment_type' => 'session',
            'first_class_date' => '2026-03-01',
            'force_rebuild_if_mismatch' => true,
        ]);

        $res->assertOk();
        $this->assertGreaterThan(0, (int) $res->json('session_sync.updated_future_sessions'));
        $this->assertSame(1, (int) $res->json('session_sync.unaligned_future_sessions'));
        $this->assertNotEmpty($res->json('session_sync.warning'));
        $this->assertSame('15:00:00', (string) $locked->fresh()->StartTime);
    }

    /**
     * When immutable history exists and ALL future sessions are locked
     * (non-scheduled status), syncFuture updates 0 rows. The fix must
     * NOT let reconcile overwrite the user's new time with the old
     * ClassSession times.
     */
    public function test_update_time_slot_skips_reconcile_when_no_future_sessions_updated(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory(allFutureCompleted: true);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'duration_hours' => 2,
            'days_of_week' => [7],
            'start_time' => '13:00',
            'day_time_slots' => [['day' => 7, 'start_time' => '13:00']],
            'payment_type' => 'session',
        ]);

        $res->assertOk();
        $sync = $res->json('session_sync');
        $this->assertSame('history_exists', $sync['reason'] ?? '');
        $this->assertSame(0, (int) ($sync['updated_future_sessions'] ?? -1));
        $this->assertTrue($sync['reconcile_skipped'] ?? false);
        $this->assertNotEmpty($sync['warning'] ?? '');

        $course->refresh();
        $this->assertSame('13:00:00', (string) $course->time,
            'StudentClass.time must keep the user-submitted value, not be overwritten by old ClassSession times');
    }

    /**
     * Real-world scenario: frontend always sends first_class_date, which puts
     * StartDate into $mapped.  When start date is unchanged but time changed,
     * syncFutureScheduledSessionTimes must still run.
     */
    public function test_update_time_with_first_class_date_syncs_future_sessions(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'duration_hours' => 2,
            'days_of_week' => [7],
            'start_time' => '17:00',
            'day_time_slots' => [['day' => 7, 'start_time' => '17:00']],
            'sessions_purchased' => 8,
            'remaining_sessions' => 4,
            'payment_type' => 'session',
            'first_class_date' => '2026-03-01',
        ]);

        $res->assertOk();
        $sync = $res->json('session_sync');
        $this->assertSame('history_exists', $sync['reason'] ?? '');
        $this->assertGreaterThan(0, (int) ($sync['updated_future_sessions'] ?? 0),
            'Future scheduled sessions must be updated even when first_class_date is present but unchanged');
        $this->assertArrayNotHasKey('reconcile_skipped', $sync);

        $course->refresh();
        $this->assertSame('17:00:00', (string) $course->time,
            'StudentClass.time must reflect the new 17:00 value, not be overwritten by old 15:00');

        $futureSessions = ClassSession::where('StudentClassID', $course->ID)
            ->where('Status', 'scheduled')
            ->get();
        foreach ($futureSessions as $session) {
            $this->assertStringStartsWith('17:00', (string) $session->StartTime);
            $this->assertStringStartsWith('19:00', (string) $session->EndTime);
        }
    }

    /**
     * In-app #324 / GitHub #3074: editing one subject in a shared package must
     * not require historical pre-scheduling.  A legacy edit payload may omit
     * first_class_date; that must not make the update rebuild past sessions or
     * delete an existing future exception belonging to the same subject.
     */
    public function test_shared_package_slot_edit_without_first_class_date_keeps_past_and_future_boundaries(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = Student::create([
            'name' => '共用方案改時段測試',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $package = CoursePackage::create([
            'student_id' => $student->id,
            'campus_id' => 1,
            'name' => '多科共用方案 #324',
            'billing_mode' => 'count',
            'total_sessions' => 8,
            'remaining_sessions' => 8,
            'used_sessions' => 0,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => false,
            'stop' => false,
            'enabled' => true,
        ]);

        $course = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 16,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 8,
            'UsedSessions' => 0,
            'ClassType' => 'one_on_one',
            'week' => 7,
            'time' => '15:00:00',
            'PackageID' => $package->id,
            'PackageTotalSessions' => 8,
            'PackageName' => $package->name,
        ]);
        $sibling = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 2,
            'TeacherID' => 98,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 16,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 8,
            'UsedSessions' => 0,
            'ClassType' => 'one_on_one',
            'week' => 1,
            'time' => '15:00:00',
            'PackageID' => $package->id,
            'PackageTotalSessions' => 8,
            'PackageName' => $package->name,
        ]);

        $futureRegular = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-04-19',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
            'IsContractException' => 0,
        ]);
        $futureException = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-04-26',
            'StartTime' => '16:00:00',
            'EndTime' => '18:00:00',
            'Status' => 'scheduled',
            'IsContractException' => 1,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'duration_hours' => 2,
            'days_of_week' => [7],
            'start_time' => '13:00',
            'day_time_slots' => [['day' => 7, 'start_time' => '13:00']],
            'sessions_purchased' => 8,
            'payment_type' => 'session',
            // Deliberately omitted: first_class_date.
        ]);

        $res->assertOk();

        $this->assertSame(0, ClassSession::where('StudentClassID', $course->ID)
            ->whereDate('SessionDate', '<', '2026-04-12')
            ->count(), 'Editing the slot must not materialize sessions before today');
        $this->assertDatabaseHas('ClassSession', ['id' => $futureRegular->id]);
        $this->assertDatabaseHas('ClassSession', [
            'id' => $futureException->id,
            'IsContractException' => 1,
        ]);
        $this->assertSame('13:00:00', (string) $futureRegular->fresh()->StartTime);
        $this->assertSame('2026-04-26', (string) $futureException->fresh()->SessionDate);
        $this->assertSame(2, ClassSession::where('StudentClassID', $course->ID)->count(),
            'The edit must update existing future rows without duplicating or rebuilding them');
        $this->assertSame('13:00:00', (string) $course->fresh()->time);
        $this->assertSame('15:00:00', (string) $sibling->fresh()->time,
            'Editing one shared-package subject must not mutate its sibling');
        $this->assertSame(8, (int) $package->fresh()->remaining_sessions);
        $this->assertSame(0, (int) $package->fresh()->used_sessions);
    }

    /**
     * When all sessions are in the past (no future scheduled), reconcile must NOT
     * rebuild week/time from attended/completed history — otherwise a one-off
     * Tuesday substitute pollutes the contract after the user removes Tuesday.
     */
    public function test_update_removed_weekday_not_restored_from_history_when_no_future_scheduled(): void
    {
        Carbon::setTestNow('2026-04-12 12:00:00');
        try {
            $token = $this->createDirectorToken([1]);

            $student = Student::create([
                'name'       => '移除週二測試',
                'CampusID'   => 1,
                'ClassID'    => 1,
                'enable'     => 1,
                'MDT'        => now(),
                'Notify_Token' => '',
            ]);

            $course = StudentClass::create([
                'StudentID'   => $student->id,
                'GradeID'     => 1,
                'SubjectID'   => 1,
                'TeacherID'   => 99,
                'by1'         => 1,
                'Period'      => 4,
                'StartDate'   => '2026-03-01',
                'TotalHours'  => 20,
                'Charge'      => 0,
                'Paid'        => 0,
                'Rate'        => 500,
                'MDate'       => now(),
                'Stop'        => 0,
                'ScheduleMode' => 'count',
                'SessionCount' => 8,
                'SessionDuration' => 180,
                'RemainingSessions' => 0,
                'UsedSessions'      => 8,
                'ClassType'     => 'one_on_one',
                'week'          => 1,
                'time'          => '16:30:00',
                'week1'         => 2,
                'time1'         => '16:30:00',
                'duration1'     => 120,
                'week2'         => 4,
                'time2'         => '16:30:00',
            ]);

            $tueSession = ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate'    => '2026-04-07',
                'StartTime'      => '16:30:00',
                'EndTime'        => '18:30:00',
                'Status'         => 'attended',
            ]);
            StudentSignIn::create([
                'StudentClassID' => $course->ID,
                'StudentID'      => $student->id,
                'TeacherID'      => 99,
                'GradeID'        => 1,
                'SubjectID'      => 1,
                'CampusID'       => 1,
                'SignInDT'       => '2026-04-07 16:30:00',
                'MDT'            => now(),
                'ClassSessionID' => $tueSession->id,
                'Status'         => 'present',
                'SessionDeducted' => 1,
            ]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept'        => 'application/json',
            ])->putJson("/api/v1/student-classes/{$course->ID}", [
                'subject'            => 'Math',
                'class_type'         => 'one_on_one',
                'duration_hours'     => 3,
                'sessions_purchased' => 8,
                'remaining_sessions' => 0,
                'payment_type'       => 'session',
                'days_of_week'       => [1, 4],
                'start_time'         => '16:30',
                'day_time_slots'     => [
                    ['day' => 1, 'start_time' => '16:30', 'duration_minutes' => 180],
                    ['day' => 4, 'start_time' => '16:30', 'duration_minutes' => 180],
                ],
                'first_class_date'   => '2026-03-01',
            ]);

            $res->assertOk();

            $course->refresh();
            $this->assertSame(1, (int) $course->week);
            $this->assertSame(4, (int) $course->week1, 'Second contract slot must be Thursday, not Tuesday from history');
            $this->assertNull($course->week2);
            $this->assertNull($course->time2);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * When no schedule fields change (e.g. only Memo), reconcile should
     * still run normally regardless of history.
     */
    public function test_non_schedule_update_still_reconciles(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'Memo' => 'test memo only',
        ]);

        $res->assertOk();
        $sync = $res->json('session_sync');
        $this->assertArrayNotHasKey('reconcile_skipped', $sync);

        $course->refresh();
        $this->assertSame('15:00:00', (string) $course->time,
            'When no schedule fields change, reconcile should keep times from ClassSession');
    }

    /**
     * The edit form round-trips the existing purchase count. That metadata
     * must not be treated as a count change and extend the future plan when a
     * director only saves a memo (#231).
     */
    public function test_memo_round_trip_with_same_session_count_does_not_extend_future_plan(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();
        $before = ClassSession::where('StudentClassID', $course->ID)->count();

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'duration_hours' => 2,
            'sessions_purchased' => 8,
            'remaining_sessions' => 4,
            'payment_type' => 'session',
            'scheduling_policy' => 'auto_recurrence',
            'Memo' => '只改備註',
        ]);

        $res->assertOk();
        $this->assertSame($before, ClassSession::where('StudentClassID', $course->ID)->count());
        $this->assertSame('只改備註', (string) $course->fresh()->Memo);
    }

    /**
     * Memo-only update on a course with no future scheduled sessions must not
     * let reconcile rebuild week/time from past attended rows on other weekdays.
     */
    public function test_memo_only_update_keeps_contract_when_no_future_scheduled(): void
    {
        Carbon::setTestNow('2026-04-12 12:00:00');
        try {
            $token = $this->createDirectorToken([1]);

            $student = Student::create([
                'name'         => '備註不汙染契約',
                'CampusID'     => 1,
                'ClassID'      => 1,
                'enable'       => 1,
                'MDT'          => now(),
                'Notify_Token' => '',
            ]);

            $course = StudentClass::create([
                'StudentID'        => $student->id,
                'GradeID'          => 1,
                'SubjectID'        => 1,
                'TeacherID'        => 99,
                'by1'              => 1,
                'Period'           => 4,
                'StartDate'        => '2026-03-01',
                'TotalHours'       => 20,
                'Charge'           => 0,
                'Paid'             => 0,
                'Rate'             => 500,
                'MDate'            => now(),
                'Stop'             => 0,
                'ScheduleMode'     => 'count',
                'SessionCount'     => 8,
                'SessionDuration'  => 180,
                'RemainingSessions' => 0,
                'UsedSessions'     => 8,
                'ClassType'        => 'one_on_one',
                'week'             => 1,
                'time'             => '16:30:00',
                'week1'            => 4,
                'time1'            => '16:30:00',
            ]);

            $tue = ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate'    => '2026-04-07',
                'StartTime'      => '16:30:00',
                'EndTime'        => '18:30:00',
                'Status'         => 'attended',
            ]);
            StudentSignIn::create([
                'StudentClassID' => $course->ID,
                'StudentID'      => $student->id,
                'TeacherID'      => 99,
                'GradeID'        => 1,
                'SubjectID'      => 1,
                'CampusID'       => 1,
                'SignInDT'       => '2026-04-07 16:30:00',
                'MDT'            => now(),
                'ClassSessionID' => $tue->id,
                'Status'         => 'present',
                'SessionDeducted' => 1,
            ]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept'        => 'application/json',
            ])->putJson("/api/v1/student-classes/{$course->ID}", [
                'Memo' => '僅改備註',
            ]);

            $res->assertOk();

            $course->refresh();
            $this->assertSame(1, (int) $course->week);
            $this->assertSame(4, (int) $course->week1, 'Contract must stay Mon+Thu; past Tuesday substitute must not overwrite via reconcile');
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * 契約從「週六」改為「週日」時，未來預排若仍留在週六，必須整串改到週日（不可只改主檔文字）。
     */
    public function test_update_weekday_remaps_future_sessions_from_saturday_to_sunday(): void
    {
        Carbon::setTestNow('2026-04-12 12:00:00');
        try {
            $token = $this->createDirectorToken([1]);

            $student = Student::create([
                'name' => '改星期測試',
                'CampusID' => 1,
                'ClassID' => 1,
                'enable' => 1,
                'MDT' => now(),
                'Notify_Token' => '',
            ]);

            $course = StudentClass::create([
                'StudentID' => $student->id,
                'GradeID' => 1,
                'SubjectID' => 1,
                'TeacherID' => 99,
                'by1' => 1,
                'Period' => 4,
                'StartDate' => '2026-03-01',
                'TotalHours' => 20,
                'Charge' => 0,
                'Paid' => 0,
                'Rate' => 500,
                'MDate' => now(),
                'Stop' => 0,
                'ScheduleMode' => 'count',
                'SessionCount' => 8,
                'SessionDuration' => 120,
                'RemainingSessions' => 4,
                'UsedSessions' => 4,
                'ClassType' => 'one_on_one',
                'week' => 6,
                'time' => '13:00:00',
            ]);

            $pastSession = ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => '2026-03-14',
                'StartTime' => '13:00:00',
                'EndTime' => '15:00:00',
                'Status' => 'attended',
            ]);
            StudentSignIn::create([
                'StudentClassID' => $course->ID,
                'StudentID' => $student->id,
                'TeacherID' => 99,
                'GradeID' => 1,
                'SubjectID' => 1,
                'CampusID' => 1,
                'SignInDT' => '2026-03-14 13:00:00',
                'MDT' => now(),
                'ClassSessionID' => $pastSession->id,
                'Status' => 'present',
                'SessionDeducted' => 1,
            ]);

            foreach (['2026-04-18', '2026-04-25', '2026-05-02', '2026-05-09'] as $date) {
                ClassSession::create([
                    'StudentClassID' => $course->ID,
                    'SessionDate' => $date,
                    'StartTime' => '13:00:00',
                    'EndTime' => '15:00:00',
                    'Status' => 'scheduled',
                ]);
            }

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ])->putJson("/api/v1/student-classes/{$course->ID}", [
                'subject' => 'Math',
                'class_type' => 'one_on_one',
                'duration_hours' => 2,
                'days_of_week' => [7],
                'start_time' => '10:00',
                'day_time_slots' => [['day' => 7, 'start_time' => '10:00']],
                'payment_type' => 'session',
            ]);

            $res->assertOk();
            $sync = $res->json('session_sync');
            $this->assertGreaterThan(0, (int) ($sync['updated_future_sessions'] ?? 0));

            $future = ClassSession::where('StudentClassID', $course->ID)
                ->where('Status', 'scheduled')
                ->orderBy('SessionDate')
                ->get();
            $this->assertCount(4, $future);
            $expected = ['2026-04-19', '2026-04-26', '2026-05-03', '2026-05-10'];
            foreach ($future as $i => $session) {
                $this->assertSame($expected[$i], substr((string) $session->SessionDate, 0, 10));
                $this->assertSame(7, (int) Carbon::parse($session->SessionDate)->dayOfWeekIso);
                $this->assertStringStartsWith('10:00', (string) $session->StartTime);
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_update_schedule_backfills_missing_slot_for_selected_weekday(): void
    {
        Carbon::setTestNow('2026-04-12 12:00:00');
        try {
            $token = $this->createDirectorToken([1]);

            $student = Student::create([
                'name' => '選星期補齊測試',
                'CampusID' => 1,
                'ClassID' => 1,
                'enable' => 1,
                'MDT' => now(),
                'Notify_Token' => '',
            ]);

            $course = StudentClass::create([
                'StudentID' => $student->id,
                'GradeID' => 1,
                'SubjectID' => 1,
                'TeacherID' => 99,
                'by1' => 1,
                'Period' => 4,
                'StartDate' => '2026-04-01',
                'TotalHours' => 20,
                'Charge' => 0,
                'Paid' => 0,
                'Rate' => 500,
                'MDate' => now(),
                'Stop' => 0,
                'ScheduleMode' => 'count',
                'SessionCount' => 8,
                'SessionDuration' => 120,
                'RemainingSessions' => 8,
                'ClassType' => 'one_on_one',
                'week' => 3,
                'time' => '16:00:00',
            ]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ])->putJson("/api/v1/student-classes/{$course->ID}", [
                'subject' => 'Math',
                'class_type' => 'one_on_one',
                'duration_hours' => 2,
                'days_of_week' => [3, 7],
                'start_time' => '16:00',
                // Regression: frontend can temporarily have only the original slot.
                'day_time_slots' => [
                    ['day' => 3, 'start_time' => '16:00', 'duration_minutes' => 120],
                ],
                'payment_type' => 'session',
            ]);

            $res->assertOk();

            $course->refresh();
            $this->assertSame(3, (int) $course->week);
            $this->assertSame('16:00:00', (string) $course->time);
            $this->assertSame(7, (int) $course->week1, 'Selected Sunday must be persisted even when day_time_slots omitted it');
            $this->assertSame('16:00:00', (string) $course->time1);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Adding a new weekday (Mon+Tue → Mon+Tue+Thu) must trigger remap so
     * existing future sessions are redistributed onto the new cadence.
     */
    public function test_adding_weekday_remaps_future_sessions_to_new_cadence(): void
    {
        Carbon::setTestNow('2026-04-12 12:00:00');
        try {
            $token = $this->createDirectorToken([1]);

            $student = Student::create([
                'name' => '加星期測試',
                'CampusID' => 1,
                'ClassID' => 1,
                'enable' => 1,
                'MDT' => now(),
                'Notify_Token' => '',
            ]);

            $course = StudentClass::create([
                'StudentID' => $student->id,
                'GradeID' => 1,
                'SubjectID' => 1,
                'TeacherID' => 99,
                'by1' => 1,
                'Period' => 4,
                'StartDate' => '2026-03-16',
                'TotalHours' => 20,
                'Charge' => 0,
                'Paid' => 0,
                'Rate' => 1500,
                'MDate' => now(),
                'Stop' => 0,
                'ScheduleMode' => 'count',
                'SessionCount' => 11,
                'SessionDuration' => 120,
                'RemainingSessions' => 5,
                'UsedSessions' => 6,
                'ClassType' => 'one_on_two',
                'week' => 1,
                'time' => '16:30:00',
                'week1' => 2,
                'time1' => '16:30:00',
            ]);

            $pastSession = ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => '2026-03-16',
                'StartTime' => '16:30:00',
                'EndTime' => '18:30:00',
                'Status' => 'attended',
            ]);
            StudentSignIn::create([
                'StudentClassID' => $course->ID,
                'StudentID' => $student->id,
                'TeacherID' => 99,
                'GradeID' => 1,
                'SubjectID' => 1,
                'CampusID' => 1,
                'SignInDT' => '2026-03-16 16:30:00',
                'MDT' => now(),
                'ClassSessionID' => $pastSession->id,
                'Status' => 'present',
                'SessionDeducted' => 1,
            ]);

            foreach ([
                ['2026-04-13', 1], // Mon
                ['2026-04-14', 2], // Tue
                ['2026-04-20', 1], // Mon
                ['2026-04-21', 2], // Tue
                ['2026-04-27', 1], // Mon
            ] as [$date, $dow]) {
                ClassSession::create([
                    'StudentClassID' => $course->ID,
                    'SessionDate' => $date,
                    'StartTime' => '16:30:00',
                    'EndTime' => '18:30:00',
                    'Status' => 'scheduled',
                ]);
            }

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ])->putJson("/api/v1/student-classes/{$course->ID}", [
                'subject' => 'Math',
                'class_type' => 'one_on_two',
                'duration_hours' => 2,
                'days_of_week' => [1, 2, 4],
                'start_time' => '16:30',
                'day_time_slots' => [
                    ['day' => 1, 'start_time' => '16:30'],
                    ['day' => 2, 'start_time' => '16:30'],
                    ['day' => 4, 'start_time' => '16:30'],
                ],
                'payment_type' => 'session',
            ]);

            $res->assertOk();
            $sync = $res->json('session_sync');
            $this->assertGreaterThan(0, (int) ($sync['updated_future_sessions'] ?? 0),
                'Sessions must be remapped when a new weekday is added to the contract');

            $course->refresh();
            $this->assertSame(1, (int) $course->week, 'Contract must have Monday');
            $this->assertSame(2, (int) $course->week1, 'Contract must have Tuesday');
            $this->assertSame(4, (int) $course->week2, 'Contract must have Thursday');

            $future = ClassSession::where('StudentClassID', $course->ID)
                ->where('Status', 'scheduled')
                ->orderBy('SessionDate')
                ->get();

            $futureWeekdays = $future->map(fn ($s) => (int) Carbon::parse($s->SessionDate)->dayOfWeekIso)->unique()->sort()->values()->all();
            $this->assertContains(4, $futureWeekdays, 'Future sessions must include Thursday after remap');
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Editing a course from one weekly slot to same-day multi-slot should
     * redistribute future sessions across the submitted fixed schedule.
     */
    public function test_adding_same_day_time_slot_remaps_future_sessions_to_multi_slot_cadence(): void
    {
        Carbon::setTestNow('2026-04-12 12:00:00');
        try {
            $token = $this->createDirectorToken([1]);

            $student = Student::create([
                'name' => '同日多時段測試',
                'CampusID' => 1,
                'ClassID' => 1,
                'enable' => 1,
                'MDT' => now(),
                'Notify_Token' => '',
            ]);

            $course = StudentClass::create([
                'StudentID' => $student->id,
                'GradeID' => 1,
                'SubjectID' => 1,
                'TeacherID' => 99,
                'by1' => 1,
                'Period' => 4,
                'StartDate' => '2026-03-14',
                'TotalHours' => 20,
                'Charge' => 0,
                'Paid' => 0,
                'Rate' => 1500,
                'MDate' => now(),
                'Stop' => 0,
                'ScheduleMode' => 'count',
                'SessionCount' => 8,
                'SessionDuration' => 120,
                'RemainingSessions' => 4,
                'UsedSessions' => 4,
                'ClassType' => 'one_on_one',
                'week' => 6,
                'time' => '13:00:00',
            ]);

            $pastSession = ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => '2026-03-14',
                'StartTime' => '13:00:00',
                'EndTime' => '15:00:00',
                'Status' => 'attended',
            ]);
            StudentSignIn::create([
                'StudentClassID' => $course->ID,
                'StudentID' => $student->id,
                'TeacherID' => 99,
                'GradeID' => 1,
                'SubjectID' => 1,
                'CampusID' => 1,
                'SignInDT' => '2026-03-14 13:00:00',
                'MDT' => now(),
                'ClassSessionID' => $pastSession->id,
                'Status' => 'present',
                'SessionDeducted' => 1,
            ]);

            foreach (['2026-04-18', '2026-04-25', '2026-05-02', '2026-05-09'] as $date) {
                ClassSession::create([
                    'StudentClassID' => $course->ID,
                    'SessionDate' => $date,
                    'StartTime' => '13:00:00',
                    'EndTime' => '15:00:00',
                    'Status' => 'scheduled',
                ]);
            }

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ])->putJson("/api/v1/student-classes/{$course->ID}", [
                'subject' => 'Math',
                'teacher_id' => 100,
                'class_type' => 'one_on_one',
                'duration_hours' => 2,
                'days_of_week' => [6],
                'start_time' => '13:00',
                'day_time_slots' => [
                    ['day' => 6, 'start_time' => '13:00'],
                    ['day' => 6, 'start_time' => '17:00'],
                ],
                'payment_type' => 'session',
            ]);

            $res->assertOk();
            $sync = $res->json('session_sync');
            $this->assertGreaterThan(0, (int) ($sync['updated_future_sessions'] ?? 0),
                'Adding a second same-day slot must remap future sessions, not leave one slot per week');

            $course->refresh();
            $this->assertSame(100, (int) $course->TeacherID, 'Editing course teacher should update the contract teacher');
            $this->assertSame(6, (int) $course->week);
            $this->assertSame('13:00:00', (string) $course->time);
            $this->assertSame(6, (int) $course->week1);
            $this->assertSame('17:00:00', (string) $course->time1);

            $future = ClassSession::where('StudentClassID', $course->ID)
                ->where('Status', 'scheduled')
                ->orderBy('SessionDate')
                ->orderBy('StartTime')
                ->get();

            $this->assertCount(4, $future);
            $byDate = $future->groupBy(fn ($s) => Carbon::parse($s->SessionDate)->toDateString());
            $this->assertSame(['13:00', '17:00'], $byDate->first()->pluck('StartTime')->map(fn ($t) => substr((string) $t, 0, 5))->values()->all());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_update_weekday_remap_from_sunday_to_saturday_keeps_immediate_next_saturday(): void
    {
        Carbon::setTestNow('2026-05-08 10:00:00');
        try {
            $token = $this->createDirectorToken([1]);

            $student = Student::create([
                'name' => '常態改週六不跳過測試',
                'CampusID' => 1,
                'ClassID' => 1,
                'enable' => 1,
                'MDT' => now(),
                'Notify_Token' => '',
            ]);

            $course = StudentClass::create([
                'StudentID' => $student->id,
                'GradeID' => 1,
                'SubjectID' => 1,
                'TeacherID' => 99,
                'by1' => 1,
                'Period' => 4,
                'StartDate' => '2026-03-01',
                'TotalHours' => 20,
                'Charge' => 0,
                'Paid' => 0,
                'Rate' => 500,
                'MDate' => now(),
                'Stop' => 0,
                'ScheduleMode' => 'count',
                'SessionCount' => 4,
                'SessionDuration' => 120,
                'RemainingSessions' => 2,
                'UsedSessions' => 2,
                'ClassType' => 'one_on_one',
                'week' => 7,
                'time' => '18:30:00',
            ]);

            foreach (['2026-05-10', '2026-05-17'] as $date) {
                ClassSession::create([
                    'StudentClassID' => $course->ID,
                    'SessionDate' => $date,
                    'StartTime' => '18:30:00',
                    'EndTime' => '20:30:00',
                    'Status' => 'scheduled',
                ]);
            }

            $past = ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => '2026-05-03',
                'StartTime' => '18:30:00',
                'EndTime' => '20:30:00',
                'Status' => 'attended',
            ]);
            StudentSignIn::create([
                'StudentClassID' => $course->ID,
                'StudentID' => $student->id,
                'TeacherID' => 99,
                'GradeID' => 1,
                'SubjectID' => 1,
                'CampusID' => 1,
                'SignInDT' => '2026-05-03 18:30:00',
                'MDT' => now(),
                'ClassSessionID' => $past->id,
                'Status' => 'present',
                'SessionDeducted' => 1,
            ]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ])->putJson("/api/v1/student-classes/{$course->ID}", [
                'subject' => 'Math',
                'class_type' => 'one_on_one',
                'duration_hours' => 2,
                'days_of_week' => [6],
                'start_time' => '18:30',
                'day_time_slots' => [['day' => 6, 'start_time' => '18:30']],
                'payment_type' => 'session',
            ]);

            $res->assertOk();

            $future = ClassSession::where('StudentClassID', $course->ID)
                ->where('Status', 'scheduled')
                ->orderBy('SessionDate')
                ->get();
            $this->assertCount(2, $future);
            $this->assertSame('2026-05-09', substr((string) $future[0]->SessionDate, 0, 10));
            $this->assertSame('2026-05-16', substr((string) $future[1]->SessionDate, 0, 10));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_teacher_change_syncs_future_schedule_teacher_and_clears_stale_substitute_rows(): void
    {
        Carbon::setTestNow('2026-05-08 10:00:00');
        try {
            $token = $this->createDirectorToken([1]);

            $student = Student::create([
                'name' => '換老師同步測試',
                'CampusID' => 1,
                'ClassID' => 1,
                'enable' => 1,
                'MDT' => now(),
                'Notify_Token' => '',
            ]);

            $course = StudentClass::create([
                'StudentID' => $student->id,
                'GradeID' => 1,
                'SubjectID' => 1,
                'TeacherID' => 91,
                'by1' => 1,
                'Period' => 4,
                'StartDate' => '2026-03-01',
                'TotalHours' => 20,
                'Charge' => 0,
                'Paid' => 0,
                'Rate' => 500,
                'MDate' => now(),
                'Stop' => 0,
                'ScheduleMode' => 'count',
                'SessionCount' => 8,
                'SessionDuration' => 120,
                'RemainingSessions' => 4,
                'UsedSessions' => 4,
                'ClassType' => 'one_on_one',
                'week' => 6,
                'time' => '15:00:00',
            ]);

            $futureSession = ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => '2026-05-10',
                'StartTime' => '15:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'scheduled',
            ]);

            // Base scheduled row still on old teacher.
            Schedule::create([
                'student_id' => $student->id,
                'teacher_id' => 91,
                'day_of_week' => 7,
                'start_time' => '15:00',
                'end_time' => '17:00',
                'status' => 'scheduled',
                'type' => 'normal',
                'deduction' => 1,
                'branch_id' => 1,
                'schedule_date' => '2026-05-10',
                'student_course_id' => $course->ID,
            ]);

            // Stale substitute chain that points to old teacher and should be cleared.
            $anchor = Schedule::create([
                'student_id' => $student->id,
                'teacher_id' => 92,
                'day_of_week' => 7,
                'start_time' => '15:00',
                'end_time' => '17:00',
                'status' => 'rescheduled',
                'type' => 'normal',
                'deduction' => 1,
                'branch_id' => 1,
                'schedule_date' => '2026-05-10',
                'student_course_id' => $course->ID,
            ]);
            Schedule::create([
                'student_id' => $student->id,
                'teacher_id' => 91,
                'day_of_week' => 7,
                'start_time' => '15:00',
                'end_time' => '17:00',
                'status' => 'scheduled',
                'type' => 'normal',
                'deduction' => 1,
                'branch_id' => 1,
                'schedule_date' => '2026-05-10',
                'student_course_id' => $course->ID,
                'original_schedule_id' => $anchor->id,
            ]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ])->putJson("/api/v1/student-classes/{$course->ID}", [
                'teacher_id' => 92,
                'subject' => 'Math',
                'class_type' => 'one_on_one',
                'duration_hours' => 2,
                'days_of_week' => [6],
                'start_time' => '15:00',
                'day_time_slots' => [['day' => 6, 'start_time' => '15:00']],
                'payment_type' => 'session',
            ]);

            $res->assertOk();

            $baseRows = Schedule::where('student_course_id', $course->ID)
                ->where('status', 'scheduled')
                ->whereDate('schedule_date', '2026-05-10')
                ->whereNull('original_schedule_id')
                ->get();
            $this->assertNotEmpty($baseRows);
            $this->assertSame([92], $baseRows->pluck('teacher_id')->unique()->values()->all());

            $this->assertDatabaseMissing('schedules', [
                'student_course_id' => $course->ID,
                'status' => 'scheduled',
                'original_schedule_id' => $anchor->id,
            ]);
            $this->assertDatabaseMissing('schedules', [
                'id' => $anchor->id,
                'status' => 'rescheduled',
            ]);

            $course->refresh();
            $this->assertSame(92, (int) $course->TeacherID);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * force_partial_rebuild must NOT let reconcile overwrite contract when
     * all future sessions are locked (completed) and sync returns 0.
     */
    public function test_force_partial_rebuild_preserves_contract_when_zero_synced(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory(allFutureCompleted: true);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'duration_hours' => 2,
            'days_of_week' => [7],
            'start_time' => '13:00',
            'day_time_slots' => [['day' => 7, 'start_time' => '13:00']],
            'payment_type' => 'session',
        ]);

        $res->assertOk();

        $course->refresh();
        $this->assertSame('13:00:00', (string) $course->time,
            'Contract time must be 13:00 after first PUT');

        $res2 = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/student-classes/{$course->ID}", [
            'force_partial_rebuild' => true,
        ]);

        $res2->assertOk();
        $sync2 = $res2->json('session_sync');
        $this->assertTrue($sync2['reconcile_skipped'] ?? false,
            'Reconcile must be skipped when force_partial_rebuild syncs 0 sessions');

        $course->refresh();
        $this->assertSame('13:00:00', (string) $course->time,
            'Contract time must NOT be overwritten by old ClassSession times via reconcile');
    }

    public function test_schedule_update_preserves_new_sunday_when_start_date_mismatch_has_history(): void
    {
        Carbon::setTestNow('2026-04-12 12:00:00');
        try {
            $token = $this->createDirectorToken([1]);

            $student = Student::create([
                'name' => '週日新增不覆蓋測試',
                'CampusID' => 1,
                'ClassID' => 1,
                'enable' => 1,
                'MDT' => now(),
                'Notify_Token' => '',
            ]);

            $course = StudentClass::create([
                'StudentID' => $student->id,
                'GradeID' => 1,
                'SubjectID' => 1,
                'TeacherID' => 99,
                'by1' => 1,
                'Period' => 4,
                'StartDate' => '2026-04-01',
                'TotalHours' => 20,
                'Charge' => 0,
                'Paid' => 0,
                'Rate' => 500,
                'MDate' => now(),
                'Stop' => 0,
                'ScheduleMode' => 'count',
                'SessionCount' => 8,
                'SessionDuration' => 120,
                'RemainingSessions' => 4,
                'UsedSessions' => 4,
                'ClassType' => 'one_on_one',
                'week' => 3,
                'time' => '16:00:00',
            ]);

            $pastSession = ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => '2026-04-02',
                'StartTime' => '16:00:00',
                'EndTime' => '18:00:00',
                'Status' => 'attended',
            ]);
            StudentSignIn::create([
                'StudentClassID' => $course->ID,
                'StudentID' => $student->id,
                'TeacherID' => 99,
                'GradeID' => 1,
                'SubjectID' => 1,
                'CampusID' => 1,
                'SignInDT' => '2026-04-02 16:00:00',
                'MDT' => now(),
                'ClassSessionID' => $pastSession->id,
                'Status' => 'present',
                'SessionDeducted' => 1,
            ]);

            // Future rows still only have Wednesday. Reconcile must not treat
            // those stale rows as the source of truth after the director adds Sunday.
            foreach (['2026-04-15', '2026-04-22', '2026-04-29'] as $date) {
                ClassSession::create([
                    'StudentClassID' => $course->ID,
                    'SessionDate' => $date,
                    'StartTime' => '16:00:00',
                    'EndTime' => '18:00:00',
                    'Status' => 'scheduled',
                ]);
            }

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ])->putJson("/api/v1/student-classes/{$course->ID}", [
                'subject' => 'Math',
                'class_type' => 'one_on_one',
                'duration_hours' => 2,
                'days_of_week' => [3, 7],
                'start_time' => '16:00',
                'day_time_slots' => [
                    ['day' => 3, 'start_time' => '16:00', 'duration_minutes' => 120],
                    ['day' => 7, 'start_time' => '16:00', 'duration_minutes' => 120],
                ],
                'payment_type' => 'session',
                'first_class_date' => '2026-04-01',
                'force_rebuild_if_mismatch' => true,
            ]);

            $res->assertOk();

            $course->refresh();
            $this->assertSame(3, (int) $course->week);
            $this->assertSame('16:00:00', (string) $course->time);
            $this->assertSame(7, (int) $course->week1,
                'Explicitly added Sunday must remain in the contract even when stale future sessions only contain Wednesday');
            $this->assertSame('16:00:00', (string) $course->time1);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_teacher_change_preserves_cross_day_fixed_slots_even_with_single_future_session(): void
    {
        Carbon::setTestNow('2026-04-12 12:00:00');
        try {
            $token = $this->createDirectorToken([1]);

            $student = Student::create([
                'name' => '改老師保留週日測試',
                'CampusID' => 1,
                'ClassID' => 1,
                'enable' => 1,
                'MDT' => now(),
                'Notify_Token' => '',
            ]);

            $course = StudentClass::create([
                'StudentID' => $student->id,
                'GradeID' => 1,
                'SubjectID' => 1,
                'TeacherID' => 99,
                'by1' => 1,
                'Period' => 4,
                'StartDate' => '2026-04-01',
                'TotalHours' => 20,
                'Charge' => 0,
                'Paid' => 0,
                'Rate' => 500,
                'MDate' => now(),
                'Stop' => 0,
                'ScheduleMode' => 'count',
                'SessionCount' => 8,
                'SessionDuration' => 120,
                'RemainingSessions' => 1,
                'UsedSessions' => 7,
                'ClassType' => 'one_on_one',
                'week' => 3,
                'time' => '16:00:00',
                'week1' => 7,
                'time1' => '16:00:00',
            ]);

            $pastSession = ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => '2026-04-02',
                'StartTime' => '16:00:00',
                'EndTime' => '18:00:00',
                'Status' => 'attended',
            ]);
            StudentSignIn::create([
                'StudentClassID' => $course->ID,
                'StudentID' => $student->id,
                'TeacherID' => 99,
                'GradeID' => 1,
                'SubjectID' => 1,
                'CampusID' => 1,
                'SignInDT' => '2026-04-02 16:00:00',
                'MDT' => now(),
                'ClassSessionID' => $pastSession->id,
                'Status' => 'present',
                'SessionDeducted' => 1,
            ]);

            // Real-world failure: only one stale future Wednesday remains, so
            // reverse-reconciling from ClassSession would erase the Sunday contract.
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => '2026-04-15',
                'StartTime' => '16:00:00',
                'EndTime' => '18:00:00',
                'Status' => 'scheduled',
            ]);

            $res = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ])->putJson("/api/v1/student-classes/{$course->ID}", [
                'subject' => 'Math',
                'teacher_id' => 100,
                'class_type' => 'one_on_one',
                'duration_hours' => 2,
                'days_of_week' => [3, 7],
                'start_time' => '16:00',
                'day_time_slots' => [
                    ['day' => 3, 'start_time' => '16:00', 'duration_minutes' => 120],
                    ['day' => 7, 'start_time' => '16:00', 'duration_minutes' => 120],
                ],
                'payment_type' => 'session',
                'first_class_date' => '2026-04-01',
                'force_rebuild_if_mismatch' => true,
            ]);

            $res->assertOk();

            $course->refresh();
            $this->assertSame(100, (int) $course->TeacherID, 'Teacher edit must still update the contract teacher');
            $this->assertSame(3, (int) $course->week);
            $this->assertSame(7, (int) $course->week1,
                'Changing the formal teacher must not let stale Wednesday-only ClassSession rows erase Sunday');
            $this->assertSame('16:00:00', (string) $course->time1);
        } finally {
            Carbon::setTestNow();
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @return array{0: string, 1: Student, 2: StudentClass}
     */
    /** in-app #450: a 課程設定 time change moves EVERY later pre-scheduled row, not just the first few. */
    public function test_time_change_moves_all_future_scheduled_rows_but_keeps_exceptions_and_leave(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();
        // Course 7 = Sunday 15:00. Add later rows (as the forward generator / top-up would) plus a leave row and a 調課 exception.
        foreach (['2026-05-17', '2026-05-24', '2026-05-31'] as $d) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $d, 'StartTime' => '15:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled', 'Note' => '系統向前生成 #1062']);
        }
        $leave = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-06-07', 'StartTime' => '15:00:00', 'EndTime' => '17:00:00', 'Status' => 'leave']);
        $exc = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-06-10', 'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'scheduled', 'IsContractException' => 1]);

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->putJson("/api/v1/student-classes/{$course->ID}", [
                'subject' => 'Math', 'class_type' => 'one_on_one', 'duration_hours' => 2, 'days_of_week' => [7],
                'start_time' => '20:00', 'day_time_slots' => [['day' => 7, 'start_time' => '20:00']],
                'sessions_purchased' => 8, 'remaining_sessions' => 4, 'payment_type' => 'session',
            ])->assertOk();

        $rows = ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->where('IsContractException', 0)->orderBy('SessionDate')->get();
        $this->assertCount(7, $rows);
        foreach ($rows as $r) {
            $this->assertSame(['20:00', '22:00'], [substr($r->StartTime, 0, 5), substr($r->EndTime, 0, 5)], (string) $r->SessionDate);
        }
        $this->assertSame('15:00', substr($leave->fresh()->StartTime, 0, 5));
        $this->assertSame('18:00', substr($exc->fresh()->StartTime, 0, 5));
        $this->assertSame('attended', ClassSession::where('StudentClassID', $course->ID)->orderBy('SessionDate')->first()->Status);
    }

    /** in-app #450: only a real 調課 exception (IsContractException) blocks a template change; a manual edit that landed on the template time is a regular row again. */
    public function test_manual_edit_matching_the_template_does_not_block_a_later_time_change(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();
        $manual = ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->orderBy('SessionDate')->first();
        $manual->update(['StartTime' => '18:00:00', 'EndTime' => '20:00:00']); // observer flags it as an exception (off the 15:00 template)
        $this->assertSame(1, (int) $manual->fresh()->IsContractException);

        foreach (['18:00', '20:00'] as $time) {
            $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
                ->putJson("/api/v1/student-classes/{$course->ID}", [
                    'subject' => 'Math', 'class_type' => 'one_on_one', 'duration_hours' => 2, 'days_of_week' => [7],
                    'start_time' => $time, 'day_time_slots' => [['day' => 7, 'start_time' => $time]],
                    'sessions_purchased' => 8, 'remaining_sessions' => 4, 'payment_type' => 'session',
                ])->assertOk();
        }

        foreach (ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->get() as $r) {
            $this->assertSame('20:00', substr($r->StartTime, 0, 5), (string) $r->SessionDate);
            $this->assertSame(0, (int) $r->IsContractException);
        }
    }

    /** #561/#562: the narrow paid time-only payload must not reprice a historical contract. */
    public function test_paid_time_only_payload_preserves_financial_snapshots_and_attended_history(): void
    {
        [$token, $student, $course] = $this->seedCourseWithHistory();
        // Deliberately different from Rate × SessionCount, as on a discounted paid contract.
        $course->update(['Paid' => 1, 'Rate' => 1600, 'Charge' => 12000]);
        $invoice = \App\Models\Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID,
            'IssueDate' => '2026-03-01', 'TotalAmount' => 12000, 'PaidAmount' => 12000, 'Status' => 'paid']);
        $report = \App\Models\PaymentReport::create(['StudentID' => $student->id, 'StudentClassID' => $course->ID,
            'reported_by_name' => 'Synthetic payer', 'payment_date' => '2026-03-01', 'payment_method' => 'cash',
            'reported_amount' => 12000, 'status' => 'confirmed',
            'report_token_hash' => hash('sha256', 'synthetic-schedule-only'), 'token_expires_at' => now()->addDay()]);
        $payment = \App\Models\Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 12000,
            'Method' => 'cash', 'PaidAt' => '2026-03-01 10:00:00', 'payment_report_id' => $report->id]);
        $money = [$invoice->fresh()->getAttributes(), $report->fresh()->getAttributes(), $payment->fresh()->getAttributes()];
        $history = ClassSession::where('StudentClassID', $course->ID)->where('Status', 'attended')->firstOrFail();
        $past = $history->getAttributes();
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->putJson("/api/v1/student-classes/{$course->ID}", [
                'days_of_week' => [7], 'start_time' => '18:00', 'end_time' => '20:00',
                'day_time_slots' => [['day' => 7, 'start_time' => '18:00', 'duration_minutes' => 120]],
                'force_rebuild_if_mismatch' => true,
            ])->assertOk();
        $course->refresh();
        $this->assertSame([12000, 1600, 8, 4, 4, 120, 1], array_map('intval', [
            $course->Charge, $course->Rate, $course->SessionCount, $course->RemainingSessions,
            $course->UsedSessions, $course->SessionDuration, $course->Paid,
        ]));
        $this->assertSame($money, [$invoice->fresh()->getAttributes(), $report->fresh()->getAttributes(), $payment->fresh()->getAttributes()]);
        $this->assertSame($past, $history->fresh()->getAttributes());
        $future = ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->get();
        $this->assertCount(4, $future);
        foreach ($future as $row) {
            $this->assertSame(['18:00', '20:00'], [substr($row->StartTime, 0, 5), substr($row->EndTime, 0, 5)]);
        }
    }

    private function seedCourseWithHistory(bool $allFutureCompleted = false): array
    {
        $token = $this->createDirectorToken([1]);

        $student = Student::create([
            'name' => '時段測試學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        $course = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-03-01',
            'TotalHours' => 20,
            'Charge' => 0,
            'Paid' => 0,
            'Rate' => 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 4,
            'UsedSessions' => 4,
            'ClassType' => 'one_on_one',
            'week' => 7,
            'time' => '15:00:00',
        ]);

        // Past session (attended) + sign-in to create immutable history
        $pastSession = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-03-08',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'attended',
        ]);
        StudentSignIn::create([
            'StudentClassID' => $course->ID,
            'StudentID' => $student->id,
            'TeacherID' => 99,
            'GradeID' => 1,
            'SubjectID' => 1,
            'CampusID' => 1,
            'SignInDT' => '2026-03-08 15:00:00',
            'MDT' => now(),
            'ClassSessionID' => $pastSession->id,
            'Status' => 'present',
            'SessionDeducted' => 1,
        ]);

        // Future sessions
        $futureDates = ['2026-04-19', '2026-04-26', '2026-05-03', '2026-05-10'];
        foreach ($futureDates as $date) {
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => $date,
                'StartTime' => '15:00:00',
                'EndTime' => '17:00:00',
                'Status' => $allFutureCompleted ? 'completed' : 'scheduled',
            ]);
        }

        return [$token, $student, $course];
    }

    private function createDirectorToken(array $campusIds): string
    {
        $user = User::create([
            'LoginName' => 'director-reconcile-' . bin2hex(random_bytes(4)) . '@test.com',
            'Name' => '主任測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0912345678',
        ]);

        foreach ($campusIds as $campusId) {
            UserCampus::create([
                'CampusID' => $campusId,
                'UserID' => $user->id,
                'Admin' => 1,
                'Approved' => 1,
            ]);
        }

        $tok = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $tok,
            'expires_at' => now()->addDay(),
        ]);

        return $tok;
    }
}
