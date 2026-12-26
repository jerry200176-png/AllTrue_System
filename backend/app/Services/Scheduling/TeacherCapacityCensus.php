<?php

namespace App\Services\Scheduling;

use App\Models\StudentClass;
use App\Models\TrialHold;
use App\Services\ScheduleGuardService;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * #6590. Observe tomorrow's concrete teacher load. Raw rows only find candidates, never decide a clash.
 * Resolve exceptions, released seats, holds and same-site teaching through the booking guard. No people or
 * lesson IDs leave this class. A partial read must never turn into an all-clear.
 */
final class TeacherCapacityCensus
{
    private const MAX_ROWS = 4096;
    private const MAX_SITE_READS = 128;
    private const MAX_ENTRIES = 80;

    public function __construct(private ScheduleGuardService $guard) {}

    /** @return array{checked:int,mismatch_count:int,unevaluated:int,truncated:bool} */
    public function run(): array
    {
        $date = CarbonImmutable::now('Asia/Taipei')->addDay()->toDateString();
        $out = ['checked' => 0, 'mismatch_count' => 0, 'unevaluated' => 0, 'truncated' => false];
        $candidates = [];
        $total = 0;
        foreach ($this->seeds($date) as $row) {
            if (++$total > self::MAX_ROWS) {
                $out['truncated'] = true;
                return $out;
            }
            $teacher = (int) $row->teacher;
            $campus = (int) $row->campus;
            $start = self::time($row->begins);
            $end = self::time($row->ends);
            if ($teacher <= 0 || $campus <= 0 || !$start || !$end || $start >= $end) {
                $out['unevaluated']++;
                continue;
            }
            $candidates[$teacher][] = [$start, $end, $campus];
        }
        $remaining = self::MAX_SITE_READS;
        ksort($candidates);
        foreach ($candidates as $teacher => $rows) {
            sort($rows);
            $lastEnd = '';
            $possible = false;
            $sites = [];
            foreach ($rows as [$start, $end, $campus]) {
                $possible = $possible || $start < $lastEnd;
                $lastEnd = max($lastEnd, $end);
                $ids = TeachingCampus::sameSiteIds($campus);
                $sites[implode(',', $ids)] = $ids;
            }
            if (!$possible) continue;
            if (count($sites) > $remaining) {
                $out['truncated'] = true;
                break;
            }
            $remaining -= count($sites);
            $result = $this->check($teacher, $date, array_values($sites));
            if ($result === null) {
                $out['unevaluated']++;
                continue;
            }
            $out['checked']++;
            if ($result) $out['mismatch_count']++;
        }

        return $out;
    }

    /** @return \Generator<int,object> */
    private function seeds(string $date): \Generator
    {
        $campus = StudentClass::teachingCampusSql();
        $lessons = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->where('cs.SessionDate', '>=', $date)
            ->where('cs.SessionDate', '<', CarbonImmutable::parse($date)->addDay()->toDateString())
            ->where('sc.Stop', 0)->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses());
        $queries = [
            (clone $lessons)->selectRaw("sc.TeacherID teacher, $campus campus, cs.StartTime begins, cs.EndTime ends"),
            // A makeup occurrence may be taught by the teacher on its evaluation.
            (clone $lessons)->join('LearningRecord as lr', 'lr.ClassSessionID', '=', 'cs.id')
                ->whereNull('lr.VoidedAt')->where('lr.TeacherID', '>', 0)
                ->whereColumn('lr.TeacherID', '<>', 'sc.TeacherID')
                ->selectRaw("lr.TeacherID teacher, $campus campus, cs.StartTime begins, cs.EndTime ends"),
            DB::table('schedules as s')->leftJoin('StudentClass as sc', 'sc.ID', '=', 's.student_course_id')
                ->where('s.schedule_date', $date)->where('s.status', 'scheduled')
                ->selectRaw('s.teacher_id teacher, COALESCE(sc.teaching_campus_id, s.branch_id) campus, s.start_time begins, s.end_time ends'),
            DB::table('trial_holds')->where('hold_date', $date)->where('status', TrialHold::HELD)
                ->selectRaw('teacher_id teacher, campus_id campus, start_time begins, end_time ends'),
        ];
        $limit = self::MAX_ROWS + 1;
        foreach ($queries as $query) {
            $rows = $query->limit($limit)->get();
            yield from $rows;
            $limit -= count($rows);
        }
    }

    private static function time(?string $value): ?string
    {
        return preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/D', trim((string) $value), $m)
            ? sprintf('%02d:%02d', $m[1], $m[2]) : null;
    }

    /** @param list<list<int>> $sites */
    private function check(int $teacher, string $date, array $sites): ?bool
    {
        $entries = [];
        $seen = [];
        foreach ($sites as $ids) {
            // Overlapping but different same-site configurations cannot safely be joined.
            if (array_intersect($seen, $ids) || TeachingCampus::sameSiteIds($ids[0]) !== $ids) return null;
            $seen = array_merge($seen, $ids);
            $raw = $this->guard->buildTeacherDateOccupancyEntries($teacher, $ids[0], $date);
            if (count($entries) + count($raw) > self::MAX_ENTRIES) return null;
            foreach ($this->guard->prepareTeacherCapacityContext([$date => $raw], null)['entries_by_date'][$date] as $entry) {
                if ($entry['end_time'] <= $entry['start_time']) return null;
                $entries[] = $entry + ['site' => $ids[0]];
            }
        }

        // Only a start can increase simultaneous occupancy. Adjacent lessons share no seat.
        foreach (array_unique(array_column($entries, 'start_time')) as $time) {
            $present = [];
            $site = null;
            foreach ($entries as $entry) {
                if ($entry['start_time'] > $time || $entry['end_time'] <= $time) continue;
                if ($site !== null && $site !== $entry['site']) return true;
                $site = $entry['site'];
                $student = (int) $entry['student_id'];
                $key = $student > 0 ? $student : $entry['source'] . ':' . $entry['source_id'];
                if (isset($present[$key]) && $present[$key]['class_type'] !== $entry['class_type']) return null;
                $present[$key] = $entry;
            }
            if (count($present) > 1 && !$this->canFit($present, [], $time)) return true;
        }

        return false;
    }

    /**
     * Booking rules are directional (a trial may join a private lesson). Flag only loads impossible
     * in every insertion order. At most three regular seats plus one trial, so at most 4! paths.
     * @param array<int|string,array<string,mixed>> $waiting
     * @param list<array<string,mixed>> $booked
     */
    private function canFit(array $waiting, array $booked, string $start): bool
    {
        if (!$waiting) return true;
        if (count($waiting) > ScheduleGuardService::TEACHER_SLOT_ABSOLUTE_MAX + 1) return false;
        $slot = ['start_time' => $start, 'end_time' => min(array_column([...array_values($waiting), ...$booked], 'end_time'))];
        foreach ($waiting as $key => $entry) {
            $decision = $this->guard->teacherCapacityDecision($entry['class_type'], $slot, $booked, $entry['trial_target_class_type'] ?? null);
            if (!$decision['allowed']) continue;
            $rest = $waiting;
            unset($rest[$key]);
            if ($this->canFit($rest, [...$booked, $entry], $start)) return true;
        }

        return false;
    }
}
