<?php

namespace App\Services\Scheduling;

use App\Models\StudentClass;
use App\Services\LessonBalance;
use App\Services\SessionDeductionMismatches;
use App\Services\StrandedBalances;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * #6576: open count contracts, or shared lesson-count plans, with no lessons left that still hold a scheduled lesson from
 * today on. Such a lesson keeps the student's next contract out of the slot. A standalone contract is used up by the usage
 * evidence or by the stored counters: the stored ones alone can lag behind, which is how the lesson got planned. A plan is
 * judged by its own balance, never by a member's counters (#6627). The one definition behind the nightly count (run) and
 * GET admin/data-checks (rows). Read-only.
 *
 * @phpstan-type UsedUpRow array{student_class_id: int, student_class_ids: list<int>, package_id: ?int, student_id: int, class_session_ids: list<int>, counter_behind: bool}
 */
final class ContractScheduleUsedUpCensus
{
    private const CHUNK = 500;

    public function __construct(private readonly LessonBalance $balances)
    {
    }

    /** @return array{mismatch_count:int, unevaluated:int, truncated:bool, counter_behind:int, shared_plans:int} */
    public function run(): array
    {
        $rows = $this->rows();

        return [
            'mismatch_count' => count($rows), 'unevaluated' => 0, 'truncated' => false,
            'counter_behind' => count(array_filter(array_column($rows, 'counter_behind'))),
            'shared_plans' => count(array_filter(array_column($rows, 'package_id'))),
        ];
    }

    /**
     * One row per standalone contract and one per plan. For one campus, usage evidence tied to another student is not
     * used, because the answer would tell that student's state. A plan of another student or campus, or one that another
     * student's contract links to, has no balance to judge by and is left out.
     *
     * @return list<UsedUpRow>
     */
    public function rows(?int $campusId = null): array
    {
        $rows = [];
        $foreign = $campusId === null ? [] : SessionDeductionMismatches::foreignEvidence($campusId)['contracts'];
        StudentClass::query()->where('ScheduleMode', 'count')
            ->where(fn ($q) => $q->where('SessionCount', '>', 0)->orWhere('PackageID', '>', 0))
            ->where(fn ($q) => $q->whereNull('Stop')->orWhere('Stop', 0))
            ->when($campusId !== null, fn ($q) => $q->whereIn('StudentID', DB::table('Student')->where('CampusID', $campusId)->select('id')))
            ->whereExists(fn ($q) => self::upcoming($q->select(DB::raw(1))->from('ClassSession as cs')->whereColumn('cs.StudentClassID', 'StudentClass.ID')))
            ->select(['ID', 'StudentID', 'ScheduleMode', 'PackageID', 'SessionCount'])
            ->chunkById(self::CHUNK, function ($courses) use (&$rows, $foreign): void {
                [$members, $single] = $courses->partition(static fn (StudentClass $c): bool => (int) $c->PackageID > 0);
                $usage = ContractScheduleQuota::usage($single->pluck('ID')->all());
                $stored = $this->balances->forContracts($single->pluck('ID')->all()); // the stored counters, read in the one place (#6612)
                foreach ($single as $course) {
                    $id = (int) $course->ID;
                    $byCounter = $stored[$id]['used'] >= $stored[$id]['purchased'] && (int) $stored[$id]['remaining'] <= 0;
                    $byRecords = !isset($foreign[$id]) && ContractScheduleQuota::lessonsLeft($course, (int) $course->SessionCount, $usage[$id] ?? null) === 0;
                    if ($byCounter || $byRecords) {
                        $rows["course{$id}"] = self::row($course, null, !$byCounter);
                    }
                }
                $plans = $this->balances->forCourses($members->pluck('ID')->all());
                $mixed = StrandedBalances::mixedPlans(array_values(array_unique($members->map(static fn (StudentClass $c): int => (int) $c->PackageID)->all())));
                foreach ($members as $course) {
                    $plan = $plans[(int) $course->ID] ?? null;
                    // No package_id: the link is not to this student's own lesson-count plan.
                    if ($plan === null || $plan['package_id'] === null || isset($mixed[$plan['package_id']]) || $plan['purchased'] <= 0 || $plan['remaining'] !== 0) {
                        continue;
                    }
                    $key = "plan{$plan['package_id']}";
                    if (isset($rows[$key])) {
                        $rows[$key]['student_class_ids'][] = (int) $course->ID;
                    } else {
                        $rows[$key] = self::row($course, $plan['package_id'], false);
                    }
                }
            }, 'ID');

        return self::withLessons(array_values($rows));
    }

    /** @return UsedUpRow */
    private static function row(StudentClass $course, ?int $planId, bool $counterBehind): array
    {
        return ['student_class_id' => (int) $course->ID, 'student_class_ids' => [(int) $course->ID], 'package_id' => $planId,
            'student_id' => (int) $course->StudentID, 'class_session_ids' => [], 'counter_behind' => $counterBehind];
    }

    /**
     * @param list<UsedUpRow> $rows
     * @return list<UsedUpRow>
     */
    private static function withLessons(array $rows): array
    {
        $lessons = [];
        foreach (array_chunk(array_merge([], ...array_column($rows, 'student_class_ids')), self::CHUNK) as $ids) {
            $found = self::upcoming(DB::table('ClassSession as cs')->whereIn('cs.StudentClassID', $ids))->orderBy('cs.id')->get(['cs.id', 'cs.StudentClassID']);
            foreach ($found as $lesson) {
                $lessons[(int) $lesson->StudentClassID][] = (int) $lesson->id;
            }
        }
        foreach ($rows as $i => $row) {
            foreach ($row['student_class_ids'] as $id) {
                array_push($rows[$i]['class_session_ids'], ...($lessons[$id] ?? []));
            }
        }

        return $rows;
    }

    /** A lesson still planned from today on; `$query` reads ClassSession as `cs`. */
    private static function upcoming(Builder $query): Builder
    {
        return $query->whereRaw("LOWER(cs.Status) = 'scheduled'")->where('cs.SessionDate', '>=', Carbon::today()->toDateString());
    }
}
