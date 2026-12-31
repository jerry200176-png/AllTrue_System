<?php

namespace App\Services\SeasonPlan;

use App\Models\StudentClass;
use App\Services\ManualSessionBookingService;
use App\Services\ScheduleGuardService;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\SubstituteService;
use App\Support\AttendanceStatus;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Finds dates for added lessons with the course's own teacher. Occupancy comes from SubstituteService and the capacity and
 * room answers from ScheduleGuardService, the same rules as booking; this class only chooses among what they allow.
 * Everything is read once per open day, never per student. Suggestions are placed one after another and each one takes its
 * seat, so two of them never get the same last seat or the same teacher hour. Nothing is saved.
 */
final class SeasonPlanSlots
{
    private const OPEN = 9 * 60;
    private const CLOSE = 21 * 60 + 30;
    private const STEP = 30;

    /** @var array<string,array<int,list<array<string,mixed>>>> date => teacher => who is with that teacher when */
    private array $teacherDay = [];

    /** @var array<string,array<int,list<array{int,int}>>> date => student => busy minutes */
    private array $studentDay = [];

    /** @var array<int,list<int>> student => all student rows of the same child (student_identity_members) */
    private array $sameChild = [];

    /** @var array<string,true> student|date that already got an added lesson */
    private array $added = [];

    /** @var array<string,int> contract|date|start => lesson there: 2 = on the calendar, 1 = on leave, 0 = cancelled */
    private array $booked = [];

    public function __construct(private readonly SubstituteService $substitutes, private readonly ScheduleGuardService $guard) {}

    /**
     * @param  list<array<string,mixed>>  $candidates  SeasonPlanCandidates rows, first served first; `keep` = approved dates (null = pick), `known` = those saved before
     * @return array<int,list<array{date:string,start_time:string,end_time:string,shared:bool,booked:bool}>> by the candidate's index
     */
    public function allocate(array $candidates, int $branch): array
    {
        $dates = SeasonPlanSettings::openDates();
        if ($candidates !== []) {
            $this->load($candidates, $branch, $dates);
        }

        return array_map(function (array $c) use ($branch, $dates) {
            $c['site'] = $this->site($c['course'], $branch);

            return $c['keep'] !== null ? $this->keep($c, $dates) : $this->pick($c, $dates);
        }, $candidates);
    }

    /** The approved dates that still fit. A saved one that is past or booked for this course stays; one that someone else took is dropped. */
    private function keep(array $c, array $dates): array
    {
        $kept = [];
        $time = fn (array $x): string => "{$x['date']}|{$x['start_time']}|{$x['end_time']}";
        foreach ($c['keep'] as $old) {
            $slot = ['date' => $old['date'], 'start_time' => $old['start_time'], 'end_time' => $old['end_time'], 'shared' => $old['shared']];
            $lesson = max(array_map(fn ($id) => $this->booked["$id|{$slot['date']}|{$slot['start_time']}"] ?? 0, $c['course_ids']));
            if ($lesson === 1) {
                continue; // booking answers that this lesson exists already, and adds nothing
            }
            $slot['booked'] = $lesson === 2;
            $isDone = in_array($time($slot), array_map($time, $c['known']), true) && ($slot['booked'] || $slot['date'] <= SeasonPlanSettings::today());
            if (!$isDone) {
                [$s, $e] = [self::minutes($slot['start_time']), self::minutes($slot['end_time'])];
                $shared = $this->isOpenDay($c, $slot['date'], $dates) && $e - $s === ManualSessionBookingService::durationForDate($c['course'], $slot['date'])
                    ? $this->fits($c, $slot['date'], $s, $e) : null;
                if ($shared === null) {
                    continue;
                }
                $slot['shared'] = $shared;
                $this->take($c, $slot);
            }
            $kept[] = $slot;
        }

        return $kept;
    }

    private function isOpenDay(array $c, string $date, array $dates): bool
    {
        return $c['teacher_active'] && in_array($date, $dates, true) && !isset($this->added[$c['student_id'] . '|' . $date])
            && self::isInContract($c['course'], $date) && !SeasonPlanSettings::isExamDay($c['grade'], $date);
    }

    /** Booking refuses a day before the contract starts, or outside a monthly period. */
    public static function isInContract(StudentClass $course, string $date): bool
    {
        [$from, $to] = [substr((string) $course->StartDate, 0, 10), substr((string) $course->EndDate, 0, 10)];

        return $date >= $from && ($course->ScheduleMode !== 'date' || ($from !== '' && $date <= $to));
    }

