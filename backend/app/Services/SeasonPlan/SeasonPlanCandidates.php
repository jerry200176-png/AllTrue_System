<?php

namespace App\Services\SeasonPlan;

use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\Scheduling\ExtraLessonRoom;
use App\Services\TeacherScopeService;
use App\Support\AttendanceStatus;
use App\Support\SessionStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One row per active student and subject, with the reasons to add a lesson. A reason always names a record: an unsolved
 * stuck point, an overdue plan unit, a score drop, a regular lesson on a closed day, or the entrance exam of the grade. No record, no reason.
 * Records are matched by student and subject, so a renewal keeps the history of the contract before it.
 */
final class SeasonPlanCandidates
{
    public function __construct(private readonly ExtraLessonRoom $room) {}

    /** Not regular lessons: a trial student is not enrolled yet, 輔導 is not a course. */
    public const OTHER_TYPES = ['trial', 'tutoring'];

    /**
     * @param  string  $before  Only what was on record before this day counts (exclusive).
     * @param  array<int,list<array{date:string,start_time:string,end_time:string}>>  $pinned  Contracts with a saved decision, newest last, with their approved dates to come.
     * @param  list<int>  $decided  Those approved or skipped: they stay on the list without a recent lesson.
     * @return list<array{student_id:int,student_name:string,grade:int,course:StudentClass,subject:string,teacher_name:string,teacher_active:bool,recent_lessons:int,reasons:list<array{kind:string,text:string,on:?string}>,units:list<string>,closed:list<string>,next_exam:array{name:string,ends_on:string,next:string}|null,room:array{open_lessons:?int,book:string,via:?string,pulls:array<string,array{date:string,start_time:string,subject:string}>},decided_id:int,course_ids:list<int>}>
     */
    public function at(int $branch, string $before, array $pinned = [], array $decided = []): array
    {
        $recent = $this->recentLessons($branch, $before);
        $lastHeld = $recent->groupBy('StudentClassID')->map(fn ($rows) => $rows->max('last_on'))
            ->filter(fn ($on) => $on >= $this->daysBefore($before, 'active_days'));
        $kept = DB::table('StudentClass as sc')->join('Student as st', 'st.id', '=', 'sc.StudentID')->whereIn('sc.ID', $decided)
            ->where('st.CampusID', $branch)->where('st.enable', 1)->pluck('sc.StudentID');
        $studentIds = $recent->whereIn('StudentClassID', $lastHeld->keys())->pluck('StudentID')->merge($kept)->unique()->values()->all();
        $recentLessons = $recent->groupBy('StudentID')->map(fn ($rows) => (int) $rows->sum('held'));
        if ($studentIds === []) {
            return [];
        }
        $all = StudentClass::query()->whereIn('StudentID', $studentIds)->get()->keyBy('ID');
        $subjects = DB::table('Subject')->whereIn('id', $all->pluck('SubjectID')->unique())->pluck('Subject_Name', 'id')->all();
        $subjectOf = $all->map(fn (StudentClass $c) => TeacherScopeService::normalizeSubjectName($c->displaySubjectName($subjects)));
        $keyOf = $all->map(fn (StudentClass $c) => $c->StudentID . '|' . $subjectOf[$c->ID])->all();
        $sameSubject = $all->keys()->groupBy(fn ($id) => $keyOf[$id]);
        $courses = $all->whereNotIn('ClassType', self::OTHER_TYPES);
        $keyOf = array_intersect_key($keyOf, $courses->all());

        $stuck = $this->openStuckPoints($keyOf, $before);
        $overdue = $this->overdueUnits($keyOf, $before);
        $closed = $this->lessonsOnClosedDays($courses->filter(fn (StudentClass $c) => !$c->Stop), $keyOf);
        $drops = $this->scoreDrops($branch, $studentIds, $before);
        $students = Student::query()->whereIn('id', $studentIds)->get(['id', 'name', 'ClassID'])->keyBy('id');
        $teachers = User::query()->whereIn('id', $courses->pluck('TeacherID')->unique())->get(['id', 'Name', 'status'])->keyBy('id');

        $room = $this->room->ways($courses->filter(fn (StudentClass $c) => !$c->Stop), SeasonPlanSettings::season()['ends_on']);
        $order = array_flip(array_keys($pinned));
        $openDates = SeasonPlanSettings::openDates();
        $out = [];
        foreach ($courses->groupBy(fn (StudentClass $c) => $keyOf[$c->ID]) as $key => $group) {
            $isListed = $group->contains(fn ($c) => isset($lastHeld[$c->ID]) || in_array($c->ID, $decided, true));
            // A contract with a decision is used as long as it runs, whatever was taught last.
            $running = $group->filter(fn ($c) => !$c->Stop)
                ->sortBy([fn ($a, $b) => ($order[$b->ID] ?? -1) <=> ($order[$a->ID] ?? -1), fn ($a, $b) => ($lastHeld[$b->ID] ?? '') <=> ($lastHeld[$a->ID] ?? ''), fn ($a, $b) => $b->ID <=> $a->ID]);
            $course = $first = $running->first();
            // Fully planned: another contract may have room, or at least a lesson to use. Same teacher, and every approved date still to come fits it.
            foreach (['open', 'pull'] as $way) {
                if ($course === null || $room[$course->ID]['book'] === $way) {
                    break;
                }
                $needed = $pinned[$course->ID] ?? [];
                $other = $running->first(fn (StudentClass $c) => $room[$c->ID]['book'] === $way && $c->TeacherID === $first->TeacherID
                    && !isset($order[$c->ID])
                    && ($needed === [] ? SeasonPlanSlots::isInContract($c, end($openDates) ?: '') : SeasonPlanSlots::canTakeOver($c, $first, $needed)));
                if ($other !== null) {
                    $course = $other;
                    break;
                }
            }
            $student = $students->get($course->StudentID ?? 0);
            if (!$isListed || $course === null || $student === null) {
                continue;
            }
            $grade = (int) $student->ClassID;
            $units = $overdue[$key] ?? [];
            $reasons = array_values(array_filter([$stuck[$key] ?? null, ...array_column($units, 'reason'), $drops[$key] ?? null]));
            if ($days = $closed[$key] ?? []) {
                $reasons[] = ['kind' => 'closure', 'text' => implode('、', array_map(SeasonPlanSettings::dayLabel(...), $days))
                    . '固定的課遇到' . SeasonPlanSettings::season()['closure'] . '停課', 'on' => $days[0]];
            }
            if ($exam = SeasonPlanSettings::nextExam($grade)) {
                $reasons[] = ['kind' => 'exam', 'text' => SeasonPlanService::GRADES[$grade] . "，接下來要考{$exam['name']}", 'on' => isset($exam['unconfirmed']) ? null : $exam['starts_on']];
            }
            // 高三 without another record: the lessons are for the next exam, so they start after the one in the break.
            $next = array_diff(array_column($reasons, 'kind'), ['exam', 'closure']) === [] ? SeasonPlanSettings::examInSeason($grade) : null;
            $teacher = $teachers->get($course->TeacherID);
            $out[] = [
                'student_id' => (int) $student->id, 'student_name' => (string) $student->name, 'grade' => $grade,
                'course' => $course, 'subject' => $subjectOf[$course->ID], 'teacher_name' => (string) ($teacher->Name ?? ''),
                'teacher_active' => $teacher !== null && !in_array(strtolower((string) $teacher->status), ['inactive', 'suspended'], true),
                'recent_lessons' => $recentLessons[$student->id] ?? 0,
                'reasons' => $reasons, 'units' => array_column($units, 'title'), 'closed' => $days, 'next_exam' => $next,
                'room' => $room[$course->ID], 'decided_id' => (int) $first->ID,
                'course_ids' => $sameSubject[$key]->map(fn ($id) => (int) $id)->values()->all(),
            ];
        }

        return $out;
    }

