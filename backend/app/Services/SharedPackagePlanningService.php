<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractSessionSchedule;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only purchased/consumed/future-plan projection for shared packages. */
class SharedPackagePlanningService
{
    /** Class types whose members' same date/time is one debited lesson. */
    public const GROUP_CLASS_TYPES = ['one_on_two', 'one_on_three', 'one_on_many', 'tutoring'];

    public function isSharedPackage(CoursePackage $package): bool
    {
        return StudentClass::query()->where('PackageID', $package->getKey())->where(static function ($query): void {
            $query->where('Stop', 0)->orWhereNull('Stop');
        })->limit(2)->count() > 1;
    }

    /** @return list<int> */
    public function activeCourseIds(int $packageId): array
    {
        return StudentClass::query()->where('PackageID', $packageId)
            ->where(static fn ($q) => $q->where('Stop', 0)->orWhereNull('Stop'))
            ->orderBy('ID')->pluck('ID')->map(static fn ($id): int => (int) $id)->all();
    }

    /** Check-in heads-up once a shared count pool has used everything it bought; null before that. */
    public function usedUpNotice(int $packageId): ?string
    {
        $package = $packageId > 0 ? CoursePackage::find($packageId) : null;
        if ($package === null || $package->billing_mode !== CoursePackage::BILLING_MODE_SESSION || !$this->isSharedPackage($package)) {
            return null;
        }
        // A current read, not the request's snapshot: two subjects checking in at once must not both read "用完" (#4454).
        $consumed = -(int) DB::table('package_session_ledger')->where('package_id', $packageId)->sharedLock()->sum('delta');
        $over = $consumed - max(0, (int) ($package->total_sessions ?? 0));

        return match (true) {
            $over > 0 => "共用方案已超出 {$over} 堂，請先續課。",
            $over === 0 => '共用方案堂數已用完，請安排續課。',
            default => null,
        };
    }

    /**
     * Founder 2026-12-03 (replaces choice A of 2026-11-01): a shared count pool that has used everything it bought takes
     * no new lesson until it is renewed. Null when this lesson may be checked in: the pool has lessons left, the lesson was
     * debited before (a correction of an existing record), or its group slot already carries the debit.
     */
    public function usedUpRefusal(int $packageId, ?int $classSessionId, ?string $movingToHm = null): ?string
    {
        // Package row first, then its ledger: the order every ledger writer locks in (PackageDeductionService::lockPackage).
        $package = $packageId > 0 ? CoursePackage::query()->whereKey($packageId)->lockForUpdate()->first() : null;
        if ($package === null || $package->billing_mode !== CoursePackage::BILLING_MODE_SESSION || !$this->isSharedPackage($package)) {
            return null;
        }
        $consumed = -(int) DB::table('package_session_ledger')->where('package_id', $packageId)->sharedLock()->sum('delta');
        if ($consumed < max(0, (int) ($package->total_sessions ?? 0))
            || ($classSessionId && PackageDeductionService::isKnownLesson($packageId, $classSessionId, $movingToHm))) {
            return null;
        }

        return '共用方案的堂數已經用完，請先續課，再點名這一堂。';
    }

