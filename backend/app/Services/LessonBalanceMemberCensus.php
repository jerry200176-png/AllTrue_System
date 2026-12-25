<?php

namespace App\Services;

use App\Models\StudentClass;

/**
 * #6612 step 5: active members of a shared lesson-count plan whose own stored lessons left differ from the plan's. A member
 * has no balance of its own (LessonBalance::forCourses decides who is one), so its column should be empty or a copy of the
 * plan's; any other number misleads a screen that reads the column directly. An empty column misleads nobody: `empty`, not
 * a difference and not 0. Read-only; counts only.
 */
final class LessonBalanceMemberCensus
{
    public function __construct(private readonly LessonBalance $balances)
    {
    }

    /** @return array{mismatch_count:int, unevaluated:int, truncated:bool, checked:int, empty:int, same_as_plan:int} */
    public function run(): array
    {
        $checked = $unknown = $empty = $same = $differs = 0;
        StudentClass::query()->where('PackageID', '>', 0)
            ->where(fn ($q) => $q->whereNull('Stop')->orWhere('Stop', 0))
            ->select('ID')
            ->chunkById(500, function ($courses) use (&$checked, &$unknown, &$empty, &$same, &$differs): void {
                $members = array_filter($this->balances->forCourses($courses->pluck('ID')->all()), static fn (array $b): bool => $b['package_id'] !== null);
                $stored = $this->balances->forContracts(array_keys($members)); // the columns as they are, whatever plan the contract is in
                foreach ($members as $id => $plan) {
                    $checked++;
                    $own = $stored[$id]['remaining'] ?? null;
                    match (true) {
                        $own === null => $empty++,
                        $plan['remaining'] === null => $unknown++,
                        $own === $plan['remaining'] => $same++,
                        default => $differs++,
                    };
                }
            }, 'ID');

        return ['mismatch_count' => $differs, 'unevaluated' => $unknown, 'truncated' => false,
            'checked' => $checked, 'empty' => $empty, 'same_as_plan' => $same];
    }
}
