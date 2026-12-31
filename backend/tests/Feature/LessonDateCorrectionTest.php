<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\AuthToken;
use App\Models\BugReport;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Operations\Inapp\InappAgentClients;
use App\Operations\Inapp\InappStandingPolicy;
use App\Operations\PopOperationCatalog;
use App\Operations\PopOperationService;
use App\Operations\Strategies\LessonDateCorrectionStrategy;
use App\Services\SessionDeductionService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * GitHub #6921. A lesson taught last week was booked for next week by mistake. Head office approves putting that one lesson
 * on the day it was taught; the campus then marks attendance as usual. Synthetic data.
 */
final class LessonDateCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private const OPERATION = 'lesson-date-correction';
    private const WRONG = '2027-01-06';
    private const TAUGHT = '2026-12-23';
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Campus $campus;
    private Student $student;
    private User $hq;
    private User $teacher;
    private StudentClass $course;
    private ClassSession $lesson;
    private PopOperationService $service;
    private int $bugId;
    private string $actor;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-30 09:00:00', 'Asia/Taipei'));
        $this->campus = $this->campus();
        $this->student = $this->student($this->campus);
        $this->hq = $this->user('S');
        $this->teacher = $this->user('T');
        $this->course = $this->course($this->student);
        $this->lesson = $this->lesson($this->course, self::WRONG);
        DB::table('LearningRecord')->insert(['StudentID' => $this->student->id, 'StudentClassID' => $this->course->ID, 'ClassSessionID' => $this->lesson->id,
            'TeacherID' => $this->teacher->id, 'Content' => '合成評量', 'Status' => 'pending', 'SessionDate' => self::WRONG, 'StartTime' => '18:00:00', 'EndTime' => '20:00:00',
            'created_at' => now(), 'updated_at' => now()]);
        $this->bugId = (int) BugReport::create(['title' => '合成回報', 'description' => '合成', 'CampusID' => $this->campus->id, 'reporter_user_id' => $this->hq->id])->getKey();
        DB::table('bug_reports')->where('id', $this->bugId)->update(['status' => 'in_progress']);
        config(['pop_inapp.github_repo' => 'test/project']);
        $this->issue('open');
        $client = InappAgentClients::issue($this->user('S'), 'fixture', [(int) $this->campus->id]);
        $this->actor = InappAgentClients::actor($client['record']['id']);
        $this->key = $client['key'];
        $this->service = app(PopOperationService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_same_lesson_moves_to_the_day_it_was_taught_and_attendance_then_debits_it_once(): void
    {
        $record = DB::table('LearningRecord')->sole();
        $id = $this->draft();
        $token = $this->approve($id);

        self::assertSame('succeeded', $this->phase($id, 'execute', $token)['result']);
        self::assertSame('succeeded', $this->phase($id, 'verify', $token)['result']);

        self::assertSame([self::TAUGHT, '18:00:00', '20:00:00', 'scheduled'], $this->slot());
        self::assertSame(1, ClassSession::query()->where('StudentClassID', $this->course->ID)->count());
        $moved = DB::table('LearningRecord')->sole();
        self::assertSame([$record->id, $record->Content, 'pending', self::TAUGHT], [$moved->id, $moved->Content, $moved->Status, $moved->SessionDate]);
        self::assertSame([0, 8], $this->counts());
        self::assertSame([0, 0], [DB::table('StudentSingIn')->count(), DB::table('session_deduction_ledger')->count()]);
        self::assertSame([$this->lesson->id], ClassSession::query()->endedUnmarked(now()->toDateTimeString())->pluck('id')->all());
        self::assertSame(1, $this->events('lesson_date.corrected'));

        // The ordinary attendance path is what records the lesson as taught, and it debits one lesson.
        $this->flushHeaders();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token($this->hq)])
            ->patchJson("/api/v1/class-sessions/{$this->lesson->id}", ['status' => 'attended'])->assertOk();
        self::assertSame([1, 7], $this->counts());
        self::assertSame(1, DB::table('session_deduction_ledger')->where('class_session_id', $this->lesson->id)->count());
        self::assertSame('failed', $this->phase($id, 'rollback', $token)['result'], 'a lesson marked since is not moved back');
        self::assertSame(self::TAUGHT, $this->slot()[0]);
    }

    public function test_the_preview_tells_head_office_what_changes_and_leaves_nothing_behind(): void
    {
        $before = $this->state();
        $preview = $this->preview($this->draft(preview: false));

        self::assertSame('succeeded', $preview['result']);
        $plan = $preview['plan'];
        self::assertEquals(['date' => self::WRONG, 'start' => '18:00', 'end' => '20:00'], $plan['before']['time']);
        self::assertEquals(['date' => self::TAUGHT, 'start' => '18:00', 'end' => '20:00'], $plan['after']['time']);
        self::assertEquals(['used' => 0, 'remaining' => 8], $plan['before']['lessons']);
        self::assertSame($plan['before']['lessons'], $plan['after']['lessons']);
        self::assertSame([1, []], [$plan['evaluations'], $plan['conflicts']]);
        self::assertSame(['原時間：2027-01-06 18:00–20:00', '新時間：2026-12-23 18:00–20:00', '已用堂數：0 → 0（不變）', '剩餘堂數：8 → 8（不變）',
            '評量：1 份，跟著這堂課走', '時段衝突：無', '更正後：待補點名，補點名時才扣堂'], $plan['summary']);
        self::assertStringNotContainsString('合成', json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->state());
    }

    /** @return array<string, array{string, string}> */
    public static function refusals(): array
    {
        $cases = ['present' => 'attendance_exists', 'voided sign-in' => 'attendance_exists', 'taught' => 'lesson_not_scheduled', 'cancelled' => 'lesson_not_scheduled',
            'debited' => 'debit_exists', 'debit returned' => 'debit_exists', 'plan debit' => 'debit_exists', 'evaluation debited' => 'debit_exists',
            'transferred' => 'lesson_transferred', 'reassigned' => 'lesson_transferred', 'open workflow' => 'other_records_exist',
            'contract stopped' => 'contract_closed', 'contract settled' => 'contract_closed', 'before contract' => 'outside_contract', 'after contract' => 'outside_contract',
            'another monthly period' => 'other_billing_month', 'student busy' => 'student_conflict', 'student busy on a closed contract' => 'student_conflict',
            'student on leave there' => 'student_conflict', 'teacher busy' => 'teacher_conflict', 'teacher busy on a closed contract' => 'teacher_conflict',
            'teacher at another campus' => 'teacher_conflict',
            'teacher at another campus on a closed contract' => 'teacher_conflict', 'evaluation of another contract' => 'evaluation_mismatch', 'room busy' => 'room_conflict',
            'room full with a classmate on a closed contract' => 'room_conflict', 'room busy on a closed contract' => 'room_conflict', 'pay locked for the old month' => 'month_locked',
            'pay locked for the new month' => 'month_locked', 'accounts closed for the new month' => 'month_locked', 'report of another campus' => 'report_changed',
            'report closed' => 'report_changed', 'issue closed' => 'open_issue_required', 'lesson moved' => 'lesson_changed'];
        $out = [];
        foreach ($cases as $case => $reason) {
            $out[$case] = [$case, $reason];
        }

        return $out;
    }

    #[DataProvider('refusals')]
    public function test_the_preview_refuses_and_changes_nothing(string $case, string $reason): void
    {
        $id = $this->draft(preview: false);
        $this->arrange($case);
        $before = $this->state();

        $preview = $this->preview($id);

        self::assertSame(['failed', [$reason]], [$preview['result'], $preview['plan']['errors']]);
        self::assertSame($before, $this->state());
    }

    /** Taught at the same time by the same teacher, within the class size: not a clash. */
    public function test_a_classmate_within_the_class_size_is_no_conflict(): void
    {
        DB::table('StudentClass')->where('ID', $this->course->ID)->update(['ClassType' => 'one_on_two']);
        $this->lesson($this->course($this->student($this->campus), ['ClassType' => 'one_on_two']), self::TAUGHT, 'attended');

        $this->draft();

        $this->insertRequired('rooms', ['name' => 'R3', 'campus_id' => $this->campus->id, 'capacity' => 3]);
        DB::table('StudentClass')->update(['room_id' => (int) DB::table('rooms')->max('id')]);
        DB::table('StudentClass')->where('ID', '<>', $this->course->ID)->update(['Stop' => 1]);
        $this->draft(key: 'date-closed-classmate');
    }

    /** A contract that draws on a shared plan: the plan's counts are the ones shown, and they stay too. */
    public function test_a_lesson_of_a_shared_plan_shows_and_keeps_the_plans_counts(): void
    {
        $plan = (int) CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '合成方案', 'billing_mode' => 'count',
            'total_sessions' => 10, 'used_sessions' => 3, 'remaining_sessions' => 7])->getKey();
        DB::table('StudentClass')->where('ID', $this->course->ID)->update(['PackageID' => $plan]);
        $id = $this->draft();
        self::assertEquals(['used' => 3, 'remaining' => 7], $this->preview($id)['plan']['after']['lessons']);
        self::assertSame('succeeded', $this->phase($id, 'execute', $this->approve($id))['result']);
        self::assertSame([3, 7], array_values((array) DB::table('course_packages')->where('id', $plan)->first(['used_sessions', 'remaining_sessions'])));

        DB::table('course_packages')->where('id', $plan)->update(['campus_id' => $this->campus()->id]);
        $this->lesson = $this->lesson($this->course, '2027-01-13');
        $foreign = $this->preview($this->draft(['old_date' => '2027-01-13', 'new_date' => '2026-12-16'], 'date-plan', preview: false));
        self::assertSame(['contract_closed'], $foreign['plan']['errors']);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function badTargets(): array
    {
        return ['same day' => [['new_date' => self::WRONG]], 'still to come' => [['new_date' => '2026-12-31']],
            'not over yet today' => [['new_date' => '2026-12-30', 'new_start_time' => '08:00']], 'past midnight' => [['new_start_time' => '23:00']]];
    }

    /** @param array<string, string> $change */
    #[DataProvider('badTargets')]
    public function test_the_new_time_must_be_another_day_that_is_over(array $change): void
    {
        $before = $this->state();
        $preview = $this->preview($this->draft($change, preview: false));

        self::assertSame(['failed', ['target_not_past']], [$preview['result'], $preview['plan']['errors']]);
        self::assertSame($before, $this->state());
    }

    #[TestWith(['present'])]
    #[TestWith(['student busy'])]
    #[TestWith(['teacher busy'])]
    #[TestWith(['pay locked for the new month'])]
    #[TestWith(['lesson moved'])]
    #[TestWith(['evaluation edited'])]
    #[TestWith(['report edited'])]
    #[TestWith(['report comment'])]
    #[TestWith(['key revoked'])]
    #[TestWith(['approver left'])]
    #[TestWith(['approval expired'])]
    #[TestWith(['expires while writing'])]
    #[TestWith(['receipt lost'])]
    public function test_anything_that_changed_after_the_approval_stops_the_correction(string $case): void
    {
        $id = $this->draft();
        $token = $this->approve($id);
        $this->arrange($case);
        $before = $this->state();

        try {
            $result = $this->phase($id, 'execute', $token)['result'];
        } catch (\RuntimeException $refused) {
            self::assertSame(['approval expired', true], [$case, str_contains($refused->getMessage(), 'expired')]);
            $result = 'failed';
        }

        self::assertSame('failed', $result);
        self::assertSame($before, $this->state());
        self::assertSame(0, $this->events('lesson_date.corrected'));
    }

    #[TestWith(['plain'])]
    #[TestWith(['approved evaluation'])]
    #[TestWith(['already moved once'])]
    #[TestWith(['occurrence identity on'])]
    public function test_the_undo_puts_the_lesson_its_evaluation_and_the_timetable_back(string $case): void
    {
        if ($case === 'approved evaluation') {
            DB::table('LearningRecord')->update(['Status' => 'approved', 'ApprovedBy' => $this->hq->id, 'ApprovedAt' => now()]);
        }
        if ($case === 'already moved once') {
            $anchor = DB::table('schedules')->insertGetId($this->timetable('rescheduled', '2027-01-04'));
            DB::table('schedules')->insert(['original_schedule_id' => $anchor] + $this->timetable('scheduled', self::WRONG));
        }
        if ($case === 'occurrence identity on') {
            config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2' => true]]);
        }
        $before = $this->state();
        $id = $this->draft();
        $token = $this->approve($id);
        self::assertSame('succeeded', $this->phase($id, 'execute', $token)['result']);
        self::assertSame(self::TAUGHT, $this->slot()[0]);

        self::assertSame('rolled_back', $this->phase($id, 'rollback', $token)['result']);

        self::assertSame($before, $this->state());
        self::assertSame(1, $this->events('lesson_date.correction_undone'));
        $log = DB::table('schedule_change_log')->orderBy('id')->get(['from_date', 'to_date', 'reason'])->map(static fn (object $row): array => array_values((array) $row))->all();
        self::assertSame($case === 'occurrence identity on' ? [[self::WRONG, self::TAUGHT, 'reschedule'], [self::TAUGHT, self::WRONG, 'restore']] : [], $log);
    }

    #[TestWith(['student busy at the old time'])]
    #[TestWith(['timetable changed'])]
    #[TestWith(['pay locked for the new month'])]
    #[TestWith(['present'])]
    public function test_the_undo_refuses_once_something_moved_on(string $case): void
    {
        $id = $this->draft();
        $token = $this->approve($id);
        self::assertSame('succeeded', $this->phase($id, 'execute', $token)['result']);
        $this->arrange($case);
        $before = $this->state();

        self::assertSame('failed', $this->phase($id, 'rollback', $token)['result']);
        self::assertSame($before, $this->state());
    }

    public function test_the_host_executor_runs_an_approved_request_once_and_undoes_only_when_told(): void
    {
        $id = $this->draft();
        $before = $this->state();
        $manifest = (string) tempnam(sys_get_temp_dir(), 'date-deployed-');
        try {
            file_put_contents($manifest, json_encode(['backend_sha' => self::SHA]));
            $local = new PopOperationService(app(PopOperationCatalog::class), null, $manifest);
            self::assertSame('idle', $local->runApprovedLocally()['status']);
            self::assertSame($before, $this->state());
            $this->approve($id);
            $receipt = $local->runApprovedLocally();
            self::assertSame(['verify', 'succeeded'], [$receipt['phase'], $receipt['status']]);
            self::assertSame('idle', $local->runApprovedLocally()['status']);
            self::assertSame(self::TAUGHT, $this->slot()[0]);
            self::assertSame('rolled_back', $local->runApprovedLocally($id, 'rollback')['status']);
            self::assertSame('skipped', $local->runApprovedLocally($id, 'rollback')['status']);
            self::assertSame($before, $this->state());
        } finally {
            @unlink($manifest);
        }
    }

    /** Head office reads whose lesson moves where on the report itself, and reading changes nothing. */
    public function test_head_office_reviews_the_waiting_correction_on_the_report_and_approves_it(): void
    {
        $manifest = (string) tempnam(sys_get_temp_dir(), 'date-deployed-');
        try {
            file_put_contents($manifest, json_encode(['backend_sha' => self::SHA]));
            $local = new PopOperationService(app(PopOperationCatalog::class), null, $manifest);
            $this->app->instance(PopOperationService::class, $local);
            $id = $this->draft();
            $before = $this->state();
            $this->withHeaders(['Authorization' => 'Bearer ' . $this->token($this->hq)]);
            $read = fn () => $this->getJson("/api/v1/pop/operations/inapp-logged-reviews/{$this->bugId}")->assertOk();
            self::assertEquals(['kind' => 'lesson_date', 'state' => 'ready', 'request_id' => $id, 'commit_sha' => self::SHA, 'student' => '合成學生', 'subject' => '課程',
                'before' => ['date' => self::WRONG, 'start' => '18:00', 'end' => '20:00', 'used' => 0, 'remaining' => 8],
                'after' => ['date' => self::TAUGHT, 'start' => '18:00', 'end' => '20:00', 'used' => 0, 'remaining' => 8], 'evaluations' => 1], $read()->json('data'));
            self::assertSame($before, $this->state());

            DB::table('LearningRecord')->update(['Content' => '合成修改']);
            $read()->assertExactJson(['data' => ['kind' => 'lesson_date', 'state' => 'stale']]);
            DB::table('LearningRecord')->update(['Content' => '合成評量']);

            $this->postJson("/api/v1/pop/operations/requests/{$id}/approvals", ['approval_reference' => 'founder-go-test', 'commit_sha' => self::SHA])->assertOk();
            $read()->assertJsonPath('data', null);
            self::assertSame($before, $this->state(), 'approval alone moves nothing');
            self::assertSame('succeeded', $local->runApprovedLocally()['status']);
            self::assertSame(self::TAUGHT, $this->slot()[0]);
        } finally {
            @unlink($manifest);
        }
    }

    public function test_sending_it_again_corrects_one_lesson_once(): void
    {
        $id = $this->draft();
        self::assertSame($id, $this->draft(preview: false), 'one key, one request');
        $token = $this->approve($id);
        $first = $this->phase($id, 'execute', $token);
        self::assertSame($first['execution_id'], $this->phase($id, 'execute', $token)['execution_id']);
        self::assertSame(1, $this->events('lesson_date.corrected'));

        $again = $this->preview($this->draft(key: 'date-again', preview: false));
        self::assertSame(['failed', ['lesson_changed']], [$again['result'], $again['plan']['errors']]);
    }

    public function test_the_agent_may_only_draft_and_preview_its_own_campus_and_only_head_office_approves(): void
    {
        self::assertFalse(InappStandingPolicy::governs(app(PopOperationCatalog::class)->operation(self::OPERATION)));
        self::assertContains(self::OPERATION, InappAgentClients::HUMAN_APPROVED_OPERATIONS);
        $id = $this->draft();
        $director = $this->user('D');
        $other = InappAgentClients::actor(InappAgentClients::issue($this->hq, 'second', [(int) $this->campus->id])['record']['id']);
        $elsewhere = (int) $this->campus()->id;
        $before = $this->state();
        foreach ([
            fn () => $this->service->approve($id, 'founder-go-test', $this->actor, 'pop_machine', self::SHA),
            fn () => $this->service->approve($id, 'founder-go-test', 'user:' . $director->id, 'director', self::SHA, (int) $director->id, [(int) $this->campus->id]),
            fn () => $this->service->approve($id, 'standing-a-auto-date-123456789abc', 'user:' . $this->hq->id, 'super_admin', self::SHA, (int) $this->hq->id),
            fn () => $this->service->run($id, 'execute', null, self::SHA, $this->actor),
            fn () => $this->service->runDryRun($id, $other, null, 'pop_machine', [(int) $this->campus->id]),
            fn () => $this->service->createDraft(self::OPERATION, $this->params(), 'date-human', 'user:' . $this->hq->id, 'super_admin', [], (int) $this->hq->id),
            fn () => $this->service->createDraft(self::OPERATION, ['campus_id' => $elsewhere] + $this->params(), 'date-campus', $this->actor, 'pop_machine', [$elsewhere]),
        ] as $n => $attempt) {
            try {
                $attempt();
            } catch (\RuntimeException) {
                continue;
            }
            self::fail("Attempt {$n} must be refused.");
        }
        self::assertSame(0, DB::table('pop_approval_events')->count());
        self::assertSame($before, $this->state());
    }

    /** A catalog entry that says anything looser is not this operation. */
    public function test_a_changed_catalog_contract_has_no_approver(): void
    {
        $entry = app(PopOperationCatalog::class)->operation(self::OPERATION);
        self::assertSame(['super_admin'], LessonDateCorrectionStrategy::requiredRoles($entry));
        foreach (['approver_roles' => ['director', 'super_admin'], 'founder_approval_required' => 1, 'reversible' => false, 'blast_radius' => 'lessons', 'parameter_keys' => ['campus_id']] as $key => $value) {
            try {
                LessonDateCorrectionStrategy::requiredRoles([$key => $value] + $entry);
            } catch (\RuntimeException) {
                continue;
            }
            self::fail("A changed {$key} must be refused.");
        }
    }

    /** The machine names a lesson and its contract; both must be the campus's own. */
    public function test_a_lesson_of_another_campus_or_contract_cannot_be_named(): void
    {
        $other = $this->course($this->student($this->campus()));
        $foreign = $this->lesson($other, self::WRONG);
        $before = $this->state();
        foreach ([['lesson_id' => (int) $foreign->id, 'course_id' => (int) $other->ID], ['lesson_id' => (int) $foreign->id], ['course_id' => (int) $other->ID]] as $n => $wrong) {
            $preview = $this->preview($this->draft($wrong, "date-foreign-{$n}", preview: false));
            self::assertSame(['failed', ['lesson_changed']], [$preview['result'], $preview['plan']['errors']]);
        }
        self::assertSame($before, $this->state());
    }

    public function test_the_machine_route_takes_one_exact_lesson(): void
    {
        $root = '/api/v1/pop/machine/operations';
        $draft = fn (array $input) => $this->withHeader('X-POP-MACHINE-KEY', $this->key)
            ->postJson("{$root}/" . self::OPERATION . '/draft', ['parameters' => $input, 'idempotency_key' => 'date-http']);
        foreach ([['count' => 2], ['lesson_id' => '1'], ['lesson_id' => [1, 2]], ['new_date' => '2026-2-3'], ['new_date' => '2026-02-30'], ['new_start_time' => '18:00:00'], ['old_start_time' => '25:00']] as $bad) {
            $draft($bad + $this->params())->assertUnprocessable();
        }
        $id = $draft($this->params())->assertCreated()->json('data.id');
        $this->postJson("{$root}/requests/{$id}/dry-run")->assertOk()->assertJsonPath('data.plan.after.time.date', self::TAUGHT);
        self::assertSame(0, DB::table('pop_approval_events')->count());
    }

    /** A lock timeout after the write of the preview, of the recheck before the execution, or of the execution: nothing of it may stay. */
    #[TestWith([false, 1])]
    #[TestWith([true, 1])]
    #[TestWith([true, 2])]
    public function test_a_timeout_after_the_write_leaves_no_trace(bool $execute, int $write): void
    {
        $id = $this->draft(preview: $execute);
        $token = $execute ? $this->approve($id) : null;
        $before = $this->state();
        $written = 0;
        $injected = false;
        DB::connection()->beforeExecuting(static function (string $sql) use ($write, &$written, &$injected): void {
            if ($written === $write && !$injected) {
                $injected = true;
                throw self::lockTimeout($sql);
            }
            $written += str_starts_with($sql, 'update `LearningRecord`') ? 1 : 0;
        });

        $result = $token !== null ? $this->phase($id, 'execute', $token) : $this->preview($id);

        self::assertTrue($injected);
        self::assertSame('failed', $result['result']);
        self::assertSame($before, $this->state());
    }

    private function arrange(string $case): void
    {
        $lesson = ['class_session_id' => $this->lesson->id];
        $course = DB::table('StudentClass')->where('ID', $this->course->ID);
        $session = DB::table('ClassSession')->where('id', $this->lesson->id);
        $classmate = fn (array $of = [], ?Campus $campus = null) => $this->lesson($this->course($this->student($campus ?? $this->campus), $of), self::TAUGHT, 'attended');
        $lock = fn (string $month) => DB::table('payroll_month_status')->insert(['branch_id' => $this->campus->id, 'month' => $month, 'status' => 'locked']);
        match ($case) {
            'present' => $this->signIn(),
            'voided sign-in' => $this->signIn(['VoidedAt' => now()]),
            'taught' => $session->update(['Status' => 'attended']),
            'cancelled' => $session->update(['Status' => 'cancelled']),
            'debited' => SessionDeductionService::deductForSession((int) $this->course->ID, (int) $this->lesson->id),
            'debit returned' => $this->debitAndReturn(),
            'plan debit' => $this->insertRequired('package_session_ledger', $lesson + ['delta' => -1]),
            'evaluation debited' => DB::table('LearningRecord')->update(['SessionDeducted' => 1]),
            'transferred' => $this->insertRequired('session_entitlement_transfers', $lesson),
            'reassigned' => $this->insertRequired('class_session_reassignments', $lesson),
            'open workflow' => $this->insertRequired('exception_workflows', $lesson),
            'contract stopped' => $course->update(['Stop' => 1]),
            'contract settled' => $course->update(['settlement_locked_at' => now()]),
            'before contract' => $course->update(['StartDate' => '2026-12-24']),
            'after contract' => $course->update(['EndDate' => '2026-12-22']),
            'another monthly period' => $course->update(['ScheduleMode' => 'date', 'EndDate' => '2027-01-31']),
            'student busy' => $this->lesson($this->course($this->student, ['SubjectID' => 2]), self::TAUGHT, 'attended'),
            'student busy on a closed contract' => $this->lesson($this->course($this->student, ['SubjectID' => 2, 'Stop' => 1]), self::TAUGHT, 'attended'),
            'student on leave there' => $this->lesson($this->course, self::TAUGHT, 'leave'),
            'student busy at the old time' => $this->lesson($this->course($this->student, ['SubjectID' => 2]), self::WRONG),
            'teacher busy' => $classmate(),
            'teacher busy on a closed contract' => $classmate(['Stop' => 1]),
            'teacher at another campus' => $classmate([], $this->campus()),
            'teacher at another campus on a closed contract' => $classmate(['Stop' => 1, 'ClassType' => 'one_on_three'], $this->campus()),
            'evaluation of another contract' => DB::table('LearningRecord')->update(['StudentClassID' => $this->course->ID + 1000]),
            'room busy' => $this->roomFor($classmate),
            'room busy on a closed contract' => $this->roomFor($classmate, ['Stop' => 1]),
            'room full with a classmate on a closed contract' => $this->roomFor($classmate, ['Stop' => 1, 'TeacherID' => $this->teacher->id, 'ClassType' => 'one_on_two']),
            'pay locked for the old month' => $lock('2027-01'),
            'pay locked for the new month' => $lock('2026-12'),
            'accounts closed for the new month' => AccountingPeriod::create(['branch_id' => $this->campus->id, 'period_year' => 2026, 'period_month' => 12,
                'closed_at' => now(), 'closed_by' => $this->hq->id]),
            'report of another campus' => DB::table('bug_reports')->update(['CampusID' => $this->campus()->id]),
            'report closed' => DB::table('bug_reports')->update(['status' => 'closed']),
            'report edited' => DB::table('bug_reports')->update(['description' => '合成補充']),
            'report comment' => $this->insertRequired('bug_report_comments', ['bug_report_id' => $this->bugId]),
            'issue closed' => $this->issue('closed'),
            'lesson moved' => $session->update(['SessionDate' => '2027-01-07']),
            'evaluation edited' => DB::table('LearningRecord')->update(['Content' => '合成修改']),
            'timetable changed' => DB::table('schedules')->insert($this->timetable('leave', self::TAUGHT)),
            'key revoked' => InappAgentClients::revoke((int) substr($this->actor, (int) strrpos($this->actor, ':') + 1)),
            'approver left' => DB::table('User')->where('id', $this->hq->id)->update(['status' => 'inactive']),
            'approval expired' => Carbon::setTestNow(now()->addMinutes(16)),
            'expires while writing' => $this->onInsert('security_audit_events', static fn () => Carbon::setTestNow(now()->addMinutes(16))),
            'receipt lost' => $this->onInsert('pop_execution_records', static fn (string $sql) => throw self::lockTimeout($sql)),
            default => self::fail("Unknown case {$case}."),
        };
    }

    private static function lockTimeout(string $sql): QueryException
    {
        return new QueryException('mysql', $sql, [], new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
    }

    private function onInsert(string $table, \Closure $do): void
    {
        $done = false;
        DB::connection()->beforeExecuting(static function (string $sql) use ($table, $do, &$done): void {
            if (!$done && str_starts_with(strtolower($sql), 'insert') && str_contains($sql, $table)) {
                $done = true;
                $do($sql);
            }
        });
    }

    private function issue(string $state): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*/issues/42' => Http::response(['number' => 42, 'state' => $state, 'state_reason' => $state === 'closed' ? 'completed' : null, 'user' => ['login' => 'test'],
            'repository_url' => 'https://api.github.com/repos/test/project', 'body' => 'SourceRef: alltrue:bug_report:' . $this->bugId]), '*' => Http::response([])]);
    }

    private function debitAndReturn(): void
    {
        SessionDeductionService::deductForSession((int) $this->course->ID, (int) $this->lesson->id);
        SessionDeductionService::reverseForSession((int) $this->course->ID, (int) $this->lesson->id, 'status_adjust', null, 'test');
    }

    /** Seats for one teacher and one student; another student is already in it, by default with another teacher. @param array<string, mixed> $of */
    private function roomFor(\Closure $classmate, array $of = []): void
    {
        $this->insertRequired('rooms', ['name' => 'R1', 'campus_id' => $this->campus->id, 'capacity' => 2]);
        $room = (int) DB::table('rooms')->max('id');
        DB::table('StudentClass')->where('ID', $this->course->ID)->update(['room_id' => $room] + array_intersect_key($of, ['ClassType' => 1]));
        $classmate($of + ['room_id' => $room, 'TeacherID' => $this->user('T')->id]);
    }

    /** One row whose other required columns only need some value. @param array<string, mixed> $values */
    private function insertRequired(string $table, array $values): void
    {
        foreach (DB::select("SHOW COLUMNS FROM `{$table}`") as $column) {
            if ($column->Null === 'NO' && $column->Default === null && $column->Extra === '' && !array_key_exists($column->Field, $values)) {
                $values[$column->Field] = match (true) {
                    str_contains($column->Type, 'int'), str_contains($column->Type, 'decimal') => 1,
                    str_contains($column->Type, 'date'), str_contains($column->Type, 'timestamp') => now(),
                    str_contains($column->Type, 'text'), $column->Type === 'json' => '{}',
                    str_starts_with($column->Type, 'enum') => explode("'", $column->Type)[1],
                    default => 'x',
                };
            }
        }
        DB::table($table)->insert($values);
    }

    /** @return array<string, int|string> */
    private function params(): array
    {
        return ['campus_id' => (int) $this->campus->id, 'bug_id' => $this->bugId, 'issue_number' => 42, 'lesson_id' => (int) $this->lesson->id, 'course_id' => (int) $this->course->ID,
            'old_date' => self::WRONG, 'old_start_time' => '18:00', 'new_date' => self::TAUGHT, 'new_start_time' => '18:00'];
    }

    /** @param array<string, int|string> $change */
    private function draft(array $change = [], string $key = 'date-request', bool $preview = true): string
    {
        $id = (string) $this->service->createDraft(self::OPERATION, $change + $this->params(), $key, $this->actor, 'pop_machine', [(int) $this->campus->id])['id'];
        if ($preview) {
            self::assertSame('succeeded', $this->preview($id)['result']);
        }

        return $id;
    }

    /** @return array<string, mixed> */
    private function preview(string $id): array
    {
        return $this->service->runDryRun($id, $this->actor, null, 'pop_machine', [(int) $this->campus->id]);
    }

    private function approve(string $id): string
    {
        return (string) $this->service->approve($id, 'founder-go-test', 'user:' . $this->hq->id, 'super_admin', self::SHA, (int) $this->hq->id)['token'];
    }

    /** @return array<string, mixed> */
    private function phase(string $id, string $phase, string $token): array
    {
        return $this->service->run($id, $phase, $token, self::SHA, 'pop-pi-local');
    }

    private function events(string $type): int
    {
        return DB::table('security_audit_events')->where('event_type', $type)->count();
    }

    /** @return list<mixed> */
    private function slot(): array
    {
        return array_values((array) DB::table('ClassSession')->where('id', $this->lesson->id)->first(['SessionDate', 'StartTime', 'EndTime', 'Status']));
    }

    /** @return list<int> */
    private function counts(): array
    {
        return array_map('intval', array_values((array) DB::table('StudentClass')->where('ID', $this->course->ID)->first(['UsedSessions', 'RemainingSessions'])));
    }

    /** Every business row a correction could touch, without its write stamp. @return array<string, string> */
    private function state(): array
    {
        $state = [];
        foreach (['ClassSession', 'LearningRecord', 'StudentClass', 'StudentSingIn', 'schedules', 'session_deduction_ledger', 'package_session_ledger', 'course_packages', 'Invoice', 'Payment'] as $table) {
            $state[$table] = DB::table($table)->get()->map(static fn (object $row): array => array_diff_key((array) $row, ['updated_at' => 1]))->toJson();
        }

        return $state;
    }

    /** @return array<string, mixed> */
    private function timetable(string $status, string $date): array
    {
        return ['student_id' => $this->student->id, 'teacher_id' => $this->teacher->id, 'day_of_week' => Carbon::parse($date)->dayOfWeekIso, 'start_time' => '18:00:00', 'end_time' => '20:00:00',
            'class_type' => 'one_on_one', 'status' => $status, 'type' => 'normal', 'deduction' => 1, 'branch_id' => $this->campus->id, 'schedule_date' => $date, 'student_course_id' => $this->course->ID];
    }

    private function campus(): Campus
    {
        $campus = Campus::factory()->create();
        self::assertInstanceOf(Campus::class, $campus);

        return $campus;
    }

    private function student(Campus $campus): Student
    {
        return Student::create(['name' => '合成學生', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    /** @param array<string, mixed> $overrides */
    private function course(Student $student, array $overrides = []): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-12-01', 'TotalHours' => 16, 'Charge' => 4000, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120, 'UsedSessions' => 0, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one',
        ]);
    }

    private function lesson(StudentClass $course, string $day, string $status = 'scheduled'): ClassSession
    {
        return $this->lessonFromBeforeHeldGuard(['StudentClassID' => $course->ID, 'SessionDate' => $day, 'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => $status, 'Note' => '']);
    }

    /** @param array<string, mixed> $more */
    private function signIn(array $more = []): void
    {
        DB::table('StudentSingIn')->insert($more + ['StudentID' => $this->student->id, 'StudentClassID' => $this->course->ID, 'ClassSessionID' => $this->lesson->id, 'TeacherID' => $this->teacher->id,
            'SubjectID' => 1, 'CampusID' => $this->campus->id, 'SignInDT' => self::TAUGHT . ' 18:00:00', 'Status' => 'present', 'SessionDeducted' => 0]);
    }

    private function user(string $type): User
    {
        $user = User::create(['LoginName' => 'date-' . uniqid() . '@test.com', 'Name' => '合成人員', 'PSW' => 'secret', 'type' => $type, 'phone' => 912000003]);
        UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $user->id, 'Admin' => 0, 'Approved' => 1]);

        return $user;
    }

    private function token(User $user): string
    {
        $plain = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $plain, 'expires_at' => now()->addDay()]);

        return $plain;
    }
}
