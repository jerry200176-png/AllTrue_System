<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\PackageDeductionService;
use App\Services\SessionDeductionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * In-app #687. A one-on-two plan counts one lesson more than its course: a cancelled lesson was never credited back. The same
 * student also has two held lessons in one slot, and head office cannot merge them until that debit is returned. Synthetic data.
 */
final class ClassSessionCancelledDebitTest extends TestCase
{
    use RefreshDatabase;

    private const SLOT = '2026-12-19';
    private const CANCELLED = '2026-12-16';

    private Campus $campus;
    private Student $student;
    private User $hq;
    private User $teacher;
    private StudentClass $standalone;
    private StudentClass $member;
    private CoursePackage $plan;
    private ClassSession $kept;
    private ClassSession $duplicate;
    private ClassSession $cancelled;
    private int $bugId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Taipei'));
        $campus = Campus::factory()->create();
        self::assertInstanceOf(Campus::class, $campus);
        $this->campus = $campus;
        $this->student = $this->student($campus);
        $this->hq = $this->user('S');
        $this->teacher = $this->user('T');
        $this->bugId = (int) \App\Models\BugReport::create(['title' => '合成回報', 'description' => '合成', 'CampusID' => $campus->id, 'reporter_user_id' => $this->hq->id])->getKey();

        $this->standalone = $this->course(['Paid' => 1, 'Stop' => 1, 'closed_reason' => 'settled', 'SessionCount' => 1]);
        $this->kept = $this->lesson($this->standalone, self::SLOT, '13:00:00');
        $this->signIn($this->kept);
        $this->record($this->kept, 'approved');
        SessionDeductionService::deductForSession((int) $this->standalone->ID, (int) $this->kept->id);
        SessionDeductionService::recomputeCounters((int) $this->standalone->ID);
        DB::table('StudentClass')->where('ID', $this->standalone->ID)->update(['Stop' => 1]);

