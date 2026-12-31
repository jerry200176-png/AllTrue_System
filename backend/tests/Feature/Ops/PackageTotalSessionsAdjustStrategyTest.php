<?php

// ABOUTME: Locks the managed operation package-total-sessions-adjust: each clause of FSD-2026-12-30-PACKAGE-TOTAL-CUT it checks has a test that breaks it.
// ABOUTME: Ends with the whole HTTP flow on made-up data: machine draft and dry run, super admin approval, local execute, same result as the edit screen.

namespace Tests\Feature\Ops;

use App\Models\ApiClient;
use App\Models\AuthToken;
use App\Models\BugReport;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use App\Operations\Inapp\InappAgentClients;
use App\Operations\Inapp\InappStandingPolicy;
use App\Operations\PopOperationCatalog;
use App\Operations\PopOperationService;
use App\Operations\Strategies\PackageTotalSessionsAdjustStrategy;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

final class PackageTotalSessionsAdjustStrategyTest extends TestCase
{
    use RefreshDatabase;

    private const OP = 'package-total-sessions-adjust';
    private const ISSUE = 6781;
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $dir;
    private PopOperationService $service;
    private string $issueState = 'open';
    private int $students = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-30 10:00:00'));
        $this->dir = sys_get_temp_dir() . '/pop-total-' . bin2hex(random_bytes(6));
        File::copyDirectory(dirname(base_path()) . '/operations', $this->dir);
        file_put_contents($this->dir . '/deployment.json', json_encode(['backend_sha' => self::SHA]));
        $catalog = new PopOperationCatalog($this->dir . '/catalog.yaml');
        $this->app->instance(PopOperationCatalog::class, $catalog);
        $this->service = new PopOperationService($catalog, null, $this->dir . '/deployment.json');
        $this->app->instance(PopOperationService::class, $this->service);
        config(['pop_inapp.github_repo' => 'acme/school']);
        // The tracking issue of the report, as GitHub answers it; anything else never reaches the network.
        Http::fake(fn (Request $r) => match (true) {
            str_ends_with($r->url(), '/issues/' . self::ISSUE . '/comments') || str_contains($r->url(), '/issues/' . self::ISSUE . '/comments?') => Http::response([]),
            $r->url() === 'https://api.github.com/repos/acme/school/issues/' . self::ISSUE => Http::response(['number' => self::ISSUE,
                'repository_url' => 'https://api.github.com/repos/acme/school', 'state' => $this->issueState, 'state_reason' => null,
                'user' => ['login' => 'github-actions[bot]'], 'body' => 'SourceRef: alltrue:bug_report:' . (int) BugReport::query()->max('id')]),
            default => Http::response('', 599),
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** One lesson-count package: $used attended past lessons (each debited in the package ledger) and $future weekly planned ones. */
    private function package(int $total, int $used, int $future, int $campus = 1, string $mode = 'count', int $courses = 1): int
    {
        $student = ++$this->students;
        DB::table('Student')->insert(['id' => $student, 'name' => 's' . $student, 'CampusID' => $campus, 'ClassID' => 1, 'enable' => 1]);
        $pkg = (int) CoursePackage::create(['student_id' => $student, 'campus_id' => $campus, 'name' => 'plan', 'billing_mode' => $mode,
            'total_sessions' => $total, 'remaining_sessions' => $total - $used, 'used_sessions' => $used, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => false, 'stop' => false, 'enabled' => true])->id;
        for ($c = 0; $c < $courses; $c++) {
            $course = (int) DB::table('StudentClass')->insertGetId(['StudentID' => $student, 'GradeID' => 1, 'SubjectID' => $c + 1, 'TeacherID' => 1,
                'by1' => 1, 'Period' => 4, 'Pay' => 0, 'Rate' => 500, 'TotalHours' => 8, 'StartDate' => now()->subWeeks(20)->toDateString(),
                'ClassType' => 'one_on_one', 'ScheduleMode' => 'count', 'SessionCount' => $total, 'PackageTotalSessions' => $total, 'Stop' => 0,
                'Paid' => 0, 'Charge' => 500 * $total, 'PackageID' => $pkg]);
            for ($k = $c === 0 ? $used : 0; $k >= 1; $k--) {
                $done = ClassSession::create(['StudentClassID' => $course, 'SessionDate' => now()->subWeeks($k)->toDateString(),
                    'StartTime' => '16:00:00', 'EndTime' => '18:00:00', 'Status' => 'attended', 'Note' => '']);
                DB::table('package_session_ledger')->insert(['package_id' => $pkg, 'student_class_id' => $course,
                    'class_session_id' => $done->id, 'delta' => -1, 'reason' => 'attendance', 'created_at' => now()]);
            }
            for ($k = 1; $k <= $future; $k++) {
                ClassSession::create(['StudentClassID' => $course, 'SessionDate' => now()->addWeeks($k)->addDays($c)->toDateString(),
                    'StartTime' => '16:00:00', 'EndTime' => '18:00:00', 'Status' => 'scheduled', 'Note' => '']);
            }
        }

        return $pkg;
    }

    private function strategy(): PackageTotalSessionsAdjustStrategy
    {
        return app(PackageTotalSessionsAdjustStrategy::class);
    }

    /** @return list<int> the planned lessons a cut to $keep leaves out: the latest ones */
    private function tail(int $pkg, int $keep): array
    {
        $ids = ClassSession::whereIn('StudentClassID', StudentClass::where('PackageID', $pkg)->pluck('ID'))
            ->whereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted'])->orderBy('SessionDate')->orderBy('id')->pluck('id')->all();
        $ids = array_map('intval', array_slice($ids, $keep));
        sort($ids);

        return $ids;
    }

    private function params(int $pkg, int $newTotal, ?array $cancel = null, array $over = []): array
    {
        $p = $over + ['bug_id' => null, 'campus_id' => 1, 'decision_reference' => 'issue-6850', 'expected_cancel_session_ids' => $cancel ?? $this->tail($pkg, $newTotal),
            'expected_digest' => null, 'expected_total' => (int) CoursePackage::find($pkg)->total_sessions, 'github_issue_url' => null, 'new_total' => $newTotal,
            'package_id' => $pkg, 'request_id' => 'req-001'];

        // As the machine does: a first look answers the digest of what would be cancelled; the request then carries it.
        return ['expected_digest' => array_key_exists('expected_digest', $over) ? $over['expected_digest'] : (($this->strategy()->plan($p)['digest'] ?? '') ?: null)] + $p;
    }

    /** Everything a refused or failed request must leave as it was. */
    private function state(int $pkg): array
    {
        $courses = StudentClass::where('PackageID', $pkg)->orderBy('ID')->get(['ID', 'SessionCount', 'PackageTotalSessions', 'Charge', 'Rate']);

        return [CoursePackage::find($pkg)->only(['total_sessions', 'remaining_sessions', 'used_sessions']), $courses->toArray(),
            ClassSession::whereIn('StudentClassID', $courses->pluck('ID'))->orderBy('id')->pluck('Status', 'id')->all(),
            DB::table('package_session_ledger')->where('package_id', $pkg)->count()];
    }

    private function openReport(int $campus = 1, string $status = 'triaged'): int
    {
        $reporter = User::create(['LoginName' => 'rep' . uniqid() . '@test.com', 'Name' => 'R', 'PSW' => 'x', 'type' => 'A', 'phone' => rand(900000000, 999999999)])->id;

        return BugReport::create(['CampusID' => $campus, 'reporter_user_id' => $reporter, 'title' => 'T', 'description' => 'D', 'severity' => 'low', 'status' => $status])->id;
    }

    public function test_plan_lists_the_lessons_a_cut_cancels_by_id_only_and_writes_nothing(): void
    {
        $pkg = $this->package(12, 2, 10);
        $before = $this->state($pkg);

        $plan = $this->strategy()->plan($this->params($pkg, 8));

        $this->assertTrue($plan['ok'], json_encode($plan['errors']));
        $this->assertSame([12, 8, $this->tail($pkg, 8)], [$plan['from_total'], $plan['to_total'], array_column($plan['cancel_sessions'], 'session_id')]);
        $this->assertDatabaseCount('course_package_session_changes', 0);
        $this->assertCount(4, $plan['cancel_sessions']);
        $this->assertSame(['session_id', 'course_id', 'date', 'start', 'end'], array_keys($plan['cancel_sessions'][0]));
        $this->assertSame($before, $this->state($pkg));
    }

    /** One row per hard clause: [clause, expected error, how to break it]. A hard clause refuses a human approval too. */
    public static function hardRefusals(): array
    {
        return [
            'clause 1: monthly package' => ['monthly_package_refused', 'monthly'],
            'clause 2: a raise' => ['only_a_cut_is_allowed', 'raise'],
            'clause 2: no change' => ['only_a_cut_is_allowed', 'same'],
            'clause 3: below used lessons' => ['below_used_sessions', 'below_used'],
            'clause 3: below used by the ledger' => ['below_used_sessions', 'below_ledger'],
            'clause 4: list differs by one lesson' => ['cancel_list_mismatch', 'list'],
            'clause 4: a listed lesson has a sign-in' => ['cancel_session_referenced', 'signin'],
            'clause 4: a listed lesson has a debit' => ['cancel_session_referenced', 'debit'],
            'clause 4: a listed lesson has an assessment' => ['cancel_session_referenced', 'assessment'],
            'clause 4: a listed lesson is not in the future' => ['cancel_session_not_future', 'past'],
            'clause 4: a listed lesson has a substitute or make-up booking that day' => ['cancel_session_referenced', 'booking'],
            'clause 4: a listed lesson moved to another time since the review' => ['digest_mismatch', 'moved'],
            'clause 4: no reviewed digest' => ['digest_mismatch', 'no_digest'],
            'clause 4: a listed lesson ends at another time since the review' => ['digest_mismatch', 'end_moved'],
            'clause 4: the package gained a member course since the review' => ['digest_mismatch', 'member_added'],
            'campus scope: package of another campus' => ['package_outside_campus', 'campus'],
            'campus scope: a member student of another campus' => ['package_outside_campus', 'member_campus'],
            'campus scope: the package row itself is of another campus' => ['package_outside_campus', 'package_row_campus'],
            'campus scope: report of another campus' => ['report_outside_campus', 'report_campus'],
            'reviewed total is stale' => ['expected_total_mismatch', 'total'],
        ];
    }

    /** @dataProvider hardRefusals */
    public function test_each_broken_hard_clause_is_refused_and_execute_writes_nothing(string $error, string $break): void
    {
        $pkg = $this->package(12, 2, 10, 1, $break === 'monthly' ? 'date' : 'count');
        $p = $this->params($pkg, 8);
        $last = (int) end($p['expected_cancel_session_ids']);
        match ($break) {
            'raise' => $p = $this->params($pkg, 13, []),
            'same' => $p = $this->params($pkg, 12, []),
            'below_used' => $p = $this->params($pkg, 1),
            // The stored counter says 0 used; the ledger still holds 2 debits. The larger number decides.
            'below_ledger' => [CoursePackage::whereKey($pkg)->update(['used_sessions' => 0]), $p = $this->params($pkg, 1)],
            'list' => array_pop($p['expected_cancel_session_ids']),
            'signin' => StudentSignIn::create(['StudentClassID' => ClassSession::find($last)->StudentClassID, 'StudentID' => 1, 'ClassSessionID' => $last, 'Status' => 'leave',
                'SignInDT' => now()->toDateTimeString(), 'SignOutDT' => now()->toDateTimeString()]),
            'debit' => DB::table('package_session_ledger')->insert([['package_id' => $pkg, 'student_class_id' => ClassSession::find($last)->StudentClassID,
                'class_session_id' => $last, 'delta' => -1, 'reason' => 'attendance', 'created_at' => now()], ['package_id' => $pkg,
                'student_class_id' => ClassSession::find($last)->StudentClassID, 'class_session_id' => $last, 'delta' => 1, 'reason' => 'reversal', 'created_at' => now()]]),
            'assessment' => DB::table('LearningRecord')->insert(['StudentClassID' => ClassSession::find($last)->StudentClassID, 'ClassSessionID' => $last,
                'TeacherID' => 1, 'Content' => '']),
            'past' => Carbon::setTestNow(now()->addWeeks(9)),
            'booking' => DB::table('schedules')->insert(['student_id' => 1, 'teacher_id' => 1, 'subject' => 'Math', 'day_of_week' => 1, 'start_time' => '16:00',
                'end_time' => '18:00', 'duration_hours' => 2, 'class_type' => 'one_on_one', 'status' => 'scheduled', 'type' => 'normal', 'deduction' => 0, 'branch_id' => 1,
                'schedule_date' => substr((string) ClassSession::find($last)->SessionDate, 0, 10), 'student_course_id' => ClassSession::find($last)->StudentClassID,
                'created_at' => now(), 'updated_at' => now()]),
            // Still the latest lesson, so the id list is unchanged; only the slot the approver saw is different.
            'moved' => ClassSession::whereKey($last)->update(['StartTime' => '19:00:00', 'EndTime' => '21:00:00']),
            'no_digest' => $p['expected_digest'] = null,
            'end_moved' => ClassSession::whereKey($last)->update(['EndTime' => '17:00:00']),
            // A stopped member changes neither the total nor the cancel list; the approver still saw a different set of courses.
            'member_added' => DB::table('StudentClass')->insert(['StudentID' => CoursePackage::find($pkg)->student_id, 'GradeID' => 1, 'SubjectID' => 9, 'TeacherID' => 1,
                'by1' => 1, 'Period' => 4, 'Pay' => 0, 'Rate' => 500, 'TotalHours' => 8, 'StartDate' => now()->toDateString(), 'ClassType' => 'one_on_one',
                'ScheduleMode' => 'count', 'SessionCount' => 12, 'PackageTotalSessions' => 12, 'Stop' => 1, 'Paid' => 0, 'Charge' => 0, 'PackageID' => $pkg]),
            'campus' => $p['campus_id'] = 2,
            'package_row_campus' => CoursePackage::whereKey($pkg)->update(['campus_id' => 2]),
            'member_campus' => DB::table('Student')->where('id', CoursePackage::find($pkg)->student_id)->update(['CampusID' => 2]),
            'report_campus' => $p = ['bug_id' => $this->openReport(2), 'github_issue_url' => 'https://github.com/acme/school/issues/' . self::ISSUE] + $p,
            'total' => $p['expected_total'] = 11,
            default => null,
        };
        $before = $this->state($pkg);

        $plan = $this->strategy()->plan($p);

        $this->assertFalse($plan['ok']);
        $this->assertContains($error, $plan['errors'], json_encode($plan['errors']));
        try {
            $this->strategy()->execute($plan, ['operation_id' => 'none']);
            $this->fail('a refused plan must not execute');
        } catch (RuntimeException $e) {
            $this->assertSame('package_total_adjust_plan_not_ready', $e->getMessage());
        }
        $this->assertSame($before, $this->state($pkg));
    }

    public function test_malformed_parameters_are_refused_before_any_read(): void
    {
        $pkg = $this->package(12, 2, 10);
        foreach ([['package_id' => '5'], ['new_total' => -1], ['expected_cancel_session_ids' => [3, 3]], ['expected_cancel_session_ids' => [5, 2]],
            ['request_id' => 'X'], ['expected_digest' => 'abc'], ['expected_digest' => ''], ['bug_id' => 4], ['github_issue_url' => 'https://github.com/acme/school/issues/1'], ['decision_reference' => '']] as $bad) {
            $plan = $this->strategy()->plan($bad + $this->params($pkg, 8));
            $this->assertSame([false, 'parameters_invalid'], [$plan['ok'], $plan['errors'][0]], json_encode($bad));
        }
    }

    /** Clause 4 again at the write: what was reviewed must still be true under the lock, or nothing is written. */
    public function test_a_lesson_that_changes_between_review_and_execute_stops_the_write(): void
    {
        $pkg = $this->package(12, 2, 10);
        $p = $this->params($pkg, 8);
        $plan = $this->strategy()->plan($p);
        $taken = (int) $p['expected_cancel_session_ids'][0];
        foreach ([['StartTime' => '19:00:00'], ['Status' => 'attended']] as $change) {
            ClassSession::whereKey($taken)->update($change);
            $before = $this->state($pkg);
            try {
                $this->strategy()->execute($plan, ['operation_id' => 'none']);
                $this->fail('drift must stop the write');
            } catch (RuntimeException $e) {
                $this->assertSame('package_total_adjust_drift', $e->getMessage());
            }
            $this->assertSame($before, $this->state($pkg));
        }
    }

    /** Clause 5 kept: the cut changes lesson counts and lesson status only. */
    public function test_execute_cuts_the_total_and_leaves_money_and_ledgers_alone(): void
    {
        $pkg = $this->package(12, 2, 10);
        $course = (int) StudentClass::where('PackageID', $pkg)->value('ID');
        DB::table('session_deduction_ledger')->insert(['student_class_id' => $course, 'class_session_id' => 0, 'event_type' => 'deduct', 'source' => 'attendance', 'created_at' => now()]);
        $money = fn (): array => [DB::table('package_session_ledger')->orderBy('id')->get()->toJson(), DB::table('session_deduction_ledger')->orderBy('id')->get()->toJson(),
            DB::table('Invoice')->count(), DB::table('InvoiceItem')->count(), DB::table('Payment')->count(), DB::table('payment_reports')->count(),
            StudentClass::find($course)->only(['Charge', 'Rate', 'Pay', 'Paid']), CoursePackage::find($pkg)->only(['rate', 'rate_unit', 'paid'])];
        $before = $money();
        $rows = ClassSession::count();
        $p = $this->params($pkg, 8);

        $result = $this->strategy()->execute($this->strategy()->plan($p), ['operation_id' => 'none']);

        $this->assertTrue($result['ok']);
        $this->assertSame($before, $money());
        $this->assertSame([8, 6, 2], array_values(CoursePackage::find($pkg)->only(['total_sessions', 'remaining_sessions', 'used_sessions'])));
        $this->assertSame([8, 8], array_values(StudentClass::find($course)->only(['SessionCount', 'PackageTotalSessions'])));
        // Clause 10: the lessons are kept as cancelled rows, never deleted, and the receipt names them and how it was approved.
        $this->assertSame($rows, ClassSession::count());
        $this->assertSame(array_fill(0, 4, 'cancelled'), ClassSession::whereIn('id', $p['expected_cancel_session_ids'])->pluck('Status')->all());
        $this->assertSame([$p['expected_cancel_session_ids'], 'human', 12, 8], [$result['cancelled_session_ids'], $result['approval_kind'], $result['snapshot']['from_total'], $result['to_total']]);
        $this->assertSame(['scheduled'], array_values(array_unique(array_column($result['snapshot']['sessions'], 'Status'))));
        $audit = DB::table('security_audit_events')->where('event_type', 'pop.package_total_sessions_adjust')->sole();
        // Decoded and read key by key: the database may store JSON with its own spacing and key order.
        $meta = json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['human', 12, 8, 4], [$meta['verification_method'], $meta['old_session_count'], $meta['new_session_count'], $meta['row_count']]);
        $this->assertTrue($this->strategy()->verify($this->strategy()->plan($p), $result)['ok']);
    }

    /** Clause 5 broken: if cutting ever starts to write a ledger, the whole request rolls back. */
    public function test_a_ledger_write_during_the_cut_rolls_everything_back(): void
    {
        $pkg = $this->package(12, 2, 10);
        $before = $this->state($pkg);
        ClassSession::updated(function (ClassSession $s) use ($pkg): void {
            if ($s->Status === 'cancelled') {
                DB::table('package_session_ledger')->insert(['package_id' => $pkg, 'student_class_id' => $s->StudentClassID,
                    'class_session_id' => $s->id, 'delta' => 1, 'reason' => 'reversal', 'created_at' => now()]);
            }
        });

        try {
            $this->strategy()->execute($this->strategy()->plan($this->params($pkg, 8)), ['operation_id' => 'none']);
            $this->fail('a billing-side write must stop the cut');
        } catch (RuntimeException $e) {
            $this->assertSame('package_total_adjust_billing_boundary_changed', $e->getMessage());
        } finally {
            ClassSession::flushEventListeners();
        }
        $this->assertSame($before, $this->state($pkg));
    }

    /** Clause 10 broken: a lesson that vanished instead of being cancelled stops the request. */
    public function test_a_deleted_lesson_fails_the_write_and_the_later_check(): void
    {
        $pkg = $this->package(12, 2, 10);
        $p = $this->params($pkg, 8);
        $result = $this->strategy()->execute($this->strategy()->plan($p), ['operation_id' => 'none']);
        DB::table('ClassSession')->where('id', $p['expected_cancel_session_ids'][0])->delete();

        $this->assertContains('cancelled_lessons_not_kept', $this->strategy()->verify($this->strategy()->plan($p), $result)['errors']);
        DB::table('StudentClass')->where('PackageID', $pkg)->update(['SessionCount' => 9]);
        $this->assertContains('member_counts_differ', $this->strategy()->verify($this->strategy()->plan($p), $result)['errors']);
        DB::table('course_packages')->where('id', $pkg)->update(['total_sessions' => 9]);
        $this->assertContains('total_not_applied', $this->strategy()->verify($this->strategy()->plan($p), $result)['errors']);
    }

    /** Clause 10 broken at the write: a lesson removed instead of kept as cancelled rolls the request back. */
    public function test_a_lesson_deleted_during_the_cut_rolls_everything_back(): void
    {
        $pkg = $this->package(12, 2, 10);
        $before = $this->state($pkg);
        ClassSession::updated(fn (ClassSession $s) => $s->Status === 'cancelled' ? DB::table('ClassSession')->where('id', $s->id)->delete() : null);

        try {
            $this->strategy()->execute($this->strategy()->plan($this->params($pkg, 8)), ['operation_id' => 'none']);
            $this->fail('a deleted lesson must stop the cut');
        } catch (RuntimeException $e) {
            $this->assertSame('package_total_adjust_cancel_result_mismatch', $e->getMessage());
        } finally {
            ClassSession::flushEventListeners();
        }
        $this->assertSame($before, $this->state($pkg));
    }

    /** Clause 10: a request a standing rule approved is marked so in its receipt and audit row, for the weekly correction list. */
    public function test_a_policy_approved_run_is_marked_standing(): void
    {
        $pkg = $this->package(12, 2, 10);
        $request = '11111111-1111-4111-8111-111111111111';
        DB::table('pop_approval_events')->insert(['operation_id' => $request, 'event_type' => 'approved', 'approval_reference' => 'x', 'approver' => 'policy:x@1',
            'approver_role' => 'policy', 'commit_sha' => self::SHA, 'phase' => 'execute', 'parameters_hash' => 'h', 'expires_at' => now(), 'created_at' => now()]);

        $result = $this->strategy()->execute($this->strategy()->plan($this->params($pkg, 8)), ['operation_id' => $request]);

        $this->assertSame('standing', $result['approval_kind']);
        $this->assertSame('standing', json_decode((string) DB::table('security_audit_events')->where('event_type', 'pop.package_total_sessions_adjust')->value('metadata'), true, 512, JSON_THROW_ON_ERROR)['verification_method']);
    }

    /** Clauses 6 and 8 decide only whether a standing rule may approve; they are reported, and a person can still approve. */
    public function test_report_evidence_and_cut_size_are_reported_as_standing_blockers(): void
    {
        $small = $this->package(12, 2, 10);
        $big = $this->package(60, 2, 0);
        $url = 'https://github.com/acme/school/issues/' . self::ISSUE;
        $blockers = fn (array $p): array => $this->strategy()->plan($p)['policy_blockers'];

        $this->assertSame(['report_evidence_missing'], $blockers($this->params($small, 8)));
        $closed = ['bug_id' => $this->openReport(1, 'closed'), 'github_issue_url' => $url];
        $this->assertSame(['report_not_open'], $blockers($closed + $this->params($small, 8)));
        $open = ['bug_id' => $this->openReport(), 'github_issue_url' => $url];
        $this->assertSame([], $blockers($open + $this->params($small, 8)));
        $this->assertSame([], $blockers($open + $this->params($big, 30)), 'a cut of exactly 30 is inside the limit');
        $this->assertSame(['cut_exceeds_standing_limit'], $blockers($open + $this->params($big, 29)));
        $this->issueState = 'closed';
        $this->assertSame(['tracking_issue_not_open'], $blockers($open + $this->params($small, 8)));
        $this->assertTrue($this->strategy()->plan($open + $this->params($small, 8))['ok'], 'a blocker is not a refusal');
    }

    public function test_a_shared_plan_gives_up_its_latest_lessons_across_subjects(): void
    {
        $pkg = $this->package(8, 0, 4, 1, 'count', 2);
        $p = $this->params($pkg, 6);

        $this->assertCount(2, $p['expected_cancel_session_ids']);
        $result = $this->strategy()->execute($this->strategy()->plan($p), ['operation_id' => 'none']);
        $this->assertSame($p['expected_cancel_session_ids'], $result['cancelled_session_ids']);
        $this->assertSame(6, ClassSession::whereIn('StudentClassID', StudentClass::where('PackageID', $pkg)->pluck('ID'))->where('Status', 'scheduled')->count());
    }

    public function test_managed_cuts_are_recorded_once_per_pool_in_order_and_never_as_renewals(): void
    {
        $pkg = $this->package(12, 2, 5, 1, 'count', 2);
        foreach ([10, 8] as $total) {
            $plan = $this->strategy()->plan($this->params($pkg, $total, null, ['request_id' => 'cut-'.$total]));
            $this->assertTrue($plan['ok']);
            $this->strategy()->execute($plan, []);
        }
        $rows = DB::table('course_package_session_changes')->where('package_id', $pkg)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([0, $rows[0]->id], $rows->pluck('previous_revision')->all());
        $this->assertSame(['adjust', 'adjust'], $rows->pluck('kind')->all());
        $this->assertSame([12, 10], $rows->pluck('total_before')->all());
        $this->assertSame([10, 8], $rows->pluck('total_after')->all());
        $this->assertSame([10, 8], $rows->pluck('remaining_before')->all());
        $this->assertSame([8, 6], $rows->pluck('remaining_after')->all());
        foreach ($rows as $row) {
            $this->assertSame(2, $row->used_before);
            $this->assertSame(0, $row->actor_id);
            $this->assertNull($row->member_id);
            $this->assertDatabaseHas('security_audit_events', ['correlation_id' => $row->request_id, 'event_type' => 'pop.package_total_sessions_adjust']);
        }
    }

    public function test_failed_history_write_rolls_back_a_managed_cut_and_its_cancellations(): void
    {
        $pkg = $this->package(12, 2, 10);
        $before = $this->state($pkg);
        $plan = $this->strategy()->plan($this->params($pkg, 8));
        DB::connection()->beforeExecuting(static function (string $sql) {
            if (str_starts_with(strtolower($sql), 'insert into `course_package_session_changes`')) {
                throw new RuntimeException('history unavailable');
            }
        });
        try {
            $this->strategy()->execute($plan, []);
            $this->fail('A cut without its history must not commit');
        } catch (RuntimeException $error) {
            $this->assertSame('history unavailable', $error->getMessage());
        }
        $this->assertSame($before, $this->state($pkg));
        $this->assertDatabaseCount('course_package_session_changes', 0);
    }

    /** Fixed seed: whatever the mix of used and planned lessons, a cut never leaves more live lessons than the new total and never cancels a taught one. */
    public function test_any_mix_of_used_and_planned_lessons_ends_within_the_new_total(): void
    {
        mt_srand(6850);
        for ($i = 0; $i < 12; $i++) {
            $used = mt_rand(0, 6);
            $future = mt_rand(0, 12);
            $total = $used + $future + mt_rand(0, 3);
            $new = mt_rand(max(1, $used), max(1, $used, $total - 1)); // a total of 0 is not a cut but ending the plan; refused as malformed
            $pkg = $this->package($total, $used, $future);
            $plan = $this->strategy()->plan($this->params($pkg, $new));
            if ($new >= $total) {
                $this->assertFalse($plan['ok']);
                continue;
            }
            $this->assertTrue($plan['ok'], "case {$i}: " . json_encode($plan['errors']));
            $this->strategy()->execute($plan, ['operation_id' => 'none']);
            $course = StudentClass::where('PackageID', $pkg)->value('ID');
            $this->assertLessThanOrEqual($new, ClassSession::where('StudentClassID', $course)->whereNotIn('Status', ['cancelled'])->count(), "case {$i}");
            $this->assertSame($used, ClassSession::where('StudentClassID', $course)->where('Status', 'attended')->count(), "case {$i}");
        }
    }

    /** #6913: on the report itself head office sees whose plan, both totals and every lesson that goes, then approves that request. */
    public function test_head_office_reviews_and_approves_a_waiting_cut_on_its_report(): void
    {
        $pkg = $this->package(12, 2, 10);
        Student::whereKey(CoursePackage::find($pkg)->student_id)->update(['name' => '合成學生']);
        $subject = StudentClass::where('PackageID', $pkg)->firstOrFail()->displaySubjectName();
        $bug = $this->openReport();
        $p = $this->params($pkg, 8, null, ['bug_id' => $bug, 'github_issue_url' => 'https://github.com/acme/school/issues/' . self::ISSUE]);
        $id = (string) $this->service->createDraft(self::OP, $p, 'idem-card', 'machine:api-client:7', 'pop_machine', [1], 7)['id'];
        $hq = User::create(['LoginName' => 'hq@test.com', 'Name' => 'U', 'PSW' => 'x', 'type' => 'S', 'phone' => 912345678]);
        AuthToken::create(['user_id' => $hq->id, 'token' => 'hq-token', 'expires_at' => now()->addDay()]);
        $this->withHeaders(['Authorization' => 'Bearer hq-token', 'Accept' => 'application/json']);
        $read = fn (?int $report = null) => $this->getJson('/api/v1/pop/operations/inapp-logged-reviews/' . ($report ?? $bug))->assertOk();
        $read()->assertJsonPath('data', null); // not previewed yet
        $this->service->runDryRun($id, 'machine:api-client:7', 7, 'pop_machine', [1]);
        $before = $this->state($pkg);

        $case = $read()->json('data');
        $lessons = ClassSession::whereIn('id', $this->tail($pkg, 8))->orderBy('SessionDate')->pluck('SessionDate')
            ->map(fn ($day) => ['subject' => $subject, 'date' => substr((string) $day, 0, 10), 'start' => '16:00', 'end' => '18:00'])->all();
        $this->assertSame(['kind' => 'package_total_cut', 'state' => 'ready', 'request_id' => $id, 'commit_sha' => self::SHA, 'student' => '合成學生', 'plan' => 'plan',
            'used' => 2, 'before' => ['total' => 12, 'remaining' => 10], 'after' => ['total' => 8, 'remaining' => 6], 'lessons' => $lessons], $case);
        $this->assertCount(4, $case['lessons']);
        $this->assertSame($before, $this->state($pkg));
        $read($this->openReport())->assertJsonPath('data', null); // another report never shows it
        // The issue names the newest report; put it back on the cited one before going on.
        BugReport::whereKey(BugReport::max('id'))->delete();

        // A listed lesson moved since the preview: the reason is shown, and nothing to approve.
        $last = (int) max($p['expected_cancel_session_ids']);
        ClassSession::whereKey($last)->update(['StartTime' => '19:00:00', 'EndTime' => '21:00:00']);
        $read()->assertExactJson(['data' => ['kind' => 'package_total_cut', 'state' => 'stale']]);
        ClassSession::whereKey($last)->update(['StartTime' => '16:00:00', 'EndTime' => '18:00:00']);

        $this->postJson("/api/v1/pop/operations/requests/{$id}/approvals", ['approval_reference' => 'founder-go-card', 'commit_sha' => $case['commit_sha']])->assertOk();
        $read()->assertJsonPath('data', null);
        $this->assertSame($before, $this->state($pkg), 'approval alone writes nothing');
        $this->artisan('pop:execute-approved', ['--request' => $id])->assertExitCode(0);
        $this->assertSame(8, (int) CoursePackage::find($pkg)->total_sessions);
    }

    /** No standing rule covers this operation here: each request needs a super admin, and nothing else can approve it. */
    public function test_only_a_super_admin_approves_and_a_policy_or_machine_approval_is_refused(): void
    {
        $catalog = app(PopOperationCatalog::class);
        $roles = new ReflectionMethod(PopOperationService::class, 'approvalRoles');
        $this->assertSame(['super_admin'], $roles->invoke($this->service, $catalog->operation(self::OP)));
        $this->assertFalse(InappStandingPolicy::governs($catalog->operation(self::OP)));
        // The catalog entry is part of the contract: change any of these and no role can approve (fail closed).
        foreach (['approval_policy' => 'x', 'founder_approval_required' => false, 'execution_authority' => 'x', 'approval_required' => false,
            'transaction_required' => false, 'snapshot_required' => false, 'verification_required' => false, 'strategy_class' => 'x'] as $key => $value) {
            $this->assertFalse(PackageTotalSessionsAdjustStrategy::governs([$key => $value] + $catalog->operation(self::OP)), $key);
        }
        // The write and its receipt commit together or not at all.
        $this->assertTrue((new ReflectionMethod(PopOperationService::class, 'dbOnlyExactRepair'))->invoke($this->service, PackageTotalSessionsAdjustStrategy::class));
        $pkg = $this->package(12, 2, 10);
        $id = (string) $this->service->createDraft(self::OP, $this->params($pkg, 8), 'idem-total-1', 'machine:api-client:7', 'pop_machine', [1], 7)['id'];
        $this->service->runDryRun($id, 'machine:api-client:7', 7, 'pop_machine', [1]);

        foreach ([fn () => $this->service->recordPolicyDecision($id, new InappStandingPolicy($catalog), []),
            fn () => $this->service->approve($id, 'founder-go-6850', 'machine:api-client:7', 'pop_machine', self::SHA, 7, [1]),
            fn () => $this->service->approve($id, 'founder-go-6850', 'user:9', 'director', self::SHA, 9, [1])] as $attempt) {
            try {
                $attempt();
                $this->fail('only a super admin may approve');
            } catch (RuntimeException) {
            }
        }
        $this->assertSame('awaiting_approval', DB::table('pop_operation_requests')->where('id', $id)->value('status'));
        $this->assertSame(12, (int) CoursePackage::find($pkg)->total_sessions);
    }

    /** The machine's own campus scope is checked at the door, before the strategy looks at the package. */
    public function test_a_machine_of_another_campus_cannot_draft(): void
    {
        $pkg = $this->package(12, 2, 10);
        $this->expectExceptionMessage('POP campus is outside the actor scope.');
        $this->service->createDraft(self::OP, $this->params($pkg, 8), 'idem-total-2', 'machine:api-client:7', 'pop_machine', [2], 7);
    }

    /** Made-up data through the real routes: the managed path cancels the same lessons as the director's edit screen. */
    public function test_full_http_flow_matches_the_edit_screen(): void
    {
        $screen = $this->package(12, 2, 10);
        $managed = $this->package(12, 2, 10);
        $offsets = fn (int $pkg): array => ClassSession::whereIn('StudentClassID', StudentClass::where('PackageID', $pkg)->pluck('ID'))
            ->where('Status', 'cancelled')->orderBy('SessionDate')->pluck('SessionDate')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $login = function (string $type, bool $campus): array {
            $user = User::create(['LoginName' => $type . uniqid() . '@test.com', 'Name' => 'U', 'PSW' => 'x', 'type' => $type, 'phone' => rand(900000000, 999999999)]);
            if ($campus) UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
            AuthToken::create(['user_id' => $user->id, 'token' => $token = bin2hex(random_bytes(16)), 'expires_at' => now()->addDay()]);

            return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        };
        $this->withHeaders($login('A', true))->putJson("/api/v1/course-packages/{$screen}", ['total_sessions' => 8])->assertOk();

        (new ApiClient(['Name' => 'pop-total', 'ApiKeyHash' => hash('sha256', 'machine-key'), 'CampusID' => 1, 'Active' => 1,
            'Purpose' => 'pop_control_plane', 'Scopes' => ['pop:draft', 'pop:dry-run']]))->save();
        $machine = ['X-POP-MACHINE-KEY' => 'machine-key', 'Accept' => 'application/json'];
        $this->flushHeaders();
        // First draft with an empty list: the dry run fails and answers with the lessons it would cancel.
        $probe = $this->withHeaders($machine)->postJson('/api/v1/pop/machine/operations/' . self::OP . '/draft',
            ['parameters' => $this->params($managed, 8, [], ['expected_digest' => null]), 'idempotency_key' => 'idem-probe'])->assertCreated()->json('data.id');
        $this->withHeaders($machine)->postJson("/api/v1/pop/machine/operations/requests/{$probe}/dry-run")->assertStatus(422);
        $seen = json_decode((string) DB::table('pop_execution_records')->where('operation_id', $probe)->value('payload'), true)['plan'];
        $listed = array_column($seen['cancel_sessions'], 'session_id');
        $this->assertSame(12, (int) CoursePackage::find($managed)->total_sessions);

        $id = $this->withHeaders($machine)->postJson('/api/v1/pop/machine/operations/' . self::OP . '/draft',
            ['parameters' => $this->params($managed, 8, $listed, ['request_id' => 'req-002', 'expected_digest' => $seen['digest']]), 'idempotency_key' => 'idem-real'])->assertCreated()->json('data.id');
        $this->withHeaders($machine)->postJson("/api/v1/pop/machine/operations/requests/{$id}/dry-run")->assertOk();
        $this->flushHeaders();
        $this->withHeaders($login('S', false))->postJson("/api/v1/pop/operations/requests/{$id}/approvals",
            ['approval_reference' => 'founder-go-6850', 'commit_sha' => self::SHA])->assertOk()->assertJsonPath('data.ready', true);
        $this->assertSame(12, (int) CoursePackage::find($managed)->total_sessions, 'approval alone writes nothing');

        $this->artisan('pop:execute-approved', ['--request' => $id])->assertExitCode(0);

        $this->assertSame('succeeded', DB::table('pop_operation_requests')->where('id', $id)->value('status'));
        $this->assertSame(8, (int) CoursePackage::find($managed)->total_sessions);
        $this->assertSame($offsets($screen), $offsets($managed));
        $this->assertCount(4, $offsets($managed));
        $this->assertSame(1, DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'execute')->where('result', 'succeeded')->count());

        $this->flushHeaders();
        $member = StudentClass::where('PackageID', $managed)->value('ID');
        $this->withHeaders($login('A', true))->getJson("/api/v1/course-packages/{$managed}?changes_for_member={$member}")
            ->assertOk()->assertJsonCount(1, 'changes')->assertJsonPath('changes.0.kind', 'adjust')
            ->assertJsonPath('changes.0.total_before', 12)->assertJsonPath('changes.0.total_after', 8);
        // A form left open before the approved cut cannot silently restore its old total.
        $this->putJson("/api/v1/course-packages/{$managed}", ['total_sessions' => 12])->assertStatus(409);
        $this->assertSame(8, (int) CoursePackage::find($managed)->total_sessions);
        $this->assertSame(1, DB::table('course_package_session_changes')->where('package_id', $managed)->count());
    }