    private function pick(array $c, array $dates): array
    {
        $best = [];
        foreach ($dates as $date) {
            if ($date > ($c['next_exam']['ends_on'] ?? '') && $this->isOpenDay($c, $date, $dates) && ($slot = $this->bestOn($c, $date)) !== null) {
                $best[] = $slot;
            }
        }
        usort($best, fn ($a, $b) => [$a['rank'], $a['date']] <=> [$b['rank'], $b['date']]);
        $picked = [];
        foreach ([2, 1] as $gap) { // spread the lessons out; back-to-back days only when nothing else is left
            foreach ($best as $slot) {
                $near = array_filter(array_keys($picked), fn ($d) => abs(Carbon::parse($d)->diffInDays($slot['date'])) < $gap);
                if ($near === [] && count($picked) < (int) config('season_plan.max_slots')) {
                    $picked[$slot['date']] = $slot;
                }
            }
        }
        ksort($picked);

        return array_values(array_map(function (array $slot) use ($c) {
            $this->take($c, $slot);

            return ['date' => $slot['date'], 'start_time' => $slot['start_time'], 'end_time' => $slot['end_time'], 'shared' => $slot['shared'], 'booked' => false];
        }, $picked));
    }

    /** A free seat in a running class first, then an hour next to the teacher's other lessons, then a day the teacher is not in yet. */
    private function bestOn(array $c, string $date): ?array
    {
        $length = ManualSessionBookingService::durationForDate($c['course'], $date);
        $lessons = array_filter($this->teacherDay[$date][$c['course']->TeacherID] ?? [],
            fn ($e) => in_array($e['campus_id'], $c['site'], true));
        $starts = range(self::OPEN, self::CLOSE, self::STEP);
        foreach ($lessons as $e) {
            array_push($starts, $e['s'], $e['e'], $e['s'] - $length);
        }
        $order = [];
        foreach (array_unique($starts) as $s) {
            $gaps = array_map(fn ($e) => max($e['s'] - $s - $length, $s - $e['e']), $lessons); // negative = overlaps a class
            $order[$s] = [$lessons === [] ? 1 : 0, $lessons === [] ? abs($s - 14 * 60) : max(0, min($gaps)), $s];
        }
        asort($order);
        $free = null;
        $classStarts = array_flip(array_column($lessons, 's'));
        foreach (array_keys($order) as $s) {
            if ($free !== null && !isset($classStarts[$s])) {
                continue; // a free hour is found; only a seat in a class can still be better
            }
            // Booking sends the director back to a lesson of this contract that was cancelled or on leave at the same time.
            if (isset($this->booked["{$c['course']->ID}|$date|" . self::clock($s)])) {
                continue;
            }
            $shared = $this->fits($c, $date, $s, $s + $length);
            if ($shared === null || (!$shared && $free !== null)) {
                continue;
            }
            $slot = ['date' => $date, 'start_time' => self::clock($s), 'end_time' => self::clock($s + $length), 'shared' => $shared,
                'rank' => $shared ? 0 : 1 + $order[$s][0]];
            if ($shared) {
                return $slot;
            }
            $free = $slot;
        }

        return $free;
    }

    /** null = not possible, true = joins a running class, false = the teacher is free. */
    private function fits(array $c, string $date, int $s, int $e): ?bool
    {
        // The 加課 window only knows starts on :00 and :30, so a class that starts off that grid cannot be joined from here.
        if ($s < self::OPEN || $e > self::CLOSE || $s % self::STEP !== 0) {
            return null;
        }
        foreach ($this->studentDay[$date][$c['student_id']] ?? [] as [$from, $to]) {
            if ($s < $to && $from < $e) {
                return null;
            }
        }
        $course = $c['course'];
        $type = (string) $course->ClassType;
        $meets = fn (array $x): bool => $s < $x['e'] && $x['s'] < $e;
        $with = array_values(array_filter($this->teacherDay[$date][$course->TeacherID] ?? [], $meets));
        if (array_filter($with, fn ($x) => !in_array($x['campus_id'], $c['site'], true))) {
            return null; // the teacher is at another campus; which types may sit together is the guard's answer below (§R116)
        }
        if ($with !== [] && array_filter($with, fn ($x) => $x['running'] && $x['s'] === $s) === []) {
            return null;
        }
        $slot = ['day_of_week' => (int) date('N', strtotime($date)), 'schedule_date' => $date, 'start_time' => self::clock($s), 'end_time' => self::clock($e)];
        if (!$this->guard->teacherCapacityDecision($type, $slot, $with)['allowed']) {
            return null;
        }
        if ($course->room_id) {
            $inRoom = [];
            foreach ($this->teacherDay[$date] ?? [] as $entries) {
                foreach ($entries as $x) {
                    if ($x['room_id'] === (int) $course->room_id && $meets($x)) {
                        $inRoom[] = $x;
                    }
                }
            }
            if ($this->guard->buildRoomCapacityConflict((int) $course->room_id, $slot, $inRoom, false, (int) $course->TeacherID)) {
                return null;
            }
        }

        return $with !== [];
    }

