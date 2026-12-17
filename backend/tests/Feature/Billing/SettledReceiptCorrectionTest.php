<?php

namespace Tests\Feature\Billing;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Operations\PopOperationCatalog;
use App\Operations\Strategies\SettledReceiptCorrectionStrategy as Correction;
use App\Services\Billing\ContractMoneyVerdict;
use App\Services\Billing\InvoiceNumber;
use App\Services\MonthlyBillingService;
use App\Services\MonthlyPeriodPaymentService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

final class SettledReceiptCorrectionTest extends TestCase
{
    use BuildsSettledReceipt;
    use RefreshDatabase;
    use TestTrait;

    public function test_unregistered_repair_is_exact_atomic_and_reversible(): void
    {
        ['service' => $service, 'evidence' => $evidence, 'p' => $p, 'preview' => $preview, 'context' => $ctx, 'plan' => $plan,
            'course' => $course, 'bill' => $bill, 'payment' => $payment, 'report' => $report] = $this->settledExample();
        $before = $evidence->capture($p, false);
        self::assertSame(['state_hash', 'previous', 'corrected', 'cancel_count', 'lesson_count'], array_keys($preview));
        self::assertSame([10500,5000,4,2], array_slice(array_values($preview), 1));
        self::assertSame(['no_invoice' => 6], array_count_values(array_column(app(ContractMoneyVerdict::class)->lessons($course), 'payment')));
        $originalNumber = InvoiceNumber::for($bill);
        $originalPayment = $payment->fresh()->getRawOriginal();
        $oldRequests = DB::table('pop_operation_requests')->get()->map(fn ($r) => (array) $r)->all();
        $this->app->register(\Illuminate\Mail\MailServiceProvider::class);
        Http::fake();
        Mail::fake();
        Notification::fake();
        Queue::fake();

        $result = $service->execute($plan, $ctx);
        self::assertTrue($result['ok']);
        self::assertTrue($service->verify($plan, $result)['ok']);
        self::assertTrue($service->execute($plan, $ctx)['already_applied']);
        self::assertSame(1, DB::table('pop_execution_records')->where('operation_id', $ctx['operation_id'])->count());
        $after = $evidence->capture($p, false);
        self::assertSame($before['mirrors'], $after['mirrors']);
        foreach ($before['sessions'] as $index => $session) {
            if ($session['Status'] !== 'scheduled') {
                self::assertSame($session, $after['sessions'][$index]);
            } else {
                self::assertSame('cancelled', $after['sessions'][$index]['Status']);
            }
        }
        self::assertSame($originalPayment, $payment->fresh()->getRawOriginal());
        self::assertSame('voided', $report->fresh()->status);
        self::assertSame(10500, (int) $report->fresh()->reported_amount);
        self::assertSame([10500,-10500,5000], Payment::where('InvoiceID', $bill->id)->orderBy('id')->get()->map(fn ($m) => (int) $m->Amount)->all());
        $updated = PaymentReport::where('InvoiceID', $bill->id)->where('status', 'confirmed')->sole();
        self::assertSame(1, Invoice::where('StudentClassID', $course->ID)->count());
        self::assertSame(5000, (int) InvoiceItem::where('InvoiceID', $bill->id)->sole()->Amount);
        self::assertSame(5000, (int) $course->fresh()->Charge);
        self::assertSame('settled', $course->fresh()->closed_reason);
        self::assertNull(app(MonthlyBillingService::class)->unbilledPeriodFor($course->fresh()));
        self::assertSame([], app(MonthlyPeriodPaymentService::class)->batch(collect([$course->fresh()]))[$p['course_id']]['review_reasons']);
        $money = app(ContractMoneyVerdict::class)->forCourse($course->fresh());
        self::assertSame(['paid',5000,5000,0,0], [$money->status,$money->owed,$money->applied,$money->outstanding,$money->overpaid]);
        self::assertSame(['paid' => 2], array_count_values(array_column(app(ContractMoneyVerdict::class)->lessons($course->fresh()), 'payment')));
        self::assertSame($oldRequests, DB::table('pop_operation_requests')->get()->map(fn ($r) => (array) $r)->all());
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();

        $headers = $this->staffHeaders();
        $this->getJson("/api/v1/payment-reports/{$report->id}/receipt", $headers)->assertStatus(422);
        $receipt = $this->getJson("/api/v1/payment-reports/{$updated->id}/receipt", $headers)->assertOk()->json();
        $ledger = $this->getJson("/api/v1/accounting/ledger?student_class_id={$course->ID}", $headers)->assertOk()->json();
        $slip = $this->getJson("/api/v1/invoices/{$bill->id}/slip-data", $headers)->assertOk()->json();
        self::assertSame(5000, (int)$receipt['amount']);
        self::assertSame('2026/09/04', $receipt['payment_date']);
        self::assertSame(['2026/07/03','2026/07/10'], $receipt['attended_dates']);
        self::assertSame(2, (int)$receipt['period_sessions']);
        self::assertSame('2026-09', $receipt['billing_period']);
        self::assertSame($originalNumber, $ledger['invoices'][0]['invoice_no']);
        self::assertSame(0, $ledger['summary']['anomaly_count']);
        self::assertSame(5000, $ledger['summary']['invoice_total']);
        self::assertSame(5000, $ledger['summary']['applied_total']);
        self::assertSame(0, $ledger['summary']['outstanding_total']);
        self::assertSame(0, $ledger['summary']['overpaid_total']);
        self::assertSame(1, $ledger['summary']['receipt_count']);
        self::assertSame(10500, $ledger['summary']['voided_total']);
        self::assertSame(5000, (int)$slip['total_amount']);
        self::assertSame(5000, (int)$slip['paid_amount']);
        self::assertSame(0, (int)$slip['remaining']);
        self::assertCount(2, $slip['sessions']);
        self::assertSame(['2026-07-03','2026-07-10'], array_column($slip['sessions'], 'date'));
        self::assertFalse((bool)$slip['amount_discrepancy']);
        foreach (['2026-07' => 0,'2026-08' => 0,'2026-09' => 5000,'2026-12' => 0] as $month => $actual) {
            $end = \Carbon\Carbon::parse($month.'-01')->endOfMonth()->toDateString();
            $response = $this->getJson("/api/v1/accounting/payments?start=$month-01&end=$end&status=all", $headers)->assertOk()->json();
            $summary = $response['summary'];
            self::assertSame($actual, $summary['grand_total']);
            self::assertSame($actual, $summary['transfer_total']);
            self::assertSame((int)($actual > 0), $summary['total_count']);
            self::assertSame(0, $summary['duplicate_payment_course_count']);
            $number = (int)substr($month, 5);
            $roster = $this->getJson("/api/v1/accounting/monthly-roster?year=2026&month=$number&branch_id=1", $headers)->assertOk();
            self::assertSame($actual, $roster->json('summary.paid_this_month'), $month);
        }

        self::assertSame($report->getRawOriginal('confirmed_at'), $updated->getRawOriginal('confirmed_at'));
        $parent = \Illuminate\Support\Str::random(32);
        \App\Models\ParentSession::create(['StudentID' => $p['student_id'], 'TokenHash' => hash('sha256', $parent), 'ExpiresAt' => now()->addHour()]);
        $parentHeaders = ['Authorization' => 'Bearer '.$parent];
        $history = $this->getJson('/api/v1/parent/billing-history', $parentHeaders)->assertOk()->json('records');
        $record = collect($history)->where('student_class_id', $course->ID)->sole();
        self::assertSame([5000, 5000, 'paid'], [$record['charge'], $record['paid'], $record['status']]);
        $this->getJson("/api/v1/accounting/ledger?student_class_id={$course->ID}", $parentHeaders)->assertUnauthorized();
        $this->getJson("/api/v1/payment-reports/{$updated->id}/receipt", $parentHeaders)->assertUnauthorized();

        self::assertTrue($service->rollback($result['snapshot'], $ctx)['ok']);
        self::assertSame($before, $evidence->capture($p, false));
        self::assertTrue($service->rollback($result['snapshot'], $ctx)['already_rolled_back']);
        self::assertFalse($service->plan($p, $ctx)['ok']);
        self::assertFalse($service->verify($plan, $result)['ok']);
        $this->expectException(RuntimeException::class);
        $service->execute($plan, $ctx);
    }

