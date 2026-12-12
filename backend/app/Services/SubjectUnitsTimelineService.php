<?php

namespace App\Services;

use App\Support\AttendanceStatus;
use App\Support\LessonHours;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read model for the subject-units workspace.
 *
 * The source order is deliberately the same as the payroll subject-unit
 * calculation: approved learning records are authoritative for regular
 * lessons; attendance is the fallback for sessions without a learning record;
 * tutoring/trial is read from attended attendance/session facts. A session is
 * represented at most once in a category, so a record and its attendance row
 * cannot inflate the daily result.
 */
final class SubjectUnitsTimelineService
{
    private const LEAVE_SESSION_STATUSES = [
        'cancelled', 'voided', 'leave', 'leave_adjusted', 'leave_requested', 'excused',
    ];

    /**
     * @return array{entries: list<array<string,mixed>>, days: list<array<string,mixed>>, totals: array<string,mixed>, teacher_contributions: list<array<string,mixed>>}
     */
    public function build(Carbon $start, Carbon $end, array $campusIds, ?int $teacherId = null): array
    {
        $entries = [];
        $coveredRegularSessions = [];
        $blockedRegularSessions = [];
        $subjectIds = [];

        // in-app #488: courses with a lesson in range scheduled to someone other than the contract teacher. Only their
        // lessons are re-resolved (one batched lookup, #6142); every other lesson keeps its recorded / contract teacher.
        $substituted = DB::table('schedules as sch')->join('StudentClass as sc', 'sc.ID', '=', 'sch.student_course_id')
            ->whereBetween('sch.schedule_date', [$start->toDateString(), $end->toDateString()])
            ->whereNotNull('sch.teacher_id')->whereColumn('sch.teacher_id', '<>', 'sc.TeacherID')
            ->distinct()->pluck('sch.student_course_id')->map(fn ($id) => (int) $id)->flip()->all();
        $mine = fn ($q, string $recorded) => $q->where(fn ($w) => $w->where($recorded, $teacherId)->orWhereIn('sc.ID', array_keys($substituted)));

        $learningRecords = DB::table('LearningRecord as lr')
            ->join('StudentClass as sc', 'sc.ID', '=', 'lr.StudentClassID')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->leftJoin('ClassSession as cs', 'cs.id', '=', 'lr.ClassSessionID')
            ->where('lr.Status', 'approved')
            ->whereNull('lr.VoidedAt')
            ->whereBetween('lr.SessionDate', [$start->toDateString(), $end->toDateString()])
            ->whereNotIn('sc.ClassType', ['trial', 'tutoring'])
            ->when($campusIds !== [], fn ($q) => $q->whereIn('s.CampusID', $campusIds))
            ->select([
                'lr.id as record_id', 'lr.ClassSessionID as class_session_id', 'sc.ID as course_id', 'sc.TeacherID as contract_teacher_id',
                'lr.TeacherID as teacher_id', 'lr.SessionDate as event_date',
                'lr.StartTime as start_time', 'lr.EndTime as end_time',
                'sc.ClassType as class_type', 'sc.SessionDuration as session_duration',
                'sc.week1', 'sc.week2', 'sc.week3', 'sc.week4', 'sc.week5', 'sc.week6',
                'sc.duration1', 'sc.duration2', 'sc.duration3', 'sc.duration4', 'sc.duration5', 'sc.duration6',
                'sc.SubjectID as course_subject_id', 'cs.SubjectID as session_subject_id',
                'cs.IsContractException as one_off', 'cs.StartTime as session_start', 'cs.EndTime as session_end',
                's.CampusID as campus_id', 's.name as student_name',
            ]);

        if (Schema::hasColumn('LearningRecord', 'ExcludeFromSubjectCount')) {
            $learningRecords->addSelect('lr.ExcludeFromSubjectCount as excluded_from_subject_count');
        }

        // Every record marks its session covered before the viewer filter, so attendance never re-counts it for someone else.
        foreach ($this->taughtBy($learningRecords->get(), null, $substituted) as $row) {
            $sessionId = (int) ($row->class_session_id ?? 0);
            if ($sessionId > 0) {
                $coveredRegularSessions[$sessionId] = true;
                if ((bool) ($row->excluded_from_subject_count ?? false)) {
                    $blockedRegularSessions[$sessionId] = true;
                    continue;
                }
            } elseif ((bool) ($row->excluded_from_subject_count ?? false)) {
                continue;
            }
            if ($teacherId !== null && (int) $row->teacher_id !== $teacherId) {
                continue;
            }

            $subjectId = (int) ($row->session_subject_id ?: $row->course_subject_id ?: 0);
            $subjectIds[$subjectId] = true;
            $this->addEntry($entries, $row, 'regular', $this->regularWeight($row->class_type), $subjectId);
        }

        $attendanceBase = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->join('StudentSingIn as si', 'si.ClassSessionID', '=', 'cs.id')
            ->whereBetween('cs.SessionDate', [$start->toDateString(), $end->toDateString()])
            ->whereNull('si.VoidedAt')
            ->whereNotIn('cs.Status', self::LEAVE_SESSION_STATUSES)
            ->when($campusIds !== [], fn ($q) => $q->whereIn('s.CampusID', $campusIds))
            ->select([
                'cs.id as class_session_id', 'cs.SessionDate as event_date',
                'cs.StartTime as start_time', 'cs.EndTime as end_time',
                'sc.TeacherID as teacher_id', 'sc.ClassType as class_type',
                'sc.SessionDuration as session_duration',
                'sc.week1', 'sc.week2', 'sc.week3', 'sc.week4', 'sc.week5', 'sc.week6',
                'sc.duration1', 'sc.duration2', 'sc.duration3', 'sc.duration4', 'sc.duration5', 'sc.duration6',
                'sc.SubjectID as course_subject_id', 'cs.SubjectID as session_subject_id',
                'cs.IsContractException as one_off', 'cs.StartTime as session_start', 'cs.EndTime as session_end',
                's.CampusID as campus_id', 's.name as student_name', 'si.Status as attendance_status',
                'cs.StudentClassID as course_id', 'sc.TeacherID as contract_teacher_id',
            ]);

        $weeklyStatuses = array_values(array_unique(array_merge(
            AttendanceStatus::payableCodes(), ['attended', 'completed', 'trial', 'tutoring']
        )));

        $regularAttendance = (clone $attendanceBase)
            ->whereIn('si.Status', $weeklyStatuses)
            ->whereNotIn('sc.ClassType', ['trial', 'tutoring'])
            ->when($teacherId !== null, fn ($q) => $mine($q, 'sc.TeacherID'))
            ->whereNotIn('cs.id', array_keys($coveredRegularSessions + $blockedRegularSessions));

        foreach ($this->taughtBy($regularAttendance->get()->unique('class_session_id'), $teacherId, $substituted) as $row) {
            $subjectId = (int) ($row->session_subject_id ?: $row->course_subject_id ?: 0);
            $subjectIds[$subjectId] = true;
            $this->addEntry($entries, $row, 'regular', $this->regularWeight($row->class_type), $subjectId);
        }

        $attendedSpecialSessions = [];
        $specialAttendance = (clone $attendanceBase)
            ->whereIn('si.Status', $weeklyStatuses)
            ->whereIn('sc.ClassType', ['trial', 'tutoring'])
            ->when($teacherId !== null, fn ($q) => $mine($q, 'sc.TeacherID'));

        foreach ($this->taughtBy($specialAttendance->get()->unique('class_session_id'), $teacherId, $substituted) as $row) {
            $sessionId = (int) $row->class_session_id;
            $attendedSpecialSessions[$sessionId] = true;
            $subjectId = (int) ($row->session_subject_id ?: $row->course_subject_id ?: 0);
            $subjectIds[$subjectId] = true;
            $this->addEntry($entries, $row, 'tutoring_trial', 0.5, $subjectId);
        }

        // Legacy tutoring/trial sessions may have a completed ClassSession but
        // no StudentSingIn row. Count them once as the same production fact.
        $legacySpecial = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->whereBetween('cs.SessionDate', [$start->toDateString(), $end->toDateString()])
            ->whereIn('sc.ClassType', ['trial', 'tutoring'])
            ->whereIn('cs.Status', array_values(array_unique(array_merge(
                AttendanceStatus::payableSessionStatuses(), ['trial', 'tutoring_attend']
            ))))
            ->when($campusIds !== [], fn ($q) => $q->whereIn('s.CampusID', $campusIds))
            ->when($teacherId !== null, fn ($q) => $mine($q, 'sc.TeacherID'))
            ->whereNotIn('cs.id', array_keys($attendedSpecialSessions))
            ->select([
                'cs.id as class_session_id', 'cs.SessionDate as event_date',
                'cs.StartTime as start_time', 'cs.EndTime as end_time',
                'sc.TeacherID as teacher_id', 'sc.ClassType as class_type',
                'sc.SessionDuration as session_duration',
                'sc.week1', 'sc.week2', 'sc.week3', 'sc.week4', 'sc.week5', 'sc.week6',
                'sc.duration1', 'sc.duration2', 'sc.duration3', 'sc.duration4', 'sc.duration5', 'sc.duration6',
                'sc.SubjectID as course_subject_id', 'cs.SubjectID as session_subject_id',
                'cs.IsContractException as one_off', 'cs.StartTime as session_start', 'cs.EndTime as session_end',
                's.CampusID as campus_id', 's.name as student_name', 'cs.StudentClassID as course_id', 'sc.TeacherID as contract_teacher_id',
            ])->get()->unique('class_session_id');

        foreach ($this->taughtBy($legacySpecial, $teacherId, $substituted) as $row) {
            $subjectId = (int) ($row->session_subject_id ?: $row->course_subject_id ?: 0);
            $subjectIds[$subjectId] = true;
            $this->addEntry($entries, $row, 'tutoring_trial', 0.5, $subjectId);
        }

        $teacherNames = DB::table('User')->whereIn('id', array_keys($this->teacherIds($entries)))
            ->pluck('Name', 'id')->all();
        $campusNames = DB::table('Campus')->whereIn('id', array_keys($this->campusIds($entries)))
            ->pluck('name', 'id')->all();
        $subjectNames = DB::table('Subject')->whereIn('id', array_keys($subjectIds))
            ->pluck('Subject_Name', 'id')->all();

        $normalised = array_values(array_map(function (array $entry) use ($teacherNames, $campusNames, $subjectNames) {
            $entry['teacher_name'] = $teacherNames[$entry['teacher_id']] ?? '未知老師';
            $entry['campus_name'] = $campusNames[$entry['campus_id']] ?? ('分校 #' . $entry['campus_id']);
            $entry['subject_name'] = $subjectNames[$entry['subject_id']] ?? '未命名科目';
            // The timeline is a raw-count surface. Keep the weighted subject
            // values unrounded until after day/range aggregates are built;
            // dividing by 8 belongs only to the month-end payroll total.
            $entry['regular_subject_count'] = $entry['regular_weighted'];
            $entry['tutoring_trial_subject_count'] = $entry['tutoring_trial_weighted'];
            $entry['payroll_subject_count'] = $entry['regular_weighted'] + $entry['tutoring_trial_weighted'];
            return $entry;
        }, $entries));

        foreach ($normalised as &$entry) {
            usort($entry['lessons'], fn ($a, $b) => strcmp($a['start_time'], $b['start_time']) ?: strcmp($a['student_name'], $b['student_name']));
        }
        unset($entry);

        usort($normalised, fn ($a, $b) => $a['date'] <=> $b['date'] ?: strcmp($a['teacher_name'], $b['teacher_name']) ?: strcmp($a['campus_name'], $b['campus_name']) ?: strcmp($a['subject_name'], $b['subject_name']));

        $days = [];
        foreach ($normalised as $entry) {
            $date = $entry['date'];
            $days[$date] ??= $this->emptyAggregate($date);
            $this->mergeAggregate($days[$date], $entry);
        }

        $totals = $this->emptyAggregate(null);
        foreach ($normalised as $entry) $this->mergeAggregate($totals, $entry);
        $publicTotals = $this->publicAggregate($totals);
        // The timeline entries and intermediate aggregates stay raw. Only
        // the complete selected-period total receives the payroll divisor.
        $publicTotals['final_payroll_subject_count'] = round(
            ($publicTotals['regular_subject_count'] + $publicTotals['tutoring_trial_subject_count']) / 8,
            4
        );

        $teacherRawTotals = [];
        $teacherParts = [];
        foreach ($normalised as $entry) {
            $teacherId = (int) $entry['teacher_id'];
            $teacherRawTotals[$teacherId] = ($teacherRawTotals[$teacherId] ?? 0.0)
                + (float) $entry['payroll_subject_count'];
            foreach (['regular', 'tutoring_trial'] as $part) {
                $teacherParts[$teacherId][$part] = ($teacherParts[$teacherId][$part] ?? 0.0) + (float) $entry[$part . '_weighted'];
            }
            foreach ($entry['one_to_three_slots'] as $slot) {
                $teacherParts[$teacherId]['slots'][$entry['date']][] = $slot;
            }
        }
        // 一對三總計 follows the teacher's clock time, not the head count: three students in the same
        // 2 hours are one 一對三 lesson (1.0), so the per-lesson bonus is paid once for it.
        foreach ($teacherParts as $teacherId => $parts) {
            $teacherParts[$teacherId]['one_to_three'] = 0.5 * array_sum(array_map(fn (array $slots) => $this->coveredHours($slots), $parts['slots'] ?? []));
        }
        $campusRawTotal = (float) $publicTotals['payroll_subject_count'];
        $teacherContributions = collect($teacherRawTotals)
            ->map(function (float $rawTotal, int $teacherId) use ($teacherNames, $campusRawTotal, $teacherParts): array {
                $rawTotal = round($rawTotal, 4);
                return [
                    'teacher_id' => $teacherId,
                    'teacher_name' => $teacherNames[$teacherId] ?? '未知老師',
                    'raw_subject_count' => $rawTotal,
                    // Raw parts of raw_subject_count, read by the full-time payroll settlement.
                    'regular_subject_count' => round($teacherParts[$teacherId]['regular'], 4),
                    'tutoring_trial_subject_count' => round($teacherParts[$teacherId]['tutoring_trial'], 4),
                    'one_to_three_count' => round($teacherParts[$teacherId]['one_to_three'], 4),
                    'payroll_subject_count' => round($rawTotal / 8, 4),
                    'campus_proportion_pct' => $campusRawTotal > 0
                        ? round(($rawTotal / $campusRawTotal) * 100, 4)
                        : 0.0,
                ];
            })
            ->sortBy('teacher_name', SORT_NATURAL)
            ->values()
            ->all();

        return [
            'entries' => array_map(fn (array $entry) => $this->publicEntry($entry), $normalised),
            'days' => array_values(array_map(fn (array $day) => $this->publicAggregate($day), $days)),
            'totals' => $publicTotals,
            'teacher_contributions' => $teacherContributions,
        ];
    }