    private function take(array $c, array $slot): void
    {
        $course = $c['course'];
        $this->occupy($slot['date'], (int) $course->TeacherID, $slot['start_time'], $slot['end_time'], (string) $course->ClassType,
            $c['site'][0], $c['student_id'], (int) $course->room_id, false);
        $this->added[$c['student_id'] . '|' . $slot['date']] = true;
    }

    private function occupy(string $date, int $teacher, string $start, string $end, string $type, int $campus, int $student, int $room, bool $running, string $anonymous = ''): void
    {
        [$s, $e] = [self::minutes($start), self::minutes($end)];
        $this->teacherDay[$date][$teacher][] = [
            's' => $s, 'e' => $e, 'start_time' => self::clock($s), 'end_time' => self::clock($e), 'class_type' => $type,
            'campus_id' => $campus, 'student_id' => $student, 'source_id' => $anonymous, 'running' => $running, 'room_id' => $room,
            // A string on purpose: the room rule counts it as this teacher, but skips the name lookups of its refusal text (no query per try).
            'room_teacher_id' => (string) $teacher,
        ];
        $this->studentBusy($date, $student, $s, $e);
    }

    private function studentBusy(string $date, int $student, int $s, int $e): void
    {
        foreach ($this->sameChild[$student] ?? [$student] as $id) {
            $this->studentDay[$date][$id][] = [$s, $e];
        }
    }

