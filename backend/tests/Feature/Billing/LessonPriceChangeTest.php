<?php

namespace Tests\Feature\Billing;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Services\SessionDeductionService;
use App\Services\StudentClassPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\HourlyCourseFixture;
use Tests\TestCase;

class LessonPriceChangeTest extends TestCase
{
    use HourlyCourseFixture, RefreshDatabase;

    private StudentClass $course;
    private string $url;
    private array $lessons = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Taipei')->setDate(2026, 8, 11)->startOfDay());
        [$auth, $this->course] = $this->makeDirectorAndCourse([
            'ClassType' => 'one_on_two', 'SubjectID' => DB::table('Subject')->insertGetId(['Subject_Name' => '數學', 'School_id' => 1, 'Grade_no' => 1, 'CampusID' => 1]), 'Rate' => 2200, 'Charge' => 17600, 'EndDate' => '2026-09-19',
        ]);
        // Renewals also remember their agreed per-lesson fee on creation.
        $this->course->forceFill(['agreed_renewal_price' => 2200])->save();
        $this->withToken($auth);
        $this->url = "/api/v1/student-classes/{$this->course->ID}/contract-amendment/price";
        foreach (range(1, 8) as $n) {
            $row = ClassSession::create([
                'StudentClassID' => $this->course->ID, 'SessionDate' => \Carbon\Carbon::parse('2026-08-01')->addWeeks($n - 1)->toDateString(),
                'StartTime' => '14:00', 'EndTime' => '16:00', 'Status' => $n <= 2 ? 'attended' : 'scheduled',
            ]);
            $this->lessons[$n] = $row;
            if ($n <= 2) {
                $this->assertTrue(SessionDeductionService::deductForSession($this->course->ID, $row->id));
            }
        }
        SessionDeductionService::recomputeCounters($this->course->ID);
        $this->course->refresh();
        $this->assertSame(2, (int) $this->course->UsedSessions);
        $this->assertSame(6, (int) $this->course->RemainingSessions);
    }

    private function requestData(): array
    {
        $offer = $this->getJson($this->url)->assertOk()->assertJsonPath('rate', 2200)
            ->assertJsonPath('lessons.1.date', '2026-08-08')->assertJsonCount(8, 'lessons')->json();

        return [
            'version' => $offer['version'], 'class_session_id' => $this->lessons[2]->id,
            'first_type' => 'one_on_one', 'next_type' => 'one_on_two', 'next_rate' => 1500, 'expected_charge' => 12700,
        ];
    }

    private function beforeFirstLesson(): void
    {
        $this->travelTo(now('Asia/Taipei')->setDate(2026, 7, 1));
        DB::table('session_deduction_ledger')->where('student_class_id', $this->course->ID)->delete();
        DB::table('ClassSession')->where('StudentClassID', $this->course->ID)->update(['Status' => 'scheduled']);
        $this->course->forceFill(['week' => 6, 'time' => '14:00:00', 'UsedSessions' => 0, 'RemainingSessions' => 8])->save();
    }

    private function leaveAndGetMakeup(ClassSession $lesson): ClassSession
    {
        $this->postJson('/api/v1/schedules/leave-by-session', ['class_session_id' => $lesson->id])->assertOk();
        $tail = ClassSession::where('StudentClassID', $this->course->ID)->latest('id')->firstOrFail();
        $this->assertGreaterThan($this->lessons[8]->id, $tail->id);
        return $tail;
    }

    public function test_makeup_after_leave_keeps_its_price_through_month_end_and_early_close(): void
    {
        $id = $this->course->ID;
        $this->postJson($this->url, $this->requestData())->assertOk();
        $tail = $this->leaveAndGetMakeup($this->lessons[3]);
        $tail->update(['SessionDate' => '2026-08-10', 'Status' => 'attended']);
        $this->assertTrue(SessionDeductionService::deductForSession($id, $tail->id));
        SessionDeductionService::recomputeCounters($id);
        $this->assertSame(1500, app(\App\Services\MonthlyBillingService::class)->monthTuition($this->course->refresh(), collect([$tail]))['amount']);
        $this->course->update(['Stop' => 1, 'closed_reason' => 'completed']);
        $this->assertSame(5200, app(\App\Services\BillingPayableResolver::class)->endedCountOwed($id));
        $payload = ['StudentID' => $this->course->StudentID, 'StudentClassID' => $id, 'IssueDate' => '2026-08-11'];
        $this->postJson('/api/v1/invoices', $payload + ['TotalAmount' => 12700])->assertUnprocessable();
        $this->postJson('/api/v1/invoices', $payload + ['TotalAmount' => 5200])->assertSuccessful();
    }

    public function test_makeup_of_first_lesson_keeps_original_rate_after_two_leaves_and_undo(): void
    {
        $first = $this->lessons[1];
        $this->beforeFirstLesson();
        $this->postJson($this->url, $this->requestData())->assertOk();
        $tail = $this->leaveAndGetMakeup($first);
        $price = app(StudentClassPricingService::class);
        $later = $this->leaveAndGetMakeup($tail);
        $this->assertSame(2200, $price->forLesson($this->course, $later)['rate']);
        $this->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $tail->id])->assertOk();
        $this->assertSame(2200, $price->forLesson($this->course, $tail->refresh())['rate']);
        $this->assertNull($price->forLesson($this->course, $later)['rate']);
        // The intermediate lesson now has attendance history. Its ordinary deletion guard still applies.
        $this->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $first->id])->assertUnprocessable()
            ->assertJsonPath('message', '順延尾堂已經過期或已有使用紀錄，無法自動撤銷請假');
        $this->assertSame(2200, $price->forLesson($this->course, $tail)['rate']);
    }

    public function test_makeup_needs_a_real_origin_and_cannot_bill_one_purchased_lesson_twice(): void
    {
        $this->postJson($this->url, $this->requestData())->assertOk();
        $original = $this->lessons[3];
        $tail = $this->leaveAndGetMakeup($original);
        $price = app(StudentClassPricingService::class);
        $this->assertSame(1500, $price->forLesson($this->course, $tail)['rate']);
        $used = [];
        $agreement = $this->course->pricingAmendments()->sole();
        $this->assertSame(1500, $agreement->lessonRate($original->id, $used));
        $this->assertNull($agreement->lessonRate($tail->id, $used));
        $this->assertSame(1, DB::table('schedule_audit_logs')->where('action_type', 'create')->where('session_id', $tail->id)->delete());
        $this->assertNotEmpty($tail->Note);
        $this->assertNull($price->forLesson($this->course, $tail)['rate']);
    }

    public function test_undo_cannot_delete_a_makeup_already_priced_in_the_agreement(): void
    {
        $this->beforeFirstLesson();
        $original = $this->lessons[3];
        $id = $this->course->ID;
        $tail = $this->leaveAndGetMakeup($original);
        $this->postJson($this->url, $this->requestData())->assertOk();
        $this->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $original->id])
            ->assertUnprocessable()->assertJsonPath('code', 'undo_leave_blocked')
            ->assertJsonPath('message', '補課已列入分段計價，無法直接撤銷這筆請假。請保留原紀錄，交由總部核對。');
        $this->assertSame('leave', $original->refresh()->Status);
        $this->assertSame('scheduled', $tail->refresh()->Status);
        $this->assertSame(12700, (int) $this->course->refresh()->Charge);
        $this->assertSame(0, (int) $this->course->UsedSessions);
        $this->travelTo(now('Asia/Taipei')->setDate(2026, 8, 11));
        $tail->update(['SessionDate' => '2026-08-10', 'Status' => 'attended']);
        $this->assertTrue(SessionDeductionService::deductForSession($id, $tail->id));
        SessionDeductionService::recomputeCounters($id);
        $this->assertSame(1500, app(\App\Services\MonthlyBillingService::class)->monthTuition($this->course->refresh(), collect([$tail]))['amount']);
        $this->course->update(['Stop' => 1, 'closed_reason' => 'completed']);
        $this->assertSame(1500, app(\App\Services\BillingPayableResolver::class)->endedCountOwed($id));
        $this->postJson('/api/v1/invoices', ['StudentID' => $this->course->StudentID, 'StudentClassID' => $id,
            'TotalAmount' => 1500, 'IssueDate' => '2026-08-11'])->assertSuccessful();
    }

    public function test_makeup_removed_on_undo_gives_the_original_lesson_its_price_back(): void
    {
        $this->beforeFirstLesson();
        $this->postJson($this->url, $this->requestData())->assertOk();
        $first = $this->lessons[1];
        $tail = $this->leaveAndGetMakeup($first);
        $price = app(StudentClassPricingService::class);
        $this->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $first->id])->assertOk();
        $this->assertSame(2200, $price->forLesson($this->course, $first->refresh())['rate']);
        $this->assertNull($price->forLesson($this->course, $tail)['rate']);
    }

    public function test_monthly_prices_follow_the_purchased_lessons_after_moving_across_the_price_change(): void
    {
        $this->postJson($this->url, $this->requestData())->assertOk();
        $this->lessons[2]->update(['SessionDate' => '2026-07-31']);
        $this->lessons[1]->update(['SessionDate' => '2026-09-25']);
        $this->lessons[3]->update(['SessionDate' => '2026-07-30']);
        $billing = app(\App\Services\MonthlyBillingService::class);
        $course = $this->course->refresh();
        $this->assertSame(1500, $billing->monthTuition($course, collect([$this->lessons[2]]))['amount']);
        $this->assertSame(2200, $billing->monthTuition($course, collect([$this->lessons[1]]))['amount']);
        $this->assertSame(3700, $billing->reviewSessions($course, collect($this->lessons))['estimated_charge']);
        $this->assertSame(1500, $billing->remainingScheduledCharge($course, '2026-07-01', '2026-07-31'));
        $this->assertSame(1500, $billing->summarizePeriod($course, '2026-07')['charge']);
        $unknown = new ClassSession(['StudentClassID' => $course->ID, 'Status' => 'attended', 'SessionDate' => '2026-08-09']);
        $this->assertNull($billing->monthTuition($course, collect([$unknown]))['amount']);
    }

    public function test_unknown_lessons_never_turn_into_partial_or_full_period_charges(): void
    {
        $this->postJson($this->url, $this->requestData())->assertOk();
        $billing = app(\App\Services\MonthlyBillingService::class);
        foreach (['2026-08-18', '2026-09-18'] as $day) {
            $lesson = ClassSession::create(['StudentClassID' => $this->course->ID, 'SessionDate' => $day,
                'StartTime' => '14:00', 'EndTime' => '16:00', 'Status' => 'attended']);
            $period = $billing->summarizePeriod($this->course->refresh(), substr($day, 0, 7));
            $this->assertNull($period['charge']);
            $this->assertSame('review_required', $period['source']);
            $this->assertNull($billing->reviewSessions($this->course, collect([$lesson]))['estimated_charge']);
        }
    }

    public function test_an_unused_course_refuses_a_new_opening_date_and_keeps_agreed_ids_on_a_time_edit(): void
    {
        $this->beforeFirstLesson();
        $this->postJson($this->url, $this->requestData())->assertOk();
        $this->putJson("/api/v1/student-classes/{$this->course->ID}", [
            'first_class_date' => '2026-08-08', 'end_date' => '2026-09-26',
        ])->assertUnprocessable()->assertJsonPath('message', '已分段計價，不能直接更改開課日、班型、單價、堂數或計費方式。');
        $this->assertSame('2026-08-01', substr($this->course->refresh()->StartDate, 0, 10));
        $this->assertSame('2026-09-19', substr($this->course->EndDate, 0, 10));
        $this->assertSame('2026-08-01', (string) $this->lessons[1]->refresh()->SessionDate);
        $this->assertSame('2026-09-19', (string) $this->lessons[8]->refresh()->SessionDate);
        $this->assertSame(array_column($this->lessons, 'id'), ClassSession::where('StudentClassID', $this->course->ID)->orderBy('id')->pluck('id')->all());
        $this->putJson("/api/v1/student-classes/{$this->course->ID}", [
            'first_class_date' => '2026-08-01', 'days_of_week' => [6], 'start_time' => '17:00', 'day_time_slots' => [['day' => 6, 'start_time' => '17:00']],
        ])->assertOk()->assertJsonPath('session_sync.rebuilt', false);
        $this->assertSame(array_column($this->lessons, 'id'), ClassSession::where('StudentClassID', $this->course->ID)->orderBy('id')->pluck('id')->all());
        $this->assertSame('17:00:00', $this->lessons[2]->refresh()->StartTime);
        $this->travelTo(now('Asia/Taipei')->setDate(2026, 8, 20));
        $this->lessons[2]->update(['Status' => 'attended']);
        $this->assertTrue(SessionDeductionService::deductForSession($this->course->ID, $this->lessons[2]->id));
        SessionDeductionService::recomputeCounters($this->course->ID);
        $this->course->refresh()->update(['Stop' => 1, 'closed_reason' => 'completed']);
        $this->assertSame(1500, app(\App\Services\BillingPayableResolver::class)->endedCountOwed($this->course->ID));
        $this->assertSame(12700, (int) $this->course->refresh()->Charge);
    }

    public function test_one_contract_changes_price_from_the_selected_taught_lesson_without_touching_attendance(): void
    {
        $before = $this->course->getAttributes();
        $sessions = DB::table('ClassSession')->orderBy('id')->get()->all();
        $debits = DB::table('session_deduction_ledger')->orderBy('id')->get()->all();
        $request = $this->requestData();
        $this->assertDatabaseCount('student_class_pricing_amendments', 0);
        $this->postJson($this->url, $request)->assertOk()->assertJsonPath('charge', 12700);
        $course = $this->course->refresh();
        $this->assertSame(12700, (int) $course->Charge);
        $this->assertSame(2, (int) $course->UsedSessions);
        $this->assertSame(6, (int) $course->RemainingSessions);
        $this->assertEquals(array_diff_key($before, ['Charge' => 1, 'MDate' => 1]), array_diff_key($course->getAttributes(), ['Charge' => 1, 'MDate' => 1]));
        $this->assertEquals($sessions, DB::table('ClassSession')->orderBy('id')->get()->all());
        $this->assertEquals($debits, DB::table('session_deduction_ledger')->orderBy('id')->get()->all());
        $this->assertDatabaseCount('Invoice', 0);
        $this->assertDatabaseCount('Payment', 0);
        $this->assertDatabaseCount('student_class_pricing_amendments', 1);
        $this->getJson($this->url)->assertOk()->assertJsonPath('available', false)
            ->assertJsonPath('price_segments.1.amount', 10500);
        $pricing = app(StudentClassPricingService::class);
        $this->assertSame(2200, $pricing->forDate($course, '2026-08-01')['rate']);
        $this->assertSame(1500, $pricing->forDate($course, '2026-08-08')['rate']);
        $this->assertSame(1500, $pricing->forDate($course, '2026-09-19')['rate']);
    }

    public function test_the_same_two_lines_back_the_unbilled_and_issued_slip_and_reject_the_old_picture(): void
    {
        $url = "/api/v1/alerts/tuition-slip/{$this->course->ID}";
        $old = $this->getJson($url)->assertOk()->assertJsonPath('unit_price', 2200)->json('send_snapshot');
        $this->postJson($this->url, $this->requestData())->assertOk();
        $lines = [
            ['class_type' => 'one_on_one', 'sessions' => 1, 'unit_price' => 2200, 'amount' => 2200],
            ['class_type' => 'one_on_two', 'sessions' => 7, 'unit_price' => 1500, 'amount' => 10500],
        ];
        $slip = $this->getJson($url)->assertOk()->assertJsonPath('charge', 12700)->assertJsonPath('charge_semantics', 'contract_fee')
            ->assertJsonPath('unit_price', null)->assertJsonPath('price_segments', $lines)->assertJsonPath('charged_sessions', 8);
        $this->assertNotSame($old, $slip->json('send_snapshot'));
        $this->assertSame(['．數學・一對一 1 堂 × 2,200 元 ＝ 2,200 元', '．數學・一對二 7 堂 × 1,500 元 ＝ 10,500 元'],
            \App\Http\Controllers\BillingController::slipTuitionLines($slip->json(), [['description' => '學費', 'amount' => 12700]]));
        \Illuminate\Support\Facades\Http::fake();
        $this->postJson($url.'/send-to-parents', ['snapshot' => $old])->assertConflict()->assertJsonPath('code', 'slip_changed');
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $bill = DB::transaction(fn () => app(\App\Services\Billing\InvoiceIssuer::class)->issue([
            'StudentID' => $this->course->StudentID, 'StudentClassID' => $this->course->ID,
            'IssueDate' => '2026-08-11', 'TotalAmount' => 12700,
        ], [['Description' => '數學學費', 'Amount' => 12700]]));
        $this->getJson("/api/v1/invoices/{$bill->id}/slip-data")->assertOk()
            ->assertJsonPath('total_amount', 12700)->assertJsonPath('items.0.unit_price', null)->assertJsonPath('price_segments', $lines);
        $this->assertDatabaseCount('Invoice', 1);
        $this->assertDatabaseCount('InvoiceItem', 1);
    }

    public function test_a_normal_form_round_trip_preserves_the_total_and_cannot_replace_both_rates(): void
    {
        $this->postJson($this->url, $this->requestData())->assertOk();
        $url = "/api/v1/student-classes/{$this->course->ID}";
        $this->putJson($url, ['rate_per_30min' => 2200, 'sessions_purchased' => 8, 'memo' => '教材第二冊'])->assertOk();
        $this->assertSame(12700, (int) $this->course->refresh()->Charge);
        $this->assertSame('教材第二冊', $this->course->Memo);
        foreach ([['rate_per_30min' => 1800], ['rate_per_30min' => true], ['StudentID' => $this->course->StudentID, 'Charge' => true], ['class_type' => 'tutoring']] as $edit) {
            $this->assertSame(422, $this->putJson($url, $edit)->status(), json_encode(array_keys($edit)));
        }
        $this->assertSame('one_on_two', $this->course->refresh()->ClassType);
        $this->postJson($url.'/contract-amendment/preview', ['new_session_count' => 7])->assertUnprocessable();
        $this->getJson($url.'/refund/preview')->assertUnprocessable();
        $this->assertSame(12700, (int) $this->course->refresh()->Charge);
        $this->assertSame(2200, (int) $this->course->Rate);
    }

    public function test_manual_billing_cannot_use_a_stale_total_or_hide_it_in_an_item_or_charge_twice(): void
    {
        $this->postJson($this->url, $this->requestData())->assertOk();
        $payload = ['StudentID' => $this->course->StudentID, 'StudentClassID' => $this->course->ID, 'IssueDate' => '2026-08-11'];
        $this->postJson('/api/v1/invoices', $payload + ['TotalAmount' => 17600])->assertUnprocessable();
        $item = ['Description' => '數學', 'Amount' => 17600, 'StudentClassID' => $this->course->ID];
        $this->postJson('/api/v1/invoices', ['StudentClassID' => null, 'TotalAmount' => 17600, 'Items' => [$item]] + $payload)->assertUnprocessable();
        $this->postJson('/api/v1/invoices', ['TotalAmount' => 12700, 'Items' => [$item]] + $payload)->assertUnprocessable();
        $this->assertDatabaseCount('Invoice', 0);
        $this->postJson('/api/v1/invoices', $payload + ['TotalAmount' => 12700])->assertSuccessful();
        $this->postJson('/api/v1/invoices', $payload + ['TotalAmount' => 12700])->assertUnprocessable();
        $this->assertDatabaseCount('Invoice', 1);
    }

    public function test_early_close_uses_the_first_two_lesson_prices_instead_of_an_average(): void
    {
        $this->postJson($this->url, $this->requestData())->assertOk();
        $this->course->update(['Stop' => 1, 'closed_reason' => 'completed']);
        $this->assertSame(3700, app(\App\Services\BillingPayableResolver::class)->endedCountOwed($this->course->ID));
    }

    public function test_collection_keeps_reporting_separate_from_receipting_and_partial_collection_from_underbilling(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson($this->url, $this->requestData())->assertOk();
        $payment = ['student_class_id' => $this->course->ID, 'payment_date' => now()->toDateString(), 'payment_method' => 'cash'];
        $url = '/api/v1/payment-reports/director-record';
        $this->postJson($url, $payment + ['amount' => 17600])->assertUnprocessable();
        $report = $this->postJson($url, $payment + ['amount' => 3700])->assertOk()->assertJsonPath('status', 'pending')->json('report_id');
        $this->assertDatabaseCount('Payment', 0);
        $this->assertSame(0, (int) $this->course->refresh()->Paid);
        $this->putJson("/api/v1/payment-reports/{$report}/confirm")->assertOk();
        $this->assertDatabaseCount('Invoice', 1);
        $this->assertDatabaseHas('Invoice', ['StudentClassID' => $this->course->ID, 'TotalAmount' => 12700]);
        $this->assertDatabaseHas('Payment', ['Amount' => 3700]);
        $this->getJson('/api/v1/invoices/'.DB::table('Invoice')->value('id').'/slip-data')
            ->assertOk()->assertJsonPath('remaining', 9000)->assertJsonCount(2, 'price_segments')->assertJsonPath('subject', '數學');
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_a_second_director_cannot_replace_a_change_or_replay_a_stale_screen(): void
    {
        $request = $this->requestData();
        [$second] = $this->makeDirectorAndCourse();
        $earlier = $this->requestData();
        $this->postJson($this->url, $request)->assertOk();
        $this->withToken($second);
        $this->postJson($this->url, $request)->assertConflict();
        $this->postJson($this->url, ['next_rate' => 1800, 'expected_charge' => 14800] + $earlier)->assertConflict();
        $this->assertDatabaseCount('student_class_pricing_amendments', 1);
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'billing.lesson_price_changed']);
        $this->assertSame(12700, (int) $this->course->refresh()->Charge);
    }

    public function test_other_campuses_and_teachers_cannot_see_or_change_prices(): void
    {
        $request = $this->requestData();
        $student = DB::table('Student')->where('id', $this->course->StudentID);
        $student->update(['CampusID' => 2]);
        $this->getJson($this->url)->assertForbidden();
        $this->postJson($this->url, $request)->assertForbidden();
        $student->update(['CampusID' => 1]);
        $director = DB::table('UserCampus')->where('CampusID', 1)->orderByDesc('UserID')->value('UserID');
        \App\Models\User::query()->whereKey($director)->update(['type' => 'T']);
        DB::table('UserCampus')->where('UserID', $director)->update(['Admin' => 0]);
        $this->getJson($this->url)->assertForbidden();
        $this->postJson($this->url, $request)->assertForbidden();
        $this->assertDatabaseCount('student_class_pricing_amendments', 0);
    }

    public function test_an_intervening_payment_report_closes_the_offer_without_repricing(): void
    {
        $offer = $this->requestData();
        $this->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $this->course->ID, 'payment_date' => now()->toDateString(), 'payment_method' => 'cash', 'amount' => 2200,
        ])->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($this->url, $offer)->assertConflict();
        $this->getJson($this->url)->assertOk()->assertJsonPath('available', false);
        $this->assertSame(17600, (int) $this->course->refresh()->Charge);
        $this->assertDatabaseCount('student_class_pricing_amendments', 0);
    }

    public function test_invalid_terms_and_stale_or_foreign_lessons_are_not_accepted(): void
    {
        $offer = $this->requestData();
        foreach ([
            ['expected_charge' => 1], ['next_type' => 'trial'], ['first_type' => 'tutoring'],
            ['next_rate' => 0], ['next_rate' => 1500.5], ['next_rate' => 2200, 'expected_charge' => 17600],
            ['class_session_id' => $this->lessons[1]->id, 'expected_charge' => 12000], ['class_session_id' => 999999],
        ] as $change) {
            $this->postJson($this->url, $change + $offer)->assertUnprocessable();
        }
        $this->lessons[8]->update(['SessionDate' => '2026-09-20']);
        $this->postJson($this->url, $offer)->assertConflict();
        $this->assertSame(17600, (int) $this->course->refresh()->Charge);
        $this->assertDatabaseCount('student_class_pricing_amendments', 0);
    }

    public function test_unavailable_for_nonstandard_terms_or_an_incomplete_schedule(): void
    {
        $offer = $this->requestData();
        foreach ([
            ['PackageID' => 20], ['rate_unit' => 'hour'], ['ScheduleMode' => 'date'], ['ClassType' => 'trial'],
            ['Charge' => 15000], ['Paid' => 1], ['Pay' => 500], ['Stop' => 1], ['agreed_renewal_price' => 900],
            ['deduction_basis' => 'actual_duration'], ['settlement_locked_at' => now()],
        ] as $change) {
            $row = DB::table('StudentClass')->where('ID', $this->course->ID);
            $row->update($change);
            $this->getJson($this->url)->assertOk()->assertJsonPath('available', false);
            $this->postJson($this->url, $offer)->assertConflict();
            $row->update(array_intersect_key($this->course->getAttributes(), $change));
        }
        $this->lessons[4]->update(['Status' => 'cancelled']);
        $this->getJson($this->url)->assertOk()->assertJsonPath('available', false);
        $this->postJson($this->url, $offer)->assertConflict();
        $this->assertDatabaseCount('student_class_pricing_amendments', 0);
    }

    public function test_failure_after_the_charge_write_rolls_back_the_entire_change(): void
    {
        $request = $this->requestData();
        $fail = true;
        DB::listen(function ($query) use (&$fail) {
            if ($fail && str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'security_audit_events')) {
                $fail = false;
                throw new \RuntimeException('Simulated audit failure');
            }
        });
        $this->postJson($this->url, $request)->assertStatus(500);
        $this->assertSame(17600, (int) $this->course->refresh()->Charge);
        $this->assertDatabaseCount('student_class_pricing_amendments', 0);
        $this->postJson($this->url, $request)->assertOk();
    }

    public function test_a_time_edit_does_not_stamp_the_old_price_back_onto_the_cheaper_lesson(): void
    {
        $this->postJson($this->url, $this->requestData())->assertOk();
        $this->patchJson('/api/v1/class-sessions/'.$this->lessons[6]->id, ['status' => 'scheduled', 'start_time' => '14:00', 'end_time' => '15:30'])->assertOk();
        $this->assertNull($this->lessons[6]->refresh()->session_charge);
        $this->assertSame(12700, (int) $this->course->refresh()->Charge);
        $this->getJson($this->url)->assertOk()->assertJsonPath('price_segments.1.amount', 10500);
    }

    public function test_package_conversion_and_single_price_count_corrections_cannot_reinterpret_the_balance(): void
    {
        $this->postJson($this->url, $this->requestData())->assertOk();
        $base = "/api/v1/student-classes/{$this->course->ID}";
        $this->postJson($base.'/billing-correction', [
            'new_session_count' => 7, 'new_charge' => 15400, 'reason' => '調整合約', 'preview' => true,
        ])->assertUnprocessable();
        $teacher = \Database\Factories\UserFactory::new()->teacher()->create();
        \App\Models\UserCampus::create(['CampusID' => 1, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        $subject = DB::table('Subject')->insertGetId(['Subject_Name' => '英文', 'School_id' => 1, 'Grade_no' => 1, 'CampusID' => 1]);
        $this->postJson($base.'/convert-to-package', [
            'name' => '模擬共用', 'additional_subject' => ['subject_id' => $subject, 'teacher_id' => $teacher->id],
        ])->assertConflict()->assertJsonPath('message', '這份合約有兩種單價，不能用單一價格重算，請先核對帳務。');
        $this->getJson($base.'/package-conversion-preview')->assertOk()->assertJsonFragment(['code' => 'lesson_price_split']);
        $this->assertNull($this->course->refresh()->PackageID);
        $this->assertSame(12700, (int) $this->course->Charge);
    }

    public function test_early_close_counts_the_lesson_actually_taught_even_after_a_time_change(): void
    {
        $this->assertTrue(SessionDeductionService::reverseForSession($this->course->ID, $this->lessons[1]->id));
        $this->lessons[1]->update(['Status' => 'scheduled']);
        SessionDeductionService::recomputeCounters($this->course->ID);
        $this->assertSame(1, (int) $this->course->refresh()->UsedSessions);
        $this->postJson($this->url, $this->requestData())->assertOk();
        $this->lessons[2]->update(['SessionDate' => '2026-07-31']);
        $this->course->update(['Stop' => 1, 'closed_reason' => 'completed']);
        $this->assertSame(1500, app(\App\Services\BillingPayableResolver::class)->endedCountOwed($this->course->ID));
    }

    public function test_unmatched_usage_is_for_review_not_an_automatic_bill(): void
    {
        $this->postJson($this->url, $this->requestData())->assertOk();
        $this->course->forceFill(['UsedSessions' => 3, 'Stop' => 1, 'closed_reason' => 'completed'])->save();
        $id = $this->course->ID;
        $rows = app(\App\Services\BillingPayableResolver::class)->courseStatusesByStudentClassIds([$id]);
        $this->assertSame('review_required', $rows[$id]['status']);
        $this->postJson('/api/v1/invoices', ['StudentID' => $this->course->StudentID, 'StudentClassID' => $id,
            'IssueDate' => '2026-08-11', 'TotalAmount' => 12700])->assertUnprocessable();
        $this->postJson('/api/v1/payment-reports/director-record', ['student_class_id' => $id, 'amount' => 12700,
            'payment_date' => now()->toDateString(), 'payment_method' => 'cash'])->assertUnprocessable();
        $this->assertDatabaseCount('Invoice', 0);
        $this->assertDatabaseCount('payment_reports', 0);
    }

    public function test_direct_post_refuses_a_stale_lower_total_then_accepts_an_intentional_partial_payment_once(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson($this->url, ['next_rate' => 2500, 'expected_charge' => 19700] + $this->requestData())->assertOk();
        $url = '/api/v1/payment-reports/director-record';
        $body = ['student_class_id' => $this->course->ID, 'payment_date' => now()->toDateString(), 'payment_method' => 'cash',
            'amount' => 17600, 'post' => true, 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()];
        $this->postJson($url, ['expected_unbilled_amount' => 17600] + $body)->assertConflict();
        $this->postJson($url, $body)->assertConflict();
        $this->assertDatabaseCount('payment_reports', 0);
        $this->assertDatabaseCount('Payment', 0);
        $this->assertDatabaseCount('Invoice', 0);
        $confirmed = ['expected_unbilled_amount' => 19700] + $body;
        $this->postJson($url, $confirmed)->assertOk()->assertJsonPath('status', 'confirmed');
        $this->postJson($url, $confirmed)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseCount('Payment', 1);
        $this->assertDatabaseHas('Invoice', ['StudentClassID' => $this->course->ID, 'TotalAmount' => 19700]);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_even_a_void_bill_or_line_preserves_historical_prices(): void
    {
        $offer = $this->requestData();
        $bill = DB::transaction(fn () => app(\App\Services\Billing\InvoiceIssuer::class)->issue([
            'StudentID' => $this->course->StudentID, 'StudentClassID' => $this->course->ID,
            'IssueDate' => '2026-08-11', 'TotalAmount' => 17600,
        ], [['Description' => '學費', 'Amount' => 17600, 'StudentClassID' => $this->course->ID]]));
        DB::table('Invoice')->where('id', $bill->id)->update(['Status' => 'void']);
        $this->postJson($this->url, $offer)->assertConflict();
        DB::table('Invoice')->where('id', $bill->id)->update(['StudentClassID' => null]);
        $this->postJson($this->url, $offer)->assertConflict();
        $this->assertSame(17600, (int) $this->course->refresh()->Charge);
    }

    public function test_rollback_does_not_discard_an_agreed_split(): void
    {
        $this->postJson($this->url, $this->requestData())->assertOk();
        $migration = require database_path('migrations/2027_01_02_100000_add_lesson_split_to_pricing_amendments.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Retain lesson pricing history');
        $migration->down();
    }

    public function test_batch_post_checks_the_quote_for_each_unbilled_partial_payment(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson($this->url, $this->requestData())->assertOk();
        $entry = ['student_class_id' => $this->course->ID, 'amount' => 3700];
        $url = '/api/v1/payment-reports/director-record-batch';
        $body = ['payment_date' => now()->toDateString(), 'payment_method' => 'cash',
            'post' => true, 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()];
        $this->postJson($url, ['entries' => [$entry + ['expected_unbilled_amount' => 17600]]] + $body)
            ->assertJsonPath('results.0.http_status', 409);
        $this->assertDatabaseCount('Payment', 0);
        $this->postJson($url, ['entries' => [$entry + ['expected_unbilled_amount' => 12700]]] + $body)
            ->assertJsonPath('results.0.status', 'confirmed');
        $this->assertDatabaseHas('Invoice', ['StudentClassID' => $this->course->ID, 'TotalAmount' => 12700]);
        $this->assertDatabaseHas('Payment', ['Amount' => 3700]);
    }

    public function test_equal_usage_counts_with_different_lesson_ids_do_not_establish_an_amount(): void
    {
        $this->assertTrue(SessionDeductionService::reverseForSession($this->course->ID, $this->lessons[2]->id));
        $this->lessons[1]->update(['Status' => 'scheduled']);
        SessionDeductionService::recomputeCounters($this->course->ID);
        $this->assertSame(1, (int) $this->course->refresh()->UsedSessions);
        $this->postJson($this->url, $this->requestData())->assertOk();
        $this->course->update(['Stop' => 1, 'closed_reason' => 'completed']);
        $id = $this->course->ID;
        $rows = app(\App\Services\BillingPayableResolver::class)->courseStatusesByStudentClassIds([$id]);
        $this->assertSame('review_required', $rows[$id]['status']);
    }

    public function test_direct_and_batch_quotes_for_an_unbilled_course_cannot_target_a_new_invoice(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson($this->url, ['next_rate' => 2500, 'expected_charge' => 19700] + $this->requestData())->assertOk();
        $this->postJson('/api/v1/invoices', ['StudentID' => $this->course->StudentID, 'StudentClassID' => $this->course->ID,
            'IssueDate' => '2026-08-11', 'TotalAmount' => 19700])->assertSuccessful();
        $url = '/api/v1/payment-reports/director-record';
        $body = ['payment_date' => now()->toDateString(), 'payment_method' => 'cash',
            'post' => true, 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()];
        $entry = ['student_class_id' => $this->course->ID, 'amount' => 17600, 'expected_unbilled_amount' => 17600];
        $this->postJson($url, $body + $entry)->assertConflict();
        $this->postJson($url.'-batch', $body + ['entries' => [$entry]])->assertJsonPath('results.0.http_status', 409);
        $this->assertDatabaseCount('payment_reports', 0);
        $this->assertDatabaseCount('Payment', 0);
        $this->postJson($url, $body + ['student_class_id' => $this->course->ID, 'amount' => 17600,
            'invoice_id' => DB::table('Invoice')->value('id')])->assertOk()->assertJsonPath('status', 'confirmed');
    }
}
