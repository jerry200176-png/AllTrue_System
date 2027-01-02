<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\StudentClass;
use App\Models\Student;
use App\Services\ClassSessionMaterializationService;
use App\Services\ManualSessionBookingService;
use App\Services\SessionDeductionService;
use App\Services\SharedPackagePlanningService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** #6673: helpers of ContractSessionSchedule::fillSharedPool(), and the reason a shared pool plans fewer lessons than it has left. */
final class SharedPoolFill
{
    /**
     * Where a member's weekly candidates start. A member with lessons never gets an ended date filled in (#5803), so one that
     * began before today starts from today: its contract sequence may lie wholly in the past. buildSessionsForCount() books
     * the date it is given whatever weekday it is, which is right only for the contract's own first day, so today moves on
     * to the next weekly day.
     *
     * @param list<array{weekday: int, time: string, duration_minutes?: int}> $slots
     */
    public static function candidateStart(array $slots, string $startFrom, bool $hasLessons): string
    {
        $date = Carbon::today();
        if (!$hasLessons || $startFrom >= $date->toDateString()) {
            return $startFrom;
        }
        $weekdays = array_map(static fn (array $slot): int => (int) $slot['weekday'], $slots);
        for ($i = 0; $i < 7 && !in_array($date->dayOfWeekIso, $weekdays, true); $i++) {
            $date->addDay();
        }

        return $date->toDateString();
    }

    /**
     * Adds the picked slots the member has no row on. A cancelled row counts: it keeps its slot and is never revived.
     *
     * @param array<string, array<string, mixed>> $rows "Y-m-d|H:i" => the lesson to add, earliest first
     * @param int|null $memberCap the most lessons the member may hold; null for a running member of a shared pool, whose
     *        picked slots already fit the pool's budget (its own row count can pass what the pool bought after a renewal)
     */
    public static function place(StudentClass $member, array $rows, ?int $memberCap): void
    {
        if ($rows === []) {
            return;
        }
        $have = [];
        $counted = 0;
        foreach (ClassSession::where('StudentClassID', $member->ID)->get(['SessionDate', 'StartTime', 'Status']) as $row) {
            $have[substr((string) $row->SessionDate, 0, 10) . '|' . substr((string) $row->StartTime, 0, 5)] = true;
            $counted += in_array(strtolower((string) $row->Status), ContractScheduleQuota::excludedStatuses(), true) ? 0 : 1;
        }
        $missing = array_diff_key($rows, $have);
        ksort($missing);
        foreach ($memberCap === null ? $missing : array_slice($missing, 0, max(0, $memberCap - $counted)) as $row) {
            app(ClassSessionMaterializationService::class)->upsertSlot(['Status' => 'scheduled'] + $row);
        }
        SessionDeductionService::syncCounters($member);
    }

    /**
     * @param bool $everySubjectWeekly false when a member is booked by hand or has no weekly slot, so it is never filled
     * @return array{remaining_sessions: int, planned_after: int, not_held_sessions: int, past_unrecorded_sessions: int, shortfall_reason: ?string}
     */
    public static function outcome(CoursePackage $package, bool $everySubjectWeekly): array
    {
        $summary = app(SharedPackagePlanningService::class)->summarize($package);
        $remaining = (int) $summary['remaining_sessions'];
        $planned = (int) $summary['future_planned_sessions'];
        $notHeld = LessonNotHeld::inPool($package);
        $reason = match (true) {
            $planned >= $remaining => null,
            $notHeld > 0 => "方案尚餘 {$remaining} 堂，但其中 {$notHeld} 堂已標記「未上課不補課」或已由人取消，系統不會自動重排，需要時請自行加課。",
            !$everySubjectWeekly => "方案尚餘 {$remaining} 堂，因部分科目為手動排課或未設定固定每週時段，僅自動排入 {$planned} 堂。",
            default => "方案尚餘 {$remaining} 堂，目前僅排入 {$planned} 堂，請確認各科每週排課時段設定。",
        };

        return ['remaining_sessions' => $remaining, 'planned_after' => $planned, 'not_held_sessions' => $notHeld,
            'past_unrecorded_sessions' => ContractSessionSchedule::countPoolPastUnrecorded((int) $package->getKey()), 'shortfall_reason' => $reason];
    }

    public function __construct(private readonly SharedPackagePlanningService $planning) {}

