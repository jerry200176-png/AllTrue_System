<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Support\ClassTypeCapacity;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ScheduleGuardService
{
    public const TEACHER_SLOT_ABSOLUTE_MAX = 3;

    /** Request attribute holding past-lesson cross-campus reminders (attachPastClashHeader sends them back). */
    public const PAST_CLASH_ATTRIBUTE = 'schedule_past_cross_campus';

    public const PAST_CLASH_HEADER = 'X-Schedule-Warnings';

    /** @var array<int, object|null> */
    private array $roomCache = [];

    /** ISO weekday (1 = Monday) to its Chinese name, for director-facing conflict text (in-app #613). */
    private const WEEKDAY_LABELS = [1 => '一', 2 => '二', 3 => '三', 4 => '四', 5 => '五', 6 => '六', 7 => '日'];

    /**
     * Validate recurring course slots against existing teacher/room load.
     *
     * @param  array<string, array<string, bool>>  $substitutedDatesByStart  Existing lessons staying with a substitute, keyed by HH:MM and date.
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    public function validateRecurringCourse(array $payload, array $substitutedDatesByStart = []): array
    {
        $teacherId = (int) ($payload['teacher_id'] ?? 0);
        $branchId = (int) ($payload['branch_id'] ?? 0);
        if ($teacherId <= 0 || $branchId <= 0) {
            return [];
        }

        $slots = $this->normalizeSlots($payload['slots'] ?? []);
        if (empty($slots)) {
            return [];
        }

        $classType = (string) ($payload['class_type'] ?? 'one_on_one');
        $trialTarget = $this->trialTargetFrom($payload);
        $roomId = isset($payload['room_id']) && $payload['room_id'] ? (int) $payload['room_id'] : null;
        $excludeStudentClassId = isset($payload['exclude_student_class_id']) && $payload['exclude_student_class_id']
            ? (int) $payload['exclude_student_class_id']
            : null;
        // Same-student dual-contract / self occupancy must not block course edit
        // (in-app #311; mirrors validateScheduleOccurrence exclude_student_id).
        $excludeStudentId = isset($payload['exclude_student_id']) && $payload['exclude_student_id']
            ? (int) $payload['exclude_student_id']
            : null;
        $startDate = isset($payload['start_date']) && $payload['start_date'] ? (string) $payload['start_date'] : null;
        $endDate = isset($payload['end_date']) && $payload['end_date'] ? (string) $payload['end_date'] : null;

        $teacherCourses = self::templatesActiveInWindow($this->loadTeacherRecurringCourses(
            $teacherId,
            $branchId,
            $excludeStudentClassId,
            $excludeStudentId
        ), $startDate, $endDate);
        $elsewhere = self::templatesActiveInWindow($this->loadTeacherRecurringCourses(
            $teacherId,
            $branchId,
            $excludeStudentClassId,
            $excludeStudentId,
            true
        ), $startDate, $endDate);
        $otherRoomCourses = $roomId ? self::templatesActiveInWindow($this->loadTeacherRecurringCourses(
            $teacherId, $branchId, $excludeStudentClassId, $excludeStudentId, otherTeachersInRoom: $roomId
        ), $startDate, $endDate) : [];
        $startDay = $startDate ? substr((string) $startDate, 0, 10) : '';
        $endDay = $endDate ? substr((string) $endDate, 0, 10) : null;
        $roomTeachers = $roomId ? $this->roomTeachersInWindow($roomId, max(Carbon::today()->toDateString(), $startDay),
            $endDay, $teacherId, false) : [];
        $conflicts = [];
        $selfOverlaps = [];
        // Lock state of the edited course's sessions, loaded once for all slots.
        $lockedOwn = $excludeStudentClassId ? \App\Services\Scheduling\ContractSessionSchedule::lockedClassSessionIds($excludeStudentClassId) : [];
        // Course edit (#3502): run the sync's own plan; when it takes the global remap, own rows land exactly there.
        $remapMoves = null;
        $sync = $payload['contract_sync'] ?? null;
        if ($excludeStudentClassId && is_array($sync['slots'] ?? null) && $sync['slots'] !== []) {
            $plan = \App\Services\Scheduling\ContractSessionSchedule::planFutureSync(
                \App\Services\Scheduling\ContractSessionSchedule::futureScheduledSessions($excludeStudentClassId),
                $sync['slots'],
                max(30, (int) ($sync['duration'] ?? 120)),
                $lockedOwn,
                $startDate,
                $endDate
            );
            $remapMoves = $plan['remap'] ? $plan['moves'] : null;
        }

        $today = Carbon::today()->toDateString();
        $horizonStart = ($startDate && $startDate > $today) ? $startDate : $today;
        $concreteCache = ['windows' => [], 'own' => [], 'makeups' => [], 'holds' => []];
        if (!$endDate || $endDate >= $horizonStart) {
            $otherCampuses = $this->otherCampusesOf($teacherId, $branchId);
            $this->preloadConcreteRecurringWindows(
                [$teacherId],
                array_merge([$branchId], $otherCampuses),
                $horizonStart,
                $endDate,
                null,
                $concreteCache
            );
            $otherRoomTeachers = $roomId ? array_values(array_diff($roomTeachers, [$teacherId])) : [];
            if ($roomId && $otherRoomTeachers !== []) {
                $this->preloadConcreteRecurringWindows(
                    $otherRoomTeachers,
                    [$branchId],
                    $horizonStart,
                    $endDate,
                    $roomId,
                    $concreteCache
                );
            }
        }

        foreach ($slots as $slot) {
            $substitutedDates = array_filter($substitutedDatesByStart[$slot['start_time']] ?? [],
                fn ($date) => Carbon::parse($date)->dayOfWeekIso === (int) $slot['day_of_week'], ARRAY_FILTER_USE_KEY);
            if ($cross = $this->crossCampusRecurringConflict($elsewhere, $slot, $teacherId, $branchId, $startDate, $endDate, $excludeStudentId, $substitutedDates, $concreteCache)) {
                $conflicts[] = $cross;
            }
            $recurringOverlaps = $this->collectRecurringOverlaps($teacherCourses, $slot);
            $roomTemplates = $roomId ? array_merge(
                array_values(array_filter($recurringOverlaps, fn ($entry) => $entry['room_id'] === $roomId)),
                $this->collectRecurringOverlaps($otherRoomCourses, $slot)
            ) : [];
            $concreteOverlaps = $this->collectConcreteRecurringOverlaps(
                $teacherId,
                $branchId,
                $slot,
                $excludeStudentClassId,
                $startDate,
                $endDate,
                $excludeStudentId,
                array_values(array_filter($slots, fn ($s) => (int) ($s['day_of_week'] ?? 0) === (int) ($slot['day_of_week'] ?? 0))),
                $lockedOwn,
                $selfOverlaps,
                $remapMoves,
                null,
                $concreteCache
            );
            // Occupancy is per concrete date, not pooled across dates (in-app #347).
            $byDate = [];
            foreach ($concreteOverlaps as $o) {
                if (!isset($substitutedDates[$o['schedule_date']])) {
                    $byDate[(string) $o['schedule_date']][] = $o;
                }
            }
            $teacherConflict = null;
            $teacherDates = [];
            $partnerOnly = !empty($payload['partner_capacity_only']);
            $partners = $partnerOnly ? $this->partnerCourseIds(array_merge($recurringOverlaps, $concreteOverlaps), $branchId, false) : [];
            $sampleWindows = $substitutedDates || $partnerOnly;
            $teacherSamples = $sampleWindows ? $this->weeklySampleDates($slot, $recurringOverlaps, $byDate, $startDate, $endDate, $substitutedDates) : array_keys($byDate ?: [[]]);
            foreach ($teacherSamples as $conflictDate) {
                $overlaps = array_merge($sampleWindows ? $this->templatesOnDate($recurringOverlaps, $conflictDate) : $recurringOverlaps, $byDate[$conflictDate] ?? []);
                $groups = $partnerOnly ? $this->partnerOccupancyGroups(array_filter($overlaps, fn ($e) => $e['teacher_occupancy'] ?? true), $slot, $partners) : [$overlaps];
                foreach ($groups as $group) {
                    if ($tc = $this->buildTeacherCapacityConflict($classType, $slot, $group, $trialTarget)) {
                        $tc = $this->nameOwnRetainedLesson($tc, $classType, $slot, $group, $excludeStudentClassId, $excludeStudentId, $trialTarget);
                        $teacherDates[] = (string) $conflictDate;
                        if (!$teacherConflict || ($tc['current_students'] ?? 0) > ($teacherConflict['current_students'] ?? 0)) $teacherConflict = $tc;
                    }
                }
            }
            // in-app #613: once the weekly templates alone fill the slot, every week clashes, not only the dated ones.
            // The prefix starts at the earlier of the first dated clash and the first start at which they fill it.
            if ($teacherConflict) {
                $teacherTemplates = array_values(array_filter($recurringOverlaps, fn ($e) => $e['teacher_occupancy'] ?? true));
                $from = $sampleWindows ? null : $this->firstFullWeek($startDate, $teacherTemplates, fn (array $t) => !$this->teacherCapacityDecision($classType, $slot, $this->withTrialTargets($t), $trialTarget)['allowed']);
                $conflicts[] = $from === null
                    ? $this->withConflictDates($teacherConflict, $teacherDates, $slot, $startDate)
                    : $this->withConflictDates($teacherConflict, [], $slot, $from, $teacherDates);
            }
            foreach (array_diff($roomTeachers, [$teacherId]) as $roomTeacher) {
                foreach ($this->collectConcreteRecurringOverlaps($roomTeacher, $branchId, $slot, null, $startDate, $endDate, $excludeStudentId, onlyRoom: $roomId, concreteCache: $concreteCache) as $entry) {
                    if (!isset($substitutedDates[$entry['schedule_date']]) && $entry['room_id'] === $roomId && (!$excludeStudentClassId || ($entry['course_id'] ?? $entry['source_id']) !== $excludeStudentClassId)) {
                        $byDate[$entry['schedule_date']][] = $entry;
                    }
                }
            }
            $roomPartners = $roomId && $partnerOnly ? $this->partnerCourseIds(array_merge($roomTemplates, ...array_values($byDate)), $branchId, false) : [];
            if ($roomId && ($roomConflict = $this->recurringRoomConflict($roomId, $teacherId, $slot, $roomTemplates, $byDate, $startDate, $endDate, $classType, $excludeStudentClassId, $excludeStudentId, $trialTarget, $substitutedDates, $partnerOnly, $roomPartners))) {
                $conflicts[] = $roomConflict;
            }
        }
        // Keyed by date, so slots sharing a weekday report each date once.
        foreach ($selfOverlaps as $d => [$a, $b]) {
            $conflicts[] = [
                'type' => 'self_overlap',
                'schedule_date' => $d,
                'start_time' => substr($b, 0, 5),
                'end_time' => substr($b, 6, 5),
                'message' => sprintf('此課程在 %s 會與自己已鎖定或保留的堂次時間重疊（%s 與 %s），請調整時段或先處理該堂次', $d, $a, $b),
            ];
        }

        return $conflicts;
    }

    /** Check when a weekly template starts, a dated lesson changes occupancy, or substitute cover ends. */
    private function weeklySampleDates(array $slot, array $templates, array $byDate, ?string $startDate, ?string $endDate, array $substitutedDates): array
    {
        $endDay = $endDate ? substr((string) $endDate, 0, 10) : null;
        $windowStart = max(Carbon::today()->toDateString(), $startDate ? substr((string) $startDate, 0, 10) : '');
        $dates = array_keys($byDate);
        foreach (array_merge($dates, array_keys($substitutedDates)) as $date) $dates[] = Carbon::parse($date)->addWeek()->toDateString();
        foreach (array_unique(array_merge([$windowStart], array_column($templates, 'course_start_date'))) as $start) {
            $day = Carbon::parse(max($windowStart, (string) $start));
            $dates[] = $day->addDays(($slot['day_of_week'] - $day->dayOfWeekIso + 7) % 7)->toDateString();
        }
        $dates = array_values(array_filter(array_unique($dates), fn ($d) => $d >= $windowStart && (!$endDay || $d <= $endDay) && !isset($substitutedDates[$d])));
        sort($dates);
        return $dates;
    }

    private function templatesOnDate(array $templates, string $date): array
    {
        return array_values(array_filter($templates, fn ($t) => $t['course_start_date'] <= $date && (!$t['course_end_date'] || $t['course_end_date'] >= $date)));
    }

    /** Weekly occupancy can increase only on a template's first matching weekday or a dated lesson. */
    private function recurringRoomConflict(int $roomId, int $teacherId, array $slot, array $templates, array $byDate, ?string $startDate, ?string $endDate, string $classType, ?int $courseId, ?int $studentId, ?string $trialTarget, array $substitutedDates, bool $partnerOnly = false, array $partners = []): ?array
    {
        $datedClashes = [];
        $firstConflict = null;
        foreach ($this->weeklySampleDates($slot, $templates, $byDate, $startDate, $endDate, $substitutedDates) as $date) {
            $represented = [];
            foreach ($byDate[$date] ?? [] as $entry) {
                $id = $entry['course_id'] ?? $entry['source_id'];
                if ($id && $entry['room_id'] === $roomId) $represented[$id.'|'.$entry['start_time']] = true;
            }
            $active = array_values(array_filter($this->templatesOnDate($templates, $date), fn ($t) => !isset($represented[$t['source_id'].'|'.$t['start_time']])));
            $weekly = null;
            foreach (($partnerOnly ? $this->partnerOccupancyGroups($active, $slot, $partners) : [$active]) as $group) {
                if ($weekly = $this->buildRoomCapacityConflict($roomId, $slot, $group, proposedTeacher: $teacherId)) break;
            }
            if ($weekly) {
                if (!$endDate && !$partnerOnly && $this->buildRoomCapacityConflict($roomId, $slot, array_filter($active, fn ($e) => !$e['course_end_date']), proposedTeacher: $teacherId)) {
                    return $this->withConflictDates($weekly, [], $slot, $date, $datedClashes);
                }
                $datedClashes[] = $date;
                $firstConflict ??= $weekly;
                continue;
            }
            if (empty($byDate[$date])) continue;
            $entries = array_merge($active, $byDate[$date]);
            foreach (($partnerOnly ? $this->partnerOccupancyGroups($entries, $slot, $partners) : [$entries]) as $group) {
                if ($conflict = $this->buildRoomCapacityConflict($roomId, $slot, $group, proposedTeacher: $teacherId)) {
                    $datedClashes[] = $date;
                    $firstConflict ??= $this->nameOwnRetainedLesson($conflict, $classType, $slot, $group, $courseId, $studentId, $trialTarget);
                    break;
                }
            }
        }
        return $firstConflict ? $this->withConflictDates($firstConflict, $datedClashes, $slot) : null;
    }

    /**
     * Validate one concrete schedule occurrence (e.g. rescheduled target slot).
     * $lock is server-owned: atomic apply uses current reads inside its transaction; previews remain unlocked.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    public function validateScheduleOccurrence(array $payload, bool $lock = false, array $coTeachers = []): array
    {
        $teacherId = (int) ($payload['teacher_id'] ?? 0);
        $branchId = (int) ($payload['branch_id'] ?? 0);
        if ($teacherId <= 0 || $branchId <= 0) {
            return [];
        }

        $scheduleDate = $payload['schedule_date'] ?? null;
        if (!$scheduleDate) {
            return [];
        }

        $startTime = $this->normalizeTime($payload['start_time'] ?? null);
        $endTime = $this->normalizeTime($payload['end_time'] ?? null);
        if (!$startTime || !$endTime) {
            return [];
        }

        $date = Carbon::parse((string) $scheduleDate)->toDateString();
        $dayOfWeek = (int) Carbon::parse($date)->dayOfWeekIso;
        $slot = [
            'day_of_week' => $dayOfWeek,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'schedule_date' => $date,
        ];

        $classType = (string) ($payload['class_type'] ?? 'one_on_one');
        $roomId = isset($payload['room_id']) && $payload['room_id'] ? (int) $payload['room_id'] : null;
        $excludeScheduleId = isset($payload['exclude_schedule_id']) && $payload['exclude_schedule_id']
            ? (int) $payload['exclude_schedule_id']
            : null;
        $excludeStudentId = isset($payload['exclude_student_id']) && $payload['exclude_student_id']
            ? (int) $payload['exclude_student_id']
            : null;
        $excludeCourseId = isset($payload['exclude_course_id']) && $payload['exclude_course_id']
            ? (int) $payload['exclude_course_id']
            : null;
        // 試聽暫留 (in-app #575): converting a hold into its trial must not collide with the hold itself.
        $excludeTrialHoldId = !empty($payload['exclude_trial_hold_id']) ? (int) $payload['exclude_trial_hold_id'] : null;

        // Serialize same-room writers on rooms(id) before per-teacher rows to prevent AB-BA deadlocks.
        if ($lock && $roomId) { $this->loadRoom($roomId, true); }

        $entries = $this->buildTeacherDateOccupancyEntries(
            $teacherId,
            $branchId,
            $date,
            $excludeScheduleId,
            $excludeStudentId,
            $excludeCourseId,
            $startTime,
            $endTime,
            $lock,
            false,
            $excludeTrialHoldId
        );
        $overlaps = array_values(array_filter($entries, function ($entry) use ($startTime, $endTime) {
            return $this->timesOverlap($startTime, $endTime, (string) $entry['start_time'], (string) $entry['end_time']);
        }));

        $conflicts = [];

        $partnerOnly = !empty($payload['partner_capacity_only']);
        $teacherGroups = $partnerOnly ? $this->partnerOccupancyGroups($overlaps, $slot, $this->partnerCourseIds($overlaps, $branchId, $lock)) : [$overlaps];
        foreach ($teacherGroups as $group) {
            $teacherConflict = $this->buildTeacherCapacityConflict($classType, $slot, $group, $this->trialTargetFrom($payload));
            if ($teacherConflict) {
                $conflicts[] = $this->withConflictDates($teacherConflict, [$date], $slot);
                break;
            }
        }

        $roomOverlaps = [];
        if ($roomId) {
            foreach ($this->roomTeachersInWindow($roomId, $date, $date, $teacherId, $lock) as $roomTeacherId) {
                $entries = $this->buildTeacherDateOccupancyEntries($roomTeacherId, $branchId, $date,
                    $excludeScheduleId, $excludeStudentId, $excludeCourseId, $startTime, $endTime, $lock, true, $excludeTrialHoldId);
                foreach ($entries as $entry) {
                    if ((int) ($entry['room_id'] ?? 0) === $roomId && $this->timesOverlap($startTime, $endTime, $entry['start_time'], $entry['end_time'])) {
                        $roomOverlaps[] = $entry;
                    }
                }
            }
        }
        $roomGroups = $partnerOnly ? $this->partnerOccupancyGroups($roomOverlaps, $slot, $this->partnerCourseIds($roomOverlaps, $branchId, $lock)) : [$roomOverlaps];
        foreach ($roomGroups as $group) {
            $roomConflict = $this->buildRoomCapacityConflict($roomId, $slot, $group, $lock, $teacherId, $coTeachers);
            if ($roomConflict) {
                $conflicts[] = $this->withConflictDates($roomConflict, [$date], $slot);
                break;
            }
        }
        if ($cross = $this->crossCampusOccurrenceConflict($teacherId, $branchId, $date, $startTime, $endTime, $excludeScheduleId, $excludeStudentId, $excludeTrialHoldId)) {
            $conflicts[] = $cross;
        }

        return $conflicts;
    }

    private function partnerCourseIds(array $entries, int $campus, bool $lock): array
    {
        $ids = [];
        foreach ($entries as $row) {
            $id = (int) ($row['course_id'] ?? $row['source_id'] ?? 0);
            if ($id > 0) $ids[$id] = $id;
        }
        return $ids ? DB::table('StudentClass')->whereIntegerInRaw('ID', $ids)->where('teaching_campus_id', $campus)
            ->when($lock, fn ($q) => $q->sharedLock())->pluck('ID')->flip()->all() : [];
    }

    /** Legacy local edits enforce capacity at the instants when a partner lesson shares the teacher or room. */
    private function partnerOccupancyGroups(array $entries, array $slot, array $partners): array
    {
        if (!$partners) return [];
        $groups = [];
        foreach (array_unique(array_merge([$slot['start_time']], array_column($entries, 'start_time'))) as $start) {
            $time = max($slot['start_time'], $start);
            $present = array_filter($entries, fn ($row) => $row['start_time'] <= $time && $time < $row['end_time']);
            if (array_filter($present, fn ($row) => isset($partners[$row['course_id'] ?? $row['source_id']]))) $groups[] = array_values($present);
        }
        return $groups;
    }

    /**
     * One teacher cannot be at two campuses at once (campuses paired in perfflags.clash_exempt_campus_pairs are not
     * "another campus" to each other: TeachingCampus::sameSiteIds). Same-campus load is a capacity question (a 1-on-3 slot can
     * take more students); another campus at an overlapping time is always a conflict. Each other campus is read
     * with this guard's own live-lesson rules (leave, cancelled, stale and substituted-away rows do not count).
     * A lesson that already ended is never blocked (backfilling attendance, substitutes or bills must work); its clash
     * is only noted as a reminder for the response (notePastClash).
     * ponytail: other campuses are read without locks (no cross-campus lock order to deadlock on), so two campuses
     * booking the same teacher in the same second can both pass.
     */
    private function crossCampusOccurrenceConflict(int $teacherId, int $branchId, string $date, string $start, string $end, ?int $excludeScheduleId, ?int $excludeStudentId, ?int $excludeTrialHoldId): ?array
    {
        $ended = Carbon::parse($date . ' ' . $end)->lte(Carbon::now());
        foreach ($this->otherCampusesOf($teacherId, $branchId) as $campusId) {
            $entries = $this->buildTeacherDateOccupancyEntries($teacherId, $campusId, $date, $excludeScheduleId, $excludeStudentId,
                null, $start, $end, false, false, $excludeTrialHoldId);
            foreach ($entries as $entry) {
                if (($entry['teacher_occupancy'] ?? true) && $this->timesOverlap($start, $end, (string) $entry['start_time'], (string) $entry['end_time'])) {
                    $conflict = $this->crossCampusPayload($campusId, $date, (string) $entry['start_time'], (string) $entry['end_time'], $date, $ended);
                    if (!$ended) {
                        return $conflict;
                    }
                    self::notePastClash($conflict['message']);

                    return null;
                }
            }
        }
        if ($ended && ($row = $this->pastLessonElsewhere($teacherId, $branchId, $date, $start, $end, $excludeStudentId))) {
            self::notePastClash($this->crossCampusPayload((int) $row->CampusID, $date, substr((string) $row->StartTime, 0, 5),
                substr((string) $row->EndTime, 0, 5), $date, true)['message']);
        }

        return null;
    }

    /**
     * A past lesson of the teacher's own course at another campus, including courses settled since (renewals set
     * Stop=1 on the old period, which the live occupancy read skips). Reminder only.
     * ponytail: contract teacher only — a past lesson the teacher gave as a substitute on a since-settled course is
     * missed, and one handed to a substitute may be flagged; fine for a non-blocking reminder.
     */
    private function pastLessonElsewhere(int $teacherId, int $branchId, string $date, string $start, string $end, ?int $excludeStudentId): ?object
    {
        return DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->where('sc.TeacherID', $teacherId)
            ->whereNotIn(DB::raw(StudentClass::teachingCampusSql()), \App\Support\TeachingCampus::sameSiteIds($branchId))
            ->where('cs.SessionDate', $date) // date column: plain equality keeps the (StudentClassID, SessionDate) index
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses())
            ->where('cs.StartTime', '<', $end . ':00')
            ->where('cs.EndTime', '>', $start . ':00')
            ->when($excludeStudentId, fn ($q) => $q->where('sc.StudentID', '!=', $excludeStudentId))
            ->orderBy('cs.StartTime')
            ->first([DB::raw(StudentClass::teachingCampusSql().' as CampusID'), 'cs.StartTime', 'cs.EndTime']);
    }

    /**
     * A weekly slot that overlaps the teacher at another campus: a weekly course still running in the edited window,
     * or a concrete future booking there (substitute, makeup, extra lesson, trial hold).
     */
    private function crossCampusRecurringConflict(array $elsewhere, array $slot, int $teacherId, int $branchId, ?string $startDate, ?string $endDate, ?int $excludeStudentId, array $substitutedDates = [], ?array &$concreteCache = null): ?array
    {
        $day = '每週' . mb_substr('一二三四五六日', (int) $slot['day_of_week'] - 1, 1);
        $campusOf = [];
        foreach ($elsewhere as $course) {
            $campusOf[(int) $course->ID] = (int) $course->CampusID;
        }
        foreach ($this->collectRecurringOverlaps($elsewhere, $slot) as $hit) {
            if ($substitutedDates) {
                $dates = $this->weeklySampleDates($slot, [$hit], [], $startDate, $endDate, $substitutedDates);
                if (!array_filter($dates, fn ($date) => $this->templatesOnDate([$hit], $date) !== [])) {
                    continue;
                }
            }
            return $this->crossCampusPayload($campusOf[$hit['source_id']] ?? 0, null, $hit['start_time'], $hit['end_time'], $day);
        }
        foreach ($this->otherCampusesOf($teacherId, $branchId) as $campusId) {
            $unused = [];
            foreach ($this->collectConcreteRecurringOverlaps($teacherId, $campusId, $slot, null, $startDate, $endDate, $excludeStudentId, [], [], $unused, null, null, $concreteCache) as $hit) {
                if (!isset($substitutedDates[$hit['schedule_date']]) && ($hit['teacher_occupancy'] ?? true)) {
                    return $this->crossCampusPayload($campusId, (string) $hit['schedule_date'], (string) $hit['start_time'], (string) $hit['end_time'], (string) $hit['schedule_date']);
                }
            }
        }

        return null;
    }

    /**
     * Cross-campus clash for one lesson of $course at $date $start-$end, for write paths that move or revive a single
     * lesson without the capacity guard (retime, restore). The teacher is whoever teaches that occurrence now
     * ($occurrenceStart = its current start time). Null when free or already ended.
     *
     * @return array<string, mixed>|null
     */
    public function crossCampusConflictForLesson(StudentClass $course, string $date, string $start, string $end, ?string $occurrenceStart = null): ?array
    {
        $campusId = $course->teachingCampusId();
        $date = Carbon::parse($date)->toDateString();
        $start = $this->normalizeTime($start);
        $end = $this->normalizeTime($end);
        if ($campusId <= 0 || !$start || !$end) {
            return null;
        }
        $teacherId = SubstituteScheduleService::teacherForOccurrence((int) $course->getKey(), $date,
            (int) $course->getAttribute('TeacherID'), $this->normalizeTime($occurrenceStart) ?? $start);

        return $teacherId > 0
            ? $this->crossCampusOccurrenceConflict($teacherId, $campusId, $date, $start, $end, null, (int) $course->getAttribute('StudentID') ?: null, null)
            : null;
    }

    /**
     * Cross-campus clash for the weekly slots of a course being created by a path without the capacity guard
     * (multi-subject package). $slots: day_of_week, start_time, end_time.
     *
     * @return array<string, mixed>|null
     */
    public function crossCampusWeeklyConflict(int $teacherId, int $branchId, array $slots, ?int $studentId, ?string $startDate, ?string $endDate): ?array
    {
        if ($teacherId <= 0 || $branchId <= 0) {
            return null;
        }
        $elsewhere = self::templatesActiveInWindow($this->loadTeacherRecurringCourses($teacherId, $branchId, null, $studentId, true), $startDate, $endDate);
        foreach ($this->normalizeSlots($slots) as $slot) {
            if ($cross = $this->crossCampusRecurringConflict($elsewhere, $slot, $teacherId, $branchId, $startDate, $endDate, $studentId)) {
                return $cross;
            }
        }

        return null;
    }

    /** 409 body every write path returns for a cross-campus clash (same shape as the course-edit conflict). */
    public static function crossCampusResponse(array $conflict): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'message' => $conflict['message'],
            'code' => 'teacher_schedule_conflict',
            'conflicts' => [$conflict],
        ], 409);
    }

    /** @var array<string, int[]> */
    private array $otherCampusCache = [];

    /**
     * Campuses other than $branchId where the teacher can have lessons: campus bindings, campuses of the teacher's
     * running courses (a course can outlive its binding), and of future schedule rows and held trial holds in the
     * teacher's name (a substitute may teach where they are not bound). A teacher of one campus costs four small
     * queries and no cross check.
     * ponytail: a makeup taught only through LearningRecord.TeacherID at an unbound, course-less campus is not found.
     *
     * @return int[]
     */
    private function otherCampusesOf(int $teacherId, int $branchId): array
    {
        $today = Carbon::today()->toDateString();

        return $this->otherCampusCache[$teacherId . '|' . $branchId] ??= DB::table('UserCampus')->where('UserID', $teacherId)->pluck('CampusID')
            ->merge(DB::table('StudentClass as sc')->join('Student as st', 'st.id', '=', 'sc.StudentID')
                ->where('sc.TeacherID', $teacherId)->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
                ->selectRaw(StudentClass::teachingCampusSql().' as teaching_campus')->distinct()->pluck('teaching_campus'))
            ->merge(DB::table('schedules as s')->leftJoin('StudentClass as sc', 'sc.ID', '=', 's.student_course_id')
                ->where('s.teacher_id', $teacherId)->where('s.status', 'scheduled')->where('s.schedule_date', '>=', $today)
                ->selectRaw('COALESCE(sc.teaching_campus_id, s.branch_id) as tc')->distinct()->pluck('tc'))
            ->merge(DB::table('trial_holds')->where('teacher_id', $teacherId)->where('status', \App\Models\TrialHold::HELD)
                ->where('hold_date', '>=', $today)->distinct()->pluck('campus_id'))
            ->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->diff(\App\Support\TeachingCampus::sameSiteIds($branchId))->sort()->values()->all();
    }

    /**
     * A successful write that saved a past lesson clashing with another campus carries the reminder in
     * X-Schedule-Warnings (URL-encoded, one per line, at most 3); the frontend shows it as a warning toast.
     */
    public static function attachPastClashHeader(\Illuminate\Http\Request $request, \Symfony\Component\HttpFoundation\Response $response): void
    {
        $notes = array_keys((array) $request->attributes->get(self::PAST_CLASH_ATTRIBUTE, []));
        // Pre-checks (…/check, …preview) save nothing, so "照樣儲存" would be wrong there; the real save repeats it.
        if ($notes !== [] && !$request->isMethodSafe() && $response->getStatusCode() < 300
            && !$request->is('api/*/check', 'api/*preview*')) {
            $response->headers->set(self::PAST_CLASH_HEADER, rawurlencode(implode("\n", array_slice($notes, 0, 3))));
        }
    }

    /** Remember a past-lesson clash message for this request (deduped); sent by attachPastClashHeader. */
    private static function notePastClash(string $message): void
    {
        $request = request();
        $notes = (array) $request->attributes->get(self::PAST_CLASH_ATTRIBUTE, []);
        $notes[$message] = true;
        $request->attributes->set(self::PAST_CLASH_ATTRIBUTE, $notes);
    }

    /** Busy intervals for candidate generation only. Confirmation reads occupancy again. */
    public function otherCampusBusyIntervals(int $teacherId, int $branchId, string $date, ?int $excludeStudentId): array
    {
        $busy = [];
        foreach ($this->otherCampusesOf($teacherId, $branchId) as $campusId) {
            foreach ($this->buildTeacherDateOccupancyEntries($teacherId, $campusId, $date, null, $excludeStudentId) as $entry) {
                if ($entry['teacher_occupancy'] ?? true) {
                    $busy[] = [$entry['start_time'], $entry['end_time']];
                }
            }
        }

        return $busy;
    }

    /**
     * Cross-campus check for one occurrence by a given teacher, for callers that skip the full guard (a substitute
     * recorded after the lesson). Future: returns the conflict. Ended: returns null and notes the reminder.
     *
     * @return array<string, mixed>|null
     */
    public function crossCampusConflict(int $teacherId, int $branchId, string $date, string $start, string $end, ?int $excludeStudentId = null): ?array
    {
        $start = $this->normalizeTime($start);
        $end = $this->normalizeTime($end);

        return $teacherId > 0 && $branchId > 0 && $start && $end
            ? $this->crossCampusOccurrenceConflict($teacherId, $branchId, Carbon::parse($date)->toDateString(), $start, $end, null, $excludeStudentId, null)
            : null;
    }

    /** @param  string  $day  a date, or 每週X for a weekly slot */
    private function crossCampusPayload(int $campusId, ?string $date, string $start, string $end, string $day, bool $past = false): array
    {
        $start = substr($start, 0, 5);
        $end = substr($end, 0, 5);
        $campus = (string) (DB::table('Campus')->where('id', $campusId)->value('name') ?? '其他');
        $campus = str_ends_with($campus, '分校') ? $campus : $campus . '分校';

        return [
            'type' => 'cross_campus',
            'campus_id' => $campusId,
            'schedule_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'message' => $past
                ? sprintf('提醒：這位老師 %s %s~%s 同時在「%s」也有課。已上完的課照樣儲存，請確認哪一邊的紀錄才對。', $day, $start, $end, $campus)
                : sprintf('這位老師 %s %s~%s 已在「%s」有課，同一時間不能排在兩個分校。請改時段或改老師。', $day, $start, $end, $campus)
                    // #5631 (in-app #596): a student joining the teacher's class at the other campus is recorded after the lesson.
                    . ($date ? '若學生是到該分校跟著這堂課補課，請上完課後再用「調課」登記。' : ''),
        ];
    }

    /** In the write transaction, verify the teacher, room and student can occupy the resulting slot. */
    public function checkBookingChange(StudentClass $course, ClassSession $session, string $responseCode,
        ?string $previousStart = null, bool $partnerCapacityOnly = false): void
    {
        $date = Carbon::parse($session->SessionDate)->toDateString();
        $start = (string) $session->StartTime;
        $end = (string) $session->EndTime;
        if (!$start || !$end) {
            return;
        }
        $ended = Carbon::parse($date.' '.$end)->lte(now());
        if ($ended) {
            $this->crossCampusConflictForLesson($course, $date, $start, $end, $previousStart);
            return;
        }
        $campus = $course->teachingCampusId();
        $conflicts = $this->validateCourseOccurrence(
            $course, $campus, $date, $start, $end, true, ['date' => $date, 'start_time' => $previousStart ?? $start], $partnerCapacityOnly
        );
        if ($conflicts) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'code' => $responseCode, 'message' => $conflicts[0]['message'], 'conflicts' => $conflicts,
            ], 409));
        }
        $locked = $course->exists ? (StudentClass::query()->whereKey($course->getKey())->lockForUpdate()->first() ?? $course) : $course;
        $studentConflict = app(ClassSessionMaterializationService::class)->findStudentSlotConflict($locked, $date, $start, $end, lock: true, outsideCampus: $locked->teachingCampusId());
        if ($studentConflict) {
            throw $studentConflict;
        }
    }

    /**
     * Teacher/room conflicts for one new session of an existing course: the course
     * supplies teacher, class type, room, and the self-exclusions (same course and
     * same student never conflict with themselves).
     *
     * @param  array{date: string, start_time: string}|null  $sourceOccurrence Server-owned source of a moved lesson.
     * @return array<int, array<string, mixed>>
     */
    public function validateCourseOccurrence(\App\Models\StudentClass $course, int $branchId, string $date, string $startTime, string $endTime, bool $lock = false, ?array $sourceOccurrence = null, bool $partnerCapacityOnly = false): array
    {
        $teachingCampus = (int) $course->getAttribute('teaching_campus_id');
        $trialTarget = $course->getAttribute('trial_target_class_type');
        if ($lock && $course->exists) {
            // Protect proposed metadata keys; defer clustered X until after shared occupancy.
            $currentQuery = \App\Models\StudentClass::query()->whereKey($course->getKey());
            $currentQuery
                ->from(DB::raw('StudentClass FORCE INDEX (idx_sc_current_metadata)'))
                ->select(['ID', 'StudentID', 'TeacherID', 'ClassType', 'room_id'])
                ->sharedLock();
            $currentCourse = $currentQuery->first();
            if (!$currentCourse instanceof \App\Models\StudentClass) {
                throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(\App\Models\StudentClass::class, [$course->getKey()]);
            }
            $course = $currentCourse;
        }
        $teacherId = (int) $course->getAttribute('TeacherID');
        if ($sourceOccurrence !== null) {
            // Resolve after the current metadata read: reloading a cloned course
            // must not replace its source occurrence's substitute with the contract teacher.
            $teacherId = SubstituteScheduleService::teacherForOccurrence(
                (int) $course->getKey(), $sourceOccurrence['date'], $teacherId, $sourceOccurrence['start_time'], $lock
            );
        }
        $proposal = [
            'teacher_id' => $teacherId,
            'partner_capacity_only' => $partnerCapacityOnly,
            'class_type' => (string) ($course->getAttribute('ClassType') ?: 'one_on_one'),
            'trial_target_class_type' => $trialTarget,
            'room_id' => $course->getAttribute('room_id') ? (int) $course->getAttribute('room_id') : null,
            'branch_id' => $teachingCampus ?: $branchId,
            'schedule_date' => $date,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'exclude_course_id' => (int) $course->getAttribute('ID') ?: null,
            'exclude_student_id' => (int) ($course->getAttribute('StudentID') ?? 0) ?: null,
        ];
        $conflicts = $this->validateScheduleOccurrence($proposal, $lock);
        if ($lock && $course->exists) {
            $lockedCourse = StudentClass::query()->whereKey($course->getKey())->lockForUpdate()->firstOrFail();
            // Keep the covering metadata read above. A campus change between preview
            // and the final course lock requires checking occupancy at the current site.
            if ((int) $lockedCourse->getAttribute('teaching_campus_id') !== $teachingCampus) {
                $proposal['branch_id'] = $lockedCourse->teachingCampusId();
                if ($lockedCourse->teaching_campus_id) {
                    $proposal['partner_capacity_only'] = false;
                }
                $conflicts = $this->validateScheduleOccurrence($proposal, true);
            }
        }
        return $conflicts;
    }

    /**
     * Does the course's student already have another live session overlapping the slot?
     * Occupancy: that student's sessions on the date, excluding futureReservationExclusionStatuses;
     * rows of OTHER stopped courses are ignored, the course's own rows always count.
     * The refusal is explained in the shared conflict shape (type, date, message, overlap_details) so the caller can tell which
     * lesson holds the slot (in-app #530). Rows are the course student's own sessions, so
     * they never cross the campus the caller was already authorised for. Null = no overlap.
     *
     * @return array<string, mixed>|null
     */
    public function studentOverlapConflict(\App\Models\StudentClass $course, string $date, string $startTime, string $endTime, array $sharedIds = []): ?array
    {
        $entries = $this->studentOverlapEntries($course, $date, $startTime, $endTime);
        if ($sharedIds) $entries = array_values(array_filter($entries, fn ($e) => !in_array($e['source_id'], $sharedIds, true)));
        if ($entries === []) {
            return null;
        }

        $payload = $this->overlapPayload($entries);
        $courseId = (int) $course->getKey();
        $ownById = [];
        foreach ($entries as $entry) {
            $ownById[(int) $entry['source_id']] = (int) $entry['course_id'] === $courseId;
        }
        $payload['overlap_details'] = array_map(
            fn (array $detail) => $detail + ['same_contract' => $ownById[(int) $detail['source_id']] ?? false],
            $payload['overlap_details']
        );

        $first = $payload['overlap_details'][0];
        $label = trim(($first['subject_name'] !== '' ? $first['subject_name'] : '課程')
            . ($first['course_period'] !== '' ? '（' . $first['course_period'] . '）' : ''));
        $more = count($payload['overlap_details']) > 1 ? sprintf('等 %d 堂', count($payload['overlap_details'])) : '';

        return [
            'type' => 'student_overlap',
            'date' => $date,
            'message' => sprintf(
                '學生在 %s %s–%s 已有%s%s%s，與這個時段重疊',
                $date,
                substr($first['start_time'], 0, 5),
                substr($first['end_time'], 0, 5),
                $first['same_contract'] ? '本合約的' : '另一份合約的',
                $label,
                $more
            ),
        ] + $payload;
    }

    /**
     * @return array<int, array{source: string, source_id: int, course_id: int, student_id: int, start_time: string, end_time: string}>
     */
    private function studentOverlapEntries(\App\Models\StudentClass $course, string $date, string $startTime, string $endTime): array
    {
        $rows = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->where('sc.StudentID', (int) $course->getAttribute('StudentID'))
            ->whereDate('cs.SessionDate', $date)
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses())
            ->where(function ($query) use ($course) {
                $query->where('sc.Stop', 0)->orWhereNull('sc.Stop')
                    ->orWhere('cs.StudentClassID', (int) $course->getKey());
            })
            ->orderBy('cs.StartTime')->orderBy('cs.id')
            ->select(['cs.id', 'cs.StudentClassID', 'cs.StartTime', 'cs.EndTime'])
            ->get();
        $entries = [];
        foreach ($rows as $row) {
            if ($this->timesOverlap($startTime, $endTime, (string) $row->StartTime, (string) $row->EndTime)) {
                $entries[] = [
                    'source' => 'class_session',
                    'source_id' => (int) $row->id,
                    'course_id' => (int) $row->StudentClassID,
                    'student_id' => (int) $course->getAttribute('StudentID'),
                    'start_time' => (string) $row->StartTime,
                    'end_time' => (string) $row->EndTime,
                ];
            }
        }

        return $entries;
    }

    /**
     * Validate many concrete occurrences with one shared payload; every conflict is
     * tagged with the proposed date/time. Single conflict shape for write paths.
     *
     * @param  array<string, mixed>  $base   teacher_id, class_type, room_id, branch_id, exclude_*
     * @param  iterable<array{date: string, start_time: string, end_time: string}>  $slots
     * @param  bool  $dedupe  collapse repeats of the same type/date/time/room (edit paths)
     * @param  bool  $lock  read occupancy with row locks; call inside the write transaction (TD-094)
     * @return array<int, array<string, mixed>>
     */
    public function validateOccurrences(array $base, iterable $slots, bool $dedupe = false, bool $lock = false, array $coTeachers = []): array
    {
        $out = [];
        $seen = [];
        foreach ($slots as $slot) {
            $conflicts = $this->validateScheduleOccurrence($base + [
                'schedule_date' => $slot['date'],
                'start_time' => $slot['start_time'],
                'end_time' => $slot['end_time'],
            ], $lock, $coTeachers);
            $start = substr((string) $slot['start_time'], 0, 5);
            $end = substr((string) $slot['end_time'], 0, 5);
            foreach ($conflicts as $conflict) {
                if ($dedupe) {
                    $key = implode('|', [(string) ($conflict['type'] ?? ''), $slot['date'], $start, $end, (string) ($conflict['room_id'] ?? '')]);
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                }
                $out[] = array_merge(['date' => $slot['date'], 'proposed_time' => $start . '-' . $end], $conflict);
            }
        }

        return $out;
    }

    /**
     * in-app #426: the incoming trial's target class type; only meaningful for trials.
     *
     * @param  array<string, mixed>  $payload
     */
    private function trialTargetFrom(array $payload): ?string
    {
        $target = (string) ($payload['trial_target_class_type'] ?? '');

        return ($payload['class_type'] ?? '') === 'trial' && $target !== '' ? $target : null;
    }

    private function capacityForClassType(?string $classType): int
    {
        return ClassTypeCapacity::for($classType);
    }

    private function classTypeLabel(?string $classType): string
    {
        return match ((string) $classType) {
            'one_on_one' => '一對一',
            'one_on_two' => '一對二',
            'one_on_three' => '一對三',
            'tutoring' => '輔導',
            'trial' => '試聽',
            default => (string) ($classType ?: '課程'),
        };
    }

    /**
     * @param  array<int, mixed>  $slots
     * @return array<int, array<string, mixed>>
     */
    private function normalizeSlots(array $slots): array
    {
        $normalized = [];
        foreach ($slots as $slot) {
            if (!is_array($slot)) {
                continue;
            }
            $dow = (int) ($slot['day_of_week'] ?? 0);
            if ($dow === 0) {
                $dow = 7;
            }
            if ($dow < 1 || $dow > 7) {
                continue;
            }

            $start = $this->normalizeTime($slot['start_time'] ?? null);
            $end = $this->normalizeTime($slot['end_time'] ?? null);
            if (!$start || !$end) {
                continue;
            }

            $normalized[] = [
                'day_of_week' => $dow,
                'start_time' => $start,
                'end_time' => $end,
            ];
        }

        return $normalized;
    }

    private function normalizeTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $raw = trim((string) $value);
        if (preg_match('/^(\d{1,2}):(\d{2})/', $raw, $matches)) {
            $h = max(0, min(23, (int) $matches[1]));
            $m = max(0, min(59, (int) $matches[2]));
            return sprintf('%02d:%02d', $h, $m);
        }

        try {
            return Carbon::parse($raw)->format('H:i');
        } catch (\Throwable) {
            return null;
        }
    }

    private function addMinutes(string $time, int $minutes): string
    {
        return Carbon::createFromFormat('H:i', $time)->addMinutes($minutes)->format('H:i');
    }

    /**
     * @return array<int, object>
     */
    private function loadTeacherRecurringCourses(
        int $teacherId,
        int $branchId,
        ?int $excludeStudentClassId = null,
        ?int $excludeStudentId = null,
        bool $otherCampuses = false,
        ?int $otherTeachersInRoom = null
    ): array {
        $query = DB::table('StudentClass as sc')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->where('sc.TeacherID', $otherTeachersInRoom ? '!=' : '=', $teacherId)
            ->when($otherTeachersInRoom, fn ($q) => $q->where('sc.room_id', $otherTeachersInRoom))
            ->when($otherCampuses, fn ($q) => $q->whereNotIn(DB::raw(StudentClass::teachingCampusSql()), \App\Support\TeachingCampus::sameSiteIds($branchId)),
                fn ($q) => $q->whereIn(DB::raw(StudentClass::teachingCampusSql()), \App\Support\TeachingCampus::sameSiteIds($branchId)))
            // In-app #373: used-up count courses no longer hold a weekly seat (F8 single rule).
            ->tap(fn ($q) => StudentClass::applyHoldsTemplateSeat($q, 'sc'))
            // #5588 B3 (Founder 2026-12-08, option 1): an idle count course frees its weekly slot at other campuses.
            ->when($otherCampuses, fn ($q) => StudentClass::applyNotIdleCountSeat($q, 'sc'))
            ->select([
                'sc.ID',
                'sc.StudentID',
                'sc.TeacherID',
                DB::raw(StudentClass::teachingCampusSql().' as CampusID'),
                'sc.ClassType',
                'sc.room_id',
                'sc.SessionDuration',
                'sc.StartDate',
                'sc.EndDate',
                'sc.ScheduleMode',
                'sc.week',
                'sc.week1',
                'sc.week2',
                'sc.week3',
                'sc.week4',
                'sc.week5',
                'sc.week6',
                'sc.time',
                'sc.time1',
                'sc.time2',
                'sc.time3',
                'sc.time4',
                'sc.time5',
                'sc.time6',
            ]);

        if ($excludeStudentClassId) {
            $query->where('sc.ID', '!=', $excludeStudentClassId);
        }
        if ($excludeStudentId) {
            $query->where('sc.StudentID', '!=', $excludeStudentId);
        }

        return $query->get()->all();
    }

    /**
     * Drop weekly templates whose contract dates cannot meet the edited window
     * (from max(today, start) to end). A date-mode contract that ended before the
     * window no longer holds a seat (in-app #401/#402); count-mode end dates are
     * estimates, so those stay governed by RemainingSessions.
     *
     * @param  array<int, object>  $teacherCourses
     * @return array<int, object>
     */
    public static function templatesActiveInWindow(array $teacherCourses, ?string $startDate, ?string $endDate): array
    {
        $today = Carbon::today()->toDateString();
        $horizonStart = ($startDate && $startDate > $today) ? substr($startDate, 0, 10) : $today;
        $windowEnd = $endDate ? substr($endDate, 0, 10) : null;

        return array_values(array_filter($teacherCourses, function (object $course) use ($horizonStart, $windowEnd): bool {
            $courseEnd = $course->EndDate ? substr((string) $course->EndDate, 0, 10) : null;
            // A null/blank mode is legacy count mode everywhere else (applyHoldsTemplateSeat keeps it).
            $mode = trim((string) ($course->ScheduleMode ?? '')) ?: 'count';
            if ($mode !== 'count' && $courseEnd && $courseEnd < $horizonStart) {
                return false;
            }
            $courseStart = $course->StartDate ? substr((string) $course->StartDate, 0, 10) : null;

            return !($windowEnd && $courseStart && $courseStart > $windowEnd);
        }));
    }

    /**
     * @param  array<int, object>  $teacherCourses
     * @param  array<string, mixed>  $slot
     * @return array<int, array<string, mixed>>
     */
    private function collectRecurringOverlaps(array $teacherCourses, array $slot): array
    {
        $overlaps = [];
        foreach ($teacherCourses as $course) {
            foreach ($this->extractCourseSlots($course) as $existingSlot) {
                if ((int) $existingSlot['day_of_week'] !== (int) $slot['day_of_week']) {
                    continue;
                }

                if (!$this->timesOverlap(
                    (string) $slot['start_time'],
                    (string) $slot['end_time'],
                    (string) $existingSlot['start_time'],
                    (string) $existingSlot['end_time']
                )) {
                    continue;
                }

                $overlaps[] = [
                    'source' => 'student_class',
                    'room_teacher_id' => (int) $course->TeacherID,
                    'source_id' => (int) ($course->ID ?? 0),
                    'day_of_week' => (int) $existingSlot['day_of_week'],
                    'student_id' => (int) ($course->StudentID ?? 0),
                    'class_type' => (string) ($course->ClassType ?? 'one_on_one'),
                    'room_id' => $course->room_id ? (int) $course->room_id : null,
                    'start_time' => (string) $existingSlot['start_time'],
                    'end_time' => (string) $existingSlot['end_time'],
                    'course_start_date' => $course->StartDate ? substr((string) $course->StartDate, 0, 10) : null,
                    'course_end_date' => ($course->ScheduleMode === 'date' && $course->EndDate)
                        ? substr((string) $course->EndDate, 0, 10) : null,
                ];
            }
        }

        return $overlaps;
    }

    /**
     * Final same-day layout of one course after ContractSessionSchedule::planSameDayRemap(): moved rows at their target slot, every other
     * live own row (locked, excess, exception, non-scheduled) where it is, plus each slot no row already starts at
     * (the reflow fills it). Capacity counting dedupes the course's own student, so a course overlapping itself
     * must be caught here. Times compare on their H:i prefix.
     *
     * @param  array<int, array{id:int, start:string, end:string}>  $rowsOnDate  live rows of one course on one date
     * @param  array<int, array<string, mixed>>  $moves  ContractSessionSchedule::planSameDayRemap()['moves']
     * @param  array<int, array<string, mixed>>  $daySlots  each with 'start' and 'end'
     * @return array<int, array{0: string, 1: string}> overlapping pairs as 'H:i-H:i'
     */
    public static function planSelfOverlaps(array $rowsOnDate, array $moves, array $daySlots): array
    {
        $hm = fn ($t) => substr((string) $t, 0, 5);
        // The sync skips a move whose target start a staying row still holds (uq_class_session_slot); that row then
        // stays too. ponytail: models the batch outcome, not the one-by-one fallback order.
        do {
            $held = [];
            foreach ($rowsOnDate as $r) {
                if (!isset($moves[(int) $r['id']])) {
                    $held[$hm($r['start'])] = true;
                }
            }
            $before = count($moves);
            $moves = array_filter($moves, fn ($s) => !isset($held[$hm($s['start'])]));
        } while (count($moves) < $before);

        $final = [];
        foreach ($rowsOnDate as $r) {
            $at = $moves[(int) $r['id']] ?? $r;
            $final[] = [$hm($at['start']), $hm($at['end'])];
        }
        $pairs = [];
        foreach ($daySlots as $s) {
            $sameStart = array_filter($final, fn ($f) => $f[0] === $hm($s['start']));
            if (!$sameStart) {
                $final[] = [$hm($s['start']), $hm($s['end'])];
                continue;
            }
            // A staying row holds this start with another duration: when the edit remaps this day, that slot can't be
            // realized (unique start key). Days without moves keep their existing layout untouched.
            foreach ($moves === [] ? [] : $sameStart as $f) {
                if ($f[1] !== $hm($s['end'])) {
                    $pairs[] = [$f[0] . '-' . $f[1], $hm($s['start']) . '-' . $hm($s['end'])];
                }
            }
        }

        foreach ($final as $i => $a) {
            foreach (array_slice($final, $i + 1) as $b) {
                if ($a[0] < $b[1] && $b[0] < $a[1]) {
                    $pairs[] = [$a[0] . '-' . $a[1], $b[0] . '-' . $b[1]];
                }
            }
        }

        return $pairs;
    }

    /**
     * Global-remap edit (#3502): own rows ContractSessionSchedule::planFutureSync() moves never block at their old
     * slot; on each date of this weekday the rows that stay plus the rows the remap lands there must not overlap.
     *
     * @param  array<int, array{date:string, start:string, end:string}>  $remapMoves
     * @param  array<string, array<int, array{id:int, start:string, end:string}>>  $ownByDate  own 'scheduled' rows
     * @param  array<string, array<int, array{id:int, start:string, end:string}>>  $ownLiveByDate  own live rows on this weekday
     */
    private function collectRemapSelfOverlaps(array $remapMoves, array $ownByDate, array $ownLiveByDate, int $dow, string $horizonStart, ?string $endDate, array &$remappedIds, array &$movedScheduleKeys, array &$selfOverlaps): void
    {
        foreach ($ownByDate as $d => $rows) {
            foreach ($rows as $r) {
                if (isset($remapMoves[$r['id']])) {
                    $remappedIds[$r['id']] = true;
                    $movedScheduleKeys[$d . '|' . $r['start']] = true;
                }
            }
        }
        $final = [];
        foreach ($ownLiveByDate as $d => $rows) {
            foreach ($rows as $r) {
                if (!isset($remapMoves[$r['id']])) {
                    $final[$d][] = [substr($r['start'], 0, 5), substr($r['end'], 0, 5)];
                }
            }
        }
        foreach ($remapMoves as $t) {
            if ((int) Carbon::parse($t['date'])->dayOfWeekIso === $dow && $t['date'] >= $horizonStart && (!$endDate || $t['date'] <= $endDate)) {
                $final[$t['date']][] = [substr($t['start'], 0, 5), substr($t['end'], 0, 5)];
            }
        }
        foreach ($final as $d => $layout) {
            foreach ($layout as $i => $a) {
                foreach (array_slice($layout, $i + 1) as $b) {
                    if ($a[0] < $b[1] && $b[0] < $a[1]) {
                        $selfOverlaps[$d] = [$a[0] . '-' . $a[1], $b[0] . '-' . $b[1]];
                        continue 3;
                    }
                }
            }
        }
    }

    /**
     * Batch-load schedules and ClassSession rows for one validateRecurringCourse() call so
     * multi-slot / multi-room-teacher / multi-campus checks do not trigger N+1 queries (#6350).
     *
     * @param  list<int>  $teacherIds
     * @param  list<int>  $campusIds
     * @param  array<string, array<string, mixed>>  $concreteCache
     */
    private function preloadConcreteRecurringWindows(
        array $teacherIds,
        array $campusIds,
        string $horizonStart,
        ?string $endDate,
        ?int $onlyRoom,
        array &$concreteCache
    ): void {
        $teacherIds = array_values(array_unique(array_filter(array_map('intval', $teacherIds), static fn (int $id) => $id > 0)));
        if ($teacherIds === [] || $campusIds === []) {
            return;
        }

        $siteGroups = [];
        $allSiteIds = [];
        foreach ($campusIds as $campusId) {
            $siteIds = \App\Support\TeachingCampus::sameSiteIds((int) $campusId);
            sort($siteIds);
            $siteKey = implode(',', $siteIds);
            if (!isset($siteGroups[$siteKey])) {
                $siteGroups[$siteKey] = $siteIds;
                foreach ($siteIds as $id) {
                    $allSiteIds[$id] = $id;
                }
            }
        }
        $allSiteIds = array_values($allSiteIds);
        if ($allSiteIds === []) {
            return;
        }

        $roomKey = $onlyRoom ? (string) $onlyRoom : '';
        $endKey = $endDate ?? '';
        $missingTeachers = [];
        $missingSites = [];
        foreach ($teacherIds as $tId) {
            foreach ($siteGroups as $siteKey => $siteIds) {
                $winKey = "{$tId}|{$siteKey}|{$horizonStart}|{$endKey}|{$roomKey}";
                if (!isset($concreteCache['windows'][$winKey])) {
                    $missingTeachers[$tId] = $tId;
                    $missingSites[$siteKey] = $siteIds;
                }
            }
        }
        if ($missingTeachers === []) {
            return;
        }

        $queryTeacherIds = array_values($missingTeachers);
        $querySiteIds = [];
        foreach ($missingSites as $siteIds) {
            foreach ($siteIds as $id) {
                $querySiteIds[$id] = $id;
            }
        }
        $querySiteIds = array_values($querySiteIds);

        $scheduleRowsQuery = DB::table('schedules')->leftJoin('StudentClass as sc_tc', 'sc_tc.ID', '=', 'schedules.student_course_id')
            ->whereIn(DB::raw('COALESCE(sc_tc.teaching_campus_id, schedules.branch_id)'), $querySiteIds)
            ->whereIn('schedules.teacher_id', $queryTeacherIds)
            ->whereDate('schedules.schedule_date', '>=', $horizonStart);
        if ($onlyRoom) {
            $scheduleRowsQuery->where('sc_tc.room_id', $onlyRoom);
        }
        if ($endDate) {
            $scheduleRowsQuery->whereDate('schedules.schedule_date', '<=', $endDate);
        }
        SubstituteScheduleService::excludeLeaveAnchors($scheduleRowsQuery);
        $allScheduleRows = $scheduleRowsQuery->select([
            'schedules.id', 'schedules.teacher_id', 'schedules.student_id', 'schedules.schedule_date',
            'schedules.status', 'schedules.start_time', 'schedules.end_time', 'schedules.class_type',
            'schedules.student_course_id', 'schedules.original_schedule_id', 'schedules.type',
            DB::raw('COALESCE(sc_tc.teaching_campus_id, schedules.branch_id) as resolved_campus_id'),
        ])->get();

        $schedulesByBucket = [];
        foreach ($allScheduleRows as $row) {
            $tId = (int) $row->teacher_id;
            $cId = (int) $row->resolved_campus_id;
            foreach ($missingSites as $siteKey => $siteIds) {
                if (in_array($cId, $siteIds, true)) {
                    $schedulesByBucket[$tId][$siteKey][] = $row;
                }
            }
        }

        $classSessionsQuery = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->when($onlyRoom, fn ($q) => $q->where('sc.room_id', $onlyRoom))
            ->whereIn('sc.TeacherID', $queryTeacherIds)
            ->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->whereIn(DB::raw(StudentClass::teachingCampusSql()), $querySiteIds)
            ->whereDate('cs.SessionDate', '>=', $horizonStart)
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses());
        if ($endDate) {
            $classSessionsQuery->whereDate('cs.SessionDate', '<=', $endDate);
        }
        $allClassSessions = $classSessionsQuery->select([
            'cs.id as class_session_id', 'cs.StudentClassID', 'cs.IsContractException',
            'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'cs.Status',
            'sc.StudentID', 'sc.ClassType', 'sc.room_id', 'sc.TeacherID as contract_teacher_id',
            DB::raw(StudentClass::teachingCampusSql().' as resolved_campus_id'),
        ])->get();

        $sessionsByBucket = [];
        foreach ($allClassSessions as $row) {
            $tId = (int) $row->contract_teacher_id;
            $cId = (int) $row->resolved_campus_id;
            foreach ($missingSites as $siteKey => $siteIds) {
                if (in_array($cId, $siteIds, true)) {
                    $sessionsByBucket[$tId][$siteKey][] = $row;
                }
            }
        }

        $allSessionTeachers = $allClassSessions->isNotEmpty()
            ? SubstituteScheduleService::teachersForOccurrences(array_map(fn ($row) => [
                'course_id' => (int) $row->StudentClassID, 'date' => substr((string) $row->SessionDate, 0, 10),
                'start_time' => (string) $row->StartTime, 'contract_teacher_id' => (int) $row->contract_teacher_id,
            ], $allClassSessions->all()))
            : [];

        $staleFilter = app(StaleScheduleExceptionFilter::class);
        foreach ($queryTeacherIds as $tId) {
            foreach ($missingSites as $siteKey => $_siteIds) {
                $winKey = "{$tId}|{$siteKey}|{$horizonStart}|{$endKey}|{$roomKey}";
                if (isset($concreteCache['windows'][$winKey])) {
                    continue;
                }

                $bucketSchedules = $schedulesByBucket[$tId][$siteKey] ?? [];
                $freed = $bucketSchedules !== [] ? SubstituteScheduleService::freedOccurrences(collect($bucketSchedules)) : [];
                $scheduledByDate = [];
                foreach ($bucketSchedules as $row) {
                    $date = substr((string) $row->schedule_date, 0, 10);
                    $key = SubstituteScheduleService::occurrenceKey((int) $row->student_course_id, $date, (string) $row->start_time);
                    if ($date && $row->status === 'scheduled' && !isset($freed[$key])) {
                        $scheduledByDate[$date][] = $row;
                    }
                }

                $filteredScheduledRows = [];
                foreach ($scheduledByDate as $d => $rowsOnDate) {
                    foreach ($staleFilter->rejectStale($rowsOnDate, $d) as $r) {
                        $filteredScheduledRows[] = $r;
                    }
                }

                // Same H1/#4245 provenance filter as buildTeacherDateOccupancyEntries: teacher+slot
                // edits reach this path via StudentClassController → validateRecurringCourse.
                $recurringCourseMeta = $filteredScheduledRows !== [] ? $this->loadCourseTeacherMeta(array_map(
                    static fn ($r) => (int) ($r->student_course_id ?? 0),
                    $filteredScheduledRows
                )) : [];
                $filteredScheduledRows = $filteredScheduledRows !== []
                    ? $this->withoutDeletedCourseSchedules($filteredScheduledRows, $recurringCourseMeta)
                    : [];
                $scheduleTeachers = $filteredScheduledRows !== []
                    ? $this->scheduleTeachers($filteredScheduledRows, $recurringCourseMeta, $tId)
                    : [];
                $filteredScheduledRows = array_values(array_filter(
                    $filteredScheduledRows,
                    fn ($row) => $this->scheduleRowOccupiesQueriedTeacher(
                        $row,
                        $tId,
                        $recurringCourseMeta[(int) ($row->student_course_id ?? 0)] ?? null,
                        $scheduleTeachers[SubstituteScheduleService::occurrenceKey((int) $row->student_course_id, (string) $row->schedule_date, (string) $row->start_time)] ?? $tId,
                        true
                    )
                ));

                $bucketSessions = $sessionsByBucket[$tId][$siteKey] ?? [];

                $concreteCache['windows'][$winKey] = [
                    'freed' => $freed,
                    'filteredScheduledRows' => $filteredScheduledRows,
                    'recurringCourseMeta' => $recurringCourseMeta,
                    'scheduleTeachers' => $scheduleTeachers,
                    'classSessions' => $bucketSessions,
                    'sessionTeachers' => $allSessionTeachers,
                ];
            }
        }
    }

    /**
     * Collect concrete future session/schedule overlaps for a recurring slot.
     * Enforces bounded self-exclusion: a session belonging to $excludeStudentClassId
     * is excluded ONLY if its start_time and end_time match the recurring slot.
     * Overlapping sessions at non-matching times, or sessions from other courses/students,
     * are retained as true conflicts.
     *
     * @param  array<string, mixed>  $slot
     * @param  array<string, array<string, mixed>>|null  $concreteCache
     * @return array<int, array<string, mixed>>
     */
    private function collectConcreteRecurringOverlaps(
        int $teacherId,
        int $branchId,
        array $slot,
        ?int $excludeStudentClassId = null,
        ?string $startDate = null,
        ?string $endDate = null,
        ?int $excludeStudentId = null,
        array $daySlots = [],
        array $locked = [],
        array &$selfOverlaps = [],
        ?array $remapMoves = null,
        ?int $onlyRoom = null,
        ?array &$concreteCache = null
    ): array {
        $dow = (int) ($slot['day_of_week'] ?? 0);
        $slotStart = (string) ($slot['start_time'] ?? '');
        $slotEnd = (string) ($slot['end_time'] ?? '');
        if ($dow < 1 || $dow > 7 || $slotStart === '' || $slotEnd === '') {
            return [];
        }

        $today = Carbon::today()->toDateString();
        $horizonStart = ($startDate && $startDate > $today) ? $startDate : $today;
        if ($endDate && $endDate < $horizonStart) {
            return [];
        }

        $localCache = ['windows' => [], 'own' => [], 'makeups' => [], 'holds' => []];
        if ($concreteCache === null) {
            $cache = &$localCache;
        } else {
            $cache = &$concreteCache;
        }

        $siteIds = \App\Support\TeachingCampus::sameSiteIds($branchId);
        sort($siteIds);
        $siteKey = implode(',', $siteIds);
        $winKey = "{$teacherId}|{$siteKey}|{$horizonStart}|" . ($endDate ?? '') . '|' . ($onlyRoom ? (string) $onlyRoom : '');
        if (!isset($cache['windows'][$winKey])) {
            $this->preloadConcreteRecurringWindows([$teacherId], [$branchId], $horizonStart, $endDate, $onlyRoom, $cache);
        }
        $window = $cache['windows'][$winKey];
        $freed = $window['freed'];
        $filteredScheduledRows = $window['filteredScheduledRows'];
        $recurringCourseMeta = $window['recurringCourseMeta'];
        $scheduleTeachers = $window['scheduleTeachers'];
        $classSessions = $window['classSessions'];
        $sessionTeachers = $window['sessionTeachers'];

        $overlaps = [];
        $seenKeys = [];
        // Own rows the edit moves to a new slot (same plan as ContractSessionSchedule::syncFutureScheduledSessionTimes()) never block it;
        // rows the plan leaves in place keep conflicting. Their paired schedules rows move with them.
        $remappedIds = [];
        $movedScheduleKeys = [];
        if ($excludeStudentClassId) {
            $ownByDate = [];
            $ownLiveByDate = [];
            // The edited course's own rows, independent of the teacher filter: an edit that also changes the
            // teacher still moves the course's existing sessions.
            $ownKey = "{$excludeStudentClassId}|{$horizonStart}|" . ($endDate ?? '');
            if (!isset($cache['own'][$ownKey])) {
                $ownQuery = DB::table('ClassSession as cs')
                    ->where('cs.StudentClassID', $excludeStudentClassId)
                    ->whereDate('cs.SessionDate', '>=', $horizonStart)
                    ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses());
                if ($endDate) {
                    $ownQuery->whereDate('cs.SessionDate', '<=', $endDate);
                }
                $cache['own'][$ownKey] = $ownQuery->get(['cs.id as class_session_id', 'cs.IsContractException', 'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'cs.Status'])->all();
            }
            foreach ($cache['own'][$ownKey] as $row) {
                $d = substr((string) $row->SessionDate, 0, 10);
                $r = [
                    'id' => (int) $row->class_session_id,
                    'start' => (string) $this->normalizeTime($row->StartTime),
                    'end' => (string) $this->normalizeTime($row->EndTime),
                    'exception' => (bool) $row->IsContractException,
                ];
                if ((int) Carbon::parse($d)->dayOfWeekIso === $dow && $r['start'] !== '' && $r['end'] !== '') {
                    $ownLiveByDate[$d][] = $r;
                }
                // The sync only touches 'scheduled' rows.
                if (strtolower((string) $row->Status) === 'scheduled') {
                    $ownByDate[$d][] = $r;
                }
            }
            $planSlots = array_map(fn ($s) => ['start' => (string) $s['start_time'], 'end' => (string) $s['end_time']], $daySlots ?: [$slot]);
            if ($remapMoves !== null) {
                $this->collectRemapSelfOverlaps($remapMoves, $ownByDate, $ownLiveByDate, $dow, $horizonStart, $endDate, $remappedIds, $movedScheduleKeys, $selfOverlaps);
            }
            // Every date with an own live row, including dates whose only rows are non-'scheduled' (e.g. pending leave).
            foreach ($remapMoves !== null ? [] : array_keys($ownByDate + $ownLiveByDate) as $d) {
                $rows = $ownByDate[$d] ?? [];
                $moves = \App\Services\Scheduling\ContractSessionSchedule::planSameDayRemap($rows, $planSlots, $locked)['moves'];
                foreach ($rows as $r) {
                    if (isset($moves[$r['id']])) {
                        $remappedIds[$r['id']] = true;
                        $movedScheduleKeys[$d . '|' . $r['start']] = true;
                    }
                }
                if (isset($ownLiveByDate[$d]) && ($pairs = self::planSelfOverlaps($ownLiveByDate[$d], $moves, $planSlots))) {
                    $selfOverlaps[$d] = $pairs[0];
                }
            }
        }

        foreach ($classSessions as $row) {
            $sessionDate = substr((string) ($row->SessionDate ?? ''), 0, 10);
            if (!$sessionDate) {
                continue;
            }
            $sessionDow = (int) Carbon::parse($sessionDate)->dayOfWeekIso;
            if ($sessionDow !== $dow) {
                continue;
            }

            $courseId = (int) ($row->StudentClassID ?? 0);
            $key = SubstituteScheduleService::occurrenceKey($courseId, $sessionDate, (string) $row->StartTime);
            $roomTeacher = $sessionTeachers[$key] ?? $teacherId;
            $occupiesTeacher = $roomTeacher === $teacherId;
            // A substitution's rescheduled anchor frees the teacher, not the live session's room.
            if ($courseId > 0 && isset($freed[$key])
                && ($freed[$key] === 'leave' || $occupiesTeacher)) {
                continue;
            }

            // Same-student dual-contract / other-course occupancy: exclude.
            // Same-course rows keep the bounded time-match exclusion below so
            // partially overlapping exceptions still conflict (adopt-exception).
            if (
                $excludeStudentId
                && (int) ($row->StudentID ?? 0) === $excludeStudentId
                && (!$excludeStudentClassId || $courseId !== $excludeStudentClassId)
            ) {
                continue;
            }

            $start = $this->normalizeTime($row->StartTime ?? null);
            $end = $this->normalizeTime($row->EndTime ?? null);
            if (!$start || !$end) {
                continue;
            }

            if (!$this->timesOverlap($slotStart, $slotEnd, $start, $end)) {
                continue;
            }

            // Bounded self-exclusion:
            if ($excludeStudentClassId && $courseId === $excludeStudentClassId) {
                // Own rows the sync moves to a new slot never block it (in-app #347); rows it leaves in place conflict below.
                if (isset($remappedIds[(int) $row->class_session_id])) {
                    continue;
                }
                // If the session matches the slot being added, it is the course's own
                // exception session being regularized into this recurring slot. Safe to exclude.
                if ($start === $slotStart && $end === $slotEnd) {
                    continue;
                }
                // If start/end do not match, it represents an intra-course overlapping conflict.
            }

            $key = $courseId . '|' . $sessionDate . '|' . $start . '|' . $end;
            if (isset($seenKeys[$key])) {
                continue;
            }
            $seenKeys[$key] = true;

            $overlaps[] = [
                'teacher_occupancy' => $occupiesTeacher,
                'room_teacher_id' => $roomTeacher,
                'source' => 'class_session',
                'source_id' => $courseId,
                'student_id' => (int) ($row->StudentID ?? 0),
                'class_type' => (string) ($row->ClassType ?? 'one_on_one'),
                'room_id' => $row->room_id ? (int) $row->room_id : null,
                'start_time' => $start,
                'end_time' => $end,
                'schedule_date' => $sessionDate,
            ];
        }

        // Makeup substitutes can be recorded only on LearningRecord. Their rows use
        // the same overlap, self-exclusion and deduplication rules as other bookings.
        // #5855: read per campus of the site (the rollout flag in loadMakeupOccurrences is per campus), then pool.
        $makeupExcludeStudent = $excludeStudentClassId ? null : $excludeStudentId;
        $makeupKey = "{$teacherId}|{$siteKey}|{$horizonStart}|" . ($endDate ?? '') . '|' . ($makeupExcludeStudent ?? '');
        if (!isset($cache['makeups'][$makeupKey])) {
            $cache['makeups'][$makeupKey] = array_merge(...array_map(
                fn (int $campus) => SubstituteScheduleService::makeupOccurrencesInWindow($teacherId, $campus, $horizonStart, $endDate, $makeupExcludeStudent),
                $siteIds
            ));
        }
        $makeups = $cache['makeups'][$makeupKey];
        foreach (array_merge($filteredScheduledRows, $makeups) as $row) {
            $scheduleDate = substr((string) ($row->schedule_date ?? ''), 0, 10);
            if (!$scheduleDate) {
                continue;
            }
            $scheduleDow = (int) Carbon::parse($scheduleDate)->dayOfWeekIso;
            if ($scheduleDow !== $dow) {
                continue;
            }

            $courseId = (int) ($row->student_course_id ?? 0);
            $start = $this->normalizeTime($row->start_time ?? null);
            $end = $this->normalizeTime($row->end_time ?? null);
            if (!$start || !$end) {
                continue;
            }

            // Same-student other-course (or unlinked) schedule rows: exclude.
            // Same-course keeps bounded time-match exclusion below.
            if (
                $excludeStudentId
                && (int) ($row->student_id ?? 0) === $excludeStudentId
                && (!$excludeStudentClassId || $courseId !== $excludeStudentClassId)
            ) {
                continue;
            }

            if (!$this->timesOverlap($slotStart, $slotEnd, $start, $end)) {
                continue;
            }

            // Bounded self-exclusion for schedules:
            if ($excludeStudentClassId && $courseId === $excludeStudentClassId) {
                if (isset($movedScheduleKeys[$scheduleDate . '|' . $start])) {
                    continue;
                }
                if ($start === $slotStart && $end === $slotEnd) {
                    continue;
                }
            }

            $key = $courseId . '|' . $scheduleDate . '|' . $start . '|' . $end;
            if (isset($seenKeys[$key])) {
                continue;
            }
            $seenKeys[$key] = true;

            $overlaps[] = [
                'room_teacher_id' => $scheduleTeachers[SubstituteScheduleService::occurrenceKey($courseId, $scheduleDate, (string) $row->start_time)] ?? $teacherId,
                'teacher_occupancy' => ($scheduleTeachers[SubstituteScheduleService::occurrenceKey($courseId, $scheduleDate, (string) $row->start_time)] ?? $teacherId) === $teacherId,
                'source' => 'schedule',
                'source_id' => (int) ($row->id ?? 0),
                'course_id' => $courseId,
                'student_id' => (int) ($row->student_id ?? 0),
                'class_type' => (string) ($row->class_type ?? 'one_on_one'),
                'room_id' => (int) ($row->room_id ?? $recurringCourseMeta[$courseId]->room_id ?? 0) ?: null,
                'start_time' => $start,
                'end_time' => $end,
                'schedule_date' => $scheduleDate,
            ];
        }

        $holdsKey = "{$teacherId}|{$siteKey}|{$horizonStart}|" . ($endDate ?? '');
        if (!isset($cache['holds'][$holdsKey])) {
            $cache['holds'][$holdsKey] = self::heldTrialHolds($teacherId, $siteIds, $horizonStart, $endDate)->all();
        }
        foreach ($cache['holds'][$holdsKey] as $hold) {
            $entry = self::trialHoldEntry($hold);
            if ((int) Carbon::parse($entry['schedule_date'])->dayOfWeekIso === $dow
                && $this->timesOverlap($slotStart, $slotEnd, $entry['start_time'], $entry['end_time'])) {
                $overlaps[] = ['teacher_occupancy' => true] + $entry;
            }
        }

        return $overlaps;
    }

    /**
     * @param  object  $course
     * @return array<int, array<string, mixed>>
     */
    private function extractCourseSlots(object $course): array
    {
        $durationMinutes = max(30, (int) ($course->SessionDuration ?? 120));
        $weekFields = ['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'];
        $timeFields = ['time', 'time1', 'time2', 'time3', 'time4', 'time5', 'time6'];

        $slots = [];
        $seen = [];

        foreach ($weekFields as $idx => $weekField) {
            $dow = (int) ($course->{$weekField} ?? 0);
            if ($dow < 1 || $dow > 7) {
                continue;
            }

            $start = $this->normalizeTime($course->{$timeFields[$idx]} ?? null);
            if (!$start) {
                continue;
            }

            $end = $this->addMinutes($start, $durationMinutes);
            $key = $dow . '|' . $start . '|' . $end;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $slots[] = [
                'day_of_week' => $dow,
                'start_time' => $start,
                'end_time' => $end,
            ];
        }

        return $slots;
    }

    /**
     * In-app #498: when the edited course's own retained lesson is what fills the slot (without it the slot is under
     * the limit), keep the conflict and its type but say so, instead of claiming the slot is full. Blocking is unchanged.
     *
     * @param  array<string, mixed>  $conflict
     * @param  array<int, array<string, mixed>>  $overlaps
     * @return array<string, mixed>
     */
    private function nameOwnRetainedLesson(array $conflict, string $classType, array $slot, array $overlaps, ?int $ownCourseId, ?int $ownStudentId, ?string $trialTarget): array
    {
        if (!$ownCourseId && !$ownStudentId) {
            return $conflict;
        }
        $isOwn = fn ($e) => ($ownCourseId && (int) ($e['course_id'] ?? $e['source_id'] ?? 0) === $ownCourseId && ($e['source'] ?? '') !== 'student_class')
            || ($ownStudentId && (int) ($e['student_id'] ?? 0) === $ownStudentId);
        $own = array_values(array_filter($overlaps, $isOwn));
        $dated = array_values(array_filter($own, fn ($e) => !empty($e['schedule_date'])));
        if (!$dated) {
            return $conflict;
        }
        $others = array_values(array_filter($overlaps, fn ($e) => !$isOwn($e)));
        if (($conflict['type'] ?? '') === 'room_capacity') {
            $roomId = (int) ($conflict['room_id'] ?? 0);
            $stillFull = $this->countDistinctStudents(array_values(array_filter($others, fn ($e) => (int) ($e['room_id'] ?? 0) === $roomId))) >= (int) ($conflict['allowed_students'] ?? 0);
        } else {
            $stillFull = !$this->teacherCapacityDecision($classType, $slot, $this->withTrialTargets(array_values(array_filter($others, fn ($e) => $e['teacher_occupancy'] ?? true))), $trialTarget)['allowed'];
        }
        if ($stillFull) {
            return $conflict;
        }
        $e = $dated[0];
        $conflict['message'] = sprintf('這門課自己在 %s 還有一堂 %s-%s 沒有跟著改（已鎖定、例外或補課），會和新時段重疊。請先改那一堂，再改固定時段。', $e['schedule_date'], $e['start_time'], $e['end_time']);

        return $conflict;
    }

    /**
     * @param  array<int, array<string, mixed>>  $overlaps
     * @return array<string, mixed>|null
     */
    private function buildTeacherCapacityConflict(string $newClassType, array $slot, array $overlaps, ?string $newTrialTarget = null): ?array
    {
        $overlaps = $this->withTrialTargets(array_values(array_filter($overlaps, fn ($entry) => $entry['teacher_occupancy'] ?? true)));
        $decision = $this->teacherCapacityDecision($newClassType, $slot, $overlaps, $newTrialTarget);

        if ($decision['allowed']) {
            return null;
        }

        return $this->finalizeCapacityConflict([
            ...$decision['conflict'],
            ...$this->overlapPayload($overlaps, $slot['schedule_date'] ?? null),
        ]);
    }

    /**
     * Prepare canonical occupancy for multiple dates before pure capacity decisions.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $entriesByDate
     * @return array{entries_by_date: array<string, array<int, array<string, mixed>>>, incoming_trial_target: ?string}
     */
    public function prepareTeacherCapacityContext(array $entriesByDate, ?int $incomingCourseId): array
    {
        $flat = [];
        foreach ($entriesByDate as $entries) {
            foreach ($entries as $entry) {
                if ($entry['teacher_occupancy'] ?? true) {
                    $flat[] = $entry;
                }
            }
        }
        $incomingMarker = $incomingCourseId && !array_key_exists($incomingCourseId, $this->trialTargetCache);
        if ($incomingMarker) {
            $flat[] = ['class_type' => 'trial', 'course_id' => $incomingCourseId];
        }
        $prepared = $this->withTrialTargets($flat);
        if ($incomingMarker) {
            array_pop($prepared);
        }
        $index = 0;
        foreach ($entriesByDate as $date => $entries) {
            $entriesByDate[$date] = [];
            foreach ($entries as $entry) {
                if ($entry['teacher_occupancy'] ?? true) {
                    $entriesByDate[$date][] = $prepared[$index++];
                }
            }
        }

        return [
            'entries_by_date' => $entriesByDate,
            'incoming_trial_target' => $incomingCourseId ? ($this->trialTargetCache[$incomingCourseId] ?? null) : null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $preparedOverlaps
     * @return array{allowed: bool, distinct_students: int, conflict: array<string, mixed>|null}
     */
    public function teacherCapacityDecision(string $newClassType, array $slot, array $preparedOverlaps, ?string $newTrialTarget = null): array
    {
        $overlaps = array_values(array_filter($preparedOverlaps, fn ($entry) => $entry['teacher_occupancy'] ?? true));
        $existingCount = $this->countDistinctStudents($overlaps);
        $newCapacity = $this->capacityForClassType($newClassType);

        // Trial classes are a director-arranged add-on to existing sessions
        // (試聽學生旁聽正式課堂). They bypass both the new-type capacity check
        // and the existing-type capacity check, but we still enforce at most
        // one trial student per teacher slot (FR-002).
        if ($newClassType === 'trial') {
            // in-app #426 (Founder decision 1a + trial target, 2026-10-21): in a one-on-three
            // slot trial students take real seats and several may join, as long as the slot
            // total (regular + trial) stays within 3. Other slots, and trials without a
            // target in them, keep the one-trial-per-slot rule below.
            $incoming = ['class_type' => 'trial', 'trial_target_class_type' => $newTrialTarget] + $slot;
            if ($this->isOneOnThreeSlot([...$overlaps, $incoming], $slot)) {
                if ($existingCount >= self::TEACHER_SLOT_ABSOLUTE_MAX) {
                    return ['allowed' => false, 'distinct_students' => $existingCount, 'conflict' => [
                        'type' => 'teacher_capacity',
                        'day_of_week' => (int) ($slot['day_of_week'] ?? 0),
                        'start_time' => (string) ($slot['start_time'] ?? ''),
                        'end_time' => (string) ($slot['end_time'] ?? ''),
                        'current_students' => $existingCount,
                        'allowed_students' => self::TEACHER_SLOT_ABSOLUTE_MAX,
                        'message' => sprintf(
                            '老師此一對三時段本分校已有 %d 位學生（含試聽），上限為 %d 位學生。',
                            $existingCount,
                            self::TEACHER_SLOT_ABSOLUTE_MAX
                        ),
                    ]];
                }
                return ['allowed' => true, 'distinct_students' => $existingCount, 'conflict' => null];
            }

            $trialOverlaps = array_values(array_filter($overlaps, function ($entry) {
                return (string) ($entry['class_type'] ?? '') === 'trial';
            }));
            $existingTrialCount = $this->countDistinctStudents($trialOverlaps);
            if ($existingTrialCount >= 1) {
                return ['allowed' => false, 'distinct_students' => $existingCount, 'conflict' => [
                    'type' => 'teacher_capacity',
                    'day_of_week' => (int) ($slot['day_of_week'] ?? 0),
                    'start_time' => (string) ($slot['start_time'] ?? ''),
                    'end_time' => (string) ($slot['end_time'] ?? ''),
                    'current_students' => $existingTrialCount,
                    'allowed_students' => 1,
                    'message' => sprintf(
                        '老師此時段已有 %d 位試聽學生，試聽 上限為 1 位學生。',
                        $existingTrialCount
                    ),
                ]];
            }
            return ['allowed' => true, 'distinct_students' => $existingCount, 'conflict' => null];
        }

        $hasOneOnOne = false;
        foreach ($overlaps as $entry) {
            if ((string) ($entry['class_type'] ?? '') === 'one_on_one') {
                $hasOneOnOne = true;
                break;
            }
        }
        if ($hasOneOnOne) {
            return ['allowed' => false, 'distinct_students' => $existingCount, 'conflict' => [
                'type' => 'teacher_capacity',
                'day_of_week' => (int) ($slot['day_of_week'] ?? 0),
                'start_time' => (string) ($slot['start_time'] ?? ''),
                'end_time' => (string) ($slot['end_time'] ?? ''),
                'current_students' => $existingCount,
                'allowed_students' => 1,
                'message' => '老師此時段本分校已有一對一課程，無法再加課。',
            ]];
        }

        if ($existingCount >= self::TEACHER_SLOT_ABSOLUTE_MAX) {
            return ['allowed' => false, 'distinct_students' => $existingCount, 'conflict' => [
                'type' => 'teacher_capacity',
                'day_of_week' => (int) ($slot['day_of_week'] ?? 0),
                'start_time' => (string) ($slot['start_time'] ?? ''),
                'end_time' => (string) ($slot['end_time'] ?? ''),
                'current_students' => $existingCount,
                'allowed_students' => self::TEACHER_SLOT_ABSOLUTE_MAX,
                'message' => sprintf(
                    '老師此時段本分校已有 %d 位學生，上限為 %d 位學生。',
                    $existingCount,
                    self::TEACHER_SLOT_ABSOLUTE_MAX
                ),
            ]];
        }

        if ($existingCount >= $newCapacity) {
            return ['allowed' => false, 'distinct_students' => $existingCount, 'conflict' => [
                'type' => 'teacher_capacity',
                'day_of_week' => (int) ($slot['day_of_week'] ?? 0),
                'start_time' => (string) ($slot['start_time'] ?? ''),
                'end_time' => (string) ($slot['end_time'] ?? ''),
                'current_students' => $existingCount,
                'allowed_students' => $newCapacity,
                'message' => sprintf(
                    '老師此時段本分校已有 %d 位學生，已達%s上限（%d 位）。',
                    $existingCount,
                    $this->classTypeLabel($newClassType),
                    $newCapacity
                ),
            ]];
        }

        return ['allowed' => true, 'distinct_students' => $existingCount, 'conflict' => null];
    }

    /** Contract teachers cover materialized lessons, while dated makeup rows can carry their own teacher. */
    private function roomTeachersInWindow(int $roomId, string $start, ?string $end, int $proposedTeacher, bool $lock): array
    {
        $singleDay = $end !== null && $start === $end;
        // Discovery reads use sharedLock() in schedules -> StudentClass/ClassSession order (consistent with buildTeacherDateOccupancyEntries).
        $schedules = DB::table('schedules as s')->join('StudentClass as sc', 'sc.ID', '=', 's.student_course_id')
            ->where('sc.room_id', $roomId)->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->when($singleDay, fn ($q) => $q->where('s.schedule_date', $start), fn ($q) => $q->where('s.schedule_date', '>=', $start)->when($end, fn ($r) => $r->where('s.schedule_date', '<=', $end)))
            ->where('s.status', 'scheduled')->when($lock, fn ($q) => $q->sharedLock())->distinct()->pluck('s.teacher_id');
        $sessions = DB::table('StudentClass as sc')->join('ClassSession as cs', 'cs.StudentClassID', '=', 'sc.ID')
            ->where('sc.room_id', $roomId)->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->when($singleDay, fn ($q) => $q->where('cs.SessionDate', $start), fn ($q) => $q->where('cs.SessionDate', '>=', $start)->when($end, fn ($r) => $r->where('cs.SessionDate', '<=', $end)))
            ->when($lock, fn ($q) => $q->sharedLock())->distinct()->pluck('sc.TeacherID');

        return $sessions->merge($schedules)->push($proposedTeacher)->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)->unique()->sort()->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $overlaps
     * @return array<string, mixed>|null
     */
    private function buildRoomCapacityConflict(?int $roomId, array $slot, array $overlaps, bool $lock = false, ?int $proposedTeacher = null, array $coTeachers = []): ?array
    {
        if (!$roomId) {
            return null;
        }

        $room = $this->loadRoom($roomId, $lock);
        if (!$room) {
            return null;
        }

        $totalCapacity = max(0, (int) ($room->capacity ?? 0));
        $studentCapacity = max(0, $totalCapacity - 1); // Reserve one seat for teacher.
        $sameRoomOverlaps = array_filter($overlaps, function ($entry) use ($roomId) {
            return (int) ($entry['room_id'] ?? 0) === $roomId;
        });
        $currentStudents = $this->countDistinctStudents(array_values($sameRoomOverlaps));
        if ($proposedTeacher !== null && ($sameRoomOverlaps || $coTeachers)) {
            // Capacity includes each teacher present at the same moment. Back-to-back classes never share seats.
            $peak = -1;
            $starts = array_unique(array_merge([$slot['start_time']], array_column($sameRoomOverlaps, 'start_time'), array_column($coTeachers, 'start_time')));
            foreach ($starts as $time) {
                $time = max($time, $slot['start_time']);
                if ($time >= $slot['end_time']) continue;
                $atTime = fn ($entry) => $entry['start_time'] <= $time && $time < $entry['end_time'];
                $present = array_filter($sameRoomOverlaps, $atTime);
                $students = $this->countDistinctOccupants($present);
                $teachers = count(array_unique(array_merge([$proposedTeacher], array_column(array_filter($coTeachers, $atTime), 'room_teacher_id'),
                    array_column($present, 'room_teacher_id'))));
                if ($students + $teachers > $peak) {
                    $peak = $students + $teachers;
                    $studentCapacity = max(0, $totalCapacity - $teachers);
                    $currentStudents = $students;
                }
            }
        }

        if ($currentStudents >= $studentCapacity) {
            return $this->finalizeCapacityConflict([
                'type' => 'room_capacity',
                'room_id' => $roomId,
                'room_name' => (string) ($room->name ?? ('#' . $roomId)),
                'day_of_week' => (int) ($slot['day_of_week'] ?? 0),
                'start_time' => (string) ($slot['start_time'] ?? ''),
                'end_time' => (string) ($slot['end_time'] ?? ''),
                'current_students' => $currentStudents,
                'allowed_students' => $studentCapacity,
                'message' => sprintf(
                    '教室 %s 容量為 %d（含老師），此時段最多可安排 %d 位學生。',
                    (string) ($room->name ?? ('#' . $roomId)),
                    $totalCapacity,
                    $studentCapacity
                ),
                ...$this->overlapPayload(array_values(array_filter($sameRoomOverlaps, fn ($row) =>
                    $proposedTeacher === null || ($row['room_teacher_id'] ?? null) === $proposedTeacher)), $slot['schedule_date'] ?? null),
            ]);
        }

        return null;
    }

    /**
     * Make capacity conflicts actionable for directors (in-app #310):
     * bake occupant names into message and attach short resolution steps.
     *
     * @param  array<string, mixed>  $conflict
     * @return array<string, mixed>
     */
    /**
     * Student/subject details for a conflict, hydrated only once a conflict exists
     * (course edits evaluate many future dates; most have no conflict).
     *
     * @param  array<int, array<string, mixed>>  $overlaps
     * @return array{overlap_summary: mixed, overlap_details: mixed}
     */
    private function overlapPayload(array $overlaps, ?string $date = null): array
    {
        $details = $this->buildOverlapDetails($overlaps, $date);

        return ['overlap_summary' => $this->buildOverlapSummary($details), 'overlap_details' => $details];
    }

    private function finalizeCapacityConflict(array $conflict): array
    {
        $summary = trim((string) ($conflict['overlap_summary'] ?? ''));
        $message = trim((string) ($conflict['message'] ?? ''));
        if ($summary !== '' && $message !== '' && !str_contains($message, $summary)) {
            $conflict['message'] = $message . ' 此時段已有：' . $summary . '。';
        } elseif ($summary !== '' && $message === '') {
            $conflict['message'] = '此時段已有：' . $summary . '。';
        }

        $conflict['suggested_actions'] = [
            '在行事曆切到對應週次，並確認授課老師／分校篩選是否與衝突來源一致',
            '到課程管理搜尋提示中的學生／科目，確認是否為舊合約未結束、代課或調課列',
            '依情況改期、請假、結束舊合約，或改選其他時段後再排',
        ];

        return $conflict;
    }

    /**
     * First date (not before the window start) at which the weekly templates already begun fill the slot; null if they never do.
     *
     * @param  array<int, array<string, mixed>>  $templates
     */
    private function firstFullWeek(?string $windowStart, array $templates, callable $fills): ?string
    {
        $window = $windowStart ? substr($windowStart, 0, 10) : '';
        $starts = array_unique(array_map(fn ($t) => max($window, (string) ($t['course_start_date'] ?? '')), $templates));
        sort($starts);
        foreach ($starts as $d) {
            if ($fills(array_values(array_filter($templates, fn ($t) => (string) ($t['course_start_date'] ?? '') <= $d)))) {
                return $d; // '' = no known start: already full today
            }
        }

        return null;
    }

    /**
     * in-app #613: start a capacity message with the dates it is about (a contract start date in the summary read as a lesson date).
     * No date known: from the first matching weekday on/after max(today, window start), every week. Text only; the decision is unchanged.
     * $before: dated clashes; those before the weekly start are named first (「12/6，從 1/10 起每週日」, TD-100).
     *
     * @param  array<string, mixed>  $conflict
     * @param  array<int, string>  $dates  Y-m-d
     * @param  array<string, mixed>  $slot
     * @param  array<int, string>  $before  Y-m-d
     * @return array<string, mixed>
     */
    private function withConflictDates(array $conflict, array $dates, array $slot, ?string $windowStart = null, array $before = []): array
    {
        $message = (string) ($conflict['message'] ?? '');
        // Only the capacity sentences; e.g. the own-retained-lesson note already names its date.
        if (!str_starts_with($message, '老師') && !str_starts_with($message, '教室')) {
            return $conflict;
        }
        $dates = array_values(array_unique(array_filter($dates)));
        sort($dates);
        $dow = (int) ($slot['day_of_week'] ?? 0);
        $time = (string) ($slot['start_time'] ?? '') . '–' . (string) ($slot['end_time'] ?? '');
        $weekday = '週' . (self::WEEKDAY_LABELS[$dow] ?? '');
        if ($dates === []) {
            $today = Carbon::today()->toDateString();
            $from = Carbon::parse($windowStart && substr($windowStart, 0, 10) > $today ? substr($windowStart, 0, 10) : $today);
            for ($i = 0; $i < 6 && $dow >= 1 && $from->dayOfWeekIso !== $dow; $i++) {
                $from->addDay();
            }
            $when = sprintf('從 %s 起每%s %s', $from->format('n/j'), $weekday, $time);
            // array_filter() first: the no-dated-clash placeholder key arrives as '0' (reviewer P1).
            $early = array_values(array_unique(array_filter(array_filter($before), fn ($d) => $d < $from->toDateString())));
            sort($early);
            if ($early !== []) {
                $n = count($early);
                $when = implode('、', array_map(fn ($d) => Carbon::parse($d)->format('n/j'), array_slice($early, 0, 5)))
                    . ($n > 5 ? " 等 {$n} 天" : '') . '，' . $when;
            }
        } else {
            $n = count($dates);
            $shown = implode('、', array_map(fn ($d) => Carbon::parse($d)->format('n/j'), array_slice($dates, 0, 5)));
            $count = $n > 5 ? " 等 {$n} 天" : ($n === 2 ? ' 這兩天' : ($n > 2 ? " 這 {$n} 天" : ' '));
            $when = $shown . $count . $weekday . ' ' . $time;
        }
        $conflict['conflict_dates'] = $dates;
        $conflict['message'] = $when . ' ' . $message;

        return $conflict;
    }

    /** Reserve the room and use its current capacity for this edit's weekly checks. */
    public function lockRoomForBooking(int $roomId): void
    {
        $this->roomCache[$roomId] = $this->loadRoom($roomId, true);
    }

    private function loadRoom(int $roomId, bool $lock = false): ?object
    {
        if ($lock) {
            return DB::table('rooms')->where('id', $roomId)->lockForUpdate()->first(['id', 'name', 'capacity']);
        }
        if (!array_key_exists($roomId, $this->roomCache)) {
            $this->roomCache[$roomId] = DB::table('rooms')
                ->where('id', $roomId)
                ->select(['id', 'name', 'capacity'])
                ->first();
        }

        return $this->roomCache[$roomId];
    }

    private function timesOverlap(string $startA, string $endA, string $startB, string $endB): bool
    {
        $s1 = $this->minutesOfDay($startA);
        $e1 = $this->minutesOfDay($endA);
        $s2 = $this->minutesOfDay($startB);
        $e2 = $this->minutesOfDay($endB);

        return $s1 < $e2 && $e1 > $s2;
    }

    private function minutesOfDay(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));
        return $h * 60 + $m;
    }

    /**
     * in-app #426: a slot is one-on-three when a booking is a one_on_three course or a
     * trial whose trial_target_class_type is one_on_three, and no booking is one_on_one.
     * Mirrors frontend slotOccupancy.js isOneOnThreeSlot(). With $span, only a one-on-three booking
     * covering the whole span counts, so a partial overlap cannot lift the one-trial rule elsewhere.
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<string, mixed>|null  $span
     */
    public function isOneOnThreeSlot(array $entries, ?array $span = null): bool
    {
        $covers = fn (array $e): bool => $span === null || (isset($e['start_time'], $e['end_time'], $span['start_time'], $span['end_time'])
            && $this->minutesOfDay((string) $e['start_time']) <= $this->minutesOfDay((string) $span['start_time'])
            && $this->minutesOfDay((string) $e['end_time']) >= $this->minutesOfDay((string) $span['end_time']));
        $isOneOnThree = false;
        foreach ($entries as $entry) {
            $type = (string) ($entry['class_type'] ?? '');
            if ($type === 'one_on_one') {
                return false;
            }
            if (($type === 'one_on_three'
                || ($type === 'trial' && (string) ($entry['trial_target_class_type'] ?? '') === 'one_on_three')) && $covers($entry)) {
                $isOneOnThree = true;
            }
        }

        return $isOneOnThree;
    }

    /** @var array<int, string|null> StudentClass ID => trial_target_class_type */
    private array $trialTargetCache = [];

    /**
     * Attach trial_target_class_type to trial overlap entries (one query per new course set).
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array<string, mixed>>
     */
    public function withTrialTargets(array $entries): array
    {
        $courseIdOf = static fn (array $entry): int => (int) ($entry['course_id']
            ?? (in_array($entry['source'] ?? '', ['student_class', 'class_session'], true) ? ($entry['source_id'] ?? 0) : 0));
        $missing = [];
        foreach ($entries as $entry) {
            $id = $courseIdOf($entry);
            if (($entry['class_type'] ?? '') === 'trial' && $id > 0 && !array_key_exists($id, $this->trialTargetCache)) {
                $missing[$id] = $id;
            }
        }
        if ($missing !== []) {
            $found = DB::table('StudentClass')->whereIn('ID', array_values($missing))->pluck('trial_target_class_type', 'ID')->all();
            foreach ($missing as $id) {
                $this->trialTargetCache[$id] = isset($found[$id]) ? (string) $found[$id] : null;
            }
        }

        return array_map(function (array $entry) use ($courseIdOf) {
            if (($entry['class_type'] ?? '') === 'trial' && !array_key_exists('trial_target_class_type', $entry)) {
                $entry['trial_target_class_type'] = $this->trialTargetCache[$courseIdOf($entry)] ?? null;
            }
            return $entry;
        }, $entries);
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function countDistinctStudents(array $entries): int
    {
        // in-app #565: count the most students present at one moment, not everyone who touches the slot.
        // 18:00-20:00 (two students) and 20:00-22:00 (one) never meet, so a 19:00-21:00 lesson sees two.
        // Intervals that all overlap the slot and each other share a point inside it (Helly), so the peak
        // over the entries' own start times is the peak inside the slot. An entry without times counts everywhere.
        $minutes = static fn ($t): ?int => preg_match('/^(\d{1,2}):(\d{2})/', (string) $t, $m) ? (int) $m[1] * 60 + (int) $m[2] : null;
        $starts = array_unique(array_filter(array_map(fn ($e) => $minutes($e['start_time'] ?? null), $entries), fn ($v) => $v !== null));
        if ($starts === []) {
            return $this->countDistinctOccupants($entries);
        }
        $peak = 0;
        foreach ($starts as $t) {
            $present = array_filter($entries, function ($e) use ($t, $minutes) {
                $start = $minutes($e['start_time'] ?? null);
                $end = $minutes($e['end_time'] ?? null);

                return ($start === null || $start <= $t) && ($end === null || $t < $end);
            });
            $peak = max($peak, $this->countDistinctOccupants(array_values($present)));
        }

        return $peak;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function countDistinctOccupants(array $entries): int
    {
        $studentIds = [];
        $anonymousEntries = [];

        foreach ($entries as $entry) {
            $studentId = (int) ($entry['student_id'] ?? 0);
            if ($studentId > 0) {
                $studentIds[$studentId] = true;
                continue;
            }

            $anonymousKey = implode('|', [
                (string) ($entry['source'] ?? ''),
                (string) ($entry['source_id'] ?? ''),
                (string) ($entry['start_time'] ?? ''),
                (string) ($entry['end_time'] ?? ''),
            ]);
            $anonymousEntries[$anonymousKey] = true;
        }

        return count($studentIds) + count($anonymousEntries);
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array<string, mixed>>
     */
    private function buildOverlapDetails(array $entries, ?string $date = null): array
    {
        if (empty($entries)) {
            return [];
        }

        $studentIds = array_values(array_unique(array_filter(array_map(function ($entry) {
            return (int) ($entry['student_id'] ?? 0);
        }, $entries))));

        $studentNameMap = [];
        if (!empty($studentIds)) {
            $studentNameMap = DB::table('Student')
                ->whereIn('id', $studentIds)
                ->pluck('name', 'id')
                ->toArray();
        }

        // #2006：衝突訊息只有姓名時，主任分不出「同一堂」還是同學生的另一筆課程
        // （例如續約舊課程未關閉，跟新課程同時段並存）。補上科目名稱與課程起始日
        // 讓「此時段已有：學生戊（理化，7/11 開始）」講清楚是哪一筆。
        $courseIds = array_values(array_unique(array_filter(array_map(function ($entry) {
            return (int) ($entry['course_id'] ?? $entry['source_id'] ?? 0);
        }, $entries))));

        $courseMetaMap = [];
        if (!empty($courseIds)) {
            $courseMetaMap = DB::table('StudentClass')
                ->whereIn('ID', $courseIds)
                ->select(['ID', 'SubjectID', 'StartDate', 'EndDate', 'ScheduleMode'])
                ->get()
                ->keyBy('ID')
                ->toArray();
        }

        $subjectIds = array_values(array_unique(array_filter(array_map(
            fn ($meta) => (int) ($meta->SubjectID ?? 0),
            $courseMetaMap
        ))));
        $subjectNameMap = [];
        if (!empty($subjectIds)) {
            $subjectNameMap = DB::table('Subject')
                ->whereIn('id', $subjectIds)
                ->pluck('Subject_Name', 'id')
                ->toArray();
        }

        $details = [];
        $seen = [];
        $authCids = app()->bound('request') && request()->attributes->get('auth_role') !== 'super_admin' ? array_map('intval', (array) request()->attributes->get('auth_campus_ids', [])) : [];
        // #5855 (Founder 2026-12-02): campuses of one site see each other's student names in clash details.
        $authCids = array_values(array_unique(array_merge([], ...array_map(fn ($id) => \App\Support\TeachingCampus::sameSiteIds($id), $authCids))));
        $studentCampusMap = ($authCids && $studentIds) ? DB::table('Student')->whereIn('id', $studentIds)->pluck('CampusID', 'id')->all() : [];
        foreach ($entries as $entry) {
            $studentId = (int) ($entry['student_id'] ?? 0);
            $courseId = (int) ($entry['course_id'] ?? $entry['source_id'] ?? 0);
            $key = implode('|', [
                (string) ($entry['source'] ?? ''),
                (string) ($entry['source_id'] ?? ''),
                (string) ($entry['start_time'] ?? ''),
                (string) ($entry['end_time'] ?? ''),
                (string) $studentId,
            ]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $meta = $courseMetaMap[$courseId] ?? null;
            $isTemplate = ($entry['source'] ?? '') === 'student_class';
            $subjectName = '';
            if ($meta) {
                $subjectName = (string) ($subjectNameMap[(int) ($meta->SubjectID ?? 0)] ?? '');
            }
            $coursePeriod = $meta && $meta->StartDate
                ? Carbon::parse((string) $meta->StartDate)->format('n/j') . '期'
                : '';

            $details[] = [
                'source' => (string) ($entry['source'] ?? ''),
                'source_id' => (int) ($entry['source_id'] ?? 0),
                'course_id' => $courseId,
                'student_id' => $studentId,
                'student_name' => $studentId > 0 ? (string) ($studentNameMap[$studentId] ?? '') : '',
                'subject_name' => $subjectName,
                'course_period' => $coursePeriod,
                'class_type' => (string) ($entry['class_type'] ?? ''),
                'room_id' => !empty($entry['room_id']) ? (int) $entry['room_id'] : null,
                'start_time' => (string) ($entry['start_time'] ?? ''),
                'end_time' => (string) ($entry['end_time'] ?? ''),
                // in-app #613: the dates the row occupies. A weekly template has its weekday, plus its end date only for a
                // date-mode contract (a count-mode end date is an estimate); a lesson has its own date.
                'schedule_date' => $isTemplate ? null : (($entry['schedule_date'] ?? null) ?: $date),
                'day_of_week' => $isTemplate && !empty($entry['day_of_week']) ? (int) $entry['day_of_week'] : null,
                'course_end_date' => $isTemplate && $meta && $meta->EndDate && trim((string) ($meta->ScheduleMode ?? '')) === 'date'
                    ? substr((string) $meta->EndDate, 0, 10) : null,
            ];
            if ($authCids && $studentId > 0 && !in_array((int) ($studentCampusMap[$studentId] ?? 0), $authCids, true)) { $details[array_key_last($details)] = array_merge($details[array_key_last($details)], ['source_id' => 0, 'course_id' => 0, 'student_id' => 0, 'student_name' => '合作分校學生', 'subject_name' => '', 'course_period' => '', 'course_end_date' => null]); }
        }

        return $details;
    }

    /**
     * @param  array<int, array<string, mixed>>  $details
     */
    private function buildOverlapSummary(array $details): string
    {
        if (empty($details)) {
            return '';
        }

        // One segment per occupant, counted the way countDistinctStudents() counts them, so
        // a contract and its materialized session no longer read as two students (in-app #406).
        // Each segment keeps every distinct course/time variant (a stale renewal shows both
        // contracts); anonymous rows stay distinct per source.
        $groups = [];
        foreach ($details as $row) {
            $name = (string) ($row['student_name'] ?? '');
            $sid = (int) ($row['student_id'] ?? 0);
            $studentLabel = $name !== '' ? $name : ($sid > 0 ? ('#' . $sid) : (($row['source'] ?? '') === 'trial_hold' ? '尚未建立學生' : '未綁定學生'));
            $subjectName = (string) ($row['subject_name'] ?? '');
            // in-app #613: "9/1期" read as a lesson date; it is when the contract starts.
            $courseStart = (string) preg_replace('/期$/u', '', (string) ($row['course_period'] ?? ''));
            $courseLabel = $subjectName . ($courseStart !== '' ? ($subjectName !== '' ? '，' : '') . $courseStart . ' 開始' : '');
            $start = (string) ($row['start_time'] ?? '');
            $end = (string) ($row['end_time'] ?? '');
            // Human summary only; overlap_details retains the diagnostic source enum.
            $source = (string) ($row['source'] ?? '');
            $sourceLabel = match ($source) {
                'student_class' => '固定課程',
                'class_session' => '已排的課',
                'schedule' => '排課紀錄',
                'trial_hold' => '試聽暫留',
                default => $source,
            };
            $occupant = $sid > 0
                ? $sid . '|' . $studentLabel
                : 'anon:' . $source . ':' . (string) ($row['source_id'] ?? '') . '|' . $studentLabel;
            // The course id keeps two duplicate contracts apart; a contract and its own sessions share it.
            $variant = (string) ($row['course_id'] ?? '') . '|' . $courseLabel . '|' . $start . '|' . $end;
            $dow = (int) ($row['day_of_week'] ?? 0);
            $when = $source === 'student_class'
                ? (isset(self::WEEKDAY_LABELS[$dow]) ? '每週' . self::WEEKDAY_LABELS[$dow]
                    . (!empty($row['course_end_date']) ? '（到 ' . Carbon::parse((string) $row['course_end_date'])->format('n/j') . '）' : '') : '')
                : (!empty($row['schedule_date']) ? Carbon::parse((string) $row['schedule_date'])->format('n/j') : '');
            if (!isset($groups[$occupant])) {
                $groups[$occupant] = ['student' => $studentLabel, 'variants' => []];
            }
            if (!isset($groups[$occupant]['variants'][$variant])) {
                $groups[$occupant]['variants'][$variant] = ['course' => $courseLabel, 'start' => $start, 'end' => $end, 'when' => [], 'sources' => []];
            }
            if ($when !== '' && !in_array($when, $groups[$occupant]['variants'][$variant]['when'], true)) {
                $groups[$occupant]['variants'][$variant]['when'][] = $when;
            }
            if ($sourceLabel !== '' && !in_array($sourceLabel, $groups[$occupant]['variants'][$variant]['sources'], true)) {
                $groups[$occupant]['variants'][$variant]['sources'][] = $sourceLabel;
            }
        }

        $groups = array_values($groups);
        $segments = [];
        $max = min(5, count($groups));
        for ($i = 0; $i < $max; $i++) {
            $parts = [];
            foreach ($groups[$i]['variants'] as $v) {
                // e.g. 甲（數學，8/1 開始）每週六 13:00–15:00 固定課程
                $text = str_replace('） ', '）', implode(' ', array_filter([
                    implode('、', $v['when']),
                    $v['start'] !== '' || $v['end'] !== '' ? $v['start'] . '–' . $v['end'] : '',
                    implode('＋', $v['sources']),
                ], fn ($s) => $s !== '')));
                $parts[] = $v['course'] !== '' ? "（{$v['course']}）{$text}" : $text;
            }
            $joined = implode('、', $parts);
            $segments[] = $groups[$i]['student'] . ($joined === '' || str_starts_with($joined, '（') ? '' : ' ') . $joined;
        }

        if (count($groups) > $max) {
            $segments[] = sprintf('...其餘 %d 筆', count($groups) - $max);
        }

        return implode('；', $segments);
    }

    /**
     * Build occupancy entries for a teacher on one concrete date.
     * Data source order:
     * 1) ClassSession (actual scheduled sessions)
     * 2) schedules.status=scheduled (rescheduled-to / extra sessions not yet synced)
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildTeacherDateOccupancyEntries(
        int $teacherId,
        int $branchId,
        string $date,
        ?int $excludeScheduleId = null,
        ?int $excludeStudentId = null,
        ?int $excludeCourseId = null,
        ?string $targetStartTime = null,
        ?string $targetEndTime = null,
        bool $lock = false,
        bool $includeSubstitutedForRoom = false,
        ?int $excludeTrialHoldId = null
    ): array {
        $site = \App\Support\TeachingCampus::sameSiteIds($branchId); // #5855: one site = one place; its campuses' lessons are this campus's lessons
        $partnerIds = array_merge(...array_map(fn ($p) => in_array($p[0], $site, true) ? [$p[1]] : (in_array($p[1], $site, true) ? [$p[0]] : []), \App\Support\TeachingCampus::pairs()));
        $scheduleBranches = array_values(array_unique(array_merge($site, $partnerIds, DB::table('StudentClass as sc')->join('Student as owner_s', 'owner_s.id', '=', 'sc.StudentID')->whereIn('sc.teaching_campus_id', $site)->distinct()->pluck('owner_s.CampusID')->map(fn ($id) => (int) $id)->all())));
        $scheduleRowsQuery = DB::table($lock ? DB::raw('schedules FORCE INDEX (idx_schedules_teacher_day)') : 'schedules')
            ->when(count($scheduleBranches) === 1, fn ($q) => $q->where('branch_id', $scheduleBranches[0]), fn ($q) => $q->whereIn('branch_id', $scheduleBranches))->where('teacher_id', $teacherId)->where('schedule_date', $date)
            ->select(['id', 'branch_id', 'student_id', 'status', 'start_time', 'end_time', 'class_type', 'student_course_id', 'original_schedule_id', 'type']);

        if ($excludeScheduleId) {
            $scheduleRowsQuery->where('id', '!=', $excludeScheduleId);
        }
        if ($excludeCourseId && ($targetStartTime === null || $targetEndTime === null)) {
            $scheduleRowsQuery->where('student_course_id', '!=', $excludeCourseId);
        }
        SubstituteScheduleService::excludeLeaveAnchors($scheduleRowsQuery, $lock);
        $rawScheduleRows = $scheduleRowsQuery->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $classSessions = $this->teacherSessionsAtCampus($teacherId, $branchId, $date, $lock);
        $courseMeta = $this->loadCourseTeacherMeta($rawScheduleRows->pluck('student_course_id')->map(fn ($id) => (int) $id)->all(), $lock);
        $scheduleRows = $rawScheduleRows->filter(fn ($r): bool => in_array(
            ($cid = (int) ($r->student_course_id ?? 0)) > 0 && (int) ($courseMeta[$cid]->teaching_campus_id ?? 0) > 0
                ? (int) $courseMeta[$cid]->teaching_campus_id : (int) ($r->branch_id ?? 0)
        , $site, true))->values();

        $freed = SubstituteScheduleService::freedOccurrences($scheduleRows, $date);
        $scheduledRows = $scheduleRows->where('status', 'scheduled')->values();

        // #1296：同 key 的 ClassSession 已全數取消 → scheduled 例外 row 視為 stale，
        // 不可再計入老師佔用（否則代課挑選會出現假衝堂／假已滿）。
        $scheduledRows = app(StaleScheduleExceptionFilter::class)
            ->rejectStale($scheduledRows, $date, $lock);
        $scheduledRows = $this->withoutDeletedCourseSchedules($scheduledRows, $courseMeta);

        $sessionTeachers = SubstituteScheduleService::teachersForOccurrences(array_map(fn ($row) => [
            'course_id' => (int) $row->StudentClassID, 'date' => $date,
            'start_time' => (string) $row->StartTime, 'contract_teacher_id' => $teacherId,
        ], $classSessions->all()), $lock);
        $entries = [];
        $existingKeys = [];
        $classSessionCourseIds = [];
        foreach ($classSessions as $row) {
            $courseId = (int) ($row->StudentClassID ?? 0);
            $key = SubstituteScheduleService::occurrenceKey($courseId, $date, (string) $row->StartTime);
            $effectiveTeacher = $sessionTeachers[$key] ?? $teacherId;
            $occupiesTeacher = $effectiveTeacher === $teacherId;
            if ($courseId > 0 && isset($freed[$key])
                && (!$includeSubstitutedForRoom || $freed[$key] === 'leave' || $occupiesTeacher)) {
                continue;
            }
            if (!$includeSubstitutedForRoom && $courseId > 0 && !$occupiesTeacher) {
                continue;
            }
            if ($excludeStudentId && (int) ($row->StudentID ?? 0) === $excludeStudentId) {
                continue;
            }

            $start = $this->normalizeTime($row->StartTime ?? null);
            $end = $this->normalizeTime($row->EndTime ?? null);
            if (!$start || !$end) {
                continue;
            }

            if ($excludeCourseId && $courseId === $excludeCourseId) {
                if ($targetStartTime === null || $targetEndTime === null || ($start === $targetStartTime && $end === $targetEndTime)) {
                    continue;
                }
            }

            $entries[] = [
                'source' => 'class_session',
                'source_id' => $courseId,
                'student_id' => (int) ($row->StudentID ?? 0),
                'class_type' => (string) ($row->ClassType ?? 'one_on_one'),
                'room_id' => $row->room_id ? (int) $row->room_id : null,
                'start_time' => $start,
                'end_time' => $end,
            ] + ($includeSubstitutedForRoom ? ['room_teacher_id' => $effectiveTeacher] : []) + (($row->ClassType ?? '') === 'trial' ? ['trial_target_class_type' => $row->trial_target_class_type ?? null] : []);
            $existingKeys[$courseId . '|' . $start . '|' . $end] = true;
            if ($courseId > 0) {
                $classSessionCourseIds[$courseId] = true;
            }
        }

        $scheduleTeachers = $this->scheduleTeachers($scheduledRows, $courseMeta, $teacherId, $date, $lock);
        foreach ($scheduledRows as $row) {
            $start = $this->normalizeTime($row->start_time ?? null);
            $end = $this->normalizeTime($row->end_time ?? null);
            if (!$start || !$end) {
                continue;
            }

            $courseId = (int) ($row->student_course_id ?? 0);
            if ($courseId > 0 && isset($freed[SubstituteScheduleService::occurrenceKey($courseId, $date, $start)])) {
                continue;
            }
            if ($excludeStudentId && (int) ($row->student_id ?? 0) === $excludeStudentId) {
                continue;
            }
            if ($excludeCourseId && $courseId === $excludeCourseId) {
                if ($targetStartTime === null || $targetEndTime === null || ($start === $targetStartTime && $end === $targetEndTime)) {
                    continue;
                }
            }
            // If this course already has a concrete ClassSession on the date,
            // trust ClassSession as the source of truth and ignore stale schedule overrides.
            if ($courseId > 0 && isset($classSessionCourseIds[$courseId])) {
                continue;
            }
            $meta = $courseId > 0 ? ($courseMeta[$courseId] ?? null) : null;
            $effectiveTeacher = $scheduleTeachers[SubstituteScheduleService::occurrenceKey($courseId, $date, (string) $row->start_time)] ?? $teacherId;
            if (!$this->scheduleRowOccupiesQueriedTeacher($row, $teacherId, $meta, $effectiveTeacher, $includeSubstitutedForRoom)) {
                continue;
            }
            $classType = (string) ($row->class_type ?: ($meta->ClassType ?? 'one_on_one'));
            $roomId = $meta?->room_id ? (int) $meta->room_id : null;
            $key = $courseId . '|' . $start . '|' . $end;
            if ($courseId > 0 && isset($existingKeys[$key])) {
                continue;
            }

            $entries[] = [
                'source' => 'schedule',
                'source_id' => (int) ($row->id ?? 0),
                'course_id' => $courseId,
                'student_id' => (int) ($row->student_id ?? 0),
                'class_type' => $classType,
                'room_id' => $roomId,
                'start_time' => $start,
                'end_time' => $end,
            ] + ($includeSubstitutedForRoom ? ['room_teacher_id' => $effectiveTeacher] : []) + ($classType === 'trial' && $meta ? ['trial_target_class_type' => $meta->trial_target_class_type ?? null] : []);
        }

        // #3590 item 9 (flag on): a substitute on a makeup occurrence is busy too.
        foreach (array_merge(...array_map(fn (int $campus) => SubstituteScheduleService::makeupOccurrencesTaughtBy($teacherId, $date, $excludeScheduleId ? [$excludeScheduleId] : [], $excludeStudentId, $campus, $lock), $site)) as $row) {
            $start = $this->normalizeTime($row->start_time);
            $end = $this->normalizeTime($row->end_time);
            $courseId = (int) $row->student_course_id;
            if (!$start || !$end || ($excludeCourseId && $courseId === $excludeCourseId && ($targetStartTime === null || $targetEndTime === null || ($start === $targetStartTime && $end === $targetEndTime)))) {
                continue;
            }
            $entries[] = [
                'source' => 'schedule',
                'source_id' => (int) $row->id,
                'course_id' => $courseId,
                'student_id' => (int) $row->student_id,
                'class_type' => (string) $row->class_type,
                'room_id' => (int) ($row->room_id ?? 0) ?: null,
                'start_time' => $start,
                'end_time' => $end,
            ] + ($includeSubstitutedForRoom ? ['room_teacher_id' => $teacherId] : []);
        }

        foreach (self::heldTrialHolds($teacherId, $site, $date, $date, $excludeTrialHoldId, $lock) as $hold) {
            $entries[] = self::trialHoldEntry($hold);
        }

        return $entries;
    }

    private function teacherSessionsAtCampus(int $teacherId, int $branchId, string $date, bool $lock): \Illuminate\Support\Collection
    {
        $site = \App\Support\TeachingCampus::sameSiteIds($branchId); // #5855: campuses of one site are read together
        $queries = $lock ? [
            DB::table(DB::raw('Student as st FORCE INDEX (idx_student_campus_name)'))
                ->join(DB::raw('StudentClass as sc FORCE INDEX (idx_sc_student_teacher)'), 'sc.StudentID', '=', 'st.id')
                ->join(DB::raw('ClassSession as cs FORCE INDEX (cs_scid_sessiondate_idx)'), 'cs.StudentClassID', '=', 'sc.ID')
                ->whereIn('st.CampusID', $site)->whereNull('sc.teaching_campus_id'),
            DB::table(DB::raw('StudentClass as sc FORCE INDEX (sc_teaching_campus_teacher_idx)'))
                ->join(DB::raw('ClassSession as cs FORCE INDEX (cs_scid_sessiondate_idx)'), 'cs.StudentClassID', '=', 'sc.ID')
                ->whereIn('sc.teaching_campus_id', $site),
        ] : [DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->whereIn(DB::raw(StudentClass::teachingCampusSql()), $site)];
        $sessions = collect();
        foreach ($queries as $query) {
            $sessions = $sessions->concat($query->where('sc.TeacherID', $teacherId)->where('sc.Stop', 0)
                ->when($lock, fn ($q) => $q->where('cs.SessionDate', $date), fn ($q) => $q->whereDate('cs.SessionDate', $date))
                ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses())
                ->select([$lock ? DB::raw('STRAIGHT_JOIN cs.StudentClassID') : 'cs.StudentClassID',
                    'cs.StartTime', 'cs.EndTime', 'sc.StudentID', 'sc.ClassType', 'sc.room_id', 'sc.trial_target_class_type'])
                ->when($lock, fn ($q) => $q->lockForUpdate())->get());
        }
        return $sessions;
    }

    /**
     * 試聽暫留 (in-app #575): held holds of a teacher between two dates (inclusive), at one campus or,
     * with a null campus, everywhere (the cross-campus busy check). Cancelled and converted holds free the slot;
     * a converted hold's trial lesson occupies it from then on.
     *
     * @return \Illuminate\Support\Collection<int, \stdClass>
     */
    public static function heldTrialHolds(int $teacherId, int|array|null $campusId, string $from, ?string $to = null, ?int $excludeId = null, bool $lock = false): \Illuminate\Support\Collection
    {
        return DB::table('trial_holds')
            ->where('teacher_id', $teacherId)
            ->where('status', \App\Models\TrialHold::HELD)
            ->where('hold_date', '>=', $from)
            ->when($to !== null, fn ($q) => $q->where('hold_date', '<=', $to))
            ->when($campusId !== null, fn ($q) => $q->whereIn('campus_id', (array) $campusId))
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderBy('id')
            ->get(['id', 'campus_id', 'hold_date', 'start_time', 'end_time']);
    }

    /**
     * A hold occupies the teacher exactly like the trial lesson it stands for: one anonymous trial seat,
     * no course (course_id 0 so nothing reads the hold id as a StudentClass id) and no room.
     *
     * @return array<string, mixed>
     */
    public static function trialHoldEntry(object $hold): array
    {
        return [
            'source' => 'trial_hold',
            'source_id' => (int) $hold->id,
            'course_id' => 0,
            'student_id' => 0,
            'class_type' => 'trial',
            'room_id' => null,
            'start_time' => substr((string) $hold->start_time, 0, 5),
            'end_time' => substr((string) $hold->end_time, 0, 5),
            'schedule_date' => substr((string) $hold->hold_date, 0, 10),
        ];
    }

    /**
     * Load StudentClass meta needed for occupancy provenance (ClassType/room/TeacherID/Stop).
     *
     * @param  list<int>  $courseIds
     * @return array<int, object>
     */
    private function loadCourseTeacherMeta(array $courseIds, bool $lock = false): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $courseIds))));
        if ($ids === []) {
            return [];
        }
        $courseMeta = [];
        foreach (DB::table('StudentClass')->whereIn('ID', $ids)->select(['ID', 'ClassType', 'room_id', 'TeacherID', 'Stop', 'trial_target_class_type', 'teaching_campus_id'])->orderBy('ID')->when($lock, fn ($q) => $q->sharedLock())->get() as $meta) {
            $courseMeta[(int) $meta->ID] = $meta;
        }

        return $courseMeta;
    }

    /** Nightly count (bugs:verify-reproductions): rows withoutDeletedCourseSchedules() has to hide. Standalone rows (null / 0) are not orphans. */
    public const ORPHAN_SCHEDULE_ROWS_SQL = 'SELECT COUNT(*) AS c FROM schedules s WHERE s.student_course_id > 0
        AND NOT EXISTS (SELECT 1 FROM StudentClass sc WHERE sc.ID = s.student_course_id)';

    /**
     * @param array<int, object> $rows
     * @param array<int, object> $courseMeta
     * @return array<int, object>
     */
    private function withoutDeletedCourseSchedules(array $rows, array $courseMeta): array
    {
        $refs = [];
        foreach ($rows as $row) {
            $courseId = (int) ($row->student_course_id ?? 0);
            if ($courseId > 0 && !isset($courseMeta[$courseId]) && !isset($refs[$courseId])) {
                $refs[$courseId] = SecurityAuditEvent::ref('student_class', $courseId);
            }
        }
        if ($refs === []) {
            return $rows;
        }

        // A missing course alone is ambiguous. Contract deletion writes the
        // audit row in the same transaction, so require that evidence to free the slot.
        $deletedRefs = DB::table('security_audit_events')
            ->where('event_type', 'student_class.deleted')
            ->where('outcome', 'success')
            ->whereIn('subject_ref', array_values($refs))
            ->pluck('subject_ref')
            ->flip()
            ->all();

        return array_values(array_filter($rows, static function ($row) use ($refs, $deletedRefs): bool {
            $ref = $refs[(int) ($row->student_course_id ?? 0)] ?? null;

            return $ref === null || !isset($deletedRefs[$ref]);
        }));
    }

    /**
     * H1 / #4245: a schedules row already filtered by teacher_id still occupies the queried
     * teacher only when occurrence provenance says so.
     *
     * Empty original_schedule_id alone does NOT prove stale — legal extra/makeup rows keep
     * their own teacher (type=extra), and RescheduleSessionService destinations also set
     * original_schedule_id for an optional different teacher. makeupOccurrencesTaughtBy
     * deliberately excludes rows already named for the queried teacher, so it cannot recover
     * a wrongly skipped own-teacher extra row.
     *
     * Keep: contract TeacherID match; type=extra|makeup; original_schedule_id set (substitute /
     * reschedule destination). Skip: normal leftover after contract teacher moved away.
     */
    private function scheduleRowOccupiesQueriedTeacher(object $row, int $queriedTeacherId, ?object $courseMeta, int $effectiveTeacherId, bool $includeSubstitutedForRoom = false): bool
    {
        if ($courseMeta === null) {
            return true;
        }
        $contractTeacherId = (int) ($courseMeta->TeacherID ?? 0);
        $type = strtolower(trim((string) ($row->type ?? '')));
        // A stopped course's unlinked normal projection is no longer a
        // reservation, even when no ClassSession was materialized. Preserve
        // extra and linked rows: their independent occupancy is ambiguous.
        if ((int) ($courseMeta->Stop ?? 0) === 1 && $type === 'normal' && (int) ($row->original_schedule_id ?? 0) <= 0) {
            return false;
        }
        $isExtra = $type === 'extra' || $type === 'makeup';
        // Preserve #4245: a normal leftover of a contract-teacher edit is not
        // evidence of a substitute. Legal extras and linked destinations are.
        if ($contractTeacherId !== $queriedTeacherId && !$isExtra && (int) ($row->original_schedule_id ?? 0) <= 0) {
            return false;
        }

        return $includeSubstitutedForRoom || $effectiveTeacherId === $queriedTeacherId;
    }

    /** @param array<int, object> $rows @param array<int, object> $meta @return array<string, int> */
    private function scheduleTeachers(array $rows, array $meta, int $teacherId, ?string $date = null, bool $lock = false): array
    {
        $occurrences = [];
        foreach ($rows as $row) {
            $id = (int) ($row->student_course_id ?? 0);
            if ($id <= 0 || !isset($meta[$id])) continue;
            $extra = in_array(strtolower((string) ($row->type ?? '')), ['extra', 'makeup'], true);
            $occurrences[] = ['course_id' => $id, 'date' => $date ?? substr((string) $row->schedule_date, 0, 10),
                'start_time' => (string) $row->start_time, 'contract_teacher_id' => $extra ? $teacherId : (int) $meta[$id]->TeacherID];
        }
        return SubstituteScheduleService::teachersForOccurrences($occurrences, $lock);
    }
}
