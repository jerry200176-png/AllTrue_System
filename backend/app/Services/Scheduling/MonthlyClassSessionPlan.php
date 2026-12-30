<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\Schedule;
use App\Models\StudentClass;
use App\Services\TeacherClassCalendar;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** Same-day monthly slots and their existing lesson identities. No writes. */
final class MonthlyClassSessionPlan
{
    /** @param Collection<int, StudentClass> $classes */
    public function forDate(Collection $classes, string $targetDate): \Generator
    {
        if ($targetDate < Carbon::today('Asia/Taipei')->toDateString()) {
            FixedWeekdayHistory::load($classes);
        }

        // #546/TD-018：批次預載「抑制例外（請假/調課等）」與「既有堂次」，
        // 取代原本逐 slot 兩次 exists()（N+1，會隨老師當日課數線性增長）。
        // 以 classId|HH:MM 為鍵；TIME 欄位比較本就忽略秒，與原 SQL 語意一致。
        $classIds = $classes->pluck('ID')->map(fn ($v) => (int) $v)->all();
        // #3901 (R136/R155): one row per lesson already on this date; see monthlyLessonRowsByClass().
        $rowsByClass = !empty($classIds) ? $this->monthlyLessonRowsByClass($classIds, $targetDate) : [];

        foreach ($classes as $studentClass) {
            $startDate = $studentClass->StartDate ? Carbon::parse($studentClass->StartDate)->toDateString() : null;
            $endDate = $studentClass->EndDate ? Carbon::parse($studentClass->EndDate)->toDateString() : null;
            if ($startDate && $targetDate < $startDate) {
                continue;
            }
            if ($endDate && $targetDate > $endDate) {
                continue;
            }

            $slots = $this->slotsForDate($studentClass, $targetDate);
            if (empty($slots)) {
                continue;
            }
            $slotStarts = array_values(array_unique(array_map(fn ($slot) => substr((string) $slot['start_time'], 0, 5), $slots)));
            $covered = $this->monthlyCoveredSlotStarts($slotStarts, $rowsByClass[(int) $studentClass->ID] ?? [], $targetDate);

            yield [$studentClass, $slots, $covered];
        }
    }

