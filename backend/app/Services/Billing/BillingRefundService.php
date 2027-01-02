<?php

namespace App\Services\Billing;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Models\SubjectCreditTransfer;
use App\Services\InvoiceAmountReconciliationService;
use App\Services\SessionDeductionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * #4843 / in-app #473: refund a lesson-count (堂數制) contract and end it as 已退費.
 *
 * Books balance the credit-note way: each refunded dollar is a negative Payment row (money out) AND a matching cut of the
 * invoice's TotalAmount/PaidAmount (what is owed), so InvoiceAmountReconciliationService still reads total == net applied
 * and the resolver says settled. No schema change.
 */
final class BillingRefundService
{
    public const CLOSED_REASON = 'refunded';
    private const CANCEL_NOTE = '[退費取消]';

    public function __construct(private InvoiceAmountReconciliationService $amounts)
    {
    }

    /** @return array{paid:int,used_lessons:int,rate:int|float,refundable:int,minimum_refund:int,kept_remainder:int} server-side truth; the UI shows exactly this. */
    public function preview(StudentClass $course): array
    {
        return $this->inspect($course, false)['preview'];
    }

    /**
     * Shared preview & refund calculation so both endpoints enforce the exact same refundable ceiling and
     * per-invoice overpayment floor (never offering a preview that cannot be executed).
     *
     * @return array{
     *   preview: array{paid:int,used_lessons:int,rate:int|float,refundable:int,minimum_refund:int,kept_remainder:int},
     *   rows: list<array{invoice:Invoice,netBefore:int,totalBefore:int,outstanding:int,overpaid:int}>,
     *   total_overpaid: int
     * }
     */
    private function inspect(StudentClass $course, bool $lock): array
    {
        $this->assertRefundable($course);
        $invoices = $this->invoices($course, $lock)->sortByDesc('id')->values();
        $paid = 0;
        $totalOverpaid = 0;
        $rows = [];
        foreach ($invoices as $invoice) {
            if ((int) $invoice->StudentID !== (int) $course->StudentID) {
                throw ValidationException::withMessages(['course' => '這張帳單與課程的學生不一致，不能在這裡退費，請走帳務流程。']);
            }
            $status = strtolower(trim((string) ($invoice->Status ?? '')));
            if ($status === Invoice::STATUS_ESTIMATE || ($status !== '' && !in_array($status, ['unpaid', 'partial', 'paid', 'overdue'], true))) {
                throw ValidationException::withMessages(['course' => '這門課含有預估或非正式帳單，不能在這裡退費，請先確認正式帳單再處理。']);
            }
            if (InvoiceItem::query()->where('InvoiceID', $invoice->getKey())->where('StudentClassID', '!=', $course->getKey())->exists()) {
                throw ValidationException::withMessages(['course' => '這張帳單還包含別的課程，不能在這裡退費，請走帳務流程。']);
            }
            // #6779 item #9: partially paid and overpaid invoices are refundable directly from actual net cash received.
            $row = $this->amounts->resolve($invoice, $course);
            $netBefore = (int) $row['net_applied'];
            $totalBefore = (int) $row['total_amount'];
            $outstanding = (int) $row['outstanding_amount'];
            $overpaid = max(0, $netBefore - $totalBefore);
            $paid += $netBefore;
            $totalOverpaid += $overpaid;
            $rows[] = compact('invoice', 'netBefore', 'totalBefore', 'outstanding', 'overpaid');
        }
        $unmarked = ClassSession::query()->where('StudentClassID', $course->getKey())->where('Status', 'scheduled')
            ->whereDate('SessionDate', '<=', Carbon::today()->toDateString())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('StudentSingIn')->whereColumn('StudentSingIn.ClassSessionID', 'ClassSession.id')->whereNull('StudentSingIn.VoidedAt'))
            ->get()->contains(fn (ClassSession $s) => $s->hasEnded());
        if ($unmarked) {
            throw ValidationException::withMessages(['course' => '這門課還有過去的課沒點名，請先點名再退費。']);
        }
        // #6779: same rule as 跨科轉用 — a lesson the pause cancelled after it started was maybe taught, so it is not refundable money yet.
        $unsettled = ClassSession::query()->where('StudentClassID', $course->getKey())->where('Status', 'cancelled')->get()
            ->filter(fn (ClassSession $s) => $s->pausedAfterItStarted());
        if ($unsettled->isNotEmpty()) {
            $dates = $unsettled->map(fn (ClassSession $s) => substr((string) $s->SessionDate, 0, 10))->unique()->sort()->implode('、');
            throw ValidationException::withMessages(['course' => "這門課暫停時，有 {$unsettled->count()} 堂（{$dates}）已經開始或下課，但還沒點名，不能確定有沒有上。"
                . '請先按「恢復課程」，把這些堂次點名或取消，再退費。']);
        }
        // Same lesson count the app deducts (attendance + ledger evidence); an absence without deduction is not used.
        $diag = SessionDeductionService::batchExpectedUsedSessionDiagnostics([(int) $course->getKey()])[(int) $course->getKey()] ?? [];
        if (!empty($diag['has_partial'])) {
            throw ValidationException::withMessages(['course' => '這門課有部分時數的扣堂，不能在這裡算退費，請走帳務流程。']);
        }
        $used = (int) ($diag['expected_used'] ?? 0);
        $rate = max(0.0, (float) ($course->Rate ?? 0));
        if ($used > 0 && $rate <= 0) {
            throw ValidationException::withMessages(['course' => '這門課沒有每堂單價，無法算出已上課的金額，請先到課程管理設定單價。']);
        } // keep fractions; round only the consumed value
        // FSD-2026-12-19-BATCH item 1: what a cross-subject transfer left on this course is never refunded.
        $kept = SubjectCreditTransfer::keptRemainder((int) $course->getKey());
        $refundable = max(0, $paid - (int) round($used * $rate) - $kept);
        // Mixed-invoice / overpaid guard: clearing per-invoice overpayments cannot exceed the course's refundable ceiling
        // without cross-invoice cash reallocation. Refuse in BOTH preview and refund with zero writes.
        if ($totalOverpaid > $refundable) {
            throw ValidationException::withMessages([
                'course' => "這門課有單張帳單多收款項共 {$totalOverpaid} 元，但扣除已上課金額後最多只能退 {$refundable} 元（系統不會自動跨單挪款）。請先在帳務處理多收／未繳帳單，再辦理退費。",
            ]);
        }

