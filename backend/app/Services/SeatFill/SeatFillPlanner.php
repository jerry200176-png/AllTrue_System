<?php

namespace App\Services\SeatFill;

use App\Models\StudentClass;
use App\Services\ScheduleGuardService;
use App\Services\TeacherClassCalendar;
use App\Support\ClassTypeCapacity;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ABOUTME: Pairs open shared seats with the students who suit them best and keeps only what the schedule guard accepts.
 * ABOUTME: Read-only: it proposes a few seats per campus for a director to call about; it books and sends nothing.
 *
 * Who comes first: students who tried a subject in the last after_trial_days and have not enrolled, newest trial first. Then
 * families asking for a trial, one more subject, and lessons already agreed on take turns; of the last kind at most
 * agreed_per_day. Seats a former regular may still renew come last, and there that regular is the one to ask first.
 * One call per family a morning. Nobody is named twice within repeat_days, except after a trial or when lessons ran out:
 * SeatFillTurns explains how that works without writing anything.
 *
 * @phpstan-import-type Snapshot from SeatFillSnapshotLoader
 * @phpstan-import-type Seat from SeatFillOpenSeats
 * @phpstan-import-type SeatNeed from SeatFillNeedsLoader
 * @phpstan-type Suggestion array{campus_id:int,date:string,weekday:int,start_time:string,end_time:string,teacher_id:int,room_id:int|null,room_checked:bool,seats_left:int,freed_by_leave:bool,held_for_renewal:bool,renewal_student_ids:list<int>,ask_first_student_id:int|null,class_type:string,subject_id:int,kind:string,income:string,weekly:bool,student_id:int|null,source_id:int|null,score:float,reasons:list<string>}
 * @phpstan-type Report array{campus_id:int,as_of:string,enabled:bool,failed:bool,lesson_days:list<string>,open_seats:int,needs:array<string,int>,checked:int,refused:int,refused_by:array<string,int>,suggestions:list<Suggestion>}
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
     * A campus that fails gets an empty report marked `failed`; the others keep their lists.
     *
     * @param list<int> $campusIds
     * @return list<Report>
     */
    public function planCampuses(array $campusIds, string $asOf, ?int $lessonDays = null): array
    {
        $reports = $earlier = [];
        foreach ($campusIds as $campusId) {
            try {
                $report = $this->plan($campusId, $asOf, $earlier, $lessonDays);
            } catch (Throwable $error) {
                // Not the message: a database error quotes the values it was given.
                Log::error('seat-fill: no list for this campus', ['campus_id' => $campusId, 'error' => $error::class, 'at' => basename($error->getFile()).':'.$error->getLine()]);
                $report = array_replace(self::report($campusId, $asOf), ['failed' => true]);
            }
            $reports[] = $report;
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

        $turns = new SeatFillTurns($asOf, $snapshot['lessons']);
        // Whoever may still renew, or has renewed and waits for a time, is called about that first, not about one more subject.
        $lapsed = array_merge([], ...array_column($seats, 'renewing'), ...array_column($seats, 'kept'));
        $families = self::families(array_merge($earlier, $needs), $lapsed);
        $needs = array_values(array_filter($needs, fn (array $need): bool => $turns->due($need) && !($need['kind'] === 'add_subject' && in_array($need['student_id'], $lapsed, true))));
        $taken = array_fill_keys(array_merge([], ...array_map(fn (array $row): array => self::people($row, $families), $earlier)), true);
        $used = array_map(fn (array $s): array => $s + ['start_min' => (int) SeatFillTime::minutes($s['start_time']), 'end_min' => (int) SeatFillTime::minutes($s['end_time'])], $earlier);
        $suggestions = $refusedBy = $closed = [];
        $room = array_fill_keys($days, (int) config('seat_fill.suggestions_per_day'));
        $agreed = array_fill_keys($days, (int) config('seat_fill.agreed_per_day'));
        $checked = $refused = 0;
        foreach ($this->candidates($seats, $needs, $snapshot, $turns) as [$seat, $need, $score, $reasons]) {
            if (array_sum($room) === 0 || $checked >= (int) config('seat_fill.max_checks')) {
                break;
            }
            $isAgreed = in_array($need['kind'], SeatFillNeedsLoader::AGREED_KINDS, true);
            $held = self::heldForRenewal($seat, $need);
            // The regular who may renew is the one to call, so this seat waits for the morning that student is to be asked.
            $askFirst = $held ? array_values(array_filter(array_diff($seat['renewing'], [$need['student_id']]), fn (int $student): bool => $turns->renewalDue($seat['last_here'][$student]) && !isset($taken[$families->of('student:'.$student)])))[0] ?? null : null;
            $people = self::people(['ask_first_student_id' => $askFirst] + $need, $families);
            // The guard judges the seat and the class type, not the student, so one refusal is enough.
            $asked = implode('|', [$seat['date'], $seat['teacher_id'], $seat['start_min'], $seat['end_min'], $need['class_type'], $need['weekly'] ? 'weekly' : 'once']);
            if (isset($closed[$asked]) || $room[$seat['date']] === 0 || ($isAgreed && $agreed[$seat['date']] === 0) || ($held && $askFirst === null)
                || array_intersect_key($taken, array_flip($people)) !== [] || self::collides($seat, $used)) {
                continue;
            }
            $checked++;
            $types = $this->refusals($seat, $need);
            if ($types !== []) {
                $refused++;
                $closed += $types === ['student_overlap'] ? [] : [$asked => true];
                foreach ($types as $type) {
                    $refusedBy[$type] = ($refusedBy[$type] ?? 0) + 1;
                }
                continue;
            }
            $taken += array_fill_keys($people, true);
            $used[] = $seat;
            $room[$seat['date']]--;
            $agreed[$seat['date']] -= (int) $isAgreed;
            $suggestions[] = [
                'campus_id' => $campusId, 'date' => $seat['date'], 'weekday' => $seat['weekday'],
                'start_time' => SeatFillTime::clock($seat['start_min']), 'end_time' => SeatFillTime::clock($seat['end_min']),
                'teacher_id' => $seat['teacher_id'], 'room_id' => $seat['room_id'], 'room_checked' => $seat['room_id'] !== null, 'seats_left' => $seat['seats_left'],
                'freed_by_leave' => self::freedByLeave($seat, $need), 'held_for_renewal' => $held, 'renewal_student_ids' => $held ? $seat['renewing'] : [], 'ask_first_student_id' => $askFirst,
                'class_type' => $need['class_type'], 'subject_id' => $need['subject_id'], 'kind' => $need['kind'], 'income' => $need['income'], 'weekly' => $need['weekly'],
                'student_id' => $need['student_id'], 'source_id' => $need['source_id'], 'score' => $score, 'reasons' => [$need['why'], ...$this->warnings($seat, $need), ...$reasons],
            ];
        }

        usort($suggestions, fn (array $a, array $b): int => $a['date'] <=> $b['date']); // stable: within a day the order of calling stays

        return array_replace(self::report($campusId, $asOf), ['enabled' => $enabled, 'lesson_days' => $days, 'open_seats' => count($seats),
            'needs' => array_merge(array_fill_keys(SeatFillNeedsLoader::KINDS, 0), array_count_values(array_column($needs, 'kind'))),
            'checked' => $checked, 'refused' => $refused, 'refused_by' => $refusedBy, 'suggestions' => $suggestions]);
    }

    /** @return Report with nothing on the list */
    private static function report(int $campusId, string $asOf): array
    {
        return ['campus_id' => $campusId, 'as_of' => $asOf, 'enabled' => true, 'failed' => false, 'lesson_days' => [], 'open_seats' => 0,
            'needs' => array_fill_keys(SeatFillNeedsLoader::KINDS, 0), 'checked' => 0, 'refused' => 0, 'refused_by' => [], 'suggestions' => []];
    }

    /**
     * Recent trials first, newest first. Then for each kind the student in front for every seat, kinds taking turns, so one large group cannot
     * fill every place on the list. Seats a student may still renew come after all the others.
     *
     * @param list<Seat> $seats
     * @param list<SeatNeed> $needs
     * @param Snapshot $snapshot
     * @return \Generator<int, array{0:Seat,1:SeatNeed,2:float,3:list<string>}>
     */
    private function candidates(array $seats, array $needs, array $snapshot, SeatFillTurns $turns): \Generator
    {
        $taught = $seenWeekly = [];
        foreach ($snapshot['lessons'] as $lesson) {
            $taught[$lesson['teacher_id']][(int) $lesson['subject_id']][SeatFillRankerDemand::band($lesson['grade']) ?? 0] = true;
        }
        $ordinary = $absence = [];
        foreach ($seats as $index => $seat) {
            // The same weekly lesson comes up twice in two weeks; a weekly proposal is made for the first one only.
            $weekKey = implode('|', [$seat['teacher_id'], $seat['weekday'], $seat['start_min'], $seat['end_min']]);
            $firstWeek = !isset($seenWeekly[$weekKey]);
            $seenWeekly[$weekKey] = true;
            foreach ($needs as $need) {
                if (($firstWeek || !$need['weekly']) && self::teaches($taught[$seat['teacher_id']][$need['subject_id']] ?? [], $need) && self::fits($seat, $need)) {
                    if ($seat['moved'] !== [] || $seat['kept'] !== [] || $seat['renewing'] !== [] || self::freedByLeave($seat, $need)) {
                        $absence[$index][] = $need;
                    } else {
                        $ordinary[$index][] = $need;
                    }
                }
            }
        }
        // One snapshot after the other, so the ranker can keep what it worked out for each.
        $queues = [];
        foreach ([[$ordinary, $snapshot], [$absence, $this->withoutAbsent($seats, $snapshot)]] as [$group, $view]) {
            foreach ($group as $index => $fitting) {
                $seat = $seats[$index];
                $byKind = [];
                foreach ($this->ranked($seat, $fitting, $view) as [$need, $score, $reasons]) {
                    $byKind[$need['kind']][] = [$seat, $need, $score, $reasons];
                }
                foreach ($byKind as $kind => $picks) {
                    foreach (array_slice(self::bestFirst($picks, $kind, $turns), 0, self::PICKS_PER_SEAT) as $pick) {
                        $queues[(int) self::heldForRenewal($seat, $pick[1])][$kind][] = $pick;
                    }
                }
            }
        }
        foreach ([0, 1] as $held) {
            $kinds = $queues[$held] ?? [];
            foreach (array_keys($kinds) as $kind) {
                // First the student in front for each seat, best pair first; stable, so equals keep the earlier seat first.
                $since = fn (array $pick): ?string => $kind === 'after_trial' ? $pick[1]['since'] : null;
                usort($kinds[$kind], fn (array $a, array $b): int => [$since($b), $a[4], $b[2]] <=> [$since($a), $b[4], $a[2]]);
            }
            yield from $kinds['after_trial'] ?? [];
            unset($kinds['after_trial']);
            $longest = max([0, ...array_map('count', array_values($kinds))]);
            for ($turn = 0; $turn < $longest; $turn++) {
                foreach (SeatFillNeedsLoader::KINDS as $kind) {
                    if (isset($kinds[$kind][$turn])) {
                        yield $kinds[$kind][$turn];
                    }
                }
            }
        }
    }

    /**
     * Best first, but whoever was in front at the last turn and still has no seat has been called already, so each turn the
     * next one goes in front. Trials go by their date before anything else.
     *
     * @param list<array{0:Seat,1:SeatNeed,2:float,3:list<string>}> $picks one seat, one kind of need
     * @return list<array{0:Seat,1:SeatNeed,2:float,3:list<string>,4:int}> with the place in the order for this seat
     */
    private static function bestFirst(array $picks, string $kind, SeatFillTurns $turns): array
    {
        usort($picks, fn (array $a, array $b): int => [$b[2], $a[1]['student_id'], $a[1]['source_id']] <=> [$a[2], $b[1]['student_id'], $b[1]['source_id']]);
        $days = [];
        foreach ($picks as $pick) {
            $days[$kind === 'after_trial' ? (string) $pick[1]['since'] : ''][] = $pick;
        }
        krsort($days);
        $ordered = array_merge(...array_map(fn (array $sameDay): array => $turns->rotate($sameDay, $kind), array_values($days)));

        return array_map(fn (array $pick, int $place): array => [...$pick, $place], $ordered, array_keys($ordered));
    }

    /**
     * The ranker thinks in weekly habits and would call these seats full, so the habit of whoever is on leave, has not
     * renewed or has moved to another time is left out. Only for seats whose places fits() has already counted.
     *
     * @param list<Seat> $seats
     * @param Snapshot $snapshot
     * @return Snapshot
     */
    private function withoutAbsent(array $seats, array $snapshot): array
    {
        $absent = [];
        foreach ($seats as $seat) {
            foreach ([...$seat['on_leave'], ...$seat['renewing'], ...$seat['kept'], ...$seat['moved']] as $student) {
                $absent[$student.'|'.$seat['teacher_id']] = true;
            }
        }
        $snapshot['lessons'] = array_values(array_filter($snapshot['lessons'], fn (array $lesson): bool => !isset($absent[$lesson['student_id'].'|'.$lesson['teacher_id']])));

        return $snapshot;
    }

    /**
     * What the director has to know before calling.
     *
     * @param Seat $seat
     * @param SeatNeed $need
     * @return list<string>
     */
    private function warnings(array $seat, array $need): array
    {
        return array_keys(array_filter([
            '有同學這天請假，只空這一次' => self::freedByLeave($seat, $need),
            '原本坐這個位子的學生最近還來上課，後面還沒排課；請先打給這位學生問要不要續課，不續再問下一位' => self::heldForRenewal($seat, $need),
        ]));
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
        return $seat['on_leave'] !== [] && self::placesGone($seat, $need) + count($seat['on_leave']) >= self::places($need);
    }

    /**
     * Would there be no room for this need (or a one-on-two student in a group of three) if the lapsed students did renew?
     *
     * @param Seat $seat
     * @param SeatNeed $need
     */
    private static function heldForRenewal(array $seat, array $need): bool
    {
        $others = array_diff($seat['renewing'], [$need['student_id']]);

        return $others !== [] && (self::placesGone($seat, $need) + count($seat['on_leave']) + count($others) >= self::places($need) || self::splitsPair($seat, 'if_renewed'));
    }

    /**
     * Would a one-on-two student end up in a group of three, while the owner has not allowed that?
     *
     * @param Seat $seat
     * @param 'once'|'weekly'|'if_kept'|'if_renewed' $when
     */
    private static function splitsPair(array $seat, string $when): bool
    {
        return $seat['pair_becomes_three'][$when] && config('seat_fill.allow_one_on_two_in_three') !== true;
    }

    /**
     * Has this teacher lately taught the subject at the student's school stage?
     *
     * @param array<int, true> $stages the stages this teacher was seen teaching the subject to
     * @param SeatNeed $need
     */
    private static function teaches(array $stages, array $need): bool
    {
        $stage = SeatFillRankerDemand::band($need['grade']);

        return $stage === null ? $stages !== [] : isset($stages[$stage]);
    }

    /**
     * Would this student sit beside someone from too different a school stage, such as primary beside senior high?
     *
     * @param Seat $seat
     * @param SeatNeed $need
     */
    private static function tooFarApart(array $seat, array $need): bool
    {
        $stage = SeatFillRankerDemand::band($need['grade']);
        $beside = $seat['stages'][$need['weekly'] ? 'weekly' : 'once'];

        return $stage !== null && $beside !== [] && max($stage, ...$beside) - min($stage, ...$beside) > (int) config('seat_fill.max_stage_gap');
    }

    /**
     * Students present, plus those whose place is kept although they are not scheduled yet.
     *
     * @param Seat $seat
     * @param SeatNeed $need
     */
    private static function placesGone(array $seat, array $need): int
    {
        return $seat['students_present'] + count(array_diff($seat['kept'], [$need['student_id']]));
    }

    /** @param SeatNeed $need */
    private static function places(array $need): int
    {
        // Room for the class type this family buys (#1889), not for the type of the lesson; a trial only has the absolute limit.
        return $need['class_type'] === 'trial' ? ScheduleGuardService::TEACHER_SLOT_ABSOLUTE_MAX : ClassTypeCapacity::for($need['class_type']);
    }

    /**
     * @param Seat $seat
     * @param SeatNeed $need
     */
    private static function fits(array $seat, array $need): bool
    {
        if (in_array($need['student_id'], $seat['student_ids'], true) || $need['not_date'] === $seat['date']
            // A seat that is free on one day only, or a lesson that does not go on, is no weekly place.
            || ($need['weekly'] && !$seat['repeats'])
            || (!in_array($need['kind'], SeatFillNeedsLoader::ONE_DAY_KINDS, true) && self::freedByLeave($seat, $need))
            || self::splitsPair($seat, $need['weekly'] ? 'weekly' : 'once')
            || self::tooFarApart($seat, $need)
            // The newcomer sits through the lesson that is already there; an owed lesson must have that same length.
            || ($need['duration_min'] !== null && $need['duration_min'] !== $seat['end_min'] - $seat['start_min'])
            || self::places($need) <= self::placesGone($seat, $need)
            || (array_diff($seat['kept'], [$need['student_id']]) !== [] && self::splitsPair($seat, 'if_kept'))) {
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
                if (SeatFillTime::overlap($seat, ['start_min' => (int) SeatFillTime::minutes($row->start_time), 'end_min' => SeatFillTime::end($row->end_time)])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $rows suggestions and needs, also of those who have no turn: a number that very many
     *                                         students share is only recognised among all of them
     * @param list<int> $lapsed
     */
    private static function families(array $rows, array $lapsed): SeatFillFamilies
    {
        $students = array_filter([...array_column($rows, 'student_id'), ...array_column($rows, 'ask_first_student_id'), ...$lapsed]);
        $inquiries = array_column(array_filter($rows, fn (array $row): bool => $row['student_id'] === null), 'source_id');

        return new SeatFillFamilies(array_values(array_unique($students)), $inquiries);
    }

    /**
     * @param array<string, mixed> $row a suggestion, or a need with the student to ask first
     * @return list<string> the families this row would have the director call
     */
    private static function people(array $row, SeatFillFamilies $families): array
    {
        return array_map($families->of(...), [$row['student_id'] !== null ? 'student:'.$row['student_id'] : 'inquiry:'.$row['source_id'],
            ...($row['ask_first_student_id'] !== null ? ['student:'.$row['ask_first_student_id']] : [])]);
    }
}
