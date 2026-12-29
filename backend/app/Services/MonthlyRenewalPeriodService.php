<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\StudentClassPricingAmendment;
use App\Services\Scheduling\ContractSessionSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Shared renewal dates and historical-session safety; does not move or price sessions. */
final class MonthlyRenewalPeriodService
{
    public function inspect(StudentClass $course, ?string $end): array
    {
        $oldEnd = $course->getAttribute('EndDate') ? Carbon::parse($course->getAttribute('EndDate'))->toDateString() : null;
        $start = $oldEnd ? Carbon::parse($oldEnd)->addDay() : Carbon::today();
        $month = $start->copy()->startOfMonth();
        $day = max(1, min(31, (int) ($course->getAttribute('settlement_day') ?? 15)));
        $rows = ClassSession::query()->where('StudentClassID', $course->getKey())->whereIn('Status', ClassSession::HELD_STATUSES)
            ->where(function ($query) use ($course, $oldEnd) {
                if ($oldEnd) $query->whereDate('SessionDate', '>', $oldEnd);
                if ($course->getAttribute('StartDate')) $query->orWhereDate('SessionDate', '<', Carbon::parse($course->getAttribute('StartDate'))->toDateString());
                if (!$oldEnd && !$course->getAttribute('StartDate')) $query->whereRaw('1 = 0');
            })->get(['id', 'SessionDate', 'StartTime'])->map(fn ($r) => ['id' => (int) $r->id, 'date' => Carbon::parse($r->SessionDate)->toDateString(), 'start' => substr((string) $r->StartTime, 0, 5)]);
        // A lesson a live bill of the same student + subject already covers (its item range; the label month only for a bill with
        // no dated item) is not a blocker: the lesson stays on this contract but its money lives on that bill.
        $billed = \App\Services\Billing\BillingPeriod::datesCoveredByBills($course, $rows->pluck('date')->all());
        $open = $rows->reject(fn ($r) => in_array($r['date'], $billed, true));
        // in-app #506 & #6779 #8: a lesson the old month wrongly holds past its end, but inside the new period, moves to the new contract.
        $inNew = $open->filter(fn ($r) => $oldEnd && $end && $r['date'] > $oldEnd && $r['date'] <= $end);
        $plan = $inNew->isEmpty() ? ['blocker' => null, 'mode' => null] : $this->adoptionPlan($course, $inNew, $oldEnd, $end);
        $reason = $plan['blocker'];
        $blockers = [];
        if ($reason === null) $open = $open->reject(fn ($r) => $inNew->contains('id', $r['id']));
        if ($open->count()) $blockers[] = ['code' => 'monthly_completed_sessions_outside_contract',
            'message' => "有 {$open->count()} 堂上課日在合約日期之外，先處理這幾堂才能開下一期。"];
        if ($reason && str_starts_with($reason, 'adopt_')) $blockers[] = ['code' => $reason, 'message' => '合約之外的上課要併入新合約，但舊合約不是單價乘堂數的單一未付帳單，請先請會計處理。'];
        return ['start_date' => $start->toDateString(), 'billing_period' => $end ? \App\Services\Billing\BillingPeriod::forCycle($course, $start->toDateString(), $end) : null,
            'due_date' => $end ? $month->day(min($day, $month->daysInMonth))->toDateString() : null,
            'blockers' => $blockers, 'adoptable' => $reason === null ? $inNew->pluck('id')->values()->all() : [],
            'adopt_mode' => $reason === null ? $plan['mode'] : null];
    }