    /** The in-app agent proposes and previews with its own key; the approval stays a head-office person's, one request at a time. */
    public function test_the_inapp_agent_drafts_and_previews_a_reported_cut_that_only_head_office_approves(): void
    {
        [$key, , $issuer] = $this->agent();
        $pkg = $this->package(12, 2, 10);
        $over = $this->reported();

        // A first look answers which lessons would be cancelled; the second request carries that list.
        $probe = $this->agentPreview($key, $this->params($pkg, 8, [], $over + ['expected_digest' => null]), 'agent-look');
        $probe->assertStatus(422);
        $listed = array_column($probe->json('data.plan.cancel_sessions'), 'session_id');
        $this->assertSame($this->tail($pkg, 8), $listed);
        $dryRun = $this->agentPreview($key, $this->params($pkg, 8, $listed, $over + ['expected_digest' => $probe->json('data.plan.digest')]), 'agent-real');
        $dryRun->assertOk()->assertJsonPath('data.result', 'succeeded');
        $id = (string) $dryRun->json('data.operation_id');

        $approve = "/api/v1/pop/operations/requests/{$id}/approvals";
        $body = ['approval_reference' => 'founder-go-693', 'commit_sha' => self::SHA];
        $this->withHeaders(['X-POP-MACHINE-KEY' => $key, 'Accept' => 'application/json'])->postJson($approve, $body)->assertUnauthorized();
        $this->flushHeaders();
        $this->postJson($approve, $body, $this->login('A'))->assertStatus(422);
        $this->assertSame([], (new InappStandingPolicy(app(PopOperationCatalog::class)))->approvePending($this->service)['approved'] ?? []);
        $this->assertSame('skipped', $this->service->runApprovedLocally($id)['status']);
        $this->assertSame(['awaiting_approval', 0, 12], [DB::table('pop_operation_requests')->where('id', $id)->value('status'),
            DB::table('pop_approval_events')->where('operation_id', $id)->count(), (int) CoursePackage::find($pkg)->total_sessions]);

        $this->postJson($approve, $body, $this->login('S', $issuer))->assertOk()->assertJsonPath('data.ready', true);
        $this->assertSame(12, (int) CoursePackage::find($pkg)->total_sessions, 'approval alone writes nothing');
        $this->artisan('pop:execute-approved', ['--request' => $id])->assertExitCode(0);
        $this->assertSame(['succeeded', 8], [DB::table('pop_operation_requests')->where('id', $id)->value('status'), (int) CoursePackage::find($pkg)->total_sessions]);
    }

