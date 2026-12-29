<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountingPeriodController;
use App\Http\Controllers\DunningController;
use App\Http\Controllers\ScheduleDiscrepancyController;
use App\Http\Controllers\TempRfidController;
use App\Models\AccountingPeriod;
use App\Models\DunningEvent;
use App\Models\ScheduleDiscrepancy;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\TempRfid;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class DirectorCampusScopeTest extends TestCase
{
    use RefreshDatabase;

    private int $a;
    private int $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = (int) CampusFactory::new()->create()->id;
        $this->b = (int) CampusFactory::new()->create()->id;
    }

    /** Only synthetic records and the scope normally supplied by the middleware. */
    private function scoped(array $params, ?array $campuses = null, string $role = 'director'): Request
    {
        $request = Request::create('/', 'POST', $params);
        $request->attributes->add([
            'auth_user' => (object) ['id' => 1],
            'auth_campus_ids' => $campuses ?? [$this->a],
            'auth_role' => $role,
        ]);

        return $request;
    }

    public function test_period_actions_require_assignment_before_changing_state(): void
    {
        $periods = new AccountingPeriodController();
        $params = ['branch_id' => $this->b, 'year' => 2024, 'month' => 2];
        $this->assertSame(403, $periods->close($this->scoped($params))->status());
        $this->assertFalse(AccountingPeriod::isClosed($this->b, 2024, 2));
        $this->assertSame(200, $periods->close($this->scoped($params, [$this->a, $this->b]))->status());
        $this->assertSame(403, $periods->index($this->scoped([], []))->status());
        $this->assertSame([], $periods->index($this->scoped([]))->getData(true)['periods']);
        $this->assertSame(403, $periods->index($this->scoped($params))->status());
        $params['reason'] = '核對當月帳務資料';
        $this->assertSame(403, $periods->reopen($this->scoped($params))->status());
        $this->assertTrue(AccountingPeriod::isClosed($this->b, 2024, 2));
        $this->assertSame(200, $periods->reopen($this->scoped($params, [], 'super_admin'))->status());
        $this->assertFalse(AccountingPeriod::isClosed($this->b, 2024, 2));
    }

    public function test_active_report_uses_its_saved_branch_and_retains_null_for_missing_reports(): void
    {
        $reports = new ScheduleDiscrepancyController();
        $params = ['class_session_id' => 703, 'branch_id' => $this->a];
        $this->assertSame(['discrepancy' => null], $reports->activeForSession($this->scoped($params))->getData(true));
        $row = ScheduleDiscrepancy::create([
            'class_session_id' => 703, 'reporter_id' => 1, 'branch_id' => $this->b,
            'discrepancy_type' => 'wrong_time', 'session_date' => '2026-01-02',
            'status' => 'pending', 'notes' => '測試紀錄',
        ]);
        foreach (['teacher', 'director'] as $role) {
            $result = $reports->activeForSession($this->scoped($params, [$this->a], $role));
            $this->assertSame(403, $result->status());
            $this->assertArrayNotHasKey('discrepancy', $result->getData(true));
            $allowed = $reports->activeForSession($this->scoped($params, [$this->b], $role));
            $this->assertEquals($row->id, $allowed->getData(true)['discrepancy']['id']);
        }
        $this->assertSame(200, $reports->activeForSession($this->scoped($params, [], 'super_admin'))->status());
    }

    public function test_card_aliases_are_checked_before_read_expiry_or_consume(): void
    {
        $cards = new TempRfidController();
        $this->assertSame(400, $cards->show($this->scoped([]))->status());
        TempRfid::create(['CampusID' => $this->b, 'RFID' => '9001', 'created_at' => now()->subMinutes(8)]);
        foreach (['campus_id', 'branch_id'] as $alias) {
            $params = [$alias => $this->b];
            $this->assertSame(403, $cards->show($this->scoped($params))->status());
            $this->assertSame(403, $cards->consume($this->scoped($params))->status());
            $this->assertSame(1, TempRfid::where('CampusID', $this->b)->count());
        }
        $mixed = ['branch_id' => $this->b, 'campus_id' => $this->a];
        $this->assertSame(422, $cards->consume($this->scoped($mixed))->status());
        TempRfid::where('CampusID', $this->b)->update(['created_at' => now()]);
        $params = ['branch_id' => (string) $this->b];
        $this->assertEquals('9001', $cards->show($this->scoped($params, [$this->b]))->getData(true)['data']['rfid']);
        $this->assertSame(200, $cards->consume($this->scoped($params, [], 'super_admin'))->status());
        $this->assertSame(0, TempRfid::where('CampusID', $this->b)->count());
    }

    public function test_dunning_uses_one_explicit_or_sole_assigned_campus_and_matches_summary(): void
    {
        $dunning = new DunningController();
        foreach ([$this->a, $this->b] as $id) {
            $this->unpaidCourse($id);
        }
        foreach (['campus_id', 'branch_id'] as $alias) {
            $this->assertSame(403, $dunning->trigger($this->scoped([$alias => $this->b]))->status());
            $this->assertSame(403, $dunning->history($this->scoped([$alias => $this->b]))->status());
        }
        $both = [$this->a, $this->b];
        $this->assertSame(403, $dunning->trigger($this->scoped([], []))->status());
        $this->assertSame(403, $dunning->trigger($this->scoped(['campus_id' => 0]))->status());
        $this->assertSame(403, $dunning->history($this->scoped([], []))->status());
        $this->assertSame(403, $dunning->trigger($this->scoped(['campus_id' => $this->a, 'branch_id' => $this->b]))->status());
        $this->assertSame(422, $dunning->trigger($this->scoped([], $both))->status());
        $this->assertSame(0, DunningEvent::count());
        $this->assertGreaterThan(0, $dunning->trigger($this->scoped([]))->getData(true)['triggered']);
        $this->assertSame(0, DunningEvent::where('campus_id', $this->b)->count());
        $selected = ['branch_id' => $this->b];
        $this->assertGreaterThan(0, $dunning->trigger($this->scoped($selected, $both))->getData(true)['triggered']);
        foreach ([$this->scoped($selected, $both), $this->scoped($selected, [], 'super_admin')] as $request) {
            $history = $dunning->history($request)->getData(true);
            $this->assertNotEmpty($history['events']);
            $this->assertSame([$this->b], array_unique(array_column($history['events'], 'campus_id')));
            $this->assertSame(count($history['events']), array_sum(array_column($history['summary'], 'total')));
        }
        $all = $dunning->history($this->scoped([], [], 'super_admin'))->getData(true);
        $this->assertEqualsCanonicalizing($both, array_unique(array_column($all['events'], 'campus_id')));
    }

    private function unpaidCourse(int $id): void
    {
        $student = Student::create(['name' => '測試', 'CampusID' => $id, 'ClassID' => 0, 'SchoolName' => 'T']);
        StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => 1, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => now()->subDays(10)->toDateString(),
            'TotalHours' => 10, 'SessionCount' => 5, 'SessionDuration' => 120,
            'RemainingSessions' => 5, 'UsedSessions' => 0,
            'Charge' => 5000, 'Pay' => 0, 'Paid' => 0, 'Rate' => 100, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
    }
}