    /** Preview warning payload for adoptable outside lessons (keeps ContractRenewal lean). */
    public function previewWarning(StudentClass $course, array $periodReview): ?array
    {
        if (empty($periodReview['adoptable'])) {
            return null;
        }
        $moveOnly = ($periodReview['adopt_mode'] ?? null) === 'move_only';
        $adoptCharge = $moveOnly
            ? (int) $course->Charge
            : (int) $course->Charge - (int) round((float) $course->Rate * count($periodReview['adoptable']));
        return [
            'code' => 'adopt_outside_lesson',
            'message' => $moveOnly
                ? '合約之外已上的課（舊期未計費）會一起移到新合約，舊期帳單維持 $' . number_format($adoptCharge) . ' 不變。'
                : '合約之外已上的課會一起移到新合約，舊期帳單改為 $' . number_format($adoptCharge) . '。',
            'adopted_session_ids' => $periodReview['adoptable'],
            'source_new_charge' => $adoptCharge,
            'adopt_mode' => $moveOnly ? 'move_only' : 'adjust_source',
        ];
    }

    /**
     * Classifies how out-of-range attended lessons inside the new period can be adopted:
     * - 'move_only' (#6779 #8): the source already accounted for all its billed lessons inside [StartDate, oldEnd],
     *   so the stray lessons were never priced in the source and move cleanly without altering the source bill (paid or unpaid).
     * - 'adjust_source' (#506): the stray lessons were priced into a single unpaid session-rate source bill, so moving
     *   them also deducts their price from the source contract and invoice.
     *
     * @return array{blocker: ?string, mode: ?string}
     */
    private function adoptionPlan(StudentClass $c, $rows, string $oldEnd, string $end): array
    {
        $n = $rows->count();
        // A substitute's schedules row (or a sign-in by another teacher) stays on the source course, so the lesson cannot move yet.
        $subs = DB::table('schedules')->where('student_course_id', $c->getKey())->where(fn ($q) => $rows->each(fn ($r) => $q->orWhere(fn ($w) => $w->whereDate('schedule_date', $r['date'])->where('start_time', 'like', $r['start'] . '%'))))->exists();
        if ($subs || StudentSignIn::whereIn('ClassSessionID', $rows->pluck('id'))->whereNotNull('TeacherID')->where('TeacherID', '<>', (int) $c->TeacherID)->exists()) {
            return ['blocker' => 'adopt_has_substitute', 'mode' => null];
        }
        $invoices = Invoice::query()->notVoided()->where('StudentClassID', $c->getKey())->with(['payments', 'items'])->get();
        $hasAmendment = StudentClassPricingAmendment::query()->where('student_class_id', $c->getKey())->whereNull('voided_at')->exists();

        // Check whether the stray lessons were never priced in the source (all billed lessons already sit inside [StartDate, oldEnd]).
        // Require no active pricing amendment (renewMonthly does not copy amendments) and session-based rate (hourly durations may vary per lesson).
        $held = $c->StartDate
            ? ClassSession::where('StudentClassID', $c->getKey())->whereDate('SessionDate', '>=', Carbon::parse($c->StartDate)->toDateString())
                ->whereDate('SessionDate', '<=', $oldEnd)->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '<>', 'cancelled'))->count()
            : null;
        // For move_only, only confirmed billable sessions (MonthlyBillingService::BILLABLE_STATUSES = ClassSession::HELD_STATUSES)
        // prove the source period actually consumed its billed slots; leave/rescheduled/scheduled slots stay ambiguous -> fail closed.
        $heldBillable = $c->StartDate
            ? ClassSession::where('StudentClassID', $c->getKey())->whereDate('SessionDate', '>=', Carbon::parse($c->StartDate)->toDateString())
                ->whereDate('SessionDate', '<=', $oldEnd)->whereIn('Status', ClassSession::HELD_STATUSES)->count()
            : null;
        if ($heldBillable !== null && $heldBillable > 0 && $heldBillable === (int) $c->SessionCount && (int) ($c->PackageID ?? 0) === 0
            && !$hasAmendment && strtolower(trim((string) ($c->rate_unit ?? 'session'))) === 'session' && (float) $c->Rate > 0) {
            $slots = ContractSessionSchedule::buildSessionsFromWeeklySchedule((int) $c->getKey(), Carbon::parse($oldEnd)->addDay()->toDateString(), $end,
                ContractSessionSchedule::resolveScheduleSlotsForRebuild($c), max(30, (int) ($c->SessionDuration ?? 120)));
            $keys = array_map(fn ($x) => substr((string) $x['SessionDate'], 0, 10) . '|' . substr((string) $x['StartTime'], 0, 5), $slots);
            if ($rows->contains(fn ($r) => !in_array($r['date'] . '|' . $r['start'], $keys, true))) {
                return ['blocker' => 'adopt_off_timetable', 'mode' => null];
            }
            $maxSourceCharge = (int) round((float) $c->Rate * $heldBillable);
            $sourceChargeCap = min($maxSourceCharge, (int) $c->Charge);
            $chargeWithinHeld = (int) $c->Charge <= $maxSourceCharge;
            $invoiceExceedsCharge = (int) $invoices->sum('TotalAmount') > (int) $c->Charge;
            // Verify canonical invoice cash (Payment ledger) + legacy PaidAmount/Pay/pending reports:
            // any overpayment means extra cash might belong to the stray lesson -> fail closed.
            $reconciler = app(InvoiceAmountReconciliationService::class);
            $hasInvoiceOverpayment = false;
            $totalNetApplied = 0;
            foreach ($invoices as $sourceInvoice) {
                $resolved = $reconciler->resolve($sourceInvoice, $c);
                $totalNetApplied += (int) $resolved['net_applied'];
                if ((int) $resolved['overpaid_amount'] > 0
                    || (float) ($sourceInvoice->PaidAmount ?? 0) > (float) ($sourceInvoice->TotalAmount ?? 0)) {
                    $hasInvoiceOverpayment = true;
                }
            }
            $pendingReported = (int) DB::table('payment_reports')->where('StudentClassID', $c->getKey())->where('status', 'pending')->sum('reported_amount');
            $cashWithinSource = !$hasInvoiceOverpayment
                && $totalNetApplied <= $sourceChargeCap
                && ($totalNetApplied + $pendingReported) <= $sourceChargeCap
                && (float) ($c->Pay ?? 0) <= $sourceChargeCap;
            if ($chargeWithinHeld && !$invoiceExceedsCharge && $cashWithinSource) {
                return ['blocker' => null, 'mode' => 'move_only'];
            }
        }

        $inv = $invoices->first();
        if ((int) ($c->Paid ?? 0) !== 0 || (float) ($c->Pay ?? 0) > 0 || $invoices->contains(fn ($i) => (float) $i->PaidAmount > 0 || $i->payments()->exists())
            || DB::table('payment_reports')->where('StudentClassID', $c->getKey())->where('status', '<>', 'rejected')->exists()) {
            return ['blocker' => 'paid', 'mode' => null];
        }
        if ($hasAmendment) {
            return ['blocker' => 'adopt_source_discounted', 'mode' => null];
        }
        if (strtolower(trim((string) ($c->rate_unit ?? 'session'))) !== 'session' || (float) $c->Rate <= 0) {
            return ['blocker' => 'adopt_requires_session_rate', 'mode' => null];
        }
        if ((int) $c->Charge !== (int) round((float) $c->Rate * (int) $c->SessionCount)) {
            return ['blocker' => 'adopt_source_discounted', 'mode' => null];
        }
        if ((int) ($c->PackageID ?? 0) > 0) {
            return ['blocker' => 'adopt_package_course', 'mode' => null];
        }
        if ($invoices->count() !== 1 || $inv->Status === 'paid' || (int) $inv->TotalAmount !== (int) $c->Charge || InvoiceItem::where('InvoiceID', $inv->id)->count() !== 1
            || InvoiceItem::where('InvoiceID', $inv->id)->whereNotNull('StudentClassID')->where('StudentClassID', '<>', $c->getKey())->exists()) {
            return ['blocker' => 'adopt_source_invoice_ambiguous', 'mode' => null];
        }
        $delta = (int) round((float) $c->Rate * $n);
        if ($n >= (int) $c->SessionCount || $delta >= (int) $c->Charge || $delta >= (int) $inv->TotalAmount || $delta >= (int) InvoiceItem::where('InvoiceID', $inv->id)->value('Amount')) {
            return ['blocker' => 'adopt_exceeds_source', 'mode' => null];
        }
        // The new period only bills its weekly timetable, so an adopted lesson must sit on one of those slots.
        $slots = ContractSessionSchedule::buildSessionsFromWeeklySchedule((int) $c->getKey(), Carbon::parse($oldEnd)->addDay()->toDateString(), $end,
            ContractSessionSchedule::resolveScheduleSlotsForRebuild($c), max(30, (int) ($c->SessionDuration ?? 120)));
        $keys = array_map(fn ($x) => substr((string) $x['SessionDate'], 0, 10) . '|' . substr((string) $x['StartTime'], 0, 5), $slots);
        if ($rows->contains(fn ($r) => !in_array($r['date'] . '|' . $r['start'], $keys, true))) {
            return ['blocker' => 'adopt_off_timetable', 'mode' => null];
        }
        // The old price must already count every lesson that stays: its held lessons plus the adopted ones equal its SessionCount.
        if ($held === null || $held + $n !== (int) $c->SessionCount) {
            return ['blocker' => 'adopt_not_priced_in_source', 'mode' => null];
        }
        return ['blocker' => null, 'mode' => 'adjust_source'];
    }

    /** Moves the adopted lessons (with their evidence) to the new course and adjusts the source bill only when priced there. @return list<int> */
    public function adopt(StudentClass $source, StudentClass $target, array $ids, int $actorId, string $end): array
    {
        if ($ids === []) return [];
        $n = count($ids);
        $rows = ClassSession::whereIn('id', $ids)->get(['id', 'SessionDate', 'StartTime'])->map(fn ($r) => ['id' => (int) $r->id, 'date' => Carbon::parse($r->SessionDate)->toDateString(), 'start' => substr((string) $r->StartTime, 0, 5)]);
        $source = StudentClass::query()->where('ID', $source->getKey())->lockForUpdate()->firstOrFail();
        $plan = $this->adoptionPlan($source, $rows, Carbon::parse($source->EndDate)->toDateString(), $end);
        if ($plan['blocker'] !== null || $plan['mode'] === null) abort(409, 'monthly_adopt_state_changed');
        $oldCharge = (int) $source->Charge;
        $adjustSource = $plan['mode'] === 'adjust_source';
        $invoice = null;
        $delta = 0;
        if ($adjustSource) {
            $invoice = Invoice::query()->notVoided()->where('StudentClassID', $source->getKey())->lockForUpdate()->firstOrFail();
            $item = InvoiceItem::where('InvoiceID', $invoice->id)->lockForUpdate()->get();
            $delta = (int) round((float) $source->Rate * $n);
            if ($item->count() !== 1 || $oldCharge - $delta <= 0 || (int) $source->SessionCount - $n <= 0
                || (int) $invoice->TotalAmount - $delta <= 0 || (int) $item[0]->Amount - $delta <= 0) abort(409, 'monthly_adopt_state_changed');
        }
        foreach ($ids as $id) {
            if (ClassSession::where('id', $id)->where('StudentClassID', $source->getKey())->whereIn('Status', ClassSession::HELD_STATUSES)->update(['StudentClassID' => $target->getKey()]) !== 1) abort(409, 'monthly_adopt_state_changed');
            app(SessionContractRecoveryService::class)->moveEvidence($id, (int) $target->getKey(), false);
            DB::table('session_deduction_ledger')->where('class_session_id', $id)->where('student_class_id', $source->getKey())->update(['student_class_id' => $target->getKey()]);
        }
        if ($adjustSource) {
            $source->forceFill(['Charge' => $oldCharge - $delta, 'SessionCount' => (int) $source->SessionCount - $n])->save();
            $invoice->update(['TotalAmount' => (int) $invoice->TotalAmount - $delta]);
            InvoiceItem::where('InvoiceID', $invoice->id)->decrement('Amount', $delta);
        }
        SessionDeductionService::recomputeCounters((int) $source->getKey());
        SessionDeductionService::recomputeCounters((int) $target->getKey());
        SecurityAuditEvent::append('billing.monthly_renewal_adopt', 'success', ['actor_type' => 'user', 'actor_id' => $actorId, 'subject_type' => 'student_class',
            'subject_id' => $source->getKey()], ['reason_code' => $adjustSource ? 'outside_lesson_adopted' : 'outside_unbilled_lesson_adopted', 'old_charge' => $oldCharge, 'new_charge' => $oldCharge - $delta, 'row_count' => $n], true);
        return $ids;
    }

    public static function chargeFromRate(float $rate, string $rateUnit, int $sessionCount, int $totalHours): int
    {
        if ($rate <= 0) {
            return 0;
        }
        return (int) round($rateUnit === 'hour' ? $rate * max(0, $totalHours) : $rate * max(0, $sessionCount));
    }

    public function findDuplicate(StudentClass $course, string $start, string $end): ?StudentClass
    {
        return StudentClass::query()->where('ID', '<>', $course->getKey())
            ->where('StudentID', $course->getAttribute('StudentID'))
            ->where('SubjectID', $course->getAttribute('SubjectID'))
            ->where('ScheduleMode', 'date')
            ->whereDate('StartDate', $start)
            ->whereDate('EndDate', $end)
            ->where(fn ($q) => $q->whereNull('Stop')->orWhere('Stop', 0))
            ->orderBy('ID')
            ->first();
    }

    /** Sessions, hours and charge BEFORE discount for one renewal period; shared by renewMonthly and the drafts preview. */
    public function previewPeriod(StudentClass $course, string $start, string $end): array
    {
        $rate = (float) ($course->getAttribute('Rate') ?? 0);
        $rateUnit = strtolower(trim((string) ($course->getAttribute('rate_unit') ?? 'session')));
        if (!in_array($rateUnit, ['session', 'hour'], true)) {
            $rateUnit = 'session';
        }
        $dur = max(30, (int) ($course->getAttribute('SessionDuration') ?? 120));
        $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($course);
        $built = !empty($slots)
            ? ContractSessionSchedule::buildSessionsFromWeeklySchedule((int) $course->getKey(), $start, $end, $slots, $dur)
            : [];
        $count = count($built);
        if ($count <= 0) {
            $count = max(0, (int) ($course->getAttribute('monthly_sessions') ?? 0));
        }
        $hours = !empty($built)
            ? (int) round(array_reduce($built, function ($carry, $session) {
                $s = substr((string) ($session['StartTime'] ?? ''), 0, 5);
                $e = substr((string) ($session['EndTime'] ?? ''), 0, 5);
                if ($s === '' || $e === '') {
                    return $carry;
                }
                return $carry + max(0, ((int) substr($e, 0, 2)) * 60 + (int) substr($e, 3, 2) - ((int) substr($s, 0, 2)) * 60 - (int) substr($s, 3, 2));
            }, 0) / 60)
            : (int) round(($count * $dur) / 60);
        $charge = self::chargeFromRate($rate, $rateUnit, $count, $hours);
        if ($charge <= 0) {
            $charge = max(0, (int) ($course->getAttribute('Charge') ?? 0));
        }
        return ['rate' => $rate, 'rate_unit' => $rateUnit, 'session_duration' => $dur, 'sessions' => $count, 'hours' => $hours, 'charge' => $charge];
    }
}
