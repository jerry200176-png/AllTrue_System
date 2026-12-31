<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LearningRecord;
use App\Models\PackageSessionLedger;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentPlanUnit;
use App\Models\StudentSignIn;
use App\Models\SubjectCreditTransfer;
use App\Services\LearningRecordResurrectionPolicy;
use App\Services\PackageDeductionService;
use App\Services\SessionDeductionMismatches;
use App\Services\SharedPackagePlanningService;
use App\Support\DeadlockRetry;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * #6627: "this past lesson was not held": it is cancelled with no make-up lesson and no change to counters or money.
 * The cancellation's audit row carries the mark (`source`), which no edit of the lesson can change; automatic planning
 * reads it, so the make-up lesson does not appear later either.
 * Only a lesson nobody left any evidence on qualifies; every other id comes back with a refusal code. The caller passes
 * the ordinary cancellation, and POST class-sessions/{id}/restore undoes each one.
 */
final class LessonNotHeld
{
    /** Missing, or not a lesson of a student in the caller's campuses: one code, so an answer never tells which. */
    public const NOT_FOUND = 'not_found';
    /** A record on the lesson belongs to another student (#6642): nothing about that record is told. */
    public const LINKED = 'linked_to_other_student';
    /** Its course is linked to a plan that is not this student's in their current campus: marking would move that plan's budget. */
    public const FOREIGN_PLAN = 'plan_not_owned';
    public const NOT_SCHEDULED = 'not_scheduled';
    public const NOT_PAST = 'not_past';
    public const LOCKED = 'settlement_locked';
    public const SIGN_IN = 'has_sign_in';
    public const LEARNING_RECORD = 'has_learning_record';
    public const DEDUCTED = 'already_deducted';
    /** Its credit was moved to another contract, so restore would refuse to bring the lesson back. */
    public const NOT_RESTORABLE = 'restore_not_possible';
    /** Its note has no room for what restore appends; nobody's text is cut to make room. */
    public const NOTE_FULL = 'note_too_long';
    /** Cancelling it also cancels a one-off schedule row, which restore does not bring back. */
    public const LINKED_SCHEDULE = 'has_linked_schedule';
    /** No confirmation for this lesson was sent: an eligible lesson is a candidate, not known to be not held. */
    public const UNCONFIRMED = 'unconfirmed';
    /** The lesson, its contract, a sign-in or debit on it, or the answer itself changed after the preview the caller confirmed. */
    public const CHANGED = 'changed_since_preview';
    /** The basis says the contract had closed before the lesson started, and no close on record shows that. */
    public const NOT_CLOSED = 'contract_not_closed_before_lesson';
    public const FAILED = 'write_failed';

    /** ClassSession.Note is VARCHAR(255). */
    private const NOTE_LIMIT = 255;
    private const RESTORED_SUFFIX = '; recovered-cancelled';
    public const SOURCE = 'not_held';
    /** Tables whose rows on a lesson the preview's version covers => their lesson column. */
    private const EVIDENCE = ['StudentSingIn' => 'ClassSessionID', 'LearningRecord' => 'ClassSessionID', 'session_deduction_ledger' => 'class_session_id', 'package_session_ledger' => 'class_session_id'];
    /** All an automatic form ever has filled in, plus what voiding it adds. */
    private const AUTOMATIC_FORM_COLUMNS = ['id', 'StudentID', 'StudentClassID', 'ClassSessionID', 'TeacherID', 'Subject', 'SessionDate', 'StartTime', 'EndTime',
        'Status', 'SessionDeducted', 'ExcludeFromSubjectCount', 'VoidedAt', 'VoidedByUserID', 'VoidReason', 'created_at', 'updated_at'];

    public const BASIS_CONTRACT_CLOSED = 'contract_closed_before_lesson';
    /** Who or what says the lesson was not held. The first two need a note; the last is checked here. */
    public const BASES = ['founder_ruling', 'director_statement', self::BASIS_CONTRACT_CLOSED];

