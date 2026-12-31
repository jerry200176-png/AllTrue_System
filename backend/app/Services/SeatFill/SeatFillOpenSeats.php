<?php

namespace App\Services\SeatFill;

use App\Models\SchedulingNote;
use App\Models\StudentClass;
use App\Services\SubstituteService;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ABOUTME: Lists the coming one-on-two and one-on-three lessons of a campus that still have a free seat.
 * ABOUTME: Who occupies a seat is decided by SubstituteService (the same rule as the calendar), not here.
 *
 * @phpstan-import-type Snapshot from SeatFillSnapshotLoader
 * @phpstan-import-type SnapshotLesson from SeatFillSnapshotLoader
 * @phpstan-type Seat array{date:string,weekday:int,start_min:int,end_min:int,teacher_id:int,campus_id:int,room_id:int|null,seats_left:int,students_present:int,student_ids:list<int>,repeats:bool,pair_becomes_three:array{once:bool,weekly:bool,if_kept:bool,if_renewed:bool},stages:array{once:list<int>,weekly:list<int>},on_leave:list<int>,renewing:list<int>,last_here:array<int,string>,kept:list<int>,moved:list<int>}
 */
final class SeatFillOpenSeats
{
    public const SHARED_TYPES = ['one_on_two', 'one_on_three'];

    /** A student seen here this recently with nothing booked after it has probably just not renewed yet. */
    private const RENEWAL_DAYS = 14;

    public function __construct(private readonly SubstituteService $occupancy)
    {
    }

    /**
     * Reads a constant number of queries per teacher who has a shared lesson in the window. `on_leave` are students whose
     * weekly place this is (`repeats` = it is anyone's at all) and who only miss that day; `renewing` are regulars whose lessons here ran out just now (`last_here` = when), `kept` those of them
     * nobody needs to ask, `moved` those nobody waits for; see gone().
     * `stages` are the school stages of whoever sits here.
     *
     * @param Snapshot $snapshot
     * @return list<Seat> earliest first
     */
    public function find(int $campusId, array $snapshot, int $days): array
    {
        $from = Carbon::parse($snapshot['as_of'])->addDay()->toDateString();
        $to = Carbon::parse($snapshot['as_of'])->addDays($days)->toDateString();
        $shared = array_filter($snapshot['lessons'], fn (array $lesson): bool => $lesson['date'] >= $from && $lesson['date'] <= $to && in_array($lesson['class_type'], self::SHARED_TYPES, true));
        $open = [];
        foreach (array_unique(array_column($shared, 'teacher_id')) as $teacher) {
            foreach ($this->occupancy->busySlotsWithCapacityByDateRange($teacher, $from, $to) as $date => $day) {
                foreach ($this->openRows($day['slots'], $campusId) as $row) {
                    $open[] = ['date' => (string) $date, 'teacher_id' => $teacher] + $row;
                }
            }
        }

        $enrolled = SeatFillNeedsLoader::enrolled()->whereIn('id', array_unique(array_column($snapshot['lessons'], 'student_id')))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $settled = self::settled($enrolled);
        $lastBooked = self::lastBooked(array_merge($snapshot['lessons'], $snapshot['leaves']));
        $seats = [];
        foreach ($this->withCourseFacts($open, $campusId) as $seat) {
            $here = self::sameWeeklyTime($seat, $snapshot['lessons']);
            $leaves = self::sameWeeklyTime($seat, $snapshot['leaves']);
            $onDate = fn (array $lesson): bool => $lesson['date'] === $seat['date'];
            // A leftover calendar row can still name the usual teacher after a substitute took the lesson over: then nobody sits here.
            if (array_filter($here, $onDate) === []) {
                continue;
            }
            $gone = self::gone($seat, array_merge($here, $leaves), $lastBooked, $enrolled, $settled, $snapshot['as_of']);
            $back = fn (array $students): array => array_map(fn (array $lesson): array => ['date' => $seat['date']] + $lesson, array_filter($here, fn (array $lesson): bool => in_array($lesson['student_id'], $students, true)));
            $coming = array_filter(array_merge($here, $leaves), fn (array $lesson): bool => $lesson['date'] >= $seat['date']);
            $seats[] = array_diff_key($seat, ['own_student_ids' => 0]) + [
                'repeats' => self::repeats($here, $seat['own_student_ids'], $seat['date']),
                'pair_becomes_three' => ['once' => self::pairBecomesThree(array_filter($here, $onDate)), 'weekly' => self::pairBecomesThree($coming),
                    'if_kept' => self::pairBecomesThree(array_merge($coming, $back($gone['kept']))), 'if_renewed' => self::pairBecomesThree(array_merge($coming, $back($gone['kept']), $back($gone['renewing'])))],
                'stages' => ['once' => self::stages(array_filter($here, $onDate)), 'weekly' => self::stages($coming)],
                'on_leave' => array_values(array_diff(array_unique(array_map('intval', array_column(array_filter($leaves, $onDate), 'student_id'))), $seat['student_ids'])),
            ] + $gone;
        }

        return $seats;
    }