    private function rejected(callable $work): void
    {
        try {
            $work();
        } catch (RuntimeException $e) {
            self::assertContains($e->getMessage(), ['settled_receipt_not_eligible', 'settled_receipt_proof_or_state_mismatch', 'unexpected_lesson_state']);
            return;
        }
        self::fail('Unexpectedly allowed a change');
    }

    public function test_no_entry_point_or_parameter_override_can_select_another_case(): void
    {
        ['service' => $service, 'p' => $p, 'context' => $ctx, 'evidence' => $evidence, 'plan' => $plan] = $this->settledExample();
        $before = $evidence->capture($p, false);
        self::assertFalse(app(Correction::class)->plan($p, $ctx)['ok']);
        $this->rejected(fn () => app(Correction::class)->execute($plan, $ctx));
        $reads = 0;
        DB::listen(static function () use (&$reads): void {
            $reads++;
        });
        $this->rejected(fn () => $evidence->capture(array_replace($p, ['student_id' => (string) $p['student_id']]), false));
        self::assertSame(0, $reads, 'Malformed identities must be rejected before any lookup.');
        foreach (['course_id', 'invoice_id', 'student_id', 'campus_id', 'payment_id', 'report_id'] as $field) {
            foreach ([$p[$field] + 1, (string) $p[$field], 0, null] as $bad) {
                $input = array_replace($p, [$field => $bad]);
                self::assertFalse($service->plan($input)['ok']);
                $this->rejected(fn () => $service->execute(array_replace($plan, ['parameters' => $input]), $this->requestFor($input)));
            }
        }
        foreach (['decision_reference' => 'arbitrary', 'amount' => 1, 'override' => true, 'expected_state_hash' => ''] as $key => $bad) {
            self::assertFalse($service->plan(array_replace($p, [$key => $bad]))['ok']);
        }
        foreach ([[], ['operation_id' => 'not-a-request'], array_replace($ctx, ['actor' => ' '])] as $badContext) {
            $this->rejected(fn () => $service->execute($plan, $badContext));
        }
        foreach (['status' => 'awaiting_approval', 'operation_id' => 'not-this-case', 'strategy_id' => self::class, 'actor' => 'pop_machine',
            'parameters' => '{}', 'parameters_hash' => str_repeat('0', 64)] as $key => $value) {
            $another = $this->requestFor($p);
            DB::table('pop_operation_requests')->where('id', $another['operation_id'])->update([$key => $value]);
            $this->rejected(fn () => $service->execute($plan, $another));
        }
        foreach ([['ok' => 1], ['digest' => 'changed'], ['parameters' => array_replace($p, ['decision_reference' => 'unreviewed'])]] as $changes) {
            $this->rejected(fn () => $service->execute(array_replace($plan, $changes), $ctx));
        }
        $unapproved = $this->requestFor($p);
        DB::table('pop_operation_requests')->where('id', $unapproved['operation_id'])->update(['status' => 'failed']);
        $this->rejected(fn () => $service->execute($plan, $unapproved));
        self::assertSame($before, $evidence->capture($p, false));
        self::assertSame(0, DB::table('pop_execution_records')->where('operation_id', $ctx['operation_id'])->count());
        // Registered since the second PR: the only route is the read-only preview, and nothing executes over HTTP.
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), Correction::OPERATION));
        self::assertSame(['api/v1/pop/operations/'.Correction::OPERATION.'/preview'], $routes->map->uri()->values()->all());
        self::assertSame(['POST'], $routes->flatMap->methods()->values()->all());
        self::assertSame(Correction::class, app(PopOperationCatalog::class)->operation(Correction::OPERATION)['strategy_class']);
    }

    /** A fresh request hash for an ineligible ledger cannot give it permission to run. */
    private function refuseEvenAfterRefresh(array $f, callable $edit): void
    {
        ['service' => $service, 'p' => $p, 'context' => $ctx, 'evidence' => $evidence, 'plan' => $plan] = $f;
        DB::beginTransaction();
        try {
            $edit();
            $before = $evidence->capture($p, false);
            self::assertFalse($service->plan($p)['ok']);
            $this->rejected(fn () => $service->execute($plan, $ctx));
            $p['expected_state_hash'] = hash('sha256', json_encode(\App\Operations\PopOperationService::canonicalParameters($before), JSON_THROW_ON_ERROR));
            self::assertNotSame($plan['digest'], $p['expected_state_hash']);
            self::assertFalse($service->plan($p)['ok']);
            $forged = ['ok' => true, 'parameters' => $p, 'digest' => $p['expected_state_hash']];
            $this->rejected(fn () => $service->execute($forged, $this->requestFor($p)));
            self::assertSame($before, $evidence->capture($p, false));
        } finally {
            DB::rollBack();
        }
    }

    public function test_changing_any_amount_or_surplus_lesson_is_rejected_even_with_a_new_hash(): void
    {
        $this->seed = (int) (getenv('ERIS_SEED') ?: 6772026);
        $f = $this->settledExample();
        $p = $f['p'];
        $choices = [
            ['StudentClass', 'ID', $p['course_id'], 'Rate', 2500],
            ['StudentClass', 'ID', $p['course_id'], 'Charge', 10500],
            ['Invoice', 'id', $p['invoice_id'], 'TotalAmount', 10500],
            ['Invoice', 'id', $p['invoice_id'], 'PaidAmount', 10500],
            ['payment_reports', 'id', $p['report_id'], 'reported_amount', 10500],
            ['Payment', 'id', $p['payment_id'], 'Amount', 10500],
        ];
        $ids = $f['sessions']->where('Status', 'scheduled')->pluck('id')->all();
        $this->shrinkingTimeLimit(3)->limitTo(32)->forAll(Generators::choose(0, 5), Generators::choose(1, 2499), Generators::choose(0, 3))
            ->then(function (int $which, int $delta, int $index) use ($f, $choices, $ids): void {
                [$table, $pk, $id, $column, $old] = $choices[$which];
                $this->refuseEvenAfterRefresh($f, fn () => DB::table($table)->where($pk, $id)->update([$column => $old + ($delta % 2 ? $delta : -$delta)]));
                $this->refuseEvenAfterRefresh($f, fn () => DB::table('ClassSession')->where('id', $ids[$index])->update(['session_charge' => $delta]));
            });
    }

    public function test_reopened_teaching_attendance_and_inconsistent_links_refuse_a_fresh_request(): void
    {
        $f = $this->settledExample();
        $p = $f['p'];
        $extra = $f['sessions']->firstWhere('Status', 'scheduled')->id;
        foreach ([
            ['ClassSession', 'id', $extra, ['StartTime' => '13:00:01']],
            ['ClassSession', 'id', $extra, ['Status' => 'attended']],
            ['ClassSession', 'id', $extra, ['IsContractException' => 1]],
            ['ClassSession', 'id', $f['sessions']->firstWhere('Status', 'cancelled')->id, ['SessionDate' => '2026-07-17']],
            ['StudentClass', 'ID', $p['course_id'], ['teaching_campus_id' => 2]],
            ['StudentClass', 'ID', $p['course_id'], ['RemainingSessions' => 1]],
            ['StudentClass', 'ID', $p['course_id'], ['Paid' => 0]],
            ['StudentClass', 'ID', $p['course_id'], ['Pay' => 800]],
            ['StudentClass', 'ID', $p['course_id'], ['Stop' => 0]],
            ['StudentClass', 'ID', $p['course_id'], ['closed_reason' => null]],
            ['StudentClass', 'ID', $p['course_id'], ['StartDate' => '2026-07-01']],
            ['StudentClass', 'ID', $p['course_id'], ['EndDate' => '2026-09-05']],
            ['StudentClass', 'ID', $p['course_id'], ['SessionCount' => 5]],
            ['StudentClass', 'ID', $p['course_id'], ['UsedSessions' => 1]],
            ['StudentClass', 'ID', $p['course_id'], ['ScheduleMode' => 'count']],
            ['StudentClass', 'ID', $p['course_id'], ['rate_unit' => 'hour']],
            ['StudentClass', 'ID', $p['course_id'], ['ClassType' => 'tutoring']],
            ['Invoice', 'id', $p['invoice_id'], ['Status' => 'partial']],
            ['Invoice', 'id', $p['invoice_id'], ['ScheduleModeAtIssue' => 'count']],
            ['Invoice', 'id', $p['invoice_id'], ['IssueDate' => '2026-09-13']],
            ['Invoice', 'id', $p['invoice_id'], ['reconciled_by' => 2]],
            ['Invoice', 'id', $p['invoice_id'], ['billing_period' => '2026-08']],
            ['Invoice', 'id', $p['invoice_id'], ['reconciled_at' => now()]],
            ['Invoice', 'id', $p['invoice_id'], ['billing_snapshot' => '{}']],
            ['payment_reports', 'id', $p['report_id'], ['StudentID' => $p['student_id'] + 1]],
            ['payment_reports', 'id', $p['report_id'], ['payment_date' => '2026-09-03']],
            ['payment_reports', 'id', $p['report_id'], ['payment_id' => null]],
            ['payment_reports', 'id', $p['report_id'], ['InvoiceID' => null]],
            ['payment_reports', 'id', $p['report_id'], ['billing_period' => '2026-08']],
            ['payment_reports', 'id', $p['report_id'], ['status' => 'pending']],
            ['payment_reports', 'id', $p['report_id'], ['payment_method' => 'cash']],
            ['payment_reports', 'id', $p['report_id'], ['voided_at' => now()]],
            ['payment_reports', 'id', $p['report_id'], ['voided_by' => 1]],
            ['payment_reports', 'id', $p['report_id'], ['void_reason' => 'new reason']],
            ['payment_reports', 'id', $p['report_id'], ['rejection_note' => 'new review']],
            ['Payment', 'id', $p['payment_id'], ['PaidAt' => '2026-09-03']],
            ['Payment', 'id', $p['payment_id'], ['receipt_url' => 'https://example.invalid/slip']],
            ['Payment', 'id', $p['payment_id'], ['Method' => 'cash']],
            ['Payment', 'id', $p['payment_id'], ['Amount' => 5000]],
            ['Payment', 'id', $p['payment_id'], ['payment_report_id' => null]],
            ['LearningRecord', 'ClassSessionID', $extra, ['VoidedAt' => null]],
            ['LearningRecord', 'ClassSessionID', $extra, ['ApprovedBy' => 1]],
            ['LearningRecord', 'ClassSessionID', $extra, ['ApprovedAt' => now()]],
            ['LearningRecord', 'ClassSessionID', $extra, ['Status' => 'approved']],
            ['LearningRecord', 'ClassSessionID', $extra, ['StudentID' => $p['student_id'] + 1]],
            ['LearningRecord', 'ClassSessionID', $extra, ['StudentClassID' => $p['course_id'] + 1]],
            ['ClassSession', 'id', $extra, ['EndTime' => '16:00:00']],
            ['ClassSession', 'id', $f['sessions']->firstWhere('Status', 'attended')->id, ['session_charge' => 2200]],
            ['LearningRecord', 'ClassSessionID', $extra, ['Content' => 'new work']],
            ['LearningRecord', 'ClassSessionID', $extra, ['QuizScore' => 0]],
            ['LearningRecord', 'ClassSessionID', $extra, ['SessionDeducted' => 1]],
            ['LearningRecord', 'ClassSessionID', $f['sessions']->firstWhere('Status', 'attended')->id, ['VoidedAt' => now()]],
            ['session_deduction_ledger', 'student_class_id', $p['course_id'], ['event_type' => 'reverse']],
            ['StudentSingIn', 'StudentClassID', $p['course_id'], ['VoidedAt' => now()]],
            ['StudentSingIn', 'StudentClassID', $p['course_id'], ['CampusID' => 2]],
            ['StudentSingIn', 'StudentClassID', $p['course_id'], ['StudentID' => $p['student_id'] + 1]],
            ['StudentSingIn', 'StudentClassID', $p['course_id'], ['StudentClassID' => $p['course_id'] + 1]],
        ] as [$table, $pk, $id, $change]) {
            $this->refuseEvenAfterRefresh($f, fn () => DB::table($table)->where($pk, $id)->update($change));
        }
        $this->refuseEvenAfterRefresh($f, fn () => DB::table('LearningRecord')->where('ClassSessionID', $extra)->delete());
        $this->refuseEvenAfterRefresh($f, fn () => InvoiceItem::create(['InvoiceID' => $p['invoice_id'], 'StudentClassID' => $p['course_id'],
            'Amount' => 1, 'Description' => 'existing item']));
        $this->refuseEvenAfterRefresh($f, fn () => Payment::create(['InvoiceID' => $p['invoice_id'], 'Method' => 'cash',
            'PaidAt' => '2026-09-04', 'Amount' => 100]));
        $this->refuseEvenAfterRefresh($f, fn () => DB::table('StudentSingIn')->insert(['StudentClassID' => $p['course_id'],
            'ClassSessionID' => $extra, 'TeacherID' => 1, 'StudentID' => $p['student_id'], 'Status' => 'present', 'SignInDT' => now()]));
        $this->refuseEvenAfterRefresh($f, fn () => DB::table('session_deduction_ledger')->insert(['student_class_id' => $p['course_id'],
            'class_session_id' => $extra, 'event_type' => 'deduct', 'source' => 'attendance', 'created_at' => now(), 'updated_at' => now()]));
    }

    public function test_conflicts_outside_the_original_snapshot_cannot_hide_behind_a_valid_hash(): void
    {
        $f = $this->settledExample();
        ['service' => $service, 'p' => $p, 'context' => $ctx, 'plan' => $plan, 'evidence' => $evidence] = $f;
        $extra = $f['sessions']->firstWhere('Status', 'scheduled')->id;
        $before = $evidence->capture($p, false);
        $other = $this->course([['2026-09', 200, 'unpaid', 0, []]], [], ['2026-08-28']);
        $foreign = Invoice::where('StudentClassID', $other->ID)->sole();
        $course = $p['course_id'];
        $extraLesson = ['student_class_id' => $course, 'class_session_id' => $extra];
        $link = $extraLesson + ['learning_record_id' => DB::table('LearningRecord')->where('ClassSessionID', $extra)->value('id'),
            'student_id' => $p['student_id'], 'campus_id' => 1, 'teacher_id' => 1, 'content' => 'new work'];
        $lessonDate = ['student_class_id' => $course, 'session_date' => '2026-07-16', 'start_time' => '13:00',
            'campus_id' => 1, 'teacher_user_id' => 1];
        $group = DB::table('course_contract_groups')->insertGetId(['student_id' => $p['student_id'], 'campus_id' => 1]);
        $related = [
            'payment_reports' => ['StudentID' => $other->StudentID, 'StudentClassID' => $other->ID, 'InvoiceID' => $p['invoice_id'],
                'reported_by_name' => 'fixture', 'payment_date' => '2026-09-04', 'reported_amount' => 200,
                'report_token_hash' => hash('sha256', 'foreign report'), 'token_expires_at' => now()->addHour()],
            'LearningRecord' => ['StudentClassID' => $other->ID, 'TeacherID' => 1, 'Content' => 'linked lesson',
                'ClassSessionID' => DB::table('ClassSession')->where('StudentClassID', $other->ID)->sole()->id,
                'CheckOfRecordID' => $link['learning_record_id']],
            'contract_sibling_transfers' => ['idempotency_key' => 'fixture', 'campus_id' => 1,
                'source_student_class_id' => $course, 'target_student_class_id' => $other->ID,
                'source_student_id' => $p['student_id'], 'target_student_id' => $other->StudentID,
                'purchased_sessions' => 2, 'moved_sessions' => 1, 'paid_amount' => 10500, 'amount' => 2500,
                'transfer_out_payment_id' => 1, 'transfer_in_payment_id' => 2, 'reason' => 'fixture', 'created_by' => 1],
            'invoice_corrections' => ['student_class_id' => $course, 'reason' => 'correction', 'idempotency_key' => 'fixture'],
            'schedules' => ['student_id' => $p['student_id'], 'branch_id' => 1, 'student_course_id' => $course,
                'day_of_week' => 4, 'schedule_date' => '2026-07-16', 'start_time' => '13:00', 'end_time' => '15:00',
                'status' => 'scheduled', 'type' => 'normal', 'deduction' => 1],
            'course_contract_group_members' => ['group_id' => $group, 'student_class_id' => $course, 'relation_type' => 'renewal'],
            'student_class_pricing_amendments' => ['student_class_id' => $course, 'effective_from' => '2026-07-01',
                'rate' => 2300, 'source_reference' => 'test', 'reason' => 'synthetic'],
            'class_session_reassignments' => ['class_session_id' => $extra, 'old_student_class_id' => $course,
                'new_student_class_id' => $other->ID, 'reason' => 'change'],
            'session_entitlement_transfers' => ['class_session_id' => $extra, 'source_student_class_id' => $course,
                'target_student_class_id' => $other->ID, 'reason' => 'change', 'decision_reference' => 'test',
                'transferred_at' => now(), 'snapshot_before' => '{}'],
            'learning_record_teacher_comments' => $link + ['author_user_id' => 1],
            'learning_record_feedbacks' => array_diff_key($link, ['class_session_id' => true]),
            'exception_workflows' => $extraLesson + ['source_key' => 'sample', 'campus_id' => 1, 'type' => 'leave'],
            'session_charge_backfill_log' => $extraLesson,
            'package_session_ledger' => $extraLesson + ['package_id' => 1, 'delta' => 1],
            'schedule_discrepancies' => ['reporter_id' => 1, 'branch_id' => 1, 'class_session_id' => $extra, 'discrepancy_type' => 'wrong_time'],
            'session_coverages' => ['student_class_id' => $course, 'occurrence_date' => '2026-07-16', 'start_hm' => '13:00', 'status' => 'active'],
            'truefit_lesson_preps' => $lessonDate + ['material_unit_key' => 'demo', 'brief_json' => '{}'],
            'truefit_diagnoses' => $lessonDate + ['diagnosis_json' => '{}'],
            'truefit_mastery_evidence' => $lessonDate + ['mastery_json' => '{}'],
            'truefit_observations' => $lessonDate + ['observation_json' => '{}'],
            'truefit_remediations' => $lessonDate + ['remediation_json' => '{}'],
            'contract_subject_credit_transfers' => ['operation_key' => 'fixture', 'request_fingerprint' => 'fixture', 'campus_id' => 1,
                'student_id' => $p['student_id'], 'source_student_class_id' => $other->ID, 'template_student_class_id' => $course,
                'target_student_class_id' => $other->ID, 'source_invoice_id' => $foreign->id, 'target_invoice_id' => $foreign->id,
                'transfer_out_payment_id' => 999005, 'transfer_in_payment_id' => 999006, 'created_by' => 1, 'sessions' => 1,
                'amount' => 200, 'unit_price' => '200', 'lesson_minutes' => 60, 'reason' => 'fixture',
                'source_before' => '{}', 'source_after' => '{}', 'target_after' => '{}'],
            'payment_report_reassignments' => ['from_report_id' => $p['report_id'], 'to_report_id' => 999001, 'to_invoice_id' => $foreign->id,
                'from_student_id' => $p['student_id'], 'to_student_id' => $other->StudentID, 'campus_id' => 1, 'amount' => 200,
                'reason' => 'fixture', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'actor_user_id' => 1],
            'session_corrections' => ['session_id' => $extra, 'replaced_by_session_id' => 999002, 'correction_reason' => 'fixture',
                'decision_reference' => 'test', 'decided_at' => now(), 'previous_status' => 'scheduled', 'new_status' => 'cancelled'],
            'student_plan_units' => ['plan_id' => 999003, 'title' => 'fixture', 'planned_start' => '2026-07-01',
                'planned_end' => '2026-07-31', 'completed_session_id' => $extra],
            'learning_record_teacher_changes' => ['learning_record_id' => $link['learning_record_id'], 'new_teacher_id' => 1, 'changed_by' => 1],
            'learning_record_author_snapshots' => ['learning_record_id' => $link['learning_record_id'], 'new_teacher_id' => 1,
                'status_at_snapshot' => 'draft', 'payload' => '{}'],
            'feedback_push_log' => ['feedback_id' => 999004, 'direction' => 'out', 'learning_record_id' => $link['learning_record_id']],
        ];
        $insertions = [];
        foreach ($related as $table => $row) {
            $insertions[] = fn () => DB::table($table)->insert($row);
        }
        foreach ([
            ...$insertions,
            fn () => DB::table('schedules')->where('student_course_id', $p['course_id'])->orderBy('id')->limit(1)->update(['branch_id' => 2]),
            fn () => DB::table('schedules')->where('student_course_id', $p['course_id'])->orderBy('id')->limit(1)->update(['original_schedule_id' => 999001]),
            fn () => DB::table('schedules')->where('student_course_id', $p['course_id'])->where('schedule_date', '2026-07-22')
                ->orderBy('id')->limit(1)->update(['start_time' => '16:00:00']),
            fn () => DB::table('schedules')->insert(['student_id' => $p['student_id'], 'branch_id' => 1, 'student_course_id' => $other->ID,
                'day_of_week' => 5, 'schedule_date' => '2026-07-03', 'start_time' => '13:00', 'end_time' => '15:00', 'type' => 'normal',
                'deduction' => 1, 'original_schedule_id' => DB::table('schedules')->where('student_course_id', $p['course_id'])->min('id')]),
            fn () => DB::table('bank_transactions')->insert(['campus_id' => 1, 'amount' => 10500,
                'transaction_date' => '2026-09-04', 'matched_payment_id' => $p['payment_id']]),
            fn () => DB::table('payroll_run_lines')->insert(['run_id' => 1, 'class_session_id' => $extra,
                'teacher_id' => 1, 'payload' => '{}']),
            fn () => DB::table('InvoiceItem')->insert(['InvoiceID' => $foreign->id, 'StudentClassID' => $p['course_id'],
                'Description' => 'Foreign item', 'Amount' => 200]),
            fn () => Payment::create(['InvoiceID' => $foreign->id, 'payment_report_id' => $p['report_id'],
                'PaidAt' => '2026-09-04', 'Method' => 'transfer', 'Amount' => 200]),
            fn () => DB::table('payment_reports')->where('id', $p['report_id'])->update(['StudentClassID' => $other->ID]),
            fn () => DB::table('ClassSession')->where('id', $extra)->update(['SessionDate' => '2026-07-31']),
            function () use ($f, $extra): void {
                $otherId = $f['sessions']->where('Status', 'scheduled')->values()[1]->id;
                DB::table('ClassSession')->where('id', $extra)->update(['SessionDate' => '2026-07-31']);
                DB::table('ClassSession')->where('id', $otherId)->update(['SessionDate' => '2026-07-16']);
                DB::table('ClassSession')->where('id', $extra)->update(['SessionDate' => '2026-07-22']);
            },
            fn () => ClassSession::create(['StudentClassID' => $p['course_id'], 'SessionDate' => '2026-08-31',
                'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'scheduled']),
            fn () => $this->invoice($f['course'], \App\Models\Student::findOrFail($p['student_id']), '2026-08', 200, 'unpaid', 0, []),
        ] as $conflict) {
            DB::beginTransaction();
            try {
                $conflict();
                self::assertFalse($service->plan($p)['ok']);
                $this->rejected(fn () => $service->preview($p));
                $this->rejected(fn () => $service->execute($plan, $ctx));
            } finally {
                DB::rollBack();
            }
        }
        self::assertSame($before, $evidence->capture($p, false));
        $result = $service->execute($plan, $ctx);
        self::assertTrue($service->verify($plan, $result)['ok']);
        self::assertSame($foreign->getRawOriginal(), $foreign->fresh()->getRawOriginal());
        self::assertSame((int) $other->Charge, (int) $other->fresh()->Charge);
    }

    public function test_retries_are_bound_to_a_single_request_proof_and_unchanged_state(): void
    {
        ['service' => $service, 'p' => $p, 'context' => $ctx, 'evidence' => $evidence, 'plan' => $plan] = $this->settledExample();
        $before = $evidence->capture($p, false);
        $other = $this->requestFor($p);
        $result = $service->execute($plan, $ctx);
        $snapshot = $result['snapshot'];
        self::assertSame(['request_id', 'proof_hash'], array_keys($snapshot));
        self::assertTrue($service->plan($p, $ctx)['ok']);
        self::assertFalse($service->plan($p, $other)['ok']);
        $this->rejected(fn () => $service->execute($plan, $other));
        $this->rejected(fn () => $service->rollback($snapshot, $other));
        $bad = array_replace($snapshot, ['proof_hash' => str_repeat('a', 64)]);
        $this->rejected(fn () => $service->rollback($bad, $ctx));
        self::assertFalse($service->verify($plan, array_replace($result, ['snapshot' => $bad]))['ok']);
        self::assertFalse($service->verify(array_replace($plan, ['digest' => 'changed']), $result)['ok']);
        $request = DB::table('pop_operation_requests')->where('id', $ctx['operation_id']);
        $request->update(['status' => 'awaiting_approval']);
        $this->rejected(fn () => $service->rollback($snapshot, $ctx));
        $request->update(['status' => 'succeeded']);
        DB::beginTransaction();
        try {
            DB::table('Invoice')->where('id', $p['invoice_id'])->update(['PaidAmount' => 0]);
            $changed = $evidence->capture($p, false);
            self::assertFalse($service->verify($plan, $result)['ok']);
            $this->rejected(fn () => $service->execute($plan, $ctx));
            $this->rejected(fn () => $service->rollback($snapshot, $ctx));
            self::assertSame($changed, $evidence->capture($p, false));
        } finally {
            DB::rollBack();
        }
        self::assertTrue($service->rollback($snapshot, $ctx)['ok']);
        self::assertSame($before, $evidence->capture($p, false));
        $this->rejected(fn () => $service->execute($plan, $other));
        DB::table('Invoice')->where('id', $p['invoice_id'])->update(['Note' => 'new work after rollback']);
        $this->rejected(fn () => $service->rollback($snapshot, $ctx));
        $records = DB::table('pop_execution_records')->where('operation_id', $ctx['operation_id'])->get();
        self::assertCount(2, $records);
        foreach (['reported_by_name', 'Synthetic', 'report_token_hash', 'LearningRecord', 'account_last5'] as $field) {
            self::assertStringNotContainsString($field, $records->toJson());
        }
        self::assertEqualsCanonicalizing(
            ['billing.settled_receipt.repair-proof', 'billing.settled_receipt.repair-proof-rollback'],
            DB::table('security_audit_events')->where('correlation_id', $ctx['operation_id'])->pluck('event_type')->all()
        );
    }

    public function test_each_failed_write_including_audit_leaves_no_partial_repair_or_undo(): void
    {
        ['service' => $service, 'p' => $p, 'context' => $ctx, 'evidence' => $evidence, 'plan' => $plan] = $this->settledExample();
        $before = $evidence->capture($p, false);
        $fault = (object) ['prefix' => null, 'remaining' => 0];
        DB::listen(static function ($query) use ($fault): void {
            if ($fault->prefix !== null && str_starts_with($query->sql, $fault->prefix) && --$fault->remaining === 0) {
                $fault->prefix = null;
                throw new RuntimeException('test interruption');
            }
        });
        $failEach = function (array $writes, callable $operation, int $proofCount) use ($fault, $p, $ctx, $evidence): void {
            $expected = $evidence->capture($p, false);
            foreach ($writes + ['insert into `pop_execution_records`' => 1, 'insert into `security_audit_events`' => 1] as $sql => $occurrences) {
                for ($n = 1; $n <= $occurrences; $n++) {
                    $fault->prefix = $sql;
                    $fault->remaining = $n;
                    try {
                        $operation();
                        self::fail('Fault missed '.$sql.' write '.$n);
                    } catch (RuntimeException $e) {
                        self::assertSame('test interruption', $e->getMessage());
                    }
                    self::assertSame($expected, $evidence->capture($p, false));
                    self::assertSame($proofCount, DB::table('pop_execution_records')->where('operation_id', $ctx['operation_id'])->count());
                    self::assertSame($proofCount, DB::table('security_audit_events')->where('correlation_id', $ctx['operation_id'])->count());
                }
            }
        };
        $failEach(['update `ClassSession`' => 1, 'insert into `InvoiceItem`' => 1, 'update `Invoice`' => 1,
            'insert into `Payment`' => 2, 'update `payment_reports`' => 2, 'insert into `payment_reports`' => 1,
            'update `StudentClass`' => 1], fn () => $service->execute($plan, $ctx), 0);
        $result = $service->execute($plan, $ctx);
        $failEach(['update `payment_reports`' => 2, 'delete from `Payment`' => 1,
            'delete from `payment_reports`' => 1, 'delete from `InvoiceItem`' => 1, 'update `Invoice`' => 1,
            'update `StudentClass`' => 1, 'update `ClassSession`' => 4], fn () => $service->rollback($result['snapshot'], $ctx), 1);
        self::assertTrue($service->verify($plan, $result)['ok']);
        self::assertTrue($service->rollback($result['snapshot'], $ctx)['ok']);
        self::assertSame($before, $evidence->capture($p, false));
    }

    public function test_new_notes_need_fresh_approval_and_repair_evidence_cannot_be_substituted(): void
    {
        ['service' => $service, 'p' => $p, 'context' => $ctx, 'evidence' => $evidence, 'plan' => $plan] = $this->settledExample();
        DB::beginTransaction();
        try {
            DB::table('Invoice')->where('id', $p['invoice_id'])->update(['Note' => 'still eligible but changed']);
            $newPreview = $service->preview($p);
            self::assertNotSame($plan['digest'], $newPreview['state_hash']);
            self::assertFalse($service->plan($p)['ok']);
            $this->rejected(fn () => $service->execute($plan, $ctx));
            $fresh = $service->plan(array_replace($p, ['expected_state_hash' => $newPreview['state_hash']]));
            self::assertTrue($fresh['ok']);
            $this->rejected(fn () => $service->execute($fresh, $ctx));
        } finally {
            DB::rollBack();
        }

        $result = $service->execute($plan, $ctx);
        $records = DB::table('pop_execution_records')->where('operation_id', $ctx['operation_id']);
        $proof = json_decode($records->value('snapshot'), true, 512, JSON_THROW_ON_ERROR);
        $proof['lessons'] = [];
        $after = $evidence->capture($p, false);
        self::assertFalse($service->verify(array_replace($plan, ['ok' => 1]), $result)['ok']);
        self::assertFalse($service->verify($plan, array_replace($result, ['ok' => 1]))['ok']);
        self::assertFalse($service->verify($plan, array_replace($result, ['snapshot' => 'invalid']))['ok']);
        foreach (['phase' => 'execute', 'attempt_key' => 'other', 'idempotency_key' => 'other',
            'execution_id' => (string) \Illuminate\Support\Str::uuid(), 'result' => 'failed',
            'operation_id' => $this->requestFor($p)['operation_id'], 'snapshot' => json_encode($proof, JSON_THROW_ON_ERROR)] as $field => $value) {
            DB::beginTransaction();
            try {
                $records->update([$field => $value]);
                self::assertFalse($service->verify($plan, $result)['ok']);
                $this->rejected(fn () => $service->rollback($result['snapshot'], $ctx));
                self::assertSame($after, $evidence->capture($p, false));
            } finally {
                DB::rollBack();
            }
        }
    }

    public function test_an_unexpected_write_inside_the_repair_is_not_blessed_as_its_proof(): void
    {
        ['service' => $service, 'p' => $p, 'context' => $ctx, 'evidence' => $evidence, 'plan' => $plan, 'sessions' => $sessions] = $this->settledExample();
        $before = $evidence->capture($p, false);
        $interference = (object) ['change' => null];
        DB::listen(static function ($query) use ($interference): void {
            if (!$interference->change || !str_starts_with($query->sql, 'update `StudentClass`')) {
                return;
            }
            $edit = $interference->change;
            $interference->change = null;
            $edit();
        });
        $held = $sessions->firstWhere('Status', 'attended')->id;
        foreach ([
            fn () => DB::table('StudentClass')->where('ID', $p['course_id'])->update(['Paid' => 0]),
            fn () => DB::table('ClassSession')->where('id', $held)->update(['Note' => 'unrelated']),
            fn () => DB::table('LearningRecord')->where('ClassSessionID', $held)->update(['Content' => 'unrelated']),
            fn () => DB::table('Invoice')->where('id', $p['invoice_id'])->update(['DueDate' => '2026-11-01']),
            fn () => DB::table('InvoiceItem')->where('InvoiceID', $p['invoice_id'])->update(['Amount' => 4000]),
            fn () => DB::table('InvoiceItem')->where('InvoiceID', $p['invoice_id'])->update(['PeriodEnd' => '2026-08-31']),
            fn () => DB::table('InvoiceItem')->where('InvoiceID', $p['invoice_id'])->update(['StudentClassID' => null]),
            fn () => DB::table('InvoiceItem')->where('InvoiceID', $p['invoice_id'])->update(['PeriodStart' => '2026-07-01']),
            fn () => DB::table('Invoice')->where('id', $p['invoice_id'])->update(['billing_snapshot' => '{"billing_period":"2026-08"}']),
            fn () => DB::table('Payment')->where('id', $p['payment_id'])->update(['Note' => 'unrelated']),
            fn () => DB::table('Payment')->where('InvoiceID', $p['invoice_id'])->where('Method', 'void')->update(['Amount' => -5000]),
            fn () => DB::table('payment_reports')->where('id', $p['report_id'])->update(['note' => 'unrelated']),
            fn () => DB::table('payment_reports')->where('InvoiceID', $p['invoice_id'])->where('status', 'confirmed')->update(['payment_id' => null]),
        ] as $change) {
            $interference->change = $change;
            $this->rejected(fn () => $service->execute($plan, $ctx));
            self::assertNull($interference->change);
            self::assertSame($before, $evidence->capture($p, false));
            self::assertSame(0, DB::table('pop_execution_records')->where('operation_id', $ctx['operation_id'])->count());
        }
    }
}
