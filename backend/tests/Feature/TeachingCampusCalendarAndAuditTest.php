<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserCampus;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #5776 Phase 5: calendar visibility at teaching campus (even when room_id is null)
 * and nightly read-only integrity audit across all 4 Design R4 invariants.
 */
class TeachingCampusCalendarAndAuditTest extends TestCase
{
    use RefreshDatabase;

    private Campus $billingCampus;
    private Campus $teachingCampus;
    private Campus $foreignCampus;
    private string $superToken;
    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'Asia/Taipei'));
        $this->billingCampus = $this->makeCampus('新莊行事曆', 'xz-cal');
        $this->teachingCampus = $this->makeCampus('中平行事曆', 'xzjp-cal');
        $this->foreignCampus = $this->makeCampus('他校行事曆', 'for-cal');
        SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode([[$this->billingCampus->id, $this->teachingCampus->id]]));

        $admin = User::create([
            'LoginName' => 'super-cal-p5@example.com', 'PSW' => 'x', 'Name' => '超管', 'type' => 'S',
            'phone' => '0912345611', 'MustChangePassword' => false,
        ]);
        $this->superToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $admin->id, 'token' => $this->superToken, 'expires_at' => now()->addDay()]);

        $this->teacher = User::create([
            'LoginName' => 'teacher-cal-p5@example.com', 'PSW' => 'x', 'Name' => '老師甲', 'type' => 'T',
            'phone' => '0912345612', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['UserID' => $this->teacher->id, 'CampusID' => $this->teachingCampus->id, 'Admin' => 0, 'Approved' => 1]);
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

    public function test_partner_course_without_room_appears_on_teaching_campus_calendar_only(): void
    {
        $student = Student::create([
            'name' => '跨校行事曆生', 'CampusID' => $this->billingCampus->id, 'ClassID' => 1, 'enable' => 1,
        ]);
        $partnerCourse = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id,
            'by1' => 0, 'TotalHours' => 2, 'StartDate' => '2026-08-01', 'Stop' => 0,
            'SessionCount' => 4, 'RemainingSessions' => 4, 'ScheduleMode' => 'count', 'room_id' => null,
        ]);
        $partnerCourse->forceFill(['teaching_campus_id' => $this->teachingCampus->id])->save();
        $partnerSession = ClassSession::create([
            'StudentClassID' => $partnerCourse->ID, 'SessionDate' => '2026-08-12',
            'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'scheduled',
        ]);

        $ownCourse = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id,
            'by1' => 0, 'TotalHours' => 2, 'StartDate' => '2026-08-01', 'Stop' => 0,
            'SessionCount' => 4, 'RemainingSessions' => 4, 'ScheduleMode' => 'count', 'room_id' => null,
        ]);
        $ownSession = ClassSession::create([
            'StudentClassID' => $ownCourse->ID, 'SessionDate' => '2026-08-13',
            'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'scheduled',
        ]);

        $headers = ['Authorization' => 'Bearer ' . $this->superToken, 'Accept' => 'application/json'];
        $teachingRows = $this->withHeaders($headers)
            ->getJson("/api/v1/class-sessions?branch_id={$this->teachingCampus->id}&start=2026-08-10&end=2026-08-16")
            ->assertOk()->json('data') ?? $this->withHeaders($headers)
            ->getJson("/api/v1/class-sessions?branch_id={$this->teachingCampus->id}&start=2026-08-10&end=2026-08-16")
            ->assertOk()->json();
        $billingRows = $this->withHeaders($headers)
            ->getJson("/api/v1/class-sessions?branch_id={$this->billingCampus->id}&start=2026-08-10&end=2026-08-16")
            ->assertOk()->json('data') ?? $this->withHeaders($headers)
            ->getJson("/api/v1/class-sessions?branch_id={$this->billingCampus->id}&start=2026-08-10&end=2026-08-16")
            ->assertOk()->json();

        $this->assertContains($partnerSession->id, array_column($teachingRows, 'id'));
        $this->assertNotContains($ownSession->id, array_column($teachingRows, 'id'));
        $this->assertContains($ownSession->id, array_column($billingRows, 'id'));
        $this->assertNotContains($partnerSession->id, array_column($billingRows, 'id'));
        $matched = collect($teachingRows)->firstWhere('id', $partnerSession->id);
        $this->assertSame($this->teachingCampus->id, $matched['teaching_campus_id'] ?? null);

        // Explicit contract-detail load (`student_class_id`) preserves billing-campus access to partner sessions.
        $detailRes = $this->withHeaders($headers)
            ->getJson("/api/v1/class-sessions?branch_id={$this->billingCampus->id}&student_class_id={$partnerCourse->ID}")
            ->assertOk();
        $detailRows = $detailRes->json('data') ?? $detailRes->json();
        $this->assertContains($partnerSession->id, array_column($detailRows, 'id'));
    }

    /** #5855: campuses of one site share rooms; a course in the other campus's room stays on the student's campus lists. */
    public function test_a_course_in_a_same_site_room_stays_on_the_students_campus(): void
    {
        config(['perfflags.clash_exempt_campus_pairs' => $this->billingCampus->id . '-' . $this->teachingCampus->id]);
        $student = Student::create(['name' => '同地點學生', 'CampusID' => $this->billingCampus->id, 'ClassID' => 1, 'enable' => 1]);
        $session = function (int $roomCampusId, string $date) use ($student): ClassSession {
            $room = \App\Models\Room::create(['name' => '教室' . $roomCampusId, 'campus_id' => $roomCampusId, 'capacity' => 4, 'is_active' => true]);
            $course = StudentClass::create([
                'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id,
                'by1' => 0, 'TotalHours' => 2, 'StartDate' => '2026-08-01', 'Stop' => 0,
                'SessionCount' => 4, 'RemainingSessions' => 4, 'ScheduleMode' => 'count', 'room_id' => $room->id,
            ]);

            return ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'scheduled',
            ]);
        };
        $sameSite = $session($this->teachingCampus->id, '2026-08-12');
        $elsewhere = $session($this->foreignCampus->id, '2026-08-13');

        $headers = ['Authorization' => 'Bearer ' . $this->superToken, 'Accept' => 'application/json'];
        $ids = function (Campus $campus) use ($headers): array {
            $res = $this->withHeaders($headers)
                ->getJson("/api/v1/class-sessions?branch_id={$campus->id}&start=2026-08-10&end=2026-08-16")->assertOk();

            return array_column($res->json('data') ?? $res->json(), 'id');
        };
        $courseIds = fn (Campus $campus): array => array_map('intval', array_column(
            $this->withHeaders($headers)->getJson("/api/v1/student-classes?branch_id={$campus->id}")->assertOk()->json('data'),
            'ID'
        ));

        $this->assertContains($sameSite->id, $ids($this->billingCampus));
        $this->assertNotContains($sameSite->id, $ids($this->teachingCampus));
        $this->assertContains($elsewhere->id, $ids($this->foreignCampus), 'a room outside the site still decides the campus');
        $this->assertNotContains($elsewhere->id, $ids($this->billingCampus));
        $this->assertContains((int) $sameSite->StudentClassID, $courseIds($this->billingCampus));
        $this->assertNotContains((int) $sameSite->StudentClassID, $courseIds($this->teachingCampus));
    }

    public function test_nightly_audit_command_passes_when_clean_and_reports_all_four_violations(): void
    {
        $student = Student::create([
            'name' => '稽核生', 'CampusID' => $this->billingCampus->id, 'ClassID' => 1, 'enable' => 1,
        ]);
        $validRoomId = DB::table('rooms')->insertGetId([
            'campus_id' => $this->teachingCampus->id, 'name' => '中平教室1', 'capacity' => 6,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $validCourse = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id,
            'by1' => 0, 'TotalHours' => 2, 'StartDate' => '2026-08-01', 'Stop' => 0,
            'SessionCount' => 4, 'RemainingSessions' => 4, 'ScheduleMode' => 'count', 'room_id' => $validRoomId,
        ]);
        $validCourse->forceFill(['teaching_campus_id' => $this->teachingCampus->id])->save();

        // 1) Clean state -> exit 0
        $this->assertSame(0, Artisan::call('teaching-campus:audit', ['--json' => true, '--fail-on-findings' => true]));
        $clean = json_decode(trim(Artisan::output()), true);
        $this->assertTrue($clean['ok']);
        $this->assertSame(0, $clean['total_findings']);

        // 2) Seed all 4 violations
        $unboundTeacher = User::create([
            'LoginName' => 'unbound-p5@example.com', 'PSW' => 'x', 'Name' => '未綁定老師', 'type' => 'T',
            'phone' => '0912345613', 'MustChangePassword' => false,
        ]);
        $wrongRoomId = DB::table('rooms')->insertGetId([
            'campus_id' => $this->billingCampus->id, 'name' => '新莊教室1', 'capacity' => 6,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $brokenCourse = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $unboundTeacher->id,
            'by1' => 0, 'TotalHours' => 2, 'StartDate' => '2026-08-01', 'Stop' => 0,
            'SessionCount' => 4, 'RemainingSessions' => 4, 'ScheduleMode' => 'count', 'room_id' => $wrongRoomId,
        ]);
        // foreignCampus is NOT a partner, wrongRoomId is on billingCampus, unboundTeacher is NOT bound to foreignCampus
        $brokenCourse->forceFill(['teaching_campus_id' => $this->foreignCampus->id])->save();

        $doubleSession = ClassSession::create([
            'StudentClassID' => $validCourse->ID, 'SessionDate' => '2026-08-14',
            'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'attended',
        ]);
        $runA = PayrollRun::create(['branch_id' => $this->billingCampus->id, 'month' => '2026-08', 'status' => 'locked', 'locked_at' => now()]);
        $runB = PayrollRun::create(['branch_id' => $this->teachingCampus->id, 'month' => '2026-08', 'status' => 'locked', 'locked_at' => now()]);
        PayrollRunLine::create(['run_id' => $runA->id, 'class_session_id' => $doubleSession->id, 'teacher_id' => $this->teacher->id, 'hours' => 2, 'base_rate' => 500, 'effective_rate' => 500, 'session_salary' => 1000, 'payload' => []]);
        PayrollRunLine::create(['run_id' => $runB->id, 'class_session_id' => $doubleSession->id, 'teacher_id' => $this->teacher->id, 'hours' => 2, 'base_rate' => 500, 'effective_rate' => 500, 'session_salary' => 1000, 'payload' => []]);

        $this->assertSame(1, Artisan::call('teaching-campus:audit', ['--json' => true, '--fail-on-findings' => true]));
        $report = json_decode(trim(Artisan::output()), true);
        $this->assertFalse($report['ok']);
        $this->assertSame([$brokenCourse->ID], $report['unpartnered_courses']['ids']);
        $this->assertSame([$brokenCourse->ID], $report['room_campus_mismatch']['ids']);
        $this->assertSame([$brokenCourse->ID], $report['teacher_unbound_at_teaching_campus']['ids']);
        $this->assertSame([$doubleSession->id], $report['double_payroll_sessions']['ids']);
    }

    public function test_calendar_course_index_and_nightly_scheduler_align_with_teaching_campus(): void
    {
        $student = Student::create([
            'name' => '行事曆模板學生', 'CampusID' => $this->billingCampus->id, 'ClassID' => 1, 'enable' => 1,
            'Phone' => '0988111222', 'TelegramID' => 'tg-secret-11', 'RFID' => 'RFID-SECRET-11',
        ]);
        $package = \App\Models\CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => $this->billingCampus->id, 'name' => '共享方案',
            'billing_mode' => 'count', 'total_sessions' => 8, 'remaining_sessions' => 8,
            'rate' => 1250, 'rate_unit' => 'session', 'paid' => true, 'paid_at' => '2026-08-01', 'enabled' => true,
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id,
            'by1' => 0, 'TotalHours' => 2, 'StartDate' => '2026-08-01', 'Stop' => 0, 'Rate' => 900, 'Charge' => 3600,
            'SessionCount' => 4, 'RemainingSessions' => 4, 'ScheduleMode' => 'monthly', 'room_id' => null,
            'PackageID' => $package->id,
        ]);
        $course->forceFill(['teaching_campus_id' => $this->teachingCampus->id])->save();
        $this->assertSame($package->id, (int) $course->fresh()->PackageID);

        // Teaching-campus director sees the roomless partner course when querying branch_id=teachingCampus;
        // billing-campus query branch_id=billingCampus does NOT return it (preventing ghost template occurrences).
        $teachingDirector = User::create([
            'LoginName' => 'dir-teach-p5@example.com', 'PSW' => 'x', 'Name' => '中平主任', 'type' => 'A',
            'phone' => '0912345614', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['UserID' => $teachingDirector->id, 'CampusID' => $this->teachingCampus->id, 'Admin' => 1, 'Approved' => 1]);
        $teachToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $teachingDirector->id, 'token' => $teachToken, 'expires_at' => now()->addDay()]);

        // Calendar window requests (`start` + `end`) filter by teaching_campus_id:
        $resTeaching = $this->withHeaders(['Authorization' => 'Bearer ' . $teachToken])
            ->getJson("/api/v1/student-classes?branch_id={$this->teachingCampus->id}&start=2026-08-10&end=2026-08-16")
            ->assertOk();
        $teachingRows = $resTeaching->json('data') ?? $resTeaching->json();
        $this->assertContains($course->ID, array_column($teachingRows, 'ID'));
        $partnerRow = collect($teachingRows)->firstWhere('ID', $course->ID);
        $this->assertNull($partnerRow['Charge'] ?? null);
        $this->assertNull($partnerRow['Rate'] ?? null);
        $this->assertNull($partnerRow['rate_per_30min'] ?? null);
        $this->assertNull($partnerRow['PayDate'] ?? null);
        $this->assertNull($partnerRow['Disconunt'] ?? null);
        $this->assertNull($partnerRow['current_unit_price_unit'] ?? null);
        $this->assertNull($partnerRow['billing_verdict'] ?? null);
        $this->assertNull($partnerRow['latest_payment_summary'] ?? null);
        $this->assertArrayNotHasKey('pricing_snapshot', $partnerRow);
        $this->assertArrayNotHasKey('settlement_snapshot', $partnerRow);
        $this->assertArrayNotHasKey('course_package', $partnerRow);
        $this->assertArrayNotHasKey('coursePackage', $partnerRow);
        $this->assertStringNotContainsString('1250', (string) json_encode($partnerRow));
        $this->assertArrayNotHasKey('Phone', $partnerRow['student'] ?? []);
        $this->assertArrayNotHasKey('TelegramID', $partnerRow['student'] ?? []);
        $this->assertArrayNotHasKey('RFID', $partnerRow['student'] ?? []);
        $this->assertSame('行事曆模板學生', $partnerRow['student']['name'] ?? null);

        // ClassSession read for teaching-campus-only director also redacts billing-campus session_charge & contract_rate.
        $partnerSession = ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => '2026-08-12',
            'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'scheduled', 'session_charge' => 900,
        ]);
        $csRes = $this->withHeaders(['Authorization' => 'Bearer ' . $teachToken])
            ->getJson("/api/v1/class-sessions?branch_id={$this->teachingCampus->id}&start=2026-08-10&end=2026-08-16")
            ->assertOk();
        $csRows = $csRes->json('data') ?? $csRes->json();
        $csRow = collect($csRows)->firstWhere('id', $partnerSession->id);
        $this->assertNotNull($csRow);
        $this->assertNull($csRow['session_charge'] ?? null);
        $this->assertNull($csRow['contract_rate'] ?? null);
        $this->assertNull($csRow['contract_rate_unit'] ?? null);

        $resBillingCalendar = $this->withHeaders(['Authorization' => 'Bearer ' . $this->superToken])
            ->getJson("/api/v1/student-classes?branch_id={$this->billingCampus->id}&start=2026-08-10&end=2026-08-16")
            ->assertOk();
        $billingCalRows = $resBillingCalendar->json('data') ?? $resBillingCalendar->json();
        $this->assertNotContains($course->ID, array_column($billingCalRows, 'ID'));

        // CourseManagement list (`branch_id` + `page_by=student`, without calendar window) still shows billing-campus contract:
        $resCourseMgmt = $this->withHeaders(['Authorization' => 'Bearer ' . $this->superToken])
            ->getJson("/api/v1/student-classes?branch_id={$this->billingCampus->id}&page_by=student")
            ->assertOk();
        $mgmtRows = $resCourseMgmt->json('data') ?? $resCourseMgmt->json();
        $this->assertContains($course->ID, array_column($mgmtRows, 'ID'));

        // Nightly audit job is registered in SchedulerEvidence and Kernel schedule.
        $this->assertArrayHasKey('teaching-campus-audit', \App\Support\SchedulerEvidence::jobs());
        $events = app(\Illuminate\Console\Scheduling\Schedule::class)->events();
        $commands = array_map(fn ($e) => (string) $e->command, $events);
        $this->assertTrue(
            collect($commands)->contains(fn ($c) => str_contains($c, 'teaching-campus:audit')),
            'teaching-campus:audit must be scheduled in Console Kernel'
        );
    }
}
