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

        // Two lessons exhaust oldPkg (2/2).
        $this->seedAttendedSession($oldCourse, '2026-11-06', '18:00:00', '20:00:00', true);
        $this->seedAttendedSession($oldCourse, '2026-11-13', '18:00:00', '20:00:00', true);
        // Third lesson attended on oldCourse after oldPkg was already at 0 (no package ledger debit on oldPkg).
        $overSession = $this->seedAttendedSession($oldCourse, '2026-11-28', '10:00:00', '12:00:00', false);
        DB::table('StudentClass')->where('ID', $oldCourse->ID)->update(['Stop' => 1]);

        $res = (new ClassSessionContractReassigner())->reassign((int) $overSession->id, (int) $newCourse->ID, 'move overused lesson', null, false);
        $this->assertArrayNotHasKey('error', $res);

        // Old package remains accurately exhausted (2/2, remaining 0); it was NOT falsely credited back to 1/2.
        $this->assertSame([2, 0], [(int) $oldPkg->fresh()->used_sessions, (int) $oldPkg->fresh()->remaining_sessions]);
        // New package is debited (-1) and accurately reflects 1 used / 15 remaining.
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

        // Dry run must leave both packages and ledgers untouched.
        $dry = (new ClassSessionContractReassigner())->reassign((int) $session->id, (int) $courseB->ID, 'preview', null, true);
        $this->assertArrayNotHasKey('error', $dry);
        $this->assertSame([1, 7], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame([0, 16], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);
        $this->assertSame(0, PackageSessionLedger::where('package_id', $pkgB->id)->count());

        // Real move transfers debit from pkgA to pkgB.
        $res = (new ClassSessionContractReassigner())->reassign((int) $session->id, (int) $courseB->ID, 'move to pkgB', null, false);
        $this->assertArrayNotHasKey('error', $res);
        $this->assertSame([0, 8], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame([1, 15], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);

        // Moving back (undo) restores pkgA and credits pkgB cleanly.
        $undo = (new ClassSessionContractReassigner())->reassign((int) $session->id, (int) $courseA->ID, 'undo', null, false);
        $this->assertArrayNotHasKey('error', $undo);
        $this->assertSame([1, 7], [(int) $pkgA->fresh()->used_sessions, (int) $pkgA->fresh()->remaining_sessions]);
        $this->assertSame([0, 16], [(int) $pkgB->fresh()->used_sessions, (int) $pkgB->fresh()->remaining_sessions]);
    }

    public function test_reassigning_uncharged_scheduled_session_into_package_does_not_debit_package(): void
    {
        [$student, $teacher] = $this->seedStudentAndTeacher();
        $pkg = $this->createPackage($student->id, 17, 16, 1650);
        $plain = $this->createCourse($student->id, $teacher->id, 65, null, 8);
        $pkgCourse = $this->createCourse($student->id, $teacher->id, 65, $pkg->id, 16);
        $session = ClassSession::create([
            'StudentClassID' => $plain->ID,
            'SessionDate' => '2026-12-18',
            'StartTime' => '17:00:00',
            'EndTime' => '19:00:00',
            'Status' => 'scheduled',
        ]);

        $res = (new ClassSessionContractReassigner())->reassign((int) $session->id, (int) $pkgCourse->ID, 'move future slot', null, false);
        $this->assertArrayNotHasKey('error', $res);
        $this->assertSame([0, 16], [(int) $pkg->fresh()->used_sessions, (int) $pkg->fresh()->remaining_sessions]);
        $this->assertSame(0, PackageSessionLedger::where('package_id', $pkg->id)->count());
    }
}
