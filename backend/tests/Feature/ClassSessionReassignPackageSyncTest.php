<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Services\PackageDeductionService;
use App\Services\Scheduling\ClassSessionContractReassigner;
use App\Services\SessionDeductionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClassSessionReassignPackageSyncTest extends TestCase
{
    use RefreshDatabase;

    private function seedStudentAndTeacher(int $campusId = 17): array
    {
        $teacher = User::create([
            'LoginName' => 't_pkg_' . uniqid(),
            'PSW' => bcrypt('Secret123!'),
            'Name' => 'Test Teacher',
            'type' => 'T',
        ]);
        $student = Student::create([
            'name' => 'Student ' . uniqid(),
            'CampusID' => $campusId,
            'ClassID' => 7,
            'enable' => 1,
            'status' => 'active',
        ]);

        return [$student, $teacher];
    }

    private function createPackage(int $studentId, int $campusId, int $total = 16, float $rate = 1650): CoursePackage
    {
        return CoursePackage::create([
            'student_id' => $studentId,
            'campus_id' => $campusId,
            'name' => 'Multi-subject package',
            'billing_mode' => 'count',
            'total_sessions' => $total,
            'remaining_sessions' => $total,
            'used_sessions' => 0,
            'rate' => $rate,
            'rate_unit' => 'session',
            'class_type' => 'one_on_two',
            'paid' => false,
            'stop' => false,
            'enabled' => true,
        ]);
    }

    private function createCourse(int $studentId, int $teacherId, int $subjectId, ?int $packageId = null, int $sessions = 16): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $studentId,
            'GradeID' => 7,
            'SubjectID' => $subjectId,
            'TeacherID' => $teacherId,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-11-01',
            'TotalHours' => 0,
            'Charge' => 26400,
            'Pay' => 0,
            'Paid' => 0,
            'Disconunt' => 0,
            'Rate' => 1650,
            'rate_unit' => 'session',
            'ScheduleMode' => 'count',
            'ClassType' => 'one_on_two',
            'SessionCount' => $sessions,
            'RemainingSessions' => $sessions,
            'UsedSessions' => 0,
            'SessionDuration' => 120,
            'PurchasedMinutes' => $sessions * 120,
            'RemainingMinutes' => $sessions * 120,
            'Stop' => 0,
            'PackageID' => $packageId,
            'PackageTotalSessions' => $packageId ? $sessions : null,
        ]);
    }

    private function seedAttendedSession(StudentClass $course, string $date, string $start = '10:00:00', string $end = '12:00:00', bool $debitPackage = true): ClassSession
    {
        $session = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => $date,
            'StartTime' => $start,
            'EndTime' => $end,
            'Status' => 'attended',
        ]);
        StudentSignIn::create([
            'StudentClassID' => $course->ID,
            'StudentID' => $course->StudentID,
            'TeacherID' => $course->TeacherID,
            'GradeID' => 7,
            'SubjectID' => $course->SubjectID,
            'Get1byID' => 1,
            'Hours' => 2,
            'SignInDT' => "{$date} {$start}",
            'SignOutDT' => "{$date} {$end}",
            'CampusID' => 17,
            'ClassSessionID' => $session->id,
            'SessionDeducted' => 1,
            'Status' => 'present',
        ]);
        SessionDeductionLedger::create([
            'student_class_id' => $course->ID,
            'class_session_id' => $session->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
        ]);
        SessionDeductionService::recomputeCounters((int) $course->ID);
        if ($debitPackage && (int) ($course->PackageID ?? 0) > 0) {
            PackageDeductionService::deductUnderSlotRule((int) $course->PackageID, (int) $course->ID, (int) $session->id, 'attendance');
            PackageDeductionService::recomputeCounters((int) $course->PackageID);
        }

        return $session;
    }

    public function test_reassigning_overused_session_into_new_package_debits_new_package_without_overcrediting_old_package(): void
    {
        [$student, $teacher] = $this->seedStudentAndTeacher();
        $oldPkg = $this->createPackage($student->id, 17, 2, 1500);
        $newPkg = $this->createPackage($student->id, 17, 16, 1650);
        $oldCourse = $this->createCourse($student->id, $teacher->id, 65, $oldPkg->id, 2);
        $newCourse = $this->createCourse($student->id, $teacher->id, 65, $newPkg->id, 16);

        $this->seedAttendedSession($oldCourse, '2026-11-06', '18:00:00', '20:00:00', true);
        $this->seedAttendedSession($oldCourse, '2026-11-13', '18:00:00', '20:00:00', true);
        $overSession = $this->seedAttendedSession($oldCourse, '2026-11-28', '10:00:00', '12:00:00', false);
        DB::table('StudentClass')->where('ID', $oldCourse->ID)->update(['Stop' => 1]);

        $res = (new ClassSessionContractReassigner())->reassign((int) $overSession->id, (int) $newCourse->ID, 'move overused lesson', null, false);
        $this->assertArrayNotHasKey('error', $res);

        $this->assertSame([2, 0], [(int) $oldPkg->fresh()->used_sessions, (int) $oldPkg->fresh()->remaining_sessions]);
        $this->assertSame([1, 15], [(int) $newPkg->fresh()->used_sessions, (int) $newPkg->fresh()->remaining_sessions]);
        $this->assertSame(-1, (int) PackageSessionLedger::where('package_id', $newPkg->id)->where('class_session_id', $overSession->id)->sum('delta'));
        $this->assertSame([2, 1], [(int) $oldCourse->fresh()->UsedSessions, (int) $newCourse->fresh()->UsedSessions]);
    }

    public function test_reassigning_debited_session_between_two_packages_transfers_ledger_and_dry_run_rolls_back(): void
    {
        [$student, $teacher] = $this->seedStudentAndTeacher();
        $pkgA = $this->createPackage($student->id, 17, 8, 1500);
        $pkgB = $this->createPackage($student->id, 17, 16, 1650);
        $courseA = $this->createCourse($student->id, $teacher->id, 66, $pkgA->id, 8);
        $courseB = $this->createCourse($student->id, $teacher->id, 66, $pkgB->id, 16);
        $session = $this->seedAttendedSession($courseA, '2026-11-30', '17:00:00', '19:00:00', true);

        $dry = (new ClassSessionContractReassigner())->reassign((int) $session->id, (int) $courseB->ID, 'preview', null, true);
        $this->assertArrayNotHasKey('error', $dry);
        $this->assertSame([1, 7], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame([0, 16], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);

        $res = (new ClassSessionContractReassigner())->reassign((int) $session->id, (int) $courseB->ID, 'move to pkgB', null, false);
        $this->assertArrayNotHasKey('error', $res);
        $this->assertSame([0, 8], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame([1, 15], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);

        $undo = (new ClassSessionContractReassigner())->reassign((int) $session->id, (int) $courseA->ID, 'undo', null, false);
        $this->assertArrayNotHasKey('error', $undo);
        $this->assertSame([1, 7], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame([0, 16], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);
    }

    public function test_uncharged_completed_and_scheduled_sessions_stay_uncharged_when_moved_into_package(): void
    {
        [$student, $teacher] = $this->seedStudentAndTeacher();
        $pkg = $this->createPackage($student->id, 17, 16, 1650);
        $plain = $this->createCourse($student->id, $teacher->id, 65, null, 8);
        $pkgCourse = $this->createCourse($student->id, $teacher->id, 65, $pkg->id, 16);

        $completedNoLedger = ClassSession::create([
            'StudentClassID' => $plain->ID,
            'SessionDate' => '2026-11-20',
            'StartTime' => '17:00:00',
            'EndTime' => '19:00:00',
            'Status' => 'completed',
        ]);
        $scheduled = ClassSession::create([
            'StudentClassID' => $plain->ID,
            'SessionDate' => '2026-12-18',
            'StartTime' => '17:00:00',
            'EndTime' => '19:00:00',
            'Status' => 'scheduled',
        ]);

        foreach ([$completedNoLedger, $scheduled] as $session) {
            $res = (new ClassSessionContractReassigner())->reassign((int) $session->id, (int) $pkgCourse->ID, 'move uncharged', null, false);
            $this->assertArrayNotHasKey('error', $res);
        }

        $this->assertSame([0, 16], [(int) $pkg->fresh()->used_sessions, (int) $pkg->fresh()->remaining_sessions]);
        $this->assertSame(0, PackageSessionLedger::where('package_id', $pkg->id)->count());
    }

    public function test_package_seeded_absent_lesson_retaining_only_package_ledger_debit_transfers_debit(): void
    {
        [$student, $teacher] = $this->seedStudentAndTeacher();
        $pkgA = $this->createPackage($student->id, 17, 8, 1500);
        $pkgB = $this->createPackage($student->id, 17, 16, 1650);
        $courseA = $this->createCourse($student->id, $teacher->id, 65, $pkgA->id, 8);
        $courseB = $this->createCourse($student->id, $teacher->id, 65, $pkgB->id, 16);

        // Mirrors package creation seed later marked absent: 0 course-ledger/sign-in rows, only package_session_ledger -1.
        $seeded = ClassSession::create([
            'StudentClassID' => $courseA->ID,
            'SessionDate' => '2026-11-25',
            'StartTime' => '17:00:00',
            'EndTime' => '19:00:00',
            'Status' => 'absent',
        ]);
        PackageDeductionService::deductUnderSlotRule((int) $pkgA->id, (int) $courseA->ID, (int) $seeded->id, 'attended');
        PackageDeductionService::recomputeCounters((int) $pkgA->id);
        $this->assertSame(0, SessionDeductionLedger::where('class_session_id', $seeded->id)->count());

        $res = (new ClassSessionContractReassigner())->reassign((int) $seeded->id, (int) $courseB->ID, 'move seeded absent', null, false);
        $this->assertArrayNotHasKey('error', $res);

        $this->assertSame([0, 8], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame([1, 15], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);
        $this->assertSame(-1, (int) PackageSessionLedger::where('package_id', $pkgB->id)->where('class_session_id', $seeded->id)->sum('delta'));
    }

    public function test_package_seeded_absent_lesson_moved_to_plain_contract_and_back_preserves_charge(): void
    {
        [$student, $teacher] = $this->seedStudentAndTeacher();
        $pkg = $this->createPackage($student->id, 17, 8, 1500);
        $pkgCourse = $this->createCourse($student->id, $teacher->id, 65, $pkg->id, 8);
        $plain = $this->createCourse($student->id, $teacher->id, 65, null, 8);

        $seeded = ClassSession::create([
            'StudentClassID' => $pkgCourse->ID,
            'SessionDate' => '2026-11-25',
            'StartTime' => '17:00:00',
            'EndTime' => '19:00:00',
            'Status' => 'absent',
        ]);
        PackageDeductionService::deductUnderSlotRule((int) $pkg->id, (int) $pkgCourse->ID, (int) $seeded->id, 'attended');
        PackageDeductionService::recomputeCounters((int) $pkg->id);

        // Move package -> plain contract: package is credited and plain contract records durable charge (1 used / 7 remaining).
        $toPlain = (new ClassSessionContractReassigner())->reassign((int) $seeded->id, (int) $plain->ID, 'to plain', null, false);
        $this->assertArrayNotHasKey('error', $toPlain);
        $this->assertSame([0, 8], [(int) $pkg->fresh()->used_sessions, (int) $pkg->fresh()->remaining_sessions]);
        $this->assertSame([1, 7], [(int) $plain->fresh()->UsedSessions, (int) $plain->fresh()->RemainingSessions]);

        // Move plain -> package (undo): plain returns to 0/8 and package is re-debited 1/7.
        $back = (new ClassSessionContractReassigner())->reassign((int) $seeded->id, (int) $pkgCourse->ID, 'back to pkg', null, false);
        $this->assertArrayNotHasKey('error', $back);
        $this->assertSame([0, 8], [(int) $plain->fresh()->UsedSessions, (int) $plain->fresh()->RemainingSessions]);
        $this->assertSame([1, 7], [(int) $pkg->fresh()->used_sessions, (int) $pkg->fresh()->remaining_sessions]);
    }

    public function test_package_seeded_absent_lesson_moved_to_occupied_group_package_slot_and_back_preserves_charge(): void
    {
        [$student1, $teacher] = $this->seedStudentAndTeacher();
        [$student2] = $this->seedStudentAndTeacher();
        $pkgA = $this->createPackage($student1->id, 17, 8, 1500);
        $pkgB = $this->createPackage($student1->id, 17, 10, 1650);
        $courseA = $this->createCourse($student1->id, $teacher->id, 65, $pkgA->id, 8);
        $courseB1 = $this->createCourse($student1->id, $teacher->id, 65, $pkgB->id, 10);
        $courseB2 = $this->createCourse($student2->id, $teacher->id, 65, $pkgB->id, 10);

        // Peer already debits pkgB at 2026-11-25 17:00.
        $this->seedAttendedSession($courseB2, '2026-11-25', '17:00:00', '19:00:00', true);
        $this->assertSame([1, 9], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);

        // Seeded absent lesson has package-only debit on pkgA.
        $seeded = ClassSession::create([
            'StudentClassID' => $courseA->ID,
            'SessionDate' => '2026-11-25',
            'StartTime' => '17:00:00',
            'EndTime' => '19:00:00',
            'Status' => 'absent',
        ]);
        PackageDeductionService::deductUnderSlotRule((int) $pkgA->id, (int) $courseA->ID, (int) $seeded->id, 'attended');
        PackageDeductionService::recomputeCounters((int) $pkgA->id);

        // Move pkgA -> occupied slot in pkgB: pkgA credited (0/8), pkgB slot suppressed (stays 1/9), durable course ledger preserved.
        $toB = (new ClassSessionContractReassigner())->reassign((int) $seeded->id, (int) $courseB1->ID, 'to occupied slot', null, false);
        $this->assertArrayNotHasKey('error', $toB);
        $this->assertSame([0, 8], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame([1, 9], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);

        // Move back pkgB -> pkgA: pkgA is re-debited (1/7) and pkgB stays 1/9 (peer debit intact).
        $back = (new ClassSessionContractReassigner())->reassign((int) $seeded->id, (int) $courseA->ID, 'back to pkgA', null, false);
        $this->assertArrayNotHasKey('error', $back);
        $this->assertSame([1, 7], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame([1, 9], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);
    }

    public function test_package_seeded_absent_lesson_merged_by_retime_preserves_charge_on_reassign(): void
    {
        [$student1, $teacher] = $this->seedStudentAndTeacher();
        [$student2] = $this->seedStudentAndTeacher();
        $pkgA = $this->createPackage($student1->id, 17, 10, 1500);
        $pkgB = $this->createPackage($student1->id, 17, 16, 1650);
        $courseA1 = $this->createCourse($student1->id, $teacher->id, 65, $pkgA->id, 10);
        $courseA2 = $this->createCourse($student2->id, $teacher->id, 65, $pkgA->id, 10);
        $courseB = $this->createCourse($student1->id, $teacher->id, 65, $pkgB->id, 16);

        // Peer occupies 18:00 on pkgA; seeded lesson starts at 16:00, gets marked absent, then retimed into 18:00.
        $this->seedAttendedSession($courseA2, '2026-11-25', '18:00:00', '20:00:00', true);
        $seeded = ClassSession::create([
            'StudentClassID' => $courseA1->ID, 'SessionDate' => '2026-11-25',
            'StartTime' => '16:00:00', 'EndTime' => '18:00:00', 'Status' => 'absent',
        ]);
        PackageDeductionService::deductUnderSlotRule((int) $pkgA->id, (int) $courseA1->ID, (int) $seeded->id, 'attended');
        PackageDeductionService::recomputeCounters((int) $pkgA->id);
        $this->assertSame([2, 8], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);

        // Retime into peer's occupied 18:00 slot: reslotRetimedSession writes a +1 retime reversal (net = 0 on seeded).
        DB::table('ClassSession')->where('id', $seeded->id)->update(['StartTime' => '18:00:00', 'EndTime' => '20:00:00']);
        PackageDeductionService::reslotRetimedSession((int) $seeded->id, '16:00', 'absent');
        $this->assertSame(0, (int) PackageSessionLedger::where('package_id', $pkgA->id)->where('class_session_id', $seeded->id)->sum('delta'));
        $this->assertSame([1, 9], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);

        // Reassign to pkgB: effective package charge is recognized -> pkgB debited (1/15), pkgA stays 1/9, durable ledger preserved.
        $res = (new ClassSessionContractReassigner())->reassign((int) $seeded->id, (int) $courseB->ID, 'move retimed seed', null, false);
        $this->assertArrayNotHasKey('error', $res);
        $this->assertSame([1, 9], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame([1, 15], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);
        $this->assertSame(1, SessionDeductionLedger::where('class_session_id', $seeded->id)->where('student_class_id', $courseB->ID)->count());
    }

    public function test_package_locks_are_acquired_before_first_plain_read_and_group_slot_heir_keeps_debit(): void
    {
        [$student1, $teacher] = $this->seedStudentAndTeacher();
        [$student2] = $this->seedStudentAndTeacher();
        $pkgA = $this->createPackage($student1->id, 17, 10, 1500);
        $pkgB = $this->createPackage($student1->id, 17, 16, 1650);
        $member1 = $this->createCourse($student1->id, $teacher->id, 65, $pkgA->id, 10);
        $member2 = $this->createCourse($student2->id, $teacher->id, 65, $pkgA->id, 10);
        $target = $this->createCourse($student1->id, $teacher->id, 65, $pkgB->id, 16);

        // Carrier (member1) holds the slot debit; member2 shares the exact slot and is also charged (suppressed on pkgA).
        $carrier = $this->seedAttendedSession($member1, '2026-11-28', '10:00:00', '12:00:00', true);
        $peer = $this->seedAttendedSession($member2, '2026-11-28', '10:00:00', '12:00:00', true);
        $this->assertSame([1, 9], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $res = (new ClassSessionContractReassigner())->reassign((int) $carrier->id, (int) $target->ID, 'move carrier', null, false);
        $this->assertArrayNotHasKey('error', $res);

        // Verify course_packages FOR UPDATE lock ran before any plain SELECT (no stale REPEATABLE READ snapshot).
        $pkgLockIdx = null;
        $firstPlainReadIdx = null;
        foreach ($queries as $i => $sql) {
            if ($pkgLockIdx === null && str_contains($sql, 'from `course_packages`') && str_contains($sql, 'for update')) {
                $pkgLockIdx = $i;
            }
            if ($firstPlainReadIdx === null && str_starts_with($sql, 'select ') && !str_contains($sql, 'for update') && !str_contains($sql, 'lock in share mode')) {
                $firstPlainReadIdx = $i;
            }
        }
        $this->assertNotNull($pkgLockIdx, 'expected course_packages FOR UPDATE lock');
        $this->assertTrue($firstPlainReadIdx === null || $pkgLockIdx < $firstPlainReadIdx, 'package lock must precede first plain read');

        // Source package transfers the slot debit to peer (heir) and stays at 1 used / 9 remaining; target is debited 1 / 15.
        $this->assertSame([1, 9], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame(-1, (int) PackageSessionLedger::where('package_id', $pkgA->id)->where('class_session_id', $peer->id)->sum('delta'));
        $this->assertSame([1, 15], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);
    }

    /** The pool's other teacher takes a lesson of course A: [session, courseA, courseB, package, anchorId, substituteId]. */
    private function poolLessonTakenByTheOtherTeacher(string $status = 'scheduled'): array
    {
        [$student, $english] = $this->seedStudentAndTeacher();
        [, $math] = $this->seedStudentAndTeacher();
        DB::table('UserCampus')->insert(['UserID' => $math->id, 'CampusID' => 17, 'Approved' => 1, 'Admin' => 0]); // a substitute counts only for a teacher of some campus (#4835)
        $pkg = $this->createPackage($student->id, 17, 16);
        $from = $this->createCourse($student->id, $english->id, 65, $pkg->id);
        $to = $this->createCourse($student->id, $math->id, 66, $pkg->id);
        $session = $status === 'attended'
            ? $this->seedAttendedSession($from, '2026-12-22', '18:00:00', '20:00:00')
            : ClassSession::create(['StudentClassID' => $from->ID, 'SessionDate' => '2026-12-22', 'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'scheduled']);
        $row = ['student_id' => $student->id, 'day_of_week' => 2, 'subject' => 'synthetic', 'type' => 'normal', 'branch_id' => 17,
            'student_course_id' => $from->ID, 'schedule_date' => '2026-12-22', 'start_time' => '18:00', 'end_time' => '20:00',
            'duration_hours' => 2, 'class_type' => 'one_on_two', 'created_at' => now(), 'updated_at' => now()];
        $anchor = DB::table('schedules')->insertGetId($row + ['teacher_id' => $english->id, 'status' => 'rescheduled', 'deduction' => 0]);
        $substitute = DB::table('schedules')->insertGetId($row + ['teacher_id' => $math->id, 'status' => 'scheduled', 'deduction' => 1, 'original_schedule_id' => $anchor]);

        return [$session, $from, $to, $pkg, $anchor, $substitute];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('poolLessonStates')]
    public function test_pool_lesson_taught_by_the_other_subjects_teacher_moves_to_that_course_without_changing_the_pool(string $status, int $used): void
    {
        [$session, $from, $to, $pkg, $anchor, $substitute] = $this->poolLessonTakenByTheOtherTeacher($status);
        DB::table('ClassSession')->where('id', $session->id)->update(['SubjectID' => 65]);
        $this->assertSame([(int) $to->ID], ClassSessionContractReassigner::poolPeers($from)->pluck('ID')->map(fn ($id) => (int) $id)->all());

        $preview = app(ClassSessionContractReassigner::class)->reassign((int) $session->id, (int) $to->ID, 'shared pool subject', null, true);
        $this->assertArrayNotHasKey('error', $preview);
        $this->assertSame((int) $from->ID, (int) $session->fresh()->StudentClassID, 'a preview writes nothing');
        $this->assertSame('scheduled', DB::table('schedules')->where('id', $substitute)->value('status'));

        $result = app(ClassSessionContractReassigner::class)->reassign((int) $session->id, (int) $to->ID, 'shared pool subject', null, false);
        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame((int) $to->ID, (int) $session->fresh()->StudentClassID);
        $this->assertSame(66, (int) $session->fresh()->SubjectID);
        $this->assertSame(['superseded', 'superseded'], DB::table('schedules')->whereIn('id', [$anchor, $substitute])->orderBy('id')->pluck('status')->all());
        $this->assertSame($used, (int) $pkg->fresh()->used_sessions, 'one shared pool: the balance must not move');
        $this->assertSame($used, (int) $to->fresh()->UsedSessions);
        $this->assertSame(0, (int) $from->fresh()->UsedSessions);
        if ($status === 'attended') {
            $this->assertSame(66, (int) StudentSignIn::query()->where('ClassSessionID', $session->id)->value('SubjectID'));
            $this->assertSame([(int) $to->ID], PackageSessionLedger::query()->where('class_session_id', $session->id)->pluck('student_class_id')->unique()->map(fn ($id) => (int) $id)->values()->all());
        }
        $this->assertDatabaseHas('class_session_reassignments', ['class_session_id' => $session->id, 'old_student_class_id' => $from->ID, 'new_student_class_id' => $to->ID]);
    }

    public function test_the_one_running_pool_course_of_a_teacher_is_the_target_and_two_are_never_guessed(): void
    {
        [, $from, $to] = $this->poolLessonTakenByTheOtherTeacher();
        $this->assertSame((int) $to->ID, ClassSessionContractReassigner::substituteTarget($from, (int) $to->TeacherID));
        $this->assertNull(ClassSessionContractReassigner::substituteTarget($from, (int) $from->TeacherID));
        $this->assertNull(ClassSessionContractReassigner::substituteTarget($from, 999999));

        $this->createCourse((int) $from->StudentID, (int) $to->TeacherID, 69, (int) $from->PackageID);
        $this->assertNull(ClassSessionContractReassigner::substituteTarget($from, (int) $to->TeacherID));
    }

    public function test_an_attended_pool_lesson_moved_to_the_other_subject_credits_that_courses_teacher(): void
    {
        [$session, $from, $to] = $this->poolLessonTakenByTheOtherTeacher('attended');
        StudentSignIn::query()->where('ClassSessionID', $session->id)->update(['TeacherID' => $from->TeacherID]);

        $result = app(ClassSessionContractReassigner::class)->reassign((int) $session->id, (int) $to->ID, 'shared pool subject', null, false);
        $this->assertArrayNotHasKey('error', $result);
        // Once the pair is retired, part-time pay falls back to the sign-in's teacher: it must be who taught.
        $this->assertSame((int) $to->TeacherID, (int) StudentSignIn::query()->where('ClassSessionID', $session->id)->value('TeacherID'));
    }

    public static function poolLessonStates(): array
    {
        return ['not yet marked' => ['scheduled', 0], 'already marked under the wrong subject' => ['attended', 1]];
    }

    public function test_a_lesson_never_changes_subject_unless_the_target_courses_teacher_taught_it_in_the_same_pool(): void
    {
        [$session, $from, $to, , $anchor, $substitute] = $this->poolLessonTakenByTheOtherTeacher();
        $reassigner = app(ClassSessionContractReassigner::class);

        // Another subject outside the pool stays refused, as before.
        $outside = $this->createCourse((int) $from->StudentID, (int) $to->TeacherID, 66);
        $this->assertSame('新舊課程合約的學生或科目不一致，拒絕改派。', $reassigner->reassign((int) $session->id, (int) $outside->ID, 'x', null, false)['error'] ?? null);

        // No substitute: the lesson is still the original subject's own lesson.
        DB::table('schedules')->whereIn('id', [$anchor, $substitute])->update(['status' => 'superseded']);
        $this->assertStringContainsString('不是目標課程的老師', $reassigner->reassign((int) $session->id, (int) $to->ID, 'x', null, false)['error'] ?? '');
        $this->assertSame((int) $from->ID, (int) $session->fresh()->StudentClassID);
        $this->assertDatabaseCount('class_session_reassignments', 0);
    }

    /** The shape of the lessons the correction used to refuse (#6530): re-dated and given to the pool's other teacher. */
    #[\PHPUnit\Framework\Attributes\DataProvider('redatedLessons')]
    public function test_a_lesson_moved_to_another_day_and_given_to_the_other_teacher_can_be_corrected(string $status, bool $movedTwice, bool $v2): void
    {
        config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2' => $v2]]);
        [$session, $from, $to, $pkg, $anchor, $substitute] = $this->poolLessonTakenByTheOtherTeacher($status);
        $row = (array) DB::table('schedules')->where('id', $anchor)->first();
        unset($row['id']);
        // The lesson was due 2027-01-11; the anchor row stays there and marks that slot as moved away.
        $original = $movedTwice ? DB::table('schedules')->insertGetId(['schedule_date' => '2027-01-11'] + $row) : null;
        DB::table('schedules')->where('id', $anchor)->update($movedTwice
            ? ['schedule_date' => '2026-12-28', 'original_schedule_id' => $original] : ['schedule_date' => '2027-01-11']);
        if ($v2) {
            DB::table('schedules')->where('id', $substitute)->update(['original_schedule_date' => '2027-01-11', 'original_start_time' => '18:00']);
        }
        // Another lesson of the course was once moved away from the new slot: its marker is not ours.
        $foreign = DB::table('schedules')->insertGetId($row);
        $kept = array_values(array_filter([$original, $anchor, $foreign]));

        $preview = app(ClassSessionContractReassigner::class)->reassign((int) $session->id, (int) $to->ID, 'shared pool subject', null, true);
        $this->assertArrayNotHasKey('error', $preview, (string) json_encode($preview, JSON_UNESCAPED_UNICODE));
        $this->assertSame('scheduled', DB::table('schedules')->where('id', $substitute)->value('status'), 'a preview writes nothing');

        $this->assertArrayNotHasKey('error', app(ClassSessionContractReassigner::class)->reassign((int) $session->id, (int) $to->ID, 'shared pool subject', null, false));
        $this->assertSame((int) $to->ID, (int) $session->fresh()->StudentClassID);
        $this->assertSame('superseded', DB::table('schedules')->where('id', $substitute)->value('status'));
        $this->assertSame(array_fill(0, count($kept), 'rescheduled'), DB::table('schedules')->whereIn('id', $kept)->pluck('status')->all(), 'the original slot stays moved away');
        $this->assertSame([(int) $to->ID], ClassSession::query()->pluck('StudentClassID')->map(fn ($id) => (int) $id)->all(), 'no lesson came back');
        $this->assertSame($status === 'attended' ? 1 : 0, (int) $pkg->fresh()->used_sessions);
        if ($status === 'attended') {
            $signIn = StudentSignIn::query()->where('ClassSessionID', $session->id)->firstOrFail();
            $this->assertSame([(int) $to->ID, 66, (int) $to->TeacherID], [(int) $signIn->StudentClassID, (int) $signIn->SubjectID, (int) $signIn->TeacherID]);
        }
        $this->assertSame(0, (int) DB::selectOne(\App\Services\SubstituteScheduleService::POOL_OTHER_SUBJECT_SUBSTITUTE_SQL)->c);
    }

    /** Locked pay: never changed as a side effect; the administrator's own correction leaves the locked line and the bill as they are. */
    public function test_locked_pay_stops_the_automatic_move_and_a_correction_touches_neither_pay_line_nor_bill(): void
    {
        [$session, $from, $to] = $this->poolLessonTakenByTheOtherTeacher('attended');
        $run = DB::table('payroll_runs')->insertGetId(['branch_id' => 17, 'month' => '2026-12', 'status' => 'locked', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payroll_run_lines')->insert(['run_id' => $run, 'class_session_id' => $session->id, 'teacher_id' => $to->TeacherID, 'hours' => 2,
            'base_rate' => 400, 'session_salary' => 800, 'payload' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        \App\Models\Invoice::query()->create(['StudentID' => $from->StudentID, 'StudentClassID' => $from->ID, 'TotalAmount' => 26400, 'PaidAmount' => 26400,
            'Status' => 'paid', 'IssueDate' => '2026-12-01', 'DueDate' => '2026-12-10', 'InvoiceNo' => 'T-6530']);
        $money = fn () => [DB::table('payroll_run_lines')->get()->toJson(), DB::table('Invoice')->get()->toJson()];
        $before = $money();
        $reassigner = app(ClassSessionContractReassigner::class);

        $auto = $reassigner->reassign((int) $session->id, (int) $to->ID, 'auto', null, false, (int) $to->TeacherID);
        $this->assertStringContainsString('鐘點已經結算', $auto['error'] ?? '');
        $this->assertSame((int) $from->ID, (int) $session->fresh()->StudentClassID);

        $this->assertArrayNotHasKey('error', $reassigner->reassign((int) $session->id, (int) $to->ID, 'by an administrator', null, false));
        $this->assertSame((int) $to->ID, (int) $session->fresh()->StudentClassID);
        $this->assertSame($before, $money());
    }

    public static function redatedLessons(): array
    {
        return ['not yet marked' => ['scheduled', false, false], 'already marked' => ['attended', false, false],
            'moved twice' => ['scheduled', true, false], 'occurrence flag on' => ['attended', false, true]];
    }

    /** A lesson that has anything else at its slot, or hanging off its rows, is not a simple substitution. */
    #[\PHPUnit\Framework\Attributes\DataProvider('notASimpleSubstitution')]
    public function test_pool_lesson_is_refused_when_its_substitution_is_not_one_clean_pair(string $case): void
    {
        [$session, $from, $to, , $anchor, $substitute] = $this->poolLessonTakenByTheOtherTeacher();
        if (str_starts_with($case, 'anchor on another day')) {
            DB::table('schedules')->where('id', $anchor)->update(['schedule_date' => '2026-12-21']
                + (str_ends_with($case, 'of another course') ? ['student_course_id' => $to->ID] : []));
        }
        if (str_ends_with($case, 'of another course')) {
            // the wrong anchor is the whole case
        } elseif (str_contains($case, 'another link to the anchor')) {
            $row = (array) DB::table('schedules')->where('id', $substitute)->first();
            unset($row['id']);
            DB::table('schedules')->insert(['schedule_date' => '2026-12-29'] + $row);
        } else {
            $row = (array) DB::table('schedules')->where('id', $substitute)->first();
            unset($row['id']);
            DB::table('schedules')->insert(['type' => 'extra', 'original_schedule_id' => null] + $row);
        }
        $before = DB::table('schedules')->orderBy('id')->get()->toJson();

        $result = app(ClassSessionContractReassigner::class)->reassign((int) $session->id, (int) $to->ID, 'x', null, false);

        $this->assertArrayHasKey('error', $result);
        $this->assertSame($before, DB::table('schedules')->orderBy('id')->get()->toJson());
        $this->assertSame((int) $from->ID, (int) $session->fresh()->StudentClassID);
    }

    public static function notASimpleSubstitution(): array
    {
        return [['anchor on another day of another course'], ['anchor on another day, another link to the anchor'],
            ['anchor on another day, another row at the slot'], ['another link to the anchor'], ['another row at the slot']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notPlainCourses')]
    public function test_only_paid_per_lesson_courses_at_the_home_campus_are_cross_subject_targets(array $patch, bool $onSource): void
    {
        [$session, $from, $to] = $this->poolLessonTakenByTheOtherTeacher();
        DB::table('StudentClass')->where('ID', $onSource ? $from->ID : $to->ID)->update($patch);

        $this->assertCount(0, ClassSessionContractReassigner::poolPeers($from->fresh()));
        $this->assertSame('新舊課程合約的學生或科目不一致，拒絕改派。',
            app(ClassSessionContractReassigner::class)->reassign((int) $session->id, (int) $to->ID, 'x', null, false)['error'] ?? null);
    }

    public static function notPlainCourses(): array
    {
        return [
            'free study hall target' => [['ClassType' => 'tutoring'], false],
            'monthly target' => [['ScheduleMode' => 'date'], false],
            'target taught at another campus' => [['teaching_campus_id' => 3], false],
            'source taught at another campus' => [['teaching_campus_id' => 3], true],
        ];
    }
}