    /**
     * #3901 (R136/R155): the lessons each monthly course already has on the date, one row per lesson:
     * [current HH:MM, frozen original date, frozen original HH:MM]. An independently identified moved lesson (then put on
     * leave / cancelled) still stands for the contract slot it came from, so a read adds no replacement.
     * - A ClassSession is authoritative; a Schedule marker at its time is the same lesson (counted once).
     * - Frozen identity comes from the session, else from a Schedule row of the same lesson: its TD-076
     *   columns, else the original_schedule_id reschedule chain back to the slot it left. A chain that
     *   starts on another date is a moved-in lesson and stands for no slot of this date.
     * - A makeup (type=extra) has no series slot: each extra Schedule absorbs one identity-less session
     *   at its time. A session with frozen identity, or with a marker identity at its time, is never a makeup.
     * - Same-time sessions take the distinct marker identities one-for-one.
     * - A rescheduled marker that was itself a move target is an intermediate hop, not a lesson.
     * - Superseded schedules (TD-076 repair history) and internal reschedule placeholders are ignored.
     *
     * @param  list<int>  $classIds
     * @return array<int, list<array{0:string,1:?string,2:?string}>>
     */
    public function monthlyLessonRowsByClass(array $classIds, string $targetDate): array
    {
        $hm = fn ($t): string => substr((string) $t, 0, 5);
        $ymd = fn ($d): ?string => $d ? Carbon::parse($d)->toDateString() : null;
        $isExtra = fn (Schedule $r): bool => strtolower((string) $r->type) === 'extra';
        $schedules = TeacherClassCalendar::monthlyScheduleMarkers($classIds, $targetDate);
        $origin = function (Schedule $row) use ($schedules, $hm, $ymd, $targetDate): array {
            $cur = $row;
            for ($hops = 0; $hops < \App\Services\BackfillScheduleOccurrenceIdentityService::MAX_HOPS; $hops++) {
                if ($cur->original_start_time || (int) ($cur->original_schedule_id ?? 0) <= 0) {
                    break;
                }
                $parent = $schedules->get((int) $cur->original_schedule_id);
                if (!$parent instanceof Schedule) {
                    return ['', '--:--']; // moved in from another date: stands for no slot of this date
                }
                $cur = $parent;
            }
            // #3970: a row reached on the last hop gets the same terminal check as inside the loop. A row that
            // still has a parent is not the root, so a chain longer than the limit keeps no identity (Codex r4347251344).
            if ($cur->original_start_time) {
                return [$ymd($cur->original_schedule_date), $hm($cur->original_start_time)];
            }

            return $cur === $row || (int) ($cur->original_schedule_id ?? 0) > 0 ? [null, null] : [$targetDate, $hm($cur->start_time)];
        };
        $scheduleKey = fn (Schedule $r): string => (int) $r->student_course_id . '|' . $hm($r->start_time);
        $extraBudget = [];
        $sameLesson = [];
        foreach ($schedules as $r) {
            if (strtolower((string) $r->status) === Schedule::STATUS_SUPERSEDED) {
                continue; // TD-076 repair history: invisible to readers, never an identity or a makeup
            }
            if ($isExtra($r)) {
                $extraBudget[$scheduleKey($r)] = ($extraBudget[$scheduleKey($r)] ?? 0) + 1;
            } else {
                $sameLesson[$scheduleKey($r)][] = $r;
            }
        }
        // Distinct slot identities the markers at one time stand for. Same-time sessions consume them
        // one-for-one (two cancelled lessons from different slots cover both); a further session repeats the
        // last one. Identities no session consumed stay in $pending for their own marker rows below.
        $pending = [];
        /** @var array<string, array{0:?string,1:?string}> $last */
        $last = [];
        $hasOrigin = function (string $key) use (&$pending, &$last, $sameLesson, $origin): bool {
            if (!isset($pending[$key])) {
                $pending[$key] = [];
                foreach ($sameLesson[$key] ?? [] as $r) {
                    $found = $origin($r);
                    if ($found[1] !== null && !in_array($found, $pending[$key], true)) {
                        $pending[$key][] = $found;
                    }
                }
            }

            return $pending[$key] !== [] || isset($last[$key]);
        };
        $nextOrigin = function (string $key) use (&$pending, &$last, $hasOrigin): array {
            if (!$hasOrigin($key)) {
                return [null, null];
            }
            if ($pending[$key] !== []) {
                $last[$key] = array_shift($pending[$key]);
            }

            return $last[$key];
        };

        $rows = [];
        $taken = [];
        // Internal reschedule placeholders are bookkeeping, hidden from the index; they stand for no lesson.
        $sessions = ClassSession::whereIn('StudentClassID', $classIds)->whereDate('SessionDate', $targetDate)
            ->where(fn ($q) => $q->whereNull('Note')->orWhere('Note', 'NOT LIKE', '%cancelled-duplicate-reschedule-placeholder%'))
            ->orderBy('id')->get(['id', 'StudentClassID', 'StartTime', 'OriginalSessionDate', 'OriginalStartTimeHM']);
        foreach ($sessions as $s) {
            $classId = (int) $s->StudentClassID;
            $key = $classId . '|' . $hm($s->StartTime);
            if ($s->OriginalStartTimeHM) {
                $rows[$classId][] = [$hm($s->StartTime), $ymd($s->OriginalSessionDate), $hm($s->OriginalStartTimeHM)];
            } elseif (($extraBudget[$key] ?? 0) > 0 && !$hasOrigin($key)) {
                // The makeup's own session. A marker identity at this time means a regular lesson
                // moved here, so the identity wins over the makeup.
                $extraBudget[$key]--;

                continue;
            } else {
                $rows[$classId][] = [$hm($s->StartTime), ...$nextOrigin($key)];
            }
            $taken[$key] = true;
        }

        $coveringStatuses = [...SessionStatus::confirmedLeaveStatuses(), 'rescheduled', SessionStatus::CANCELLED];
        foreach ($sameLesson as $key => $markers) {
            $markers = array_values(array_filter($markers, fn (Schedule $r) => in_array(strtolower((string) $r->status), $coveringStatuses, true)
                && !(strtolower((string) $r->status) === 'rescheduled' && (int) ($r->original_schedule_id ?? 0) > 0)));
            if ($markers === []) {
                continue;
            }
            $classId = (int) $markers[0]->student_course_id;
            $hasOrigin($key);
            $emitted = false;
            // Each lesson marker whose identity no session at this time took still stands for its own slot
            // (a partially materialized same-time group keeps every lesson it records).
            foreach ($markers as $r) {
                $found = $origin($r);
                $at = array_search($found, $pending[$key], true);
                if ($found[1] !== null && $at !== false) {
                    array_splice($pending[$key], (int) $at, 1);
                    $rows[$classId][] = [$hm($r->start_time), ...$found];
                    $emitted = true;
                }
            }
            if (!$emitted && !isset($taken[$key])) {
                $rows[$classId][] = [$hm($markers[0]->start_time), ...$nextOrigin($key)];
            }
        }

        return $rows;
    }

