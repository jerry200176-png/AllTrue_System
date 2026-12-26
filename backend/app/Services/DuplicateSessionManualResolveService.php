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
use Illuminate\Support\Str;

/**
 * #6627: super_admin-only, dry-run-by-default resolution for `manual_review` duplicate-session groups
 * that PATCH admin/duplicate-sessions/p2-review/{groupId} refuses with 422.
 * Refuses the whole group if any dropped session is already cancelled, has a live sign-in, live learning
 * record, settlement lock, non-restorable contract, or an unsupported package-only group debit; every
 * cancelled session carries a restorable ScheduleAuditLog row so POST class-sessions/{id}/restore can undo it.
 */
final class DuplicateSessionManualResolveService
{
    /** Group package class types where PackageDeductionService::reversePackageOnlyDebit() refuses reversal. */
    private const GROUP_PACKAGE_TYPES = ['one_on_two', 'one_on_three', 'one_on_many', 'tutoring'];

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
        ?string $previewToken = null,
    ): array {
        $loadGroupRows = static function (bool $locking = false) use ($studentId, $date, $time) {
            $query = DB::table('ClassSession as cs')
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
                    'cs.StartTimeHM',
                    'cs.Status',
                    'cs.Status as session_status',
                    'cs.Note',
                    'sc.SessionCount',
                    'sc.StartDate',
                    'sc.Stop',
                    'sc.PackageID',
                    's.CampusID as campus_id'
                )
                ->orderBy('cs.id');

            if ($locking) {
                $query->sharedLock();
            }

            return $query->get();
        };

        // Discover candidate IDs BEFORE opening the transaction so MySQL REPEATABLE READ does not
        // freeze a pre-lock snapshot before lockForUpdate() acquires row locks.
        $initial = $loadGroupRows(false);
        if ($initial->isEmpty()) {
            return ['status' => 404, 'body' => ['message' => '找不到對應的重複群組']];
        }

        $scIds = $initial->pluck('StudentClassID')->map(static fn ($v): int => (int) $v)->unique()->sort()->values()->all();
        $lockSessionIds = $shownIds !== null
            ? collect($shownIds)->merge($initial->pluck('id')->map(static fn ($v): int => (int) $v))->unique()->sort()->values()->all()
            : $initial->pluck('id')->map(static fn ($v): int => (int) $v)->sort()->values()->all();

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
            $previewToken,
            $scIds,
            $lockSessionIds,
            $loadGroupRows,
        ): array {
            // Same lock order as patchP2Review / SessionDeductionService: StudentClass by ID, then ClassSession by id.
            $lockedCourses = StudentClass::query()->whereIn('ID', $scIds)->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
            ClassSession::query()->whereIn('id', $lockSessionIds)->orderBy('id')->lockForUpdate()->pluck('id');

            // Current read under row locks so concurrent commits are always visible.
            $rows = $loadGroupRows(true);
            if ($rows->isEmpty()) {
                return ['status' => 404, 'body' => ['message' => '找不到對應的重複群組']];
            }

            $currentIds = $rows->pluck('id')->map(static fn ($v): int => (int) $v)->sort()->values()->all();
            $currentScIds = $rows->pluck('StudentClassID')->map(static fn ($v): int => (int) $v)->unique()->sort()->values()->all();
            $rowsBySc = [];
            foreach ($rows as $row) {
                $rowsBySc[(int) $row->StudentClassID][] = $row;
            }

            $hasUnlockedRow = array_diff($currentScIds, $scIds) !== [] || array_diff($currentIds, $lockSessionIds) !== [];
            if (count($rowsBySc) < 2 || $hasUnlockedRow || ($shownIds !== null && $currentIds !== $shownIds)) {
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
            } elseif (!in_array($keepScId, DuplicateSessionGroups::sidesWithTaughtLesson($rowsBySc), true)) {
                $addRefusal('keep_has_no_taught_session', "保留合約 #{$keepScId} 沒有實際上課堂次，不可作為保留方", ['student_class_id' => $keepScId]);
            }

            $keptSessionIds = [];
            $sessionsToCancel = [];
            $deductionsToReverse = [];
            $droppedRows = [];

            foreach ($rows as $row) {
                $sid = (int) $row->id;
                $scId = (int) $row->StudentClassID;
                $rowPkgId = (int) ($row->PackageID ?? 0);
                if ($rowPkgId > 0) {
                    $pkgOwner = DB::table('course_packages')->where('id', $rowPkgId)->sharedLock()->value('student_id');
                    if ($pkgOwner === null || (int) $pkgOwner !== $studentId) {
                        $addRefusal('foreign_package_owner', "合約 #{$scId} 連到非本人的共用方案，請先釐清歸屬", [
                            'class_session_id' => $sid,
                            'student_class_id' => $scId,
                        ]);
                    }
                }
                if ($scId === $keepScId) {
                    $keptSessionIds[] = $sid;
                    continue;
                }
                $droppedRows[] = $row;

                $wasCancelled = strtolower((string) $row->Status) === 'cancelled';
                $course = $lockedCourses->get($scId);

                if ($wasCancelled) {
                    $addRefusal('dropped_session_already_cancelled', "堂次 #{$sid} 已是取消狀態，無法透過標準復原路徑還原，請先釐清殘留扣堂", [
                        'class_session_id' => $sid,
                        'student_class_id' => $scId,
                    ]);
                }
                if (StudentSignIn::query()->where('ClassSessionID', $sid)->whereNull('VoidedAt')->sharedLock()->exists()) {
                    $addRefusal('dropped_session_has_sign_in', "堂次 #{$sid} 仍有有效簽到紀錄，不可取消（已拒絕整組）", [
                        'class_session_id' => $sid,
                        'student_class_id' => $scId,
                    ]);
                }
                if (LearningRecord::query()->where('ClassSessionID', $sid)->whereNull('VoidedAt')->sharedLock()->exists()) {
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

                $deduction = $this->inspectSessionDeductions(
                    $scId,
                    $sid,
                    $course instanceof StudentClass ? $course : null,
                    (string) ($row->SessionDate ?? ''),
                    (string) ($row->StartTimeHM ?? '')
                );
                if ($deduction['unsupported_reason'] !== null) {
                    $addRefusal(
                        $deduction['unsupported_reason'],
                        "堂次 #{$sid} 僅有不支援自動回補的方案扣堂紀錄，請先人工核對方案帳本",
                        ['class_session_id' => $sid, 'student_class_id' => $scId]
                    );
                } elseif ($deduction['will_reverse']) {
                    $deductionsToReverse[] = [
                        'class_session_id' => $deduction['class_session_id'],
                        'student_class_id' => $deduction['student_class_id'],
                        'course_ledger_ids' => $deduction['course_ledger_ids'],
                        'package_ledger_ids' => $deduction['package_ledger_ids'],
                        'will_reverse' => true,
                    ];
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

            $expectedToken = $this->computePreviewToken($groupSummary, $rows, $deductionsToReverse);
            if (!$dryRun && ($previewToken === null || !hash_equals($expectedToken, $previewToken))) {
                return [
                    'status' => 409,
                    'body' => [
                        'dry_run' => false,
                        'eligible' => false,
                        'code' => 'stale_preview',
                        'message' => '群組狀態已於預覽後變動或缺少預覽憑證，請重新預覽後再確認',
                        'preview_token' => $expectedToken,
                    ],
                ];
            }

            $cancelledCount = 0;
            $alreadyCancelledCount = 0;
            $reversedCount = 0;

            if (!$dryRun) {
                $affectedScIds = [];
                $voidReason = mb_substr('管理員重疊課 manual_review 處理：' . $reason, 0, 255);

                foreach ($droppedRows as $row) {
                    $sid = (int) $row->id;
                    $scId = (int) $row->StudentClassID;
                    $session = ClassSession::query()->whereKey($sid)->lockForUpdate()->first();
                    if (!$session instanceof ClassSession) {
                        continue;
                    }

                    $affectedScIds[$scId] = true;
                    $session->Status = 'cancelled';
                    $session->Note = trim(((string) $session->Note) . " 管理員重疊課處理（保留合約 {$keepScId}）");
                    $session->save();
                    $this->verifyAndAnnotateCancellationAudit($session, $keepScId, $reason);
                    $cancelledCount++;

                    if (SessionDeductionService::reverseForSession(
                        $scId,
                        $sid,
                        'duplicate_session',
                        $actorId > 0 ? $actorId : null,
                        $voidReason
                    )) {
                        $reversedCount++;
                    }
                }

                // Preserve Stop across recomputeCounters (same #6399 safeguard as patchP2Review).
                $stops = DB::table('StudentClass')->whereIn('ID', array_keys($affectedScIds))->pluck('Stop', 'ID');
                foreach (array_keys($affectedScIds) as $scId) {
                    SessionDeductionService::recomputeCounters((int) $scId);
                    DB::table('StudentClass')->where('ID', $scId)->update(['Stop' => (int) $stops[$scId]]);
                }

                $campusId = (int) ($rows->first()->campus_id ?? 0);
                $correlationId = (string) Str::uuid();
                SecurityAuditEvent::append('duplicate_session.manual_review_resolved', 'success', [
                    'correlation_id' => $correlationId,
                    'actor_type' => 'user',
                    'actor_id' => $actorId > 0 ? $actorId : null,
                    'subject_type' => 'student_class',
                    'subject_id' => $keepScId,
                    'campus_id' => $campusId > 0 ? $campusId : null,
                ], [
                    'reason_code' => 'manual_review_resolved',
                    'source' => 'duplicate_session',
                    'row_count' => $cancelledCount,
                    'recovered_session_count' => $reversedCount,
                    'reason_hash' => sha1($reason),
                ], true);

                Log::info('duplicate_session_manual_review_resolved', [
                    'correlation_id' => $correlationId,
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
                    'preview_token' => $expectedToken,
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

    /**
     * Bind confirm execution to exact locked group rows and ledger state observed during preview.
     *
     * @param  array<string, mixed>  $groupSummary
     * @param  \Illuminate\Support\Collection<int, \stdClass>  $rows
     * @param  list<array<string, mixed>>  $deductionsToReverse
     */
    private function computePreviewToken(array $groupSummary, $rows, array $deductionsToReverse): string
    {
        $payload = [
            'group' => $groupSummary,
            'rows' => $rows->map(static fn (\stdClass $r): array => [
                'id' => (int) $r->id,
                'sc' => (int) $r->StudentClassID,
                'status' => strtolower((string) $r->Status),
                'stop' => (int) $r->Stop,
                'pkg' => (int) ($r->PackageID ?? 0),
                'start' => (string) ($r->StartDate ?? ''),
                'count' => (int) ($r->SessionCount ?? 0),
            ])->values()->all(),
            'deductions' => $deductionsToReverse,
        ];

        $key = (string) (config('app.key') ?: 'alltrue-duplicate-manual-resolve-preview-v1');

        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), $key);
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
    private function verifyAndAnnotateCancellationAudit(ClassSession $session, int $keepScId, string $reason): void
    {
        $audit = ScheduleAuditLog::query()
            ->where('session_id', $session->getKey())
            ->where('action_type', 'update')
            ->latest('id')
            ->first();
        if (!$audit instanceof ScheduleAuditLog || !$audit->recordsRestorableCancellation()) {
            throw new \LogicException("Session {$session->getKey()} has no restorable cancellation audit record.");
        }
        $audit->update(['description' => mb_substr("管理員重疊課處理 #{$session->getKey()}（保留合約 {$keepScId}）：{$reason}", 0, 255)]);
    }

    /**
     * @return array{
     *   class_session_id: int,
     *   student_class_id: int,
     *   course_ledger_ids: list<int>,
     *   package_ledger_ids: list<int>,
     *   will_reverse: bool,
     *   unsupported_reason: ?string
     * }
     */
    private function inspectSessionDeductions(
        int $studentClassId,
        int $sessionId,
        ?StudentClass $course,
        string $sessionDate,
        string $startTimeHm,
    ): array {
        $courseRows = DB::table('session_deduction_ledger')
            ->where('student_class_id', $studentClassId)
            ->where('class_session_id', $sessionId)
            ->orderBy('id')
            ->sharedLock()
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
            ->sharedLock()
            ->get(['id', 'package_id', 'delta']);
        $pkgNet = (int) $pkgRows->sum('delta');

        $unsupportedReason = null;
        if ($courseNet <= 0 && $pkgNet < 0) {
            // Package-only debit delegates to PackageDeductionService::reversePackageOnlyDebit(), which
            // refuses contracts without a package or group-class slots. Match executor policy here so
            // preview never promises will_reverse=true for an unsupported debit.
            $packageId = $course !== null ? (int) ($course->PackageID ?? 0) : 0;
            if ($packageId <= 0) {
                $unsupportedReason = 'unsupported_package_only_debit';
            } else {
                $classType = (string) DB::table('course_packages')->where('id', $packageId)->sharedLock()->value('class_type');
                if (in_array($classType, self::GROUP_PACKAGE_TYPES, true) && $sessionDate !== '' && $startTimeHm !== '') {
                    $unsupportedReason = 'unsupported_package_only_group_debit';
                }
            }
        }

        $willReverse = $unsupportedReason === null && ($courseNet > 0 || $pkgNet < 0);

        return [
            'class_session_id' => $sessionId,
            'student_class_id' => $studentClassId,
            'course_ledger_ids' => $courseNet > 0 ? $courseRows->pluck('id')->map(static fn ($v): int => (int) $v)->all() : [],
            'package_ledger_ids' => $pkgNet < 0 ? $pkgRows->pluck('id')->map(static fn ($v): int => (int) $v)->all() : [],
            'will_reverse' => $willReverse,
            'unsupported_reason' => $unsupportedReason,
        ];
    }
}
