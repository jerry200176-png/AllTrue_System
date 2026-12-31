<?php

namespace App\Services\SeatFill;

use App\Models\StudentClass;
use App\Services\ScheduleGuardService;
use App\Services\TeacherClassCalendar;
use App\Support\ClassTypeCapacity;
use Carbon\Carbon;

/**
 * ABOUTME: Pairs open shared seats with the students who suit them best and keeps only what the schedule guard accepts.
 * ABOUTME: Read-only: it proposes a few seats per campus for a director to call about; it books and sends nothing.
 *
 * @phpstan-import-type Snapshot from SeatFillSnapshotLoader
 * @phpstan-import-type Seat from SeatFillOpenSeats
 * @phpstan-import-type SeatNeed from SeatFillNeedsLoader
 * @phpstan-type Suggestion array{campus_id:int,date:string,weekday:int,start_time:string,end_time:string,teacher_id:int,room_id:int|null,room_checked:bool,seats_left:int,freed_by_leave:bool,class_type:string,subject_id:int,kind:string,income:string,weekly:bool,student_id:int|null,source_id:int|null,score:float,reasons:list<string>}
 * @phpstan-type Report array{campus_id:int,as_of:string,enabled:bool,lesson_days:list<string>,open_seats:int,needs:array<string,int>,checked:int,refused:int,refused_by:array<string,int>,suggestions:list<Suggestion>}
 */
final class SeatFillPlanner
{
    /** A weekly proposal is also held against the student's dated lessons of the next weeks. */
    private const WEEKS_CHECKED = 4;

    /** Runners-up kept per seat and kind of need, in case the guard refuses the first. */
    private const PICKS_PER_SEAT = 5;

    public function __construct(
        private readonly SeatFillSnapshotLoader $snapshots,
        private readonly SeatFillOpenSeats $openSeats,
        private readonly SeatFillNeedsLoader $needs,
        private readonly SeatFillRanker $ranker,
        private readonly ScheduleGuardService $guard,
    ) {
    }

    /** @return list<int> campuses the owner switched on; empty while the engine is off */
    public static function campuses(): array
    {
        return config('seat_fill.enabled') === true ? array_values(array_map('intval', (array) config('seat_fill.campus_ids'))) : [];
    }

    /**
     * Campuses of one site share students and teachers, so whoever is offered at one is not offered again at the next.
     *
     * @param list<int> $campusIds
     * @return list<Report>
     */
    public function planCampuses(array $campusIds, string $asOf, ?int $lessonDays = null): array
    {
        $reports = $earlier = [];
        foreach ($campusIds as $campusId) {
            $reports[] = $report = $this->plan($campusId, $asOf, $earlier, $lessonDays);
            $earlier = array_merge($earlier, $report['suggestions']);
        }

        return $reports;
    }

    /**
     * Up to five suggestions for each of the next lesson days; a person appears once, on the day that suits them best.
     *
     * @param list<Suggestion> $earlier what this run already offers at other campuses
     * @return Report
     */
    public function plan(int $campusId, string $asOf, array $earlier = [], ?int $lessonDays = null): array
    {
        $enabled = in_array($campusId, self::campuses(), true);
        $snapshot = $enabled ? $this->snapshots->load($campusId, $asOf) : ['as_of' => $asOf, 'lessons' => [], 'leaves' => []];
        $seats = $enabled ? $this->openSeats->find($campusId, $snapshot, (int) config('seat_fill.days_ahead')) : [];
        $days = array_slice(array_values(array_unique(array_column($seats, 'date'))), 0, $lessonDays ?? (int) config('seat_fill.lesson_days'));
        $seats = array_values(array_filter($seats, fn (array $seat): bool => in_array($seat['date'], $days, true)));
        $needs = $enabled ? $this->needs->load($campusId, $snapshot) : [];

        $taken = array_fill_keys(array_map(self::person(...), $earlier), true);
        $used = array_map(fn (array $s): array => $s + ['start_min' => (int) SeatFillTime::minutes($s['start_time']), 'end_min' => (int) SeatFillTime::minutes($s['end_time'])], $earlier);
        $suggestions = $refusedBy = [];
        $room = array_fill_keys($days, (int) config('seat_fill.suggestions_per_day'));
        $checked = $refused = 0;
        foreach ($this->candidates($seats, $needs, $snapshot) as [$seat, $need, $score, $reasons]) {
            if (array_sum($room) === 0 || $checked >= (int) config('seat_fill.max_checks')) {
                break;
            }
            if ($room[$seat['date']] === 0 || isset($taken[self::person($need)]) || self::collides($seat, $used)) {
                continue;
            }
            $checked++;
            if ($types = $this->refusals($seat, $need)) {
                $refused++;
                foreach ($types as $type) {
                    $refusedBy[$type] = ($refusedBy[$type] ?? 0) + 1;
                }
                continue;
            }
            $taken[self::person($need)] = true;
            $used[] = $seat;
            $room[$seat['date']]--;
            $suggestions[] = [
                'campus_id' => $campusId, 'date' => $seat['date'], 'weekday' => $seat['weekday'],
                'start_time' => SeatFillTime::clock($seat['start_min']), 'end_time' => SeatFillTime::clock($seat['end_min']),
                'teacher_id' => $seat['teacher_id'], 'room_id' => $seat['room_id'], 'room_checked' => $seat['room_id'] !== null, 'seats_left' => $seat['seats_left'],
                'freed_by_leave' => self::freedByLeave($seat, $need),
                'class_type' => $need['class_type'], 'subject_id' => $need['subject_id'], 'kind' => $need['kind'], 'income' => $need['income'], 'weekly' => $need['weekly'],
                'student_id' => $need['student_id'], 'source_id' => $need['source_id'], 'score' => $score, 'reasons' => [$need['why'], ...(self::freedByLeave($seat, $need) ? ['有同學這天請假，只空這一次'] : []), ...$reasons],
            ];
        }

        usort($suggestions, fn (array $a, array $b): int => [$a['date'], $b['score']] <=> [$b['date'], $a['score']]);

        return ['campus_id' => $campusId, 'as_of' => $asOf, 'enabled' => $enabled, 'lesson_days' => $days, 'open_seats' => count($seats),
            'needs' => array_merge(array_fill_keys(SeatFillNeedsLoader::KINDS, 0), array_count_values(array_column($needs, 'kind'))),
            'checked' => $checked, 'refused' => $refused, 'refused_by' => $refusedBy, 'suggestions' => $suggestions];
    }

