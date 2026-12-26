<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LearningRecord;
use App\Models\PackageSessionLedger;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\SubjectCreditTransfer;
use App\Services\SessionDeductionMismatches;
use App\Services\SharedPackagePlanningService;
use App\Support\DeadlockRetry;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * #6627: "this past lesson was not held": it is cancelled with no make-up lesson and no change to counters or money.
 * The mark in its note (ClassSession::NOT_HELD_NOTE) keeps automatic planning from adding the make-up lesson later.
 * Only a lesson nobody left any evidence on qualifies; every other id comes back with a refusal code. The caller passes
 * the ordinary cancellation, and POST class-sessions/{id}/restore undoes each one.
 */
final class LessonNotHeld
{
    /** Missing, or not a lesson of a student in the caller's campuses: one code, so an answer never tells which. */
    public const NOT_FOUND = 'not_found';
    /** A record on the lesson belongs to another student (#6642): nothing about that record is told. */
    public const LINKED = 'linked_to_other_student';
    public const NOT_SCHEDULED = 'not_scheduled';
    public const NOT_PAST = 'not_past';
    public const LOCKED = 'settlement_locked';
    public const SIGN_IN = 'has_sign_in';
    public const LEARNING_RECORD = 'has_learning_record';
    public const DEDUCTED = 'already_deducted';
    /** Its credit was moved to another contract, so restore would refuse to bring the lesson back. */
    public const NOT_RESTORABLE = 'restore_not_possible';
    /** Its note has no room for the mark and for what restore adds after it; nobody's text is cut to make room. */
    public const NOTE_FULL = 'note_too_long';
    public const FAILED = 'write_failed';

    /** ClassSession.Note is VARCHAR(255). */
    private const NOTE_LIMIT = 255;
    private const RESTORED_SUFFIX = '; recovered-cancelled';

    /**
     * @param list<int> $ids
     * @param list<int>|null $campusIds null = every campus (super admin); an empty list is no campus
     * @param Closure(ClassSession): void $cancel the ordinary cancellation of one locked lesson, without a make-up lesson
     * @return list<array{class_session_id: int, eligible: bool, refusal: ?string, before: array{status: ?string}, after: array{status: ?string}}>
     */
    public function run(array $ids, ?array $campusIds, string $reason, bool $dryRun, Closure $cancel): array
    {
        $linked = $this->linkedLessons($ids, $campusIds);
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = $dryRun
                ? self::row($id, ...$this->judge($id, $campusIds, $linked, false))
                : $this->mark($id, $campusIds, $linked, $reason, $cancel);
        }

