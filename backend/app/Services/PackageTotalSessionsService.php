<?php

// ABOUTME: Changes a lesson-count package's total: syncs its members, cancels planned lessons past the new total and trims a shared pool.
// ABOUTME: preview() reports what apply() would do without writing. It never adds lessons itself: a caller that wants them passes a refill step.

namespace App\Services;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractSessionSchedule;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PackageTotalSessionsService
{
    public function __construct(
        private SharedPackagePlanningService $planning,
        private ContractSessionSchedule $schedule,
    ) {
    }

    /** Why this package cannot take $newTotal, in the words the screen shows; null when it can. */
    public function refusal(CoursePackage $pkg, int $newTotal): ?string
    {
        // ── total_sessions guard：月結方案不支援修改總堂數 (RISK-005) ──
        if ((string) ($pkg->billing_mode ?? 'count') !== 'count') {
            return '月結方案不支援修改總堂數';
        }

        // #6612: the ledger's count, which the screen shows; the plan's own used counter is a cache that can lag behind it.
        $usedSessions = app(LessonBalance::class)->forPlans([(int) $pkg->getKey()])[(int) $pkg->getKey()]['used'] ?? 0;
        if ($newTotal < $usedSessions) {
            return "新總堂數不可小於已使用堂數（{$usedSessions} 堂）";
        }

        return null;
    }