        $this->plan = CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $campus->id, 'name' => '合成方案', 'billing_mode' => 'count',
            'total_sessions' => 8, 'remaining_sessions' => 8, 'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_two',
            'paid' => true, 'stop' => false, 'enabled' => true]);
        $this->member = $this->course(['PackageID' => $this->plan->id, 'Paid' => 1]);
        $this->duplicate = $this->lesson($this->member, self::SLOT, '13:00:00'); // back-filled at plan creation: the plan's debit only
        PackageDeductionService::deductUnderSlotRule((int) $this->plan->id, (int) $this->member->ID, (int) $this->duplicate->id);
        $this->cancelled = $this->lesson($this->member, self::CANCELLED, '19:00:00');
        SessionDeductionService::deductForSession((int) $this->member->ID, (int) $this->cancelled->id);
        DB::table('ClassSession')->where('id', $this->cancelled->id)->update(['Status' => 'cancelled']);
        $this->recount();
        ClassSession::resetSettlementLockCache();
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $this->hq->id, 'token' => $raw, 'expires_at' => now()->addYear()]);
        $this->withToken($raw);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Before the change the merge was previewed as possible and its confirmation answered 500: the course count could not drop. */
    public function test_the_merge_is_refused_with_its_reason_then_passes_after_the_return_and_both_undos_restore_the_original(): void
    {
        $this->assertSame([2, 1], $this->used(), 'the plan counts one lesson more than its course: the cancelled one');
        $original = $this->state();
        $blocked = function (): void {
            $refused = $this->keepOne()->assertOk()->assertJsonPath('eligible', false)->json('refusals.0');
            $this->assertSame(['unsupported_group_package_debit', 'course_count_would_not_drop', (int) $this->cancelled->id], [$refused['code'], $refused['reason'], $refused['conflict_session_id']]);
            $this->assertStringContainsString("#{$this->cancelled->id}", $refused['message']);
            $this->keepOne(['dry_run' => false, 'preview_token' => str_repeat('0', 64)])->assertStatus(422);
        };
        $blocked();

        $preview = $this->giveBack()->assertOk()->assertJson(['dry_run' => true, 'eligible' => true]);
        $this->assertSame([2, 1, 1, 1], [$preview->json('before.plan.used'), $preview->json('after.plan.used'), $preview->json('before.course.used'), $preview->json('after.course.used')]);
        $this->assertSame($original, $this->state(), 'a preview writes nothing');
        $this->assertSame([0, 1], [DB::table('security_audit_events')->where('event_type', 'like', 'cancelled_debit.%')->count(), DB::table('session_deduction_ledger')->where('class_session_id', $this->cancelled->id)->count()]);
        $returned = $this->giveBack(['dry_run' => false, 'preview_token' => $preview->json('preview_token')])->assertOk();
        $this->assertSame($preview->json('after'), $returned->json('after'), 'the confirmation gives what the preview showed');
        $this->assertSame([1, 1], $this->used());
        $this->assertSame([1, 1], [DB::table('session_deduction_ledger')->where('class_session_id', $this->cancelled->id)->where('event_type', 'reverse')->count(),
            DB::table('package_session_ledger')->where('class_session_id', $this->cancelled->id)->where('delta', 1)->count()], 'one lesson, once in each ledger');
        $this->assertStringContainsString("回報 #{$this->bugId}）：主任陳述", (string) DB::table('session_deduction_ledger')->where('event_type', 'reverse')->value('note'));
        $this->undo($returned)->assertOk();
        $this->assertSame($original, $this->state(), 'taken back: as it was');
        $blocked();

        $returned = $this->confirm();
        $afterReturn = $this->state();
        $merged = $this->keepOne(['dry_run' => false, 'preview_token' => $this->keepOne()->assertJsonPath('eligible', true)->json('preview_token')])->assertOk();
        $this->assertSame([0, 0], $this->used());
        $url = '/api/v1/admin/duplicate-sessions/p2-review/' . $merged->json('group.group_id') . '/manual-resolve/undo';
        $body = ['correlation_id' => $merged->json('correlation_id'), 'reason' => '合成還原'];
        $this->postJson($url, $body + ['dry_run' => false, 'preview_token' => $this->postJson($url, $body)->json('preview_token')])->assertOk();
        $this->assertSame(array_slice($afterReturn, 0, -1), array_slice($this->state(), 0, -1), 'all but the audit log of the merge');

        $this->undo($returned)->assertOk();
        $this->assertSame(array_slice($original, 0, -1), array_slice($this->state(), 0, -1));
        $this->assertSame([2, 1], $this->used());
    }

    /** The course may already show the count without the debit; the undo gives back that stored number, not a recount. */
    public function test_a_course_that_already_left_the_debit_out_keeps_its_count_and_gets_it_back(): void
    {
        $this->absentButCharged();
        $this->recount();
        DB::table('StudentClass')->where('ID', $this->member->ID)->update(['UsedSessions' => 1, 'RemainingSessions' => 7]);
        $original = $this->state();
        $refused = $this->keepOne()->assertOk()->json('refusals.0');
        $this->assertSame(['course_count_differs', (int) $this->cancelled->id], [$refused['reason'], $refused['conflict_session_id']]);
        $returned = $this->confirm();
        $this->assertSame([2, 1], $this->used());
        $this->undo($returned)->assertOk();
        $this->assertSame($original, $this->state());
        // Any other difference is not this lesson's debit and must not be corrected on the way.
        DB::table('StudentClass')->where('ID', $this->member->ID)->update(['UsedSessions' => 4, 'RemainingSessions' => 4]);
        $before = $this->state();
        $this->assertSame('course_count_differs', $this->refusal($this->giveBack()));
        $this->giveBack(['dry_run' => false])->assertStatus(422);
        $this->assertSame($before, $this->state());
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['plan'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['course'])]
    public function test_undo_refuses_unrelated_counter_drift_without_touching_either_ledger(string $owner): void
    {
        $returned = $this->confirm();
        $valid = $this->undo($returned, false)->assertOk()->assertJsonPath('eligible', true);
        if ($owner === 'plan') {
            DB::table('course_packages')->where('id', $this->plan->id)->update(['used_sessions' => 5, 'remaining_sessions' => 3]);
        } else {
            DB::table('StudentClass')->where('ID', $this->member->ID)->update(['UsedSessions' => 5, 'RemainingSessions' => 3]);
        }
        $before = $this->counterAndLedgerState();
        $code = $owner . '_count_differs';
        $this->assertSame($code, $this->refusal($this->undo($returned, false)));
        $this->assertSame($before, $this->counterAndLedgerState());
        $this->postJson("/api/v1/admin/lessons/{$this->cancelled->id}/return-cancelled-debit/undo", [
            'correlation_id' => $returned->json('correlation_id'), 'dry_run' => false, 'preview_token' => $valid->json('preview_token'),
        ] + $this->basis())->assertStatus(422)->assertJsonPath('refusals.0.code', $code);
        $this->assertSame($before, $this->counterAndLedgerState());
    }

    public function test_undo_keeps_another_legitimately_charged_lesson_and_restores_only_the_returned_one(): void
    {
        $returned = $this->confirm();
        $this->lessonsCharged(1);
        $before = $this->used();
        $other = $this->otherLessonRows((int) $this->cancelled->id);
        $this->undo($returned)->assertOk();
        $this->assertSame($other, $this->otherLessonRows((int) $this->cancelled->id));
        $this->assertSame($before[0] + 1, $this->used()[0]);
        $this->assertSame($before[1], $this->used()[1]);
    }

    public function test_keep_one_refuses_an_independent_sign_in_floor_in_both_preview_and_confirmation(): void
    {
        $this->confirm();
        $valid = $this->keepOne()->assertOk()->assertJsonPath('eligible', true);
        $other = $this->lesson($this->member, '2026-12-01', '10:00:00', 'scheduled');
        $this->signIn($other);
        $this->recount();
        $before = $this->counterAndLedgerState();
        foreach ([[], ['dry_run' => false, 'preview_token' => $valid->json('preview_token')]] as $request) {
            $this->keepOne($request)->assertStatus($request === [] ? 200 : 422)->assertJsonPath('eligible', false)
                ->assertJsonPath('refusals.0.reason', 'course_count_would_not_drop');
            $this->assertSame($before, $this->counterAndLedgerState());
        }
    }

    public function test_keep_one_with_an_independent_sign_in_below_the_held_count_can_drop_exactly_one(): void
    {
        $this->confirm();
        $held = $this->lesson($this->member, '2026-12-01', '10:00:00');
        $this->signIn($held);
        $this->recount();
        $before = $this->counterAndLedgerState();
        $used = $this->used();
        $other = $this->otherLessonRows((int) $this->duplicate->id);
        $preview = $this->keepOne()->assertOk()->assertJsonPath('eligible', true);
        $this->assertSame($before, $this->counterAndLedgerState());
        $this->keepOne(['dry_run' => false, 'preview_token' => $preview->json('preview_token')])->assertOk()->assertJsonPath('eligible', true);
        $this->assertSame([$used[0] - 1, $used[1] - 1], $this->used());
        $this->assertSame('attended', $held->fresh()->Status);
        $this->assertSame($other, $this->otherLessonRows((int) $this->duplicate->id));
    }

    /** Every persisted field of the other lessons, their attendance, assessments and both ledgers. */
    private function otherLessonRows(int $targetId): array
    {
        $rows = [];
        foreach (['ClassSession' => 'id', 'StudentSingIn' => 'ClassSessionID', 'LearningRecord' => 'ClassSessionID',
            'session_deduction_ledger' => 'class_session_id', 'package_session_ledger' => 'class_session_id'] as $table => $column) {
            $rows[$table] = DB::table($table)->where(fn ($q) => $q->whereNull($column)->orWhere($column, '!=', $targetId))
                ->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }
        $rows['kept_course'] = $this->standalone->fresh()->getRawOriginal();
        return $rows;
    }

    private function counterAndLedgerState(): array
    {
        $state = $this->state();
        foreach (['session_deduction_ledger', 'package_session_ledger', 'security_audit_events'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        return $state;
    }

    /** The counts also follow the course's other lessons: when one of those changes the outcome, the preview no longer holds. */
    public function test_a_change_to_another_lesson_that_changes_the_outcome_makes_the_preview_stale(): void
    {
        $absent = $this->absentButCharged();
        $this->recount();
        $preview = $this->giveBack();
        $this->assertSame([2, 1], [$preview->json('before.course.used'), $preview->json('after.course.used')]);
        DB::table('ClassSession')->where('id', $absent->id)->update(['Status' => 'attended']);
        $before = $this->state();
        $this->giveBack(['dry_run' => false, 'preview_token' => $preview->json('preview_token')])->assertStatus(409)->assertJsonPath('code', 'stale_preview');
        $this->assertSame($before, $this->state());
        $this->assertSame([2, 2], [$this->giveBack()->json('before.course.used'), $this->giveBack()->json('after.course.used')]);
    }

    /** An overdrawn plan shows 0 left before and after, so only its ledger tells whether the returned lesson was used since. */
    public function test_an_overdrawn_plan_takes_the_debit_back_only_while_its_ledger_is_unchanged(): void
    {
        $this->lessonsCharged(8);
        $original = $this->state();
        $returned = $this->confirm();
        $this->undo($returned)->assertOk();
        $this->assertSame($original, $this->state());
        $returned = $this->confirm();
        $this->lessonsCharged(1);
        $before = $this->state();
        $this->assertSame('plan_has_no_lesson_left', $this->refusal($this->undo($returned, false)));
        $this->assertSame($before, $this->state());
    }

    /** A course that buys no lessons of its own has none left to raise, and a recount would reopen it. */
    public function test_a_stopped_course_without_its_own_lesson_count_stays_stopped(): void
    {
        $this->absentButCharged();
        DB::table('StudentClass')->where('ID', $this->member->ID)->update(['SessionCount' => 0]);
        $this->recount();
        DB::table('StudentClass')->where('ID', $this->member->ID)->update(['Stop' => 1]);
        $original = $this->state();
        $returned = $this->confirm();
        $course = $this->member->fresh();
        $this->assertSame([1, 1, 0], [(int) $course->Stop, (int) $course->UsedSessions, (int) $course->RemainingSessions]);
        $this->undo($returned)->assertOk();
        $this->assertSame($original, $this->state());
    }

    /** Taken when the plan was created: only the plan carries the debit. */
    public function test_a_debit_only_the_plan_carries_is_returned_and_restored(): void
    {
        DB::table('session_deduction_ledger')->where('class_session_id', $this->cancelled->id)->delete();
        $this->recount();
        $original = $this->state();
        $returned = $this->confirm();
        $this->assertSame([1, 1], $this->used());
        $this->undo($returned)->assertOk();
        $this->assertSame($original, $this->state());
    }

    public function test_sending_it_again_returns_or_restores_nothing_twice(): void
    {
        $body = ['dry_run' => false, 'preview_token' => $this->giveBack()->json('preview_token')];
        $returned = $this->giveBack($body)->assertOk();
        $after = $this->state();
        $this->giveBack($body)->assertStatus(422)->assertJsonPath('refusals.0.code', 'no_open_debit');
        $this->assertSame($after, $this->state());
        $this->undo($returned)->assertOk();
        $undone = $this->state();
        $this->undo($returned)->assertStatus(422)->assertJsonPath('refusals.0.code', 'already_undone');
        $this->giveBack($body)->assertStatus(409)->assertJsonPath('code', 'stale_preview');
        $this->assertSame($undone, $this->state());
    }

    public function test_only_what_the_rule_names_is_returned(): void
    {
        $id = $this->cancelled->id;
        $contract = fn (array $change) => fn () => DB::table('StudentClass')->where('ID', $this->member->ID)->update($change);
        $plan = fn (array $change) => fn () => DB::table('course_packages')->where('id', $this->plan->id)->update($change);
        $otherCampus = (int) Campus::factory()->create()->getKey();
        $extra = fn (array $row) => fn () => DB::table('session_deduction_ledger')->insert($row + ['student_class_id' => $this->member->ID, 'class_session_id' => $id, 'event_type' => 'deduct', 'source' => 'attendance', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([
            ['lesson_not_cancelled', fn () => DB::table('ClassSession')->where('id', $id)->update(['Status' => 'attended'])],
            ['lesson_has_sign_in', fn () => $this->signIn($this->cancelled)],
            ['lesson_has_approved_record', fn () => $this->record($this->cancelled, 'approved')],
            ['no_open_debit', fn () => SessionDeductionService::reverseForSession((int) $this->member->ID, (int) $id)],
            ['debit_not_one_lesson', $extra([])],
            ['debit_not_one_lesson', fn () => DB::table('session_deduction_ledger')->where('class_session_id', $id)->update(['minutes' => 60])],
            ['debit_not_one_lesson', fn () => DB::table('package_session_ledger')->where('class_session_id', $id)->delete()],
            ['ledger_on_other_contract', $extra(['student_class_id' => $this->standalone->ID])],
            ['ledger_on_other_contract', fn () => DB::table('package_session_ledger')->where('class_session_id', $id)->update(['package_id' => 999999])],
            ['no_shared_plan', $contract(['PackageID' => null])],
            ['plan_not_owned', $plan(['student_id' => $this->student($this->campus)->id])],
            ['plan_not_owned', $plan(['campus_id' => $otherCampus])],
            ['plan_not_owned', $contract(['teaching_campus_id' => $otherCampus])],
            ['report_of_another_campus', fn () => DB::table('bug_reports')->where('id', $this->bugId)->update(['CampusID' => $otherCampus])],
            ['contract_settled', $contract(['closed_reason' => 'waived'])],
            ['contract_settled', $contract(['closed_reason' => 'usage_settled'])],
            ['plan_count_differs', $plan(['used_sessions' => 5])],
            ['plan_count_differs', $plan(['remaining_sessions' => 5])],
            ['month_locked', fn () => DB::table('payroll_month_status')->insert(['branch_id' => $this->campus->id, 'month' => '2026-12', 'status' => 'locked'])],
        ] as $i => [$code, $change]) {
            DB::beginTransaction();
            $change();
            ClassSession::resetSettlementLockCache();
            $before = $this->state();
            $this->assertSame($code, $this->refusal($this->giveBack()), "case {$i}");
            $this->giveBack(['dry_run' => false])->assertStatus(422);
            $this->assertSame($before, $this->state(), "case {$i}");
            DB::rollBack();
        }
        // A voided sign-in and an evaluation nobody approved are not evidence that the lesson was held.
        DB::table('StudentSingIn')->where('id', $this->signIn($this->cancelled))->update(['VoidedAt' => now()]);
        $this->record($this->cancelled, 'pending');
        $this->giveBack()->assertOk()->assertJson(['eligible' => true]);
    }

    /** A group slot is debited once. When another lesson of the plan was held in it, the debit is that lesson's. */
    public function test_a_debit_that_pays_for_another_lesson_in_the_slot_stays(): void
    {
        $sibling = $this->course(['PackageID' => $this->plan->id, 'SubjectID' => 2, 'Paid' => 1]);
        $held = $this->lesson($sibling, self::CANCELLED, '19:00:00');
        $this->assertSame('slot_debit_shared', $this->refusal($this->giveBack()));
        DB::table('ClassSession')->where('id', $held->id)->update(['Status' => 'cancelled']);
        $returned = $this->confirm();
        // Held after all and charged since: putting the first debit back would charge the slot twice.
        DB::table('ClassSession')->where('id', $held->id)->update(['Status' => 'attended']);
        SessionDeductionService::deductForSession((int) $sibling->ID, (int) $held->id);
        $before = $this->state();
        $this->assertSame('slot_charged_since', $this->refusal($this->undo($returned, false)));
        $this->undo($returned)->assertStatus(422);
        $this->assertSame($before, $this->state());
    }

    public function test_the_undo_refuses_once_the_lesson_or_the_plan_moved_on(): void
    {
        $returned = $this->confirm();
        foreach ([
            ['changed_since_return', fn () => DB::table('ClassSession')->where('id', $this->cancelled->id)->update(['Status' => 'scheduled'])],
            ['changed_since_return', fn () => $this->signIn($this->cancelled)],
            ['changed_since_return', fn () => DB::table('StudentClass')->where('ID', $this->member->ID)->update(['PackageID' => null])],
            ['contract_settled', fn () => DB::table('StudentClass')->where('ID', $this->member->ID)->update(['closed_reason' => 'refunded'])],
            ['month_locked', fn () => DB::table('payroll_month_status')->insert(['branch_id' => $this->campus->id, 'month' => '2026-12', 'status' => 'locked'])],
            ['plan_has_no_lesson_left', function (): void {
                DB::table('course_packages')->where('id', $this->plan->id)->update(['total_sessions' => 1]);
                PackageDeductionService::recomputeCounters((int) $this->plan->id);
            }],
        ] as $i => [$code, $change]) {
            DB::beginTransaction();
            $change();
            $before = $this->state();
            $this->assertSame($code, $this->refusal($this->undo($returned, false)), "case {$i}");
            $this->undo($returned)->assertStatus(422);
            $this->assertSame($before, $this->state(), "case {$i}");
            DB::rollBack();
        }
        $this->postJson("/api/v1/admin/lessons/{$this->duplicate->id}/return-cancelled-debit/undo", ['correlation_id' => $returned->json('correlation_id')] + $this->basis())->assertNotFound();
        $this->undo($returned)->assertOk();
    }

    public function test_only_head_office_with_a_basis_a_report_and_a_fresh_preview_may_write(): void
    {
        $token = $this->giveBack()->json('preview_token');
        $before = $this->state();
        foreach (['basis' => 'other', 'basis_note' => ' ', 'bug_report_id' => null] as $field => $bad) {
            $this->giveBack([$field => $bad])->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->giveBack(['basis' => 'founder_ruling', 'bug_report_id' => null])->assertStatus(422)->assertJsonValidationErrors('bug_report_id');
        $this->giveBack(['dry_run' => null])->assertStatus(422);
        $this->giveBack(['dry_run' => false])->assertStatus(409)->assertJsonPath('code', 'stale_preview');
        $this->giveBack(['dry_run' => false, 'preview_token' => $token, 'basis_note' => '另一份依據'])->assertStatus(409);
        $this->assertSame($before, $this->state());
        DB::table('ClassSession')->where('id', $this->cancelled->id)->update(['Note' => '改過']);
        $this->giveBack(['dry_run' => false, 'preview_token' => $token])->assertStatus(409);

        DB::table('User')->where('id', $this->hq->id)->update(['type' => 'A']);
        $this->giveBack()->assertForbidden();
        $this->postJson("/api/v1/admin/lessons/{$this->cancelled->id}/return-cancelled-debit/undo", ['correlation_id' => (string) \Illuminate\Support\Str::uuid()] + $this->basis())->assertForbidden();
    }

    /** The return leaves the cancellation as the lesson's latest audit row, so the lesson can still be restored, and is charged again. */
    public function test_the_lesson_can_still_be_restored_after_its_debit_was_returned(): void
    {
        $lesson = $this->lesson($this->member, '2026-12-22', '19:00:00');
        SessionDeductionService::deductForSession((int) $this->member->ID, (int) $lesson->id);
        $this->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'cancelled'])->assertOk();
        SessionDeductionService::deductForSession((int) $this->member->ID, (int) $lesson->id); // left open, as in the report
        $this->recount();
        $returned = $this->confirm($lesson);
        $this->postJson("/api/v1/class-sessions/{$lesson->id}/restore", ['reason' => '合成復原',
            'expected_audit_id' => DB::table('schedule_audit_logs')->where('session_id', $lesson->id)->max('id')])->assertOk();
        $this->assertSame(1, (int) DB::table('package_session_ledger')->where('class_session_id', $lesson->id)->sum('delta') * -1);
        $this->assertSame('changed_since_return', $this->refusal($this->undo($returned, false)));
    }

    /** A lesson the course charged without it being held, so the course's own debits outnumber its held lessons. */
    private function absentButCharged(): ClassSession
    {
        $absent = $this->lesson($this->member, '2026-12-21', '19:00:00', 'absent');
        SessionDeductionService::deductForSession((int) $this->member->ID, (int) $absent->id);

        return $absent;
    }

    private function lessonsCharged(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $day = Carbon::parse('2026-12-01')->addDays(ClassSession::query()->count())->toDateString();
            SessionDeductionService::deductForSession((int) $this->member->ID, (int) $this->lesson($this->member, $day, '09:00:00')->id);
        }
        $this->recount();
    }

    private function recount(): void
    {
        PackageDeductionService::recomputeCounters((int) $this->plan->id);
        SessionDeductionService::recomputeCounters((int) $this->member->ID);
    }

    private function keepOne(array $body = []): TestResponse
    {
        return $this->postJson('/api/v1/admin/lessons/keep-one', $body + ['keep_class_session_id' => $this->kept->id, 'drop_class_session_id' => $this->duplicate->id] + $this->basis());
    }

    /** @param array<string, mixed> $body */
    private function giveBack(array $body = [], ?ClassSession $lesson = null): TestResponse
    {
        return $this->postJson('/api/v1/admin/lessons/' . ($lesson ?? $this->cancelled)->id . '/return-cancelled-debit', $body + $this->basis());
    }

    private function confirm(?ClassSession $lesson = null): TestResponse
    {
        return $this->giveBack(['dry_run' => false, 'preview_token' => $this->giveBack([], $lesson)->assertJson(['eligible' => true])->json('preview_token')], $lesson)->assertOk();
    }

    private function undo(TestResponse $done, bool $write = true): TestResponse
    {
        $url = "/api/v1/admin/lessons/{$done->json('class_session_id')}/return-cancelled-debit/undo";
        $body = ['correlation_id' => $done->json('correlation_id')] + $this->basis();
        $preview = $this->postJson($url, $body);

        return $write ? $this->postJson($url, $body + ['dry_run' => false, 'preview_token' => $preview->json('preview_token')]) : $preview;
    }

    private function refusal(TestResponse $response): string
    {
        return (string) $response->assertOk()->assertJson(['eligible' => false])->json('refusals.0.code');
    }

    /** @return array{int, int} lessons used on the plan and on its course, as stored */
    private function used(): array
    {
        return [(int) $this->plan->fresh()->used_sessions, (int) $this->member->fresh()->UsedSessions];
    }

    /** @return array<string, mixed> every table this can touch; the append-only ledgers as their net per lesson */
    private function state(): array
    {
        $rows = static fn (string $table): string => DB::table($table)->get()->map(static fn (object $row): array => array_diff_key((array) $row, ['updated_at' => 0, 'MDate' => 0]))->toJson();
        $net = static fn (string $table, string $owner, string $sum): string => DB::table($table)->groupBy($owner, 'class_session_id')->havingRaw('net <> 0')
            ->orderBy('class_session_id')->selectRaw("{$owner}, class_session_id, {$sum} AS net")->get()->toJson();

        return [$net('session_deduction_ledger', 'student_class_id', "SUM(IF(event_type = 'deduct', 1, -1))"), $net('package_session_ledger', 'package_id', 'SUM(delta)'),
            ...array_map($rows, ['ClassSession', 'StudentSingIn', 'LearningRecord', 'StudentClass', 'course_packages', 'Invoice', 'schedule_audit_logs'])];
    }

    /** @return array<string, mixed> */
    private function basis(): array
    {
        return ['basis' => 'director_statement', 'basis_note' => '主任陳述', 'bug_report_id' => $this->bugId];
    }

    private function student(Campus $campus): Student
    {
        return Student::create(['name' => '合成學生', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    /** @param array<string, mixed> $overrides */
    private function course(array $overrides = []): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-12-01', 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120, 'UsedSessions' => 0, 'RemainingSessions' => 8, 'ClassType' => 'one_on_two',
        ]);
    }

    private function lesson(StudentClass $course, string $day, string $start, string $status = 'attended'): ClassSession
    {
        return $this->lessonFromBeforeHeldGuard(['StudentClassID' => $course->ID, 'SessionDate' => $day, 'StartTime' => $start,
            'EndTime' => Carbon::parse($start)->addHours(2)->format('H:i:s'), 'Status' => $status, 'Note' => '']);
    }

    private function signIn(ClassSession $lesson): int
    {
        return (int) DB::table('StudentSingIn')->insertGetId(['StudentID' => $this->student->id, 'StudentClassID' => $lesson->StudentClassID, 'ClassSessionID' => $lesson->id,
            'TeacherID' => $this->teacher->id, 'SubjectID' => 1, 'CampusID' => $this->campus->id, 'SignInDT' => $lesson->SessionDate . ' ' . $lesson->StartTime, 'Status' => 'present', 'SessionDeducted' => 1]);
    }

    private function record(ClassSession $lesson, string $status): void
    {
        DB::table('LearningRecord')->insert(['StudentID' => $this->student->id, 'StudentClassID' => $lesson->StudentClassID, 'ClassSessionID' => $lesson->id,
            'TeacherID' => $this->teacher->id, 'Content' => '合成評量', 'Status' => $status, 'SessionDate' => $lesson->SessionDate, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function user(string $type): User
    {
        $user = User::create(['LoginName' => 'debit-' . uniqid() . '@test.com', 'Name' => '合成人員', 'PSW' => 'secret', 'type' => $type, 'phone' => 912000003]);
        UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $user->id, 'Admin' => 0, 'Approved' => 1]);

        return $user;
    }
}