    /**
     * @param list<int> $ids
     * @param list<int>|null $campusIds null = every campus (super admin); an empty list is no campus
     * @param array<int, ?string>|null $previewed openToken() of the preview; null = preview, writes nothing
     * @param array<int, array{basis: string, basis_note?: ?string}> $confirmations by lesson id
     * @param Closure(ClassSession): void $cancel the ordinary cancellation of one locked lesson, without a make-up lesson
     * @param Closure(ClassSession): bool $linkedSchedule whether that cancellation also cancels a schedule row
     * @return list<array{class_session_id: int, eligible: bool, refusal: ?string, before: array{status: ?string}, after: array{status: ?string}, version: ?string}>
     */
    public function run(array $ids, ?array $campusIds, string $reason, ?array $previewed, array $confirmations, Closure $cancel, Closure $linkedSchedule): array
    {
        $rows = [];
        foreach ($ids as $id) {
            $judge = fn (bool $lock): array => $this->judge($id, $campusIds, $linkedSchedule, $lock);
            $rows[] = $previewed === null ? self::preview($id, $judge, $confirmations[$id] ?? null)
                : $this->mark($id, $judge, $previewed[$id] ?? null, $confirmations[$id] ?? null, $reason, $cancel);
        }

        return $rows;
    }

    /**
     * The preview's rows and the version of each, sealed so a write can only name what a preview showed.
     *
     * @param list<array{class_session_id: int, version: ?string}> $rows
     */
    public static function token(array $rows): string
    {
        return Crypt::encryptString((string) json_encode([self::SOURCE => array_column($rows, 'version', 'class_session_id')]));
    }

    /**
     * @param list<int> $ids
     * @return array<int, ?string>|null version by lesson id; null when it is not the token of a preview of exactly these lessons
     */
    public static function openToken(string $token, array $ids): ?array
    {
        try {
            $versions = json_decode(Crypt::decryptString($token), true)[self::SOURCE] ?? null;
        } catch (DecryptException) {
            return null;
        }

        return is_array($versions) && count($versions) === count($ids) && array_diff($ids, array_keys($versions)) === [] ? $versions : null;
    }

    /**
     * Without a confirmation the row is a candidate. With the closed-contract basis it also has to pass the check the
     * write makes, so the refusal shows here and not only at write time.
     *
     * @param Closure(bool): array{0: ?string, 1: ?ClassSession, 2: ?string} $judge
     * @param array{basis: string, basis_note?: ?string}|null $confirmation
     * @return array{class_session_id: int, eligible: bool, refusal: ?string, before: array{status: ?string}, after: array{status: ?string}, version: ?string}
     */
    private static function preview(int $id, Closure $judge, ?array $confirmation): array
    {
        [$refusal, $session, $version] = $judge(false);
        if ($refusal === null && $session !== null && ($confirmation['basis'] ?? null) === self::BASIS_CONTRACT_CLOSED
            && !self::closedBefore(StudentClass::recordedCloseTime((int) $session->StudentClassID), $session)) {
            return self::row($id, self::NOT_CLOSED, $session, self::declined($version));
        }

        return self::row($id, $refusal, $session, $version);
    }

    /** The version of a lesson whose preview refused the closed-contract basis: never the one a write accepts, whatever basis it names. */
    private static function declined(?string $version): string
    {
        return self::NOT_CLOSED . ':' . $version;
    }

    /**
     * @param Closure(bool): array{0: ?string, 1: ?ClassSession, 2: ?string} $judge
     * @param array{basis: string, basis_note?: ?string}|null $confirmation
     * @param Closure(ClassSession): void $cancel
     * @return array{class_session_id: int, eligible: bool, refusal: ?string, before: array{status: ?string}, after: array{status: ?string}, version: ?string}
     */
    private function mark(int $id, Closure $judge, ?string $previewed, ?array $confirmation, string $reason, Closure $cancel): array
    {
        $seen = null;
        try {
            return DB::transaction(function () use ($id, $judge, $previewed, $confirmation, $reason, $cancel, &$seen): array {
                [$refusal, $session, $version] = $judge(true);
                $seen = self::row($id, self::FAILED, $session, $version);
                $closedAt = $session !== null && ($confirmation['basis'] ?? null) === self::BASIS_CONTRACT_CLOSED
                    ? StudentClass::recordedCloseTime((int) $session->StudentClassID) : null;
                $notClosed = $session !== null && ($confirmation['basis'] ?? null) === self::BASIS_CONTRACT_CLOSED && !self::closedBefore($closedAt, $session);
                $refusal = match (true) {
                    $session === null => $refusal,
                    $confirmation === null => self::UNCONFIRMED,
                    // Someone else's record or plan: always the same answer, so a change on their side is not told.
                    in_array($refusal, [self::LINKED, self::FOREIGN_PLAN], true) => $refusal,
                    // Nothing changed since the preview refused this basis: the same answer again.
                    $notClosed && $previewed === self::declined($version) => self::NOT_CLOSED,
                    $version !== $previewed => self::CHANGED,
                    $refusal !== null => $refusal,
                    $notClosed => self::NOT_CLOSED,
                    default => null,
                };
                $row = self::row($id, $refusal, $session, $version);
                if ($refusal === null && $session !== null && $confirmation !== null) {
                    $cancel($session);
                    $this->sign($session, ['reason' => $reason, 'basis' => $confirmation['basis'], 'basis_note' => $confirmation['basis_note'] ?? null,
                        'contract_closed_at' => $closedAt]);
                }

                return $row;
            }, DeadlockRetry::ATTEMPTS);
        } catch (Throwable $e) {
            // This lesson rolled back; the ones before it are committed, so the caller must still get every row.
            report($e);

            return $seen ?? self::row($id, self::FAILED, null);
        }
    }

