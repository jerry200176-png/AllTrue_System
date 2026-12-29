<?php

namespace App\Services\Billing;

use App\Models\{ClassSession, CoursePackage, ExistingCourseCreditAllocationGroup as Group, PaymentReport, StudentClass};
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/** The count-course receipt projection, retained before an allocation releases its future reservations. */
final class CountCourseReceiptCalendar
{
    public function read(StudentClass $course, ?PaymentReport $report = null): array
    {
        if ($report && $report->status === 'confirmed' && Group::storageReady()) {
            $groups = Group::where('source_student_class_id', $course->ID)->where('student_id', $course->StudentID)->orderBy('id')->get(['source_before']);
            foreach ($groups as $group) {
                $saved = $group->getAttribute('source_before')['receipt_calendars'][$report->id] ?? null;
                if (is_array($saved)) {
                    // MySQL may reorder JSON keys. Reprint only the saved slots, even when older captures lack times.
                    $saved['session_dates'] = array_map(static fn (array $s) => self::slot(
                        $s['date'], $s['expected'], $s['start_time'] ?? null, $s['end_time'] ?? null
                    ), $saved['session_dates']);
                    return $saved;
                }
            }
        }
        $dates = self::sessionRows(ClassSession::where('StudentClassID', $course->ID)->whereIn('Status', ClassSession::HELD_STATUSES));
        $attended = array_column($dates, 'date');
        $purchased = (int) $course->SessionCount;
        $needed = $purchased > 0 ? max(0, $purchased - count($attended)) : null;
        if ($needed === null || $needed > 0) {
            $upcoming = ClassSession::where('StudentClassID', $course->ID)->whereIn('Status', ['scheduled', 'rescheduled']);
            if ($needed !== null) $upcoming->limit($needed);
            $dates = array_merge($dates, self::sessionRows($upcoming, true));
        }
        // #232: dated lessons, rather than stale count-contract metadata, determine the printed period.
        $ordered = collect($dates)->pluck('date')->sort()->values();
        return ['attended_dates' => $attended, 'session_dates' => $dates,
            'period_start' => $ordered->first() ?? ($course->StartDate ? Carbon::parse($course->StartDate)->format('Y/m/d') : null),
            'period_end' => $ordered->last() ?? ($course->EndDate ? Carbon::parse($course->EndDate)->format('Y/m/d') : null)];
    }

    /** A single package bill buys one pool of lessons, including payments made through a sibling. */
    public function readShared(CoursePackage $package, StudentClass $course, int $anchorId): ?array
    {
        $purchased = (int) $package->total_sessions;
        if ($purchased < 1) return null;
        $names = $package->studentClasses()->where('StudentID', $package->student_id)
            ->where('ScheduleMode', 'count')->orderBy('ID')->get()
            ->reject(fn (StudentClass $member) => $member->isTerminalMoneyClosure()
                || strtolower(trim((string) $member->ClassType)) === 'tutoring')
            ->mapWithKeys(fn (StudentClass $member) => [(int) $member->ID => $member->displaySubjectName()])->all();
        if (!isset($names[$course->ID], $names[$anchorId])) return null;

        $lessons = ClassSession::whereIn('StudentClassID', array_keys($names));
        $dates = self::sessionRows((clone $lessons)->whereIn('Status', ClassSession::HELD_STATUSES), false, $names);
        $attended = array_column($dates, 'date');
        $needed = $purchased - count($dates);
        if ($needed > 0) {
            $upcoming = $lessons->whereIn('Status', ['scheduled', 'rescheduled'])->limit($needed);
            array_push($dates, ...self::sessionRows($upcoming, true, $names));
        }
        $dates = collect($dates)->sortBy(fn ($row) => [$row['date'], $row['start_time'] ?? ''])->values()->all();
        return ['subject' => implode('、', array_unique($names)), 'session_count' => $purchased,
            'attended_dates' => $attended, 'session_dates' => $dates,
            'period_start' => $dates[0]['date'] ?? null, 'period_end' => $dates[count($dates) - 1]['date'] ?? null];
    }

    /** Count and legacy monthly receipts use the same materialized lesson rows, with their own course and date filters. */
    public static function sessionRows(Builder $query, bool $expected = false, array $names = []): array
    {
        return $query->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')
            ->get(['StudentClassID', 'SessionDate', 'StartTime', 'EndTime'])
            ->map(static fn (ClassSession $s) => self::slot(
                $s->SessionDate ? Carbon::parse($s->SessionDate)->format('Y/m/d') : '日期未記錄',
                $expected, $s->StartTime, $s->EndTime
            ) + ($names ? ['subject' => $names[$s->StudentClassID]] : []))->all();
    }

    private static function slot(string $date, bool $expected, ?string $start, ?string $end): array
    {
        return ['date' => $date, 'expected' => $expected,
            'start_time' => $start ? substr($start, 0, 5) : null,
            'end_time' => $end ? substr($end, 0, 5) : null];
    }
}