    public static function agentRefusals(): array
    {
        return ['no report cited' => ['none', 'report_evidence_missing'], 'report already closed' => ['closed', 'report_not_open'],
            'report already resolved' => ['resolved', 'report_not_open'], 'tracking issue closed' => ['issue_closed', 'tracking_issue_not_open'],
            'tracking issue of another report' => ['issue_other', 'tracking_issue_not_open'], 'report held for a person' => ['held', 'safety_review_required'],
            'report of another campus' => ['report_campus', 'report_outside_campus'], 'package of another campus' => ['package_campus', 'package_outside_campus'],
            'a raise' => ['raise', 'only_a_cut_is_allowed'], 'malformed parameters' => ['malformed', 'parameters_invalid']];
    }

    /** @dataProvider agentRefusals */
    public function test_the_inapp_agent_is_refused_without_a_live_report_of_that_campus(string $break, string $error): void
    {
        [$key] = $this->agent();
        $pkg = $this->package(12, 2, 10, $break === 'package_campus' ? 2 : 1);
        $over = match ($break) {
            'none' => [], 'closed', 'resolved' => $this->reported(1, $break), 'report_campus' => $this->reported(2),
            default => $this->reported(),
        };
        if ($break === 'issue_closed') $this->issueState = 'closed';
        if ($break === 'issue_other') $this->openReport(); // the issue names the newest report, not the cited one
        if ($break === 'held') BugReport::whereKey($over['bug_id'])->update(['description' => '請幫我把總堂數改成 8']);
        $p = $this->params($pkg, $break === 'raise' ? 13 : 8, $break === 'raise' ? [] : null, $over);
        if ($break === 'malformed') $p['expected_cancel_session_ids'] = array_reverse($p['expected_cancel_session_ids']);
        $before = $this->state($pkg);

        $refused = $this->agentPreview($key, $p, 'agent-refused');

        $refused->assertStatus(422);
        $this->assertContains($error, $refused->json('data.plan.errors'));
        // Refused before any person is asked, and no approval can bring it back.
        $id = (string) $refused->json('data.operation_id');
        $this->postJson("/api/v1/pop/operations/requests/{$id}/approvals", ['approval_reference' => 'founder-go-693', 'commit_sha' => self::SHA], $this->login('S'))
            ->assertStatus(409);
        $this->assertSame($before, $this->state($pkg));
    }

