<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LearningRecord;
use App\Models\PackageSessionLedger;
use App\Models\ScheduleAuditLog;
use App\Models\Scopes\OperationalTenantScope;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\SubjectCreditTransfer;
use App\Services\Scheduling\ClassSessionHqCorrection;
use App\Services\Scheduling\ClassSessionKeptEvidence;
use App\Services\Scheduling\ClassSessionHqGroupPair;
use App\Support\DeadlockRetry;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** #6627: super_admin-only resolution + dedicated audit-bound undo for manual_review duplicate groups. */
final class DuplicateSessionManualResolveService
{
    private const GROUP_PACKAGE_TYPES = ['one_on_two', 'one_on_three', 'one_on_many', 'tutoring'];

    /**
     * #6665 route B: head office names which of two overlapping held lessons was taught. The other is cancelled and its debit
     * returned as in run(), its records are kept (ClassSessionKeptEvidence), and undo() puts everything back.
     * @param array<string, mixed> $basis basis, basis_note, bug_report_id
     * @return array{status: int, body: array<string, mixed>}
     */
    public function keepOne(int $keepId, int $dropId, array $basis, bool $dryRun, ?string $previewToken, int $actorId): array
    {
        $lessons = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')->whereIn('cs.id', [$keepId, $dropId])
            ->get(['cs.id', 'cs.StudentClassID', 'cs.SessionDate', 'cs.StartTimeHM', 'sc.StudentID'])->keyBy('id');
        [$keep, $drop] = [$lessons->get($keepId), $lessons->get($dropId)];
        if ($keep === null || $drop === null || (int) $keep->StudentID !== (int) $drop->StudentID) {
            return ['status' => 404, 'body' => ['message' => '找不到同一位學生的這兩堂課']];
        }
        [$studentId, $date, $time] = [(int) $drop->StudentID, substr((string) $drop->SessionDate, 0, 10), (string) $drop->StartTimeHM];

        return $this->run(rtrim(strtr(base64_encode("{$studentId}:{$date}:{$time}"), '+/', '-_'), '='), $studentId, $date, $time, (int) $keep->StudentClassID,
            (string) $basis['basis_note'], $dryRun, null, $actorId, $previewToken, ['keep' => $keepId, 'drop' => $dropId, 'basis' => $basis]);
    }