    /**
     * in-app #488: a lesson counts for whoever actually taught it (substitute included), the same occurrence rule as
     * payroll (teacherForOccurrence), not the contract teacher. A record that already names another teacher keeps it.
     * A teacher's own view keeps only the lessons they taught.
     *
     * @param  array<int, int>  $substituted  course id => index
     */
    private function taughtBy(iterable $rows, ?int $teacherId, array $substituted): array
    {
        // #6142: one batched lookup for all rows (was one query per lesson).
        $lookup = [];
        foreach ($rows as $row) {
            if (isset($substituted[(int) $row->course_id]) && (int) $row->teacher_id === (int) $row->contract_teacher_id) {
                $lookup[] = ['course_id' => (int) $row->course_id, 'date' => substr((string) $row->event_date, 0, 10),
                    'start_time' => $row->start_time !== null ? (string) $row->start_time : null, 'contract_teacher_id' => (int) $row->contract_teacher_id];
            }
        }
        $teachers = SubstituteScheduleService::teachersForOccurrences($lookup);
        $out = [];
        foreach ($rows as $row) {
            $key = SubstituteScheduleService::occurrenceKey((int) $row->course_id, (string) $row->event_date, $row->start_time !== null ? (string) $row->start_time : null);
            if (isset($substituted[(int) $row->course_id]) && (int) $row->teacher_id === (int) $row->contract_teacher_id && isset($teachers[$key])) {
                $row->teacher_id = $teachers[$key];
            }
            if ($teacherId === null || (int) $row->teacher_id === $teacherId) {
                $out[] = $row;
            }
        }

        return $out;
    }