    /**
     * #3901: which contract slots of a monthly course already have a lesson on the date.
     *
     * @param  list<string>  $slotStarts  contract slot start times (HH:MM) of the weekday
     * @param  list<array{0:string,1:?string,2:?string}>  $rows  [current HH:MM, frozen original date, frozen original HH:MM] per lesson
     * @return array<string, true>
     */
    private function monthlyCoveredSlotStarts(array $slotStarts, array $rows, string $targetDate): array
    {
        $covered = [];
        foreach ($rows as [$current, $originDate, $originHm]) {
            if ($originHm !== null && $originDate === $targetDate) {
                $covered[$originHm] = true;
            }
            if (in_array($current, $slotStarts, true)) {
                $covered[$current] = true;
            }
        }
        // Legacy off-contract rows without independent identity are ambiguous: retain exact-time coverage.

        return $covered;
    }

    /** @return array<int, array{start_time:string,end_time:string}> */
    public function slotsForDate(StudentClass $course, string $date): array
    {
        $weekday = (int) Carbon::parse($date)->dayOfWeekIso;
        $prior = FixedWeekdayHistory::beforeCutoff($course->fixedWeekdayHistory ?? [], $date);
        if ($prior === null) {
            return $this->slotsForWeekday($course, $weekday);
        }
        return array_map(fn ($slot) => ['start_time' => $slot['start'] . ':00', 'end_time' => $slot['end'] . ':00'], $prior[$weekday] ?? []);
    }

    /**
     * @return array<int, array{start_time:string,end_time:string}>
     */
    public function slotsForWeekday(StudentClass $studentClass, int $isoWeekday): array
    {
        $globalDuration = max(30, (int) ($studentClass->SessionDuration ?? 120));
        $candidates = [
            ['week', 'time', null],
            ['week1', 'time1', 'duration1'],
            ['week2', 'time2', 'duration2'],
            ['week3', 'time3', 'duration3'],
            ['week4', 'time4', 'duration4'],
            ['week5', 'time5', 'duration5'],
            ['week6', 'time6', 'duration6'],
        ];

        $slots = [];
        foreach ($candidates as [$weekField, $timeField, $durationField]) {
            $weekday = (int) ($studentClass->{$weekField} ?? 0);
            if ($weekday !== $isoWeekday) {
                continue;
            }
            $time = trim((string) ($studentClass->{$timeField} ?? ''));
            if ($time === '') {
                continue;
            }
            $start = $this->normalizeTime($time);
            $duration = $durationField ? (int) ($studentClass->{$durationField} ?? 0) : 0;
            if ($duration < 30) {
                $duration = $globalDuration;
            }

            $slots[] = [
                'start_time' => $start,
                'end_time'   => $this->computeEndTime($start, $duration),
            ];
        }

        usort($slots, fn ($a, $b) => strcmp($a['start_time'], $b['start_time']));

        return $slots;
    }

    private function normalizeTime(string $time): string
    {
        $parsed = Carbon::createFromFormat('H:i', substr($time, 0, 5));
        return $parsed->format('H:i:s');
    }

    private function computeEndTime(string $startTime, int $durationMinutes): string
    {
        return Carbon::createFromFormat('H:i:s', $startTime)
            ->addMinutes($durationMinutes)
            ->format('H:i:s');
    }
}