    /**
     * The same rule for any course (Founder 2026-12-04): a member of a shared plan follows usedUpRefusal(); a single
     * lesson-count contract that has used every lesson it bought takes no new lesson either. The stored counter is
     * recounted from the records before a refusal, and a lesson already counted (a correction) passes.
     */
    public function lessonRefusal(StudentClass $course, ?int $classSessionId, ?string $movingToHm = null): ?string
    {
        $packageId = (int) $course->getAttribute('PackageID');
        if ($packageId > 0) {
            if (AttendanceSubjectGuard::blocked($course, $classSessionId, $movingToHm)) {
                return AttendanceSubjectGuard::MESSAGE;
            }
            return $this->usedUpRefusal($packageId, $classSessionId, $movingToHm);
        }
        if ((string) ($course->getAttribute('ScheduleMode') ?? 'count') !== 'count' || (int) $course->getAttribute('SessionCount') <= 0) {
            return null;
        }
        if ((int) StudentClass::query()->whereKey($course->getKey())->lockForUpdate()->value('RemainingSessions') > 0) {
            return null;
        }
        SessionDeductionService::recomputeCounters((int) $course->getKey());
        // Minutes are the balance: a contract with part-length lessons can show 0 lessons left and still hold paid minutes.
        // The recount reads this transaction's snapshot, so a balance it lifts is confirmed against the ledger as it is now.
        $now = DB::table('StudentClass')->where('ID', $course->getKey())->first(['RemainingMinutes', 'PurchasedMinutes', 'SessionCount']);
        $hasBalance = (int) $now->RemainingMinutes > 0
            && SessionDeductionService::currentUsedMinutes((int) $course->getKey(), intdiv((int) $now->PurchasedMinutes, max(1, (int) $now->SessionCount))) < (int) $now->PurchasedMinutes;
        if ($hasBalance || ($classSessionId && (
            ClassSession::query()->whereKey($classSessionId)->whereIn('Status', ClassSession::HELD_STATUSES)->exists()
            || DB::table('session_deduction_ledger')->where('student_class_id', $course->getKey())->where('class_session_id', $classSessionId)->exists()
        ))) {
            return null;
        }

        return '這門課的堂數已經用完，請先續課，再點名這一堂。';
    }

    /**
     * A shared count pool's planned lessons past what it has left (#4734), counted as summarizeMany() counts them
     * (active members, today on, scheduled/rescheduled/leave_requested, a group slot once). A slot that cannot go
     * keeps its place first: today's, not `scheduled`, a contract exception, any row pointing at it
     * (ClassSessionDeleteGuard::referencedSessionIds) or a dated schedules row on its day (a substitute, datedScheduleSessionIds).
     * `$lock` (inside a transaction) locks the planned rows before they are judged, so a concurrent reschedule waits or is seen. The removable rest keep the earliest dates up to what is
     * left; `rows` are the others. `blocked` is how far the kept slots alone still exceed the pool.
     *
     * @return array{remaining: int, planned: int, rows: Collection<int, ClassSession>, blocked: int}
     */
    public function sharedPoolExcess(CoursePackage $package, bool $lock = false): array
    {
        $summary = $this->summarize($package);
        $out = ['remaining' => $summary['remaining_sessions'], 'planned' => $summary['future_planned_sessions'], 'rows' => collect(), 'blocked' => 0];
        if ($package->billing_mode !== CoursePackage::BILLING_MODE_SESSION || $out['planned'] <= $out['remaining'] || !$this->isSharedPackage($package)) {
            return $out;
        }
        [$free, $fixed] = $this->plannedSlots($package, $lock);
        $out['rows'] = $free->values()->slice(max(0, $out['remaining'] - $fixed))->flatten(1)->values();
        $out['blocked'] = max(0, $fixed - $out['remaining']);

        return $out;
    }

    /**
     * The pool's planned slots from today on, split by sharedPoolExcess()'s rule: `free` (earliest first, each a slot's rows)
     * can still move; the int is how many slots cannot. Also what a rebalance re-plans (CoursePackageController::rebalance).
     *
     * @return array{0: Collection<int, \Illuminate\Database\Eloquent\Collection<int, ClassSession>>, 1: int}
     */
    public function plannedSlots(CoursePackage $package, bool $lock = false): array
    {
        return $this->plannedSlotsOf(collect([$package]), $lock)[(int) $package->getKey()];
    }

