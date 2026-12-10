<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\Notification;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * #2809 — Founder 2026-09-29: swipe == teacher marking 已上 (incl. deduction).
 * Hardens four edge cases of that policy. Never run against a real DB.
 */
class SwipeRfidHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::today()->setTime(10, 0));
        $this->campus = Campus::create([
            'name' => 'HardenCampus', 'Token' => 'harden-token', 'code' => 'harden', 'Current' => 0,
            'LineNotifyID' => '', 'Client_ID' => '', 'Client_Secret' => '', 'LIFFID' => '', 'LIFF_URL' => '',
            'URL' => '', 'TelegramToken' => '', 'TelegramChatID' => '', 'TelegramURL' => '',
            'TeachLIFFID' => '', 'TeachLIFF_URL' => '',
        ]);
    }

    protected function tearDown(): void
    {
        SessionDeductionLedger::flushEventListeners();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function student(): Student
    {
        static $n = 0;
        $n++;

        return Student::create([
            'name' => "Harden{$n}", 'CampusID' => $this->campus->id, 'ClassID' => 1,
            'RFID' => "HARDEN-{$n}", 'enable' => 1,
        ]);
    }

    private function studentClass(int $studentId, array $attrs = []): StudentClass
    {
        return StudentClass::create(array_merge([
            'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 0,
            'TotalHours' => 2, 'StartDate' => now()->subYear(), 'Stop' => 0, 'SessionCount' => 10,
            'ScheduleMode' => 'count',
        ], $attrs));
    }

    private function mkSession(int $scId, string $date, string $start, string $end, string $status = 'scheduled'): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $scId, 'SessionDate' => $date, 'StartTime' => $start,
            'EndTime' => $end, 'Status' => $status,
        ]);
    }

    private function swipe(string $rfid)
    {
        return $this->postJson('/api/v1/swipe-rfid', [
            'branch_code' => (string) $this->campus->id, 'rfid' => $rfid,
        ], ['Authorization' => 'Bearer harden-token']);
    }

    private function orphan(Student $s, string $signInDT): StudentSignIn
    {
        return StudentSignIn::create([
            'StudentID' => $s->id, 'Memo' => 'self_study', 'SignInDT' => $signInDT, 'SignOutDT' => null,
            'MDT' => $signInDT, 'Status' => 'present', 'CampusID' => $this->campus->id,
            'PersonType' => 'student', 'SessionDeducted' => false,
        ]);
    }

    // ── Fix 1 ────────────────────────────────────────────────────────────

    public function test_weekly_schedule_without_class_session_is_not_deducted(): void
    {
        $student = $this->student();
        $sc = $this->studentClass($student->id, [
            'week1' => now()->dayOfWeek, 'time1' => now()->format('H:i:s'),
        ]);

        $this->swipe($student->RFID)->assertCreated()->assertJsonPath('action', 'sign_in');

        $signIn = StudentSignIn::where('StudentID', $student->id)->firstOrFail();
        $this->assertSame('self_study', $signIn->Memo);
        $this->assertNull($signIn->StudentClassID);
        $this->assertNull($signIn->ClassSessionID);
        $this->assertFalse((bool) $signIn->SessionDeducted);
        $this->assertSame(0, SessionDeductionLedger::where('student_class_id', $sc->ID)->count());
    }

    // ── Fix 2 ────────────────────────────────────────────────────────────

    public function test_orphan_close_backfills_later_consecutive_sessions_once(): void
    {
        $student = $this->student();
        $sc = $this->studentClass($student->id);
        $yesterday = now()->subDay()->toDateString();
        $this->mkSession($sc->ID, $yesterday, '10:00:00', '12:00:00', 'attended');
        $later = $this->mkSession($sc->ID, $yesterday, '12:00:00', '14:00:00');
        $orphan = $this->orphan($student, "{$yesterday} 10:00:00");

        $this->artisan('student-signin:close-orphans')->assertSuccessful();

        $orphan->refresh();
        $this->assertStringContainsString('14:00', (string) $orphan->SignOutDT);
        $bf = StudentSignIn::where('ClassSessionID', $later->id)->whereNull('VoidedAt')->firstOrFail();
        $this->assertSame('presence-window', $bf->Memo);
        $this->assertTrue((bool) $bf->SessionDeducted);
        $this->assertSame('attended', $later->refresh()->Status);

        $this->artisan('student-signin:close-orphans')->assertSuccessful();

        $this->assertSame(1, StudentSignIn::where('ClassSessionID', $later->id)->count());
        $this->assertSame(1, SessionDeductionLedger::where('student_class_id', $sc->ID)
            ->where('class_session_id', $later->id)->where('event_type', 'deduct')->count());
    }

    // ── Fix 3 ────────────────────────────────────────────────────────────

    public function test_deduction_failure_logs_alerts_staff_and_keeps_sign_in(): void
    {
        $student = $this->student();
        $sc = $this->studentClass($student->id);
        $session = $this->mkSession($sc->ID, now()->toDateString(), '09:50:00', '12:00:00');
        SessionDeductionLedger::creating(fn () => throw new \RuntimeException('forced ledger failure'));
        Log::spy();

        $this->swipe($student->RFID)->assertCreated()->assertJsonPath('action', 'sign_in');

        $signIn = StudentSignIn::where('ClassSessionID', $session->id)->firstOrFail();
        $this->assertFalse((bool) $signIn->SessionDeducted);
        Log::shouldHaveReceived('error')->atLeast()->once();
        $alert = Notification::where('Type', 'deduction_failed')->firstOrFail();
        $this->assertSame((int) $this->campus->id, (int) $alert->CampusID);
        $this->assertSame('high', $alert->Severity);
        $this->assertSame($signIn->id, $alert->Payload['sign_in_id']);
    }

    /** Founder 2026-12-03: a used-up shared lesson plan takes no new lesson; the swipe still records the arrival. */
    public function test_swipe_on_a_used_up_shared_plan_records_arrival_without_a_lesson(): void
    {
        $student = $this->student();
        $package = \App\Models\CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => $this->campus->id, 'name' => '共用方案', 'billing_mode' => 'count',
            'total_sessions' => 1, 'remaining_sessions' => 0, 'used_sessions' => 1, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $sc = $this->studentClass($student->id, ['PackageID' => $package->id]);
        $this->studentClass($student->id, ['PackageID' => $package->id, 'SubjectID' => 2]);
        \Illuminate\Support\Facades\DB::table('package_session_ledger')->insert(['package_id' => $package->id, 'student_class_id' => $sc->ID,
            'class_session_id' => null, 'delta' => -1, 'reason' => 'earlier-lesson', 'created_at' => now(), 'updated_at' => now()]);
        $session = $this->mkSession($sc->ID, now()->toDateString(), '09:50:00', '12:00:00');

        $this->swipe($student->RFID)->assertCreated()->assertJsonPath('action', 'sign_in');

        $signIn = StudentSignIn::where('StudentID', $student->id)->firstOrFail();
        $this->assertSame('self_study', $signIn->Memo);
        $this->assertNull($signIn->ClassSessionID);
        $this->assertSame('scheduled', $session->fresh()->Status);
        $this->assertSame(-1, (int) \Illuminate\Support\Facades\DB::table('package_session_ledger')->where('package_id', $package->id)->sum('delta'));
        $this->assertSame(0, Notification::where('Type', 'deduction_failed')->count());
    }

    public function test_successful_swipe_raises_no_alert(): void
    {
        $student = $this->student();
        $sc = $this->studentClass($student->id);
        $this->mkSession($sc->ID, now()->toDateString(), '09:50:00', '12:00:00');

        $this->swipe($student->RFID)->assertCreated();

        $this->assertSame(0, Notification::where('Type', 'deduction_failed')->count());
    }

    public function test_orphan_close_does_not_backfill_from_manual_absent_or_stale_rows(): void
    {
        $yesterday = now()->subDay()->toDateString();

        // Manual absent row with no SignOutDT: closed, but never deducts later sessions.
        $a = $this->student();
        $scA = $this->studentClass($a->id);
        $laterA = $this->mkSession($scA->ID, $yesterday, '12:00:00', '14:00:00');
        $this->orphan($a, "{$yesterday} 10:00:00")->update(['Memo' => '', 'Status' => 'absent']);

        // RFID row older than 2 days: closed, not retro-deducted.
        $b = $this->student();
        $scB = $this->studentClass($b->id);
        $old = now()->subDays(5)->toDateString();
        $laterB = $this->mkSession($scB->ID, $old, '12:00:00', '14:00:00');
        $this->orphan($b, "{$old} 10:00:00");

        // Session a teacher already resolved (not scheduled) is never overridden.
        $c = $this->student();
        $scC = $this->studentClass($c->id);
        $resolved = $this->mkSession($scC->ID, $yesterday, '12:00:00', '14:00:00', 'absent');
        $this->orphan($c, "{$yesterday} 10:00:00");

        $this->artisan('student-signin:close-orphans')->assertSuccessful();

        foreach ([$laterA, $laterB, $resolved] as $s) {
            $this->assertSame(0, StudentSignIn::where('ClassSessionID', $s->id)->count());
        }
        $this->assertSame('absent', $resolved->refresh()->Status);
        $this->assertSame(0, StudentSignIn::whereNull('SignOutDT')->count());
    }

    public function test_backfill_does_not_recreate_attendance_staff_voided(): void
    {
        $student = $this->student();
        $sc = $this->studentClass($student->id);
        $yesterday = now()->subDay()->toDateString();
        $later = $this->mkSession($sc->ID, $yesterday, '12:00:00', '14:00:00');
        StudentSignIn::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'ClassSessionID' => $later->id,
            'Memo' => 'presence-window', 'SignInDT' => "{$yesterday} 12:00:00", 'SignOutDT' => "{$yesterday} 14:00:00",
            'MDT' => now(), 'Status' => 'present', 'CampusID' => $this->campus->id,
            'PersonType' => 'student', 'SessionDeducted' => false, 'VoidedAt' => now(),
        ]);
        $this->orphan($student, "{$yesterday} 10:00:00");

        $this->artisan('student-signin:close-orphans')->assertSuccessful();

        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $later->id)->whereNull('VoidedAt')->count());
    }
}
