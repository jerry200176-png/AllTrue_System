<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $StudentID
 * @property int|null $StudentClassID
 * @property string $IssueDate
 * @property string|null $DueDate
 * @property int $TotalAmount
 * @property int $PaidAmount
 * @property string $Status
 * @property string|null $ScheduleModeAtIssue
 * @property string $Note
 * @property string|null $billing_period
 * @property array<string, mixed>|null $billing_snapshot
 * @property string|null $zero_amount_reason
 * @property string|null $reconciled_at
 * @property int|null $reconciled_by
 * @property \Carbon\CarbonInterface|null $created_at
 * @property \Carbon\CarbonInterface|null $updated_at
 * @property \Illuminate\Database\Eloquent\Collection<int, \App\Models\InvoiceItem> $items
 * @property \Illuminate\Database\Eloquent\Collection<int, \App\Models\Payment> $payments
 * @property \App\Models\StudentClass|null $studentClass
 * @property int|null $campus_id Optional projection/aggregate attribute; no schema change.
 * @property string|null $campus_name Optional projection/aggregate attribute; no schema change.
 */
class Invoice extends Model
{
    /** #3991 (Founder 2026-10-13): a NT$0 bill exists only when marked 免費／贈送; a missing or 0 fee is never free. */
    public const ZERO_REASON_FREE_GIFT = 'free_gift';

    public const ZERO_REASON_FREE_GIFT_LABEL = '免費／贈送';

    /** #4018 (Founder 2026-10-29): a renewal discounted to NT$0 is settled; the renewal sets this with the approver in reconciled_by and the discount snapshot as evidence. */
    public const ZERO_REASON_FULL_DISCOUNT = 'full_discount';

    public const ZERO_REASON_FULL_DISCOUNT_LABEL = '全額折扣';

    /**
     * Founder 2026-12-06: a monthly renewal's bill is an 預估 until the month is held. An estimate is shown, never owed:
     * it is outside every unpaid/partial set, takes no payment, and billing:finalize-monthly-estimates turns it into a
     * normal unpaid bill (priced from held lessons, due 7 days later) once its month has ended.
     */
    public const STATUS_ESTIMATE = 'estimate';

    public const ESTIMATE_ISSUED_EVENT = 'invoice.estimate_issued';

    public const ESTIMATE_REFUSAL = '這是預估學費帳單，月底依實際上課結算後才會開正式繳費單，目前不能收款。沒有登記任何款項。';

    public function isEstimate(): bool
    {
        return (string) $this->getAttribute('Status') === self::STATUS_ESTIMATE;
    }

    /**
     * #3991 / #4657: label of the course's live NT$0 bill marked 免費／贈送 or 全額折扣, else null. A corrected charge
     * on such a bill would leave Status=paid with a positive total that can be neither paid nor voided, so a charge or
     * billing correction must refuse until it is voided.
     */
    public static function markedZeroBillLabel(int $studentClassId): ?string
    {
        $reason = self::query()->scopes('notVoided')->where('StudentClassID', $studentClassId)
            ->whereIn('zero_amount_reason', [self::ZERO_REASON_FREE_GIFT, self::ZERO_REASON_FULL_DISCOUNT])->value('zero_amount_reason');

        return match ($reason) {
            self::ZERO_REASON_FREE_GIFT => self::ZERO_REASON_FREE_GIFT_LABEL,
            self::ZERO_REASON_FULL_DISCOUNT => self::ZERO_REASON_FULL_DISCOUNT_LABEL,
            default => null,
        };
    }

