<?php

namespace Tests\Feature;

use App\Models\ApiClient;
use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\PendingSwipe;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLineBinding;
use App\Models\StudentSignIn;
use App\Models\SystemSetting;
use App\Models\TempRfid;
use App\Models\User;
use App\Models\UserCampus;
use App\Support\LineNotifySettings;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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
            'URL' => '', 'TelegramToken' => 'fake-campus-tg', 'TelegramChatID' => '', 'TelegramURL' => '',
            'TeachLIFFID' => '', 'TeachLIFF_URL' => '',
        ]);
    }

    private function makeStudent(Campus $campus, string $rfid, array $extra = []): Student
    {
        return Student::create(array_merge([
            'name' => '跨校學生', 'CampusID' => $campus->id, 'ClassID' => 1,
            'RFID' => $rfid, 'enable' => 1,
        ], $extra));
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

    private function makeSession(StudentClass $course, string $start = '18:00:00', string $end = '20:00:00', string $status = 'scheduled'): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-08-10',
            'StartTime' => $start,
            'EndTime' => $end,
            'Status' => $status,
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
        $student = $this->makeStudent($this->billingCampus, 'CARD-P3-001', [
            'TelegramID' => 'TG_SECRET_0', 'TelegramID1' => 'TG_SECRET_1', 'TelegramID2' => 'TG_SECRET_2',
        ]);
        $partnerCourse = $this->makeCourse($student, $this->partnerCampus->id);
        $partnerSession = $this->makeSession($partnerCourse, '18:00:00', '19:30:00');
        // Second partner lesson + non-overlapping own-campus lesson both starting inside the 18:00..20:30 presence window.
        $partnerSecond = $this->makeSession($partnerCourse, '19:30:00', '20:00:00');
        $billingCourse = $this->makeCourse($student, null);
        $billingSession = $this->makeSession($billingCourse, '20:00:00', '21:00:00');

        // Seed real verified LINE bindings on both campuses + enable swipe notifications to prove strict channel isolation.
        LineNotifySettings::set($this->billingCampus->id, ['swipe' => true]);
        LineNotifySettings::set($this->partnerCampus->id, ['swipe' => true]);
        StudentLineBinding::create([
            'student_id' => $student->id,
            'campus_id' => $this->billingCampus->id,
            'line_user_id' => 'U_BILLING_ONLY_SECRET',
            'bound_at' => now(),
            'verified_at' => now(),
        ]);
        StudentLineBinding::create([
            'student_id' => $student->id,
            'campus_id' => $this->partnerCampus->id,
            'line_user_id' => 'U_PARTNER_ALLOWED',
            'bound_at' => now(),
            'verified_at' => now(),
        ]);

        // 1) Sign in at partner campus reader -> 201, deducts once, CampusID = partnerCampus, billing LINE/Telegram suppressed
        $res = $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-001']);
        $res->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('action', 'sign_in')
            ->assertJsonPath('class.id', $partnerCourse->ID)
            ->assertJsonPath('record.CampusID', $this->partnerCampus->id)
            ->assertJsonPath('campus', ['TelegramToken' => null])
            ->assertJsonPath('student.TelegramID', null)
            ->assertJsonPath('student.TelegramID1', null)
            ->assertJsonPath('student.TelegramID2', null);
        $this->assertSame(['U_PARTNER_ALLOWED'], $res->json('student.LineIDs'));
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
            ->assertJsonPath('error', 'no_partner_session')
            ->assertJsonPath('campus', ['TelegramToken' => null]);
        $this->assertSame(0, StudentSignIn::where('StudentID', $student->id)->count());
        $this->assertSame('CARD-P3-002', TempRfid::where('CampusID', $this->partnerCampus->id)->value('RFID'));
        $this->assertSame(4, (int) $partnerCourse->fresh()->RemainingSessions);

        // Non-partner campus returns 404 and never deducts
        $this->makeSession($partnerCourse, '18:00:00', '20:00:00');
        $this->withHeaders(['Authorization' => 'Bearer tok-foreign'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'foreign-p3', 'rfid' => 'CARD-P3-002'])
            ->assertStatus(404)
            ->assertJsonPath('error', 'rfid_not_found')
            ->assertJsonPath('campus', ['TelegramToken' => null]);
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
            ->assertJsonPath('error', 'no_partner_session')
            ->assertJsonPath('campus', ['TelegramToken' => null]);
        $this->withHeaders(['X-API-KEY' => 'key-xzjp-2'])
            ->postJson('/api/v1/attendance/swipe', ['RFID' => 'CARD-P3-004', 'SwipeAt' => '2026-08-10 18:00:00'])
            ->assertStatus(202)
            ->assertJsonPath('reason', 'no_session');
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $session->id)->count());
        $this->assertSame(4, (int) $course->fresh()->RemainingSessions);
        $this->assertSame(0, PendingSwipe::where('CampusID', $this->partnerCampus->id)->count());
    }

    public function test_partner_director_cannot_match_pending_swipe_to_billing_only_course(): void
    {
        $student = $this->makeStudent($this->billingCampus, 'CARD-P3-005');
        $billingCourse = $this->makeCourse($student, null);
        $billingSession = $this->makeSession($billingCourse, '18:00:00', '20:00:00');
        $director = User::create([
            'LoginName' => 'dir_p3@example.com', 'PSW' => 'x', 'Name' => '中平主任', 'type' => 'A',
            'phone' => '0912345678', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['UserID' => $director->id, 'CampusID' => $this->partnerCampus->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        $pending = PendingSwipe::create([
            'RFID' => 'CARD-P3-005',
            'StudentID' => $student->id,
            'CampusID' => $this->partnerCampus->id,
            'SwipeAt' => '2026-08-10 18:00:00',
            'Reason' => 'no_session',
            'Status' => 'pending',
        ]);

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson("/api/v1/pending-swipes/{$pending->id}/match", [
                'StudentClassID' => $billingCourse->ID,
                'ClassSessionID' => $billingSession->id,
            ])
            ->assertForbidden();
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $billingSession->id)->count());
        $this->assertSame(4, (int) $billingCourse->fresh()->RemainingSessions);
    }

    public function test_voided_partner_open_signin_does_not_allow_signout_or_backfill(): void
    {
        $student = $this->makeStudent($this->billingCampus, 'CARD-P3-006');
        $partnerCourse = $this->makeCourse($student, $this->partnerCampus->id);
        $otherSession = $this->makeSession($partnerCourse, '19:00:00', '20:00:00');
        $voided = StudentSignIn::create([
            'StudentID' => $student->id, 'CampusID' => $this->partnerCampus->id,
            'SignInDT' => '2026-08-10 17:00:00', 'SignOutDT' => null, 'MDT' => '2026-08-10 17:00:00',
            'Status' => 'present', 'PersonType' => 'student', 'Memo' => 'swipe-rfid',
            'VoidedAt' => '2026-08-10 17:05:00',
        ]);

        // Swipe at 20:30 (outside otherSession window): voided open sign-in must NOT trigger sign-out or backfill!
        Carbon::setTestNow(Carbon::parse('2026-08-10 20:30:00', 'Asia/Taipei'));
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-006'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'no_partner_session')
            ->assertJsonPath('campus', ['TelegramToken' => null]);
        $this->assertNull($voided->fresh()->SignOutDT);
        $this->assertSame('scheduled', (string) $otherSession->fresh()->Status);
        $this->assertSame(4, (int) $partnerCourse->fresh()->RemainingSessions);
    }

    public function test_orphan_close_does_not_extend_billing_signout_using_partner_lesson(): void
    {
        $student = $this->makeStudent($this->billingCampus, 'CARD-P3-007');
        $billingCourse = $this->makeCourse($student, null);
        $billingFirst = $this->makeSession($billingCourse, '14:00:00', '15:00:00');
        $partnerCourse = $this->makeCourse($student, $this->partnerCampus->id);
        $partnerEvening = $this->makeSession($partnerCourse, '18:00:00', '20:00:00');

        // Student swiped in at billingCampus for 14:00-15:00 and forgot to swipe out.
        $orphan = StudentSignIn::create([
            'StudentClassID' => $billingCourse->ID, 'ClassSessionID' => $billingFirst->id,
            'StudentID' => $student->id, 'CampusID' => $this->billingCampus->id,
            'SignInDT' => '2026-08-10 14:00:00', 'SignOutDT' => null, 'MDT' => '2026-08-10 14:00:00',
            'Status' => 'present', 'PersonType' => 'student', 'Memo' => 'swipe-rfid', 'SessionDeducted' => true,
        ]);

        // CloseOrphanStudentSignIns must close at billing campus's last lesson (15:00), NOT partner's 20:00.
        Carbon::setTestNow(Carbon::parse('2026-08-11 02:00:00', 'Asia/Taipei'));
        Artisan::call('student-signin:close-orphans');
        $this->assertSame('2026-08-10 15:00:00', (string) $orphan->fresh()->SignOutDT);
        $this->assertSame('scheduled', (string) $partnerEvening->fresh()->Status);
        $this->assertSame(4, (int) $partnerCourse->fresh()->RemainingSessions);
    }

    public function test_partner_swipe_closes_prior_campus_open_signin_so_orphan_close_cannot_backfill_later_lessons(): void
    {
        $student = $this->makeStudent($this->billingCampus, 'CARD-P3-008');
        $billingCourse = $this->makeCourse($student, null);
        $billingMorning = $this->makeSession($billingCourse, '14:00:00', '15:00:00');
        $billingLaterSkipped = $this->makeSession($billingCourse, '19:00:00', '20:00:00');
        $partnerCourse = $this->makeCourse($student, $this->partnerCampus->id);
        $partnerSession = $this->makeSession($partnerCourse, '18:00:00', '19:00:00');

        // Student signed in at billing campus at 14:00 and forgot to swipe out.
        $priorOpen = StudentSignIn::create([
            'StudentClassID' => $billingCourse->ID, 'ClassSessionID' => $billingMorning->id,
            'StudentID' => $student->id, 'CampusID' => $this->billingCampus->id,
            'SignInDT' => '2026-08-10 14:00:00', 'SignOutDT' => null, 'MDT' => '2026-08-10 14:00:00',
            'Status' => 'present', 'PersonType' => 'student', 'Memo' => 'swipe-rfid', 'SessionDeducted' => true,
        ]);

        // Student arrives at partner campus at 18:00 for partnerSession -> closes priorOpen at 18:00.
        Carbon::setTestNow(Carbon::parse('2026-08-10 18:00:00', 'Asia/Taipei'));
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-008'])
            ->assertCreated()
            ->assertJsonPath('action', 'sign_in');
        $this->assertSame('2026-08-10 18:00:00', (string) $priorOpen->fresh()->SignOutDT);
        $this->assertSame('attended', (string) $partnerSession->fresh()->Status);

        // Next morning orphan close runs -> priorOpen is already closed, so billingLaterSkipped is NOT touched!
        Carbon::setTestNow(Carbon::parse('2026-08-11 02:00:00', 'Asia/Taipei'));
        Artisan::call('student-signin:close-orphans');
        $this->assertSame('scheduled', (string) $billingLaterSkipped->fresh()->Status);
        $this->assertSame(4, (int) $billingCourse->fresh()->RemainingSessions);
    }

    public function test_multi_partner_shared_rfid_resolves_unique_in_window_and_rejects_collision(): void
    {
        $secondPartner = $this->makeCampus('第二合作校', 'xz2-p3', 'tok-xz2');
        SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode([
            [$this->billingCampus->id, $this->partnerCampus->id],
            [$secondPartner->id, $this->partnerCampus->id],
        ]));
        $this->makeApiKey($this->partnerCampus, 'key-xzjp-multi');

        $studentA = $this->makeStudent($this->billingCampus, 'SHARED-RFID');
        $studentB = $this->makeStudent($secondPartner, 'SHARED-RFID');
        $courseA = $this->makeCourse($studentA, $this->partnerCampus->id);
        $courseB = $this->makeCourse($studentB, $this->partnerCampus->id);
        // A has morning class (10:00), B has evening class (18:00). At 18:00 only B is in-window -> must pick B!
        $this->makeSession($courseA, '10:00:00', '11:00:00');
        $sessionB = $this->makeSession($courseB, '18:00:00', '20:00:00');

        $this->withHeaders(['X-API-KEY' => 'key-xzjp-multi'])
            ->postJson('/api/v1/attendance/swipe', ['RFID' => 'SHARED-RFID', 'SwipeAt' => '2026-08-10 18:00:00'])
            ->assertCreated();
        $this->assertSame(1, StudentSignIn::where('ClassSessionID', $sessionB->id)->where('StudentID', $studentB->id)->count());
        $this->assertSame(4, (int) $courseA->fresh()->RemainingSessions);
        $this->assertSame(3, (int) $courseB->fresh()->RemainingSessions);

        // Now both A and B have in-window classes at 20:00 -> both endpoints must fail closed as ambiguous!
        $sessionA2 = $this->makeSession($courseA, '20:00:00', '21:00:00');
        $sessionB2 = $this->makeSession($courseB, '20:00:00', '21:00:00');
        Carbon::setTestNow(Carbon::parse('2026-08-10 20:00:00', 'Asia/Taipei'));
        $this->withHeaders(['X-API-KEY' => 'key-xzjp-multi'])
            ->postJson('/api/v1/attendance/swipe', ['RFID' => 'SHARED-RFID', 'SwipeAt' => '2026-08-10 20:00:00'])
            ->assertStatus(202)
            ->assertJsonPath('reason', 'ambiguous_student');
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'SHARED-RFID'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'ambiguous_partner_rfid')
            ->assertJsonPath('campus', ['TelegramToken' => null]);
        $this->assertSame(0, StudentSignIn::whereIn('ClassSessionID', [$sessionA2->id, $sessionB2->id])->count());
    }

    public function test_swipe_photo_succeeds_for_accepted_partner_swipe_and_rejects_unswiped(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $student = $this->makeStudent($this->billingCampus, 'CARD-P3-PHOTO');
        $partnerCourse = $this->makeCourse($student, $this->partnerCampus->id);
        $this->makeSession($partnerCourse, '18:00:00', '20:00:00');
        $fakePhoto = \Illuminate\Http\UploadedFile::fake()->image('swipe.jpg', 200, 200);

        // Before swiping at partner campus -> 404
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->post('/api/v1/swipe-photo', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-PHOTO', 'photo' => $fakePhoto])
            ->assertStatus(404);

        // Swipe in at partner campus -> then swipe-photo succeeds (200)
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-PHOTO'])
            ->assertCreated();
        $fakePhoto2 = \Illuminate\Http\UploadedFile::fake()->image('swipe2.jpg', 200, 200);
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->post('/api/v1/swipe-photo', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-P3-PHOTO', 'photo' => $fakePhoto2])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_shared_rfid_partner_photo_resolves_latest_swipe_after_earlier_student_signed_out(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $secondPartner = $this->makeCampus('第二合作校照片', 'xz2-photo', 'tok-xz2-photo');
        SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode([
            [$this->billingCampus->id, $this->partnerCampus->id],
            [$secondPartner->id, $this->partnerCampus->id],
        ]));
        $studentA = $this->makeStudent($this->billingCampus, 'PHOTO-SHARED');
        $studentB = $this->makeStudent($secondPartner, 'PHOTO-SHARED');
        $courseA = $this->makeCourse($studentA, $this->partnerCampus->id);
        $courseB = $this->makeCourse($studentB, $this->partnerCampus->id);
        $this->makeSession($courseA, '09:00:00', '11:00:00');
        $this->makeSession($courseB, '18:00:00', '20:00:00');

        // Morning student A signs in at 09:00 and signs out at 11:00.
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'Asia/Taipei'));
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'PHOTO-SHARED'])
            ->assertCreated();
        Carbon::setTestNow(Carbon::parse('2026-08-10 11:00:00', 'Asia/Taipei'));
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'PHOTO-SHARED'])
            ->assertOk()
            ->assertJsonPath('action', 'sign_out');

        // Evening student B signs in at 18:00 -> photo upload must resolve to B (not fail 404).
        Carbon::setTestNow(Carbon::parse('2026-08-10 18:00:00', 'Asia/Taipei'));
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'PHOTO-SHARED'])
            ->assertCreated()
            ->assertJsonPath('student.id', $studentB->id);

        $this->mock(\App\Services\Line\SwipePhotoDelivery::class, function ($mock) use ($studentB) {
            $mock->shouldReceive('fitForFlex')->once()->andReturn('1:1');
            $mock->shouldReceive('pushToParents')
                ->once()
                ->withArgs(fn ($s) => (int) $s->id === (int) $studentB->id)
                ->andReturn(1);
        });

        $fakePhoto = \Illuminate\Http\UploadedFile::fake()->image('evening.jpg', 200, 200);
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->post('/api/v1/swipe-photo', ['branch_code' => 'xzjp-p3', 'rfid' => 'PHOTO-SHARED', 'photo' => $fakePhoto])
            ->assertOk()
            ->assertJsonPath('sent', 1);
    }

    public function test_disabled_partner_student_with_active_course_is_rejected_on_attendance_swipe(): void
    {
        $this->makeApiKey($this->partnerCampus, 'key-xzjp-disabled');
        $student = $this->makeStudent($this->billingCampus, 'CARD-DIS-P3');
        $course = $this->makeCourse($student, $this->partnerCampus->id);
        $session = $this->makeSession($course, '18:00:00', '20:00:00');
        $student->update(['enable' => 0]);

        $this->withHeaders(['X-API-KEY' => 'key-xzjp-disabled'])
            ->postJson('/api/v1/attendance/swipe', ['RFID' => 'CARD-DIS-P3', 'SwipeAt' => '2026-08-10 18:00:00'])
            ->assertStatus(202)
            ->assertJsonPath('reason', 'student_not_found');

        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $session->id)->count());
        $this->assertSame(4, (int) $course->fresh()->RemainingSessions);
        $this->assertNull(PendingSwipe::where('RFID', 'CARD-DIS-P3')->value('StudentID'));
    }

    public function test_shared_rfid_with_one_session_ambiguous_and_one_matched_partner_student_fails_closed(): void
    {
        $secondPartner = $this->makeCampus('第二合作校歧義', 'xz2-amb', 'tok-xz2-amb');
        SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode([
            [$this->billingCampus->id, $this->partnerCampus->id],
            [$secondPartner->id, $this->partnerCampus->id],
        ]));
        $this->makeApiKey($this->partnerCampus, 'key-xzjp-amb');

        $studentA = $this->makeStudent($this->billingCampus, 'CARD-AMB-P3');
        $studentB = $this->makeStudent($secondPartner, 'CARD-AMB-P3');
        $courseA = $this->makeCourse($studentA, $this->partnerCampus->id);
        $courseB = $this->makeCourse($studentB, $this->partnerCampus->id);
        // Student A has two equidistant in-window sessions (17:30 and 18:30 -> matchClosestSession = 'ambiguous');
        // Student B has one session at 18:00 ('matched'). At 18:00 BOTH students are in-window -> must fail closed!
        $this->makeSession($courseA, '17:30:00', '18:00:00');
        $this->makeSession($courseA, '18:30:00', '19:30:00');
        $sessionB = $this->makeSession($courseB, '18:00:00', '20:00:00');

        $this->withHeaders(['X-API-KEY' => 'key-xzjp-amb'])
            ->postJson('/api/v1/attendance/swipe', ['RFID' => 'CARD-AMB-P3', 'SwipeAt' => '2026-08-10 18:00:00'])
            ->assertStatus(202)
            ->assertJsonPath('reason', 'ambiguous_student');

        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $sessionB->id)->count());
        $this->assertSame(4, (int) $courseA->fresh()->RemainingSessions);
        $this->assertSame(4, (int) $courseB->fresh()->RemainingSessions);
    }

    public function test_photo_ignores_derived_backfill_collision_ignores_cancelled_and_temp_rfid_captured_on_no_partner_session(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $secondPartner = $this->makeCampus('第二合作校回補', 'xz2-bf', 'tok-xz2-bf');
        SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode([
            [$this->billingCampus->id, $this->partnerCampus->id],
            [$secondPartner->id, $this->partnerCampus->id],
        ]));
        $this->makeApiKey($this->partnerCampus, 'key-xzjp-bf');

        // 1) TempRfid captured even when partner student has no eligible session at reader campus
        $noLessonStudent = $this->makeStudent($this->billingCampus, 'CARD-TMP-P3');
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-TMP-P3'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'no_partner_session')
            ->assertJsonPath('campus', ['TelegramToken' => null]);
        $this->assertSame('CARD-TMP-P3', \App\Models\TempRfid::where('CampusID', $this->partnerCampus->id)->value('RFID'));

        // 2) Cancelled/leave session for A does not block B on /attendance/swipe, and derived presence-window
        //    backfill for A with later SignOutDT does not hijack B's photo upload.
        $studentA = $this->makeStudent($this->billingCampus, 'CARD-BF-P3');
        $studentB = $this->makeStudent($secondPartner, 'CARD-BF-P3');
        $courseA = $this->makeCourse($studentA, $this->partnerCampus->id);
        $courseB = $this->makeCourse($studentB, $this->partnerCampus->id);
        $cancelledA = $this->makeSession($courseA, '11:15:00', '12:15:00', 'cancelled');
        $backfilledA = $this->makeSession($courseA, '10:00:00', '11:30:00', 'attended');
        $sessionB = $this->makeSession($courseB, '11:15:00', '12:15:00');
        StudentSignIn::create([
            'StudentClassID' => $courseA->ID, 'ClassSessionID' => $backfilledA->id, 'StudentID' => $studentA->id,
            'CampusID' => $this->partnerCampus->id, 'SignInDT' => '2026-08-10 10:00:00',
            'SignOutDT' => '2026-08-10 11:30:00', 'MDT' => '2026-08-10 11:00:00',
            'Status' => 'present', 'PersonType' => 'student', 'Memo' => 'presence-window', 'SessionDeducted' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-08-10 11:15:00', 'Asia/Taipei'));
        $this->withHeaders(['X-API-KEY' => 'key-xzjp-bf'])
            ->postJson('/api/v1/attendance/swipe', ['RFID' => 'CARD-BF-P3', 'SwipeAt' => '2026-08-10 11:15:00'])
            ->assertCreated();
        $this->assertSame(1, StudentSignIn::where('ClassSessionID', $sessionB->id)->where('StudentID', $studentB->id)->count());
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $cancelledA->id)->count());

        $this->mock(\App\Services\Line\SwipePhotoDelivery::class, function ($mock) use ($studentB) {
            $mock->shouldReceive('fitForFlex')->once()->andReturn('1:1');
            $mock->shouldReceive('pushToParents')
                ->once()
                ->withArgs(fn ($s) => (int) $s->id === (int) $studentB->id)
                ->andReturn(1);
        });
        $fakePhoto = \Illuminate\Http\UploadedFile::fake()->image('bf.jpg', 200, 200);
        $this->withHeaders(['Authorization' => 'Bearer tok-xzjp'])
            ->post('/api/v1/swipe-photo', ['branch_code' => 'xzjp-p3', 'rfid' => 'CARD-BF-P3', 'photo' => $fakePhoto])
            ->assertOk()
            ->assertJsonPath('sent', 1);
    }

    public function test_presence_window_backfill_records_closed_course_makeup_on_signout(): void
    {
        $student = $this->makeStudent($this->billingCampus, 'CARD-MAKEUP-BF');
        $completed = $this->makeCourse($student, null);
        $completed->update([
            'Stop' => 1,
            'closed_reason' => 'completed',
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'UsedSessions' => 3,
            'RemainingSessions' => 1,
        ]);
        $makeup = ClassSession::create([
            'StudentClassID' => $completed->ID,
            'SessionDate' => '2026-08-10',
            'StartTime' => '15:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'scheduled',
            'Note' => '系統加課',
        ]);
        // Non-makeup stopped course row in the same presence window (non-overlapping slot) must still be skipped.
        $paused = $this->makeCourse($student, null);
        $paused->update(['Stop' => 1, 'closed_reason' => null]);
        $pausedSession = $this->makeSession($paused, '17:00:00', '18:00:00');

        // Student arrives early at 14:00 (>30 min before the 15:00 makeup) and signs in on campus.
        Carbon::setTestNow(Carbon::parse('2026-08-10 14:00:00', 'Asia/Taipei'));
        $this->withHeaders(['Authorization' => 'Bearer tok-tpda'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'tpda-p3', 'rfid' => 'CARD-MAKEUP-BF'])
            ->assertCreated()
            ->assertJsonPath('action', 'sign_in');
        $this->assertSame('scheduled', (string) $makeup->fresh()->Status);

        // Student swipes out at 18:05 after both windows -> presence-window backfill must record only the makeup.
        Carbon::setTestNow(Carbon::parse('2026-08-10 18:05:00', 'Asia/Taipei'));
        $this->withHeaders(['Authorization' => 'Bearer tok-tpda'])
            ->postJson('/api/v1/swipe-rfid', ['branch_code' => 'tpda-p3', 'rfid' => 'CARD-MAKEUP-BF'])
            ->assertOk()
            ->assertJsonPath('action', 'sign_out');

        $this->assertSame('attended', (string) $makeup->fresh()->Status);
        $this->assertSame(1, StudentSignIn::where('ClassSessionID', $makeup->id)->where('Memo', 'presence-window')->count());
        $this->assertSame(0, (int) $completed->fresh()->RemainingSessions);
        $this->assertSame('scheduled', (string) $pausedSession->fresh()->Status);
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $pausedSession->id)->count());
    }
}
