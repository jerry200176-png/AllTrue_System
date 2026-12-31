<?php

namespace Tests\Feature\Ops;

use App\Models\LearningRecord;
use App\Models\LearningRecordAuthorSnapshot;
use App\Operations\PopOperationService;
use App\Operations\Strategies\MisfiledAssessmentCorrection as Correction;
use App\Services\ApprovalSessionSyncService;
use App\Support\LearningRecordMutableOwnership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class MisfiledAssessmentCorrectionTest extends TestCase
{
    use RefreshDatabase;

    // Made-up cases only. Never install the production case file in a test environment.
    private const VERSION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const WRITTEN = '2026-04-13 16:13:00';
    private const CHANGED = '2026-04-16 08:00:00';
    private const TEXT = 'Synthetic assessment with private text';
    private const PLACEHOLDER = '（系統自動核准）';
    private const OTHER = ['Progress' => 'unit 4', 'Comment' => 'practice', 'NextHomework' => 'page 7',
        'NextWeekTestScope' => 'unit 5', 'StuckPoints' => 'one', 'Remedy' => 'two', 'NextCheck' => 'three', 'QuizScore' => '0',
        'AttachmentUrl' => '/storage/synthetic.pdf'];

    /** @return array<string,mixed> */
    private function parameters(): array
    {
        return ['campus_id' => 781, 'decision_reference' => Correction::REF, 'manifest' => [
            'course' => 81001, 'student' => 81002, 'subject' => 81003, 'used' => 2, 'nonce' => 'fixture',
            'anchor_schedule' => 86001, 'substitute_schedule' => 86002,
            'from' => ['lesson' => 82001, 'record' => 83001, 'sign_in' => 84001, 'teacher' => 85001,
                'date' => '2026-04-15', 'start' => '18:00:00', 'end' => '20:00:00', 'record_changed' => self::CHANGED],
            'to' => ['lesson' => 82002, 'record' => 83002, 'sign_in' => 84002, 'teacher' => 85002,
                'date' => '2026-04-13', 'start' => '16:00:00', 'end' => '18:00:00', 'record_changed' => self::CHANGED],
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2' => false]]);
        $params = PopOperationService::canonicalParameters($this->parameters());
        $this->app->instance(Correction::class, new Correction(hash('sha256', json_encode($params, JSON_THROW_ON_ERROR))));
        DB::table('Student')->insert(['id' => 81002, 'name' => 'fixture', 'CampusID' => 781, 'ClassID' => 1, 'enable' => 1]);
        foreach ([85001, 85002] as $teacher) {
            DB::table('UserCampus')->insert(['UserID' => $teacher, 'CampusID' => 781, 'Approved' => 1, 'Admin' => 0]);
        }
        DB::table('StudentClass')->insert([
            'ID' => 81001, 'SubjectID' => 81003, 'TeacherID' => 85001, 'StudentID' => 81002,
            'GradeID' => 1, 'by1' => 1, 'Period' => 4, 'week' => 3, 'time' => '18:00:00',
            'SessionDuration' => 120, 'ClassType' => 'one_on_two', 'StartDate' => '2026-04-01',
            'ScheduleMode' => 'count', 'deduction_basis' => 'fixed_session', 'SessionCount' => 2,
            'UsedSessions' => 2, 'RemainingSessions' => 0, 'TotalHours' => 4, 'Rate' => 300,
            'Pay' => 1200, 'Stop' => 0, 'Charge' => 1200, 'Paid' => 1,
        ]);
        foreach (['from', 'to'] as $key) {
            $s = $params['manifest'][$key];
            $from = $key === 'from';
            $slot = ['StudentClassID' => 81001, 'SessionDate' => $s['date'], 'StartTime' => $s['start'], 'EndTime' => $s['end']];
            DB::table('ClassSession')->insert($slot + ['id' => $s['lesson'], 'Status' => 'attended', 'IsContractException' => 1]);
            $mark = ['StudentClassID' => 81001, 'StudentID' => 81002, 'GradeID' => 1, 'SubjectID' => 81003,
                'CampusID' => 781, 'ClassSessionID' => $s['lesson'], 'SessionDeducted' => 1, 'Status' => 'present'];
            DB::table('StudentSingIn')->insert($mark + ['id' => $s['sign_in'], 'TeacherID' => 85001, 'RecordedByUserID' => 2,
                'SignInDT' => $s['date'].' '.$s['start'], 'SignOutDT' => $s['date'].' '.$s['end']]);
            $filled = ['Content' => self::TEXT, 'Status' => 'pending', 'created_at' => self::WRITTEN] + self::OTHER;
            $empty = ['Content' => self::PLACEHOLDER, 'Status' => 'approved', 'CreatedByUserID' => 2, 'ApprovedBy' => 2,
                'ApprovedAt' => self::CHANGED, 'created_at' => self::CHANGED];
            DB::table('LearningRecord')->insert($slot + ['id' => $s['record'], 'ClassSessionID' => $s['lesson'],
                'StudentID' => 0, 'TeacherID' => 85002, 'Subject' => 'Science', 'SessionDeducted' => (int) !$from,
                'ExcludeFromSubjectCount' => 0, 'updated_at' => self::CHANGED] + ($from ? $filled : $empty));
            foreach ($from ? ['deduct', 'reverse', 'deduct'] : ['deduct'] as $event) {
                DB::table('session_deduction_ledger')->insert(['student_class_id' => 81001, 'class_session_id' => $s['lesson'],
                    'event_type' => $event, 'source' => $event === 'reverse' ? 'status_adjust' : 'attendance']);
            }
        }
        foreach ([86001, 86002] as $id) {
            DB::table('schedules')->insert(['id' => $id, 'student_id' => 81002, 'teacher_id' => $id === 86001 ? 85001 : 85002,
                'student_course_id' => 81001, 'branch_id' => 781, 'day_of_week' => 1, 'schedule_date' => '2026-04-13',
                'start_time' => '16:00', 'end_time' => '18:00', 'duration_hours' => 2, 'type' => 'normal',
                'status' => $id === 86001 ? 'rescheduled' : 'scheduled', 'deduction' => (int) ($id === 86002),
                'original_schedule_id' => $id === 86001 ? null : 86001]);
        }
    }

    private function unchanged(bool $includeAssessments = true): string
    {
        $tables = ['StudentClass', 'ClassSession', 'StudentSingIn', 'schedules', 'session_deduction_ledger',
            'payroll_runs', 'payroll_run_lines', 'User', 'TeacherSingIn'];
        if ($includeAssessments) {
            $tables = [...$tables, 'LearningRecord', 'learning_record_author_snapshots', 'learning_record_teacher_changes'];
        }

        return hash('sha256', serialize(array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->all(), $tables)));
    }

    public function test_void_history_does_not_count_as_an_active_mark_but_two_live_marks_stop_the_case(): void
    {
        // Mirror the legacy layout on this one test connection. The suite database retains its unique index.
        $db = DB::connection()->getDatabaseName();
        self::assertStringStartsWith('AllTrue_test', $db);
        DB::statement('CREATE TEMPORARY TABLE `StudentSingIn` AS SELECT * FROM '
            .'(SELECT * FROM `'.str_replace('`', '``', $db).'`.`StudentSingIn`) AS source_rows');
        try {
            $old = (array) DB::table('StudentSingIn')->where('id', 84001)->first();
            DB::table('StudentSingIn')->insert(['id' => 84000, 'TeacherID' => 85002, 'RecordedByUserID' => 85002,
                'SignInDT' => '2026-04-13 16:00:00', 'SignOutDT' => '2026-04-13 18:00:00', 'VoidedAt' => '2026-04-14 09:30:00'] + $old);
            $correction = app(Correction::class);
            $params = $correction->freeze($this->parameters(), 'user:1', 1, 'director');
            self::assertTrue($correction->plan($params)['ok']);
            DB::table('StudentSingIn')->where('id', 84000)->update(['VoidedAt' => null]);
            self::assertSame(['attendance_changed'], $correction->plan($this->parameters())['errors']);
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS `StudentSingIn`');
        }
    }

    /** @return iterable<string,array{string,string,int,array<string,mixed>,string}> */
    public static function changedInputs(): iterable
    {
        foreach (['Content' => 'already filled', 'Comment' => 'teacher comment', 'QuizScore' => '0',
            'StuckPoints' => 'content', 'AttachmentUrl' => '/storage/other.jpg', 'NextHomework' => 'assignment'] as $field => $value) {
            yield 'nonempty '.$field => ['LearningRecord', 'id', 83002, [$field => $value], 'destination_not_blank'];
        }
        yield 'prefix alone does not establish an empty form' => ['LearningRecord', 'id', 83002,
            ['Content' => '（系統補登）老師又加了一段說明'], 'destination_not_blank'];
        yield 'different owner' => ['LearningRecord', 'id', 83002, ['TeacherID' => 85001], 'authorship_changed'];
        yield 'false attribution' => ['LearningRecord', 'id', 83001, ['TeacherID' => 85001], 'source_changed'];
        yield 'inactive record' => ['LearningRecord', 'id', 83001, ['VoidedAt' => self::CHANGED], 'pair_changed'];
        yield 'new approval' => ['LearningRecord', 'id', 83001, ['Status' => 'approved'], 'authorship_changed'];
        yield 'same student another course' => ['ClassSession', 'id', 82001, ['StudentClassID' => 81004], 'pair_changed'];
        yield 'campus' => ['Student', 'id', 81002, ['CampusID' => 782], 'campus_changed'];
        yield 'membership expired' => ['UserCampus', 'UserID', 85002, ['Approved' => 0], 'teacher_scope_changed'];
        yield 'substitute changed' => ['schedules', 'id', 86002, ['teacher_id' => 85001], 'teacher_changed'];
        yield 'shifted slot' => ['ClassSession', 'id', 82002, ['StartTime' => '15:00:00'], 'slot_changed'];
        yield 'mark undone' => ['StudentSingIn', 'id', 84002, ['VoidedAt' => self::CHANGED], 'attendance_changed'];
        yield 'net debit no longer one' => ['session_deduction_ledger', 'class_session_id', 82002, ['event_type' => 'reverse'], 'ledger_changed'];
        yield 'review note' => ['LearningRecord', 'id', 83002, ['ReviewNote' => 'not blank'], 'linked_review'];
        yield 'linked lesson' => ['LearningRecord', 'id', 83001, ['CheckOfRecordID' => 83002], 'linked_followup'];
    }

    /** @param array<string,mixed> $values */
    #[DataProvider('changedInputs')]
    public function test_no_proposal_on_conflicting_evidence(string $table, string $key, int $id, array $values, string $reason): void
    {
        DB::table($table)->where($key, $id)->update($values);
        $before = $this->unchanged();
        $plan = app(Correction::class)->plan($this->parameters());
        self::assertFalse($plan['ok']);
        self::assertContains($reason, $plan['errors']);
        self::assertSame($before, $this->unchanged());
    }

    public function test_the_previously_reviewed_content_is_frozen_even_for_two_saves_in_the_same_second(): void
    {
        [$id, $proof] = $this->approved();
        DB::table('LearningRecord')->where('id', 83001)->update(['Progress' => 'revised after approval']);
        $before = $this->unchanged();
        $r = app(PopOperationService::class)->run($id, 'execute', $proof, self::VERSION, 'pop-pi-local');
        self::assertFalse($r['ok']);
        self::assertSame($before, $this->unchanged());
    }

    public function test_a_failed_receipt_reverts_the_text_history_and_both_states(): void
    {
        [$id, $proof] = $this->approved();
        $before = $this->unchanged();
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$injected): void {
            if (!$injected && str_contains($sql, 'into `pop_execution_records`') && in_array('succeeded', $bindings, true)) {
                $injected = true;
                throw new \RuntimeException('synthetic log write failure');
            }
        });
        self::assertFalse(app(PopOperationService::class)->run($id, 'execute', $proof, self::VERSION, 'pop-pi-local')['ok']);
        self::assertTrue($injected);
        self::assertSame($before, $this->unchanged());
        $this->assertDatabaseMissing('security_audit_events', ['event_type' => 'pop.assessment_body_corrected']);
    }

    public function test_no_automatic_approval_and_no_self_approval(): void
    {
        $p = app(PopOperationService::class);
        $id = $p->createDraft(Correction::REF, $this->parameters(), 'synthetic-case-02', 'user:1', 'director', [781], 1)['id'];
        $before = $this->unchanged();
        self::assertTrue($p->runDryRun($id, 'user:1', 1, 'director', [781])['ok']);
        $this->assertDatabaseMissing('pop_approval_events', ['operation_id' => $id]);
        self::assertSame($before, $this->unchanged());
        $this->expectExceptionMessage('separation of duties');
        $p->approve($id, 'founder-go-test-only', 'user:1', 'director', self::VERSION, 1, [781]);
    }

    public static function approvalTurns(): iterable
    {
        yield 'director' => [0, 2, 'director'];
        yield 'head office' => [1, 3, 'super_admin'];
    }

    #[DataProvider('approvalTurns')]
    public function test_each_approver_is_stopped_if_the_draft_has_changed(int $already, int $user, string $role): void
    {
        $pop = app(PopOperationService::class);
        $id = $pop->createDraft(Correction::REF, $this->parameters(), 'synthetic-case-05', 'user:1', 'director', [781], 1)['id'];
        self::assertTrue($pop->runDryRun($id, 'user:1', 1, 'director', [781])['ok']);
        if ($already) {
            self::assertFalse($pop->approve($id, 'founder-go-test-only', 'user:2', 'director', self::VERSION, 2, [781])['ready']);
        }
        DB::table('LearningRecord')->where('id', 83001)->update(['Progress' => 'new progress']);
        $before = $this->unchanged();
        try {
            $pop->approve($id, 'founder-go-test-only', 'user:'.$user, $role, self::VERSION, $user, [781]);
            self::fail('stale approval unexpectedly granted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('current preview', $e->getMessage());
        }
        self::assertSame($already, DB::table('pop_approval_events')->where('operation_id', $id)->count());
        self::assertSame($before, $this->unchanged());
    }

    public function test_an_interrupted_local_move_only_resumes_its_missing_verification(): void
    {
        [$id, $proof] = $this->approved();
        $path = tempnam(sys_get_temp_dir(), 'assessment-test-resume-');
        self::assertNotFalse($path);
        try {
            $pop = new PopOperationService(new \App\Operations\PopOperationCatalog(), null, $path);
            file_put_contents($path, json_encode(['backend_sha' => self::VERSION], JSON_THROW_ON_ERROR));
            self::assertSame('skipped', $pop->runApprovedLocally($id, 'verify')['status']);
            self::assertTrue($pop->run($id, 'execute', $proof, self::VERSION, 'pop-pi-local')['ok']);
            $after = $this->unchanged();
            self::assertSame('skipped', $pop->runApprovedLocally($id, 'rollback')['status']);
            self::assertSame('skipped', $pop->runApprovedLocally($id, 'execute')['status']);
            self::assertTrue($pop->runApprovedLocally($id, 'verify')['ok']);
            $this->assertDatabaseHas('pop_operation_requests', ['id' => $id, 'status' => 'succeeded']);
            self::assertSame('skipped', $pop->runApprovedLocally($id, 'verify')['status']);
            self::assertSame(1, DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'execute')->count());
            self::assertSame(1, DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'verify')->count());
            self::assertSame($after, $this->unchanged());
        } finally {
            unlink($path);
        }
    }

    public function test_deployed_version_must_match_and_replay_does_not_duplicate_the_move(): void
    {
        [$id] = $this->approved();
        $before = $this->unchanged();
        $path = tempnam(sys_get_temp_dir(), 'assessment-test-deploy-');
        self::assertNotFalse($path);
        try {
            $pop = new PopOperationService(new \App\Operations\PopOperationCatalog(), null, $path);
            file_put_contents($path, json_encode(['backend_sha' => str_repeat('b', 40)], JSON_THROW_ON_ERROR));
            self::assertSame('idle', $pop->runApprovedLocally()['status']);
            self::assertSame($before, $this->unchanged());
            file_put_contents($path, json_encode(['backend_sha' => self::VERSION], JSON_THROW_ON_ERROR));
            self::assertTrue($pop->runApprovedLocally()['ok']);
            $this->assertDatabaseHas('pop_execution_records', ['operation_id' => $id, 'phase' => 'verify', 'result' => 'succeeded']);
            $after = $this->unchanged();
            self::assertNotSame($before, $after);
            self::assertSame('idle', $pop->runApprovedLocally()['status']);
            self::assertSame($after, $this->unchanged());
            self::assertSame(1, LearningRecordAuthorSnapshot::where('learning_record_id', 83001)->count());
        } finally {
            unlink($path);
        }
    }

    public function test_corrupt_recovery_snapshot_fails_verification_without_overwriting_live_work(): void
    {
        [$id, $proof] = $this->approved();
        $move = app(PopOperationService::class)->run($id, 'execute', $proof, self::VERSION, 'pop-pi-local');
        self::assertTrue($move['ok']);
        $after = $this->unchanged();
        $move['snapshot']['before'] = 'broken';
        $check = app(Correction::class)->verify([], $move);
        self::assertSame(['snapshot_unreadable'], $check['errors']);
        self::assertSame($after, $this->unchanged());
    }

    public function test_verification_refuses_new_work_without_reverting_it(): void
    {
        [$id, $proof] = $this->approved();
        $pop = app(PopOperationService::class);
        self::assertTrue($pop->run($id, 'execute', $proof, self::VERSION, 'pop-pi-local')['ok']);
        DB::table('LearningRecord')->where('id', 83001)->update(['Content' => 'new work by the scheduled teacher']);
        $after = $this->unchanged();
        self::assertFalse($pop->run($id, 'verify', $proof, self::VERSION)['ok']);
        self::assertSame($after, $this->unchanged());
    }

    public function test_a_closed_month_blocks_even_a_read_only_proposal(): void
    {
        DB::table('payroll_month_status')->insert(['branch_id' => 781, 'month' => '2026-04', 'status' => 'locked']);
        self::assertSame(['settlement_exists'], app(Correction::class)->plan($this->parameters())['errors']);
    }

    public function test_new_assessment_feedback_blocks_the_move(): void
    {
        DB::table('learning_record_teacher_comments')->insert([
            'learning_record_id' => 83002, 'student_id' => 81002, 'student_class_id' => 81001, 'class_session_id' => 82002,
            'teacher_id' => 85002, 'campus_id' => 781, 'author_user_id' => 2, 'content' => 'separate discussion',
        ]);
        self::assertSame(['discussion_or_push_exists'], app(Correction::class)->plan($this->parameters())['errors']);
    }

    public function test_the_first_preview_rejects_a_same_second_edit_after_drafting(): void
    {
        $pop = app(PopOperationService::class);
        $d = $pop->createDraft(Correction::REF, $this->parameters(), 'synthetic-case-03', 'user:1', 'director', [781], 1);
        self::assertStringNotContainsString(self::TEXT, $d['parameters']);
        DB::table('LearningRecord')->where('id', 83001)->update(['NextHomework' => 'a later version']);
        $before = $this->unchanged();
        $dry = $pop->runDryRun($d['id'], 'user:1', 1, 'director', [781]);
        self::assertFalse($dry['ok']);
        self::assertSame(['draft_changed'], $dry['plan']['errors']);
        self::assertSame($before, $this->unchanged());
    }

    public function test_a_nonlocal_runner_cannot_move_the_assessment(): void
    {
        [$id, $proof] = $this->approved();
        $before = $this->unchanged();
        self::assertFalse(app(PopOperationService::class)->run($id, 'execute', $proof, self::VERSION)['ok']);
        self::assertSame($before, $this->unchanged());
    }

    public function test_a_machine_draft_cannot_be_promoted_to_a_human_correction(): void
    {
        $this->expectExceptionMessage('authenticated human');
        app(PopOperationService::class)->createDraft(Correction::REF, $this->parameters(), 'synthetic-case-06',
            'pop-machine:1', 'pop_machine', [781], 1);
    }

    public function test_the_requester_cannot_choose_the_content_version(): void
    {
        $p = $this->parameters();
        $p['manifest']['draft_version'] = 'copied';
        $this->expectExceptionMessage('original case file');
        app(PopOperationService::class)->createDraft(Correction::REF, $p, 'synthetic-case-04', 'user:1', 'director', [781], 1);
    }

    public function test_duplicate_substitutes_even_for_the_same_teacher_are_ambiguous(): void
    {
        $copy = (array) DB::table('schedules')->where('id', 86002)->first();
        DB::table('schedules')->insert(['id' => 86003] + $copy);
        self::assertSame(['schedule_changed'], app(Correction::class)->plan($this->parameters())['errors']);
    }

    public function test_previously_unscheduled_source_cannot_gain_another_row(): void
    {
        $copy = (array) DB::table('schedules')->where('id', 86001)->first();
        DB::table('schedules')->insert(['id' => 86003, 'status' => 'scheduled', 'schedule_date' => '2026-04-15',
            'start_time' => '18:00', 'end_time' => '20:00'] + $copy);
        self::assertSame(['schedule_changed'], app(Correction::class)->plan($this->parameters())['errors']);
    }

    public function test_even_schedule_changes_with_the_same_teacher_invalidate_both_approvals(): void
    {
        [$id, $proof] = $this->approved();
        DB::table('schedules')->where('id', 86002)->update(['deduction' => 0]);
        $before = $this->unchanged();
        self::assertFalse(app(PopOperationService::class)->run($id, 'execute', $proof, self::VERSION, 'pop-pi-local')['ok']);
        self::assertSame($before, $this->unchanged());
    }

    public function test_even_an_otherwise_exact_case_cannot_cross_payroll_months(): void
    {
        $p = $this->parameters();
        $p['manifest']['to']['date'] = '2026-03-31';
        $case = new Correction(hash('sha256', json_encode(PopOperationService::canonicalParameters($p), JSON_THROW_ON_ERROR)));
        self::assertSame(['cross_month'], $case->plan($p)['errors']);
    }

    public function test_preview_is_exact_read_only_and_hides_the_body(): void
    {
        $before = $this->unchanged();
        $params = $this->parameters();
        self::assertFalse((new Correction())->plan($params)['ok']);
        $c = app(Correction::class);
        self::assertSame(['draft_changed'], $c->plan($params)['errors']);
        $params = $c->freeze($params, 'user:1', 1, 'director');
        $preview = $c->plan($params);
        self::assertTrue($preview['ok'], implode(',', $preview['errors']));
        self::assertSame('pending', $preview['destination_status']);
        self::assertSame(0, $preview['debit_delta']);
        self::assertStringNotContainsString(self::TEXT, json_encode($preview, JSON_THROW_ON_ERROR));
        $params['manifest']['from']['lesson']++;
        self::assertFalse(app(Correction::class)->plan($params)['ok']);
        self::assertSame($before, $this->unchanged());
    }

    /** @return array{0:string,1:string} */
    private function approved(): array
    {
        $pop = app(PopOperationService::class);
        $id = $pop->createDraft(Correction::REF, $this->parameters(), 'synthetic-case-01', 'user:1', 'director', [781], 1)['id'];
        $dry = $pop->runDryRun($id, 'user:1', 1, 'director', [781]);
        self::assertTrue($dry['ok'], implode(',', $dry['plan']['errors']));
        self::assertStringNotContainsString(self::TEXT, json_encode($dry, JSON_THROW_ON_ERROR));
        $first = $pop->approve($id, 'founder-go-test-only', 'user:2', 'director', self::VERSION, 2, [781]);
        self::assertFalse($first['ready']);
        $next = $pop->approve($id, 'founder-go-test-only', 'user:3', 'super_admin', self::VERSION, 3, [781]);
        self::assertTrue($next['ready']);

        return [$id, $next['token']];
    }

    public function test_move_only_the_authors_work_keep_both_lessons_and_require_review(): void
    {
        $before = $this->unchanged(false);
        [$id, $proof] = $this->approved();
        $pop = app(PopOperationService::class);
        $r = $pop->run($id, 'execute', $proof, self::VERSION, 'pop-pi-local');
        self::assertSame('succeeded', $r['result']);
        self::assertStringNotContainsString(self::TEXT, json_encode($r, JSON_THROW_ON_ERROR));
        $from = LearningRecord::findOrFail(83001);
        $to = LearningRecord::findOrFail(83002);
        self::assertSame(85001, (int) $from->TeacherID);
        self::assertFalse(LearningRecordMutableOwnership::isFilledByTeacher($from));
        self::assertSame(85002, (int) $to->TeacherID);
        self::assertTrue(LearningRecordMutableOwnership::isFilledByTeacher($to));
        self::assertSame('pending', $to->Status);
        self::assertSame('pending', $from->Status);
        self::assertNull($to->ApprovedAt);
        self::assertNull($to->ApprovedBy);
        self::assertTrue((bool) $to->SessionDeducted);
        self::assertFalse((bool) $from->SessionDeducted);
        foreach (['Content' => self::TEXT] + self::OTHER as $key => $value) {
            self::assertSame($value, (string) $to->getRawOriginal($key), $key);
            self::assertSame('', (string) $from->getRawOriginal($key), $key);
        }
        $snapshot = LearningRecordAuthorSnapshot::where('learning_record_id', 83001)->sole();
        self::assertSame(85002, (int) $snapshot->author_teacher_id);
        self::assertSame(self::TEXT, $snapshot->payload['Content']);
        $recovery = json_decode(Crypt::decryptString($r['snapshot']['before']), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(self::TEXT, $recovery['from']['Content']);
        self::assertSame(self::PLACEHOLDER, $recovery['to']['Content']);
        self::assertSame($before, $this->unchanged(false));
        self::assertSame('succeeded', $pop->run($id, 'verify', $proof, self::VERSION)['result']);
        ApprovalSessionSyncService::syncOnApprove($to, $to->studentClass, 2);
        self::assertSame($before, $this->unchanged(false));
        self::assertFalse(app(Correction::class)->plan($this->parameters())['ok']);
    }
}