    /**
     * @param list<int>|null $shownIds
     * @param array{keep: int, drop: int, basis: array<string, mixed>}|null $pair keepOne(): these two lessons instead of a manual_review group
     * @return array{status: int, body: array<string, mixed>}
     */
    public function run(
        string $groupId, int $studentId, string $date, string $time, int $keepScId,
        string $reason, bool $dryRun, ?array $shownIds, int $actorId, ?string $previewToken = null, ?array $pair = null,
    ): array {
        $loadGroupRows = static function (bool $locking = false) use ($studentId, $date, $time, $pair) {
            $q = DB::table('ClassSession as cs')
                ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
                ->join('Student as s', 's.id', '=', 'sc.StudentID')
                ->where('sc.StudentID', $studentId)
                ->when($pair !== null, static fn ($q) => $q->whereIn('cs.id', [$pair['keep'] ?? 0, $pair['drop'] ?? 0]),
                    static fn ($q) => $q->where('cs.SessionDate', $date)->whereRaw('SUBSTRING(cs.StartTime,1,5) = ?', [$time])->where(DuplicateSessionGroups::eligibility()))
                ->select('cs.id', 'cs.StudentClassID', 'cs.SessionDate', 'cs.StartTimeHM', 'cs.Status', 'cs.Status as session_status', 'cs.Note', 'sc.SessionCount', 'sc.StartDate', 'sc.Stop', 'sc.PackageID', 's.CampusID as campus_id')
                ->orderBy('cs.id');

            return $locking ? $q->sharedLock()->get() : $q->get();
        };

        $initial = $loadGroupRows(false);
        if ($initial->isEmpty()) {
            return ['status' => 404, 'body' => ['message' => '找不到對應的重複群組']];
        }

        $scIds = $initial->pluck('StudentClassID')->map(static fn ($v): int => (int) $v)->unique()->sort()->values()->all();
        $lockSessionIds = ($shownIds !== null ? collect($shownIds)->merge($initial->pluck('id')) : $initial->pluck('id'))
            ->map(static fn ($v): int => (int) $v)->unique()->sort()->values()->all();

        return DB::transaction(function () use ($groupId, $studentId, $date, $time, $keepScId, $reason, $dryRun, $shownIds, $actorId, $previewToken, $scIds, $lockSessionIds, $loadGroupRows, $pair): array {
            ClassSessionHqCorrection::assertHeadOffice($actorId);
            $lockedCourses = StudentClass::query()->whereIn('ID', $scIds)->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
            ClassSession::query()->whereIn('id', $lockSessionIds)->orderBy('id')->lockForUpdate()->pluck('id');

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
            if (($pair === null ? count($rowsBySc) < 2 : $rows->count() !== 2) || array_diff($currentScIds, $scIds) !== [] || array_diff($currentIds, $lockSessionIds) !== [] || ($shownIds !== null && $currentIds !== $shownIds)) {
                return ['status' => 409, 'body' => ['message' => '這組已經有人處理或資料已變動，請重新整理']];
            }

            $studentCampusId = (int) (Student::withoutGlobalScope(OperationalTenantScope::class)->whereKey($studentId)->sharedLock()->value('CampusID') ?? 0);
            $refusals = [];
            $addRefusal = static function (string $code, string $message, array $extra = []) use (&$refusals): void {
                $refusals[] = ['code' => $code, 'message' => $message] + $extra;
            };

            if ($studentCampusId <= 0) {
                $addRefusal('student_campus_missing', '學生缺少有效分校歸屬，無法處理');
            }
            $evidence = [];
            $versions = [];
            if ($pair !== null) {
                [$refusal, $evidence, $versions] = $this->judgePair($pair, $rows->keyBy('id'), $lockedCourses, $studentCampusId, $actorId);
                if ($refusal !== null) {
                    $addRefusal(...$refusal);
                }
            } elseif (!DuplicateSessionGroups::needsManualReview($rowsBySc)) {
                $addRefusal('not_manual_review', '此群組非 manual_review，請改用一般重疊課審核路徑');
            }
            if ($pair === null && !isset($rowsBySc[$keepScId])) {
                $addRefusal('keep_not_in_group', 'keep_student_class_id 不在此重複群組內', ['student_class_id' => $keepScId]);
            } elseif ($pair === null && !in_array($keepScId, DuplicateSessionGroups::sidesWithTaughtLesson($rowsBySc), true)) {
                $addRefusal('keep_has_no_taught_session', "保留合約 #{$keepScId} 沒有實際上課堂次，不可作為保留方", ['student_class_id' => $keepScId]);
            }

            $keptSessionIds = [];
            $sessionsToCancel = [];
            $deductionsToReverse = [];
            $deductionFingerprints = [];
            $droppedPlans = [];

            foreach ($rows as $row) {
                $sid = (int) $row->id;
                $scId = (int) $row->StudentClassID;
                $course = $lockedCourses->get($scId);
                $rowPkgId = (int) ($row->PackageID ?? 0);

                if ($rowPkgId > 0) {
                    $pkgRow = DB::table('course_packages')->where('id', $rowPkgId)->sharedLock()->first(['student_id', 'campus_id']);
                    if ($pkgRow === null || (int) $pkgRow->student_id !== $studentId) {
                        $addRefusal('foreign_package_owner', "合約 #{$scId} 連到非本人的共用方案，請先釐清歸屬", ['class_session_id' => $sid, 'student_class_id' => $scId]);
                    } elseif ($studentCampusId > 0 && (int) $pkgRow->campus_id !== $studentCampusId) {
                        $addRefusal('package_campus_mismatch', "合約 #{$scId} 所屬共用方案分校與學生目前分校不一致", ['class_session_id' => $sid, 'student_class_id' => $scId]);
                    }
                }
                if ($pair === null ? $scId === $keepScId : $sid === $pair['keep']) {
                    $keptSessionIds[] = $sid;
                    continue;
                }

                $wasCancelled = strtolower((string) $row->Status) === 'cancelled';
                if ($wasCancelled) {
                    $addRefusal('dropped_session_already_cancelled', "堂次 #{$sid} 已是取消狀態，無法透過標準復原路徑還原，請先釐清殘留扣堂", ['class_session_id' => $sid, 'student_class_id' => $scId]);
                }
                if ($pair === null && StudentSignIn::query()->where('ClassSessionID', $sid)->whereNull('VoidedAt')->sharedLock()->exists()) {
                    $addRefusal('dropped_session_has_sign_in', "堂次 #{$sid} 仍有有效簽到紀錄，不可取消（已拒絕整組）", ['class_session_id' => $sid, 'student_class_id' => $scId]);
                }
                if ($pair === null && LearningRecord::query()->where('ClassSessionID', $sid)->whereNull('VoidedAt')->sharedLock()->exists()) {
                    $addRefusal('dropped_session_has_learning_record', "堂次 #{$sid} 仍有有效學習紀錄，不可取消（已拒絕整組）", ['class_session_id' => $sid, 'student_class_id' => $scId]);
                }
                if ($course instanceof StudentClass && $course->isUsageSettlementLocked() && !($pair !== null && $course->isWaived())) {
                    $addRefusal('dropped_contract_settlement_locked', "合約 #{$scId} 已鎖定結算狀態，不可調整", ['class_session_id' => $sid, 'student_class_id' => $scId]);
                }
                if (!$wasCancelled && !$this->isRestorable($scId)) {
                    $addRefusal('restore_not_possible', "合約 #{$scId} 無法復原取消堂次，已拒絕整組", ['class_session_id' => $sid, 'student_class_id' => $scId]);
                }

                $sessionsToCancel[] = ['class_session_id' => $sid, 'student_class_id' => $scId, 'before_status' => strtolower((string) $row->Status), 'after_status' => 'cancelled', 'will_cancel' => !$wasCancelled];

                $deduction = $this->inspectSessionDeductions($scId, $sid, $studentId, $studentCampusId, $course instanceof StudentClass ? $course : null, (string) ($row->SessionDate ?? ''), (string) ($row->StartTimeHM ?? ''));
                $groupPlan = null;
                $why = [];
                if ($pair !== null && $refusals === [] && $sid === $pair['drop'] && $course instanceof StudentClass
                    && $deduction['refusal_code'] === 'unsupported_group_package_debit'
                    && ($keeper = $lockedCourses->get($keepScId)) instanceof StudentClass) {
                    $groupPlan = ClassSessionHqGroupPair::inspect($pair, $course, $keeper, $studentCampusId);
                    if (isset($groupPlan['reason'])) {
                        $deduction['refusal_message'] = $groupPlan['message'];
                        $why = array_diff_key($groupPlan, ['message' => 0]);
                        $groupPlan = null;
                    } else {
                        $versions[] = $groupPlan['version'];
                        unset($groupPlan['version']);
                        $deduction['refusal_code'] = null;
                        $deduction['will_reverse'] = true;
                    }
                }
                $deductionFingerprints[] = $deduction['fingerprint'];
                if ($deduction['refusal_code'] !== null) {
                    $addRefusal($deduction['refusal_code'], $deduction['refusal_message'] ?? "堂次 #{$sid} 扣堂帳本不符合自動回補安全條件", ['class_session_id' => $sid, 'student_class_id' => $scId] + $why);
                } elseif ($deduction['will_reverse']) {
                    $deductionsToReverse[] = ['class_session_id' => $sid, 'student_class_id' => $scId, 'course_ledger_ids' => $deduction['course_ledger_ids'], 'package_ledger_ids' => $deduction['package_ledger_ids'], 'will_reverse' => true]
                        + ($groupPlan === null ? [] : ['group_plan' => $groupPlan]);
                }
                $droppedPlans[] = ['row' => $row, 'course' => $course instanceof StudentClass ? $course : null, 'deduction' => $deduction, 'group' => $groupPlan];
            }

            $groupSummary = ['group_id' => $groupId, 'student_id' => $studentId, 'date' => $date, 'time' => $time, 'keep_student_class_id' => $keepScId, 'kept_session_ids' => $keptSessionIds];
            if ($refusals !== []) {
                return [
                    'status' => $dryRun ? 200 : 422,
                    'body' => ['dry_run' => $dryRun, 'eligible' => false, 'refusals' => $refusals, 'group' => $groupSummary, 'sessions_to_cancel' => $sessionsToCancel, 'deductions_to_reverse' => $deductionsToReverse],
                ];
            }

            $expectedToken = $this->computePreviewToken($groupSummary, $studentCampusId, $rows, $deductionFingerprints, $versions);
            if (!$dryRun && ($previewToken === null || !hash_equals($expectedToken, $previewToken))) {
                return ['status' => 409, 'body' => ['dry_run' => false, 'eligible' => false, 'code' => 'stale_preview', 'message' => '群組狀態已於預覽後變動或缺少預覽憑證，請重新預覽後再確認']];
            }

            $cancelledCount = 0;
            $reversedCount = 0;
            $correlationId = null;

            if (!$dryRun) {
                $affectedScStops = [];
                $voidReason = mb_substr('管理員重疊課 manual_review 處理：' . $reason, 0, 255);
                $restoreSessions = [];
                $dropped = $rows->where('id', $pair['drop'] ?? 0);
                $stored = static fn (): array => LessonBalance::stored($dropped->pluck('StudentClassID')->all(), $dropped->pluck('PackageID')->all());
                $countersBefore = $stored();
                // Before the cancellation: saving it voids whatever is still live, with a reason that is restored automatically.
                ClassSessionKeptEvidence::write($evidence, 'after');

                foreach ($droppedPlans as $plan) {
                    $row = $plan['row'];
                    $deduction = $plan['deduction'];
                    $sid = (int) $row->id;
                    $scId = (int) $row->StudentClassID;
                    $session = ClassSession::query()->whereKey($sid)->lockForUpdate()->first();
                    if (!$session instanceof ClassSession) {
                        throw new \RuntimeException("Locked session {$sid} disappeared during resolution.");
                    }

                    $affectedScStops[$scId] = (int) ($plan['course'] instanceof StudentClass ? $plan['course']->Stop : $row->Stop);
                    $beforeStatus = strtolower((string) $session->Status);
                    $beforeCourseMaxId = (int) (DB::table('session_deduction_ledger')->where('student_class_id', $scId)->where('class_session_id', $sid)->max('id') ?? 0);
                    $beforePkgMaxId = (int) (DB::table('package_session_ledger')->where('class_session_id', $sid)->max('id') ?? 0);

                    $waived = $pair !== null && $plan['course'] instanceof StudentClass && $plan['course']->isWaived();
                    $session->setPreloadedCourseSettlementLock($waived ? false : null);
                    $session->Status = 'cancelled';
                    $session->Note = trim(((string) $session->Note) . " 管理員重疊課處理（保留合約 {$keepScId}）");
                    $session->save();
                    $cancelAuditId = $this->verifyAndAnnotateCancellationAudit($session, $keepScId, $reason, $pair);
                    $cancelledCount++;

                    $didReverse = SessionDeductionService::reverseForSession($scId, $sid, 'duplicate_session', $actorId > 0 ? $actorId : null, $voidReason, waivedCorrection: $waived);
                    $postCheck = $this->inspectSessionDeductions($scId, $sid, $studentId, $studentCampusId, $plan['course'], (string) ($row->SessionDate ?? ''), (string) ($row->StartTimeHM ?? ''));
                    if ($deduction['will_reverse']) {
                        if (!$didReverse || $postCheck['course_net'] !== 0 || $postCheck['pkg_net'] !== 0) {
                            throw new \RuntimeException("Session {$sid} ledger reversal diverged from preview; rolling back.");
                        }
                        $reversedCount++;
                    } elseif ($didReverse) {
                        throw new \RuntimeException("Session {$sid} unexpectedly reversed a debit not shown in preview; rolling back.");
                    }

                    $courseRevs = DB::table('session_deduction_ledger')->where('student_class_id', $scId)->where('class_session_id', $sid)->where('id', '>', $beforeCourseMaxId)->orderBy('id')->get(['id', 'event_type', 'minutes', 'source'])
                        ->map(static fn (\stdClass $r): array => ['id' => (int) $r->id, 'event_type' => (string) $r->event_type, 'minutes' => $r->minutes !== null ? (int) $r->minutes : null, 'source' => (string) $r->source])->all();
                    $pkgRevs = DB::table('package_session_ledger')->where('class_session_id', $sid)->where('id', '>', $beforePkgMaxId)->orderBy('id')->get(['id', 'package_id', 'student_class_id', 'delta', 'reason'])
                        ->map(static fn (\stdClass $r): array => ['id' => (int) $r->id, 'package_id' => (int) $r->package_id, 'student_class_id' => (int) $r->student_class_id, 'delta' => (int) $r->delta, 'reason' => (string) $r->reason])->all();

                    $groupAudit = [];
                    if ($plan['group'] !== null && $pair !== null) {
                        $estimate = $plan['group'];
                        $after = ClassSessionHqGroupPair::current($estimate['package_id'], $studentId, $studentCampusId, $pair['keep'], $sid, true);
                        if (!$after || $after['used'] !== $estimate['used_after'] || $after['remaining'] !== $estimate['remaining_after']
                            || $courseRevs !== [] || count($pkgRevs) !== 1 || $pkgRevs[0]['delta'] !== 1) {
                            throw new \RuntimeException('Group debit reversal diverged from preview.');
                        }
                        $groupAudit = ['group_plan' => $estimate, 'group_state' => $after['version']];
                    }

                    $restoreSessions[] = $groupAudit + [
                        'session_id' => $sid, 'student_class_id' => $scId, 'package_id' => (int) ($row->PackageID ?? 0),
                        'session_date' => substr((string) $session->SessionDate, 0, 10),
                        'start_time' => substr((string) $session->StartTime, 0, 5),
                        'end_time' => substr((string) $session->EndTime, 0, 5),
                        'before_status' => $beforeStatus, 'before_stop' => $affectedScStops[$scId], 'schedule_audit_id' => $cancelAuditId,
                        'course_reversals' => $courseRevs, 'package_reversals' => $pkgRevs,
                        'after_course_ledger_max_id' => (int) (DB::table('session_deduction_ledger')->where('student_class_id', $scId)->where('class_session_id', $sid)->max('id') ?? 0),
                        'after_pkg_ledger_max_id' => (int) (DB::table('package_session_ledger')->where('class_session_id', $sid)->max('id') ?? 0),
                    ];
                }

                foreach ($affectedScStops as $scId => $beforeStop) {
                    SessionDeductionService::recomputeCounters((int) $scId);
                    DB::table('StudentClass')->where('ID', $scId)->update(['Stop' => $beforeStop]);
                }

                foreach ($restoreSessions as $spec) {
                    if (isset($spec['group_plan']) && !ClassSessionHqGroupPair::memberMatches($spec['student_class_id'], $spec['group_plan'], true)) {
                        throw new \RuntimeException('Group member recount diverged from preview.');
                    }
                }

                $correlationId = (string) Str::uuid();
                $restorePayload = json_encode(['v' => 1, 'group_id' => $groupId, 'date' => $date, 'time' => $time, 'student_id' => $studentId, 'campus_id' => $studentCampusId, 'keep_sc_id' => $keepScId, 'sessions' => $restoreSessions]
                    + ($pair === null ? [] : ['keep_id' => $pair['keep'], 'keep_package_id' => (int) $lockedCourses->get($keepScId)?->PackageID,
                        'waived' => $lockedCourses->filter(static fn (StudentClass $c): bool => $c->isWaived())->keys()->all(), 'keep_state' => ClassSessionHqCorrection::chargeState($pair['keep']), 'evidence' => $evidence, 'counters' => ['before' => $countersBefore, 'after' => $stored()]]), JSON_THROW_ON_ERROR);

                SecurityAuditEvent::append('duplicate_session.manual_review_resolved', 'success', [
                    'correlation_id' => $correlationId, 'actor_type' => 'user', 'actor_id' => $actorId > 0 ? $actorId : null,
                    'subject_type' => 'student_class', 'subject_id' => $keepScId, 'campus_id' => $studentCampusId > 0 ? $studentCampusId : null,
                ], ['reason_code' => 'manual_review_resolved', 'source' => 'duplicate_session', 'row_count' => $cancelledCount, 'recovered_session_count' => $reversedCount, 'reason_hash' => sha1($reason), 'restore_payload' => $restorePayload], true);

                Log::info('duplicate_session_manual_review_resolved', ['correlation_id' => $correlationId, 'group_id' => $groupId, 'student_id' => $studentId, 'keep_sc_id' => $keepScId, 'cancelled_count' => $cancelledCount, 'reversed_count' => $reversedCount, 'executed_by' => $actorId]);
            }

            return [
                'status' => 200,
                'body' => ['dry_run' => $dryRun, 'eligible' => true, 'refusals' => [], 'group' => $groupSummary, 'sessions_to_cancel' => $sessionsToCancel, 'deductions_to_reverse' => $deductionsToReverse]
                    + ($pair === null ? [] : ['evidence' => array_map(static fn (array $row): array => array_diff_key($row, ['before' => 0]), $evidence)])
                    + ($dryRun ? ['preview_token' => $expectedToken] : ['correlation_id' => $correlationId, 'cancelled_count' => $cancelledCount, 'already_cancelled_count' => 0, 'reversed_count' => $reversedCount]),
            ];
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * Dedicated audit-bound inverse restoring exact session status/note, Stop, and exact reversed ledger entries.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function undo(
        string $groupId, int $studentId, string $date, string $time, string $targetCorrelationId,
        string $reason, bool $dryRun, int $actorId, ?string $previewToken = null,
    ): array {
        return DB::transaction(function () use ($groupId, $studentId, $date, $time, $targetCorrelationId, $reason, $dryRun, $actorId, $previewToken): array {
            ClassSessionHqCorrection::assertHeadOffice($actorId);
            $resolveAudit = DB::table('security_audit_events')->where('event_type', 'duplicate_session.manual_review_resolved')->where('correlation_id', $targetCorrelationId)->sharedLock()->first();
            if ($resolveAudit === null) {
                return ['status' => 404, 'body' => ['message' => '找不到對應的重疊課處理稽核紀錄']];
            }
            if (DB::table('security_audit_events')->where('event_type', 'duplicate_session.manual_review_undone')->where('binding_ref', SecurityAuditEvent::ref('binding', $targetCorrelationId))->sharedLock()->exists()) {
                return ['status' => 409, 'body' => ['code' => 'already_undone', 'message' => '此筆重疊課處理已復原過，不可重複執行']];
            }

            $meta = json_decode((string) ($resolveAudit->metadata ?? '{}'), true);
            $snapshot = is_array($meta) && is_string($meta['restore_payload'] ?? null) ? json_decode($meta['restore_payload'], true) : null;
            if (!is_array($snapshot) || (int) ($snapshot['student_id'] ?? 0) !== $studentId
                || ($snapshot['group_id'] ?? null) !== $groupId || ($snapshot['date'] ?? null) !== $date || ($snapshot['time'] ?? null) !== $time
                || !is_array($snapshot['sessions'] ?? null)) {
                return ['status' => 422, 'body' => ['eligible' => false, 'refusals' => [['code' => 'invalid_restore_snapshot', 'message' => '此筆稽核快照與群組或日期時段不符，無法自動復原']]]];
            }

            $isPair = is_array($snapshot['evidence'] ?? null);
            $sessionSpecs = $snapshot['sessions'];
            $scIds = collect($sessionSpecs)->pluck('student_class_id')->push((int) ($snapshot['keep_sc_id'] ?? 0))->map(static fn ($v): int => (int) $v)->filter(static fn (int $v): bool => $v > 0)->unique()->sort()->values()->all();
            $sessionIds = collect($sessionSpecs)->pluck('session_id')->map(static fn ($v): int => (int) $v)->unique()->sort()->values()->all();
            $pkgIds = collect($sessionSpecs)->flatMap(static fn (array $s): array => array_merge([(int) ($s['package_id'] ?? 0)], array_map(static fn (array $r): int => (int) ($r['package_id'] ?? 0), (array) ($s['package_reversals'] ?? []))))
                ->push((int) ($snapshot['keep_package_id'] ?? 0))->filter(static fn (int $v): bool => $v > 0)->unique()->sort()->values()->all();

            $lockedCourses = StudentClass::query()->whereIn('ID', $scIds)->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
            $lockedSessions = ClassSession::query()->whereIn('id', $sessionIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lockedPackages = $pkgIds !== [] ? CoursePackage::query()->whereIn('id', $pkgIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id') : collect();

            $studentCampusId = (int) (Student::withoutGlobalScope(OperationalTenantScope::class)->whereKey($studentId)->sharedLock()->value('CampusID') ?? 0);
            $refusals = [];
            $addRefusal = static function (string $code, string $message, array $extra = []) use (&$refusals): void {
                $refusals[] = ['code' => $code, 'message' => $message] + $extra;
            };
            if ($studentCampusId !== (int) ($snapshot['campus_id'] ?? 0)) {
                $addRefusal('campus_mismatch', '學生目前分校與處理當時不一致，無法自動復原');
            }

            // keepOne(): a contract may be 確認不收 now only if it was so when the lesson was merged.
            $locked = static fn (StudentClass $c): bool => $c->isUsageSettlementLocked() && !($c->isWaived() && in_array((int) $c->getKey(), $snapshot['waived'] ?? [], true));
            if ($isPair) {
                $kept = $lockedCourses->get((int) $snapshot['keep_sc_id']);
                $keptPlanId = (int) $kept?->PackageID;
                if ($kept === null || (int) $kept->StudentID !== $studentId || $locked($kept) || $keptPlanId !== (int) $snapshot['keep_package_id']
                    || ($keptPlanId > 0 && $lockedPackages->get($keptPlanId)?->isOwnedBy($studentId, $studentCampusId) !== true)) {
                    $addRefusal('kept_contract_changed', '留下的那堂所屬合約或方案，在處理後換了學生、分校、方案或已結清，無法自動復原');
                }
                $campusIds = [$studentCampusId, ...array_values($lockedCourses->map(static fn (StudentClass $c): int => $c->teachingCampusId())->all())];
                if (ClassSessionHqCorrection::monthLocked([...$sessionIds, (int) $snapshot['keep_id']], $campusIds, $date)) {
                    $addRefusal('month_locked', '這個月的薪資或帳務已結算，不能再改');
                }
                if (!ClassSessionKeptEvidence::unchangedSince($snapshot['evidence']) || ClassSessionHqCorrection::chargeState((int) $snapshot['keep_id']) !== $snapshot['keep_state']) {
                    $addRefusal('evidence_changed_after_resolve', '留下的那堂、點名或學習紀錄在處理後有變動，無法自動復原');
                }
            }

            $restorePlan = [];
            foreach ($sessionSpecs as $spec) {
                $sid = (int) ($spec['session_id'] ?? 0);
                $scId = (int) ($spec['student_class_id'] ?? 0);
                $session = $lockedSessions->get($sid);
                $course = $lockedCourses->get($scId);
                if (!$session instanceof ClassSession || !$course instanceof StudentClass || (int) $course->StudentID !== $studentId || (int) $session->StudentClassID !== $scId) {
                    $addRefusal('session_or_course_missing', "堂次 #{$sid} 或合約 #{$scId} 已不存在或歸屬變更", ['class_session_id' => $sid]);
                    continue;
                }
                if (strtolower((string) $session->Status) !== 'cancelled') {
                    $addRefusal('session_status_changed', "堂次 #{$sid} 目前已非取消狀態，無法自動復原", ['class_session_id' => $sid]);
                }
                if ($locked($course)) {
                    $addRefusal('contract_settlement_locked', "合約 #{$scId} 已鎖定結算狀態，無法自動復原", ['student_class_id' => $scId]);
                }
                if (!$this->isRestorable($scId)) {
                    $addRefusal('restore_not_possible', "合約 #{$scId} 目前不可復原堂次", ['student_class_id' => $scId]);
                }
                if ((int) ($course->PackageID ?? 0) !== (int) ($spec['package_id'] ?? 0)) {
                    $addRefusal('contract_package_changed', "合約 #{$scId} 於處理後方案歸屬已變更，無法自動復原", ['student_class_id' => $scId]);
                }
                if (substr((string) $session->SessionDate, 0, 10) !== (string) ($spec['session_date'] ?? $date)
                    || substr((string) $session->StartTime, 0, 5) !== (string) ($spec['start_time'] ?? $time)
                    || substr((string) $session->EndTime, 0, 5) !== (string) ($spec['end_time'] ?? '')) {
                    $addRefusal('session_schedule_changed_after_resolve', "堂次 #{$sid} 日期或時間於處理後已異動，無法自動復原", ['class_session_id' => $sid]);
                }
                $checkPkgIds = array_values(array_unique(array_filter(array_merge(
                    [(int) ($spec['package_id'] ?? 0)],
                    array_map(static fn (array $r): int => (int) ($r['package_id'] ?? 0), (array) ($spec['package_reversals'] ?? []))
                ), static fn (int $v): bool => $v > 0)));
                foreach ($checkPkgIds as $checkPkgId) {
                    $pkg = $lockedPackages->get($checkPkgId);
                    if (!$pkg instanceof CoursePackage || (int) $pkg->student_id !== $studentId || (int) $pkg->campus_id !== $studentCampusId) {
                        $addRefusal('package_ownership_changed', "共用方案 #{$checkPkgId} 的學生或分校歸屬已變更，無法自動復原", ['package_id' => $checkPkgId]);
                    }
                }
                if (ClassSession::query()->where('StudentClassID', $scId)->whereDate('SessionDate', $session->SessionDate)->where('StartTime', $session->StartTime)->where('id', '!=', $sid)->whereRaw("LOWER(TRIM(COALESCE(Status, ''))) <> 'cancelled'")->sharedLock()->exists()) {
                    $addRefusal('slot_occupied_after_resolve', "堂次 #{$sid} 同時段已有其他有效排課，無法自動復原", ['class_session_id' => $sid]);
                }

                $latestAudit = ScheduleAuditLog::query()->where('session_id', $sid)->where('action_type', 'update')->latest('id')->sharedLock()->first();
                if (!$latestAudit instanceof ScheduleAuditLog || (int) $latestAudit->getKey() !== (int) ($spec['schedule_audit_id'] ?? 0)) {
                    $addRefusal('session_modified_after_resolve', "堂次 #{$sid} 於處理後另有異動紀錄，無法自動復原", ['class_session_id' => $sid]);
                }
                if (StudentSignIn::query()->where('ClassSessionID', $sid)->whereNull('VoidedAt')->sharedLock()->exists()) {
                    $addRefusal('live_sign_in_added_after_resolve', "堂次 #{$sid} 於處理後新增了有效簽到紀錄", ['class_session_id' => $sid]);
                }
                if (LearningRecord::query()->where('ClassSessionID', $sid)->whereNull('VoidedAt')->sharedLock()->exists()) {
                    $addRefusal('live_learning_record_added_after_resolve', "堂次 #{$sid} 於處理後新增了有效學習紀錄", ['class_session_id' => $sid]);
                }

                $curCourseMax = (int) (DB::table('session_deduction_ledger')->where('student_class_id', $scId)->where('class_session_id', $sid)->sharedLock()->max('id') ?? 0);
                $curPkgMax = (int) (DB::table('package_session_ledger')->where('class_session_id', $sid)->sharedLock()->max('id') ?? 0);
                if ($curCourseMax !== (int) ($spec['after_course_ledger_max_id'] ?? 0) || $curPkgMax !== (int) ($spec['after_pkg_ledger_max_id'] ?? 0)) {
                    $addRefusal('ledger_changed_after_resolve', "堂次 #{$sid} 帳本於處理後另有新異動，無法自動復原", ['class_session_id' => $sid]);
                }

                if (isset($spec['group_plan'])) {
                    $group = $isPair ? ClassSessionHqGroupPair::current((int) $spec['package_id'], $studentId, $studentCampusId, (int) $snapshot['keep_id'], $sid, true) : null;
                    if (!$group || $group['version'] !== ($spec['group_state'] ?? '') || $group['remaining'] < 1
                        || !ClassSessionHqGroupPair::memberMatches($scId, $spec['group_plan'], true)) {
                        $addRefusal('group_debit_changed', '共用方案的成員、時段或扣堂已變更，請重新核對後再處理');
                    }
                }

                $beforeNote = $latestAudit instanceof ScheduleAuditLog ? (string) data_get($latestAudit->getAttribute('old_data'), 'Note', '') : '';
                $restorePlan[] = ['session' => $session, 'course' => $course, 'spec' => $spec, 'before_note' => $beforeNote];
            }

            $sessionsPreview = array_map(static fn (array $p): array => [
                'class_session_id' => (int) $p['spec']['session_id'], 'student_class_id' => (int) $p['spec']['student_class_id'],
                'before_status' => strtolower((string) $p['session']->Status), 'after_status' => (string) $p['spec']['before_status'],
                'course_debits_to_restore' => count((array) ($p['spec']['course_reversals'] ?? [])),
                'package_debits_to_restore' => count((array) ($p['spec']['package_reversals'] ?? [])),
            ], $restorePlan);

            if ($refusals !== []) {
                return [
                    'status' => $dryRun ? 200 : 422,
                    'body' => ['dry_run' => $dryRun, 'eligible' => false, 'refusals' => $refusals, 'undone_correlation_id' => $targetCorrelationId, 'sessions_to_restore' => $sessionsPreview],
                ];
            }

            $expectedToken = hash_hmac(
                'sha256',
                json_encode([
                    'op' => 'manual_resolve_undo', 'target_correlation_id' => $targetCorrelationId,
                    'group_id' => $groupId, 'date' => $date, 'time' => $time, 'student_id' => $studentId, 'campus_id' => $studentCampusId,
                    'sessions' => array_map(static fn (array $p): array => [
                        'sid' => (int) $p['spec']['session_id'], 'sc' => (int) $p['spec']['student_class_id'],
                        'd' => substr((string) $p['session']->SessionDate, 0, 10), 'st' => substr((string) $p['session']->StartTime, 0, 5), 'et' => substr((string) $p['session']->EndTime, 0, 5),
                    ], $restorePlan),
                    'packages' => $lockedPackages->map(static fn (CoursePackage $p): array => ['id' => (int) $p->id, 's' => (int) $p->student_id, 'c' => (int) $p->campus_id])->values()->all(),
                ], JSON_THROW_ON_ERROR),
                (string) (config('app.key') ?: 'alltrue-duplicate-manual-resolve-preview-v1')
            );
            if (!$dryRun && ($previewToken === null || !hash_equals($expectedToken, $previewToken))) {
                return ['status' => 409, 'body' => ['dry_run' => false, 'eligible' => false, 'code' => 'stale_preview', 'message' => '復原預覽已過期或缺少預覽憑證，請重新預覽後再確認']];
            }

            $undoCorrelationId = null;
            $restoredSessions = 0;
            $restoredDebits = 0;

            if (!$dryRun) {
                $undoNote = mb_substr('復原管理員重疊課處理：' . $reason, 0, 255);
                $affectedStops = [];
                $counters = $snapshot['counters'] ?? ['before' => [], 'after' => []];
                $countersNow = LessonBalance::stored(array_keys($counters['after']['StudentClass'] ?? []), array_keys($counters['after']['course_packages'] ?? []));
                $affectedPkgs = [];
                foreach ($restorePlan as $item) {
                    /** @var ClassSession $session */
                    $session = $item['session'];
                    $spec = $item['spec'];
                    $scId = (int) $spec['student_class_id'];
                    $sid = (int) $spec['session_id'];
                    // Preserve the contract's CURRENT Stop flag so any staff pause/resume after resolve is never clobbered.
                    $affectedStops[$scId] = (int) $item['course']->Stop;

                    $session->Status = (string) $spec['before_status'];
                    $session->Note = (string) $item['before_note'];
                    // #6665: the kept twin holds the same slot; that overlap is the original state this undo restores.
                    $session->setAllowStudentOverlap();
                    $session->setPreloadedCourseSettlementLock($isPair && $item['course']->isWaived() ? false : null);
                    $session->save();
                    $session->setAllowStudentOverlap(false);
                    $restoredSessions++;

                    foreach ((array) ($spec['course_reversals'] ?? []) as $rev) {
                        if (($rev['event_type'] ?? '') !== 'reverse') {
                            continue;
                        }
                        DB::table('session_deduction_ledger')->insert([
                            'student_class_id' => $scId, 'class_session_id' => $sid, 'event_type' => 'deduct',
                            'minutes' => $rev['minutes'] !== null ? (int) $rev['minutes'] : null,
                            'source' => 'duplicate_session', 'created_by' => $actorId > 0 ? $actorId : null, 'note' => $undoNote,
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                        $restoredDebits++;
                    }
                    foreach ((array) ($spec['package_reversals'] ?? []) as $pkgRev) {
                        $delta = (int) ($pkgRev['delta'] ?? 0);
                        $pkgId = (int) ($pkgRev['package_id'] ?? 0);
                        if ($delta <= 0 || $pkgId <= 0) {
                            continue;
                        }
                        PackageSessionLedger::create([
                            'package_id' => $pkgId, 'student_class_id' => $scId, 'class_session_id' => $sid, 'delta' => -$delta,
                            'reason' => $this->uniquePackageLedgerReason($pkgId, $sid, 'duplicate_session_undo'),
                            'recorded_by' => $actorId > 0 ? $actorId : null, 'note' => $undoNote,
                        ]);
                        $affectedPkgs[$pkgId] = true;
                        $restoredDebits++;
                    }
                }
                ClassSessionKeptEvidence::write($snapshot['evidence'] ?? [], 'before');
                foreach ($affectedStops as $scId => $beforeStop) {
                    SessionDeductionService::recomputeCounters((int) $scId);
                    DB::table('StudentClass')->where('ID', $scId)->update(['Stop' => $beforeStop]);
                }
                foreach (array_keys($affectedPkgs) as $pkgId) {
                    PackageDeductionService::recomputeCounters((int) $pkgId);
                }
                ClassSessionHqCorrection::putBackCounters($counters['before'], $counters['after'], $countersNow);

                foreach ($sessionSpecs as $spec) {
                    if (isset($spec['group_plan'])) {
                        $group = ClassSessionHqGroupPair::current((int) $spec['package_id'], $studentId, $studentCampusId, (int) $snapshot['keep_id'], (int) $spec['session_id'], false);
                        if (!$group || $group['used'] !== $spec['group_plan']['used_before'] || $group['remaining'] !== $spec['group_plan']['remaining_before']
                            || !ClassSessionHqGroupPair::memberMatches((int) $spec['student_class_id'], $spec['group_plan'], false)) {
                            throw new \RuntimeException('Group debit restore diverged from audit.');
                        }
                    }
                }

                $undoCorrelationId = (string) Str::uuid();
                SecurityAuditEvent::append('duplicate_session.manual_review_undone', 'success', [
                    'correlation_id' => $undoCorrelationId, 'binding_id' => $targetCorrelationId, 'actor_type' => 'user',
                    'actor_id' => $actorId > 0 ? $actorId : null, 'subject_type' => 'student_class', 'subject_id' => (int) ($snapshot['keep_sc_id'] ?? 0),
                    'campus_id' => $studentCampusId > 0 ? $studentCampusId : null,
                ], ['reason_code' => 'manual_review_undone', 'source' => 'duplicate_session', 'row_count' => $restoredSessions, 'recovered_session_count' => $restoredDebits, 'reason_hash' => sha1($reason)], true);
                Log::info('duplicate_session_manual_review_undone', ['correlation_id' => $undoCorrelationId, 'undone_correlation_id' => $targetCorrelationId, 'group_id' => $groupId, 'student_id' => $studentId, 'date' => $date, 'time' => $time, 'restored_sessions' => $restoredSessions, 'restored_debits' => $restoredDebits]);
            }

            return [
                'status' => 200,
                'body' => ['dry_run' => $dryRun, 'eligible' => true, 'refusals' => [], 'undone_correlation_id' => $targetCorrelationId, 'sessions_to_restore' => $sessionsPreview]
                    + ($dryRun ? ['preview_token' => $expectedToken] : ['correlation_id' => $undoCorrelationId, 'restored_sessions' => $restoredSessions, 'restored_debits' => $restoredDebits]),
            ];
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * keepOne()'s own rules, read under run()'s locks; run() still judges the dropped lesson's contract, plan and debits.
     * @param array{keep: int, drop: int, basis: array<string, mixed>} $pair
     * @param \Illuminate\Support\Collection<int, \stdClass> $rows both lessons, by id
     * @param \Illuminate\Support\Collection<int, StudentClass> $courses by contract id
     * @return array{0: array{0: string, 1: string}|null, 1: list<array<string, mixed>>, 2: list<string>} refusal, evidence plan, row versions
     */
    private function judgePair(array $pair, $rows, $courses, int $campusId, int $actorId): array
    {
        [$keep, $drop] = [$rows->get($pair['keep']), $rows->get($pair['drop'])];
        $keepCourse = $courses->get((int) $keep?->StudentClassID);
        $dropCourse = $courses->get((int) $drop?->StudentClassID);
        $ids = [min($pair['keep'], $pair['drop']), max($pair['keep'], $pair['drop'])];
        if ($keep === null || $drop === null || !$keepCourse instanceof StudentClass || !$dropCourse instanceof StudentClass
            || !app(HeldClassSessionOverlap::class)->pairs(null, $ids[0])->where('cs.id', $ids[1])->exists()) {
            return [['not_same_slot_pair', '這兩堂不是同一位學生同時段的兩堂已上課'], [], []];
        }
        $foreign = static fn (int $id): bool => isset(SessionDeductionMismatches::foreignEvidence(null, $id)['lessons'][$id]);
        $refusal = match (true) {
            $keepCourse->isUsageSettlementLocked() && !$keepCourse->isWaived() => ['kept_contract_settlement_locked', "合約 #{$keepCourse->getKey()} 已結清或結案，點名不能再變動"],
            $foreign($ids[0]) || $foreign($ids[1]) => ['linked_to_other_student', '其中一堂的紀錄連到別的學生，請先釐清'],
            ClassSessionHqCorrection::monthLocked($ids, [$campusId, $keepCourse->teachingCampusId(), $dropCourse->teachingCampusId()], (string) $keep->SessionDate)
                => ['month_locked', '這個月的薪資或帳務已結算，不能再改'],
            default => ClassSessionKeptEvidence::refusal($keep, $drop),
        };
        if ($refusal !== null) {
            return [$refusal, [], []];
        }
        $courseIds = array_values(array_unique([(int) $keepCourse->getKey(), (int) $dropCourse->getKey()]));

        $evidence = ClassSessionKeptEvidence::plan($keep, $drop, $keepCourse, $actorId);

        // The teacher the sign-in moves under is read from the timetable, so it is not in the hashed rows.
        return [null, $evidence, [ClassSessionHqCorrection::version($ids, $courseIds, array_values(array_filter([(int) $keep->PackageID, (int) $drop->PackageID]))),
            (string) $pair['keep'], json_encode(array_column(array_column($evidence, 'after'), 'TeacherID'), JSON_THROW_ON_ERROR)]];
    }

    /**
     * @param  array<string, mixed>  $groupSummary
     * @param  \Illuminate\Support\Collection<int, \stdClass>  $rows
     * @param  list<array<string, mixed>>  $deductionFingerprints
     * @param  list<string>  $versions  keepOne(): a hash of every row it read, and the lesson to keep
     */
    private function computePreviewToken(array $groupSummary, int $studentCampusId, $rows, array $deductionFingerprints, array $versions = []): string
    {
        $payload = [
            'group' => $groupSummary, 'campus_id' => $studentCampusId,
            'rows' => $rows->map(static fn (\stdClass $r): array => [
                'id' => (int) $r->id, 'sc' => (int) $r->StudentClassID, 'status' => strtolower((string) $r->Status),
                'stop' => (int) $r->Stop, 'pkg' => (int) ($r->PackageID ?? 0), 'start' => (string) ($r->StartDate ?? ''), 'count' => (int) ($r->SessionCount ?? 0),
            ])->values()->all(),
            'ledgers' => $deductionFingerprints,
        ] + ($versions === [] ? [] : ['versions' => $versions]);

        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), (string) (config('app.key') ?: 'alltrue-duplicate-manual-resolve-preview-v1'));
    }

    private function uniquePackageLedgerReason(int $packageId, int $sessionId, string $base): string
    {
        $used = array_flip(DB::table('package_session_ledger')->where('package_id', $packageId)->where('class_session_id', $sessionId)->pluck('reason')->map(static fn ($r): string => (string) $r)->all());
        $candidate = $base;
        for ($n = 2; isset($used[$candidate]); $n++) {
            $suffix = '#' . $n;
            $candidate = substr($base, 0, 64 - strlen($suffix)) . $suffix;
        }

        return $candidate;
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

    /** @param array{keep: int, drop: int, basis: array<string, mixed>}|null $pair */
    private function verifyAndAnnotateCancellationAudit(ClassSession $session, int $keepScId, string $reason, ?array $pair = null): int
    {
        $audit = ScheduleAuditLog::query()->where('session_id', $session->getKey())->where('action_type', 'update')->latest('id')->first();
        if (!$audit instanceof ScheduleAuditLog || !$audit->recordsRestorableCancellation()) {
            throw new \LogicException("Session {$session->getKey()} has no restorable cancellation audit record.");
        }
        $audit->update(['description' => mb_substr("管理員重疊課處理 #{$session->getKey()}（保留合約 {$keepScId}）：{$reason}", 0, 255)]
            + ($pair === null ? [] : ['new_data' => (array) $audit->getAttribute('new_data') + ['source' => 'held_pair_keep_one', 'kept_session_id' => $pair['keep']] + $pair['basis']]));

        return (int) $audit->getKey();
    }

    /**
     * @return array{class_session_id: int, student_class_id: int, course_ledger_ids: list<int>, package_ledger_ids: list<int>, course_net: int, pkg_net: int, will_reverse: bool, refusal_code: ?string, refusal_message: ?string, fingerprint: array<string, mixed>}
     */
    private function inspectSessionDeductions(int $studentClassId, int $sessionId, int $studentId, int $studentCampusId, ?StudentClass $course, string $sessionDate, string $startTimeHm): array
    {
        $courseRows = DB::table('session_deduction_ledger')->where('student_class_id', $studentClassId)->where('class_session_id', $sessionId)->orderBy('id')->sharedLock()->get(['id', 'event_type', 'minutes', 'source']);
        $allHaveMinutes = $courseRows->isNotEmpty() && $courseRows->every(static fn ($r): bool => $r->minutes !== null);
        $courseNet = 0;
        $courseNetEvents = 0;
        foreach ($courseRows as $r) {
            $sign = match ($r->event_type) {
                'deduct' => 1, 'reverse' => -1, default => 0,
            };
            $courseNet += $sign * ($allHaveMinutes ? (int) $r->minutes : 1);
            $courseNetEvents += $sign;
        }

        $pkgRows = DB::table('package_session_ledger')->where('class_session_id', $sessionId)->orderBy('id')->sharedLock()->get(['id', 'package_id', 'student_class_id', 'delta', 'reason']);
        $coursePkgId = $course !== null ? (int) ($course->PackageID ?? 0) : 0;
        $hasForeignPkgLedger = false;
        if ($pkgRows->isNotEmpty()) {
            $pkgOwners = DB::table('course_packages')->whereIn('id', $pkgRows->pluck('package_id')->map(static fn ($v): int => (int) $v)->unique()->all())->sharedLock()->get(['id', 'student_id', 'campus_id'])->keyBy('id');
            foreach ($pkgRows as $pr) {
                $pkgInfo = $pkgOwners->get((int) $pr->package_id);
                if ($coursePkgId <= 0 || (int) $pr->package_id !== $coursePkgId || (int) $pr->student_class_id !== $studentClassId || $pkgInfo === null || (int) $pkgInfo->student_id !== $studentId || ($studentCampusId > 0 && (int) $pkgInfo->campus_id !== $studentCampusId)) {
                    $hasForeignPkgLedger = true;
                    break;
                }
            }
        }
        $pkgNet = (int) $pkgRows->sum('delta');

        $refusalCode = null;
        $refusalMessage = null;
        if ($hasForeignPkgLedger) {
            $refusalCode = 'foreign_ledger_evidence';
            $refusalMessage = "堂次 #{$sessionId} 方案帳本含有非本合約／非本人或跨校紀錄，已拒絕整組";
        } elseif ($courseNetEvents > 1 || $pkgNet < -1) {
            $refusalCode = 'multiple_debits_require_manual_reconcile';
            $refusalMessage = "堂次 #{$sessionId} 具有超過 1 堂淨扣堂，需先人工核對帳本";
        } elseif ($pkgNet < 0 && $coursePkgId > 0) {
            $classType = (string) DB::table('course_packages')->where('id', $coursePkgId)->sharedLock()->value('class_type');
            if (in_array($classType, self::GROUP_PACKAGE_TYPES, true) && $sessionDate !== '' && $startTimeHm !== '') {
                $refusalCode = 'unsupported_group_package_debit';
                $refusalMessage = "堂次 #{$sessionId} 屬於團體共用方案且帶有方案扣堂，不可於本路徑直接回補，請人工核對團體時段帳本";
            }
        }

        return [
            'class_session_id' => $sessionId, 'student_class_id' => $studentClassId,
            'course_ledger_ids' => $courseNet > 0 ? $courseRows->pluck('id')->map(static fn ($v): int => (int) $v)->all() : [],
            'package_ledger_ids' => $pkgNet < 0 ? $pkgRows->pluck('id')->map(static fn ($v): int => (int) $v)->all() : [],
            'course_net' => $courseNet, 'pkg_net' => $pkgNet, 'will_reverse' => $refusalCode === null && ($courseNet > 0 || $pkgNet < 0),
            'refusal_code' => $refusalCode, 'refusal_message' => $refusalMessage,
            'fingerprint' => [
                'sid' => $sessionId, 'sc' => $studentClassId,
                'course_rows' => $courseRows->map(static fn (\stdClass $r): array => ['id' => (int) $r->id, 't' => (string) $r->event_type, 'm' => $r->minutes !== null ? (int) $r->minutes : null, 's' => (string) $r->source])->all(),
                'pkg_rows' => $pkgRows->map(static fn (\stdClass $r): array => ['id' => (int) $r->id, 'p' => (int) $r->package_id, 'sc' => (int) $r->student_class_id, 'd' => (int) $r->delta, 'r' => (string) $r->reason])->all(),
            ],
        ];
    }
}