    /**
     * @param list<int>|null $campusIds
     * @param Closure(ClassSession): bool $linkedSchedule
     * @return array{0: ?string, 1: ?ClassSession, 2: ?string} the refusal (null = eligible), and the lesson and its version when the caller may see it
     */
    private function judge(int $id, ?array $campusIds, Closure $linkedSchedule, bool $lock): array
    {
        // Lesson, then course: the order restore locks in. Every lock comes before the first plain read, whose snapshot the
        // rest of the transaction reads, so nothing below is older than the locks.
        $session = ClassSession::query()->whereKey($id)->when($lock, static fn ($q) => $q->lockForUpdate())->first();
        $course = $session === null ? null
            : StudentClass::query()->whereKey($session->StudentClassID)->when($lock, static fn ($q) => $q->lockForUpdate())->first();
        $campus = $course === null ? null : Student::query()->whereKey($course->StudentID)->when($lock, static fn ($q) => $q->sharedLock())->value('CampusID');
        if ($session === null || $course === null || $campus === null || ($campusIds !== null && !in_array((int) $campus, $campusIds, true))) {
            return [self::NOT_FOUND, null, null];
        }
        $packageId = (int) $course->PackageID;
        $plan = $packageId > 0 ? CoursePackage::query()->whereKey($packageId)->when($lock, static fn ($q) => $q->sharedLock())->first() : null;
        $refusal = match (true) {
            isset(SessionDeductionMismatches::foreignEvidence(null, $id)['lessons'][$id]) => self::LINKED,
            $packageId > 0 && ($plan === null || !$plan->isOwnedBy((int) $course->StudentID, (int) $campus)) => self::FOREIGN_PLAN,
            strtolower(trim((string) $session->Status)) !== 'scheduled' => self::NOT_SCHEDULED,
            substr((string) $session->SessionDate, 0, 10) >= Carbon::today()->toDateString() => self::NOT_PAST,
            $course->isUsageSettlementLocked() => self::LOCKED,
            StudentSignIn::query()->where('ClassSessionID', $id)->whereNull('VoidedAt')->exists() => self::SIGN_IN,
            // A voided one counts too when someone once wrote about this lesson; a voided form nobody filled in does not.
            LearningRecord::query()->where('ClassSessionID', $id)->get()
                ->contains(static fn (LearningRecord $record): bool => !self::isVoidedBlankForm($record)) => self::LEARNING_RECORD,
            $this->isDeducted($id) => self::DEDUCTED,
            !$this->isRestorable((int) $course->getKey()) => self::NOT_RESTORABLE,
            mb_strlen($session->Note . self::RESTORED_SUFFIX) > self::NOTE_LIMIT => self::NOTE_FULL,
            $linkedSchedule($session) => self::LINKED_SCHEDULE,
            default => null,
        };
        // What the preview showed: the lesson row, whose running or stopped contract it is on, every sign-in (voided too),
        // debit row and learning record, and the answer. A refusal that went away since is a change as well, never a silent yes.
        $evidence = array_map(static fn (string $column, string $table) => DB::table($table)->where($column, $id)->orderBy('id')->get(),
            self::EVIDENCE, array_keys(self::EVIDENCE));
        $version = sha1((string) json_encode([$session->getAttributes(), (int) $course->StudentID, (int) $course->Stop, (int) $campus,
            $packageId, $evidence, $refusal]));

        return [$refusal, $session, $version];
    }

