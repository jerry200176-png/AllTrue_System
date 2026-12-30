<?php

namespace App\Models;

use Brick\Math\BigRational;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

/**
 * Durable #535 operation trace; Invoice/Payment remain the money authority.
 * @property int $student_id
 * @property int $source_student_class_id
 * @property int $template_student_class_id
 * @property int $target_student_class_id
 * @property int $source_invoice_id
 * @property int $target_invoice_id
 * @property int $transfer_out_payment_id
 * @property int $transfer_in_payment_id
 * @property int $created_by
 * @property int|null $allocation_group_id
 */
class SubjectCreditTransfer extends Model
{
    protected $table = 'contract_subject_credit_transfers';
    protected $fillable = [
        'operation_key', 'request_fingerprint', 'campus_id', 'student_id', 'source_student_class_id',
        'template_student_class_id', 'target_student_class_id', 'source_invoice_id', 'target_invoice_id',
        'transfer_out_payment_id', 'transfer_in_payment_id', 'sessions', 'amount', 'unit_price', 'lesson_minutes',
        'reason', 'created_by', 'source_before', 'source_after', 'target_after', 'reversed_at', 'reversed_by',
        'reverse_reason', 'reverse_out_payment_id', 'reverse_in_payment_id', 'allocation_group_id',
    ];
    protected $casts = [
        'source_before' => 'array', 'source_after' => 'array', 'target_after' => 'array', 'reversed_at' => 'datetime',
    ];

    public static function storageReady(): bool
    {
        return Schema::hasTable('contract_subject_credit_transfers')
            // The original new-batch flow remains usable before the optional group migration is installed.
            && Schema::hasColumns('contract_subject_credit_transfers', array_diff((new self())->getFillable(), ['allocation_group_id']))
            && Schema::hasColumns('StudentClass', ['SessionCount', 'SessionDuration', 'Rate', 'Charge', 'UsedSessions',
                'RemainingSessions', 'scheduling_policy', 'deduction_basis', 'standard_lesson_minutes', 'closed_reason']);
    }

    public static function assertBookingAllowed(int $courseId): void
    {
        // Fresh locking read: neither a preloaded course nor a request's earlier snapshot can grant spent credit.
        $course = $courseId > 0 ? DB::table('StudentClass')->where('ID', $courseId)->lockForUpdate()
            ->first(['ScheduleMode', 'SessionCount', 'UsedSessions']) : null;
        if (!$course || $course->ScheduleMode !== 'count' || (int) $course->SessionCount > (int) $course->UsedSessions
            || !Schema::hasTable('contract_subject_credit_transfers')) return;
        $operation = self::where(function ($q) use ($courseId) {
            $q->where('source_student_class_id', $courseId)->orWhere('target_student_class_id', $courseId);
        })->lockForUpdate()->first(['id']);
        if ($operation) {
            abort(response()->json(['message' => '這份合約的轉用額度已耗盡或已還原，不能再新增或變更堂次。', 'code' => 'subject_credit_closed_course'], 422));
        }
    }

    /** #6778: lessons of this course went to another subject and that move was not undone. Current read; caller holds the course row. */
    public static function hasLiveTransferFrom(int $sourceId): bool
    {
        return Schema::hasTable('contract_subject_credit_transfers')
            && self::where('source_student_class_id', $sourceId)->whereNull('reversed_at')->lockForUpdate()->first(['id']) !== null;
    }

    /**
     * FSD-2026-12-19-BATCH item 1: money that live cross-price transfers left paid on this source with no lesson
     * (source price × lessons given up − money moved). Never refunded, never charged again. Same-price rows give 0.
     */
    public static function keptRemainder(int $sourceId): int
    {
        if (!Schema::hasTable('contract_subject_credit_transfers')) return 0;
        return (int) self::where('source_student_class_id', $sourceId)->whereNull('reversed_at')->get(['sessions', 'amount', 'unit_price'])
            ->sum(fn ($r) => BigRational::of((string) $r->unit_price)->multipliedBy((int) $r->sessions)->minus((int) $r->amount)->toInt());
    }

    /** Original issued quantity proven by this workflow's first cash/confirmed-receipt snapshot. */
    public static function originalReceiptQuantity(PaymentReport $report, StudentClass $course): ?int
    {
        if ($course->ScheduleMode !== 'count' || !Schema::hasTable('contract_subject_credit_transfers')) return null;
        $first = self::where('source_student_class_id', $course->ID)->orderBy('id')->first(['source_before']);
        if (!$first) return null;
        $before = $first->source_before;
        $knownReport = collect($before['reports'] ?? [])->contains(fn ($r) => (int) $r['id'] === (int) $report->id && $r['status'] === 'confirmed');
        $knownCash = collect($before['payments'])->contains(fn ($p) => (int) $p['Amount'] > 0
            && (((int) $report->payment_id > 0 && (int) $p['id'] === (int) $report->payment_id)
                || ((int) ($p['payment_report_id'] ?? 0) > 0 && (int) $p['payment_report_id'] === (int) $report->id)));
        return $knownReport || $knownCash ? (int) $before['course']['SessionCount'] : null;
    }
}
