<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\StudentClass;
use App\Services\ClassSessionMaterializationService;
use App\Services\SessionDeductionService;
use App\Services\SharedPackagePlanningService;
use Carbon\Carbon;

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
}