    /**
     * Until 2026-08-28 every past lesson got an empty pending form by itself, held or not, and the integrity sweep then voided
     * those on lessons without attendance. Only a row that still looks exactly like that passes: any other filled column
     * (one added later too), any other void reason and anything a person hung on it count as evidence. Undoing an attendance
     * writes the same void reason, so any sign-in or debit the lesson ever had, voided or given back too, counts as well.
     */
    private static function isVoidedBlankForm(LearningRecord $record): bool
    {
        $filled = array_filter($record->getAttributes(), static fn ($value): bool => $value !== null && $value !== '');

        return $record->isVoided() && $record->Status === 'pending'
            && $record->VoidReason === LearningRecordResurrectionPolicy::VOID_REASON_STATUS_ADJUST
            && !$record->SessionDeducted && !$record->ExcludeFromSubjectCount
            && array_diff(array_keys($filled), self::AUTOMATIC_FORM_COLUMNS) === []
            && $record->authorSnapshots()->doesntExist() && $record->feedback()->doesntExist() && $record->teacherComment()->doesntExist()
            && StudentPlanUnit::query()->where('completed_session_id', $record->ClassSessionID)->doesntExist()
            && StudentSignIn::query()->where('ClassSessionID', $record->ClassSessionID)->doesntExist()
            && DB::table('session_deduction_ledger')->where('class_session_id', $record->ClassSessionID)->doesntExist()
            && PackageSessionLedger::query()->where('class_session_id', $record->ClassSessionID)->doesntExist();
    }

    /** Only a close recorded strictly before the lesson's own start proves it; a contract that is merely closed now does not. */
    private static function closedBefore(?string $closedAt, ClassSession $session): bool
    {
        $start = trim((string) $session->StartTime);

        return $closedAt !== null && $start !== ''
            && Carbon::parse($closedAt)->lt(Carbon::parse(substr((string) $session->SessionDate, 0, 10) . ' ' . $start));
    }

    /**
     * A debit counts as given back only by a reversal of the same contract and the same minutes (NULL = a whole lesson), so
     * a partial reversal, or one booked on another contract, still refuses the lesson.
     */
    private function isDeducted(int $id): bool
    {
        return DB::table('session_deduction_ledger')->where('class_session_id', $id)->groupBy('student_class_id', 'minutes')
            ->havingRaw("SUM(CASE event_type WHEN 'deduct' THEN 1 WHEN 'reverse' THEN -1 ELSE 0 END) > 0")->select('student_class_id')->get()->isNotEmpty()
            || PackageSessionLedger::query()->where('class_session_id', $id)->groupBy('package_id')
                ->havingRaw('SUM(delta) < 0')->select('package_id')->get()->isNotEmpty();
    }

    private function isRestorable(int $courseId): bool
    {
        try {
            SubjectCreditTransfer::assertBookingAllowed($courseId);

            return true;
        } catch (HttpResponseException) {
            return false;
        }
    }

    /**
     * The cancellation's own audit row carries the mark. No restorable row means no way back, so the cancel rolls back.
     *
     * @param array{reason: string, basis: string, basis_note: ?string, contract_closed_at: ?string} $evidence
     */
    private function sign(ClassSession $session, array $evidence): void
    {
        $audit = ScheduleAuditLog::query()->where('session_id', $session->getKey())->where('action_type', 'update')->latest('id')->first();
        if ($audit === null || !$audit->recordsRestorableCancellation()) {
            throw new \LogicException("Lesson {$session->getKey()} has no restorable cancellation record.");
        }
        $audit->update(['description' => "標記未上課 #{$session->getKey()}：{$evidence['reason']}",
            'new_data' => (array) $audit->getAttribute('new_data') + ['source' => self::SOURCE] + $evidence]);
        ReleasedClassSession::replacementNotHeld($session); // #6686
    }

