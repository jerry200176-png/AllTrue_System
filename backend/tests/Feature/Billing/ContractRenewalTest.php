<?php

namespace Tests\Feature\Billing;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Billing\ContractRenewal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Direct tests of the renewal module interface (ARCH2-C3 slice 1). */
class ContractRenewalTest extends TestCase
{
    use RefreshDatabase;

    private function course(array $over = []): StudentClass
    {
        $student = Student::create([
            'name' => '續報模組', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);

        return StudentClass::create(array_merge([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2032-03-01', 'TotalHours' => 20, 'Charge' => 4000, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(),
            'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 8,
            'ClassType' => 'one_on_one', 'UsedSessions' => 0, 'week' => 2, 'time' => '20:00:00',
        ], $over));
    }

    public function test_purchase_batch_preview_prices_sessions_and_lists_schedule(): void
    {
        $r = app(ContractRenewal::class)->previewPurchaseBatch(
            $this->course(), ['sessions' => 6, 'start_date' => '2032-04-06'], 1, 'director'
        );

        $this->assertSame([], $r['blockers']);
        $this->assertSame(3000, $r['proposed_course']['charge']);
        $this->assertSame(6, $r['schedule']['created_sessions']);
        $this->assertSame('2032-04-06', $r['schedule']['first_session_date']);
        $this->assertSame('unpaid', $r['billing']['payment_status_after_confirm']);
        $this->assertSame(3000, $r['billing']['amount_due']);
    }

    public function test_purchase_batch_preview_blocks_missing_input_and_monthly_course(): void
    {
        $codes = fn (array $r) => array_column($r['blockers'], 'code');
        $svc = app(ContractRenewal::class);

        $this->assertSame(['sessions_required', 'start_date_required'], $codes($svc->previewPurchaseBatch($this->course(), [], 1, 'director')));
        $this->assertContains(
            'monthly_course_purchase_batch',
            $codes($svc->previewPurchaseBatch($this->course(['ScheduleMode' => 'date']), ['sessions' => 2, 'start_date' => '2032-04-06'], 1, 'director'))
        );
    }

    public function test_duplicate_finders_and_redaction(): void
    {
        $svc = app(ContractRenewal::class);
        $source = $this->course();
        $twin = StudentClass::create(array_merge($source->getAttributes(), ['ID' => null, 'StartDate' => '2032-05-04', 'SessionCount' => 6]));
        unset($twin);

        $this->assertNull($svc->findDuplicatePurchaseBatch($source, '2032-05-04', 7));
        $this->assertNotNull($svc->findDuplicatePurchaseBatch($source, '2032-05-04', 6));

        $p = ['billing' => ['discount' => ['x' => 1], 'k' => 2], 'payload' => ['discount' => 1]];
        $this->assertSame(['billing' => ['k' => 2], 'payload' => []], $svc->redactRenewalDiscount($p, false));
        $this->assertSame($p, $svc->redactRenewalDiscount($p, true));
    }

    public function test_preview_hash_is_stable_and_changes_with_payload(): void
    {
        $svc = app(ContractRenewal::class);
        $c = $this->course();
        $data = ['mode' => 'purchase_batch', 'sessions' => 4, 'start_date' => '2032-04-06'];

        $a = $svc->preview($c, $data, 1, 'director');
        $b = $svc->preview($c, $data, 1, 'director');
        $other = $svc->preview($c, ['sessions' => 5] + $data, 1, 'director');

        $this->assertSame($a['state_hash'], $b['state_hash']);
        $this->assertNotSame($a['state_hash'], $other['state_hash']);
        $this->assertSame('ok', $a['severity']);
        $this->assertSame($c->ID, $a['source_course']['id']);
        $this->assertSame('mode_required', $svc->preview($c, [], 1, 'director')['blockers'][0]['code']);
    }

    public function test_renew_monthly_preview_blocks_bad_dates_and_wrong_mode(): void
    {
        $svc = app(ContractRenewal::class);
        $monthly = $this->course(['ScheduleMode' => 'date', 'StartDate' => '2032-01-01', 'EndDate' => '2032-02-29']);

        $codes = fn (array $p) => array_column($p['blockers'], 'code');
        $this->assertContains('end_date_required', $codes($svc->preview($monthly, ['mode' => 'renew_monthly'], 1, 'director')));
        $this->assertContains('end_date_not_extended', $codes($svc->preview($monthly, ['mode' => 'renew_monthly', 'end_date' => '2032-02-01'], 1, 'director')));
        $this->assertContains('non_monthly_course', $codes($svc->preview($this->course(), ['mode' => 'renew_monthly', 'end_date' => '2032-09-30'], 1, 'director')));

        $ok = $svc->preview($monthly, ['mode' => 'renew_monthly', 'end_date' => '2032-03-31'], 1, 'director');
        $this->assertSame('date', $ok['proposed_course']['schedule_mode']);
        $this->assertSame('2032-03-31', $ok['schedule']['last_session_date']);
        $this->assertSame('unpaid', $ok['billing']['payment_status_after_confirm']);
    }

    public function test_cancel_future_sessions_tags_only_future_scheduled_rows(): void
    {
        $c = $this->course();
        $mk = fn (string $date, string $status) => ClassSession::create([
            'StudentClassID' => $c->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status,
        ]);
        $past = $mk('2000-01-03', 'scheduled');
        $future = $mk('2099-01-05', 'scheduled');
        $attended = $mk('2099-01-12', 'attended');

        $n = app(ContractRenewal::class)->cancelFutureScheduledSessions($c, 'settled');

        $this->assertSame(1, $n);
        $this->assertSame('scheduled', $past->fresh()->Status);
        $this->assertSame('attended', $attended->fresh()->Status);
        $this->assertSame('cancelled', $future->fresh()->Status);
        $this->assertStringContainsString('[結案取消]', (string) $future->fresh()->Note);
    }

    public function test_create_course_record_persists_and_reconciliation_flags_unpaid(): void
    {
        $svc = app(ContractRenewal::class);
        $c = $this->course(['Charge' => 4000, 'Paid' => 0]);
        $copy = $svc->createCourseRecord(['StudentID' => $c->StudentID, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2032-05-01', 'TotalHours' => 2, 'Charge' => 100, 'Paid' => 0, 'Rate' => 50, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
            'SessionCount' => 2, 'SessionDuration' => 60, 'RemainingSessions' => 2, 'ClassType' => 'one_on_one', 'UsedSessions' => 0]);

        $this->assertTrue($copy->exists);
        $this->assertSame(100, (int) StudentClass::query()->where('ID', $copy->ID)->value('Charge'));
        $this->assertTrue($svc->courseNeedsPaymentReconciliation($c));
    }

    private function monthlyCourse(): StudentClass
    {
        return $this->course([
            'ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0, 'settlement_day' => 15, 'monthly_sessions' => 8,
            'StartDate' => '2032-04-01', 'EndDate' => '2032-04-30', 'Charge' => 0, 'Rate' => 500, 'SessionDuration' => 120,
        ]);
    }

    public function test_renew_monthly_creates_next_period_unpaid_invoice_and_settles_source(): void
    {
        $source = $this->monthlyCourse();

        $r = app(ContractRenewal::class)->renewMonthly($source, '2032-05-31', null, 1, 'director');

        $this->assertSame(201, $r['status']);
        $this->assertSame('renew_monthly', $r['body']['mode']);
        $this->assertTrue($r['body']['source_closed']);
        $this->assertSame('2032-05-01', $r['body']['new_course']['start_date']);
        $this->assertSame('estimate', $r['body']['invoice']['status']);
        $source->refresh();
        $this->assertSame(1, (int) $source->Stop);
        $this->assertStringStartsWith('settled', (string) $source->closed_reason);
        $this->assertSame($r['body']['new_course']['id'], (int) Invoice::query()->whereKey($r['body']['invoice']['id'])->value('StudentClassID'));
    }

    public function test_renew_monthly_rejects_a_duplicate_period_without_writing(): void
    {
        $source = $this->monthlyCourse();
        $svc = app(ContractRenewal::class);
        $this->assertSame(201, $svc->renewMonthly($source, '2032-05-31', null, 1, 'director')['status']);
        $before = StudentClass::query()->count();

        $again = $svc->renewMonthly($source->fresh(), '2032-05-31', null, 1, 'director');

        $this->assertGreaterThanOrEqual(409, $again['status']);
        $this->assertSame($before, StudentClass::query()->count());
    }

    public function test_purchase_batch_creates_separate_unpaid_course_with_sessions(): void
    {
        $source = $this->course(['Paid' => 1, 'RemainingSessions' => 1, 'UsedSessions' => 7]);

        $r = app(ContractRenewal::class)->purchaseBatch($source, 6, '2032-04-06', 'new_purchase', 'one_on_one', null, 1, 'director');

        $this->assertSame(201, $r['status']);
        $this->assertSame('new_purchase', $r['body']['mode']);
        $this->assertSame(6, $r['body']['new_course']['created_sessions']);
        $new = StudentClass::query()->where('ID', $r['body']['new_course']['id'])->first();
        $this->assertSame(0, (int) $new->Paid);
        $this->assertSame(3000, (int) $new->Charge);
        $this->assertSame(1, (int) $source->fresh()->Paid);
    }

    public function test_purchase_batch_rejects_duplicate_batch_without_writing(): void
    {
        $source = $this->course();
        $svc = app(ContractRenewal::class);
        $this->assertSame(201, $svc->purchaseBatch($source, 4, '2032-04-06', 'new_purchase', 'one_on_one', null, 1, 'director')['status']);
        $before = StudentClass::query()->count();

        $again = $svc->purchaseBatch($source->fresh(), 4, '2032-04-06', 'new_purchase', 'one_on_one', null, 1, 'director');

        $this->assertSame(409, $again['status']);
        $this->assertSame($before, StudentClass::query()->count());
    }

    public function test_convert_trial_creates_regular_course_and_closes_trial(): void
    {
        $trial = $this->course(['ClassType' => 'trial', 'SessionCount' => 1, 'RemainingSessions' => 1, 'Charge' => 0, 'Rate' => 500]);

        $r = app(ContractRenewal::class)->convertTrial($trial, 4, '2032-04-06', 'one_on_one', 1, 'director', fn () => [], fn () => null);

        $this->assertSame(201, $r['status']);
        $trial->refresh();
        $this->assertSame(1, (int) $trial->Stop);
        $this->assertSame('converted_trial', $trial->closed_reason);
        $this->assertSame($r['body']['new_course']['id'], (int) $trial->trial_converted_to_id);
        $this->assertSame(4, $r['body']['new_course']['created_sessions']);
    }

    public function test_convert_trial_conflict_throws_and_rolls_back_trial_mutation(): void
    {
        $trial = $this->course(['ClassType' => 'trial', 'SessionCount' => 1, 'RemainingSessions' => 1]);
        $before = StudentClass::query()->count();

        try {
            app(ContractRenewal::class)->convertTrial($trial, 4, '2032-04-06', 'one_on_one', 1, 'director', fn () => [['message' => 'clash']], fn () => null);
            $this->fail('expected HttpResponseException');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
        }

        $this->assertSame(0, (int) $trial->fresh()->Stop);
        $this->assertSame($before, StudentClass::query()->count());
    }

    public function test_convert_trial_rejects_monthly_trial_and_rolls_back(): void
    {
        $trial = $this->course(['ClassType' => 'trial', 'ScheduleMode' => 'date', 'EndDate' => '2032-04-30']);

        try {
            app(ContractRenewal::class)->convertTrial($trial, 4, '2032-04-06', 'one_on_one', 1, 'director', fn () => [], fn () => null);
            $this->fail('expected HttpResponseException');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }

        $this->assertSame(0, (int) $trial->fresh()->Stop);
    }

    public function test_convert_trial_rechecks_access_on_the_locked_course_and_rolls_back(): void
    {
        $trial = $this->course(['ClassType' => 'trial', 'SessionCount' => 1, 'RemainingSessions' => 1]);
        $before = StudentClass::query()->count();

        try {
            app(ContractRenewal::class)->convertTrial($trial, 4, '2032-04-06', 'one_on_one', 1, 'director', fn () => [], fn () => response()->json(['message' => 'no'], 403));
            $this->fail('expected HttpResponseException');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(403, $e->getResponse()->getStatusCode());
        }

        $this->assertSame(0, (int) $trial->fresh()->Stop);
        $this->assertSame($before, StudentClass::query()->count());
    }

    public function test_confirmation_rolls_back_an_edited_batch_if_the_written_amount_disagrees_with_the_preview(): void
    {
        $source = $this->course();
        $teacher = \App\Models\User::create(['Name' => '課程教師', 'LoginName' => uniqid('teacher').'@example.test',
            'PSW' => 'test', 'type' => 'T', 'phone' => '0900000000', 'MustChangePassword' => false]);
        \App\Models\UserCampus::create(['CampusID' => 1, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        $payload = ['sessions' => 2, 'teacher_id' => $teacher->id, 'start_date' => '2032-04-06',
            'day_time_slots' => [['day' => 2, 'start_time' => '16:00', 'duration_minutes' => 60]]];
        $svc = app(ContractRenewal::class);
        $preview = $svc->preview($source, $payload + ['mode' => 'purchase_batch'], 1, 'director');
        $confirmation = ['preview_id' => $preview['preview_id'], 'state_hash' => $preview['state_hash'],
            'mode' => 'purchase_batch', 'payload' => $payload];
        $before = StudentClass::count();
        try {
            $svc->confirm($source, $confirmation, 1, 'director', true, function () use ($svc, $source, $teacher, $payload) {
                $result = $svc->purchaseBatch($source, 2, '2032-04-06', 'new_purchase', 'one_on_one', null, 1,
                    'director', null, $payload['day_time_slots'], (int) $teacher->id, [1]);
                $this->assertSame(201, $result['status']);
                $result['body']['new_course']['charge'] += 1;
                return response()->json($result['body'], 201);
            }, [1]);
            $this->fail('a mismatched receipt must roll back the outer transaction');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
        }
        $this->assertSame($before, StudentClass::count());
    }

    public function test_confirm_rejects_stale_hash_blocked_preview_and_passes_receipt_through(): void
    {
        $svc = app(ContractRenewal::class);
        $c = $this->course();
        $payload = ['sessions' => 4, 'start_date' => '2032-04-06'];
        $p = $svc->preview($c, $payload + ['mode' => 'purchase_batch'], 1, 'director');
        $data = ['preview_id' => $p['preview_id'], 'state_hash' => $p['state_hash'], 'mode' => 'purchase_batch', 'payload' => $payload];
        $never = function () { $this->fail('execute must not run'); };

        foreach ([[], [2]] as $campuses) {
            try {
                $svc->confirm($c, $data, 1, 'director', true, $never, $campuses);
                $this->fail('a missing or foreign billing scope must not authorize a renewal');
            } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
                $this->assertSame(403, $e->getResponse()->getStatusCode());
            }
        }

        $stale = $svc->confirm($c, ['state_hash' => 'x'] + $data, 1, 'director', true, $never, [1]);
        $this->assertSame(409, $stale->getStatusCode());

        $bad = ['sessions' => 0, 'start_date' => '2032-04-06'];
        $pb = $svc->preview($c, $bad + ['mode' => 'purchase_batch'], 1, 'director');
        $blocked = $svc->confirm($c, ['preview_id' => $pb['preview_id'], 'state_hash' => $pb['state_hash'], 'mode' => 'purchase_batch', 'payload' => $bad], 1, 'director', true, $never, [1]);
        $this->assertSame(422, $blocked->getStatusCode());

        $ok = $svc->confirm($c, $data, 1, 'director', true, fn ($mode, $pl, $pv, $locked) => response()->json(['new_course' => ['id' => 9]], 201), [1]);
        $this->assertSame(201, $ok->getStatusCode());
        $this->assertSame('purchase_batch', $ok->getData(true)['mode']);
        $this->assertSame(['view_new_course', 'record_payment'], $ok->getData(true)['next_actions']);

        $fail = $svc->confirm($c, $data, 1, 'director', true, fn () => response()->json(['message' => 'boom'], 409), [1]);
        $this->assertSame('boom', $fail->getData(true)['message']);
    }
}