    /**
     * What apply() would do, with nothing written: the same steps run on a fresh copy of the package inside a
     * transaction that is always rolled back, so the two cannot drift apart. Pass the same `$refill` as apply().
     *
     * @return array{cancelled_sessions: list<array{student_class_id: int, session_id: int}>, extended_count: int}
     */
    public function preview(CoursePackage $pkg, int $newTotal, ?Closure $refill = null): array
    {
        $this->assertAllowed($pkg, $newTotal);
        $copy = CoursePackage::findOrFail($pkg->getKey());

        DB::beginTransaction();
        try {
            return $this->change($copy, $newTotal, (int) $copy->total_sessions, $refill);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Change the total in one transaction, then recount the members' remaining lessons from the ledger.
     * `$pkg` is refreshed. `$byUserId` is only written to the log.
     *
     * This service adds no lessons (FIT-24: lessons appear by a person's action or the nightly job). The edit screen
     * passes `$refill`, called as `$refill($pkg, $activeCountMembers, $newTotal)` right after the new total is saved
     * and before the shared pool is trimmed; without it `extended_count` is 0.
     *
     * @return array{cancelled_sessions: list<array{student_class_id: int, session_id: int}>, extended_count: int}
     */
    public function apply(CoursePackage $pkg, int $newTotal, int $byUserId = 0, ?Closure $refill = null): array
    {
        $this->assertAllowed($pkg, $newTotal);
        $oldTotal = (int) $pkg->total_sessions;

        $result = DB::transaction(fn (): array => $this->change($pkg, $newTotal, $oldTotal, $refill));

        // in-app #208: the bulk update above only cascades SessionCount /
        // PackageTotalSessions to members (RISK-002 guard — never blind-write
        // RemainingSessions there). Without this, each member's RemainingSessions
        // silently keeps its pre-edit value until someone separately calls
        // /recompute. Reuse the existing ledger-based reconciliation instead of
        // writing new remaining-session logic.
        PackageDeductionService::fullRecompute($pkg->id);
        $pkg->refresh();

        Log::info('CoursePackage totalSessions changed', [
            'package_id'       => $pkg->id,
            'campus_id'        => $pkg->campus_id,
            'before'           => $oldTotal,
            'after'            => $newTotal,
            'member_count'     => StudentClass::where('PackageID', $pkg->id)->count(),
            'extended_count'   => $result['extended_count'],
            'cancelled_count'  => count($result['cancelled_sessions']),
            'by_user'          => $byUserId,
        ]);

        return $result;
    }

    private function assertAllowed(CoursePackage $pkg, int $newTotal): void
    {
        $refusal = $this->refusal($pkg, $newTotal);
        if ($refusal !== null) {
            throw new DomainException($refusal);
        }
    }

    /**
     * The writes themselves; the caller owns the transaction.
     *
     * @return array{cancelled_sessions: list<array{student_class_id: int, session_id: int}>, extended_count: int}
     */
    private function change(CoursePackage $pkg, int $newTotal, int $oldTotal, ?Closure $refill): array
    {
        $cancelledSessions = [];
        $extendedCount = 0;

        // RISK-002 守護：bulk update 僅更新 SessionCount 與 PackageTotalSessions，
        // 絕不碰 Charge / Rate / RemainingSessions（這些由 preserved_delta 與 ledger 保護）
        StudentClass::where('PackageID', $pkg->id)
            ->update([
                'SessionCount'         => $newTotal,
                'PackageTotalSessions' => $newTotal,
            ]);

        $members = StudentClass::where('PackageID', $pkg->id)->get();
        $countMembers = [];
        $beforeActive = [];
        $shared = $this->planning->isSharedPackage($pkg);

        foreach ($members as $member) {
            if ((string) ($member->ScheduleMode ?? 'count') !== 'count') {
                continue;
            }

            // 先快照「被取消的 scheduled 排課 id list」：在呼叫 cancelExcessScheduledSessions
            // 之前找出所有 non-terminal sessions 超過 newTotal 的 scheduled 列。
            $beforeAll = ClassSession::where('StudentClassID', $member->ID)
                ->whereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted'])
                ->orderBy('SessionDate')
                ->orderBy('StartTime')
                ->orderBy('id')
                ->get();
            $candidateCancelIds = [];
            // #6673: a raise cancels nothing; a cut trims a shared pool as a whole below (sharedPoolExcess), not per subject.
            if ($newTotal < $oldTotal && !($shared && empty($member->Stop)) && $beforeAll->count() > $newTotal) {
                foreach ($beforeAll->slice($newTotal) as $excess) {
                    if ($excess->Status === 'scheduled') {
                        $candidateCancelIds[] = (int) $excess->id;
                    }
                }
                $this->schedule->cancelExcessScheduledSessions((int) $member->ID, $newTotal);
            }

            $beforeActive[(int) $member->ID] = $beforeAll->count();
            if (empty($member->Stop)) {
                $countMembers[] = $member;
            }

            foreach ($candidateCancelIds as $sid) {
                $cancelledSessions[] = [
                    'student_class_id' => (int) $member->ID,
                    'session_id'       => $sid,
                ];
            }
        }

        // NFR-003：剩餘與已用堂數從帳本重算，任何時候重算結果都一致
        $pkg->total_sessions = $newTotal;
        $pkg->recomputeCounters();

        // The caller's refill step, if any, runs here: after the new total is saved and before the pool is trimmed.
        if ($refill !== null) {
            $refill($pkg, $countMembers, $newTotal);
        }
        // A cut trims the pool, not each subject: cancel the latest planned lessons past what is left (#4734).
        // Only a cut: a raise never cancels (old over-planned pools are cleaned by a POP operation, #4734).
        foreach ($newTotal < $oldTotal ? $this->planning->sharedPoolExcess($pkg, true)['rows'] : [] as $excess) {
            $excess->Status = 'cancelled';
            $excess->save();
            $cancelledSessions[] = ['student_class_id' => (int) $excess->StudentClassID, 'session_id' => (int) $excess->id];
        }
        foreach ($countMembers as $member) {
            $afterActive = ClassSession::where('StudentClassID', $member->ID)
                ->whereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted'])
                ->count();
            $extendedCount += max(0, $afterActive - $beforeActive[(int) $member->ID]);
        }

        return ['cancelled_sessions' => $cancelledSessions, 'extended_count' => $extendedCount];
    }
}
