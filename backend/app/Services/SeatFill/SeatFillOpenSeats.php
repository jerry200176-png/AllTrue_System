<?php

namespace App\Services\SeatFill;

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
 * @phpstan-type Seat array{date:string,weekday:int,start_min:int,end_min:int,teacher_id:int,campus_id:int,room_id:int|null,seats_left:int,students_present:int,student_ids:list<int>,repeats:bool,pair_becomes_three:array{once:bool,weekly:bool,if_renewed:bool},on_leave:list<int>,renewing:list<int>}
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
     * weekly place this is (`repeats` = it is anyone's at all) and who only miss that day; `renewing` are regulars whose lessons here ran out just now.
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

        $seats = [];
        foreach ($this->withCourseFacts($open, $campusId) as $seat) {
            $here = self::sameWeeklyTime($seat, $snapshot['lessons']);
            $leaves = self::sameWeeklyTime($seat, $snapshot['leaves']);
            $onDate = fn (array $lesson): bool => $lesson['date'] === $seat['date'];
            // A leftover calendar row can still name the usual teacher after a substitute took the lesson over: then nobody sits here.
            if (array_filter($here, $onDate) === []) {
                continue;
            }
            $renewing = self::renewing($seat, array_merge($here, $leaves), $snapshot['as_of']);
            $back = array_map(fn (array $lesson): array => ['date' => $seat['date']] + $lesson, array_filter($here, fn (array $lesson): bool => in_array($lesson['student_id'], $renewing, true)));
            $coming = array_filter(array_merge($here, $leaves), fn (array $lesson): bool => $lesson['date'] >= $seat['date']);
            $seats[] = array_diff_key($seat, ['own_student_ids' => 0]) + [
                'repeats' => self::repeats($here, $seat['own_student_ids']),
                'pair_becomes_three' => ['once' => self::pairBecomesThree(array_filter($here, $onDate)), 'weekly' => self::pairBecomesThree($coming), 'if_renewed' => self::pairBecomesThree(array_merge($coming, $back))],
                'on_leave' => array_values(array_diff(array_unique(array_map('intval', array_column(array_filter($leaves, $onDate), 'student_id'))), $seat['student_ids'])),
                'renewing' => $renewing,
            ];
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
     * Is this somebody's weekly lesson with their own teacher? Not when a substitute covers it or it was moved here once.
     *
     * @param list<SnapshotLesson> $here
     * @param list<int> $ownStudents
     */
    private static function repeats(array $here, array $ownStudents): bool
    {
        $times = array_count_values(array_map('intval', array_column($here, 'student_id')));

        return max([0, ...array_values(array_intersect_key($times, array_flip($ownStudents)))]) > 1;
    }

    /**
     * Came to this weekly place more than once, last time within RENEWAL_DAYS, and has nothing booked here from that day on.
     * Past lessons count whether or not the contract was stopped: a used-up package often is.
     *
     * @param array{date:string,...} $seat
     * @param list<SnapshotLesson> $lessons at this weekly time, leaves included
     * @return list<int>
     */
    private static function renewing(array $seat, array $lessons, string $asOf): array
    {
        $since = Carbon::parse($asOf)->subDays(self::RENEWAL_DAYS)->toDateString();
        $dates = [];
        foreach ($lessons as $lesson) {
            if ($lesson['student_id'] !== null && $lesson['class_type'] !== 'trial') {
                $dates[$lesson['student_id']][] = $lesson['date'];
            }
        }

        return array_keys(array_filter($dates, fn (array $on): bool => count($on) > 1 && max($on) >= $since && max($on) < $seat['date']));
    }

    /**
     * @param array<int, array<string, mixed>> $slots the teacher's day, all campuses
     * @return array<string, array{start_min:int,end_min:int,seats_left:int,students_present:int,course_ids:list<int>}>
     */
    private function openRows(array $slots, int $campusId): array
    {
        $site = TeachingCampus::sameSiteIds($campusId);
        $rows = array_map(fn (array $slot): array => ['start_min' => SeatFillTime::minutes($slot['start_time']) ?? 0, 'end_min' => SeatFillTime::minutes($slot['end_time']) ?? 0] + $slot, $slots);
        $open = [];
        foreach ($rows as $row) {
            if ((int) $row['campus_id'] !== $campusId || $row['remaining_capacity'] <= 0 || !in_array($row['class_type'], self::SHARED_TYPES, true)) {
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
