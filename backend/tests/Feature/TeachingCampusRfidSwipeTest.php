<?php

namespace Tests\Feature;

use App\Models\ApiClient;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\SystemSetting;
use App\Models\TempRfid;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #5776 Phase 3: student RFID sign-in at a partner teaching campus (both /api/v1/swipe-rfid and /api/v1/attendance/swipe).
 */
class TeachingCampusRfidSwipeTest extends TestCase
{
    use RefreshDatabase;

    private Campus $billingCampus;
    private Campus $partnerCampus;
    private Campus $foreignCampus;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-08-10 18:00:00', 'Asia/Taipei'));
        $this->billingCampus = $this->makeCampus('新莊測試', 'xz-p3', 'tok-xz');
        $this->partnerCampus = $this->makeCampus('新莊中平測試', 'xzjp-p3', 'tok-xzjp');
        $this->foreignCampus = $this->makeCampus('他校測試', 'foreign-p3', 'tok-foreign');
        SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode([[$this->billingCampus->id, $this->partnerCampus->id]]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeCampus(string $name, string $code, string $token): Campus
    {
        return Campus::create([
            'name' => $name, 'Token' => $token, 'code' => $code, 'Current' => 0,
            'LineNotifyID' => '', 'Client_ID' => '', 'Client_Secret' => '', 'LIFFID' => '', 'LIFF_URL' => '',
            'URL' => '', 'TelegramToken' => '', 'TelegramChatID' => '', 'TelegramURL' => '',
            'TeachLIFFID' => '', 'TeachLIFF_URL' => '',
        ]);
    }

    private function makeStudent(Campus $campus, string $rfid): Student
    {
        return Student::create([
            'name' => '跨校學生', 'CampusID' => $campus->id, 'ClassID' => 1,
            'RFID' => $rfid, 'enable' => 1,
        ]);
    }

    private function makeCourse(Student $student, ?int $teachingCampusId = null): StudentClass
    {
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 0,
            'TotalHours' => 2, 'StartDate' => '2026-08-01', 'Stop' => 0,
            'SessionCount' => 4, 'RemainingSessions' => 4, 'ScheduleMode' => 'count',
        ]);
        if ($teachingCampusId !== null) {
            $course->forceFill(['teaching_campus_id' => $teachingCampusId])->save();
        }

