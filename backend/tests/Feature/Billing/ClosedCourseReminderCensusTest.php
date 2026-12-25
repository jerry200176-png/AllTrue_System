<?php

namespace Tests\Feature\Billing;

use App\Models\Campus;
use App\Models\CoursePackage;
use App\Models\ExceptionWorkflow;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\BillingPayableResolver;
use App\Services\Communication\ClosedCourseReminderCensus;
use App\Support\SchedulerEvidence;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #6187 item 4: nightly read-only count of terminally closed courses improperly remaining
 * on reminder surfaces (renewal packages, director inbox notifications, open leave workflows),
 * with legitimately owed closed contracts/packages/notifications tracked separately per F7 S3a.
 */
class ClosedCourseReminderCensusTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 10, 12, 10, 0, 0, 'Asia/Taipei'));
        $this->campus = Campus::factory()->create();

        $this->student = Student::create([
            'name' => '合成學生',
            'CampusID' => $this->campus->id,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_reports_zero_for_clean_terminal_closures_and_non_terminal_paused_or_pending_courses(): void
    {
        // Terminally closed & paid courses (including usage_settled).
        $settled = $this->makeCourse(['Stop' => 1, 'Paid' => 1, 'closed_reason' => 'settled', 'RemainingSessions' => 0]);
        $this->makeInvoice($settled, ['Status' => 'paid', 'TotalAmount' => 4000, 'PaidAmount' => 4000]);

        $usageSettled = $this->makeCourse(['Stop' => 1, 'Paid' => 1, 'closed_reason' => 'usage_settled', 'RemainingSessions' => 0]);
        $this->makeInvoice($usageSettled, ['Status' => 'paid', 'TotalAmount' => 4000, 'PaidAmount' => 4000]);

        // Waived course with unpaid invoice is excluded by AlertController::tuition().
        $waived = $this->makeCourse(['Stop' => 1, 'Paid' => 0, 'closed_reason' => 'waived']);
        $this->makeInvoice($waived, ['Status' => 'unpaid', 'TotalAmount' => 4000, 'PaidAmount' => 0]);

        // Non-terminal rows intentionally kept on tuition reminders must never be counted.
        $pending = $this->makeCourse(['Stop' => 1, 'Paid' => 0, 'closed_reason' => 'settled_pending']);
        $this->makeInvoice($pending, ['Status' => 'unpaid', 'TotalAmount' => 4000, 'PaidAmount' => 0]);

        $paused = $this->makeCourse(['Stop' => 1, 'Paid' => 0, 'closed_reason' => null]);
        $this->makeInvoice($paused, ['Status' => 'unpaid', 'TotalAmount' => 4000, 'PaidAmount' => 0]);

        $amended = $this->makeCourse(['Stop' => 1, 'Paid' => 0, 'closed_reason' => 'contract_amended']);
        $this->makeInvoice($amended, ['Status' => 'unpaid', 'TotalAmount' => 4000, 'PaidAmount' => 0]);

        // Active package with one closed member and one still-running member is not a leak.
        $mixedPkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '混合方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 10,
            'remaining_sessions' => 1,
            'used_sessions' => 9,
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $closedMember = $this->makeCourse(['PackageID' => $mixedPkg->id, 'Stop' => 1, 'Paid' => 1, 'closed_reason' => 'completed']);
        $this->debitPlan($mixedPkg, $closedMember, 9);
        $this->makeCourse(['PackageID' => $mixedPkg->id, 'Stop' => 0, 'Paid' => 1, 'closed_reason' => null]);

        // Resolved notification & closed exception workflow on a closed course are not leaks.
        Notification::create([
            'CampusID' => $this->campus->id,
            'Type' => 'low_sessions',
            'Severity' => 'medium',
            'Title' => '已處理提醒',
            'SourceType' => 'StudentClass',
            'SourceID' => (string) $settled->ID,
            'SourceKey' => 'low_sessions:resolved:' . $settled->ID,
            'ResolvedAt' => now(),
        ]);
        ExceptionWorkflow::create([
            'source_key' => 'leave:closed:' . $settled->ID,
            'campus_id' => $this->campus->id,
            'student_id' => $this->student->id,
            'student_class_id' => $settled->ID,
            'type' => 'student_leave',
            'status' => 'confirmed',
            'severity' => 'medium',
        ]);

        $result = app(ClosedCourseReminderCensus::class)->run();

        $this->assertSame(0, $result['mismatch_count']);
        $this->assertSame(0, $result['renewal_packages']);
        $this->assertSame(0, $result['director_inbox_notifications']);
        $this->assertSame(0, $result['director_inbox_cases']);
        $this->assertSame(0, $result['owed_closed_courses']);
        $this->assertSame(0, $result['owed_closed_packages']);
        $this->assertSame(0, $result['owed_closed_notifications']);
        $this->assertFalse($result['truncated']);

        $this->assertSame(0, Artisan::call('bugs:verify-reproductions', ['--json' => true]));
        $payload = json_decode(Artisan::output(), true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame(SchedulerEvidence::BUG_CONDITION_CODES, array_column($payload['conditions'], 'key'));
        $row = collect($payload['conditions'])->firstWhere('key', 'closed_course_in_reminders');
        $this->assertNotNull($row);
        $this->assertSame('#6187', $row['issue']);
        $this->assertFalse($row['enforced']);
        $this->assertSame(0, $row['count']);
        $this->assertSame('OPEN-CLEARED', $row['state']);
    }

    public function test_separates_legitimately_owed_closed_debt_from_improper_reminder_leaks(): void
    {
        // 1. Legitimately owed closed course + overdue tuition notification (F7 S3a: MUST NOT count as mismatch).
        $owedCourse = $this->makeCourse(['Stop' => 1, 'Paid' => 0, 'closed_reason' => 'settled', 'RemainingSessions' => 0]);
        $owedInvoice = $this->makeInvoice($owedCourse, ['Status' => 'unpaid', 'TotalAmount' => 4000, 'PaidAmount' => 0, 'DueDate' => '2026-10-05']);
        Notification::create([
            'CampusID' => $this->campus->id,
            'Type' => 'tuition',
            'Severity' => 'high',
            'Title' => '合成合法逾期催繳',
            'SourceType' => 'Invoice',
            'SourceID' => (string) $owedInvoice->id,
            'SourceKey' => 'tuition:owed:' . $owedInvoice->id,
            'ResolvedAt' => null,
        ]);

        // 2. Improper leak: low_sessions notification on an already-closed course (even if owed).
        Notification::create([
            'CampusID' => $this->campus->id,
            'Type' => 'low_sessions',
            'Severity' => 'medium',
            'Title' => '合成已結案低堂數提醒',
            'SourceType' => 'StudentClass',
            'SourceID' => (string) $owedCourse->ID,
            'SourceKey' => 'low_sessions:leak:' . $owedCourse->ID,
            'ResolvedAt' => null,
        ]);

        // 2b. Leftovers on the same owed closed course. The sync would not make any of these today:
        //     a course-level notice (only made for Stop=0), a notice for a bill that is already paid,
        //     and a notice for a bill that is not due yet. The course owing money does not excuse them.
        $settledInvoice = $this->makeInvoice($owedCourse, ['Status' => 'paid', 'TotalAmount' => 1000, 'PaidAmount' => 1000, 'DueDate' => '2026-09-05']);
        $notDueInvoice = $this->makeInvoice($owedCourse, ['Status' => 'unpaid', 'TotalAmount' => 1000, 'PaidAmount' => 0, 'DueDate' => '2026-10-20']);
        foreach ([['StudentClass', $owedCourse->ID, 'course'], ['Invoice', $settledInvoice->id, 'paid-bill'], ['Invoice', $notDueInvoice->id, 'not-due']] as [$type, $id, $tag]) {
            Notification::create([
                'CampusID' => $this->campus->id,
                'Type' => 'tuition',
                'Severity' => 'high',
                'Title' => '合成已結案課程殘留學費通知',
                'SourceType' => $type,
                'SourceID' => (string) $id,
                'SourceKey' => "tuition:leftover:{$tag}:{$id}",
                'ResolvedAt' => null,
            ]);
        }

        // 3. Improper leak: tuition notification on a waived course (confirmed not collecting).
        $waivedCourse = $this->makeCourse(['Stop' => 1, 'Paid' => 0, 'closed_reason' => 'waived', 'RemainingSessions' => 0]);
        $waivedInvoice = $this->makeInvoice($waivedCourse, ['Status' => 'unpaid', 'TotalAmount' => 4000, 'PaidAmount' => 0, 'DueDate' => '2026-10-05']);
        Notification::create([
            'CampusID' => $this->campus->id,
            'Type' => 'tuition',
            'Severity' => 'high',
            'Title' => '合成確認不收仍殘留通知',
            'SourceType' => 'Invoice',
            'SourceID' => (string) $waivedInvoice->id,
            'SourceKey' => 'tuition:waived-leak:' . $waivedInvoice->id,
            'ResolvedAt' => null,
        ]);

        // 4. Improper leak: tuition notification on a paid usage_settled course (already owes 0).
        $paidUsageSettled = $this->makeCourse(['Stop' => 1, 'Paid' => 1, 'closed_reason' => 'usage_settled', 'RemainingSessions' => 0]);
        $paidInvoice = $this->makeInvoice($paidUsageSettled, ['Status' => 'paid', 'TotalAmount' => 4000, 'PaidAmount' => 4000]);
        Notification::create([
            'CampusID' => $this->campus->id,
            'Type' => 'tuition',
            'Severity' => 'high',
            'Title' => '合成結清仍殘留通知',
            'SourceType' => 'Invoice',
            'SourceID' => (string) $paidInvoice->id,
            'SourceKey' => 'tuition:paid-leak:' . $paidInvoice->id,
            'ResolvedAt' => null,
        ]);

        // 5. Improper leak: active paid session package (remaining <= 2) whose owned courses are all terminally closed.
        $leakedPkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '已結案殘留方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 8,
            'remaining_sessions' => 1,
            'used_sessions' => 7,
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $pkgMember = $this->makeCourse(['PackageID' => $leakedPkg->id, 'Stop' => 1, 'Paid' => 1, 'closed_reason' => 'completed']);
        $this->debitPlan($leakedPkg, $pkgMember, 7);
        $this->makeInvoice($pkgMember, ['Status' => 'paid', 'TotalAmount' => 8000, 'PaidAmount' => 8000]);

        // 6. Improper leak: open student_leave workflow attached to a terminally closed course.
        ExceptionWorkflow::create([
            'source_key' => 'leave:leak:' . $pkgMember->ID,
            'campus_id' => $this->campus->id,
            'student_id' => $this->student->id,
            'student_class_id' => $pkgMember->ID,
            'type' => 'student_leave',
            'status' => 'open',
            'severity' => 'medium',
        ]);

        $result = app(ClosedCourseReminderCensus::class)->run();

        // Legitimate F7 S3a debt stays in observation columns only.
        $this->assertSame(1, $result['owed_closed_courses']);
        $this->assertSame(0, $result['owed_closed_packages']);
        $this->assertSame(1, $result['owed_closed_notifications']);

        // True leaks only: 1 renewal package + 6 notifications (low_sessions + waived tuition + paid usage_settled tuition
        // + the three 2b leftovers) + 1 leave case = 8.
        $this->assertSame(1, $result['renewal_packages']);
        $this->assertSame(6, $result['director_inbox_notifications']);
        $this->assertSame(1, $result['director_inbox_cases']);
        $this->assertSame(8, $result['mismatch_count']);
        $this->assertFalse($result['truncated']);

        $this->assertSame(0, Artisan::call('bugs:verify-reproductions', ['--json' => true]));
        $payload = json_decode(Artisan::output(), true, 32, JSON_THROW_ON_ERROR);
        $row = collect($payload['conditions'])->firstWhere('key', 'closed_course_in_reminders');
        $this->assertSame(8, $row['count']);
        $this->assertSame('OPEN', $row['state']);
        $this->assertSame(1, $row['detail']['owed_closed_courses']);
        $this->assertSame(1, $row['detail']['owed_closed_notifications']);
    }

    public function test_deduplicates_session_package_member_debt_and_flags_waived_active_package_as_leak(): void
    {
        // Paid session package (remaining > 2) whose closed member still has an unpaid invoice:
        // AlertController.php:508-514 shows it ONLY in the package row, never as a second course row.
        $owedPkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '已付標記但成員仍欠費方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 10,
            'remaining_sessions' => 5,
            'used_sessions' => 5,
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $owedMember = $this->makeCourse(['PackageID' => $owedPkg->id, 'Stop' => 1, 'Paid' => 0, 'closed_reason' => 'settled']);
        $this->makeInvoice($owedMember, ['Status' => 'unpaid', 'TotalAmount' => 5000, 'PaidAmount' => 0]);

        // Paid session package (remaining > 2) whose closed member still has a pending payment report.
        $reportPkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '已付標記但有待確認回報方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 10,
            'remaining_sessions' => 6,
            'used_sessions' => 4,
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $reportMember = $this->makeCourse(['PackageID' => $reportPkg->id, 'Stop' => 1, 'Paid' => 1, 'closed_reason' => 'completed']);
        $this->makeInvoice($reportMember, ['Status' => 'paid', 'TotalAmount' => 5000, 'PaidAmount' => 5000]);
        DB::table('payment_reports')->insert([
            'StudentID' => $this->student->id,
            'StudentClassID' => $reportMember->ID,
            'reported_by_name' => '合成家長',
            'reported_amount' => 5000,
            'payment_method' => 'transfer',
            'payment_date' => '2026-10-05',
            'status' => 'pending',
            'report_token_hash' => hash('sha256', 'syn-report-' . $reportMember->ID),
            'token_expires_at' => now()->addDays(7),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Unpaid active session package whose members are ALL waived -> true renewal_packages leak!
        $waivedPkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '全員確認不收卻未停用方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 8,
            'remaining_sessions' => 5,
            'used_sessions' => 3,
            'paid' => false,
            'stop' => false,
            'enabled' => true,
        ]);
        $this->makeCourse(['PackageID' => $waivedPkg->id, 'Stop' => 1, 'Paid' => 0, 'closed_reason' => 'waived']);

        // Paid session package (remaining > 2) whose closed member is fully settled and has no pending report: clean.
        $cleanPkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '已付且成員結清方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 10,
            'remaining_sessions' => 5,
            'used_sessions' => 5,
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $cleanMember = $this->makeCourse(['PackageID' => $cleanPkg->id, 'Stop' => 1, 'Paid' => 1, 'closed_reason' => 'completed']);
        $this->makeInvoice($cleanMember, ['Status' => 'paid', 'TotalAmount' => 5000, 'PaidAmount' => 5000]);

        $result = app(ClosedCourseReminderCensus::class)->run();

        // No double-count: owedMember is subsumed by owedPkg, so owed_closed_courses MUST be 0.
        $this->assertSame(0, $result['owed_closed_courses']);
        $this->assertSame(2, $result['owed_closed_packages']);
        $this->assertSame(1, $result['renewal_packages']);
        $this->assertSame(1, $result['mismatch_count']);
        $this->assertFalse($result['truncated']);
    }

    public function test_checks_monthly_packages_for_renewal_leaks_and_owed_debt(): void
    {
        // Today is 2026-10-12: settlement_day = 15 is 3 days away (inside <= 5 day window),
        // settlement_day = 25 is 13 days away (outside window).

        // 1. Paid active monthly package inside 5-day window whose members are all terminally closed -> leak.
        $leakedMonthly = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '已結清月結方案仍未停',
            'billing_mode' => CoursePackage::BILLING_MODE_MONTHLY,
            'total_sessions' => 0,
            'remaining_sessions' => 0,
            'used_sessions' => 0,
            'settlement_day' => 15,
            'rate' => 800,
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $paidMonthlyMember = $this->makeCourse([
            'PackageID' => $leakedMonthly->id, 'ScheduleMode' => 'date', 'settlement_day' => 15,
            'Stop' => 1, 'Paid' => 1, 'closed_reason' => 'usage_settled',
        ]);
        $this->makeInvoice($paidMonthlyMember, [
            'Status' => 'paid', 'TotalAmount' => 3200, 'PaidAmount' => 3200, 'billing_period' => '2026-10',
        ]);

        // 2. Unpaid active monthly package inside window whose non-waived closed member owes -> owed_closed_packages (not leak).
        $owedMonthly = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '未繳月結已結案方案',
            'billing_mode' => CoursePackage::BILLING_MODE_MONTHLY,
            'total_sessions' => 0,
            'remaining_sessions' => 0,
            'used_sessions' => 0,
            'settlement_day' => 10, // overdue relative to Oct 12
            'rate' => 800,
            'paid' => false,
            'stop' => false,
            'enabled' => true,
        ]);
        $owedMonthlyMember = $this->makeCourse([
            'PackageID' => $owedMonthly->id, 'ScheduleMode' => 'date', 'settlement_day' => 10,
            'Stop' => 1, 'Paid' => 0, 'closed_reason' => 'settled',
        ]);
        $this->makeInvoice($owedMonthlyMember, [
            'Status' => 'unpaid', 'TotalAmount' => 3200, 'PaidAmount' => 0, 'billing_period' => '2026-10',
        ]);

        // 3. Active monthly package inside window whose members are ALL waived -> leak.
        $waivedMonthly = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '不收月結仍未停方案',
            'billing_mode' => CoursePackage::BILLING_MODE_MONTHLY,
            'total_sessions' => 0,
            'remaining_sessions' => 0,
            'used_sessions' => 0,
            'settlement_day' => 10,
            'rate' => 800,
            'paid' => false,
            'stop' => false,
            'enabled' => true,
        ]);
        $this->makeCourse([
            'PackageID' => $waivedMonthly->id, 'ScheduleMode' => 'date', 'settlement_day' => 10,
            'Stop' => 1, 'Paid' => 0, 'closed_reason' => 'waived',
        ]);

        // 4. Paid active monthly package OUTSIDE the 5-day window -> not rendered by AlertController::tuition().
        $quietMonthly = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '尚未到提醒窗的月結方案',
            'billing_mode' => CoursePackage::BILLING_MODE_MONTHLY,
            'total_sessions' => 0,
            'remaining_sessions' => 0,
            'used_sessions' => 0,
            'settlement_day' => 25,
            'rate' => 800,
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $quietMember = $this->makeCourse([
            'PackageID' => $quietMonthly->id, 'ScheduleMode' => 'date', 'settlement_day' => 25,
            'Stop' => 1, 'Paid' => 1, 'closed_reason' => 'completed',
        ]);
        $this->makeInvoice($quietMember, [
            'Status' => 'paid', 'TotalAmount' => 3200, 'PaidAmount' => 3200, 'billing_period' => '2026-10',
        ]);

        $result = app(ClosedCourseReminderCensus::class)->run();

        $this->assertSame(2, $result['renewal_packages']);
        $this->assertSame(1, $result['owed_closed_packages']);
        $this->assertSame(2, $result['mismatch_count']);
        $this->assertFalse($result['truncated']);
    }

    public function test_unpaid_monthly_package_whose_closed_members_owe_nothing_is_a_renewal_leak(): void
    {
        // Package row says unpaid, but its only (closed) member has a settled bill: nothing is owed, so it is a leak.
        $pkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '未繳但成員無欠款月結方案',
            'billing_mode' => CoursePackage::BILLING_MODE_MONTHLY,
            'total_sessions' => 0,
            'remaining_sessions' => 0,
            'used_sessions' => 0,
            'settlement_day' => 15,
            'rate' => 800,
            'paid' => false,
            'stop' => false,
            'enabled' => true,
        ]);
        $member = $this->makeCourse([
            'PackageID' => $pkg->id, 'ScheduleMode' => 'date', 'settlement_day' => 15,
            'Stop' => 1, 'Paid' => 1, 'closed_reason' => 'completed',
        ]);
        $this->makeInvoice($member, ['Status' => 'paid', 'TotalAmount' => 3200, 'PaidAmount' => 3200, 'billing_period' => '2026-10']);

        $result = app(ClosedCourseReminderCensus::class)->run();

        $this->assertSame(1, $result['renewal_packages']);
        $this->assertSame(0, $result['owed_closed_packages']);
    }

    public function test_tracks_amount_pending_confirmation_and_keeps_review_required_package_member_separate(): void
    {
        // A stopped monthly course with an unattributed unpaid invoice (billing_period = null)
        // produces status = 'review_required', source = 'invoice', outstanding > 0 => isAmountPendingConfirmation = true.
        $standalone = $this->makeCourse([
            'ScheduleMode' => 'date', 'settlement_day' => 10, 'Stop' => 1, 'Paid' => 0, 'closed_reason' => 'settled',
        ]);
        $this->makeInvoice($standalone, [
            'Status' => 'unpaid', 'TotalAmount' => 3000, 'PaidAmount' => 0, 'billing_period' => null,
        ]);

        // Even inside an active session package, AlertController.php:512 keeps a review_required member as its own row.
        $pkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '待核對成員方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 8,
            'remaining_sessions' => 5,
            'used_sessions' => 3,
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $pkgMember = $this->makeCourse([
            'PackageID' => $pkg->id, 'ScheduleMode' => 'date', 'settlement_day' => 10,
            'Stop' => 1, 'Paid' => 0, 'closed_reason' => 'settled',
        ]);
        $this->makeInvoice($pkgMember, [
            'Status' => 'unpaid', 'TotalAmount' => 2500, 'PaidAmount' => 0, 'billing_period' => null,
        ]);

        // Sanity-check that our fixture genuinely hits BillingPayableResolver::isAmountPendingConfirmation().
        $verdicts = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds(
            [$standalone->ID, $pkgMember->ID],
            collect([$standalone, $pkgMember])
        );
        $this->assertTrue(BillingPayableResolver::isAmountPendingConfirmation($standalone, $verdicts[$standalone->ID] ?? []));
        $this->assertTrue(BillingPayableResolver::isAmountPendingConfirmation($pkgMember, $verdicts[$pkgMember->ID] ?? []));

        $result = app(ClosedCourseReminderCensus::class)->run();

        $this->assertSame(2, $result['owed_closed_courses']);
        $this->assertSame(1, $result['owed_closed_packages']);
        $this->assertSame(0, $result['mismatch_count']);
    }

    public function test_reports_incomplete_on_row_cap_truncation_and_on_query_failure(): void
    {
        // Two closed courses with row_cap = 1 triggers truncation => VerifyBugReproductions marks INCOMPLETE.
        $this->makeCourse(['Stop' => 1, 'Paid' => 1, 'closed_reason' => 'completed']);
        $this->makeCourse(['Stop' => 1, 'Paid' => 1, 'closed_reason' => 'settled']);
        config(['amount_parity.row_cap' => 1, 'amount_parity.chunk' => 10]);

        $truncated = app(ClosedCourseReminderCensus::class)->run();
        $this->assertTrue($truncated['truncated']);

        $this->assertSame(0, Artisan::call('bugs:verify-reproductions', ['--json' => true]));
        $payload = json_decode(Artisan::output(), true, 32, JSON_THROW_ON_ERROR);
        $row = collect($payload['conditions'])->firstWhere('key', 'closed_course_in_reminders');
        $this->assertSame('INCOMPLETE', $row['state']);
        $this->assertTrue($row['detail']['truncated']);

        // Query / resolver failure must be isolated as census_error=1 / INCOMPLETE without breaking other conditions.
        config(['amount_parity.row_cap' => 2000]);
        $failingResolver = $this->createMock(BillingPayableResolver::class);
        $failingResolver->method('courseStatusesByStudentClassIds')->willThrowException(new \RuntimeException('synthetic db failure'));
        $this->app->instance(BillingPayableResolver::class, $failingResolver);

        $this->assertSame(0, Artisan::call('bugs:verify-reproductions', ['--json' => true]));
        $errorPayload = json_decode(Artisan::output(), true, 32, JSON_THROW_ON_ERROR);
        $errorRow = collect($errorPayload['conditions'])->firstWhere('key', 'closed_course_in_reminders');
        $this->assertSame('INCOMPLETE', $errorRow['state']);
        $this->assertSame(1, $errorRow['detail']['census_error']);
    }

    /** @param array<string, mixed> $overrides */
    private function makeCourse(array $overrides = []): StudentClass
    {
        $id = DB::table('StudentClass')->insertGetId(array_merge([
            'StudentID' => (int) $this->student->id,
            'GradeID' => 1,
            'SubjectID' => 66,
            'TeacherID' => 1,
            'by1' => 1,
            'Period' => 4,
            'TotalHours' => 8,
            'MDate' => now(),
            'ClassType' => 'one_on_one',
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'RemainingSessions' => 0,
            'Charge' => 4000,
            'Pay' => 4000,
            'Rate' => 1000,
            'Paid' => 0,
            'Stop' => 1,
            'StartDate' => '2026-10-01',
            'EndDate' => '2026-10-31',
        ], $overrides));

        return StudentClass::findOrFail($id);
    }

    /** The census reads a plan's ledger, not its cached counter (#6612). */
    private function debitPlan(CoursePackage $plan, StudentClass $member, int $lessons): void
    {
        for ($i = 0; $i < $lessons; $i++) {
            PackageSessionLedger::create(['package_id' => $plan->id, 'student_class_id' => $member->ID, 'delta' => -1, 'reason' => 'attendance']);
        }
    }

    /** @param array<string, mixed> $overrides */
    private function makeInvoice(StudentClass $course, array $overrides = []): Invoice
    {
        $row = array_merge([
            'StudentID' => (int) $this->student->id,
            'StudentClassID' => (int) $course->ID,
            'TotalAmount' => 4000,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
            'IssueDate' => '2026-10-01',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);
        $id = DB::table('Invoice')->insertGetId($row);
        if ((int) $row['PaidAmount'] > 0) {
            DB::table('Payment')->insert([
                'InvoiceID' => $id,
                'Amount' => (int) $row['PaidAmount'],
                'Method' => 'cash',
                'PaidAt' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return Invoice::findOrFail($id);
    }
}
