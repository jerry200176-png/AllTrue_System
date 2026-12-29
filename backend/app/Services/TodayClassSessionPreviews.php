<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractScheduleQuota;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\Scheduling\ContractSlotGuard;
use App\Services\Scheduling\FixedWeekdayHistory;
use App\Services\Scheduling\LessonNotHeld;
use App\Services\Scheduling\MonthlyClassSessionPlan;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Dated changes and missing contract slots have one occupancy, credit and substitution policy. */
final class TodayClassSessionPreviews
{
    public function __construct(
        private ClassSessionMaterializationService $availability,
        private MonthlyClassSessionPlan $monthly,
    ) {
    }

    /**
     * @param list<int> $branches
     * @param array<string, true> $occupied
     * @return list<array<string, mixed>>
     */
    public function read(array $branches, Carbon $today, array $occupied, ?int $teacherId = null): array
    {
        $date = $today->toDateString();
        [$slots, $dated] = TeacherClassCalendar::datedPreviewSlots($branches, $date, $occupied, $teacherId);
        $weekly = TeacherClassCalendar::activeTeachingContracts($branches)
            // Match the weekly attendance entry's enrollment campus and weekday filters.
            ->when($teacherId, fn ($q) => $q->where('sc.TeacherID', $teacherId)->whereIn('s.CampusID', $branches))
            ->where('sc.ScheduleMode', 'count')->where('sc.SessionCount', '>', 0)
            // A reservation moved to a different date still occupies a purchased lesson.
            ->where('sc.SessionCount', '>', fn ($q) => $q->from('ClassSession as held')
                ->selectRaw('COUNT(*)')->whereColumn('held.StudentClassID', 'sc.ID')
                ->whereNotIn('held.Status', SessionStatus::futureReservationExclusionStatuses()))
            ->where(fn ($q) => $q->whereNull('sc.PackageID')->orWhere('sc.PackageID', '<=', 0))
            ->where(fn ($q) => $q->whereNull('sc.scheduling_policy')->orWhere('sc.scheduling_policy', '!=', 'manual_occurrence'))
            // Count courses can replace a cancellation after the last originally planned lesson.
            ->where('sc.StartDate', '<', $today->copy()->addDay()->toDateString())
            ->where(function ($q) use ($today, $date, $teacherId) {
                // Directors also need visibility of opening lessons outside the recurring weekday.
                if ($teacherId === null) {
                    $q->where('sc.StartDate', '>=', $date);
                }
                foreach (['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'] as $day) {
                    $q->orWhere("sc.{$day}", $today->dayOfWeekIso);
                }
            })->orderBy('sc.ID')->pluck('sc.ID')->map(fn ($id) => (int) $id)->all();

        // Only the teacher's current attendance entry fills missing monthly slots.
        $repairs = [];
        if ($teacherId !== null) {
            $repairs = $slots;
            // A repairable marker does not suppress the earlier monthly or weekly attempt.
            $dated = array_diff_key($dated, $repairs);
            $slots = [];
            $this->addMonthlySlots($branches, $teacherId, $today, $dated, $slots);
        }
        $ids = array_unique(array_merge($weekly, array_column($slots + $repairs, 'student_class_id')));
        if (!$ids) {
            return [];
        }
        $courses = TeacherClassCalendar::activeTeachingContracts($branches)->whereIn('sc.ID', $ids)
            ->leftJoin('Subject as sub', 'sub.id', '=', 'sc.SubjectID')
            ->get(['sc.*', 's.CampusID as enrollment_campus', 's.name as student_name', 'sub.Subject_Name as subject_name'])
            ->map(fn ($row) => (new StudentClass())->newFromBuilder((array) $row))->keyBy('ID');
        $counted = $courses->filter(fn ($course) => $course->ScheduleMode === 'count'
            && (int) $course->SessionCount > 0 && (int) $course->PackageID <= 0);
        $history = $counted->isNotEmpty() ? ClassSession::whereIn('StudentClassID', $counted->keys())
            ->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'IsContractException',
                'OriginalSessionDate', 'OriginalStartTimeHM'])
            ->groupBy('StudentClassID') : collect();
        LessonNotHeld::flag($history->toBase()->collapse());
        FixedWeekdayHistory::load($counted);
        $pending = TeacherClassCalendar::pendingCountReservations($weekly);
        $now = Carbon::now();
        $prior = FixedWeekdayHistory::elapsedProjectionCounts($counted->only($weekly), $history->all(), $pending, $now);
        $room = ContractScheduleQuota::roomForNewLessons($counted->only($weekly), $history->toBase()->only($weekly)->collapse());
        $plans = $checks = [];
        foreach ($weekly as $id) {
            if (!$counted->has($id)) {
                continue;
            }
            $extension = ContractSessionSchedule::previewAttendanceExtension(
                $courses[$id], $history->get($id, collect()), $pending[$id] ?? [], $room[$id] ?? null, $prior[$id] ?? 0, $now
            );
            if (!in_array($date, array_column($extension['sessions'], 'SessionDate'), true)) continue;
            $plans[$id] = $extension['sessions'];
            if ($extension['check']) $checks[$id] = $extension['check'];
        }
        $blocked = ContractSlotGuard::blockedPreviews($counted, $checks);
        foreach (array_diff_key($plans, $blocked) as $id => $plan) {
            foreach ($plan as $session) {
                if ($session['SessionDate'] === $date) {
                    $key = SubstituteScheduleService::occurrenceKey($id, $date, $session['StartTime']);
                    // The count writer runs before dated repair. An ended first backfill is completed.
                    if ($teacherId !== null && ContractSessionSchedule::sessionEndedByEndTime($date, $session['EndTime'], $now)) {
                        unset($repairs[$key]);
                        continue;
                    }
                    if (isset($dated[$key]) || isset($occupied[$key])) {
                        continue;
                    }
                    $slots[$key] = [
                        'student_class_id' => $id, 'start_time' => $session['StartTime'], 'end_time' => $session['EndTime'],
                    ];
                }
            }
        }
        if ($teacherId !== null && ($slots || $repairs)) {
            // A real lesson assigned to another teacher still occupies its time. Load no student details.
            $real = ClassSession::whereIn('StudentClassID', array_unique(array_column($slots + $repairs, 'student_class_id')))
                ->whereDate('SessionDate', $date)->get(['StudentClassID', 'StartTime']);
            foreach ($real as $row) {
                $key = SubstituteScheduleService::occurrenceKey($row->StudentClassID, $date, $row->StartTime);
                unset($slots[$key], $repairs[$key]);
            }
        }
        if (!$slots && !$repairs) {
            return [];
        }
        $diagnostics = SessionDeductionService::batchExpectedUsedSessionDiagnostics(array_unique(array_column($slots + $repairs, 'student_class_id')));
        $busy = TeacherClassCalendar::possibleStudentBookings($date, $courses->pluck('StudentID')->unique()->all());
        $visible = $accepted = $remaining = $stopped = [];
        // A purchased lesson can fund at most one preview.
        foreach ($counted as $id => $course) {
            $held = $history->get($id, collect())->whereNotIn('Status', SessionStatus::futureReservationExclusionStatuses())->count();
            $remaining[$id] = (int) $course->SessionCount - max($held, (int) ($diagnostics[$id]['expected_used'] ?? 0));
        }
        foreach (self::attempts($slots, $repairs) as [$key, $slot, $datedRepair]) {
            $id = (int) $slot['student_class_id'];
            $course = $courses->get($id);
            if (isset($visible[$key]) || !$course || ($remaining[$id] ?? 1) <= 0
                || ClassSessionIndexProjectionService::isCountContractCapped($diagnostics[$id] ?? null)) {
                continue;
            }
            // Attendance builds monthly, then weekly, then repairs dated lessons. One conflict
            // stops that course's weekly extension; it does not stop an independent repair.
            $repair = $teacherId !== null && ($course->ScheduleMode === 'date' || $datedRepair);
            if (!$repair && (isset($stopped[$id]) || $this->studentIsBooked(
                $course, $date, $slot, $accepted[$course->StudentID] ?? [], $busy[$course->StudentID] ?? []
            ))) {
                if ($teacherId !== null) {
                    $stopped[$id] = true;
                }
                continue;
            }
            if (isset($remaining[$id])) {
                $remaining[$id]--;
            }
            if (!$datedRepair) {
                $accepted[$course->StudentID][] = [$course, $slot];
            }
            $visible[$key] = $slot + ['teacher_id' => (int) $course->TeacherID,
                'student_name' => $course->getAttribute('student_name'), 'subject_name' => $course->getAttribute('subject_name')];
        }
        if (!$visible) {
            return [];
        }
        $slots = array_values($visible);
        $teachers = SubstituteScheduleService::teachersForOccurrences(array_map(fn ($slot) => [
            'course_id' => (int) $slot['student_class_id'], 'date' => $date, 'start_time' => $slot['start_time'],
            'contract_teacher_id' => (int) $slot['teacher_id'],
        ], $slots));
        if ($teacherId !== null) {
            return array_values(array_filter($slots, static function ($slot) use ($date, $teachers, $teacherId) {
                $key = SubstituteScheduleService::occurrenceKey($slot['student_class_id'], $date, $slot['start_time']);
                return ($teachers[$key] ?? null) === $teacherId;
            }));
        }
        $names = DB::table('User')->whereIn('id', array_unique($teachers))->pluck('Name', 'id');
        return array_map(function ($slot) use ($date, $teachers, $names) {
            $id = (int) $slot['student_class_id'];
            $key = SubstituteScheduleService::occurrenceKey($id, $date, $slot['start_time']);
            return [
                'id' => null, 'student_class_id' => $id, 'student_name' => $slot['student_name'],
                'teacher_name' => $names[$teachers[$key]] ?? '', 'subject_name' => $slot['subject_name'],
                'start_time' => substr($slot['start_time'], 0, 5), 'end_time' => substr($slot['end_time'], 0, 5),
                'status' => 'projected',
            ];
        }, $slots);
    }

    /** A failed weekly attempt can still be repaired at the same minute. Deduplicate only after success. */
    private static function attempts(array $slots, array $repairs): \Generator
    {
        foreach ($slots as $key => $slot) {
            yield [$key, $slot, false];
        }
        foreach ($repairs as $key => $slot) {
            yield [$key, $slot, true];
        }
    }

    private function studentIsBooked(StudentClass $course, string $date, array $slot, array $accepted, iterable $busy): bool
    {
        foreach ($accepted as [$prior, $priorSlot]) {
            if ((int) $prior->ID !== (int) $course->ID
                && self::overlaps($slot, $priorSlot['start_time'], $priorSlot['end_time'])
                && !self::mayShareTime($course, $prior)) {
                return true;
            }
        }
        foreach ($busy as $row) {
            if ((int) $row->course_id !== (int) $course->ID && self::overlaps($slot, $row->start_time, $row->end_time)) {
                return (bool) $this->availability->findStudentSlotConflict($course, $date, $slot['start_time'], $slot['end_time']);
            }
        }
        return false;
    }

    private function addMonthlySlots(array $branches, int $teacherId, Carbon $today, array $dated, array &$slots): void
    {
        $date = $today->toDateString();
        $monthly = TeacherClassCalendar::activeTeachingContracts($branches)
            ->where('sc.TeacherID', $teacherId)->where('sc.ScheduleMode', 'date')
            ->whereIn('s.CampusID', $branches)
            ->where(fn ($q) => $q->whereNull('sc.StartDate')->orWhere('sc.StartDate', '<', $today->copy()->addDay()->toDateString()))
            ->where(fn ($q) => $q->whereNull('sc.EndDate')->orWhere('sc.EndDate', '>=', $date))
            ->where(function ($q) use ($today) {
                foreach (['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'] as $day) {
                    $q->orWhere("sc.{$day}", $today->dayOfWeekIso);
                }
            })->orderBy('sc.ID')->get(['sc.*'])->map(fn ($row) => (new StudentClass())->newFromBuilder((array) $row));

        foreach ($this->monthly->forDate($monthly, $date) as [$course, $recurring, $covered]) {
            foreach ($recurring as $slot) {
                $start = substr($slot['start_time'], 0, 5);
                $key = SubstituteScheduleService::occurrenceKey((int) $course->ID, $date, $start);
                if (!isset($dated[$key]) && !isset($covered[$start])) {
                    $slots[$key] ??= ['student_class_id' => (int) $course->ID] + $slot;
                }
            }
        }
    }

    /** Mirror ClassSessionMaterializationService for two slots with no database row yet. */
    private static function mayShareTime(StudentClass $course, StudentClass $prior): bool
    {
        $here = TeachingCampus::effectiveCampusId($course, (int) $course->getAttribute('enrollment_campus'));
        $there = TeachingCampus::effectiveCampusId($prior, (int) $prior->getAttribute('enrollment_campus'));
        return $here > 0 && in_array($there, TeachingCampus::sameSiteIds($here), true)
            && (strtolower(trim((string) $course->ClassType)) === 'trial'
                || strtolower(trim((string) $prior->ClassType)) === 'trial'
                || ((int) $course->PackageID > 0 && (int) $course->PackageID === (int) $prior->PackageID));
    }

    private static function overlaps(array $slot, ?string $start, ?string $end): bool
    {
        return substr((string) $start, 0, 5) < substr($slot['end_time'], 0, 5)
            && substr((string) $end, 0, 5) > substr($slot['start_time'], 0, 5);
    }
}
