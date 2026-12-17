<?php

namespace App\Operations\Strategies;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Operations\PopOperationService;
use App\Services\Billing\ContractMoneyVerdict;
use App\Services\MonthlyBillingService;
use App\Services\MonthlyPeriodPaymentService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/** Single historical correction. The POP engine owns the authenticated approval, not this strategy. */
final class SettledReceiptCorrectionStrategy
{
    public const OPERATION = 'reviewed-settled-receipt-correction';
    public const KEYS = ['student_id', 'campus_id', 'course_id', 'invoice_id', 'report_id', 'payment_id', 'decision_reference', 'expected_state_hash'];
    private const PROOF = 'repair-proof';
    private const UNDO = 'repair-proof-rollback';

    public function __construct(private readonly SettledReceiptEvidence $evidence)
    {
    }

    public function preview(array $p): array
    {
        return DB::transaction(function () use ($p) {
            $graph = $this->evidence->capture($p, false);
            $cancel = $this->evidence->eligible($p, $graph);
            return ['state_hash' => $this->hash($graph), 'previous' => SettledReceiptEvidence::PREVIOUS,
                'corrected' => SettledReceiptEvidence::CORRECTED, 'cancel_count' => count($cancel),
                'lesson_count' => count(SettledReceiptEvidence::HELD)];
        });
    }

    /** For a refused headquarters preview only: which evidence checks refuse. */
    public function refusing(array $p, bool $reviewedCaseOnly = false): ?array
    {
        return DB::transaction(fn () => $this->evidence->refusing($p, $reviewedCaseOnly));
    }

    public function plan(array $p, array $context = []): array
    {
        try {
            $proof = $this->proof(self::PROOF);
            if ($proof) {
                $this->need(!$this->proof(self::UNDO) && $proof['request'] === ($context['operation_id'] ?? null)
                    && $proof['parameters_hash'] === $this->hash($p));
            } else {
                $this->need(hash_equals($this->preview($p)['state_hash'], $p['expected_state_hash']));
            }
            return ['ok' => true, 'parameters' => $p, 'digest' => $p['expected_state_hash']];
        } catch (RuntimeException) {
            return ['ok' => false, 'errors' => ['settled_receipt_precondition_failed']];
        }
    }

    public function execute(array $plan, array $context): array
    {
        return DB::transaction(function () use ($plan, $context) {
            $p = $plan['parameters'] ?? [];
            $request = $this->request($context);
            $this->need(($plan['ok'] ?? false) === true && ($plan['digest'] ?? null) === ($p['expected_state_hash'] ?? '')
                && $this->hash($p) === $request->parameters_hash);

            $before = $this->evidence->capture($p, true);
            if ($existing = $this->proof(self::PROOF, true)) {
                $this->need(!$this->proof(self::UNDO, true) && $existing['request'] === $request->id
                    && $existing['parameters_hash'] === $request->parameters_hash && $existing['after'] === $this->hash($before));
                return ['ok' => true, 'already_applied' => true, 'updated' => 0, 'snapshot' => $this->reference($existing)];
            }

            $this->need(($request->status === 'approved' || $this->retriesFailedExecute($request))
                && hash_equals($this->hash($before), $p['expected_state_hash']));
            $cancel = $this->evidence->eligible($p, $before);
            $created = $this->correct($p, $cancel);
            $after = $this->evidence->capture($p, true);
            $this->checkOutcome($p, $before, $after, $cancel, $created);

            // Store only the exact inverse, never a student's notes, credentials or full raw graph.
            $proof = [
                'request' => $request->id, 'parameters_hash' => $request->parameters_hash, 'created' => $created,
                'invoice' => Arr::only($before['invoices'][0], ['TotalAmount', 'PaidAmount', 'updated_at', 'billing_snapshot']),
                'report' => Arr::only($before['reports'][0], ['status', 'voided_at', 'voided_by', 'void_reason', 'updated_at']),
                'course_charge' => $before['courses'][0]['Charge'], 'lessons' => [],
                'after' => $this->hash($after),
            ];
            foreach ($before['sessions'] as $row) {
                if (in_array((int) $row['id'], $cancel, true)) {
                    $proof['lessons'][(int) $row['id']] = $row['updated_at'];
                }
            }
            $this->persist($proof, $p, $context, self::PROOF);
            return ['ok' => true, 'updated' => 1, 'snapshot' => $this->reference($proof)];
        });
    }

