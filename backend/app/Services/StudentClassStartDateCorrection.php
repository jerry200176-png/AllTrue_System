<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentReport;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Support\DeadlockRetry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * #6627: correct a contract's StartDate when lessons are dated before it, without the session rebuild a course edit runs.
 *
 * Only earlier, and never past the first lesson. StartDate is the only column written: no lesson, counter, Charge, EndDate,
 * bill or package ledger changes. In doubt it refuses.
 */
final class StudentClassStartDateCorrection
{
    /** Only an explicit false writes: a null or empty dry_run is a 422, a missing one is a preview. */
    public const RULES = [
        'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
        'reason' => ['required', 'string', 'max:255'],
        'dry_run' => ['sometimes', 'boolean'],
    ];

    /**
     * @param array{start_date: string, reason: string, dry_run?: bool|int|string} $data validated by RULES
     * @return array{status: int, body: array<string, mixed>}
     */
    public function correct(StudentClass $course, array $data, ?int $actorId): array
    {
        $new = $data['start_date'];
        $dryRun = filter_var($data['dry_run'] ?? true, FILTER_VALIDATE_BOOLEAN);

        return DB::transaction(function () use ($course, $new, $data, $dryRun, $actorId): array {
            $locked = StudentClass::query()->whereKey($course->getKey())->lockForUpdate()->firstOrFail();
            $old = ContractSessionSchedule::normalizeDateString($locked->getAttribute('StartDate'));
            $context = [
                'actor_type' => 'user', 'actor_id' => $actorId,
                'subject_type' => 'student_class', 'subject_id' => $locked->getKey(),
                'campus_id' => (int) ($locked->student?->CampusID ?: 0) ?: null,
            ];
            if ($refusal = $this->refusal($locked, $old, $new)) {
                [$status, $code, $message] = $refusal;
                if (!$dryRun) {
                    SecurityAuditEvent::append('student_class.edit_blocked', 'blocked', $context, ['reason_code' => $code, 'http_status' => $status]);
                }

                return ['status' => $status, 'body' => ['message' => $message . '沒有修改任何資料。', 'code' => $code]];
            }
            if (!$dryRun && $new !== $old) {
                // A query update, not save(): the model's saving hook may also clear agreed_renewal_price.
                StudentClass::query()->whereKey($locked->getKey())->update(['StartDate' => $new]);
                SecurityAuditEvent::append('student_class.start_date_correction', 'success', $context, [
                    'previous_start_date' => $old, 'new_start_date' => $new,
                    'reason_hash' => hash('sha256', $data['reason']), 'reason_code' => 'start_date_correction', 'outcome' => 'success',
                ], required: true); // the previous date lives only here: no audit row, no change
            }

            return ['status' => 200, 'body' => [
                'dry_run' => $dryRun,
                'before' => ['start_date' => $old],
                'after' => ['start_date' => $new],
                'lessons_before_new_start' => $this->lessons($locked)->whereDate('SessionDate', '<', $new)->count(),
                'lessons_unchanged' => true, // nothing here writes a lesson
            ]];
        }, DeadlockRetry::ATTEMPTS);
    }

    /** @return array{int, string, string}|null */
    private function refusal(StudentClass $course, ?string $old, string $new): ?array
    {
        if ($course->isUsageSettlementLocked()) {
            return [409, 'start_date_settlement_locked', '這份合約已結清鎖定，不能改開始日。'];
        }
        if ($old === null) {
            return [422, 'start_date_missing', '這份合約原本沒有開始日，不能用這個方式更正。'];
        }
        if ($new > $old) {
            return [422, 'start_date_not_earlier', sprintf('開始日只能往前改，不能晚於目前的 %s。', Carbon::parse($old)->format('Y/n/j'))];
        }
        $first = ContractSessionSchedule::normalizeDateString($this->lessons($course)->min('SessionDate'));
        if ($first === null) {
            return [422, 'start_date_no_lessons', '這份合約沒有任何課，無法確認正確的開始日。'];
        }
        if ($new > $first) {
            return [422, 'start_date_after_first_lesson', sprintf('開始日不能晚於第一堂課（%s）。', Carbon::parse($first)->format('Y/n/j'))];
        }
        if ((string) ($course->ScheduleMode ?? 'count') === 'date' && $this->monthlyMoneyExists($course)) {
            return [409, 'start_date_monthly_billed', '這份月結合約已有帳單或收款，改開始日會改變帳單涵蓋的期間。'];
        }

        return null;
    }

    /** The lessons the `lesson_before_contract_start` data check counts: every one that is not cancelled or voided. */
    private function lessons(StudentClass $course): \Illuminate\Database\Query\Builder
    {
        return DB::table('ClassSession')->where('StudentClassID', $course->getKey())->whereNotNull('SessionDate')
            ->whereRaw("LOWER(COALESCE(Status, '')) NOT IN ('cancelled', 'voided')");
    }

    /** A monthly bill's months are bounded by StartDate, so any live bill (its own or a shared one), payment report or paid mark refuses. */
    private function monthlyMoneyExists(StudentClass $course): bool
    {
        $id = $course->getKey();

        return $course->isEffectivelyPaid()
            || Invoice::query()->notVoided()->where(fn ($q) => $q->where('StudentClassID', $id)
                ->orWhereIn('id', InvoiceItem::query()->where('StudentClassID', $id)->select('InvoiceID')))->exists()
            || PaymentReport::query()->where('StudentClassID', $id)->whereIn('status', ['pending', 'confirmed'])->exists();
    }
}
