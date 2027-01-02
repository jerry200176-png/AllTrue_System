<?php

namespace App\Services\StaffReads;

use App\Models\Invoice;
use App\Models\PaymentReport;
use App\Services\InvoiceAmountReconciliationService;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Director masked billing status lookup (FSD-2026-12-15-MCP-MASKED-STUDENT + #5187):
 * Distinguishes confirmed paid vs pending_reconciliation (reported but not confirmed) vs unpaid.
 * Excludes void and estimate invoices; strictly masks student names and omits bank/payer PII.
 */
final class BillingStatusLookup implements ReadOperation
{
    private const MAX_ITEMS = 30;
    private const ALLOWED_STATUS = ['all', 'paid', 'pending_reconciliation', 'unpaid'];

    public function read(Request $actor, array $input): array
    {
        $branch = StaffCampusScope::assertBranchAccess($actor, $input['branch_id'] ?? null);
        $period = isset($input['billing_period']) && trim((string) $input['billing_period']) !== ''
            ? trim((string) $input['billing_period'])
            : Carbon::today('Asia/Taipei')->format('Y-m');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw new UnexpectedValueException('Invalid billing_period');
        }
        $filter = (string) ($input['status'] ?? 'all');
        if (!in_array($filter, self::ALLOWED_STATUS, true)) {
            throw new UnexpectedValueException('Invalid status filter');
        }

        $monthStart = $period . '-01';
        $monthEnd = Carbon::parse($monthStart, 'Asia/Taipei')->endOfMonth()->toDateString();

        $rows = DB::table('Invoice as inv')
            ->join('Student as st', 'st.id', '=', 'inv.StudentID')
            ->where('st.CampusID', $branch)
            ->whereNotIn('inv.Status', ['void', Invoice::STATUS_ESTIMATE])
            ->where(static function ($q) use ($period, $monthStart, $monthEnd): void {
                $q->where('inv.billing_period', $period)
                    ->orWhere(static function ($sub) use ($monthStart, $monthEnd): void {
                        $sub->whereNull('inv.billing_period')
                            ->whereDate('inv.IssueDate', '>=', $monthStart)
                            ->whereDate('inv.IssueDate', '<=', $monthEnd);
                    });
            })
            ->orderByDesc('inv.id')
            ->get([
                'inv.id as invoice_id', 'st.id as student_id', 'st.name as student_name',
                'inv.Status', 'inv.TotalAmount', 'inv.PaidAmount', 'inv.DueDate',
            ]);

        $invoiceIds = $rows->pluck('invoice_id')->map(static fn ($id) => (int) $id)->all();
        $studentIds = $rows->pluck('student_id')->unique()->map(static fn ($id) => (int) $id)->all();

        $pendingByInvoice = [];
        $pendingByStudentPeriod = [];
        if ($invoiceIds !== [] || $studentIds !== []) {
            $pendingReports = PaymentReport::query()
                ->where('status', 'pending')
                ->where(static function ($q) use ($invoiceIds, $studentIds, $period): void {
                    if ($invoiceIds !== []) {
                        $q->whereIn('InvoiceID', $invoiceIds);
                    }
                    if ($studentIds !== []) {
                        $q->orWhere(static function ($sub) use ($studentIds, $period): void {
                            $sub->whereIn('StudentID', $studentIds)
                                ->where('billing_period', $period);
                        });
                    }
                })
                ->get(['InvoiceID', 'StudentID', 'billing_period']);

            foreach ($pendingReports as $rep) {
                if ($rep->InvoiceID) {
                    $pendingByInvoice[(int) $rep->InvoiceID] = true;
                } elseif ($rep->StudentID && (string) $rep->billing_period === $period) {
                    $pendingByStudentPeriod[(int) $rep->StudentID] = true;
                }
            }
        }

        // Same settlement source as the billing screens: a monthly invoice that settles lower than its stored total
        // must report the settled amount, not the stored one (#6984).
        $amounts = app(InvoiceAmountReconciliationService::class);
        $invoices = $invoiceIds === [] ? collect() : Invoice::query()
            ->with(['items', 'payments', 'studentClass'])
            ->whereIn('id', $invoiceIds)
            ->get()
            ->keyBy(static fn (Invoice $inv) => (int) $inv->getKey());
        $monthlyCourseIds = $invoices
            ->filter(static fn (Invoice $inv) => (string) ($inv->studentClass->ScheduleMode ?? '') === 'date')
            ->pluck('StudentClassID')->filter()->map(static fn ($id) => (int) $id)->unique()->values()->all();
        $amounts->preloadSessions($monthlyCourseIds);

        $counts = ['paid' => 0, 'pending_reconciliation' => 0, 'unpaid' => 0];
        $totals = ['total_amount' => 0, 'paid_amount' => 0, 'unpaid_amount' => 0];
        $billingLink = StaffCampusScope::appUrl('/tuition-collection');
        $items = [];

        foreach ($rows as $row) {
            $invId = (int) $row->invoice_id;
            $sid = (int) $row->student_id;
            $rawStatus = strtolower((string) $row->Status);
            $totalAmt = max(0, (int) $row->TotalAmount);
            if ($invoices->has($invId)) {
                $totalAmt = max(0, (int) $amounts->resolve($invoices->get($invId))['total_amount']);
            }
            $paidAmt = min($totalAmt, max(0, (int) $row->PaidAmount));
            $unpaidAmt = max(0, $totalAmt - $paidAmt);

            // #5187: only confirmed 'paid' counts as paid; pending payment reports stay pending_reconciliation.
            if ($rawStatus === 'paid') {
                $bucket = 'paid';
            } elseif (isset($pendingByInvoice[$invId]) || isset($pendingByStudentPeriod[$sid])) {
                $bucket = 'pending_reconciliation';
            } else {
                $bucket = 'unpaid';
            }

            $counts[$bucket]++;
            $totals['total_amount'] += $totalAmt;
            $totals['paid_amount'] += $paidAmt;
            $totals['unpaid_amount'] += $bucket === 'paid' ? 0 : $unpaidAmt;

            if ($filter !== 'all' && $bucket !== $filter) {
                continue;
            }

            $items[] = [
                'invoice_id' => $invId,
                'student_id' => $sid,
                'masked_name' => StudentNameMasker::mask((string) ($row->student_name ?? ''), $sid),
                'status' => $bucket,
                'total_amount' => $totalAmt,
                'paid_amount' => $paidAmt,
                'due_date' => $row->DueDate ? substr((string) $row->DueDate, 0, 10) : null,
                'link' => $billingLink,
            ];
        }

        $amounts->forgetPreloadedSessions();

        $truncated = count($items) > self::MAX_ITEMS;

        return [
            'branch_id' => $branch,
            'billing_period' => $period,
            'counts' => $counts,
            'totals' => $totals,
            'truncated' => $truncated,
            'items' => array_slice($items, 0, self::MAX_ITEMS),
            'billing_link' => $billingLink,
        ];
    }

    public function input(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->description('從 whoami 核對的單一分校編號')->required(),
            'billing_period' => $schema->string()->description('選填，帳期月份 YYYY-MM（預設本月）'),
            'status' => $schema->string()->enum(self::ALLOWED_STATUS)->default('all')->description('篩選：all、paid（已確認入帳）、pending_reconciliation（已回報待對帳）或 unpaid（未繳）'),
        ];
    }

    public function output(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->required(),
            'billing_period' => $schema->string()->required(),
            'counts' => $schema->object([
                'paid' => $schema->integer()->min(0)->required(),
                'pending_reconciliation' => $schema->integer()->min(0)->required(),
                'unpaid' => $schema->integer()->min(0)->required(),
            ])->withoutAdditionalProperties()->required(),
            'totals' => $schema->object([
                'total_amount' => $schema->integer()->min(0)->required(),
                'paid_amount' => $schema->integer()->min(0)->required(),
                'unpaid_amount' => $schema->integer()->min(0)->required(),
            ])->withoutAdditionalProperties()->required(),
            'truncated' => $schema->boolean()->required(),
            'items' => $schema->array()->items($schema->object([
                'invoice_id' => $schema->integer()->required(),
                'student_id' => $schema->integer()->required(),
                'masked_name' => $schema->string()->required(),
                'status' => $schema->string()->required(),
                'total_amount' => $schema->integer()->min(0)->required(),
                'paid_amount' => $schema->integer()->min(0)->required(),
                'due_date' => $schema->string()->nullable()->required(),
                'link' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->required(),
            'billing_link' => $schema->string()->required(),
        ];
    }
}
