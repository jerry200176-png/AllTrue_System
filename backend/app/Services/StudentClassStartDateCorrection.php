<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentReport;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Support\DeadlockRetry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * #6627: correct a contract's StartDate when lessons are dated before it, without the session rebuild a course edit runs.
 *
 * Only earlier, and never past the first lesson; undo() puts one recorded correction back. StartDate is the only column
 * written: no lesson, counter, Charge, EndDate, bill or package ledger changes. In doubt it refuses.
 */
final class StudentClassStartDateCorrection
{
    private const EVENT = 'student_class.start_date_correction';

    /** Only an explicit false writes: a null or empty dry_run is a 422, a missing one is a preview. `version` comes from the preview. */
    public const RULES = [
        'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
        'reason' => ['required', 'string', 'max:255'],
        'dry_run' => ['sometimes', 'boolean'],
        'version' => ['sometimes', 'string', 'size:64'],
    ];

    /** `correction_id` comes from the correction's response, or from the undo preview. */
    public const UNDO_RULES = [
        'reason' => ['required', 'string', 'max:255'],
        'dry_run' => ['sometimes', 'boolean'],
        'correction_id' => ['sometimes', 'uuid'],
    ];

    /** @param list<int>|null $campusIds null = every campus */
    public static function inScope(?array $campusIds, mixed $campusId): bool
    {
        return $campusIds === null || in_array((int) $campusId, $campusIds, true);
    }

    /**
     * @param array{start_date: string, reason: string, dry_run?: bool|int|string, version?: string} $data validated by RULES
     * @param list<int>|null $campusIds
     * @return array{status: int, body: array<string, mixed>}
     */
    public function correct(StudentClass $course, array $data, ?array $campusIds, ?int $actorId): array
    {
        return $this->locked($course, $campusIds, $actorId, $data, function (StudentClass $locked, ?string $old, bool $dryRun, array $context) use ($data): array {
            $new = $data['start_date'];
            if ($old === null) {
                return [422, 'start_date_missing', '這份合約原本沒有開始日，不能用這個方式更正。'];
            }
            if ($refusal = $this->refusal($locked, $old, $new)) {
                return $refusal;
            }
            $version = $this->version($locked, $old, $new);
            if (!$dryRun && !hash_equals($version, (string) ($data['version'] ?? ''))) {
                return [409, 'start_date_preview_outdated', '寫入前要先預覽；這份合約在預覽之後可能已有變動，請重新預覽。'];
            }
            $id = !$dryRun && $new !== $old ? $this->write($locked, $old, $new, $data['reason'], self::EVENT, $context) : null;

            return $this->body($locked, $dryRun, $old, $new) + ['version' => $version, 'correction_id' => $id];
        });
    }

    /**
     * Put the date of one recorded correction back, only while the contract still has the date that correction wrote.
     *
     * @param array{reason: string, dry_run?: bool|int|string, correction_id?: string} $data validated by UNDO_RULES
     * @param list<int>|null $campusIds
     * @return array{status: int, body: array<string, mixed>}
     */
    public function undo(StudentClass $course, array $data, ?array $campusIds, ?int $actorId): array
    {
        return $this->locked($course, $campusIds, $actorId, $data, function (StudentClass $locked, ?string $old, bool $dryRun, array $context) use ($data): array {
            $found = $old === null ? null : $this->correctionThatWrote($locked, $old);
            if ($old === null || $found === null) {
                return [409, 'start_date_nothing_to_undo', '找不到把開始日改成目前日期的更正紀錄，不能還原。'];
            }
            if ($refusal = $this->contractRefusal($locked)) {
                return $refusal;
            }
            if (!$dryRun && ($data['correction_id'] ?? null) !== $found['id']) {
                return [409, 'start_date_correction_mismatch', '指定的更正紀錄不是目前這一筆，請重新預覽。'];
            }
            if (!$dryRun) {
                $this->write($locked, $old, $found['previous'], $data['reason'], self::EVENT . '_undone', $context);
            }

            return $this->body($locked, $dryRun, $old, $found['previous']) + ['correction_id' => $found['id']];
        });
    }

    /**
     * Lock the student, then the contract, and check the caller's campus against the locked student: a transfer committed
     * after the controller's check must not let the old campus write. A list from $work is a refusal: [status, code, message].
     *
     * @param list<int>|null $campusIds
     * @param array<string, mixed> $data
     * @param \Closure(StudentClass, ?string, bool, array<string, mixed>): array<int|string, mixed> $work
     * @return array{status: int, body: array<string, mixed>}
     */
    private function locked(StudentClass $course, ?array $campusIds, ?int $actorId, array $data, \Closure $work): array
    {
        $dryRun = filter_var($data['dry_run'] ?? true, FILTER_VALIDATE_BOOLEAN);

        return DB::transaction(function () use ($course, $campusIds, $actorId, $dryRun, $work): array {
            $student = Student::query()->whereKey($course->getAttribute('StudentID'))->lockForUpdate()->first();
            $locked = StudentClass::query()->whereKey($course->getKey())->lockForUpdate()->firstOrFail();
            if ($student === null || (int) $locked->getAttribute('StudentID') !== (int) $student->getKey()
                || !self::inScope($campusIds, $student->getAttribute('CampusID'))) {
                return ['status' => 403, 'body' => ['message' => 'Forbidden']];
            }
            $context = [
                'actor_type' => 'user', 'actor_id' => $actorId,
                'subject_type' => 'student_class', 'subject_id' => $locked->getKey(),
                'campus_id' => (int) $student->getAttribute('CampusID') ?: null,
            ];
            $result = $work($locked, ContractSessionSchedule::normalizeDateString($locked->getAttribute('StartDate')), $dryRun, $context);
            if (!array_is_list($result)) {
                return ['status' => 200, 'body' => $result];
            }
            [$status, $code, $message] = $result;
            if (!$dryRun) {
                SecurityAuditEvent::append('student_class.edit_blocked', 'blocked', $context, ['reason_code' => $code, 'http_status' => $status]);
            }

            return ['status' => $status, 'body' => ['message' => $message . '沒有修改任何資料。', 'code' => $code]];
        }, DeadlockRetry::ATTEMPTS);
    }