    /**
     * plannedSlots() of many packages, read at once.
     *
     * @param  Collection<array-key,CoursePackage>  $packages
     * @return array<int,array{0: Collection<int, \Illuminate\Database\Eloquent\Collection<int, ClassSession>>, 1: int}>
     */
    private function plannedSlotsOf(Collection $packages, bool $lock): array
    {
        $today = Carbon::today()->toDateString();
        $packageIds = $packages->map(static fn (CoursePackage $p): int => (int) $p->getKey())->filter()->values()->all();
        $members = $packageIds === []
            ? collect()
            : StudentClass::query()
                ->whereIn('PackageID', $packageIds)
                ->where(static fn ($q) => $q->where('Stop', 0)->orWhereNull('Stop')
                    ->orWhere(static fn ($closed) => $closed->where('Stop', 1)
                        ->where('closed_reason', 'completed')
                        ->whereNull('settlement_locked_at')
                        ->where(static fn ($m) => $m->where('ScheduleMode', 'count')->orWhereNull('ScheduleMode'))))
                ->orderBy('ID')->get(['ID', 'PackageID', 'Stop'])->toBase();
        $packageOf = $members->pluck('PackageID', 'ID');
        $closedMakeupCourseIds = $members->filter(static fn (StudentClass $m): bool => (bool) $m->Stop)
            ->pluck('ID')->map(static fn ($id): int => (int) $id)->flip()->all();
        $rows = $packageOf->isEmpty()
            ? new \Illuminate\Database\Eloquent\Collection()
            : ClassSession::whereIn('StudentClassID', $packageOf->keys())->whereDate('SessionDate', '>=', $today)
                ->whereIn('Status', ['scheduled', 'rescheduled', 'leave_requested'])
                ->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()
                ->filter(static fn (ClassSession $s): bool => !isset($closedMakeupCourseIds[(int) $s->StudentClassID])
                    || StudentClass::hasManualMakeupNote($s->Note))
                ->values();
        // A lesson can acquire an assessment or booking after the first plain read. Lock its references too.
        $referenced = Scheduling\ClassSessionDeleteGuard::referencedSessionIds($rows->pluck('id')->all(), $lock)
            + Scheduling\ClassSessionDeleteGuard::datedScheduleSessionIds($rows, $lock);
        $removable = static fn (ClassSession $s): bool => $s->Status === 'scheduled' && empty($s->IsContractException)
            && substr((string) $s->SessionDate, 0, 10) > $today && !isset($referenced[(int) $s->id])
            && !isset($closedMakeupCourseIds[(int) $s->StudentClassID]);
        $out = [];
        foreach ($packages as $package) {
            $isGroup = in_array((string) ($package->class_type ?? ''), self::GROUP_CLASS_TYPES, true);
            [$free, $fixed] = $rows->filter(static fn (ClassSession $s): bool => (int) $packageOf[$s->StudentClassID] === (int) $package->getKey())
                ->groupBy(static fn (ClassSession $s): string => $isGroup
                    ? substr((string) $s->SessionDate, 0, 10) . '|' . substr((string) $s->StartTime, 0, 5) : '#' . $s->id)
                ->partition(static fn (Collection $slot): bool => $slot->every($removable));
            $out[(int) $package->getKey()] = [$free->values(), $fixed->count()];
        }

        return $out;
    }

    /** @return Collection<int,StudentClass> */
    private function activeMembers(Collection $packages): Collection
    {
        return StudentClass::query()->whereIn('PackageID', $packages->map(static fn (CoursePackage $p): int => (int) $p->getKey()))
            ->where(static fn ($q) => $q->where('Stop', 0)->orWhereNull('Stop'))->orderBy('ID')->get()->toBase();
    }

    /**
     * Founder 2026-12-28 (in-app #693): weekly subjects plan a shared pool to its last lesson, so a hand-booked lesson of
     * another subject had no room and no way to make any (a cancelled weekly lesson is planned again). A full pool gives
     * up the farthest lesson the system planned itself: a slot that can still move (plannedSlots) whose rows all belong
     * to weekly members (what a rebalance may re-plan, SharedPoolFill::plan), later than the new lesson. A hand-booked
     * lesson is never given up, so a pool full of those still waits for the renewal (Founder 2026-12-04).
     *
     * @return Collection<int, ClassSession>|null
     */
    public function slotToGiveUp(CoursePackage $package, string $date, bool $lock = false): ?Collection
    {
        return $this->slotsToGiveUp(collect([$package]), $date, $lock)[(int) $package->getKey()][0] ?? null;
    }

