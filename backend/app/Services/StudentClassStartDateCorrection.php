<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Support\AttendanceStatus;
use App\Support\DeadlockRetry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * #6627: correct a contract's StartDate when lessons are dated before it, without the session rebuild a course edit runs.
 *
 * Only earlier, and never past the first lesson that was really held; undo() puts one recorded correction back. StartDate
 * is the only column written: no lesson, counter, Charge, EndDate, bill or package ledger changes. In doubt it refuses.
 */
final class StudentClassStartDateCorrection
{
    private const EVENT = 'student_class.start_date_correction';
    private const UNDONE = self::EVENT . '_undone';
    /** Another writer changed the start date of a contract that has a correction. */
    private const SUPERSEDED = self::EVENT . '_superseded';

    private const SETTLED = [409, 'start_date_settlement_locked', '這份合約已結清鎖定，不能改開始日。'];

    /** Only an explicit false writes: a null or empty dry_run is a 422, a missing one is a preview. A write needs the preview's token. */
    public const RULES = [
        'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
        'reason' => ['required', 'string', 'max:255'],
        'dry_run' => ['sometimes', 'boolean'],
        'preview_token' => ['sometimes', 'string', 'size:64'],
    ];

    /** A write needs both: `correction_id` (correlation id of the correction's audit event) and the date the caller expects to replace. */
    public const UNDO_RULES = [
        'reason' => ['required', 'string', 'max:255'],
        'dry_run' => ['sometimes', 'boolean'],
        'correction_id' => ['sometimes', 'uuid'],
        'current_start_date' => ['sometimes', 'date_format:Y-m-d'],
    ];

    /** @param list<int>|null $campusIds null = every campus */
    public static function inScope(?array $campusIds, mixed $campusId): bool
    {
        return $campusIds === null || in_array((int) $campusId, $campusIds, true);
    }

    /**
     * @param array{start_date: string, reason: string, dry_run?: bool|int|string, preview_token?: string} $data validated by RULES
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
            $held = $this->firstHeldLesson($locked);
            $state = $this->state($locked, $held, $context['campus_id'], $old);
            $body = $this->body($locked, $dryRun, $old, $new);
            $token = hash('sha256', (string) json_encode([$state, $old, $new, $body['lessons_before_new_start']]));
            $outdated = [409, 'changed_since_preview', '寫入前要先預覽；這份合約在預覽之後可能已有變動，請重新預覽。'];
            $given = $dryRun ? null : ($data['preview_token'] ?? null);
            if ($given !== null && !hash_equals($token, (string) $given)) {
                return $outdated;
            }
            if ($refusal = $this->refusal($locked, $held, $old, $new)) {
                return $refusal;
            }
            if (!$dryRun && $given === null) {
                return $outdated;
            }
            $id = !$dryRun && $new !== $old ? $this->write($locked, $old, $new, $data['reason'], self::EVENT, $context, $state) : null;

            return $body + ['preview_token' => $token, 'correction_id' => $id];
        });
    }

    /**
     * Put the date of one recorded correction back, only while the contract still has the date that correction wrote and
     * everything the correction checked is as it was then.
     *
     * @param array{reason: string, dry_run?: bool|int|string, correction_id?: string, current_start_date?: string} $data validated by UNDO_RULES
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
            if ($locked->isUsageSettlementLocked()) {
                return self::SETTLED;
            }
            $state = $this->state($locked, $this->firstHeldLesson($locked), $context['campus_id'], $found['previous']);
            if (!hash_equals($found['state'], $state)) {
                return [409, 'changed_since_correction', '這份合約在更正之後已有變動，不能直接還原。'];
            }
            if (!$dryRun && (($data['correction_id'] ?? null) !== $found['id'] || ($data['current_start_date'] ?? null) !== $old)) {
                return [409, 'start_date_correction_mismatch', '指定的更正紀錄或目前開始日不符，請重新預覽。'];
            }
            if (!$dryRun) {
                $this->write($locked, $old, $found['previous'], $data['reason'], self::UNDONE, $context, $state, $found['id']);
            }

            return $this->body($locked, $dryRun, $old, $found['previous']) + ['correction_id' => $found['id']];
        });
    }

    /**
     * Lock the student, the contract, then its shared plan (before any plain read), and check the caller's campus against the locked student: a transfer committed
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
            $packageId = (int) $locked->getAttribute('PackageID');
            $package = $packageId > 0 ? CoursePackage::query()->whereKey($packageId)->lockForUpdate()->first() : null;
            $locked->setRelation('coursePackage', $package);
            $foreign = $packageId > 0 && ($package === null || (int) $package->student_id !== (int) $student->getKey()
                || (int) $package->campus_id !== (int) $student->getAttribute('CampusID'));
            $result = $foreign
                ? [409, 'start_date_package_mismatch', '這份合約連到的共用方案不屬於這位學生目前的分校，請先更正方案。']
                : $work($locked, ContractSessionSchedule::normalizeDateString($locked->getAttribute('StartDate')), $dryRun, $context);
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
    private function write(StudentClass $course, string $old, string $new, string $reason, string $event, array $context, string $state, ?string $undoes = null): string
    {
        // An undo carries the correction's id, so the pair can be read together and one correction is undone once.
        $id = $undoes ?? (string) Str::uuid();
        // A query update, not save(): the model's saving hook may also clear agreed_renewal_price.
        StudentClass::query()->whereKey($course->getKey())->update(['StartDate' => $new]);
        SecurityAuditEvent::append($event, 'success', $context + ['correlation_id' => $id], [
            'previous_start_date' => $old, 'new_start_date' => $new, 'state_hash' => $state,
            'reason_hash' => hash('sha256', $reason), 'reason_code' => 'start_date_correction', 'outcome' => 'success',
        ], required: true); // undo reads the previous date and the state from here: no audit row, no change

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

    /**
     * Called when a contract is saved with another StartDate (this service writes with a query update, so never for its
     * own). On a contract that was corrected it leaves a record: a date edited away and back is not the correction's date.
     */
    public static function noteOtherWriter(StudentClass $course): void
    {
        $old = ContractSessionSchedule::normalizeDateString($course->getRawOriginal('StartDate'));
        $new = ContractSessionSchedule::normalizeDateString($course->getAttribute('StartDate'));
        if ($old === $new || !self::events($course)->where('event_type', self::EVENT)->exists()) {
            return;
        }
        SecurityAuditEvent::append(self::SUPERSEDED, 'success', ['subject_type' => 'student_class', 'subject_id' => $course->getKey()],
            ['previous_start_date' => (string) $old, 'new_start_date' => (string) $new], required: true);
    }