    private function addEntry(array &$entries, object $row, string $category, float $weight, int $subjectId): void
    {
        $date = substr((string) $row->event_date, 0, 10);
        $key = implode('|', [(int) $row->teacher_id, $date, (int) $row->campus_id, $subjectId]);
        if (!isset($entries[$key])) {
            $entries[$key] = [
                'teacher_id' => (int) $row->teacher_id, 'date' => $date,
                'campus_id' => (int) $row->campus_id, 'subject_id' => $subjectId,
                'regular_hours' => 0.0, 'tutoring_trial_hours' => 0.0,
                'regular_weighted' => 0.0, 'tutoring_trial_weighted' => 0.0, 'one_to_three_slots' => [],
                'session_count' => 0, 'regular_session_count' => 0, 'tutoring_trial_session_count' => 0,
                'lessons' => [],
            ];
        }
        $hours = $this->hours($row);
        $entries[$key][$category . '_hours'] += $hours;
        $entries[$key][$category . '_weighted'] += $hours * $weight;
        // Internal, for the full-time payroll's 一對三總計: when each one-on-three lesson ran, in minutes of the day.
        if ($category === 'regular' && strtolower((string) $row->class_type) === 'one_on_three') {
            $from = preg_match('/^(\d{1,2}):(\d{2})/', (string) $row->start_time, $clock) ? ((int) $clock[1] * 60) + (int) $clock[2] : null;
            $entries[$key]['one_to_three_slots'][] = [$from, (int) round($hours * 60)];
        }
        $entries[$key]['session_count']++;
        // Display only (in-app #387/#389): which lesson adds how much, so a count can be checked line by line.
        $entries[$key]['lessons'][] = [
            'student_name' => (string) ($row->student_name ?? ''),
            'class_type' => (string) $row->class_type,
            'start_time' => substr((string) $row->start_time, 0, 5),
            'category' => $category,
            'hours' => round($hours, 2),
            'weighted' => round($hours * $weight, 4),
        ];
        $entries[$key][$category . '_session_count']++;
    }

