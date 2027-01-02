<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\StudentClass;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only billing summary for legacy, individual monthly courses.
 *
 * Monthly course rows historically persisted the planned session count in
 * StudentClass.Charge. Once a director added or materialized another session,
 * that value could lag behind the billable sessions in ClassSession. This
 * service keeps the correction in one place without mutating billing data.
 */
class MonthlyBillingService
{
    /** @var list<string> */
    public const BILLABLE_STATUSES = ClassSession::HELD_STATUSES;
    private const PLANNED_STATUSES = ['scheduled', 'rescheduled'];

    public function __construct(private StudentClassPricingService $pricing)
    {
    }

    /**
     * @return array{
     *   charge:int|null,
     *   period_sessions:int,
     *   period_start:string,
     *   period_end:string,
     *   source:string
     * }
     */
    public function summarize(Model $course, ?Carbon $anchor = null): array
    {
        $anchor = ($anchor ?? Carbon::today())->copy();
        return $this->summarizePeriod($course, $this->defaultPeriodFor($course, $anchor));
    }

    /**
     * The billing month to price a monthly contract by when no open invoice names
     * one: the anchor date (default today) clamped into the contract's own
     * StartDate..EndDate. An ended September contract stays September instead of
     * being priced as the current month (in-app #377/#378).
     */
    public function defaultPeriodFor(Model $course, \DateTimeInterface|string|null $anchor = null): string
    {
        $date = Carbon::parse($anchor ?? Carbon::today())->startOfDay();
        $start = $course->getAttribute('StartDate');
        $end = $course->getAttribute('EndDate');
        if ($end && $date->gt(Carbon::parse($end))) {
            $date = Carbon::parse($end);
        }
        if ($start && $date->lt(Carbon::parse($start))) {
            $date = Carbon::parse($start);
        }

        return $date->format('Y-m');
    }

    /**
     * in-app #432 (Founder 2026-10-28, option A): the month a payment with no open bill collects for. A monthly contract
     * that spans calendar months is billed month by month, oldest unbilled month first; otherwise today's rule.
     * Shared by 登記收款 (directorRecord), confirm, the tuition slip, the pay link and the ledger's drawer form.
     *
     * @param  Collection<int, Invoice>|null  $invoices  this contract's non-void bills with items, when already loaded
     */
    public function collectionPeriodFor(Model $course, \DateTimeInterface|string|null $anchor = null, ?Collection $invoices = null): string
    {
        return $this->unbilledPeriodFor($course, $invoices) ?? $this->defaultPeriodFor($course, $anchor);
    }

    /**
     * #4765: dates of countable lessons (attended/completed/late) that lie outside a monthly contract's StartDate..EndDate,
     * sorted. Usage already recorded fixes the period it belongs to, so billing (which bounds a month by the contract) cannot
     * see these. Only date-mode, non-package contracts with both dates; $start/$end let a caller test proposed dates.
     *
     * @return list<string>
     */
    public function taughtLessonsOutsideContract(Model $course, ?string $start = null, ?string $end = null): array
    {
        $start ??= $course->getAttribute('StartDate');
        $end ??= $course->getAttribute('EndDate');
        if ((string) $course->getAttribute('ScheduleMode') !== 'date' || (int) ($course->getAttribute('PackageID') ?? 0) > 0 || !$start || !$end) {
            return [];
        }
        $start = Carbon::parse($start)->toDateString();
        $end = Carbon::parse($end)->toDateString();

        return $this->countableLessonDates($course)->filter(fn (string $d) => $d < $start || $d > $end)->unique()->sort()->values()->all();
    }

    /**
     * #4765: the outside dates only when no countable lesson lies inside the contract dates: then billing prices the
     * contract's month from the stored Charge. A makeup taught after the end beside lessons inside stays collectable.
     * A lesson a live bill's own item range already covers (BillingPeriod::datesCoveredByBills) is settled, so it neither blocks nor counts.
     *
     * @return list<string>
     */
    public function lessonsOnlyOutsideContract(Model $course): array
    {
        $outside = $this->taughtLessonsOutsideContract($course);
        $covered = \App\Services\Billing\BillingPeriod::datesCoveredByBills($course, $outside);
        $open = array_values(array_diff($outside, $covered));
        $rest = $this->countableLessonDates($course)->reject(fn (string $d) => in_array($d, $covered, true));

        return $open !== [] && $rest->every(fn (string $d) => in_array($d, $open, true)) ? $open : [];
    }

