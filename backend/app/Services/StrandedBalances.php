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
 * @phpstan-type StrandedRow array{student_class_id: int, student_class_ids: list<int>, package_id: ?int, student_id: int, student_name: string, subject_id: int, rate: float, remaining: ?int, last_attended_date: ?string, days_since_last_attended: ?int}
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
        foreach ($courses as $course) {
            $balance = $balances[(int) $course->id] ?? null;
            if ($balance === null || $balance['remaining'] === 0 || self::usedUpByRecords($balance)) {
                continue;
            }
            $key = $balance['package_id'] !== null ? 'plan' . $balance['package_id'] : 'course' . $course->id;
            $groups[$key] ??= ['course' => $course, 'balance' => $balance, 'members' => [(int) $course->id]];
        }

        $planIds = array_values(array_filter(array_map(static fn (array $g): ?int => $g['balance']['package_id'], $groups)));
        $members = [];
        $planned = [];
        foreach (array_chunk($planIds, self::CHUNK) as $ids) {
            foreach (StudentClass::query()->whereIn('PackageID', $ids)->orderBy('ID')->get(['ID', 'PackageID', 'StudentID']) as $member) {
                $members[(int) $member->PackageID][(int) $member->StudentID][] = (int) $member->ID;
            }
            $planned += DB::table('StudentClass as sc')->whereIn('sc.PackageID', $ids)
                ->where(static fn ($w) => $w->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
                ->whereExists(static fn ($e) => self::futureLesson($e))
                ->pluck('sc.PackageID', 'sc.PackageID')->all();
        }
        foreach ($groups as $key => $group) {
            $planId = $group['balance']['package_id'];
            if ($planId === null) {
                continue;
            }
            if (isset($planned[$planId])) {
                unset($groups[$key]);
                continue;
            }
            $groups[$key]['members'] = $members[$planId][(int) $group['course']->student_id] ?? $group['members'];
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
            ];
        }

        return $out;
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
     * A single contract whose whole-lesson records already used everything bought: its stored counter drifted, which the
     * data-quality card reports. `overused` is null for part-length lessons, where minutes are the balance.
     *
     * @param array<string, mixed> $balance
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
