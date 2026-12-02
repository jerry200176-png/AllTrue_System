<?php

namespace App\Services\Billing;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\MonthlyBillingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Founder 2026-12-03 (#5866, in-app #635): a finished month of a monthly shared package is collected as ONE bill.
 *
 * The bill is headed by one member (the anchor) and carries one line per member that held lessons that month, each
 * priced like any monthly month (MonthlyBillingService::summarizePeriod: held lessons x the member's own price).
 * Once it exists, the ordinary 登記收款 / 確認入帳 path on the anchor collects it; nothing here takes money.
 */
final class PackageMonthBill
{
    public const SOURCE = 'monthly_package_obligation';

    public function __construct(private MonthlyBillingService $billing, private InvoiceIssuer $issuer) {}

    /** Is this bill a package month bill of $packageId (any package when null)? */
    public static function isOf(Invoice $invoice, ?int $packageId = null): bool
    {
        $snapshot = $invoice->billing_snapshot;

        return is_array($snapshot) && ($snapshot['source'] ?? null) === self::SOURCE
            && ($packageId === null || (int) ($snapshot['package_id'] ?? 0) === $packageId);
    }

    /**
     * What the month is worth, read-only.
     *
     * @return array{total: int, anchor_id: int|null, lines: list<array{StudentClassID: int, Description: string, Amount: int, PeriodStart: string, PeriodEnd: string, sessions: int, details: list<array<string, mixed>>}>}
     */
    public function quote(CoursePackage $package, string $period, bool $withLessons = true): array
    {
        $month = Carbon::createFromFormat('!Y-m', $period);
        [$monthStart, $monthEnd] = [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()];
        $lines = [];
        $anchor = null;
        foreach ($this->members($package)->get() as $member) {
            $summary = $this->billing->summarizePeriod($member, $period);
            // Only lessons actually held are owed; a stored-charge fallback (no lesson rows, no price) is not a package month.
            if ($summary['source'] !== 'billable_sessions' || (int) $summary['charge'] <= 0) {
                continue;
            }
            $start = max($monthStart, substr((string) $member->StartDate, 0, 10) ?: $monthStart);
            $contractEnd = substr((string) $member->EndDate, 0, 10);
            $lines[] = [
                'StudentClassID' => (int) $member->ID,
                'Description' => sprintf('%s %s 月結（%d 堂）', $member->displaySubjectName(), $period, (int) $summary['period_sessions']),
                'Amount' => (int) $summary['charge'],
                'PeriodStart' => min($start, $monthEnd),
                'PeriodEnd' => $contractEnd !== '' ? max(min($monthEnd, $contractEnd), min($start, $monthEnd)) : $monthEnd,
                'sessions' => (int) $summary['period_sessions'],
                'details' => $withLessons ? $this->billing->billableSessionDetailsForPeriod($member, $period) : [], // the list only needs the amount
            ];
            // The anchor's own line must lie inside its contract dates (the period engine checks that), so prefer a dated member.
            if ($anchor === null && $contractEnd !== '' && $contractEnd >= $monthEnd) {
                $anchor = (int) $member->ID;
            }
        }

        return ['total' => (int) array_sum(array_column($lines, 'Amount')), 'anchor_id' => $anchor ?? ($lines[0]['StudentClassID'] ?? null), 'lines' => $lines];
    }

    /**
     * Finished months (2026-08 on) of unpaid monthly packages where a member held a lesson that no live bill is labelled
     * with: what 待收 offers as 開整包帳單. issue() still decides (it also refuses dated overlaps and out-of-contract lessons).
     *
     * @param int[]|null $studentIds null = every student
     * @return \Illuminate\Support\Collection<int, \stdClass> rows of package_id, ym
     */
    public static function owedMonths(?array $studentIds): \Illuminate\Support\Collection
    {
        return DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('course_packages as cp', 'cp.id', '=', 'sc.PackageID')
            ->where('cp.billing_mode', CoursePackage::BILLING_MODE_MONTHLY)->whereColumn('sc.StudentID', 'cp.student_id')
            ->whereRaw('COALESCE(cp.paid, 0) = 0')->where('sc.ScheduleMode', 'date') // a member's own paid flag is issue()'s call (it may have a bill behind it)
            ->whereRaw("LOWER(TRIM(COALESCE(sc.ClassType, ''))) <> ?", ['tutoring'])
            ->where(fn ($q) => $q->whereNull('sc.closed_reason')->orWhereNotIn('sc.closed_reason', StudentClass::TERMINAL_MONEY_CLOSURES))
            ->whereIn('cs.Status', MonthlyBillingService::BILLABLE_STATUSES)
            ->where('cs.SessionDate', '>=', '2026-08-01')->where('cs.SessionDate', '<', Carbon::now('Asia/Taipei')->startOfMonth()->toDateString())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('Invoice as i')
                ->where(fn ($o) => $o->whereColumn('i.StudentClassID', 'cs.StudentClassID')
                    ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('InvoiceItem as ii')->whereColumn('ii.InvoiceID', 'i.id')->whereColumn('ii.StudentClassID', 'cs.StudentClassID')))
                ->where(fn ($o) => $o->whereNull('i.Status')->orWhereNotIn('i.Status', ['void', 'cancelled']))
                ->whereRaw("i.billing_period = DATE_FORMAT(cs.SessionDate, '%Y-%m')"))
            ->when($studentIds !== null, fn ($q) => $q->whereIn('cp.student_id', $studentIds))
            ->selectRaw("sc.PackageID as package_id, DATE_FORMAT(cs.SessionDate, '%Y-%m') as ym")->distinct()
            ->orderBy('package_id')->orderBy('ym')->get();
    }

    /** The live package month bill for the month, if one was issued. */
    public function find(CoursePackage $package, string $period, bool $lock = false): ?Invoice
    {
        $memberIds = $this->members($package)->pluck('ID')->all();
        if ($memberIds === []) {
            return null;
        }
        $query = Invoice::query()->notVoided()->whereIn('StudentClassID', $memberIds)->where('billing_period', $period)->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->get()->first(fn (Invoice $i) => self::isOf($i, (int) $package->id));
    }

    /**
     * Issue the month's bill (idempotent: a second call returns the first bill).
     *
     * @return array{invoice?: Invoice, created?: bool, code?: string, message?: string}
     */
    public function issue(CoursePackage $package, string $period): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            return ['code' => 'invalid_period', 'message' => '月份格式不正確。'];
        }
        // Bills carry their month only from 2026-08; an older month cannot be checked against what was already billed.
        if ($period < '2026-08') {
            return ['code' => 'month_too_old', 'message' => '2026 年 8 月以前的月份不能開整包帳單，請回報給總部處理。'];
        }
        if ($period >= Carbon::now('Asia/Taipei')->format('Y-m')) {
            return ['code' => 'month_not_finished', 'message' => '這個月還沒結束，月份結束後才能開整包帳單。'];
        }

        return DB::transaction(function () use ($package, $period) {
            // Lock order: student, member courses by ID, then the package (the attendance order: course before package).
            Student::query()->whereKey($package->student_id)->lockForUpdate()->first(['id']);
            $memberIds = $this->members($package)->orderBy('ID')->lockForUpdate()->pluck('ID')->map(fn ($id) => (int) $id)->all();
            $locked = CoursePackage::query()->whereKey($package->id)->lockForUpdate()->first();
            if (!$locked || $memberIds === []) { // members() lists monthly ('date') contracts only
                return ['code' => 'not_a_monthly_package', 'message' => '只有月結的共用方案可以開整包帳單。'];
            }
            if ($existing = $this->find($locked, $period, true)) {
                return ['invoice' => $existing, 'created' => false];
            }
            // Marked paid with no bill (the old paid flag on the package or a member): that settlement stands, so a new bill
            // would be fresh debt on lessons already paid. Refuse; the campus clears the mark first if it was wrong.
            if ($locked->paid) { // never set by collecting a monthly bill, so it is always the old manual mark
                return ['code' => 'package_marked_paid', 'message' => '這個方案或成員課程已標記為已繳，不能再開整包帳單。若標記有誤，請先回報給總部處理。'];
            }
            $month = Carbon::createFromFormat('!Y-m', $period);
            [$from, $to] = [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()];
            // "Already billed" = a live bill heading a member OR naming one on a line, that is labelled with the month or
            // whose dated line for a member overlaps it (a bill labelled with the next month can cover late-month lessons).
            $billed = Invoice::query()->notVoided()
                ->where(fn ($q) => $q->whereIn('StudentClassID', $memberIds)
                    ->orWhereHas('items', fn ($items) => $items->whereIn('StudentClassID', $memberIds)))
                ->where(fn ($q) => $q->where('billing_period', $period)
                    ->orWhereHas('items', fn ($items) => $items->whereIn('StudentClassID', $memberIds)
                        ->whereDate('PeriodStart', '<=', $to)->whereDate('PeriodEnd', '>=', $from)))
                ->lockForUpdate()->exists();
            // A taught lesson outside its contract dates is never priced by a month (in-app #607 / #4765): fix the dates first.
            $outside = ClassSession::query()->join('StudentClass as sc', 'sc.ID', '=', 'ClassSession.StudentClassID')
                ->whereIn('sc.ID', $memberIds)->whereBetween('ClassSession.SessionDate', [$from, $to])
                ->whereIn('ClassSession.Status', MonthlyBillingService::BILLABLE_STATUSES)
                // Dates only: StartDate / EndDate are datetime columns and may carry a time of day.
                ->where(fn ($q) => $q->whereRaw('DATE(ClassSession.SessionDate) < DATE(sc.StartDate)')
                    ->orWhere(fn ($e) => $e->whereNotNull('sc.EndDate')->whereRaw('DATE(ClassSession.SessionDate) > DATE(sc.EndDate)')))
                ->exists();
            if ($outside) {
                return ['code' => 'lessons_outside_contract', 'message' => '這個月有已上課的堂次排在合約日期外，請先到課程把日期改正，再開整包帳單。'];
            }
            if ($billed) {
                return ['code' => 'package_month_partly_billed', 'message' => '這個月已經有成員課程開過帳單，請先到帳務處理那張帳單。'];
            }
            $quote = $this->quote($locked, $period);
            if ($quote['total'] <= 0 || $quote['anchor_id'] === null) {
                return ['code' => 'nothing_to_bill', 'message' => '這個月沒有已上課的堂數，不需要開帳單。'];
            }
            // Same for a member that would get a line: its paid flag with no live bill behind it is the old mark. (A flag set by
            // collecting an earlier package month bill has that bill behind it and does not block later months.)
            $markedPaid = StudentClass::query()->whereIn('ID', array_column($quote['lines'], 'StudentClassID'))->where('Paid', 1)->pluck('ID')
                ->contains(fn ($id) => !Invoice::courseHasLiveBill((int) $id));
            if ($markedPaid) {
                return ['code' => 'package_marked_paid', 'message' => '這個方案或成員課程已標記為已繳，不能再開整包帳單。若標記有誤，請先回報給總部處理。'];
            }
            $invoice = $this->issuer->issue([
                'StudentID' => (int) $locked->student_id,
                'StudentClassID' => $quote['anchor_id'],
                'IssueDate' => Carbon::today('Asia/Taipei')->toDateString(),
                'DueDate' => Carbon::today('Asia/Taipei')->toDateString(), // the month is over: owed now (待收 lists a running header member by this date)
                'TotalAmount' => $quote['total'],
                'ScheduleModeAtIssue' => 'date',
                'billing_period' => $period,
                // The receipt and slip read a monthly bill's lessons from its snapshot (as MonthlyBillFreeze stores them), so the
                // package bill carries every member's billed lessons; without them a receipt would show no dates and 0 lessons.
                'billing_snapshot' => ['version' => 1, 'source' => self::SOURCE, 'package_id' => (int) $locked->id, 'final_amount' => $quote['total'],
                    'billing_period' => $period, 'period_start' => $from, 'period_end' => $to,
                    'period_sessions' => (int) array_sum(array_column($quote['lines'], 'sessions')), 'charge' => $quote['total'],
                    'sessions' => array_merge(...array_column($quote['lines'], 'details'))],
            ], array_map(fn (array $line) => array_diff_key($line, ['sessions' => true, 'details' => true]), $quote['lines']));

            return ['invoice' => $invoice, 'created' => true];
        });
    }

    /** Monthly member contracts of the package that belong to the package's own student. */
    private function members(CoursePackage $package)
    {
        // A refunded / waived member is closed for money (a bill line on it is refused), so it is never part of a package bill.
        return StudentClass::query()->where('PackageID', $package->id)->where('StudentID', $package->student_id)
            ->where('ScheduleMode', 'date')
            // A tutoring course has no payment obligation (the resolver reads it `free`), so it never goes on a bill.
            ->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring'])
            ->where(fn ($q) => $q->whereNull('closed_reason')->orWhereNotIn('closed_reason', StudentClass::TERMINAL_MONEY_CLOSURES))
            ->orderBy('ID');
    }
}