    /**
     * A director explicitly redistributes an existing shared plan. A preview runs the same code and rolls back.
     *
     * @return array<string, mixed>
     */
    public function rebalance(CoursePackage $package, int $actorId, bool $dryRun, string $token): array
    {
        $ids = $this->planning->activeCourseIds((int) $package->id);
        DB::beginTransaction();
        try {
            $scope = $this->lockScope($package, $ids);
            // Only an explicit preview may compute an unsigned plan. An absent, empty or
            // invalid token on a write must fail before the first deletion.
            $result = $scope === null ? ['code' => 'pool_changed'] : $this->plan($scope, $actorId, $dryRun ? null : $token);
            if ($dryRun || isset($result['code'])) {
                DB::rollBack();
            } else {
                DB::commit();
            }

            return $result;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * @param  array{CoursePackage, Collection<int, StudentClass>}  $scope
     * @return array<string, mixed>
     */
    private function plan(array $scope, int $actorId, ?string $token): array
    {
        [$pkg, $members] = $scope;
        $today = Carbon::today()->toDateString();
        $before = SharedPoolSchedulePreview::calendar($members, $today);

        // Only lessons fillSharedPool plans again may go: a date-mode, manually booked or slot-less member is never refilled.
        $refillable = $members->filter(fn (StudentClass $m) => (string) ($m->scheduling_policy ?? '') !== ManualSessionBookingService::POLICY
            && ContractSessionSchedule::resolveScheduleSlotsForRebuild($m) !== [])->keyBy('ID');
        [$free] = $this->planning->plannedSlots($pkg, true);
        $ids = $free->filter(fn ($slot) => $slot->every(fn (ClassSession $s) => $refillable->has((int) $s->StudentClassID)))
            ->flatten(1)->pluck('id')->all();
        $proof = SharedPoolSchedulePreview::prepare($pkg, $members, $before, $ids, $today, $actorId, $token);
        ClassSession::query()->whereIn('id', $ids)->lockForUpdate()->get()->each->delete(); // ClassSessionObserver::deleted audits each row
        // fillSharedPool backfills a member with no lessons at all from its start date as already-taught lessons (package
        // creation). A started subject left with no rows here would be debited for lessons that never happened: refuse.
        $bare = $members->first(fn (StudentClass $m) => substr((string) $m->StartDate, 0, 10) <= $today
            && !ClassSession::where('StudentClassID', $m->ID)->sharedLock()->exists());
        if ($bare !== null) {
            return ['code' => 'member_without_lessons'];
        }
        app(ContractSessionSchedule::class)->fillSharedPool($pkg, $members->all(), (int) $pkg->total_sessions);
        $outcome = self::outcome($pkg, $refillable->count() === $members->count());
        $payload = SharedPoolSchedulePreview::verify($members, $before, $proof, $today, $outcome);
        $payload['log'] = ['moved' => count($ids),
            'before' => array_column($payload['subjects'], 'before', 'student_class_id'),
            'after' => array_column($payload['subjects'], 'after', 'student_class_id')];

        return $payload;
    }

    /**
     * Lock lessons, then courses in ID order, then the pool, as for attendance. Only use current
     * contracts to decide which rows weekly fill can replace. Do not extend the scope after locking.
     * A caller inside a prior transaction may already have a repeatable-read snapshot. The budget
     * projected by fillSharedPool must agree with the current ledger before any lesson is removed.
     *
     * @param  list<int>  $courseIds
     * @return array{CoursePackage, Collection<int, StudentClass>}|null
     */
    private function lockScope(CoursePackage $expected, array $courseIds): ?array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Rebalance requires a transaction.');
        }
        $id = (int) $expected->getKey();
        ClassSession::whereIn('StudentClassID', $courseIds)->where('SessionDate', '>=', Carbon::today()->toDateString())
            ->whereIn('Status', ['scheduled', 'rescheduled', 'leave_requested'])->orderBy('id')->lockForUpdate()->get(['id']);
        $all = StudentClass::query()->where('PackageID', $id)->orderBy('ID')->lockForUpdate()->get();
        $members = $all->filter(static fn (StudentClass $m): bool => empty($m->Stop))->values();
        $pool = CoursePackage::query()->whereKey($id)->lockForUpdate()->first();
        if (!$pool || $pool->stop || !$pool->enabled || $pool->billing_mode !== CoursePackage::BILLING_MODE_SESSION
            || (int) $pool->campus_id !== (int) $expected->campus_id || (int) $pool->student_id !== (int) $expected->student_id
            || $members->count() < 2 || $members->map(static fn (StudentClass $m): int => (int) $m->ID)->all() !== $courseIds) {
            return null;
        }
        // A stopped or date-based link to a different student also invalidates ownership.
        $student = Student::query()->whereKey($pool->student_id)->sharedLock()->first();
        abort_unless($student && $pool->isOwnedBy((int) $student->getKey(), $student->CampusID)
            && $all->every(fn (StudentClass $m) => (int) $m->StudentID === (int) $pool->student_id), 403);
        $ledger = DB::table('package_session_ledger')->where('package_id', $id);
        if ((int) (clone $ledger)->sharedLock()->sum('delta') !== (int) $ledger->sum('delta')) {
            return null;
        }

        return [$pool, $members->filter(static fn (StudentClass $m): bool => ($m->ScheduleMode ?? 'count') === 'count')->values()];
    }
}
