<?php

namespace Tests\Feature\Billing;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Operations\PopOperationService;
use App\Operations\Strategies\SettledReceiptCorrectionStrategy as Correction;
use App\Operations\Strategies\SettledReceiptEvidence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Synthetic data only. No real IDs, authorization policy or registered operation. */
trait BuildsSettledReceipt
{
    use BuildsMoneyFixtures;

    private function settledExample(): array
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 10:00:00', 'Asia/Taipei'));
        $course = $this->course([['2026-09', 10500, 'paid', 10500, [[10500, 'transfer']]]], [
           'ScheduleMode' => 'date', 'StartDate' => '2026-07-02', 'EndDate' => '2026-09-04', 'Stop' => 1,
           'closed_reason' => 'settled', 'Paid' => 1, 'Charge' => 10500, 'Rate' => 2500, 'rate_unit' => 'session',
           'SessionCount' => 0, 'UsedSessions' => 2, 'RemainingSessions' => 0, 'TotalHours' => 10, 'settlement_day' => 1,
        ], ['2026-07-03', '2026-07-10']);
        $bill = Invoice::query()->where('StudentClassID', $course->ID)->sole();
        // The real bill carries the lesson evidence its payment confirm stored (same month, the wrong amount).
        $bill->forceFill(['IssueDate' => '2026-09-14', 'billing_snapshot' => [
            'version' => 1, 'source' => 'monthly_billable_sessions', 'billing_period' => '2026-09',
            'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'period_sessions' => 4, 'charge' => 10500, 'sessions' => [],
        ]])->save();
        $payment = Payment::where('InvoiceID', $bill->id)->sole();
        $report = PaymentReport::create([
            'InvoiceID' => $bill->id, 'StudentClassID' => $course->ID, 'StudentID' => $course->StudentID,
            'payment_date' => '2026-09-04','payment_method' => 'transfer','status' => 'confirmed',
            'reported_by_name' => 'Synthetic', 'reported_amount' => 10500,'payment_id' => $payment->id,
            'billing_period' => null, 'report_token_hash' => hash('sha256', 'test only'),
            'confirmed_at' => '2026-09-14 10:00:00','token_expires_at' => '2026-09-14 10:00:00',
        ]);
        $payment->forceFill(['PaidAt' => '2026-09-04','payment_report_id' => $report->id])->save();
        // Created out of date order. The identity check must protect the ID/date pairs.
        foreach (['2026-07-03','2026-07-10','2026-07-16','2026-07-22','2026-08-05','2026-07-29'] as $i => $d) {
            ClassSession::create(['StudentClassID' => $course->ID,'SessionDate' => $d,'StartTime' => '13:00','EndTime' => '15:00','Status' => $i < 2 ? 'cancelled' : 'scheduled']);
        }
        // The real course keeps dated booking rows, some paired with a second teacher's row. The correction leaves them alone.
        foreach ([['2026-07-02', 0], ['2026-07-03', 1], ['2026-07-09', 0], ['2026-07-10', 2], ['2026-07-23', 0],
            ['2026-07-22', 1], ['2026-07-29', 1]] as [$day, $paired]) {
            $slot = ['student_id' => $course->StudentID, 'teacher_id' => 1, 'day_of_week' => \Carbon\Carbon::parse($day)->dayOfWeekIso,
                'branch_id' => 1, 'student_course_id' => $course->ID, 'schedule_date' => $day, 'start_time' => '13:00:00',
                'end_time' => '15:00:00', 'type' => 'normal', 'deduction' => 0, 'created_at' => now(), 'updated_at' => now()];
            $first = DB::table('schedules')->insertGetId($slot);
            for ($n = 1; $n <= $paired; $n++) {
                DB::table('schedules')->insert(['deduction' => 1, 'original_schedule_id' => $n === $paired ? $first : null] + $slot);
            }
        }
        $sessions = ClassSession::where('StudentClassID', $course->ID)->orderBy('id')->get();
        foreach ($sessions as $row) {
            if ($row->Status === 'cancelled') {
                continue;
            }
            $extra = $row->Status === 'scheduled';
            DB::table('LearningRecord')->insert([
                'ClassSessionID' => $row->id, 'StudentClassID' => $course->ID, 'TeacherID' => 1,
                'Status' => $extra ? 'pending' : 'approved', 'SessionDeducted' => 0,
                'VoidedAt' => $extra ? '2026-08-28 10:00:00' : null, 'Content' => $extra ? '' : 'Synthetic',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if (!$extra) {
                DB::table('StudentSingIn')->insert(['StudentClassID' => $course->ID, 'ClassSessionID' => $row->id, 'TeacherID' => 1,
                    'StudentID' => $course->StudentID, 'Status' => 'present','SignInDT' => now()]);
                DB::table('session_deduction_ledger')->insert(['student_class_id' => $course->ID, 'class_session_id' => $row->id,
                    'event_type' => 'deduct','source' => 'attendance','created_at' => now(),'updated_at' => now()]);
            }
        }
        $p = ['student_id' => (int) $course->StudentID, 'campus_id' => 1, 'course_id' => (int) $course->ID,
            'invoice_id' => (int) $bill->id, 'report_id' => (int) $report->id, 'payment_id' => (int) $payment->id,
            'decision_reference' => 'settled-receipt-v1', 'expected_state_hash' => ''];
        $pairs = fn (string $state) => $sessions->where('Status', $state)->map(
            fn ($session) => [(int) $session->id, substr((string) $session->SessionDate, 0, 10)]
        )->values()->all();
        $key = [1, $p['course_id'], $p['invoice_id'], $p['report_id'], $p['payment_id'],
            $pairs('attended'), $pairs('scheduled'), $sessions->where('Status', 'cancelled')->pluck('id')->all()];
        $binding = hash('sha256', 'alltrue/settled-receipt/v1/'.json_encode($key, JSON_THROW_ON_ERROR));
        $evidence = new class ($binding) extends SettledReceiptEvidence {
            public function __construct(private readonly string $fixture)
            {
            }
            protected function expectedIdentity(): string
            {
                return $this->fixture;
            }
        };
        $service = new Correction($evidence);
        $preview = $service->preview($p);
        $p['expected_state_hash'] = $preview['state_hash'];
        $context = $this->requestFor($p);
        $plan = $service->plan($p, $context);
        self::assertTrue($plan['ok']);

        return compact('p', 'preview', 'context', 'plan', 'course', 'bill', 'payment', 'report', 'service', 'evidence', 'sessions');
    }

    private function requestFor(array $p): array
    {
        // Exercise the DB strategy in isolation. Real approvals belong to POP and are not created here.
        $id = (string) Str::uuid();
        $json = json_encode(PopOperationService::canonicalParameters($p), JSON_THROW_ON_ERROR);
        DB::table('pop_operation_requests')->insert(['id' => $id, 'operation_id' => Correction::OPERATION,
            'strategy_id' => Correction::class, 'catalog_version' => 1, 'parameters' => $json,
            'parameters_hash' => hash('sha256', $json), 'idempotency_key' => (string) Str::uuid(),
            'status' => 'approved', 'actor' => 'user:1', 'created_at' => now(), 'updated_at' => now()]);
        return ['operation_id' => $id, 'actor' => 'synthetic-runner'];
    }

    private function staffHeaders(): array
    {
        $user = \App\Models\User::create(['LoginName' => 'demo-local@example.invalid', 'Name' => 'Synthetic', 'PSW' => bin2hex(random_bytes(8)), 'type' => 'A', 'phone' => random_int(900000000, 999999999)]);
        \App\Models\UserCampus::create(['CampusID' => 1,'UserID' => $user->id,'Admin' => 1,'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        \App\Models\AuthToken::create(['user_id' => $user->id, 'token' => $token,'expires_at' => now()->addDay()]);
        return ['Authorization' => "Bearer $token", 'Accept' => 'application/json'];
    }
}
