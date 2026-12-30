<?php

namespace App\Services\Billing;

use App\Models\{Invoice, InvoiceItem, Payment, PaymentReport, Student, StudentClass, SubjectCreditTransfer};
use Brick\Math\BigRational;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};

/** Accept only this workflow's fully linked prior movements; unknown legacy transfer chains remain refused. */
final class SubjectCreditFunding
{
    /**
     * #6779 item #4: separate clean 0-net voided bills from the single active bill and verify
     * any BillCorrection transfer chain or offset receipt voids.
     *
     * @param Collection<int, Invoice> $invoices locked invoices linked to $source
     * @return array{
     *   active: Invoice,
     *   voided: Collection<int, Invoice>,
     *   items: Collection<int, InvoiceItem>,
     *   payments: Collection<int, Payment>,
     *   correction_transfer_ids: array<int, true>,
     *   offset_void_ids: array<int, true>,
     *   paid: int
     * }|array{error: string}
     */
    public function verifyCleanInvoices(Student $student, StudentClass $source, Collection $invoices, bool $strictSingleInvoice = false): array
    {
        if ($invoices->isEmpty()) {
            return ['error' => '這份合約還沒有帳單，請先登記收款並確認入帳。'];
        }
        if ($strictSingleInvoice && $invoices->count() !== 1) {
            return ['error' => "這份合約有 {$invoices->count()} 張帳單（作廢的也算）；此流程只支援「只有一張已付清帳單」的合約。"];
        }
        $active = $invoices->filter(fn (Invoice $i) => (string) $i->Status !== 'void')->values();
        $voided = $invoices->filter(fn (Invoice $i) => (string) $i->Status === 'void')->values();
        if ($active->count() !== 1) {
            return ['error' => $active->isEmpty()
                ? '這份合約的帳單已作廢，請先確認最新有效帳單並完成入帳。'
                : "這份合約有 {$active->count()} 張有效帳單；跨科轉用只支援「只有一張已付清有效帳單」的合約。"];
        }
        /** @var Invoice $invoice */
        $invoice = $active->first();
        if ((int) $invoice->StudentID !== (int) $student->id || (int) $invoice->StudentClassID !== (int) $source->ID) {
            return ['error' => '這張帳單不是開在這份合約上（多科合收或別的合約的帳單），不能直接跨科轉用。'];
        }
        if ($invoice->Status !== 'paid') {
            return ['error' => '這張帳單還沒付清，請先收齊並確認入帳。'];
        }

        $invoiceIds = $invoices->pluck('id')->map(fn ($id) => (int) $id)->all();
        $allItems = InvoiceItem::query()->whereIn('InvoiceID', $invoiceIds)->orderBy('InvoiceID')->orderBy('id')->lockForUpdate()->get()->groupBy('InvoiceID');
        $allPayments = Payment::query()->whereIn('InvoiceID', $invoiceIds)->orderBy('InvoiceID')->orderBy('id')->lockForUpdate()->get()->groupBy('InvoiceID');

        $correctionTransfers = $strictSingleInvoice ? [] : $this->verifiedBillCorrectionTransfers($source, $invoices, $voided, $allPayments);
        if ($correctionTransfers === null) {
            return ['error' => '這份合約的帳單更正或轉入轉出紀錄未能完整核對，不能直接跨科轉用。'];
        }

        foreach ($voided as $v) {
            $vItems = $allItems->get($v->id, collect());
            $vPayments = $allPayments->get($v->id, collect());
            if ((int) $v->StudentID !== (int) $student->id || (int) $v->StudentClassID !== (int) $source->ID
                || $vItems->contains(fn ($it) => !empty($it->StudentClassID) && (int) $it->StudentClassID !== (int) $source->ID)) {
                return ['error' => '這份合約曾關聯多科合收或別的合約的作廢帳單，不能直接跨科轉用。'];
            }
            if ((int) $v->PaidAmount !== 0 || self::signedSum($vPayments) !== 0) {
                return ['error' => '這份合約有尚餘金額的作廢帳單，請先在帳務核對後再轉用。'];
            }
            foreach ($vPayments as $vp) {
                $method = strtolower((string) $vp->Method);
                if ($method === 'refund') {
                    return ['error' => '這份合約的作廢帳單有退費紀錄，不能再跨科轉用。'];
                }
                if (isset($correctionTransfers[(int) $vp->id])) {
                    continue;
                }
                if ($method === 'void') {
                    if ((int) $vp->Amount >= 0) {
                        return ['error' => '這份合約的作廢帳單有異常沖銷紀錄，請先在帳務核對後再轉用。'];
                    }
                    continue;
                }
                if ((int) $vp->Amount <= 0 || in_array($method, ['transfer_in', 'transfer_out', 'transfer_reversal_in', 'transfer_reversal_out'], true)) {
                    return ['error' => '這份合約的作廢帳單有未核對的轉入轉出或負數紀錄，不能再跨科轉用。'];
                }
            }
        }

        $activeItems = $allItems->get($invoice->id, collect())->values();
        $activePayments = $allPayments->get($invoice->id, collect())->values();
        $offsetVoidIds = $strictSingleInvoice ? [] : $this->verifiedOffsetVoidIds($invoice, $activePayments);
        if ($offsetVoidIds === null) {
            return ['error' => '這張帳單有未完全抵銷的撤銷收款紀錄，請先在帳務核對後再轉用。'];
        }

        return [
            'active' => $invoice,
            'voided' => $voided,
            'items' => $activeItems,
            'payments' => $activePayments,
            'correction_transfer_ids' => $correctionTransfers,
            'offset_void_ids' => $offsetVoidIds,
            'paid' => self::signedSum($activePayments),
        ];
    }