    protected static function booted(): void
    {
        static::updated(function (Invoice $invoice): void {
            if ($invoice->wasChanged('Status') && $invoice->getRawOriginal('Status') === self::STATUS_ESTIMATE
                && $invoice->Status === 'unpaid' && $invoice->ScheduleModeAtIssue === 'date') {
                SecurityAuditEvent::append(self::ESTIMATE_ISSUED_EVENT, 'success', [
                    'subject_type' => 'invoice', 'subject_id' => $invoice->getKey(),
                ]);
            }
        });

        // A waived (確認不收) contract is terminal: no new billing line may point at it.
        static::creating(function (Invoice $row): void {
            if ($closure = StudentClass::terminalClosureInDb((int) $row->getAttribute('StudentClassID'))) {
                abort(422, $closure === 'refunded' ? StudentClass::REFUNDED_MESSAGE : '此合約已確認不收，不能再建立帳單');
            }
        });
    }

    protected $table = 'Invoice';

    protected $fillable = [
        'StudentID',
        'StudentClassID',
        'IssueDate',
        'DueDate',
        'TotalAmount',
        'PaidAmount',
        'Status',
        'ScheduleModeAtIssue',
        'Note',
        'reconciled_at',
        'reconciled_by',
        'billing_period',
        'billing_snapshot',
        'zero_amount_reason',
    ];

    protected $casts = [
        'billing_snapshot' => 'array',
    ];

    public function isMarkedFreeGift(): bool
    {
        return (string) $this->getAttribute('zero_amount_reason') === self::ZERO_REASON_FREE_GIFT;
    }

    public function isFullDiscount(): bool
    {
        return (string) $this->getAttribute('zero_amount_reason') === self::ZERO_REASON_FULL_DISCOUNT;
    }

    /**
     * #3991 review: the mark settles a term only while its course still has no fee on record (a fee added by any path voids its effect).
     * #4017: a caller checking many terms of one course passes courseHasFee() read once.
     */
    public function freeGiftHolds(?StudentClass $course, ?bool $courseHasFee = null): bool
    {
        // #4018: a full-discount term settles while its bill stays NT$0 (the course has a fee by design); a fee added later bills a positive amount.
        if ($this->isFullDiscount()) {
            // Fail closed: settled only while this bill is NT$0, the snapshot says final 0, the course still charges 0 and no other live positive bill exists for its period.
            return $course !== null && (int) $this->getAttribute('TotalAmount') === 0
                && (int) ($this->billing_snapshot['final_amount'] ?? -1) === 0
                && (int) ($course->Charge ?? 0) === 0
                && !self::courseHasPositiveBill($course, $this->billing_period);
        }

        return $this->isMarkedFreeGift() && $course !== null && !($courseHasFee ?? self::courseHasFee($course));
    }

    /** #3991: a fee or money on record (rate, charge, package, legacy Paid/Pay/PayDate, live priced amendment, positive live bill line) rules out 免費／贈送. */
    public static function courseHasFee(StudentClass $course): bool
    {
        return (int) ($course->Paid ?? 0) === 1 || (int) ($course->Pay ?? 0) > 0 || !empty($course->PayDate) || (float) ($course->Rate ?? 0) > 0 || (int) ($course->Charge ?? 0) > 0 || (int) ($course->PackageID ?? 0) > 0
            || StudentClassPricingAmendment::query()->where('student_class_id', $course->ID)->whereNull('voided_at')->where('rate', '>', 0)->exists()
            || self::courseHasPositiveBill($course);
    }

    /** A live positive bill, or a positive line, naming the course; $period limits it to that billing period (or an undated bill); $openOnly skips a bill its payments already cover. */
    public static function courseHasPositiveBill(StudentClass $course, ?string $period = null, bool $openOnly = false): bool
    {
        return self::query()->scopes('notVoided')->where(fn ($q) => $q->where(fn ($a) => $a->where('StudentClassID', $course->ID)->where('TotalAmount', '>', 0)) // a positive bill on the course itself
            ->orWhereIn('id', InvoiceItem::query()->where('StudentClassID', $course->ID)->where('Amount', '>', 0)->select('InvoiceID')))
            ->when($period !== null, fn ($q) => $q->where(fn ($p) => $p->whereNull('billing_period')->orWhere('billing_period', $period)))
            ->when($openOnly, fn ($q) => $q->whereRaw('Invoice.TotalAmount > ' . self::netPaidSql()))->exists();
    }