    private function hours(object $row): float
    {
        // in-app #627: a one-off lesson counts its own scheduled length.
        $oneOff = LessonHours::oneOffMinutes($row->one_off ?? null, $row->session_start ?? null, $row->session_end ?? null);
        if ($oneOff !== null) return $oneOff / 60;
        try {
            $weekday = Carbon::parse((string) $row->event_date)->isoWeekday();
            $weekField = 'week' . $weekday;
            $durationField = 'duration' . $weekday;
            if ((int) ($row->{$weekField} ?? 0) === $weekday && (int) ($row->{$durationField} ?? 0) >= 30) {
                return (int) $row->{$durationField} / 60;
            }
        } catch (\Throwable) {
            // Fall through to the same duration fallbacks as the existing report.
        }
        if ((int) ($row->session_duration ?? 0) >= 30) return (int) $row->session_duration / 60;
        try {
            $start = Carbon::parse((string) $row->start_time);
            $end = Carbon::parse((string) $row->end_time);
            if ($end->gt($start)) return (int) $start->diffInMinutes($end, true) / 60;
        } catch (\Throwable) {
            // Keep the established two-hour fallback for legacy rows.
        }
        return 2.0;
    }

    /**
     * Clock hours covered by lessons, counting overlapping time once.
     *
     * @param  list<array{0: int|null, 1: int}>  $slots  [start minute of the day or null, length in minutes]
     */
    private function coveredHours(array $slots): float
    {
        // A lesson with no readable start time cannot be placed on the clock, so it counts in full.
        $minutes = array_sum(array_map(fn (array $slot) => $slot[0] === null ? $slot[1] : 0, $slots));
        $timed = array_values(array_filter($slots, fn (array $slot) => $slot[0] !== null));
        usort($timed, fn (array $a, array $b) => $a[0] <=> $b[0]);
        $coveredTo = null;
        foreach ($timed as [$from, $length]) {
            $to = $from + $length;
            if ($coveredTo === null || $from > $coveredTo) {
                $minutes += $length;
                $coveredTo = $to;
            } elseif ($to > $coveredTo) {
                $minutes += $to - $coveredTo;
                $coveredTo = $to;
            }
        }
        return $minutes / 60;
    }

