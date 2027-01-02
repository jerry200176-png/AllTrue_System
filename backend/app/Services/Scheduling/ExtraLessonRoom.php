<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LearningRecord;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\LearningRecordResurrectionPolicy;
use App\Services\ManualSessionBookingService;
use App\Services\SharedPackagePlanningService;
use App\Services\TeacherScopeService;
use App\Support\SessionStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Room for one more lesson. When a contract is full, calendar 加課 (StudentClassController::addSession) uses its farthest
 * planned lesson, so the total does not change. Which lesson that may be is decided here, for that endpoint and for lists.
 */
final class ExtraLessonRoom
{
    public function __construct(private readonly ManualSessionBookingService $booking, private readonly SharedPackagePlanningService $planning) {}

    /**
     * How each contract can take one more lesson, read for all at once.
     * open = room is left; pull = full, a planned lesson after $after is used (`pulls`, farthest first); renew = nothing left to use.
     * `pulls` name the subject, because a package may use a lesson of another one; their keys are the same for every contract of a package.
     * `via` is the endpoint that does it. A package with room is booked by manual-sessions: add-session would move a lesson there.
     *
     * @param  Collection<array-key,StudentClass>  $courses  running contracts
     * @return array<int,array{open_lessons:?int,book:string,via:?string,pulls:array<string,array{date:string,start_time:string,subject:string}>}>
     */
    public function ways(Collection $courses, string $after): array
    {
        $open = $this->booking->openLessons($courses);
        $full = $courses->filter(fn (StudentClass $c): bool => $open[$c->ID] === 0);
        $ids = $full->pluck('ID')->all();
        $ordinary = $full->filter(fn (StudentClass $c): bool => (int) $c->PackageID <= 0);
        $room = ContractScheduleQuota::roomForNewLessons($ordinary, ClassSession::query()->whereIn('StudentClassID', $ordinary->pluck('ID'))->get());
        $released = LessonNotHeld::cancelledRows($ids)->whereNotNull('releaseMark')->where('notHeld', true)->pluck('StudentClassID')->flip();
        $packages = CoursePackage::query()->whereIn('id', $full->pluck('PackageID')->filter()->unique())->get()->keyBy('id');
        $shared = StudentClass::query()->whereIn('PackageID', $packages->keys())->where(fn ($q) => $q->where('Stop', 0)->orWhereNull('Stop'))
            ->pluck('PackageID')->countBy()->filter(fn (int $n): bool => $n > 1);

        $rows = self::movable($ids)->filter(fn (ClassSession $s): bool => substr((string) $s->SessionDate, 0, 10) > $after);
        $both = $this->sharedGroupSlots($packages);
        $own = $rows->reject(fn (ClassSession $s): bool => isset($both[(int) $courses->firstWhere('ID', $s->StudentClassID)?->PackageID . '|' . implode('|', ReleasedClassSession::slot($s))]))
            ->groupBy('StudentClassID')->map(fn (Collection $some): Collection => $some->map(fn (ClassSession $s): Collection => collect([$s])));
        $needSwap = $full->filter(fn (StudentClass $c): bool => isset($shared[$c->PackageID]) && !isset($own[$c->ID]))->pluck('PackageID')->unique();
        $swaps = $this->swaps($packages->only($needSwap->all()), $after);
        $subjects = StudentClass::query()->whereIn('ID', collect($swaps)->flatten()->pluck('StudentClassID')->merge($own->keys())->unique())
            ->orderBy('ID')->get()->toBase()->mapWithKeys(fn (StudentClass $c): array => [(int) $c->ID => TeacherScopeService::normalizeSubjectName($c->displaySubjectName())]);

        return $courses->mapWithKeys(function (StudentClass $c) use ($open, $room, $released, $shared, $own, $swaps, $subjects): array {
            $id = (int) $c->ID;
            $waits = !isset($shared[$c->PackageID]) && isset($released[$id]) && ReleasedClassSession::awaitsBooking($c);
            $slots = $own[$id] ?? collect();
            [$book, $via] = match (true) {
                $open[$id] !== 0 => ['open', 'manual-sessions'],
                (int) $c->PackageID <= 0 && (($room[$id] ?? 0) > 0 || $waits) => ['open', 'add-session'],
                $slots->isNotEmpty() && !$waits => ['pull', 'add-session'],
                ($slots = $swaps[(int) $c->PackageID] ?? collect())->isNotEmpty() && isset($shared[$c->PackageID]) => ['pull', 'manual-sessions'],
                default => ['renew', null],
            };
            $pulls = $book !== 'pull' ? [] : $slots->mapWithKeys(function (Collection $rows) use ($c, $id, $subjects): array {
                [$date, $start] = ReleasedClassSession::slot($rows->first());

                return [((int) $c->PackageID > 0 ? "p{$c->PackageID}" : "c$id") . "|$date|$start" => ['date' => $date, 'start_time' => $start,
                    'subject' => $subjects->only($rows->pluck('StudentClassID')->all())->unique()->implode('、')]];
            })->all();

            return [$id => ['open_lessons' => $open[$id], 'book' => $book, 'via' => $via, 'pulls' => $pulls]];
        })->all();
    }

