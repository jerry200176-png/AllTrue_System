<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentSignIn;
use App\Services\Scheduling\ContractScheduleCensus;
use App\Services\SessionDeductionService;
use App\Support\SchedulerEvidence;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #6188 — measure obligations, never fill or retire a slot in the nightly check. */
final class ContractScheduleCensusTest extends TestCase
{
    use RefreshDatabase;

    private int $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-09-08 04:00:00', 'Asia/Taipei'));
        $this->student = $this->student();
    }

    private function student(): int
    {
        return (int) Student::create([
            'name' => '統計測試', 'CampusID' => Campus::factory()->create()->id, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ])->id;
    }

    private function course(int $count, array $overrides = []): int
    {
        return DB::table('StudentClass')->insertGetId($overrides + [
            'StudentID' => $this->student, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99,
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-06-01', 'TotalHours' => $count * 2,
            'Charge' => $count * 500, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => $count, 'SessionDuration' => 120,
            'RemainingSessions' => $count, 'UsedSessions' => 0, 'ClassType' => 'one_on_one',
            'week' => 1, 'time' => '16:00',
        ]);
    }

    private function lesson(int $course, string $date, string $status = 'scheduled', string $start = '16:00'): int
    {
        return DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $course, 'SessionDate' => $date, 'StartTime' => $start,
            'EndTime' => Carbon::parse($start)->addHours(2)->format('H:i'), 'Status' => $status,
        ]);
    }

    private function booking(int $course, string $date, array $changes = []): void
    {
        DB::table('schedules')->insert($changes + [
            'student_course_id' => $course, 'student_id' => $this->student, 'teacher_id' => 99,
            'branch_id' => 1, 'schedule_date' => $date, 'day_of_week' => 2, 'subject' => 'math',
            'start_time' => '16:00', 'end_time' => '18:00', 'duration_hours' => 2, 'class_type' => 'one_on_one',
            'status' => 'scheduled', 'type' => 'regular', 'deduction' => 1,
        ]);
    }

    private function debit(int $course, int $lesson, ?int $minutes = 120): void
    {
        SessionDeductionLedger::create([
            'student_class_id' => $course, 'class_session_id' => $lesson,
            'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => $minutes,
        ]);
    }

    private function report(): array
    {
        return app(ContractScheduleCensus::class)->run();
    }

    public function test_the_counter_distinguishes_the_paid_or_unpaid_contract_from_its_unfilled_tail(): void
    {
        $full = $this->course(2);
        $this->lesson($full, '2026-09-07', 'attended');
        $this->lesson($full, '2026-09-14');
        $over = $this->course(2, ['StudentID' => $this->student(), 'Paid' => 1]);
        $this->lesson($over, '2026-09-07'); // an elapsed, unmarked lesson still holds quota
        $this->lesson($over, '2026-09-14');
        $this->lesson($over, '2026-09-14', 'scheduled', '18:00');
        $under = $this->course(5);
        $this->lesson($under, '2026-09-14');

        $result = $this->report();
        $this->assertSame(3, $result['checked']);
        $this->assertSame(1, $result['over']);
        $this->assertSame(1, $result['under']);
        $this->assertSame(1, $result['balanced']);
        $this->assertSame(2, $result['mismatch_count']);
        $this->assertSame(1, $result['excess_lessons']);
        $this->assertSame(4, $result['unfilled_lessons']);
        $this->assertSame(1, $result['under_with_next']);
        $this->assertSame(0, $result['under_no_next_28d']);
        $this->assertSame(0, $result['unevaluated']);
    }

    public function test_one_held_lesson_with_multiple_sources_is_counted_once_and_a_leave_holds_nothing(): void
    {
        $id = $this->course(2);
        $held = $this->lesson($id, '2026-09-07');
        $this->debit($id, $held, null);
        $leave = $this->lesson($id, '2026-08-31');
        foreach ([[$held, 'attended', 1, '2026-09-07'], [$leave, 'leave', 0, '2026-08-31']] as [$row, $status, $used, $date]) {
            StudentSignIn::create([
                'StudentClassID' => $id, 'StudentID' => $this->student, 'CampusID' => 1,
                'ClassSessionID' => $row, 'Status' => $status, 'SessionDeducted' => $used,
                'SignInDT' => $date.' 16:00:00', 'SignOutDT' => $date.' 18:00:00',
            ]);
        }
        $this->lesson($id, '2026-09-14');
        $this->lesson($id, '2026-09-21', 'leave');
        $this->lesson($id, '2026-09-28', 'cancelled');
        $this->booking($id, '2026-09-14'); // already materialized
        $this->assertSame(1, $this->report()['balanced']);
        $this->booking($id, '2026-09-15'); // a separate dated hold
        $this->assertSame(1, $this->report()['excess_lessons']);
    }

    public function test_calendar_only_reservations_cover_capacity_without_being_recreated_or_revived(): void
    {
        $id = $this->course(2);
        $this->lesson($id, '2026-09-14');
        $this->booking($id, '2026-09-15');
        $this->booking($id, '2026-09-22', ['type' => 'extra']);
        $this->assertSame(1, $this->report()['balanced']);
        $this->booking($id, '2026-09-15', ['status' => 'cancelled']);
        $this->assertSame(1, $this->report()['under_with_next']);
        $this->assertDatabaseCount('ClassSession', 1);
    }

    public function test_two_lesson_debits_and_overuse_are_not_hidden_by_the_purchased_count(): void
    {
        $id = $this->course(2);
        $this->debit($id, $this->lesson($id, '2026-09-07', 'attended'), 240);
        $this->lesson($id, '2026-09-14');
        $overused = $this->course(1);
        $this->lesson($overused, '2026-08-31', 'attended');
        $this->lesson($overused, '2026-09-07', 'attended');
        $this->assertSame(2, $this->report()['over']);
    }

    public function test_an_open_balance_is_split_by_evidence_not_reported_as_a_missing_appointment_by_default(): void
    {
        $this->course(5, ['scheduling_policy' => 'manual_occurrence']);
        $this->course(5, ['StartDate' => '2026-11-30']);
        $this->course(5, ['TeacherID' => 0]);
        $this->course(5); // an explicit current commitment with no next session
        $dormant = $this->course(5);
        $this->lesson($dormant, '2026-07-06', 'attended');
        $withNext = $this->course(5);
        $this->booking($withNext, '2026-09-15');
        $result = $this->report();
        $this->assertSame(6, $result['under']);
        foreach (['under_manual', 'under_outside_window', 'under_unconfirmed', 'under_no_next_28d', 'under_dormant', 'under_with_next'] as $bucket) {
            $this->assertSame(1, $result[$bucket], $bucket);
        }
        $this->assertSame(6, $result['mismatch_count']);
    }

    public function test_a_future_active_row_prevents_a_gap_even_when_it_is_not_an_unrecorded_hold(): void
    {
        foreach (['rescheduled', 'leave_requested', 'leave'] as $status) {
            $this->lesson($this->course(2), '2026-09-14', $status);
        }
        $this->lesson($this->course(2), '2026-09-14', 'cancelled');
        $this->lesson($this->course(2), '2026-09-14', 'voided');

        $report = $this->report();
        $this->assertSame(5, $report['under']);
        $this->assertSame(3, $report['under_with_next']);
        $this->assertSame(2, $report['under_no_next_28d']);
        $this->assertSame(8, $report['unfilled_lessons']); // confirmed leave does not spend a lesson
    }

    public function test_counts_only_active_standalone_single_teacher_contracts_and_distinguishes_unsupported_minutes(): void
    {
        $package = DB::table('course_packages')->insertGetId([
            'student_id' => $this->student, 'campus_id' => 1, 'name' => '測試共用', 'total_sessions' => 10,
            'class_type' => 'one_on_one', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([
            ['PackageID' => $package], ['Stop' => 1], ['ScheduleMode' => 'date'],
            ['ClassType' => 'one_on_three'], ['settlement_locked_at' => now()],
        ] as $overrides) {
            $this->course(1, $overrides);
        }
        $this->course(0);
        $this->course(3, ['deduction_basis' => 'actual_duration', 'standard_lesson_minutes' => 120]);
        $partial = $this->course(3);
        $this->debit($partial, $this->lesson($partial, '2026-09-07', 'attended'), 60);
        $result = $this->report();
        $this->assertSame(0, $result['checked']);
        $this->assertSame(0, $result['mismatch_count']);
        $this->assertSame(1, $result['actual_duration']);
        $this->assertSame(1, $result['fractional_minutes']);
        $this->assertSame(2, $result['unevaluated']);
    }

    public function test_batches_are_bounded_and_read_only_without_a_query_per_course_or_a_dump_of_ids(): void
    {
        $add = function (): void {
            $id = $this->course(2);
            $this->lesson($id, '2026-09-14');
            $this->booking($id, '2026-09-15');
        };
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $this->report();
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }
            foreach ($queries as $query) {
                $this->assertMatchesRegularExpression('/^\s*select\b/i', $query['query']);
                $this->assertDoesNotMatchRegularExpression('/FOR UPDATE|LOCK IN SHARE MODE/i', $query['query']);
            }

            return count($queries);
        };
        $add();
        $few = $count();
        for ($i = 1; $i < 15; $i++) $add();
        $this->assertSame($few, $count());
        $this->assertLessThanOrEqual(18, $few);
        $full = $this->report();
        $this->assertSame(15, $full['balanced']);
        $this->assertFalse($full['truncated']);
        foreach ($full as $key => $value) {
            $this->assertDoesNotMatchRegularExpression('/(^|_)(ids?|names?|samples?)($|_)/i', $key);
            $this->assertTrue(is_int($value) || is_bool($value), $key);
        }
        $limited = app(ContractScheduleCensus::class)->run(limit: 3);
        $this->assertTrue($limited['truncated']);
        $this->assertSame(3, $limited['checked']);
        $this->assertFalse(app(ContractScheduleCensus::class)->run(limit: 15)['truncated']);
    }

    public function test_two_partial_debits_that_sum_to_a_whole_are_not_two_whole_lessons(): void
    {
        $id = $this->course(1);
        $this->debit($id, $this->lesson($id, '2026-08-31', 'attended'), 60);
        $this->debit($id, $this->lesson($id, '2026-09-07', 'attended'), 60);
        $report = $this->report();
        $this->assertSame(0, $report['over']);
        $this->assertSame(1, $report['fractional_minutes']);
        $this->assertSame(1, $report['unevaluated']);
    }

    public function test_minute_totals_honor_reversals_sources_and_each_contract_duration(): void
    {
        $a = $this->course(5, ['SessionDuration' => 90]);
        $b = $this->course(5);
        $c = $this->course(5);
        $d = $this->course(5);
        foreach ([
            [$a, 'deduct', 'attendance', null], [$a, 'deduct', 'convert_self_study', 45],
            [$a, 'reverse', 'void_attendance', 45], [$a, 'deduct', 'learning_record', 55],
            [$b, 'deduct', 'attendance', null], [$b, 'deduct', 'status_adjust', 240],
            [$d, 'reverse', 'retro_leave', null],
        ] as [$id, $event, $source, $minutes]) {
            SessionDeductionLedger::create([
                'student_class_id' => $id, 'class_session_id' => null,
                'event_type' => $event, 'source' => $source, 'minutes' => $minutes,
            ]);
        }
        $units = [$a => 90, $b => 120, $c => 120, $d => 120];
        $totals = SessionDeductionService::batchUsageMinutes($units);
        foreach ($units as $id => $unit) {
            $this->assertSame(SessionDeductionService::currentUsedMinutes($id, $unit), $totals[$id]['net']);
            $this->assertFalse($totals[$id]['fractional']);
        }
        $this->assertSame([90, 360, 0, -120], array_column($totals, 'net'));
        $this->assertSame([], SessionDeductionService::batchUsageMinutes([]));
        $result = $this->report();
        $this->assertSame(1, $result['invalid']);
        $this->assertSame(3, $result['checked']);
        $this->assertSame(11, $result['unfilled_lessons']);
    }

    public function test_multiple_batches_count_the_boundary_once_and_respect_both_budgets(): void
    {
        for ($i = 1; $i <= 101; $i++) {
            $id = $this->course(1, ['scheduling_policy' => 'manual_occurrence']);
            if ($i === 100) $this->lesson($id, '2026-09-14');
            if ($i === 101) {
                $this->booking($id, '2026-09-15');
                $this->booking($id, '2026-09-15', ['start_time' => '18:00', 'end_time' => '20:00']);
            }
        }
        $service = app(ContractScheduleCensus::class);
        $complete = $service->run(limit: 101);
        $this->assertSame(101, $complete['checked']);
        $this->assertSame(1, $complete['balanced']);
        $this->assertSame(1, $complete['over']);
        $this->assertSame(99, $complete['under_manual']);
        $this->assertFalse($complete['truncated']);
        $limited = $service->run(limit: 100);
        $this->assertTrue($limited['truncated']);
        $this->assertSame(100, $limited['checked']);
        $this->assertSame(0, $limited['over']);
        $expired = $service->run(seconds: 0);
        $this->assertTrue($expired['truncated']);
        $this->assertSame(0, $expired['checked']);
    }

    private function observation(): array
    {
        $this->assertSame(0, Artisan::call('bugs:verify-reproductions', ['--json' => true]));
        $rows = json_decode(Artisan::output(), true, 32, JSON_THROW_ON_ERROR)['conditions'];
        $this->assertSame(SchedulerEvidence::BUG_CONDITION_CODES, array_column($rows, 'key'));
        $row = collect($rows)->firstWhere('key', 'contract_schedule_occupancy');
        $this->assertNotNull($row);
        $this->assertFalse($row['enforced']);

        return $row;
    }

    public function test_the_nightly_counter_is_observe_only_and_never_clears_on_an_incomplete_run(): void
    {
        $course = $this->course(1);
        $row = $this->observation();
        $this->assertSame('OPEN', $row['state']);
        $this->assertSame(1, $row['count']);
        $this->assertSame(1, $row['detail']['under']);
        $this->lesson($course, '2026-09-14');
        $this->assertSame('OPEN-CLEARED', $this->observation()['state']);
        $this->course(1, ['deduction_basis' => 'actual_duration', 'standard_lesson_minutes' => 120]);
        $incomplete = $this->observation();
        $this->assertSame(0, $incomplete['count']);
        $this->assertSame('INCOMPLETE', $incomplete['state']);
        $this->assertSame(1, $incomplete['unevaluated']);
        $this->app->bind(ContractScheduleCensus::class, static fn () => throw new \RuntimeException('不應輸出的測試資料'));
        $failed = $this->observation();
        $this->assertSame('INCOMPLETE', $failed['state']);
        $this->assertSame(1, $failed['census_error']);
        $this->assertStringNotContainsString('不應輸出', Artisan::output());
    }
}
