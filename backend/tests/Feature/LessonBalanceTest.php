<?php

namespace Tests\Feature;

use App\Exports\StudentClassesExport;
use App\Http\Controllers\FinanceController;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\LessonBalance;
use App\Services\StaffReads\StudentSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/** #6612 step 2: one read of a lesson balance; the AI tool, the export and the revenue sum return the same number. */
class LessonBalanceTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = Campus::factory()->create();
        $this->student = Student::create(['name' => '測試學生', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    public function test_the_three_exits_show_one_shared_plan_balance_and_the_sum_counts_it_once(): void
    {
        [$package, $math, $english] = $this->sharedPlan(20, debits: 6);
        $this->lesson($math, now()->addDays(3)->toDateString(), 'scheduled');

        $this->assertSame(
            ['purchased' => 20, 'used' => 6, 'remaining' => 14, 'planned' => 1, 'overused' => 0],
            app(LessonBalance::class)->forPlans([$package->id])[$package->id]
        );

        $export = $this->exportRows();
        $snapshot = $this->snapshotCourses();
        foreach ([$math, $english] as $member) {
            $this->assertSame([14, $package->id], [$export[$member->ID]['remaining_sessions'], $export[$member->ID]['package_id']]);
            $this->assertSame([14, $package->id], [$snapshot[$member->ID]['remaining_sessions'], $snapshot[$member->ID]['shared_plan_id']]);
        }
        $this->assertSame(['total_sessions_sold' => 20, 'total_sessions_remaining' => 14, 'total_sessions_used' => 6], $this->revenue());
    }

    public function test_a_single_contract_keeps_its_numbers_and_adds_to_the_sum(): void
    {
        $this->sharedPlan(20, debits: 6);
        $single = $this->course(['SessionCount' => 8, 'UsedSessions' => 2, 'RemainingSessions' => 6]);
        foreach ([2, 9] as $daysAgo) {
            $this->lesson($single, now()->subDays($daysAgo)->toDateString(), 'completed');
        }
        $monthly = $this->course(['ScheduleMode' => 'date', 'SessionCount' => 4, 'UsedSessions' => 0, 'RemainingSessions' => 0]);

        $this->assertSame(
            ['package_id' => null, 'purchased' => 8, 'used' => 2, 'remaining' => 6, 'planned' => 0, 'overused' => 0, 'recounted' => ['used' => 2, 'remaining' => 6]],
            app(LessonBalance::class)->forCourses([$single->ID])[$single->ID]
        );
        $export = $this->exportRows();
        $snapshot = $this->snapshotCourses();
        foreach ([[$single, 6], [$monthly, 0]] as [$course, $remaining]) {
            $this->assertSame([$remaining, null], [$export[$course->ID]['remaining_sessions'], $export[$course->ID]['package_id']]);
            $this->assertSame([$remaining, null], [$snapshot[$course->ID]['remaining_sessions'], $snapshot[$course->ID]['shared_plan_id']]);
        }
        $this->assertSame(
            ['total_sessions_sold' => 20 + 8 + 4, 'total_sessions_remaining' => 14 + 6 + 0, 'total_sessions_used' => 6 + 2 + 4],
            $this->revenue()
        );
    }

    public function test_a_single_contract_whose_counter_disagrees_with_its_records_still_shows_the_stored_number(): void
    {
        $drifted = $this->course(['SessionCount' => 8, 'UsedSessions' => 5, 'RemainingSessions' => 3]);
        $this->lesson($drifted, now()->subDays(2)->toDateString(), 'completed');

        $balance = app(LessonBalance::class)->forContracts([$drifted->ID])[$drifted->ID];
        $this->assertSame([5, 3, ['used' => 1, 'remaining' => 7]], [$balance['used'], $balance['remaining'], $balance['recounted']]);
        $this->assertSame(3, $this->exportRows()[$drifted->ID]['remaining_sessions']);
        $this->assertSame(3, $this->snapshotCourses()[$drifted->ID]['remaining_sessions']);
        $this->assertSame(['total_sessions_sold' => 8, 'total_sessions_remaining' => 3, 'total_sessions_used' => 5], $this->revenue());
    }

    public function test_lessons_past_the_purchase_are_reported_as_overused_not_as_a_negative_balance(): void
    {
        [$package] = $this->sharedPlan(2, debits: 3);
        $single = $this->course(['SessionCount' => 1, 'UsedSessions' => 1, 'RemainingSessions' => 0]);
        foreach ([2, 9] as $daysAgo) {
            $this->lesson($single, now()->subDays($daysAgo)->toDateString(), 'completed');
        }

        $plan = app(LessonBalance::class)->forPlans([$package->id])[$package->id];
        $this->assertSame([3, 0, 1], [$plan['used'], $plan['remaining'], $plan['overused']]);
        $own = app(LessonBalance::class)->forContracts([$single->ID])[$single->ID];
        $this->assertSame([1, 0, 1], [$own['used'], $own['remaining'], $own['overused']]);
    }

    public function test_a_contract_whose_plan_row_is_gone_shows_its_own_balance(): void
    {
        $orphan = $this->course(['PackageID' => 999999, 'SessionCount' => 5, 'RemainingSessions' => 5]);

        $balance = app(LessonBalance::class)->forCourses([$orphan->ID])[$orphan->ID];
        $this->assertSame([null, 5], [$balance['package_id'], $balance['remaining']]);
    }

    /**
     * Two members whose stored counters disagree with the plan and with each other, as found in #6545.
     *
     * @return array{0: CoursePackage, 1: StudentClass, 2: StudentClass}
     */
    private function sharedPlan(int $total, int $debits): array
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '共用方案', 'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => $total, 'remaining_sessions' => $total, 'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $math = $this->course(['PackageID' => $package->id, 'SubjectID' => 1, 'SessionCount' => $total, 'RemainingSessions' => $total - 1]);
        $english = $this->course(['PackageID' => $package->id, 'SubjectID' => 2, 'SessionCount' => $total, 'RemainingSessions' => $total - 2]);
        for ($i = 0; $i < $debits; $i++) {
            PackageSessionLedger::create(['package_id' => $package->id, 'student_class_id' => $i % 2 ? $math->ID : $english->ID, 'delta' => -1, 'reason' => 'attendance']);
        }

        return [$package, $math, $english];
    }

    private function course(array $overrides): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 1,
            'StartDate' => now()->subMonth()->toDateString(), 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionDuration' => 60, 'UsedSessions' => 0, 'ClassType' => 'one_on_one',
        ]);
    }

    private function lesson(StudentClass $course, string $date, string $status): void
    {
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '10:00:00', 'EndTime' => '11:00:00', 'Status' => $status]);
    }

    /** @return array<int, array<string, mixed>> export rows by contract id, keyed by their heading */
    private function exportRows(): array
    {
        $export = new StudentClassesExport();

        return $export->collection()->mapWithKeys(static fn (StudentClass $row): array => [
            (int) $row->ID => array_combine($export->headings(), array_values($row->toArray())),
        ])->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function snapshotCourses(): array
    {
        $read = app(StudentSnapshot::class)->read($this->director(), ['branch_id' => (int) $this->campus->id, 'student_id' => (int) $this->student->id]);

        return array_column($read['students'][0]['active_courses'], null, 'course_id');
    }

    /** @return array<string, int> */
    private function revenue(): array
    {
        return app(FinanceController::class)->revenue($this->director())->getData(true);
    }

    private function director(): Request
    {
        $request = Request::create('/', 'GET');
        $request->attributes->set('auth_role', 'director');
        $request->attributes->set('auth_campus_ids', [(int) $this->campus->id]);

        return $request;
    }
}