        return $course->fresh();
    }

    private function makeSession(StudentClass $course, string $start = '18:00:00', string $end = '20:00:00'): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-08-10',
            'StartTime' => $start,
            'EndTime' => $end,
            'Status' => 'scheduled',
        ]);
    }

    private function makeApiKey(Campus $campus, string $plainKey): void
    {
        ApiClient::create([
            'Name' => 'Reader ' . $campus->code,
            'CampusID' => $campus->id,
            'ApiKeyHash' => hash('sha256', $plainKey),
            'Purpose' => 'attendance_device',
            'Active' => 1,
        ]);
    }

    public function test_swipe_rfid_at_partner_teaching_campus_records_attendance_and_deducts_once(): void
    {
        $student = $this->makeStudent($this->billingCampus, 'CARD-P3-001');
        $partnerCourse = $this->makeCourse($student, $this->partnerCampus->id);
        $partnerSession = $this->makeSession($partnerCourse, '18:00:00', '19:30:00');
        // Second partner lesson + non-overlapping own-campus lesson both starting inside the 18:00..20:30 presence window.
        $partnerSecond = $this->makeSession($partnerCourse, '19:30:00', '20:00:00');
        $billingCourse = $this->makeCourse($student, null);
        $billingSession = $this->makeSession($billingCourse, '20:00:00', '21:00:00');

        // Seed a billing-campus LINE binding to verify partner reader payload never leaks it.
        if (DB::getSchemaBuilder()->hasTable('line_parent_bindings')) {
            DB::table('line_parent_bindings')->insert([
                'student_id' => $student->id,
                'campus_id' => $this->billingCampus->id,
                'line_user_id' => 'U_BILLING_ONLY_SECRET',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // 1) Sign in at partner campus reader -> 201, deducts once, CampusID = partnerCampus
        $res = $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-001']);
        $res->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('action', 'sign_in')
            ->assertJsonPath('class.id', $partnerCourse->ID)
            ->assertJsonPath('record.CampusID', $this->partnerCampus->id);
        $this->assertNotContains('U_BILLING_ONLY_SECRET', $res->json('student.LineIDs') ?? []);
        $this->assertSame(1, StudentSignIn::where('ClassSessionID', $partnerSession->id)->count());
        $this->assertSame(1, SessionDeductionLedger::where('class_session_id', $partnerSession->id)->count());
        $this->assertSame(3, (int) $partnerCourse->fresh()->RemainingSessions);
        $this->assertSame('attended', (string) $partnerSession->fresh()->Status);

        // 2) Duplicate swipe within 60s -> ignored, no extra deduction
        Carbon::setTestNow(Carbon::parse('2026-08-10 18:00:30', 'Asia/Taipei'));
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-001'])
            ->assertOk()
            ->assertJsonPath('action', 'duplicate_ignored');
        $this->assertSame(3, (int) $partnerCourse->fresh()->RemainingSessions);

        // 3) Sign out at 20:30 at partner campus -> backfills partnerSecond only, NEVER billingSession!
        Carbon::setTestNow(Carbon::parse('2026-08-10 20:30:00', 'Asia/Taipei'));
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-001'])
            ->assertOk()
            ->assertJsonPath('action', 'sign_out');
        $this->assertSame('attended', (string) $partnerSecond->fresh()->Status);
        $this->assertSame(2, (int) $partnerCourse->fresh()->RemainingSessions);
        $this->assertSame('scheduled', (string) $billingSession->fresh()->Status);
        $this->assertSame(4, (int) $billingCourse->fresh()->RemainingSessions);
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $billingSession->id)->count());
    }

    public function test_swipe_rfid_blocks_non_partner_campus_and_partner_without_matching_session(): void
    {
        $student = $this->makeStudent($this->billingCampus, 'CARD-P3-002');
        $partnerCourse = $this->makeCourse($student, $this->partnerCampus->id);
        // No session today at partner campus
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-002'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'no_partner_session');
        $this->assertSame(0, StudentSignIn::where('StudentID', $student->id)->count());
        $this->assertSame(0, TempRfid::where('CampusID', $this->partnerCampus->id)->count());
        $this->assertSame(4, (int) $partnerCourse->fresh()->RemainingSessions);

        // Non-partner campus returns 404 and never deducts
        $this->makeSession($partnerCourse, '18:00:00', '20:00:00');
        $this->withHeaders(['Authorization' => 'Bearer tok-foreign'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'foreign-p3', 'rfid' => 'CARD-P3-002'])
            ->assertStatus(404)
            ->assertJsonPath('error', 'rfid_not_found');
        $this->assertSame(0, StudentSignIn::where('StudentID', $student->id)->count());
        $this->assertSame(4, (int) $partnerCourse->fresh()->RemainingSessions);

        // Swiping at billing campus must NOT deduct the partner-campus lesson
        $this->withHeaders(['Authorization' => 'Bearer tok-xz'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xz-p3', 'rfid' => 'CARD-P3-002'])
            ->assertCreated()
            ->assertJsonPath('action', 'sign_in')
            ->assertJsonPath('class', null);
        $this->assertSame(4, (int) $partnerCourse->fresh()->RemainingSessions);
    }

    public function test_attendance_swipe_endpoint_allows_partner_teaching_campus_and_rejects_foreign(): void
    {
        $student = $this->makeStudent($this->billingCampus, 'CARD-P3-003');
        $partnerCourse = $this->makeCourse($student, $this->partnerCampus->id);
        $session = $this->makeSession($partnerCourse, '18:00:00', '20:00:00');
        $this->makeApiKey($this->partnerCampus, 'key-xzjp');
        $this->makeApiKey($this->foreignCampus, 'key-daan');

        // Foreign campus -> 202 campus_mismatch, zero deduction
        $this->withHeaders(['X-API-KEY' => 'key-daan'])
            ->postJson('/api/v1/attendance/swipe', ['RFID' => 'CARD-P3-003', 'SwipeAt' => '2026-08-10 18:00:00'])
            ->assertStatus(202)
            ->assertJsonPath('reason', 'campus_mismatch');
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $session->id)->count());
        $this->assertSame(4, (int) $partnerCourse->fresh()->RemainingSessions);

        // Partner teaching campus -> 201, 1 sign-in & 1 deduction
        $this->withHeaders(['X-API-KEY' => 'key-xzjp'])
            ->postJson('/api/v1/attendance/swipe', ['RFID' => 'CARD-P3-003', 'SwipeAt' => '2026-08-10 18:00:00'])
            ->assertCreated();
        $this->assertSame(1, StudentSignIn::where('ClassSessionID', $session->id)->count());
        $this->assertSame(3, (int) $partnerCourse->fresh()->RemainingSessions);
    }

    public function test_partner_swipe_does_not_deduct_after_course_moves_back_to_billing_campus(): void
    {
        $student = $this->makeStudent($this->billingCampus, 'CARD-P3-004');
        $course = $this->makeCourse($student, $this->partnerCampus->id);
        $session = $this->makeSession($course, '18:00:00', '20:00:00');
        $this->makeApiKey($this->partnerCampus, 'key-xzjp-2');

        // Course moved back to billing campus before swipe
        $course->forceFill(['teaching_campus_id' => null])->save();

        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-004'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'no_partner_session');
        $this->withHeaders(['X-API-KEY' => 'key-xzjp-2'])
            ->postJson('/api/v1/attendance/swipe', ['RFID' => 'CARD-P3-004', 'SwipeAt' => '2026-08-10 18:00:00'])
            ->assertStatus(202)
            ->assertJsonPath('reason', 'no_session');
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $session->id)->count());
        $this->assertSame(4, (int) $course->fresh()->RemainingSessions);
    }
}
