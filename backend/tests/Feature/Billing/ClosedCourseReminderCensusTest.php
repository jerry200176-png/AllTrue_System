<?php

namespace Tests\Feature\Billing;

use App\Models\Campus;
use App\Models\CoursePackage;
use App\Models\ExceptionWorkflow;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Billing\ClosedCourseReminderCensus;
use App\Support\SchedulerEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #6187 item 4: nightly read-only count of terminally closed courses still leaking into
 * tuition alerts, package renewal reminders, or the director inbox.
 */
class ClosedCourseReminderCensusTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_reports_zero_for_clean_terminal_closures_and_non_terminal_paused_or_pending_courses(): void
    {
        // Terminally closed & paid course (clean).
        $settled = $this->makeCourse(['Stop' => 1, 'Paid' => 1, 'closed_reason' => 'settled', 'RemainingSessions' => 0]);
        $this->makeInvoice($settled, ['Status' => 'paid', 'TotalAmount' => 4000, 'PaidAmount' => 4000]);

        // Waived course with unpaid invoice is intentionally excluded by AlertController::tuition().
        $waived = $this->makeCourse(['Stop' => 1, 'Paid' => 0, 'closed_reason' => 'waived']);
        $this->makeInvoice($waived, ['Status' => 'unpaid', 'TotalAmount' => 4000, 'PaidAmount' => 0]);

        // Non-terminal rows intentionally kept on tuition reminders must never be counted as leaks.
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
        $this->makeCourse(['PackageID' => $mixedPkg->id, 'Stop' => 1, 'Paid' => 1, 'closed_reason' => 'completed']);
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
        $this->assertSame(0, $result['tuition_alerts']);
        $this->assertSame(0, $result['renewal_packages']);
        $this->assertSame(0, $result['director_inbox_notifications']);
        $this->assertSame(0, $result['director_inbox_cases']);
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

    public function test_detects_leaks_across_tuition_alerts_renewal_packages_and_director_inbox(): void
    {
        // 1. Tuition alert leak: terminally closed 'settled' course still carrying an unpaid invoice.
        $leakedTuition = $this->makeCourse(['Stop' => 1, 'Paid' => 0, 'closed_reason' => 'settled', 'RemainingSessions' => 0]);
        $leakedInvoice = $this->makeInvoice($leakedTuition, ['Status' => 'unpaid', 'TotalAmount' => 4000, 'PaidAmount' => 0]);

        // 2. Renewal package leak: active count package (remaining <= 2) whose owned courses are all terminally closed.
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
        $this->makeInvoice($pkgMember, ['Status' => 'paid', 'TotalAmount' => 8000, 'PaidAmount' => 8000]);

        // 3. Director inbox notification leaks (both StudentClass and Invoice sources).
        Notification::create([
            'CampusID' => $this->campus->id,
            'Type' => 'low_sessions',
            'Severity' => 'medium',
            'Title' => '合成低堂數提醒',
            'SourceType' => 'StudentClass',
            'SourceID' => (string) $pkgMember->ID,
            'SourceKey' => 'low_sessions:leak:' . $pkgMember->ID,
            'ResolvedAt' => null,
        ]);
        Notification::create([
            'CampusID' => $this->campus->id,
            'Type' => 'tuition',
            'Severity' => 'high',
            'Title' => '合成學費提醒',
            'SourceType' => 'Invoice',
            'SourceID' => (string) $leakedInvoice->id,
            'SourceKey' => 'tuition:leak:' . $leakedInvoice->id,
            'ResolvedAt' => null,
        ]);

        // 4. Director inbox open exception workflow attached to a terminally closed course.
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

        $this->assertSame(1, $result['tuition_alerts']);
        $this->assertSame(1, $result['renewal_packages']);
        $this->assertSame(2, $result['director_inbox_notifications']);
        $this->assertSame(1, $result['director_inbox_cases']);
        $this->assertSame(5, $result['mismatch_count']);
        $this->assertFalse($result['truncated']);

        // Observe-only condition reports OPEN with exact count without failing exit code.
        $this->assertSame(0, Artisan::call('bugs:verify-reproductions', ['--json' => true]));
        $payload = json_decode(Artisan::output(), true, 32, JSON_THROW_ON_ERROR);
        $row = collect($payload['conditions'])->firstWhere('key', 'closed_course_in_reminders');
        $this->assertSame(5, $row['count']);
        $this->assertSame('OPEN', $row['state']);
        $this->assertSame(1, $row['detail']['tuition_alerts']);
        $this->assertSame(1, $row['detail']['renewal_packages']);
        $this->assertSame(2, $row['detail']['director_inbox_notifications']);
        $this->assertSame(1, $row['detail']['director_inbox_cases']);
    }

    public function test_detects_paid_package_above_two_sessions_when_closed_member_still_owes_or_has_pending_report(): void
    {
        // Paid package with remaining_sessions > 2 whose closed member still has an unpaid invoice (AlertController::tuition mayOweSql branch).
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

        // Paid package with remaining_sessions > 2 whose closed member still has a pending payment report.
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

        // Paid package with remaining_sessions > 2 whose closed member is fully settled and has no pending report: NOT a leak.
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

        $this->assertSame(2, $result['renewal_packages']);
        $this->assertSame(1, $result['tuition_alerts']);
        $this->assertSame(3, $result['mismatch_count']);
        $this->assertFalse($result['truncated']);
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
