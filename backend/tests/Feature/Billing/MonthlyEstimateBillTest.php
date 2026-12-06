<?php

namespace Tests\Feature\Billing;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Billing\ContractMoneyVerdict;
use App\Services\Billing\ContractRenewal;
use App\Services\BillingPayableResolver;
use App\Services\InvoiceAmountReconciliationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Founder 2026-12-06: a monthly renewal bill is an estimate (預估) until the month is held. It is shown, never owed, never
 * collected; after the month ends one command turns the same bill into the formal one (held lessons, due in 7 days).
 */
class MonthlyEstimateBillTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-29 08:00:00', 'Asia/Taipei'));
        $this->token = $this->directorToken();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_renew_monthly_issues_an_estimate_bill_without_a_due_date(): void
    {
        [$new, $invoice] = $this->renewedDecember();

        $this->assertSame('estimate', $invoice->Status);
        $this->assertSame(6600, (int) $invoice->TotalAmount);
        $this->assertSame('2026-12', $invoice->billing_period);
        $this->assertNull($invoice->DueDate);
        $this->assertSame(1, Invoice::query()->where('StudentClassID', $new->ID)->count());
    }

    /** Acceptance: 4 planned lessons x 1,650, one on approved leave and not made up -> estimate 6,600, formal 4,950 due 7 days after issue. */
    public function test_estimate_6600_becomes_formal_4950_due_seven_days_after_month_end_settlement(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        $lessons = ClassSession::query()->where('StudentClassID', $new->ID)->orderBy('SessionDate')->get();
        $this->assertCount(4, $lessons);
        foreach ($lessons as $i => $lesson) {
            $lesson->update(['Status' => $i === 1 ? 'leave' : 'attended']);
        }

        // Start of December and through the month the bill reads 預估 6,600 and owes nothing.
        Carbon::setTestNow(Carbon::parse('2026-12-20 08:00:00', 'Asia/Taipei'));
        $projection = app(InvoiceAmountReconciliationService::class)->resolve($invoice->fresh(), $new->fresh());
        $this->assertTrue($projection['is_estimate']);
        $this->assertSame(6600, $projection['total_amount']);
        $this->assertSame(0, $projection['outstanding_amount']);
        Artisan::call('billing:finalize-monthly-estimates');
        $this->assertSame('estimate', $invoice->fresh()->Status, 'a month that is not over is never finalized');

        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'Asia/Taipei'));
        Artisan::call('billing:finalize-monthly-estimates');

        $formal = $invoice->fresh();
        $this->assertSame('unpaid', $formal->Status);
        $this->assertSame(4950, (int) $formal->TotalAmount);
        $this->assertSame('2027-01-01', substr((string) $formal->IssueDate, 0, 10));
        $this->assertSame('2027-01-08', substr((string) $formal->DueDate, 0, 10));
        $this->assertSame(4950, (int) $formal->items()->value('Amount'));
        $verdict = app(ContractMoneyVerdict::class)->forCourse($new->fresh());
        $this->assertSame(['unpaid', 4950], [$verdict->status, $verdict->outstanding]);
        $this->assertSame(1, Invoice::query()->where('StudentClassID', $new->ID)->count(), 'finalize never creates a second bill');
    }

    public function test_estimate_is_owed_nowhere_not_in_the_verdict_alerts_or_reminders(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        $control = $this->controlCourseOwingSoon();

        $verdict = app(ContractMoneyVerdict::class)->forCourse($new->fresh());
        $this->assertSame(['estimate', 0, 0], [$verdict->status, $verdict->owed, $verdict->outstanding]);
        $status = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([(int) $new->ID])[(int) $new->ID];
        $this->assertNotSame('unbilled', $status['status'], 'an estimate month is not an unbilled month');
        $this->assertSame('estimate', app(BillingPayableResolver::class)->byStudentClassIds([(int) $new->ID], [$new])[(int) $new->ID]['payable_status']);
        $this->assertArrayHasKey((int) $new->ID, app(BillingPayableResolver::class)->settledCourseIds([$new], 'test'), 'reminders skip an estimate course');

        $rows = $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->getJson('/api/v1/alerts/tuition?branch_id=1')->assertOk();
        $rows->assertJsonFragment(['id' => (int) $control->ID]); // the list works: a formal bill due tomorrow is there
        $rows->assertJsonMissing(['id' => (int) $new->ID]);
        $this->assertFalse(Invoice::query()->whereKey($invoice->id)->whereRaw(Invoice::mayOweSql())->exists(), 'the SQL "may owe" filter skips an estimate');
    }

    public function test_director_record_refuses_an_estimate_bill_and_opens_no_second_bill(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        $headers = ['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'];
        $body = ['student_class_id' => $new->ID, 'payment_date' => '2026-11-29', 'payment_method' => 'cash', 'amount' => 6600];

        $named = $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', $body + ['invoice_id' => $invoice->id])->assertStatus(422);
        $unnamed = $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', $body)->assertStatus(422);

        foreach ([$named, $unnamed] as $res) {
            $res->assertJsonPath('code', 'estimate_bill_not_collectible');
            $this->assertStringContainsString('預估', (string) $res->json('message'));
        }
        $this->assertSame(1, Invoice::query()->where('StudentClassID', $new->ID)->count());
        $this->assertSame('estimate', $invoice->fresh()->Status);
        $this->assertSame(0, PaymentReport::query()->count());
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_confirming_a_report_filed_against_an_estimate_bill_is_refused(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        $report = PaymentReport::create([
            'StudentID' => $new->StudentID, 'StudentClassID' => $new->ID, 'InvoiceID' => $invoice->id, 'reported_by_name' => 't',
            'payment_date' => '2026-11-29', 'payment_method' => 'cash', 'reported_amount' => 6600, 'status' => 'pending',
            'report_token_hash' => hash('sha256', 'estimate-confirm'), 'token_expires_at' => now()->addDay(),
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->putJson("/api/v1/payment-reports/{$report->id}/confirm")->assertStatus(422)->assertJsonPath('code', 'estimate_bill_not_collectible');
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame('estimate', $invoice->fresh()->Status);
    }

    public function test_finalize_command_is_idempotent(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        ClassSession::query()->where('StudentClassID', $new->ID)->update(['Status' => 'attended']);
        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'Asia/Taipei'));

        Artisan::call('billing:finalize-monthly-estimates');
        $first = Invoice::query()->where('StudentClassID', $new->ID)->get()->map->getAttributes()->all();
        Carbon::setTestNow(Carbon::parse('2027-01-03 03:00:00', 'Asia/Taipei'));
        Artisan::call('billing:finalize-monthly-estimates');

        $this->assertSame(6600, (int) $invoice->fresh()->TotalAmount);
        $this->assertSame($first, Invoice::query()->where('StudentClassID', $new->ID)->get()->map->getAttributes()->all(), 'a second run changes nothing');
    }

    public function test_an_all_absent_month_waits_for_a_person_and_is_never_chased(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        ClassSession::query()->where('StudentClassID', $new->ID)->update(['Status' => 'absent']);
        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'Asia/Taipei'));

        $this->assertSame(0, Artisan::call('billing:finalize-monthly-estimates'));

        // Not voided (a void would fall back to the planned charge and be chased); stays an estimate nobody can collect.
        $this->assertSame('estimate', $invoice->fresh()->Status);
        $this->assertStringContainsString('該月沒有出席紀錄（有缺席或沒有課），金額需人工核對', Artisan::output());
        $status = app(\App\Services\BillingPayableResolver::class)->courseStatusesByStudentClassIds([(int) $new->ID], [$new->fresh()]);
        $this->assertSame('estimate', $status[(int) $new->ID]['status'] ?? null, 'an estimate-only course: reminders and 待收 skip it');
    }

    public function test_a_month_with_no_lessons_at_all_waits_for_a_person(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        ClassSession::query()->where('StudentClassID', $new->ID)->delete();
        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'Asia/Taipei'));

        Artisan::call('billing:finalize-monthly-estimates');

        $this->assertSame('estimate', $invoice->fresh()->Status, 'no lesson is not evidence of zero');
    }

    public function test_a_bill_that_throws_fails_the_run_and_stays_an_estimate(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        ClassSession::query()->where('StudentClassID', $new->ID)->update(['Status' => 'attended']);
        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'Asia/Taipei'));
        $this->partialMock(\App\Services\InvoiceAmountReconciliationService::class, fn ($m) => $m->shouldReceive('resolve')->andThrow(new \RuntimeException('boom')));

        $this->assertSame(1, Artisan::call('billing:finalize-monthly-estimates'), 'a failed bill fails the run');
        $this->assertSame('estimate', $invoice->fresh()->Status);
    }

    public function test_a_month_with_no_held_lesson_is_voided_not_billed_at_zero(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        ClassSession::query()->where('StudentClassID', $new->ID)->update(['Status' => 'leave']);
        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'Asia/Taipei'));

        Artisan::call('billing:finalize-monthly-estimates');

        $this->assertSame('void', $invoice->fresh()->Status);
        $this->assertSame(0, Invoice::query()->where('StudentClassID', $new->ID)->where('Status', 'unpaid')->count());
        $this->assertSame(1, Invoice::query()->where('StudentClassID', $new->ID)->count());
    }

    public function test_a_month_another_bill_already_carries_is_left_alone(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        ClassSession::query()->where('StudentClassID', $new->ID)->update(['Status' => 'attended']);
        Invoice::create(['StudentID' => $new->StudentID, 'StudentClassID' => $new->ID, 'IssueDate' => '2026-12-02', 'DueDate' => '2026-12-09', 'Note' => '',
            'billing_period' => '2026-12', 'ScheduleModeAtIssue' => 'date', 'TotalAmount' => 6600, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'Asia/Taipei'));

        Artisan::call('billing:finalize-monthly-estimates');

        $this->assertSame('estimate', $invoice->fresh()->Status, 'one live bill per course + month');
    }

    public function test_an_unmarked_past_lesson_keeps_the_bill_an_estimate_until_it_is_marked(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        $lessons = ClassSession::query()->where('StudentClassID', $new->ID)->orderBy('SessionDate')->get();
        foreach ($lessons as $i => $lesson) {
            $lesson->update(['Status' => $i === 0 ? 'scheduled' : ($i === 1 ? 'leave' : 'attended')]); // 12/4 never marked
        }
        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'Asia/Taipei'));

        $this->assertSame(0, Artisan::call('billing:finalize-monthly-estimates'));
        $this->assertStringContainsString("月結有課未點名，帳單還沒出：course {$new->ID}，1 堂未點名", Artisan::output());
        $this->assertSame('estimate', $invoice->fresh()->Status);
        $this->assertSame(6600, (int) $invoice->fresh()->TotalAmount);

        $lessons->first()->update(['Status' => 'attended']);
        Carbon::setTestNow(Carbon::parse('2027-01-02 03:00:00', 'Asia/Taipei'));
        Artisan::call('billing:finalize-monthly-estimates');

        $formal = $invoice->fresh();
        $this->assertSame(['unpaid', 4950], [$formal->Status, (int) $formal->TotalAmount], 'once marked: 3 held lessons x 1,650');
    }

    public function test_a_course_renewed_before_month_end_is_pending_reconciliation_once_its_estimate_is_billed(): void
    {
        [$b, $invoice] = $this->renewedDecember();
        Carbon::setTestNow(Carbon::parse('2026-12-20 08:00:00', 'Asia/Taipei'));
        $lessons = ClassSession::query()->where('StudentClassID', $b->ID)->orderBy('SessionDate')->get();
        foreach ($lessons->take(3) as $lesson) {
            $lesson->update(['Status' => 'attended']);
        }
        $r = app(ContractRenewal::class)->renewMonthly($b->fresh(), '2027-01-31', null, 1, 'director');
        $this->assertSame(201, $r['status']);
        $this->assertSame('settled', $b->fresh()->closed_reason, 'closed while only an estimate: nothing open yet');

        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'Asia/Taipei'));
        Artisan::call('billing:finalize-monthly-estimates');

        $this->assertSame(['unpaid', 4950], [$invoice->fresh()->Status, (int) $invoice->fresh()->TotalAmount]);
        $this->assertSame('settled_pending', $b->fresh()->closed_reason);
        $rows = collect($this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->getJson('/api/v1/alerts/tuition?branch_id=1')->assertOk()->json());
        $this->assertSame('pending_reconciliation', $rows->firstWhere('id', (int) $b->ID)['alert_type'] ?? null);
    }

    public function test_a_cross_month_cycle_estimate_is_never_finalized_at_the_planned_amount(): void
    {
        [$new, $invoice] = $this->renewedDecember();
        $new->update(['StartDate' => '2026-12-06', 'EndDate' => '2027-01-05']);
        $invoice->items()->update(['PeriodStart' => '2026-12-06', 'PeriodEnd' => '2027-01-05']);
        ClassSession::query()->where('StudentClassID', $new->ID)->update(['Status' => 'attended']);
        Carbon::setTestNow(Carbon::parse('2027-01-10 03:00:00', 'Asia/Taipei'));

        Artisan::call('billing:finalize-monthly-estimates');

        $this->assertStringContainsString('金額無法依上課重算（跨月週期、多門課或沒有單價），需人工核對', Artisan::output());
        $this->assertSame(['estimate', 6600], [$invoice->fresh()->Status, (int) $invoice->fresh()->TotalAmount]);
    }

    public function test_bill_correction_preview_refuses_an_estimate_bill(): void
    {
        [, $invoice] = $this->renewedDecember();

        $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/invoices/{$invoice->id}/correction/preview", ['new_total' => 5000])
            ->assertStatus(422)->assertJsonPath('code', 'estimate_bill');
        $this->assertSame(['estimate', 6600], [$invoice->fresh()->Status, (int) $invoice->fresh()->TotalAmount]);
    }

    /** @return array{0: StudentClass, 1: Invoice} the December course and its estimate bill (4 Fridays x 1,650) */
    private function renewedDecember(): array
    {
        $source = $this->course([
            'ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0, 'settlement_day' => 15, 'monthly_sessions' => 4,
            'StartDate' => '2026-11-01', 'EndDate' => '2026-11-30', 'Rate' => 1650, 'Charge' => 6600, 'Paid' => 1, 'week' => 5, 'time' => '18:00:00', 'SessionDuration' => 120,
        ]);
        $r = app(ContractRenewal::class)->renewMonthly($source, '2026-12-31', null, 1, 'director');
        $this->assertSame(201, $r['status']);
        $new = StudentClass::query()->findOrFail($r['body']['new_course']['id']);

        return [$new, Invoice::query()->where('StudentClassID', $new->ID)->firstOrFail()];
    }

    private function controlCourseOwingSoon(): StudentClass
    {
        $course = $this->course(['ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0, 'settlement_day' => 30, 'monthly_sessions' => 4,
            'StartDate' => '2026-11-01', 'EndDate' => '2026-11-30', 'Rate' => 1650, 'Charge' => 6600]);
        Invoice::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-11-23', 'DueDate' => '2026-11-30', 'Note' => '',
            'billing_period' => '2026-11', 'ScheduleModeAtIssue' => 'date', 'TotalAmount' => 6600, 'PaidAmount' => 0, 'Status' => 'unpaid']);

        return $course;
    }

    /** @param array<string, mixed> $over */
    private function course(array $over): StudentClass
    {
        $student = Student::create(['name' => '預估帳單', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);

        return StudentClass::create(array_merge([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-11-01', 'TotalHours' => 8, 'Charge' => 4000, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(),
            'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 60, 'RemainingSessions' => 8,
            'ClassType' => 'one_on_one', 'UsedSessions' => 0, 'week' => 2, 'time' => '18:00:00',
        ], $over));
    }

    private function directorToken(): string
    {
        $user = User::create(['LoginName' => 'director-estimate@example.com', 'Name' => '主任測試', 'PSW' => 'secret', 'type' => 'A', 'phone' => '0912345678']);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addYears(2)]);

        return $token;
    }
}
