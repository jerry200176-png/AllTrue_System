<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Billing\BillingDataQuality;
use App\Services\BusinessDigestService;
use App\Services\DataChecks;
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
        $this->assertSame([$hit->id, $course->ID, $this->student->id, '2026-12-24', false],
            [$row['class_session_id'], $row['student_class_id'], $row['student_id'], $row['lesson_date'], $row['contract_stopped']]);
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
        foreach ([['campus_id' => ''], ['campus_id' => 999999], ['rule' => 'nope'], ['limit' => 501], ['limit' => 0]] as $bad) {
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
        return ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => Carbon::today()->addDays($days)->toDateString(),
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
