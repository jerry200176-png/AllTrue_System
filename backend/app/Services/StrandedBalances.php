<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Support\AppClockSql;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lessons left with no lesson planned from today on (#6627): the one definition behind the director's list
 * (BusinessDigestService) and GET admin/data-checks. The balance comes from LessonBalance, so members of a shared plan
 * are one row carrying the plan's balance, and a lesson planned for any running member means the plan is not stranded.
 * It says nothing about whether the money was received. Read-only.
 *
 * @phpstan-type StrandedRow array{student_class_id: int, student_class_ids: list<int>, package_id: ?int, student_id: int, student_name: string, subject_id: int, rate: float, remaining: ?int, last_attended_date: ?string, days_since_last_attended: ?int, balance_unsure: bool}
 */
final class StrandedBalances
{
    public const STILL_ATTENDING_DAYS = 30;

    private const CHUNK = 500;

    public function __construct(private readonly LessonBalance $balances)
    {
    }

    /**
     * `no_future` is what someone should look at. `still_attending` is a plan where any member attended in the last
     * STILL_ATTENDING_DAYS days: information, not a problem. `remaining` is null when the balance is unknown, never 0.
     *
     * @return array{no_future: list<StrandedRow>, still_attending: list<StrandedRow>}
     */
    public function rows(?int $campusId): array
    {
        $courses = DB::table('StudentClass as sc')->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->where(static fn ($w) => $w->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->where('sc.ScheduleMode', 'count')
            ->whereRaw("LOWER(TRIM(COALESCE(sc.ClassType, ''))) <> ?", ['tutoring'])
            ->whereNotExists(static fn ($e) => self::futureLesson($e))
            ->when($campusId !== null && $campusId > 0, static fn ($q) => $q->where('s.CampusID', $campusId))
            ->orderBy('sc.ID')
            ->get(['sc.ID as id', 'sc.StudentID as student_id', 's.name as student_name', 'sc.SubjectID as subject_id', 'sc.Rate as rate']);

        $groups = [];
        $balances = $this->balances->forCourses($courses->pluck('id')->all());
        $foreign = SessionDeductionMismatches::foreignEvidence($campusId)['contracts'];
        foreach ($courses as $course) {
            $balance = $balances[(int) $course->id] ?? null;
            // The recount of a contract with another student's evidence moves with that student's lesson: not used.
            if ($balance === null || ($balance['remaining'] === 0 && $balance['package_id'] === null)
                || (!isset($foreign[(int) $course->id]) && self::usedUpByRecords($balance))) {
                continue;
            }
            $key = $balance['package_id'] !== null ? 'plan' . $balance['package_id'] : 'course' . $course->id;
            $groups[$key] ??= ['course' => $course, 'balance' => $balance, 'members' => [(int) $course->id]];
        }

        $planIds = array_values(array_filter(array_map(static fn (array $g): ?int => $g['balance']['package_id'], $groups)));
        $members = $planned = $mixed = [];
        foreach (array_chunk($planIds, self::CHUNK) as $ids) {
            foreach (StudentClass::query()->whereIn('PackageID', $ids)->orderBy('ID')->get(['ID', 'PackageID', 'StudentID']) as $member) {
                $members[(int) $member->PackageID][(int) $member->StudentID][] = (int) $member->ID;
            }
            $mixed += self::mixedPlans($ids);
            // Only the plan's own student: a stale link from someone else's contract must not hide the plan.
            $planned += DB::table('StudentClass as sc')->join('course_packages as cp', 'cp.id', '=', 'sc.PackageID')
                ->whereColumn('cp.student_id', 'sc.StudentID')->whereIn('cp.id', $ids)
                ->where(static fn ($w) => $w->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
                ->whereExists(static fn ($e) => self::futureLesson($e))
                ->pluck('cp.id', 'cp.id')->all();
        }
        foreach ($groups as $key => $group) {
            $planId = $group['balance']['package_id'];
            // A mixed plan's 0 may be someone else's debits: unknown, so the row stays.
            if ($planId !== null && (isset($planned[$planId]) || ($group['balance']['remaining'] === 0 && !isset($mixed[$planId])))) {
                unset($groups[$key]);
            } elseif ($planId !== null) {
                $groups[$key]['members'] = $members[$planId][(int) $group['course']->student_id] ?? $group['members'];
            }
        }

        $lastAttended = self::lastAttended(array_merge([], ...array_column($groups, 'members')));
        $out = ['no_future' => [], 'still_attending' => []];
        foreach ($groups as ['course' => $course, 'balance' => $balance, 'members' => $ids]) {
            $last = max(array_map(static fn (int $id): string => $lastAttended[$id] ?? '', $ids)) ?: null;
            $days = $last === null ? null : (int) Carbon::parse($last)->startOfDay()->diffInDays(Carbon::today(), true);
            $attending = $balance['package_id'] !== null && $days !== null && $days <= self::STILL_ATTENDING_DAYS;
            $out[$attending ? 'still_attending' : 'no_future'][] = [
                'student_class_id' => (int) $course->id,
                'student_class_ids' => $ids,
                'package_id' => $balance['package_id'],
                'student_id' => (int) $course->student_id,
                'student_name' => (string) $course->student_name,
                'subject_id' => (int) $course->subject_id,
                'rate' => (float) ($course->rate ?? 0),
                'remaining' => $balance['remaining'],
                'last_attended_date' => $last,
                'days_since_last_attended' => $days,
                'balance_unsure' => $balance['package_id'] === null ? isset($foreign[(int) $course->id]) : isset($mixed[$balance['package_id']]),
            ];
        }

        return $out;
    }

    /**
     * Plans that a contract of another student links to or was debited on: their totals are not one student's.
     * @param list<int> $planIds
     * @return array<int, int> plan id by plan id
     */
    public static function mixedPlans(array $planIds): array
    {
        $foreign = static fn ($q) => $q->whereColumn('sc.StudentID', '<>', 'cp.student_id');

        return DB::table('course_packages as cp')->whereIn('cp.id', $planIds)->where(static fn ($w) => $w
            ->whereExists(static fn ($q) => $foreign($q->select(DB::raw(1))->from('StudentClass as sc')->whereColumn('sc.PackageID', 'cp.id')))
            ->orWhereExists(static fn ($q) => $foreign($q->select(DB::raw(1))->from('package_session_ledger as l')
                ->join('StudentClass as sc', 'sc.ID', '=', 'l.student_class_id')->whereColumn('l.package_id', 'cp.id'))))
            ->pluck('cp.id', 'cp.id')->all();
    }

    /**
     * @param list<int> $studentClassIds
     * @return array<int, string> date of the last held lesson up to today, by contract; never attended = no entry
     */
    public static function lastAttended(array $studentClassIds): array
    {
        $out = [];
        foreach (array_chunk($studentClassIds, self::CHUNK) as $ids) {
            $out += ClassSession::query()->whereIn('StudentClassID', $ids)->whereIn('Status', ClassSession::HELD_STATUSES)
                ->whereDate('SessionDate', '<=', Carbon::today()->toDateString())->groupBy('StudentClassID')
                ->selectRaw('StudentClassID, MAX(SessionDate) as d')->pluck('d', 'StudentClassID')
                ->map(static fn ($date): string => substr((string) $date, 0, 10))->all();
        }

        return $out;
    }

    /**
     * A single contract whose whole-lesson records used everything bought: its counter drifted, which another card reports.
     * @param array<string, mixed> $balance `overused` is null for part-length lessons, where minutes are the balance
     */
    private static function usedUpByRecords(array $balance): bool
    {
        return isset($balance['recounted']) && $balance['overused'] !== null
            && $balance['purchased'] > 0 && $balance['recounted']['used'] >= $balance['purchased'];
    }

    /** @param \Illuminate\Database\Query\Builder $exists */
    private static function futureLesson($exists): void
    {
        $exists->select(DB::raw(1))->from('ClassSession as cs')->whereColumn('cs.StudentClassID', 'sc.ID')
            ->whereRaw(...AppClockSql::bind('cs.SessionDate >= :app_today'))
            ->whereRaw("LOWER(cs.Status) NOT IN ('cancelled','voided')");
    }
}