    /**
     * @param array{weekday:int,start_min:int,end_min:int,teacher_id:int,...} $seat
     * @param list<SnapshotLesson> $lessons
     * @return list<SnapshotLesson> this teacher's lessons that overlap this time on this weekday, in any week
     */
    private static function sameWeeklyTime(array $seat, array $lessons): array
    {
        return array_values(array_filter($lessons, fn (array $lesson): bool => $lesson['teacher_id'] === $seat['teacher_id'] && SeatFillTime::overlap($lesson, $seat)
            && Carbon::parse($lesson['date'])->dayOfWeekIso === $seat['weekday']));
    }

    /**
     * Would one more student make three on some date, with a student among them who bought one-on-two?
     *
     * @param array<int, SnapshotLesson> $lessons
     */
    private static function pairBecomesThree(array $lessons): bool
    {
        $dates = [];
        foreach ($lessons as $i => $lesson) {
            $dates[$lesson['date']][$lesson['student_id'] ?? 'hold'.$i] = $lesson['class_type'];
        }

        return array_filter($dates, fn (array $types): bool => count($types) > 1 && in_array('one_on_two', $types, true)) !== [];
    }

    /**
     * Is this somebody's weekly lesson with their own teacher, and does it go on after that day? Not when a substitute
     * covers it, it was moved here once, or it is the last one: the newcomer would be left alone.
     *
     * @param list<SnapshotLesson> $here
     * @param list<int> $ownStudents
     */
    private static function repeats(array $here, array $ownStudents, string $date): bool
    {
        return array_filter($here, fn (array $lesson): bool => $lesson['date'] > $date && in_array($lesson['student_id'], $ownStudents, true)) !== [];
    }

    /**
     * @param array<int, SnapshotLesson> $lessons
     * @return list<int>
     */
    private static function stages(array $lessons): array
    {
        return array_values(array_unique(array_filter(array_map(fn (array $lesson): ?int => SeatFillRankerDemand::band($lesson['grade']), $lessons))));
    }

    /**
     * @param list<SnapshotLesson> $lessons
     * @return array<string, string> "student|subject" => the last day that student has this subject, anywhere on this site
     */
    private static function lastBooked(array $lessons): array
    {
        $last = [];
        foreach ($lessons as $lesson) {
            if ($lesson['student_id'] !== null && $lesson['class_type'] !== 'trial') {
                $key = $lesson['student_id'].'|'.$lesson['subject_id'];
                $last[$key] = max($last[$key] ?? '', $lesson['date']);
            }
        }

        return $last;
    }

    /**
     * Regulars who had this weekly place more than once, last time within RENEWAL_DAYS, and have nothing booked here from
     * that day on. `moved`: the same subject is booked at another time, the student left, or did not really come, so nobody
     * waits for this seat. `kept`: already renewed or marked as fixed; the place stays theirs. The others may still renew.
     * Past lessons count whether or not the contract was stopped: a used-up package often is.
     *
     * @param array{date:string,...} $seat
     * @param list<SnapshotLesson> $lessons at this weekly time, leaves included
     * @param array<string, string> $lastBooked
     * @param list<int> $enrolled
     * @param array<string, true> $settled
     * @return array{renewing:list<int>,last_here:array<int,string>,kept:list<int>,moved:list<int>}
     */
    private static function gone(array $seat, array $lessons, array $lastBooked, array $enrolled, array $settled, string $asOf): array
    {
        $since = Carbon::parse($asOf)->subDays(self::RENEWAL_DAYS)->toDateString();
        $dates = $came = $moved = $kept = [];
        foreach ($lessons as $lesson) {
            if ($lesson['student_id'] !== null && $lesson['class_type'] !== 'trial') {
                $dates[$lesson['student_id']][] = $lesson['date'];
                if (!in_array($lesson['student_id'], $enrolled, true) || $lastBooked[$lesson['student_id'].'|'.$lesson['subject_id']] >= $seat['date']) {
                    $moved[$lesson['student_id']] = true;
                }
                if (isset($settled[$lesson['student_id'].'|'.$lesson['subject_id']]) || isset($settled[$lesson['student_id'].'|fixed'])) {
                    $kept[$lesson['student_id']] = true;
                }
                if ($lesson['held']) {
                    $came[$lesson['student_id']][] = $lesson['date'];
                }
            }
        }
        $gone = array_filter($dates, fn (array $on): bool => count($on) > 1 && max($on) >= $since && max($on) < $seat['date']);
        $moved += array_diff_key($gone, $kept, array_filter($came, fn (array $on): bool => count($on) > 1 && max($on) >= $since));
        $renewing = array_diff_key($gone, $moved, $kept);

        return ['renewing' => array_keys($renewing), 'last_here' => array_map(max(...), $renewing),
            'kept' => array_keys(array_diff_key(array_intersect_key($gone, $kept), $moved)), 'moved' => array_keys(array_intersect_key($gone, $moved))];
    }