    /** Lessons held in the last weeks, per contract. */
    private function recentLessons(int $branch, string $before): Collection
    {
        return DB::table('Student as st')->join('StudentClass as sc', 'sc.StudentID', '=', 'st.id')
            ->join('ClassSession as cs', 'cs.StudentClassID', '=', 'sc.ID')
            ->where('st.CampusID', $branch)->where('st.enable', 1)
            ->whereNotIn('sc.ClassType', self::OTHER_TYPES)
            ->where('cs.SessionDate', '>=', $this->daysBefore($before, 'order_days'))->where('cs.SessionDate', '<', $before)
            ->whereIn('cs.Status', AttendanceStatus::attendedSessionStatuses())
            ->groupBy('cs.StudentClassID', 'sc.StudentID')
            ->selectRaw('cs.StudentClassID, sc.StudentID, COUNT(*) as held, MAX(cs.SessionDate) as last_on')
            ->get();
    }

    /**
     * Students with a regular lesson on the calendar in the weeks before this day. Whatever its status is now, and by its
     * first date when it was moved: late attendance, a move or a cancellation afterwards does not change who was active.
     *
     * @return Collection<int,int>
     */
    public function activeStudents(int $branch, string $before): Collection
    {
        $weeks = [$this->daysBefore($before, 'active_days'), Carbon::parse($before)->subDay()->toDateString()];

        return DB::table('Student as st')->join('StudentClass as sc', 'sc.StudentID', '=', 'st.id')
            ->join('ClassSession as cs', 'cs.StudentClassID', '=', 'sc.ID')
            ->where('st.CampusID', $branch)->whereNotIn('sc.ClassType', self::OTHER_TYPES)
            ->whereRaw('COALESCE(cs.OriginalSessionDate, cs.SessionDate) BETWEEN ? AND ?', $weeks)
            ->distinct()->pluck('st.id')->map(fn ($id) => (int) $id);
    }