    /** @return \Illuminate\Support\Collection<int, string> dates of the course's countable lessons (one per lesson) */
    private function countableLessonDates(Model $course): \Illuminate\Support\Collection
    {
        $id = (int) $course->getKey();
        $preloaded = $this->preloadedSessions[$id] ?? null;
        $dates = $preloaded !== null
            ? $preloaded->filter(fn (ClassSession $s) => in_array(strtolower(rtrim((string) $s->Status)), self::BILLABLE_STATUSES, true))->pluck('SessionDate')
            : ClassSession::query()->where('StudentClassID', $id)->whereIn('Status', self::BILLABLE_STATUSES)->pluck('SessionDate');

        return $dates->map(fn ($d) => substr((string) $d, 0, 10))->values();
    }

    /**
     * The oldest calendar month inside a monthly contract whose countable lessons (attended/completed/late) no non-void
     * bill of the contract covers, or null. A bill covers its item service range (serviceRangeForCourse), else its
     * billing_period month. Null (today's rule) whenever coverage is unclear, so no lesson can be billed twice: a bill
     * without a readable period, a month partly covered, or a month that already carries a bill under another range.
     *
     * @param  Collection<int, Invoice>|null  $invoices  this contract's non-void bills with items, when already loaded
     */
    public function unbilledPeriodFor(Model $course, ?Collection $invoices = null): ?string
    {
        $month = $this->oldestUncoveredMonth($course, $invoices);

        return $month && $month['clean'] ? $month['billing_period'] : null;
    }

    /**
     * #5703 (Founder 2026-11-28, option A): the oldest month that still has countable lessons no bill covers, when that month
     * is ALREADY partly covered by, or labelled on, a bill. No second bill is opened for it, so 登記收款 has nothing to collect against; the caller refuses
     * with this plain reason instead of "已收齊". Null when there is no such month or coverage is unreadable.
     *
     * @param  Collection<int, Invoice>|null  $invoices  this contract's non-void bills with items, when already loaded
     * @return array{code:string,message:string,billing_period:string,lesson_dates:list<string>}|null
     */
    public function partlyBilledMonth(Model $course, ?Collection $invoices = null): ?array
    {
        $month = $this->oldestUncoveredMonth($course, $invoices);
        if (!$month) {
            return $this->lessonsBeforeStartNote($course, $invoices);
        }
        if ($month['clean']) {
            return null;
        }
        $dates = implode('、', array_map(fn (string $d) => Carbon::parse($d)->format('n/j'), $month['lesson_dates']));

        return ['code' => 'month_partly_billed', 'billing_period' => $month['billing_period'], 'lesson_dates' => $month['lesson_dates'],
            'message' => sprintf('%s 的課還沒算進任何帳單，但 %d 月已有其他堂算在原本的帳單裡，同一個月不會再開第二張，所以這裡不能登記。請把這幾堂補進原帳單：學生帳務有「更正帳單」的分校在那裡更正，沒有的請回報。沒有登記任何款項。',
                $dates, (int) substr($month['billing_period'], 5, 2))];
    }