    /**
     * Whom nobody needs to ask about renewing: a contract for the subject is still running (perhaps not scheduled yet), or
     * the director marked the student as fixed.
     *
     * @param list<int> $students
     * @return array<string, true> "student|subject" and "student|fixed"
     */
    private static function settled(array $students): array
    {
        $running = StudentClass::applyHoldsTemplateSeat(DB::table('StudentClass'), 'StudentClass')->whereIn('StudentID', $students)->where('ClassType', '!=', 'trial')
            ->distinct()->get(['StudentID', 'SubjectID'])->map(fn (\stdClass $course): string => $course->StudentID.'|'.$course->SubjectID)->all();
        $fixed = SchedulingNote::query()->whereNull('removed_at')->where('kind', 'fixed')->whereIn('student_id', $students)->pluck('student_id')->map(fn ($id): string => $id.'|fixed')->all();

        return array_fill_keys([...$running, ...$fixed], true);
    }

    /**
     * @param array<int, array<string, mixed>> $slots the teacher's day, all campuses
     * @return array<string, array{start_min:int,end_min:int,seats_left:int,students_present:int,course_ids:list<int>}>
     */
    private function openRows(array $slots, int $campusId): array
    {
        $site = TeachingCampus::sameSiteIds($campusId);
        $rows = array_map(fn (array $slot): array => ['start_min' => SeatFillTime::minutes($slot['start_time']) ?? 0, 'end_min' => SeatFillTime::end($slot['end_time'])] + $slot, $slots);
        $open = [];
        foreach ($rows as $row) {
            // The guard reads an end of 00:00 as the start of the day, so it cannot vouch for a lesson that runs until midnight.
            if ($row['end_min'] >= 1440 || (int) $row['campus_id'] !== $campusId || $row['remaining_capacity'] <= 0 || !in_array($row['class_type'], self::SHARED_TYPES, true)) {
                continue;
            }
            foreach ($rows as $other) {
                if (SeatFillTime::overlap($row, $other) && ($other['class_type'] === 'one_on_one' || !in_array((int) $other['campus_id'], $site, true))) {
                    continue 2;
                }
            }
            $key = $row['start_min'].'-'.$row['end_min'];
            $courses = array_merge($open[$key]['course_ids'] ?? [], array_map('intval', array_values($row['course_ids'])));
            $open[$key] = ['start_min' => $row['start_min'], 'end_min' => $row['end_min'], 'seats_left' => max($open[$key]['seats_left'] ?? 0, (int) $row['remaining_capacity']),
                'students_present' => max($open[$key]['students_present'] ?? 0, (int) $row['student_count']), 'course_ids' => $courses];
        }

        return $open;
    }

    /**
     * @param list<array{date:string,teacher_id:int,start_min:int,end_min:int,seats_left:int,students_present:int,course_ids:list<int>}> $open
     * @return list<array{date:string,weekday:int,start_min:int,end_min:int,teacher_id:int,campus_id:int,room_id:int|null,seats_left:int,students_present:int,student_ids:list<int>,own_student_ids:list<int>}>
     */
    private function withCourseFacts(array $open, int $campusId): array
    {
        $courses = DB::table('StudentClass')->whereIn('ID', array_values(array_unique(array_merge([], ...array_column($open, 'course_ids')))))
            ->get(['ID', 'StudentID', 'TeacherID', 'room_id'])->keyBy('ID');
        $seats = [];
        foreach ($open as $row) {
            $inside = $courses->only($row['course_ids']);
            unset($row['course_ids']);
            $seats[] = $row + [
                'weekday' => Carbon::parse($row['date'])->dayOfWeekIso,
                'campus_id' => $campusId,
                'room_id' => (int) $inside->pluck('room_id')->filter()->first() ?: null,
                'student_ids' => array_values($inside->pluck('StudentID')->map(fn ($id) => (int) $id)->unique()->all()),
                'own_student_ids' => array_values($inside->where('TeacherID', $row['teacher_id'])->pluck('StudentID')->map(fn ($id) => (int) $id)->unique()->all()),
            ];
        }
        usort($seats, fn (array $a, array $b): int => [$a['date'], $a['start_min'], $a['teacher_id']] <=> [$b['date'], $b['start_min'], $b['teacher_id']]);

        return $seats;
    }
}