    private static function events(StudentClass $course): \Illuminate\Database\Query\Builder
    {
        return DB::table('security_audit_events')->whereIn('event_type', [self::EVENT, self::UNDONE, self::SUPERSEDED])
            ->where('subject_ref', SecurityAuditEvent::ref('student_class', $course->getKey()));
    }

    /**
     * The correction the contract's current date comes from: the latest recorded change that is not an undone correction.
     *
     * @return array{id: string, previous: string, state: string}|null null when that is another writer's change or another date
     */
    private function correctionThatWrote(StudentClass $course, string $current): ?array
    {
        $undone = [];
        foreach (self::events($course)->orderByDesc('id')->get(['event_type', 'correlation_id', 'metadata']) as $row) {
            if ($row->event_type === self::UNDONE) {
                $undone[] = $row->correlation_id;
            } elseif (!in_array($row->correlation_id, $undone, true)) {
                $meta = json_decode((string) $row->metadata, true) ?: [];

                return $row->event_type === self::EVENT && ($meta['new_start_date'] ?? null) === $current && isset($meta['previous_start_date'])
                    ? ['id' => (string) $row->correlation_id, 'previous' => (string) $meta['previous_start_date'], 'state' => (string) ($meta['state_hash'] ?? '')]
                    : null;
            }
        }

        return null;
    }

    /** @return array{int, string, string}|null */
    private function refusal(StudentClass $course, ?\stdClass $held, string $old, string $new): ?array
    {
        if ($course->isUsageSettlementLocked()) {
            return self::SETTLED;
        }
        if ($new > $old) {
            return [422, 'start_date_not_earlier', sprintf('開始日只能往前改，不能晚於目前的 %s。', Carbon::parse($old)->format('Y/n/j'))];
        }
        if ($held === null) {
            return [422, 'start_date_no_held_lesson', '這份合約沒有任何已上過的課，無法確認正確的開始日。'];
        }
        $heldDate = Carbon::parse($held->SessionDate);
        if (!$held->proven) {
            return [422, 'start_date_held_lesson_unproven', sprintf('最早一堂標成已上的課（%s）沒有扣堂也沒有簽到，無法當作依據。', $heldDate->format('Y/n/j'))];
        }
        if ($new > $heldDate->toDateString()) {
            return [422, 'start_date_after_first_held_lesson', sprintf('開始日不能晚於第一堂已上的課（%s）。', $heldDate->format('Y/n/j'))];
        }
        // Monthly billing counts every held lesson from StartDate on (MonthlyBillingService::boundByContract), billed or not
        // yet billed. The new date is never after a held lesson, so any earlier date widens what the contract bills.
        if ($new !== $old && $this->billsByMonth($course)) {
            return [409, 'start_date_monthly_widens_billing', '月結合約的開始日往前改，會擴大計費期間，不能用這個方式更正。'];
        }

        return null;
    }

