<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\ScheduleGuardService;
use App\Services\Scheduling\ContractSlotGuard;
use App\Services\SubstituteService;
use App\Services\SubstituteScheduleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #3590 item 9: a substitute on a makeup (extra) occurrence is busy for the busy-slot readers (flag on only). */
class MakeupSubstituteBusyV2Test extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-04-19';

    private int $aId;
    private int $bId;
    private int $studentId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-04-18 08:00:00', 'Asia/Taipei'));
        $mk = fn (string $n) => (int) User::create([
            'LoginName' => "{$n}@item9.example.com", 'Name' => $n, 'PSW' => 'x', 'type' => 'T',
            'phone' => '09' . random_int(10000000, 99999999), 'MustChangePassword' => false,
        ])->id;
        $this->aId = $mk('teachera');
        $this->bId = $mk('teacherb');
        $stu = Student::create(['name' => 'S', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $this->studentId = (int) $stu->id;
        $sc = StudentClass::create([
            'StudentID' => $stu->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->aId, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 16, 'SessionCount' => 8, 'SessionDuration' => 60,
            'RemainingSessions' => 6, 'UsedSessions' => 2, 'Charge' => 1600, 'Pay' => 12800, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
        $cs = ClassSession::create(['StudentClassID' => $sc->ID, 'SessionDate' => self::DATE, 'StartTime' => '10:00', 'EndTime' => '11:00', 'Status' => 'scheduled']);
        // The makeup row keeps teacher A; the substitute B lives on the LearningRecord only.
        DB::table('schedules')->insert([
            'id' => 9, 'student_id' => $stu->id, 'teacher_id' => $this->aId, 'day_of_week' => 7, 'type' => 'extra', 'status' => 'scheduled',
            'deduction' => 1, 'branch_id' => 1, 'student_course_id' => $sc->ID, 'schedule_date' => self::DATE,
            'start_time' => '10:00', 'end_time' => '11:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        LearningRecord::create([
            'StudentClassID' => $sc->ID, 'ClassSessionID' => $cs->id, 'TeacherID' => $this->bId, 'Status' => 'pending',
            'Content' => '', 'SessionDate' => self::DATE, 'StartTime' => '10:00', 'EndTime' => '11:00',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function flag(bool $on): void
    {
        config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2' => false, 'FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_1' => $on]]);
    }

    public function test_attendance_preview_checks_the_actual_makeup_span_even_when_the_live_session_is_shorter(): void
    {
        $this->flag(true);
        DB::table('UserCampus')->insert(['UserID' => $this->bId, 'CampusID' => 1, 'Approved' => 1, 'Admin' => 0]);
        $student = Student::create(['name' => 'T', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->bId, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => now(), 'TotalHours' => 8, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
        ]);
        $course->setAttribute('enrollment_campus', 1);
        $slot = [['session_date' => self::DATE, 'start_time' => '11:00', 'end_time' => '12:00']];
        $preview = static fn () => ContractSlotGuard::blockedPreviews(collect([$course->ID => $course]), [$course->ID => $slot]);
        $this->assertNull(ContractSlotGuard::obstacle($course, $slot, false));
        $this->assertSame([], $preview());

        DB::table('schedules')->where('id', 9)->update(['end_time' => '12:00']);
        $this->assertSame('conflict', ContractSlotGuard::obstacle($course, $slot, false));
        $this->assertSame([$course->ID => true], $preview());
        DB::table('LearningRecord')->update(['VoidedAt' => now()]);
        $this->assertNull(ContractSlotGuard::obstacle($course, $slot, false));
        $this->assertSame([], $preview());
    }

    private function guard(): array
    {
        return app(ScheduleGuardService::class)->validateScheduleOccurrence([
            'teacher_id' => $this->bId, 'branch_id' => 1, 'schedule_date' => self::DATE, 'start_time' => '10:00', 'end_time' => '11:00', 'class_type' => 'one_on_one',
        ]);
    }

    public function test_flag_on_substitute_on_a_makeup_is_busy_in_every_busy_slot_reader(): void
    {
        $this->flag(true);
        $svc = app(SubstituteService::class);

        $busy = $svc->collectTeacherBusySlots($this->bId, self::DATE);
        $this->assertSame([['start_time' => '10:00', 'end_time' => '11:00', 'campus_id' => 1, 'source' => 'schedules']], $busy);
        $this->assertCount(1, $svc->collectTeacherBusySlotsWithCapacity($this->bId, self::DATE));
        $this->assertNotEmpty($this->guard(), 'a second booking at 10:00 conflicts');

        // The occurrence's own student never blocks itself.
        $this->assertSame([], $svc->collectTeacherBusySlots($this->bId, self::DATE, [], $this->studentId));
        // A voided LR frees the substitute again (resolver rule).
        DB::table('LearningRecord')->update(['VoidedAt' => now()]);
        $this->assertSame([], $svc->collectTeacherBusySlots($this->bId, self::DATE));
        $this->assertSame([], $this->guard());
    }

    public function test_batch_credits_only_the_resolved_makeup_substitute_for_each_start(): void
    {
        $this->flag(true);
        $third = (int) User::create([
            'LoginName' => 'third@item9.example.com', 'Name' => '第三位', 'PSW' => 'x', 'type' => 'T',
            'phone' => '0988123312', 'MustChangePassword' => false,
        ])->id;
        $course = DB::table('schedules')->where('id', 9)->value('student_course_id');
        DB::table('StudentClass')->where('ID', $course)->update(['teaching_campus_id' => 2]);
        $session = ClassSession::create([
            'StudentClassID' => $course, 'SessionDate' => self::DATE,
            'StartTime' => '12:00', 'EndTime' => '13:00', 'Status' => 'scheduled',
        ]);
        $schedule = (array) DB::table('schedules')->where('id', 9)->first();
        unset($schedule['id']);
        $secondId = DB::table('schedules')->insertGetId(array_replace($schedule, [
            'start_time' => '12:00', 'end_time' => '13:00',
        ]));
        LearningRecord::create([
            'StudentClassID' => $course, 'ClassSessionID' => $session->id, 'TeacherID' => $third,
            'Status' => 'pending', 'Content' => '', 'SessionDate' => self::DATE, 'StartTime' => '12:00', 'EndTime' => '13:00',
        ]);

        $service = app(SubstituteService::class);
        $ids = [$third, $this->aId, $this->bId];
        $read = fn (array $except = [], ?int $student = null) => $service->busySlotsWithCapacityByTeacher($ids, self::DATE, $except, $student);
        $slots = $read();
        foreach ($ids as $id) {
            $this->assertSame($service->collectTeacherBusySlotsWithCapacity($id, self::DATE), $slots[$id]);
        }
        $this->assertSame(['10:00'], array_column($slots[$this->bId], 'start_time'));
        $this->assertSame(['12:00'], array_column($slots[$third], 'start_time'));
        $this->assertSame([2], array_column($slots[$third], 'campus_id'));
        $this->assertSame([], $read([$secondId])[$third]);
        $this->assertSame([], $read([], $this->studentId)[$this->bId]);

        DB::table('LearningRecord')->where('TeacherID', $third)->update(['VoidedAt' => now()]);
        $this->assertSame([], $read()[$third]);
        $this->assertSame($slots[$this->bId], $read()[$this->bId]);
        $this->flag(false);
        $this->assertSame([], $read()[$this->bId]);
    }

    public function test_partner_makeup_reserves_the_teaching_campus_on_preview_and_locked_apply(): void
    {
        $this->flag(true); // Course ownership and its assignment rollout remain at the student's campus.
        $courseId = DB::table('schedules')->where('id', 9)->value('student_course_id');
        DB::table('StudentClass')->where('ID', $courseId)->update(['teaching_campus_id' => 2]);
        foreach ([false, true] as $lock) {
            $this->assertSame([9], array_column(SubstituteScheduleService::makeupOccurrencesTaughtBy(
                $this->bId, self::DATE, branchId: 2, lock: $lock), 'id'));
            $this->assertSame([], SubstituteScheduleService::makeupOccurrencesTaughtBy(
                $this->bId, self::DATE, branchId: 1, lock: $lock));
        }
        $this->flag(false);
        config(['feature_flags.values.FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_2' => true]);
        foreach ([false, true] as $lock) {
            $this->assertSame([], SubstituteScheduleService::makeupOccurrencesTaughtBy(
                $this->bId, self::DATE, branchId: 2, lock: $lock));
        }
    }

    public function test_recurring_booking_respects_makeup_substitute_date_and_campus(): void
    {
        $this->flag(true);
        DB::table('UserCampus')->insert(['CampusID' => 1, 'UserID' => $this->bId, 'Admin' => 0, 'Approved' => 1]);
        $payload = [
            'teacher_id' => $this->bId, 'branch_id' => 2, 'class_type' => 'one_on_one', 'start_date' => '2026-04-18',
            'slots' => [['day_of_week' => 7, 'start_time' => '10:30', 'end_time' => '11:30']],
        ];
        $guard = app(ScheduleGuardService::class);
        $conflicts = $guard->validateRecurringCourse($payload);
        $this->assertSame(['cross_campus'], array_column($conflicts, 'type'));
        $this->assertSame(self::DATE, $conflicts[0]['schedule_date']);
        $this->assertSame([], $guard->validateRecurringCourse($payload + ['end_date' => '2026-04-18']));
        $this->assertNotEmpty($guard->validateRecurringCourse(array_replace($payload, ['branch_id' => 1])));
        $this->flag(false);
        $this->assertSame([], $guard->validateRecurringCourse($payload));
        $this->flag(true);
        DB::table('LearningRecord')->where('TeacherID', $this->bId)->update(['VoidedAt' => now()]);
        $this->assertSame([], $guard->validateRecurringCourse($payload));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('inactiveSessions')]
    public function test_inactive_makeup_with_live_substitute_record_releases_the_teacher(string $status): void
    {
        $this->flag(true);
        DB::table('UserCampus')->insert(['CampusID' => 1, 'UserID' => $this->bId, 'Admin' => 0, 'Approved' => 1]);
        ClassSession::whereDate('SessionDate', self::DATE)->update(['Status' => $status]);
        $this->assertTrue(LearningRecord::where('TeacherID', $this->bId)->whereNull('VoidedAt')->exists());
        $guard = app(ScheduleGuardService::class);
        foreach ([1, 2] as $campus) {
            $this->assertSame([], $guard->validateRecurringCourse([
                'teacher_id' => $this->bId, 'branch_id' => $campus, 'class_type' => 'one_on_one', 'start_date' => self::DATE,
                'slots' => [['day_of_week' => 7, 'start_time' => '10:00', 'end_time' => '11:00']],
            ]));
        }
        $this->assertSame([], $this->guard());
    }

    public static function inactiveSessions(): array
    {
        return [['cancelled'], ['leave']];
    }

    public function test_flag_off_substitute_on_a_makeup_is_not_busy(): void
    {
        $this->flag(false);
        $svc = app(SubstituteService::class);

        $this->assertSame([], $svc->collectTeacherBusySlots($this->bId, self::DATE));
        $this->assertSame([], $svc->collectTeacherBusySlotsWithCapacity($this->bId, self::DATE));
        $this->assertSame([], $this->guard());
    }
}
