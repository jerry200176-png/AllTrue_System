<?php

namespace App\Services\Billing;

use App\Models\{Campus, ClassSession, Invoice, InvoiceItem, Payment, PaymentReport, Student, StudentClass, SubjectCreditTransfer};
use App\Models\Scopes\OperationalTenantScope;
use App\Services\LessonBalance;
use App\Services\SessionDeductionService;
use App\Services\SubstituteScheduleService;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Support\SessionStatus;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * In-app #535: eligibility only. No ledger/counter repair, materialization or transfer.
 * A future writer must recompute under its own locks; this hash is not authorization.
 */
final class SubjectCreditPreview
{
    public function __construct(private ContractMoneyVerdict $verdict, private SubjectCreditFunding $funding)
    {
    }

    /** @param array{target_course_id:int, sessions:int} $input @param list<int>|null $campusIds */
    public function run(StudentClass $routeCourse, array $input, ?array $campusIds): array
    {
        DB::beginTransaction();
        try {
            return $this->inspectLocked($this->lockScope($routeCourse, $input, $campusIds), $input)['response'];
        } finally {
            DB::rollBack();
        }
    }

    /** @return array{student:Student,source:StudentClass,target:StudentClass} */
    public function lockScope(StudentClass $routeCourse, array $input, ?array $campusIds, array $extraCourseIds = []): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Subject credit requires a transaction.');
        }
        $student = $this->lockAuthorizedStudent($routeCourse, $campusIds);
        $ids = array_unique([(int) $routeCourse->getKey(), (int) $input['target_course_id'], ...$extraCourseIds]);
        $courses = StudentClass::query()->where('StudentID', $student->id)
            ->whereIn('ID', $ids)
            ->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
        if (!Campus::query()->whereKey($student->CampusID)->sharedLock()->first(['id'])) {
            abort(403); // Tenant/schema reads follow ALL course mutexes, including a reversal's new batch.
        }
        $source = $courses->get((int) $routeCourse->getKey());
        $target = $courses->get((int) $input['target_course_id']);
        if (!$source || !$target || $courses->count() !== count($ids) || (int) $source->SubjectID === (int) $target->SubjectID) {
            $this->refuse('subject_credit_bad_target', '請選擇同一學生、同分校的另一科合約。');
        }
        return ['student' => $student, 'source' => $source, 'target' => $target];
    }

    /** Shared student authorization/mutex; calendar restore takes occupancy locks before exclusive course rows. */
    public function lockAuthorizedStudent(StudentClass $routeCourse, ?array $campusIds): Student
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('Subject credit requires a transaction.');
        // A tenant-scope non-locking Campus subquery could open an old RR view before this mutex.
        // The same campus filter is enforced on the current locked Student; callers check Campus with a current read.
        $student = Student::withoutGlobalScope(OperationalTenantScope::class)->whereKey($routeCourse->StudentID)->lockForUpdate()->first();
        if (!$student || ($campusIds !== null && !in_array((int) $student->CampusID, $campusIds, true))) abort(403);
        return $student;
    }

    /** @param array{student:Student,source:StudentClass,target:StudentClass} $scope */
    public function inspectLocked(array $scope, array $input): array
    {
        return $this->inspect($scope, $input, false);
    }

    /** Source evidence shared by the separate existing-target planner; grants no releases or spending authority. */
    public function inspectSourceForAllocationLocked(array $scope): array
    {
        return $this->inspect($scope, ['target_course_id' => (int) $scope['target']->ID, 'sessions' => 0], true);
    }

    private function inspect(array $scope, array $input, bool $sourceEvidenceOnly): array
    {
        ['student' => $student, 'source' => $source, 'target' => $target] = $scope;
        if ((int) $student->enable !== 1) {
            $this->refuse('subject_credit_student_inactive', '請先確認學生仍為在籍狀態。');
        }
        // #6188: the direct transfer may cross prices and lesson lengths (whole lessons on both sides only);
        // the existing-course allocation path keeps the same-unit rule.
        $this->assertUnits($source, $target, !$sourceEvidenceOnly);
        // #6778: a plain pause has already released the future lessons, so the direct transfer accepts it (what a pause left on the
        // calendar is still reserved below). Every close stays refused, and the allocation path keeps refusing any stopped source.
        $paused = !$sourceEvidenceOnly && (int) $source->Stop === 1 && (string) ($source->closed_reason ?? '') === '' && !$source->isUsageSettlementLocked();
        if (!$paused && ((int) $source->Stop !== 0 || (string) ($source->closed_reason ?? '') !== '')) {
            $left = max(0, LessonBalance::lockedContractCounts((int) $source->ID)['remaining'] ?? 0);
            $this->refuse('subject_credit_source_closed', match (true) {
                $sourceEvidenceOnly => '來源合約已停課或結案，請先核對原合約。',
                $source->isUsageSettlementLocked() => "這門課已經結清，還有 {$left} 堂沒上，不能恢復，也不能跨科轉用。有疑問請用「回報問題」通知系統管理員。",
                default => "這門課已經結案，還有 {$left} 堂沒上，不能跨科轉用。如果是按錯結束：當天由按結束的本人按「恢復課程」；隔天之後請用「回報問題」通知系統管理員。",
            });
        }

        // Lock financial and lesson evidence before the first repeatable-read projection.
        // Include indirect item links: a shared invoice must never masquerade as a plain paid contract.
        $invoices = Invoice::query()->where(function ($q) use ($source) {
            $q->where('StudentClassID', $source->ID)->orWhereHas('items', fn ($items) => $items->where('StudentClassID', $source->ID));
        })->orderBy('id')->lockForUpdate()->get();
        // #6779 item #4: clean 0-net voided bills, verified BillCorrection chains, and 1-to-1 offset receipt voids
        // no longer permanently block cross-subject credit transfers.
        $verified = $this->funding->verifyCleanInvoices($student, $source, $invoices, $sourceEvidenceOnly);
        if (isset($verified['error'])) {
            $this->refusePaid($verified['error']);
        }
        $invoice = $verified['active'];
        $voided = $verified['voided'];
        $items = $verified['items'];
        $payments = $verified['payments'];
        $correctionTransfers = $verified['correction_transfer_ids'];
        $offsetVoidIds = $verified['offset_void_ids'];
        $invoiceIds = $invoices->pluck('id')->all();
        $reports = PaymentReport::query()->where(function ($q) use ($source, $invoiceIds) {
            $q->where('StudentClassID', $source->ID)->orWhereIn('InvoiceID', $invoiceIds);
        })->orderBy('id')->lockForUpdate()->get();
        $sessions = ClassSession::query()->where('StudentClassID', $source->ID)->orderBy('id')->lockForUpdate()->get();
        $bookings = SubjectCreditState::lockBookings((int) $source->ID);
        $projected = $sessions->filter(fn ($s) => !in_array(strtolower((string) $s->Status), SessionStatus::futureReservationExclusionStatuses(), true))
            ->mapWithKeys(fn ($s) => [SubstituteScheduleService::occurrenceKey((int) $source->ID, (string) $s->SessionDate, $s->StartTime) => true]);
        foreach ($bookings as $booking) {
            if ($booking->schedule_date !== null && (!$projected->has(SubstituteScheduleService::occurrenceKey((int) $source->ID, $booking->schedule_date, $booking->start_time))
                || (int) $booking->student_id !== (int) $student->id || (int) $booking->branch_id !== (int) $student->CampusID)) {
                $this->refuse('subject_credit_projection_pending', '來源已有尚未完成堂次同步的排課，請先完成排課同步再轉用。');
            }
        }

        $known = $this->funding->knownPayments($source, $invoice, $payments, (int) $student->CampusID);
        $paid = $verified['paid'];
        $money = $this->verdict->forCourse($source);
        // A bill with no item lines (issued by 登記收款／確認入帳) is one bill for this contract just the same: the header
        // already names the source and its total is checked against the payments below (in-app #563).
        $reason = match (true) {
            $payments->isEmpty() => '這張帳單沒有收款紀錄，請先登記收款並確認入帳。',
            $payments->contains(fn ($p) => strtolower((string) $p->Method) === 'refund')
                => '這張帳單有退費紀錄，不能再跨科轉用。',
            $payments->contains(fn ($p) => !isset($known[(int) $p->id]) && !isset($correctionTransfers[(int) $p->id]) && !isset($offsetVoidIds[(int) $p->id])
                && ((int) $p->Amount <= 0
                    || in_array(strtolower((string) $p->Method), ['void', 'refund', 'transfer_in', 'transfer_out', 'transfer_reversal_in', 'transfer_reversal_out'], true)))
                => '這張帳單有退費、撤銷或轉入轉出的收款紀錄，不能再跨科轉用。',
            $reports->contains(fn ($r) => $r->status === 'pending') => '這份合約有一筆繳費回報還沒確認入帳，請先確認或撤銷。',
            $items->isNotEmpty() && ($items->count() !== 1 || (int) $items->first()->StudentClassID !== (int) $source->ID)
                => '這張帳單不是只收這一門課（多科合收），不能直接跨科轉用。',
            ($items->isNotEmpty() && (int) $items->first()->Amount !== $paid) || (int) $invoice->TotalAmount !== $paid || (int) $invoice->PaidAmount !== $paid
                || !$money || $money->source !== 'invoice' || $money->status !== 'paid' || $money->outstanding !== 0
                || $money->overpaid !== 0 || $money->applied !== $paid || $paid < 1
                => '帳單金額 ' . number_format((int) $invoice->TotalAmount) . ' 和實收 ' . number_format($paid) . ' 對不上（沒收齊或多收），請先處理。',
            (int) $source->Charge !== $paid => '合約金額 ' . number_format((int) $source->Charge) . ' 和實收 ' . number_format($paid) . ' 不一樣，請先更正合約金額。',
            default => null,
        };
        if ($reason !== null) {
            $this->refusePaid($reason);
        }
        $rate = BigRational::of((string) $source->Rate);
        // FSD-2026-12-19-BATCH item 1: an earlier cross-price transfer may have left money with no lesson on this source.
        // The separate existing-course allocation path keeps the strict rule and refuses such a source.
        $leftover = $sourceEvidenceOnly ? 0 : SubjectCreditTransfer::keptRemainder((int) $source->ID);
        if (!$rate->multipliedBy((int) $source->SessionCount)->plus($leftover)->isEqualTo($paid)
            || !BigRational::of((string) $target->Rate)->multipliedBy((int) $target->SessionCount)
                ->plus($sourceEvidenceOnly ? 0 : SubjectCreditTransfer::keptRemainder((int) $target->ID))->isEqualTo((int) $target->Charge)) { // a destination may hold a kept remainder too
            $this->refuse('subject_credit_price_unproven', '合約單價、堂數與學費未能完全對上，請先核對原約定價格。');
        }

        $usage = SessionDeductionService::batchExpectedUsedSessionDiagnostics([(int) $source->ID])[(int) $source->ID] ?? null;
        $purchased = (int) $source->SessionCount;
        if (!$usage || $usage['has_partial'] || $usage['cancelled_usage_artifacts'] > 0
            || $usage['uncapped_used'] > $purchased || $usage['uncapped_used'] < 0) {
            $this->refuse('subject_credit_usage_unclear', '扣堂有零碎分鐘、超扣或待核對紀錄，請先核對後再轉用。');
        }
        $used = (int) $usage['expected_used'];
        $remaining = $purchased - $used;
        $reserved = 0;
        $pausable = 0; // reserved lessons that a pause would cancel (ContractRenewal::cancelFutureScheduledSessions)
        $unmarkedDates = [];
        foreach ($sessions as $session) {
            $status = strtolower((string) $session->Status);
            if (in_array($status, ClassSession::HELD_STATUSES, true)) {
                // Canonical usage excludes future-linked evidence. It must not disappear from both
                // usage and reservations when an early status update marked the future lesson taught.
                if (!$session->SessionDate || Carbon::parse($session->SessionDate)->toDateString() > Carbon::today()->toDateString()) {
                    $this->refuse('subject_credit_future_usage', '來源合約有未來日期卻已標記上課的堂次，請先核對，避免重複轉用。');
                }
                continue;
            }
            if (in_array($status, SessionStatus::futureReservationExclusionStatuses(), true)) {
                continue;
            }
            if (!$session->SessionDate || !$session->EndTime) {
                $this->refuse('subject_credit_usage_unclear', '來源排課的日期或結束時間不完整，請先核對。');
            }
            $date = Carbon::parse($session->SessionDate)->toDateString();
            $end = (string) $session->EndTime;
            if (ContractSessionSchedule::sessionEndedByEndTime($date, $end)) {
                $unmarkedDates[] = $date;
                continue;
            }
            $reserved++;
            $pausable += $status === SessionStatus::SCHEDULED ? 1 : 0;
        }
        if ($unmarkedDates !== []) {
            $count = count($unmarkedDates);
            $dates = collect($unmarkedDates)->unique()->sort()->implode('、');
            $this->refuse('subject_credit_unmarked', "來源合約有 {$count} 堂（{$dates}）已結束但尚未點名，請先完成點名或取消。");
        }
        // #6778: a pause also cancels a lesson that started earlier that day and has no attendance. Unknown is not unused.
        $unsettled = $paused ? $sessions->filter(fn (ClassSession $s) => $s->pausedAfterItStarted()) : collect();
        if ($unsettled->isNotEmpty()) {
            $dates = $unsettled->map(fn (ClassSession $s) => substr((string) $s->SessionDate, 0, 10))->unique()->sort()->implode('、');
            $this->refuse('subject_credit_unmarked', "這門課暫停時，有 {$unsettled->count()} 堂（{$dates}）已經開始或下課，但還沒點名，不能確定有沒有上。"
                . '請先按「恢復課程」，把這些堂次點名或取消，再按「暫停課程」，然後轉用。');
        }
        // Conservatively reserve scheduled rows even if attendance and status have not yet converged.
        $available = max(0, $remaining - $reserved);
        $moving = (int) $input['sessions'];
        if (!$sourceEvidenceOnly && ($moving < 1 || $moving > $available)) {
            $this->refuse('subject_credit_unavailable', $moving > $remaining
                ? "這門課只剩 {$remaining} 堂沒上，不能轉 {$moving} 堂。請把轉用堂數改成 {$remaining} 堂以內。"
                : "這門課還有 {$remaining} 堂沒上，其中 {$reserved} 堂已排在課表上，現在可以轉 {$available} 堂。"
                    . (!$paused && $moving <= $available + $pausable ? '請先按「暫停課程」取消未來的排課，再回來轉用。' : '請先處理或取消課表上的堂次，再回來轉用。'));
        }
        try {
            $amount = $rate->multipliedBy($moving)->toInt();
        } catch (MathException) {
            $this->refuse('subject_credit_fractional_amount', '這個堂數換算會產生零碎金額，請調整堂數或先核對帳務。');
        }
        // FSD-2026-12-19-BATCH item 1 (supersedes 2026-12-11): convert by money. The destination gets whole lessons
        // (rounded down) and exactly their price; the remainder stays paid on the source: no refund, no extra charge.
        $perTarget = BigRational::of((string) $target->Rate);
        $destinationSessions = $moving;
        $remainder = 0;
        if (!$sourceEvidenceOnly && !$perTarget->isEqualTo($rate)) {
            $destinationSessions = BigRational::of($amount)->dividedBy($perTarget)->quotient()->toInt();
            if ($destinationSessions < 1) {
                $this->refuse('subject_credit_too_small', '轉出的 ' . number_format($amount) . ' 元不夠換目的科一堂' . ($moving >= $available ? '，可轉的堂數已全部算入。' : '，請多轉幾堂。'));
            }
            try {
                $movedAmount = $perTarget->multipliedBy($destinationSessions)->toInt();
            } catch (MathException) {
                $this->refuse('subject_credit_fractional_amount', '這個堂數換算會產生零碎金額，請調整堂數或先核對帳務。');
            }
            $remainder = $amount - $movedAmount;
            // A remainder worth a whole source lesson means fewer lessons buy the same destination lessons.
            if ($rate->isLessThanOrEqualTo($remainder)) {
                $fewer = $moving - BigRational::of($remainder)->dividedBy($rate)->quotient()->toInt();
                $this->refuse('subject_credit_remainder_too_large', "轉 {$fewer} 堂就能換到目的科 {$destinationSessions} 堂，請改轉 {$fewer} 堂。");
            }
            $amount = $movedAmount;
        }
        $destinationMoney = $this->verdict->forCourse($target);
        $state = [
            'source' => $source->getAttributes(), 'target' => $target->getAttributes(),
            'request' => ['target_course_id' => (int) $input['target_course_id'], 'sessions' => (int) $input['sessions']],
            'invoice' => $invoice->getAttributes(), 'voided_invoices' => $voided->map(fn (Invoice $i) => $i->getAttributes())->all(),
            'items' => $items->toArray(), 'payments' => $payments->toArray(),
            'reports' => $reports->toArray(), 'sessions' => $sessions->toArray(), 'bookings' => $bookings->toArray(), 'usage' => $usage,
        ];

        return ['invoice' => $invoice, 'sessions' => $sessions, 'response' => [
            'preview' => true, 'execution_available' => SubjectCreditTransfer::storageReady()
                && (int) $source->RemainingSessions === $remaining && (int) $source->UsedSessions === $used,
            'state_hash' => hash('sha256', json_encode($state, JSON_THROW_ON_ERROR)),
            'plan' => [
                'source_course_id' => (int) $source->ID, 'destination_template_course_id' => (int) $target->ID,
                'purchased_sessions' => $purchased, 'used_sessions' => $used, 'remaining_sessions' => $remaining,
                'reserved_sessions' => $reserved, 'available_sessions' => $available, 'moved_sessions' => $moving,
                'unit_price' => (string) $rate->simplified(), 'lesson_minutes' => (int) $source->SessionDuration,
                'destination_sessions' => $destinationSessions, 'destination_unit_price' => (string) $perTarget->simplified(),
                'destination_lesson_minutes' => (int) $target->SessionDuration,
                'amount' => $amount, 'remainder_amount' => $remainder, 'source_keeps_amount' => $paid - $amount,
                'destination_existing_outstanding' => $destinationMoney?->outstanding,
                'stored_remaining_sessions' => (int) $source->RemainingSessions,
                'stored_used_sessions' => (int) $source->UsedSessions,
                'counters_require_review' => (int) $source->RemainingSessions !== $remaining || (int) $source->UsedSessions !== $used,
            ],
        ]];
    }

    public function assertUnits(StudentClass $source, StudentClass $target, bool $allowDifferentUnits = false): void
    {
        foreach ([$source, $target] as $course) {
            if ($course->ScheduleMode !== 'count' || $course->getRawOriginal('rate_unit') !== 'session'
                || $course->getRawOriginal('deduction_basis') !== 'fixed_session'
                || $course->isPartOfPackage() || !in_array($course->ClassType, ['one_on_one', 'one_on_two', 'one_on_three'], true)
                || (int) $course->SessionCount < 1 || (int) $course->SessionDuration < 1 || (int) $course->Disconunt !== 0
                || !is_numeric($course->Rate) || BigRational::of((string) $course->Rate)->isLessThanOrEqualTo(0)) {
                $this->refuse('subject_credit_units_unsupported', '只支援有明確單價、堂長且無折扣的單科堂數制固定扣堂合約。');
            }
            foreach (range(1, 6) as $slot) {
                $minutes = (int) $course->getRawOriginal('duration' . $slot);
                if ($minutes > 0 && $minutes !== (int) $course->SessionDuration) {
                    $this->refuse('subject_credit_units_unsupported', '合約含不同堂長的時段，請先核對每堂的原約定單位。');
                }
            }
        }
        if (!$allowDifferentUnits && ((int) $source->SessionDuration !== (int) $target->SessionDuration
            || !BigRational::of((string) $source->Rate)->isEqualTo((string) $target->Rate))) {
            $this->refuse('subject_credit_units_differ', '跨科轉用限相同原約定單價與堂長，不能換算不同價格或時長。');
        }
    }

    private function refusePaid(string $why): never
    {
        $this->refuse('subject_credit_paid_unclear', '不能轉用：' . $why);
    }

    private function refuse(string $code, string $message): never
    {
        abort(response()->json(['message' => $message, 'code' => $code], 422));
    }
}
