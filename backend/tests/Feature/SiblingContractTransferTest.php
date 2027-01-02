<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\SiblingContractTransfer;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Billing\ContractMoneyVerdict;
use App\Services\Billing\SiblingContractTransferService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** In-app #412 / #4153: remaining sessions to a sibling, pro-rata of what was actually paid. */
class SiblingContractTransferTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-09-30 10:00:00', 'Asia/Taipei'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_split_is_exact_and_rounds_half_up(): void
    {
        $this->assertSame(['kept' => 6000, 'moved' => 6000], SiblingContractTransferService::split(12000, 8, 4));
        $this->assertSame(['kept' => 6667, 'moved' => 3333], SiblingContractTransferService::split(10000, 3, 1));
        $this->assertSame(['kept' => 3, 'moved' => 2], SiblingContractTransferService::split(5, 2, 1)); // 2.5 -> 3 kept
        foreach ([1, 7, 99, 1000, 12345] as $paid) {
            for ($n = 2; $n <= 12; $n++) {
                for ($moving = 1; $moving <= $n; $moving++) {
                    $s = SiblingContractTransferService::split($paid, $n, $moving);
                    $this->assertSame($paid, $s['kept'] + $s['moved']); // never creates or loses value
                    $this->assertSame((int) round($paid * ($n - $moving) / $n, 0, PHP_ROUND_HALF_UP), $s['kept']);
                    $this->assertGreaterThanOrEqual(0, $s['moved']);
                    if ($moving === $n) {
                        $this->assertSame(['kept' => 0, 'moved' => $paid], $s);
                    }
                }
            }
        }
    }

    public function test_preview_returns_plan_and_writes_nothing(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $this->transfer($token, $src, $sibling, ['preview' => true])->assertOk()
            ->assertJsonPath('plan.remaining_sessions', 4)->assertJsonPath('plan.moved_sessions', 4)
            ->assertJsonPath('plan.paid_amount', 12000)->assertJsonPath('plan.amount', 6000)
            ->assertJsonPath('plan.source_keeps_amount', 6000)->assertJsonPath('plan.family_link', true);

        $this->assertSame(0, SiblingContractTransfer::count());
        $this->assertSame(0, Payment::whereIn('Method', ['transfer_out', 'transfer_in'])->count());
        $this->assertSame(8, (int) $src->fresh()->SessionCount);
        $this->assertSame(0, StudentClass::where('StudentID', $sibling->id)->count());
    }

    public function test_transfer_moves_remaining_sessions_and_keeps_ledger_and_payment_pair_consistent(): void
    {
        [$token, $src, $sibling, $invoice] = $this->setUpFamily();
        $res = $this->transfer($token, $src, $sibling)->assertCreated()
            ->assertJsonPath('replayed', false)->assertJsonPath('transfer.amount', 6000)->assertJsonPath('transfer.moved_sessions', 4);
        $newId = (int) $res->json('transfer.target_course_id');

        $new = StudentClass::find($newId);
        $this->assertSame([$sibling->id, 4, 6000, 1, 'manual_occurrence'], [(int) $new->StudentID, (int) $new->SessionCount, (int) $new->Charge, (int) $new->Paid, $new->scheduling_policy]);
        $this->assertSame([4, 6000], [(int) $src->fresh()->SessionCount, (int) $src->fresh()->Charge]);
        // The four unmarked future lessons left with the sessions; the four attended ones stay.
        $this->assertSame(4, DB::table('ClassSession')->where('StudentClassID', $src->ID)->where('Status', 'attended')->count());
        $this->assertSame(0, DB::table('ClassSession')->where('StudentClassID', $src->ID)->where('Status', 'scheduled')->count());

        $srcInv = Invoice::find($invoice->id);
        $newInv = Invoice::where('StudentClassID', $newId)->first();
        $this->assertSame([6000, 6000], [(int) $srcInv->TotalAmount, (int) $srcInv->PaidAmount]);
        $this->assertSame([6000, 6000, 'paid', $sibling->id], [(int) $newInv->TotalAmount, (int) $newInv->PaidAmount, $newInv->Status, (int) $newInv->StudentID]);
        $this->assertSame(6000, (int) InvoiceItem::where('InvoiceID', $newInv->id)->sum('Amount'));
        $out = Payment::where('InvoiceID', $srcInv->id)->where('Method', 'transfer_out')->first();
        $in = Payment::where('InvoiceID', $newInv->id)->where('Method', 'transfer_in')->first();
        $this->assertSame([-6000, 6000], [(int) $out->Amount, (int) $in->Amount]);
        // The original receipt is untouched and every ledger nets to its contract; the pair nets to zero.
        $this->assertSame(12000, (int) Payment::where('Method', 'cash')->sum('Amount'));
        $this->assertSame(6000, (int) Payment::where('InvoiceID', $srcInv->id)->sum('Amount'));
        $this->assertSame(6000, (int) Payment::where('InvoiceID', $newInv->id)->sum('Amount'));
        $this->assertSame(0, (int) Payment::whereIn('Method', ['transfer_out', 'transfer_in'])->sum('Amount'));

        $link = SiblingContractTransfer::first();
        $this->assertSame([$src->ID, $newId, $src->StudentID, $sibling->id, 8, 4, 12000, 6000, (int) $out->id, (int) $in->id, 1],
            [(int) $link->source_student_class_id, (int) $link->target_student_class_id, (int) $link->source_student_id, (int) $link->target_student_id,
                (int) $link->purchased_sessions, (int) $link->moved_sessions, (int) $link->paid_amount, (int) $link->amount,
                (int) $link->transfer_out_payment_id, (int) $link->transfer_in_payment_id, (int) $link->campus_id]);
        $this->assertNotSame(0, (int) $link->created_by);
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'student_class.sibling_transfer']);

        $verdict = app(ContractMoneyVerdict::class);
        foreach ([$src->fresh(), $new] as $course) {
            $v = $verdict->forCourse($course);
            $this->assertSame(['paid', 6000, 0], [$v->status, $v->applied, $v->outstanding]);
        }
    }

    public function test_partial_move_and_rounding_split_the_paid_amount_exactly(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $this->transfer($token, $src, $sibling, ['sessions' => 2])->assertCreated()->assertJsonPath('transfer.amount', 3000);
        $this->assertSame([6, 9000], [(int) $src->fresh()->SessionCount, (int) $src->fresh()->Charge]);

        // 3 sessions at 3333.33 = 10000 paid; moving 1 of the 2 remaining keeps 6667 and moves 3333.
        [$token2, $src2, $sibling2] = $this->setUpFamily(count: 3, used: 1, charge: 10000, rate: 3333.33);
        $this->transfer($token2, $src2, $sibling2, ['sessions' => 1])->assertCreated()->assertJsonPath('transfer.amount', 3333);
        $this->assertSame(6667, (int) Invoice::where('StudentClassID', $src2->ID)->value('PaidAmount'));
        $this->assertSame(0, (int) Payment::whereIn('Method', ['transfer_out', 'transfer_in'])->sum('Amount'));
    }

    public function test_paused_source_can_be_transferred(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $src->forceFill(['Stop' => 1])->save();
        $this->transfer($token, $src, $sibling)->assertCreated();
        $this->assertSame(1, (int) $src->fresh()->Stop);
    }

    public function test_whole_unattended_contract_transfers_all_sessions_and_closes_source(): void
    {
        [$token, $src, $sibling, $invoice] = $this->setUpFamily(count: 8, used: 0, charge: 12000, rate: 1500);
        $this->transfer($token, $src, $sibling, ['preview' => true])->assertOk()
            ->assertJsonPath('plan.remaining_sessions', 8)
            ->assertJsonPath('plan.moved_sessions', 8)
            ->assertJsonPath('plan.paid_amount', 12000)
            ->assertJsonPath('plan.amount', 12000)
            ->assertJsonPath('plan.source_keeps_amount', 0);

        $res = $this->transfer($token, $src, $sibling)->assertCreated()
            ->assertJsonPath('replayed', false)
            ->assertJsonPath('transfer.moved_sessions', 8)
            ->assertJsonPath('transfer.amount', 12000);
        $newId = (int) $res->json('transfer.target_course_id');

        $fresh = $src->fresh();
        $this->assertSame([0, 0, 0, 1, 'completed'], [
            (int) $fresh->SessionCount, (int) $fresh->Charge, (int) $fresh->Pay, (int) $fresh->Stop, (string) $fresh->closed_reason,
        ]);
        $this->assertSame(0, DB::table('ClassSession')->where('StudentClassID', $src->ID)->where('Status', 'scheduled')->count());

        $srcInv = Invoice::find($invoice->id);
        $newInv = Invoice::where('StudentClassID', $newId)->first();
        $this->assertSame([0, 0], [(int) $srcInv->TotalAmount, (int) $srcInv->PaidAmount]);
        $this->assertSame(0, (int) InvoiceItem::where('InvoiceID', $srcInv->id)->sum('Amount'));
        $this->assertSame([12000, 12000, 'paid', $sibling->id], [
            (int) $newInv->TotalAmount, (int) $newInv->PaidAmount, $newInv->Status, (int) $newInv->StudentID,
        ]);
        $this->assertSame(0, (int) Payment::whereIn('Method', ['transfer_out', 'transfer_in'])->sum('Amount'));

        $new = StudentClass::find($newId);
        $this->assertSame([$sibling->id, 8, 8, 12000, 1], [
            (int) $new->StudentID, (int) $new->SessionCount, (int) $new->RemainingSessions, (int) $new->Charge, (int) $new->Paid,
        ]);

        // Canonical verdict & super_admin lookup must read the emptied transferred source as settled, NOT review_required (需核對).
        $verdict = app(ContractMoneyVerdict::class);
        $srcVerdict = $verdict->forCourse($fresh);
        $this->assertSame(['paid', 0, 0, 0, 0], [$srcVerdict->status, $srcVerdict->owed, $srcVerdict->applied, $srcVerdict->outstanding, $srcVerdict->overpaid]);
        $newVerdict = $verdict->forCourse($new);
        $this->assertSame(['paid', 12000, 12000, 0, 0], [$newVerdict->status, $newVerdict->owed, $newVerdict->applied, $newVerdict->outstanding, $newVerdict->overpaid]);

        $superAdminToken = $this->token('S', 1);
        $lookup = $this->withHeaders(['Authorization' => "Bearer {$superAdminToken}"])
            ->getJson("/api/v1/admin/student-classes/lookup?ids={$src->ID},{$newId}")->assertOk();
        $rows = collect($lookup->json('data'))->keyBy('id');
        $this->assertSame('已收', $rows[$src->ID]['money_note']);
        $this->assertStringNotContainsString('需核對', (string) $rows[$src->ID]['money_note']);
        $this->assertSame('已收', $rows[$newId]['money_note']);

        // General director course list must also read the emptied full-transferred source as paid with legacy_paid_flag_only=false.
        $list = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/student-classes?campus_id=1&student_id={$src->StudentID}")->assertOk()->json();
        $srcRow = collect($list['data'] ?? $list)->firstWhere('ID', $src->ID);
        $this->assertNotNull($srcRow);
        $this->assertSame('paid', $srcRow['payment_status']);
        $this->assertFalse($srcRow['legacy_paid_flag_only']);
        $this->assertSame('paid', $srcRow['billing_verdict']['status'] ?? null);

        // Closed emptied source cannot be transferred again.
        $this->transfer($token, $src, $sibling)->assertStatus(409)->assertJsonPath('code', 'sibling_transfer_already_done');
    }

    public function test_unexplained_zero_value_completed_contract_still_requires_review_and_extra_payment_reopens_transferred_source(): void
    {
        // Unexplained NT$0 completed contract (positive Rate, zero Charge/SessionCount/Invoice, NO transfer_out proof) must stay review_required.
        [$token, $src, $sibling, $invoice] = $this->setUpFamily(count: 8, used: 0, charge: 12000, rate: 1500);
        $unexplained = StudentClass::create([
            'StudentID' => $src->StudentID, 'GradeID' => 1, 'SubjectID' => (int) $src->SubjectID, 'TeacherID' => (int) $src->TeacherID,
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-09-02', 'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0, 'Paid' => 1,
            'Rate' => 1500, 'rate_unit' => 'session', 'MDate' => now(), 'Stop' => 1, 'closed_reason' => 'completed',
            'ScheduleMode' => 'count', 'SessionCount' => 0, 'SessionDuration' => 120, 'RemainingSessions' => 0, 'UsedSessions' => 0,
            'ClassType' => 'one_on_one',
        ]);
        Invoice::create(['StudentID' => $src->StudentID, 'StudentClassID' => $unexplained->ID, 'IssueDate' => '2026-09-01',
            'TotalAmount' => 0, 'PaidAmount' => 0, 'Status' => 'paid', 'Note' => '']);

        $verdict = app(ContractMoneyVerdict::class);
        $this->assertSame('review_required', $verdict->forCourse($unexplained->fresh())->status);

        $superAdminToken = $this->token('S', 1);
        $lookup = $this->withHeaders(['Authorization' => "Bearer {$superAdminToken}"])
            ->getJson("/api/v1/admin/student-classes/lookup?ids={$unexplained->ID}")->assertOk();
        $this->assertSame('需核對', $lookup->json('data.0.money_note'));

        // General course list must still flag the unexplained zero-value contract (legacy_paid_flag_only=true & review_required).
        $listBefore = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/student-classes?campus_id=1&student_id={$src->StudentID}")->assertOk()->json();
        $unexplainedRow = collect($listBefore['data'] ?? $listBefore)->firstWhere('ID', $unexplained->ID);
        $this->assertNotNull($unexplainedRow);
        $this->assertSame('review_required', $unexplainedRow['billing_verdict']['status'] ?? null);
        $this->assertTrue($unexplainedRow['legacy_paid_flag_only']);

        // A cleanly transferred-out source flips back to review_required if an unexplained extra payment appears later.
        $this->transfer($token, $src, $sibling)->assertCreated();
        $this->assertSame('paid', $verdict->forCourse($src->fresh())->status);
        DB::table('Payment')->insert(['InvoiceID' => $invoice->id, 'Amount' => 500, 'PaidAt' => '2026-09-30', 'Method' => 'cash', 'Note' => '']);
        $this->assertSame('review_required', $verdict->forCourse($src->fresh())->status);
        $listAfter = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/student-classes?campus_id=1&student_id={$src->StudentID}")->assertOk()->json();
        $reopenedRow = collect($listAfter['data'] ?? $listAfter)->firstWhere('ID', $src->ID);
        $this->assertNotNull($reopenedRow);
        $this->assertSame('review_required', $reopenedRow['billing_verdict']['status'] ?? null);
    }

    public function test_paused_unattended_contract_full_transfer_closes_source_and_withholds_all_lessons(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily(count: 6, used: 0, charge: 9000, rate: 1500);
        $this->pause($token, $src, 'pause')->assertOk()->assertJsonPath('cancelled_count', 6);
        $this->transfer($token, $src, $sibling)->assertCreated()
            ->assertJsonPath('transfer.moved_sessions', 6)
            ->assertJsonPath('transfer.amount', 9000);

        $fresh = $src->fresh();
        $this->assertSame([0, 0, 1, 'completed'], [
            (int) $fresh->SessionCount, (int) $fresh->Charge, (int) $fresh->Stop, (string) $fresh->closed_reason,
        ]);
        $this->assertSame(0, DB::table('ClassSession')->where('StudentClassID', $src->ID)->where('Status', 'scheduled')->count());
    }

    public function test_resume_after_a_transfer_restores_only_the_lessons_still_owned(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $this->pause($token, $src, 'pause')->assertOk()->assertJsonPath('cancelled_count', 4);
        $this->transfer($token, $src, $sibling, ['sessions' => 3])->assertCreated();
        $this->pause($token, $src, 'resume')->assertOk()->assertJsonPath('withheld_count', 3);

        $this->assertSame(1, DB::table('ClassSession')->where('StudentClassID', $src->ID)->where('Status', 'scheduled')->count());
    }

    public function test_a_lesson_paused_after_it_started_blocks_the_transfer_until_resolved(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        Carbon::setTestNow(Carbon::parse('2026-09-30 23:10:00', 'Asia/Taipei'));
        $this->pause($token, $src, 'pause')->assertOk();
        foreach ([['preview' => true], []] as $extra) {
            $this->transfer($token, $src, $sibling, $extra)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_unmarked_sessions');
        }
        $this->assertSame(0, SiblingContractTransfer::count());

        // The way out named in the message: resume, settle that lesson, transfer.
        $this->pause($token, $src, 'resume')->assertOk();
        DB::table('ClassSession')->where('StudentClassID', $src->ID)->where('SessionDate', '2026-09-30')->update(['Status' => 'cancelled']);
        $this->transfer($token, $src, $sibling)->assertCreated();
    }

    public function test_a_lesson_that_ended_today_stays_unknown_through_resume_until_marked(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        Carbon::setTestNow(Carbon::parse('2026-09-30 23:59:30', 'Asia/Taipei'));
        $this->pause($token, $src, 'pause')->assertOk();
        $this->pause($token, $src, 'resume')->assertOk();
        $today = DB::table('ClassSession')->where('StudentClassID', $src->ID)->where('SessionDate', '2026-09-30');
        $this->assertSame('scheduled', $today->value('Status'));

        foreach ([['preview' => true], []] as $extra) {
            $this->transfer($token, $src, $sibling, $extra)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_unmarked_sessions');
        }
        $this->assertSame(0, SiblingContractTransfer::count());

        $today->update(['Status' => 'cancelled', 'Note' => '']);
        $this->transfer($token, $src, $sibling)->assertCreated();
    }

    private function pause(string $token, StudentClass $src, string $action)
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/student-classes/{$src->ID}/pause", ['action' => $action]);
    }

    public function test_refuses_cross_campus_stopped_and_over_remaining_without_writing(): void
    {
        [$token, $src, , , $stranger] = $this->setUpFamily(withStranger: true);
        $this->transfer($token, $src, $stranger)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_cross_campus');

        [$token, $src, $sibling] = $this->setUpFamily();
        $this->transfer($token, $src, $sibling, ['sessions' => 5])->assertStatus(422)
            ->assertJsonPath('code', 'sibling_transfer_over_remaining')->assertJsonPath('remaining_sessions', 4);
        $src->forceFill(['Stop' => 0, 'closed_reason' => 'usage_settled'])->save();
        $this->transfer($token, $src, $sibling)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_source_closed');

        $this->assertSame(0, SiblingContractTransfer::count());
        $this->assertSame(0, Payment::whereIn('Method', ['transfer_out', 'transfer_in'])->count());
        $this->assertSame(8, (int) $src->fresh()->SessionCount);
    }

    public function test_refuses_plain_scope_violations_and_a_missing_family_link(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily(familyLink: false);
        $this->transfer($token, $src, $sibling)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_no_family_link');
        $this->transfer($token, $src, $sibling, ['preview' => true])->assertOk()->assertJsonPath('plan.family_link', false);
        $this->transfer($token, $src, $sibling, ['acknowledge_no_family_link' => true])->assertCreated();

        [$token, $src, $sibling] = $this->setUpFamily();
        $this->transfer($token, $src, $src->student)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_bad_target');
        $src->forceFill(['Disconunt' => 500])->save();
        $this->transfer($token, $src, $sibling)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_paid_not_simple');
        $src->forceFill(['Disconunt' => 0, 'PackageID' => 7])->save();
        $this->transfer($token, $src, $sibling)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_package_forbidden');
        $src->forceFill(['PackageID' => null, 'deduction_basis' => 'actual_duration'])->save();
        $this->transfer($token, $src, $sibling)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_actual_duration');
        $src->forceFill(['deduction_basis' => 'fixed_session'])->save();
        Payment::create(['InvoiceID' => Invoice::where('StudentClassID', $src->ID)->value('id'), 'Amount' => -100, 'PaidAt' => '2026-09-05', 'Method' => 'void', 'Note' => '']);
        $this->transfer($token, $src, $sibling)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_paid_not_simple');

        // Codex P2: a split invoice with two lines would misstate its items; P1: a makeup deducted by real minutes.
        [$token, $multi, $sibling, $multiInvoice] = $this->setUpFamily();
        InvoiceItem::create(['InvoiceID' => $multiInvoice->id, 'StudentClassID' => $multi->ID, 'Description' => '第二行', 'Amount' => 0]);
        $this->transfer($token, $multi, $sibling)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_paid_not_simple');

        [$token, $makeup, $sibling] = $this->setUpFamily();
        $sessionId = (int) DB::table('ClassSession')->where('StudentClassID', $makeup->ID)->where('Status', 'attended')->value('id');
        DB::table('session_deduction_ledger')->insert(['student_class_id' => $makeup->ID, 'class_session_id' => $sessionId,
            'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 240, 'created_at' => now(), 'updated_at' => now()]);
        $this->transfer($token, $makeup, $sibling)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_usage_unclear');
        $this->transfer($token, $makeup, $sibling, ['target_student_id' => 999999])->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_bad_target');

        [$token, $unpaid, $sibling] = $this->setUpFamily(paid: false);
        $this->transfer($token, $unpaid, $sibling)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_paid_not_simple');
    }

    public function test_retry_with_the_same_key_replays_and_one_source_transfers_once(): void
    {
        [$token, $src, $sibling, , , $other] = $this->setUpFamily(withOtherSibling: true);
        $first = $this->transfer($token, $src, $sibling, ['idempotency_key' => 'key-aaaaaaaa'])->assertCreated();
        $again = $this->transfer($token, $src, $sibling, ['idempotency_key' => 'key-aaaaaaaa'])->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame($first->json('transfer.id'), $again->json('transfer.id'));
        $this->assertSame(1, SiblingContractTransfer::count());
        $this->assertSame(1, StudentClass::where('StudentID', $sibling->id)->count());
        $this->assertSame(2, Payment::whereIn('Method', ['transfer_out', 'transfer_in'])->count());

        $this->transfer($token, $src, $other, ['idempotency_key' => 'key-aaaaaaaa'])->assertStatus(409)->assertJsonPath('code', 'sibling_transfer_key_reused');
        $this->transfer($token, $src, $other, ['idempotency_key' => 'key-bbbbbbbb'])->assertStatus(409)->assertJsonPath('code', 'sibling_transfer_already_done');
        $this->assertSame(1, SiblingContractTransfer::count());
        $this->assertSame(0, StudentClass::where('StudentID', $other->id)->count());
    }

    public function test_the_same_client_key_on_two_contracts_never_collides(): void
    {
        [$token, $a, $sibA] = $this->setUpFamily();
        [, $b, $sibB] = $this->setUpFamily();
        $this->transfer($token, $a, $sibA, ['idempotency_key' => 'shared-key-1'])->assertCreated();
        $this->transfer($token, $b, $sibB, ['idempotency_key' => 'shared-key-1'])->assertCreated()->assertJsonPath('replayed', false);
        $this->assertSame(2, SiblingContractTransfer::count());
        $this->assertSame(2, SiblingContractTransfer::distinct()->count('idempotency_key'));
    }

    public function test_only_a_director_of_the_campus_may_transfer(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $this->postJson("/api/v1/student-classes/{$src->ID}/sibling-transfer", $this->body($sibling))->assertStatus(401);
        $this->transfer($this->token('T', 1), $src, $sibling)->assertStatus(403); // teacher
        $this->transfer($this->token('A', 2), $src, $sibling)->assertStatus(403); // director of another campus
        $this->assertSame(0, SiblingContractTransfer::count());
        $this->transfer($token, $src, $sibling)->assertCreated();
    }

    /** #6738: afterwards 轉課 on the sibling's contract may change subject and teacher when price = rate x lessons. */
    public function test_the_new_contract_can_change_subject_and_teacher_with_course_transfer(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $id = (int) $this->transfer($token, $src, $sibling)->assertCreated()->json('transfer.target_course_id');
        $teacher = $this->makeTeacher();

        $this->courseTransfer($token, $id, $teacher, '/preview')->assertOk()
            ->assertJsonPath('new_course.session_count', 4)->assertJsonPath('paid_transfer.transfer_amount', 6000);
        $newId = (int) $this->courseTransfer($token, $id, $teacher)->assertCreated()->json('new_course.id');

        $new = StudentClass::find($newId);
        $this->assertSame([$this->mathId(), $teacher, $sibling->id, 4, 6000, 1, 'manual_occurrence'], [(int) $new->SubjectID, (int) $new->TeacherID,
            (int) $new->StudentID, (int) $new->SessionCount, (int) $new->Charge, (int) $new->Paid, $new->scheduling_policy]);
        $shell = StudentClass::find($id);
        $this->assertSame([0, 0, 'completed'], [(int) $shell->SessionCount, (int) $shell->Charge, $shell->closed_reason]);
        $this->assertSame(0, (int) Payment::whereIn('Method', ['transfer_out', 'transfer_in'])->sum('Amount'));
        $verdict = app(ContractMoneyVerdict::class)->forCourse($new);
        $this->assertSame(['paid', 6000, 0], [$verdict->status, $verdict->applied, $verdict->outstanding]);
    }

    /** #6738: with an agreed price (paid != rate x lessons) 轉課 refuses, so the subject has to be picked in the sibling transfer. */
    public function test_an_agreed_price_blocks_course_transfer_but_the_sibling_transfer_takes_the_subject_directly(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily(charge: 10000);
        $id = (int) $this->transfer($token, $src, $sibling)->assertCreated()->json('transfer.target_course_id');
        foreach (['/preview', ''] as $suffix) {
            $this->courseTransfer($token, $id, $this->makeTeacher(), $suffix)->assertStatus(422)->assertJsonPath('code', 'transfer_paid_not_simple')
                ->assertJsonPath('message', '此課程的收款情況較特殊（有折扣或金額與堂數×單價不符），無法自動轉課，請改用帳務更正流程。');
        }

        [$token, $src, $sibling] = $this->setUpFamily(charge: 10000);
        $teacher = $this->makeTeacher();
        $pick = ['target_subject_id' => $this->mathId(), 'target_teacher_id' => $teacher];
        $seen = $this->transfer($token, $src, $sibling, $pick + ['preview' => true])->assertOk()->json('plan.preview_token');
        $id = (int) $this->transfer($token, $src, $sibling, $pick + ['preview_token' => $seen])
            ->assertCreated()->assertJsonPath('transfer.amount', 5000)->json('transfer.target_course_id');
        $new = StudentClass::find($id);
        $this->assertSame([$this->mathId(), $teacher, 4, 5000], [(int) $new->SubjectID, (int) $new->TeacherID, (int) $new->SessionCount, (int) $new->Charge]);
    }

    public function test_subject_and_teacher_default_to_the_source_and_an_override_changes_nothing_else(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $this->transfer($token, $src, $sibling, ['preview' => true])->assertOk()
            ->assertJsonPath('plan.subject_id', (int) $src->SubjectID)->assertJsonPath('plan.teacher_id', (int) $src->TeacherID);
        $kept = StudentClass::find((int) $this->transfer($token, $src, $sibling)->assertCreated()->json('transfer.target_course_id'));
        $this->assertSame([(int) $src->SubjectID, (int) $src->TeacherID], [(int) $kept->SubjectID, (int) $kept->TeacherID]);

        [$token, $src, $sibling] = $this->setUpFamily();
        $teacher = $this->makeTeacher();
        $pick = ['target_subject_id' => $this->mathId(), 'target_teacher_id' => $teacher, 'idempotency_key' => 'key-subject-1'];
        $pick['preview_token'] = $this->transfer($token, $src, $sibling, $pick + ['preview' => true])->assertOk()
            ->assertJsonPath('plan.subject_id', $this->mathId())->assertJsonPath('plan.teacher_id', $teacher)
            ->assertJsonPath('plan.subject_name', (string) DB::table('Subject')->where('id', $this->mathId())->value('Subject_Name'))
            ->assertJsonPath('plan.teacher_name', '手足老師')->assertJsonPath('plan.amount', 6000)->json('plan.preview_token');
        $this->assertSame(0, StudentClass::where('StudentID', $sibling->id)->count());

        $moved = StudentClass::find((int) $this->transfer($token, $src, $sibling, $pick)->assertCreated()->json('transfer.target_course_id'));
        $this->assertSame([$this->mathId(), $teacher], [(int) $moved->SubjectID, (int) $moved->TeacherID]);
        $same = ['SessionCount', 'Charge', 'Pay', 'Paid', 'Rate', 'SessionDuration', 'ClassType', 'scheduling_policy', 'TotalHours'];
        $this->assertSame($kept->only($same), $moved->only($same));
        $this->assertSame((int) $kept->SubjectID, (int) $src->fresh()->SubjectID); // the source keeps its own subject

        $audit = json_decode((string) DB::table('security_audit_events')->where('event_type', 'student_class.sibling_transfer')->latest('id')->value('metadata'), true);
        $this->assertSame([(int) $src->SubjectID, $this->mathId(), (int) $src->TeacherID, $teacher],
            [$audit['subject_before'], $audit['subject_after'], $audit['teacher_before'], $audit['teacher_after']]);

        // The same request replays even after the new contract was edited; any other pick is refused, also one matching the edit.
        $other = $this->makeTeacher();
        $moved->forceFill(['SubjectID' => (int) $src->SubjectID, 'TeacherID' => $other])->save();
        $this->transfer($token, $src, $sibling, $pick)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('transfer.target_course_id', (int) $moved->ID);
        $edited = ['target_subject_id' => (int) $src->SubjectID, 'target_teacher_id' => $other];
        foreach ([$edited, ['target_subject_id' => null], ['target_subject_id' => null, 'target_teacher_id' => null]] as $change) {
            $this->transfer($token, $src, $sibling, $change + $pick)->assertStatus(409)->assertJsonPath('code', 'sibling_transfer_already_done');
        }
        $this->assertSame(1, StudentClass::where('StudentID', $sibling->id)->count());
    }

    public function test_confirm_is_refused_when_the_previewed_figures_changed(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $see = fn () => (string) $this->transfer($token, $src, $sibling, ['preview' => true])->assertOk()->json('plan.preview_token');
        $refused = function (string $seen) use ($token, $src, $sibling) {
            $this->transfer($token, $src, $sibling, ['preview_token' => $seen])->assertStatus(409)->assertJsonPath('code', 'sibling_transfer_preview_stale');
            $this->assertSame(0, SiblingContractTransfer::count());
            $this->assertSame(0, StudentClass::where('StudentID', $sibling->id)->count());
        };

        // One more lesson is marked attended: "all remaining" is now 3 lessons / 4500, not the 4 / 6000 shown.
        $seen = $see();
        DB::table('ClassSession')->where('StudentClassID', $src->ID)->where('SessionDate', '2026-09-30')->update(['Status' => 'attended']);
        $refused($seen);
        // "Same as the original" was shown with the old teacher, then with the old subject.
        $seen = $see();
        $src->forceFill(['TeacherID' => $this->makeTeacher()])->save();
        $refused($seen);
        $seen = $see();
        $src->forceFill(['SubjectID' => $this->mathId()])->save();
        $refused($seen);

        $this->transfer($token, $src, $sibling, ['preview_token' => $see()])->assertCreated()
            ->assertJsonPath('transfer.moved_sessions', 3)->assertJsonPath('transfer.amount', 4500);
    }

    public function test_a_picked_subject_or_teacher_is_never_confirmed_without_the_preview(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $picks = [['target_subject_id' => $this->mathId()], ['target_teacher_id' => $this->makeTeacher()]];
        $state = fn () => array_map(fn (string $t) => json_encode(DB::table($t)->orderBy('id')->get()), ['StudentClass', 'ClassSession', 'Invoice', 'InvoiceItem', 'Payment', 'contract_sibling_transfers']);
        $seen = $this->transfer($token, $src, $sibling, $picks[0] + ['preview' => true])->assertOk()->assertJsonPath('plan.amount', 6000)->json('plan.preview_token');
        // Shown 4 lessons / 6000; now it would be 3 / 4500. Dropping the token must not get around the check.
        DB::table('ClassSession')->where('StudentClassID', $src->ID)->where('SessionDate', '2026-09-30')->update(['Status' => 'attended']);
        $before = $state();
        foreach ($picks as $pick) {
            foreach ([[], ['preview_token' => null], ['preview_token' => '']] as $missing) {
                $this->transfer($token, $src, $sibling, $pick + $missing)->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_preview_required');
            }
        }
        $this->transfer($token, $src, $sibling, $picks[0] + ['preview_token' => $seen])->assertStatus(409)->assertJsonPath('code', 'sibling_transfer_preview_stale');
        $this->assertSame($before, $state());

        // After a real transfer, a retry without the token (same or changed) is refused, never answered with the old one.
        $sent = $picks[0] + ['idempotency_key' => 'key-pick-0001'];
        $seen = $this->transfer($token, $src, $sibling, $sent + ['preview' => true])->assertOk()->json('plan.preview_token');
        $this->transfer($token, $src, $sibling, $sent + ['preview_token' => $seen])->assertCreated()->assertJsonPath('transfer.amount', 4500);
        $before = $state();
        foreach ([[], ['sessions' => 1], ['reason' => '別的原因']] as $change) {
            $this->transfer($token, $src, $sibling, $change + $sent)->assertStatus(409)->assertJsonPath('code', 'sibling_transfer_already_done');
        }
        $this->assertSame($before, $state());
    }

    public function test_a_previewed_request_replays_only_when_it_is_the_same_request(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $see = fn (array $extra = []) => (string) $this->transfer($token, $src, $sibling, $extra + ['preview' => true])->assertOk()->json('plan.preview_token');
        $all = $see();
        $two = $see(['sessions' => 2]);
        $sent = ['idempotency_key' => 'key-preview-1', 'preview_token' => $all, 'reason' => '手足接課'];
        $id = $this->transfer($token, $src, $sibling, $sent)->assertCreated()->json('transfer.id');

        $this->transfer($token, $src, $sibling, $sent)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('transfer.id', $id);
        foreach ([['sessions' => 2, 'preview_token' => $two], ['sessions' => 2], ['reason' => '別的原因']] as $change) {
            $this->transfer($token, $src, $sibling, $change + $sent)->assertStatus(409)->assertJsonPath('code', 'sibling_transfer_already_done');
        }
        $this->assertSame(1, SiblingContractTransfer::count());
    }

    public function test_refuses_a_subject_or_teacher_that_is_not_of_the_campus(): void
    {
        [$token, $src, $sibling] = $this->setUpFamily();
        $foreignSubject = DB::table('Subject')->insertGetId(['School_id' => 0, 'Grade_no' => 0, 'Subject_Name' => '他校科目', 'CampusID' => 2]);
        $inactive = $this->makeTeacher();
        User::whereKey($inactive)->update(['status' => 'inactive']);
        $director = (int) AuthToken::where('token', $token)->value('user_id');
        foreach ([true, false] as $preview) {
            foreach ([$foreignSubject, 99999999] as $subject) {
                $this->transfer($token, $src, $sibling, ['target_subject_id' => $subject, 'preview' => $preview])
                    ->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_bad_subject');
            }
            foreach ([$this->makeTeacher(2), $inactive, $director, 99999999] as $teacher) {
                $this->transfer($token, $src, $sibling, ['target_teacher_id' => $teacher, 'preview' => $preview])
                    ->assertStatus(422)->assertJsonPath('code', 'sibling_transfer_bad_teacher');
            }
        }
        $this->assertSame(0, SiblingContractTransfer::count());
        $this->assertSame(0, StudentClass::where('StudentID', $sibling->id)->count());
        $this->assertSame(8, (int) $src->fresh()->SessionCount);
    }

    // ---- fixtures ----

    private function courseTransfer(string $token, int $courseId, int $teacherId, string $suffix = '')
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson("/api/v1/student-classes/{$courseId}/split-contract{$suffix}",
            ['start_date' => '2026-09-30', 'subject' => 'Math', 'teacher_id' => $teacherId, 'reason' => '手足上另一科']);
    }

    private function mathId(): int
    {
        return (int) \App\Services\FrontendSubjectIdResolver::resolve('Math');
    }

    /** #6951: the student list and this transfer must agree on who shares a parent. */
    public function test_the_student_list_names_the_same_siblings_the_transfer_accepts(): void
    {
        [$token, $src, $sibling, , $otherCampus] = $this->setUpFamily(withStranger: true);
        $own = Student::findOrFail($src->StudentID);
        $mk = fn (string $phone) => Student::create(['name' => '手足名單-' . uniqid(), 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '', 'parent_phone' => $phone]);
        $spaced = $mk(' ' . $own->parent_phone . ' ');
        [$noPhone, $stranger, $viaGuardian, $viaQr] = [$mk(''), $mk('0922000111'), $mk('0922000222'), $mk('0922000333')];
        $link = fn (Student $s, int $guardianId, string $source) => \App\Models\StudentGuardian::create(['student_id' => $s->id, 'guardian_id' => $guardianId, 'status' => 'active', 'source' => $source]);
        [$parent, $scanned] = [\App\Models\Guardian::create(['display_name' => '家長甲']), \App\Models\Guardian::create(['display_name' => '家長乙'])];
        $link($own, $parent->id, 'staff');
        $link($viaGuardian, $parent->id, 'staff');
        $link($own, $scanned->id, \App\Models\StudentGuardian::SOURCE_PAIRING_QR);
        $link($viaQr, $scanned->id, \App\Models\StudentGuardian::SOURCE_PAIRING_QR);
        $listed = fn (string $as, Student $of) => collect($this->withHeaders(['Authorization' => "Bearer {$as}"])
            ->getJson("/api/v1/students?branch_id=1&siblings_of={$of->id}&per_page=20")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$sibling->id, $spaced->id, $viaGuardian->id], $listed($token, $own));
        $this->assertSame([], $listed($token, $noPhone));
        $this->assertSame([], $listed($token, $otherCampus)); // a student of a campus this director cannot see
        foreach ([$sibling, $spaced, $viaGuardian, $noPhone, $stranger, $viaQr] as $s) {
            $this->transfer($token, $src, $s, ['preview' => true])->assertOk()
                ->assertJsonPath('plan.family_link', in_array($s->id, [$sibling->id, $spaced->id, $viaGuardian->id], true));
        }
    }

    private function transfer(string $token, StudentClass $src, Student $target, array $extra = [])
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/student-classes/{$src->ID}/sibling-transfer", array_merge($this->body($target), $extra));
    }

    private function body(Student $target): array
    {
        return ['target_student_id' => $target->id, 'reason' => '手足轉讓', 'idempotency_key' => 'key-' . uniqid()];
    }

    /** @return array{0:string, 1:StudentClass, 2:Student, 3:Invoice, 4:?Student, 5:?Student} */
    private function setUpFamily(int $count = 8, int $used = 4, int $charge = 12000, float $rate = 1500, bool $paid = true,
        bool $familyLink = true, bool $withStranger = false, bool $withOtherSibling = false): array
    {
        $phone = $familyLink ? '0911000' . random_int(100, 999) : '';
        $mk = fn (int $campus, string $parentPhone) => Student::create([
            'name' => '手足測試-' . uniqid(), 'CampusID' => $campus, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(),
            'Notify_Token' => '', 'parent_phone' => $parentPhone,
        ]);
        $student = $mk(1, $phone);
        $sibling = $mk(1, $phone);
        $src = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => (int) \App\Services\FrontendSubjectIdResolver::resolve('English'),
            'TeacherID' => $this->makeTeacher(), 'by1' => 1, 'Period' => 4, 'StartDate' => '2026-09-02', 'TotalHours' => $count * 2,
            'Charge' => $charge, 'Pay' => $paid ? $charge : 0, 'Paid' => $paid ? 1 : 0, 'PayDate' => $paid ? '2026-09-01' : null,
            'Rate' => $rate, 'rate_unit' => 'session', 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
            'SessionCount' => $count, 'SessionDuration' => 120, 'RemainingSessions' => $count - $used, 'UsedSessions' => $used,
            'ClassType' => 'one_on_one', 'week' => 3, 'time' => '13:00:00',
        ]);
        for ($i = 0; $i < $used; $i++) {
            DB::table('ClassSession')->insert(['StudentClassID' => $src->ID, 'SessionDate' => Carbon::parse('2026-09-02')->addWeeks($i)->toDateString(),
                'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'attended']);
        }
        for ($i = 0; $i < $count - $used; $i++) {
            DB::table('ClassSession')->insert(['StudentClassID' => $src->ID, 'SessionDate' => Carbon::parse('2026-09-30')->addWeeks($i)->toDateString(),
                'StartTime' => '23:00', 'EndTime' => '23:30', 'Status' => 'scheduled']);
        }
        $invoice = null;
        if ($paid) {
            $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $src->ID, 'IssueDate' => '2026-09-01',
                'TotalAmount' => $charge, 'PaidAmount' => $charge, 'Status' => 'paid', 'Note' => '']);
            InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $src->ID, 'Description' => "英文 {$count} 堂", 'Amount' => $charge]);
            Payment::create(['InvoiceID' => $invoice->id, 'Amount' => $charge, 'PaidAt' => '2026-09-01', 'Method' => 'cash', 'Note' => '']);
        }

        return [$this->token('A', 1), $src, $sibling, $invoice, $withStranger ? $mk(2, $phone) : null, $withOtherSibling ? $mk(1, $phone) : null];
    }

    private function makeTeacher(int $campusId = 1): int
    {
        $u = User::create(['LoginName' => 'sib-teacher-' . uniqid() . '@test.com', 'Name' => '手足老師', 'PSW' => 'secret', 'type' => 'T', 'phone' => '0922222222']);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $u->id, 'Admin' => 0, 'Approved' => 1]);

        return (int) $u->id;
    }

    /** type A = director (Admin=1 on the campus), T = teacher. */
    private function token(string $type, int $campusId): string
    {
        $user = User::create(['LoginName' => 'sib-' . strtolower($type) . '-' . uniqid() . '@test.com', 'Name' => '手足測試帳號', 'PSW' => 'secret', 'type' => $type, 'phone' => '0912345678']);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }
}
