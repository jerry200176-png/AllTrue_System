<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\Scopes\OperationalTenantScope;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Billing\ContractRenewal;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Support\DeadlockRetry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** #6627: atomic close + dedicated audit-bound undo for exhausted count-mode shared packages. */
final class CoursePackageCloseService
{
    public function __construct(
        private readonly LessonBalance $balances,
        private readonly ContractRenewal $renewals,
    ) {
    }

    /**
     * @param list<int>|null $campusIds null = super_admin; empty = no campus access
     * @return array{status: int, body: array<string, mixed>}
     */
    public function run(int $packageId, ?array $campusIds, int $actorId, string $reason, bool $dryRun, ?string $previewToken = null): array
    {
        return DB::transaction(function () use ($packageId, $campusIds, $actorId, $reason, $dryRun, $previewToken): array {
            $pkg = CoursePackage::query()->whereKey($packageId)->lockForUpdate()->first();
            if (!$pkg instanceof CoursePackage) {
                return ['status' => 404, 'body' => ['message' => '找不到方案']];
            }
            if ($campusIds !== null && !in_array((int) $pkg->campus_id, $campusIds, true)) {
                return ['status' => 403, 'body' => ['message' => 'Forbidden']];
            }

            $members = StudentClass::query()->where('PackageID', $pkg->id)->orderBy('ID')->lockForUpdate()->get();
            $pkgStudentId = (int) $pkg->student_id;
            $pkgCampusId = (int) $pkg->campus_id;
            $studentCampus = Student::withoutGlobalScope(OperationalTenantScope::class)->whereKey($pkgStudentId)->sharedLock()->value('CampusID');
            if ($campusIds !== null && ($studentCampus === null || !in_array((int) $studentCampus, $campusIds, true))) {
                return ['status' => 403, 'body' => ['message' => 'Forbidden']];
            }

            $refusals = [];
            $addRefusal = static function (string $code, string $message, array $extra = []) use (&$refusals): void {
                $refusals[] = ['code' => $code, 'message' => $message] + $extra;
            };

            if ((string) ($pkg->billing_mode ?? '') !== CoursePackage::BILLING_MODE_SESSION) {
                $addRefusal('not_count_package', '只有堂數制共用方案支援整包結束');
            }
            if (!$pkg->enabled) {
                $addRefusal('package_disabled', '方案已停用，無法執行整包結束');
            }
            if ($members->isEmpty()) {
                $addRefusal('no_members', '方案底下沒有任何成員合約');
            }
            $hasForeignMember = $members->contains(static fn (StudentClass $m): bool => (int) $m->StudentID !== $pkgStudentId);
            if ($hasForeignMember) {
                $addRefusal('mixed_student_package', '方案連到其他學生的合約，需先釐清歸屬');
            }
            if ($studentCampus === null || (int) $studentCampus !== $pkgCampusId) {
                $addRefusal('campus_mismatch', '學生目前所屬分校與方案分校不一致');
            }

            $ownershipClean = !$hasForeignMember && $studentCampus !== null && (int) $studentCampus === $pkgCampusId;
            if ($ownershipClean && $this->hasForeignLedgerEvidence($pkg->id, $pkgStudentId)) {
                $addRefusal('foreign_ledger_evidence', '方案帳本含有非本人課程或堂次的扣堂紀錄，需先釐清');
            }

            $ownMembers = $members->filter(static fn (StudentClass $m): bool => (int) $m->StudentID === $pkgStudentId)->values();
            $ownMemberIds = $ownMembers->pluck('ID')->map(static fn ($v): int => (int) $v)->all();

            $lockedMutableCount = $ownMembers->filter(
                static fn (StudentClass $m): bool => ((int) $m->Stop === 0 || $m->closed_reason === null || trim((string) $m->closed_reason) === '') && $m->isUsageSettlementLocked()
            )->count();
            if ($lockedMutableCount > 0) {
                $addRefusal('member_settlement_locked', '有成員合約已鎖定結算狀態，無法直接整包結束', ['count' => $lockedMutableCount]);
            }

            $balance = null;
            if ((string) ($pkg->billing_mode ?? '') === CoursePackage::BILLING_MODE_SESSION && $ownershipClean) {
                $balance = $this->balances->forPlans([$pkg->id])[$pkg->id] ?? null;
                if ($balance === null || $balance['purchased'] <= 0) {
                    $addRefusal('invalid_entitlement', '方案購買堂數無效，無法整包結束');
                } elseif ($balance['overused'] > 0) {
                    $addRefusal('overused_package', '方案已超用堂數，需先核對帳本與堂次', ['overused_sessions' => $balance['overused']]);
                } elseif ($balance['remaining'] > 0) {
                    $addRefusal('remaining_sessions_nonzero', "方案尚餘 {$balance['remaining']} 堂，須為 0 才能整包結束", ['remaining_sessions' => $balance['remaining']]);
                }
            }

            if ($ownMemberIds !== []) {
                $today = Carbon::today()->toDateString();
                $futureCount = ClassSession::query()->whereIn('StudentClassID', $ownMemberIds)
                    ->where(static function ($q) use ($today): void {
                        $q->where(static fn ($w) => $w->whereDate('SessionDate', '>', $today)
                            ->whereRaw("LOWER(TRIM(COALESCE(Status, ''))) NOT IN ('cancelled', 'voided')"))
                            ->orWhere(static fn ($w) => $w->whereDate('SessionDate', '=', $today)
                                ->whereRaw("LOWER(TRIM(COALESCE(Status, ''))) NOT IN ('cancelled', 'voided', 'completed', 'attended', 'late')"));
                    })
                    ->sharedLock()->count();
                if ($futureCount > 0) {
                    $addRefusal('has_future_sessions', "仍有 {$futureCount} 堂未來排課，請先處理後再結束", ['count' => $futureCount]);
                }

                $nowStr = now()->format('Y-m-d H:i:s');
                $pastIds = array_unique(array_merge(
                    ContractSessionSchedule::pastUnrecordedQuery()->whereIn('cs.StudentClassID', $ownMemberIds)->sharedLock()->pluck('cs.id')->map(static fn ($id): int => (int) $id)->all(),
                    ClassSession::query()->whereIn('StudentClassID', $ownMemberIds)->endedUnmarked($nowStr)->sharedLock()->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
                    ClassSession::query()->whereIn('StudentClassID', $ownMemberIds)->whereDate('SessionDate', '<', $today)
                        ->whereRaw("LOWER(TRIM(COALESCE(Status, ''))) IN ('rescheduled', 'leave_requested')")->sharedLock()->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
                ));
                if ($pastIds !== []) {
                    $cnt = count($pastIds);
                    $addRefusal('has_past_unmarked_sessions', "仍有 {$cnt} 堂過期未點名或待處理的課，請先處理後再結束", ['count' => $cnt]);
                }
            }

            $packageBefore = [
                'id' => (int) $pkg->id, 'stop' => (bool) $pkg->stop, 'closed_reason' => $pkg->closed_reason,
                'purchased_sessions' => $balance['purchased'] ?? null, 'used_sessions' => $balance['used'] ?? null, 'remaining_sessions' => $balance['remaining'] ?? null,
            ];
            $packageWillChange = !$pkg->stop || $pkg->closed_reason === null;

            $memberPayloads = [];
            $toCloseMembers = [];
            $anyPending = false;
            foreach ($ownMembers as $m) {
                $alreadyClosed = (int) $m->Stop === 1 && $m->closed_reason !== null && trim((string) $m->closed_reason) !== '';
                $willChange = !$alreadyClosed;
                $targetReason = null;
                if ($willChange) {
                    $needsRec = $this->renewals->courseNeedsPaymentReconciliation($m);
                    $targetReason = $needsRec ? 'settled_pending' : 'completed';
                    $anyPending = $anyPending || $needsRec;
                    $toCloseMembers[] = ['member' => $m, 'before_stop' => (int) $m->Stop, 'before_closed_reason' => $m->closed_reason, 'closed_reason' => $targetReason];
                } elseif ($m->closed_reason === 'settled_pending') {
                    $anyPending = true;
                }
                $memberPayloads[] = [
                    'student_class_id' => (int) $m->ID, 'subject_id' => (int) $m->SubjectID, 'will_change' => $willChange,
                    'before' => ['stop' => (bool) $m->Stop, 'closed_reason' => $m->closed_reason],
                    'after' => ['stop' => $willChange ? true : (bool) $m->Stop, 'closed_reason' => $willChange ? $targetReason : $m->closed_reason],
                ];
            }

            $targetPkgClosedReason = $pkg->closed_reason ?? ($anyPending ? 'settled_pending' : 'completed');
            if (!$packageWillChange && $toCloseMembers === []) {
                $addRefusal('already_closed', '方案與所有成員合約皆已結束，無須重複操作');
            }

            if ($refusals !== []) {
                return [
                    'status' => $dryRun ? 200 : 422,
                    'body' => ['dry_run' => $dryRun, 'eligible' => false, 'refusals' => $refusals, 'package' => ['before' => $packageBefore, 'after' => $packageBefore], 'members' => $ownershipClean ? $memberPayloads : []],
                ];
            }

            $packageAfter = [
                'id' => (int) $pkg->id, 'stop' => true, 'closed_reason' => $targetPkgClosedReason,
                'purchased_sessions' => $balance['purchased'] ?? null, 'used_sessions' => $balance['used'] ?? null, 'remaining_sessions' => $balance['remaining'] ?? null,
            ];
            [$expectedToken, $ledgerStats, $sessionStats] = $this->computePreviewToken($pkg, (int) $studentCampus, $balance, $ownMembers, $memberPayloads, $ownMemberIds);
            if (!$dryRun && ($previewToken === null || !hash_equals($expectedToken, $previewToken))) {
                return ['status' => 409, 'body' => ['dry_run' => false, 'eligible' => false, 'code' => 'stale_preview', 'message' => '方案狀態已於預覽後變動或缺少預覽憑證，請重新預覽後再確認']];
            }

            $correlationId = null;
            if (!$dryRun) {
                $pkgBeforeStop = (bool) $pkg->stop;
                $pkgBeforeClosedReason = $pkg->closed_reason;
                if ($packageWillChange) {
                    $pkg->stop = true;
                    $pkg->closed_reason ??= $targetPkgClosedReason;
                    $pkg->save();
                }

                $correlationId = (string) Str::uuid();
                $reasonMeta = $reason !== '' ? ['reason_hash' => sha1($reason)] : [];
                $memberRestoreRows = [];
                foreach ($toCloseMembers as $item) {
                    $m = $item['member'];
                    $m->setAttribute('Stop', 1);
                    $m->closed_reason = $item['closed_reason'];
                    $m->save();
                    $memberRestoreRows[] = [
                        'id' => (int) $m->ID, 'before_stop' => $item['before_stop'], 'before_closed_reason' => $item['before_closed_reason'],
                        'after_stop' => 1, 'after_closed_reason' => $item['closed_reason'],
                    ];
                    SecurityAuditEvent::append('student_class.closed', 'success', [
                        'correlation_id' => $correlationId, 'actor_type' => 'user', 'actor_id' => $actorId > 0 ? $actorId : null,
                        'subject_type' => 'student_class', 'subject_id' => $m->getKey(), 'campus_id' => $pkgCampusId,
                    ], ['reason_code' => $item['closed_reason'], 'source' => StudentClass::END_SOURCE_PACKAGE_CLOSE, 'was_paused' => $item['before_stop'] === 1] + $reasonMeta, true);
                }

                $restorePayload = json_encode([
                    'v' => 1,
                    'pkg' => ['id' => (int) $pkg->id, 'changed' => $packageWillChange, 'before_stop' => $pkgBeforeStop, 'before_closed_reason' => $pkgBeforeClosedReason, 'after_stop' => (bool) $pkg->stop, 'after_closed_reason' => $pkg->closed_reason],
                    'members' => $memberRestoreRows, 'all_member_ids' => $ownMemberIds, 'ledger' => $ledgerStats, 'sessions' => $sessionStats,
                ], JSON_THROW_ON_ERROR);

                SecurityAuditEvent::append('course_package.closed', 'success', [
                    'correlation_id' => $correlationId, 'actor_type' => 'user', 'actor_id' => $actorId > 0 ? $actorId : null,
                    'subject_type' => 'course_package', 'subject_id' => $pkg->getKey(), 'campus_id' => $pkgCampusId,
                ], ['reason_code' => (string) $pkg->closed_reason, 'source' => 'package_close', 'row_count' => count($memberRestoreRows), 'restore_payload' => $restorePayload] + $reasonMeta, true);
            }

            return [
                'status' => 200,
                'body' => ['dry_run' => $dryRun, 'eligible' => true, 'refusals' => [], 'package' => ['before' => $packageBefore, 'after' => $packageAfter], 'members' => $memberPayloads]
                    + ($dryRun ? ['preview_token' => $expectedToken] : ['correlation_id' => $correlationId]),
            ];
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * Dedicated audited inverse restoring ONLY exact package/member `stop` & `closed_reason` changed by `$targetCorrelationId`.
     *
     * @param list<int>|null $campusIds
     * @return array{status: int, body: array<string, mixed>}
     */
    public function undo(int $packageId, ?array $campusIds, int $actorId, string $targetCorrelationId, string $reason, bool $dryRun, ?string $previewToken = null): array
    {
        return DB::transaction(function () use ($packageId, $campusIds, $actorId, $targetCorrelationId, $reason, $dryRun, $previewToken): array {
            $pkg = CoursePackage::query()->whereKey($packageId)->lockForUpdate()->first();
            if (!$pkg instanceof CoursePackage) {
                return ['status' => 404, 'body' => ['message' => '找不到方案']];
            }
            if ($campusIds !== null && !in_array((int) $pkg->campus_id, $campusIds, true)) {
                return ['status' => 403, 'body' => ['message' => 'Forbidden']];
            }

            $members = StudentClass::query()->where('PackageID', $pkg->id)->orderBy('ID')->lockForUpdate()->get();
            $pkgStudentId = (int) $pkg->student_id;
            $pkgCampusId = (int) $pkg->campus_id;
            $studentCampus = Student::withoutGlobalScope(OperationalTenantScope::class)->whereKey($pkgStudentId)->sharedLock()->value('CampusID');
            if ($campusIds !== null && ($studentCampus === null || !in_array((int) $studentCampus, $campusIds, true))) {
                return ['status' => 403, 'body' => ['message' => 'Forbidden']];
            }

            $closeAudit = DB::table('security_audit_events')
                ->where('event_type', 'course_package.closed')
                ->where('correlation_id', $targetCorrelationId)
                ->where('subject_ref', SecurityAuditEvent::ref('course_package', $pkg->id))
                ->sharedLock()->first();
            if ($closeAudit === null) {
                return ['status' => 404, 'body' => ['message' => '找不到對應的整包結案稽核紀錄']];
            }

            if (DB::table('security_audit_events')->where('event_type', 'course_package.close_undone')
                ->where('binding_ref', SecurityAuditEvent::ref('binding', $targetCorrelationId))->sharedLock()->exists()) {
                return ['status' => 409, 'body' => ['code' => 'already_undone', 'message' => '此筆整包結案已經復原過，不可重複執行']];
            }

            $meta = json_decode((string) ($closeAudit->metadata ?? '{}'), true);
            $snapshot = is_array($meta) && is_string($meta['restore_payload'] ?? null) ? json_decode($meta['restore_payload'], true) : null;
            if (!is_array($snapshot) || !is_array($snapshot['pkg'] ?? null) || !is_array($snapshot['members'] ?? null)) {
                return ['status' => 422, 'body' => ['eligible' => false, 'refusals' => [['code' => 'missing_restore_snapshot', 'message' => '此筆結案紀錄缺少完整復原快照，無法自動復原']]]];
            }

            $refusals = [];
            $addRefusal = static function (string $code, string $message, array $extra = []) use (&$refusals): void {
                $refusals[] = ['code' => $code, 'message' => $message] + $extra;
            };

            if ((string) ($pkg->billing_mode ?? '') !== CoursePackage::BILLING_MODE_SESSION) {
                $addRefusal('not_count_package', '只有堂數制共用方案支援整包復原');
            }
            if (!$pkg->enabled) {
                $addRefusal('package_disabled', '方案已停用，無法自動復原');
            }
            if ($members->contains(static fn (StudentClass $m): bool => (int) $m->StudentID !== $pkgStudentId)) {
                $addRefusal('mixed_student_package', '方案連到其他學生的合約，無法自動復原');
            }
            if ($studentCampus === null || (int) $studentCampus !== $pkgCampusId) {
                $addRefusal('campus_mismatch', '學生目前所屬分校與方案分校不一致');
            }

            $pkgSnap = $snapshot['pkg'];
            if ((bool) $pkg->stop !== (bool) $pkgSnap['after_stop'] || $pkg->closed_reason !== $pkgSnap['after_closed_reason']) {
                $addRefusal('package_state_changed', '方案狀態於結案後已有其他異動，無法自動復原');
            }
            $currentMemberIds = $members->pluck('ID')->map(static fn ($v): int => (int) $v)->values()->all();
            if ($currentMemberIds !== array_map('intval', (array) ($snapshot['all_member_ids'] ?? []))) {
                $addRefusal('package_members_changed', '方案成員清單於結案後已有增減，無法自動復原');
            }

            $membersById = $members->keyBy('ID');
            $memberUndoPayloads = [];
            $toRestoreMembers = [];
            foreach ($snapshot['members'] as $mSnap) {
                $mid = (int) ($mSnap['id'] ?? 0);
                $member = $membersById->get($mid);
                if (!$member instanceof StudentClass) {
                    $addRefusal('member_missing', "成員合約 #{$mid} 已不存在", ['student_class_id' => $mid]);
                    continue;
                }
                if ((int) $member->Stop !== (int) $mSnap['after_stop'] || $member->closed_reason !== $mSnap['after_closed_reason']) {
                    $addRefusal('member_state_changed', "成員合約 #{$mid} 於結案後已有其他異動，無法自動復原", ['student_class_id' => $mid]);
                    continue;
                }
                if ($member->isUsageSettlementLocked()) {
                    $addRefusal('member_settlement_locked', "成員合約 #{$mid} 已鎖定結算狀態，無法自動復原", ['student_class_id' => $mid]);
                    continue;
                }
                $toRestoreMembers[] = ['member' => $member, 'before_stop' => (int) $mSnap['before_stop'], 'before_closed_reason' => $mSnap['before_closed_reason']];
                $memberUndoPayloads[] = [
                    'student_class_id' => $mid,
                    'before' => ['stop' => (bool) $member->Stop, 'closed_reason' => $member->closed_reason],
                    'after' => ['stop' => (int) $mSnap['before_stop'] === 1, 'closed_reason' => $mSnap['before_closed_reason']],
                ];
            }

            [$ledgerStats, $sessionStats] = $this->readAggregateStats($pkg->id, $currentMemberIds);
            if ($ledgerStats !== ($snapshot['ledger'] ?? null)) {
                $addRefusal('ledger_changed_since_close', '方案帳本於結案後有新異動，無法自動復原');
            }
            if ($sessionStats !== ($snapshot['sessions'] ?? null)) {
                $addRefusal('sessions_changed_since_close', '成員堂次於結案後有新異動，無法自動復原');
            }

            $packageBefore = ['id' => (int) $pkg->id, 'stop' => (bool) $pkg->stop, 'closed_reason' => $pkg->closed_reason];
            $packageAfter = ['id' => (int) $pkg->id, 'stop' => (bool) $pkgSnap['before_stop'], 'closed_reason' => $pkgSnap['before_closed_reason']];
            if ($refusals !== []) {
                return [
                    'status' => $dryRun ? 200 : 422,
                    'body' => ['dry_run' => $dryRun, 'eligible' => false, 'refusals' => $refusals, 'undone_correlation_id' => $targetCorrelationId, 'package' => ['before' => $packageBefore, 'after' => $packageBefore], 'members' => $memberUndoPayloads],
                ];
            }

            $expectedToken = hash_hmac(
                'sha256',
                json_encode([
                    'op' => 'undo', 'target_correlation_id' => $targetCorrelationId,
                    'pkg' => $packageBefore + ['enabled' => (bool) $pkg->enabled, 'billing_mode' => (string) ($pkg->billing_mode ?? '')],
                    'members' => array_map(static fn (array $row): array => $row + ['locked' => (bool) ($membersById->get($row['student_class_id'])?->isUsageSettlementLocked() ?? false)], $memberUndoPayloads),
                    'ledger' => $ledgerStats, 'sessions' => $sessionStats,
                ], JSON_THROW_ON_ERROR),
                (string) (config('app.key') ?: 'alltrue-course-package-close-preview-v1')
            );
            if (!$dryRun && ($previewToken === null || !hash_equals($expectedToken, $previewToken))) {
                return ['status' => 409, 'body' => ['dry_run' => false, 'eligible' => false, 'code' => 'stale_preview', 'message' => '復原預覽已過期或缺少預覽憑證，請重新預覽後再確認']];
            }

            $undoCorrelationId = null;
            if (!$dryRun) {
                $undoCorrelationId = (string) Str::uuid();
                $reasonMeta = ['reason_hash' => sha1($reason)];
                if ((bool) ($pkgSnap['changed'] ?? false)) {
                    $pkg->stop = (bool) $pkgSnap['before_stop'];
                    $pkg->closed_reason = $pkgSnap['before_closed_reason'];
                    $pkg->save();
                }
                foreach ($toRestoreMembers as $item) {
                    $m = $item['member'];
                    $m->setAttribute('Stop', $item['before_stop']);
                    $m->closed_reason = $item['before_closed_reason'];
                    $m->save();
                    SecurityAuditEvent::append('student_class.close_undone', 'success', [
                        'correlation_id' => $undoCorrelationId, 'binding_id' => $targetCorrelationId, 'actor_type' => 'user',
                        'actor_id' => $actorId > 0 ? $actorId : null, 'subject_type' => 'student_class', 'subject_id' => $m->getKey(), 'campus_id' => $pkgCampusId,
                    ], ['reason_code' => 'close_undone', 'source' => 'package_close_undo'] + $reasonMeta, true);
                }
                SecurityAuditEvent::append('course_package.close_undone', 'success', [
                    'correlation_id' => $undoCorrelationId, 'binding_id' => $targetCorrelationId, 'actor_type' => 'user',
                    'actor_id' => $actorId > 0 ? $actorId : null, 'subject_type' => 'course_package', 'subject_id' => $pkg->getKey(), 'campus_id' => $pkgCampusId,
                ], ['reason_code' => 'close_undone', 'source' => 'package_close_undo', 'row_count' => count($toRestoreMembers)] + $reasonMeta, true);
            }

            return [
                'status' => 200,
                'body' => ['dry_run' => $dryRun, 'eligible' => true, 'refusals' => [], 'undone_correlation_id' => $targetCorrelationId, 'package' => ['before' => $packageBefore, 'after' => $packageAfter], 'members' => $memberUndoPayloads]
                    + ($dryRun ? ['preview_token' => $expectedToken] : ['correlation_id' => $undoCorrelationId]),
            ];
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * @param  list<int>  $ownMemberIds
     * @return array{0: array{cnt: int, max_id: int, net: int, hash: string}, 1: array{cnt: int, max_id: int, hash: string}}
     */
    private function readAggregateStats(int $packageId, array $ownMemberIds): array
    {
        $ledgerRows = DB::table('package_session_ledger')->where('package_id', $packageId)->orderBy('id')->sharedLock()
            ->get(['id', 'student_class_id', 'class_session_id', 'delta', 'reason']);
        $sessionRows = $ownMemberIds !== []
            ? DB::table('ClassSession')->whereIn('StudentClassID', $ownMemberIds)->orderBy('id')->sharedLock()
                ->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status'])
            : collect();

        $ledgerHash = hash('sha256', json_encode($ledgerRows->map(static fn (\stdClass $r): array => [
            (int) $r->id, (int) ($r->student_class_id ?? 0), (int) ($r->class_session_id ?? 0), (int) $r->delta, (string) ($r->reason ?? ''),
        ])->all(), JSON_THROW_ON_ERROR));
        $sessionHash = hash('sha256', json_encode($sessionRows->map(static fn (\stdClass $r): array => [
            (int) $r->id, (int) $r->StudentClassID, (string) ($r->SessionDate ?? ''), (string) ($r->StartTime ?? ''), (string) ($r->EndTime ?? ''), strtolower((string) ($r->Status ?? '')),
        ])->all(), JSON_THROW_ON_ERROR));

        return [
            ['cnt' => $ledgerRows->count(), 'max_id' => (int) ($ledgerRows->max('id') ?? 0), 'net' => (int) $ledgerRows->sum('delta'), 'hash' => $ledgerHash],
            ['cnt' => $sessionRows->count(), 'max_id' => (int) ($sessionRows->max('id') ?? 0), 'hash' => $sessionHash],
        ];
    }

    /**
     * @param  array{purchased: int, used: int, remaining: int, overused: int}|null  $balance
     * @param  \Illuminate\Support\Collection<int, StudentClass>  $ownMembers
     * @param  list<array<string, mixed>>  $memberPayloads
     * @param  list<int>  $ownMemberIds
     * @return array{0: string, 1: array{cnt: int, max_id: int, net: int, hash: string}, 2: array{cnt: int, max_id: int, hash: string}}
     */
    private function computePreviewToken(CoursePackage $pkg, int $studentCampusId, ?array $balance, $ownMembers, array $memberPayloads, array $ownMemberIds): array
    {
        [$ledgerStats, $sessionStats] = $this->readAggregateStats($pkg->id, $ownMemberIds);
        $payload = [
            'pkg' => ['id' => (int) $pkg->id, 'student_id' => (int) $pkg->student_id, 'campus_id' => (int) $pkg->campus_id, 'student_campus_id' => $studentCampusId, 'stop' => (bool) $pkg->stop, 'closed_reason' => $pkg->closed_reason, 'paid' => (bool) $pkg->paid, 'total_sessions' => (int) $pkg->total_sessions],
            'balance' => $balance, 'ledger' => $ledgerStats, 'sessions' => $sessionStats,
            'members' => $ownMembers->map(static fn (StudentClass $m): array => ['id' => (int) $m->ID, 'stop' => (int) $m->Stop, 'closed_reason' => $m->closed_reason, 'paid' => (bool) ($m->Paid ?? false), 'charge' => (float) ($m->Charge ?? 0)])->values()->all(),
            'plan' => $memberPayloads,
        ];
        $key = (string) (config('app.key') ?: 'alltrue-course-package-close-preview-v1');

        return [hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), $key), $ledgerStats, $sessionStats];
    }

    private function hasForeignLedgerEvidence(int $packageId, int $studentId): bool
    {
        return PackageSessionLedger::query()->from('package_session_ledger as l')
            ->leftJoin('StudentClass as sc', 'sc.ID', '=', 'l.student_class_id')
            ->leftJoin('ClassSession as cs', 'cs.id', '=', 'l.class_session_id')
            ->leftJoin('StudentClass as lsc', 'lsc.ID', '=', 'cs.StudentClassID')
            ->where('l.package_id', $packageId)
            ->where(static function ($q) use ($studentId): void {
                $q->where(static fn ($w) => $w->whereNotNull('sc.StudentID')->where('sc.StudentID', '<>', $studentId))
                    ->orWhere(static fn ($w) => $w->whereNotNull('lsc.StudentID')->where('lsc.StudentID', '<>', $studentId));
            })
            ->sharedLock()->exists();
    }
}