        return [
            'preview' => [
                'paid' => $paid,
                'used_lessons' => $used,
                'rate' => $rate == floor($rate) ? (int) $rate : $rate,
                'refundable' => $refundable,
                'minimum_refund' => $refundable > 0 ? max(1, $totalOverpaid) : 0,
                'kept_remainder' => $kept,
            ],
            'rows' => $rows,
            'total_overpaid' => $totalOverpaid,
        ];
    }

    public function refund(StudentClass $course, int $amount, string $method, string $date, string $reason, ?int $actorId): array
    {
        return DB::transaction(function () use ($course, $amount, $method, $date, $reason, $actorId): array {
            $locked = StudentClass::query()->where('ID', $course->getKey())->lockForUpdate()->firstOrFail();
            ['preview' => $p, 'rows' => $rows, 'total_overpaid' => $totalOverpaid] = $this->inspect($locked, true); // re-read under lock: never trust client numbers
            if ($amount <= 0 || $amount > $p['refundable']) {
                throw ValidationException::withMessages(['amount' => '退費金額不能超過可退金額 ' . $p['refundable'] . ' 元。']);
            }
            if ($totalOverpaid > 0 && $amount < $totalOverpaid) {
                throw ValidationException::withMessages([
                    'amount' => '本課程有多收款項 ' . $totalOverpaid . ' 元，退費金額至少需 ' . $totalOverpaid . ' 元才能一併結清溢收。',
                ]);
            }
            // Pass 1: refund each invoice's overpayment first so closing never leaves any invoice overpaid.
            // Pass 2: allocate the remaining general refund across invoices (newest first) up to each invoice's kept cash.
            $left = $amount - $totalOverpaid;
            $ids = [];
            foreach ($rows as $entry) {
                $invoice = $entry['invoice'];
                $netBefore = $entry['netBefore'];
                $totalBefore = $entry['totalBefore'];
                $outstanding = $entry['outstanding'];
                $overpaid = $entry['overpaid'];
                $regularTake = min($left, max(0, $netBefore - $overpaid));
                $left -= $regularTake;
                $take = $overpaid + $regularTake;
                $netAfter = $netBefore - $take;
                if ($take > 0) {
                    // Method 'refund' tells readers this money-out row is not a receipt void; the way paid back is kept in the note.
                    $payment = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -$take, 'PaidAt' => $date, 'Method' => 'refund',
                        'Note' => mb_substr('退費：' . ($method === 'cash' ? '現金' : '匯款') . '，' . $reason, 0, 255)]);
                    $ids[] = (int) $payment->id;
                }
                // Balance the invoice down to the kept cash (cancelling any unpaid remainder and absorbing overpaid cash into the refund).
                $newTotal = min($totalBefore, $netAfter);
                $totalDrop = $totalBefore - $newTotal;
                if ($totalDrop > 0) {
                    $unpaidDrop = min($outstanding, $totalDrop);
                    $refundLineDrop = $totalDrop - $unpaidDrop;
                    if ($refundLineDrop > 0) {
                        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $locked->getKey(), 'Description' => '退費', 'Amount' => -$refundLineDrop]);
                    }
                    if ($unpaidDrop > 0) {
                        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $locked->getKey(), 'Description' => '退費取消未繳', 'Amount' => -$unpaidDrop]);
                    }
                }
                if ($take > 0 || $totalDrop > 0) {
                    $invoice->TotalAmount = $newTotal;
                    $invoice->PaidAmount = $netAfter;
                    if ($netAfter >= $newTotal) {
                        $invoice->Status = 'paid';
                    }
                    $invoice->save();
                }
            }
            $today = Carbon::today()->toDateString();
            // A lesson already signed in (not voided) is consumed: keep its status and deduction.
            ClassSession::query()->where('StudentClassID', $locked->getKey())->where('Status', 'scheduled')
                ->whereDate('SessionDate', '>=', $today)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('StudentSingIn')->whereColumn('StudentSingIn.ClassSessionID', 'ClassSession.id')->whereNull('StudentSingIn.VoidedAt'))
                ->lockForUpdate()->get()->each(function (ClassSession $s): void {
                    $s->Status = 'cancelled';
                    $s->Note = trim(trim((string) ($s->Note ?? '')) . ' ' . self::CANCEL_NOTE);
                    $s->save();
                });
            Schedule::query()->where('student_course_id', $locked->getKey())->where('status', 'scheduled')
                ->whereDate('schedule_date', '>=', $today)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $old = ['session_count' => (int) ($locked->SessionCount ?? 0), 'charge' => (int) ($locked->Charge ?? 0)];
            // Entitlement follows what was used (like the #4846 amendment): nothing left, and the amount follows the count.
            $locked->SessionCount = $p['used_lessons'];
            $locked->UsedSessions = $p['used_lessons'];
            $locked->Charge = (int) round($p['used_lessons'] * (float) ($locked->Rate ?? 0)) + $p['kept_remainder']; // the bill keeps it too
            $locked->Stop = 1;
            $locked->EndDate = $today;
            $locked->RemainingSessions = 0;
            $locked->closed_reason = self::CLOSED_REASON;
            $locked->save();
            SecurityAuditEvent::append('student_class.refund', 'success', [
                'campus_id' => $locked->student?->CampusID, 'actor_type' => 'user', 'actor_id' => $actorId,
                'subject_type' => 'student_class', 'subject_id' => (int) $locked->getKey(),
            ], [
                'amount' => $amount, 'refundable' => $p['refundable'], 'paid' => $p['paid'], 'row_count' => count($ids),
                'old_session_count' => $old['session_count'], 'new_session_count' => $p['used_lessons'],
                'old_charge' => $old['charge'], 'new_charge' => (int) $locked->Charge,
                'method' => $method, 'reason_code' => self::CLOSED_REASON, 'reason_hash' => hash('sha256', $reason), 'outcome' => 'success',
            ], required: true); // no audit row, no refund: the transaction rolls back

            return ['message' => '已退費，這門課已結束。', 'amount' => $amount, 'payment_ids' => $ids];
        });
    }

    private function assertRefundable(StudentClass $course): void
    {
        LessonPriceChange::requireSinglePrice($course);
        if ((string) ($course->ScheduleMode ?? 'count') !== 'count') {
            throw ValidationException::withMessages(['course' => '月結課程暫不支援退費，請走帳務流程處理。']);
        }
        if ((string) $course->rate_unit === 'hour') {
            throw ValidationException::withMessages(['course' => '依時數計價的課程暫不支援退費，請走帳務流程處理。']);
        }
        if ($course->isPartOfPackage()) {
            throw ValidationException::withMessages(['course' => '共用課程包請走方案調整流程，不能單獨退費。']);
        }
        if ((string) $course->getAttribute('closed_reason') === self::CLOSED_REASON) {
            abort(409, '這門課已經退過費。');
        }
        // 暫停中的課可以退費（退費本來就會取消未來的課並結束課程）；已結案的才擋。
        if ((string) ($course->getAttribute('closed_reason') ?? '') !== '') {
            throw ValidationException::withMessages(['course' => '這門課已結案，不能退費。']);
        }
    }

    private function invoices(StudentClass $course, bool $lock)
    {
        $q = Invoice::query()->where('StudentClassID', $course->getKey())->scopes('notVoided');

        return ($lock ? $q->lockForUpdate() : $q)->with('payments')->get();
    }
}