    /**
     * Best pairs first within a kind, kinds taking turns, so one large group cannot fill every place on the list.
     *
     * @param list<Seat> $seats
     * @param list<SeatNeed> $needs
     * @param Snapshot $snapshot
     * @return \Generator<int, array{0:Seat,1:SeatNeed,2:float,3:list<string>}>
     */
    private function candidates(array $seats, array $needs, array $snapshot): \Generator
    {
        $taught = $queues = $seenWeekly = [];
        foreach ($snapshot['lessons'] as $lesson) {
            $taught[$lesson['teacher_id']][(int) $lesson['subject_id']] = true;
        }
        foreach ($seats as $seat) {
            // The same weekly lesson comes up twice in two weeks; a weekly proposal is made for the first one only.
            $weekKey = implode('|', [$seat['teacher_id'], $seat['weekday'], $seat['start_min'], $seat['end_min']]);
            $firstWeek = !isset($seenWeekly[$weekKey]);
            $seenWeekly[$weekKey] = true;
            $fitting = array_values(array_filter($needs, fn (array $need): bool => ($firstWeek || !$need['weekly'])
                && isset($taught[$seat['teacher_id']][$need['subject_id']]) && self::fits($seat, $need)));
            if ($fitting === []) {
                continue;
            }
            $freed = array_values(array_filter($fitting, fn (array $need): bool => self::freedByLeave($seat, $need)));
            $picks = $this->ranked($seat, array_values(array_filter($fitting, fn (array $need): bool => !self::freedByLeave($seat, $need))), $snapshot);
            if ($freed !== []) {
                // The ranker thinks in weekly habits, so for this one day the absent student's habit is left out.
                $without = array_values(array_filter($snapshot['lessons'], fn (array $lesson): bool => $lesson['teacher_id'] !== $seat['teacher_id'] || !in_array($lesson['student_id'], $seat['on_leave'], true)));
                $picks = array_merge($picks, $this->ranked($seat, $freed, ['lessons' => $without] + $snapshot));
            }
            $kept = [];
            foreach ($picks as [$need, $score, $reasons]) {
                $kept[$need['kind']] = ($kept[$need['kind']] ?? 0) + 1;
                if ($kept[$need['kind']] <= self::PICKS_PER_SEAT) {
                    $queues[$need['kind']][] = [$seat, $need, $score, $reasons];
                }
            }
        }
        foreach ($queues as $kind => $queue) {
            usort($queue, fn (array $a, array $b): int => $b[2] <=> $a[2]); // stable: equal scores keep the earlier seat first
            $queues[$kind] = $queue;
        }
        $longest = max([0, ...array_map('count', array_values($queues))]);
        for ($turn = 0; $turn < $longest; $turn++) {
            foreach (SeatFillNeedsLoader::KINDS as $kind) {
                if (isset($queues[$kind][$turn])) {
                    yield $queues[$kind][$turn];
                }
            }
        }
    }

    /**
     * @param Seat $seat
     * @param list<SeatNeed> $needs
     * @param Snapshot $snapshot
     * @return list<array{0:SeatNeed,1:float,2:list<string>}> best first
     */
    private function ranked(array $seat, array $needs, array $snapshot): array
    {
        $asked = array_map(fn (array $need): array => ['duration_min' => $seat['end_min'] - $seat['start_min']] + $need, $needs);
        $picks = $asked === [] ? [] : $this->ranker->rankNeedsForSeat($seat, $asked, $snapshot, count($asked));

        return array_map(fn (array $pick): array => [$needs[$pick['need_index']], (float) $pick['score'], $pick['reasons']], $picks);
    }

