<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\PackageDeductionService;
use App\Services\SessionDeductionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * #4275 / in-app 419: a lesson marked attended, reverted, then marked attended again was
 * debited once on the course ledger (net-based since #1338) but not on the shared package
 * ledger (row/reason-based), so the pool showed one lesson fewer than was taught.
 * The package ledger now follows the same net rule; a group slot is debited once.
 */
class PackageLedgerNetIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private function makeStudent(): Student
    {
        return Student::create([
            'name' => '帳本學生' . uniqid(), 'CampusID' => 1,
            'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
    }

    private function makeTeacher(): User
    {
        return User::create([
            'LoginName' => 'teacher-net-' . uniqid() . '@t.com',
            'Name' => '帳本老師', 'PSW' => 's', 'type' => 'T', 'phone' => 911000000,
        ]);
    }

    private function makePackage(int $studentId, string $classType, int $total = 10): CoursePackage
    {
        return CoursePackage::create([
            'student_id' => $studentId, 'campus_id' => 1, 'name' => '淨額測試方案',
            'total_sessions' => $total, 'remaining_sessions' => $total, 'used_sessions' => 0,
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => $classType,
            'paid' => false, 'stop' => false, 'enabled' => true,
        ]);
    }

    private function makeMember(CoursePackage $pkg, int $studentId, int $teacherId, string $classType): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $teacherId, 'by1' => 1, 'Period' => 4,
            'StartDate' => Carbon::today()->toDateString(), 'TotalHours' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => $pkg->total_sessions,
            'RemainingSessions' => $pkg->total_sessions, 'UsedSessions' => 0, 'SessionDuration' => 120,
            'ClassType' => $classType, 'Rate' => 500, 'rate_unit' => 'session',
            'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Stop' => 0,
            'PackageID' => $pkg->id, 'PackageTotalSessions' => $pkg->total_sessions, 'PackageName' => $pkg->name,
        ]);
    }

    private function makeSession(int $studentClassId, string $date = '2026-04-16'): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $studentClassId, 'SessionDate' => $date,
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);
    }

    private function sessionNet(int $packageId, int $classSessionId): int
    {
        return (int) PackageSessionLedger::where('package_id', $packageId)
            ->where('class_session_id', $classSessionId)
            ->sum('delta');
    }

    /** @return array{0: CoursePackage, 1: StudentClass} */
    private function oneOnOnePackage(int $total = 10): array
    {
        $student = $this->makeStudent();
        $pkg = $this->makePackage($student->id, 'one_on_one', $total);

        return [$pkg, $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_one')];
    }

    public function test_reattend_after_revert_debits_the_package_again(): void
    {
        [$pkg, $sc] = $this->oneOnOnePackage(10);
        $session = $this->makeSession($sc->ID);

        $this->assertTrue(SessionDeductionService::deductForSession($sc->ID, $session->id, 'attendance'));
        $this->assertTrue(SessionDeductionService::reverseForSession($sc->ID, $session->id, 'status_adjust'));
        $this->assertTrue(SessionDeductionService::deductForSession($sc->ID, $session->id, 'attendance'));

        $pkg->refresh();
        $this->assertSame(-1, $this->sessionNet($pkg->id, $session->id));
        $this->assertSame(9, (int) $pkg->remaining_sessions);
        $this->assertSame(1, (int) $pkg->used_sessions);
        $this->assertEqualsCanonicalizing(
            ['attendance', 'status_adjust', 'attendance#2'],
            PackageSessionLedger::where('package_id', $pkg->id)->pluck('reason')->all()
        );
    }

    public function test_repeated_revert_and_reattend_cycles_keep_exactly_one_debit(): void
    {
        [$pkg, $sc] = $this->oneOnOnePackage(10);
        $session = $this->makeSession($sc->ID);

        SessionDeductionService::deductForSession($sc->ID, $session->id, 'attendance');
        for ($cycle = 0; $cycle < 3; $cycle++) {
            SessionDeductionService::reverseForSession($sc->ID, $session->id, 'status_adjust');
            SessionDeductionService::deductForSession($sc->ID, $session->id, 'attendance');
        }

        $pkg->refresh();
        $this->assertSame(-1, $this->sessionNet($pkg->id, $session->id));
        $this->assertSame(9, (int) $pkg->remaining_sessions);
        $this->assertSame(7, PackageSessionLedger::where('package_id', $pkg->id)->count());
        $this->assertSame(
            PackageSessionLedger::where('package_id', $pkg->id)->count(),
            PackageSessionLedger::where('package_id', $pkg->id)->distinct()->count('reason'),
            'each cycle uses its own reason code (unique key package_id, class_session_id, reason)'
        );

        SessionDeductionService::reverseForSession($sc->ID, $session->id, 'status_adjust');
        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $session->id));
        $this->assertSame(10, (int) $pkg->remaining_sessions);
    }

    public function test_double_deduct_and_double_reverse_stay_idempotent(): void
    {
        [$pkg, $sc] = $this->oneOnOnePackage(10);
        $session = $this->makeSession($sc->ID);

        $this->assertTrue(PackageDeductionService::deductForSession($pkg->id, $sc->ID, $session->id, 'attendance'));
        $this->assertFalse(PackageDeductionService::deductForSession($pkg->id, $sc->ID, $session->id, 'attendance'));
        $this->assertFalse(PackageDeductionService::deductForSession($pkg->id, $sc->ID, $session->id, 'retro_leave'));
        $this->assertSame(-1, $this->sessionNet($pkg->id, $session->id));

        $this->assertTrue(PackageDeductionService::reverseForSession($pkg->id, $sc->ID, $session->id, 'retro_leave'));
        $this->assertFalse(PackageDeductionService::reverseForSession($pkg->id, $sc->ID, $session->id, 'retro_leave'));
        $this->assertFalse(PackageDeductionService::reverseForSession($pkg->id, $sc->ID, $session->id, 'status_adjust'));
        $this->assertSame(0, $this->sessionNet($pkg->id, $session->id));
        $this->assertSame(2, PackageSessionLedger::where('package_id', $pkg->id)->count());
    }

    public function test_reverse_of_a_session_that_was_never_debited_writes_nothing(): void
    {
        [$pkg, $sc] = $this->oneOnOnePackage(10);
        $session = $this->makeSession($sc->ID);

        $this->assertFalse(PackageDeductionService::reverseForSession($pkg->id, $sc->ID, $session->id, 'status_adjust'));

        PackageDeductionService::recomputeCounters($pkg->id);
        $pkg->refresh();
        $this->assertSame(0, PackageSessionLedger::where('package_id', $pkg->id)->count());
        $this->assertSame(10, (int) $pkg->remaining_sessions);
    }

    public function test_group_slot_reattend_after_revert_debits_the_slot_again(): void
    {
        $student = $this->makeStudent();
        $pkg = $this->makePackage($student->id, 'one_on_two', 56);
        $sc = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_two');
        $session = $this->makeSession($sc->ID);

        SessionDeductionService::deductForSession($sc->ID, $session->id, 'attendance');
        SessionDeductionService::reverseForSession($sc->ID, $session->id, 'status_adjust');
        SessionDeductionService::deductForSession($sc->ID, $session->id, 'attendance');

        $pkg->refresh();
        $this->assertSame(-1, $this->sessionNet($pkg->id, $session->id));
        $this->assertSame(55, (int) $pkg->remaining_sessions);
    }

    public function test_group_slot_reverse_credits_only_the_member_carrying_the_debit(): void
    {
        $teacherId = $this->makeTeacher()->id;
        $owner = $this->makeStudent();
        $pkg = $this->makePackage($owner->id, 'one_on_two', 10);
        $first = $this->makeMember($pkg, $owner->id, $teacherId, 'one_on_two');
        $second = $this->makeMember($pkg, $this->makeStudent()->id, $teacherId, 'one_on_two');
        $firstSession = $this->makeSession($first->ID);
        $secondSession = $this->makeSession($second->ID);

        SessionDeductionService::deductForSession($first->ID, $firstSession->id, 'attendance');
        SessionDeductionService::deductForSession($second->ID, $secondSession->id, 'attendance');
        $pkg->refresh();
        $this->assertSame(9, (int) $pkg->remaining_sessions, 'one group lesson = one pool slot');

        // The member that does not carry the slot debit is reverted: no credit without a debit.
        SessionDeductionService::reverseForSession($second->ID, $secondSession->id, 'status_adjust');
        $pkg->refresh();
        $this->assertSame(9, (int) $pkg->remaining_sessions);
        $this->assertSame(0, PackageSessionLedger::where('package_id', $pkg->id)->where('class_session_id', $secondSession->id)->count());

        // Reverting the carrier credits the slot (unchanged; moving the debit is #4454), and re-attending debits it again.
        SessionDeductionService::reverseForSession($first->ID, $firstSession->id, 'status_adjust');
        $pkg->refresh();
        $this->assertSame(10, (int) $pkg->remaining_sessions);
        SessionDeductionService::deductForSession($first->ID, $firstSession->id, 'attendance');
        $pkg->refresh();
        $this->assertSame(9, (int) $pkg->remaining_sessions);
        $this->assertSame(-1, $this->sessionNet($pkg->id, $firstSession->id));
    }

    /** #4470: a lesson already taught when the package was created is debited in the package only. */
    public function test_unmarking_a_lesson_debited_only_in_the_package_credits_it_once(): void
    {
        [$pkg, $sc] = $this->oneOnOnePackage(10);
        $session = $this->makeSession($sc->ID);
        PackageDeductionService::deductUnderSlotRule($pkg->id, $sc->ID, $session->id, 'attended');

        $this->assertTrue(SessionDeductionService::reverseForSession($sc->ID, $session->id, 'retro_leave'));
        $this->assertFalse(SessionDeductionService::reverseForSession($sc->ID, $session->id, 'retro_leave'));

        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $session->id));
        $this->assertSame(10, (int) $pkg->remaining_sessions);
        $this->assertSame(0, (int) $pkg->used_sessions);
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $session->id]);
    }

    /** #4470 item 3 / #687 / #688: cancelling a package-only group lesson with no other charged sibling credits the pool once. */
    public function test_unmarking_a_package_only_group_lesson_alone_in_slot_credits_it_once(): void
    {
        $student = $this->makeStudent();
        $pkg = $this->makePackage($student->id, 'one_on_two', 10);
        $sc = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_two');
        $session = $this->makeSession($sc->ID);
        PackageDeductionService::deductUnderSlotRule($pkg->id, $sc->ID, $session->id, 'attended');

        $this->assertTrue(SessionDeductionService::reverseForSession($sc->ID, $session->id, 'status_adjust'));
        $this->assertFalse(SessionDeductionService::reverseForSession($sc->ID, $session->id, 'status_adjust'));

        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $session->id));
        $this->assertSame(10, (int) $pkg->remaining_sessions);
        $this->assertSame(0, (int) $pkg->used_sessions);
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $session->id]);
    }

    /** #4470 item 3 / FR-003: when a charged sibling remains in the same group slot, hand off the debit before crediting the reverted lesson. */
    public function test_unmarking_a_package_only_group_lesson_hands_off_debit_to_active_sibling_then_credits_when_last_leaves(): void
    {
        $student = $this->makeStudent();
        $pkg = $this->makePackage($student->id, 'one_on_two', 10);
        $scA = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_two');
        $scB = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_two');
        $sessionA = $this->makeSession($scA->ID, '2026-12-20');
        $sessionB = $this->makeSession($scB->ID, '2026-12-20');
        PackageDeductionService::deductUnderSlotRule($pkg->id, $scA->ID, $sessionA->id, 'attended');
        // Sibling B was also attended in the same slot (FR-003 dedup skipped a second debit).
        SessionDeductionService::deductForSession($scB->ID, $sessionB->id, 'attendance');

        // Reverting A hands the single slot debit over to B so the cancelled A has net 0 and the slot stays debited once.
        $this->assertTrue(SessionDeductionService::reverseForSession($scA->ID, $sessionA->id, 'status_adjust'));
        $sessionA->update(['Status' => 'cancelled']);
        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(-1, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(9, (int) $pkg->remaining_sessions);
        $this->assertSame(1, (int) $pkg->used_sessions);

        // Once sibling B is also reverted, no charged member remains in the slot and the credit returns to the pool.
        $this->assertTrue(SessionDeductionService::reverseForSession($scB->ID, $sessionB->id, 'status_adjust'));
        $sessionB->update(['Status' => 'cancelled']);
        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(10, (int) $pkg->remaining_sessions);
        $this->assertSame(0, (int) $pkg->used_sessions);
    }

    /** #687 / #688: two package-only group siblings in one slot both cancelled sequentially return the credit cleanly. */
    public function test_unmarking_two_package_only_group_siblings_sequentially_credits_pool_when_second_cancels(): void
    {
        $student = $this->makeStudent();
        $pkg = $this->makePackage($student->id, 'one_on_two', 10);
        $scA = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_two');
        $scB = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_two');
        $sessionA = $this->makeSession($scA->ID, '2026-12-22');
        $sessionB = $this->makeSession($scB->ID, '2026-12-22');
        PackageDeductionService::deductUnderSlotRule($pkg->id, $scA->ID, $sessionA->id, 'attended');
        PackageDeductionService::deductUnderSlotRule($pkg->id, $scB->ID, $sessionB->id, 'attended');

        $this->assertTrue(SessionDeductionService::reverseForSession($scA->ID, $sessionA->id, 'status_adjust'));
        $sessionA->update(['Status' => 'cancelled']);
        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(-1, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(9, (int) $pkg->remaining_sessions);

        $this->assertTrue(SessionDeductionService::reverseForSession($scB->ID, $sessionB->id, 'status_adjust'));
        $sessionB->update(['Status' => 'cancelled']);
        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(10, (int) $pkg->remaining_sessions);
        $this->assertSame(0, (int) $pkg->used_sessions);
    }

    /** #687 / #688: a swipe-created self-study sibling (Note=manual-match, uncharged) must not absorb the slot debit on handoff. */
    public function test_unmarking_a_package_only_group_lesson_ignores_uncharged_manual_match_sibling(): void
    {
        $student = $this->makeStudent();
        $pkg = $this->makePackage($student->id, 'one_on_two', 10);
        $scA = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_two');
        $scB = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_two');
        $sessionA = $this->makeSession($scA->ID, '2026-12-21');
        $selfStudyB = $this->makeSession($scB->ID, '2026-12-21');
        $selfStudyB->update(['Note' => 'manual-match']);
        PackageDeductionService::deductUnderSlotRule($pkg->id, $scA->ID, $sessionA->id, 'attended');

        $this->assertTrue(SessionDeductionService::reverseForSession($scA->ID, $sessionA->id, 'status_adjust'));
        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(0, $this->sessionNet($pkg->id, $selfStudyB->id));
        $this->assertSame(10, (int) $pkg->remaining_sessions);
        $this->assertSame(0, (int) $pkg->used_sessions);
    }

    /** Codex P1 on #6687: A (package-only) -> B (normal) -> C (normal); reverting A then B while C stays attended keeps the slot debited on C. */
    public function test_group_slot_handoff_chains_from_package_only_carrier_through_normal_heir_to_remaining_sibling(): void
    {
        $student = $this->makeStudent();
        $pkg = $this->makePackage($student->id, 'one_on_three', 10);
        $scA = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_three');
        $scB = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_three');
        $scC = $this->makeMember($pkg, $student->id, $this->makeTeacher()->id, 'one_on_three');
        $sessionA = $this->makeSession($scA->ID, '2026-12-23');
        $sessionB = $this->makeSession($scB->ID, '2026-12-23');
        $sessionC = $this->makeSession($scC->ID, '2026-12-23');

        PackageDeductionService::deductUnderSlotRule($pkg->id, $scA->ID, $sessionA->id, 'attended');
        SessionDeductionService::deductForSession($scB->ID, $sessionB->id, 'attendance');
        SessionDeductionService::deductForSession($scC->ID, $sessionC->id, 'attendance');

        // 1. Revert package-only carrier A -> hands debit to B.
        $this->assertTrue(SessionDeductionService::reverseForSession($scA->ID, $sessionA->id, 'status_adjust'));
        $sessionA->update(['Status' => 'cancelled']);
        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(-1, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionC->id));
        $this->assertSame(9, (int) $pkg->remaining_sessions);

        // 2. Revert normal-ledger heir B while C stays attended -> hands debit to C (slot never drops to 0).
        $this->assertTrue(SessionDeductionService::reverseForSession($scB->ID, $sessionB->id, 'status_adjust'));
        $sessionB->update(['Status' => 'cancelled']);
        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(-1, $this->sessionNet($pkg->id, $sessionC->id));
        $this->assertSame(9, (int) $pkg->remaining_sessions);

        // 3. Revert last remaining sibling C -> credit finally returns to the pool.
        $this->assertTrue(SessionDeductionService::reverseForSession($scC->ID, $sessionC->id, 'status_adjust'));
        $sessionC->update(['Status' => 'cancelled']);
        $pkg->refresh();
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionC->id));
        $this->assertSame(10, (int) $pkg->remaining_sessions);
        $this->assertSame(0, (int) $pkg->used_sessions);
    }

    /** #6687 (Astra review): cancel-makeup must never silently cancel completed/late/absent sessions, while scheduled still cancels. */
    public function test_cancel_makeup_preserves_completed_late_and_absent_sessions_while_cancelling_scheduled(): void
    {
        $director = User::create([
            'LoginName' => 'dir-cm-' . uniqid() . '@test.com',
            'Name' => '主任',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => 900000001,
        ]);
        \App\Models\UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $api = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);

        $student = $this->makeStudent();
        $teacher = $this->makeTeacher();
        $pkg = $this->makePackage($student->id, 'one_on_two', 10);
        $sc = $this->makeMember($pkg, $student->id, $teacher->id, 'one_on_two');

        foreach (['completed' => '2026-12-24', 'late' => '2026-12-25', 'absent' => '2026-12-26', 'scheduled' => '2026-12-27'] as $status => $date) {
            $session = ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate' => $date,
                'StartTime' => '16:00:00',
                'EndTime' => '18:00:00',
                'Status' => $status,
            ]);
            if ($status === 'late') {
                PackageDeductionService::deductUnderSlotRule($pkg->id, $sc->ID, $session->id, 'attended');
                PackageDeductionService::recomputeCounters($pkg->id);
                $this->assertSame(-1, $this->sessionNet($pkg->id, $session->id));
                $this->assertSame(9, (int) $pkg->fresh()->remaining_sessions);
            }
            $schedule = \App\Models\Schedule::create([
                'student_id' => $student->id,
                'teacher_id' => $teacher->id,
                'subject' => 'Math',
                'day_of_week' => 4,
                'start_time' => '16:00:00',
                'end_time' => '18:00:00',
                'duration_hours' => 2,
                'class_type' => 'one_on_two',
                'status' => 'scheduled',
                'type' => 'extra',
                'deduction' => 0,
                'branch_id' => 1,
                'schedule_date' => $date,
                'student_course_id' => $sc->ID,
            ]);

            $api->postJson("/api/v1/schedules/{$schedule->id}/cancel-makeup")->assertOk();
            $this->assertSame('cancelled', $schedule->fresh()->status);
            $expectedSessionStatus = $status === 'scheduled' ? 'cancelled' : $status;
            $this->assertSame($expectedSessionStatus, $session->fresh()->Status, "cancel-makeup on {$status} lesson");
            if ($status === 'late') {
                $this->assertSame(-1, $this->sessionNet($pkg->id, $session->id), 'protected late lesson ledger net stays -1');
                $this->assertSame(9, (int) $pkg->fresh()->remaining_sessions, 'protected late lesson remaining stays 9');
            }
        }

        $pkg->refresh();
        $this->assertSame(9, (int) $pkg->remaining_sessions, 'protected late lesson debit stays intact');
    }

    /** #6687 (Codex P1): a package-only seed retimed into B's slot, reset to scheduled, and marked absent must not inherit B's debit. */
    public function test_retime_reset_absent_package_seed_is_not_chosen_as_group_slot_heir(): void
    {
        $teacher = $this->makeTeacher();
        $studentA = $this->makeStudent();
        $studentB = $this->makeStudent();
        $pkg = $this->makePackage($studentA->id, 'one_on_two', 10);
        $scA = $this->makeMember($pkg, $studentA->id, $teacher->id, 'one_on_two');
        $scB = $this->makeMember($pkg, $studentB->id, $teacher->id, 'one_on_two');

        $sessionA = ClassSession::create([
            'StudentClassID' => $scA->ID, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);
        $sessionB = ClassSession::create([
            'StudentClassID' => $scB->ID, 'SessionDate' => '2026-04-16',
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended',
        ]);

        // A carries a package-only seed at 16:00; B carries a normal course+package debit at 18:00.
        PackageDeductionService::deductUnderSlotRule($pkg->id, $scA->ID, $sessionA->id, 'attended');
        PackageDeductionService::recomputeCounters($pkg->id);
        SessionDeductionService::deductForSession($scB->ID, $sessionB->id, 'attendance');
        $this->assertSame(8, (int) $pkg->fresh()->remaining_sessions);

        // Move A into B's 18:00 slot (retime credits A to net 0, B keeps 18:00 debit).
        $sessionA->update(['StartTime' => '18:00', 'EndTime' => '20:00']);
        $this->assertTrue(PackageDeductionService::reslotRetimedSession($sessionA->id, '16:00', 'attended'));
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(-1, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(9, (int) $pkg->fresh()->remaining_sessions);

        // Reset A to scheduled (net is already 0, so no new ledger row), then mark A absent (unbilled).
        $sessionA->update(['Status' => 'scheduled']);
        SessionDeductionService::reverseForSession($scA->ID, $sessionA->id, 'status_adjust');
        $sessionA->update(['Status' => 'absent']);

        // Cancel B: absent A with zero course debit must NOT inherit the debit; credit returns to the pool.
        SessionDeductionService::reverseForSession($scB->ID, $sessionB->id, 'status_adjust');
        $sessionB->update(['Status' => 'cancelled']);

        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(10, (int) $pkg->fresh()->remaining_sessions);
        $this->assertSame(0, (int) $pkg->fresh()->used_sessions);
    }

    /** #6687 (Codex P1): merge -> absent WITHOUT reset keeps the package-only seed chargeable so cancelling B hands off to A. */
    public function test_merge_then_absent_without_reset_preserves_package_seed_for_handoff(): void
    {
        $teacher = $this->makeTeacher();
        $studentA = $this->makeStudent();
        $studentB = $this->makeStudent();
        $pkg = $this->makePackage($studentA->id, 'one_on_two', 10);
        $scA = $this->makeMember($pkg, $studentA->id, $teacher->id, 'one_on_two');
        $scB = $this->makeMember($pkg, $studentB->id, $teacher->id, 'one_on_two');

        $sessionA = ClassSession::create([
            'StudentClassID' => $scA->ID, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);
        $sessionB = ClassSession::create([
            'StudentClassID' => $scB->ID, 'SessionDate' => '2026-04-16',
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended',
        ]);

        // Both A (16:00) and B (18:00) are package-only seeds.
        PackageDeductionService::deductUnderSlotRule($pkg->id, $scA->ID, $sessionA->id, 'attended');
        PackageDeductionService::deductUnderSlotRule($pkg->id, $scB->ID, $sessionB->id, 'attended');
        PackageDeductionService::recomputeCounters($pkg->id);
        $this->assertSame(8, (int) $pkg->fresh()->remaining_sessions);

        // Merge A into B's 18:00 slot (retime deduplicates A to net 0; B keeps -1).
        $sessionA->update(['StartTime' => '18:00', 'EndTime' => '20:00']);
        $this->assertTrue(PackageDeductionService::reslotRetimedSession($sessionA->id, '16:00', 'attended'));
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(-1, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(9, (int) $pkg->fresh()->remaining_sessions);

        // Mark A absent directly (no reset to scheduled, so A stays chargeable).
        $sessionA->update(['Status' => 'absent']);

        // Cancel B: absent-after-attended seed A must inherit the 18:00 slot debit.
        $this->assertTrue(SessionDeductionService::reverseForSession($scB->ID, $sessionB->id, 'status_adjust'));
        $sessionB->update(['Status' => 'cancelled']);

        $this->assertSame(-1, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(9, (int) $pkg->fresh()->remaining_sessions);
        $this->assertSame(1, (int) $pkg->fresh()->used_sessions);
    }

    /** #6687 (Codex P1): merge -> handoff to A -> reset A -> absent A -> cancel C must return C's credit, not re-charge A. */
    public function test_handoff_then_reset_then_absent_does_not_inherit_third_siblings_debit(): void
    {
        $teacher = $this->makeTeacher();
        [$studentA, $studentB, $studentC] = [$this->makeStudent(), $this->makeStudent(), $this->makeStudent()];
        $pkg = $this->makePackage($studentA->id, 'one_on_three', 10);
        $scA = $this->makeMember($pkg, $studentA->id, $teacher->id, 'one_on_three');
        $scB = $this->makeMember($pkg, $studentB->id, $teacher->id, 'one_on_three');
        $scC = $this->makeMember($pkg, $studentC->id, $teacher->id, 'one_on_three');

        $sessionA = ClassSession::create([
            'StudentClassID' => $scA->ID, 'SessionDate' => '2026-04-16',
            'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'attended',
        ]);
        $sessionB = ClassSession::create([
            'StudentClassID' => $scB->ID, 'SessionDate' => '2026-04-16',
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended',
        ]);
        $sessionC = ClassSession::create([
            'StudentClassID' => $scC->ID, 'SessionDate' => '2026-04-16',
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'scheduled',
        ]);

        // Package-only seeds A (16:00) and B (18:00); merge A into 18:00, then cancel B so slot_handoff transfers -1 to A.
        PackageDeductionService::deductUnderSlotRule($pkg->id, $scA->ID, $sessionA->id, 'attended');
        PackageDeductionService::deductUnderSlotRule($pkg->id, $scB->ID, $sessionB->id, 'attended');
        PackageDeductionService::recomputeCounters($pkg->id);
        $sessionA->update(['StartTime' => '18:00', 'EndTime' => '20:00']);
        $this->assertTrue(PackageDeductionService::reslotRetimedSession($sessionA->id, '16:00', 'attended'));
        $this->assertTrue(SessionDeductionService::reverseForSession($scB->ID, $sessionB->id, 'status_adjust'));
        $sessionB->update(['Status' => 'cancelled']);
        $this->assertSame(-1, $this->sessionNet($pkg->id, $sessionA->id));

        // Reset A to scheduled (reverses handed-off debit AND records seed_reset), then mark A absent (unbilled).
        $this->assertTrue(SessionDeductionService::reverseForSession($scA->ID, $sessionA->id, 'status_adjust'));
        $sessionA->update(['Status' => 'scheduled']);
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(10, (int) $pkg->fresh()->remaining_sessions);
        $sessionA->update(['Status' => 'absent']);

        // Sibling C attends and then cancels at 18:00: reset-then-absent A must NOT inherit C's debit.
        $sessionC->update(['Status' => 'attended']);
        $this->assertTrue(SessionDeductionService::deductForSession($scC->ID, $sessionC->id, 'attendance'));
        $this->assertSame(9, (int) $pkg->fresh()->remaining_sessions);
        $this->assertTrue(SessionDeductionService::reverseForSession($scC->ID, $sessionC->id, 'status_adjust'));
        $sessionC->update(['Status' => 'cancelled']);

        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionC->id));
        $this->assertSame(10, (int) $pkg->fresh()->remaining_sessions);
        $this->assertSame(0, (int) $pkg->fresh()->used_sessions);
    }

    /** #6687 (Codex P1): deduplicated creation seed B changed attended->absent inherits A's debit when A cancels. */
    public function test_deduplicated_package_seed_marked_absent_inherits_slot_debit_when_carrier_cancels(): void
    {
        $director = User::create([
            'LoginName' => 'dir-ds-' . uniqid() . '@test.com',
            'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => 900000003,
        ]);
        \App\Models\UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $api = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);

        $student = $this->makeStudent();
        $teacher = $this->makeTeacher();
        $pkgId = (int) $api->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id,
            'branch_id' => 1,
            'name' => '同槽補登方案',
            'total_sessions' => 10,
            'rate' => 500,
            'class_type' => 'one_on_two',
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'duration_hours' => 2, 'start_time' => '16:00', 'confirmed_dates' => ['2026-04-16']],
                ['subject_id' => 2, 'teacher_id' => $teacher->id, 'duration_hours' => 2, 'start_time' => '16:00', 'confirmed_dates' => ['2026-04-16']],
            ],
        ])->assertStatus(201)->json('package_id');

        [$sessionA, $sessionB] = ClassSession::whereIn('StudentClassID', StudentClass::where('PackageID', $pkgId)->pluck('ID'))
            ->orderBy('id')->get()->all();
        $this->assertSame(-1, $this->sessionNet($pkgId, $sessionA->id));
        $this->assertSame(0, $this->sessionNet($pkgId, $sessionB->id));
        $this->assertSame(0, PackageSessionLedger::where('package_id', $pkgId)->where('class_session_id', $sessionB->id)->count());

        // B transitions attended -> absent (charge preserved on deduplicated seed).
        $api->patchJson("/api/v1/class-sessions/{$sessionB->id}", ['status' => 'absent'])->assertOk();
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkgId)->remaining_sessions);

        // Cancel carrier A: absent-after-attended deduplicated seed B inherits the single slot debit.
        $api->patchJson("/api/v1/class-sessions/{$sessionA->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertSame(0, $this->sessionNet($pkgId, $sessionA->id));
        $this->assertSame(-1, $this->sessionNet($pkgId, $sessionB->id));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkgId)->remaining_sessions);
        $this->assertSame(1, (int) CoursePackage::findOrFail($pkgId)->used_sessions);
    }

    /** #6687 (Codex P1): deduplicated seed retimed out and back (neutralized retime-only rows), then marked absent, inherits carrier's debit. */
    public function test_deduplicated_seed_retimed_out_and_back_then_absent_inherits_carrier_debit(): void
    {
        $director = User::create([
            'LoginName' => 'dir-rb-' . uniqid() . '@test.com',
            'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => 900000004,
        ]);
        \App\Models\UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $api = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);

        $student = $this->makeStudent();
        $teacher = $this->makeTeacher();
        $pkgId = (int) $api->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id,
            'branch_id' => 1,
            'name' => '去重改時段往返方案',
            'total_sessions' => 10,
            'rate' => 500,
            'class_type' => 'one_on_two',
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'duration_hours' => 2, 'start_time' => '16:00', 'confirmed_dates' => ['2026-04-16']],
                ['subject_id' => 2, 'teacher_id' => $teacher->id, 'duration_hours' => 2, 'start_time' => '16:00', 'confirmed_dates' => ['2026-04-16']],
            ],
        ])->assertStatus(201)->json('package_id');

        [$sessionA, $sessionB] = ClassSession::whereIn('StudentClassID', StudentClass::where('PackageID', $pkgId)->pluck('ID'))
            ->orderBy('id')->get()->all();
        // Retime B out to empty 18:00 (retime -1) and back to 16:00 (retime#2 +1): neutralized retime-only history.
        $sessionB->update(['StartTime' => '18:00', 'EndTime' => '20:00']);
        $this->assertTrue(PackageDeductionService::reslotRetimedSession($sessionB->id, '16:00', 'attended'));
        $this->assertSame(-1, $this->sessionNet($pkgId, $sessionB->id));
        $sessionB->update(['StartTime' => '16:00', 'EndTime' => '18:00']);
        $this->assertTrue(PackageDeductionService::reslotRetimedSession($sessionB->id, '18:00', 'attended'));
        $this->assertSame(0, $this->sessionNet($pkgId, $sessionB->id));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkgId)->remaining_sessions);

        // B transitions attended -> absent, then carrier A cancels: B must inherit the 16:00 debit.
        $api->patchJson("/api/v1/class-sessions/{$sessionB->id}", ['status' => 'absent'])->assertOk();
        $api->patchJson("/api/v1/class-sessions/{$sessionA->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertSame(0, $this->sessionNet($pkgId, $sessionA->id));
        $this->assertSame(-1, $this->sessionNet($pkgId, $sessionB->id));
        $this->assertSame(9, (int) CoursePackage::findOrFail($pkgId)->remaining_sessions);
        $this->assertSame(1, (int) CoursePackage::findOrFail($pkgId)->used_sessions);
    }

    /** #6687 (Codex P1): rescheduling a package-only carrier to an empty future slot transfers the source slot debit to its attended sibling. */
    public function test_rescheduling_package_only_carrier_to_future_transfers_source_slot_debit_to_sibling(): void
    {
        $director = User::create([
            'LoginName' => 'dir-rs-' . uniqid() . '@test.com',
            'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => 900000002,
        ]);
        \App\Models\UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $api = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);

        $teacher = $this->makeTeacher();
        $studentA = $this->makeStudent();
        $studentB = $this->makeStudent();
        $pkg = $this->makePackage($studentA->id, 'one_on_two', 10);
        $scA = $this->makeMember($pkg, $studentA->id, $teacher->id, 'one_on_two');
        $scB = $this->makeMember($pkg, $studentB->id, $teacher->id, 'one_on_two');

        $pastDate = Carbon::today()->subDays(3)->toDateString();
        $futureDate = Carbon::today()->addDays(5)->toDateString();
        $sessionA = ClassSession::create([
            'StudentClassID' => $scA->ID, 'SessionDate' => $pastDate,
            'StartTime' => '16:00:00', 'EndTime' => '18:00:00', 'Status' => 'attended',
        ]);
        $sessionB = ClassSession::create([
            'StudentClassID' => $scB->ID, 'SessionDate' => $pastDate,
            'StartTime' => '16:00:00', 'EndTime' => '18:00:00', 'Status' => 'attended',
        ]);

        // Package-only seed on A; B shares the same past slot.
        PackageDeductionService::deductUnderSlotRule($pkg->id, $scA->ID, $sessionA->id, 'attended');
        PackageDeductionService::recomputeCounters($pkg->id);
        $this->assertSame(-1, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionB->id));
        $this->assertSame(9, (int) $pkg->fresh()->remaining_sessions);

        // Reschedule A to an empty future slot: resetFutureSession reverses A using the original source slot, handing off to B.
        $api->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $scA->ID,
            'old_date' => $pastDate,
            'old_start_time' => '16:00',
            'new_date' => $futureDate,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'ensure_schedule_exception' => false,
        ])->assertOk();

        $this->assertSame('scheduled', $sessionA->fresh()->Status);
        $this->assertSame(0, $this->sessionNet($pkg->id, $sessionA->id));
        $this->assertSame(-1, $this->sessionNet($pkg->id, $sessionB->id), 'attended sibling B inherits the source slot debit');
        $this->assertSame(9, (int) $pkg->fresh()->remaining_sessions);
        $this->assertSame(1, (int) $pkg->fresh()->used_sessions);
    }
}
