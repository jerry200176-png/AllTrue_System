<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\Student;
use App\Services\CancelledSessionDebitCensus;
use App\Services\Scheduling\DeductionBasis;
use App\Support\SchedulerEvidence;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #1080 — bug-termination gate. The command must EXIT NON-ZERO when a verified-FIXED bug
 * regresses in the data (here: a leave session that carries a live LearningRecord, the #170
 * reproduction condition), and EXIT ZERO when no enforced condition is violated.
 */
class VerifyBugReproductionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_passes_when_no_enforced_condition_is_violated(): void
    {
        $this->artisan('bugs:verify-reproductions')->assertExitCode(0);
    }

    public function test_1130_empty_breakdown_survives_the_success_summary_without_affecting_health(): void
    {
        $this->assertSame(0, Artisan::call('bugs:verify-reproductions', ['--json' => true]));
        $date = CarbonImmutable::parse('2042-06-05 12:00:00', SchedulerEvidence::TIMEZONE);
        $key = 'bugs-verify-reproductions';
        $output = SchedulerEvidence::outputPath($key, $date);
        $ledger = SchedulerEvidence::ledgerPath($date);
        SchedulerEvidence::ensureDirectories();
        @unlink($ledger);
        try {
            file_put_contents($output, Artisan::output());
            SchedulerEvidence::recordCompletion($key, 'success', $date);
            $job = SchedulerEvidence::summarize($date->toDateString(), $date)['jobs'][$key];
            $this->assertSame('succeeded_with_zero_work', $job['status']);
            $this->assertSame([[
                'repeated_subject' => 0, 'shared_multi_subject' => 0, 'other_multi_subject' => 0, 'unknown_subject' => 0,
            ]], array_column($job['observed_result']['conditions'], 'overlap_counts'));
        } finally {
            @unlink($output);
            @unlink($ledger);
        }
    }

    public function test_canonical_json_fits_failed_evidence_contract_without_changing_failure(): void
    {
        $this->assertSame(0, Artisan::call('bugs:verify-reproductions', ['--json' => true]));
        $raw = Artisan::output();
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        $date = CarbonImmutable::parse('2042-06-04 12:00:00', SchedulerEvidence::TIMEZONE);
        $output = SchedulerEvidence::outputPath('bugs-verify-reproductions', $date);
        $ledger = SchedulerEvidence::ledgerPath($date);
        SchedulerEvidence::ensureDirectories();
        @unlink($ledger);
        try {
            file_put_contents($output, $raw);
            // Even a complete zero-regression result cannot override a failed
            // ledger record (e.g. a command/postlude failure).
            SchedulerEvidence::recordCompletion('bugs-verify-reproductions', 'failed', $date);
            $summary = SchedulerEvidence::summarize($date->toDateString(), $date);
            $job = $summary['jobs']['bugs-verify-reproductions'];
            $this->assertNotNull($job['observed_result']);
            $this->assertSame($decoded['regressed'], $job['observed_result']['regressed']);
            $this->assertSame(array_column($decoded['conditions'], 'key'), array_column($job['observed_result']['conditions'], 'key'));
            $this->assertSame('failed', $job['run_status']);
            $this->assertSame([['active' => 0, 'stopped' => 0]], array_column($job['observed_result']['conditions'], 'unmarked_counts'));
            $this->assertFalse($summary['execution_healthy']);
            $this->assertFalse($job['zero_work']);
            $this->assertSame($raw, file_get_contents($output));
        } finally {
            @unlink($output);
            @unlink($ledger);
        }
    }

    public function test_fails_when_a_fixed_bug_regresses(): void
    {
        $campus = Campus::factory()->create();
        $student = Student::create([
            'name' => '重現閘測試生', 'CampusID' => $campus->getKey(), 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $scId = DB::table('StudentClass')->insertGetId([
            'StudentID' => (int) $student->id, 'GradeID' => 1, 'SubjectID' => 66, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'StartDate' => now(), 'TotalHours' => 8,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
        ]);

        // #170 reproduction: a LEAVE session that still carries a live, non-approved LearningRecord.
        $csId = DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $scId, 'SessionDate' => '2020-01-01', 'StartTime' => '10:00',
            'EndTime' => '12:00', 'Status' => 'leave',
        ]);
        DB::table('LearningRecord')->insert([
            'StudentClassID' => $scId, 'ClassSessionID' => $csId, 'TeacherID' => 1,
            'Content' => '', 'Subject' => '英文', 'SessionDate' => '2020-01-01',
            'StartTime' => '10:00', 'EndTime' => '12:00', 'Status' => 'pending',
        ]);

        $this->artisan('bugs:verify-reproductions')->assertExitCode(1);
    }

    // ---- #4659 root-cause-layer invariants: each flags a seeded bad state, passes a clean one, honours its baseline. ----

    /**
     * @return array<string,mixed> condition row from the command's JSON output
     * @phpstan-impure Runs the command again after every fixture change.
     */
    private function condition(string $key): array
    {
        Artisan::call('bugs:verify-reproductions', ['--json' => true]);
        $json = json_decode(Artisan::output(), true);

        return collect($json['conditions'])->firstWhere('key', $key);
    }

    #[DataProvider('taipeiInstants')]
    public function test_past_unmarked_counts_only_unresolved_earlier_dates_and_separates_stopped_courses(string $instant): void
    {
        Carbon::setTestNow(Carbon::parse($instant, 'Asia/Taipei'));
        $yesterday = now()->subDay()->toDateString();
        $course = $this->course();
        $closed = $this->course(['Stop' => 1]);
        $pending = $this->classSession($course, 'scheduled', $yesterday);
        $old = $this->classSession($closed, 'scheduled', now()->subMonth()->toDateString());
        $this->classSession($course, 'scheduled', now()->toDateString());
        $this->classSession($course, 'scheduled', now()->addDay()->toDateString());
        foreach (['cancelled', 'attended', 'completed', 'leave'] as $ix => $status) {
            $this->classSession($course, $status, now()->subDays(3 + $ix)->toDateString());
        }
        $key = 'past_unmarked_lesson';
        $row = $this->condition($key);
        $this->assertFalse($row['enforced']);
        $this->assertSame(2, $row['count']);
        $this->assertSame('OPEN', $row['state']);
        $this->assertSame(1, $row['detail']['active']);
        $this->assertSame(1, $row['detail']['stopped']);
        $this->assertSame(0, $row['unevaluated']);
        $this->assertSame($row, $this->condition($key));
        $this->assertSame('scheduled', DB::table('ClassSession')->where('id', $pending)->value('Status'));

        \App\Models\StudentSignIn::create([
            'StudentID' => DB::table('StudentClass')->where('ID', $course)->value('StudentID'),
            'StudentClassID' => $course, 'ClassSessionID' => $pending,
            'SignInDT' => $yesterday.' 10:00:00', 'SignOutDT' => $yesterday.' 12:00:00', 'Status' => 'leave', 'SessionDeducted' => false,
        ]);
        $this->assertSame(1, $this->condition($key)['count'], 'an approved leave resolves the mark without a debit');
        DB::table('StudentSingIn')->where('ClassSessionID', $pending)->update(['VoidedAt' => now()]);
        $this->assertSame(2, $this->condition($key)['count'], 'voiding the only evidence places the lesson back in review');
        DB::table('StudentSingIn')->where('ClassSessionID', $pending)->update([
            'VoidedAt' => null, 'Status' => 'attended', 'SessionDeducted' => true,
        ]);
        $post = fn (string $event) => DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $closed, 'class_session_id' => $old, 'event_type' => $event, 'source' => 'attendance',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $post('deduct');
        $this->assertSame('OPEN-CLEARED', $this->condition($key)['state']);
        $post('reverse');
        $this->assertSame(1, $this->condition($key)['detail']['stopped']);
    }

    public function test_other_students_evidence_never_establishes_a_clean_or_actionable_unmarked_count(): void
    {
        $mine = $this->course();
        $other = $this->course();
        $id = $this->classSession($mine, 'scheduled', now()->subDays(3)->toDateString());
        \App\Models\StudentSignIn::create([
            'StudentID' => DB::table('StudentClass')->where('ID', $other)->value('StudentID'),
            'StudentClassID' => $other, 'ClassSessionID' => $id,
            'SignInDT' => now()->subDays(3), 'Status' => 'attended', 'SessionDeducted' => false,
        ]);
        $row = $this->condition('past_unmarked_lesson');
        $this->assertSame('INCOMPLETE', $row['state']);
        $this->assertSame(1, $row['unevaluated']);
        $this->assertSame(0, $row['count']);
        $this->assertSame(['census_error', 'active', 'stopped', 'mismatch_count', 'unevaluated', 'truncated'], array_keys($row['detail']));
    }


    public function test_past_unmarked_scheduler_summary_keeps_valid_totals_only(): void
    {
        $date = CarbonImmutable::parse('2042-06-08 12:00:00', SchedulerEvidence::TIMEZONE);
        $job = 'bugs-verify-reproductions';
        $output = SchedulerEvidence::outputPath($job, $date);
        $ledger = SchedulerEvidence::ledgerPath($date);
        SchedulerEvidence::ensureDirectories();
        @unlink($ledger);
        try {
            $active = $this->course();
            $stopped = $this->course(['Stop' => 1]);
            $this->classSession($active, 'scheduled', '2020-04-01');
            $this->classSession($stopped, 'scheduled', '2020-04-02');
            $this->classSession($stopped, 'scheduled', '2020-04-03');
            $row = $this->condition('past_unmarked_lesson');
            $this->assertSame(3, $row['count']);
            $row['detail']['private_note'] = 'synthetic-private-diagnostic';
            $bad = [
                ['key' => 'package_over_debit'], ['count' => '3'], ['count' => 4], ['census_error' => 1],
                ['truncated' => true], ['detail' => null], ['detail' => ['active' => 3]],
                ['detail' => ['active' => '1', 'stopped' => 2]],
                ['detail' => ['active' => -1, 'stopped' => 4]],
                ['detail' => ['active' => 1, 'stopped' => 2, 'mismatch_count' => 9]],
            ];
            $payload = ['regressed' => 0, 'conditions' => [$row, ...array_map(
                static fn (array $over) => array_replace($row, $over), $bad
            )]];
            file_put_contents($output, json_encode($payload, JSON_THROW_ON_ERROR));
            SchedulerEvidence::recordCompletion($job, 'success', $date);
            $result = SchedulerEvidence::summarize($date->toDateString(), $date)['jobs'][$job]['observed_result'];
            $this->assertSame([['active' => 1, 'stopped' => 2]], array_column($result['conditions'], 'unmarked_counts'));
            $this->assertSame(3, $result['conditions'][0]['count']);
            $this->assertCount(1 + count($bad), $result['conditions']);
            $this->assertStringNotContainsString('synthetic-private-diagnostic', json_encode($result, JSON_THROW_ON_ERROR));
        } finally {
            @unlink($output);
            @unlink($ledger);
        }
    }

    public function test_past_unmarked_unknown_sign_in_owner_cannot_clear_the_lesson(): void
    {
        $course = $this->course();
        $id = $this->classSession($course, 'scheduled', now()->subDay()->toDateString());
        \App\Models\StudentSignIn::create([
            'StudentID' => 0, 'StudentClassID' => null, 'ClassSessionID' => $id,
            'SignInDT' => now()->subDay(), 'SignOutDT' => now()->subDay()->addHours(2), 'Status' => 'leave', 'SessionDeducted' => false,
        ]);
        $key = 'past_unmarked_lesson';
        $row = $this->condition($key);
        $this->assertSame('INCOMPLETE', $row['state']);
        $this->assertSame(1, $row['unevaluated']);
        $this->assertSame(0, $row['count']);

        DB::table('StudentSingIn')->where('ClassSessionID', $id)->update(['VoidedAt' => now()]);
        $this->assertSame(1, $this->condition($key)['count']);
    }

    public function test_past_unmarked_missing_course_or_missing_debit_owner_is_counted_once_per_lesson(): void
    {
        $course = $this->course(['Stop' => 1]);
        $day = now()->subDays(4)->toDateString();
        $id = $this->classSession($course, 'scheduled', $day);
        $missing = $course + 100000;
        $this->assertFalse(DB::table('StudentClass')->where('ID', $missing)->exists());
        \Illuminate\Support\Facades\Schema::withoutForeignKeyConstraints(function () use ($id, $missing, $day): void {
            $this->classSession($missing, 'scheduled', $day);
            $this->classSession($missing, 'scheduled', now()->toDateString());
            $this->classSession($missing, 'cancelled', now()->subDays(6)->toDateString());
            DB::table('session_deduction_ledger')->insert([
                'student_class_id' => $missing, 'class_session_id' => $id, 'event_type' => 'deduct',
                'source' => 'attendance', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $key = 'past_unmarked_lesson';
        $row = $this->condition($key);
        $this->assertSame(2, $row['unevaluated']);
        $this->assertSame('INCOMPLETE', $row['state']);
        $this->assertSame(0, $row['count']);
        $this->assertSame($row, $this->condition($key));
    }

    public function test_past_unmarked_same_student_other_contract_cannot_mask_a_lesson_or_inflate_uncertainty(): void
    {
        $course = $this->course();
        $owner = DB::table('StudentClass')->where('ID', $course)->value('StudentID');
        $other = $this->course(['StudentID' => $owner]);
        $id = $this->classSession($course, 'scheduled', now()->subDays(2)->toDateString());
        $this->classSession($course, 'scheduled', now()->subDay()->toDateString());
        \App\Models\StudentSignIn::create([
            'StudentID' => $owner, 'StudentClassID' => $other, 'ClassSessionID' => $id,
            'SignInDT' => now()->subDays(2), 'SignOutDT' => now()->subDays(2)->addHours(2), 'Status' => 'leave', 'SessionDeducted' => false,
        ]);
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $other, 'class_session_id' => $id, 'event_type' => 'deduct',
            'source' => 'attendance', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = $this->condition('past_unmarked_lesson');
        $this->assertSame(1, $row['unevaluated']);
        $this->assertSame(1, $row['count']);
        $this->assertSame(1, $row['detail']['active']);
    }

    public function test_past_unmarked_failed_read_is_incomplete_and_does_not_disclose_diagnostics(): void
    {
        $this->app->bind(\App\Services\Scheduling\PastUnmarkedLessonCensus::class, static function () {
            throw new \RuntimeException('synthetic-private-diagnostic');
        });
        $row = $this->condition('past_unmarked_lesson');
        $this->assertSame(1, $row['census_error']);
        $this->assertSame('INCOMPLETE', $row['state']);
        $this->assertStringNotContainsString('synthetic-private-diagnostic', Artisan::output());
    }

    public function test_past_unmarked_orphaned_campus_requires_review_not_a_false_zero(): void
    {
        $course = $this->course();
        DB::table('Student')->where('id', DB::table('StudentClass')->where('ID', $course)->value('StudentID'))
            ->update(['CampusID' => 0]);
        $this->classSession($course, 'scheduled', now()->subDay()->toDateString());
        $row = $this->condition('past_unmarked_lesson');
        $this->assertSame(1, $row['unevaluated']);
        $this->assertSame('INCOMPLETE', $row['state']);
        $this->assertSame(0, $row['count']);
    }

    public function test_6590_taught_session_end_not_after_start_counts_only_taught_lessons_with_bad_times(): void
    {
        $key = 'taught_session_end_not_after_start';
        $sc = $this->course();
        $row = ['StudentClassID' => $sc, 'SessionDate' => '2026-12-01'];
        DB::table('ClassSession')->insert($row + ['StartTime' => '10:00', 'EndTime' => '12:00', 'Status' => 'attended']);
        $this->assertSame(0, $this->condition($key)['count'], 'a normal lesson is clean');

        DB::table('ClassSession')->insert($row + ['StartTime' => '10:00:00', 'EndTime' => '09:00:00', 'Status' => 'attended']);
        DB::table('ClassSession')->insert($row + ['StartTime' => '14:00', 'EndTime' => '14:00', 'Status' => 'completed']);
        // Not taught: a cancelled lesson with the same bad times is ignored.
        DB::table('ClassSession')->insert($row + ['StartTime' => '16:00', 'EndTime' => '15:00', 'Status' => 'cancelled']);
        $result = $this->condition($key);
        $this->assertSame(2, $result['count']);
        $this->assertFalse($result['enforced']);
    }

    public function test_6590_taught_session_over_five_hours_counts_only_taught_long_lessons(): void
    {
        $key = 'taught_session_over_five_hours';
        $row = ['StudentClassID' => $this->course(), 'SessionDate' => '2026-12-01'];
        DB::table('ClassSession')->insert($row + ['StartTime' => '10:00', 'EndTime' => '15:00', 'Status' => 'attended']); // exactly 5h is fine
        DB::table('ClassSession')->insert($row + ['StartTime' => '10:00', 'EndTime' => '09:00', 'Status' => 'attended']); // other check's case
        DB::table('ClassSession')->insert($row + ['StartTime' => '10:00', 'EndTime' => '16:00', 'Status' => 'scheduled']); // not taught
        $this->assertSame(0, $this->condition($key)['count']);

        DB::table('ClassSession')->insert($row + ['StartTime' => '09:00:00', 'EndTime' => '15:30:00', 'Status' => 'completed']);
        DB::table('ClassSession')->insert($row + ['StartTime' => '08:00', 'EndTime' => '20:00', 'Status' => 'late']);
        $result = $this->condition($key);
        $this->assertSame(2, $result['count']);
        $this->assertFalse($result['enforced']);
    }

    public function test_6576_used_up_contract_with_future_lesson_counts_open_count_contracts_and_used_up_plans(): void
    {
        $key = 'used_up_contract_with_future_lesson';
        $usedUp = ['SessionCount' => 12, 'UsedSessions' => 12, 'RemainingSessions' => 0];
        $future = now()->addDays(3)->toDateString();
        $this->classSession($this->course(['UsedSessions' => 11, 'RemainingSessions' => 1] + $usedUp), 'scheduled', $future);
        $this->classSession($this->course($usedUp), 'scheduled'); // a past lesson nobody marked
        $this->classSession($this->course($usedUp), 'cancelled', $future);
        $this->classSession($this->course(['Stop' => 1] + $usedUp), 'scheduled', $future);
        $this->classSession($this->course(['ScheduleMode' => 'date'] + $usedUp), 'scheduled', $future);
        $this->classSession($this->course(['PackageID' => $this->package()] + $usedUp), 'scheduled', $future);
        $this->assertSame(0, $this->condition($key)['count']);

        $hit = $this->course($usedUp);
        $this->classSession($hit, 'scheduled', $future);
        $this->classSession($hit, 'scheduled', now()->addDays(10)->toDateString());
        $result = $this->condition($key);
        $this->assertSame(1, $result['count'], 'one contract, however many extra lessons');

        // All 3 lessons taught, but the stored counter still says 1 left: the state that got the lesson planned.
        $behind = $this->course(['SessionCount' => 3, 'UsedSessions' => 2, 'RemainingSessions' => 1]);
        foreach (['2020-01-01', '2020-01-08', '2020-01-15'] as $taught) {
            $this->classSession($behind, 'attended', $taught);
        }
        $this->classSession($behind, 'scheduled', $future);
        $result = $this->condition($key);
        $this->assertSame([2, 1], [$result['count'], $result['detail']['counter_behind']]);

        // 2 bought: one taught lesson without a sign-in, one debit without a lesson, and a third lesson still coming.
        foreach (['sign-in', 'ledger'] as $i => $source) {
            $mixed = $this->course(['SessionCount' => 2, 'UsedSessions' => 1, 'RemainingSessions' => 1]);
            $this->classSession($mixed, 'attended');
            $this->classSession($mixed, 'scheduled', $future);
            $source === 'ledger'
                ? DB::table('session_deduction_ledger')->insert(['student_class_id' => $mixed, 'event_type' => 'deduct',
                    'source' => 'attendance', 'created_at' => now(), 'updated_at' => now()])
                : \App\Models\StudentSignIn::create(['StudentID' => DB::table('StudentClass')->where('ID', $mixed)->value('StudentID'),
                    'StudentClassID' => $mixed, 'SignInDT' => '2020-01-09 10:00:00', 'Status' => 'attended', 'SessionDeducted' => true]);
            $result = $this->condition($key);
            $this->assertSame([3 + $i, 2 + $i], [$result['count'], $result['detail']['counter_behind']], $source);
        }

        // #6627: a shared plan by its own balance. planMember() debits one lesson, so a plan of 1 is used up and a plan of 2 is not.
        $this->classSession($this->planMember($usedUp, ['total_sessions' => 2]), 'scheduled', $future);
        $this->assertSame([4, 0], [$this->condition($key)['count'], $this->condition($key)['detail']['shared_plans']]);
        $this->classSession($this->planMember(['SessionCount' => 12, 'UsedSessions' => 0, 'RemainingSessions' => 12], ['total_sessions' => 1]), 'scheduled', $future);
        $result = $this->condition($key);
        $this->assertSame([5, 1], [$result['count'], $result['detail']['shared_plans']]);
        $this->assertFalse($result['enforced']);
    }

    public function test_6612_single_contract_balance_vs_recount_counts_known_differences_only(): void
    {
        $key = 'single_contract_balance_vs_recount';
        $taught = function (array $over, int $lessons): int {
            $sc = $this->course($over + ['SessionCount' => 8]);
            foreach (range(1, $lessons) as $day) {
                $this->classSession($sc, 'attended', "2020-01-0{$day}");
            }

            return $sc;
        };
        $taught(['RemainingSessions' => 6], 2);
        $taught(['SessionCount' => 2, 'RemainingSessions' => 0], 2);      // a true 0 that is right
        $taught(['RemainingSessions' => 1, 'Stop' => 1], 2);              // closed
        $taught(['RemainingSessions' => 1, 'ScheduleMode' => 'date'], 2); // monthly: buys no lessons
        $this->planMember(['SessionCount' => 8, 'RemainingSessions' => 1]);
        $row = $this->condition($key);
        $this->assertSame([0, 2, 0, 'OPEN-CLEARED'], [$row['count'], $row['detail']['checked'], $row['unevaluated'], $row['state']]);

        // Explicit null: not known. Were it read as 0, the 6 left by the recount would make it a difference.
        $taught(['RemainingSessions' => null], 2);
        $row = $this->condition($key);
        $this->assertSame([0, 1, 'INCOMPLETE'], [$row['count'], $row['unevaluated'], $row['state']]);

        $taught(['RemainingSessions' => 0], 2);                    // a true 0 that is wrong: 6 left by the records
        $taught(['RemainingSessions' => 7], 2);                    // one lesson behind
        // A link to a plan of another student is not followed, so the contract's own number is what screens show.
        $taught(['RemainingSessions' => 5, 'PackageID' => $this->package()], 2);
        $row = $this->condition($key);
        $this->assertSame([3, false, 'OPEN'], [$row['count'], $row['enforced'], $row['state']]);
        $this->assertSame(
            ['census_error' => 0, 'mismatch_count' => 3, 'unevaluated' => 1, 'truncated' => false, 'checked' => 6, 'stored_above' => 1, 'stored_below' => 2],
            $row['detail']
        );
    }

    public function test_6612_plan_member_balance_vs_plan_counts_filled_columns_that_differ_only(): void
    {
        $key = 'plan_member_balance_vs_plan';
        $this->planMember(['RemainingSessions' => 9]);                        // 10 bought, 1 used: a copy of the plan
        $this->planMember(['RemainingSessions' => null]);                     // explicit null: carries no number of its own
        $this->planMember(['RemainingSessions' => 0], ['total_sessions' => 1]); // a true 0, and the plan has 0 left
        $this->planMember(['RemainingSessions' => 4, 'Stop' => 1]);           // closed
        $this->planMember(['RemainingSessions' => 4], ['billing_mode' => 'date']); // a monthly plan shares no lessons
        $this->course(['SessionCount' => 8, 'RemainingSessions' => 4]);       // in no plan
        $this->course(['SessionCount' => 8, 'RemainingSessions' => 4, 'PackageID' => $this->package()]); // another student's plan
        $row = $this->condition($key);
        $this->assertSame([0, 0, 'OPEN-CLEARED'], [$row['count'], $row['unevaluated'], $row['state']]);

        $this->planMember(['RemainingSessions' => 0]);                 // a true 0 while the plan has 9 left
        $this->planMember(['RemainingSessions' => 4]);                 // the subject's own number
        $row = $this->condition($key);
        $this->assertSame([2, false, 'OPEN'], [$row['count'], $row['enforced'], $row['state']]);
        $this->assertSame(
            ['census_error' => 0, 'mismatch_count' => 2, 'unevaluated' => 0, 'truncated' => false, 'checked' => 5, 'empty' => 1, 'same_as_plan' => 2],
            $row['detail']
        );
    }

    /** A contract in its own student's lesson-count plan (10 bought unless given), with one lesson debited from the plan. */
    private function planMember(array $over, array $plan = []): int
    {
        $sc = $this->course($over);
        $student = Student::findOrFail(DB::table('StudentClass')->where('ID', $sc)->value('StudentID'));
        $pkg = $this->package();
        DB::table('course_packages')->where('id', $pkg)->update($plan + ['student_id' => $student->id, 'campus_id' => $student->CampusID, 'billing_mode' => 'count']);
        DB::table('StudentClass')->where('ID', $sc)->update(['PackageID' => $pkg]);
        $this->packageDebit($pkg, $sc, null, 'attendance');

        return $sc;
    }

    public function test_6590_cancelled_session_with_net_debit_counts_distinct_cancelled_lessons_still_debited(): void
    {
        $key = 'cancelled_session_with_net_debit';
        $pkg = $this->package();
        $sc = $this->course(['PackageID' => $pkg, 'SessionDuration' => 60]);

        $attended = $this->classSession($sc, 'attended');
        $this->packageDebit($pkg, $sc, $attended, 'attendance');
        $this->courseEvent($sc, $attended, 'deduct');
        $leave = $this->classSession($sc, 'leave');
        $this->packageDebit($pkg, $sc, $leave, 'attendance');
        $this->courseEvent($sc, $leave, 'deduct');
        $this->assertSame(0, $this->condition($key)['count'], 'taught and leave lessons are not counted');

        $reversed = $this->classSession($sc, 'cancelled');
        $this->packageDebit($pkg, $sc, $reversed, 'attendance');
        DB::table('package_session_ledger')->insert([
            'package_id' => $pkg, 'student_class_id' => $sc, 'class_session_id' => $reversed, 'delta' => 1,
            'reason' => 'reverse', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->courseEvent($sc, $reversed, 'deduct', 90);
        $this->courseEvent($sc, $reversed, 'reverse', 90);
        $this->assertSame(0, $this->condition($key)['count'], 'fully reversed on both ledgers is clean');

        $packageOnly = $this->classSession($sc, 'cancelled');
        $this->packageDebit($pkg, $sc, $packageOnly, 'attendance');
        $this->assertSame(1, $this->condition($key)['count'], 'package-only debit');

        $courseOnly = $this->classSession($sc, 'cancelled');
        $this->courseEvent($sc, $courseOnly, 'deduct');
        $this->assertSame(2, $this->condition($key)['count'], 'course-only debit (no minutes, event count)');

        $both = $this->classSession($sc, 'cancelled');
        $this->packageDebit($pkg, $sc, $both, 'attendance');
        $this->courseEvent($sc, $both, 'deduct');
        $this->assertSame(3, $this->condition($key)['count'], 'one lesson debited on both ledgers counts once');

        $partial = $this->classSession($sc, 'cancelled');
        $this->courseEvent($sc, $partial, 'deduct', 90);
        $this->courseEvent($sc, $partial, 'reverse', 30);
        $this->assertSame(4, $this->condition($key)['count'], 'a partly reversed deduction (60 minutes left) still counts');

        // One whole 60-minute lesson minus a 30-minute reversal still leaves 30 minutes.
        $mixed = $this->classSession($sc, 'cancelled');
        $this->courseEvent($sc, $mixed, 'deduct');
        $this->courseEvent($sc, $mixed, 'reverse', 30);
        $result = $this->condition($key);
        $this->assertSame(5, $result['count'], 'a partial minute reversal cannot clear a whole lesson');
        $this->assertFalse($result['enforced']);
    }

    private function courseEvent(int $course, int $lesson, string $event, ?int $minutes = null): void
    {
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $course, 'class_session_id' => $lesson,
            'event_type' => $event, 'source' => 'attendance', 'minutes' => $minutes,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_cancelled_debit_uses_the_ledger_courses_billing_unit_and_keeps_contracts_separate(): void
    {
        $key = 'cancelled_session_with_net_debit';
        $fixed = $this->course(['SessionDuration' => 90]);
        $actual = $this->course([
            'SessionDuration' => 60, 'standard_lesson_minutes' => 120,
            'deduction_basis' => DeductionBasis::ACTUAL_DURATION,
        ]);
        config(['perfflags.actual_duration_deduction_enabled' => true]);

        // After a move, offsetting postings on the new course must not hide a debit on the old one.
        $moved = $this->classSession($fixed, 'cancelled');
        $this->courseEvent($actual, $moved, 'deduct', null);
        $this->courseEvent($actual, $moved, 'reverse', 90);
        $this->courseEvent($fixed, $moved, 'reverse', null);
        $this->assertSame(1, $this->condition($key)['count'], '120 - 90 remains on the old course');
        config(['perfflags.actual_duration_deduction_enabled' => false]);
        $this->assertSame(0, $this->condition($key)['count'], 'flag off uses the ledger course duration (60)');
        config(['perfflags.actual_duration_deduction_enabled' => true]);
        $this->courseEvent($actual, $moved, 'reverse', 30);

        $even = $this->classSession($fixed, 'cancelled');
        $this->courseEvent($fixed, $even, 'deduct', null);
        $this->courseEvent($fixed, $even, 'reverse', 90);
        $whole = $this->classSession($fixed, 'cancelled');
        $this->courseEvent($fixed, $whole, 'deduct', null);
        $this->courseEvent($fixed, $whole, 'reverse', null);
        $this->assertSame(0, $this->condition($key)['count'], 'full and split reversals both clear');

        $long = $this->classSession($fixed, 'cancelled');
        $this->courseEvent($fixed, $long, 'deduct', 120);
        $this->courseEvent($fixed, $long, 'reverse', null);
        $this->assertSame(1, $this->condition($key)['count'], '120 minutes minus one 90 minute unit');
        $this->courseEvent($fixed, $long, 'reverse', 30);
        $this->assertSame(0, $this->condition($key)['count']);
    }

    public function test_cancelled_mixed_debit_needing_a_missing_contract_is_unknown_unless_another_ledger_proves_it(): void
    {
        $key = 'cancelled_session_with_net_debit';
        $package = $this->package();
        $course = $this->course(['PackageID' => $package]);
        $missing = (int) DB::table('StudentClass')->max('ID') + 1;
        $lesson = $this->classSession($course, 'cancelled');
        $this->courseEvent($missing, $lesson, 'deduct', null);
        $this->courseEvent($missing, $lesson, 'reverse', 30);
        $row = $this->condition($key);
        $this->assertSame([0, 1, 0, 'INCOMPLETE', false], [
            $row['count'], $row['unevaluated'], $row['census_error'], $row['state'], $row['enforced'],
        ]);

        $this->packageDebit($package, $course, $lesson, 'attendance');
        $row = $this->condition($key);
        $this->assertSame([1, 0, 'OPEN'], [$row['count'], $row['unevaluated'], $row['state']]);
        $this->assertSame(['census_error', 'mismatch_count', 'unevaluated', 'truncated'], array_keys($row['detail']));
    }

    public function test_cancelled_mixed_units_without_recorded_duration_stay_unknown_in_both_directions(): void
    {
        $package = $this->package();
        $fixed = $this->course(['SessionDuration' => null, 'PackageID' => $package]);
        $a = $this->classSession($fixed, 'cancelled');
        $this->courseEvent($fixed, $a, 'deduct');
        $this->courseEvent($fixed, $a, 'reverse', 60);
        $other = $this->course(['SessionDuration' => 0]);
        $b = $this->classSession($other, 'cancelled');
        $this->courseEvent($other, $b, 'deduct', 90);
        $this->courseEvent($other, $b, 'reverse');

        $row = $this->condition('cancelled_session_with_net_debit');
        $this->assertSame([0, 2, 'INCOMPLETE'], [$row['count'], $row['unevaluated'], $row['state']]);

        // The same missing units do not stop a positive balance that needs no conversion.
        $this->courseEvent($fixed, $this->classSession($fixed, 'cancelled', '2020-01-02'), 'deduct');
        $this->courseEvent($other, $this->classSession($other, 'cancelled', '2020-01-02'), 'deduct', 45);
        $this->packageDebit($package, $fixed, $a, 'attendance');
        $this->assertSame(['mismatch_count' => 3, 'unevaluated' => 1, 'truncated' => false],
            (new CancelledSessionDebitCensus())->run());
    }

    public function test_cancelled_mixed_units_can_use_an_active_standard_even_without_session_duration(): void
    {
        $course = $this->course([
            'SessionDuration' => null, 'standard_lesson_minutes' => 90,
            'deduction_basis' => DeductionBasis::ACTUAL_DURATION,
        ]);
        $lesson = $this->classSession($course, 'cancelled');
        $this->courseEvent($course, $lesson, 'deduct');
        $this->courseEvent($course, $lesson, 'reverse', 60);
        $census = new CancelledSessionDebitCensus();

        config(['perfflags.actual_duration_deduction_enabled' => false]);
        $this->assertSame(['mismatch_count' => 0, 'unevaluated' => 1, 'truncated' => false], $census->run());
        config(['perfflags.actual_duration_deduction_enabled' => true]);
        $this->assertSame(['mismatch_count' => 1, 'unevaluated' => 0, 'truncated' => false], $census->run());
        $this->courseEvent($course, $lesson, 'reverse', 30);
        $this->assertSame(['mismatch_count' => 0, 'unevaluated' => 0, 'truncated' => false], $census->run());
    }

    public function test_cancelled_debit_reads_mixed_courses_in_one_query_and_emits_totals_only(): void
    {
        foreach ([45, 60, 90] as $duration) {
            $course = $this->course(['SessionDuration' => $duration]);
            $lesson = $this->classSession($course, 'cancelled');
            $this->courseEvent($course, $lesson, 'deduct', null);
            $this->courseEvent($course, $lesson, 'reverse', 60);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $totals = (new CancelledSessionDebitCensus())->run();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(1, $queries);
        $this->assertStringStartsWith('SELECT ', ltrim($queries[0]['query']));
        $this->assertSame(['mismatch_count' => 1, 'unevaluated' => 0, 'truncated' => false], $totals);
    }

    public function test_6590_invoice_net_payment_out_of_range_flags_overpaid_and_negative_live_bills_only(): void
    {
        $key = 'invoice_net_payment_out_of_range';
        $sc = $this->course();
        $studentId = (int) DB::table('StudentClass')->where('ID', $sc)->value('StudentID');
        $bill = fn (string $status = 'unpaid'): int => DB::table('Invoice')->insertGetId([
            'StudentID' => $studentId, 'StudentClassID' => $sc, 'IssueDate' => '2026-12-01', 'TotalAmount' => 1000,
            'PaidAmount' => 0, 'Status' => $status, 'Note' => '', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $pay = fn (int $inv, int $amount, string $method = 'cash') => DB::table('Payment')->insert([
            'InvoiceID' => $inv, 'Amount' => $amount, 'Method' => $method, 'PaidAt' => now(), 'Note' => '',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $ok = $bill();
        $pay($ok, 1000);
        $pay($bill(), 600);
        $pay($bill(), 1000);
        $reversed = $bill();
        $pay($reversed, 1000);
        $pay($reversed, -1000);
        $this->assertSame(0, $this->condition($key)['count'], 'exact, partial, reversed-to-zero-or-above-zero are clean');

        $over = $bill();
        $pay($over, 1000);
        $pay($over, 500);
        $neg = $bill();
        $pay($neg, 200);
        $pay($neg, -700);
        // Legacy positive row with Method=void is a reversal: +1000 cash, +1000 void nets to 0 (clean, not 2000).
        $legacyVoid = $bill();
        $pay($legacyVoid, 1000);
        $pay($legacyVoid, 1000, 'void');
        // A lone positive void row is -500 (flagged, not +500); transfer_out negative is a reversal too.
        $loneVoid = $bill();
        $pay($loneVoid, 500, 'void');
        $transfer = $bill();
        $pay($transfer, 1000, 'transfer_in');
        $pay($transfer, -400, 'transfer_out');
        $void = $bill('void');
        $pay($void, 5000);
        $result = $this->condition($key);
        $this->assertSame(3, $result['count'], 'overpaid, negative and lone void-method row count; a void bill and a legacy void pair are not');
        $this->assertFalse($result['enforced']);
    }

    public function test_6590_count_bill_total_vs_contract_charge_flags_only_single_live_header_only_underpaid_mismatches(): void
    {
        $key = 'count_bill_total_vs_contract_charge';
        $bill = function (int $sc, float $total, string $status = 'unpaid', float $cachedPaid = 0, ?int $studentId = null): int {
            return DB::table('Invoice')->insertGetId([
                'StudentID' => $studentId ?? (int) DB::table('StudentClass')->where('ID', $sc)->value('StudentID'),
                'StudentClassID' => $sc, 'IssueDate' => '2026-12-01', 'TotalAmount' => $total,
                'PaidAmount' => $cachedPaid, 'Status' => $status, 'ScheduleModeAtIssue' => 'count',
                'Note' => '', 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $pay = fn (int $inv, float $amount, string $method = 'cash') => DB::table('Payment')->insert([
            'InvoiceID' => $inv, 'Amount' => $amount, 'Method' => $method, 'PaidAt' => now(),
            'Note' => '', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // 1. Clean: matching amount, fully paid mismatch, monthly, package, tutoring, waived, refunded, void/cancelled/estimate.
        $bill($this->course(['Charge' => 8000]), 8000);
        $paidMismatch = $bill($this->course(['Charge' => 8000]), 9600, 'paid', 9600);
        $pay($paidMismatch, 9600);
        $bill($this->course(['Charge' => 8000, 'ScheduleMode' => 'date']), 9600);
        $bill($this->course(['Charge' => 8000, 'PackageID' => $this->package()]), 9600);
        $bill($this->course(['Charge' => 8000, 'ClassType' => 'tutoring']), 9600);
        $bill($this->course(['Charge' => 8000, 'closed_reason' => 'waived']), 9600);
        $bill($this->course(['Charge' => 8000, 'closed_reason' => 'refunded']), 9600);
        $bill($this->course(['Charge' => 8000]), 9600, 'void');
        $bill($this->course(['Charge' => 8000]), 9600, 'cancelled');
        $bill($this->course(['Charge' => 8000]), 9600, 'estimate');
        $bill($this->course(['Charge' => 0]), 9600);
        $bill($this->course(['Charge' => 8000]), 0);

        // 2. Clean: invoice has line items, or SAME student has a second live bill (header or line item).
        $withLines = $bill($this->course(['Charge' => 8000]), 9600);
        DB::table('InvoiceItem')->insert(['InvoiceID' => $withLines, 'StudentClassID' => null, 'Description' => 'line', 'Amount' => 9600, 'created_at' => now(), 'updated_at' => now()]);
        $splitHeader = $this->course(['Charge' => 8000]);
        $bill($splitHeader, 4000);
        $bill($splitHeader, 4000);
        $splitByLine = $this->course(['Charge' => 8000]);
        $sameStudentId = (int) DB::table('StudentClass')->where('ID', $splitByLine)->value('StudentID');
        $bill($splitByLine, 4000);
        $sameStudentOtherBill = $bill($this->course(['StudentID' => $sameStudentId, 'Charge' => 5000]), 5000);
        DB::table('InvoiceItem')->insert(['InvoiceID' => $sameStudentOtherBill, 'StudentClassID' => $splitByLine, 'Description' => 'shared', 'Amount' => 4000, 'created_at' => now(), 'updated_at' => now()]);
        // Foreign student's mislinked header bill on our course must NOT fabricate a mismatch for our course.
        $foreignStudentCourse = $this->course(['Charge' => 5000]);
        $foreignStudentId = (int) DB::table('StudentClass')->where('ID', $foreignStudentCourse)->value('StudentID');
        $bill($this->course(['Charge' => 8000]), 9600, 'unpaid', 0, $foreignStudentId);
        $this->assertSame(0, $this->condition($key)['count'], 'non-qualifying bills, same-student multi-bill courses, and foreign-owner headers must not count');

        // 3. Flagged: higher unpaid, lower partial, reversed payment (despite cached paid status), 1 live + 1 voided sibling,
        //    and real mismatches that a foreign student's mislinked header or line bill must NOT suppress.
        $bill($this->course(['Charge' => 8000]), 9600);
        $lower = $bill($this->course(['Charge' => 8000]), 6000, 'partial', 2000);
        $pay($lower, 2000);
        $reversed = $bill($this->course(['Charge' => 8000]), 9600, 'paid', 9600);
        $pay($reversed, 9600);
        $pay($reversed, -9600);
        $withVoidSibling = $this->course(['Charge' => 8000]);
        $bill($withVoidSibling, 8000, 'void');
        $bill($withVoidSibling, 9000, 'unpaid');
        $withForeignHeader = $this->course(['Charge' => 8000]);
        $bill($withForeignHeader, 9000, 'unpaid');
        $bill($withForeignHeader, 8000, 'unpaid', 0, $foreignStudentId);
        $withForeignLine = $this->course(['Charge' => 8000]);
        $bill($withForeignLine, 4000, 'unpaid');
        $foreignLineBill = $bill($foreignStudentCourse, 5000, 'unpaid');
        DB::table('InvoiceItem')->insert(['InvoiceID' => $foreignLineBill, 'StudentClassID' => $withForeignLine, 'Description' => 'foreign-line', 'Amount' => 4000, 'created_at' => now(), 'updated_at' => now()]);

        $result = $this->condition($key);
        $this->assertSame([6, false, 'OPEN'], [$result['count'], $result['enforced'], $result['state']]);
    }

    public function test_6590_taught_session_without_sign_in_ignores_voided_recent_and_untaught(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 00:30:00', 'Asia/Taipei')); // today = 12-10, cut-off: before 12-08
        $key = 'taught_session_without_sign_in';
        $sc = $this->course();
        $row = ['StudentClassID' => $sc, 'StartTime' => '10:00', 'EndTime' => '11:00'];
        $session = fn (string $date, string $status) => DB::table('ClassSession')->insertGetId($row + ['SessionDate' => $date, 'Status' => $status]);
        $signIn = fn (int $sessionId, ?string $voided) => DB::table('StudentSingIn')->insert([
            'StudentID' => 1, 'ClassSessionID' => $sessionId, 'SignInDT' => '2026-12-05 10:00:00', 'VoidedAt' => $voided,
        ]);

        $signIn($session('2026-12-05', 'attended'), null);
        $this->assertSame(0, $this->condition($key)['count'], 'a lesson with a live sign-in is clean');

        $session('2026-12-06', 'attended');                        // no sign-in
        $signIn($session('2026-12-07', 'completed'), '2026-12-08 00:00:00'); // only a voided sign-in
        $this->assertSame(2, $this->condition($key)['count']);

        $session('2026-12-07', 'late');                            // late is a taught status
        $session('2026-12-01', 'attended');                        // lower date boundary is inclusive
        $this->assertSame(4, $this->condition($key)['count']);

        // Ignored: cancelled, before 12-01, exactly 2 days ago (12-08), 1 day ago, today.
        $session('2026-12-05', 'cancelled');
        $session('2026-11-30', 'attended');
        $session('2026-12-08', 'attended');
        $session('2026-12-09', 'attended');
        $session('2026-12-10', 'attended');
        $result = $this->condition($key);
        $this->assertSame(4, $result['count']);
        $this->assertFalse($result['enforced']);

        // One day later, the 12-08 lesson is 3 days old and is counted.
        Carbon::setTestNow(Carbon::parse('2026-12-11 00:30:00', 'Asia/Taipei'));
        $this->assertSame(5, $this->condition($key)['count']);
    }

    private function course(array $over = []): int
    {
        static $n = 0;
        $student = Student::create([
            'name' => 'inv' . ++$n, 'CampusID' => Campus::factory()->create()->getKey(), 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);

        return DB::table('StudentClass')->insertGetId($over + [
            'StudentID' => (int) $student->id, 'GradeID' => 1, 'SubjectID' => 66, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'StartDate' => now(), 'TotalHours' => 8,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
        ]);
    }

    private function classSession(int $scId, string $status, string $date = '2020-01-01'): int
    {
        return DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $scId, 'SessionDate' => $date, 'StartTime' => '10:00', 'EndTime' => '12:00', 'Status' => $status,
        ]);
    }

    private function package(): int
    {
        return DB::table('course_packages')->insertGetId([
            'student_id' => 1, 'campus_id' => 1, 'name' => 'p', 'total_sessions' => 10, 'class_type' => 'one_on_one',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function packageDebit(int $pkg, int $scId, ?int $sessionId, string $reason): void
    {
        DB::table('package_session_ledger')->insert([
            'package_id' => $pkg, 'student_class_id' => $scId, 'class_session_id' => $sessionId, 'delta' => -1,
            'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * "Today"/"now" in the conditions come from the app clock (Asia/Taipei), not MySQL CURDATE()/NOW() (DB session
     * timezone, UTC in CI). 00:30 Taipei is 16:30 UTC the day before: the window where the two calendars disagree.
     *
     * @return array<string,array{0:string}>
     */
    public static function taipeiInstants(): array
    {
        return [
            'just after Taipei midnight (UTC is still the day before)' => ['2026-11-14 00:30:00'],
            'Taipei noon (UTC same day)' => ['2026-11-14 12:00:00'],
        ];
    }

    /**
     * in-app #530 / #4991: a shared-pool member whose weekly lessons stopped while the pool still has lessons.
     */
    #[DataProvider('taipeiInstants')]
    public function test_shared_pool_member_generation_stopped_counts_only_starved_running_members(string $taipeiNow = '2026-11-14 00:30:00'): void
    {
        Carbon::setTestNow(Carbon::parse($taipeiNow, 'Asia/Taipei'));
        $key = 'shared_pool_member_generation_stopped';
        $pkg = $this->package(); // 10 bought, count mode
        $starved = $this->course(['PackageID' => $pkg]);
        $sibling = $this->course(['PackageID' => $pkg]);
        $yesterday = now()->subDay()->toDateString();
        $this->packageDebit($pkg, $starved, $this->classSession($starved, 'attended', $yesterday), 'attendance');
        $this->classSession($sibling, 'attended', $yesterday);
        $this->classSession($sibling, 'scheduled', now()->addDays(3)->toDateString());

        $row = $this->condition($key);
        $this->assertSame(1, $row['count'], 'only the member with no upcoming lesson is counted');
        $this->assertFalse($row['enforced']);
        $this->assertSame('OPEN', $row['state']);

        // An upcoming lesson clears it; a cancelled one does not count as upcoming.
        $upcoming = $this->classSession($starved, 'scheduled', now()->addDays(2)->toDateString());
        $this->assertSame(0, $this->condition($key)['count']);
        DB::table('ClassSession')->where('id', $upcoming)->update(['Status' => 'cancelled']);
        $this->assertSame(1, $this->condition($key)['count']);

        // Expected stops are not counted: a pool with nothing left (renewal), a hand-booked member, a lone member.
        DB::table('course_packages')->where('id', $pkg)->update(['total_sessions' => 1]);
        $this->assertSame(0, $this->condition($key)['count']);
        DB::table('course_packages')->where('id', $pkg)->update(['total_sessions' => 10]);
        DB::table('StudentClass')->where('ID', $starved)->update(['scheduling_policy' => 'manual_occurrence']);
        $this->assertSame(0, $this->condition($key)['count']);
        DB::table('StudentClass')->where('ID', $starved)->update(['scheduling_policy' => 'auto_recurrence']);
        DB::table('StudentClass')->where('ID', $sibling)->update(['Stop' => 1]);
        $this->assertSame(0, $this->condition($key)['count']);
    }

    #[DataProvider('taipeiInstants')]
    public function test_stranded_prepaid_course_uses_the_app_calendar_day(string $taipeiNow): void
    {
        Carbon::setTestNow(Carbon::parse($taipeiNow, 'Asia/Taipei'));
        $key = 'stranded_prepaid_course';
        $stranded = $this->course(['RemainingSessions' => 3]);
        $this->classSession($stranded, 'attended', now()->subDay()->toDateString()); // yesterday (Taipei): not upcoming
        $running = $this->course(['RemainingSessions' => 3]);
        $this->classSession($running, 'scheduled', now()->toDateString()); // today (Taipei): still upcoming

        $this->assertSame(1, $this->condition($key)['count']);
    }

    #[DataProvider('taipeiInstants')]
    public function test_attended_session_without_learning_record_uses_the_app_clock_for_started(string $taipeiNow): void
    {
        Carbon::setTestNow(Carbon::parse($taipeiNow, 'Asia/Taipei'));
        $key = 'attended_session_without_learning_record';
        $before = $this->condition($key)['count'];
        $today = now()->toDateString();
        $started = $this->course();
        $notYet = $this->course();
        // 00:10 has started at both instants; 23:00 has not started at either.
        DB::table('ClassSession')->insert([
            'StudentClassID' => $started, 'SessionDate' => $today, 'StartTime' => '00:10', 'EndTime' => '00:20', 'Status' => 'attended',
        ]);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $notYet, 'SessionDate' => $today, 'StartTime' => '23:00', 'EndTime' => '23:30', 'Status' => 'attended',
        ]);

        $this->assertSame($before + 1, $this->condition($key)['count']);
    }

    /**
     * #4991 line 3: an upcoming live lesson of a usage-locked running course blocks a slot no one can teach.
     */
    #[DataProvider('taipeiInstants')]
    public function test_seat_held_by_finished_contract_counts_only_live_upcoming_lessons_of_locked_running_courses(string $taipeiNow): void
    {
        Carbon::setTestNow(Carbon::parse($taipeiNow, 'Asia/Taipei'));
        $key = 'seat_held_by_finished_contract';
        $today = now()->toDateString();
        $closed = $this->course(['closed_reason' => 'refunded']);
        $locked = $this->course(['settlement_locked_at' => now()]);
        $this->classSession($closed, 'scheduled', $today); // today (Taipei) is still upcoming
        $this->classSession($locked, 'scheduled', now()->addDays(3)->toDateString());

        $row = $this->condition($key);
        $this->assertSame(2, $row['count']);
        $this->assertFalse($row['enforced']);
        $this->assertSame('OPEN', $row['state']);

        // Not counted: a past lesson, a lesson that frees the slot, a stopped course, a course that is not locked.
        $this->classSession($closed, 'scheduled', now()->subDay()->toDateString());
        $this->classSession($closed, 'cancelled', now()->addDay()->toDateString());
        $this->classSession($closed, 'leave', now()->addDays(2)->toDateString());
        $this->classSession($this->course(['closed_reason' => 'waived', 'Stop' => 1]), 'scheduled', now()->addDay()->toDateString());
        $this->classSession($this->course(['closed_reason' => 'settled']), 'scheduled', now()->addDay()->toDateString());
        $this->classSession($this->course(), 'scheduled', now()->addDay()->toDateString());
        $this->assertSame(2, $this->condition($key)['count']);
    }

    /** Founder 2026-11-28: nightly candidates for a month charged twice and for a taught month never billed. */
    public function test_monthly_billing_candidates_double_bill_and_lessons_without_bill(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-28 04:00', 'Asia/Taipei'));
        $bill = fn (int $sc, string $period, string $status = 'unpaid', int $total = 4400): int => DB::table('Invoice')->insertGetId([
            'StudentID' => (int) DB::table('StudentClass')->where('ID', $sc)->value('StudentID'), 'StudentClassID' => $sc,
            'IssueDate' => $period . '-01', 'TotalAmount' => $total, 'PaidAmount' => 0, 'Status' => $status,
            'billing_period' => $period, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $monthly = ['ScheduleMode' => 'date', 'Charge' => 4400, 'Rate' => 1100];

        // Double bill: the same student, subject and month on two live bills, here across two contracts.
        $a = $this->course($monthly);
        $b = DB::table('StudentClass')->insertGetId(['StudentID' => DB::table('StudentClass')->where('ID', $a)->value('StudentID'),
            'GradeID' => 1, 'SubjectID' => 66, 'TeacherID' => 1, 'by1' => 1, 'Period' => 4, 'StartDate' => now(), 'TotalHours' => 8,
            'MDate' => now(), 'Stop' => 0] + $monthly);
        $bill($a, '2026-10');
        $bill($b, '2026-10');
        $bill($a, '2026-09');
        $bill($b, '2026-09', 'void');       // a voided bill is not a second charge
        $bill($b, '2026-08', 'unpaid', 0);  // a NT$0 bill is not a charge
        $bill($a, '2026-08');
        $this->assertSame(1, $this->condition('monthly_period_billed_twice')['count']);
        // A shared bill headed by another subject's contract that also charges contract $a for September (two lines, one bill).
        $other = DB::table('StudentClass')->insertGetId(['StudentID' => DB::table('StudentClass')->where('ID', $a)->value('StudentID'),
            'GradeID' => 1, 'SubjectID' => 67, 'TeacherID' => 1, 'by1' => 1, 'Period' => 4, 'StartDate' => now(), 'TotalHours' => 8,
            'MDate' => now(), 'Stop' => 0] + $monthly);
        $sharedBill = $bill($other, '2026-09');
        foreach ([1, 2] as $line) {
            DB::table('InvoiceItem')->insert(['InvoiceID' => $sharedBill, 'StudentClassID' => $a, 'Amount' => 2200, 'Description' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertSame(2, $this->condition('monthly_period_billed_twice')['count']);

        // Missed charge: taught in September and October, only September billed.
        $c = $this->course($monthly);
        $bill($c, '2026-09');
        $this->classSession($c, 'attended', '2026-09-12');
        $this->classSession($c, 'attended', '2026-10-03');
        $this->classSession($c, 'completed', '2026-10-17');
        // Not counted: the running month, a month before 2026-08, a lesson not taught, free / tutoring / waived contracts.
        $this->classSession($c, 'attended', '2026-11-07');
        $this->classSession($c, 'attended', '2026-07-18');
        $this->classSession($c, 'leave', '2026-08-08');
        $this->classSession($this->course(['ScheduleMode' => 'date', 'Charge' => 0, 'Rate' => 0]), 'attended', '2026-10-03');
        $this->classSession($this->course($monthly + ['ClassType' => 'tutoring']), 'attended', '2026-10-03');
        $this->classSession($this->course($monthly + ['closed_reason' => 'waived', 'Stop' => 1]), 'attended', '2026-10-03');
        $this->classSession($this->course($monthly + ['closed_reason' => 'refunded', 'Stop' => 1]), 'attended', '2026-10-03');
        $this->classSession($this->course($monthly + ['PackageID' => $this->package()]), 'attended', '2026-10-03');
        $this->classSession($this->course(['Charge' => 4400]), 'attended', '2026-10-03'); // lesson-count contract
        // A shared bill: headed by another contract, this one is a line on it.
        $shared = $this->course($monthly);
        $this->classSession($shared, 'attended', '2026-09-12');
        DB::table('InvoiceItem')->insert(['InvoiceID' => DB::table('Invoice')->where('StudentClassID', $c)->where('billing_period', '2026-09')->value('id'),
            'StudentClassID' => $shared, 'Amount' => 4400, 'Description' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $row = $this->condition('monthly_lessons_without_bill');
        $this->assertSame(1, $row['count']);
        $this->assertFalse($row['enforced']);
        $this->assertSame('OPEN', $row['state']);
        // in-app #635: the unpaid monthly package member above (taught 10-03, no bill) is counted by its own check; a paid package is not.
        $paidPackage = $this->package();
        DB::table('course_packages')->where('id', $paidPackage)->update(['paid' => 1]);
        $this->classSession($this->course($monthly + ['PackageID' => $paidPackage]), 'attended', '2026-10-03');
        $this->assertSame(1, $this->condition('monthly_package_lessons_without_bill')['count']);
    }

    /** in-app #607 / #608: nightly counts of the two lesson-vs-bill shapes, so a recurrence shows up without a report. */
    public function test_lesson_before_start_and_lesson_left_out_of_a_billed_month_are_counted(): void
    {
        $bill = function (int $sc, string $period, ?array $range = null, string $status = 'paid', ?int $lineOwner = null): void {
            $id = DB::table('Invoice')->insertGetId(['StudentID' => (int) DB::table('StudentClass')->where('ID', $sc)->value('StudentID'), 'StudentClassID' => $sc,
                'IssueDate' => $period . '-01', 'TotalAmount' => 3300, 'PaidAmount' => 3300, 'Status' => $status, 'billing_period' => $period,
                'created_at' => now(), 'updated_at' => now()]);
            if ($range) {
                DB::table('InvoiceItem')->insert(['InvoiceID' => $id, 'StudentClassID' => $lineOwner ?? $sc, 'Amount' => 3300, 'Description' => 'x',
                    'PeriodStart' => $range[0], 'PeriodEnd' => $range[1], 'created_at' => now(), 'updated_at' => now()]);
            }
        };
        $monthly = ['ScheduleMode' => 'date', 'StartDate' => '2026-09-01', 'EndDate' => '2026-10-31'];

        // #607: taught on 8/28, before the 9/1 start; no bill line holds that day. A line that holds it clears it.
        $early = $this->course($monthly);
        $this->classSession($early, 'attended', '2026-08-28');
        $this->classSession($early, 'leave', '2026-08-21');                       // not taught
        $this->classSession($this->course(['StartDate' => '2026-09-01']), 'attended', '2026-08-28'); // lesson-count contract
        $this->classSession($this->course($monthly + ['ClassType' => 'tutoring']), 'attended', '2026-08-28'); // tutoring is never billed
        $this->classSession($this->course($monthly + ['closed_reason' => 'waived']), 'attended', '2026-08-28'); // fees written off
        $this->assertSame(1, $this->condition('lesson_before_start_unbilled')['count']);
        // Shared bill: a line covers the contract it is linked to, whoever heads the bill. Headed by $shared, linked to $early:
        // $early is covered, $shared is not.
        $shared = $this->course($monthly);
        $this->classSession($shared, 'attended', '2026-08-28');
        $bill($shared, '2026-09', ['2026-08-28', '2026-09-30'], 'paid', $early);
        $this->assertSame(1, $this->condition('lesson_before_start_unbilled')['count']);
        $bill($shared, '2026-09', ['2026-08-28', '2026-09-30']);
        // A lesson moved to another contract of the same student and subject stays covered by the first contract's line.
        $moved = $this->course($monthly);
        DB::table('StudentClass')->where('ID', $moved)->update(['StudentID' => DB::table('StudentClass')->where('ID', $early)->value('StudentID'),
            'SubjectID' => DB::table('StudentClass')->where('ID', $early)->value('SubjectID')]);
        $this->classSession($moved, 'attended', '2026-08-29');
        $row = $this->condition('lesson_before_start_unbilled');
        $this->assertSame([0, false], [$row['count'], $row['enforced']]);

        // #608: the September bill covers 9/1–9/27; the 9/29 lesson is left out of a month that has a bill.
        $partly = $this->course($monthly);
        $bill($partly, '2026-09', ['2026-09-01', '2026-09-27']);
        $this->classSession($partly, 'attended', '2026-09-07');   // covered
        $this->classSession($partly, 'attended', '2026-09-29');   // left out
        $this->classSession($partly, 'attended', '2026-10-06');   // October has no bill at all: a clean month, not this shape
        $whole = $this->course($monthly);
        $bill($whole, '2026-09');                                  // no dated line: covers its whole month
        $this->classSession($whole, 'attended', '2026-09-29');
        // A sibling contract's bill with no dated line covers its whole month for a lesson that moved to this contract.
        $sibling = $this->course($monthly);
        DB::table('StudentClass')->where('ID', $sibling)->update(['StudentID' => DB::table('StudentClass')->where('ID', $whole)->value('StudentID'),
            'SubjectID' => DB::table('StudentClass')->where('ID', $whole)->value('SubjectID')]);
        $bill($sibling, '2026-09', ['2026-09-01', '2026-09-07']);
        $this->classSession($sibling, 'attended', '2026-09-22');
        $voided = $this->course($monthly);
        $bill($voided, '2026-09', ['2026-09-01', '2026-09-27'], 'void');
        $this->classSession($voided, 'attended', '2026-09-29');
        $row = $this->condition('lesson_uncovered_in_billed_month');
        $this->assertSame([1, false, 'OPEN'], [$row['count'], $row['enforced'], $row['state']]);
    }

    public function test_package_over_debit_flags_used_beyond_taught_and_not_a_balanced_ledger(): void
    {
        $pkg = $this->package();
        $sc = $this->course(['PackageID' => $pkg]);
        $taught = $this->classSession($sc, 'attended');
        $this->packageDebit($pkg, $sc, $taught, 'attendance');
        $this->assertSame(0, $this->condition('package_over_debit')['count']);

        $this->packageDebit($pkg, $sc, null, 'conversion_seed_orphan'); // used 2 > taught 1
        $this->assertSame(1, $this->condition('package_over_debit')['count']);
    }

    public function test_session_debited_twice_flags_package_and_course_ledgers(): void
    {
        $pkg = $this->package();
        $sc = $this->course(['PackageID' => $pkg]);
        $s = $this->classSession($sc, 'attended');
        $this->packageDebit($pkg, $sc, $s, 'attendance');
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $sc, 'class_session_id' => $s, 'event_type' => 'deduct', 'source' => 'attendance',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(0, $this->condition('session_debited_twice')['count']);

        $this->packageDebit($pkg, $sc, $s, 'retro_leave');
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $sc, 'class_session_id' => $s, 'event_type' => 'deduct', 'source' => 'learning_record',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(2, $this->condition('session_debited_twice')['count']);
    }

    public function test_unpaid_charge_vs_rate_count_flags_only_a_large_factor(): void
    {
        $this->course(['Rate' => 500, 'SessionCount' => 10, 'Charge' => 5000, 'Paid' => 0]);
        $this->course(['Rate' => 500, 'SessionCount' => 10, 'Charge' => 4000, 'Paid' => 0]); // 20% off: tolerated
        $this->course(['Rate' => 500, 'SessionCount' => 10, 'Charge' => 500, 'Paid' => 1]); // paid: not this check
        $this->assertSame(0, $this->condition('unpaid_charge_vs_rate_count')['count']);

        $this->course(['Rate' => 500, 'SessionCount' => 10, 'Charge' => 500, 'Paid' => 0]);   // Charge x5 < 5000
        $this->course(['Rate' => 500, 'SessionCount' => 10, 'Charge' => 50000, 'Paid' => 0]); // the reverse
        $this->assertSame(2, $this->condition('unpaid_charge_vs_rate_count')['count']);
    }

    public function test_paid_flag_vs_invoice_flags_both_directions(): void
    {
        $inv = fn (int $sc, int $paid): int => DB::table('Invoice')->insertGetId([
            'StudentID' => 1, 'StudentClassID' => $sc, 'IssueDate' => '2026-10-01', 'TotalAmount' => 1000,
            'PaidAmount' => $paid, 'Status' => $paid >= 1000 ? 'paid' : 'unpaid', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $pay = fn (int $invoiceId) => DB::table('Payment')->insert([
            'InvoiceID' => $invoiceId, 'Amount' => 1000, 'Method' => 'cash', 'PaidAt' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $ok1 = $this->course(['Paid' => 1]);
        $pay($inv($ok1, 1000)); // paid flag + settled invoice
        $ok2 = $this->course(['Paid' => 0]);
        $inv($ok2, 0); // unpaid flag + open invoice
        $this->assertSame(0, $this->condition('paid_flag_vs_invoice')['count']);

        $inv($this->course(['Paid' => 1]), 0); // Paid=1, invoice still owes
        $pay($inv($this->course(['Paid' => 0]), 1000)); // Paid=0, invoice fully paid
        $this->assertSame(2, $this->condition('paid_flag_vs_invoice')['count']);

        // A bill that names the course only on a line (header course id null) counts the same.
        $itemOnly = $this->course(['Paid' => 1]);
        $bill = $inv(0, 0);
        DB::table('Invoice')->where('id', $bill)->update(['StudentClassID' => null]);
        DB::table('InvoiceItem')->insert(['InvoiceID' => $bill, 'StudentClassID' => $itemOnly, 'Amount' => 1000, 'Description' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(3, $this->condition('paid_flag_vs_invoice')['count']);
    }

    /**
     * TD-092: behaviour lock behind FIT-21's source match. Each enforced condition, seeded with one bad row while every
     * other enforced condition gets an unreachable baseline, must alone fail the command and read REGRESSED. A handle()
     * change that skips a key, zeroes its count, ignores the flag or stops counting it toward the exit code fails here.
     */
    #[DataProvider('enforcedConditions')]
    public function test_each_enforced_condition_alone_fails_the_command(string $key): void
    {
        $others = array_diff(array_merge(...array_values(self::enforcedConditions())), [$key]);
        config(['reproduction_baselines' => array_fill_keys($others, 1_000_000) + [$key => 0]]);
        $this->violate($key);

        $this->assertSame(1, Artisan::call('bugs:verify-reproductions'), "{$key} violated must exit non-zero");
        $this->assertSame('REGRESSED', $this->condition($key)['state'] ?? null);
    }

    public function test_every_enforced_condition_has_a_violation_case(): void
    {
        Artisan::call('bugs:verify-reproductions', ['--json' => true]);
        $enforced = collect(json_decode(Artisan::output(), true)['conditions'])->where('enforced', true)->pluck('key')->sort()->values()->all();

        $this->assertSame($enforced, collect(self::enforcedConditions())->flatten()->sort()->values()->all(),
            'a newly enforced condition needs a violation case in violate()');
    }

    /** @return array<string, array{0: string}> */
    public static function enforcedConditions(): array
    {
        $keys = ['attended_session_without_learning_record', 'leave_session_with_live_learning_record', 'package_over_debit',
            'session_debited_twice', 'unpaid_charge_vs_rate_count', 'paid_flag_vs_invoice'];

        return array_combine($keys, array_map(fn ($k) => [$k], $keys));
    }

    /** One bad row per enforced condition (same shapes as the per-condition tests above). */
    private function violate(string $key): void
    {
        match ($key) {
            'attended_session_without_learning_record' => $this->classSession($this->course(), 'attended'),
            'leave_session_with_live_learning_record' => DB::table('LearningRecord')->insert([
                'StudentClassID' => $sc = $this->course(), 'ClassSessionID' => $this->classSession($sc, 'leave'), 'TeacherID' => 1,
                'Content' => '', 'Subject' => '英文', 'SessionDate' => '2020-01-01', 'StartTime' => '10:00', 'EndTime' => '12:00', 'Status' => 'pending',
            ]),
            'package_over_debit' => (function () {
                $pkg = $this->package();
                $sc = $this->course(['PackageID' => $pkg]);
                $this->packageDebit($pkg, $sc, $this->classSession($sc, 'attended'), 'attendance');
                $this->packageDebit($pkg, $sc, null, 'conversion_seed_orphan');
            })(),
            'session_debited_twice' => (function () {
                $pkg = $this->package();
                $sc = $this->course(['PackageID' => $pkg]);
                $s = $this->classSession($sc, 'attended');
                $this->packageDebit($pkg, $sc, $s, 'attendance');
                $this->packageDebit($pkg, $sc, $s, 'retro_leave');
            })(),
            'unpaid_charge_vs_rate_count' => $this->course(['Rate' => 500, 'SessionCount' => 10, 'Charge' => 500, 'Paid' => 0]),
            'paid_flag_vs_invoice' => DB::table('Invoice')->insert([
                'StudentID' => 1, 'StudentClassID' => $this->course(['Paid' => 1]), 'IssueDate' => '2026-10-01', 'TotalAmount' => 1000,
                'PaidAmount' => 0, 'Status' => 'unpaid', 'created_at' => now(), 'updated_at' => now(),
            ]),
            default => $this->fail('Missing violation fixture for '.$key),
        };
    }

    public function test_baseline_allows_known_drift_and_fails_only_above_it(): void
    {
        config(['reproduction_baselines.unpaid_charge_vs_rate_count' => null]); // production pins a number; test the unmeasured path
        $this->course(['Rate' => 500, 'SessionCount' => 10, 'Charge' => 500, 'Paid' => 0]);
        $this->assertSame(0, Artisan::call('bugs:verify-reproductions')); // null baseline = pending, reported not failing
        $this->assertSame('BASELINE-PENDING', $this->condition('unpaid_charge_vs_rate_count')['state']);

        config(['reproduction_baselines.unpaid_charge_vs_rate_count' => 1]);
        $this->assertSame(0, Artisan::call('bugs:verify-reproductions'));
        $this->assertSame('WITHIN-BASELINE', $this->condition('unpaid_charge_vs_rate_count')['state']);

        $this->course(['Rate' => 500, 'SessionCount' => 10, 'Charge' => 500, 'Paid' => 0]); // new drift
        $this->assertSame(1, Artisan::call('bugs:verify-reproductions'));
    }

    /** in-app #619 (#5803): only an unmarked back-fill on a course that had lessons before the batch is counted. */
    public function test_backfilled_past_lesson_counts_only_unmarked_rows_on_a_course_with_older_lessons(): void
    {
        $fill = fn (int $course, string $date, string $at, ?string $edited = null) => DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $course, 'SessionDate' => $date, 'StartTime' => '10:00', 'EndTime' => '12:00', 'Status' => 'completed',
            'Note' => '系統補建堂次（增加已購堂數）', 'created_at' => $at, 'updated_at' => $edited ?? $at,
        ]);
        $old = $this->course();
        DB::table('ClassSession')->where('id', $this->classSession($old, 'attended', '2026-09-02'))
            ->update(['created_at' => '2026-08-30 10:00:00', 'updated_at' => '2026-08-30 10:00:00']);
        $fill($old, '2026-09-09', '2026-11-30 19:00:00');                        // counted
        $fill($old, '2026-09-16', '2026-11-30 19:00:00', '2026-12-01 09:00:00'); // someone marked it since
        $fresh = $this->course();
        $fill($fresh, '2026-09-09', '2026-11-30 19:00:00');                      // back-filled when the course was created
        $fill($fresh, '2026-09-16', '2026-11-30 19:00:00');

        $row = $this->condition('backfilled_past_lesson_unmarked');
        $this->assertSame([1, false, 'OPEN'], [$row['count'], $row['enforced'], $row['state']]);
    }

    /** #5930 (course 5197): a count bill left above the fee after the fee was lowered to what was received. */
    public function test_count_bill_above_a_fully_received_fee_is_counted(): void
    {
        $bill = function (int $sc, int $total, int $paid, string $status = 'partial'): void {
            $id = DB::table('Invoice')->insertGetId([
                'StudentID' => (int) DB::table('StudentClass')->where('ID', $sc)->value('StudentID'), 'StudentClassID' => $sc,
                'IssueDate' => '2026-12-01', 'TotalAmount' => $total, 'PaidAmount' => $paid, 'Status' => $status, 'ScheduleModeAtIssue' => 'count',
            ]);
            DB::table('Payment')->insert(['InvoiceID' => $id, 'Amount' => $paid, 'PaidAt' => '2026-12-01', 'Method' => 'cash']); // payment rows are the truth
        };
        $bill($this->course(['Charge' => 8000, 'Paid' => 0]), 9600, 8000);              // counted: fee received, bill still 9600
        $bill($this->course(['Charge' => 9600, 'Paid' => 0]), 9600, 8000);              // a real balance
        $bill($this->course(['Charge' => 8000, 'Paid' => 1]), 8000, 8000, 'paid');      // settled
        $bill($this->course(['Charge' => 8000, 'Paid' => 0, 'ScheduleMode' => 'date']), 9600, 8000); // monthly bills follow lessons

        $row = $this->condition('count_bill_above_charge_paid_in_full');
        $this->assertSame([1, false, 'OPEN'], [$row['count'], $row['enforced'], $row['state']]);
    }

    public function test_schedule_row_without_course_counts_only_rows_of_missing_courses(): void
    {
        $live = $this->course();
        $row = fn (?int $courseId) => ['student_id' => 1, 'day_of_week' => 1, 'branch_id' => 1, 'start_time' => '23:00', 'end_time' => '23:30', 'student_course_id' => $courseId];
        DB::table('schedules')->insert([$row($live), $row($live + 1000), $row(null), $row(0)]); // null and 0 are standalone rows

        $this->assertSame(1, $this->condition('schedule_row_without_course')['count']);
    }

    public function test_counts_shared_plan_lessons_the_other_subjects_teacher_stands_in_for(): void
    {
        $pkg = $this->package();
        DB::table('course_packages')->where('id', $pkg)->update(['billing_mode' => 'count']);
        $english = $this->course(['PackageID' => $pkg, 'SubjectID' => 65, 'TeacherID' => 11]);
        $student = DB::table('StudentClass')->where('ID', $english)->value('StudentID');
        DB::table('StudentClass')->insert(['StudentID' => $student, 'PackageID' => $pkg, 'SubjectID' => 66, 'TeacherID' => 12]
            + (array) DB::table('StudentClass')->where('ID', $english)->first(['GradeID', 'by1', 'Period', 'StartDate', 'TotalHours', 'MDate', 'Stop', 'ScheduleMode']));
        $this->classSession($english, 'scheduled', '2026-12-22');
        $this->classSession($english, 'cancelled', '2026-12-23');
        $row = fn (string $date, int $teacher, ?int $anchor) => ['student_id' => $student, 'day_of_week' => 2, 'branch_id' => 1, 'start_time' => '10:00',
            'end_time' => '12:00', 'student_course_id' => $english, 'schedule_date' => $date, 'teacher_id' => $teacher, 'status' => 'scheduled', 'original_schedule_id' => $anchor];
        $anchor = DB::table('schedules')->insertGetId(['status' => 'rescheduled'] + $row('2026-12-22', 11, null));
        DB::table('schedules')->insert([
            $row('2026-12-22', 12, $anchor),  // the plan's maths teacher takes an English lesson: counted
            $row('2026-12-23', 12, $anchor),  // cancelled lesson: not counted
            $row('2026-12-22', 13, $anchor),  // an ordinary substitute from outside the plan: not counted
        ]);

        $row = $this->condition('pool_lesson_taught_by_other_subject_teacher');
        $this->assertSame([1, false], [$row['count'], $row['enforced']]);
    }

    /** #6590 item 5: distinct lessons carrying more than one live student sign-in row (observe-only). */
    public function test_session_signed_in_twice_counts_only_lessons_with_multiple_live_student_sign_ins(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertStringContainsString('test', strtolower(DB::connection()->getDatabaseName()));
        // Legacy production StudentSingIn lacks the test-schema unique index on ClassSessionID (#804 / #4937).
        while (DB::connection()->transactionLevel() > 0) {
            DB::rollBack();
        }
        try {
            Schema::table('StudentSingIn', fn ($table) => $table->dropUnique(['ClassSessionID']));

            $sc = $this->course();
            $studentId = (int) DB::table('StudentClass')->where('ID', $sc)->value('StudentID');
            $signIn = static function (?int $sessionId, array $overrides = []) use ($sc, $studentId): void {
                DB::table('StudentSingIn')->insert(array_merge([
                    'StudentID' => $studentId,
                    'StudentClassID' => $sc,
                    'ClassSessionID' => $sessionId,
                    'TeacherID' => 1,
                    'SignInDT' => '2026-12-20 14:00:00',
                    'Status' => 'present',
                    'PersonType' => 'student',
                    'SessionDeducted' => true,
                    'VoidedAt' => null,
                ], $overrides));
            };

            // 1. Clean: single live student sign-in + one voided retry + one non-student row -> NOT counted.
            $clean = $this->classSession($sc, 'attended', '2026-12-20');
            $signIn($clean);
            $signIn($clean, ['VoidedAt' => '2026-12-20 14:05:00']);
            $signIn($clean, ['PersonType' => 'teacher']);

            // 2. Standalone sign-ins without ClassSessionID -> NOT counted.
            $signIn(null);
            $signIn(null);

            $this->assertSame(0, $this->condition('session_signed_in_twice')['count']);

            // 3. Duplicate live student sign-ins (including legacy 'S' and empty PersonType) count as 1 distinct lesson.
            $dup = $this->classSession($sc, 'attended', '2026-12-21');
            $signIn($dup);
            $signIn($dup, ['SignInDT' => '2026-12-21 14:01:00', 'PersonType' => 'S']);
            $signIn($dup, ['SignInDT' => '2026-12-21 14:02:00', 'PersonType' => '']);

            $row = $this->condition('session_signed_in_twice');
            $this->assertSame([1, false, 'OPEN'], [$row['count'], $row['enforced'], $row['state']]);
        } finally {
            $this->artisan('migrate:fresh', $this->migrateFreshUsing());
            $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
            RefreshDatabaseState::$migrated = true;
            $this->beginDatabaseTransaction();
        }
    }

    /** #6590 item 9: one student with two scheduled lessons at overlapping times from today on (observe-only). */
    public function test_student_two_scheduled_lessons_overlap_counts_only_real_future_overlaps(): void
    {
        $key = 'student_two_scheduled_lessons_overlap';
        $future = now()->addDays(10)->toDateString();
        $a = $this->course();
        $studentId = (int) DB::table('StudentClass')->where('ID', $a)->value('StudentID');
        $b = $this->course(['StudentID' => $studentId, 'SubjectID' => 67]);
        $other = $this->course();
        $session = static fn (int $sc, string $start, string $end, string $date, string $status = 'scheduled') => DB::table('ClassSession')->insert([
            'StudentClassID' => $sc, 'SessionDate' => $date, 'StartTime' => $start, 'EndTime' => $end, 'Status' => $status,
        ]);

        // Clean: touching times, another day, another student, a cancelled lesson, and a past overlap.
        $session($a, '10:00', '12:00', $future);
        $session($b, '12:00', '14:00', $future);
        $session($b, '10:00', '12:00', now()->addDays(11)->toDateString());
        $session($other, '10:00', '12:00', $future);
        $session($b, '10:30', '11:30', $future, 'cancelled');
        $session($a, '10:00', '12:00', '2020-01-01');
        $session($b, '10:00', '12:00', '2020-01-01');
        $this->assertSame(0, $this->condition($key)['count']);

        // A lesson overlapping two others counts once per pair: 10:00-12:00 and 12:00-14:00 against 11:00-13:00.
        $session($b, '11:00', '13:00', $future);
        $row = $this->condition($key);
        $this->assertSame([2, false], [$row['count'], $row['enforced']]);
    }

    public function test_student_two_scheduled_lessons_overlap_ignores_group_plan_subjects_starting_together(): void
    {
        $key = 'student_two_scheduled_lessons_overlap';
        $future = now()->addDays(10)->toDateString();
        $plan = DB::table('course_packages')->insertGetId([
            'student_id' => 1, 'campus_id' => 1, 'name' => 'g', 'total_sessions' => 10, 'class_type' => 'one_on_two',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $a = $this->course(['PackageID' => $plan]);
        $studentId = (int) DB::table('StudentClass')->where('ID', $a)->value('StudentID');
        $b = $this->course(['StudentID' => $studentId, 'SubjectID' => 67, 'PackageID' => $plan]);
        $insert = static fn (int $sc, string $start) => DB::table('ClassSession')->insert([
            'StudentClassID' => $sc, 'SessionDate' => $future, 'StartTime' => $start, 'EndTime' => '12:00', 'Status' => 'scheduled',
        ]);
        $insert($a, '10:00');
        $insert($b, '10:00');
        $this->assertSame(0, $this->condition($key)['count'], 'same-start subjects of one group plan are one lesson');

        $insert($b, '11:00');
        $this->assertSame(2, $this->condition($key)['count'], 'a different start inside the plan overlaps both lessons that start at 10:00');
    }

    public function test_fixed_slot_check_detects_a_materialised_series_after_contract_time_change(): void
    {
        $key = 'scheduled_lesson_off_fixed_slot';
        $date = now()->next(\Carbon\Carbon::SUNDAY);
        $day = $date->toDateString();
        $slot = ['ClassType' => 'one_on_one', 'week' => 7, 'time' => '08:30'];
        $id = $this->course($slot);
        app(\App\Services\ClassSessionMaterializationService::class)->upsertSlot([
            'StudentClassID' => $id, 'SessionDate' => $day, 'StartTime' => '08:30',
            'EndTime' => '10:30', 'Status' => 'scheduled',
        ]);
        $this->assertDatabaseHas('ClassSession', [
            'StudentClassID' => $id, 'OriginalSessionDate' => $day, 'OriginalStartTimeHM' => '08:30',
        ]);
        $this->assertSame(0, $this->condition($key)['count']);

        DB::table('StudentClass')->where('ID', $id)->update(['time' => '11:30']);
        $observed = $this->condition($key);
        $this->assertSame([1, false], [$observed['count'], $observed['enforced']]);
        DB::table('StudentClass')->where('ID', $id)->update(['week6' => 7, 'time6' => '08:30']);
        $this->assertSame(0, $this->condition($key)['count']);
    }

    public function test_fixed_slot_check_skips_moved_occurrences_and_incomplete_origin_pairs(): void
    {
        $key = 'scheduled_lesson_off_fixed_slot';
        $date = now()->next(\Carbon\Carbon::SUNDAY);
        $day = $date->toDateString();
        $slot = ['ClassType' => 'one_on_one', 'week' => 7, 'time' => '08:30'];
        // A manual time change on the same day, a move across days and an explicit exception are not stale.
        foreach ([
            ['OriginalStartTimeHM' => '09:30'],
            ['OriginalSessionDate' => $date->copy()->subWeek()->toDateString()],
            ['IsContractException' => 1],
            ['OriginalStartTimeHM' => null],
            ['OriginalSessionDate' => null],
        ] as $extra) {
            DB::table('ClassSession')->insert($extra + [
                'StudentClassID' => $this->course($slot), 'SessionDate' => $day, 'StartTime' => '14:30', 'EndTime' => '16:30',
                'Status' => 'scheduled', 'OriginalSessionDate' => $day, 'OriginalStartTimeHM' => '14:30',
            ]);
        }
        // A half-written slot identity cannot tell us whether a manual change took place.
        $this->assertSame(0, $this->condition($key)['count']);
    }

    /** #6590 item 10: scheduled lessons left on the old weekday or time after a fixed slot changed (observe-only). */
    public function test_scheduled_lesson_off_fixed_slot_counts_only_unmoved_lessons_off_every_slot(): void
    {
        $key = 'scheduled_lesson_off_fixed_slot';
        $date = now()->addDays(10);
        $week = $date->dayOfWeekIso; // 1..7, 7 = Sunday, same as the course slot field
        $onSlot = ['ClassType' => 'one_on_one', 'week' => $week, 'time' => '19:00'];
        // Series lessons freeze their original slot on creation (extras and old rows leave it NULL).
        $session = static fn (int $sc, string $start, string $day, string $status = 'scheduled', array $extra = []) => DB::table('ClassSession')->insert($extra + [
            'StudentClassID' => $sc, 'SessionDate' => $day, 'StartTime' => $start, 'EndTime' => '20:30', 'Status' => $status,
            'OriginalSessionDate' => $day, 'OriginalStartTimeHM' => $start,
        ]);
        $day = $date->toDateString();

        // Clean: on the slot (also a second slot, and a single-digit hour); no slot set; a half-filled slot pair; moved by hand;
        // past; not scheduled; a stopped course; a shared plan member.
        $session($this->course($onSlot), '19:00', $day);
        $session($this->course($onSlot + ['week1' => $week % 7 + 1, 'time1' => '8:30']), '08:30', $date->copy()->addDay()->toDateString());
        $session($this->course(['ClassType' => 'one_on_one']), '19:00', $day);
        $session($this->course(['ClassType' => 'one_on_one', 'week' => $week, 'time' => null]), '18:00', $day);
        $session($this->course($onSlot), '18:00', $day, 'scheduled', ['IsContractException' => 1]);
        $session($this->course($onSlot), '18:00', $day, 'scheduled', ['OriginalSessionDate' => $date->copy()->subDay()->toDateString()]);
        $session($this->course($onSlot), '18:00', '2020-01-01');
        $session($this->course($onSlot), '18:00', $day, 'cancelled');
        $session($this->course($onSlot + ['Stop' => 1]), '18:00', $day);
        $session($this->course($onSlot + ['PackageID' => $this->package()]), '18:00', $day);
        // A legal extra booking (no frozen original) and a manual-policy course are not stale.
        $session($this->course($onSlot), '14:30', $day, 'scheduled', ['OriginalSessionDate' => null, 'OriginalStartTimeHM' => null]);
        $session($this->course($onSlot + ['scheduling_policy' => 'manual_occurrence']), '18:00', $day);
        $this->assertSame(0, $this->condition($key)['count']);

        // Counted: old time on the right day, and the right time on another day.
        $session($this->course($onSlot), '18:00', $day);
        $session($this->course($onSlot), '19:00', $date->copy()->addDay()->toDateString());
        $row = $this->condition($key);
        $this->assertSame([2, false], [$row['count'], $row['enforced']]);
    }

    /** #6590 item 8: shared count-package held lessons/group slots since 2026-04-15 without a net ledger debit (observe-only). */
    public function test_package_under_debit_counts_uncredited_post_ledger_lessons_with_group_slot_dedup(): void
    {
        $sessionAt = static function (int $scId, string $status, string $date, string $start = '10:00:00'): int {
            return DB::table('ClassSession')->insertGetId([
                'StudentClassID' => $scId,
                'SessionDate' => $date,
                'StartTime' => $start,
                'EndTime' => '12:00:00',
                'Status' => $status,
            ]);
        };
        $ledger = static function (int $pkg, int $scId, int $sessionId, int $delta, string $reason): void {
            DB::table('package_session_ledger')->insert([
                'package_id' => $pkg,
                'student_class_id' => $scId,
                'class_session_id' => $sessionId,
                'delta' => $delta,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };

        // 1. Clean 1:1 package: debited lesson, cycle-#2 re-debited lesson, pre-ledger lesson, and non-held statuses -> 0.
        $oneOnOne = $this->package();
        $sc1 = $this->course(['PackageID' => $oneOnOne]);
        $debited = $sessionAt($sc1, 'attended', '2026-12-01');
        $ledger($oneOnOne, $sc1, $debited, -1, 'attendance');

        $redebited = $sessionAt($sc1, 'completed', '2026-12-02');
        $ledger($oneOnOne, $sc1, $redebited, -1, 'attendance');
        $ledger($oneOnOne, $sc1, $redebited, 1, 'retro_leave');
        $ledger($oneOnOne, $sc1, $redebited, -1, 'attendance#2');

        $sessionAt($sc1, 'attended', '2026-04-14'); // pre-ledger cutoff -> excluded
        foreach (['scheduled', 'leave', 'cancelled', 'absent'] as $i => $st) {
            $sessionAt($sc1, $st, '2026-12-0' . (3 + $i));
        }

        // 2. Monthly package & disabled package -> excluded even without ledger rows.
        $monthly = $this->package();
        DB::table('course_packages')->where('id', $monthly)->update(['billing_mode' => 'date']);
        $sessionAt($this->course(['PackageID' => $monthly]), 'attended', '2026-12-10');

        $disabled = $this->package();
        DB::table('course_packages')->where('id', $disabled)->update(['enabled' => 0]);
        $sessionAt($this->course(['PackageID' => $disabled]), 'attended', '2026-12-10');

        // 3. Group package (FR-003): two members at 10:00 with one debit covers the slot -> 0.
        $group = $this->package();
        DB::table('course_packages')->where('id', $group)->update(['class_type' => 'one_on_three']);
        $gA = $this->course(['PackageID' => $group]);
        $gB = $this->course(['PackageID' => $group]);
        $gSlotOkA = $sessionAt($gA, 'attended', '2026-12-11', '10:00:00');
        $sessionAt($gB, 'late', '2026-12-11', '10:00:30'); // same HH:MM slot -> covered by gSlotOkA
        $ledger($group, $gA, $gSlotOkA, -1, 'attendance');

        // 3b. Group slot debited on a member who later detached from the package still covers the slot (PackageDeductionService::slotNet).
        $gFormer = $this->course(['PackageID' => $group]);
        $gDetachedDebit = $sessionAt($gFormer, 'attended', '2026-12-11', '14:00:00');
        $sessionAt($gB, 'attended', '2026-12-11', '14:00:00');
        $ledger($group, $gFormer, $gDetachedDebit, -1, 'attendance');
        DB::table('StudentClass')->where('ID', $gFormer)->update(['PackageID' => null]);

        $this->assertSame(0, $this->condition('package_under_debit')['count']);

        // 4. Four real under-debit cases:
        //    (a) 1:1 attended lesson with no ledger row (+1)
        $sessionAt($sc1, 'attended', '2026-12-12');
        //    (b) 1:1 late lesson whose debit was reversed (+1)
        $reversed = $sessionAt($sc1, 'late', '2026-12-13');
        $ledger($oneOnOne, $sc1, $reversed, -1, 'attendance');
        $ledger($oneOnOne, $sc1, $reversed, 1, 'retro_leave');
        //    (c) Group slot with two held members and zero debits -> counts as 1 slot, not 2 (+1)
        $sessionAt($gA, 'attended', '2026-12-14', '14:00:00');
        $sessionAt($gB, 'completed', '2026-12-14', '14:00:00');
        //    (d) Group slot whose debit carrier was reversed to leave while sibling stayed attended (+1)
        $carrier = $sessionAt($gA, 'leave', '2026-12-15', '16:00:00');
        $sessionAt($gB, 'attended', '2026-12-15', '16:00:00');
        $ledger($group, $gA, $carrier, -1, 'attendance');
        $ledger($group, $gA, $carrier, 1, 'retro_leave');

        $row = $this->condition('package_under_debit');
        $this->assertSame([4, false, 'OPEN'], [$row['count'], $row['enforced'], $row['state']]);
    }

    /** #6590 item 8: a `completed` lesson left uncharged on purpose is no under-debit; one its course ledger charged is. */
    public function test_package_under_debit_counts_a_completed_lesson_only_when_its_course_was_debited(): void
    {
        $lesson = static fn (int $course, string $date, string $status = 'completed'): int => DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $course, 'SessionDate' => $date, 'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => $status]);
        $courseLedger = static fn (int $course, int $session, string $event, ?int $minutes = null) => DB::table('session_deduction_ledger')->insert(['student_class_id' => $course,
            'class_session_id' => $session, 'event_type' => $event, 'minutes' => $minutes, 'source' => 'attendance', 'created_at' => now(), 'updated_at' => now()]);
        $count = fn (): int => $this->condition('package_under_debit')['count'];
        $single = $this->package();
        $course = $this->course(['PackageID' => $single]);
        $group = $this->package();
        DB::table('course_packages')->where('id', $group)->update(['class_type' => 'one_on_three']);
        [$first, $second] = [$this->course(['PackageID' => $group]), $this->course(['PackageID' => $group])];

        // Never charged anywhere (ClassSessionReassignPackageSyncTest, PendingSwipeController::match), or charged and given back.
        $lesson($course, '2026-12-01');
        $returned = $lesson($course, '2026-12-02');
        $courseLedger($course, $returned, 'deduct');
        $courseLedger($course, $returned, 'reverse');
        $lesson($first, '2026-12-03');
        $lesson($second, '2026-12-03');
        // Another contract's debit on the lesson is not this contract's; all minutes given back leaves nothing charged.
        $courseLedger($this->course(), $lesson($course, '2026-12-06'), 'deduct');
        $allBack = $lesson($course, '2026-12-07');
        $courseLedger($course, $allBack, 'deduct', 90);
        $courseLedger($course, $allBack, 'reverse', 30);
        $courseLedger($course, $allBack, 'reverse', 60);
        $this->assertSame(0, $count());

        // The course paid for it and the package did not.
        $courseLedger($course, $lesson($course, '2026-12-04'), 'deduct');
        $this->assertSame(1, $count());
        // An uncharged completed sibling does not hide an attended member's missing debit, and the slot still counts once.
        $lesson($first, '2026-12-05');
        $lesson($second, '2026-12-05', 'attended');
        $this->assertSame(2, $count());
        // 90 minutes charged and 30 given back: one event each way, but 60 minutes are still charged.
        $partly = $lesson($course, '2026-12-08');
        $courseLedger($course, $partly, 'deduct', 90);
        $courseLedger($course, $partly, 'reverse', 30);
        $this->assertSame(3, $count());

        $tables = ['ClassSession', 'package_session_ledger', 'session_deduction_ledger', 'course_packages', 'StudentClass'];
        $state = static fn (): array => array_map(static fn (string $table): string => DB::table($table)->get()->toJson(), $tables);
        $before = $state();
        $this->assertSame(3, $count());
        $this->assertSame($before, $state(), 'the check only reads');
    }
}
