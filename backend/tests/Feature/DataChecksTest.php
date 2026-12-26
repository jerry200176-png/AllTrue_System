<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\PackageSessionLedger;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Billing\BillingDataQuality;
use App\Services\BusinessDigestService;
use App\Services\DataChecks;
use App\Services\Scheduling\ContractScheduleUsedUpCensus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** #6627: GET admin/data-checks lists the rows behind each number, ids only. Every rule has a hit and a near-miss. */
final class DataChecksTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = '不可外流學生';

    private Campus $campus;
    private Student $student;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei'));
        $this->campus = Campus::factory()->create();
        $this->student = $this->student((int) $this->campus->id);
        $this->token = $this->token('S');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_past_unmarked_lesson(): void
    {
        $course = $this->course();
        $hit = $this->lesson($course, -1, 'scheduled');
        $this->lesson($course, 0, 'scheduled');
        $this->lesson($course, -2, 'completed');
        $this->lesson($course, -3, 'cancelled');
        // Still `scheduled`, but its lesson was already debited: marked, not forgotten.
        $debited = $this->lesson($course, -4, 'scheduled');
        DB::table('session_deduction_ledger')->insert(['student_class_id' => $course->ID, 'class_session_id' => $debited->id,
            'event_type' => 'deduct', 'source' => 'attendance', 'created_at' => now(), 'updated_at' => now()]);

        $row = $this->only('past_unmarked_lesson');
        $this->assertSame([$hit->id, $course->ID, $this->student->id, '2026-12-24', false, false],
            [$row['class_session_id'], $row['student_class_id'], $row['student_id'], $row['lesson_date'], $row['contract_stopped'], $row['has_sign_in']]);
        $this->assertSame('POST /api/v1/admin/lessons/mark-not-held?dry_run=1', $row['suggested_action']);
        $this->assertSame(0, $this->check('past_unmarked_lesson_closed_contract')['count']);
    }

    /** A stopped contract's lesson has its own rule; a live sign-in that debited nothing shows as has_sign_in. */
    public function test_past_unmarked_lesson_closed_contract(): void
    {
        $course = $this->course(['Stop' => 1]);
        $hit = $this->lesson($course, -1, 'scheduled');
        $sign = $this->signIn($course, $hit->id);
        DB::table('StudentSingIn')->where('id', $sign)->update(['SessionDeducted' => 0]);

        $row = $this->only('past_unmarked_lesson_closed_contract');
        $this->assertSame([$hit->id, true, true], [$row['class_session_id'], $row['contract_stopped'], $row['has_sign_in']]);
        $this->assertSame('POST /api/v1/admin/lessons/mark-not-held?dry_run=1', $row['suggested_action']);
        $this->assertSame(0, $this->check('past_unmarked_lesson')['count']);
        DB::table('StudentSingIn')->where('id', $sign)->update(['VoidedAt' => now()]);
        $this->assertFalse($this->only('past_unmarked_lesson_closed_contract')['has_sign_in']);
    }

    public function test_lesson_before_contract_start(): void
    {
        $course = $this->course(['StartDate' => '2026-12-10']);
        $hit = $this->lesson($course, -16, 'completed'); // 12/09
        $this->lesson($course, -15, 'completed'); // 12/10, the first day
        $this->lesson($course, -20, 'cancelled');

        $row = $this->only('lesson_before_contract_start');
        $this->assertSame([$hit->id, '2026-12-09', '2026-12-10', "PUT /api/v1/student-classes/{$course->ID}"],
            [$row['class_session_id'], $row['lesson_date'], $row['contract_start_date'], $row['suggested_action']]);
        $this->assertSame(0, $this->check('lesson_before_contract_start_closed_contract')['count']);

        // The same lesson of a stopped contract is history: its own rule, for reference.
        StudentClass::whereKey($course->ID)->update(['Stop' => 1]);
        $this->assertSame(0, $this->check('lesson_before_contract_start')['count']);
        $this->assertSame([$hit->id, true], array_values(array_intersect_key($this->only('lesson_before_contract_start_closed_contract'),
            ['class_session_id' => 1, 'contract_stopped' => 1])));
    }

    /** The real route marks it; restoring it brings it back, so the count follows the mark and not a leftover. */
    public function test_a_lesson_marked_not_held_is_no_longer_past_unmarked_until_it_is_restored(): void
    {
        foreach (['past_unmarked_lesson' => 0, 'past_unmarked_lesson_closed_contract' => 1] as $rule => $stop) {
            $course = $this->course(['Stop' => $stop]);
            [$marked, $other] = [$this->lesson($course, -3, 'scheduled'), $this->lesson($course, -2, 'scheduled')];
            $this->assertSame([$marked->id, $other->id], array_column($this->check($rule)['rows'], 'class_session_id'));

            $http = $this->flushHeaders()->withToken($this->token);
            $body = ['class_session_ids' => [$marked->id], 'reason' => '當天停課'];
            $token = $http->postJson('/api/v1/admin/lessons/mark-not-held', $body)->assertOk()->json('preview_token');
            $this->assertSame(2, $this->check($rule)['count'], 'a preview changes nothing');
            $http->postJson('/api/v1/admin/lessons/mark-not-held', $body + ['dry_run' => false, 'preview_token' => $token,
                'confirmations' => [['class_session_id' => $marked->id, 'basis' => 'director_statement', 'basis_note' => '主任確認']]])
                ->assertOk()->assertJsonPath('data.0.after.status', 'cancelled');
            $this->assertSame($other->id, $this->only($rule)['class_session_id']);

            $audit = $http->getJson("/api/v1/class-sessions/{$marked->id}/recovery")->assertOk()->json('audit_id');
            $http->postJson("/api/v1/class-sessions/{$marked->id}/restore", ['expected_audit_id' => $audit, 'reason' => '標錯'])->assertOk();
            $this->assertSame([$marked->id, $other->id], array_column($this->check($rule)['rows'], 'class_session_id'));
        }
    }

    public function test_used_up_contract_with_future_lesson(): void
    {
        $rule = 'used_up_contract_with_future_lesson';
        $usedUp = ['UsedSessions' => 8, 'RemainingSessions' => 0];
        $this->lesson($this->course(), 3, 'scheduled'); // lessons left
        $this->lesson($this->course($usedUp), -3, 'scheduled');
        $this->lesson($this->course($usedUp), 3, 'cancelled');
        $this->lesson($this->course(['Stop' => 1] + $usedUp), 4, 'scheduled');
        $this->lesson($this->course(['ScheduleMode' => 'date'] + $usedUp), 6, 'scheduled');
        $elsewhere = $this->student((int) Campus::factory()->create()->id);
        $far = $this->course(['StudentID' => $elsewhere->id] + $usedUp);
        $this->lesson($far, 3, 'scheduled');
        $this->assertSame(0, $this->check($rule)['count']);

        $hit = $this->course($usedUp);
        $lessons = [$this->lesson($hit, 0, 'scheduled')->id, $this->lesson($hit, 7, 'scheduled')->id];
        $this->assertSame(['class_session_ids' => $lessons, 'counter_behind' => false, 'package_id' => null, 'student_class_id' => $hit->ID,
            'student_class_ids' => [$hit->ID], 'student_id' => $this->student->id, 'suggested_action' => DataChecks::NO_ACTION], collect($this->only($rule))->sortKeys()->all());

        // The counter still says 1 left, the taught lessons say none.
        $behind = $this->course(['SessionCount' => 2, 'UsedSessions' => 1, 'RemainingSessions' => 1]);
        $this->lesson($behind, -9, 'attended');
        $this->lesson($behind, -8, 'attended');
        $this->lesson($behind, 5, 'scheduled');
        $this->assertSame([[$hit->ID, false], [$behind->ID, true]], array_map(static fn (array $r): array => [$r['student_class_id'], $r['counter_behind']], $this->check($rule)['rows']));

        // The nightly number is the same census over every campus.
        $nightly = app(ContractScheduleUsedUpCensus::class)->run();
        $this->assertSame([3, 1, 0], [$nightly['mismatch_count'], $nightly['counter_behind'], $nightly['shared_plans']]);
    }

    /** A member's own counters are stale both ways: only the plan's balance decides, and the plan is one row. */
    public function test_a_used_up_shared_plan_is_judged_by_the_plan_balance(): void
    {
        $rule = 'used_up_contract_with_future_lesson';
        [$left, $a] = $this->sharedPlan(5, 2);
        StudentClass::whereKey($a->ID)->update(['UsedSessions' => 8, 'RemainingSessions' => 0]);
        $this->lesson($a, 1, 'scheduled');
        $this->assertSame(0, $this->check($rule)['count'], "plan {$left->id} still has 3 lessons");

        [$empty, $b, $c] = $this->sharedPlan(4, 4); // both members still say 8 left
        $lessons = [$this->lesson($b, 2, 'scheduled')->id, $this->lesson($c, 3, 'scheduled')->id];
        $row = $this->only($rule);
        $this->assertSame([$empty->id, [$b->ID, $c->ID], $lessons, false], [$row['package_id'], $row['student_class_ids'], $row['class_session_ids'], $row['counter_behind']]);
        $this->assertSame(1, app(ContractScheduleUsedUpCensus::class)->run()['shared_plans']);

        // Another student's contract links to it: the total is not one student's, so no verdict.
        $other = $this->student((int) Campus::factory()->create()->id);
        $foreign = $this->course(['StudentID' => $other->id, 'PackageID' => $empty->id]);
        $this->lesson($foreign, 3, 'scheduled');
        $this->assertSame(0, $this->check($rule)['count']);
        $this->assertSame(0, app(ContractScheduleUsedUpCensus::class)->run()['mismatch_count']);
    }

    /** One bought lesson, "used" only by a debit on another student's lesson: that student's state is not told. */
    public function test_a_used_up_verdict_does_not_rest_on_another_students_lesson(): void
    {
        $theirs = $this->course(['StudentID' => $this->student((int) Campus::factory()->create()->id)->id]);
        $ours = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $this->lesson($ours, 3, 'scheduled');
        $this->debit($ours, $this->lesson($theirs, -9, 'completed'));

        $this->assertSame(0, $this->check('used_up_contract_with_future_lesson')['count']);
        $this->assertSame(1, app(ContractScheduleUsedUpCensus::class)->run()['mismatch_count'], 'the nightly number, which shows no id, keeps it');
    }

    public function test_severity_of_every_rule_and_its_filter(): void
    {
        $info = ['advance_monthly_bill', 'lesson_before_contract_start_closed_contract', 'plan_overplanned', 'balance_left_still_attending'];
        $all = $this->get2()->assertOk()->json('data.rules');
        $this->assertSame(array_keys(DataChecks::labels()), array_column($all, 'key'));
        foreach ($all as $rule) {
            $isInfo = in_array($rule['key'], $info, true);
            $this->assertSame([$isInfo ? 'info' : 'action', $isInfo], [$rule['severity'], $rule['informational']], $rule['key']);
        }
        $keys = fn (array $query): array => array_column($this->get2($query)->assertOk()->json('data.rules'), 'key');
        $this->assertSame(array_values(array_diff(array_keys(DataChecks::labels()), $info)), $keys(['severity' => 'action']));
        $this->assertSame($info, $keys(['severity' => 'info']));
        $this->assertSame([], $keys(['severity' => 'action', 'rule' => 'plan_overplanned']));
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function voidBillCases(): iterable
    {
        yield 'no replacement' => ['none', true];
        yield 'replacement paid in full' => ['paid', false];
        yield 'replacement only partly paid' => ['part', true];
        yield 'replacement says paid, its payments were refunded' => ['refunded', true];
        yield 'replacement is a free bill' => ['zero', true];
        yield 'replacement is an estimate' => ['estimate', true];
        yield 'replacement is void too' => ['void', true];
        yield 'paid bill of another month' => ['month', true];
        yield 'paid bill of another contract' => ['contract', true];
        yield 'paid bill of another student' => ['student', true];
        yield 'contract marked paid' => ['flag', false];
        yield 'two monthly bills with no month' => ['no month', true];
        yield 'two monthly bills with the same invalid month' => ['bad month', true];
        yield 'a count bill cannot replace a monthly one' => ['mixed modes', true];
        yield 'two count bills kept after the course became monthly' => ['issued as count', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('voidBillCases')]
    public function test_a_receipt_on_a_void_bill_is_reported_only_while_nothing_replaced_it(string $case, bool $reported): void
    {
        $course = $this->course(['ScheduleMode' => 'date', 'Paid' => $case === 'flag' ? 1 : 0]);
        $bill = ['StudentID' => $this->student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-12-01', 'DueDate' => '2026-12-31',
            'PaidAmount' => 0, 'TotalAmount' => 6000, 'Status' => 'unpaid', 'billing_period' => '2026-11'];
        $bill = match ($case) {
            'no month', 'mixed modes' => ['billing_period' => null],
            'bad month' => ['billing_period' => '2026-13'],
            'issued as count' => ['billing_period' => null, 'ScheduleModeAtIssue' => 'count'],
            default => [],
        } + $bill;
        $void = Invoice::create(['Status' => 'void'] + $bill);
        DB::table('payment_reports')->insert(['StudentID' => $this->student->id, 'StudentClassID' => $course->ID, 'InvoiceID' => $void->id,
            'reported_by_name' => 'p', 'payment_date' => '2026-12-01', 'payment_method' => 'cash', 'reported_amount' => 6000, 'status' => 'confirmed',
            'report_token_hash' => bin2hex(random_bytes(32)), 'token_expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        if (!in_array($case, ['none', 'flag'], true)) {
            $new = Invoice::create(match ($case) {
                'refunded' => ['Status' => 'paid', 'PaidAmount' => 6000],
                'zero' => ['Status' => 'paid', 'TotalAmount' => 0],
                'estimate' => ['Status' => 'estimate'],
                'void' => ['Status' => 'void'],
                'mixed modes' => ['ScheduleModeAtIssue' => 'count'],
                'month' => ['billing_period' => '2026-10'],
                'contract' => ['StudentClassID' => $this->course(['ScheduleMode' => 'date'])->ID],
                'student' => ['StudentID' => $this->student((int) $this->campus->id)->id],
                default => [],
            } + $bill);
            foreach (match ($case) { 'zero' => [], 'part' => [5999], 'refunded' => [6000, -6000], default => [6000] } as $amount) {
                Payment::create(['InvoiceID' => $new->id, 'Amount' => $amount, 'PaidAt' => '2026-12-02', 'Method' => $amount < 0 ? 'refund' : 'cash']);
            }
        }

        $check = $this->check('receipt_on_void_bill');
        $this->assertSame($reported ? [$void->id] : [], array_column($check['rows'], 'invoice_id'));
        $this->assertSame($reported ? 1 : 0, $check['count']);
        $this->assertSame($check['count'], app(BillingDataQuality::class)->run()['totals']['receipt_on_void_bill']);
    }

    /** A count contract's bills carry no month: the live paid bill of the same contract replaces the void one. */
    public function test_a_count_contracts_paid_replacement_ends_the_void_bill_report(): void
    {
        $course = $this->course();
        $bill = ['StudentID' => $this->student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-12-01', 'DueDate' => '2026-12-31', 'PaidAmount' => 0, 'TotalAmount' => 6000];
        $void = Invoice::create($bill + ['Status' => 'void']);
        DB::table('payment_reports')->insert(['StudentID' => $this->student->id, 'StudentClassID' => $course->ID, 'InvoiceID' => $void->id,
            'reported_by_name' => 'p', 'payment_date' => '2026-12-01', 'payment_method' => 'cash', 'reported_amount' => 6000, 'status' => 'confirmed',
            'report_token_hash' => bin2hex(random_bytes(32)), 'token_expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $new = Invoice::create($bill + ['Status' => 'unpaid']);
        $this->assertSame($void->id, $this->only('receipt_on_void_bill')['invoice_id']);
        Payment::create(['InvoiceID' => $new->id, 'Amount' => 6000, 'PaidAt' => '2026-12-02', 'Method' => 'cash']);
        $this->assertSame(0, $this->check('receipt_on_void_bill')['count']);
    }

    public function test_plan_overplanned(): void
    {
        [$over, $a, $b] = $this->sharedPlan(3, 1);
        foreach ([1, 2] as $day) {
            $this->lesson($a, $day, 'scheduled');
        }
        $this->lesson($b, 3, 'scheduled');
        [, $c] = $this->sharedPlan(3, 1);
        foreach ([4, 5] as $day) {
            $this->lesson($c, $day, 'scheduled');
        }

        $row = $this->only('plan_overplanned');
        $this->assertSame([$over->id, 2, 3, 1], [$row['package_id'], $row['remaining_sessions'], $row['future_planned_sessions'], $row['overage_sessions']]);
        $this->assertSame([$a->ID, $b->ID], $row['open_student_class_ids']);
        $this->assertSame("POST /api/v1/course-packages/{$over->id}/rebalance?dry_run=1", $row['suggested_action']);
        // The same numbers the plan's own page shows.
        $page = $this->withToken($this->token)->getJson("/api/v1/course-packages/{$over->id}")->assertOk();
        $page->assertJson(['remaining_sessions' => 2, 'future_planned_sessions' => 3, 'overage_sessions' => 1]);
    }

    public function test_plan_used_up_still_open(): void
    {
        [$idle, $a] = $this->sharedPlan(2, 2);
        $this->lesson($a, -61, 'completed');
        [, $b] = $this->sharedPlan(2, 2);
        $this->lesson($b, -60, 'completed');
        [, $c] = $this->sharedPlan(3, 2);
        $this->lesson($c, -90, 'completed');
        [, $d, $e] = $this->sharedPlan(2, 2);
        $this->lesson($d, -90, 'completed');
        StudentClass::whereIn('ID', [$d->ID, $e->ID])->update(['Stop' => 1]);

        $row = $this->only('plan_used_up_still_open');
        $this->assertSame([$idle->id, 0, '2026-10-25', DataChecks::NO_ACTION],
            [$row['package_id'], $row['remaining_sessions'], $row['last_lesson_date'], $row['suggested_action']]);
    }

    /** The incident: a member's own counter says 52, the plan has 13 left, and the sibling subject was taught last week. */
    public function test_a_plan_still_attended_through_a_sibling_is_information_and_leaves_the_director_list(): void
    {
        [$plan, $member, $sibling] = $this->sharedPlan(20, 7);
        StudentClass::whereKey($member->ID)->update(['RemainingSessions' => 52]);
        $this->lesson($member, -80, 'completed');
        $this->lesson($sibling, -7, 'completed');

        $this->assertSame(0, $this->check('balance_left_no_future_lesson')['count']);
        $row = $this->only('balance_left_still_attending');
        $this->assertSame([$plan->id, 13, '2026-12-18', 7, [$member->ID, $sibling->ID]],
            [$row['package_id'], $row['remaining_sessions'], $row['last_attended_date'], $row['days_since_last_attended'], $row['student_class_ids']]);
        $this->assertTrue($this->check('balance_left_still_attending')['informational']);
        $this->assertSame([0, []], $this->directorList());

        // 31 days after the last lesson it is a problem: one row for the plan, with the plan's balance.
        Carbon::setTestNow(Carbon::parse('2027-01-18 09:00:00', 'Asia/Taipei'));
        $this->assertSame(0, $this->check('balance_left_still_attending')['count']);
        $row = $this->only('balance_left_no_future_lesson');
        $this->assertSame([$plan->id, 13, 31], [$row['package_id'], $row['remaining_sessions'], $row['days_since_last_attended']]);
        $this->assertSame([13, [13]], $this->directorList());

        // A lesson planned for either subject means the plan is not stranded.
        $this->lesson($sibling, 3, 'scheduled');
        $this->assertSame(0, $this->check('balance_left_no_future_lesson')['count']);
        $this->assertSame([0, []], $this->directorList());
    }

    public function test_an_unknown_balance_stays_null_and_a_true_zero_is_not_listed(): void
    {
        $unknown = $this->course(['RemainingSessions' => null]);
        $this->course(['RemainingSessions' => 0, 'UsedSessions' => 8]);
        $this->sharedPlan(4, 4);

        $row = $this->only('balance_left_no_future_lesson');
        $this->assertSame($unknown->ID, $row['student_class_id']);
        foreach (['remaining_sessions', 'package_id', 'last_attended_date', 'days_since_last_attended'] as $key) {
            $this->assertArrayHasKey($key, $row);
            $this->assertNull($row[$key], $key);
        }
        $this->assertSame([0, []], $this->directorList());
    }

    public function test_settled_contract_count_mismatch(): void
    {
        $closed = ['UsedSessions' => 3, 'Stop' => 1, 'closed_reason' => 'settled'];
        $hit = $this->course($closed + ['EndDate' => '2026-10-25']); // 61 days
        $this->course($closed + ['EndDate' => '2026-10-26']);
        $this->course(['UsedSessions' => 0] + $closed + ['EndDate' => '2026-10-01']); // counter agrees with the records
        $this->course(['UsedSessions' => 3, 'EndDate' => '2026-10-01']); // still running: the nightly number's job
        $elsewhere = $this->student((int) Campus::factory()->create()->id);
        $this->course($closed + ['EndDate' => '2026-10-01', 'StudentID' => $elsewhere->id]);

        $row = $this->only('settled_contract_count_mismatch');
        $this->assertSame([$hit->ID, $this->student->id, 3, 0, '2026-10-25', DataChecks::NO_ACTION],
            [$row['student_class_id'], $row['student_id'], $row['recorded_used'], $row['expected_used'], $row['ended_on'], $row['suggested_action']]);
    }

    public function test_billing_rows_come_from_the_predicate_that_counts_them(): void
    {
        $course = $this->course();
        $bill = ['StudentID' => $this->student->id, 'StudentClassID' => $course->ID, 'DueDate' => '2026-12-31', 'PaidAmount' => 0, 'TotalAmount' => 6000, 'Status' => 'unpaid'];
        $old = Invoice::create($bill + ['IssueDate' => '2026-10-01']);
        Invoice::create($bill + ['IssueDate' => '2026-12-01']);
        $elsewhere = $this->student((int) Campus::factory()->create()->id);
        Invoice::create(['StudentID' => $elsewhere->id, 'StudentClassID' => null, 'IssueDate' => '2026-10-01'] + $bill);

        $row = $this->only('unpaid_over_60_days');
        $this->assertSame([$old->id, $course->ID, $this->student->id, '2026-10-01', DataChecks::NO_ACTION],
            [$row['invoice_id'], $row['student_class_id'], $row['student_id'], substr($row['issue_date'], 0, 10), $row['suggested_action']]);
        $this->assertEqualsWithDelta(6000, (float) $row['total_amount'], 0.001);

        $scoreboard = collect(app(BillingDataQuality::class)->run()['campuses'])->keyBy('campus_id')[$this->campus->id]['counts'];
        foreach (array_keys(BillingDataQuality::RULES) as $key) {
            $check = $this->check($key);
            $this->assertSame([$scoreboard[$key], $scoreboard[$key]], [$check['count'], count($check['rows'])], $key);
        }
    }

    public function test_the_whole_answer_has_every_rule_and_no_names_and_respects_the_limit(): void
    {
        $course = $this->course(['StartDate' => '2026-12-20']);
        foreach ([-8, -7, -6] as $day) {
            $this->lesson($course, $day, 'scheduled');
        }
        $this->sharedPlan(5, 1);

        $response = $this->get2(['limit' => 2])->assertOk();
        $rules = collect($response->json('data.rules'))->keyBy('key');
        $this->assertSame(array_keys(DataChecks::labels()), $rules->keys()->all());
        $this->assertSame([3, 2], [$rules['past_unmarked_lesson']['count'], count($rules['past_unmarked_lesson']['rows'])]);
        $this->assertSame(2, $rules['balance_left_no_future_lesson']['count']);
        $this->assertStringNotContainsString(self::NAME, (string) json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        foreach (['name', 'phone', 'email'] as $word) {
            $this->assertDoesNotMatchRegularExpression("/\"[a-z_]*{$word}[a-z_]*\":/i", (string) $response->getContent());
        }
    }

    /** The student moved to campus B, the old plan stayed in A: A's director must not read B's contract ids or dates. */
    public function test_a_transferred_students_plan_is_not_read_by_the_former_campus(): void
    {
        [, $member] = $this->sharedPlan(1, 1);
        $this->lesson($member, 1, 'scheduled');
        $this->lesson($member, -1, 'scheduled');
        [$idle] = $this->sharedPlan(5, 1);
        $new = Campus::factory()->create();
        Student::whereKey($this->student->id)->update(['CampusID' => $new->id]);

        $rules = collect($this->get2([], $this->token('A', (int) $this->campus->id))->assertOk()->json('data.rules'));
        $this->assertSame(0, $rules->sum('count'), (string) json_encode($rules->where('count', '>', 0)));
        // The new campus sees the student's lesson, without the id of the plan left in the old campus.
        $rows = collect($this->get2(['campus_id' => $new->id])->assertOk()->json('data.rules'))->keyBy('key');
        $this->assertSame([$member->ID, null], [$rows['past_unmarked_lesson']['rows'][0]['student_class_id'], $rows['past_unmarked_lesson']['rows'][0]['package_id']]);
        $this->assertNotContains($idle->id, $rows->pluck('rows')->flatten(1)->pluck('package_id')->all());
    }

    /** Another student's contract (in another campus) still links to this plan: nothing of theirs is shown or changes the answer. */
    public function test_a_stale_link_from_another_student_neither_shows_nor_hides_anything(): void
    {
        $other = $this->student((int) Campus::factory()->create()->id);
        [$plan, $member, $sibling] = $this->sharedPlan(20, 7);
        $this->lesson($member, -80, 'completed');
        $foreign = $this->course(['StudentID' => $other->id, 'PackageID' => $plan->id]);
        $foreignLesson = $this->lesson($foreign, 3, 'scheduled');
        $this->lesson($foreign, -5, 'completed');
        $past = $this->lesson($foreign, -2, 'scheduled');

        $row = $this->only('balance_left_no_future_lesson');
        $this->assertSame([$plan->id, null, '2026-10-06', [$member->ID, $sibling->ID]],
            [$row['package_id'], $row['remaining_sessions'], $row['last_attended_date'], $row['student_class_ids']]);
        $this->assertSame([13, [13]], $this->directorList());
        $this->assertSame([$plan->id, $this->student->id], array_values(array_intersect_key($this->only('plan_linked_to_other_student'), ['package_id' => 1, 'student_id' => 1])));

        // The same when only an old debit is left, and a used-up or overplanned verdict is not given on mixed numbers.
        StudentClass::whereKey($foreign->ID)->update(['PackageID' => null]);
        PackageSessionLedger::create(['package_id' => $plan->id, 'student_class_id' => $foreign->ID, 'delta' => -13, 'reason' => 'attendance']);
        $this->assertSame(1, $this->check('plan_linked_to_other_student')['count']);
        // The foreign debits brought the total to 0: the balance is unknown, so the plan stays listed.
        $row = $this->only('balance_left_no_future_lesson');
        $this->assertSame([$plan->id, null], [$row['package_id'], $row['remaining_sessions']]);
        $this->assertSame([0, []], $this->directorList());
        $this->assertSame([0, 0], [$this->check('plan_used_up_still_open')['count'], $this->check('plan_overplanned')['count']]);
        $rules = collect($this->get2()->json('data.rules'));
        $values = $rules->pluck('rows')->flatten(1);
        $this->assertNotContains($foreign->ID, $values->pluck('student_class_id')->all());
        $this->assertNotContains($other->id, $values->pluck('student_id')->all());
        $this->assertSame([], array_intersect([$foreignLesson->id, $past->id], $values->pluck('class_session_id')->all()));
    }

    /** Receipts and bills with a stale link to another student's record: the id is null, and a verdict resting on it is left out. */
    public function test_billing_rows_do_not_show_another_students_records(): void
    {
        $other = $this->student((int) Campus::factory()->create()->id);
        $foreign = $this->course(['StudentID' => $other->id, 'ScheduleMode' => 'date']);
        $bill = ['DueDate' => '2026-12-31', 'PaidAmount' => 0, 'TotalAmount' => 6000, 'IssueDate' => '2026-10-01'];
        $theirs = Invoice::create($bill + ['StudentID' => $other->id, 'StudentClassID' => $foreign->ID, 'Status' => 'void']);
        $own = Invoice::create($bill + ['StudentID' => $this->student->id, 'StudentClassID' => $foreign->ID, 'Status' => 'unpaid']);
        $ownVoid = Invoice::create($bill + ['StudentID' => $this->student->id, 'StudentClassID' => null, 'Status' => 'void']);
        foreach ([$theirs, $ownVoid] as $invoice) {
            DB::table('payment_reports')->insert(['StudentID' => $this->student->id, 'StudentClassID' => $foreign->ID, 'InvoiceID' => $invoice->id, 'payment_id' => 999999,
                'reported_by_name' => 'p', 'payment_date' => '2026-11-01', 'payment_method' => 'cash', 'reported_amount' => 6000, 'status' => 'confirmed',
                'report_token_hash' => bin2hex(random_bytes(32)), 'token_expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        }

        $row = $this->only('unpaid_over_60_days');
        $this->assertSame([$own->id, null], [$row['invoice_id'], $row['student_class_id']]);
        $row = $this->only('receipt_on_void_bill');
        $this->assertSame([$ownVoid->id, null], [$row['invoice_id'], $row['student_class_id']]);
        $this->assertSame(0, $this->check('monthly_bill_without_month')['count']);
        $this->assertEqualsCanonicalizing([null, $ownVoid->id], array_column($this->check('receipt_payment_missing')['rows'], 'invoice_id'));
    }

    /** Whatever happens to another campus's bill or contract, this campus's whole answer stays the same: no count may tell its state. */
    public function test_the_answer_does_not_change_with_another_campus_records(): void
    {
        $other = $this->student((int) Campus::factory()->create()->id);
        $foreign = $this->course(['StudentID' => $other->id, 'ScheduleMode' => 'count']);
        $bill = ['DueDate' => '2026-12-31', 'PaidAmount' => 0, 'TotalAmount' => 6000, 'IssueDate' => '2026-12-01', 'Status' => 'unpaid'];
        $theirs = Invoice::create($bill + ['StudentID' => $other->id, 'StudentClassID' => $foreign->ID]);
        // Three stale links from this campus: a receipt on their bill, a bill on their contract, their bill on two of our contracts.
        DB::table('payment_reports')->insert(['StudentID' => $this->student->id, 'StudentClassID' => $foreign->ID, 'InvoiceID' => $theirs->id, 'payment_id' => 999999,
            'reported_by_name' => 'p', 'payment_date' => '2026-11-01', 'payment_method' => 'cash', 'reported_amount' => 6000, 'status' => 'confirmed',
            'report_token_hash' => bin2hex(random_bytes(32)), 'token_expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        Invoice::create($bill + ['StudentID' => $this->student->id, 'StudentClassID' => $foreign->ID]);
        foreach ([$this->course(['Paid' => 1]), $this->course(['Stop' => 1, 'closed_reason' => 'settled_pending'])] as $course) {
            DB::table('InvoiceItem')->insert(['InvoiceID' => $theirs->id, 'StudentClassID' => $course->ID, 'Description' => 'x', 'Amount' => 3000]);
        }
        $director = $this->token('A', (int) $this->campus->id);
        $answer = fn (): array => $this->get2([], $director)->assertOk()->json('data.rules');
        $scoreboard = fn (): array => collect(app(BillingDataQuality::class)->run()['campuses'])->keyBy('campus_id')[$this->campus->id]['counts'];

        [$before, $all] = [$answer(), $scoreboard()];
        DB::table('Invoice')->where('id', $theirs->id)->update(['Status' => 'void']);
        DB::table('StudentClass')->where('ID', $foreign->ID)->update(['ScheduleMode' => 'date']);
        $this->assertSame($before, $answer());
        // The links do matter to the super admin's scoreboard, so the comparison above is a real one.
        $moved = array_keys(array_diff_assoc($scoreboard(), $all));
        foreach (['receipt_on_void_bill', 'monthly_bill_without_month', 'paid_flag_vs_bill'] as $key) {
            $this->assertContains($key, $moved);
        }
    }

    /** Evidence tied to another campus's lesson, in both directions: whatever happens there, this campus's answer stays the same. */
    public function test_the_answer_does_not_change_with_another_campus_lessons(): void
    {
        $other = $this->student((int) Campus::factory()->create()->id);
        $theirs = $this->course(['StudentID' => $other->id]);
        $closed = ['Stop' => 1, 'closed_reason' => 'settled', 'EndDate' => '2026-10-01', 'UsedSessions' => 0];
        // Ours: two closed contracts and one running contract with 1 lesson bought, each debited or signed in on a lesson of theirs.
        [$byDebit, $bySignIn, $running] = [$this->course($closed), $this->course($closed), $this->course(['SessionCount' => 1, 'RemainingSessions' => 1])];
        $lessons = [$this->lesson($theirs, -90, 'completed'), $this->lesson($theirs, -91, 'completed'), $this->lesson($theirs, -92, 'completed')];
        $this->debit($byDebit, $lessons[0]);
        $this->signIn($bySignIn, $lessons[1]->id);
        $this->debit($running, $lessons[2]);
        // The other direction: their sign-in on our past lesson, and on a cancelled lesson of a closed contract.
        $ours = $this->course(['RemainingSessions' => 0, 'UsedSessions' => 8]);
        $cancelled = $this->course($closed);
        $marks = [$this->signIn($theirs, $this->lesson($ours, -3, 'scheduled')->id), $this->signIn($theirs, $this->lesson($cancelled, -100, 'cancelled')->id)];
        $plain = $this->course(['UsedSessions' => 3] + $closed);

        $director = $this->token('A', (int) $this->campus->id);
        $answer = fn (): array => [$this->get2([], $director)->assertOk()->json('data.rules'), $this->directorList()];
        $nightly = static fn (): array => array_column(app(\App\Services\SessionDeductionMismatches::class)->closed()['settled'], 'student_class_id');
        [$before, $all] = [$answer(), $nightly()];

        DB::table('ClassSession')->whereIn('id', [$lessons[0]->id, $lessons[2]->id])->update(['Status' => 'voided']);
        DB::table('ClassSession')->where('id', $lessons[1]->id)->update(['SessionDate' => '2027-06-01']);
        DB::table('StudentSingIn')->whereIn('id', $marks)->update(['VoidedAt' => now()]);
        $this->assertSame($before, $answer());

        // Not a vacuous comparison: the nightly job, which keeps its own meaning, does move.
        $this->assertSame([$byDebit->ID, $bySignIn->ID, $plain->ID], array_values(array_intersect($all, [$byDebit->ID, $bySignIn->ID, $plain->ID])));
        $this->assertSame([$plain->ID], $nightly());
        // The clean contract is still listed; the running one stays, with an unknown balance; the lesson they marked is left out.
        $rules = collect($before[0])->keyBy('key');
        $this->assertSame([$plain->ID], array_column($rules['settled_contract_count_mismatch']['rows'], 'student_class_id'));
        $this->assertSame([[$running->ID, null]], array_map(static fn (array $r): array => [$r['student_class_id'], $r['remaining_sessions']],
            $rules['balance_left_no_future_lesson']['rows']));
        $this->assertSame(0, $rules['past_unmarked_lesson']['count']);
    }

    /** The ownership guard itself: each campus gets the links that touch it, the whole-company reads (null, 0) get all of them. */
    public function test_foreign_evidence_is_scoped_to_the_campus(): void
    {
        [$b, $c] = [Campus::factory()->create(), Campus::factory()->create()];
        [$ours, $theirs, $third] = [$this->course(), $this->course(['StudentID' => $this->student((int) $b->id)->id]), $this->course(['StudentID' => $this->student((int) $c->id)->id])];
        [$lessonB, $lessonC, $own] = [$this->lesson($theirs, -9, 'completed'), $this->lesson($third, -8, 'completed'), $this->lesson($ours, -7, 'completed')];
        $this->debit($ours, $lessonB); // A's contract, B's lesson
        $this->debit($theirs, $lessonC); // B's contract, C's lesson: nothing to do with A
        $this->debit($ours, $own);
        $links = static fn (?int $campusId): array => array_map(static function (array $ids): array {
            $ids = array_keys($ids);
            sort($ids);

            return $ids;
        }, \App\Services\SessionDeductionMismatches::foreignEvidence($campusId));

        $this->assertSame(['contracts' => [$ours->ID], 'lessons' => [$lessonB->id]], $links((int) $this->campus->id));
        $this->assertSame(['contracts' => [$theirs->ID], 'lessons' => [$lessonB->id, $lessonC->id]], $links((int) $b->id));
        $this->assertSame(['contracts' => [$third->ID], 'lessons' => [$lessonC->id]], $links((int) $c->id));
        foreach ([null, 0] as $all) {
            $this->assertSame(['contracts' => [$ours->ID, $theirs->ID, $third->ID], 'lessons' => [$lessonB->id, $lessonC->id]], $links($all));
        }
    }

    private function debit(StudentClass $course, ClassSession $lesson): void
    {
        DB::table('session_deduction_ledger')->insert(['student_class_id' => $course->ID, 'class_session_id' => $lesson->id,
            'event_type' => 'deduct', 'source' => 'attendance', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Another campus's student written on a sign-in of ours: without a lesson, with a lesson that is gone, or on our own lesson. */
    public function test_the_answer_does_not_change_with_another_students_sign_in_on_our_contract(): void
    {
        $other = $this->student((int) Campus::factory()->create()->id);
        $closed = ['Stop' => 1, 'closed_reason' => 'settled', 'EndDate' => '2026-10-01', 'UsedSessions' => 0];
        [$noLesson, $goneLesson, $ownLesson, $evaluated] = [$this->course($closed), $this->course($closed), $this->course($closed), $this->course(['UsedSessions' => 1] + $closed)];
        $running = $this->course(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $unmarked = $this->lesson($this->course(['RemainingSessions' => 0, 'UsedSessions' => 8]), -3, 'scheduled');
        $marks = [
            $this->signIn($noLesson, null, $other->id),
            $this->signIn($goneLesson, 987654, $other->id),
            $this->signIn($ownLesson, $this->lesson($ownLesson, -100, 'absent')->id, $other->id),
            $this->signIn($running, null, $other->id),
            $this->signIn($unmarked->StudentClassID, $unmarked->id, $other->id),
        ];
        // An evaluation of theirs on a cancelled lesson of ours makes our own debit look like a conflict.
        DB::table('session_deduction_ledger')->insert(['student_class_id' => $evaluated->ID, 'class_session_id' => null, 'event_type' => 'deduct',
            'source' => 'attendance', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('LearningRecord')->insert(['StudentID' => $other->id, 'StudentClassID' => $evaluated->ID, 'TeacherID' => 1,
            'ClassSessionID' => $this->lesson($evaluated, -100, 'cancelled')->id, 'SessionDate' => '2026-09-16', 'Status' => 'approved', 'Content' => '',
            'created_at' => now(), 'updated_at' => now()]);
        $plain = $this->course(['UsedSessions' => 3] + $closed);
        $this->signIn($plain, null, 0); // no student written on it: unknown, not someone else

        $director = $this->token('A', (int) $this->campus->id);
        $answer = fn (): array => [$this->get2([], $director)->assertOk()->json('data.rules'), $this->directorList()];
        $nightly = static fn (): array => array_column(app(\App\Services\SessionDeductionMismatches::class)->closed()['settled'], 'student_class_id');
        [$before, $all] = [$answer(), $nightly()];

        DB::table('StudentSingIn')->whereIn('id', $marks)->update(['VoidedAt' => now(), 'Status' => 'absent']);
        DB::table('LearningRecord')->update(['VoidedAt' => now()]);
        $this->assertSame($before, $answer());

        $this->assertSame([$noLesson->ID, $goneLesson->ID, $ownLesson->ID, $evaluated->ID, $plain->ID], $all);
        $this->assertSame([$plain->ID], $nightly());
        $rules = collect($before[0])->keyBy('key');
        $this->assertSame([$plain->ID], array_column($rules['settled_contract_count_mismatch']['rows'], 'student_class_id'));
        $this->assertSame([[$running->ID, null]], array_map(static fn (array $r): array => [$r['student_class_id'], $r['remaining_sessions']],
            $rules['balance_left_no_future_lesson']['rows']));
        $this->assertSame(0, $rules['past_unmarked_lesson']['count']);
    }

    private function signIn(StudentClass|int $course, ?int $lessonId, ?int $studentId = null): int
    {
        $course = is_int($course) ? StudentClass::findOrFail($course) : $course;

        return (int) DB::table('StudentSingIn')->insertGetId(['StudentID' => $studentId ?? $course->StudentID, 'StudentClassID' => $course->ID, 'TeacherID' => 1,
            'ClassSessionID' => $lessonId, 'SignInDT' => now(), 'SessionDeducted' => 1, 'Status' => 'present', 'MDT' => now()]);
    }

    /** A suggestion must be a route that exists today. */
    public function test_every_suggested_action_is_a_registered_route(): void
    {
        $actions = (new \ReflectionClassConstant(DataChecks::class, 'ACTIONS'))->getValue();
        $this->assertSame([], array_diff(array_keys($actions), array_keys(DataChecks::labels())));
        foreach ($actions as $key => $action) {
            [$method, $uri] = explode(' ', (string) preg_replace('/\{\w+\}/', '1', $action));
            $route = Route::getRoutes()->match(Request::create($uri, $method));
            $this->assertStringStartsWith('api/v1/', $route->uri(), $key);
        }
    }

    public function test_access_and_input(): void
    {
        $this->getJson('/api/v1/admin/data-checks?campus_id=' . $this->campus->id)->assertUnauthorized();
        $other = Campus::factory()->create();
        $director = $this->token('A', (int) $this->campus->id);
        $this->get2([], $director)->assertOk();
        $this->get2(['campus_id' => $other->id], $director)->assertForbidden();
        $this->get2([], $this->token('T', (int) $this->campus->id))->assertForbidden();
        $this->get2(['campus_id' => $other->id])->assertOk();
        foreach ([['campus_id' => ''], ['campus_id' => 999999], ['rule' => 'nope'], ['severity' => 'nope'], ['limit' => 501], ['limit' => 0]] as $bad) {
            $this->get2($bad)->assertStatus(422);
        }
        $this->withToken($this->token)->postJson('/api/v1/admin/data-checks')->assertStatus(405);
    }

    private function get2(array $query = [], ?string $token = null): \Illuminate\Testing\TestResponse
    {
        return $this->flushHeaders()->withToken($token ?? $this->token)
            ->getJson('/api/v1/admin/data-checks?' . http_build_query($query + ['campus_id' => $this->campus->id]));
    }

    /** @return array<string, mixed> */
    private function check(string $rule): array
    {
        $rules = $this->get2(['rule' => $rule])->assertOk()->json('data.rules');
        $this->assertSame([$rule], array_column($rules, 'key'));

        return $rules[0];
    }

    /** @return array<string, mixed> the rule's one row */
    private function only(string $rule): array
    {
        $check = $this->check($rule);
        $this->assertSame([1, 1], [$check['count'], count($check['rows'])], (string) json_encode($check));

        return $check['rows'][0];
    }

    /** @return array{0: int, 1: list<int>} the director screen's total and each listed balance */
    private function directorList(): array
    {
        $digest = app(BusinessDigestService::class);

        return [$digest->metrics((int) $this->campus->id)['revenue']['stranded_sessions'],
            array_column($digest->strandedPeople((int) $this->campus->id), 'remaining_sessions')];
    }

    private function student(int $campusId): Student
    {
        return Student::create(['name' => self::NAME, 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    /** @return array{0: CoursePackage, 1: StudentClass, 2: StudentClass} */
    private function sharedPlan(int $total, int $debits): array
    {
        $plan = CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '共用方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION, 'total_sessions' => $total, 'remaining_sessions' => $total, 'used_sessions' => 0,
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true]);
        $members = [$this->course(['PackageID' => $plan->id]), $this->course(['PackageID' => $plan->id, 'SubjectID' => 2])];
        for ($i = 0; $i < $debits; $i++) {
            PackageSessionLedger::create(['package_id' => $plan->id, 'student_class_id' => $members[0]->ID, 'delta' => -1, 'reason' => 'attendance']);
        }

        return [$plan, ...$members];
    }

    private function course(array $overrides = []): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-01-01', 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 60, 'UsedSessions' => 0, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one',
        ]);
    }

    private function lesson(StudentClass $course, int $days, string $status): ClassSession
    {
        return $this->lessonFromBeforeHeldGuard(['StudentClassID' => $course->ID, 'SessionDate' => Carbon::today()->addDays($days)->toDateString(),
            'StartTime' => '23:00:00', 'EndTime' => '23:50:00', 'Status' => $status]);
    }

    private function token(string $type, ?int $campusId = null): string
    {
        $user = User::create(['LoginName' => 'checks-' . uniqid() . '@test.com', 'Name' => 'Q', 'PSW' => 'secret', 'type' => $type, 'phone' => 912000003]);
        if ($campusId !== null) {
            UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        }
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addYear()]);

        return $raw;
    }
}
