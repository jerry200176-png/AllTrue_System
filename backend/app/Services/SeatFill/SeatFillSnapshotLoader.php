<?php

namespace App\Services\SeatFill;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Models\TrialHold;
use App\Services\SubstituteScheduleService;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ABOUTME: Reads one campus's live lessons around a day into the plain array the seat-fill ranker works on.
 * ABOUTME: A constant number of queries whatever the campus size; ids only, no names.
 *
 * @phpstan-type SnapshotLesson array{student_id:int|null,teacher_id:int,campus_id:int,subject_id:int|null,grade:int|null,class_type:string,date:string,start_min:int,end_min:int,home_campus_id:int,held:bool}
 * @phpstan-type Snapshot array{as_of:string,lessons:list<SnapshotLesson>,leaves:list<SnapshotLesson>}
 */
final class SeatFillSnapshotLoader
{
    private const PAST_DAYS = 56;
    private const FUTURE_DAYS = 28;

    /**
     * Lessons taught at the campus or at another campus of the same site. The teacher is the one really in the room
     * (a substitute when there is one), and a held trial seat counts as an anonymous trial student. Campuses of one site
     * are one place, so every lesson carries the asked campus: the ranker reads another id as a trip across town.
     * `home_campus_id` keeps which campus of the site it really is, because each has its own habits.
     * `held`: the student really came. A lesson nobody has marked yet is not called held.
     * `leaves` are the coming lessons a student will miss: they hold no seat that day, but do hold it every other week.
     *
     * @return Snapshot
     */
    public function load(int $campusId, string $asOf): array
    {
        $site = TeachingCampus::sameSiteIds($campusId);
        $until = Carbon::parse($asOf)->addDays(self::FUTURE_DAYS)->toDateString();
        $rows = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->whereIn(DB::raw(StudentClass::teachingCampusSql()), $site)
            ->whereBetween('cs.SessionDate', [Carbon::parse($asOf)->subDays(self::PAST_DAYS)->toDateString(), $until])
            ->whereNotIn('cs.Status', [SessionStatus::CANCELLED, SessionStatus::VOIDED])
            // A stopped course has a past worth learning from, but holds no coming seat.
            ->where(fn ($q) => $q->where('cs.SessionDate', '<', $asOf)->orWhere('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->orderBy('cs.id')
            ->get(['sc.ID as course_id', 'sc.StudentID', 'sc.TeacherID', 'sc.SubjectID', 'sc.ClassType', 'st.ClassID as grade',
                'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'cs.Status', DB::raw(StudentClass::teachingCampusSql().' as home')]);

        $teachers = SubstituteScheduleService::teachersForOccurrences($rows->map(fn ($r) => [
            'course_id' => (int) $r->course_id, 'date' => substr((string) $r->SessionDate, 0, 10),
            'start_time' => (string) $r->StartTime, 'contract_teacher_id' => (int) $r->TeacherID,
        ])->all());

        $lessons = $leaves = [];
        foreach ($rows as $r) {
            $date = substr((string) $r->SessionDate, 0, 10);
            $key = SubstituteScheduleService::occurrenceKey((int) $r->course_id, $date, (string) $r->StartTime);
            $lesson = ['student_id' => (int) $r->StudentID, 'teacher_id' => (int) ($teachers[$key] ?? $r->TeacherID), 'campus_id' => $campusId, 'home_campus_id' => (int) $r->home,
                'subject_id' => (int) $r->SubjectID, 'grade' => self::grade($r->grade), 'class_type' => (string) ($r->ClassType ?: 'one_on_one')]
                + self::when($date, $r->StartTime, $r->EndTime) + ['held' => in_array($r->Status, ClassSession::HELD_STATUSES, true)];
            if (!in_array($r->Status, SessionStatus::futureReservationExclusionStatuses(), true)) {
                $lessons[] = $lesson;
            } elseif ($date > $asOf) {
                $leaves[] = $lesson;
            }
        }
        $holds = DB::table('trial_holds')->whereIn('campus_id', $site)->where('status', TrialHold::HELD)
            ->whereBetween('hold_date', [$asOf, $until])->get(['teacher_id', 'campus_id', 'hold_date', 'start_time', 'end_time']);
        foreach ($holds as $h) {
            $lessons[] = ['student_id' => null, 'teacher_id' => (int) $h->teacher_id, 'campus_id' => $campusId, 'home_campus_id' => (int) $h->campus_id, 'subject_id' => null, 'grade' => null,
                'class_type' => 'trial'] + self::when(substr((string) $h->hold_date, 0, 10), $h->start_time, $h->end_time) + ['held' => false];
        }

        return ['as_of' => $asOf, 'lessons' => $lessons, 'leaves' => $leaves];
    }

    /** Student.ClassID is the grade, 1 (小一) to 12 (高三); anything else is unknown. */
    public static function grade(mixed $classId): ?int
    {
        return (int) $classId >= 1 && (int) $classId <= 12 ? (int) $classId : null;
    }

    /** @return array{date:string,start_min:int,end_min:int} */
    private static function when(string $date, ?string $start, ?string $end): array
    {
        return ['date' => $date, 'start_min' => SeatFillTime::minutes($start) ?? 0, 'end_min' => SeatFillTime::end($end)];
    }
}