    /**
     * The last status change must still mark the cancellation. Live replacements spend a release,
     * but the releaseMark stays on the original so cancelling the replacement can reopen it.
     * @param iterable<ClassSession> $sessions read with id and Status
     */
    public static function flag(iterable $sessions): void
    {
        $unknown = [];
        foreach ($sessions as $session) {
            if (strtolower((string) $session->Status) !== SessionStatus::CANCELLED) {
                $session->notHeld = false;
            } elseif ($session->notHeld === null) {
                $unknown[(int) $session->getKey()] = $session;
            }
        }
        if ($unknown === []) {
            return;
        }
        $status = static fn (string $column): string => "COALESCE(LOWER(JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.Status'))), '')";
        $lastChange = DB::table('schedule_audit_logs')->whereIn('session_id', array_keys($unknown))->where('action_type', 'update')
            ->whereRaw($status('old_data') . ' <> ' . $status('new_data'))->groupBy('session_id')->selectRaw('MAX(id) as id');
        $marked = DB::table('schedule_audit_logs as log')->joinSub($lastChange, 'last', 'last.id', '=', 'log.id')
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(log.new_data, '$.source')) IN (?, ?)", [self::SOURCE, ReleasedClassSession::SOURCE])
            ->whereRaw($status('log.new_data') . ' = ?', [SessionStatus::CANCELLED])
            ->selectRaw("log.session_id, log.id, JSON_UNQUOTE(JSON_EXTRACT(log.new_data, '$.source')) as source")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(log.new_data, '$." . ReleasedClassSession::REBOOKED_BY . "')) as rebooked_by")
            ->get()->keyBy('session_id');
        $links = $marked->pluck('rebooked_by')->filter()->unique()->all();
        $live = $links === [] ? collect() : DB::table('ClassSession')->whereIn('id', $links)
            ->where('Status', '<>', SessionStatus::CANCELLED)->pluck('id')->flip();
        foreach ($unknown as $id => $session) {
            $mark = $marked->get($id);
            $session->notHeld = $mark !== null && !$live->has((int) $mark->rebooked_by);
            $session->releaseMark = $mark !== null && $mark->source === ReleasedClassSession::SOURCE ? (int) $mark->id : null;
        }
    }

    /**
     * @param list<int> $courseIds
     * @return Collection<int, ClassSession> the lessons of these contracts that are marked not held
     */
    public static function rowsOf(array $courseIds): Collection
    {
        return self::cancelledRows($courseIds)->filter(static fn (ClassSession $row): bool => $row->notHeld === true)->values();
    }

    /** @return array<int, int> Keep zeroes for rebooked courses that still need live dates. */
    public static function countByCourse(array $courseIds): array
    {
        return self::cancelledRows($courseIds)->filter(static fn (ClassSession $row): bool => $row->notHeld === true || $row->releaseMark !== null)
            ->groupBy('StudentClassID')->map(static fn (Collection $rows): int => $rows->where('notHeld', true)->count())->all();
    }

    /** @return Collection<int, ClassSession> flagged */
    public static function cancelledRows(array $courseIds): Collection
    {
        $rows = ClassSession::query()->whereIn('StudentClassID', $courseIds)->where('Status', SessionStatus::CANCELLED)
            ->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'Status'])->toBase();
        self::flag($rows);

        return $rows;
    }

    /**
     * Plan lessons held back by the marked lessons of its running members, so none is re-planned. In a group plan one date
     * and time is one lesson for all members, held back unless the plan's ledger was already charged for it. Another
     * member's row proves nothing by itself: while one is still unmarked this plans less, never more, as the callers do.
     * A released lesson (#6686) is different: one that a member still has, or got back, is planned already.
     * A course of another student or campus that is linked to the plan holds nothing back.
     */
    public static function inPool(CoursePackage $package): int
    {
        // CoursePackage::isOwnedBy() in one query.
        $members = array_values(StudentClass::query()->where('PackageID', $package->getKey())
            ->whereIn('StudentID', Student::query()->whereKey($package->student_id)->where('CampusID', $package->campus_id)->select('id'))
            ->where(static fn ($q) => $q->where('Stop', 0)->orWhereNull('Stop'))->pluck('ID')->map(static fn ($id): int => (int) $id)->all());
        $marked = self::rowsOf($members);
        if (!in_array((string) $package->class_type, SharedPackagePlanningService::GROUP_CLASS_TYPES, true)) {
            return $marked->count();
        }

        $slot = static fn (ClassSession $row): array => [substr((string) $row->SessionDate, 0, 10), substr((string) $row->StartTime, 0, 5)];
        $released = $marked->whereNotNull('releaseMark');
        $live = $released->isEmpty() ? [] : ClassSession::query()->whereIn('StudentClassID', $members)->whereIn('SessionDate', $released->pluck('SessionDate')->unique()->all())
            ->whereNotIn('Status', ContractScheduleQuota::excludedStatuses())->get(['id', 'SessionDate', 'StartTime'])->toBase()->map($slot)->all();

        return $marked->reject(static fn (ClassSession $row): bool => $row->releaseMark !== null && in_array($slot($row), $live, true))
            ->map($slot)->unique()->reject(static fn (array $slot): bool => PackageDeductionService::slotNet((int) $package->getKey(), $slot) < 0)->count();
    }

    /** @return array{class_session_id: int, eligible: bool, refusal: ?string, before: array{status: ?string}, after: array{status: ?string}, version: ?string} */
    private static function row(int $id, ?string $refusal, ?ClassSession $session, ?string $version = null): array
    {
        $status = $session?->Status;

        return [
            'class_session_id' => $id,
            'eligible' => $refusal === null,
            'refusal' => $refusal,
            'before' => ['status' => $status],
            'after' => ['status' => $refusal === null ? 'cancelled' : $status],
            'version' => $version,
        ];
    }
}
