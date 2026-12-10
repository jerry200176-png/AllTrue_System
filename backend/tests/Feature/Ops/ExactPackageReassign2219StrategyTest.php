<?php

namespace Tests\Feature\Ops;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LearningRecord;
use App\Models\PackageSessionLedger;
use App\Operations\Strategies\ExactPackageReassign2219Strategy;
use App\Services\BillingPayableResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class ExactPackageReassign2219StrategyTest extends TestCase
{
    use RefreshDatabase;

    private const REF = ['decision_reference' => ExactPackageReassign2219Strategy::REF];

    private function seedCase(): void
    {
        $m = ExactPackageReassign2219Strategy::MANIFESTS[ExactPackageReassign2219Strategy::REF];

        DB::table('Campus')->insertOrIgnore(['id' => 17, 'name' => 'Test Campus 17', 'code' => 'c17']);
        foreach ([151 => 't151', 289 => 't289', 85 => 'd85'] as $uid => $login) {
            DB::table('User')->insertOrIgnore([
                'id' => $uid, 'LoginName' => $login, 'PSW' => bcrypt('Secret123!'),
                'Name' => "User {$uid}", 'type' => $uid === 85 ? 'D' : 'T',
            ]);
        }
        DB::table('Student')->insert([
            'id' => 2219, 'name' => 'Student 2219', 'CampusID' => 17, 'ClassID' => 7,
            'enable' => 1, 'status' => 'active',
        ]);
        DB::table('course_packages')->insert([
            'id' => 170, 'student_id' => 2219, 'campus_id' => 17, 'name' => 'Old 16-session pkg',
            'billing_mode' => 'count', 'total_sessions' => 16, 'remaining_sessions' => 0, 'used_sessions' => 16,
            'rate' => 1500, 'rate_unit' => 'session', 'class_type' => 'one_on_two',
            'paid' => 1, 'paid_at' => '2026-08-30', 'stop' => 0, 'enabled' => 1,
            'created_at' => '2026-08-22 12:23:03', 'updated_at' => '2026-11-23 22:03:28',
        ]);

        // Old package courses 3327 (math) & 3328 (english), each with 8 package-debited + 1 over-used session = 9 used.
        $baseOld = [
            'StudentID' => 2219, 'GradeID' => 7, 'by1' => 1, 'Period' => 4, 'TotalHours' => 0, 'Charge' => 24000, 'Pay' => 0,
            'Paid' => 1, 'PayDate' => '2026-08-30', 'Disconunt' => 0, 'Rate' => 1500, 'rate_unit' => 'session',
            'PackageID' => 170, 'PackageTotalSessions' => 16, 'Stop' => 1, 'SessionCount' => 16,
            'RemainingSessions' => 7, 'UsedSessions' => 9, 'SessionDuration' => 120, 'PurchasedMinutes' => 1920,
            'RemainingMinutes' => 840, 'ScheduleMode' => 'count', 'ClassType' => 'one_on_two',
            'deduction_basis' => 'fixed_session',
        ];
        DB::table('StudentClass')->insert([
            $baseOld + ['ID' => 3327, 'SubjectID' => 66, 'TeacherID' => 289, 'StartDate' => '2026-10-01 00:00:00', 'week' => 1, 'time' => '17:00:00'],
            $baseOld + ['ID' => 3328, 'SubjectID' => 65, 'TeacherID' => 151, 'StartDate' => '2026-09-01 00:00:00', 'week' => 5, 'time' => '18:00:00'],
        ]);

        // Seed 8 attended sessions on 3327 + 8 attended sessions on 3328 that exhausted Package 170 (16/16).
        $pkgDatesEng = ['2026-09-04', '2026-09-11', '2026-09-18', '2026-10-02', '2026-10-30', '2026-11-06', '2026-11-13', '2026-11-20'];
        $pkgDatesMath = ['2026-10-05', '2026-10-12', '2026-10-19', '2026-10-26', '2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23'];
        $sid = 40001;
        foreach ([[3328, 65, 151, $pkgDatesEng, '18:00:00', '20:00:00'], [3327, 66, 289, $pkgDatesMath, '17:00:00', '19:00:00']] as [$cid, $sub, $tid, $dates, $st, $et]) {
            foreach ($dates as $d) {
                $id = $sid++;
                DB::table('ClassSession')->insert([
                    'id' => $id, 'StudentClassID' => $cid, 'SessionDate' => $d,
                    'StartTime' => $st, 'EndTime' => $et, 'Status' => 'attended',
                    'created_at' => "{$d} 10:00:00", 'updated_at' => "{$d} 20:00:00",
                ]);
                DB::table('StudentSingIn')->insert([
                    'StudentClassID' => $cid, 'StudentID' => 2219, 'TeacherID' => $tid, 'GradeID' => 7,
                    'SubjectID' => $sub, 'Get1byID' => 1, 'Hours' => 2,
                    'SignInDT' => "{$d} {$st}", 'SignOutDT' => "{$d} {$et}",
                    'CampusID' => 17, 'ClassSessionID' => $id, 'SessionDeducted' => 1, 'Status' => 'present',
                ]);
                DB::table('session_deduction_ledger')->insert([
                    'student_class_id' => $cid, 'class_session_id' => $id, 'event_type' => 'deduct', 'source' => 'attendance',
                ]);
                DB::table('package_session_ledger')->insert([
                    'package_id' => 170, 'student_class_id' => $cid, 'class_session_id' => $id, 'delta' => -1, 'reason' => 'attendance',
                ]);
            }
        }

        // Over-used 9th sessions on 3328 (48480, 11/28) and 3327 (48876, 11/30) — NO package_session_ledger debit on 170.
        foreach ([
            [48480, 3328, 65, 151, '2026-11-28', '10:00:00', '12:00:00', 27355],
            [48876, 3327, 66, 289, '2026-11-30', '17:00:00', '19:00:00', 27568],
        ] as [$csId, $cid, $sub, $tid, $d, $st, $et, $lrId]) {
            DB::table('ClassSession')->insert([
                'id' => $csId, 'StudentClassID' => $cid, 'SessionDate' => $d,
                'StartTime' => $st, 'EndTime' => $et, 'Status' => 'attended',
                'created_at' => "{$d} 09:00:00", 'updated_at' => "{$d} 19:00:00",
            ]);
            DB::table('StudentSingIn')->insert([
                'StudentClassID' => $cid, 'StudentID' => 2219, 'TeacherID' => $tid, 'GradeID' => 7,
                'SubjectID' => $sub, 'Get1byID' => 1, 'Hours' => 2,
                'SignInDT' => "{$d} {$st}", 'SignOutDT' => "{$d} {$et}",
                'CampusID' => 17, 'ClassSessionID' => $csId, 'SessionDeducted' => 1, 'Status' => 'present',
            ]);
            DB::table('session_deduction_ledger')->insert([
                'student_class_id' => $cid, 'class_session_id' => $csId, 'event_type' => 'deduct', 'source' => 'attendance',
            ]);
            DB::table('LearningRecord')->insert([
                'id' => $lrId, 'StudentID' => 0, 'StudentClassID' => $cid, 'ClassSessionID' => $csId,
                'TeacherID' => $tid, 'ApprovedBy' => 85, 'ApprovedAt' => '2026-12-03 19:37:01',
                'SessionDeducted' => 0, 'SessionDate' => $d, 'StartTime' => $st, 'EndTime' => $et,
                'Status' => 'approved', 'Content' => 'Teacher approved feedback',
                'created_at' => "{$d} 12:00:00", 'updated_at' => '2026-12-03 19:37:01',
            ]);
        }

        // Waived 5244 & 5245 + stale past scheduled sessions 41726, 52256, 52264.
        $baseNew = [
            'StudentID' => 2219, 'GradeID' => 7, 'by1' => 2, 'Period' => 4, 'TotalHours' => 16, 'Charge' => 13200, 'Pay' => 0,
            'Paid' => 0, 'Disconunt' => 0, 'Rate' => 1650, 'rate_unit' => 'session', 'PackageID' => null,
            'SessionCount' => 8, 'SessionDuration' => 120, 'PurchasedMinutes' => 960,
            'ScheduleMode' => 'count', 'ClassType' => 'one_on_two', 'deduction_basis' => 'fixed_session',
        ];
        foreach ([
            $baseNew + ['ID' => 5244, 'SubjectID' => 66, 'TeacherID' => 289, 'StartDate' => '2026-11-30 00:00:00', 'Stop' => 1, 'closed_reason' => 'waived', 'UsedSessions' => 0, 'RemainingSessions' => 8, 'RemainingMinutes' => 960],
            $baseNew + ['ID' => 5245, 'SubjectID' => 65, 'TeacherID' => 151, 'StartDate' => '2026-11-27 00:00:00', 'Stop' => 1, 'closed_reason' => 'waived', 'UsedSessions' => 0, 'RemainingSessions' => 8, 'RemainingMinutes' => 960],
            $baseNew + ['ID' => 5319, 'SubjectID' => 65, 'TeacherID' => 151, 'StartDate' => '2026-11-27 00:00:00', 'EndDate' => '2027-01-15 00:00:00', 'Stop' => 0, 'closed_reason' => null, 'UsedSessions' => 0, 'RemainingSessions' => 8, 'RemainingMinutes' => 960, 'week' => 5, 'time' => '17:00:00'],
            $baseNew + ['ID' => 5339, 'SubjectID' => 66, 'TeacherID' => 289, 'StartDate' => '2026-11-30 00:00:00', 'Stop' => 0, 'closed_reason' => null, 'UsedSessions' => 1, 'RemainingSessions' => 7, 'RemainingMinutes' => 840, 'week' => 1, 'time' => '19:00:00'],
        ] as $row) {
            DB::table('StudentClass')->insert($row);
        }

        foreach ([
            [41726, 3328, '2026-10-23', '17:00:00', '19:00:00'],
            [52256, 5244, '2026-11-30', '19:00:00', '21:00:00'],
            [52264, 5245, '2026-11-27', '17:00:00', '19:00:00'],
        ] as [$csId, $cid, $d, $st, $et]) {
            DB::table('ClassSession')->insert([
                'id' => $csId, 'StudentClassID' => $cid, 'SessionDate' => $d,
                'StartTime' => $st, 'EndTime' => $et, 'Status' => 'scheduled',
                'created_at' => '2026-12-02 22:31:07', 'updated_at' => '2026-12-04 00:46:05',
            ]);
        }

        // 5319 sessions (8 scheduled)
        $dates5319 = ['2026-11-27', '2026-12-04', '2026-12-11', '2026-12-18', '2026-12-25', '2027-01-01', '2027-01-08', '2027-01-15'];
        foreach ($m['close_english_session_ids'] as $i => $csId) {
            DB::table('ClassSession')->insert([
                'id' => $csId, 'StudentClassID' => 5319, 'SessionDate' => $dates5319[$i],
                'StartTime' => '17:00:00', 'EndTime' => '19:00:00', 'Status' => 'scheduled',
                'created_at' => '2026-12-07 13:53:35', 'updated_at' => '2026-12-07 14:26:18',
            ]);
        }

        // 5339 sessions (52818 completed + blank pending LR 28420, 52819 leave + SignIn 22138, plus 7 scheduled incl. auto-extended 52963)
        DB::table('ClassSession')->insert([
            'id' => 52818, 'StudentClassID' => 5339, 'SessionDate' => '2026-11-30',
            'StartTime' => '19:00:00', 'EndTime' => '21:00:00', 'Status' => 'completed',
            'created_at' => '2026-12-07 14:28:46', 'updated_at' => '2026-12-07 14:28:46',
        ]);
        DB::table('LearningRecord')->insert([
            'id' => 28420, 'StudentID' => 0, 'StudentClassID' => 5339, 'ClassSessionID' => 52818,
            'TeacherID' => 289, 'SessionDeducted' => 0, 'SessionDate' => '2026-11-30',
            'StartTime' => '19:00:00', 'EndTime' => '21:00:00', 'Status' => 'pending', 'Content' => '',
            'created_at' => '2026-12-07 14:28:46', 'updated_at' => '2026-12-07 14:28:46',
        ]);
        DB::table('ClassSession')->insert([
            'id' => 52819, 'StudentClassID' => 5339, 'SessionDate' => '2026-12-07',
            'StartTime' => '19:00:00', 'EndTime' => '21:00:00', 'Status' => 'leave',
            'created_at' => '2026-12-07 14:28:46', 'updated_at' => '2026-12-07 19:05:21',
        ]);
        DB::table('StudentSingIn')->insert([
            'id' => 22138, 'StudentClassID' => 5339, 'StudentID' => 2219, 'TeacherID' => 289, 'RecordedByUserID' => 289,
            'GradeID' => 7, 'SubjectID' => 66, 'Get1byID' => 2, 'Hours' => null,
            'SignInDT' => '2026-12-07 19:00:00', 'SignOutDT' => '2026-12-07 21:00:00', 'MDT' => '2026-12-07 19:05:21',
            'CampusID' => 17, 'ClassSessionID' => 52819, 'SessionDeducted' => 0, 'Status' => 'leave',
        ]);
        $dates5339 = ['2026-12-14', '2026-12-21', '2026-12-28', '2027-01-04', '2027-01-11', '2027-01-18', '2027-01-25'];
        foreach ($m['close_math_scheduled_session_ids'] as $i => $csId) {
            DB::table('ClassSession')->insert([
                'id' => $csId, 'StudentClassID' => 5339, 'SessionDate' => $dates5339[$i],
                'StartTime' => '19:00:00', 'EndTime' => '21:00:00', 'Status' => 'scheduled',
                'created_at' => '2026-12-07 14:28:46', 'updated_at' => '2026-12-07 14:28:46',
            ]);
        }

        // Historical paid invoice 1628 for old package 170.
        DB::table('Invoice')->insert([
            'id' => 1628, 'StudentID' => 2219, 'StudentClassID' => 3327,
            'IssueDate' => '2026-08-30', 'TotalAmount' => 24000, 'PaidAmount' => 24000,
            'Status' => 'paid', 'ScheduleModeAtIssue' => 'count',
        ]);
    }

    public function test_plan_execute_verify_and_idempotent_rerun_succeed(): void
    {
        $this->seedCase();
        $strategy = new ExactPackageReassign2219Strategy();

        $plan = $strategy->plan(self::REF);
        $this->assertTrue($plan['ok'], json_encode($plan['errors']));
        $this->assertSame('before', $plan['state']);
        $this->assertSame(9, $plan['counts']['old_eng_used']);
        $this->assertSame(9, $plan['counts']['old_math_used']);

        $result = $strategy->execute($plan, ['operation_id' => 'test-op-2219']);
        $this->assertTrue($result['ok']);
        $newPkgId = (int) $result['new_package_id'];
        $newEngId = (int) $result['new_english_course_id'];
        $newMathId = (int) $result['new_math_course_id'];
        $newInvoiceId = (int) $result['new_invoice_id'];

        $verify = $strategy->verify($plan, $result);
        $this->assertTrue($verify['ok'], json_encode($verify['errors']));

        // Assert old package 170 settled cleanly at 16/16; old 3327 & 3328 at 8 used each.
        $oldPkg = CoursePackage::findOrFail(170);
        $this->assertSame([16, 0, 1, 'settled'], [(int) $oldPkg->used_sessions, (int) $oldPkg->remaining_sessions, (int) $oldPkg->stop, (string) $oldPkg->closed_reason]);
        $this->assertSame(8, (int) DB::table('StudentClass')->where('ID', 3328)->value('UsedSessions'));
        $this->assertSame(8, (int) DB::table('StudentClass')->where('ID', 3327)->value('UsedSessions'));

        // Assert 5319 & 5339 waived, 0 used, all sessions cancelled, duplicate blank LR 28420 deleted.
        $this->assertSame('waived', DB::table('StudentClass')->where('ID', 5319)->value('closed_reason'));
        $this->assertSame('waived', DB::table('StudentClass')->where('ID', 5339)->value('closed_reason'));
        $this->assertSame(0, (int) DB::table('StudentClass')->where('ID', 5339)->value('UsedSessions'));
        $this->assertNull(LearningRecord::find(28420));
        $this->assertSame('cancelled', ClassSession::findOrFail(52818)->Status);
        $this->assertSame('cancelled', ClassSession::findOrFail(52819)->Status);
        $this->assertSame('cancelled', ClassSession::findOrFail(52963)->Status);
        $this->assertNotNull(DB::table('StudentSingIn')->where('id', 22138)->value('VoidedAt'));
        $this->assertSame('leave', $result['snapshot']['session_52819']['Status'] ?? null);
        $this->assertArrayHasKey('VoidedAt', $result['snapshot']['signin_22138'] ?? []);
        $this->assertNull($result['snapshot']['signin_22138']['VoidedAt']);
        foreach ([41726, 52256, 52264] as $staleId) {
            $this->assertSame('cancelled', ClassSession::findOrFail($staleId)->Status);
        }

        // Assert new 16-session package: 2 used / 14 remaining, ledger net = -2, approved LRs moved intact.
        $newPkg = CoursePackage::findOrFail($newPkgId);
        $this->assertSame([16, 2, 14, 1650], [(int) $newPkg->total_sessions, (int) $newPkg->used_sessions, (int) $newPkg->remaining_sessions, (int) round((float) $newPkg->rate)]);
        $this->assertSame(-2, (int) PackageSessionLedger::where('package_id', $newPkgId)->sum('delta'));
        $this->assertSame($newEngId, (int) DB::table('ClassSession')->where('id', 48480)->value('StudentClassID'));
        $this->assertSame($newEngId, (int) DB::table('LearningRecord')->where('id', 27355)->value('StudentClassID'));
        $this->assertSame($newMathId, (int) DB::table('ClassSession')->where('id', 48876)->value('StudentClassID'));
        $this->assertSame($newMathId, (int) DB::table('LearningRecord')->where('id', 27568)->value('StudentClassID'));

        // Assert exact 7 future scheduled dates per subject (incl. 2027-01-01 English, excl. 2026-12-07 Math).
        $this->assertSame(
            ['2026-12-11', '2026-12-18', '2026-12-25', '2027-01-01', '2027-01-08', '2027-01-15', '2027-01-22'],
            DB::table('ClassSession')->where('StudentClassID', $newEngId)->where('Status', 'scheduled')->orderBy('SessionDate')
                ->pluck('SessionDate')->map(fn ($d) => substr((string) $d, 0, 10))->all()
        );
        $this->assertSame(
            ['2026-12-14', '2026-12-21', '2026-12-28', '2027-01-04', '2027-01-11', '2027-01-18', '2027-01-25'],
            DB::table('ClassSession')->where('StudentClassID', $newMathId)->where('Status', 'scheduled')->orderBy('SessionDate')
                ->pluck('SessionDate')->map(fn ($d) => substr((string) $d, 0, 10))->all()
        );

        // Assert combined unpaid NT$26,400 invoice with two NT$13,200 line items and no amount_pending_confirmation.
        $inv = DB::table('Invoice')->where('id', $newInvoiceId)->first();
        $this->assertSame([2219, $newEngId, 26400, 0, 'unpaid'], [(int) $inv->StudentID, (int) $inv->StudentClassID, (int) $inv->TotalAmount, (int) $inv->PaidAmount, (string) $inv->Status]);
        $this->assertSame(26400, (int) DB::table('InvoiceItem')->where('InvoiceID', $newInvoiceId)->sum('Amount'));
        $this->assertSame(2, DB::table('InvoiceItem')->where('InvoiceID', $newInvoiceId)->count());
        $lead = \App\Models\StudentClass::findOrFail($newEngId);
        $verdict = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([$newEngId], [$lead])[$newEngId] ?? [];
        $this->assertFalse(BillingPayableResolver::isAmountPendingConfirmation($lead, $verdict));

        // Assert audit row persisted, sign-in snapshot captured before overwrite, and idempotent re-plan/re-execute.
        $this->assertSame(1, (int) ($result['snapshot']['moved_english_signin']['Get1byID'] ?? 0));
        $this->assertSame(3328, (int) ($result['snapshot']['moved_english_signin']['StudentClassID'] ?? 0));
        $this->assertSame(1, (int) ($result['snapshot']['moved_math_signin']['Get1byID'] ?? 0));
        $this->assertSame(3327, (int) ($result['snapshot']['moved_math_signin']['StudentClassID'] ?? 0));
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'pop.package_reassign_2219', 'outcome' => 'success']);
        $afterPlan = $strategy->plan(self::REF);
        $this->assertTrue($afterPlan['ok']);
        $this->assertSame('after', $afterPlan['state']);
        $rerun = $strategy->execute($afterPlan, ['operation_id' => 'test-op-2219-retry']);
        $this->assertTrue($rerun['already_applied']);
    }

    public function test_refuses_when_lr_28420_has_teacher_content_or_unpaid_invoice_exists(): void
    {
        $this->seedCase();
        DB::table('LearningRecord')->where('id', 28420)->update(['Content' => 'Teacher wrote content']);
        $strategy = new ExactPackageReassign2219Strategy();

        $plan = $strategy->plan(self::REF);
        $this->assertFalse($plan['ok']);
        $this->assertContains('lr_28420_not_blank_pending', $plan['errors']);
        $this->expectException(RuntimeException::class);
        $strategy->execute($plan, ['operation_id' => 'test-op-drift']);
    }

    public function test_refuses_when_teacher_has_cross_campus_conflict_on_new_future_slot(): void
    {
        $this->seedCase();
        DB::table('Campus')->insertOrIgnore(['id' => 15, 'name' => 'Test Campus 15', 'code' => 'c15']);
        DB::table('Student')->insert(['id' => 9901, 'name' => 'Other Student', 'CampusID' => 15, 'ClassID' => 7, 'enable' => 1, 'status' => 'active']);
        DB::table('StudentClass')->insert([
            'ID' => 9901, 'StudentID' => 9901, 'GradeID' => 7, 'SubjectID' => 65, 'TeacherID' => 151,
            'by1' => 1, 'Period' => 4, 'StartDate' => '2027-01-01 00:00:00', 'TotalHours' => 16, 'Charge' => 13200,
            'Pay' => 0, 'Paid' => 0, 'Disconunt' => 0, 'Rate' => 1650, 'rate_unit' => 'session',
            'ScheduleMode' => 'count', 'ClassType' => 'one_on_one', 'SessionCount' => 8, 'RemainingSessions' => 8,
            'UsedSessions' => 0, 'SessionDuration' => 120, 'PurchasedMinutes' => 960, 'RemainingMinutes' => 960, 'Stop' => 0,
        ]);
        DB::table('ClassSession')->insert([
            'StudentClassID' => 9901, 'SessionDate' => '2027-01-22', 'StartTime' => '17:00:00', 'EndTime' => '19:00:00', 'Status' => 'scheduled',
        ]);

        $strategy = new ExactPackageReassign2219Strategy();
        $plan = $strategy->plan(self::REF);
        $this->assertFalse($plan['ok']);
        $this->assertContains('teacher_conflict_eng', $plan['errors']);
    }
}
