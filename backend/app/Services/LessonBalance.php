<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Scopes\OperationalTenantScope;
use App\Models\Student;
use App\Models\StudentClass;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The one place to read how many lessons are bought, used, left, planned and overused (#6612). It computes no balance
 * of its own: a shared plan comes from its ledger (SharedPackagePlanningService); a single contract shows the counters
 * SessionDeductionService stored, with that service's read-only recount beside them in `recounted`. How many contracts
 * disagree is not known yet, so showing the recount instead is a later decision, made in forContracts() only. FIT-23 counts the places that still read or derive these numbers themselves.
 * Read-only; the caller has already limited the ids to the campuses it may see.
 *
 * `overused` comes from the recount; it is null for a contract with part-length lessons, where minutes are the balance and lessons cannot tell.
 *
 * @phpstan-type Balance array{purchased: int, used: int, remaining: ?int, planned: int, overused: ?int}
 */
final class LessonBalance
{
    private const CHUNK = 500;

    public function __construct(private readonly SharedPackagePlanningService $plans)
    {
    }

    /**
     * @param array<int|string> $packageIds
     * @return array<int, Balance> keyed by package id; an id without a plan is left out
     */
    public function forPlans(array $packageIds): array
    {
        $out = [];
        foreach (array_chunk(self::ids($packageIds), self::CHUNK) as $ids) {
            $packages = CoursePackage::query()->whereIn('id', $ids)->get();
            $summaries = $this->plans->summarizeMany($packages);
            foreach ($packages as $package) {
                $summary = $summaries[(int) $package->getKey()];
                $countsLessons = $package->getAttribute('billing_mode') === CoursePackage::BILLING_MODE_SESSION;
                $out[(int) $package->getKey()] = [
                    'purchased' => $summary['purchased_entitlement'],
                    'used' => $summary['actual_consumed'],
                    'remaining' => $summary['remaining_sessions'],
                    'planned' => $summary['future_planned_sessions'],
                    'overused' => $countsLessons ? max(0, $summary['actual_consumed'] - $summary['purchased_entitlement']) : 0,
                ];
            }
        }

        return $out;
    }

    /**
     * Each contract on its own, whatever plan it belongs to; forCourses() is what a screen shows.
     *
     * @param array<int|string> $studentClassIds
     * @return array<int, array{purchased: int, used: int, remaining: ?int, planned: int, overused: ?int, recounted: array{used: int, remaining: ?int}}> keyed by contract id
     */
    public function forContracts(array $studentClassIds): array
    {
        $out = [];
        foreach (array_chunk(self::ids($studentClassIds), self::CHUNK) as $ids) {
            $usage = SessionDeductionService::batchExpectedUsedSessionDiagnostics($ids);
            $courses = StudentClass::query()->whereIn('ID', $ids)->get(['ID', 'ScheduleMode', 'SessionCount', 'UsedSessions', 'RemainingSessions']);
            $planned = ClassSession::query()->whereIn('StudentClassID', $ids)
                ->whereDate('SessionDate', '>=', Carbon::today()->toDateString())
                ->whereIn('Status', SessionStatus::PLANNED_STATUSES) // as summarizeMany() counts a plan
                ->groupBy('StudentClassID')->selectRaw('StudentClassID, COUNT(*) as c')->pluck('c', 'StudentClassID');
            foreach ($courses as $course) {
                $id = (int) $course->ID;
                $purchased = (int) $course->SessionCount;
                $countsLessons = $usage[$id]['is_session_mode'] && $purchased > 0;
                $out[$id] = [
                    'purchased' => $purchased,
                    'used' => (int) $course->UsedSessions,
                    'remaining' => $course->RemainingSessions === null ? null : (int) $course->RemainingSessions,
                    'planned' => (int) ($planned[$id] ?? 0),
                    'overused' => match (true) {
                        !$countsLessons => 0,
                        $usage[$id]['has_partial'] => null,
                        default => max(0, $usage[$id]['uncapped_used'] - $purchased),
                    },
                    // remaining is null for a monthly contract, which buys no lessons to subtract from.
                    'recounted' => [
                        'used' => $usage[$id]['expected_used'],
                        'remaining' => SessionDeductionService::usageBalanceAssessment($course, $usage[$id])['expected_remaining'],
                    ],
                ];
            }
        }

        return $out;
    }

    /**
     * What to show for each contract: its plan's balance when it draws on a lesson-count plan of the same student in the
     * student's own campus (AccountingController's own-package rule), else its own. A link to any other plan is not
     * followed, so a wrong or outdated link never shows or adds a plan the caller may not read; a monthly plan buys no lessons to share. Members of one plan all carry the same
     * balance, so a total takes each `package_id` once.
     *
     * @param array<int|string> $studentClassIds
     * @return array<int, array{package_id: ?int, purchased: int, used: int, remaining: ?int, planned: int, overused: ?int, recounted?: array{used: int, remaining: ?int}}>
     */
    public function forCourses(array $studentClassIds): array
    {
        $packageByCourse = [];
        foreach (array_chunk(self::ids($studentClassIds), self::CHUNK) as $ids) {
            $courses = StudentClass::query()->whereIn('ID', $ids)->get(['ID', 'StudentID', 'PackageID']);
            // The parent portal also serves the test campus, whose students the scope hides.
            $campusByStudent = Student::withoutGlobalScope(OperationalTenantScope::class)->whereIn('id', self::ids($courses->pluck('StudentID')->all()))->pluck('CampusID', 'id');
            $plansById = CoursePackage::query()->whereIn('id', self::ids($courses->pluck('PackageID')->all()))
                ->where('billing_mode', CoursePackage::BILLING_MODE_SESSION)->get(['id', 'student_id', 'campus_id'])->keyBy('id');
            foreach ($courses as $course) {
                $plan = $plansById->get((int) $course->getAttribute('PackageID'));
                $campusId = $campusByStudent[(int) $course->StudentID] ?? null;
                $own = $plan !== null && $plan->isOwnedBy((int) $course->StudentID, $campusId === null ? null : (int) $campusId);
                $packageByCourse[(int) $course->ID] = $own ? (int) $plan->getKey() : null;
            }
        }
        $plans = $this->forPlans(array_values($packageByCourse));
        $own = $this->forContracts(array_keys(array_filter($packageByCourse, static fn (?int $id): bool => $id === null)));

        $out = [];
        foreach ($packageByCourse as $id => $packageId) {
            $balance = $packageId !== null ? ($plans[$packageId] ?? null) : ($own[$id] ?? null);
            if ($balance !== null) {
                $out[$id] = ['package_id' => $packageId] + $balance;
            }
        }

        return $out;
    }

    /**
     * The course's own locked counts for a transactional correction, never
     * the plan total. An unknown counter cannot authorize a return or undo.
     * @return array{used:int,remaining:int}|null
     */
    public static function lockedContractCounts(int $courseId): ?array
    {
        return self::contractCounts(self::stored([$courseId], []), $courseId);
    }

    /**
     * The same counts out of a stored() snapshot.
     * @param array{StudentClass: array<int, array<string, mixed>>, course_packages: array<int, array<string, mixed>>} $stored
     * @return array{used:int,remaining:int}|null
     */
    public static function contractCounts(array $stored, int $courseId): ?array
    {
        $row = $stored['StudentClass'][$courseId] ?? null;
        if (!isset($row['UsedSessions'], $row['RemainingSessions'])) {
            return null;
        }

        return ['used' => (int) $row['UsedSessions'], 'remaining' => (int) $row['RemainingSessions']];
    }

    /**
     * The plan's own locked counts, and whether they are what its ledger gives. A correction must not start from a plan
     * whose counts already differ: recounting would hide that difference.
     * @return array{used:int,remaining:int,matches_ledger:bool}
     */
    public static function lockedPlanCounts(CoursePackage $plan): array
    {
        $row = self::stored([], [(int) $plan->getKey()])['course_packages'][(int) $plan->getKey()] ?? [];
        [$used, $remaining] = [(int) ($row['used_sessions'] ?? -1), (int) ($row['remaining_sessions'] ?? -1)];
        $left = $plan->computeRemainingFromLedger(true);

        return ['used' => $used, 'remaining' => $remaining,
            'matches_ledger' => $remaining === $left && $used === max(0, (int) $plan->getAttribute('total_sessions') - $left)];
    }

    /**
     * The counters exactly as stored, for an undo that must return the very numbers (#6665); not for showing. Locking reads.
     *
     * @param array<int|string> $studentClassIds
     * @param array<int|string> $packageIds
     * @return array{StudentClass: array<int, array<string, mixed>>, course_packages: array<int, array<string, mixed>>} columns by id, by table
     */
    public static function stored(array $studentClassIds, array $packageIds): array
    {
        $out = ['StudentClass' => [], 'course_packages' => []];
        foreach (DB::table('StudentClass')->whereIn('ID', self::ids($studentClassIds))->orderBy('ID')->sharedLock()
            ->get(['ID', 'UsedSessions', 'RemainingSessions', 'RemainingMinutes', 'PurchasedMinutes']) as $row) {
            $out['StudentClass'][(int) $row->ID] = array_diff_key((array) $row, ['ID' => 0]);
        }
        foreach (DB::table('course_packages')->whereIn('id', self::ids($packageIds))->orderBy('id')->sharedLock()->get(['id', 'used_sessions', 'remaining_sessions']) as $row) {
            $out['course_packages'][(int) $row->id] = array_diff_key((array) $row, ['id' => 0]);
        }

        return $out;
    }

    /** @param array<int|string|null> $ids @return list<int> */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }
}