    /** @param array<string, mixed> $context */
    private function write(StudentClass $course, string $old, string $new, string $reason, string $event, array $context): string
    {
        $id = (string) Str::uuid();
        // A query update, not save(): the model's saving hook may also clear agreed_renewal_price.
        StudentClass::query()->whereKey($course->getKey())->update(['StartDate' => $new]);
        SecurityAuditEvent::append($event, 'success', $context + ['correlation_id' => $id], [
            'previous_start_date' => $old, 'new_start_date' => $new,
            'reason_hash' => hash('sha256', $reason), 'reason_code' => 'start_date_correction', 'outcome' => 'success',
        ], required: true); // undo reads the previous date from here: no audit row, no change

        return $id;
    }

    /** @return array<string, mixed> */
    private function body(StudentClass $course, bool $dryRun, string $old, string $new): array
    {
        return [
            'dry_run' => $dryRun,
            'before' => ['start_date' => $old],
            'after' => ['start_date' => $new],
            'lessons_before_new_start' => $this->lessons($course)->whereDate('SessionDate', '<', $new)->count(),
            'lessons_unchanged' => true, // nothing here writes a lesson
        ];
    }

    /** @return array{id: string, previous: string}|null the latest correction whose new date is the contract's current one */
    private function correctionThatWrote(StudentClass $course, string $current): ?array
    {
        $rows = DB::table('security_audit_events')->where('event_type', self::EVENT)
            ->where('subject_ref', SecurityAuditEvent::ref('student_class', $course->getKey()))->orderByDesc('id')->get(['correlation_id', 'metadata']);
        foreach ($rows as $row) {
            $meta = json_decode((string) $row->metadata, true) ?: [];
            if (($meta['new_start_date'] ?? null) === $current && isset($meta['previous_start_date'])) {
                return ['id' => (string) $row->correlation_id, 'previous' => (string) $meta['previous_start_date']];
            }
        }

        return null;
    }

    /** @return array{int, string, string}|null */
    private function refusal(StudentClass $course, string $old, string $new): ?array
    {
        if ($refusal = $this->contractRefusal($course)) {
            return $refusal;
        }
        if ($new > $old) {
            return [422, 'start_date_not_earlier', sprintf('開始日只能往前改，不能晚於目前的 %s。', Carbon::parse($old)->format('Y/n/j'))];
        }
        $first = $this->firstLesson($course);
        if ($first === null) {
            return [422, 'start_date_no_lessons', '這份合約沒有任何課，無法確認正確的開始日。'];
        }
        $firstDate = substr((string) $first->SessionDate, 0, 10);
        if ($new > $firstDate) {
            return [422, 'start_date_after_first_lesson', sprintf('開始日不能晚於第一堂課（%s）。', Carbon::parse($firstDate)->format('Y/n/j'))];
        }
        // StartDate bounds what a monthly contract bills, so there it may only become the first lesson's date, and that lesson was held.
        if ($this->isMonthly($course) && ($new !== $firstDate || !in_array(strtolower(trim((string) $first->Status)), ClassSession::HELD_STATUSES, true))) {
            return [422, 'start_date_monthly_needs_first_held_lesson', '月結合約的開始日只能改成第一堂課的日期，而且那堂課要已經上過。'];
        }

        return null;
    }

    /** What stops any start-date change on this contract, an undo included. @return array{int, string, string}|null */
    private function contractRefusal(StudentClass $course): ?array
    {
        if ($course->isUsageSettlementLocked()) {
            return [409, 'start_date_settlement_locked', '這份合約已結清鎖定，不能改開始日。'];
        }
        if ($this->isMonthly($course) && $this->monthlyMoneyExists($course)) {
            return [409, 'start_date_monthly_billed', '這份月結合約已有帳單或收款，改開始日會改變帳單涵蓋的期間。'];
        }

        return null;
    }

    private function isMonthly(StudentClass $course): bool
    {
        return (string) ($course->ScheduleMode ?? 'count') === 'date';
    }

    /** What the preview was based on. Any change to it, by anyone, makes the preview outdated. */
    private function version(StudentClass $course, string $old, string $new): string
    {
        return hash('sha256', (string) json_encode([$course->getKey(), $course->getAttribute('StudentID'), $old, $new, $course->getAttribute('EndDate'),
            $course->ScheduleMode, $course->getAttribute('Stop'), $course->getAttribute('closed_reason'), $course->getAttribute('PackageID'),
            $this->firstLesson($course), $this->lessons($course)->whereIn('Status', ClassSession::HELD_STATUSES)->min('SessionDate')]));
    }

    private function firstLesson(StudentClass $course): ?\stdClass
    {
        return $this->lessons($course)->orderBy('SessionDate')->orderBy('id')->first(['id', 'SessionDate', 'Status']);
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