    /** Existing positive bills that carry a standalone count contract on an item, outside its own header. */
    public static function standaloneCountLineBills(array $courseIds, ?array $campusIds = null): Builder
    {
        return DB::table('InvoiceItem as line')
            ->join('Invoice', 'Invoice.id', '=', 'line.InvoiceID')
            ->join('StudentClass as course', 'course.ID', '=', 'line.StudentClassID')
            ->whereIn('course.ID', $courseIds)
            ->whereColumn('Invoice.StudentID', 'course.StudentID')
            ->where(fn ($q) => $q->whereNull('Invoice.StudentClassID')->orWhereColumn('Invoice.StudentClassID', '!=', 'course.ID'))
            ->where(fn ($q) => $q->whereNull('Invoice.Status')->orWhere('Invoice.Status', '!=', 'void'))
            ->where(fn ($q) => $q->whereNull('course.ScheduleMode')->orWhere('course.ScheduleMode', 'count'))
            ->where(fn ($q) => $q->whereNull('course.PackageID')->orWhere('course.PackageID', 0))
            ->where(fn ($q) => $q->whereNull('course.closed_reason')->orWhereNotIn('course.closed_reason', StudentClass::TERMINAL_MONEY_CLOSURES))
            ->where('Invoice.TotalAmount', '>', 0)
            ->where('line.Amount', '>', 0)
            ->when($campusIds !== null, fn ($q) => $q->join('Student', 'Student.id', '=', 'course.StudentID')
                ->whereIn('Student.CampusID', $campusIds));
    }

    /**
     * #5866: live monthly package month bills (PackageMonthBill) that carry a member on a line, outside its own header.
     * The JSON source is checked by the caller (PackageMonthBill::isOf) so the query stays portable.
     */
    public static function packageMonthLineBills(array $courseIds): Builder
    {
        return DB::table('InvoiceItem as line')
            ->join('Invoice', 'Invoice.id', '=', 'line.InvoiceID')
            ->join('StudentClass as course', 'course.ID', '=', 'line.StudentClassID')
            ->whereIn('course.ID', $courseIds)
            ->whereColumn('Invoice.StudentID', 'course.StudentID')
            ->whereColumn('Invoice.StudentClassID', '!=', 'course.ID')
            ->where(fn ($q) => $q->whereNull('Invoice.Status')->orWhere('Invoice.Status', '!=', 'void'))
            ->where('course.ScheduleMode', 'date')->where('course.PackageID', '>', 0)
            ->whereNotNull('Invoice.billing_snapshot')
            ->where('Invoice.TotalAmount', '>', 0);
    }

    /** #4005: priced evidence beyond the course's own columns: a live priced amendment, or a positive live bill (line) naming the course ($openOnly: still owing). */
    public static function courseHasBillEvidence(StudentClass $course, bool $openOnly = false): bool
    {
        return StudentClassPricingAmendment::query()->where('student_class_id', $course->ID)->whereNull('voided_at')->where('rate', '>', 0)->exists()
            || self::courseHasPositiveBill($course, null, $openOnly);
    }