    public function test_the_inapp_agent_cannot_draft_for_a_campus_outside_its_list_or_with_other_parameters(): void
    {
        [$key] = $this->agent();
        $p = $this->params($this->package(12, 2, 10, 2), 8, null, ['campus_id' => 2] + $this->reported(2));
        $draft = fn (array $p) => $this->withHeaders(['X-POP-MACHINE-KEY' => $key, 'Accept' => 'application/json'])
            ->postJson('/api/v1/pop/machine/operations/' . self::OP . '/draft', ['parameters' => $p, 'idempotency_key' => 'agent-scope']);

        $draft($p)->assertForbidden();
        $draft(['campus_id' => 1, 'extra' => 1] + $p)->assertStatus(422);
        unset($p['bug_id']);
        $draft(['campus_id' => 1] + $p)->assertStatus(422);
        $this->assertSame(0, DB::table('pop_operation_requests')->count());
    }

    /** Approved, then the ground for the request goes away before the executor runs: nothing is written. */
    #[\PHPUnit\Framework\Attributes\TestWith(['report'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['issue'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['revoked'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['campus'])]
    public function test_an_approved_agent_request_stops_when_its_report_or_key_is_no_longer_valid(string $change): void
    {
        [$key, $client] = $this->agent();
        $pkg = $this->package(12, 2, 10);
        $over = $this->reported();
        $id = (string) $this->agentPreview($key, $this->params($pkg, 8, null, $over), 'agent-late')->assertOk()->json('data.operation_id');
        $this->postJson("/api/v1/pop/operations/requests/{$id}/approvals", ['approval_reference' => 'founder-go-693', 'commit_sha' => self::SHA], $this->login('S'))->assertOk();
        $before = $this->state($pkg);
        match ($change) {
            'report' => BugReport::whereKey($over['bug_id'])->update(['status' => 'closed']),
            'issue' => $this->issueState = 'closed',
            'revoked' => InappAgentClients::revoke($client),
            'campus' => ApiClient::findOrFail($client)->forceFill(['CampusIDs' => [2]])->save(),
        };

        $this->artisan('pop:execute-approved', ['--request' => $id]);

        $this->assertNotSame('succeeded', DB::table('pop_operation_requests')->where('id', $id)->value('status'));
        $this->assertSame($before, $this->state($pkg));
    }

