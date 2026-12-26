<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\PackageSessionLedger;
use App\Models\ScheduleAuditLog;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\SubjectCreditTransfer;
use App\Support\DeadlockRetry;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * #6627: super_admin-only, dry-run-by-default resolution for `manual_review` duplicate-session groups
 * that PATCH admin/duplicate-sessions/p2-review/{groupId} refuses with 422.
 * Refuses the whole group if any dropped session has a live sign-in, live learning record, settlement lock,
 * or non-restorable contract; every cancelled session carries a restorable ScheduleAuditLog row so
 * POST class-sessions/{id}/restore can undo it.
 */
final class DuplicateSessionManualResolveService
{
    /**
     * @param list<int>|null $shownIds optional optimistic concurrency snapshot of reviewed session ids
     * @return array{status: int, body: array<string, mixed>}
     */
    public function run(
        string $groupId,
        int $studentId,
        string $date,
        string $time,
        int $keepScId,
        string $reason,
        bool $dryRun,
        ?array $shownIds,
        int $actorId,
    ): array {
        $loadGroupRows = static fn () => DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->where('sc.StudentID', $studentId)
            ->where('cs.SessionDate', $date)
            ->whereRaw('SUBSTRING(cs.StartTime,1,5) = ?', [$time])
            ->where(DuplicateSessionGroups::eligibility())
            ->select(
                'cs.id',
                'cs.StudentClassID',
                'cs.SessionDate',
                'cs.Status',
                'cs.Status as session_status',
                'cs.Note',
                'sc.SessionCount',
                'sc.StartDate',
                'sc.Stop',
                's.CampusID as campus_id'
            )
            ->orderBy('cs.id')
            ->get();

        return DB::transaction(function () use (
            $groupId,
            $studentId,
            $date,
            $time,
            $keepScId,
            $reason,
            $dryRun,
            $shownIds,
            $actorId,
            $loadGroupRows,
        ): array {
            $initial = $loadGroupRows();
            if ($initial->isEmpty()) {
                return ['status' => 404, 'body' => ['message' => '找不到對應的重複群組']];
            }

            // Same lock order as patchP2Review / SessionDeductionService: StudentClass by ID, then ClassSession by id.
            $scIds = $initial->pluck('StudentClassID')->map(static fn ($v): int => (int) $v)->unique()->sort()->values()->all();
            $lockSessionIds = $shownIds !== null
                ? collect($shownIds)->merge($initial->pluck('id')->map(static fn ($v): int => (int) $v))->unique()->sort()->values()->all()
                : $initial->pluck('id')->map(static fn ($v): int => (int) $v)->sort()->values()->all();

            $lockedCourses = StudentClass::query()->whereIn('ID', $scIds)->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
            ClassSession::query()->whereIn('id', $lockSessionIds)->orderBy('id')->lockForUpdate()->pluck('id');

            $rows = $loadGroupRows();
            if ($rows->isEmpty()) {
                return ['status' => 404, 'body' => ['message' => '找不到對應的重複群組']];
            }

            $currentIds = $rows->pluck('id')->map(static fn ($v): int => (int) $v)->sort()->values()->all();
            $rowsBySc = [];
            foreach ($rows as $row) {
                $rowsBySc[(int) $row->StudentClassID][] = $row;
            }

            if (count($rowsBySc) < 2 || ($shownIds !== null && $currentIds !== $shownIds)) {
                return ['status' => 409, 'body' => ['message' => '這組已經有人處理或資料已變動，請重新整理']];
            }

            $refusals = [];
            $addRefusal = static function (string $code, string $message, array $extra = []) use (&$refusals): void {
                $refusals[] = ['code' => $code, 'message' => $message] + $extra;
            };

            if (!DuplicateSessionGroups::needsManualReview($rowsBySc)) {
                $addRefusal('not_manual_review', '此群組非 manual_review，請改用一般重疊課審核路徑');
            }
            if (!isset($rowsBySc[$keepScId])) {
                $addRefusal('keep_not_in_group', 'keep_student_class_id 不在此重複群組內', ['student_class_id' => $keepScId]);
            }

            $keptSessionIds = [];
            $sessionsToCancel = [];
            $deductionsToReverse = [];
            $droppedRows = [];

            foreach ($rows as $row) {
                $sid = (int) $row->id;
                $scId = (int) $row->StudentClassID;
                if ($scId === $keepScId) {
                    $keptSessionIds[] = $sid;
                    continue;
                }
                $droppedRows[] = $row;

                $wasCancelled = strtolower((string) $row->Status) === 'cancelled';
                $course = $lockedCourses->get($scId);

                if (StudentSignIn::query()->where('ClassSessionID', $sid)->whereNull('VoidedAt')->exists()) {
                    $addRefusal('dropped_session_has_sign_in', "堂次 #{$sid} 仍有有效簽到紀錄，不可取消（已拒絕整組）", [
                        'class_session_id' => $sid,
                        'student_class_id' => $scId,
                    ]);
                }
                if (LearningRecord::query()->where('ClassSessionID', $sid)->whereNull('VoidedAt')->exists()) {
                    $addRefusal('dropped_session_has_learning_record', "堂次 #{$sid} 仍有有效學習紀錄，不可取消（已拒絕整組）", [
                        'class_session_id' => $sid,
                        'student_class_id' => $scId,
                    ]);
                }
                if ($course instanceof StudentClass && $course->isUsageSettlementLocked()) {
                    $addRefusal('dropped_contract_settlement_locked', "合約 #{$scId} 已鎖定結算狀態，不可調整", [
                        'class_session_id' => $sid,
                        'student_class_id' => $scId,
                    ]);
                }
                if (!$wasCancelled && !$this->isRestorable($scId)) {
                    $addRefusal('restore_not_possible', "合約 #{$scId} 無法復原取消堂次，已拒絕整組", [
                        'class_session_id' => $sid,
                        'student_class_id' => $scId,
                    ]);
                }

                $sessionsToCancel[] = [
                    'class_session_id' => $sid,
                    'student_class_id' => $scId,
                    'before_status' => strtolower((string) $row->Status),
                    'after_status' => 'cancelled',
                    'will_cancel' => !$wasCancelled,
                ];

                $deduction = $this->inspectSessionDeductions($scId, $sid);
                if ($deduction['will_reverse']) {
                    $deductionsToReverse[] = $deduction;
                }
            }

            $eligible = $refusals === [];
            $groupSummary = [
                'group_id' => $groupId,
                'student_id' => $studentId,
                'date' => $date,
                'time' => $time,
                'keep_student_class_id' => $keepScId,
                'kept_session_ids' => $keptSessionIds,
            ];

            if (!$eligible) {
                return [
                    'status' => $dryRun ? 200 : 422,
                    'body' => [
                        'dry_run' => $dryRun,
                        'eligible' => false,
                        'refusals' => $refusals,
                        'group' => $groupSummary,
                        'sessions_to_cancel' => $sessionsToCancel,
                        'deductions_to_reverse' => $deductionsToReverse,
                    ],
                ];
            }

            $cancelledCount = 0;
            $alreadyCancelledCount = 0;
            $reversedCount = 0;
            $cancelledSessionIds = [];
            $reversedSessionIds = [];

            if (!$dryRun) {
                $affectedScIds = [];
                $voidReason = '管理員重疊課 manual_review 處理：' . $reason;

                foreach ($droppedRows as $row) {
                    $sid = (int) $row->id;
                    $scId = (int) $row->StudentClassID;
                    $session = ClassSession::query()->whereKey($sid)->lockForUpdate()->first();
                    if (!$session instanceof ClassSession) {
                        continue;
                    }

                    $affectedScIds[$scId] = true;
                    $wasCancelled = strtolower((string) $session->Status) === 'cancelled';

                    if (!$wasCancelled) {
                        $session->Status = 'cancelled';
                        $session->Note = trim(((string) $session->Note) . " 管理員重疊課處理（保留合約 {$keepScId}）");
                        $session->save();
                        $this->verifyAndAnnotateCancellationAudit($session, $reason);
                        $cancelledCount++;
                        $cancelledSessionIds[] = $sid;
                    } else {
                        $alreadyCancelledCount++;
                    }

                    if (SessionDeductionService::reverseForSession(
                        $scId,
                        $sid,
                        'duplicate_session_manual_review',
                        $actorId > 0 ? $actorId : null,
                        $voidReason
                    )) {
                        $reversedCount++;
                        $reversedSessionIds[] = $sid;
                    }
                }

                // Preserve Stop across recomputeCounters (same #6399 safeguard as patchP2Review).
                $stops = DB::table('StudentClass')->whereIn('ID', array_keys($affectedScIds))->pluck('Stop', 'ID');
                foreach (array_keys($affectedScIds) as $scId) {
                    SessionDeductionService::recomputeCounters((int) $scId);
                    DB::table('StudentClass')->where('ID', $scId)->update(['Stop' => (int) $stops[$scId]]);
                }

                $campusId = (int) ($rows->first()->campus_id ?? 0);
                SecurityAuditEvent::append('duplicate_session.manual_review_resolved', 'success', [
                    'actor_type' => 'user',
                    'actor_id' => $actorId > 0 ? $actorId : null,
                    'subject_type' => 'student_class',
                    'subject_id' => $keepScId,
                    'campus_id' => $campusId > 0 ? $campusId : null,
                ], [
                    'group_id' => $groupId,
                    'student_id' => $studentId,
                    'date' => $date,
                    'time' => $time,
                    'keep_student_class_id' => $keepScId,
                    'cancelled_session_ids' => $cancelledSessionIds,
                    'reversed_session_ids' => $reversedSessionIds,
                    'reason_hash' => sha1($reason),
                ], true);

                Log::info('duplicate_session_manual_review_resolved', [
                    'group_id' => $groupId,
                    'student_id' => $studentId,
                    'date' => $date,
                    'time' => $time,
                    'keep_sc_id' => $keepScId,
                    'cancelled_count' => $cancelledCount,
                    'already_cancelled_count' => $alreadyCancelledCount,
                    'reversed_count' => $reversedCount,
                    'executed_by' => $actorId,
                ]);
            }

            return [
                'status' => 200,
                'body' => [
                    'dry_run' => $dryRun,
                    'eligible' => true,
                    'refusals' => [],
                    'group' => $groupSummary,
                    'sessions_to_cancel' => $sessionsToCancel,
                    'deductions_to_reverse' => $deductionsToReverse,
                ] + ($dryRun ? [] : [
                    'cancelled_count' => $cancelledCount,
                    'already_cancelled_count' => $alreadyCancelledCount,
                    'reversed_count' => $reversedCount,
                ]),
            ];
        }, DeadlockRetry::ATTEMPTS);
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

    /** Every cancelled session must have a restorable ScheduleAuditLog row; otherwise roll back the transaction. */
    private function verifyAndAnnotateCancellationAudit(ClassSession $session, string $reason): void
    {
        $audit = ScheduleAuditLog::query()
            ->where('session_id', $session->getKey())
            ->where('action_type', 'update')
            ->latest('id')
            ->first();
        if (!$audit instanceof ScheduleAuditLog || !$audit->recordsRestorableCancellation()) {
            throw new \LogicException("Session {$session->getKey()} has no restorable cancellation audit record.");
        }
        $audit->update(['description' => "管理員重疊課處理 #{$session->getKey()}：{$reason}"]);
    }

    /**
     * @return array{class_session_id: int, student_class_id: int, course_ledger_ids: list<int>, package_ledger_ids: list<int>, will_reverse: bool}
     */
    private function inspectSessionDeductions(int $studentClassId, int $sessionId): array
    {
        $courseRows = DB::table('session_deduction_ledger')
            ->where('student_class_id', $studentClassId)
            ->where('class_session_id', $sessionId)
            ->orderBy('id')
            ->get(['id', 'event_type', 'minutes']);

        $allHaveMinutes = $courseRows->isNotEmpty() && $courseRows->every(static fn ($r): bool => $r->minutes !== null);
        $courseNet = 0;
        foreach ($courseRows as $r) {
            $weight = $allHaveMinutes ? (int) $r->minutes : 1;
            $courseNet += match ($r->event_type) {
                'deduct' => $weight,
                'reverse' => -$weight,
                default => 0,
            };
        }

        $pkgRows = PackageSessionLedger::query()
            ->where('class_session_id', $sessionId)
            ->orderBy('id')
            ->get(['id', 'delta']);
        $pkgNet = (int) $pkgRows->sum('delta');

        $willReverse = $courseNet > 0 || $pkgNet < 0;

        return [
            'class_session_id' => $sessionId,
            'student_class_id' => $studentClassId,
            'course_ledger_ids' => $courseNet > 0 ? $courseRows->pluck('id')->map(static fn ($v): int => (int) $v)->all() : [],
            'package_ledger_ids' => $pkgNet < 0 ? $pkgRows->pluck('id')->map(static fn ($v): int => (int) $v)->all() : [],
            'will_reverse' => $willReverse,
        ];
    }
}