    /** The engine's explicit Pi-local retry: the earlier attempt failed whole and left its failure receipt, nothing else. */
    private function retriesFailedExecute(object $request): bool
    {
        $records = DB::table('pop_execution_records')->where('operation_id', $request->id);
        return $request->status === 'failed'
            && (clone $records)->where('phase', 'execute')->where('result', 'failed')->where('payload->failure_reason', 'execution_failed')->exists()
            && !(clone $records)->where('phase', 'execute')->where('result', 'succeeded')->exists()
            && !(clone $records)->where('phase', 'rollback')->exists();
    }

    private function correct(array $p, array $cancel): array
    {
        $course = StudentClass::query()->findOrFail($p['course_id']);
        $invoice = Invoice::query()->findOrFail($p['invoice_id']);
        $old = PaymentReport::query()->findOrFail($p['report_id']);
        $this->need(DB::table('ClassSession')->where('StudentClassID', $p['course_id'])->whereIn('id', $cancel)
            ->where('Status', 'scheduled')->update(['Status' => 'cancelled', 'updated_at' => now()]) === 4);
        $billing = app(MonthlyBillingService::class);
        $summary = $billing->summarizePeriod($course, '2026-07');
        $fee = SettledReceiptEvidence::CORRECTED;
        $this->need($summary['charge'] === $fee && $summary['period_sessions'] === 2
            && $billing->summarizePeriod($course, '2026-08')['charge'] === 0
            && $billing->summarizePeriod($course, '2026-09')['period_sessions'] === 0);
        $summary['sessions'] = $billing->billableSessionDetailsForPeriod($course, '2026-07');
        $summary['period_start'] = '2026-07-02';
        $summary['period_end'] = '2026-09-04';
        $held = $summary['sessions'];
        $this->need(array_column($held, 'date') === SettledReceiptEvidence::HELD
            && array_column($held, 'status') === ['attended', 'attended']);
        $summary['version'] = 1;
        $summary['source'] = 'monthly_billable_sessions';
        $summary['billing_period'] = '2026-09';
        $item = InvoiceItem::create(['InvoiceID' => $p['invoice_id'], 'StudentClassID' => $p['course_id'],
            'Amount' => $fee, 'PeriodStart' => $summary['period_start'], 'PeriodEnd' => $summary['period_end'],
            'Description' => '2026/07/03、07/10 兩堂課，每堂 2,500 元']);
        $invoice->forceFill(['TotalAmount' => $fee, 'PaidAmount' => $fee, 'billing_snapshot' => $summary])->saveOrFail();

        // Follow the existing internal void convention. No refund, credit balance, transfer of funds or notification.
        $reason = '轉帳金額登錄更正，未退款';
        // Monthly receipts use PaidAt. This correction neither moves cash today nor resets its age.
        $paidAt = Payment::query()->findOrFail($p['payment_id'])->getRawOriginal('PaidAt');
        $void = Payment::create(['InvoiceID' => $p['invoice_id'], 'payment_report_id' => $p['report_id'],
            'PaidAt' => $paidAt, 'Method' => 'void', 'Amount' => -SettledReceiptEvidence::PREVIOUS, 'Note' => $reason]);
        $old->forceFill(['status' => 'voided', 'voided_at' => now(), 'void_reason' => $reason])->saveOrFail();
        $replacement = PaymentReport::create($old->only(['StudentID', 'StudentClassID', 'InvoiceID', 'billing_period',
            'reported_by_name', 'payment_date', 'payment_method', 'account_last5']) + [
            'status' => 'confirmed', 'reported_amount' => $fee, 'confirmed_at' => $old->getRawOriginal('confirmed_at'), 'note' => $reason,
            'report_token_hash' => hash('sha256', Str::random(64)), 'token_expires_at' => now(),
            'backfill_note' => 'Correction of report #'.$p['report_id'],
        ]);
        $new = Payment::create(['InvoiceID' => $p['invoice_id'], 'PaidAt' => $paidAt, 'Method' => 'transfer',
            'Amount' => $fee, 'payment_report_id' => $replacement->getKey(), 'Note' => $reason]);
        $replacement->forceFill(['payment_id' => $new->getKey()])->saveOrFail();
        $course->forceFill(['Charge' => $fee])->saveOrFail();

        return ['line' => $item->getKey(), 'void' => $void->getKey(), 'replacement' => $replacement->getKey(), 'entry' => $new->getKey()];
    }