    /** Its own monthly mode, or a member of a plan billed by the month (PackageMonthBill dates its lines by StartDate too). */
    private function billsByMonth(StudentClass $course): bool
    {
        return strtolower(trim((string) $course->ScheduleMode)) === 'date' || $this->packageMode($course) === CoursePackage::BILLING_MODE_MONTHLY;
    }

    private function packageMode(StudentClass $course): ?string
    {
        $package = $course->coursePackage; // the row locked() read under lock

        return $package === null ? null : strtolower(trim((string) $package->billing_mode));
    }

    /**
     * Everything a correction depends on except the start date itself; any change to it, by anyone, outdates a preview and
     * stops an undo. $before is the later of the two dates: every lesson dated before it (cancelled ones too) is on the side
     * the correction or its undo moves, so a lesson added, moved, reassigned or changed there counts. They are read with a
     * lock, so none can be added before the write.
     */
    private function state(StudentClass $course, ?\stdClass $held, ?int $campusId, string $before): string
    {
        $contract = array_map(fn (string $column) => (string) $course->getRawOriginal($column),
            ['ID', 'StudentID', 'EndDate', 'ScheduleMode', 'Stop', 'closed_reason', 'settlement_locked_at', 'PackageID']);
        $span = DB::table('ClassSession')->where('StudentClassID', $course->getKey())->where('SessionDate', '<', $before)
            ->orderBy('id')->lockForUpdate()->get(['id', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'SubjectID']);

        return hash('sha256', (string) json_encode([$contract, $campusId, $this->packageMode($course), $held, $span]));
    }

    /**
     * The earliest lesson marked as held, with whether it left a trace: a net debit (contract or plan) or an attended sign-in.
     * An earlier held mark without a trace is not skipped: that is the doubt this refuses on. It is read with
     * a lock, so its status cannot change before the write.
     */
    private function firstHeldLesson(StudentClass $course): ?\stdClass
    {
        $lesson = DB::table('ClassSession')->where('StudentClassID', $course->getKey())->whereNotNull('SessionDate')
            ->whereIn(DB::raw("LOWER(TRIM(COALESCE(Status, '')))"), ClassSession::HELD_STATUSES)
            ->orderBy('SessionDate')->orderBy('id')->lockForUpdate()->first(['id', 'SessionDate', 'Status']);
        if ($lesson === null) {
            return null;
        }
        $attended = array_keys(array_filter(AttendanceStatus::META, fn (array $meta) => $meta['attended']));
        $debits = (int) DB::table('session_deduction_ledger')->where('class_session_id', $lesson->id)->where('student_class_id', $course->getKey())
            ->selectRaw("COALESCE(SUM(CASE event_type WHEN 'deduct' THEN 1 WHEN 'reverse' THEN -1 ELSE 0 END), 0) as net")->value('net');
        $lesson->proven = $debits > 0
            || PackageDeductionService::hasPackageDebit((int) $course->getAttribute('PackageID'), (int) $lesson->id)
            || DB::table('StudentSingIn')->where('ClassSessionID', $lesson->id)->where('StudentID', $course->getAttribute('StudentID'))
                ->whereNull('VoidedAt')->whereIn('Status', $attended)->exists();

        return $lesson;
    }

    /** The lessons the `lesson_before_contract_start` data check counts: every one that is not cancelled or voided. */
    private function lessons(StudentClass $course): \Illuminate\Database\Query\Builder
    {
        return DB::table('ClassSession')->where('StudentClassID', $course->getKey())->whereNotNull('SessionDate')
            ->whereRaw("LOWER(COALESCE(Status, '')) NOT IN ('cancelled', 'voided')");
    }
}