    /**
     * The planned lessons 加課 may use, farthest first.
     *
     * @param  list<int>  $courseIds
     * @param  array<int,true>|null  $locked  locks() of these contracts, when already read
     * @return Collection<int,ClassSession>
     */
    public static function movable(array $courseIds, ?array $locked = null): Collection
    {
        [$today, $now] = [Carbon::now()->toDateString(), Carbon::now()->format('H:i:s')];
        $locked ??= self::locks($courseIds)[0];

        // #6442: only a lesson nobody placed by hand may be pulled here. One a person already placed
        // (made up, moved, or set off the fixed schedule) stays put, so a second 補排 cannot undo the first.
        return ClassSession::query()->whereIn('StudentClassID', $courseIds)->where('Status', 'scheduled')
            ->where(fn ($q) => $q->whereDate('SessionDate', '>', $today)
                ->orWhere(fn ($q2) => $q2->whereDate('SessionDate', $today)->where('EndTime', '>', $now)))
            ->when($locked !== [], fn ($q) => $q->whereNotIn('id', array_keys($locked)))
            ->orderBy('SessionDate', 'desc')->orderBy('StartTime', 'desc')->get()
            ->filter(self::systemMayMove(...))->values();
    }

    /**
     * A lesson nobody has placed by hand: on the fixed schedule and not added or moved by add-session (its note
     * markers survive a typed note). A lesson moved with calendar 調課 onto a fixed slot carries no marker (TD).
     */
    private static function systemMayMove(ClassSession $row): bool
    {
        $note = (string) $row->Note;

        return !$row->IsContractException && !in_array($note, ['逐堂手動排課', 'auto-materialized-from-schedule'], true)
            && !str_contains($note, '系統調整堂次') && !str_contains($note, '系統加課');
    }

    /**
     * @param  list<int>  $courseIds
     * @return array{array<int, true>, array<int, true>, array<int, true>} All locks, active approvals and attendance by session ID.
     */
    public static function locks(array $courseIds): array
    {
        $locked = [];
        $activeApproved = [];
        $records = LearningRecord::whereIn('StudentClassID', $courseIds)
            ->whereNotNull('ClassSessionID')
            ->get(['ClassSessionID', 'Status', 'VoidedAt', 'VoidReason']);

        foreach ($records as $record) {
            $sessionId = (int) $record->ClassSessionID;
            if ($sessionId <= 0) {
                continue;
            }

            if (!$record->isVoided()) {
                if ((string) $record->Status === 'approved') {
                    $locked[$sessionId] = true;
                    $activeApproved[$sessionId] = true;
                }
                continue;
            }

            if (!LearningRecordResurrectionPolicy::isEligibleForResurrect(
                $record->VoidReason,
                'completed'
            )) {
                // Preserve a manual/non-cascade void decision and avoid the
                // ClassSessionID unique key turning it into an internal error.
                $locked[$sessionId] = true;
            }
        }

        $attendance = [];
        $ids = StudentSignIn::whereIn('StudentClassID', $courseIds)->active()->whereNotNull('ClassSessionID')->pluck('ClassSessionID');
        foreach ($ids as $id) {
            if ((int) $id > 0) $attendance[(int) $id] = true;
        }

        return [$locked + $attendance, $activeApproved, $attendance];
    }

    /** Date and time of the lessons that several subjects of a group package share: moving one row of them frees nothing. */
    private function sharedGroupSlots(Collection $packages): array
    {
        $group = $packages->whereIn('class_type', SharedPackagePlanningService::GROUP_CLASS_TYPES)->keys();

        return $group->isEmpty() ? [] : ClassSession::query()->from('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->whereIn('sc.PackageID', $group)->where('cs.SessionDate', '>=', Carbon::today()->toDateString())
            ->whereNotIn('cs.Status', ContractScheduleQuota::excludedStatuses())->toBase()->get(['sc.PackageID', 'cs.SessionDate', 'cs.StartTime'])
            ->countBy(fn ($s): string => $s->PackageID . '|' . substr((string) $s->SessionDate, 0, 10) . '|' . substr((string) $s->StartTime, 0, 5))
            ->filter(fn (int $n): bool => $n > 1)->all();
    }

    /** What a full shared package gives up for a lesson booked by hand (in-app #693), by package. */
    private function swaps(Collection $packages, string $after): array
    {
        $usage = $this->planning->summarizeMany($packages);
        $balance = $this->planning->manualBalances($packages, $usage);
        $even = $packages->filter(fn (CoursePackage $p): bool => $usage[$p->id]['remaining_sessions'] > 0 && $balance[$p->id] === 0
            && $p->billing_mode === CoursePackage::BILLING_MODE_SESSION);

        return array_map(fn (array $slots) => collect($slots), $this->planning->slotsToGiveUp($even, $after));
    }
}
