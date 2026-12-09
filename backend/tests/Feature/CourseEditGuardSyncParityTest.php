<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #3512: the course-edit guard and the real write must act on the same rows. */
class CourseEditGuardSyncParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('Subject')->where('Subject_Name', 'Math')->where('id', '<>', 1)->update(['Subject_Name' => 'Math (legacy)']);
        DB::table('Subject')->updateOrInsert(['id' => 1], ['School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => 'Math']);
        Carbon::setTestNow(Carbon::parse('2026-04-12 08:00:00', 'Asia/Taipei')); // a Sunday
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Item 1: the rebuild path recreates sessions, so the paired schedules anchors must follow. */
    public function test_rebuild_retargets_paired_schedule_anchors(): void
    {
        [$token, $student, $course] = $this->seedCourse(['StartDate' => '2026-04-12', 'ScheduleMode' => 'count', 'SessionCount' => 3]);
        $dates = ['2026-04-12', '2026-04-19', '2026-04-26'];
        foreach ($dates as $date) {
            $this->makeSession($course, $date);
            Schedule::create([
                'student_id' => $student->id, 'teacher_id' => 99, 'day_of_week' => 7,
                'start_time' => '15:00', 'end_time' => '17:00', 'status' => 'scheduled', 'type' => 'normal',
                'deduction' => 1, 'branch_id' => 1, 'schedule_date' => $date, 'student_course_id' => $course->ID,
            ]);
        }

        $res = $this->putSlot($token, $course, '13:00');

        $res->assertOk();
        $this->assertTrue((bool) $res->json('session_sync.rebuilt'));
        $this->assertSame(
            ['13:00', '13:00', '13:00'],
            Schedule::where('student_course_id', $course->ID)->orderBy('schedule_date')->get()->map(fn ($s) => substr((string) $s->start_time, 0, 5))->all()
        );
        $this->assertSame(
            ['13:00', '13:00', '13:00'],
            ClassSession::where('StudentClassID', $course->ID)->orderBy('SessionDate')->get()->map(fn ($s) => substr((string) $s->StartTime, 0, 5))->all()
        );
    }

    /** #6093 review: with a substitute row the rebuild keeps every anchor (the substitute's new time is not re-checked). */
    public function test_rebuild_keeps_anchors_when_the_course_has_a_substitute_row(): void
    {
        [$token, $student, $course] = $this->seedCourse(['StartDate' => '2026-04-12', 'ScheduleMode' => 'count', 'SessionCount' => 3]);
        $first = null;
        foreach (['2026-04-12', '2026-04-19', '2026-04-26'] as $date) {
            $this->makeSession($course, $date);
            $row = Schedule::create([
                'student_id' => $student->id, 'teacher_id' => 99, 'day_of_week' => 7,
                'start_time' => '15:00', 'end_time' => '17:00', 'status' => 'scheduled', 'type' => 'normal',
                'deduction' => 1, 'branch_id' => 1, 'schedule_date' => $date, 'student_course_id' => $course->ID,
            ]);
            $first ??= $row;
        }
        Schedule::create([
            'student_id' => $student->id, 'teacher_id' => 98, 'day_of_week' => 7,
            'start_time' => '15:00', 'end_time' => '17:00', 'status' => 'scheduled', 'type' => 'normal',
            'deduction' => 1, 'branch_id' => 1, 'schedule_date' => '2026-04-19', 'student_course_id' => $course->ID,
            'original_schedule_id' => $first->id,
        ]);

        $this->putSlot($token, $course, '13:00')->assertOk();

        $this->assertSame(['15:00'], Schedule::where('student_course_id', $course->ID)->get()
            ->map(fn ($s) => substr((string) $s->start_time, 0, 5))->unique()->values()->all());
    }

    /** Item 2: the sync must not move scheduled rows outside the contract window (the guard never checked them). */
    public function test_sync_leaves_rows_after_contract_end_date_alone(): void
    {
        [$token, $student, $course] = $this->seedCourse(['StartDate' => '2026-03-01', 'EndDate' => '2026-04-26', 'ScheduleMode' => 'date', 'SessionCount' => null]);
        $past = $this->makeSession($course, '2026-03-08', 'attended');
        StudentSignIn::create([
            'StudentClassID' => $course->ID, 'StudentID' => $student->id, 'TeacherID' => 99, 'GradeID' => 1, 'SubjectID' => 1,
            'CampusID' => 1, 'SignInDT' => '2026-03-08 15:00:00', 'MDT' => now(), 'ClassSessionID' => $past->id,
            'Status' => 'present', 'SessionDeducted' => 1,
        ]);
        foreach (['2026-04-19', '2026-04-26', '2026-05-03'] as $date) {
            $this->makeSession($course, $date);
        }

        // 'monthly' keeps the course in date mode (payment_type 'session' would turn it into a count course with no end date).
        $this->putSlot($token, $course, '13:00', 'monthly')->assertOk();

        $start = fn (string $d) => substr((string) ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', $d)->value('StartTime'), 0, 5);
        $this->assertSame('13:00', $start('2026-04-19'));
        $this->assertSame('13:00', $start('2026-04-26'));
        $this->assertSame('15:00', $start('2026-05-03'), 'row after EndDate is outside the guard window and must stay');
    }

    private function putSlot(string $token, StudentClass $course, string $time, string $paymentType = 'session')
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->putJson("/api/v1/student-classes/{$course->ID}", [
                'subject' => 'Math', 'class_type' => 'one_on_one', 'duration_hours' => 2,
                'days_of_week' => [7], 'start_time' => $time,
                'day_time_slots' => [['day' => 7, 'start_time' => $time, 'duration_minutes' => 120]],
                'payment_type' => $paymentType,
            ]);
    }

    private function makeSession(StudentClass $course, string $date, string $status = 'scheduled'): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => $date,
            'StartTime' => '15:00:00', 'EndTime' => '17:00:00', 'Status' => $status,
        ]);
    }

    private function seedCourse(array $overrides): array
    {
        $user = User::create([
            'LoginName' => 'director-parity-' . bin2hex(random_bytes(4)) . '@test.com',
            'Name' => '主任測試', 'PSW' => 'secret', 'type' => 'A', 'phone' => '0912345678',
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        $student = Student::create(['name' => '時段測試學生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create($overrides + [
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'TotalHours' => 20, 'Charge' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'SessionDuration' => 120, 'ClassType' => 'one_on_one', 'week' => 7, 'time' => '15:00:00',
        ]);

        return [$token, $student, $course];
    }
}