    private function regularWeight(?string $classType): float
    {
        return match (strtolower((string) $classType)) {
            'one_on_two' => 0.75,
            'one_on_three' => 0.5,
            default => 1.5,
        };
    }

    private function teacherIds(array $entries): array
    {
        return array_fill_keys(array_map(fn ($row) => (int) $row['teacher_id'], $entries), true);
    }

    private function campusIds(array $entries): array
    {
        return array_fill_keys(array_map(fn ($row) => (int) $row['campus_id'], $entries), true);
    }

    private function emptyAggregate(?string $date): array
    {
        return [
            'date' => $date, 'regular_hours' => 0.0, 'tutoring_trial_hours' => 0.0,
            'regular_weighted' => 0.0, 'tutoring_trial_weighted' => 0.0,
            'regular_subject_count' => 0.0, 'tutoring_trial_subject_count' => 0.0,
            'payroll_subject_count' => 0.0, 'session_count' => 0,
        ];
    }

    private function mergeAggregate(array &$aggregate, array $entry): void
    {
        foreach (['regular_hours', 'tutoring_trial_hours', 'regular_weighted', 'tutoring_trial_weighted'] as $field) {
            $aggregate[$field] += (float) $entry[$field];
        }
        $aggregate['session_count'] += (int) $entry['session_count'];
        $aggregate['regular_subject_count'] = $aggregate['regular_weighted'];
        $aggregate['tutoring_trial_subject_count'] = $aggregate['tutoring_trial_weighted'];
        $aggregate['payroll_subject_count'] = $aggregate['regular_weighted'] + $aggregate['tutoring_trial_weighted'];
    }

