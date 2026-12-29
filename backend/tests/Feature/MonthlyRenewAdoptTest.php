<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** in-app #506: an attended lesson the old month wrongly holds past its end moves into the next month's contract. */
class MonthlyRenewAdoptTest extends TestCase
{
    use RefreshDatabase;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-30 08:00:00', 'Asia/Taipei'));
        $user = User::create(['LoginName' => 'adopt@example.com', 'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => '0912345678']);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addHour()]);
        $this->headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Shaped like course 4316: Oct contract, 5 priced lessons, one billed 9000, the 11-01 lesson attended. */
    private function fixture(array $course = []): array
    {
        $student = Student::create(['name' => '學生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $sc = StudentClass::create($course + ['StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-10-01', 'EndDate' => '2026-10-31', 'TotalHours' => 10, 'Charge' => 9000, 'Paid' => 0, 'Rate' => 1800, 'rate_unit' => 'session',
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'date', 'SessionCount' => 5, 'SessionDuration' => 120, 'RemainingSessions' => 5,
            'ClassType' => 'one_on_one', 'UsedSessions' => 0, 'week' => 7, 'time' => '17:00:00', 'settlement_day' => 31]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-10-01', 'DueDate' => '2026-10-31',
            'TotalAmount' => 9000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-10']);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $sc->ID, 'Description' => '月結費用', 'Amount' => 9000]);
        foreach (['2026-10-04', '2026-10-11', '2026-10-18', '2026-10-25'] as $d) {
            ClassSession::create(['StudentClassID' => $sc->ID, 'SessionDate' => $d, 'StartTime' => '17:00', 'EndTime' => '19:00', 'Status' => 'attended', 'TeacherID' => 99]);
        }
        $session = ClassSession::create(['StudentClassID' => $sc->ID, 'SessionDate' => '2026-11-01', 'StartTime' => '17:00', 'EndTime' => '19:00', 'Status' => 'attended', 'TeacherID' => 99]);
        $signIn = StudentSignIn::create(['StudentClassID' => $sc->ID, 'StudentID' => $student->id, 'ClassSessionID' => $session->id, 'SessionDeducted' => true, 'SignInDT' => '2026-11-01 17:00:00']);
        SessionDeductionLedger::create(['student_class_id' => $sc->ID, 'class_session_id' => $session->id, 'event_type' => 'deduct', 'source' => 'attendance']);
        return [$sc, $invoice, $session, $signIn];
    }

    private function renew(StudentClass $sc, int $status): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$sc->ID}/renew-monthly", ['end_date' => '2026-11-30'])->assertStatus($status);
    }

    public function test_attended_lesson_past_old_end_moves_to_new_contract(): void
    {
        [$sc, $invoice, $session, $signIn] = $this->fixture();
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$sc->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertOk()->assertJsonPath('warnings.0.code', 'adopt_outside_lesson')->assertJsonPath('warnings.0.source_new_charge', 7200);
        $before = collect($session->fresh()->getAttributes())->except(['StudentClassID', 'updated_at'])->all();
        $res = $this->renew($sc, 201)->assertJsonPath('adopted_session_ids', [$session->id]);
        $new = (int) $res->json('new_course.id');

        $this->assertSame(1, ClassSession::whereDate('SessionDate', '2026-11-01')->count());
        $this->assertSame($new, (int) $session->fresh()->StudentClassID);
        $this->assertSame('attended', $session->fresh()->Status);
        $this->assertSame($before, collect($session->fresh()->getAttributes())->except(['StudentClassID', 'updated_at'])->all());
        $this->assertSame($new, (int) $signIn->fresh()->StudentClassID);
        $this->assertSame(1, SessionDeductionLedger::netCount($new));
        $this->assertSame(0, SessionDeductionLedger::netCount($sc->ID));
        $this->assertSame([7200, 4], [(int) $sc->fresh()->Charge, (int) $sc->fresh()->SessionCount]);
        $this->assertSame(7200, (int) $invoice->fresh()->TotalAmount);
        $this->assertSame(7200, (int) InvoiceItem::where('InvoiceID', $invoice->id)->sole()->Amount);
        $this->assertSame(5, ClassSession::where('StudentClassID', $new)->count());
        $this->assertSame(9000, (int) StudentClass::find($new)->Charge);
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'billing.monthly_renewal_adopt']);
    }

    public function test_lesson_attended_after_preview_changes_the_preview_hash(): void
    {
        [$sc, , $session] = $this->fixture();
        $session->update(['Status' => 'scheduled']);
        $hash = fn () => $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$sc->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertOk()->json('state_hash');
        $before = $hash();
        $session->update(['Status' => 'attended']);
        $this->assertNotSame($before, $hash(), 'adopting the lesson reduces the old invoice, so the confirmed preview must not still match');
    }

    public function test_still_blocked_when_source_cannot_give_the_lesson_away(): void
    {
        [$sc, $invoice] = $this->fixture();
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 100, 'PaidAt' => now(), 'Method' => 'cash']);
        $this->renew($sc, 422)->assertJsonPath('code', 'monthly_completed_sessions_outside_contract');
        $this->assertSame(1, StudentClass::count());

        [$discounted] = $this->fixture(['Charge' => 8000]);
        $this->renew($discounted, 422)->assertJsonPath('code', 'monthly_completed_sessions_outside_contract');
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$discounted->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_source_discounted');

        [$hourly] = $this->fixture(['rate_unit' => 'hour']);
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$hourly->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_requires_session_rate');

        [$twice, $inv2] = $this->fixture();
        Invoice::create(['StudentID' => $twice->StudentID, 'StudentClassID' => $twice->ID, 'IssueDate' => '2026-10-02', 'TotalAmount' => 1, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$twice->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_source_invoice_ambiguous');

        [$twoItems, $inv3] = $this->fixture();
        InvoiceItem::create(['InvoiceID' => $inv3->id, 'StudentClassID' => $twoItems->ID, 'Description' => 'x', 'Amount' => 0]);
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$twoItems->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_source_invoice_ambiguous');
    }

    public function test_lesson_after_the_new_period_is_not_adopted(): void
    {
        [$sc, , $session] = $this->fixture();
        $session->update(['SessionDate' => '2026-12-06']);
        $this->renew($sc, 422)->assertJsonPath('code', 'monthly_completed_sessions_outside_contract');
    }

    public function test_adoption_must_leave_the_source_a_lesson(): void
    {
        [$sc, $invoice] = $this->fixture(['SessionCount' => 1, 'Charge' => 1800]);
        $invoice->update(['TotalAmount' => 1800]);
        InvoiceItem::where('InvoiceID', $invoice->id)->update(['Amount' => 1800]);
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$sc->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_exceeds_source');
        $this->renew($sc, 422);
        $this->assertSame(1, StudentClass::count());
        $this->assertSame([1800, 1], [(int) $sc->fresh()->Charge, (int) $sc->fresh()->SessionCount]);
        $this->assertSame(1800, (int) $invoice->fresh()->TotalAmount);
        $this->assertSame($sc->ID, (int) ClassSession::whereDate('SessionDate', '2026-11-01')->sole()->StudentClassID);
    }

    public function test_blocked_off_timetable_pending_report_or_pricing_amendment(): void
    {
        $preview = fn ($c) => $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$c->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30']);

        [$sat] = $this->fixture(['week' => 6]);
        $preview($sat)->assertJsonPath('blockers.1.code', 'adopt_off_timetable');

        [$reported, $inv] = $this->fixture();
        \Illuminate\Support\Facades\DB::table('payment_reports')->insert(['StudentID' => $reported->StudentID, 'StudentClassID' => $reported->ID, 'InvoiceID' => $inv->id, 'reported_by_name' => 'x',
            'payment_date' => '2026-10-20', 'reported_amount' => 9000, 'status' => 'pending', 'report_token_hash' => 'h', 'token_expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $this->renew($reported, 422)->assertJsonPath('code', 'monthly_completed_sessions_outside_contract');
        $this->assertSame(1, StudentClass::where('StudentID', $reported->StudentID)->count());

        [$amended] = $this->fixture();
        \App\Models\StudentClassPricingAmendment::create(['student_class_id' => $amended->ID, 'effective_from' => '2026-11-01', 'rate' => 2000, 'rate_unit' => 'session', 'source_reference' => 'x', 'reason' => 'x', 'created_at' => now()]);
        $preview($amended)->assertJsonPath('blockers.1.code', 'adopt_source_discounted');
    }

    public function test_unbilled_stray_lesson_on_paid_or_unpaid_source_moves_without_changing_source_bill(): void
    {
        // #6779 #8: 4 October Sundays billed & PAID ($7,200) plus an unpriced attended 11-01.
        // Extending October is blocked because it's paid; renewal now adopts 11-01 into November without touching October's bill.
        [$paid, $paidInv, $paidStray, $paidSignIn] = $this->fixture(['Charge' => 7200, 'SessionCount' => 4, 'Paid' => 1, 'Pay' => 7200]);
        $paidInv->update(['TotalAmount' => 7200, 'PaidAmount' => 7200, 'Status' => 'paid']);
        InvoiceItem::where('InvoiceID', $paidInv->id)->update(['Amount' => 7200]);
        Payment::create(['InvoiceID' => $paidInv->id, 'Amount' => 7200, 'PaidAt' => now(), 'Method' => 'cash']);

        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$paid->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertOk()
            ->assertJsonPath('warnings.0.code', 'adopt_outside_lesson')
            ->assertJsonPath('warnings.0.adopt_mode', 'move_only')
            ->assertJsonPath('warnings.0.source_new_charge', 7200);

        $res = $this->renew($paid, 201)->assertJsonPath('adopted_session_ids', [$paidStray->id]);
        $newId = (int) $res->json('new_course.id');
        $this->assertSame($newId, (int) $paidStray->fresh()->StudentClassID);
        $this->assertSame($newId, (int) $paidSignIn->fresh()->StudentClassID);
        $this->assertSame(1, SessionDeductionLedger::netCount($newId));
        $this->assertSame(0, SessionDeductionLedger::netCount($paid->ID));
        $this->assertSame([7200, 4, 1], [(int) $paid->fresh()->Charge, (int) $paid->fresh()->SessionCount, (int) $paid->fresh()->Paid]);
        $this->assertSame([7200, 7200, 'paid'], [(int) $paidInv->fresh()->TotalAmount, (int) $paidInv->fresh()->PaidAmount, $paidInv->fresh()->Status]);
        $this->assertSame(7200, (int) InvoiceItem::where('InvoiceID', $paidInv->id)->sole()->Amount);
        $this->assertSame(5, ClassSession::where('StudentClassID', $newId)->count());
        $this->assertSame(9000, (int) StudentClass::find($newId)->Charge);
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'billing.monthly_renewal_adopt']);

        // Unpaid source with 4 Sundays + 1 extra October Wednesday ($held = 5 === SessionCount = 5) + unbilled 11-01:
        // moves 11-01 without reducing October's 5-lesson ($9,000) bill.
        [$extra, $extraInv, $extraStray] = $this->fixture();
        ClassSession::create(['StudentClassID' => $extra->ID, 'SessionDate' => '2026-10-14', 'StartTime' => '17:00', 'EndTime' => '19:00', 'Status' => 'attended', 'TeacherID' => 99]);
        $extraRes = $this->renew($extra, 201)->assertJsonPath('adopted_session_ids', [$extraStray->id]);
        $this->assertSame((int) $extraRes->json('new_course.id'), (int) $extraStray->fresh()->StudentClassID);
        $this->assertSame([9000, 5], [(int) $extra->fresh()->Charge, (int) $extra->fresh()->SessionCount]);
        $this->assertSame(9000, (int) $extraInv->fresh()->TotalAmount);
    }

    public function test_blocked_when_source_pricing_is_ambiguous_or_overcharged_or_is_a_package(): void
    {
        // Ambiguous: billed 6 sessions ($10,800) with only 4 inside Oct and 1 stray 11-01 ($held = 4, $held + $n = 5 !== 6).
        [$ambiguous, $ambInv, $ambStray] = $this->fixture(['Charge' => 10800, 'SessionCount' => 6]);
        $ambInv->update(['TotalAmount' => 10800]);
        InvoiceItem::where('InvoiceID', $ambInv->id)->update(['Amount' => 10800]);
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$ambiguous->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_not_priced_in_source');
        $this->renew($ambiguous, 422);
        $this->assertSame([10800, 6], [(int) $ambiguous->fresh()->Charge, (int) $ambiguous->fresh()->SessionCount]);
        $this->assertSame($ambiguous->ID, (int) $ambStray->fresh()->StudentClassID);

        // Overcharge guard: SessionCount = 4 ($held = 4) but paid Charge = 9000 (> 4 x 1800), so 11-01 might have been silently priced -> fail closed.
        [$overcharged, $overInv, $overStray] = $this->fixture(['Charge' => 9000, 'SessionCount' => 4, 'Paid' => 1, 'Pay' => 9000]);
        $overInv->update(['TotalAmount' => 9000, 'PaidAmount' => 9000, 'Status' => 'paid']);
        $this->renew($overcharged, 422)->assertJsonPath('code', 'monthly_completed_sessions_outside_contract');
        $this->assertSame($overcharged->ID, (int) $overStray->fresh()->StudentClassID);

        // Overpayment guard: Charge = TotalAmount = 7200, SessionCount = 4 ($held = 4), but actual Payment = 9000 (overpaid by 1800).
        // Extra cash might belong to the stray 11-01 lesson -> must fail closed with zero mutation.
        [$overpaid, $overpaidInv, $overpaidStray, $overpaidSignIn] = $this->fixture(['Charge' => 7200, 'SessionCount' => 4, 'Paid' => 1, 'Pay' => 7200]);
        $overpaidInv->update(['TotalAmount' => 7200, 'PaidAmount' => 7200, 'Status' => 'paid']);
        InvoiceItem::where('InvoiceID', $overpaidInv->id)->update(['Amount' => 7200]);
        Payment::create(['InvoiceID' => $overpaidInv->id, 'Amount' => 9000, 'PaidAt' => now(), 'Method' => 'cash']);
        $coursesBefore = StudentClass::where('StudentID', $overpaid->StudentID)->count();
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$overpaid->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertStatus(422)
            ->assertJsonPath('blockers.0.code', 'monthly_completed_sessions_outside_contract')
            ->assertJsonMissing(['code' => 'adopt_outside_lesson']);
        $this->renew($overpaid, 422)->assertJsonPath('code', 'monthly_completed_sessions_outside_contract');
        $this->assertSame($coursesBefore, StudentClass::where('StudentID', $overpaid->StudentID)->count());
        $this->assertSame($overpaid->ID, (int) $overpaidStray->fresh()->StudentClassID);
        $this->assertSame($overpaid->ID, (int) $overpaidSignIn->fresh()->StudentClassID);
        $this->assertSame([7200, 4], [(int) $overpaid->fresh()->Charge, (int) $overpaid->fresh()->SessionCount]);
        $this->assertSame([7200, 7200, 'paid'], [(int) $overpaidInv->fresh()->TotalAmount, (int) $overpaidInv->fresh()->PaidAmount, $overpaidInv->fresh()->Status]);
        $this->assertSame(9000, (int) Payment::where('InvoiceID', $overpaidInv->id)->sum('Amount'));

        // Codex P1 guard: active pricing amendment on SessionCount = 4 source must stay blocked (renewMonthly does not copy amendments).
        [$amended, $amendInv, $amendStray] = $this->fixture(['Charge' => 7200, 'SessionCount' => 4]);
        $amendInv->update(['TotalAmount' => 7200]);
        InvoiceItem::where('InvoiceID', $amendInv->id)->update(['Amount' => 7200]);
        \App\Models\StudentClassPricingAmendment::create(['student_class_id' => $amended->ID, 'effective_from' => '2026-11-01', 'rate' => 2000, 'rate_unit' => 'session', 'source_reference' => 'x', 'reason' => 'x', 'created_at' => now()]);
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$amended->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_source_discounted');
        $this->renew($amended, 422);
        $this->assertSame($amended->ID, (int) $amendStray->fresh()->StudentClassID);

        // Codex P2 guard: hourly course with SessionCount = 4 must stay blocked (actual per-lesson durations may differ from SessionDuration).
        [$hourlyPaid, $hourlyInv, $hourlyStray] = $this->fixture(['Charge' => 5000, 'SessionCount' => 4, 'Rate' => 1000, 'rate_unit' => 'hour', 'Paid' => 1, 'Pay' => 5000]);
        $hourlyInv->update(['TotalAmount' => 5000, 'PaidAmount' => 5000, 'Status' => 'paid']);
        $this->renew($hourlyPaid, 422)->assertJsonPath('code', 'monthly_completed_sessions_outside_contract');
        $this->assertSame($hourlyPaid->ID, (int) $hourlyStray->fresh()->StudentClassID);

        [$pkg] = $this->fixture(['PackageID' => 5]);
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$pkg->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_package_course');

        [$other, $inv3] = $this->fixture();
        InvoiceItem::where('InvoiceID', $inv3->id)->update(['StudentClassID' => 999999]);
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$other->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_source_invoice_ambiguous');
    }

    public function test_move_only_blocks_when_in_period_slot_is_leave_rescheduled_or_scheduled(): void
    {
        // Astra regression (#6826): 3 attended + 1 non-billable (leave / rescheduled / scheduled) inside Oct
        // with Rate=1800, Paid=7200 and a stray 11/01 attended lesson -> 4th paid slot is not confirmed billable in Oct,
        // so both renewal-preview and renew-monthly must fail closed with zero mutation.
        foreach (['leave', 'rescheduled', 'scheduled'] as $nonBillableStatus) {
            [$sc, $inv, $stray, $signIn] = $this->fixture(['Charge' => 7200, 'SessionCount' => 4, 'Paid' => 1, 'Pay' => 7200]);
            $inv->update(['TotalAmount' => 7200, 'PaidAmount' => 7200, 'Status' => 'paid']);
            InvoiceItem::where('InvoiceID', $inv->id)->update(['Amount' => 7200]);
            Payment::create(['InvoiceID' => $inv->id, 'Amount' => 7200, 'PaidAt' => now(), 'Method' => 'cash']);
            ClassSession::where('StudentClassID', $sc->ID)->whereDate('SessionDate', '2026-10-25')
                ->update(['Status' => $nonBillableStatus]);

            $coursesBefore = StudentClass::where('StudentID', $sc->StudentID)->count();
            $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$sc->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
                ->assertStatus(422)
                ->assertJsonPath('blockers.0.code', 'monthly_completed_sessions_outside_contract')
                ->assertJsonMissing(['code' => 'adopt_outside_lesson']);
            $this->renew($sc, 422)->assertJsonPath('code', 'monthly_completed_sessions_outside_contract');

            $this->assertSame($coursesBefore, StudentClass::where('StudentID', $sc->StudentID)->count(), "status={$nonBillableStatus} must not create renewal course");
            $this->assertSame($sc->ID, (int) $stray->fresh()->StudentClassID, "status={$nonBillableStatus} must not move stray session");
            $this->assertSame($sc->ID, (int) $signIn->fresh()->StudentClassID, "status={$nonBillableStatus} must not move sign-in");
            $this->assertSame(1, SessionDeductionLedger::netCount($sc->ID), "status={$nonBillableStatus} must keep deduction ledger");
            $this->assertSame([7200, 4], [(int) $sc->fresh()->Charge, (int) $sc->fresh()->SessionCount]);
            $this->assertSame([7200, 7200, 'paid'], [(int) $inv->fresh()->TotalAmount, (int) $inv->fresh()->PaidAmount, $inv->fresh()->Status]);
            $this->assertSame(7200, (int) Payment::where('InvoiceID', $inv->id)->sum('Amount'));
        }
    }

    public function test_missing_start_date_is_never_priced(): void
    {
        [$sc] = $this->fixture();
        $sc->StartDate = null;
        $m = new \ReflectionMethod(\App\Services\MonthlyRenewalPeriodService::class, 'adoptionPlan');
        $rows = collect([['id' => 1, 'date' => '2026-11-01', 'start' => '17:00']]);
        $this->assertSame('adopt_not_priced_in_source', $m->invoke(app(\App\Services\MonthlyRenewalPeriodService::class), $sc, $rows, '2026-10-31', '2026-11-30')['blocker']);
    }

    public function test_substitute_lesson_is_not_adopted_and_paused_source_stays_closed(): void
    {
        [$sub, , $session] = $this->fixture();
        \Illuminate\Support\Facades\DB::table('schedules')->insert(['student_id' => $sub->StudentID, 'teacher_id' => 7, 'day_of_week' => 7, 'start_time' => '17:00', 'end_time' => '19:00',
            'branch_id' => 1, 'schedule_date' => '2026-11-01', 'student_course_id' => $sub->ID, 'created_at' => now(), 'updated_at' => now()]);
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$sub->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_has_substitute');
        $this->renew($sub, 422);

        [$other, , $s2, $signIn] = $this->fixture();
        $signIn->update(['TeacherID' => 7]);
        $this->withHeaders($this->headers)->postJson("/api/v1/student-classes/{$other->ID}/renewal-preview", ['mode' => 'renew_monthly', 'end_date' => '2026-11-30'])
            ->assertJsonPath('blockers.1.code', 'adopt_has_substitute');

        [$paused] = $this->fixture(['Stop' => 1]);
        $this->renew($paused, 201);
        $this->assertSame(1, (int) $paused->fresh()->Stop);
    }
}