    /**
     * Lessons held per student between two days (inclusive).
     *
     * @param  list<int>  $studentIds
     * @return Collection<int,int>
     */
    public function lessonsHeld(array $studentIds, string $from, string $to): Collection
    {
        return DB::table('StudentClass as sc')->join('ClassSession as cs', 'cs.StudentClassID', '=', 'sc.ID')
            ->whereIn('sc.StudentID', $studentIds)->whereNotIn('sc.ClassType', self::OTHER_TYPES)->whereBetween('cs.SessionDate', [$from, $to])
            ->whereIn('cs.Status', AttendanceStatus::attendedSessionStatuses())
            ->groupBy('sc.StudentID')->selectRaw('sc.StudentID, COUNT(*) as held')->pluck('held', 'StudentID');
    }

    /**
     * The latest stuck point per student and subject whose newest check is not 「自己會了」. A check can itself be checked
     * again later, so the chain is followed. A solved check from before checks were linked (#6094) closes what came before it.
     *
     * @param  array<int,string>  $keyOf
     * @return array<string,array{kind:string,text:string,on:string}>
     */
    private function openStuckPoints(array $keyOf, string $before): array
    {
        $rows = LearningRecord::query()->active()->whereIn('StudentClassID', array_keys($keyOf))
            ->where('SessionDate', '>=', $this->daysBefore($before, 'record_days'))->where('SessionDate', '<', $before)
            ->where(fn ($q) => $q->where('StuckPoints', '<>', '')->orWhereNotNull('CheckResult'))
            ->whereDoesntHave('classSession', fn ($q) => $q->where('Status', 'cancelled'))
            ->orderBy('SessionDate')->orderBy('id')
            ->get(['id', 'StudentClassID', 'SessionDate', 'StuckPoints', 'CheckResult', 'CheckOfRecordID']);
        $checks = $rows->whereNotNull('CheckResult')->whereNotNull('CheckOfRecordID')->keyBy('CheckOfRecordID'); // last one wins
        $open = [];
        foreach ($rows as $row) {
            $key = $keyOf[$row->StudentClassID];
            if ($row->CheckResult === 'independent' && $row->CheckOfRecordID === null) {
                unset($open[$key]);
            }
            $text = trim((string) $row->StuckPoints);
            // Teachers fill the box with 「無」 when there is nothing: that is not a stuck point.
            if ($text === '' || preg_match('/^(目前|暫時?)?(無|沒有|沒|none|no|n\/a|ok|[-—xX\/.]+)(明顯|特別)?的?(卡點|卡住|問題|困難|狀況)?[。.!！]?$/iu', $text) === 1) {
                continue;
            }
            for ($check = $checks->get($row->id), $steps = 0; $check !== null && $check->CheckResult !== 'independent' && $steps < 50; $steps++) {
                $check = $checks->get($check->id);
            }
            if ($check === null) {
                $on = substr((string) $row->SessionDate, 0, 10);
                $open[$key] = ['kind' => 'stuck', 'text' => '卡住的地方還沒解決：' . mb_strimwidth($text, 0, 120, '…'), 'on' => $on];
            }
        }

        return $open;
    }

    /**
     * At most two units per student and subject, of the newest running plan.
     *
     * @param  array<int,string>  $keyOf
     * @return array<string,list<array{title:string,reason:array{kind:string,text:string,on:string}}>>
     */
    private function overdueUnits(array $keyOf, string $before): array
    {
        $newest = DB::table('student_learning_plans')->whereIn('student_class_id', array_keys($keyOf))->where('status', 'active')
            ->orderBy('id')->get(['id', 'student_class_id'])->keyBy(fn ($p) => $keyOf[$p->student_class_id]);
        $rows = DB::table('student_learning_plans as p')->join('student_plan_units as u', 'u.plan_id', '=', 'p.id')->whereIn('p.id', $newest->pluck('id'))
            ->where('u.planned_end', '<', Carbon::parse($before)->subDay()->toDateString())
            ->where(fn ($q) => $q->whereNull('u.completed_at')->orWhere('u.completed_at', '>=', $before))
            ->orderBy('u.planned_end')->orderBy('u.sort_order')
            ->get(['p.student_class_id', 'u.title', 'u.planned_end']);
        $out = [];
        foreach ($rows as $row) {
            $key = $keyOf[$row->student_class_id];
            if (count($out[$key] ?? []) < 2) {
                $title = trim((string) preg_replace('/\s+/u', ' ', $row->title));
                $on = substr((string) $row->planned_end, 0, 10);
                $out[$key][] = ['title' => $title, 'reason' => ['kind' => 'overdue', 'text' => "「{$title}」過了預定日期還沒上完", 'on' => $on]];
            }
        }

        return $out;
    }

