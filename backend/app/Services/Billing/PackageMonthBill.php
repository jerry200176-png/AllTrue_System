<?php

namespace App\Services\Billing;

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
     * @return array{total: int, anchor_id: int|null, lines: list<array{StudentClassID: int, Description: string, Amount: int, PeriodStart: string, PeriodEnd: string, sessions: int}>}
     */
    public function quote(CoursePackage $package, string $period): array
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
            ];
            // The anchor's own line must lie inside its contract dates (the period engine checks that), so prefer a dated member.
            if ($anchor === null && $contractEnd !== '' && $contractEnd >= $monthEnd) {
                $anchor = (int) $member->ID;
            }
        }

        return ['total' => (int) array_sum(array_column($lines, 'Amount')), 'anchor_id' => $anchor ?? ($lines[0]['StudentClassID'] ?? null), 'lines' => $lines];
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
            // "Already billed" = a live bill for that month heading a member OR naming one on a line.
            $billed = Invoice::query()->notVoided()->where('billing_period', $period)
                ->where(fn ($q) => $q->whereIn('StudentClassID', $memberIds)
                    ->orWhereHas('items', fn ($items) => $items->whereIn('StudentClassID', $memberIds)))->lockForUpdate()->exists();
            if ($billed) {
                return ['code' => 'package_month_partly_billed', 'message' => '這個月已經有成員課程開過帳單，請先到帳務處理那張帳單。'];
            }
            $quote = $this->quote($locked, $period);
            if ($quote['total'] <= 0 || $quote['anchor_id'] === null) {
                return ['code' => 'nothing_to_bill', 'message' => '這個月沒有已上課的堂數，不需要開帳單。'];
            }
            $invoice = $this->issuer->issue([
                'StudentID' => (int) $locked->student_id,
                'StudentClassID' => $quote['anchor_id'],
                'IssueDate' => Carbon::today('Asia/Taipei')->toDateString(),
                'TotalAmount' => $quote['total'],
                'ScheduleModeAtIssue' => 'date',
                'billing_period' => $period,
                'billing_snapshot' => ['version' => 1, 'source' => self::SOURCE, 'package_id' => (int) $locked->id, 'final_amount' => $quote['total']],
            ], array_map(fn (array $line) => array_diff_key($line, ['sessions' => true]), $quote['lines']));

            return ['invoice' => $invoice, 'created' => true];
        });
    }

    /** Monthly member contracts of the package that belong to the package's own student. */
    private function members(CoursePackage $package)
    {
        return StudentClass::query()->where('PackageID', $package->id)->where('StudentID', $package->student_id)
            ->where('ScheduleMode', 'date')->orderBy('ID');
    }
}
