<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\DunningEvent;
use App\Models\ExceptionWorkflow;
use App\Models\Notification;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Communication\ClosedCourseReminderCensus;
use App\Services\DunningService;
use App\Services\ExceptionWorkflowCandidateGenerator;
use App\Services\NotificationSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #6612 step 3, part one: dunning, director notices, the closed-course census and makeup slots judge a shared-plan member
 * by its plan's ledger. Every plan here has two members whose stored counters disagree with it; expected values are literals.
 */
class ReminderLessonBalanceTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = Campus::factory()->create();
        $this->student = $this->newStudent();
    }

    // ── DunningService ───────────────────────────────────────────────

    public function test_dunning_ignores_a_members_own_counter_when_the_plan_has_lessons_left(): void
    {
        $this->sharedPlan(total: 20, debits: 6, stored: 0); // 14 left

        $this->assertSame([], $this->lowDunning());
    }

    public function test_dunning_reminds_once_per_plan_and_the_cooldown_follows_the_plan(): void
    {
        [, $math, $english] = $this->sharedPlan(total: 8, debits: 6, stored: 9); // 2 left

        $this->assertSame([$math->ID], $this->lowDunning(persist: true));

        // The carrier is stopped a few days later: the plan was already reminded, so its other member stays quiet.
        $math->update(['Stop' => 1]);
        $this->travel(3)->days();
        $this->assertSame([], $this->lowDunning());
        $this->travel(12)->days(); // past the 14-day cooldown
        $this->assertSame([$english->ID], $this->lowDunning());
    }

    /** A stale link must not let another student's event silence this plan. */
    public function test_dunning_cooldown_ignores_another_student_linked_to_the_plan(): void
    {
        [$plan, $math] = $this->sharedPlan(total: 8, debits: 6, stored: 9);
        $other = $this->newStudent();
        $stale = $this->course(['StudentID' => $other->id, 'PackageID' => $plan->id, 'RemainingSessions' => 5]);
        DunningEvent::create(['student_id' => $other->id, 'student_class_id' => $stale->ID, 'campus_id' => $this->campus->id,
            'rule_key' => 'low_sessions', 'channel' => 'in_app', 'sent_at' => now()->subDays(3)]);

        $this->assertSame([$math->ID], $this->lowDunning());
    }

    /** The contract was another student's when it was reminded; that old event is not this student's. */
    public function test_dunning_cooldown_of_a_transferred_member_ignores_the_former_students_event(): void
    {
        [, $math] = $this->sharedPlan(total: 8, debits: 6, stored: 9);
        DunningEvent::create(['student_id' => $this->newStudent()->id, 'student_class_id' => $math->ID, 'campus_id' => $this->campus->id,
            'rule_key' => 'low_sessions', 'channel' => 'in_app', 'sent_at' => now()->subDays(3)]);

        $this->assertSame([$math->ID], $this->lowDunning());
    }

    public function test_a_closed_plan_with_open_members_gets_no_low_lesson_reminder(): void
    {
        [$plan] = $this->sharedPlan(total: 8, debits: 6, stored: 5);
        $plan->update(['stop' => true]);

        $this->assertSame([], $this->lowDunning());
        NotificationSyncService::sync([$this->campus->id]);
        $this->assertCount(0, $this->notices('low_sessions'));
    }

    public function test_dunning_moves_to_the_member_that_has_no_renewal_yet(): void
    {
        [, , $english] = $this->sharedPlan(total: 8, debits: 8, stored: 9); // a true 0 left
        $this->course(['SubjectID' => 1, 'RemainingSessions' => 8]);
        $this->assertSame([$english->ID], $this->lowDunning());

        $this->course(['SubjectID' => 2, 'RemainingSessions' => 8]);
        $this->assertSame([], $this->lowDunning());
    }

    public function test_dunning_keeps_the_stored_number_of_a_single_contract(): void
    {
        $ids = [];
        foreach ([[3, 3], [4, 2], [5, 0], [6, null]] as [$subject, $remaining]) {
            $this->student = $this->newStudent(); // the weekly cap is per student
            $ids[$remaining ?? 'null'] = $this->course(['SubjectID' => $subject, 'RemainingSessions' => $remaining])->ID;
        }

        // 2 and a true 0 are low; 3 is not; a missing number is unknown, not 0.
        $this->assertSame([$ids[2], $ids[0]], $this->lowDunning());
    }

    /** Held on #6612: reading the plan here would silence a reminder an ordinary course gets today. */
    public function test_dunning_of_a_single_contract_is_unchanged_by_a_plan_member_of_the_same_subject(): void
    {
        $this->sharedPlan(total: 20, debits: 6, stored: 0);
        $single = $this->course(['SubjectID' => 1, 'RemainingSessions' => 1]);

        $this->assertSame([$single->ID], $this->lowDunning());
    }

    // ── NotificationSyncService ──────────────────────────────────────

    public function test_low_lesson_notice_follows_the_plan_and_is_sent_once(): void
    {
        $this->sharedPlan(total: 20, debits: 6, stored: 1); // 14 left
        $this->sharedPlan(total: 6, debits: 6, stored: 1); // a true 0 left: this notice is for 1-2 lessons only
        [, $carrier] = $this->sharedPlan(total: 8, debits: 6, stored: 9); // 2 left

        NotificationSyncService::sync([$this->campus->id]);

        $rows = $this->notices('low_sessions');
        $this->assertSame([(string) $carrier->ID], $rows->pluck('SourceID')->all());
        $this->assertSame('⚠️ 測試學生 數英共用方案 剩餘堂數不足', $rows[0]->Title);
        $this->assertSame('剩餘 2 堂，請盡快安排續課。', $rows[0]->Body);
        $this->assertSame(2, $rows[0]->Payload['remaining_sessions']);
    }

    /**
     * The course changes after its balance was read and before the notice is written (a hook on the ledger read).
     */
    #[DataProvider('changesDuringTheSync')]
    public function test_a_course_that_changes_during_the_sync_gets_no_notice(string $change, bool $scoped): void
    {
        [$plan, $math, $english] = $this->sharedPlan(total: 8, debits: 7, stored: 9); // 1 left
        $other = $plan->replicate()->fill(['name' => '另一方案', 'total_sessions' => 14]);
        $other->save();
        $otherCampus = Campus::factory()->create();
        $members = fn () => DB::table('StudentClass')->whereIn('ID', [$math->ID, $english->ID]);
        $apply = [
            'plan' => fn () => $members()->update(['PackageID' => $other->id]),
            'campus' => fn () => DB::table('Student')->where('id', $this->student->id)->update(['CampusID' => $otherCampus->id]),
            'stop' => fn () => $members()->update(['Stop' => 1]),
            'unpaid' => function () use ($members, $plan): void {
                $members()->update(['Paid' => 0]);
                DB::table('course_packages')->where('id', $plan->id)->update(['paid' => 0]);
            },
        ][$change];
        $done = false;
        DB::listen(function ($query) use (&$done, $apply): void {
            if (!$done && str_contains($query->sql, 'package_session_ledger')) {
                $done = true;
                $apply();
            }
        });

        NotificationSyncService::sync($scoped ? [$this->campus->id] : []);

        $this->assertTrue($done);
        $this->assertCount(0, $this->notices('low_sessions'));
    }

    /** @return array<string, array{string, bool}> */
    public static function changesDuringTheSync(): array
    {
        return ['moved to another plan' => ['plan', true], 'student moved campus' => ['campus', true], 'student moved campus, all-campus sync' => ['campus', false],
            'stopped' => ['stop', true], 'became unpaid' => ['unpaid', true]];
    }

    /** The campus filter passed, then the student moved before the student row itself was loaded. */
    #[DataProvider('noticesOfOneCampus')]
    public function test_a_student_moving_campus_while_loaded_gets_no_notice_from_the_old_campus_sync(string $kind, string $afterQuery): void
    {
        $kind === 'plan'
            ? $this->sharedPlan(total: 8, debits: 7, stored: 9)
            : $this->course(['RemainingSessions' => 1, 'Paid' => $kind === 'unpaid' ? 0 : 1]);
        $otherCampus = Campus::factory()->create();
        $done = false;
        DB::listen(function ($query) use (&$done, $afterQuery, $otherCampus): void {
            if (!$done && str_contains($query->sql, 'from `StudentClass`') && str_contains($query->sql, $afterQuery)) {
                $done = true;
                DB::table('Student')->where('id', $this->student->id)->update(['CampusID' => $otherCampus->id]);
            }
        });

        NotificationSyncService::sync([$this->campus->id]);

        $this->assertTrue($done);
        $this->assertSame(0, Notification::count());
    }

    /** @return array<string, array{string, string}> what is due, and the course query after which the student moves */
    public static function noticesOfOneCampus(): array
    {
        return ['low, single contract' => ['single', 'order by `ID` asc'], 'low, shared plan' => ['plan', 'order by `ID` asc'], 'unpaid' => ['unpaid', '`CampusID` in']];
    }

    public function test_when_the_first_member_is_stopped_during_the_sync_the_other_carries_the_notice(): void
    {
        [, $math, $english] = $this->sharedPlan(total: 8, debits: 7, stored: 9);
        $done = false;
        DB::listen(function ($query) use (&$done, $math): void {
            if (!$done && str_contains($query->sql, 'package_session_ledger')) {
                $done = true;
                DB::table('StudentClass')->where('ID', $math->ID)->update(['Stop' => 1]);
            }
        });

        NotificationSyncService::sync([$this->campus->id]);

        $this->assertSame([(string) $english->ID], $this->notices('low_sessions')->pluck('SourceID')->all());
    }

    public function test_low_lesson_notice_of_a_single_contract_keeps_its_stored_number(): void
    {
        $courses = [];
        foreach ([3, 2, 1, 0, null] as $remaining) {
            $courses[$remaining ?? 'null'] = $this->course(['Subject' => 'Math', 'RemainingSessions' => $remaining]);
        }

        NotificationSyncService::sync([$this->campus->id]);

        $rows = $this->notices('low_sessions');
        $this->assertSame([(string) $courses[2]->ID, (string) $courses[1]->ID], $rows->pluck('SourceID')->all());
        $this->assertSame(['剩餘 2 堂，請盡快安排續課。', '剩餘 1 堂，請盡快安排續課。'], $rows->pluck('Body')->all());
        $this->assertSame(['medium', 'high'], $rows->pluck('Severity')->all());
    }

    public function test_unpaid_notice_shows_the_plan_balance_and_never_turns_unknown_into_zero(): void
    {
        [$plan, $math, $english] = $this->sharedPlan(total: 20, debits: 6, stored: 0);
        $plan->update(['paid' => false]);
        StudentClass::whereIn('ID', [$math->ID, $english->ID])->update(['Paid' => 0]);
        $expected = [(string) $math->ID => ['剩餘 14 堂，狀態：未繳費', 14], (string) $english->ID => ['剩餘 14 堂，狀態：未繳費', 14]];
        foreach ([[5, '剩餘 5 堂，狀態：未繳費'], [0, '剩餘 0 堂，狀態：未繳費'], [null, '狀態：未繳費']] as [$remaining, $body]) {
            $expected[(string) $this->course(['Paid' => 0, 'RemainingSessions' => $remaining])->ID] = [$body, $remaining];
        }

        NotificationSyncService::sync([$this->campus->id]);

        $actual = $this->notices('tuition')->mapWithKeys(fn (Notification $n) => [$n->SourceID => [$n->Body, $n->Payload['remaining_sessions']]])->all();
        $this->assertSame($expected, $actual);
        $this->assertSame(['high'], $this->notices('tuition')->pluck('Severity')->unique()->all());
    }

    // ── ClosedCourseReminderCensus ───────────────────────────────────

    public function test_census_judges_a_closed_plan_by_its_ledger_not_its_cached_counter(): void
    {
        foreach ([['debits' => 6, 'cached' => 0], ['debits' => 19, 'cached' => 9], ['debits' => 20, 'cached' => 9]] as $case) {
            [$plan, $math, $english] = $this->sharedPlan(total: 20, debits: $case['debits'], stored: 0);
            $plan->update(['remaining_sessions' => $case['cached']]);
            StudentClass::whereIn('ID', [$math->ID, $english->ID])->update(['Stop' => 1, 'closed_reason' => 'completed']);
        }
        // An ordinary closed contract is not a plan and never counts here, whatever its number is.
        foreach ([1, 0, null] as $remaining) {
            $this->course(['Stop' => 1, 'closed_reason' => 'completed', 'RemainingSessions' => $remaining]);
        }

        $result = app(ClosedCourseReminderCensus::class)->run();

        $this->assertSame(2, $result['renewal_packages']); // 1 left and a true 0; the plan with 14 left is not running out
        $this->assertFalse($result['truncated']);
    }

    // ── ExceptionWorkflowCandidateGenerator ──────────────────────────

    #[DataProvider('bookingKinds')]
    public function test_makeup_slots_for_a_plan_member_read_the_stopped_contracts_plan(string $kind): void
    {
        [, $math] = $this->sharedPlan(total: 20, debits: 6, stored: 5);
        $case = $this->leaveCase($math);

        [, $stopped] = $this->sharedPlan(total: 20, debits: 6, stored: 0); // 14 left: its lesson still holds the time
        $this->stoppedBooking($stopped, $kind);
        $this->assertNotContains('09:00', $this->offered($case));

        $this->debit($stopped, 14); // the plan is now used up, though the member's own counter says 5
        $stopped->update(['RemainingSessions' => 5]);
        $this->assertContains('09:00', $this->offered($case));
    }

    #[DataProvider('bookingKinds')]
    public function test_makeup_slots_for_a_single_contract_keep_every_stored_number(string $kind): void
    {
        $case = $this->leaveCase($this->course(['RemainingSessions' => 8]));
        $stopped = $this->course(['SubjectID' => 2, 'RemainingSessions' => 2]);
        $this->stoppedBooking($stopped, $kind);
        $this->assertNotContains('09:00', $this->offered($case));

        // Only a known balance holds the time, as before: neither a true 0 nor a missing number does.
        foreach ([0, null] as $remaining) {
            $stopped->update(['RemainingSessions' => $remaining]);
            $this->assertContains('09:00', $this->offered($case));
        }

        // Held on #6612: a stopped plan member still counts with its stored number for an ordinary course.
        [, $member] = $this->sharedPlan(total: 20, debits: 6, stored: 0);
        $this->stoppedBooking($member, $kind);
        $this->assertContains('09:00', $this->offered($case));
    }

    /** @return array<string, array{string}> */
    public static function bookingKinds(): array
    {
        return ['lesson' => ['lesson'], 'schedule only' => ['schedule']];
    }

    // ── fixtures ─────────────────────────────────────────────────────

    /** @return list<int> course ids of the low_sessions events */
    private function lowDunning(bool $persist = false): array
    {
        $events = (new DunningService())->evaluateAll($this->campus->id, $persist);

        return array_column(array_values(array_filter($events, fn (array $e): bool => $e['rule_key'] === 'low_sessions')), 'student_class_id');
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Notification> */
    private function notices(string $type): \Illuminate\Database\Eloquent\Collection
    {
        return Notification::where('Type', $type)->whereNull('ResolvedAt')->orderBy('id')->get();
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

    private function leaveCase(StudentClass $course): ExceptionWorkflow
    {
        $missed = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => now()->addDays(2)->toDateString(),
            'StartTime' => '18:00:00', 'EndTime' => '19:00:00', 'Status' => 'leave']);

        return ExceptionWorkflow::create(['source_key' => "leave:{$missed->id}", 'campus_id' => $this->campus->id, 'student_id' => $this->student->id,
            'student_class_id' => $course->ID, 'class_session_id' => $missed->id, 'type' => 'student_leave', 'status' => 'open', 'severity' => 'medium']);
    }

    /** Stop the contract and leave it one 09:00-10:00 booking on the day the makeup is looked for. */
    private function stoppedBooking(StudentClass $course, string $kind): void
    {
        $course->update(['Stop' => 1]);
        $day = now()->addDays(5);
        if ($kind === 'lesson') {
            DB::table('ClassSession')->insert(['StudentClassID' => $course->ID, 'SessionDate' => $day->toDateString(), 'StartTime' => '09:00:00',
                'EndTime' => '10:00:00', 'Status' => 'scheduled', 'Note' => '', 'created_at' => now(), 'updated_at' => now()]);

            return;
        }
        DB::table('schedules')->insert(['student_id' => $this->student->id, 'student_course_id' => $course->ID, 'teacher_id' => 1,
            'branch_id' => $this->campus->id, 'day_of_week' => $day->dayOfWeekIso, 'schedule_date' => $day->toDateString(),
            'start_time' => '09:00', 'end_time' => '10:00', 'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<string> start times offered on that day */
    private function offered(ExceptionWorkflow $case): array
    {
        $day = now()->addDays(5)->toDateString();

        return array_column(app(ExceptionWorkflowCandidateGenerator::class)->preview($case->fresh(), $day, $day, 50), 'start_time');
    }
}
