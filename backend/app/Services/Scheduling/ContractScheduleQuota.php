<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\SessionDeductionService;
use App\Support\SessionStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One definition for the correction preview, its locked write and the nightly observation. */
final class ContractScheduleQuota
{
    /** @return list<string> */
    public static function excludedStatuses(): array
    {
        return [SessionStatus::CANCELLED, ...SessionStatus::confirmedLeaveStatuses()];
    }

    /** @return Collection<int,ClassSession> */
    public static function purchasedRows(Collection $sessions): Collection
    {
        $exclude = self::excludedStatuses();

        return $sessions->reject(static fn (ClassSession $session): bool =>
            in_array(strtolower((string) $session->getAttribute('Status')), $exclude, true)
        )->values();
    }

    /**
     * Accept a batch of active sessions. Session IDs are unique across contracts.
     * A scheduled row with a debit is already accounted for. A leave never holds a slot.
     *
     * @return array{recorded: Collection<int,ClassSession>, unrecorded: Collection<int,ClassSession>}
     */
    public static function split(Collection $allActive): array
    {
        $quotaRows = self::purchasedRows($allActive);
        $isScheduled = static fn (ClassSession $session): bool => strtolower((string) $session->getAttribute('Status')) === SessionStatus::SCHEDULED;
        $scheduledIds = $quotaRows->filter($isScheduled)->map(static fn (ClassSession $session): int => (int) $session->getKey())->values()->all();
        $toInt = static fn ($id): int => (int) $id;
        $signIns = $scheduledIds === [] ? collect() : StudentSignIn::query()->whereNull('VoidedAt')
            ->whereIn('ClassSessionID', $scheduledIds)->get(['ClassSessionID', 'Status', 'SessionDeducted']);
        $leaveStatuses = [SessionStatus::LEAVE, SessionStatus::EXCUSED, SessionStatus::LEAVE_REQUESTED];
        $leaveIds = $signIns->filter(static fn ($signIn): bool => in_array(strtolower((string) $signIn->Status), $leaveStatuses, true))
            ->pluck('ClassSessionID')->map($toInt)->flip();
        $ledgerIds = $scheduledIds === [] ? collect() : DB::table('session_deduction_ledger')
            ->whereIn('class_session_id', $scheduledIds)->groupBy('class_session_id')
            ->havingRaw("SUM(CASE WHEN event_type = 'deduct' THEN 1 ELSE -1 END) > 0")->pluck('class_session_id');
        $usedIds = $signIns->filter(static fn ($signIn): bool => (bool) $signIn->SessionDeducted)->pluck('ClassSessionID')
            ->merge($ledgerIds)->map($toInt)->flip();
        [$unrecorded, $recorded] = $quotaRows
            ->reject(static fn (ClassSession $session): bool => isset($leaveIds[(int) $session->getKey()]))
            ->partition(static fn (ClassSession $session): bool => $isScheduled($session)
                && !isset($usedIds[(int) $session->getKey()]));

        return ['recorded' => $recorded->values(), 'unrecorded' => $unrecorded->values()];
    }

    /**
     * Lessons a standalone count contract may still be auto-planned, out of $bought: what the usage evidence leaves (the
     * recount behind UsedSessions), never the stored counter, which can lag behind it (#6576). Null = this rule does not
     * apply: monthly contracts, package members (the pool decides) and contracts without a lesson count.
     *
     * @param array<string,mixed>|null $usage This course's usage diagnostic, when the caller read a batch.
     */
    public static function lessonsLeft(StudentClass $course, int $bought, ?array $usage = null): ?int
    {
        if ((string) ($course->ScheduleMode ?? 'count') !== 'count' || (int) $course->PackageID > 0 || $bought <= 0) {
            return null;
        }
        $id = (int) $course->ID;
        $usage ??= SessionDeductionService::batchExpectedUsedSessionDiagnostics([$id])[$id] ?? null;

        return $usage === null ? null : max(0, $bought - $usage[$usage['has_partial'] ? 'expected_used' : 'uncapped_used']);
    }

    /**
     * New lessons that still fit each standalone count contract: bought, minus used, minus the scheduled lessons that
     * already hold one (coming, or past and not marked yet). Same occupancy rule as the nightly census. Courses that
     * lessonsLeft() does not govern are absent. One batch of queries for any number of courses.
     *
     * @param iterable<StudentClass> $courses
     * @param Collection<int,ClassSession> $sessions Their lesson rows.
     * @return array<int,int>
     */
    public static function roomForNewLessons(iterable $courses, Collection $sessions, ?int $bought = null): array
    {
        $courses = collect($courses)->keyBy('ID');
        $usage = SessionDeductionService::batchExpectedUsedSessionDiagnostics($courses->keys()->all());
        $split = self::split($sessions);
        $recorded = $split['recorded']->countBy('StudentClassID');
        $held = $split['unrecorded']->countBy('StudentClassID');
        $room = [];
        foreach ($courses as $id => $course) {
            $count = $bought ?? (int) $course->SessionCount;
            $left = self::lessonsLeft($course, $count, $usage[$id] ?? null);
            if ($left !== null) {
                $room[$id] = max(0, $count - self::occupied((int) ($recorded[$id] ?? 0), (int) ($held[$id] ?? 0), $count - $left, 0, 1));
            }
        }

        return $room;
    }

    /** Attendance, sign-ins and the ledger can all describe the same lesson. */
    public static function occupied(int $recorded, int $unrecorded, int $observedUsed, int $minutes, int $unit): int
    {
        return max($recorded, $observedUsed, intdiv($minutes, $unit)) + $unrecorded;
    }
}