    /**
     * in-app #607 / #5702 (Founder 2026-11-28, small fix): nothing inside the contract dates is left to collect, the contract has
     * bills, and a taught lesson dated before StartDate lies inside no bill's dates. Billing bounds a month by the contract, so
     * 登記收款 can never reach it; say so and name the existing way out (move the start date earlier). A bill's dates are not proof
     * the lesson is unpaid (some totals already include it), so the sentence asks the director to check first. No amount changes.
     *
     * @param  Collection<int, Invoice>|null  $invoices
     * @return array{code:string,message:string,billing_period:string,lesson_dates:list<string>}|null
     */
    private function lessonsBeforeStartNote(Model $course, ?Collection $invoices): ?array
    {
        $start = substr((string) $course->getAttribute('StartDate'), 0, 10);
        $before = array_values(array_filter($this->taughtLessonsOutsideContract($course), fn (string $d) => $d < $start));
        if ($before === []) {
            return null;
        }
        $invoices ??= Invoice::query()->where('StudentClassID', (int) $course->getKey())
            ->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'void'))->get();
        // No bill yet keeps today's paths (first bill, legacy backfill); an unreadable month keeps the scan's "cannot tell".
        if ($invoices->isEmpty() || $invoices->contains(fn ($i) => !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $i->billing_period))) {
            return null;
        }
        $open = array_values(array_diff($before, \App\Services\Billing\BillingPeriod::datesCoveredByBills($course, $before)));
        if ($open === []) {
            return null;
        }
        $day = fn (string $d) => Carbon::parse($d)->format('n/j');
        // A lesson in a month that already has a bill would only become month_partly_billed after a start-date move: report instead.
        $billedMonth = collect($open)->contains(fn (string $d) => $invoices->contains(fn ($i) => (string) $i->billing_period === substr($d, 0, 7)));
        $remedy = $billedMonth
            ? '沒含的話，那個月已經開過帳單、不會再開第二張，請回報。'
            : sprintf('沒含、而且這堂確實屬於這份合約，才到課程管理把開始日往前改到 %s 再登記。不確定請回報。', $day($open[0]));

        return ['code' => 'lesson_before_contract_start', 'billing_period' => substr($start, 0, 7), 'lesson_dates' => $open,
            'message' => sprintf('%s 的課在合約開始日（%s）之前，不在任何帳單的日期內，所以這裡不能登記。請先看第一張帳單的金額是否已含這幾堂：已含就不用處理；%s沒有登記任何款項。',
                implode('、', array_map($day, $open)), $day($start), $remedy)];
    }

    /**
     * @param  Collection<int, Invoice>|null  $invoices
     * @return array{billing_period:string,lesson_dates:list<string>,clean:bool}|null  clean = no bill touches that month
     */
    private function oldestUncoveredMonth(Model $course, ?Collection $invoices = null): ?array
    {
        $id = (int) $course->getKey();
        $start = $course->getAttribute('StartDate') ? Carbon::parse($course->getAttribute('StartDate'))->toDateString() : null;
        $end = $course->getAttribute('EndDate') ? Carbon::parse($course->getAttribute('EndDate'))->toDateString() : null;
        if ((string) $course->getAttribute('ScheduleMode') !== 'date' || !$start || !$end) {
            return null;
        }
        $live = fn ($q) => $q->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'void'));
        $invoices ??= $live(Invoice::query()->where('StudentClassID', $id))->with('items')->get();
        // #4874: a month carried by an item on another course's live bill (a shared bill) is billed for this course too;
        // its range comes from that item (serviceRangeForCourse). Without this the month stays "unbilled" and is refused
        // forever as period_on_shared_bill. ponytail: one extra query per call, preload alongside $invoices if lists get slow.
        $invoices = $invoices->concat($live(Invoice::query()->where('StudentClassID', '!=', $id))
            ->whereHas('items', fn ($q) => $q->where('StudentClassID', $id))->with('items')->get());
        $ranges = [];
        foreach ($invoices as $invoice) {
            $period = (string) $invoice->billing_period;
            $foreign = (int) $invoice->StudentClassID !== $id;
            // #4874 (Codex P2 x2): another course's bill counts only through this course's own item dates, one range per item
            // (gaps between items stay open, as in BillingPeriod::datesCoveredByBills). Its header month is that course's
            // label, so it neither marks a month "labelled" here nor, when unreadable, stops the whole scan.
            if ($foreign) {
                $linked = $invoice->getRelationValue('items')
                    ->filter(fn ($item) => (int) ($item->StudentClassID ?? 0) === $id && $item->PeriodStart && $item->PeriodEnd);
                foreach ($linked as $item) {
                    $ranges[] = ['', Carbon::parse($item->PeriodStart)->toDateString(), Carbon::parse($item->PeriodEnd)->toDateString()];
                }
                if ($linked->isNotEmpty()) {
                    continue;
                }
            }
            [$from, $to] = $this->serviceRangeForCourse($invoice, $id);
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
                if ($foreign) {
                    continue;
                }
                return null;
            }
            $month = Carbon::createFromFormat('!Y-m', $period);
            $ranges[] = [$foreign ? '' : $period, $from ?? $month->copy()->startOfMonth()->toDateString(), $to ?? $month->copy()->endOfMonth()->toDateString()];
        }
        $preloaded = $this->preloadedSessions[$id] ?? null;
        $dates = ($preloaded !== null
            ? $preloaded->filter(fn (ClassSession $s) => in_array(strtolower(rtrim((string) $s->Status)), self::BILLABLE_STATUSES, true))->pluck('SessionDate')
            : ClassSession::query()->where('StudentClassID', $id)->whereIn('Status', self::BILLABLE_STATUSES)->pluck('SessionDate'))
            ->map(fn ($date) => substr((string) $date, 0, 10))->filter(fn (string $date) => $date >= $start && $date <= $end)->sort();
        foreach ($dates->groupBy(fn (string $date) => substr($date, 0, 7))->sortKeys() as $month => $monthDates) {
            $open = $monthDates->reject(fn (string $date) => collect($ranges)->contains(fn ($r) => $date >= $r[1] && $date <= $r[2]))->values();
            if ($open->isEmpty() || $invoices->contains(fn (Invoice $i) => $this->billsWholeMonth($i, $course, (string) $month))) {
                continue;
            }

            return ['billing_period' => (string) $month, 'lesson_dates' => $open->all(),
                'clean' => $open->count() === $monthDates->count() && !collect($ranges)->contains(fn ($r) => $r[0] === $month)];
        }

        return null;
    }

    /**
     * #5382: this bill's total is exactly the price of every held lesson of its month and no lesson of that month is still
     * planned, so it covers them all even when its line keeps older dates (the total was corrected, the line was not).
     * With a planned lesson left, the total may be paying for that one instead, so the line's dates stay the answer.
     */
    public function billsWholeMonth(Invoice $invoice, Model $course, string $month): bool
    {
        [$from, $to] = $this->serviceRangeForCourse($invoice, (int) $course->getKey());
        if ((int) $invoice->StudentClassID !== (int) $course->getKey() || (string) $invoice->billing_period !== $month || $invoice->isEstimate()
            || ($from !== null && (substr($from, 0, 7) !== $month || substr((string) $to, 0, 7) !== $month))
            || $invoice->getRelationValue('items')->pluck('StudentClassID')->filter()->unique()->count() > 1) {
            return false;
        }
        $price = $this->summarizePeriod($course, $month);

        return $price['source'] === 'billable_sessions' && $price['charge'] > 0 && $price['charge'] === (int) $invoice->TotalAmount
            && $this->slipSessions($course, $month, null, null)->count() === $price['period_sessions'];
    }

    /**
     * Calculate one explicit billing period. Invoice readers must use the
     * invoice period, not today's month, otherwise a historical invoice can
     * display a different month's session count.
     *
     * @return array{
     *   charge:int|null,
     *   period_sessions:int,
     *   period_start:string,
     *   period_end:string,
     *   source:string
     * }
     */
    public function summarizePeriod(Model $course, string $billingPeriod): array
    {
        try {
            $anchor = Carbon::createFromFormat('!Y-m', $billingPeriod);
        } catch (\Throwable) {
            $anchor = Carbon::today();
        }

        $periodStart = $anchor->copy()->startOfMonth()->toDateString();
        $periodEnd = $anchor->copy()->endOfMonth()->toDateString();
        $storedCharge = max(0, (int) ($course->getAttribute('Charge') ?? 0));

        // A count package is one shared obligation billed at the package level. A monthly ('date') package member is
        // billed per member by its own lessons and rate (#3892, RFC_SHARED_PACKAGE_COLLECTION Q3/D4; in-app #478).
        if ((int) ($course->getAttribute('PackageID') ?? 0) > 0
            && strtolower((string) ($course->getAttribute('ScheduleMode') ?? 'count')) !== 'date') {
            return [
                'charge' => $storedCharge,
                'period_sessions' => 0,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'source' => 'stored_charge_package_member',
            ];
        }

        $sessions = $this->billableSessionsForPeriod($course, $billingPeriod);

        if ($sessions->isEmpty()) {
            $evidence = (string) $course->getAttribute('ScheduleMode') === 'date'
                ? ($this->preloadedPeriodSessions($course, $billingPeriod) ?? $this->periodSessionQuery($course, $billingPeriod)->get(['Status'])) : collect();
            $knownZero = $evidence->isNotEmpty() && $evidence->every(fn ($row) => in_array($row->Status, ['scheduled', 'cancelled', 'voided', 'leave', 'rescheduled'], true));
            return [
                'charge' => $knownZero ? 0 : $storedCharge,
                'period_sessions' => 0,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'source' => $knownZero ? 'billable_sessions' : 'stored_charge_no_billable_sessions',
            ];
        }

        $pricingRows = $sessions->mapWithKeys(function (ClassSession $session) use ($course): array {
            return [$session->getKey() => $this->pricing->forLesson($course, $session)];
        });
        if ($pricingRows->containsStrict('rate', null)) {
            return ['charge' => null, 'period_sessions' => $sessions->count(), 'period_start' => $periodStart,
                'period_end' => $periodEnd, 'source' => 'review_required'];
        }
        if ($pricingRows->every(fn (array $pricing): bool => $pricing['rate'] <= 0)) {
            return [
                'charge' => $storedCharge,
                'period_sessions' => $sessions->count(),
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'source' => 'stored_charge_missing_rate',
            ];
        }

        $rateUnits = $pricingRows->pluck('rate_unit')->unique()->values();
        $rateUnit = $rateUnits->count() === 1 ? (string) $rateUnits->first() : 'session';

        if ($rateUnit === 'session') {
            $charge = (int) $sessions->sum(function (ClassSession $session) use ($pricingRows): int {
                return (int) $pricingRows->get($session->getKey())['rate'];
            });
        } else {
            $charge = (int) round($sessions->sum(function (ClassSession $session) use ($pricingRows): float {
                $pricing = $pricingRows->get($session->getKey());
                return $this->sessionAmount($session, $pricing);
            }));
        }

        return [
            'charge' => max(0, $charge),
            'period_sessions' => $sessions->count(),
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'source' => 'billable_sessions',
        ];
    }

    /** Read-only review includes completed lessons outside the stored contract.
     * These estimates are evidence for review, never an invoice or cash balance.
     */
    public function reviewSessions(Model $course, Collection $sessions): array
    {
        $completed = $sessions->whereIn('Status', self::BILLABLE_STATUSES)->values();
        $details = $completed->map(function (ClassSession $session) use ($course): array {
            $pricing = $this->pricing->forLesson($course, $session);
            $known = self::priceKnown($session, $pricing);
            return ['session_id' => (int) $session->getKey(), 'date' => substr((string) $session->SessionDate, 0, 10),
                'rate' => $pricing['rate'], 'rate_unit' => $pricing['rate_unit'],
                'pricing_source' => $pricing['source'], 'amendment_id' => $pricing['amendment_id'],
                'estimated_charge' => $known ? $this->sessionAmount($session, $pricing) : null];
        });
        return ['completed_sessions' => $completed->count(),
            'estimated_charge' => $details->contains(fn ($row) => $row['estimated_charge'] === null) ? null : max(0, (int) round($details->sum('estimated_charge'))),
            'sessions' => $details->all()];
    }

    /**
     * in-app #518 (display only): what the lessons still to be taught in [start,end] (scheduled or rescheduled) are worth,
     * priced exactly like reviewSessions() (forLesson + sessionAmount). Null when any of them has no known price, so the
     * caller cannot claim a match it did not verify.
     */
    public function remainingScheduledCharge(Model $course, string $start, string $end): ?int
    {
        $remaining = ClassSession::query()->where('StudentClassID', (int) $course->getKey())
            ->whereIn('Status', ['scheduled', 'rescheduled'])
            ->whereBetween('SessionDate', [$start, $end])
            ->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'session_charge']);
        $total = 0.0;
        foreach ($remaining as $session) {
            $pricing = $this->pricing->forLesson($course, $session);
            if (!self::priceKnown($session, $pricing)) return null;
            $total += $this->sessionAmount($session, $pricing);
        }

        return max(0, (int) round($total));
    }

    /**
     * 學收 of one course for one month (月對帳表, Jerry 2026-11-18): the lessons a bill charges (BILLABLE_STATUSES:
     * 到班/遲到/補課; not 值班, 試聽, 輔導), each priced as reviewSessions() prices it. A 輔導 course owes nothing (#325);
     * a monthly package member is priced at the package's rate and unit unless a price amendment of its own is in force
     * that day (as forDate() prices it for the bill); a monthly contract counts only lessons inside
     * its dates (#2451); a course priced by its total (Rate 0, no amendment) at Charge ÷ SessionCount, rounded once.
     *
     * @param  Collection<int, ClassSession>  $sessions  the month's lessons, Status = the status the calendar shows
     * @return array{lessons: int, amount: int|null}  amount null = a lesson has no known price
     */
    public function monthTuition(StudentClass $course, Collection $sessions): array
    {
        if (strtolower(trim((string) $course->ClassType)) === 'tutoring') {
            return ['lessons' => 0, 'amount' => 0];
        }
        $dated = (string) $course->ScheduleMode === 'date';
        [$from, $to] = [substr((string) $course->StartDate, 0, 10), substr((string) $course->EndDate, 0, 10)];
        $lessons = $sessions->whereIn('Status', self::BILLABLE_STATUSES)->filter(fn (ClassSession $s) => !$dated
            || (($from === '' || substr((string) $s->SessionDate, 0, 10) >= $from) && ($to === '' || substr((string) $s->SessionDate, 0, 10) <= $to)))->values();
        $n = $lessons->count();
        $package = $course->coursePackage;
        $packagePricing = $package !== null && $package->billing_mode === CoursePackage::BILLING_MODE_MONTHLY && !$package->stop
            ? ['rate' => (float) $package->rate, 'rate_unit' => strtolower(trim((string) $package->rate_unit)) === 'hour' ? 'hour' : 'session', 'source' => 'package']
            : null;
        $total = 0.0;
        foreach ($lessons as $s) {
            $pricing = $this->pricing->forLesson($course, $s);
            if ($packagePricing !== null && $pricing['source'] !== 'pricing_amendment') {
                $pricing = $packagePricing;
            }
            if (!self::priceKnown($s, $pricing)) {
                $total = null;
                break;
            }
            $total += $this->sessionAmount($s, $pricing);
        }
        $byTotal = $total === null && $packagePricing === null && (float) ($course->Rate ?? 0) <= 0 && (int) ($course->SessionCount ?? 0) > 0
            && $course->pricingAmendments()->whereNull('voided_at')->doesntExist();
        if ($byTotal) {
            $total = $n * (float) ($course->Charge ?? 0) / (int) $course->SessionCount;
        }

        return ['lessons' => $n, 'amount' => $total === null ? null : max(0, (int) round($total))];
    }

    /** A lesson's price is known: a per-lesson price, or the lesson's own stored charge, or a real length for an hourly one. */
    private static function priceKnown(ClassSession $session, array $pricing): bool
    {
        return $pricing['rate'] > 0 && ($pricing['rate_unit'] === 'session'
            || ($pricing['source'] === 'student_class_rate' && $session->session_charge !== null)
            || self::minutes((string) $session->EndTime) > self::minutes((string) $session->StartTime));
    }

    private function sessionAmount(ClassSession $session, array $pricing): float
    {
        if ($pricing['rate_unit'] === 'session') return (float) $pricing['rate'];
        if ($pricing['source'] === 'student_class_rate' && $session->session_charge !== null) {
            return (float) $session->session_charge;
        }
        $start = self::minutes((string) ($session->StartTime ?? ''));
        $end = self::minutes((string) ($session->EndTime ?? ''));
        return (max(0, $end - $start) / 60.0) * (float) $pricing['rate'];
    }

    /** @return Collection<int, ClassSession> */
    public function billableSessionsForPeriod(Model $course, string $billingPeriod): Collection
    {
        if (($rows = $this->preloadedPeriodSessions($course, $billingPeriod)) !== null) {
            return $rows
                ->filter(fn (ClassSession $session) => in_array(strtolower(rtrim((string) $session->Status)), self::BILLABLE_STATUSES, true))
                ->sortBy(fn (ClassSession $session) => [(string) $session->SessionDate, (string) $session->StartTime, (int) $session->getKey()])
                ->values();
        }

        return $this->periodSessionQuery($course, $billingPeriod)
            ->whereIn('Status', self::BILLABLE_STATUSES)
            ->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')
            ->get(['id', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'session_charge']);
    }

    /** @var array<int, Collection<int, ClassSession>>|null course id => all its sessions, set only while a caller batches many invoices. */
    private ?array $preloadedSessions = null;

    /** One query for every listed course's sessions; summarizePeriod then filters in memory. Pair with forgetPreloadedSessions(). */
    public function preloadSessions(array $courseIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $courseIds)));
        $grouped = $ids === [] ? collect() : ClassSession::query()->whereIn('StudentClassID', $ids)
            ->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'session_charge'])
            ->groupBy(fn (ClassSession $session) => (int) $session->StudentClassID);
        $this->preloadedSessions = [];
        foreach ($ids as $id) {
            $this->preloadedSessions[$id] = $grouped->get($id, collect());
        }
        $this->pricing->preloadAmendments($ids); // #6110: the same lists price every course, so batch that read too
    }

    public function forgetPreloadedSessions(): void
    {
        $this->preloadedSessions = null;
    }

    /** Same rows as periodSessionQuery() (month window, date-mode contract bounds), or null when this course was not preloaded. */
    private function preloadedPeriodSessions(Model $course, string $billingPeriod, ?string $serviceStart = null, ?string $serviceEnd = null): ?Collection
    {
        $all = $this->preloadedSessions[(int) $course->getKey()] ?? null;
        if ($all === null) {
            return null;
        }
        [$from, $to] = $this->sessionWindow($course, $billingPeriod, $serviceStart, $serviceEnd);
        return $all->filter(fn (ClassSession $session) => substr((string) $session->SessionDate, 0, 10) >= $from && substr((string) $session->SessionDate, 0, 10) <= $to)->values();
    }

    /** @return Builder<ClassSession> */
    private function periodSessionQuery(Model $course, string $billingPeriod, ?string $serviceStart = null, ?string $serviceEnd = null): Builder
    {
        return ClassSession::query()->where('StudentClassID', (int) $course->getKey())
            ->whereBetween('SessionDate', $this->sessionWindow($course, $billingPeriod, $serviceStart, $serviceEnd));
    }

    /** @return array{string, string} Inclusive lesson dates; an invoice item can span calendar months. */
    private function sessionWindow(Model $course, string $billingPeriod, ?string $serviceStart, ?string $serviceEnd): array
    {
        if ($serviceStart !== null && $serviceEnd !== null) {
            return self::boundByContract($course, $serviceStart, $serviceEnd);
        }
        try {
            $anchor = Carbon::createFromFormat('!Y-m', $billingPeriod);
        } catch (\Throwable) {
            $anchor = Carbon::today();
        }
        return self::boundByContract($course, $anchor->copy()->startOfMonth()->toDateString(), $anchor->endOfMonth()->toDateString());
    }

    /**
     * A date-mode contract bounds the lessons it bills to its StartDate..EndDate; other contracts keep the window as given.
     *
     * @return array{0: string, 1: string} Y-m-d from, to
     */
    public static function boundByContract(Model $course, string $from, string $to): array
    {
        if (strtolower((string) ($course->getAttribute('ScheduleMode') ?? 'count')) !== 'date') {
            return [$from, $to];
        }
        $courseStart = $course->getAttribute('StartDate') ? Carbon::parse($course->getAttribute('StartDate'))->toDateString() : $from;
        $courseEnd = $course->getAttribute('EndDate') ? Carbon::parse($course->getAttribute('EndDate'))->toDateString() : $to;

        return [max($from, $courseStart), min($to, $courseEnd)];
    }

    /** @return list<array{class_session_id:int,date:string,start_time:?string,end_time:?string,subject:string,lesson:int,status:string}> */
    public function billableSessionDetailsForPeriod(Model $course, string $billingPeriod): array
    {
        return $this->sessionDetails($course, $this->billableSessionsForPeriod($course, $billingPeriod));
    }

    /**
     * Display only (amounts and billing snapshots never use this). Prefers the
     * billed lessons so the list matches the amount (for a paid/partly paid
     * invoice, $includeUpcoming: held + upcoming lessons in its service
     * range); with nothing to list yet it
     * lists the month's planned lessons, and for a prepaid next-period invoice
     * (month window empty) the lessons in its own service range (#3445).
     *
     * @return list<array{class_session_id:int,date:string,start_time:?string,end_time:?string,subject:string,lesson:int,status:string}>
     */
    public function slipSessionDetailsForPeriod(
        Model $course,
        string $billingPeriod,
        \DateTimeInterface|string|null $serviceStart = null,
        \DateTimeInterface|string|null $serviceEnd = null,
        bool $includeUpcoming = false,
    ): array {
        $hasRange = $serviceStart !== null && $serviceEnd !== null;
        $from = $hasRange ? Carbon::parse($serviceStart)->toDateString() : null;
        $to = $hasRange ? Carbon::parse($serviceEnd)->toDateString() : null;
        $rows = $this->slipSessions($course, $billingPeriod, $includeUpcoming ? $from : null, $includeUpcoming ? $to : null);
        $today = Carbon::today()->toDateString();
        $sessions = $rows->filter(fn ($row) => in_array(strtolower(rtrim($row->Status)), self::BILLABLE_STATUSES, true)
            || ($includeUpcoming && substr((string) $row->SessionDate, 0, 10) >= $today));

        // Before attendance is recorded, the planned lessons in this window explain the slip.
        if ($sessions->isEmpty()) {
            $sessions = $rows;
        }
        if ($sessions->isEmpty() && !$includeUpcoming && $hasRange) {
            $sessions = $this->slipSessions($course, $billingPeriod, $from, $to);
        }

        return $this->sessionDetails($course, $sessions);
    }

    public function invoiceSlipBillingPeriod(Invoice $invoice, ?string $projectedPeriod): ?string
    {
        foreach ([$projectedPeriod, $invoice->billing_period, substr((string) $invoice->IssueDate, 0, 7)] as $period) {
            if (InvoiceAmountReconciliationService::isCalendarBillingMonth($period)) {
                return $period;
            }
        }

        return null;
    }

    /**
     * The lessons an invoice covers: what its payment slip lists. Monthly
     * course: the billing period's lessons (plus upcoming ones once the amount
     * is fixed); otherwise every non-cancelled lesson of its courses in the
     * projected period.
     *
     * @param  array<string,mixed>  $projection  InvoiceAmountReconciliationService::resolve()
     * @return list<array<string,mixed>>
     */
    public function invoiceCoveredSessions(Invoice $invoice, array $projection, ?StudentClass $coverageCourse = null): array
    {
        $studentClassIds = $invoice->loadMissing('items')->getRelationValue('items')
            ->pluck('StudentClassID')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
        if ((int) ($invoice->StudentClassID ?? 0) > 0) {
            $studentClassIds[] = (int) $invoice->StudentClassID;
            $studentClassIds = array_values(array_unique($studentClassIds));
        }
        $monthlyCourse = $coverageCourse ?? $invoice->getRelationValue('studentClass');
        if ($monthlyCourse instanceof StudentClass && $monthlyCourse->getAttribute('ScheduleMode') === 'date') {
            [$serviceStart, $serviceEnd] = $this->serviceRangeForCourse($invoice, (int) $monthlyCourse->getKey());
            $period = $this->invoiceSlipBillingPeriod($invoice, $projection['billing_period'])
                ?? ($serviceStart !== null ? substr($serviceStart, 0, 7) : null);
            if ($period === null) {
                return [];
            }

            // A fixed amount (never repriced from held lessons: paid, partly paid, or a cross-month cycle) covers
            // upcoming lessons too. Void/cancelled invoices keep the billed-only list.
            $includeUpcoming = !$projection['repriceable']
                && !in_array((string) ($invoice->Status ?? ''), ['void', 'cancelled'], true);
            if ($includeUpcoming && $this->billsWholeMonth($invoice, $monthlyCourse, $period)) {
                $serviceStart = $serviceEnd = null;
            }
            $rows = $this->slipSessionDetailsForPeriod($monthlyCourse, $period, $serviceStart, $serviceEnd, includeUpcoming: $includeUpcoming);
            // in-app #638: a bill for several monthly courses lists every course's lessons, not only the first one's.
            $others = array_values(array_diff($studentClassIds, [(int) $monthlyCourse->getKey()]));
            if ($others === []) {
                return $rows;
            }
            foreach (StudentClass::query()->whereIn('ID', $others)->where('ScheduleMode', 'date')
                ->where('StudentID', $monthlyCourse->getAttribute('StudentID'))->orderBy('ID')->get() as $other) {
                [$from, $to] = $this->serviceRangeForCourse($invoice, (int) $other->getKey());
                array_push($rows, ...$this->slipSessionDetailsForPeriod($other, $period, $from, $to, includeUpcoming: $includeUpcoming));
            }
            usort($rows, fn (array $a, array $b): int => [$a['date'], $a['start_time']] <=> [$b['date'], $b['start_time']]);

            return $rows;
        }

        return ClassSession::sessionsForPaymentSlip(
            $studentClassIds,
            $projection['period_start'],
            $projection['period_end']
        );
    }

    /**
     * This course's service range on the invoice: the span of its linked
     * items with both bounds (a MonthlySplit invoice has several), else the
     * invoice's only item.
     *
     * @return array{0:?string,1:?string}
     */
    public function serviceRangeForCourse(Invoice $invoice, int $courseId): array
    {
        $items = $invoice->loadMissing('items')->getRelationValue('items');
        $bounded = $items->filter(fn ($item) => $item->PeriodStart && $item->PeriodEnd);
        $linked = $bounded->filter(fn ($item) => (int) ($item->StudentClassID ?? 0) === $courseId);
        $source = $linked->isNotEmpty() ? $linked : ($items->count() === 1 ? $bounded : collect());
        if ($source->isEmpty()) {
            return [null, null];
        }

        return [
            $source->map(fn ($item) => Carbon::parse($item->PeriodStart)->toDateString())->min(),
            $source->map(fn ($item) => Carbon::parse($item->PeriodEnd)->toDateString())->max(),
        ];
    }

    /** Whether the course has a held or planned lesson from $from up to (not including) $before, inside its contract dates. */
    public function hasLessonBefore(Model $course, string $from, string $before): bool
    {
        $to = Carbon::parse($before)->subDay()->toDateString();

        return $from <= $to && $this->slipSessions($course, substr($from, 0, 7), $from, $to)->isNotEmpty();
    }

    /** Held and planned lessons, in the same order whether loaded for one slip or an entire list. */
    private function slipSessions(Model $course, string $period, ?string $from, ?string $to): Collection
    {
        $statuses = [...self::BILLABLE_STATUSES, ...self::PLANNED_STATUSES];
        $cached = $this->preloadedPeriodSessions($course, $period, $from, $to);
        if ($cached !== null) {
            return $cached->filter(fn ($row) => in_array(strtolower(rtrim((string) $row->Status)), $statuses, true))
                ->sortBy(fn ($row) => [(string) $row->SessionDate, (string) $row->StartTime, (int) $row->id])->values();
        }
        return $this->periodSessionQuery($course, $period, $from, $to)->whereIn('Status', $statuses)
            ->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')
            ->get(['id', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'session_charge']);
    }

    /** @param Collection<int, ClassSession> $sessions */
    private function sessionDetails(Model $course, Collection $sessions): array
    {
        $subject = method_exists($course, 'displaySubjectName')
            ? (string) $course->displaySubjectName()
            : '課程';

        return $sessions
            ->values()
            ->map(function (ClassSession $session, int $index) use ($subject): array {
                return [
                    'class_session_id' => (int) $session->getKey(),
                    'date' => Carbon::parse((string) $session->SessionDate)->toDateString(),
                    'start_time' => $session->StartTime ? substr((string) $session->StartTime, 0, 5) : null,
                    'end_time' => $session->EndTime ? substr((string) $session->EndTime, 0, 5) : null,
                    'subject' => $subject ?: '課程',
                    'lesson' => $index + 1,
                    'status' => (string) ($session->Status ?? ''),
                ];
            })
            ->all();
    }

    private static function minutes(string $time): int
    {
        $hm = substr($time, 0, 5);
        if (!preg_match('/^\d{2}:\d{2}$/', $hm)) {
            return 0;
        }

        [$hours, $minutes] = array_map('intval', explode(':', $hm));

        return ($hours * 60) + $minutes;
    }
}