    public function scopeNotVoided($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('Status')->orWhere('Status', '!=', 'void');
        });
    }

    /** A stale header cannot contribute money to a different student's course report. */
    public function scopeForLinkedCourseOwner($query)
    {
        return $query->whereExists(fn (Builder $course) => $course->selectRaw('1')
            ->from('StudentClass as invoice_course')
            ->whereColumn('invoice_course.ID', 'Invoice.StudentClassID')
            ->whereColumn('invoice_course.StudentID', 'Invoice.StudentID'));
    }

    public function scopeActiveBill($query)
    {
        return $query->where(fn ($bill) => $bill->whereNull('Invoice.Status')
            ->orWhereNotIn('Invoice.Status', ['void', 'cancelled']));
    }

    /**
     * A bill's status from its resolver projection (Payment rows are the truth, #3864): settled when nothing is outstanding,
     * partial while some money is applied, else unpaid. Shared by confirm(), BillingController and the receipt move (#5113).
     *
     * @param array<string, mixed> $projection InvoiceAmountReconciliationService::resolve()
     */
    public static function statusFromProjection(array $projection): string
    {
        return (int) $projection['outstanding_amount'] <= 0 ? 'paid' : ((int) $projection['net_applied'] > 0 ? 'partial' : 'unpaid');
    }

    /** void()'s status after a reversal, from the stored paid amount left and the stored total. */
    public static function statusAfterReversal(int $paidLeft, int $totalAmount): string
    {
        return $paidLeft <= 0 ? 'unpaid' : ($paidLeft < $totalAmount ? 'partial' : 'paid');
    }

    /**
     * Whether a course still has a live (non-void) bill to back its settlement. When money comes off a void bill and none is
     * left, the payable resolver would read the stale Paid flag itself as paid, so callers clear the flag instead (void(), #436;
     * the receipt move, #5113).
     */
    public static function courseHasLiveBill(int $courseId): bool
    {
        return self::courseHasOwnLiveBill($courseId)
            || self::standaloneCountLineBills([$courseId])->exists();
    }

    public static function courseHasOwnLiveBill(int $courseId): bool
    {
        return self::query()->where('StudentClassID', $courseId)->notVoided()->exists();
    }

    /**
     * SQL: this invoice's net applied Payment rows (positive non-void minus every reversal), the same rule as
     * InvoiceAmountReconciliationService. For SQL pre-filters only; the resolver still decides the real amount.
     */
    public static function netPaidSql(string $invoice = 'Invoice'): string
    {
        return "GREATEST(0, (SELECT COALESCE(SUM(CASE WHEN P.Amount > 0 AND COALESCE(P.Method, '') <> 'void' THEN P.Amount"
            . " WHEN P.Amount < 0 OR P.Method = 'void' THEN -ABS(P.Amount) ELSE 0 END), 0) FROM Payment P WHERE P.InvoiceID = $invoice.id))";
    }

    /**
     * SQL: a non-void invoice that may still owe. Payment rows are the truth (Founder Q2, R28): a stored Status of
     * "paid" whose Payment rows fall short still owes (#3781). Whether a PAID shared package's member stale-paid bill
     * reopens the package is undecided (#3785 hold), so those keep the stored Status; an unpaid package holds nothing.
     */
    public static function mayOweSql(string $invoice = 'Invoice'): string
    {
        return "($invoice.Status IS NULL OR $invoice.Status NOT IN ('paid', 'void', 'estimate')"
            . " OR ($invoice.Status = 'paid' AND $invoice.TotalAmount > " . self::netPaidSql($invoice)
            . " AND NOT EXISTS (SELECT 1 FROM StudentClass PS JOIN course_packages CP ON CP.id = PS.PackageID"
            . " WHERE PS.ID = $invoice.StudentClassID AND CP.paid = 1)))";
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Student, $this> */
    public function student()
    {
        return $this->belongsTo(Student::class, 'StudentID', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<InvoiceItem, $this> */
    public function items()
    {
        return $this->hasMany(InvoiceItem::class, 'InvoiceID', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<Payment, $this> */
    public function payments()
    {
        return $this->hasMany(Payment::class, 'InvoiceID', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<StudentClass, $this> */
    public function studentClass()
    {
        return $this->belongsTo(StudentClass::class, 'StudentClassID', 'ID');
    }

    /**
     * #934: true only when we know the mode at issue AND it has since changed.
     * NULL ScheduleModeAtIssue (every pre-existing row) always returns false —
     * "unknown" is not "stale", so old invoices never get a false-positive badge.
     */
    public function billingModeChangedSinceIssue(): bool
    {
        if (!$this->ScheduleModeAtIssue) {
            return false;
        }
        $current = $this->studentClass?->ScheduleMode;
        return $current !== null && $current !== $this->ScheduleModeAtIssue;
    }
}
