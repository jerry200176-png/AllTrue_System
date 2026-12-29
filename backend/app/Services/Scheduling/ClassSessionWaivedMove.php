<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\ClassSessionReassignment;
use App\Models\CoursePackage;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\HeldClassSessionOverlap;
use App\Services\LessonBalance;
use App\Services\SessionDeductionMismatches;
use App\Services\SessionDeductionService;
use App\Support\DeadlockRetry;
use Illuminate\Support\Facades\DB;

/**
 * #6665 route A: head office moves a held lesson out of a 確認不收 contract to the student's other contract of the same subject,
 * and back. ClassSessionContractReassigner does the move; this decides whether it may, and keeps the basis in the audit row.
 */
final class ClassSessionWaivedMove
{
    private const SOURCE = 'waived_contract_move';

    /**
     * @param array<string, mixed> $basis basis, basis_note, bug_report_id
     * @return array{status: int, body: array<string, mixed>}
     */
    public function move(int $lessonId, int $targetId, array $basis, bool $dryRun, ?string $token, int $actorId): array
    {
        return DB::transaction(function () use ($lessonId, $targetId, $basis, $dryRun, $token, $actorId): array {
            ClassSessionHqCorrection::assertHeadOffice($actorId);
            [$lesson, $from, $to, $campusId] = $this->lock($lessonId, $targetId);
            if ($lesson === null || $from === null) {
                return ['status' => 404, 'body' => ['message' => '找不到這堂課']];
            }
            $refusal = $from->isWaived() && (int) $from->getAttribute('PackageID') <= 0
                ? $this->refusal($lesson, $from, $to, $to, $campusId)
                : ['source_not_waived', '這堂課不在「確認不收」的合約上，請用一般的「改到其他合約」'];
            // Any held lesson of the student in that slot, on whatever contract: which one counts is decided first (route B).
            if ($refusal === null && ($held = app(HeldClassSessionOverlap::class)->conflict($lesson)) !== null) {
                $refusal = ['slot_already_held', '這位學生同一時段已有另一堂上過的課，請先決定留哪一堂，再搬這一堂', ['conflict_session_id' => $held->conflictSessionId]];
            }
            // A lesson in that slot whose debit is still open (cancelled without returning it) has charged the slot already.
            $others = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')->where('sc.StudentID', $from->getAttribute('StudentID'))
                ->where('cs.SessionDate', $lesson->SessionDate)->where('cs.id', '<>', $lessonId)
                ->whereRaw('SUBSTRING(cs.StartTime, 1, 5) < ? AND SUBSTRING(cs.EndTime, 1, 5) > ?', [substr($lesson->EndTime, 0, 5), substr($lesson->StartTime, 0, 5)])->pluck('cs.id')->all();
            if ($refusal === null && ($open = array_keys(ClassSessionDeleteGuard::ledgerBearingSessionIds($others))) !== []) {
                $refusal = ['slot_debit_unsettled', '同一時段有另一堂課的扣堂還沒退回，請先核對，避免重複扣堂', ['conflict_session_id' => $open[0]]];
            }

            // A corrected time can differ from the cancelled booking. Only the destination
            // contract is relevant outside the overlapping slot. Do not infer a refund.
            if ($refusal === null && $to !== null && ($pending = self::cancelledDebit($to, (string) $lesson->SessionDate)) !== null) {
                $refusal = ['cancelled_target_debit_unsettled', '要搬入的合約當天有已取消卻仍有扣堂紀錄的課。請先核對該堂的扣退，再重新預覽。', ['conflict_session_id' => $pending]];
            }

            return $this->write('move', $targetId, $lesson, $from, $to, $refusal, $dryRun, $token, $actorId, (string) $basis['basis_note'], $basis);
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * @param array<string, mixed> $basis basis, basis_note, bug_report_id
     * @return array{status: int, body: array<string, mixed>}
     */
    public function undo(int $lessonId, int $reassignmentId, array $basis, bool $dryRun, ?string $token, int $actorId): array
    {
        return DB::transaction(function () use ($lessonId, $reassignmentId, $basis, $dryRun, $token, $actorId): array {
            ClassSessionHqCorrection::assertHeadOffice($actorId);
            ClassSession::query()->whereKey($lessonId)->lockForUpdate()->first();
            $audit = ScheduleAuditLog::query()->where('session_id', $lessonId)->where('action_type', 'update')->orderByDesc('id')->sharedLock()->get()
                ->first(static fn (ScheduleAuditLog $row): bool => data_get($row->getAttribute('new_data'), 'source') === self::SOURCE
                    && (int) data_get($row->getAttribute('new_data'), 'reassignment_id') === $reassignmentId);
            $moved = (array) $audit?->getAttribute('new_data');
            [$lesson, $from, $to, $campusId] = $this->lock($lessonId, (int) data_get($audit?->getAttribute('old_data'), 'StudentClassID'));
            if ($audit === null || $lesson === null || $from === null) {
                return ['status' => 404, 'body' => ['message' => '找不到這次搬課的紀錄']];
            }
            $last = (int) ClassSessionReassignment::query()->where('class_session_id', $lessonId)->sharedLock()->max('id');
            $refusal = match (true) {
                $last !== $reassignmentId || (int) $from->getKey() !== (int) $moved['StudentClassID']
                    => ['already_undone_or_moved', '這次搬課已經還原，或這堂課後來又搬過，不能再還原這一次'],
                (int) $from->getAttribute('PackageID') !== (int) $moved['plan_id'] || ClassSessionHqCorrection::chargeState($lessonId) !== $moved['charge_state']
                    => ['changed_since_move', '這堂課的時間、狀態、點名、扣堂或所屬方案在搬課後有變動，不能直接還原'],
                $to === null || !$to->isWaived() || (int) $to->getAttribute('PackageID') > 0 => ['source_not_waived', '原本的合約已不是「確認不收」，或已併入方案，不能直接還原'],
                default => $this->refusal($lesson, $from, $to, $from, $campusId),
            };
            $current = $this->counters($from, $to);
            $result = $this->write('move_undo', $reassignmentId, $lesson, $from, $to, $refusal, $dryRun, $token, $actorId, (string) $basis['basis_note'],
                ['source' => self::SOURCE . '_undone', 'undone_reassignment_id' => $reassignmentId] + $basis, back: true);
            if (isset($result['body']['reassignment_id'])) {
                ClassSessionHqCorrection::putBackCounters($moved['counters']['before'], $moved['counters']['after'], $current);
            }

            return $result;
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * The destination contract and its plan are locked by lock(). Use current reads
     * on preview and confirmation, even inside a pre-existing repeatable-read view.
     * A reversal on a different contract or plan cannot cancel this one's charge.
     * Without a day: the contract's first such lesson on any date.
     */
    public static function cancelledDebit(StudentClass $target, ?string $day): ?int
    {
        $ids = DB::table('ClassSession')->where('StudentClassID', $target->getKey())
            ->when($day !== null, static fn ($q) => $q->where('SessionDate', $day))
            ->whereIn(DB::raw('LOWER(Status)'), ['cancelled', 'voided'])
            ->orderBy('id')->sharedLock()->pluck('id');
        if ($ids->isEmpty()) return null;

        $unit = SessionDeductionService::billingStandardMinutes($target);
        $course = DB::table('session_deduction_ledger')->whereIn('class_session_id', $ids)
            ->groupBy('class_session_id', 'student_class_id')
            ->havingRaw("SUM(CASE event_type WHEN 'deduct' THEN 1 WHEN 'reverse' THEN -1 ELSE 0 END) <> 0
                OR SUM(CASE event_type WHEN 'deduct' THEN COALESCE(minutes, ?) WHEN 'reverse' THEN -COALESCE(minutes, ?) ELSE 0 END) <> 0",
                [$unit, $unit])
            ->orderBy('class_session_id')->sharedLock()->value('class_session_id');
        if ($course !== null) return (int) $course;

        $plan = DB::table('package_session_ledger')->whereIn('class_session_id', $ids)
            ->groupBy('class_session_id', 'package_id')->havingRaw('SUM(delta) <> 0')
            ->orderBy('class_session_id')->sharedLock()->value('class_session_id');
        if ($plan !== null) return (int) $plan;

        // Active deducted sign-ins can still count toward usage even with no outstanding ledger debit.
        $signIn = StudentSignIn::query()->active()->whereIn('ClassSessionID', $ids)
            ->where('StudentClassID', $target->getKey())->where('SessionDeducted', true)
            ->orderBy('ClassSessionID')->sharedLock()->value('ClassSessionID');

        return $signIn === null ? null : (int) $signIn;
    }

    /**
     * Lesson, contracts, plans, student: the reassigner's order. Locking reads only.
     * @return array{0: ?ClassSession, 1: ?StudentClass, 2: ?StudentClass, 3: ?int} the lesson, its contract, the other contract, the student's campus
     */
    private function lock(int $lessonId, int $otherId): array
    {
        $lesson = ClassSession::query()->whereKey($lessonId)->lockForUpdate()->first();
        $fromId = (int) $lesson?->getAttribute('StudentClassID');
        $courses = StudentClass::query()->whereIn('ID', [$fromId, $otherId])->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
        CoursePackage::query()->whereIn('id', $courses->pluck('PackageID')->filter()->all())->orderBy('id')->lockForUpdate()->get(['id']);
        $from = $courses->get($fromId);
        $campus = $from === null ? null : Student::query()->whereKey($from->getAttribute('StudentID'))->lockForUpdate()->value('CampusID');

        return [$lesson, $from, $courses->get($otherId), $campus === null ? null : (int) $campus];
    }

    /** @return array{StudentClass: array<int, array<string, mixed>>, course_packages: array<int, array<string, mixed>>} */
    private function counters(StudentClass $from, ?StudentClass $to): array
    {
        $ids = static fn (string $column): array => array_values(array_unique(array_filter([(int) $from->getAttribute($column), (int) $to?->getAttribute($column)])));

        return LessonBalance::stored($ids('ID'), $ids('PackageID'));
    }

    /**
     * The rules a move and its undo share. $open is the contract that is not the waived one.
     * @return array{0: string, 1: string}|null
     */
    private function refusal(ClassSession $lesson, StudentClass $from, ?StudentClass $to, ?StudentClass $open, ?int $campusId): ?array
    {
        $studentId = (int) $from->getAttribute('StudentID');
        $lessonId = (int) $lesson->id;
        if ($to === null || $open === null || (int) $to->getKey() === (int) $from->getKey() || (int) $to->getAttribute('StudentID') !== $studentId
            || (int) $to->getAttribute('SubjectID') !== (int) $from->getAttribute('SubjectID')) {
            return ['target_not_same_subject', '只能搬到同一位學生、同一科目的另一份合約'];
        }
        $planId = (int) $open->getAttribute('PackageID');

        return match (true) {
            !in_array(strtolower(trim((string) $lesson->Status)), ClassSession::HELD_STATUSES, true) => ['lesson_not_held', '只能搬已上課的堂次'],
            $open->isUsageSettlementLocked() => ['target_settled', "合約 #{$open->getKey()} 已結清或結案，堂數不能再變動"],
            $planId > 0 && CoursePackage::query()->whereKey($planId)->sharedLock()->first()?->isOwnedBy($studentId, $campusId) !== true
                => ['plan_not_owned', '課程連到的方案不屬於這位學生目前的分校'],
            isset(SessionDeductionMismatches::foreignEvidence(null, $lessonId)['lessons'][$lessonId]) => ['linked_to_other_student', '這堂課的紀錄連到別的學生，請先釐清'],
            ClassSessionHqCorrection::monthLocked([$lessonId], [(int) $campusId, $from->teachingCampusId(), $to->teachingCampusId()], (string) $lesson->SessionDate)
                => ['month_locked', '這個月的薪資或帳務已結算，不能再改'],
            default => null,
        };
    }

    /**
     * @param int $names bound into the token: the target contract, or the move to undo
     * @param array{0: string, 1: string, 2?: array<string, mixed>}|null $refusal
     * @param array<string, mixed> $sign what the audit row says besides the move itself
     * @return array{status: int, body: array<string, mixed>}
     */
    private function write(string $operation, int $names, ClassSession $lesson, StudentClass $from, ?StudentClass $to, ?array $refusal, bool $dryRun,
        ?string $token, int $actorId, string $reason, array $sign, bool $back = false): array
    {
        $lessonId = (int) $lesson->id;
        $refused = static fn (string $code, string $message, array $extra = []): array => ['status' => $dryRun ? 200 : 422,
            'body' => ['dry_run' => $dryRun, 'eligible' => false, 'class_session_id' => $lessonId, 'refusals' => [['code' => $code, 'message' => $message] + $extra]]];
        if ($refusal !== null || $to === null) {
            return $refused(...($refusal ?? ['target_not_same_subject', '找不到目標合約']));
        }
        $before = $this->counters($from, $to);
        $expected = hash_hmac('sha256', "{$operation}:{$names}:{$lessonId}:" . ClassSessionHqCorrection::version([$lessonId], array_keys($before['StudentClass']),
            array_keys($before['course_packages'])), (string) config('app.key'));
        if (!$dryRun && !hash_equals($expected, (string) $token)) {
            return ['status' => 409, 'body' => ['dry_run' => false, 'eligible' => false, 'code' => 'stale_preview', 'message' => '資料在預覽後有變動，或沒有帶預覽憑證，請重新預覽']];
        }
        $moved = app(ClassSessionContractReassigner::class)->reassign($lessonId, (int) $to->getKey(), $reason, $actorId, $dryRun,
            waived: $back ? ClassSessionContractReassigner::BACK_TO_WAIVED : ClassSessionContractReassigner::OUT_OF_WAIVED);
        if (isset($moved['locked']) || isset($moved['error'])) {
            return isset($moved['error']) ? $refused('move_refused', $moved['error']) : $refused('assessment_teacher_locked', '這堂的評量是另一位老師寫的，不能搬到這位老師的合約');
        }
        $body = ['dry_run' => $dryRun, 'eligible' => true, 'refusals' => [], 'class_session_id' => $lessonId] + $moved;
        if ($dryRun) {
            return ['status' => 200, 'body' => $body + ['preview_token' => $expected]];
        }
        $reassignmentId = (int) ClassSessionReassignment::query()->where('class_session_id', $lessonId)->max('id');
        ScheduleAuditLog::create([
            'session_id' => $lessonId, 'action_type' => 'update', 'operator_id' => $actorId,
            'branch_id' => (int) Student::query()->whereKey($from->getAttribute('StudentID'))->value('CampusID') ?: null,
            'description' => mb_substr("課堂 #{$lessonId} 由合約 #{$from->getKey()} 改掛到 #{$to->getKey()}：{$reason}", 0, 255),
            'old_data' => ['StudentClassID' => (int) $from->getKey(), 'Status' => $lesson->Status],
            'new_data' => $sign + ['StudentClassID' => (int) $to->getKey(), 'Status' => $lesson->Status,
                'source' => self::SOURCE, 'reassignment_id' => $reassignmentId, 'plan_id' => (int) $to->getAttribute('PackageID'),
                'charge_state' => ClassSessionHqCorrection::chargeState($lessonId), 'counters' => ['before' => $before, 'after' => $this->counters($from, $to)]],
        ]);

        return ['status' => 200, 'body' => $body + ['reassignment_id' => $reassignmentId]];
    }
}
