<?php

namespace App\Services;

use App\Models\StudentClass;

/**
 * #6612 step 5: active lesson-count contracts outside a shared plan whose stored lessons left differ from the recount.
 * Both numbers come from LessonBalance; a contract it reads as a plan member belongs to LessonBalanceMemberCensus.
 * An empty stored number is unknown, not 0 and not a difference: `unevaluated`. Read-only; counts only.
 */
final class LessonBalanceSingleCensus
{
    public function __construct(private readonly LessonBalance $balances)
    {
    }

    /** @return array{mismatch_count:int, unevaluated:int, truncated:bool, checked:int, stored_above:int, stored_below:int} */
    public function run(): array
    {
        $checked = $unknown = $above = $below = 0;
        StudentClass::query()->where('ScheduleMode', 'count')->where('SessionCount', '>', 0)
            ->where(fn ($q) => $q->whereNull('Stop')->orWhere('Stop', 0))
            ->select('ID')
            ->chunkById(500, function ($courses) use (&$checked, &$unknown, &$above, &$below): void {
                foreach ($this->balances->forCourses($courses->pluck('ID')->all()) as $balance) {
                    if ($balance['package_id'] !== null) {
                        continue;
                    }
                    $checked++;
                    $stored = $balance['remaining'];
                    $recount = $balance['recounted']['remaining'] ?? null;
                    if ($stored === null || $recount === null) {
                        $unknown++;
                        continue;
                    }
                    $above += $stored > $recount ? 1 : 0;
                    $below += $stored < $recount ? 1 : 0;
                }
            }, 'ID');

        return ['mismatch_count' => $above + $below, 'unevaluated' => $unknown, 'truncated' => false,
            'checked' => $checked, 'stored_above' => $above, 'stored_below' => $below];
    }
}
