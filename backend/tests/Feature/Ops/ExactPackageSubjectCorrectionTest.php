<?php

namespace Tests\Feature\Ops;

use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\LearningRecordController;
use App\Models\CoursePackage;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Operations\PopOperationCatalog;
use App\Operations\PopOperationService;
use App\Operations\Strategies\ExactPackageSubjectCorrectionStrategy as Correction;
use App\Services\CourseLeaveCascadeService;
use App\Services\SessionDeductionService;
use App\Services\SharedPackagePlanningService;
use App\Services\StudentClassActivity;
use DomainException;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class ExactPackageSubjectCorrectionTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    // Entirely synthetic. The deployed pin must reject these inputs.
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CAMPUS = 791;
    private const STUDENT = 92001;
    private const FROM = 92002;
    private const TO = 92003;
    private const PACKAGE = 92004;
    private const SOURCE_SUBJECT = 92101;
    private const TARGET_SUBJECT = 92102;
    private const SOURCE_TEACHER = 92201;
    private const TARGET_TEACHER = 92202;
    private const OVERLAP = 93002;
    private const EMPTY_SLOT = 93005;
    private const TAIL = 93006;
    private const PREVIOUS = 93007;
    private const AT = '2026-02-14 14:00:00';
    private const LESSONS = [
        93001 => [94001, 95001, 96001, 97001, 98001, 98002],
        self::OVERLAP => [94002, 95002, 96002, 97002, 98003, 98004],
        93003 => [94003, 95003, 96003, 97003, 98005, 98006],
        93004 => [94004, 95004, 96004, 97004, 98007, 98008],
    ];
    private const DATES = ['2026-02-03', '2026-02-07', '2026-02-10', '2026-02-13'];

    /** @return array<string,mixed> */
    private function parameters(): array
    {
        $slots = array_combine(array_keys(self::LESSONS), array_map(fn ($d) => [$d, '16:00:00', '18:00:00'], self::DATES));

        return ['campus_id' => self::CAMPUS, 'decision_reference' => Correction::REF, 'manifest' => [
            'student' => self::STUDENT, 'from' => self::FROM, 'to' => self::TO, 'package' => self::PACKAGE,
            'sourceSubject' => self::SOURCE_SUBJECT, 'targetSubject' => self::TARGET_SUBJECT,
            'sourceTeacher' => self::SOURCE_TEACHER, 'targetTeacher' => self::TARGET_TEACHER,
            'emptySlot' => self::EMPTY_SLOT, 'overlap' => self::OVERLAP,
            'tail' => self::TAIL, 'previous' => self::PREVIOUS, 'cancelledAt' => self::AT,
            'reverseCharge' => 96005, 'reverseDebit' => 97005, 'cancelAudit' => 99001, 'tailAudit' => 99002,
            'previousSlot' => ['2033-04-04', '16:00:00', '18:00:00'], 'tailSlot' => ['2033-04-11', '16:00:00', '18:00:00'],
            'lessons' => self::LESSONS, 'slots' => $slots, 'nonce' => 'test-only',
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $canonical = PopOperationService::canonicalParameters($this->parameters());
        $this->app->instance(Correction::class, new Correction(hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR))));
        DB::table('Student')->insert(['id' => self::STUDENT, 'name' => 'fixture', 'CampusID' => self::CAMPUS, 'ClassID' => 1, 'enable' => 1]);
        DB::table('course_packages')->insert([
            'id' => self::PACKAGE, 'student_id' => self::STUDENT, 'campus_id' => self::CAMPUS, 'name' => 'Test', 'billing_mode' => 'count',
            'total_sessions' => 13, 'remaining_sessions' => 9, 'used_sessions' => 4, 'class_type' => 'one_on_two',
            'stop' => 0, 'enabled' => 1,
        ]);
        foreach ([[self::TO, self::TARGET_SUBJECT, self::TARGET_TEACHER, '地理', 2], [self::FROM, self::SOURCE_SUBJECT, self::SOURCE_TEACHER, '歷史', 1]] as [$course, $subject, $teacher, $label, $day]) {
            DB::table('Subject')->updateOrInsert(['id' => $subject], ['Subject_Name' => $label, 'School_id' => 1, 'Grade_no' => 1]);
            DB::table('StudentClass')->insert([
                'ID' => $course, 'SubjectID' => $subject, 'TeacherID' => $teacher, 'StudentID' => self::STUDENT,
                'GradeID' => 1, 'by1' => 1, 'Period' => 4, 'week' => $day, 'time' => '16:00:00',
                'week1' => 6, 'time1' => '16:00:00', 'SessionDuration' => 120, 'ClassType' => 'one_on_three',
                'StartDate' => '2026-01-01', 'ScheduleMode' => 'count', 'deduction_basis' => 'fixed_session',
                'PackageID' => self::PACKAGE, 'SessionCount' => 13, 'UsedSessions' => 6, 'RemainingSessions' => 7,
                'TotalHours' => 26, 'Rate' => 100, 'Pay' => 0, 'RemainingMinutes' => 90, 'Stop' => 0, 'Charge' => 1234, 'Paid' => 1,
            ]);
        }
        $dates = array_combine(array_keys(self::LESSONS), self::DATES);
        foreach (self::LESSONS as $lesson => [$attendance, $record, $charge, $debit, $anchor, $child]) {
            $date = $dates[$lesson];
            $this->seedSession($lesson, self::FROM, $date, 'attended');
            DB::table('StudentSingIn')->insert([
                'id' => $attendance, 'ClassSessionID' => $lesson, 'StudentClassID' => self::FROM, 'StudentID' => self::STUDENT,
                'TeacherID' => self::TARGET_TEACHER, 'RecordedByUserID' => self::TARGET_TEACHER, 'GradeID' => 1, 'SubjectID' => self::SOURCE_SUBJECT, 'CampusID' => self::CAMPUS,
                'Get1byID' => 1, 'Hours' => 2, 'SignInDT' => $date.' 16:00:00', 'SignOutDT' => $date.' 18:00:00',
                'SessionDeducted' => 1, 'Status' => 'present',
            ]);
            DB::table('LearningRecord')->insert([
                'id' => $record, 'StudentID' => 0, 'StudentClassID' => self::FROM, 'ClassSessionID' => $lesson,
                'TeacherID' => self::TARGET_TEACHER, 'Content' => 'protected-content-'.$record, 'Subject' => '歷史', 'Status' => 'pending',
                'SessionDate' => $date, 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
                'SessionDeducted' => 0, 'ExcludeFromSubjectCount' => 0, 'updated_at' => '2026-02-14 14:00:00',
            ]);
            DB::table('session_deduction_ledger')->insert([
                'id' => $charge, 'student_class_id' => self::FROM, 'class_session_id' => $lesson,
                'event_type' => 'deduct', 'source' => 'attendance',
            ]);
            $this->debit($debit, $lesson);
            foreach ([$anchor, $child] as $id) {
                DB::table('schedules')->insert([
                    'id' => $id, 'student_id' => self::STUDENT, 'teacher_id' => $id === $anchor ? self::SOURCE_TEACHER : self::TARGET_TEACHER, 'branch_id' => self::CAMPUS,
                    'student_course_id' => self::FROM, 'day_of_week' => date('N', strtotime($date)), 'schedule_date' => $date,
                    'start_time' => '16:00', 'end_time' => '18:00', 'duration_hours' => 2,
                    'status' => $id === $anchor ? 'rescheduled' : 'scheduled', 'type' => 'normal',
                    'deduction' => $id === $anchor ? 0 : 1, 'original_schedule_id' => $id === $anchor ? null : $anchor,
                ]);
            }
        }
        $this->seedSession(self::EMPTY_SLOT, self::TO, '2026-02-07', 'scheduled');
        $this->seedSession(99999, self::FROM, '2026-01-26', 'attended');
        $this->debit(9999, 99999);
        $this->seedSession(self::PREVIOUS, self::FROM, '2033-04-04', 'scheduled');
        $this->seedSession(self::TAIL, self::FROM, '2033-04-11', 'scheduled');
        DB::table('StudentClass')->where('ID', self::FROM)->update(['EndDate' => '2033-04-11']);
        DB::table('ClassSession')->where('id', self::TAIL)->update([
            'Note' => CourseLeaveCascadeService::buildAutoExtendedNote(self::DATES[1], self::OVERLAP), 'created_at' => self::AT, 'updated_at' => self::AT,
        ]);
        DB::table('ClassSession')->where('id', self::OVERLAP)->update(['Status' => 'cancelled', 'Note' => 'cancelled-after-attended', 'updated_at' => self::AT]);
        foreach (['StudentSingIn', 'LearningRecord'] as $table) {
            DB::table($table)->where('ClassSessionID', self::OVERLAP)->update(['VoidedAt' => self::AT, 'VoidedByUserID' => 7, 'VoidReason' => 'private-void-text']);
        }
        $event = ['class_session_id' => self::OVERLAP, 'student_class_id' => self::FROM, 'created_at' => self::AT];
        DB::table('session_deduction_ledger')->insert($event + ['id' => 96005, 'event_type' => 'reverse', 'source' => 'status_adjust', 'created_by' => 7]);
        DB::table('package_session_ledger')->insert($event + ['id' => 97005, 'package_id' => self::PACKAGE, 'delta' => 1, 'reason' => 'status_adjust', 'recorded_by' => 7]);
        foreach ([99001 => self::OVERLAP, 99002 => self::TAIL] as $audit => $lesson) {
            $s = (array) DB::table('ClassSession')->where('id', $lesson)->first();
            DB::table('schedule_audit_logs')->insert([
                'id' => $audit, 'session_id' => $lesson, 'action_type' => $lesson === self::TAIL ? 'create' : 'update',
                'operator_id' => 7, 'branch_id' => self::CAMPUS, 'description' => 'fixture', 'created_at' => self::AT,
                'old_data' => $lesson === self::TAIL ? null : json_encode(['Status' => 'attended'] + $s), 'new_data' => json_encode($s),
            ]);
        }
        foreach ([array_key_first(self::LESSONS), self::OVERLAP, 99999] as $session) {
            DB::table('Notifications')->insert([
                'Type' => 'substitute', 'CampusID' => self::CAMPUS, 'SourceType' => 'ClassSession',
                'SourceID' => $session, 'SourceKey' => 'substitute:'.$session, 'Title' => 'old notice',
                'ResolvedAt' => $session === self::OVERLAP ? '2026-02-15 14:00:00' : null,
            ]);
        }
    }

    private function seedSession(int $id, int $course, string $date, string $status): void
    {
        DB::table('ClassSession')->insert([
            'id' => $id, 'StudentClassID' => $course, 'SessionDate' => $date, 'StartTime' => '16:00:00',
            'EndTime' => '18:00:00', 'Status' => $status, 'IsContractException' => $status === 'attended',
            'OriginalSessionDate' => $status === 'attended' ? '2026-03-02' : $date,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function debit(int $id, int $lesson, int $owner = self::FROM): void
    {
        DB::table('package_session_ledger')->insert([
            'id' => $id, 'package_id' => self::PACKAGE, 'student_class_id' => $owner, 'class_session_id' => $lesson,
            'delta' => -1, 'reason' => 'attendance',
        ]);
    }

    private function dumpState(): string
    {
        $state = [];
        foreach (['StudentClass', 'ClassSession', 'LearningRecord', 'StudentSingIn', 'session_deduction_ledger',
            'course_packages', 'package_session_ledger', 'schedules', 'class_session_reassignments', 'Notifications'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get();
        }

        return json_encode($state, JSON_THROW_ON_ERROR);
    }

    public function test_preview_is_read_only_and_does_not_expose_assessment_text(): void
    {
        $before = $this->dumpState();
        $plan = app(Correction::class)->plan($this->parameters());
        self::assertTrue($plan['ok'], implode(',', $plan['errors']));
        self::assertSame('before', $plan['state']);
        self::assertSame(4, $plan['counts']['lessons']);
        self::assertSame(1, $plan['counts']['resolve_notices']);
        self::assertSame(4, $plan['counts']['member_counters_after'][self::TO]['UsedSessions']);
        self::assertSame(1, $plan['counts']['member_counters_after'][self::FROM]['UsedSessions']);
        self::assertSame(9, $plan['counts']['remaining']);
        self::assertSame(8, $plan['counts']['remaining_after']);
        self::assertSame(1, $plan['counts']['debit_delta']);
        self::assertStringNotContainsString('private-void-text', json_encode($plan, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('protected-content', json_encode($plan, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->dumpState());
    }

    public function test_attribution_preserves_any_intervening_pool_usage_and_both_ledger_nets(): void
    {
        $this->seed = (int) (getenv('ERIS_SEED') ?: 770421);
        $this->shrinkingTimeLimit(3)->limitTo(14)->forAll(Generators::choose(0, 8), Generators::choose(0, 8))
            ->then(function (int $extra, int $cut): void {
                DB::beginTransaction();
                try {
                    $to = min($extra, $cut);
                    for ($i = 0; $i < $extra; ++$i) {
                        $owner = $i < $to ? self::TO : self::FROM;
                        $this->seedSession(71000 + $i, $owner, sprintf('2026-01-%02d', $i + 1), 'attended');
                        $this->debit(72000 + $i, 71000 + $i, $owner);
                    }
                    $balance = ['used_sessions' => 5 + $extra, 'remaining_sessions' => 8 - $extra];
                    DB::table('course_packages')->where('id', self::PACKAGE)->update(['used_sessions' => 4 + $extra, 'remaining_sessions' => 9 - $extra]);
                    [$id, $token] = $this->approved();
                    self::assertTrue(app(PopOperationService::class)->run($id, 'execute', $token, self::SHA)['ok']);
                    $this->assertDatabaseHas('course_packages', ['id' => self::PACKAGE] + $balance);
                    self::assertSame(-5 - $extra, (int) DB::table('package_session_ledger')->where('package_id', self::PACKAGE)->sum('delta'));
                    self::assertSame(4, \App\Models\SessionDeductionLedger::netCount(self::TO));
                    foreach ([self::TO => 4 + $to, self::FROM => 1 + $extra - $to] as $course => $expected) {
                        $this->assertDatabaseHas('StudentClass', ['ID' => $course, 'UsedSessions' => $expected, 'RemainingSessions' => 8 - $extra]);
                    }
                } finally {
                    DB::rollBack();
                }
            });
    }

    private function assertTeacherViews(int $course, string $subject): void
    {
        $request = Request::create('/', 'GET', ['start_date' => '2026-02-01', 'end_date' => '2026-02-28', 'branch_id' => self::CAMPUS]);
        $request->attributes->add(['auth_role' => 'teacher', 'auth_teacher_id' => self::TARGET_TEACHER, 'auth_campus_ids' => [self::CAMPUS]]);
        $attendance = app(AttendanceController::class)->index($request)->getData(true)['data'];
        $records = app(LearningRecordController::class)->index($request)->getData(true)['data'];
        foreach ([$attendance, $records] as $rows) {
            $expected = $course === self::TO ? array_keys(self::LESSONS) : array_diff(array_keys(self::LESSONS), [self::OVERLAP]);
            self::assertEqualsCanonicalizing($expected, array_column($rows, 'ClassSessionID'));
            self::assertSame([$course], array_unique(array_column($rows, 'StudentClassID')));
        }
        self::assertSame([$subject], array_unique(array_column($attendance, 'subject_name')));
        self::assertSame([$subject], array_unique(array_column($records, 'student_class_label')));
        self::assertSame([self::TARGET_TEACHER], array_unique(array_column($records, 'effective_teacher_id')));
    }

    /** @return array{0:string,1:string} */
    private function approved(): array
    {
        $service = app(PopOperationService::class);
        $id = $this->firstApproval();
        $second = $service->approve($id, 'founder-go-test-case', 'user:3', 'super_admin', self::SHA, 3, [self::CAMPUS]);
        self::assertTrue($second['ready']);

        return [$id, $second['token']];
    }

    private function firstApproval(int $minutes = 15): string
    {
        $service = app(PopOperationService::class);
        $id = $service->createDraft(Correction::REF, $this->parameters(), 'subject-test-fixture', 'user:1', 'director', [self::CAMPUS], 1)['id'];
        $dry = $service->runDryRun($id, 'user:1', 1, 'director', [self::CAMPUS]);
        self::assertTrue($dry['ok'], implode(',', $dry['plan']['errors']));
        $first = $service->approve($id, 'founder-go-test-case', 'user:2', 'director', self::SHA, 2, [self::CAMPUS], $minutes);
        self::assertNull($first['token']);

        return $id;
    }

    public function test_the_first_approval_must_still_be_current_for_the_second_approver(): void
    {
        $id = $this->firstApproval(1);
        $this->travel(2)->minutes();
        $this->expectExceptionMessage('separate, current approvals');
        app(PopOperationService::class)->approve($id, 'founder-go-test-case', 'user:3', 'super_admin', self::SHA, 3, [self::CAMPUS]);
    }

    public function test_two_roles_cannot_be_cast_by_one_person(): void
    {
        $id = $this->firstApproval();
        $this->expectExceptionMessage('separate, current approvals');
        app(PopOperationService::class)->approve($id, 'founder-go-test-case', 'user:2', 'super_admin', self::SHA, 2, [self::CAMPUS]);
    }

    public function test_the_token_expires_with_the_earliest_approval(): void
    {
        $this->freezeTime();
        $id = $this->firstApproval(1);
        $pop = app(PopOperationService::class);
        $second = $pop->approve($id, 'founder-go-test-case', 'user:3', 'super_admin', self::SHA, 3, [self::CAMPUS]);
        self::assertSame(now()->addMinute()->timestamp, (int) explode('.', $second['token'])[0]);
        $this->travel(2)->minutes();
        $this->expectExceptionMessage('missing, expired');
        $pop->run($id, 'execute', $second['token'], self::SHA);
    }

    public function test_recheck_the_non_signing_event_on_both_local_claim_and_execution(): void
    {
        [$id, $token] = $this->approved();
        $first = DB::table('pop_approval_events')->where('operation_id', $id)->where('approver_role', 'director');
        $first->update(['parameters_hash' => str_repeat('e', 64)]);
        $pop = app(PopOperationService::class);
        try {
            $pop->runApprovedLocally($id);
            self::fail('No claim with parameter drift');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('separate, current approvals', $e->getMessage());
        }
        $first->update(['parameters_hash' => DB::table('pop_operation_requests')->where('id', $id)->value('parameters_hash'),
            'expires_at' => now()->subMinute()]);
        $this->expectExceptionMessage('separate, current approvals');
        $pop->run($id, 'execute', $token, self::SHA);
    }

    public function test_stale_approval_also_stops_the_locked_strategy_before_its_first_write(): void
    {
        [$id] = $this->approved();
        $strategy = app(Correction::class);
        $plan = $strategy->plan($this->parameters());
        $state = $this->dumpState();
        $this->travel(16)->minutes();
        try {
            $strategy->execute($plan, ['operation_id' => $id]);
            self::fail('An approved status cannot keep expired approvals alive');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('separate, current approvals', $e->getMessage());
        }
        self::assertSame($state, $this->dumpState());
    }

    public function test_pop_restores_the_voided_lesson_and_charges_only_its_reversed_debit_once(): void
    {
        $this->assertTeacherViews(self::FROM, '歷史');
        [$id, $token] = $this->approved();
        $service = app(PopOperationService::class);
        $receipt = $service->run($id, 'execute', $token, self::SHA);
        self::assertSame('succeeded', $receipt['result']);
        $this->assertTeacherViews(self::TO, '地理');
        self::assertSame('歷史', $receipt['snapshot']['LearningRecord'][array_values(self::LESSONS)[0][1]]['Subject']);
        self::assertSame('scheduled', $receipt['snapshot']['ClassSession'][self::EMPTY_SLOT]['Status']);
        self::assertStringNotContainsString('protected-content', json_encode($receipt, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('private-void-text', json_encode($receipt, JSON_THROW_ON_ERROR));
        $snapshot = $receipt['snapshot'];
        self::assertSame('private-void-text', \Illuminate\Support\Facades\Crypt::decryptString($snapshot['LearningRecord'][self::LESSONS[self::OVERLAP][1]]['VoidReason']));
        self::assertSame('cancelled', $snapshot['ClassSession'][self::OVERLAP]['Status']);
        self::assertSame('2033-04-11 00:00:00', $snapshot['StudentClass'][self::FROM]['EndDate']);
        self::assertSame(9, $snapshot['course_packages'][self::PACKAGE]['remaining_sessions']);
        $this->assertDatabaseHas('session_deduction_ledger', ['id' => $receipt['restored_debits']['session_deduction_ledger'],
            'class_session_id' => self::OVERLAP, 'event_type' => 'deduct', 'student_class_id' => self::TO]);
        $this->assertDatabaseHas('package_session_ledger', ['id' => $receipt['restored_debits']['package_session_ledger'],
            'class_session_id' => self::OVERLAP, 'delta' => -1, 'student_class_id' => self::TO]);
        self::assertSame(4, $receipt['updated']);
        self::assertSame($receipt['execution_id'], $service->run($id, 'execute', $token, self::SHA)['execution_id']);
        self::assertTrue($service->run($id, 'verify', $token, self::SHA)['ok']);
        foreach (self::LESSONS as $session => [$attendance, $record, $charge, $debit]) {
            $this->assertDatabaseHas('ClassSession', [
                'id' => $session, 'StudentClassID' => self::TO, 'Status' => 'attended', 'OriginalSessionDate' => '2026-03-02',
                'IsContractException' => $session === array_key_last(self::LESSONS) ? 1 : 0,
            ]);
            $this->assertDatabaseHas('StudentSingIn', [
                'id' => $attendance, 'ClassSessionID' => $session, 'StudentClassID' => self::TO, 'SubjectID' => self::TARGET_SUBJECT,
                'TeacherID' => self::TARGET_TEACHER, 'SessionDeducted' => 1, 'Status' => 'present', 'VoidedAt' => null, 'VoidReason' => null,
            ]);
            $this->assertDatabaseHas('LearningRecord', [
                'id' => $record, 'StudentClassID' => self::TO, 'ClassSessionID' => $session, 'Subject' => '地理',
                'TeacherID' => self::TARGET_TEACHER, 'StudentID' => 0, 'Content' => 'protected-content-'.$record, 'Status' => 'pending',
                'updated_at' => '2026-02-14 14:00:00', 'VoidedAt' => null, 'VoidReason' => null,
            ]);
            $this->assertDatabaseHas('session_deduction_ledger', ['id' => $charge, 'student_class_id' => self::TO, 'event_type' => 'deduct']);
            $this->assertDatabaseHas('package_session_ledger', ['id' => $debit, 'student_class_id' => self::TO, 'delta' => -1]);
        }
        $this->assertDatabaseHas('ClassSession', ['id' => self::EMPTY_SLOT, 'Status' => 'cancelled']);
        $this->assertDatabaseHas('ClassSession', ['id' => self::TAIL, 'Status' => 'cancelled']);
        $this->assertDatabaseHas('ClassSession', ['id' => self::PREVIOUS, 'Status' => 'scheduled']);
        $this->assertDatabaseHas('StudentClass', ['ID' => self::FROM, 'EndDate' => '2033-04-04 00:00:00']);
        $this->assertDatabaseHas('session_deduction_ledger', ['id' => 96005, 'student_class_id' => self::TO, 'event_type' => 'reverse']);
        $this->assertDatabaseHas('package_session_ledger', ['id' => 97005, 'student_class_id' => self::TO, 'delta' => 1]);
        $this->assertDatabaseHas('package_session_ledger', ['class_session_id' => self::OVERLAP, 'student_class_id' => self::TO, 'delta' => -1, 'reason' => 'attendance#2']);
        $this->assertDatabaseHas('ClassSession', ['id' => 99999, 'StudentClassID' => self::FROM, 'Status' => 'attended']);
        $this->assertDatabaseHas('package_session_ledger', ['id' => 9999, 'student_class_id' => self::FROM, 'delta' => -1]);
        $this->assertDatabaseHas('course_packages', ['id' => self::PACKAGE, 'used_sessions' => 5, 'remaining_sessions' => 8]);
        foreach ([self::TO => 4, self::FROM => 1] as $course => $used) {
            $this->assertDatabaseHas('StudentClass', [
                'ID' => $course, 'UsedSessions' => $used, 'RemainingSessions' => 8, 'RemainingMinutes' => (13 - $used) * 120,
                'Charge' => 1234, 'Paid' => 1,
            ]);
        }
        self::assertSame(8, DB::table('schedules')->where('status', 'superseded')->where('deduction', 0)->count());
        $this->assertDatabaseCount('Notifications', 3);
        self::assertNotNull(DB::table('Notifications')->where('SourceKey', 'substitute:'.array_key_first(self::LESSONS))->value('ResolvedAt'));
        $this->assertDatabaseHas('Notifications', ['SourceKey' => 'substitute:'.self::OVERLAP, 'ResolvedAt' => '2026-02-15 14:00:00']);
        $this->assertDatabaseHas('Notifications', ['SourceKey' => 'substitute:99999', 'ResolvedAt' => null]);
        $this->assertDatabaseCount('class_session_reassignments', 4);
        $this->assertDatabaseCount('StudentSingIn', 4);
        $this->assertDatabaseCount('LearningRecord', 4);
        $this->assertDatabaseCount('session_deduction_ledger', 6);
        $this->assertDatabaseCount('package_session_ledger', 7);
        self::assertFalse(app(Correction::class)->plan($this->parameters())['ok']);
    }

    public function test_a_new_booking_past_the_previous_end_blocks_the_shortening(): void
    {
        [$id, $token] = $this->approved();
        $this->seedSession(73100, self::FROM, '2033-04-18', 'scheduled');
        $before = $this->dumpState();
        self::assertFalse(app(PopOperationService::class)->run($id, 'execute', $token, self::SHA)['ok']);
        self::assertSame($before, $this->dumpState());
    }

    public function test_exhausted_credit_cannot_be_restored_even_on_consistent_ledgers(): void
    {
        for ($i = 1; $i <= 9; ++$i) {
            $this->seedSession(70000 + $i, self::FROM, sprintf('2026-01-%02d', $i), 'attended');
            $this->debit(71000 + $i, 70000 + $i);
        }
        DB::table('course_packages')->where('id', self::PACKAGE)->update(['used_sessions' => 13, 'remaining_sessions' => 0]);
        self::assertSame(['pool_balance'], app(Correction::class)->plan($this->parameters())['errors']);
    }

    public function test_receipt_failure_rolls_back_all_changes_including_the_blank_slot_and_audit(): void
    {
        [$id, $token] = $this->approved();
        $before = $this->dumpState();
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$injected): void {
            if (!$injected && str_contains($sql, 'into `pop_execution_records`')
                && in_array('succeeded', $bindings, true)) {
                $injected = true;
                throw new RuntimeException('synthetic receipt failure');
            }
        });
        $result = app(PopOperationService::class)->run($id, 'execute', $token, self::SHA);
        self::assertTrue($injected);
        self::assertFalse($result['ok']);
        self::assertSame($before, $this->dumpState());
        $this->assertDatabaseMissing('security_audit_events', ['event_type' => 'pop.shared_pool_lesson_correction']);
        $this->assertDatabaseMissing('pop_execution_records', ['operation_id' => $id, 'phase' => 'execute', 'result' => 'succeeded']);
    }

    public function test_verify_reads_back_the_live_records(): void
    {
        [$id, $token] = $this->approved();
        $service = app(PopOperationService::class);
        self::assertTrue($service->run($id, 'execute', $token, self::SHA)['ok']);
        DB::table('StudentSingIn')->where('id', array_values(self::LESSONS)[0][0])->update(['SubjectID' => self::SOURCE_SUBJECT]);
        self::assertFalse($service->run($id, 'verify', $token, self::SHA)['ok']);
    }

    public function test_pi_local_poll_binds_the_approved_deployment_and_preserves_a_newer_live_pool(): void
    {
        $this->seedSession(99998, self::FROM, '2026-01-19', 'attended');
        $this->debit(9998, 99998);
        DB::table('course_packages')->where('id', self::PACKAGE)->update(['used_sessions' => 5, 'remaining_sessions' => 8]);
        [$id] = $this->approved();
        $path = tempnam(sys_get_temp_dir(), 'package-subject-deploy-');
        self::assertNotFalse($path);
        try {
            $pop = new PopOperationService(new PopOperationCatalog(), null, $path);
            file_put_contents($path, json_encode(['backend_sha' => str_repeat('b', 40)], JSON_THROW_ON_ERROR));
            self::assertSame('idle', $pop->runApprovedLocally()['status']);
            $this->assertDatabaseHas('ClassSession', ['id' => self::EMPTY_SLOT, 'Status' => 'scheduled']);
            file_put_contents($path, json_encode(['backend_sha' => self::SHA], JSON_THROW_ON_ERROR));
            self::assertTrue($pop->runApprovedLocally()['ok']);
            $this->assertDatabaseHas('pop_execution_records', ['operation_id' => $id, 'phase' => 'verify', 'result' => 'succeeded']);
            $this->assertDatabaseHas('course_packages', ['id' => self::PACKAGE, 'used_sessions' => 6, 'remaining_sessions' => 7]);
            $this->assertDatabaseHas('StudentClass', ['ID' => self::FROM, 'UsedSessions' => 2, 'RemainingSessions' => 7]);
        } finally {
            unlink($path);
        }
    }

    public function test_a_successful_preview_cannot_execute_or_be_self_approved(): void
    {
        $service = app(PopOperationService::class);
        $id = $service->createDraft(Correction::REF, $this->parameters(), 'preview-only', 'user:1', 'director', [self::CAMPUS], 1)['id'];
        $preview = $service->runDryRun($id, 'user:1', 1, 'director', [self::CAMPUS]);
        self::assertTrue($preview['ok']);
        try {
            app(Correction::class)->execute($preview['plan'], ['operation_id' => $id]);
            self::fail('A successful dry-run is not an approval');
        } catch (DomainException $e) {
            self::assertSame('approved_request_required', $e->getMessage());
        }
        $this->expectExceptionMessage('separation of duties');
        $service->approve($id, 'founder-go-test-case', 'user:1', 'director', self::SHA, 1, [self::CAMPUS]);
    }

    public function test_historical_completions_count_for_course_usage_without_spending_shared_credit(): void
    {
        for ($day = 1; $day <= 10; ++$day) {
            $this->seedSession(80000 + $day, self::TO, sprintf('2026-01-%02d', $day), 'completed');
        }
        [$id, $token] = $this->approved();
        $receipt = app(PopOperationService::class)->run($id, 'execute', $token, self::SHA);
        self::assertTrue($receipt['ok']);
        $expected = SessionDeductionService::batchExpectedUsedSessions([self::TO, self::FROM]);
        self::assertSame(13, $expected[self::TO]);
        self::assertSame(13, $receipt['course_usage'][self::TO]);
        $this->assertDatabaseHas('StudentClass', ['ID' => self::TO, 'UsedSessions' => 4, 'RemainingSessions' => 8, 'Stop' => 0]);
        self::assertSame(2, StudentClass::whereIn('ID', [self::TO, self::FROM])->holdsTemplateSeat()->count());
        self::assertNull(StudentClassActivity::historyReason(StudentClass::findOrFail(self::TO), 0, ['status' => 'paid']));
        $planning = app(SharedPackagePlanningService::class)->summarize(CoursePackage::findOrFail(self::PACKAGE));
        self::assertSame(8, $planning['remaining_sessions']);
        self::assertSame(5, $planning['actual_consumed']);
        $attendance = StudentSignIn::findOrFail(array_values(self::LESSONS)[0][0]);
        self::assertFalse(SessionDeductionService::deductOnAttendance(StudentClass::findOrFail(self::TO), $attendance));
        $this->assertDatabaseHas('StudentClass', ['ID' => self::TO, 'RemainingSessions' => 0]);
        self::assertTrue(StudentClass::whereKey(self::TO)->holdsTemplateSeat()->exists());
        $this->seedSession(99007, self::TO, '2026-03-10', 'attended');
        self::assertTrue(SessionDeductionService::deductOnAttendance(StudentClass::findOrFail(self::TO), null, 99007));
        $this->assertDatabaseHas('course_packages', ['id' => self::PACKAGE, 'used_sessions' => 6, 'remaining_sessions' => 7]);
        self::assertTrue(StudentClass::whereKey(self::TO)->holdsTemplateSeat()->exists());
        self::assertTrue(StudentClass::applyHoldsTemplateSeat(DB::table('StudentClass as sc')->where('sc.ID', self::TO), 'sc')->exists());
        foreach (['student_id' => 999, 'campus_id' => 999, 'enabled' => 0, 'stop' => 1, 'remaining_sessions' => 0, 'total_sessions' => 20] as $field => $value) {
            $pool = DB::table('course_packages')->where('id', self::PACKAGE);
            $old = $pool->value($field);
            $pool->update([$field => $value]);
            self::assertFalse(StudentClass::whereKey(self::TO)->holdsTemplateSeat()->exists(), $field);
            $pool->update([$field => $old]);
        }
        DB::table('StudentClass')->where('ID', self::TO)->update(['Stop' => 1]);
        self::assertFalse(StudentClass::whereKey(self::TO)->holdsTemplateSeat()->exists());
    }

    public function test_only_a_director_in_the_expected_branch_can_request_this_case_as_director(): void
    {
        $this->expectExceptionMessage('outside the actor scope');
        app(PopOperationService::class)->createDraft(Correction::REF, $this->parameters(), 'preview-only', 'user:1', 'director', [4], 1);
    }

    public function test_an_edit_after_dry_run_is_not_authorized_by_a_fresh_plan_at_execution(): void
    {
        [$id, $token] = $this->approved();
        DB::table('LearningRecord')->where('id', array_values(self::LESSONS)[0][1])->update(['Content' => 'teacher edit after approval']);
        self::assertTrue(app(Correction::class)->plan($this->parameters())['ok']);
        self::assertFalse(app(PopOperationService::class)->run($id, 'execute', $token, self::SHA)['ok']);
        $this->assertDatabaseHas('LearningRecord', ['id' => array_values(self::LESSONS)[0][1], 'Content' => 'teacher edit after approval', 'StudentClassID' => self::FROM]);
        $this->assertDatabaseHas('ClassSession', ['id' => self::EMPTY_SLOT, 'Status' => 'scheduled']);
        $this->assertDatabaseCount('class_session_reassignments', 0);
    }

    public function test_a_follow_up_on_a_different_date_after_approval_blocks_the_move(): void
    {
        [$id, $token] = $this->approved();
        DB::table('LearningRecord')->insert([
            'StudentID' => 0, 'StudentClassID' => self::FROM, 'ClassSessionID' => 99999, 'TeacherID' => self::TARGET_TEACHER,
            'SessionDate' => '2026-03-03', 'Status' => 'pending', 'Content' => 'follow up', 'CheckOfRecordID' => array_values(self::LESSONS)[0][1],
        ]);
        $state = $this->dumpState();
        self::assertSame(['linked_assessment'], app(Correction::class)->plan($this->parameters())['errors']);
        self::assertFalse(app(PopOperationService::class)->run($id, 'execute', $token, self::SHA)['ok']);
        self::assertSame($state, $this->dumpState());
    }

    public function test_either_kind_of_plan_completion_blocks_a_previously_approved_move(): void
    {
        [$id, $token] = $this->approved();
        DB::table('student_plan_units')->insert([
            'id' => 90909, 'plan_id' => 1, 'title' => 'unit', 'planned_start' => '2026-01-01', 'planned_end' => '2026-02-28',
            'completed_session_id' => self::EMPTY_SLOT,
        ]);
        self::assertSame(['plan_completion'], app(Correction::class)->plan($this->parameters())['errors']);
        DB::table('student_plan_units')->where('id', 90909)->update([
            'completed_session_id' => null, 'completed_record_id' => array_values(self::LESSONS)[0][1],
        ]);
        $state = $this->dumpState();
        self::assertSame(['plan_completion'], app(Correction::class)->plan($this->parameters())['errors']);
        self::assertFalse(app(PopOperationService::class)->run($id, 'execute', $token, self::SHA)['ok']);
        self::assertSame($state, $this->dumpState());
    }

    public function test_deployed_pin_rejects_synthetic_inputs_and_the_test_pin_rejects_tampering(): void
    {
        $parameters = $this->parameters();
        self::assertFalse((new Correction())->plan($parameters)['ok']);
        $parameters['manifest']['slots'][self::OVERLAP][0] = '2026-02-06';
        self::assertFalse(app(Correction::class)->plan($parameters)['ok']);
        $parameters = $this->parameters();
        $parameters['manifest']['student']++;
        self::assertFalse(app(Correction::class)->plan($parameters)['ok']);
        $parameters = $this->parameters();
        $parameters['manifest']['nonce'] = 'changed';
        self::assertFalse(app(Correction::class)->plan($parameters)['ok']);
    }

    public function test_scope_is_not_a_user_controlled_subject_transfer(): void
    {
        $strategy = app(Correction::class);
        self::assertFalse($strategy->plan(['campus_id' => 4] + $this->parameters())['ok']);
        self::assertFalse($strategy->plan(['decision_reference' => 'other'] + $this->parameters())['ok']);
        self::assertFalse($strategy->plan($this->parameters() + ['session_id' => 99999])['ok']);
        $this->expectException(DomainException::class);
        $strategy->execute($strategy->plan($this->parameters()), ['operation_id' => 'missing']);
    }

    public function test_an_unreviewed_slot_is_blocked_even_when_all_mirrors_agree(): void
    {
        $lesson = array_key_first(self::LESSONS);
        [$attendance, $record, , , $anchor, $child] = self::LESSONS[$lesson];
        $newDate = '2026-02-04';
        DB::table('ClassSession')->where('id', $lesson)->update(['SessionDate' => $newDate]);
        DB::table('LearningRecord')->where('id', $record)->update(['SessionDate' => $newDate]);
        DB::table('StudentSingIn')->where('id', $attendance)->update([
            'SignInDT' => $newDate.' 16:00:00', 'SignOutDT' => $newDate.' 18:00:00',
        ]);
        DB::table('schedules')->whereIn('id', [$anchor, $child])->update(['schedule_date' => $newDate]);
        self::assertSame(['session_mismatch'], app(Correction::class)->plan($this->parameters())['errors']);
    }

    /** @return iterable<string,array{string,int,array<string,mixed>}> */
    public static function unsafeRows(): iterable
    {
        [$attendance, $assessment, $charge, $debit, $anchor] = array_values(self::LESSONS)[0];
        [$otherAttendance, $otherAssessment, , , , $substitute] = self::LESSONS[self::OVERLAP];
        yield 'campus' => ['Student', self::STUDENT, ['CampusID' => 4]];
        yield 'other package member' => ['StudentClass', self::TO, ['StudentID' => 357]];
        yield 'settled' => ['StudentClass', self::FROM, ['settlement_locked_at' => '2026-02-20 10:00:00']];
        yield 'cross-campus teacher' => ['StudentClass', self::FROM, ['teaching_campus_id' => 4]];
        yield 'different subject' => ['StudentClass', self::TO, ['SubjectID' => self::SOURCE_SUBJECT]];
        yield 'different package' => ['StudentClass', self::FROM, ['PackageID' => null]];
        yield 'stopped package' => ['course_packages', self::PACKAGE, ['stop' => 1]];
        yield 'package at other campus' => ['course_packages', self::PACKAGE, ['campus_id' => 4]];
        yield 'mismatched balance' => ['course_packages', self::PACKAGE, ['remaining_sessions' => 8]];
        yield 'already restored' => ['ClassSession', self::OVERLAP, ['Status' => 'attended']];
        yield 'voiding user' => ['LearningRecord', $otherAssessment, ['VoidedByUserID' => 19]];
        yield 'different void' => ['LearningRecord', $otherAssessment, ['VoidReason' => 'unrelated']];
        yield 'unvoided' => ['StudentSingIn', $otherAttendance, ['VoidedAt' => null]];
        yield 'reversal moved' => ['session_deduction_ledger', 96005, ['student_class_id' => self::TO]];
        yield 'reversal operator' => ['package_session_ledger', 97005, ['recorded_by' => null]];
        yield 'reversal reason' => ['session_deduction_ledger', 96005, ['source' => 'retro_leave']];
        yield 'reversal timestamp' => ['session_deduction_ledger', 96005, ['created_at' => '2026-02-13 20:00:00']];
        yield 'partial reversal' => ['session_deduction_ledger', 96005, ['minutes' => 30]];
        yield 'unrelated reversal' => ['session_deduction_ledger', 96005, ['class_session_id' => array_key_first(self::LESSONS)]];
        yield 'a fresh teacher edit' => ['ClassSession', self::TAIL, ['updated_at' => '2026-02-15 19:00:00']];
        yield 'changed previous day' => ['ClassSession', self::PREVIOUS, ['StartTime' => '14:00:00']];
        yield 'another audit author' => ['schedule_audit_logs', 99002, ['operator_id' => 8]];
        yield 'tail note' => ['ClassSession', self::TAIL, ['Note' => 'unrelated']];
        yield 'tail attended' => ['ClassSession', self::TAIL, ['Status' => 'attended']];
        yield 'no earlier slot' => ['ClassSession', self::PREVIOUS, ['Status' => 'cancelled']];
        yield 'different end' => ['StudentClass', self::FROM, ['EndDate' => '2033-04-17']];
        yield 'different cancellation provenance' => ['schedule_audit_logs', 99001, ['old_data' => '{"Status":"scheduled"}']];
        yield 'different campus receipt' => ['schedule_audit_logs', 99002, ['branch_id' => 4]];
        yield 'different creation receipt' => ['schedule_audit_logs', 99002, ['new_data' => '{}']];
        yield 'session subject override' => ['ClassSession', array_key_first(self::LESSONS), ['SubjectID' => self::TARGET_SUBJECT]];
        yield 'nonempty slot' => ['ClassSession', self::EMPTY_SLOT, ['Note' => 'reserved for a different lesson']];
        yield 'changed roster' => ['ClassSession', self::EMPTY_SLOT, ['Status' => 'attended']];
        yield 'different time' => ['ClassSession', self::EMPTY_SLOT, ['StartTime' => '15:00:00']];
        yield 'voided attendance' => ['StudentSingIn', $otherAttendance, ['VoidedAt' => '2026-02-08 12:00:00']];
        yield 'different teacher' => ['StudentSingIn', $attendance, ['TeacherID' => self::SOURCE_TEACHER]];
        yield 'other branch attendance' => ['StudentSingIn', $attendance, ['CampusID' => 4]];
        yield 'wrong student attendance' => ['StudentSingIn', $attendance, ['StudentID' => 351]];
        yield 'attendance time' => ['StudentSingIn', $otherAttendance, ['SignOutDT' => '2026-02-07 17:00:00']];
        yield 'unrecognized assessment subject' => ['LearningRecord', $assessment, ['Subject' => '其他科目']];
        yield 'different assessment author' => ['LearningRecord', $assessment, ['TeacherID' => self::SOURCE_TEACHER]];
        yield 'assessment time' => ['LearningRecord', $assessment, ['StartTime' => '15:00:00']];
        yield 'approved' => ['LearningRecord', $assessment, ['Status' => 'approved']];
        yield 'wrong owner' => ['LearningRecord', $otherAssessment, ['StudentID' => 357]];
        yield 'record detached' => ['LearningRecord', $assessment, ['ClassSessionID' => 99999]];
        yield 'reversed' => ['session_deduction_ledger', $charge, ['event_type' => 'reverse']];
        yield 'debit elsewhere' => ['package_session_ledger', $debit, ['student_class_id' => self::TO]];
        yield 'course debit elsewhere' => ['session_deduction_ledger', $charge, ['student_class_id' => self::TO]];
        yield 'different debit amount' => ['package_session_ledger', $debit, ['delta' => 1]];
        yield 'unrelated date' => ['schedules', $substitute, ['schedule_date' => '2026-02-14']];
        yield 'rewired pair' => ['schedules', $substitute, ['original_schedule_id' => $anchor]];
        yield 'different substitute' => ['schedules', $substitute, ['teacher_id' => 80]];
        yield 'different branch' => ['schedules', $anchor, ['branch_id' => 4]];
    }

    /** @param array<string,mixed> $change */
    #[DataProvider('unsafeRows')]
    public function test_refuses_changed_ownership_or_activity(string $table, int $id, array $change): void
    {
        DB::table($table)->where('id', $id)->update($change);
        $before = $this->dumpState();
        self::assertFalse(app(Correction::class)->plan($this->parameters())['ok']);
        self::assertSame($before, $this->dumpState());
    }

    public function test_does_not_cancel_a_prebooked_slot_with_downstream_history(): void
    {
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => self::TO, 'class_session_id' => self::EMPTY_SLOT, 'event_type' => 'deduct', 'source' => 'attendance',
        ]);
        self::assertFalse(app(Correction::class)->plan($this->parameters())['ok']);
    }

    public function test_a_notice_must_match_the_campus_and_session(): void
    {
        $notice = DB::table('Notifications')->where('SourceKey', 'substitute:'.array_key_first(self::LESSONS));
        $notice->update(['CampusID' => 4]);
        self::assertFalse(app(Correction::class)->plan($this->parameters())['ok']);
        $notice->update(['CampusID' => self::CAMPUS, 'SourceID' => 99999]);
        self::assertFalse(app(Correction::class)->plan($this->parameters())['ok']);
    }

    public function test_another_slot_or_another_child_blocks_the_case(): void
    {
        $this->seedSession(98888, self::TO, '2026-02-13', 'scheduled');
        self::assertFalse(app(Correction::class)->plan($this->parameters())['ok']);
        DB::table('ClassSession')->where('id', 98888)->update(['Status' => 'cancelled']);
        $child = (array) DB::table('schedules')->where('id', self::LESSONS[self::OVERLAP][5])->first();
        DB::table('schedules')->insert(['id' => 99888, 'schedule_date' => '2026-02-14'] + $child);
        self::assertFalse(app(Correction::class)->plan($this->parameters())['ok']);
    }
}