    private function checkOutcome(array $p, array $before, array $after, array $cancel, array $created): void
    {
        foreach (['student', 'mirrors', 'schedules'] as $part) {
            $this->need($before[$part] === $after[$part]);
        }
        foreach ($before['sessions'] as $k => $s) {
            $current = $after['sessions'][$k];
            if (in_array((int) $s['id'], $cancel, true)) {
                $s['Status'] = 'cancelled';
                $s['updated_at'] = $current['updated_at'];
                if (array_key_exists('ActiveSlotFlag', $s)) {
                    $this->need(in_array($s['ActiveSlotFlag'], [1, '1'], true));
                    $s['ActiveSlotFlag'] = null;
                }
            }
            $this->need($s === $current);
        }
        $fee = SettledReceiptEvidence::CORRECTED;
        $this->need(count($after['items']) === 1 && count($after['payments']) === 3 && count($after['reports']) === 2
            && $after['payments'][0] === $before['payments'][0] && $after['reports'][0]['status'] === 'voided'
            && $after['reports'][1]['status'] === 'confirmed' && (int) $after['reports'][1]['reported_amount'] === $fee
            && (int) $after['reports'][1]['payment_id'] === (int) $after['payments'][2]['id']
            && (int) $after['payments'][1]['payment_report_id'] === $p['report_id']
            && (int) $after['payments'][2]['payment_report_id'] === (int) $after['reports'][1]['id']
            && array_column($after['payments'], 'Method') === ['transfer', 'void', 'transfer']
            && array_map('intval', array_column($after['payments'], 'Amount')) === [SettledReceiptEvidence::PREVIOUS, -SettledReceiptEvidence::PREVIOUS, $fee]);
        $this->need($created === $this->createdIds($after));
        $invoice = $after['invoices'][0];
        $allowedInvoice = ['TotalAmount', 'PaidAmount', 'billing_snapshot', 'updated_at'];
        $allowedReport = ['status', 'voided_at', 'void_reason', 'updated_at'];
        $old = $after['reports'][0];
        $replacement = $after['reports'][1];
        $copied = ['StudentID', 'StudentClassID', 'InvoiceID', 'billing_period', 'payment_date', 'payment_method', 'reported_by_name', 'account_last5'];
        $this->need(Arr::except($invoice, $allowedInvoice) === Arr::except($before['invoices'][0], $allowedInvoice)
            && Arr::except($old, $allowedReport) === Arr::except($before['reports'][0], $allowedReport)
            && $old['voided_at'] && $old['void_reason'] && Arr::only($old, $copied) === Arr::only($replacement, $copied)
            && $replacement['confirmed_at'] === $old['confirmed_at']
            && $after['payments'][1]['PaidAt'] === $after['payments'][0]['PaidAt']
            && $after['payments'][2]['PaidAt'] === $after['payments'][0]['PaidAt']);
        $item = $after['items'][0];
        $this->need((int) $item['StudentClassID'] === $p['course_id'] && $item['PeriodStart'] === '2026-07-02'
            && $item['PeriodEnd'] === '2026-09-04' && (int) $item['InvoiceID'] === $p['invoice_id']);
        $snapshot = json_decode($invoice['billing_snapshot'], true, 512, JSON_THROW_ON_ERROR);
        $this->need($snapshot['billing_period'] === $invoice['billing_period'] && $snapshot['charge'] === $fee
            && $snapshot['period_sessions'] === 2 && array_column($snapshot['sessions'], 'date') === SettledReceiptEvidence::HELD
            && array_column($snapshot['sessions'], 'class_session_id') === collect($before['sessions'])
                ->whereStrict('Status', 'attended')->sortBy('SessionDate')->pluck('id')->all());
        foreach ([$invoice['TotalAmount'], $invoice['PaidAmount'], $item['Amount'], $replacement['reported_amount'], $after['payments'][2]['Amount']] as $amount) {
            $this->need(\Brick\Math\BigDecimal::of($amount)->isEqualTo($fee));
        }
        $expected = $before['courses'][0];
        $expected['Charge'] = $after['courses'][0]['Charge'];
        $this->need($expected === $after['courses'][0] && (int) $expected['Charge'] === $fee);
        $course = StudentClass::query()->findOrFail($p['course_id']);
        $resolver = app(ContractMoneyVerdict::class);
        $v = $resolver->forCourse($course);
        $this->need([$v->status, $v->owed, $v->applied, $v->outstanding, $v->overpaid] === ['paid', $fee, $fee, 0, 0]
            && array_column($resolver->lessons($course), 'payment') === ['paid', 'paid']
            && app(MonthlyPeriodPaymentService::class)->batch(collect([$course]))[$p['course_id']]['review_reasons'] === []
            && app(MonthlyBillingService::class)->unbilledPeriodFor($course) === null);
    }

