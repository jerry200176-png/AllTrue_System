<?php

namespace App\Services\Scheduling;

use App\Models\StudentClass;
use App\Services\LessonBalance;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * #6576: open standalone count contracts with no lessons left that still hold a scheduled lesson from today on. Such a
 * lesson keeps the student's next contract out of the slot. Used up = by the usage evidence, or by the stored counters:
 * the stored ones alone can lag behind, which is how the lesson got planned. Read-only; counts only.
 */
final class ContractScheduleUsedUpCensus
{
    public function __construct(private readonly LessonBalance $balances)
    {
    }

    /** @return array{mismatch_count:int, unevaluated:int, truncated:bool, counter_behind:int} */
    public function run(): array
    {
        $today = Carbon::today()->toDateString();
        $found = $behind = 0;
        StudentClass::query()->where('ScheduleMode', 'count')->where('SessionCount', '>', 0)
            ->where(fn ($q) => $q->whereNull('PackageID')->orWhere('PackageID', '<=', 0))
            ->where(fn ($q) => $q->whereNull('Stop')->orWhere('Stop', 0))
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('ClassSession as cs')->whereColumn('cs.StudentClassID', 'StudentClass.ID')
                ->whereRaw("LOWER(cs.Status) = 'scheduled'")->where('cs.SessionDate', '>=', $today))
            ->select(['ID', 'ScheduleMode', 'PackageID', 'SessionCount'])
            ->chunkById(500, function ($courses) use (&$found, &$behind): void {
                $ids = $courses->pluck('ID')->all();
                $usage = ContractScheduleQuota::usage($ids);
                $counters = $this->balances->forContracts($ids); // `used` and `remaining` are the stored counters
                foreach ($courses as $course) {
                    $kept = $counters[(int) $course->ID] ?? null;
                    $stored = $kept !== null && $kept['used'] >= $kept['purchased'] && (int) $kept['remaining'] <= 0;
                    $actual = ContractScheduleQuota::lessonsLeft($course, (int) $course->SessionCount, $usage[(int) $course->ID] ?? null) === 0;
                    $found += $stored || $actual ? 1 : 0;
                    $behind += $actual && !$stored ? 1 : 0;
                }
            }, 'ID');

        return ['mismatch_count' => $found, 'unevaluated' => 0, 'truncated' => false, 'counter_behind' => $behind];
    }
}
