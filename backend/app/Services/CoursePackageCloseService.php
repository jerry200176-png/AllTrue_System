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

/**
 * #6627: close an exhausted count-mode shared package together with its open/paused member contracts.
 * Dry-run by default; writes nothing to money, rates, counters, EndDate, lessons or ledgers.
 * Every newly closed member records `student_class.closed` so existing reopen (`POST student-classes/{id}/pause`
 * with action=resume) and `PUT course-packages/{id}` (stop=false) can reverse it.
 */
final class CoursePackageCloseService
{
    public function __construct(
        private readonly LessonBalance $balances,
        private readonly ContractRenewal $renewals,
    ) {
    }

    /**
     * @param list<int>|null $campusIds null = super_admin (every campus); empty array = no campus access
     * @return array{status: int, body: array<string, mixed>}
     */
    public function run(
        int $packageId,
        ?array $campusIds,
        int $actorId,
        string $reason,
        bool $dryRun,
        ?string $previewToken = null,
    ): array {
        return DB::transaction(function () use ($packageId, $campusIds, $actorId, $reason, $dryRun, $previewToken): array {
            $pkg = CoursePackage::query()->whereKey($packageId)->lockForUpdate()->first();
            if (!$pkg instanceof CoursePackage) {
                return ['status' => 404, 'body' => ['message' => '找不到方案']];
            }
            if ($campusIds !== null && !in_array((int) $pkg->campus_id, $campusIds, true)) {
                return ['status' => 403, 'body' => ['message' => 'Forbidden']];
            }

            $members = StudentClass::query()
                ->where('PackageID', $pkg->id)
                ->orderBy('ID')
                ->lockForUpdate()
                ->get();

            $pkgStudentId = (int) $pkg->student_id;
            $pkgCampusId = (int) $pkg->campus_id;
            $studentCampus = Student::withoutGlobalScope(OperationalTenantScope::class)
                ->whereKey($pkgStudentId)
                ->sharedLock()
                ->value('CampusID');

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
                static fn (StudentClass $m): bool => ((int) $m->Stop === 0 || $m->closed_reason === null || trim((string) $m->closed_reason) === '')
                    && $m->isUsageSettlementLocked()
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
                $futureCount = ClassSession::query()
                    ->whereIn('StudentClassID', $ownMemberIds)
                    ->whereDate('SessionDate', '>=', $today)
                    ->whereRaw("LOWER(TRIM(COALESCE(Status, ''))) NOT IN ('cancelled', 'voided')")
                    ->sharedLock()
                    ->count();
                if ($futureCount > 0) {
                    $addRefusal('has_future_sessions', "仍有 {$futureCount} 堂未來排課，請先處理後再結束", ['count' => $futureCount]);
                }

                $nowStr = now()->format('Y-m-d H:i:s');
                $pastUnrecordedIds = ContractSessionSchedule::pastUnrecordedQuery()
                    ->whereIn('cs.StudentClassID', $ownMemberIds)
                    ->sharedLock()
                    ->pluck('cs.id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();
                // Also guard ended lessons with no live sign-in (completed/attended/absent/scheduled), matching
                // AttendanceController::endedSessions() / FinanceController::parttimeUnmarkedLessons().
                $endedUnmarkedIds = ClassSession::query()
                    ->whereIn('StudentClassID', $ownMemberIds)
                    ->endedUnmarked($nowStr)
                    ->sharedLock()
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();
                $pastPendingIds = ClassSession::query()
                    ->whereIn('StudentClassID', $ownMemberIds)
                    ->whereDate('SessionDate', '<', $today)
                    ->whereRaw("LOWER(TRIM(COALESCE(Status, ''))) IN ('rescheduled', 'leave_requested')")
                    ->sharedLock()
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();
                $totalPastUnmarked = count(array_unique(array_merge($pastUnrecordedIds, $endedUnmarkedIds, $pastPendingIds)));
                if ($totalPastUnmarked > 0) {
                    $addRefusal('has_past_unmarked_sessions', "仍有 {$totalPastUnmarked} 堂過期未點名或待處理的課，請先處理後再結束", ['count' => $totalPastUnmarked]);
                }
            }

            $packageBefore = [
                'id' => (int) $pkg->id,
                'stop' => (bool) $pkg->stop,
                'closed_reason' => $pkg->closed_reason,
                'purchased_sessions' => $balance['purchased'] ?? null,
                'used_sessions' => $balance['used'] ?? null,
                'remaining_sessions' => $balance['remaining'] ?? null,
            ];
            $packageWillChange = !$pkg->stop || $pkg->closed_reason === null;
            $memberPayloads = [];
            $toCloseMembers = [];
            $anyPendingReconciliation = false;
            foreach ($ownMembers as $m) {
                $isAlreadyClosed = (int) $m->Stop === 1 && $m->closed_reason !== null && trim((string) $m->closed_reason) !== '';
                $willChange = !$isAlreadyClosed;
                $memberTargetReason = null;
                if ($willChange) {
                    $needsReconciliation = $this->renewals->courseNeedsPaymentReconciliation($m);
                    $memberTargetReason = $needsReconciliation ? 'settled_pending' : 'completed';
                    $anyPendingReconciliation = $anyPendingReconciliation || $needsReconciliation;
                    $toCloseMembers[] = ['member' => $m, 'closed_reason' => $memberTargetReason];
                } elseif ($m->closed_reason === 'settled_pending') {
                    $anyPendingReconciliation = true;
                }
                $memberPayloads[] = [
                    'student_class_id' => (int) $m->ID,
                    'subject_id' => (int) $m->SubjectID,
                    'will_change' => $willChange,
                    'before' => [
                        'stop' => (bool) $m->Stop,
                        'closed_reason' => $m->closed_reason,
                    ],
                    'after' => [
                        'stop' => $willChange ? true : (bool) $m->Stop,
                        'closed_reason' => $willChange ? $memberTargetReason : $m->closed_reason,
                    ],
                ];
            }

            $targetPkgClosedReason = $pkg->closed_reason ?? ($anyPendingReconciliation ? 'settled_pending' : 'completed');

            if (!$packageWillChange && $toCloseMembers === []) {
                $addRefusal('already_closed', '方案與所有成員合約皆已結束，無須重複操作');
            }

            $eligible = $refusals === [];
            $packageAfter = [
                'id' => (int) $pkg->id,
                'stop' => $eligible ? true : (bool) $pkg->stop,
                'closed_reason' => $eligible ? $targetPkgClosedReason : $pkg->closed_reason,
                'purchased_sessions' => $balance['purchased'] ?? null,
                'used_sessions' => $balance['used'] ?? null,
                'remaining_sessions' => $balance['remaining'] ?? null,
            ];

            if (!$eligible) {
                return [
                    'status' => $dryRun ? 200 : 422,
                    'body' => [
                        'dry_run' => $dryRun,
                        'eligible' => false,
                        'refusals' => $refusals,
                        'package' => ['before' => $packageBefore, 'after' => $packageBefore],
                        'members' => $ownershipClean ? $memberPayloads : [],
                    ],
                ];
            }

            $expectedToken = $this->computePreviewToken($pkg, (int) $studentCampus, $balance, $ownMembers, $memberPayloads, $ownMemberIds);
            if (!$dryRun && ($previewToken === null || !hash_equals($expectedToken, $previewToken))) {
                return [
                    'status' => 409,
                    'body' => [
                        'dry_run' => false,
                        'eligible' => false,
                        'code' => 'stale_preview',
                        'message' => '方案狀態已於預覽後變動或缺少預覽憑證，請重新預覽後再確認',
                        'preview_token' => $expectedToken,
                    ],
                ];
            }

            if (!$dryRun) {
                if ($packageWillChange) {
                    $pkg->stop = true;
                    if ($pkg->closed_reason === null) {
                        $pkg->closed_reason = $targetPkgClosedReason;
                    }
                    $pkg->save();
                }

                $closedCount = 0;
                $correlationId = (string) Str::uuid();
                $reasonMeta = $reason !== '' ? ['reason_hash' => sha1($reason)] : [];
                foreach ($toCloseMembers as $item) {
                    $m = $item['member'];
                    $memberCloseReason = $item['closed_reason'];
                    $wasPaused = (int) $m->Stop === 1;
                    $m->setAttribute('Stop', 1);
                    $m->closed_reason = $memberCloseReason;
                    $m->save();
                    $closedCount++;

                    SecurityAuditEvent::append('student_class.closed', 'success', [
                        'correlation_id' => $correlationId,
                        'actor_type' => 'user',
                        'actor_id' => $actorId > 0 ? $actorId : null,
                        'subject_type' => 'student_class',
                        'subject_id' => $m->getKey(),
                        'campus_id' => $pkgCampusId,
                    ], [
                        'reason_code' => $memberCloseReason,
                        'source' => StudentClass::END_SOURCE_STAFF,
                        'was_paused' => $wasPaused,
                    ] + $reasonMeta, true);
                }

                SecurityAuditEvent::append('course_package.closed', 'success', [
                    'correlation_id' => $correlationId,
                    'actor_type' => 'user',
                    'actor_id' => $actorId > 0 ? $actorId : null,
                    'subject_type' => 'course_package',
                    'subject_id' => $pkg->getKey(),
                    'campus_id' => $pkgCampusId,
                ], [
                    'reason_code' => (string) $pkg->closed_reason,
                    'source' => StudentClass::END_SOURCE_STAFF,
                    'row_count' => $closedCount,
                ] + $reasonMeta, true);
            }

            return [
                'status' => 200,
                'body' => [
                    'dry_run' => $dryRun,
                    'eligible' => true,
                    'refusals' => [],
                    'preview_token' => $expectedToken,
                    'package' => ['before' => $packageBefore, 'after' => $packageAfter],
                    'members' => $memberPayloads,
                ],
            ];
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * Bind confirm execution to exact locked package, member, session, and ledger state observed during preview.
     *
     * @param  array{purchased: int, used: int, remaining: int, overused: int}|null  $balance
     * @param  \Illuminate\Support\Collection<int, StudentClass>  $ownMembers
     * @param  list<array<string, mixed>>  $memberPayloads
     * @param  list<int>  $ownMemberIds
     */
    private function computePreviewToken(
        CoursePackage $pkg,
        int $studentCampusId,
        ?array $balance,
        $ownMembers,
        array $memberPayloads,
        array $ownMemberIds,
    ): string {
        $ledgerStats = DB::table('package_session_ledger')
            ->where('package_id', $pkg->id)
            ->sharedLock()
            ->selectRaw('COUNT(*) as cnt, COALESCE(MAX(id), 0) as max_id, COALESCE(SUM(delta), 0) as net')
            ->first();
        $sessionStats = $ownMemberIds !== []
            ? DB::table('ClassSession')
                ->whereIn('StudentClassID', $ownMemberIds)
                ->sharedLock()
                ->selectRaw('COUNT(*) as cnt, COALESCE(MAX(id), 0) as max_id')
                ->first()
            : null;

        $payload = [
            'pkg' => [
                'id' => (int) $pkg->id,
                'student_id' => (int) $pkg->student_id,
                'campus_id' => (int) $pkg->campus_id,
                'student_campus_id' => $studentCampusId,
                'stop' => (bool) $pkg->stop,
                'closed_reason' => $pkg->closed_reason,
                'paid' => (bool) $pkg->paid,
                'total_sessions' => (int) $pkg->total_sessions,
            ],
            'balance' => $balance,
            'ledger' => [
                'cnt' => (int) ($ledgerStats->cnt ?? 0),
                'max_id' => (int) ($ledgerStats->max_id ?? 0),
                'net' => (int) ($ledgerStats->net ?? 0),
            ],
            'sessions' => [
                'cnt' => (int) ($sessionStats->cnt ?? 0),
                'max_id' => (int) ($sessionStats->max_id ?? 0),
            ],
            'members' => $ownMembers->map(static fn (StudentClass $m): array => [
                'id' => (int) $m->ID,
                'stop' => (int) $m->Stop,
                'closed_reason' => $m->closed_reason,
                'paid' => (bool) ($m->Paid ?? false),
                'charge' => (float) ($m->Charge ?? 0),
            ])->values()->all(),
            'plan' => $memberPayloads,
        ];

        $key = (string) (config('app.key') ?: 'alltrue-course-package-close-preview-v1');

        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), $key);
    }

    /** True when any ledger entry on this package references another student's contract or lesson. */
    private function hasForeignLedgerEvidence(int $packageId, int $studentId): bool
    {
        return PackageSessionLedger::query()
            ->from('package_session_ledger as l')
            ->leftJoin('StudentClass as sc', 'sc.ID', '=', 'l.student_class_id')
            ->leftJoin('ClassSession as cs', 'cs.id', '=', 'l.class_session_id')
            ->leftJoin('StudentClass as lsc', 'lsc.ID', '=', 'cs.StudentClassID')
            ->where('l.package_id', $packageId)
            ->where(static function ($q) use ($studentId): void {
                $q->where(static fn ($w) => $w->whereNotNull('sc.StudentID')->where('sc.StudentID', '<>', $studentId))
                    ->orWhere(static fn ($w) => $w->whereNotNull('lsc.StudentID')->where('lsc.StudentID', '<>', $studentId));
            })
            ->sharedLock()
            ->exists();
    }
}