    private function createdIds(array $graph): array
    {
        $this->need(count($graph['items']) === 1 && count($graph['payments']) === 3 && count($graph['reports']) === 2);
        return ['line' => $graph['items'][0]['id'], 'void' => $graph['payments'][1]['id'],
            'replacement' => $graph['reports'][1]['id'], 'entry' => $graph['payments'][2]['id']];
    }

    public function verify(array $plan, array $result): array
    {
        try {
            return DB::transaction(function () use ($plan, $result) {
                $this->need(($result['ok'] ?? null) === true && ($plan['ok'] ?? null) === true);
                $reference = $result['snapshot'] ?? [];
                $p = $plan['parameters'] ?? [];
                $this->need(is_array($p) && is_array($reference) && ($plan['digest'] ?? null) === ($p['expected_state_hash'] ?? ''));
                $state = $this->evidence->capture($p, true);
                $proof = $this->proof(self::PROOF, true);
                $this->need($proof && $this->hash($this->reference($proof)) === $this->hash($reference) && !$this->proof(self::UNDO, true)
                    && $this->hash($p) === $proof['parameters_hash'] && $proof['after'] === $this->hash($state));
                return ['ok' => true, 'checks' => ['settled_receipt_scope', 'exact_repair_state']];
            });
        } catch (RuntimeException) {
            return ['ok' => false, 'checks' => ['settled_receipt_verification_failed']];
        }
    }

    public function rollback(array $snapshot, array $context): array
    {
        return DB::transaction(function () use ($snapshot, $context) {
            $request = $this->request($context);
            $p = json_decode($request->parameters, true, 512, JSON_THROW_ON_ERROR);
            $current = $this->evidence->capture($p, true);
            $proof = $this->proof(self::PROOF, true);
            $this->need($proof && $proof['request'] === $request->id && $proof['parameters_hash'] === $request->parameters_hash
                && $this->hash($snapshot) === $this->hash($this->reference($proof)));
            if ($this->proof(self::UNDO, true)) {
                $this->need($this->hash($current) === $p['expected_state_hash']);
                return ['ok' => true, 'already_rolled_back' => true, 'restored' => 0];
            }
            $this->need($request->status !== 'rolled_back' && $this->hash($current) === $proof['after']
                && $this->hash($proof['created']) === $this->hash($this->createdIds($current)));
            $added = $proof['created'];
            // Invert only the rows introduced by this request. Both repair receipts remain in POP.
            $replacement = DB::table('payment_reports')->where('id', $added['replacement'])->where('InvoiceID', $p['invoice_id']);
            $this->need($replacement->update(['payment_id' => null]) === 1);
            $this->need(DB::table('Payment')->where('InvoiceID', $p['invoice_id'])
                ->whereIn('id', [$added['entry'], $added['void']])->delete() === 2);
            $this->need($replacement->delete() === 1);
            $this->need(DB::table('InvoiceItem')->where('id', $added['line'])->where('InvoiceID', $p['invoice_id'])->delete() === 1);
            DB::table('payment_reports')->where('id', $p['report_id'])->update($proof['report']);
            DB::table('Invoice')->where('id', $p['invoice_id'])->update($proof['invoice']);
            DB::table('StudentClass')->where('ID', $p['course_id'])->update(['Charge' => $proof['course_charge']]);
            foreach ($proof['lessons'] as $id => $timestamp) {
                $this->need(DB::table('ClassSession')->where('id', $id)->where('StudentClassID', $p['course_id'])
                    ->where('Status', 'cancelled')->update(['Status' => 'scheduled', 'updated_at' => $timestamp]) === 1);
            }
            $this->need(hash_equals($p['expected_state_hash'], $this->hash($this->evidence->capture($p, true))));
            $this->persist($proof, $p, $context, self::UNDO);
            return ['ok' => true, 'restored' => 1];
        });
    }