    /**
     * The last two exams of the subject, when the newer one is clearly lower. Scores waiting for a check are not used.
     *
     * @param  list<int>  $studentIds
     * @return array<string,array{kind:string,text:string,on:string}>
     */
    private function scoreDrops(int $branch, array $studentIds, string $before): array
    {
        $rows = DB::table('exam_scores as s')->join('exam_rounds as r', 'r.id', '=', 's.exam_round_id')
            ->join('exam_round_subjects as part', 'part.id', '=', 's.exam_round_subject_id')
            ->whereIn('s.student_id', $studentIds)->where('r.campus_id', $branch)->whereIn('r.status', ['published', 'closed'])
            ->whereNotNull('s.score')->where('s.is_absent', 0)->where('s.needs_check', 0)->where('part.max_score', '>', 0)
            ->selectRaw('s.student_id, part.name, r.title, s.score, part.max_score, DATE(COALESCE(r.exam_date, s.recorded_at, s.created_at)) as taken_on')
            ->orderByDesc('taken_on')->orderByDesc('s.id')->get();
        $out = [];
        $byKey = $rows->filter(fn ($r) => $r->taken_on !== null && $r->taken_on < $before)
            ->groupBy(fn ($r) => $r->student_id . '|' . TeacherScopeService::normalizeSubjectName($r->name));
        foreach ($byKey as $key => $scores) {
            [$new, $old] = [$scores[0], $scores[1] ?? null];
            if ($old === null || $new->taken_on < $this->daysBefore($before, 'record_days')
                || $old->score / $old->max_score * 100 - $new->score / $new->max_score * 100 < config('season_plan.score_drop_points')) {
                continue;
            }
            $label = fn ($s) => "{$s->title} " . (float) $s->score . ((float) $s->max_score === 100.0 ? ' 分' : ' 分（滿分 ' . (float) $s->max_score . '）');
            $out[$key] = ['kind' => 'score', 'text' => '成績下降：' . $label($old) . ' → ' . $label($new), 'on' => $new->taken_on];
        }

        return $out;
    }

    /**
     * Closed days with a lesson of the contract's fixed weekly time, or a lesson on the calendar (leave counts: closing a day
     * is often entered as leave). A lesson that was already moved to an open day is not lost; one moved to another closed day is,
     * once. A contract that starts later lost nothing.
     *
     * @param  Collection<int,StudentClass>  $courses
     * @param  array<int,string>  $keyOf
     * @return array<string,list<string>>
     */
    private function lessonsOnClosedDays(Collection $courses, array $keyOf): array
    {
        $closed = SeasonPlanSettings::season()['closed_dates'];
        $days = $moved = [];
        $lessons = DB::table('ClassSession')->whereIn('StudentClassID', $courses->keys())
            ->where(fn ($q) => $q->whereIn('SessionDate', $closed)->orWhereIn('OriginalSessionDate', $closed))
            ->whereNotIn('Status', [SessionStatus::CANCELLED, SessionStatus::VOIDED])->get(['StudentClassID', 'SessionDate', 'OriginalSessionDate']);
        foreach ($lessons as $l) {
            [$on, $from] = [substr((string) $l->SessionDate, 0, 10), substr((string) $l->OriginalSessionDate, 0, 10)];
            if (in_array($on, $closed, true)) {
                $lost = in_array($from, $closed, true) ? $from : $on;
                $days[$keyOf[$l->StudentClassID]][$lost] = $lost;
            } else {
                $moved[$keyOf[$l->StudentClassID]][$from] = true;
            }
        }
        foreach ($courses as $course) {
            foreach ($closed as $date) {
                if ($date >= substr((string) $course->StartDate, 0, 10) && SeasonPlanSlots::weeklyTimes($course, $date) !== [] && !isset($moved[$keyOf[$course->ID]][$date])) {
                    $days[$keyOf[$course->ID]][$date] = $date;
                }
            }
        }

        return array_map(fn (array $dates) => collect($dates)->sort()->values()->all(), $days);
    }

    private function daysBefore(string $date, string $setting): string
    {
        return Carbon::parse($date)->subDays((int) config("season_plan.$setting"))->toDateString();
    }
}
