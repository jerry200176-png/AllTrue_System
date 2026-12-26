<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\LessonBalance;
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
     * Lessons a standalone count contract may still be auto-planned, out of $bought: what the usage evidence leaves,
     * never the stored counter, which can lag behind it (#6576). Null = this rule does not apply: monthly contracts,
     * package members (the pool decides) and contracts without a lesson count.
     *
     * @param array{used:int, loose:int}|null $usage This course's row of usage(), when the caller read a batch.
     */
    public static function lessonsLeft(StudentClass $course, int $bought, ?array $usage = null): ?int
    {
        if ((string) ($course->ScheduleMode ?? 'count') !== 'count' || (int) $course->PackageID > 0 || $bought <= 0) {
            return null;
        }
        $usage ??= self::usage([(int) $course->ID])[(int) $course->ID] ?? null;

        return $usage === null ? null : max(0, $bought - $usage['used']);
    }

    /**
     * True only when it is known that no lesson is left: a standalone count contract by lessonsLeft(), a member of a
     * lesson-count plan by the plan's own balance (#6627). Monthly, no lesson count and an unknown balance are false.
     */
    public static function isUsedUp(StudentClass $course): bool
    {
        if ((string) ($course->ScheduleMode ?? 'count') !== 'count') {
            return false;
        }
        if ((int) $course->PackageID > 0) {
            $plan = app(LessonBalance::class)->forCourses([(int) $course->ID])[(int) $course->ID] ?? null;

            return $plan !== null && $plan['package_id'] !== null && $plan['purchased'] > 0 && $plan['remaining'] === 0;
        }

        return self::lessonsLeft($course, (int) $course->SessionCount) === 0;
    }

    /**
     * Lessons used, for auto-planning only. The recount behind UsedSessions takes the largest single source, so a taught
     * lesson without a sign-in plus a sign-in without a lesson read as one. Here usage that belongs to no lesson row
     * (`loose`) is added to the taught lessons. It is the same lesson only when a row on that date can account for it;
     * anything unclear counts as used, so the system plans less and a director can still add by hand.
     *
     * @param array<int,int> $courseIds
     * @return array<int,array{used:int, loose:int}>
     */
    public static function usage(array $courseIds): array
    {
        $diagnostics = SessionDeductionService::batchExpectedUsedSessionDiagnostics($courseIds);
        if (!$diagnostics) return [];
        $ids = array_keys($diagnostics);
        $excluded = self::excludedStatuses();
        $rows = DB::table('ClassSession as cs')->whereIn('cs.StudentClassID', $ids)
            ->whereNotIn(DB::raw('LOWER(cs.Status)'), [...$excluded, SessionStatus::VOIDED])
            ->select('cs.StudentClassID as course')->selectRaw('DATE(cs.SessionDate) as day')
            ->selectRaw("EXISTS (SELECT 1 FROM StudentSingIn si WHERE si.ClassSessionID = cs.id AND si.VoidedAt IS NULL AND si.SessionDeducted = 1) as signed")
            ->selectRaw("COALESCE((SELECT SUM(CASE WHEN l.event_type = 'deduct' THEN 1 ELSE -1 END)
                FROM session_deduction_ledger l WHERE l.class_session_id = cs.id), 0) > 0 as debited")->get()->groupBy('course');
        // As the recount reads them: no lesson, a deleted one or a cancelled one.
        $signIns = DB::table('StudentSingIn as si')->leftJoin('ClassSession as cs', 'cs.id', '=', 'si.ClassSessionID')
            ->whereIn('si.StudentClassID', $ids)->whereNull('si.VoidedAt')->where('si.SessionDeducted', 1)
            ->where(fn ($q) => $q->whereNull('cs.id')->orWhereRaw('LOWER(cs.Status) = ?', [SessionStatus::CANCELLED]))
            ->select('si.StudentClassID as course')->selectRaw('DATE(si.SignInDT) as day')->get()->groupBy('course');
        $records = DB::table('LearningRecord')->whereIn('StudentClassID', $ids)->where('Status', 'approved')
            ->where(fn ($q) => $q->whereNull('ClassSessionID')->orWhere('ClassSessionID', '<=', 0))->whereNotNull('SessionDate')
            ->select('StudentClassID as course')->selectRaw("DATE(SessionDate) as day, COALESCE(LEFT(StartTime, 5), '') as start")
            ->distinct()->get()->groupBy('course');

        $usage = [];
        foreach ($diagnostics as $id => $d) {
            $lessons = $rows[$id] ?? collect();
            $loose = $signIns[$id] ?? collect();
            $allOn = $lessons->countBy('day');
            $bareOn = $lessons->filter(fn ($r) => !$r->signed && !$r->debited)->countBy('day');
            $signedOn = $loose->countBy('day');
            $recordsOn = ($records[$id] ?? collect())->countBy('day');
            $extra = 0;
            foreach ($signedOn->keys()->merge($recordsOn->keys())->unique() as $day) {
                $extra += max(0, ($signedOn[$day] ?? 0) - ($bareOn[$day] ?? 0), ($recordsOn[$day] ?? 0) - ($allOn[$day] ?? 0));
            }
            // Debits that neither a lesson row nor a sign-in explains.
            $extra += max(0, $d['ledger_used'] - $lessons->filter(fn ($r) => $r->signed || $r->debited)->count() - $loose->count());
            $used = $d['has_partial'] ? $d['expected_used'] : $d['uncapped_used'];
            $usage[$id] = ['used' => $extra ? max($used, $d['class_session_used'] + $extra) : $used, 'loose' => $extra];
        }

        return $usage;
    }

    /**
     * New lessons that still fit each standalone count contract: bought, minus used, minus the scheduled lessons that
     * already hold one (coming, past and not marked yet, or marked not held). Courses that lessonsLeft() does not govern
     * are absent.
     * One batch of queries for any number of courses.
     *
     * @param iterable<StudentClass> $courses
     * @param Collection<int,ClassSession> $sessions Their lesson rows.
     * @return array<int,int>
     */
    public static function roomForNewLessons(iterable $courses, Collection $sessions, ?int $bought = null): array
    {
        $courses = collect($courses)->keyBy('ID');
        $usage = self::usage($courses->keys()->all());
        $split = self::split($sessions);
        $recorded = $split['recorded']->countBy('StudentClassID');
        LessonNotHeld::flag($sessions);
        $held = $split['unrecorded']->concat($sessions->filter(static fn (ClassSession $s): bool => $s->notHeld === true))->countBy('StudentClassID');
        $room = [];
        foreach ($courses as $id => $course) {
            $count = $bought ?? (int) $course->SessionCount;
            if (isset($usage[$id]) && self::lessonsLeft($course, $count, $usage[$id]) !== null) {
                $room[$id] = max(0, $count - self::occupied(
                    (int) ($recorded[$id] ?? 0) + $usage[$id]['loose'], (int) ($held[$id] ?? 0), $usage[$id]['used'], 0, 1));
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
