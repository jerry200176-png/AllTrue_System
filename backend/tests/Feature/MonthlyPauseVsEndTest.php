<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\BillingPayableResolver;
use App\Services\SessionDeductionService;
use App\Services\StudentClassActivity;
use App\Support\AccountingCourseClarity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #6456: on a monthly (date-mode) course 暫停 and 結束 are stored apart. A plain pause keeps closed_reason null
 * (as on a count course); 結束 keeps its inferred reason. Money of a stopped month is unchanged (#6452: waits for month end).
 */
class MonthlyPauseVsEndTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-08-19 12:00:00');
        $this->campus = Campus::factory()->create();
        $this->token = $this->director((int) $this->campus->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_plain_pause_keeps_no_close_reason_and_reads_as_paused_paid_or_unpaid(): void
    {
        foreach ([['Paid' => 1], ['Paid' => 0]] as $money) {
            $course = $this->monthlyCourse($money);
            $this->lifecycle($course, ['action' => 'pause'])->assertOk()->assertJsonPath('pending_reconciliation', false);

            $course->refresh();
            $this->assertSame([1, null], [(int) $course->Stop, $course->closed_reason]);
            $this->assertNull(StudentClassActivity::historyReason($course, 0, null), 'paused, not history');
            $this->assertSame('paused', AccountingCourseClarity::lifecycle($course)['code']);
        }
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'student_class.closed')->count(), 'a pause is not a close');

        // Once the contract end date has passed, a stopped monthly course without a reason reads as finished, as before.
        Carbon::setTestNow('2026-09-01 09:00:00');
        $this->assertSame('completed', StudentClassActivity::historyReason($course->fresh(), 0, null));
        $this->assertSame('history_completed', AccountingCourseClarity::lifecycle($course->fresh())['code']);
    }

    public function test_paused_then_resumed_in_the_same_month_keeps_the_bill_untouched(): void
    {
        $course = $this->monthlyCourse();
        $invoice = $this->monthBill($course);
        $before = $invoice->fresh()->only(['TotalAmount', 'PaidAmount', 'Status', 'billing_period']);

        $this->lifecycle($course, ['action' => 'pause'])->assertOk();
        $this->assertSame('month_open', $this->resolve($course)['status'], 'stopped inside the month waits for month end (#6452)');

        $this->lifecycle($course, ['action' => 'resume'])->assertOk()->assertJsonPath('restored_count', 3);
        $course->refresh();
        $this->assertSame([0, null], [(int) $course->Stop, $course->closed_reason]);
        $this->assertSame($before, $invoice->fresh()->only(['TotalAmount', 'PaidAmount', 'Status', 'billing_period']));
        $this->assertSame(3, ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->count());
        $this->assertNotSame('month_open', $this->resolve($course)['status']);
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'student_class.close_reopened')->count());
        $this->assertSame(0, Payment::count());
    }

    public function test_paused_month_is_not_collected_before_month_end_and_owes_held_lessons_after(): void
    {
        $course = $this->monthlyCourse();
        $invoice = $this->monthBill($course);
        $this->lifecycle($course, ['action' => 'pause'])->assertOk();

        $open = $this->resolve($course);
        $this->assertSame(['month_open', 0], [$open['status'], $open['outstanding']]);
        $this->withHeaders($this->headers())->postJson('/api/v1/payment-reports/director-record', ['student_class_id' => $course->ID,
            'payment_date' => '2026-08-19', 'payment_method' => 'cash', 'amount' => 1650])->assertStatus(422)->assertJsonPath('code', 'month_not_ended');
        $this->withHeaders($this->headers())->postJson("/api/v1/invoices/{$invoice->id}/payments", ['Amount' => 1650])
            ->assertStatus(422)->assertJsonPath('code', 'month_not_ended');

        // Parents see no amount due while the month is open.
        $parent = app(\App\Services\ParentBalanceSummary::class)->forDashboard(collect([$course->fresh()]),
            collect([(int) $course->StudentID => ['campus_id' => (int) $this->campus->id, 'campus_name' => 'x']]), collect(), [(int) $course->ID => $open]);
        $this->assertSame([null, 'review_required'], [$parent['amount_due'], $parent['amount_due_status']]);

        // A recount (e.g. an attendance edit) does not reopen the paused course.
        SessionDeductionService::recomputeCounters((int) $course->ID);
        $this->assertSame([1, null], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason]);

        Carbon::setTestNow('2026-09-02 12:00:00');
        $ended = $this->resolve($course->fresh());
        $this->assertSame(['unpaid', 1650, (int) $invoice->id], [$ended['status'], $ended['outstanding'], $ended['current_invoice_id']]);
        $this->assertSame(0, Payment::count());
    }

    public function test_end_mid_month_keeps_the_inferred_reason(): void
    {
        $paid = $this->monthlyCourse(['Paid' => 1]);
        $course = $this->monthlyCourse();
        $this->monthBill($course);
        $this->lifecycle($course, ['action' => 'pause'])->assertOk();
        // 結束 from a paused monthly course: the same request the 結束課程 action sends.
        $this->lifecycle($course, ['action' => 'pause', 'reason' => 'settled'])->assertOk()->assertJsonPath('pending_reconciliation', true);

        $course->refresh();
        $this->assertSame([1, 'settled_pending', '2026-08-19'], [(int) $course->Stop, $course->closed_reason, substr((string) $course->EndDate, 0, 10)]);
        $this->assertSame('settled_pending', StudentClassActivity::historyReason($course, 0, null));
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.closed')->count());

        $this->lifecycle($course, ['action' => 'pause'])->assertStatus(409)->assertJsonPath('error_code', 'course_already_closed');
        $this->lifecycle($course, ['action' => 'pause', 'reason' => 'manual'])->assertStatus(422)->assertJsonPath('error_code', 'invalid_close_reason');
        $this->lifecycle($paid, ['action' => 'pause', 'reason' => 'settled'])->assertOk()->assertJsonPath('pending_reconciliation', false);
        $this->assertSame('settled', $paid->fresh()->closed_reason);

        Carbon::setTestNow('2026-08-20 09:00:00'); // past the closer's own same-day undo
        $this->lifecycle($paid, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
        // An unpaid end stores settled_pending, which on old monthly rows is also a pause: it stays resumable, so its
        // month keeps waiting for month end (#6452) instead of settling at once.
        $this->lifecycle($course, ['action' => 'resume'])->assertOk();
    }

    public function test_old_monthly_rows_stored_as_completed_keep_todays_behaviour(): void
    {
        foreach (['completed', 'settled_pending'] as $reason) {
            $course = $this->monthlyCourse();
            $this->monthBill($course);
            ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->update(['Status' => 'cancelled', 'Note' => ' [暫停取消]']);
            DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => $reason]);
            $course->refresh();

            $this->assertSame($reason, StudentClassActivity::historyReason($course, 0, null));
            $this->assertSame('month_open', $this->resolve($course)['status'], 'money as #6452');
            $this->lifecycle($course, ['action' => 'pause'])->assertStatus(409)->assertJsonPath('error_code', 'course_already_closed');
            // It may be an old pause: it still resumes without an admin.
            $this->lifecycle($course, ['action' => 'resume'])->assertOk()->assertJsonPath('restored_count', 3);
            $this->assertSame([0, null], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason]);
        }
    }

    public function test_another_campus_cannot_pause_or_end_the_course(): void
    {
        $course = $this->monthlyCourse();
        $other = $this->director((int) Campus::factory()->create()->id);
        foreach ([['action' => 'pause'], ['action' => 'pause', 'reason' => 'settled']] as $body) {
            $this->postJson("/api/v1/student-classes/{$course->ID}/pause", $body, ['Authorization' => "Bearer {$other}"])->assertStatus(403);
        }
        $this->assertSame([0, null], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason]);
    }

    /** One lesson held on 08-04, three still to come; contract 08-01..08-31, NT$1,650 a lesson. */
    private function monthlyCourse(array $attrs = []): StudentClass
    {
        $student = Student::create(['name' => 'Monthly pause fixture', 'CampusID' => $this->campus->id, 'ClassID' => 1,
            'SchoolName' => 'Test School', 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create($attrs + [
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31', 'TotalHours' => 8, 'Charge' => 6600, 'Paid' => 0, 'Rate' => 1650,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'date', 'SessionCount' => 0, 'SessionDuration' => 120,
            'RemainingSessions' => 0, 'UsedSessions' => 0, 'ClassType' => 'one_on_one', 'settlement_day' => 1, 'monthly_sessions' => 4,
        ]);
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-08-04', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        foreach (['2026-08-21', '2026-08-25', '2026-08-28'] as $d) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $d, 'StartTime' => '23:00', 'EndTime' => '23:30', 'Status' => 'scheduled']);
        }

        return $course;
    }

    private function monthBill(StudentClass $course): Invoice
    {
        return Invoice::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-08-01',
            'DueDate' => '2026-08-15', 'TotalAmount' => 6600, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-08']);
    }

    private function resolve(StudentClass $course): array
    {
        $course = $course->fresh();

        return app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([(int) $course->ID], [$course])[(int) $course->ID];
    }

    private function lifecycle(StudentClass $course, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/student-classes/{$course->ID}/pause", $body, ['Authorization' => "Bearer {$this->token}"]);
    }

    private function headers(): array
    {
        return ['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'];
    }

    private function director(int $campusId): string
    {
        $user = User::create(['LoginName' => 'monthly-pause-' . uniqid() . '@example.com', 'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => '0900000000']);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addYears(2)]);

        return $token;
    }
}
