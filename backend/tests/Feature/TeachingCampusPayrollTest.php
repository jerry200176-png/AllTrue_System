<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\PayrollRunLine;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #5776 Phase 4: part-time teacher payroll (draft, sessions, anomalies, unmarked lessons, lock, teacher-payroll)
 * is attributed to the course's effective teaching campus while billing/revenue stays at the student's campus.
 */
class TeachingCampusPayrollTest extends TestCase
{
    use RefreshDatabase;

    private Campus $billingCampus;
    private Campus $teachingCampus;
    private string $superToken;
    private User $partTimeTeacher;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-08-20 12:00:00', 'Asia/Taipei'));
        $this->billingCampus = $this->makeCampus('新莊薪資測試', 'xz-pay');
        $this->teachingCampus = $this->makeCampus('中平薪資測試', 'xzjp-pay');
        $admin = User::create([
            'LoginName' => 'super-pay-p4@example.com', 'PSW' => 'x', 'Name' => '超管', 'type' => 'S',
            'phone' => '0912345601', 'MustChangePassword' => false,
        ]);
        $this->superToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $admin->id, 'token' => $this->superToken, 'expires_at' => now()->addDay()]);

        $this->partTimeTeacher = User::create([
            'LoginName' => 'pt-teacher-p4@example.com', 'PSW' => 'x', 'Name' => '兼職老師甲', 'type' => 'T',
            'employment_type' => 'part_time', 'phone' => '0912345602', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['UserID' => $this->partTimeTeacher->id, 'CampusID' => $this->teachingCampus->id, 'Admin' => 0, 'Approved' => 1]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeCampus(string $name, string $code): Campus
    {
        return Campus::create([
            'name' => $name, 'Token' => 'tok-' . $code, 'code' => $code, 'Current' => 0,
            'LineNotifyID' => '', 'Client_ID' => '', 'Client_Secret' => '', 'LIFFID' => '', 'LIFF_URL' => '',
            'URL' => '', 'TelegramToken' => '', 'TelegramChatID' => '', 'TelegramURL' => '',
            'TeachLIFFID' => '', 'TeachLIFF_URL' => '',
        ]);
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->superToken, 'Accept' => 'application/json'];
    }

    private function seedPartnerCourseWithSession(string $date = '2026-08-10', ?int $teachingCampusId = null, string $start = '18:00:00', ?string $end = '20:00:00', bool $withSignIn = true): array
    {
        $student = Student::create([
            'name' => '跨校薪資生', 'CampusID' => $this->billingCampus->id, 'ClassID' => 1, 'enable' => 1,
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->partTimeTeacher->id,
            'by1' => 0, 'TotalHours' => 2, 'StartDate' => '2026-08-01', 'Stop' => 0,
            'SessionCount' => 4, 'RemainingSessions' => 3, 'ScheduleMode' => 'count',
            'ClassType' => 'one_on_one', 'Charge' => 4800, 'Pay' => 0, 'Paid' => 0,
        ]);
        if ($teachingCampusId !== null) {
            $course->forceFill(['teaching_campus_id' => $teachingCampusId])->save();
        }
        $session = ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => $date,
            'StartTime' => $start, 'EndTime' => $end, 'Status' => 'attended',
        ]);
        $signIn = null;
        if ($withSignIn) {
            $signIn = StudentSignIn::create([
                'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
                'StudentID' => $student->id, 'TeacherID' => $this->partTimeTeacher->id,
                'CampusID' => $teachingCampusId ?? $this->billingCampus->id,
                'SignInDT' => $date . ' ' . $start, 'SignOutDT' => $date . ' ' . ($end ?? '20:00:00'),
                'MDT' => now(), 'Status' => 'present', 'PersonType' => 'student', 'SessionDeducted' => true,
            ]);
        }

        return [$student, $course->fresh(), $session, $signIn];
    }

    public function test_partner_course_parttime_payroll_runs_on_teaching_campus_only_and_keeps_billing_at_student_campus(): void
    {
        [, $course, $session] = $this->seedPartnerCourseWithSession('2026-08-10', $this->teachingCampus->id);

        // 1) Draft payroll: appears ONLY on teachingCampus, NEVER on billingCampus
        $atTeaching = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/parttime-payroll?month=2026-08&branch_id={$this->teachingCampus->id}")
            ->assertOk();
        $this->assertCount(1, $atTeaching->json('teachers'));
        $this->assertSame($this->partTimeTeacher->id, (int) $atTeaching->json('teachers.0.teacher_id'));
        $this->assertSame(1, (int) $atTeaching->json('teachers.0.session_count'));

        $atBilling = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/parttime-payroll?month=2026-08&branch_id={$this->billingCampus->id}")
            ->assertOk();
        $this->assertCount(0, $atBilling->json('teachers'));

        // 2) Sessions detail endpoint matches the exact same campus split
        $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/parttime-payroll/{$this->partTimeTeacher->id}/sessions?month=2026-08&branch_id={$this->teachingCampus->id}")
            ->assertOk()
            ->assertJsonCount(1, 'sessions');
        $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/parttime-payroll/{$this->partTimeTeacher->id}/sessions?month=2026-08&branch_id={$this->billingCampus->id}")
            ->assertOk()
            ->assertJsonCount(0, 'sessions');

        // 3) Locking both campuses never double-counts the session (only teachingCampus locks a line)
        $this->withHeaders($this->headers())
            ->postJson('/api/v1/finance/parttime-payroll/lock', ['month' => '2026-08', 'branch_id' => $this->teachingCampus->id])
            ->assertOk();
        $this->withHeaders($this->headers())
            ->postJson('/api/v1/finance/parttime-payroll/lock', ['month' => '2026-08', 'branch_id' => $this->billingCampus->id])
            ->assertOk();
        $this->assertSame(1, PayrollRunLine::where('class_session_id', $session->id)->count());

        // 4) Billing/revenue/outstanding stays strictly on billingCampus!
        $revBilling = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/outstanding?branch_id={$this->billingCampus->id}")
            ->assertOk();
        $revTeaching = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/outstanding?branch_id={$this->teachingCampus->id}")
            ->assertOk();
        $this->assertContains($course->ID, array_column($revBilling->json(), 'class_id'));
        $this->assertNotContains($course->ID, array_column($revTeaching->json(), 'class_id'));
    }

    public function test_anomalies_unmarked_lessons_and_teacher_payroll_follow_teaching_campus(): void
    {
        // Unmarked ended lesson on partner course
        [, $courseUnmarked, $unmarkedSession] = $this->seedPartnerCourseWithSession('2026-08-11', $this->teachingCampus->id, '14:00:00', '16:00:00', false);
        // Status-mismatch anomaly (present sign-in while session Status is still 'scheduled') on partner course
        [, , $anomSession] = $this->seedPartnerCourseWithSession('2026-08-12', $this->teachingCampus->id, '16:00:00', '18:00:00', true);
        $anomSession->update(['Status' => 'scheduled']);

        // Approved learning record for teacherPayroll summary
        LearningRecord::create([
            'StudentClassID' => $courseUnmarked->ID, 'ClassSessionID' => $unmarkedSession->id,
            'TeacherID' => $this->partTimeTeacher->id, 'StudentID' => $courseUnmarked->StudentID,
            'SessionDate' => '2026-08-11', 'Content' => '課堂評量', 'Status' => 'approved', 'CreatedAt' => now(),
        ]);

        $teachingDraft = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/parttime-payroll?month=2026-08&branch_id={$this->teachingCampus->id}")
            ->assertOk();
        $billingDraft = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/parttime-payroll?month=2026-08&branch_id={$this->billingCampus->id}")
            ->assertOk();

        $this->assertContains($anomSession->id, array_column($teachingDraft->json('summary.anomalies') ?? [], 'class_session_id'));
        $this->assertContains($unmarkedSession->id, array_column($teachingDraft->json('summary.unmarked_lessons') ?? [], 'class_session_id'));
        $this->assertSame([], $billingDraft->json('summary.anomalies') ?? []);
        $this->assertSame([], $billingDraft->json('summary.unmarked_lessons') ?? []);

        $tpTeaching = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/teacher-payroll?branch_id={$this->teachingCampus->id}")
            ->assertOk()->json();
        $tpBilling = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/teacher-payroll?branch_id={$this->billingCampus->id}")
            ->assertOk()->json();
        $this->assertSame([$this->partTimeTeacher->id], array_column($tpTeaching, 'teacher_id'));
        $this->assertSame([], $tpBilling);
    }

    public function test_dry_run_comparison_command_reports_exact_before_and_after_deltas(): void
    {
        // One own-campus lesson (no change) + one partner-taught lesson (moves from billing to teaching)
        $this->seedPartnerCourseWithSession('2026-08-10', null, '14:00:00', '16:00:00', true);
        $this->seedPartnerCourseWithSession('2026-08-11', $this->teachingCampus->id, '18:00:00', '20:00:00', true);

        $exit = Artisan::call('payroll:compare-teaching-campus', ['--month' => '2026-08', '--json' => true]);
        $this->assertSame(0, $exit);
        $data = json_decode(trim(Artisan::output()), true);
        $this->assertSame(2, $data['total_sessions']);
        $this->assertSame(1, $data['moved_sessions']);
        $byCampus = collect($data['campuses'])->keyBy('campus_id');
        $this->assertSame(-1, $byCampus[$this->billingCampus->id]['delta_sessions']);
        $this->assertSame(1, $byCampus[$this->teachingCampus->id]['delta_sessions']);
    }

    public function test_existing_billing_campus_locked_snapshot_prevents_double_payroll_at_teaching_campus(): void
    {
        [, , $session] = $this->seedPartnerCourseWithSession('2026-08-15', $this->teachingCampus->id, '14:00:00', '16:00:00', true);

        // Simulate billing campus having locked 2026-08 BEFORE Phase 4 attribution change.
        $billingRun = \App\Models\PayrollRun::create([
            'branch_id' => $this->billingCampus->id, 'month' => '2026-08', 'status' => 'locked', 'locked_at' => now(),
        ]);
        \App\Models\PayrollMonthStatus::create([
            'branch_id' => $this->billingCampus->id, 'month' => '2026-08', 'status' => 'locked', 'current_run_id' => $billingRun->id,
        ]);
        PayrollRunLine::create([
            'run_id' => $billingRun->id, 'class_session_id' => $session->id, 'teacher_id' => $this->partTimeTeacher->id,
            'session_date' => '2026-08-15', 'hours' => 2, 'base_rate' => 500, 'effective_rate' => 500,
            'session_salary' => 1000, 'payload' => ['learning_record_id' => $session->id],
        ]);

        // Teaching campus draft must NOT include the already-locked billing-campus session.
        $teachingDraft = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/parttime-payroll?month=2026-08&branch_id={$this->teachingCampus->id}")
            ->assertOk();
        $this->assertSame([], $teachingDraft->json('teachers'));

        // Teaching campus locking 2026-08 must NOT create a second PayrollRunLine for the same session.
        $this->withHeaders($this->headers())
            ->postJson('/api/v1/finance/parttime-payroll/lock', ['month' => '2026-08', 'branch_id' => $this->teachingCampus->id])
            ->assertOk();
        $this->assertSame(1, PayrollRunLine::where('class_session_id', $session->id)->count());

        // Dry-run also pins the locked session to billing campus (0 moved, 1 locked_pinned).
        Artisan::call('payroll:compare-teaching-campus', ['--month' => '2026-08', '--json' => true]);
        $cmp = json_decode(trim(Artisan::output()), true);
        $this->assertSame(1, $cmp['total_sessions']);
        $this->assertSame(0, $cmp['moved_sessions']);
        $this->assertSame(1, $cmp['locked_pinned_sessions']);

        // Once billing campus reopens, the session moves cleanly to teaching campus draft!
        $billingRun->update(['status' => 'reopened']);
        $teachingDraftAfterReopen = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/parttime-payroll?month=2026-08&branch_id={$this->teachingCampus->id}")
            ->assertOk();
        // Teaching campus already locked above, so reopen teaching campus to verify draft sees it.
        \App\Models\PayrollMonthStatus::where('branch_id', $this->teachingCampus->id)->where('month', '2026-08')->update(['status' => 'draft', 'current_run_id' => null]);
        \App\Models\PayrollRun::where('branch_id', $this->teachingCampus->id)->where('month', '2026-08')->update(['status' => 'reopened']);
        $teachingDraftAfterReopen = $this->withHeaders($this->headers())
            ->getJson("/api/v1/finance/parttime-payroll?month=2026-08&branch_id={$this->teachingCampus->id}")
            ->assertOk();
        $this->assertSame([$this->partTimeTeacher->id], array_column($teachingDraftAfterReopen->json('teachers'), 'teacher_id'));
    }

    public function test_dry_run_excludes_full_time_and_conflicting_payees_and_resolves_substitute_part_time(): void
    {
        $fullTimeTeacher = User::create([
            'LoginName' => 'ft-payroll@example.com', 'PSW' => 'x', 'Name' => '正職老師', 'type' => 'T',
            'employment_type' => 'full_time', 'phone' => '0912345688', 'MustChangePassword' => false,
        ]);
        $secondPartTime = User::create([
            'LoginName' => 'pt2-payroll@example.com', 'PSW' => 'x', 'Name' => '兼職老師B', 'type' => 'T',
            'employment_type' => 'part_time', 'phone' => '0912345689', 'MustChangePassword' => false,
        ]);

        // 1) Full-time teacher session on partner course -> MUST be excluded from dry-run!
        $studentFt = Student::create(['name' => '正職學生', 'CampusID' => $this->billingCampus->id, 'ClassID' => 1, 'enable' => 1]);
        $courseFt = StudentClass::create([
            'StudentID' => $studentFt->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $fullTimeTeacher->id,
            'by1' => 0, 'TotalHours' => 2, 'StartDate' => '2026-08-01', 'Stop' => 0,
            'SessionCount' => 4, 'RemainingSessions' => 4, 'ScheduleMode' => 'count', 'ClassType' => 'one_on_one',
        ]);
        $courseFt->forceFill(['teaching_campus_id' => $this->teachingCampus->id])->save();
        $sessionFt = ClassSession::create([
            'StudentClassID' => $courseFt->ID, 'SessionDate' => '2026-08-16',
            'StartTime' => '14:00:00', 'EndTime' => '16:00:00', 'Status' => 'attended',
        ]);
        StudentSignIn::create([
            'StudentClassID' => $courseFt->ID, 'ClassSessionID' => $sessionFt->id, 'StudentID' => $studentFt->id,
            'TeacherID' => $fullTimeTeacher->id, 'CampusID' => $this->teachingCampus->id,
            'SignInDT' => '2026-08-16 14:00:00', 'MDT' => '2026-08-16 14:00:00', 'Status' => 'present', 'PersonType' => 'student',
        ]);

        // 2) Full-time contract course substituted by part-time teacher via Schedule -> MUST be included!
        $sessionSub = ClassSession::create([
            'StudentClassID' => $courseFt->ID, 'SessionDate' => '2026-08-17',
            'StartTime' => '14:00:00', 'EndTime' => '16:00:00', 'Status' => 'attended',
        ]);
        \App\Models\Schedule::create([
            'student_id' => $studentFt->id, 'student_course_id' => $courseFt->ID,
            'teacher_id' => $this->partTimeTeacher->id, 'branch_id' => $this->teachingCampus->id,
            'day_of_week' => 1, 'schedule_date' => '2026-08-17',
            'start_time' => '14:00:00', 'end_time' => '16:00:00', 'duration_hours' => 2,
            'class_type' => 'one_on_one', 'status' => 'scheduled', 'type' => 'normal', 'deduction' => 0,
        ]);
        StudentSignIn::create([
            'StudentClassID' => $courseFt->ID, 'ClassSessionID' => $sessionSub->id, 'StudentID' => $studentFt->id,
            'TeacherID' => $fullTimeTeacher->id, 'CampusID' => $this->teachingCampus->id,
            'SignInDT' => '2026-08-17 14:00:00', 'MDT' => '2026-08-17 14:00:00', 'Status' => 'present', 'PersonType' => 'student',
        ]);

        // 3) Part-time contract course substituted by full-time teacher -> MUST be excluded!
        [$studentSubFt, $courseSubFt, $sessionSubFt] = $this->seedPartnerCourseWithSession('2026-08-18', $this->teachingCampus->id, '14:00:00', '16:00:00', true);
        \App\Models\Schedule::create([
            'student_id' => $studentSubFt->id, 'student_course_id' => $courseSubFt->ID,
            'teacher_id' => $fullTimeTeacher->id, 'branch_id' => $this->teachingCampus->id,
            'day_of_week' => 2, 'schedule_date' => '2026-08-18',
            'start_time' => '14:00:00', 'end_time' => '16:00:00', 'duration_hours' => 2,
            'class_type' => 'one_on_one', 'status' => 'scheduled', 'type' => 'normal', 'deduction' => 0,
        ]);

        Artisan::call('payroll:compare-teaching-campus', ['--month' => '2026-08', '--json' => true]);
        $data = json_decode(trim(Artisan::output()), true);
        $this->assertSame(1, $data['total_sessions']);
        $this->assertSame(1, $data['moved_sessions']);
    }
}