    /**
     * Would there be no room for this need if the students on leave that day came?
     *
     * @param Seat $seat
     * @param SeatNeed $need
     */
    private static function freedByLeave(array $seat, array $need): bool
    {
        $places = $need['class_type'] === 'trial' ? ScheduleGuardService::TEACHER_SLOT_ABSOLUTE_MAX : ClassTypeCapacity::for($need['class_type']);

        return $seat['on_leave'] !== [] && $seat['students_present'] + count($seat['on_leave']) >= $places;
    }

    /**
     * @param Seat $seat
     * @param SeatNeed $need
     */
    private static function fits(array $seat, array $need): bool
    {
        if (in_array($need['student_id'], $seat['student_ids'], true) || $need['not_date'] === $seat['date']
            // A seat that is free on one day only is no weekly place.
            || (!in_array($need['kind'], SeatFillNeedsLoader::ONE_DAY_KINDS, true) && self::freedByLeave($seat, $need))
            // The newcomer sits through the lesson that is already there; an owed lesson must have that same length.
            || ($need['duration_min'] !== null && $need['duration_min'] !== $seat['end_min'] - $seat['start_min'])
            // Room left for the class type this family buys (#1889), not for the type of the lesson.
            || ($need['class_type'] !== 'trial' && ClassTypeCapacity::for($need['class_type']) <= $seat['students_present'])) {
            return false;
        }
        foreach ($need['unavailable'] as $block) {
            if ($block['weekday'] === $seat['weekday'] && SeatFillTime::overlap($block, $seat)) {
                return false;
            }
        }
        foreach ($need['wanted'] ?? [] as $block) {
            if ($block['weekday'] === $seat['weekday'] && $seat['start_min'] >= $block['start_min'] && $seat['start_min'] < $block['end_min']) {
                return true;
            }
        }

        return $need['wanted'] === null;
    }

    /**
     * Two proposals of one run may not lean on the same teacher or room at the same weekly time: each passes the guard
     * alone, both together might not.
     *
     * @param Seat $seat
     * @param list<array{weekday:int,start_min:int,end_min:int,teacher_id:int,room_id:int|null,...}> $used
     */
    private static function collides(array $seat, array $used): bool
    {
        foreach ($used as $other) {
            if ($seat['weekday'] === $other['weekday'] && SeatFillTime::overlap($seat, $other)
                && ($seat['teacher_id'] === $other['teacher_id'] || ($seat['room_id'] !== null && $seat['room_id'] === $other['room_id']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The real schedule guard decides; the dated-row check only adds lessons the guard's student check does not read.
     *
     * @param Seat $seat
     * @param SeatNeed $need
     * @return list<string> conflict types; empty = accepted
     */
    private function refusals(array $seat, array $need): array
    {
        $time = ['start_time' => SeatFillTime::clock($seat['start_min']), 'end_time' => SeatFillTime::clock($seat['end_min'])];
        $lesson = ['teacher_id' => $seat['teacher_id'], 'branch_id' => $seat['campus_id'], 'class_type' => $need['class_type'], 'room_id' => $seat['room_id']];
        $conflicts = $this->guard->validateScheduleOccurrence($lesson + $time + ['schedule_date' => $seat['date']]);
        if ($need['weekly']) {
            $conflicts = array_merge($conflicts, $this->guard->validateRecurringCourse($lesson + ['start_date' => $seat['date'], 'slots' => [$time + ['day_of_week' => $seat['weekday']]]]));
        }
        $types = array_map(fn (array $conflict): string => (string) ($conflict['type'] ?? 'other'), $conflicts);
        if ($need['student_id'] !== null && $this->studentBusy($need['student_id'], $seat, $time, $need['weekly'] ? self::WEEKS_CHECKED : 1)) {
            $types[] = 'student_overlap';
        }

        return array_values(array_unique($types));
    }

    /**
     * @param Seat $seat
     * @param array{start_time:string,end_time:string} $time
     */
    private function studentBusy(int $studentId, array $seat, array $time, int $weeks): bool
    {
        $course = new StudentClass(['StudentID' => $studentId]);
        for ($week = 0; $week < $weeks; $week++) {
            $date = Carbon::parse($seat['date'])->addWeeks($week)->toDateString();
            if ($this->guard->studentOverlapConflict($course, $date, $time['start_time'], $time['end_time']) !== null) {
                return true;
            }
            foreach (TeacherClassCalendar::possibleStudentBookings($date, [$studentId])[$studentId] ?? [] as $row) {
                if (SeatFillTime::overlap($seat, ['start_min' => (int) SeatFillTime::minutes($row->start_time), 'end_min' => (int) SeatFillTime::minutes($row->end_time)])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string, mixed> $row a need or a suggestion */
    private static function person(array $row): string
    {
        return $row['student_id'] !== null ? 'student:'.$row['student_id'] : 'inquiry:'.$row['source_id'];
    }
}