        return $rows;
    }

    /**
     * @param list<int>|null $campusIds
     * @param array<int, true> $linked
     * @param Closure(ClassSession): void $cancel
     * @return array{class_session_id: int, eligible: bool, refusal: ?string, before: array{status: ?string}, after: array{status: ?string}}
     */
    private function mark(int $id, ?array $campusIds, array $linked, string $reason, Closure $cancel): array
    {
        $status = null;
        try {
            return DB::transaction(function () use ($id, $campusIds, $linked, $reason, $cancel, &$status): array {
                [$refusal, $session] = $this->judge($id, $campusIds, $linked, true);
                $row = self::row($id, $refusal, $session);
                $status = $row['before']['status'];
                if ($refusal === null && $session !== null) {
                    $cancel($session);
                    $this->noteReason($session, $reason);
                }

                return $row;
            }, DeadlockRetry::ATTEMPTS);
        } catch (Throwable $e) {
            // This lesson rolled back; the ones before it are committed, so the caller must still get every row.
            report($e);

            return ['class_session_id' => $id, 'eligible' => false, 'refusal' => self::FAILED, 'before' => ['status' => $status], 'after' => ['status' => $status]];
        }
    }

    /**
     * @param list<int>|null $campusIds
     * @param array<int, true> $linked
     * @return array{0: ?string, 1: ?ClassSession} the refusal (null = eligible), and the lesson when the caller may see it
     */
    private function judge(int $id, ?array $campusIds, array $linked, bool $lock): array
    {
        // Lesson, then course: the order restore locks in.
        $session = ClassSession::query()->whereKey($id)->when($lock, static fn ($q) => $q->lockForUpdate())->first();
        $course = $session === null ? null
            : StudentClass::query()->whereKey($session->StudentClassID)->when($lock, static fn ($q) => $q->lockForUpdate())->first();
        $campus = $course === null ? null : Student::query()->whereKey($course->StudentID)->when($lock, static fn ($q) => $q->sharedLock())->value('CampusID');
        if ($session === null || $course === null || $campus === null || ($campusIds !== null && !in_array((int) $campus, $campusIds, true))) {
            return [self::NOT_FOUND, null];
        }

        return [match (true) {
            isset($linked[$id]) => self::LINKED,
            strtolower(trim((string) $session->Status)) !== 'scheduled' => self::NOT_SCHEDULED,
            substr((string) $session->SessionDate, 0, 10) >= Carbon::today()->toDateString() => self::NOT_PAST,
            $course->isUsageSettlementLocked() => self::LOCKED,
            StudentSignIn::query()->where('ClassSessionID', $id)->whereNull('VoidedAt')->exists() => self::SIGN_IN,
            // A voided one counts too: someone once wrote about this lesson.
            LearningRecord::query()->where('ClassSessionID', $id)->exists() => self::LEARNING_RECORD,
            $this->isDeducted($id) => self::DEDUCTED,
            !$this->isRestorable((int) $course->getKey()) => self::NOT_RESTORABLE,
            mb_strlen(self::note($session) . self::RESTORED_SUFFIX) > self::NOTE_LIMIT => self::NOTE_FULL,
            default => null,
        }, $session];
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

    /** The cancellation's own audit row carries the reason. No restorable row means no way back, so the cancel rolls back. */
    private function noteReason(ClassSession $session, string $reason): void
    {
        $audit = ScheduleAuditLog::query()->where('session_id', $session->getKey())->where('action_type', 'update')->latest('id')->first();
        if ($audit === null || !$audit->recordsRestorableCancellation()) {
            throw new \LogicException("Lesson {$session->getKey()} has no restorable cancellation record.");
        }
        $audit->update(['description' => "標記未上課 #{$session->getKey()}：{$reason}"]);
    }

    /**
     * @param list<int> $ids
     * @param list<int>|null $campusIds
     * @return array<int, true>
     */
    private function linkedLessons(array $ids, ?array $campusIds): array
    {
        $campuses = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')->whereIn('cs.id', $ids)
            ->when($campusIds !== null, static fn ($q) => $q->whereIn('s.CampusID', $campusIds ?? []))
            ->distinct()->pluck('s.CampusID');
        $linked = [];
        foreach ($campuses as $campusId) {
            $linked += SessionDeductionMismatches::foreignEvidence((int) $campusId)['lessons'];
        }

        return $linked;
    }

    /**
     * Plan lessons held back by the marked lessons of its running members, so none is re-planned. In a group plan one date
     * and time is one lesson for all members; a slot another member still holds is already counted by that member's row.
     */
    public static function inPool(CoursePackage $package): int
    {
        $members = static fn () => StudentClass::query()->where('PackageID', $package->getKey())->select('ID');
        $marked = ClassSession::query()->notHeld()->whereIn('StudentClassID', $members()
            ->where(static fn ($q) => $q->where('Stop', 0)->orWhereNull('Stop')))->get(['SessionDate', 'StartTime']);
        if ($marked->isEmpty() || !in_array((string) $package->class_type, SharedPackagePlanningService::GROUP_CLASS_TYPES, true)) {
            return $marked->count();
        }
        $slot = static fn (ClassSession $row): string => substr((string) $row->SessionDate, 0, 10) . '|' . substr((string) $row->StartTime, 0, 5);
        $held = ClassSession::query()->whereIn('StudentClassID', $members())->whereIn('SessionDate', $marked->pluck('SessionDate')->unique()->all())
            ->whereNotIn('Status', [...ContractScheduleQuota::excludedStatuses(), SessionStatus::VOIDED])->get(['SessionDate', 'StartTime']);

        return $marked->map($slot)->unique()->diff($held->map($slot))->count();
    }

    /** The lesson's note with the mark last, also when it was marked and restored before. */
    public static function note(ClassSession $session): string
    {
        $parts = array_diff(array_filter(array_map('trim', explode(';', (string) $session->Note))), [ClassSession::NOT_HELD_NOTE, 'recovered-cancelled']);

        return implode('; ', [...$parts, ClassSession::NOT_HELD_NOTE]);
    }

    /** @return array{class_session_id: int, eligible: bool, refusal: ?string, before: array{status: ?string}, after: array{status: ?string}} */
    private static function row(int $id, ?string $refusal, ?ClassSession $session): array
    {
        $status = $session?->Status;

        return [
            'class_session_id' => $id,
            'eligible' => $refusal === null,
            'refusal' => $refusal,
            'before' => ['status' => $status],
            'after' => ['status' => $refusal === null ? 'cancelled' : $status],
        ];
    }
}
