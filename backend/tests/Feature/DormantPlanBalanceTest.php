<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\BusinessDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DormantPlanBalanceTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private Student $student;
    private BusinessDigestService $digest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = Campus::factory()->create();
        $this->student = $this->newStudent();
        $this->digest = app(BusinessDigestService::class);
    }

    public function test_the_card_and_the_total_use_the_ledger_once_even_if_both_members_look_empty(): void
    {
        [$plan, $math, $english] = $this->sharedPlan(8, 5, 0);
        $math->forceFill(['Rate' => 750])->save();
        $english->forceFill(['Rate' => 900])->save();
        $m = $this->digest->metrics($this->campus->id, false);
        $this->assertSame(1, $m['retention']['dormant_prepaid_students']);
        $this->assertSame(1500, $m['retention']['dormant_prepaid_recoverable_ntd']);
        $this->assertStringContainsString('hold ~NT$1500 of paid-but-unscheduled balance', implode("\n", $this->digest->anomalies($m)));
        $this->assertSame(0, $m['retention']['reenroll_candidates']);
        $card = collect($m['decision_center']['decisions'])->firstWhere('key', 'dormant_hold');
        $this->assertCount(1, $card['people']);
        $this->assertSame((int) $math->ID, $card['people'][0]['student_class_id']);
        $this->assertSame(3, $card['people'][0]['remaining_sessions']);
        $this->assertSame(1500, $card['people'][0]['approx_amount']);
        $this->assertSame($card['people'], $this->digest->dormantPeople($this->campus->id));
        $this->assertSame(8, (int) $plan->fresh()->remaining_sessions);
        $this->assertSame(0, (int) $math->fresh()->RemainingSessions);
    }

    /** #6894: a shared plan is one row. It names every subject on the plan and lists the balance once. */
    public function test_a_shared_plan_row_names_all_its_subjects_and_lists_the_balance_once(): void
    {
        [, $math, $english] = $this->sharedPlan(8, 5, 0);
        $math->forceFill(['SubjectID' => $this->subject('數學', $this->campus->id)])->save();
        $english->forceFill(['SubjectID' => $this->subject('英文', null)])->save();

        foreach ([$this->digest->dormantPeople($this->campus->id), app(BusinessDigestService::class)->strandedPeople($this->campus->id)] as $rows) {
            $this->assertCount(1, $rows);
            $this->assertSame('數學、英文', $rows[0]['subject_name']);
            $this->assertTrue($rows[0]['shared_plan']);
            $this->assertSame(3, $rows[0]['remaining_sessions']);
            $this->assertArrayNotHasKey('subject_ids', $rows[0]);
        }
    }

    /** #6894: subject names come from the shared list or this campus's own, never from another campus. */
    public function test_a_subject_of_another_campus_is_not_named_on_either_list(): void
    {
        $elsewhere = Campus::factory()->create();
        $this->course(['SubjectID' => $this->subject('他校科目', $elsewhere->id), 'RemainingSessions' => 4]);
        $own = $this->course(['SubjectID' => $this->subject('本校科目', $this->campus->id), 'RemainingSessions' => 2]);

        foreach ([$this->digest->dormantPeople($this->campus->id), app(BusinessDigestService::class)->strandedPeople($this->campus->id)] as $rows) {
            $names = collect($rows)->pluck('subject_name', 'student_class_id');
            $this->assertCount(2, $names);
            $this->assertSame('本校科目', $names[(int) $own->ID]);
            $this->assertSame(['', '本校科目'], $names->values()->sort()->values()->all());
            $this->assertSame([false, false], array_column($rows, 'shared_plan'));
        }
    }

    public function test_an_exhausted_plan_with_stale_positive_members_has_no_dormant_row(): void
    {
        $this->sharedPlan(4, 4, 4);
        $m = $this->digest->metrics($this->campus->id, false);
        $this->assertSame(0, $m['retention']['dormant_prepaid_students']);
        $this->assertSame(0, $m['retention']['dormant_prepaid_recoverable_ntd']);
        $this->assertSame(1, $m['retention']['reenroll_candidates']);
        $this->assertSame([], $this->digest->dormantPeople($this->campus->id));
    }

    public function test_unknown_is_not_exhaustion_and_a_monthly_course_still_blocks_reenrollment(): void
    {
        $course = $this->course(['RemainingSessions' => null]);
        $read = fn () => $this->digest->metrics($this->campus->id, false)['retention'];
        $m = $read();
        $this->assertSame(1, $m['no_upcoming_students']);
        $this->assertSame(0, $m['dormant_prepaid_students']);
        $this->assertSame(0, $m['reenroll_candidates']);
        $course->forceFill(['RemainingSessions' => 0])->save();
        $this->assertSame(1, $read()['reenroll_candidates']);
        $this->course(['ScheduleMode' => 'date', 'RemainingSessions' => 8]);
        $this->assertSame(0, $read()['reenroll_candidates']);
    }

    public function test_each_plan_and_single_counts_once_before_limiting_the_list(): void
    {
        $this->sharedPlan(5, 4, 12);
        [, $largest] = $this->sharedPlan(8, 1, 0);
        $this->course(['RemainingSessions' => 2]);
        $m = $this->digest->metrics($this->campus->id, false);
        $this->assertSame(1, $m['retention']['dormant_prepaid_students']);
        $this->assertSame(5000, $m['retention']['dormant_prepaid_recoverable_ntd']);
        $all = $this->digest->dormantPeople($this->campus->id);
        $this->assertSame([7, 2, 1], array_column($all, 'remaining_sessions'));
        $one = $this->digest->dormantPeople($this->campus->id, 1);
        $this->assertSame([(int) $largest->ID], array_column($one, 'student_class_id'));
    }

    public function test_no_per_lesson_estimate_for_an_unpriced_plan_or_a_stopped_plan(): void
    {
        [$plan] = $this->sharedPlan(6, 5, 2);
        $plan->forceFill(['rate_unit' => 'hour'])->save();
        $m = $this->digest->metrics($this->campus->id, false);
        $this->assertSame(1, $m['retention']['dormant_prepaid_students']);
        $this->assertNull($m['retention']['dormant_prepaid_recoverable_ntd']);
        $flag = collect($this->digest->anomalies($m))->first(fn ($line) => str_starts_with($line, 'dormant prepaid:'));
        $this->assertIsString($flag);
        $this->assertStringContainsString('amount unknown', $flag);
        $this->assertStringNotContainsString('NT$', $flag);
        $this->assertSame(0, Artisan::call('ops:business-digest'));
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/dormant_recoverable_ntd[^\\n]*unknown/', $output);
        $this->assertStringContainsString('amount unknown', $output);
        $this->assertNull($this->digest->dormantPeople($this->campus->id)[0]['approx_amount']);
        $plan->forceFill(['stop' => true])->save();
        $this->assertSame([], $this->digest->dormantPeople($this->campus->id));
        $this->assertSame(0, $this->digest->metrics($this->campus->id, false)['retention']['reenroll_candidates']);
    }

    public function test_a_legacy_active_single_keeps_an_exhausted_sibling_out_of_renewal(): void
    {
        $empty = $this->course(['RemainingSessions' => 0]);
        $available = $this->course(['SubjectID' => 2, 'RemainingSessions' => 3]);
        $this->course(['Stop' => 1, 'RemainingSessions' => 7]);
        $other = $this->newStudent();
        $other->forceFill(['CampusID' => Campus::factory()->create()->id])->save();
        $this->course(['StudentID' => $other->id, 'SubjectID' => 2, 'RemainingSessions' => 4]);
        $this->assertLegacySelection([(int) $empty->ID, (int) $available->ID], [2]);
        $m = $this->digest->metrics($this->campus->id, false);
        $this->assertSame(0, $m['retention']['reenroll_candidates']);
        $this->assertSame(1500, $m['retention']['dormant_prepaid_recoverable_ntd']);
    }

    public function test_an_active_plan_with_only_legacy_members_is_not_lost(): void
    {
        [, $math, $english] = $this->sharedPlan(4, 1, 0);
        $this->assertLegacySelection([(int) $math->ID, (int) $english->ID], [1, 2]);
        $m = $this->digest->metrics($this->campus->id, false);
        $this->assertSame(1, $m['retention']['no_upcoming_students']);
        $this->assertSame(1, $m['retention']['dormant_prepaid_students']);
        $this->assertSame(1500, $m['retention']['dormant_prepaid_recoverable_ntd']);
    }

    /**
     * Fresh installs require Stop NOT NULL. Exercise the actual owner and detail SELECTs
     * against a nullable projection without changing the test schema or committing DDL.
     * @param list<int> $expected
     * @param list<int> $subjects
     */
    private function assertLegacySelection(array $expected, array $subjects): void
    {
        $db = DB::connection();
        $alreadyLogging = $db->logging();
        $db->enableQueryLog();
        try {
            $start = count($db->getQueryLog());
            $this->digest->dormantPeople($this->campus->id);
            $queries = array_slice($db->getQueryLog(), $start);
        } finally {
            if (!$alreadyLogging) {
                $db->disableQueryLog();
            }
        }
        $source = DB::table('StudentClass')->select(['ID', 'StudentID', 'PackageID', 'SubjectID', 'ScheduleMode', 'Rate'])
            ->selectRaw('CASE WHEN Stop = 0 AND SubjectID IN (' . implode(',', array_fill(0, count($subjects), '?')) . ') THEN NULL ELSE Stop END AS Stop', $subjects);
        $checked = 0;
        foreach ($queries as $entry) {
            if (!str_contains($entry['query'], '`StudentClass` as `sc2`')) {
                continue;
            }
            $sql = str_replace('`StudentClass` as `sc`', '(' . $source->toSql() . ') as `sc`', $entry['query'], $count);
            $this->assertSame(1, $count);
            $rows = $db->select($sql, [...$source->getBindings(), ...$entry['bindings']]);
            $ids = array_map(static fn ($row) => (int) ($row->ID ?? $row->id), $rows);
            $this->assertEqualsCanonicalizing($expected, $ids);
            $checked++;
        }
        $this->assertSame(2, $checked);
    }

    public function test_an_upcoming_lesson_on_another_course_covers_the_student_through_day_fourteen(): void
    {
        $this->sharedPlan(5, 1, 0);
        $other = $this->course(['ScheduleMode' => 'date']);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $other->ID, 'SessionDate' => now()->addDays(14)->toDateString(),
            'StartTime' => '16:00', 'EndTime' => '17:00', 'Status' => 'scheduled',
        ]);
        $this->assertSame(0, $this->digest->metrics($this->campus->id, false)['retention']['no_upcoming_students']);
        DB::table('ClassSession')->where('StudentClassID', $other->ID)->update(['Status' => 'cancelled']);
        $this->assertCount(1, $this->digest->dormantPeople($this->campus->id));
    }

    public function test_wrong_owner_and_other_campus_never_supply_a_plan_balance_or_rate(): void
    {
        [$plan] = $this->sharedPlan(5, 1, 0);
        $other = $this->newStudent();
        $this->course(['StudentID' => $other->id, 'PackageID' => $plan->id, 'RemainingSessions' => 1, 'Rate' => 350]);
        $elsewhere = Campus::factory()->create();
        $this->student->forceFill(['CampusID' => $elsewhere->id])->save();
        $list = $this->digest->dormantPeople($this->campus->id);
        $this->assertSame([(int) $other->id], array_column($list, 'student_id'));
        $this->assertSame([350], array_column($list, 'approx_amount'));
        $this->assertSame([], $this->digest->dormantPeople($elsewhere->id));
    }

    public function test_ledger_is_batched_and_campus_is_rechecked_after_reading_it(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->sharedPlan(5, 2, 1);
        }
        $elsewhere = Campus::factory()->create();
        $reads = 0;
        DB::listen(function ($query) use (&$reads, $elsewhere): void {
            if (str_contains($query->sql, 'package_session_ledger') && ++$reads === 1) {
                DB::table('Student')->where('id', $this->student->id)->update(['CampusID' => $elsewhere->id]);
            }
        });
        $this->assertSame([], $this->digest->dormantPeople($this->campus->id));
        $this->assertSame(1, $reads);
    }

    /** #6612: a shared-plan course holds the plan's remaining, so its own bought minus used never matches and says nothing. */
    public function test_a_shared_plan_member_is_not_a_balance_mismatch_but_a_course_on_its_own_still_is(): void
    {
        // 8 bought, 5 used (2 + 3): both columns correctly hold the plan's 3, while each course alone reads 8-2 and 8-3.
        [, $math, $english] = $this->sharedPlan(8, 5, 3);
        $math->forceFill(['UsedSessions' => 2])->save();
        $english->forceFill(['UsedSessions' => 3])->save();
        $stopped = $this->course(['PackageID' => $math->PackageID, 'RemainingSessions' => 3, 'Stop' => 1]);
        $this->assertDivergent([], 0);

        $alone = $this->course(['UsedSessions' => 2, 'RemainingSessions' => 5]);
        $this->assertDivergent([(int) $alone->ID], 1);

        // A link to another student's plan is not followed: the course is on its own, so it is still checked.
        $math->forceFill(['StudentID' => $this->newStudent()->id])->save();
        $this->assertDivergent([(int) $math->ID, (int) $alone->ID], 2);
        $this->assertSame(3, (int) $stopped->fresh()->RemainingSessions);
    }

    /** @param list<int> $ids */
    private function assertDivergent(array $ids, int $total): void
    {
        $m = $this->digest->metrics($this->campus->id, false);
        $this->assertSame([$total, count($ids)], [$m['data_quality']['remaining_divergent'], $m['data_quality']['remaining_divergent_reviewable']]);
        $this->assertEqualsCanonicalizing($ids, array_column($this->digest->divergentPeople($this->campus->id), 'student_class_id'));
        $card = collect($m['decision_center']['decisions'])->firstWhere('key', 'ledger_divergent');
        $this->assertSame($ids === [] ? null : count($ids), $card['people_total'] ?? null);
    }

    /** @return array{0: CoursePackage, 1: StudentClass, 2: StudentClass} */
    private function sharedPlan(int $total, int $debits, int $stored): array
    {
        $plan = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '數英共用方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION, 'total_sessions' => $total, 'remaining_sessions' => $total,
            'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $math = $this->course(['PackageID' => $plan->id, 'SubjectID' => 1, 'SessionCount' => $total, 'RemainingSessions' => $stored]);
        $english = $this->course(['PackageID' => $plan->id, 'SubjectID' => 2, 'SessionCount' => $total, 'RemainingSessions' => $stored]);
        $this->debit($math, intdiv($debits, 2));
        $this->debit($english, $debits - intdiv($debits, 2));

        return [$plan, $math, $english];
    }

    private function debit(StudentClass $member, int $lessons): void
    {
        for ($i = 0; $i < $lessons; $i++) {
            PackageSessionLedger::create(['package_id' => $member->PackageID, 'student_class_id' => $member->ID, 'delta' => -1, 'reason' => 'attendance']);
        }
    }

    private function subject(string $name, ?int $campusId): int
    {
        return DB::table('Subject')->insertGetId(['School_id' => 1, 'Grade_no' => 1, 'Subject_Name' => $name, 'CampusID' => $campusId]);
    }

    private function newStudent(): Student
    {
        return Student::create(['name' => '測試學生', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    /** @param array<string, mixed> $overrides */
    private function course(array $overrides): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 1,
            'StartDate' => now()->subMonth()->toDateString(), 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 1, 'Rate' => 500,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 60, 'UsedSessions' => 0, 'ClassType' => 'one_on_one',
        ]);
    }
}