    /** @param  list<string>  $dates */
    private function load(array $candidates, int $branch, array $dates): void
    {
        $this->teacherDay = $this->studentDay = $this->sameChild = $this->added = $this->booked = [];
        $courses = collect($candidates)->pluck('course');
        $groups = DB::table('student_identity_members as m')->join('student_identity_members as o', 'o.identity_group_id', '=', 'm.identity_group_id')
            ->whereIn('m.student_id', $courses->pluck('StudentID'))->where('m.status', 'active')->where('o.status', 'active')
            ->get(['o.identity_group_id', 'o.student_id'])->groupBy('identity_group_id');
        foreach ($groups as $members) {
            $ids = $members->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $this->sameChild += array_fill_keys($ids, $ids);
        }
        $students = $courses->pluck('StudentID')->merge(array_keys($this->sameChild))->unique()->values();

        // Everyone who may be with a suggested teacher, or in a suggested room (colleagues, substitutes of the campus).
        $rooms = $courses->pluck('room_id')->filter()->unique()->values();
        $teachers = $courses->pluck('TeacherID');
        if ($rooms->isNotEmpty()) {
            $teachers = $teachers->merge(DB::table('StudentClass')->whereIn('room_id', $rooms)->where('Stop', 0)->distinct()->pluck('TeacherID'))
                ->merge(DB::table('UserCampus')->whereIn('CampusID', TeachingCampus::sameSiteIds($branch))->pluck('UserID'));
        }
        $teachers = $teachers->map(fn ($id) => (int) $id)->unique()->values()->all();

        // ponytail: about ten small queries per open day, so a two-month summer season wants one ranged read for many teachers.
        $busy = [];
        foreach ($dates as $date) {
            $busy[$date] = $this->substitutes->busySlotsWithCapacityByTeacher($teachers, $date);
        }
        $rows = collect($busy)->flatten(2);
        $roomOf = $rooms->isEmpty() ? collect() : DB::table('StudentClass')->whereIn('ID', $rows->pluck('own_course_id')->unique())->pluck('room_id', 'ID');
        foreach ($busy as $date => $byTeacher) {
            foreach ($byTeacher as $teacher => $slots) {
                foreach ($slots as $x) {
                    [$kind, $id] = explode(':', $x['occupant_key'], 2);
                    $this->occupy($date, $teacher, $x['start_time'], $x['end_time'], $x['class_type'], $x['campus_id'],
                        $kind === 'student' ? (int) $id : 0, (int) ($roomOf[$x['own_course_id']] ?? 0), true, $x['occupant_key']);
                }
            }
        }

        $season = SeasonPlanSettings::season(); // the whole season: a booked date that is past still shows as booked
        $lessons = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->whereIn('sc.StudentID', $students)->whereBetween('cs.SessionDate', [$season['starts_on'], $season['ends_on']])
            ->get(['sc.ID', 'sc.StudentID', 'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'cs.Status']);
        foreach ($lessons as $l) {
            $date = substr((string) $l->SessionDate, 0, 10);
            $key = "{$l->ID}|{$date}|" . substr($l->StartTime, 0, 5);
            $lesson = match (true) {
                in_array($l->Status, SessionStatus::confirmedLeaveStatuses(), true) => 1,
                in_array($l->Status, SessionStatus::futureReservationExclusionStatuses(), true) => 0,
                default => 2,
            };
            $this->booked[$key] = max($lesson, $this->booked[$key] ?? 0);
            if ($lesson !== 2) {
                continue;
            }
            $this->studentBusy($date, (int) $l->StudentID, self::minutes($l->StartTime), self::minutes($l->EndTime));
        }
        $this->loadWeeklyLessons($teachers, $students->all(), $dates);
    }

    /**
     * A contract that is not renewed yet has no lessons on the calendar for the coming weeks, but the student will most likely
     * keep the weekly time. After the last live lesson on the calendar, that time counts as taken.
     */
    private function loadWeeklyLessons(array $teachers, array $students, array $dates): void
    {
        $last = DB::table('ClassSession')->selectRaw('MAX(SessionDate)')->whereColumn('StudentClassID', 'sc.ID')
            ->whereNotIn('Status', SessionStatus::futureReservationExclusionStatuses());
        $rows = DB::table('StudentClass as sc')->join('Student as st', 'st.id', '=', 'sc.StudentID')->where('sc.Stop', 0)
            ->where(fn ($q) => $q->whereIn('sc.TeacherID', $teachers)->orWhereIn('sc.StudentID', $students))
            ->whereExists(fn ($q) => $q->from('ClassSession as h')->whereColumn('h.StudentClassID', 'sc.ID')
                ->whereIn('h.Status', AttendanceStatus::attendedSessionStatuses())
                ->where('h.SessionDate', '>=', Carbon::parse(SeasonPlanSettings::today())->subDays((int) config('season_plan.active_days'))->toDateString()))
            ->select(['sc.*'])->selectRaw(StudentClass::teachingCampusSql() . ' as campus')->selectSub($last, 'last_on')->get();
        foreach ($rows as $row) {
            foreach ($dates as $date) {
                if ($date <= substr((string) $row->last_on, 0, 10)) {
                    continue;
                }
                foreach (self::weeklyTimes($row, $date) as [$start, $length]) {
                    $this->occupy($date, (int) $row->TeacherID, $start, self::clock(self::minutes($start) + $length), (string) $row->ClassType,
                        (int) $row->campus, (int) $row->StudentID, (int) $row->room_id, false);
                }
            }
        }
    }

    /** @return list<array{string,int}> start and minutes of the contract's fixed weekly lessons (StudentClass.week, time) on this date */
    public static function weeklyTimes(object $course, string $date): array
    {
        $times = [];
        foreach (['', 1, 2, 3, 4, 5, 6] as $n) {
            if ($course->{"time$n"} !== null && $course->{"week$n"} !== null
                && ContractSessionSchedule::isoWeekday($course->{"week$n"}) === Carbon::parse($date)->dayOfWeekIso) {
                $times[] = [substr((string) $course->{"time$n"}, 0, 5), (int) (($n === '' ? null : $course->{"duration$n"}) ?: $course->SessionDuration ?: 120)];
            }
        }

        return $times;
    }

    /** @return list<int> the campus the course is taught at, first, and those in the same building */
    private function site(StudentClass $course, int $branch): array
    {
        $campus = (int) ($course->teaching_campus_id ?: $branch);

        return array_values(array_unique([$campus, ...TeachingCampus::sameSiteIds($campus)]));
    }

    private static function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    private static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