    /** @return array{0: string, 1: int, 2: User} the agent's key and client id, and the head-office person who issued it */
    private function agent(): array
    {
        $issuer = $this->person('S');
        $issued = InappAgentClients::issue($issuer, 'fixture', [1]);

        return [$issued['key'], (int) $issued['record']['id'], $issuer];
    }

    /** @return array{bug_id: int, github_issue_url: string} */
    private function reported(int $campus = 1, string $status = 'triaged'): array
    {
        return ['bug_id' => $this->openReport($campus, $status), 'github_issue_url' => 'https://github.com/acme/school/issues/' . self::ISSUE];
    }

    private function agentPreview(string $key, array $p, string $idempotencyKey): \Illuminate\Testing\TestResponse
    {
        $headers = ['X-POP-MACHINE-KEY' => $key, 'Accept' => 'application/json'];
        $id = $this->postJson('/api/v1/pop/machine/operations/' . self::OP . '/draft', ['parameters' => $p, 'idempotency_key' => $idempotencyKey], $headers)
            ->assertCreated()->json('data.id');

        return $this->postJson("/api/v1/pop/machine/operations/requests/{$id}/dry-run", [], $headers);
    }

    private function person(string $type): User
    {
        return User::create(['LoginName' => $type . uniqid() . '@test.com', 'Name' => 'U', 'PSW' => 'x', 'type' => $type, 'phone' => rand(900000000, 999999999)]);
    }

    /** @return array<string, string> */
    private function login(string $type, ?User $user = null): array
    {
        $user ??= $this->person($type);
        if ($type === 'A') UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        AuthToken::create(['user_id' => $user->id, 'token' => $token = bin2hex(random_bytes(16)), 'expires_at' => now()->addDay()]);

        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }
}