    /**
     * What slotToGiveUp() takes one after another, farthest first, for many packages at once.
     *
     * @param  Collection<array-key,CoursePackage>  $packages
     * @return array<int,list<Collection<int, ClassSession>>> by package id; a package with nothing to give up may be absent
     */
    public function slotsToGiveUp(Collection $packages, string $date, bool $lock = false): array
    {
        $weekly = $this->activeMembers($packages)
            ->filter(static fn (StudentClass $m): bool => (string) ($m->scheduling_policy ?? '') !== ManualSessionBookingService::POLICY
                && ContractSessionSchedule::resolveScheduleSlotsForRebuild($m) !== [])->keyBy('ID');
        if ($weekly->isEmpty()) return [];

        $free = array_map(static fn (array $slots): Collection => $slots[0],
            $this->plannedSlotsOf($packages->whereIn('id', $weekly->pluck('PackageID')), $lock));
        $manualIds = $this->explicitlyBookedSessionIds(collect($free)->flatten()->pluck('id')->all());
        $left = ClassSession::whereIn('StudentClassID', $weekly->keys())->toBase()->pluck('StudentClassID')->countBy()->all();
        $out = [];
        foreach ($free as $id => $slots) {
            foreach ($slots->reverse() as $slot) {
                $rows = $slot->countBy('StudentClassID');
                if (substr((string) $slot->first()->SessionDate, 0, 10) <= substr($date, 0, 10)
                    || !$slot->every(static fn (ClassSession $s): bool => $weekly->has((int) $s->StudentClassID)
                        && !isset($manualIds[(int) $s->id])
                        && !str_contains(trim((string) ($s->Note ?? '')), '手動排課')
                        // Placed by a person through calendar 補排 (ExtraLessonRoom::systemMayMove's markers, #6442).
                        && !str_contains((string) $s->Note, '系統加課') && !str_contains((string) $s->Note, '系統調整堂次')
                        // A started subject left with no row at all would be backfilled as taught lessons (SharedPoolFill::plan): keep its last one.
                        && $left[$s->StudentClassID] > $rows[$s->StudentClassID])) {
                    continue;
                }
                foreach ($rows as $course => $count) $left[$course] -= $count;
                $out[$id][] = $slot;
            }
        }

        return $out;
    }