    private function request(array $context): object
    {
        $this->need(Str::isUuid($context['operation_id'] ?? '') && is_string($context['actor'] ?? null)
            && trim($context['actor']) !== '');
        $request = DB::table('pop_operation_requests')->where('id', $context['operation_id'])->lockForUpdate()->first();
        $this->need($request && $request->strategy_id === self::class && $request->operation_id === self::OPERATION
            && preg_match('/\Auser:[1-9][0-9]*\z/', (string) $request->actor) === 1
            && in_array($request->status, ['approved', 'verifying', 'succeeded', 'verification_failed', 'failed', 'rolled_back'], true)
            && $request->parameters_hash === $this->hash(json_decode($request->parameters, true, 512, JSON_THROW_ON_ERROR)));
        return $request;
    }

    private function reference(array $proof): array
    {
        return ['request_id' => $proof['request'], 'proof_hash' => $this->hash($proof)];
    }

    private function proof(string $phase, bool $lock = false): ?array
    {
        $row = DB::table('pop_execution_records')->where('id', $this->proofId($phase))
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (!$row) {
            return null;
        }
        $proof = json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->need($row->phase === $phase && $row->result === 'succeeded' && $proof['request'] === $row->operation_id
            && $row->attempt_key === $row->operation_id.':'.$phase && $row->idempotency_key === $row->attempt_key
            && $row->execution_id === $row->id);
        return $proof;
    }

    /** One proof per phase for this case, even if the caller changes request or idempotency key. */
    private function proofId(string $phase): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_OID, 'alltrue:'.self::OPERATION.':'.$phase)->toString();
    }

    private function persist(array $proof, array $p, array $context, string $phase): void
    {
        $id = $this->proofId($phase);
        $key = $proof['request'].':'.$phase;
        DB::table('pop_execution_records')->insert(['id' => $id, 'execution_id' => $id, 'operation_id' => $proof['request'],
            'phase' => $phase, 'result' => 'succeeded', 'attempt_key' => $key, 'idempotency_key' => $key,
            'snapshot' => json_encode($proof, JSON_THROW_ON_ERROR), 'actor' => substr($context['actor'], 0, 128),
            'payload' => json_encode(['kind' => self::class], JSON_THROW_ON_ERROR),
            'correlation_id' => (string) Str::uuid(), 'created_at' => now()]);
        SecurityAuditEvent::append('billing.settled_receipt.'.$phase, 'success', [
            'actor_type' => 'pop-runner', 'subject_type' => 'invoice', 'subject_id' => $p['invoice_id'],
            'campus_id' => $p['campus_id'], 'correlation_id' => $proof['request'],
        ], ['operation_id' => $proof['request'], 'reason_code' => 'settled_receipt_correction'], true);
    }

    private function hash(array $data): string
    {
        return hash('sha256', json_encode(PopOperationService::canonicalParameters($data), JSON_THROW_ON_ERROR));
    }

    private function need(bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException('settled_receipt_proof_or_state_mismatch');
        }
    }
}
