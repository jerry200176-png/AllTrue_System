<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\HeldClassSessionOverlap;
use App\Services\PackageDeductionService;
use App\Services\Scheduling\ClassSessionHqCorrection;
use App\Services\SessionDeductionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #6665 item 3. A 確認不收 contract holds two taught lessons; the student's new plan holds a back-filled copy of the first.
 * B keeps the plan's copy, A moves the second lesson into the plan. All data is synthetic.
 */
final class ClassSessionHqCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private const FIRST = '2026-12-19';
    private const SECOND = '2026-12-23';
    private const KEEP = '/api/v1/admin/lessons/keep-one';

    private Campus $campus;
    private Student $student;
    private User $hq;
    private User $oldTeacher;
    private User $planTeacher;
    private StudentClass $waived;
    private StudentClass $member;
    private CoursePackage $plan;
    private ClassSession $duplicate;
    private ClassSession $second;
    private ClassSession $kept;
    private int $bugId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Taipei'));
        $campus = Campus::factory()->create();
        self::assertInstanceOf(Campus::class, $campus);
        $this->campus = $campus;
        $this->student = Student::create(['name' => '合成學生', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $this->hq = $this->user('S');
        $this->oldTeacher = $this->user('T');
        $this->planTeacher = $this->user('T');
        $this->bugId = (int) \App\Models\BugReport::create(['title' => '合成回報', 'description' => '合成', 'CampusID' => $this->campus->id, 'reporter_user_id' => $this->hq->id])->getKey();

        $this->waived = $this->course($this->oldTeacher, ['SessionCount' => 2, 'Charge' => 1000]);
        $this->duplicate = $this->lesson($this->waived, self::FIRST, '13:00:00');
        $this->second = $this->lesson($this->waived, self::SECOND, '19:00:00');
        foreach ([[$this->duplicate, $this->oldTeacher], [$this->second, $this->planTeacher]] as [$lesson, $teacher]) {
            $this->signIn($lesson, $teacher);
            $this->record($lesson, $teacher);
            SessionDeductionService::deductForSession((int) $this->waived->ID, (int) $lesson->id);
        }
        SessionDeductionService::recomputeCounters((int) $this->waived->ID);
        DB::table('StudentClass')->where('ID', $this->waived->ID)->update(['Stop' => 1, 'closed_reason' => 'waived', 'settlement_snapshot' => '{"kind":"waived","outstanding_amount":1000}']);
        DB::table('Invoice')->insert(['StudentID' => $this->student->id, 'StudentClassID' => $this->waived->ID, 'IssueDate' => self::FIRST, 'DueDate' => self::SECOND, 'TotalAmount' => 1000, 'Status' => 'void']);

        [$this->plan, $this->member] = $this->plan();
        $this->kept = $this->lesson($this->member, self::FIRST, '13:00:00');
        $this->record($this->kept, $this->planTeacher);
        PackageDeductionService::deductUnderSlotRule((int) $this->plan->id, (int) $this->member->ID, (int) $this->kept->id);
        PackageDeductionService::recomputeCounters((int) $this->plan->id);
        SessionDeductionService::recomputeCounters((int) $this->member->ID);
        ClassSession::resetSettlementLockCache();
        $this->actAs($this->hq);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_b_then_a_gives_what_the_director_stated_and_both_undo_routes_restore_the_original(): void
    {
        $this->assertSame([1, 2], [$this->planUsed(), (int) $this->waived->fresh()->UsedSessions]);
        $this->assertSame([[self::FIRST, self::SECOND], []], [$this->paidDays($this->oldTeacher, $this->planTeacher), $this->paidDays()]);
        $original = $this->database();
        $money = $this->money();

        $this->assertSame('slot_already_held', $this->refusal($this->move($this->duplicate)), 'B comes first');
        $preview = $this->keepOne()->assertOk()->assertJson(['dry_run' => true, 'eligible' => true]);
        $this->assertSame(['move_to_kept_lesson', 'keep_as_evidence'], array_column($preview->json('evidence'), 'action'));
        $this->assertSame($original, $this->database(), 'a preview writes nothing');
        $b = $this->keepOne(['dry_run' => false, 'preview_token' => $preview->json('preview_token')])->assertOk();
        $afterB = $this->database();

        $this->assertSame(['cancelled', 'attended', 1, 1], [$this->duplicate->fresh()->Status, $this->kept->fresh()->Status, $this->planUsed(), (int) $this->waived->fresh()->UsedSessions]);
        $this->assertSame(1, $this->heldIn(self::FIRST));
        $this->assertSame(0, app(HeldClassSessionOverlap::class)->pairs()->count());
        $this->assertSame([[], [self::FIRST, self::SECOND]], [$this->paidDays($this->oldTeacher), $this->paidDays($this->planTeacher)], 'pay follows the kept lesson');
        $this->assertSame([2, 3], [DB::table('StudentSingIn')->count(), DB::table('LearningRecord')->count()], 'no sign-in or learning record is deleted');
        $record = DB::table('LearningRecord')->where('ClassSessionID', $this->duplicate->id)->first();
        $this->assertNotNull($record->VoidedAt);
        $this->assertSame(['held_pair_keep_one', 'director_statement', '主任陳述', $this->bugId], $this->basisOf($this->duplicate));

        $preview = $this->move()->assertOk()->assertJson(['dry_run' => true, 'eligible' => true]);
        $this->assertSame([1, 2], [$preview->json('before.plan.used'), $preview->json('after.plan.used')]);
        $this->assertSame($afterB, $this->database());
        $a = $this->move(null, ['dry_run' => false, 'preview_token' => $preview->json('preview_token')])->assertOk();

        $this->assertSame([2, 0, (int) $this->member->ID], [$this->planUsed(), (int) $this->waived->fresh()->UsedSessions, (int) $this->second->fresh()->StudentClassID], 'plan used +1');
        $this->assertSame([1, 1], [$this->heldIn(self::FIRST), $this->heldIn(self::SECOND)]);
        $this->assertSame([[], [self::FIRST, self::SECOND]], [$this->paidDays($this->oldTeacher), $this->paidDays($this->planTeacher)]);
        $this->assertSame(['waived_contract_move', 'director_statement', '主任陳述', $this->bugId], $this->basisOf($this->second));
        $this->assertSame($money, $this->money(), 'no bill, waived amount or price changes');

        $undoA = ['reassignment_id' => $a->json('reassignment_id')] + $this->basis();
        $url = "/api/v1/admin/lessons/{$this->second->id}/move-from-waived/undo";
        $token = $this->postJson($url, $undoA)->assertOk()->assertJson(['dry_run' => true, 'eligible' => true])->json('preview_token');
        $this->postJson($url, $undoA + ['dry_run' => false])->assertStatus(409)->assertJsonPath('code', 'stale_preview');
        $this->postJson($url, $undoA + ['dry_run' => false, 'preview_token' => $token])->assertOk();
        $this->assertSame($afterB, $this->database());
        $this->assertSame('already_undone_or_moved', $this->refusal($this->postJson($url, $undoA)));

        $this->undoB($b)->assertOk();
        $this->assertSame($original, $this->database());
        $this->assertSame([$money, 1, 2], [$this->money(), $this->planUsed(), (int) $this->waived->fresh()->UsedSessions]);
        $this->assertSame([[self::FIRST, self::SECOND], 1], [$this->paidDays($this->oldTeacher, $this->planTeacher), app(HeldClassSessionOverlap::class)->pairs()->count()]);
    }

    /** The stored counts may differ from a recount; an undo returns the stored ones. */
    public function test_undo_returns_stored_counts_that_a_recount_would_change(): void
    {
        DB::table('StudentClass')->where('ID', $this->waived->ID)->update(['UsedSessions' => 1, 'RemainingSessions' => 1]);
        DB::table('StudentClass')->where('ID', $this->member->ID)->update(['UsedSessions' => 5, 'RemainingSessions' => 3]);
        $original = $this->database();
        $b = $this->confirmKeepOne();
        $a = $this->confirmMove();
        $this->undoA($a)->assertOk();
        $this->undoB($b)->assertOk();
        $this->assertSame($original, $this->database());
    }

    public function test_only_head_office_and_the_actor_is_checked_again_inside_the_lock(): void
    {
        $this->assertThrows(static fn () => ClassSessionHqCorrection::assertHeadOffice(0), \Illuminate\Http\Exceptions\HttpResponseException::class);
        DB::table('User')->where('id', $this->oldTeacher->id)->update(['type' => 'A']);
        $this->actAs($this->oldTeacher->fresh());
        $this->keepOne()->assertForbidden();
        $this->move()->assertForbidden();
        $this->postJson("/api/v1/admin/lessons/{$this->second->id}/move-from-waived/undo", ['reassignment_id' => 1] + $this->basis())->assertForbidden();
        $this->assertThrows(fn () => ClassSessionHqCorrection::assertHeadOffice((int) $this->oldTeacher->id), \Illuminate\Http\Exceptions\HttpResponseException::class);
    }

    public function test_a_basis_with_its_note_is_required_and_a_statement_names_its_report(): void
    {
        foreach (['basis' => 'contract_closed_before_lesson', 'basis_note' => ' ', 'bug_report_id' => null] as $field => $bad) {
            $this->keepOne([$field => $bad])->assertStatus(422)->assertJsonValidationErrors($field);
            $this->move(null, [$field => $bad])->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->keepOne(['basis' => 'founder_ruling', 'bug_report_id' => null])->assertOk()->assertJson(['eligible' => true]);
        $this->keepOne(['dry_run' => null])->assertStatus(422);
    }

    public function test_a_change_after_the_preview_makes_both_tokens_stale(): void
    {
        $keep = $this->keepOne()->json('preview_token');
        $move = $this->move()->json('preview_token');
        $changes = [
            fn () => DB::table('LearningRecord')->where('ClassSessionID', $this->second->id)->update(['Content' => '改過']),
            fn () => DB::table('StudentSingIn')->where('ClassSessionID', $this->second->id)->update(['Memo' => 'x']),
            fn () => DB::table('course_packages')->where('id', $this->plan->id)->update(['total_sessions' => 9]),
        ];
        foreach ($changes as $change) {
            DB::beginTransaction();
            $change();
            $this->move(null, ['dry_run' => false, 'preview_token' => $move])->assertStatus(409)->assertJsonPath('code', 'stale_preview');
            DB::rollBack();
        }
        DB::table('LearningRecord')->where('ClassSessionID', $this->kept->id)->update(['Content' => '改過']);
        $before = $this->database();
        $this->keepOne(['dry_run' => false, 'preview_token' => $keep])->assertStatus(409)->assertJsonPath('code', 'stale_preview');
        $this->keepOne(['dry_run' => false])->assertStatus(409);
        // The token of one decision does not confirm the opposite one.
        $this->keepOne(['keep_class_session_id' => $this->duplicate->id, 'drop_class_session_id' => $this->kept->id, 'dry_run' => false,
            'preview_token' => $this->keepOne()->json('preview_token')])->assertStatus(409);
        $this->assertSame($before, $this->database());
    }

    public function test_a_settled_or_locked_month_is_refused_also_for_the_undo(): void
    {
        $b = $this->confirmKeepOne();
        $a = $this->confirmMove();
        $locks = [
            fn () => DB::table('payroll_month_status')->insert(['branch_id' => $this->campus->id, 'month' => '2026-12', 'status' => 'locked']),
            fn () => DB::table('accounting_periods')->insert(['branch_id' => $this->campus->id, 'period_year' => 2026, 'period_month' => 12, 'closed_at' => now(), 'closed_by' => 1]),
            fn () => DB::table('fulltime_payroll_runs')->insert(['branch_id' => $this->campus->id, 'month' => '2026-12', 'status' => 'locked', 'locked_by' => 1, 'locked_at' => now(), 'policy_version' => 'x']),
        ];
        foreach ($locks as $lock) {
            DB::beginTransaction();
            $lock();
            $this->assertSame('month_locked', $this->refusal($this->undoA($a, false)));
            $this->assertSame('month_locked', $this->refusal($this->undoB($b, false)));
            DB::rollBack();
        }
        $this->undoA($a)->assertOk();
        $this->undoB($b)->assertOk();
        $locks[0]();
        $before = $this->database();
        $this->assertSame('month_locked', $this->refusal($this->keepOne()));
        $this->assertSame('month_locked', $this->refusal($this->move()));
        $this->keepOne(['dry_run' => false])->assertStatus(422);
        $this->move(null, ['dry_run' => false])->assertStatus(422);
        $this->assertSame($before, $this->database());
    }

    public function test_the_move_refuses_other_sources_and_targets(): void
    {
        $refusal = fn (array $body = []): string => $this->refusal($this->move(null, $body));
        $target = fn (array $overrides): array => ['new_student_class_id' => $this->course($this->planTeacher, $overrides)->ID];

        $this->assertSame('target_not_same_subject', $refusal($target(['SubjectID' => 2])));
        $this->assertSame('target_not_same_subject', $refusal(['new_student_class_id' => 999999]));
        $other = Student::create(['name' => '合成學生二', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $this->assertSame('target_not_same_subject', $refusal($target(['StudentID' => $other->id])));
        $this->assertSame('target_settled', $refusal($target(['Stop' => 1, 'closed_reason' => 'usage_settled'])));
        $this->assertSame('target_settled', $refusal($target(['Stop' => 1, 'closed_reason' => 'refunded'])));
        $this->assertSame('assessment_teacher_locked', $refusal(['new_student_class_id' => $this->course($this->oldTeacher)->ID]));
        DB::table('course_packages')->where('id', $this->plan->id)->update(['campus_id' => $this->campus->id + 1]);
        $this->assertSame('plan_not_owned', $refusal());
        foreach (['refunded', 'usage_settled', 'completed'] as $reason) {
            DB::table('StudentClass')->where('ID', $this->waived->ID)->update(['closed_reason' => $reason]);
            $this->assertSame('source_not_waived', $refusal());
        }
        // The everyday route still refuses a waived contract.
        DB::table('StudentClass')->where('ID', $this->waived->ID)->update(['closed_reason' => 'waived']);
        $this->postJson("/api/v1/class-sessions/{$this->second->id}/reassign-contract", ['new_student_class_id' => $this->member->ID, 'reason' => 'x'])->assertStatus(422);
    }

    /** An overlap that does not start at the same time, on a third contract, is a held slot too. */
    public function test_the_move_refuses_a_slot_with_any_other_held_lesson(): void
    {
        $this->lesson($this->course($this->planTeacher, ['SubjectID' => 2]), self::SECOND, '20:00:00', '22:00:00');
        $this->assertSame('slot_already_held', $this->refusal($this->move()));
    }

    public function test_keep_one_refuses_what_would_lose_a_record_or_pay_the_wrong_lesson(): void
    {
        $refusal = fn (array $body = []): string => $this->refusal($this->keepOne($body));
        $try = function (\Closure $change) use ($refusal): string {
            DB::beginTransaction();
            $change();
            $code = $refusal();
            DB::rollBack();

            return $code;
        };
        $this->assertSame('not_same_slot_pair', $refusal(['drop_class_session_id' => $this->second->id]));
        $this->assertSame('kept_lesson_has_no_learning_record', $try(fn () => DB::table('LearningRecord')->where('ClassSessionID', $this->kept->id)->update(['VoidedAt' => now()])));
        $this->assertSame('sign_in_status_differs', $try(fn () => DB::table('StudentSingIn')->where('ClassSessionID', $this->duplicate->id)->update(['Status' => 'late'])));
        $this->assertSame('kept_lesson_sign_in_voided', $try(fn () => DB::table('StudentSingIn')->where('id', $this->signIn($this->kept, $this->planTeacher))->update(['VoidedAt' => now()])));
        $this->assertSame('kept_contract_settlement_locked', $try(fn () => DB::table('StudentClass')->where('ID', $this->member->ID)->update(['closed_reason' => 'usage_settled'])));
        $this->assertSame('dropped_contract_settlement_locked', $try(fn () => DB::table('StudentClass')->where('ID', $this->waived->ID)->update(['closed_reason' => 'refunded'])));
        $this->assertSame('linked_to_other_student', $try(fn () => DB::table('StudentSingIn')->where('ClassSessionID', $this->duplicate->id)->update(['StudentID' => 999999])));
        $this->keepOne()->assertJson(['eligible' => true]);
    }

    /** Both lessons were signed in: the kept lesson's own sign-in pays, the other one stays as evidence, and comes back. */
    public function test_a_kept_lesson_with_its_own_sign_in_keeps_it(): void
    {
        $own = $this->signIn($this->kept, $this->planTeacher);
        $original = $this->database();
        $b = $this->confirmKeepOne();
        $dropped = DB::table('StudentSingIn')->where('ClassSessionID', $this->duplicate->id)->first();
        $this->assertNotNull($dropped->VoidedAt);
        $this->assertSame($own, (int) DB::table('StudentSingIn')->where('ClassSessionID', $this->kept->id)->value('id'));
        $this->assertSame([[], [self::FIRST, self::SECOND]], [$this->paidDays($this->oldTeacher), $this->paidDays($this->planTeacher)]);
        $this->undoB($b)->assertOk();
        $this->assertSame($original, $this->database());
    }

    /** The other way round: the waived contract's lesson was the real one, so the plan gets its lesson back. */
    /** @return array{keep_class_session_id: int, drop_class_session_id: int} */
    private function groupPair(): array
    {
        DB::table('StudentClass')->where('ID', $this->waived->ID)->update([
            'closed_reason' => 'settled', 'Paid' => 1, 'ClassType' => 'one_on_two', 'settlement_snapshot' => null,
        ]);
        DB::table('StudentClass')->where('ID', $this->member->ID)->update(['ClassType' => 'one_on_two', 'Paid' => 1]);
        DB::table('course_packages')->where('id', $this->plan->id)->update(['class_type' => 'one_on_two']);
        DB::table('LearningRecord')->where('ClassSessionID', $this->kept->id)->update(['Status' => 'pending', 'Content' => '']);
        ClassSession::resetSettlementLockCache();

        return ['keep_class_session_id' => (int) $this->duplicate->id, 'drop_class_session_id' => (int) $this->kept->id];
    }

    public function test_group_preview_reads_only_the_target_plan_without_sorting_the_locked_ledger(): void
    {
        $body = $this->groupPair();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->keepOne($body)->assertOk()->assertJsonPath('eligible', true);
            $reads = array_filter(array_column(DB::getQueryLog(), 'query'), static fn ($sql) =>
                preg_match('/^select .*from .package_session_ledger. where .package_id. = \?.*lock in share mode/i', $sql));
            $this->assertNotEmpty($reads);
            foreach ($reads as $sql) {
                $this->assertStringNotContainsStringIgnoringCase('order by', $sql);
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public static function matchingGroupSubjects(): iterable
    {
        yield 'both inherit' => [null, null];
        yield 'both override' => [2, 2];
        yield 'keep inherits' => [null, 1];
        yield 'drop inherits' => [1, null];
    }

    #[DataProvider('matchingGroupSubjects')]
    public function test_only_group_debit_can_be_reversed_against_the_signed_standalone_duplicate_and_restored(?int $keepSubject, ?int $dropSubject): void
    {
        $body = $this->groupPair();
        DB::table('ClassSession')->where('id', $this->duplicate->id)->update(['SubjectID' => $keepSubject]);
        DB::table('ClassSession')->where('id', $this->kept->id)->update(['SubjectID' => $dropSubject]);
        DB::table('StudentSingIn')->where('ClassSessionID', $this->duplicate->id)->update(['SubjectID' => $keepSubject ?? 1]);
        $original = $this->database();
        $money = $this->money();
        $preview = $this->keepOne($body)->assertOk()->assertJsonPath('eligible', true)
            ->assertJsonPath('deductions_to_reverse.0.group_plan.used_before', 1)
            ->assertJsonPath('deductions_to_reverse.0.group_plan.used_after', 0)
            ->assertJsonPath('deductions_to_reverse.0.group_plan.remaining_after', 8);
        $this->assertSame($original, $this->database());
        $apply = $body + ['dry_run' => false, 'preview_token' => $preview->json('preview_token')];
        $done = $this->keepOne($apply)->assertOk()->assertJsonPath('cancelled_count', 1);
        $this->assertSame(0, $this->planUsed());
        $this->assertSame('cancelled', $this->kept->fresh()->Status);
        $this->assertSame('attended', $this->duplicate->fresh()->Status);
        $this->assertSame($money, $this->money());
        $state = $this->database();
        $this->assertFalse($this->keepOne($apply)->isSuccessful());
        $this->assertSame($state, $this->database());
        $this->undoB($done)->assertOk();
        $this->assertSame($original, $this->database());
        $this->assertSame(1, $this->planUsed());
        $this->assertSame($money, $this->money());
        $this->assertSame(3, DB::table('package_session_ledger')->where('package_id', $this->plan->id)->count());
    }

    public static function differingGroupSubjects(): iterable
    {
        yield 'both override' => [1, 2];
        yield 'keep inherits' => [null, 2];
        yield 'drop inherits' => [2, null];
    }

    #[DataProvider('differingGroupSubjects')]
    public function test_group_pair_rechecks_lesson_subject_overrides_before_confirming(?int $keepSubject, ?int $dropSubject): void
    {
        $pair = $this->groupPair();
        $token = $this->keepOne($pair)->assertOk()->assertJsonPath('eligible', true)->json('preview_token');
        DB::table('ClassSession')->where('id', $this->duplicate->id)->update(['SubjectID' => $keepSubject]);
        DB::table('ClassSession')->where('id', $this->kept->id)->update(['SubjectID' => $dropSubject]);
        DB::table('StudentSingIn')->where('ClassSessionID', $this->duplicate->id)->update(['SubjectID' => $keepSubject ?? 1]);
        $before = $this->database();

        $preview = $this->keepOne($pair)->assertOk()->assertJsonPath('eligible', false);
        $this->assertSame('unsupported_group_package_debit', $this->refusal($preview));
        $this->keepOne($pair + ['dry_run' => false, 'preview_token' => $token])->assertStatus(422)
            ->assertJsonPath('eligible', false)->assertJsonPath('refusals.0.code', 'unsupported_group_package_debit');
        $this->assertSame($before, $this->database());
        $this->assertSame(1, DB::table('package_session_ledger')->where('package_id', $this->plan->id)->count());
    }

    public function test_group_debit_must_not_move_to_another_member_during_keep_or_undo(): void
    {
        $body = $this->groupPair();
        $other = $this->course($this->planTeacher, ['ClassType' => 'one_on_two', 'PackageID' => $this->plan->id, 'SubjectID' => 2]);
        $preview = $this->keepOne($body)->assertOk()->assertJsonPath('eligible', true);
        $apply = $body + ['dry_run' => false, 'preview_token' => $preview->json('preview_token')];
        DB::beginTransaction();
        $this->lesson($other, self::FIRST, '13:00:00');
        $state = $this->database();
        $this->assertSame('unsupported_group_package_debit', $this->refusal($this->keepOne($body)));
        $this->keepOne($apply)->assertStatus(422);
        $this->assertSame($state, $this->database());
        DB::rollBack();

        $done = $this->keepOne($apply)->assertOk();
        $this->lesson($other, self::FIRST, '13:00:00');
        $state = $this->database();
        $this->assertSame('group_debit_changed', $this->refusal($this->undoB($done, false)));
        $this->assertSame($state, $this->database());
    }

    public function test_group_undo_preserves_a_later_debit_and_allows_undo_in_reverse_order(): void
    {
        $body = $this->groupPair();
        $b = $this->lesson($this->member, self::SECOND, '19:00:00');
        PackageDeductionService::deductUnderSlotRule((int) $this->plan->id, (int) $this->member->ID, (int) $b->id);
        PackageDeductionService::recomputeCounters((int) $this->plan->id);
        SessionDeductionService::recomputeCounters((int) $this->member->ID);
        $original = $this->database();
        $other = ['keep_class_session_id' => $this->second->id, 'drop_class_session_id' => $b->id];
        $apply = fn (array $pair) => $this->keepOne($pair + ['dry_run' => false,
            'preview_token' => $this->keepOne($pair)->assertJsonPath('eligible', true)->json('preview_token')])->assertOk();
        $first = $apply($body);
        $this->assertSame(1, $this->planUsed());
        $second = $apply($other);
        $this->assertSame(0, $this->planUsed());
        $this->assertSame('group_debit_changed', $this->refusal($this->undoB($first, false)));
        $this->undoB($second)->assertOk();
        $this->assertSame(1, $this->planUsed());
        $this->undoB($first)->assertOk();
        $this->assertSame($original, $this->database());
    }

    public function test_group_confirmation_is_bound_to_the_evidence_and_undo_rechecks_the_origin(): void
    {
        $pair = $this->groupPair();
        $preview = $this->keepOne($pair)->assertOk()->assertJsonPath('eligible', true);
        $apply = $pair + ['dry_run' => false, 'preview_token' => $preview->json('preview_token')];
        $before = $this->database();
        $this->keepOne($apply + ['basis_note' => '另一份確認'])->assertStatus(409);
        $this->assertSame($before, $this->database());
        $done = $this->keepOne($apply)->assertOk();
        DB::table('StudentClass')->where('ID', $this->member->ID)->update(['SubjectID' => 2]);
        $after = $this->database();
        $this->assertSame('group_debit_changed', $this->refusal($this->undoB($done, false)));
        $this->assertSame($after, $this->database());
    }

    public function test_ambiguous_group_debits_stay_with_manual_review(): void
    {
        $body = $this->groupPair();
        $messages = [];
        foreach ([
            'different subject' => ['subject_differs', fn () => DB::table('StudentClass')->where('ID', $this->member->ID)->update(['SubjectID' => 2])],
            'different report campus' => ['needs_director_statement', fn () => DB::table('bug_reports')->where('id', $this->bugId)->update(['CampusID' => Campus::factory()->create()->getKey()])],
            'stale course counters' => ['course_count_differs', fn () => DB::table('StudentClass')->where('ID', $this->member->ID)->update(['UsedSessions' => 5, 'RemainingSessions' => 3])],
            'unrelated lesson' => ['another_lesson_in_slot', fn () => $this->lesson($this->course($this->oldTeacher), self::FIRST, '13:00:00')],
            'partially charged' => ['kept_debit_not_single', fn () => DB::table('session_deduction_ledger')->where('class_session_id', $this->duplicate->id)->update(['minutes' => 30])],
            'duration' => ['time_or_status_differs', fn () => DB::table('ClassSession')->where('id', $this->kept->id)->update(['EndTime' => '15:30:00'])],
            'signed' => ['sign_in_not_single', fn () => $this->signIn($this->kept, $this->planTeacher)],
            'written' => ['dropped_assessment_written', fn () => DB::table('LearningRecord')->where('ClassSessionID', $this->kept->id)->update(['Content' => '學生這堂已經完成'])],
            'signature missing' => ['sign_in_not_single', fn () => DB::table('StudentSingIn')->where('ClassSessionID', $this->duplicate->id)->update(['VoidedAt' => now()])],
            'stopped' => ['plan_not_eligible', fn () => DB::table('course_packages')->where('id', $this->plan->id)->update(['stop' => 1])],
            'different campus' => ['', fn () => DB::table('course_packages')->where('id', $this->plan->id)->update(['campus_id' => Campus::factory()->create()->getKey()])],
            'counters' => ['plan_count_differs', fn () => DB::table('course_packages')->where('id', $this->plan->id)->update(['used_sessions' => 4])],
            'course debit' => ['kept_debit_not_single', fn () => SessionDeductionService::deductForSession((int) $this->member->ID, (int) $this->kept->id)],
        ] as $name => [$reason, $change]) {
            DB::beginTransaction();
            $change();
            $original = $this->database();
            $refused = $this->keepOne($body)->assertOk()->assertJsonPath('eligible', false)->json('refusals.0');
            $this->assertSame($reason, $refused['reason'] ?? '', $name);
            $messages[] = $refused['message'];
            $this->assertSame($original, $this->database(), $name);
            DB::rollBack();
        }
        $this->assertCount(11, array_unique($messages), 'each cause has its own words, not one sentence for all');
    }

    public function test_keeping_the_waived_contracts_lesson_returns_the_plans_debit_and_undoes(): void
    {
        $original = $this->database();
        $body = ['keep_class_session_id' => $this->duplicate->id, 'drop_class_session_id' => $this->kept->id];
        $token = $this->keepOne($body)->assertJson(['eligible' => true])->json('preview_token');
        $b = $this->keepOne($body + ['dry_run' => false, 'preview_token' => $token])->assertOk();
        $this->assertSame([0, 2, 1], [$this->planUsed(), (int) $this->waived->fresh()->UsedSessions, $this->heldIn(self::FIRST)]);
        $this->undoB($b)->assertOk();
        $this->assertSame($original, $this->database());
    }

    public function test_an_undo_refuses_when_its_rows_changed_since(): void
    {
        $b = $this->confirmKeepOne();
        $a = $this->confirmMove();
        DB::table('StudentSingIn')->where('ClassSessionID', $this->second->id)->update(['Status' => 'late']);
        $this->assertSame('changed_since_move', $this->refusal($this->undoA($a, false)));
        DB::table('StudentSingIn')->where('ClassSessionID', $this->kept->id)->update(['TeacherID' => $this->oldTeacher->id]);
        $this->assertSame('evidence_changed_after_resolve', $this->refusal($this->undoB($b, false)));
    }

    /** Cancelling the kept lesson voids the sign-in that was moved to it; moving that back would restore a lesson nobody is paid for. */
    public function test_the_undo_refuses_after_the_kept_lesson_was_cancelled(): void
    {
        $b = $this->confirmKeepOne();
        $this->patchJson("/api/v1/class-sessions/{$this->kept->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertNotNull(DB::table('StudentSingIn')->where('ClassSessionID', $this->kept->id)->value('VoidedAt'));
        $before = $this->database();
        $this->assertSame('evidence_changed_after_resolve', $this->refusal($this->undoB($b, false)));
        $this->undoB($b)->assertStatus(422);
        $this->assertSame($before, $this->database());
    }

    /** The waived contract had no plan when the lesson left it; moving the lesson back would debit whatever plan it is linked to now. */
    public function test_the_move_undo_refuses_when_the_waived_contract_joined_a_plan(): void
    {
        $a = $this->confirmMove();
        [$other] = $this->plan();
        DB::table('StudentClass')->where('ID', $this->waived->ID)->update(['PackageID' => $other->id]);
        $before = $this->database();
        $this->assertSame('source_not_waived', $this->refusal($this->undoA($a, false)));
        $this->undoA($a)->assertStatus(422);
        $this->assertSame($before, $this->database());
    }

    /** The undo takes the sign-in off the kept lesson, so that contract and its plan must still be what they were. */
    public function test_the_keep_one_undo_refuses_when_a_contract_or_its_plan_changed(): void
    {
        $b = $this->confirmKeepOne();
        $other = Student::create(['name' => '合成學生二', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $plan = fn (array $change) => fn () => DB::table('course_packages')->where('id', $this->plan->id)->update($change);
        $contract = fn (array $change) => fn () => DB::table('StudentClass')->where('ID', $this->member->ID)->update($change);
        $changes = [
            $contract(['PackageID' => null]), fn () => $contract(['PackageID' => $this->plan()[0]->id])(), $contract(['StudentID' => $other->id]),
            $contract(['closed_reason' => 'usage_settled']), $contract(['closed_reason' => 'refunded']), $contract(['closed_reason' => 'waived']),
            $plan(['student_id' => $other->id]), $plan(['campus_id' => $this->campus->id + 1]),
        ];
        foreach ($changes as $i => $change) {
            DB::beginTransaction();
            $change();
            $before = $this->database();
            $this->assertSame('kept_contract_changed', $this->refusal($this->undoB($b, false)), "change {$i}");
            $this->undoB($b)->assertStatus(422);
            $this->assertSame($before, $this->database());
            DB::rollBack();
        }
        $this->undoB($b)->assertOk();
    }

    /** Only a contract that was 確認不收 at the time may be written to while it is. */
    public function test_the_keep_one_undo_refuses_a_dropped_contract_waived_since(): void
    {
        DB::table('StudentClass')->where('ID', $this->waived->ID)->update(['closed_reason' => null, 'settlement_snapshot' => null]);
        ClassSession::resetSettlementLockCache();
        $b = $this->confirmKeepOne();
        DB::table('StudentClass')->where('ID', $this->waived->ID)->update(['closed_reason' => 'waived']);
        $this->assertSame('contract_settlement_locked', $this->refusal($this->undoB($b, false)));
    }

    /** The kept lesson's record must be a real one when the other lesson's is: a blank or back-filled row is no replacement for it. */
    public function test_keep_one_does_not_void_a_teachers_record_for_an_empty_one(): void
    {
        foreach (['', '（評量表）', '（系統補登/扣除堂數）'] as $content) {
            DB::table('LearningRecord')->where('ClassSessionID', $this->kept->id)->update(['Content' => $content]);
            $before = $this->database();
            $this->assertSame('kept_lesson_has_no_learning_record', $this->refusal($this->keepOne()), "[{$content}]");
            $this->keepOne(['dry_run' => false])->assertStatus(422);
            $this->assertSame($before, $this->database());
        }
        // Neither was written by a teacher: nothing is lost.
        DB::table('LearningRecord')->where('ClassSessionID', $this->duplicate->id)->update(['Content' => '']);
        $this->keepOne()->assertJson(['eligible' => true]);
    }

    /** The waived contract counts every held lesson once, however it was charged; so does the plan it moves to, and the undo. */
    public function test_a_moved_lesson_counts_once_whatever_its_charge_evidence(): void
    {
        $ledger = fn () => DB::table('session_deduction_ledger')->where('class_session_id', $this->second->id)->delete();
        $flag = fn () => DB::table('StudentSingIn')->where('ClassSessionID', $this->second->id)->update(['SessionDeducted' => 0]);
        $status = fn (string $to) => DB::table('ClassSession')->where('id', $this->second->id)->update(['Status' => $to]);
        $shapes = ['ledger and sign-in' => [], 'no ledger' => [$ledger], 'no evidence, attended' => [$ledger, $flag],
            'no evidence, completed' => [$ledger, $flag, fn () => $status('completed')], 'no evidence, late' => [$ledger, $flag, fn () => $status('late')],
            'part of a lesson' => [fn () => DB::table('session_deduction_ledger')->where('class_session_id', $this->second->id)->update(['minutes' => 60])]];
        foreach ($shapes as $name => $changes) {
            DB::beginTransaction();
            array_map(static fn (\Closure $change) => $change(), $changes);
            $original = $this->database();
            $preview = $this->move();
            $this->assertSame([1, 2], [$preview->json('before.plan.used'), $preview->json('after.plan.used')], "preview, {$name}");
            $a = $this->confirmMove();
            $this->assertSame([2, 1], [$this->planUsed(), $this->heldIn(self::SECOND)], $name);
            $this->undoA($a)->assertOk();
            $this->assertSame($original, $this->database(), "undo, {$name}");
            DB::rollBack();
        }
    }

    public function test_same_day_cancelled_target_with_its_own_debit_must_be_checked_before_moving_a_later_lesson(): void
    {
        foreach (['one_on_one', 'one_on_two'] as $type) {
            DB::beginTransaction();
            DB::table('course_packages')->where('id', $this->plan->id)->update(['class_type' => $type]);
            DB::table('StudentClass')->where('ID', $this->member->ID)->update(['ClassType' => $type]);
            $token = $this->move()->assertOk()->assertJsonPath('eligible', true)->json('preview_token');
            $cancelled = $this->lesson($this->member, self::SECOND, '11:00:00');
            PackageDeductionService::deductUnderSlotRule((int) $this->plan->id, (int) $this->member->ID, (int) $cancelled->id);
            PackageDeductionService::recomputeCounters((int) $this->plan->id);
            DB::table('ClassSession')->where('id', $cancelled->id)->update(['Status' => 'cancelled']);
            $before = $this->database();
            $this->assertSame('cancelled_target_debit_unsettled', $this->refusal($this->move()), $type);
            $this->move(null, ['dry_run' => false, 'preview_token' => $token])->assertStatus(422);
            $this->assertSame($before, $this->database());

            SessionDeductionService::reverseForSession((int) $this->member->ID, (int) $cancelled->id);
            $this->move()->assertOk()->assertJsonPath('eligible', true);
            DB::rollBack();
        }
    }

    public function test_cancelled_course_with_a_partial_return_is_not_settled_by_event_count_alone(): void
    {
        $plain = $this->course($this->planTeacher);
        $cancelled = $this->lesson($plain, self::SECOND, '12:30:00');
        $courseId = (int) $plain->ID;
        $sessionId = (int) $cancelled->id;
        SessionDeductionService::deductForSession($courseId, $sessionId, minutes: 90);
        SessionDeductionService::reverseForSession($courseId, $sessionId, minutes: 30);
        DB::table('ClassSession')->where('id', $sessionId)->update(['Status' => 'cancelled']);
        $body = ['new_student_class_id' => $courseId];
        $before = $this->database();
        $this->assertSame('cancelled_target_debit_unsettled', $this->refusal($this->move(null, $body)));
        $this->assertSame($before, $this->database());
        DB::table('session_deduction_ledger')->where('class_session_id', $sessionId)
            ->where('event_type', 'reverse')->update(['minutes' => 90]);
        $this->move(null, $body)->assertOk()->assertJsonPath('eligible', true);
    }

    public function test_cancelled_targets_legacy_deducted_sign_in_blocks_preview_and_confirmation(): void
    {
        $plain = $this->course($this->planTeacher);
        $courseId = (int) $plain->ID;
        $body = ['new_student_class_id' => $courseId];
        $token = $this->move(null, $body)->assertOk()->assertJsonPath('eligible', true)->json('preview_token');
        $cancelled = $this->lesson($plain, self::SECOND, '09:00:00');
        DB::table('ClassSession')->where('id', $cancelled->id)->update(['Status' => 'cancelled']);
        $this->signIn($cancelled, $this->planTeacher);
        $this->assertDatabaseMissing('session_deduction_ledger', ['class_session_id' => $cancelled->id]);
        $this->assertDatabaseMissing('package_session_ledger', ['class_session_id' => $cancelled->id]);
        $this->assertSame([$courseId => 1], SessionDeductionService::batchExpectedUsedSessions([$courseId]));
        $before = $this->database();

        $preview = $this->move(null, $body)->assertOk()->assertJsonPath('eligible', false);
        $this->assertSame('cancelled_target_debit_unsettled', $this->refusal($preview));
        $preview->assertJsonPath('refusals.0.conflict_session_id', (int) $cancelled->id);
        $this->move(null, $body + ['dry_run' => false, 'preview_token' => $token])->assertStatus(422)
            ->assertJsonPath('refusals.0.code', 'cancelled_target_debit_unsettled')
            ->assertJsonPath('refusals.0.conflict_session_id', (int) $cancelled->id);
        $this->assertSame($before, $this->database());
        $this->assertDatabaseMissing('class_session_reassignments', ['class_session_id' => $this->second->id]);
    }

    public function test_cancelled_targets_voided_or_non_deducted_sign_ins_allow_the_move(): void
    {
        $plain = $this->course($this->planTeacher);
        foreach (['09:00:00' => ['VoidedAt' => now()], '13:00:00' => ['SessionDeducted' => false]] as $start => $updates) {
            $cancelled = $this->lesson($plain, self::SECOND, $start);
            DB::table('ClassSession')->where('id', $cancelled->id)->update(['Status' => 'cancelled']);
            $signInId = $this->signIn($cancelled, $this->planTeacher);
            DB::table('StudentSingIn')->where('id', $signInId)->update($updates);
        }

        $courseId = (int) $plain->ID;
        $body = ['new_student_class_id' => $courseId];
        $token = $this->move(null, $body)->assertOk()->assertJsonPath('eligible', true)->json('preview_token');
        $this->move(null, $body + ['dry_run' => false, 'preview_token' => $token])->assertOk();
        $this->assertSame($courseId, (int) $this->second->fresh()->StudentClassID);
        $this->assertSame(1, (int) $plain->fresh()->UsedSessions);
    }

    public function test_the_move_checks_cancelled_debits_on_the_target_only_without_treating_the_day_as_one_lesson(): void
    {
        $plain = $this->course($this->planTeacher);
        $lessons = [];
        foreach ([[$plain, self::SECOND, '09:00:00', 'cancelled'],
                  [$this->member, '2026-12-22', '09:00:00', 'cancelled'],
                  [$this->member, self::SECOND, '09:00:00', 'attended']] as [$course, $date, $time, $status]) {
            $lessons[] = $other = $this->lesson($course, $date, $time);
            SessionDeductionService::deductForSession((int) $course->ID, (int) $other->id);
            DB::table('ClassSession')->where('id', $other->id)->update(['Status' => $status]);
        }
        $this->move()->assertOk()->assertJsonPath('eligible', true);
        $cancelled = $this->lesson($plain, self::SECOND, '12:30:00');
        SessionDeductionService::deductForSession((int) $plain->ID, (int) $cancelled->id);
        DB::table('ClassSession')->where('id', $cancelled->id)->update(['Status' => 'cancelled']);
        $body = ['new_student_class_id' => $plain->ID];
        $this->assertSame('cancelled_target_debit_unsettled', $this->refusal($this->move(null, $body)));
        SessionDeductionService::reverseForSession((int) $plain->ID, (int) $lessons[0]->id);
        $this->move(null, $body)->assertOk()->assertJsonPath('refusals.0.conflict_session_id', (int) $cancelled->id);
        SessionDeductionService::reverseForSession((int) $plain->ID, (int) $cancelled->id);
        $this->move(null, $body)->assertOk()->assertJsonPath('eligible', true);
    }

    /** A lesson cancelled without its debit returned has already charged that time; moving another one in would charge it twice. */
    public function test_the_move_refuses_a_slot_with_an_unreturned_debit(): void
    {
        $token = $this->move()->json('preview_token');
        $plain = $this->course($this->planTeacher);
        $debitPlan = function (ClassSession $old): void {
            PackageDeductionService::deductUnderSlotRule((int) $this->plan->id, (int) $old->StudentClassID, (int) $old->id);
            PackageDeductionService::recomputeCounters((int) $this->plan->id);
        };
        $debitCourse = fn (ClassSession $old) => SessionDeductionService::deductForSession((int) $old->StudentClassID, (int) $old->id);
        foreach ([[$this->member, '19:00:00', $debitPlan], [$this->member, '20:00:00', $debitPlan], [$this->member, '19:00:00', $debitCourse], [$plain, '19:00:00', $debitCourse]] as $i => [$course, $start, $debit]) {
            DB::beginTransaction();
            $old = $this->lesson($course, self::SECOND, $start);
            $debit($old);
            DB::table('ClassSession')->where('id', $old->id)->update(['Status' => 'cancelled']);
            $before = $this->database();
            $target = ['new_student_class_id' => $course->ID];
            $this->assertSame('slot_debit_unsettled', $this->refusal($this->move(null, $target)), "case {$i}");
            $this->move(null, $target + ['dry_run' => false, 'preview_token' => $token])->assertStatus(422);
            $this->assertSame($before, $this->database());
            // Once the old debit is returned, the move charges the slot once.
            SessionDeductionService::reverseForSession((int) $course->ID, (int) $old->id);
            $this->assertTrue($this->move(null, $target)->json('eligible'), "case {$i} reconciled");
            DB::rollBack();
        }
    }

    /** Merging gives the other lesson's debit back, so the kept lesson must be charged to its plan, or the lesson counts nowhere. */
    public function test_keep_one_refuses_a_kept_lesson_its_plan_was_never_charged_for(): void
    {
        DB::table('package_session_ledger')->where('class_session_id', $this->kept->id)->delete();
        DB::table('ClassSession')->where('id', $this->kept->id)->update(['Status' => 'completed']);
        $this->assertSame('kept_lesson_not_charged', $this->refusal($this->keepOne()));
        // What the message asks for: roll call on the kept lesson charges the plan once, and the merge leaves it at that.
        $this->postJson('/api/v1/attendance', ['StudentID' => $this->student->id, 'StudentClassID' => $this->member->ID, 'ClassSessionID' => $this->kept->id,
            'TeacherID' => $this->planTeacher->id, 'Status' => 'present'])->assertSuccessful();
        $this->confirmKeepOne();
        $this->assertSame([1, 1], [$this->planUsed(), $this->heldIn(self::FIRST)]);
    }

    /** The sign-in moves under the teacher of that day; a substitute assigned after the preview needs a new preview. */
    public function test_a_teacher_change_after_the_preview_makes_the_token_stale(): void
    {
        $token = $this->keepOne()->json('preview_token');
        $substitute = $this->user('T');
        DB::table('schedules')->insert(['student_course_id' => $this->member->ID, 'student_id' => $this->student->id, 'teacher_id' => $substitute->id, 'original_schedule_id' => 1,
            'branch_id' => $this->campus->id, 'schedule_date' => self::FIRST, 'day_of_week' => 6, 'start_time' => '13:00:00', 'end_time' => '15:00:00', 'status' => 'scheduled', 'type' => 'normal']);
        $this->keepOne(['dry_run' => false, 'preview_token' => $token])->assertStatus(409)->assertJsonPath('code', 'stale_preview');
        $this->assertSame((int) $substitute->id, $this->keepOne()->json('evidence.0.after.TeacherID'));
    }

    private function keepOne(array $body = []): TestResponse
    {
        return $this->postJson(self::KEEP, $body + ['keep_class_session_id' => $this->kept->id, 'drop_class_session_id' => $this->duplicate->id] + $this->basis());
    }

    private function move(?ClassSession $lesson = null, array $body = []): TestResponse
    {
        return $this->postJson('/api/v1/admin/lessons/' . ($lesson ?? $this->second)->id . '/move-from-waived', $body + ['new_student_class_id' => $this->member->ID] + $this->basis());
    }

    private function confirmKeepOne(): TestResponse
    {
        return $this->keepOne(['dry_run' => false, 'preview_token' => $this->keepOne()->json('preview_token')])->assertOk();
    }

    private function confirmMove(): TestResponse
    {
        return $this->move(null, ['dry_run' => false, 'preview_token' => $this->move()->json('preview_token')])->assertOk();
    }

    private function undoA(TestResponse $done, bool $write = true): TestResponse
    {
        return $this->undo("/api/v1/admin/lessons/{$this->second->id}/move-from-waived/undo", ['reassignment_id' => $done->json('reassignment_id')] + $this->basis(), $write);
    }

    private function undoB(TestResponse $done, bool $write = true): TestResponse
    {
        return $this->undo('/api/v1/admin/duplicate-sessions/p2-review/' . $done->json('group.group_id') . '/manual-resolve/undo',
            ['correlation_id' => $done->json('correlation_id'), 'reason' => '合成還原'], $write);
    }

    private function undo(string $url, array $body, bool $write): TestResponse
    {
        $preview = $this->postJson($url, $body);

        return $write ? $this->postJson($url, $body + ['dry_run' => false, 'preview_token' => $preview->json('preview_token')]) : $preview;
    }

    private function basis(): array
    {
        return ['basis' => 'director_statement', 'basis_note' => '主任陳述', 'bug_report_id' => $this->bugId];
    }

    private function refusal(TestResponse $response): string
    {
        return (string) $response->assertOk()->assertJson(['eligible' => false])->json('refusals.0.code');
    }

    /** @return list<mixed> source, basis, note, report of the lesson's latest audit row */
    private function basisOf(ClassSession $lesson): array
    {
        $data = ScheduleAuditLog::query()->where('session_id', $lesson->id)->latest('id')->firstOrFail()->new_data;

        return [$data['source'], $data['basis'], $data['basis_note'], $data['bug_report_id']];
    }

    private function planUsed(): int
    {
        return (int) $this->plan->fresh()->used_sessions;
    }

    private function heldIn(string $day): int
    {
        return ClassSession::query()->where('SessionDate', $day)->whereIn('Status', ClassSession::HELD_STATUSES)->count();
    }

    /** @return list<string> the days part-time payroll pays these teachers for */
    private function paidDays(User ...$teachers): array
    {
        $days = [];
        foreach ($teachers as $teacher) {
            $rows = $this->getJson("/api/v1/finance/parttime-payroll/{$teacher->id}/sessions?month=2026-12&branch_id={$this->campus->id}")->assertOk()->json('sessions');
            array_push($days, ...array_column($rows, 'session_date'));
        }
        sort($days);

        return $days;
    }

    /** @return array<string, mixed> */
    private function money(): array
    {
        return ['bills' => DB::table('Invoice')->orderBy('id')->get()->toJson(),
            'contracts' => DB::table('StudentClass')->orderBy('ID')->get(['ID', 'Charge', 'Rate', 'Pay', 'Paid', 'Stop', 'closed_reason', 'settlement_snapshot'])->toJson(),
            'plans' => DB::table('course_packages')->orderBy('id')->get(['id', 'rate', 'paid', 'total_sessions'])->toJson()];
    }

    /**
     * Every row of every table, but for update times and the append-only logs; the two ledgers count as their net per lesson.
     *
     * @return array<string, mixed>
     */
    private function database(): array
    {
        $out = [];
        foreach (array_column(DB::select('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"'), 'Tables_in_' . DB::getDatabaseName()) as $table) {
            if (in_array($table, ['schedule_audit_logs', 'security_audit_events', 'class_session_reassignments', 'AuthTokens', 'auth_tokens', 'personal_access_tokens'], true)) {
                continue;
            }
            $out[$table] = match ($table) {
                'session_deduction_ledger' => DB::table($table)->groupBy('student_class_id', 'class_session_id')->havingRaw('net <> 0')->orderBy('class_session_id')
                    ->selectRaw("student_class_id, class_session_id, SUM(IF(event_type = 'deduct', 1, -1)) AS net")->get()->toJson(),
                'package_session_ledger' => DB::table($table)->groupBy('package_id', 'class_session_id')->havingRaw('net <> 0')->orderBy('class_session_id')
                    ->selectRaw('package_id, class_session_id, SUM(delta) AS net')->get()->toJson(),
                default => DB::table($table)->get()->map(static fn (object $row): array => array_diff_key((array) $row, ['updated_at' => 0, 'last_used_at' => 0, 'MDate' => 0]))->toJson(),
            };
        }

        return $out;
    }

    /** @return array{0: CoursePackage, 1: StudentClass} */
    private function plan(): array
    {
        $plan = CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '合成方案', 'billing_mode' => 'count',
            'total_sessions' => 8, 'remaining_sessions' => 8, 'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one',
            'paid' => true, 'stop' => false, 'enabled' => true]);

        return [$plan, $this->course($this->planTeacher, ['PackageID' => $plan->id])];
    }

    private function course(User $teacher, array $overrides = []): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $teacher->id, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-12-01', 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120, 'UsedSessions' => 0, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one',
        ]);
    }

    private function lesson(StudentClass $course, string $day, string $start, ?string $end = null): ClassSession
    {
        return $this->lessonFromBeforeHeldGuard(['StudentClassID' => $course->ID, 'SessionDate' => $day, 'StartTime' => $start,
            'EndTime' => $end ?? Carbon::parse($start)->addHours(2)->format('H:i:s'), 'Status' => 'attended', 'Note' => '']);
    }

    private function signIn(ClassSession $lesson, User $teacher): int
    {
        return (int) DB::table('StudentSingIn')->insertGetId(['StudentID' => $this->student->id, 'StudentClassID' => $lesson->StudentClassID, 'ClassSessionID' => $lesson->id,
            'TeacherID' => $teacher->id, 'SubjectID' => 1, 'CampusID' => $this->campus->id, 'SignInDT' => $lesson->SessionDate . ' ' . $lesson->StartTime, 'Status' => 'present', 'SessionDeducted' => 1]);
    }

    private function record(ClassSession $lesson, User $teacher): void
    {
        DB::table('LearningRecord')->insert(['StudentID' => $this->student->id, 'StudentClassID' => $lesson->StudentClassID, 'ClassSessionID' => $lesson->id,
            'TeacherID' => $teacher->id, 'Content' => '合成評量', 'Status' => 'approved', 'SessionDate' => $lesson->SessionDate, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function user(string $type): User
    {
        $user = User::create(['LoginName' => 'hq-fix-' . uniqid() . '@test.com', 'Name' => '合成人員', 'PSW' => 'secret', 'type' => $type, 'phone' => 912000003,
            'employment_type' => $type === 'T' ? 'part_time' : null]);
        UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $user->id, 'Admin' => 0, 'Approved' => 1]);

        return $user;
    }

    private function actAs(User $user): void
    {
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addYear()]);
        $this->withToken($raw);
    }
}