    /**
     * @param  array<int, int|string>  $sessionIds
     * @return array<int, true>
     */
    private function explicitlyBookedSessionIds(array $sessionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sessionIds), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || !\Illuminate\Support\Facades\Schema::hasTable('schedule_audit_logs')) {
            return [];
        }

        // A director can replace the entire note on an existing calendar lesson.
        // Read the original placement from the audit trail and leave the note untouched.
        $protected = DB::table('schedule_audit_logs')
            ->whereIn('session_id', $ids)
            ->whereIn('action_type', ['create', 'update'])
            ->where(function ($query) {
                $query->where('new_data->source', ManualSessionBookingService::POLICY);
                foreach (['old_data->Note', 'new_data->Note'] as $note) {
                    $query->orWhere($note, 'like', '%系統加課%')
                        ->orWhere($note, 'like', '%系統調整堂次%');
                }
            })
            ->distinct()->pluck('session_id');

        return array_fill_keys($protected->map(static fn ($id): int => (int) $id)->all(), true);
    }

    /** Weekly backfills (#4757) and past unmarked lessons (#5243) reserve a slot until posted to the ledger. */
    public function manualAvailable(CoursePackage $package, array $usage): int
    {
        return max(0, $this->manualBalance($package, $usage));
    }

    /** manualAvailable() before it stops at 0: negative = more lessons are already held than the pool has left. */
    public function manualBalance(CoursePackage $package, array $usage): int
    {
        return $this->manualBalances(collect([$package]), [(int) $package->id => $usage])[(int) $package->id];
    }

    /**
     * manualBalance() of many packages with one read.
     *
     * @param  Collection<array-key,CoursePackage>  $packages
     * @param  array<int,array<string,mixed>>  $usage  summarizeMany() rows by package id
     * @return array<int,int>
     */
    public function manualBalances(Collection $packages, array $usage): array
    {
        $available = $packages->mapWithKeys(fn (CoursePackage $p) => [(int) $p->id => max(0, (int) $usage[(int) $p->id]['remaining_sessions'])])->all();
        $ids = array_keys(array_filter($available));
        if ($ids === []) return $available;
        $fields = ['cs.id', 'cs.SessionDate', 'cs.StartTime'];
        $unmarked = ContractSessionSchedule::poolPastUnrecordedQuery($ids)->select([...$fields, 'sc.PackageID as package_id']);
        $held = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->whereIn('sc.PackageID', $ids)
            ->whereRaw('(COALESCE(sc.Stop, 0) = 0 OR ' . StudentClass::isClosedMakeupSessionSql('sc', 'cs') . ')')
            ->where(fn ($q) => $q->where('cs.Status', 'completed')->orWhere(fn ($planned) => $planned
                ->where('cs.SessionDate', '>=', Carbon::today()->toDateString())
                ->whereIn('cs.Status', ['scheduled', 'rescheduled', 'leave_requested'])))
            ->select([...$fields, 'sc.PackageID as package_id'])->unionAll($unmarked)->get()->groupBy('package_id');
        if ($held->isEmpty()) return $available;
        $posted = DB::table('package_session_ledger as l')->join('ClassSession as cs', 'cs.id', '=', 'l.class_session_id')
            ->whereIn('l.package_id', $held->keys())->get([...$fields, 'l.delta', 'l.package_id'])->groupBy('package_id');
        foreach ($packages->whereIn('id', $held->keys()) as $package) {
            $group = in_array($package->class_type, self::GROUP_CLASS_TYPES, true);
            $key = fn ($s) => $group ? substr($s->SessionDate, 0, 10).'|'.substr($s->StartTime, 0, 5) : $s->id;
            $net = $posted->get($package->id, collect())->groupBy($key);
            $available[(int) $package->id] -= $held[$package->id]->keyBy($key)->reject(fn ($s, $k) => ($net->get($k)?->sum('delta') ?? 0) < 0)->count();
        }

        return $available;
    }

    /** Would one more planned lesson at this slot go past what the plan has left? Joining a group slot already planned adds nothing. */
    public function overPlanIfAdded(CoursePackage $package, string $date, string $startTime, ?int $available = null): bool
    {
        if ($package->billing_mode !== CoursePackage::BILLING_MODE_SESSION) return false;
        $joins = in_array((string) ($package->class_type ?? ''), self::GROUP_CLASS_TYPES, true)
            && DB::table('ClassSession as cs')
                ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
                ->where('sc.PackageID', $package->getKey())
                ->whereRaw('(COALESCE(sc.Stop, 0) = 0 OR ' . StudentClass::isClosedMakeupSessionSql('sc', 'cs') . ')')
                ->whereDate('cs.SessionDate', $date)->where('cs.StartTime', 'like', substr($startTime, 0, 5) . '%')
                ->whereIn('cs.Status', ['scheduled', 'rescheduled', 'leave_requested'])->exists();

        return !$joins && ($available ?? $this->manualAvailable($package, $this->summarize($package))) === 0;
    }

    public function summarize(CoursePackage $package, int $additionalPlanned = 0): array
    {
        return $this->summarizeMany(collect([$package]), [$package->getKey() => max(0, $additionalPlanned)])[(int) $package->getKey()];
    }

    public function summarizeMany(Collection $packages, array $additionalByPackageId = []): array
    {
        if ($packages->isEmpty()) {
            return [];
        }

        $packageIds = $packages->pluck('id')->map(static fn ($id): int => (int) $id)->filter()->values()->all();
        $members = StudentClass::query()
            ->whereIn('PackageID', $packageIds)
            ->where(static function ($query): void {
                $query->where('Stop', 0)->orWhereNull('Stop');
            })
            ->get(['ID', 'PackageID', 'ScheduleMode', 'scheduling_policy']);
        $countPools = $members->filter(static fn (StudentClass $m): bool => ($m->ScheduleMode ?? 'count') === 'count')
            ->groupBy('PackageID');
        $memberIdsByPackage = $members
            ->groupBy('PackageID')
            ->map(static fn (Collection $members): array => $members->pluck('ID')->map(static fn ($id): int => (int) $id)->all());

        $plannedByPackage = [];
        $groupSlotKeys = [];
        $packageClassTypes = $packages->mapWithKeys(static function (CoursePackage $package): array {
            return [(int) $package->getKey() => (string) ($package->class_type ?? 'one_on_one')];
        })->all();
        if ($packageIds !== []) {
            $plannedRows = DB::table('ClassSession as cs')
                ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
                ->whereIn('sc.PackageID', $packageIds)
                ->whereRaw('(COALESCE(sc.Stop, 0) = 0 OR ' . StudentClass::isClosedMakeupSessionSql('sc', 'cs') . ')')
                ->whereDate('cs.SessionDate', '>=', Carbon::today()->toDateString())
                ->whereIn('cs.Status', ['scheduled', 'rescheduled', 'leave_requested'])
                ->get(['sc.PackageID as package_id', 'cs.SessionDate', 'cs.StartTime']);

            foreach ($plannedRows as $row) {
                $packageId = (int) ($row->package_id ?? 0);
                if ($packageId <= 0) {
                    continue;
                }

                $isGroup = in_array($packageClassTypes[$packageId] ?? '', self::GROUP_CLASS_TYPES, true);
                if ($isGroup) {
                    $slotKey = $packageId . '|' . substr((string) $row->SessionDate, 0, 10)
                        . '|' . substr((string) $row->StartTime, 0, 5);
                    if (isset($groupSlotKeys[$slotKey])) {
                        continue;
                    }
                    $groupSlotKeys[$slotKey] = true;
                }
                $plannedByPackage[$packageId] = (int) ($plannedByPackage[$packageId] ?? 0) + 1;
            }
        }

        $ledgerDeltaByPackage = $packageIds === []
            ? []
            : PackageSessionLedger::query()
                ->whereIn('package_id', $packageIds)
                ->selectRaw('package_id, COALESCE(SUM(delta), 0) as net_delta')
                ->groupBy('package_id')
                ->pluck('net_delta', 'package_id')
                ->map(static fn ($delta): int => (int) $delta)
                ->all();

        $result = [];
        foreach ($packages as $package) {
            $packageId = (int) $package->getKey();
            $purchased = max(0, (int) ($package->total_sessions ?? 0));
            $netDelta = (int) ($ledgerDeltaByPackage[$packageId] ?? 0);
            $remaining = max(0, $purchased + $netDelta);
            $futurePlanned = (int) ($plannedByPackage[$packageId] ?? 0);
            $additional = max(0, (int) ($additionalByPackageId[$packageId] ?? 0));
            $projected = $futurePlanned + $additional;
            $overage = $package->getAttribute('billing_mode') === CoursePackage::BILLING_MODE_SESSION
                ? max(0, $projected - $remaining)
                : 0;

            $eligibleMembers = $countPools->get($packageId, collect());
            $result[$packageId] = [
                'can_rebalance' => $package->billing_mode === CoursePackage::BILLING_MODE_SESSION
                    && $package->enabled && !$package->stop && $remaining > 0 && $eligibleMembers->count() > 1
                    && $eligibleMembers->contains(static fn (StudentClass $m): bool => $m->scheduling_policy !== ManualSessionBookingService::POLICY),
                'purchased_entitlement' => $purchased,
                'actual_consumed' => max(0, -$netDelta),
                'remaining_sessions' => $remaining,
                'future_planned_sessions' => $futurePlanned,
                'projected_future_planned_sessions' => $projected,
                'overage_sessions' => $overage,
                'renewal_warning' => $overage > 0,
                'renewal_message' => $overage > 0
                    ? "未來預排 {$projected} 堂，超過目前剩餘 {$remaining} 堂 {$overage} 堂；請先續課再排課。"
                    : null,
            ];
        }

        return $result;
    }
}