    /** @param Collection<int, Payment> $payments */
    public static function signedSum(Collection $payments): int
    {
        return (int) $payments->sum(fn (Payment $p): int => ((int) $p->Amount < 0 || strtolower((string) $p->Method) === 'void')
            ? -abs((int) $p->Amount)
            : (int) $p->Amount);
    }

    /**
     * Verify every BillCorrection transfer_out / transfer_in pair inside $invoices.
     *
     * @param Collection<int, Invoice> $invoices
     * @param Collection<int, Invoice> $voided
     * @param Collection<int|string, covariant Collection<int, Payment>> $paymentsByInvoice
     * @return array<int, true>|null verified payment IDs (null if any BillCorrection tag is invalid/broken)
     */
    private function verifiedBillCorrectionTransfers(StudentClass $source, Collection $invoices, Collection $voided, Collection $paymentsByInvoice): ?array
    {
        $byCorrectionId = [];
        foreach ($paymentsByInvoice as $invoiceId => $rows) {
            foreach ($rows as $p) {
                $corrId = BillCorrection::idOf($p->Note);
                if ($corrId === null) {
                    continue;
                }
                $method = strtolower((string) $p->Method);
                if (!in_array($method, ['transfer_in', 'transfer_out'], true)) {
                    return null;
                }
                $byCorrectionId[$corrId][$method][] = $p;
            }
        }
        if ($byCorrectionId === []) {
            return [];
        }
        if (!Schema::hasTable('invoice_corrections') || !BillCorrection::schemaReady()) {
            return null;
        }
        $corrIds = array_keys($byCorrectionId);
        sort($corrIds);
        $records = DB::table('invoice_corrections')->whereIn('id', $corrIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $invoiceIds = $invoices->pluck('id')->map(fn ($id) => (int) $id)->flip()->all();
        $voidedIds = $voided->pluck('id')->map(fn ($id) => (int) $id)->flip()->all();

        $verified = [];
        $edges = [];
        foreach ($byCorrectionId as $corrId => $pair) {
            $rec = $records->get($corrId);
            if (!$rec || (string) $rec->kind !== BillCorrection::KIND || (int) $rec->student_class_id !== (int) $source->ID) {
                return null;
            }
            $origId = (int) $rec->original_invoice_id;
            $replId = (int) $rec->replacement_invoice_id;
            $amount = (int) $rec->amount;
            if ($amount < 1 || $origId === $replId || !isset($voidedIds[$origId]) || !isset($invoiceIds[$replId])) {
                return null;
            }
            $outs = $pair['transfer_out'] ?? [];
            $ins = $pair['transfer_in'] ?? [];
            if (count($outs) !== 1 || count($ins) !== 1) {
                return null;
            }
            $out = $outs[0];
            $in = $ins[0];
            if ((int) $out->InvoiceID !== $origId || (int) $out->Amount !== -$amount
                || (int) $in->InvoiceID !== $replId || (int) $in->Amount !== $amount) {
                return null;
            }
            $edges[$replId][] = $origId;
            $verified[(int) $out->id] = true;
            $verified[(int) $in->id] = true;
        }

        // Reject cycles in correction provenance graph.
        $state = [];
        $hasCycle = function (int $node) use (&$hasCycle, &$state, $edges): bool {
            $state[$node] = 1;
            foreach ($edges[$node] ?? [] as $next) {
                if (($state[$next] ?? 0) === 1 || (($state[$next] ?? 0) === 0 && $hasCycle($next))) {
                    return true;
                }
            }
            $state[$node] = 2;

            return false;
        };
        foreach (array_keys($edges) as $node) {
            if (($state[$node] ?? 0) === 0 && $hasCycle($node)) {
                return null;
            }
        }

        return $verified;
    }

    /**
     * Verify every Method='void' row on the active invoice cancels an exact-amount positive receipt 1-to-1.
     *
     * @param Collection<int, Payment> $payments
     * @return array<int, true>|null verified void payment IDs (null if any void row is unmatched or non-negative)
     */
    private function verifiedOffsetVoidIds(Invoice $invoice, Collection $payments): ?array
    {
        $voids = $payments->filter(fn (Payment $p) => strtolower((string) $p->Method) === 'void')->values();
        if ($voids->isEmpty()) {
            return [];
        }
        $receipts = $payments->filter(fn (Payment $p) => (int) $p->Amount > 0
            && !in_array(strtolower((string) $p->Method), ['void', 'refund', 'transfer_in', 'transfer_out', 'transfer_reversal_in', 'transfer_reversal_out'], true))->values();
        $usedReceiptIds = [];
        $verifiedVoidIds = [];
        foreach ($voids as $v) {
            if ((int) $v->Amount >= 0) {
                return null;
            }
        }
        $bound = $voids->filter(fn (Payment $v) => $v->payment_report_id !== null);
        $reportIds = $bound->pluck('payment_report_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        // A report represents a single entry, even if multiple positive rows point at it.
        if (count($reportIds) !== $bound->count()) {
            return null;
        }
        $reports = $reportIds === [] ? collect() : PaymentReport::query()
            ->whereIn('id', $reportIds)->orderBy('id')->lockForUpdate()
            ->get(['id', 'StudentID', 'StudentClassID', 'InvoiceID', 'payment_id', 'reported_amount'])->keyBy('id');
        $byReport = $receipts->whereNotNull('payment_report_id')->groupBy('payment_report_id');
        $byId = $receipts->keyBy('id');
        foreach ($bound as $v) {
            $reportId = (int) $v->payment_report_id;
            $report = $reports->get($reportId);
            $amount = abs((int) $v->Amount);
            // Old headers without an invoice are valid only when the course identifies this exact student.
            if (!$report || $reportId <= 0 || (int) $report->StudentID !== (int) $invoice->StudentID
                || ($report->InvoiceID !== null && (int) $report->InvoiceID !== (int) $invoice->id)
                || (int) $report->StudentClassID !== (int) $invoice->StudentClassID
                || $report->reported_amount === null || !BigRational::of((string) $report->reported_amount)->isEqualTo($amount)) {
                return null;
            }
            // Either direction alone may identify a legacy receipt. When both exist they must agree.
            $forward = $byReport->get($reportId);
            if ($forward && $forward->count() !== 1) {
                return null;
            }
            $match = $forward?->first() ?? $byId->get((int) $report->payment_id);
            if (!$match || isset($usedReceiptIds[(int) $match->id]) || (int) $match->Amount !== $amount
                || ($report->payment_id !== null && (int) $report->payment_id !== (int) $match->id)
                || ($match->payment_report_id !== null && (int) $match->payment_report_id !== $reportId)) {
                return null;
            }
            $usedReceiptIds[(int) $match->id] = true;
            $verifiedVoidIds[(int) $v->id] = true;
        }
        // Pass 2: legacy voids without payment_report_id may pair only with remaining unused same-amount receipts.
        foreach ($voids as $v) {
            if ((int) ($v->payment_report_id ?? 0) > 0) {
                continue;
            }
            $abs = abs((int) $v->Amount);
            $match = $receipts->first(fn (Payment $r) => !isset($usedReceiptIds[(int) $r->id])
                && (int) $r->Amount === $abs);
            if (!$match) {
                return null;
            }
            $usedReceiptIds[(int) $match->id] = true;
            $verifiedVoidIds[(int) $v->id] = true;
        }

        return $verifiedVoidIds;
    }

    /** @return array<int,true> source payments whose transfer provenance was verified */
    public function knownPayments(StudentClass $source, Invoice $invoice, Collection $payments, int $campusId): array
    {
        if (!Schema::hasTable('contract_subject_credit_transfers')) {
            return [];
        }
        $operations = SubjectCreditTransfer::where('source_student_class_id', $source->ID)->orderBy('id')->lockForUpdate()->get();
        $sourcePayments = $payments->keyBy('id');
        $allowed = [];
        foreach ($operations as $r) {
            if ((int) $r->student_id !== (int) $source->StudentID || (int) $r->campus_id !== $campusId
                || (int) $r->source_invoice_id !== (int) $invoice->id || (int) $r->lesson_minutes !== (int) $source->SessionDuration
                || !BigRational::of((string) $r->unit_price)->isEqualTo((string) $source->Rate)) {
                $this->refuse();
            }
            $out = $sourcePayments->get((int) $r->transfer_out_payment_id);
            $in = Payment::whereKey($r->transfer_in_payment_id)->lockForUpdate()->first();
            if (!$out || !$in || $out->Method !== 'transfer_out' || (int) $out->Amount !== -(int) $r->amount
                || $in->Method !== 'transfer_in' || (int) $in->Amount !== (int) $r->amount
                || (int) $in->InvoiceID !== (int) $r->target_invoice_id || isset($allowed[(int) $out->id])) {
                $this->refuse();
            }
            $allowed[(int) $out->id] = true;
            if ($r->reversed_at !== null) {
                $back = $sourcePayments->get((int) $r->reverse_in_payment_id);
                $reverseOut = Payment::whereKey($r->reverse_out_payment_id)->lockForUpdate()->first();
                if (!$back || !$reverseOut || $back->Method !== 'transfer_reversal_in' || (int) $back->Amount !== (int) $r->amount
                    || $reverseOut->Method !== 'transfer_reversal_out' || (int) $reverseOut->Amount !== -(int) $r->amount
                    || (int) $reverseOut->InvoiceID !== (int) $r->target_invoice_id || isset($allowed[(int) $back->id])) {
                    $this->refuse();
                }
                $allowed[(int) $back->id] = true;
            }
        }
        if ($operations->isNotEmpty()) {
            $base = fn ($rows) => collect($rows)
                ->filter(fn ($p) => !isset($allowed[(int) data_get($p, 'id')]))
                ->map(fn ($p) => ['id' => (int) data_get($p, 'id'), 'Amount' => (int) data_get($p, 'Amount'), 'Method' => (string) data_get($p, 'Method')])
                ->values()->all();
            if (SubjectCreditState::digest($base($operations->first()->source_before['payments'])) !== SubjectCreditState::digest($base($payments))) {
                $this->refuse();
            }
        }
        return $allowed;
    }

    private function refuse(): never
    {
        abort(response()->json(['message' => '先前轉用的帳務連結未能核對，請先對帳。', 'code' => 'subject_credit_funding_unclear'], 409));
    }
}