    private function publicAggregate(array $aggregate): array
    {
        foreach (['regular_hours', 'tutoring_trial_hours'] as $field) {
            $aggregate[$field] = round($aggregate[$field], 2);
        }
        $aggregate['regular_weighted'] = round($aggregate['regular_weighted'], 4);
        $aggregate['tutoring_trial_weighted'] = round($aggregate['tutoring_trial_weighted'], 4);
        $aggregate['regular_subject_count'] = $aggregate['regular_weighted'];
        $aggregate['tutoring_trial_subject_count'] = $aggregate['tutoring_trial_weighted'];
        $aggregate['payroll_subject_count'] = round(
            $aggregate['regular_weighted'] + $aggregate['tutoring_trial_weighted'],
            4
        );
        return $aggregate;
    }

    private function publicEntry(array $entry): array
    {
        foreach (['regular_hours', 'tutoring_trial_hours'] as $field) {
            $entry[$field] = round($entry[$field], 2);
        }
        $entry['regular_weighted'] = round($entry['regular_weighted'], 4);
        $entry['tutoring_trial_weighted'] = round($entry['tutoring_trial_weighted'], 4);
        unset($entry['one_to_three_slots']);
        $entry['regular_subject_count'] = round($entry['regular_subject_count'], 4);
        $entry['tutoring_trial_subject_count'] = round($entry['tutoring_trial_subject_count'], 4);
        $entry['payroll_subject_count'] = round($entry['payroll_subject_count'], 4);
        $entry['total_hours'] = round($entry['regular_hours'] + $entry['tutoring_trial_hours'], 2);
        return $entry;
    }
}
