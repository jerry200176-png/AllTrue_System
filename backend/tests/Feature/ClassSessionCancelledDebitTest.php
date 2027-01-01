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
        DB::table('StudentClass')->where('ID', $this->member->ID)->update(['UsedSessions' => 1, 'RemainingSessions' => 7, 'RemainingMinutes' => 840]);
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

    /** The recount writes minutes too. Minutes that already differ are another matter and must be refused, not corrected unseen. */
    public function test_minutes_that_already_differ_are_refused_and_left_as_they_were(): void
    {
        $this->absentButCharged();
        $this->recount();
        foreach ([['RemainingMinutes' => 700], ['PurchasedMinutes' => 900]] as $drift) {
            DB::beginTransaction();
            DB::table('StudentClass')->where('ID', $this->member->ID)->update($drift);
            $before = $this->state();
            $this->assertSame('course_count_differs', $this->refusal($this->giveBack()));
            $this->giveBack(['dry_run' => false])->assertStatus(422);
            $this->assertSame($before, $this->state());
            DB::rollBack();
        }
        $this->confirm();
        $this->assertSame([1, 7, 840, 960], $this->courseCounts(), 'one lesson and its 120 minutes');
    }

    /** Minutes were never stored on an old contract: a return may fill them, and the undo empties them again. */
    public function test_minutes_never_stored_come_back_empty(): void
    {
        DB::table('StudentClass')->where('ID', $this->member->ID)->update(['RemainingMinutes' => null, 'PurchasedMinutes' => null]);
        $original = $this->state();
        $this->undo($this->confirm())->assertOk();
        $this->assertSame($original, $this->state());
    }

    /** A whole lesson is stored without minutes; written back as a number it would turn partial when the course's length changes. */
    public function test_the_undo_writes_the_debit_back_as_it_was_stored(): void
    {
        foreach ([null, 120] as $minutes) {
            DB::table('session_deduction_ledger')->where('class_session_id', $this->cancelled->id)->where('event_type', 'deduct')->update(['minutes' => $minutes]);
            $this->undo($this->confirm())->assertOk();
            $this->assertSame($minutes, DB::table('session_deduction_ledger')->where('class_session_id', $this->cancelled->id)->orderByDesc('id')->value('minutes'));
        }
    }

    /** More lessons were held than the course bought: its capped count stays, so the merge must be refused before, not answer 500 after. */
    public function test_the_merge_preview_refuses_a_count_its_other_lessons_hold_in_place(): void
    {
        $this->confirm();
        $this->lesson($this->member, '2026-12-22', '09:00:00');
        DB::table('StudentClass')->where('ID', $this->member->ID)->update(['SessionCount' => 1]);
        $this->recount();
        $before = $this->state();
        $this->assertSame('course_count_would_not_drop', $this->keepOne()->assertOk()->json('refusals.0.reason'));
        $this->keepOne(['dry_run' => false])->assertStatus(422);
        $this->assertSame($before, $this->state());
    }

    /** The undo takes back this one lesson only, also when the plan and the course were used meanwhile. */
    public function test_the_undo_moves_one_lesson_and_refuses_counts_that_drifted_since(): void
    {
        $this->absentButCharged();
        $this->recount();
        $returned = $this->confirm();
        $this->lessonsCharged(2);
        [$planUsed] = $this->used();
        [$used, $left, $minutes] = $this->courseCounts();
        $course = fn (array $change) => fn () => DB::table('StudentClass')->where('ID', $this->member->ID)->update($change);
        $plan = fn (array $change) => fn () => DB::table('course_packages')->where('id', $this->plan->id)->update($change);
        foreach ([
            ['plan_count_differs', $plan(['used_sessions' => $planUsed - 1])],
            ['plan_count_differs', $plan(['remaining_sessions' => 7])],
            ['course_count_differs', $course(['UsedSessions' => $used + 2, 'RemainingSessions' => $left - 2])],
            ['course_count_differs', $course(['RemainingSessions' => $left - 1])],
            ['course_count_differs', $course(['RemainingMinutes' => $minutes - 20])],
        ] as $i => [$code, $change]) {
            DB::beginTransaction();
            $change();
            $before = $this->state();
            $this->assertSame($code, $this->refusal($this->undo($returned, false)), "case {$i}");
            $this->undo($returned)->assertStatus(422);
            $this->assertSame($before, $this->state(), "case {$i}");
            DB::rollBack();
        }
        $this->undo($returned)->assertOk();
        $this->assertSame([$planUsed + 1, $used + 1], $this->used());
        $this->assertSame([$used + 1, $left - 1, $minutes - 120, 960], $this->courseCounts());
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
            ['contract_settled', $contract(['closed_reason' => 'completed'])],
            ['plan_closed', $plan(['stop' => 1])],
            ['plan_closed', $plan(['enabled' => 0])],
            ['plan_closed', $plan(['closed_reason' => 'completed'])],
            ['plan_not_lesson_count', $plan(['billing_mode' => 'date'])],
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

    /** A machine may ask for a preview. The sole writer is the normal executor after a separate decision. */
    public function test_a_plan_only_debit_returns_once_with_a_reviewed_preview_and_the_original_undo(): void
    {
        [$service, $request, $actor] = $this->requestReturn();
        $before = $this->state();
        $this->assertSame([2, 1], $this->used());
        $preview = $service->runDryRun($request, $actor, null, 'pop_machine', [$this->campus->id]);
        $this->assertSame('succeeded', $preview['result']);
        $this->assertSame([2, 1], [$preview['plan']['before']['plan']['used'], $preview['plan']['after']['plan']['used']]);
        $this->assertArrayNotHasKey('preview_token', $preview['plan']);
        $this->assertSame($before, $this->state());
        $this->assertFalse(\App\Operations\Inapp\InappStandingPolicy::governs(app(\App\Operations\PopOperationCatalog::class)->operation('return-cancelled-plan-debit')));
        $sha = str_repeat('a', 40);
        $token = $service->approve($request, 'founder-go-return-test', 'user:'.$this->hq->id, 'super_admin', $sha, $this->hq->id, [], 15)['token'];
        $execute = fn () => $service->run($request, 'execute', $token, $sha, 'pop-pi-local');
        $result = $execute();
        $this->assertSame('succeeded', $result['result']);
        $this->assertSame([1, 1], $this->used());
        $this->assertSame($result['execution_id'], $execute()['execution_id']);
        $this->assertSame('succeeded', $service->run($request, 'verify', $token, $sha, 'pop-pi-local')['result']);
        $this->assertSame([1, 1], $this->used());
        $this->assertSame('rolled_back', $service->run($request, 'rollback', $token, $sha, 'pop-pi-local')['result']);
        $this->assertSame($before, $this->state());
    }

    public function test_normal_local_executor_verifies_once_and_only_undoes_by_request(): void
    {
        [$service, $id, $actor] = $this->requestReturn();
        $before = $this->state();
        self::assertSame('succeeded', $service->runDryRun($id, $actor, null, 'pop_machine', [$this->campus->id])['result']);
        $sha = str_repeat('a', 40);
        $manifest = tempnam(sys_get_temp_dir(), 'debit-deployed-');
        try {
            file_put_contents($manifest, json_encode(['backend_sha' => $sha]));
            $local = new \App\Operations\PopOperationService(app(\App\Operations\PopOperationCatalog::class), null, $manifest);
            self::assertSame('idle', $local->runApprovedLocally()['status']);
            $service->approve($id, 'founder-go-return-test', 'user:'.$this->hq->id, 'super_admin', $sha, $this->hq->id);
            $receipt = $local->runApprovedLocally();
            self::assertSame(['verify', 'succeeded'], [$receipt['phase'], $receipt['status']]);
            self::assertSame([1, 1], $this->used());
            self::assertSame('idle', $local->runApprovedLocally()['status']);
            self::assertSame('rolled_back', $local->runApprovedLocally($id, 'rollback')['status']);
            self::assertSame('skipped', $local->runApprovedLocally($id, 'rollback')['status']);
            self::assertSame($before, $this->state());
        } finally {
            @unlink($manifest);
        }
    }

    /** #6913: head office sees which lesson and which numbers before it approves, and reading changes nothing. */
    public function test_head_office_reviews_the_waiting_return_on_the_report_and_approves_it(): void
    {
        [$service, $id, $actor] = $this->requestReturn();
        $manifest = tempnam(sys_get_temp_dir(), 'debit-deployed-');
        try {
            file_put_contents($manifest, json_encode(['backend_sha' => str_repeat('a', 40)]));
            $local = new \App\Operations\PopOperationService(app(\App\Operations\PopOperationCatalog::class), null, $manifest);
            $this->app->instance(\App\Operations\PopOperationService::class, $local);
            $read = fn () => $this->getJson('/api/v1/pop/operations/inapp-logged-reviews/'.$this->bugId)->assertOk();
            $read()->assertJsonPath('data', null);
            $service->runDryRun($id, $actor, null, 'pop_machine', [$this->campus->id]);
            $before = $this->state();
            $case = $read()->json('data');
            self::assertSame(['kind' => 'debit_return', 'state' => 'ready', 'request_id' => $id, 'commit_sha' => str_repeat('a', 40),
                'student' => '合成學生', 'subject' => '課程', 'plan' => '合成方案',
                'lesson_date' => self::CANCELLED, 'lesson_start' => '19:00', 'lesson_end' => '21:00',
                'before' => ['used' => 2, 'remaining' => 6], 'after' => ['used' => 1, 'remaining' => 7]], $case);
            self::assertSame($before, $this->state());

            DB::table('bug_report_comments')->insert(['bug_report_id' => $this->bugId, 'author_user_id' => $this->hq->id, 'body' => '補充', 'is_internal_note' => 0, 'created_at' => now()]);
            $read()->assertExactJson(['data' => ['kind' => 'debit_return', 'state' => 'stale']]);
            DB::table('bug_report_comments')->where('bug_report_id', $this->bugId)->delete();

            $approve = '/api/v1/pop/operations/requests/'.$id.'/approvals';
            $this->postJson($approve, ['approval_reference' => 'case-test', 'commit_sha' => $case['commit_sha']])->assertStatus(409);
            $this->postJson($approve, ['approval_reference' => 'founder-go-case-test', 'commit_sha' => $case['commit_sha']])->assertOk();
            $read()->assertJsonPath('data', null);
            self::assertSame($before, $this->state(), 'approval alone changes no count');
            self::assertSame('succeeded', $local->runApprovedLocally()['status']);
            self::assertSame([1, 1], $this->used());
        } finally {
            @unlink($manifest);
        }
    }

    /** #6933: the inbox names the waiting return without simulating it, so listing reports never locks a lesson. */
    public function test_the_inbox_marks_the_waiting_return_without_running_its_preview(): void
    {
        [$service, $id, $actor] = $this->requestReturn();
        $list = fn () => $this->getJson('/api/v1/bugs?branch_id='.$this->campus->id.'&status=awaiting_approval')->assertOk();
        $list()->assertJsonPath('total', 0)->assertJsonPath('awaiting_approval_count', 0);
        $service->runDryRun($id, $actor, null, 'pop_machine', [$this->campus->id]);
        $before = $this->state();
        $simulated = 0;
        DB::listen(function ($query) use (&$simulated): void {
            if (str_starts_with(strtolower($query->sql), 'insert into `package_session_ledger`')) $simulated++;
        });
        $list()->assertJsonPath('total', 1)->assertJsonPath('awaiting_approval_count', 1)
            ->assertJsonPath('data.0.id', $this->bugId)->assertJsonPath('data.0.awaiting_approval', true);
        self::assertSame(0, $simulated);
        self::assertSame($before, $this->state());

        DB::table('pop_operation_requests')->where('id', $id)->decrement('catalog_version');
        $list()->assertJsonPath('total', 0);
        DB::table('pop_operation_requests')->where('id', $id)->increment('catalog_version');
        DB::table('bug_reports')->where('id', $this->bugId)->update(['status' => 'closed']);
        $list()->assertJsonPath('total', 0)->assertJsonPath('awaiting_approval_count', 0);
    }

    public function test_machine_can_only_request_and_preview_the_exact_return_over_http(): void
    {
        [, , , $params, $key] = $this->requestReturn();
        $before = $this->state();
        $this->flushHeaders();
        $root = '/api/v1/pop/machine/operations';
        $draft = fn (array $input) => $this->withHeader('X-POP-MACHINE-KEY', $key)->postJson($root.'/return-cancelled-plan-debit/draft',
            ['parameters' => $input, 'idempotency_key' => 'debit-http']);
        $draft($params + ['count' => 2])->assertUnprocessable();
        $draft(['lesson_id' => '1'] + $params)->assertUnprocessable();
        $id = $draft($params)->assertCreated()->json('data.id');
        $preview = $this->postJson("$root/requests/$id/dry-run")->assertOk()->assertJsonPath('data.plan.after.plan.used', 1);
        self::assertStringNotContainsString('preview_token', $preview->getContent());
        self::assertStringNotContainsString('reporter_user_id', $preview->getContent());
        self::assertSame(0, DB::table('pop_approval_events')->where('operation_id', $id)->count());
        self::assertSame($before, $this->state());
    }

    public function test_a_request_cannot_substitute_another_issue_or_another_package(): void
    {
        [$service, , $actor, $params] = $this->requestReturn();
        $before = $this->state();
        foreach (['issue_number', 'package_id', 'course_id', 'lesson_id'] as $wrong) {
            $draft = $service->createDraft('return-cancelled-plan-debit', [$wrong => $params[$wrong] + 1] + $params,
                'debit-mismatch-'.$wrong, $actor, 'pop_machine', [$this->campus->id]);
            self::assertSame('failed', $service->runDryRun($draft['id'], $actor, null, 'pop_machine', [$this->campus->id])['result']);
        }
        self::assertSame($before, $this->state());
    }

    public function test_the_campus_claim_cannot_extend_the_issued_scope(): void
    {
        [$service, , $actor, $params] = $this->requestReturn();
        $campus = $params['campus_id'] + 1;
        $this->expectException(\RuntimeException::class);
        $service->createDraft('return-cancelled-plan-debit', ['campus_id' => $campus] + $params, 'debit-wrong-campus', $actor, 'pop_machine', [$campus]);
    }

    public function test_corrected_request_cannot_use_a_standing_approval_or_a_machine_execution(): void
    {
        [$service, $id, $actor] = $this->requestReturn();
        self::assertSame('succeeded', $service->runDryRun($id, $actor, null, 'pop_machine', [$this->campus->id])['result']);
        $before = $this->state();
        $sha = str_repeat('c', 40);
        foreach ([
            fn () => $service->approve($id, 'standing-a-auto-return-123456789abc', 'user:'.$this->hq->id, 'super_admin', $sha, $this->hq->id),
            fn () => $service->approve($id, 'founder-go-return-test', $actor, 'pop_machine', $sha),
            fn () => $service->run($id, 'execute', null, $sha, $actor),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('A human approval is required.');
            } catch (\RuntimeException $denied) {
                self::assertNotEmpty($denied->getMessage());
            }
        }
        self::assertSame(0, DB::table('pop_approval_events')->where('operation_id', $id)->count());
        self::assertSame($before, $this->state());
    }

    public function test_two_ledgers_must_be_reviewed_outside_the_one_debit_request(): void
    {
        [$service, $id, $actor] = $this->requestReturn(false);
        $before = $this->state();
        $result = $service->runDryRun($id, $actor, null, 'pop_machine', [$this->campus->id]);
        self::assertSame('failed', $result['result']);
        self::assertSame($before, $this->state());
    }

    public function test_another_client_at_the_same_campus_cannot_review_the_request(): void
    {
        [$service, $id] = $this->requestReturn();
        $other = \App\Operations\Inapp\InappAgentClients::issue($this->hq, 'second', [(int) $this->campus->id]);
        $actor = \App\Operations\Inapp\InappAgentClients::actor($other['record']['id']);
        $this->expectException(\RuntimeException::class);
        $service->runDryRun($id, $actor, null, 'pop_machine', [$this->campus->id]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_preview_timeout_after_ledger_write_leaves_no_simulated_debit_return(bool $execute): void
    {
        [$service, $id, $actor] = $this->requestReturn();
        $preview = fn () => $service->runDryRun($id, $actor, null, 'pop_machine', [$this->campus->id]);
        $sha = str_repeat('b', 40);
        if ($execute) {
            self::assertSame('succeeded', $preview()['result']);
            $token = $service->approve($id, 'founder-go-return-test', 'user:'.$this->hq->id, 'super_admin', $sha, $this->hq->id, [], 15)['token'];
        }
        $before = $this->state();
        $level = DB::transactionLevel();
        $written = $injected = false;
        DB::connection()->listen(static function ($event) use (&$written, &$injected): void {
            if (!$injected && str_starts_with(strtolower($event->sql), 'insert') && str_contains($event->sql, 'package_session_ledger')) {
                $written = true;
            }
        });
        DB::connection()->beforeExecuting(static function (string $sql) use (&$written, &$injected): void {
            if (!$written || $injected) return;
            $injected = true;
            throw new \Illuminate\Database\QueryException('mysql', $sql, [],
                new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
        });
        $result = $execute ? $service->run($id, 'execute', $token, $sha, 'pop-pi-local') : $preview();
        self::assertTrue($injected);
        self::assertSame('failed', $result['result']);
        self::assertSame($level, DB::transactionLevel());
        self::assertSame($before, $this->state());
    }

    public static function invalidReturns(): array
    {
        return [['description'], ['closed'], ['revoked'], ['attendance'], ['receipt'], ['approval expiry']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidReturns')]
    public function test_a_changed_source_or_a_missing_receipt_cannot_commit_a_return(string $change): void
    {
        [$service, $id, $actor] = $this->requestReturn();
        self::assertSame('succeeded', $service->runDryRun($id, $actor, null, 'pop_machine', [$this->campus->id])['result']);
        $sha = str_repeat('b', 40);
        $token = $service->approve($id, 'founder-go-return-test', 'user:'.$this->hq->id, 'super_admin', $sha, $this->hq->id, [], 15)['token'];
        $report = DB::table('bug_reports')->where('id', $this->bugId);
        $injected = false;
        if ($change === 'description') $report->update(['description' => '合成補充']);
        if ($change === 'closed') $report->update(['status' => 'closed']);
        if ($change === 'revoked') \App\Operations\Inapp\InappAgentClients::revoke((int) substr($actor, strrpos($actor, ':') + 1));
        if ($change === 'attendance') $this->signIn($this->cancelled);
        if ($change === 'approval expiry') {
            DB::connection()->beforeExecuting(static function (string $sql) use (&$injected): void {
                if ($injected || !str_starts_with(strtolower($sql), 'insert') || !str_contains($sql, 'security_audit_events')) return;
                $injected = true;
                Carbon::setTestNow(now()->addMinutes(16));
            });
        }
        if ($change === 'receipt') {
            DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use (&$injected): void {
                if ($injected || !str_starts_with(strtolower($sql), 'insert') || !str_contains($sql, 'pop_execution_records')
                    || !in_array('execute', $bindings, true)) return;
                $injected = true;
                throw new \Illuminate\Database\QueryException('mysql', $sql, [],
                    new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
            });
        }
        $before = $this->state();
        self::assertSame('failed', $service->run($id, 'execute', $token, $sha, 'pop-pi-local')['result']);
        self::assertSame(in_array($change, ['receipt', 'approval expiry'], true), $injected);
        self::assertSame($before, $this->state());
        self::assertFalse(DB::table('security_audit_events')->where('event_type', 'cancelled_debit.returned')->exists());
    }

    /** @return array{\App\Operations\PopOperationService, string, string, array<string,int>, string} */
    private function requestReturn(bool $planOnly = true): array
    {
        if ($planOnly) {
            DB::table('session_deduction_ledger')->where('class_session_id', $this->cancelled->id)->delete();
            $this->recount();
        }
        DB::table('bug_reports')->where('id', $this->bugId)->update(['status' => 'in_progress']);
        config(['pop_inapp.github_repo' => 'test/project']);
        \Illuminate\Support\Facades\Http::fake(['*/issues/42' => \Illuminate\Support\Facades\Http::response([
            'number' => 42, 'state' => 'open', 'user' => ['login' => 'test'],
            'repository_url' => 'https://api.github.com/repos/test/project',
            'body' => 'SourceRef: alltrue:bug_report:'.$this->bugId,
        ]), '*' => \Illuminate\Support\Facades\Http::response([])]);
        $issuer = $this->user('S');
        $client = \App\Operations\Inapp\InappAgentClients::issue($issuer, 'fixture', [(int) $this->campus->id]);
        $actor = \App\Operations\Inapp\InappAgentClients::actor($client['record']['id']);
        $service = app(\App\Operations\PopOperationService::class);
        $params = ['campus_id' => (int) $this->campus->id, 'bug_id' => $this->bugId, 'issue_number' => 42,
            'lesson_id' => (int) $this->cancelled->id, 'course_id' => (int) $this->member->ID, 'package_id' => (int) $this->plan->id];
        $req = $service->createDraft('return-cancelled-plan-debit', $params, 'debit-request-test', $actor, 'pop_machine', [$this->campus->id]);
        return [$service, $req['id'], $actor, $params, $client['key']];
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

    /** @return list<int> lessons used and left, minutes left and bought, as stored on the course */
    private function courseCounts(): array
    {
        $row = DB::table('StudentClass')->where('ID', $this->member->ID)->first();

        return [(int) $row->UsedSessions, (int) $row->RemainingSessions, (int) $row->RemainingMinutes, (int) $row->PurchasedMinutes];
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
