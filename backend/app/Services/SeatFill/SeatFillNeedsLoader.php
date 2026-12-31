<?php

namespace App\Services\SeatFill;

use App\Models\AdmissionInquiry;
use App\Models\ClassSession;
use App\Models\ExceptionWorkflow;
use App\Models\SchedulingNote;
use App\Models\StudentClass;
use App\Services\CourseLeaveCascadeService;
use App\Services\FrontendSubjectIdResolver;
use App\Services\ScheduleGuardService;
use App\Services\Scheduling\ContractSlotParser;
use App\Services\StrandedBalances;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ABOUTME: Collects who could use an open shared seat: add a subject, a trial, a makeup owed, lessons left unscheduled.
 * ABOUTME: Each need says whether it is new income, a trial (may be free) or a lesson already owed, and carries no name.
 *
 * @phpstan-import-type Snapshot from SeatFillSnapshotLoader
 * @phpstan-type Block array{weekday:int,start_min:int,end_min:int}
 * @phpstan-type SeatNeed array{kind:string,income:string,weekly:bool,student_id:int|null,source_id:int|null,campus_id:int,home_campus_id:int,grade:int|null,subject_id:int,class_type:string,duration_min:int|null,unavailable:list<Block>,wanted:list<Block>|null,not_date:string|null,why:string}
 */
final class SeatFillNeedsLoader
{
    public const PAID_NEW = 'paid_new';
    public const TRIAL = 'trial';
    public const OWED = 'owed';
    public const KINDS = ['trial', 'after_trial', 'add_subject', 'makeup', 'unscheduled'];

    /** Kinds that may take a seat which is free on one day only. */
    public const ONE_DAY_KINDS = ['trial', 'makeup'];

    /** Older inquiries and leaves are a different conversation from "there is a seat this week". */
    private const RECENT_DAYS = 56;

    /** The fixed answers of the public inquiry form: weekdays, and from/to in minutes. */
    private const FORM_DAYS = ['平日' => [1, 2, 3, 4, 5], '週六' => [6], '週日' => [7]];
    private const FORM_HOURS = ['上午' => [0, 720], '下午' => [720, 1080], '晚上' => [1020, 1440]];

    public function __construct(private readonly StrandedBalances $stranded, private readonly ContractSlotParser $slots)
    {
    }

    /**
     * @param Snapshot $snapshot
     * @return list<SeatNeed>
     */
    public function load(int $campusId, array $snapshot): array
    {
        $site = TeachingCampus::sameSiteIds($campusId);
        $asOf = $snapshot['as_of'];
        $rows = DB::table('Student')->whereIn('CampusID', $site)->where('enable', 1)
            ->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status')->orWhere('status', ''))
            ->get(['id', 'ClassID', 'CampusID']);
        [$grades, $homes] = [$rows->pluck('ClassID', 'id'), $rows->pluck('CampusID', 'id')];
        $notes = SchedulingNote::query()->whereNull('removed_at')->whereIn('student_id', $grades->keys())->orderBy('id')->get();
        // A director wrote "fixed, do not move" for these students: they are left alone entirely.
        $grades = $grades->except($notes->where('kind', 'fixed')->pluck('student_id')->all());
        $courses = DB::table('StudentClass')->whereIn('StudentID', $grades->keys())->where('Stop', 0)->where('ClassType', '!=', 'trial')
            ->get(['ID', 'StudentID', 'SubjectID', 'ClassType'])->groupBy('StudentID');

        $needs = array_merge(
            $this->inquiries($site, $asOf),
            $this->triedNotEnrolled($grades, $courses, $asOf),
            $this->addSubject($grades, $courses, $snapshot),
            $this->makeups($site, $grades, $asOf),
            $this->unscheduled($site, $grades, $snapshot),
        );
        $blocked = $this->blockedTimes($notes, $grades, $asOf);
        foreach ($needs as $i => $need) {
            $needs[$i]['campus_id'] = $campusId;
            if ($need['student_id'] !== null) {
                $needs[$i]['home_campus_id'] = (int) $homes[$need['student_id']];
                $needs[$i]['grade'] = SeatFillSnapshotLoader::grade($grades[$need['student_id']] ?? null);
                $needs[$i]['unavailable'] = $blocked[$need['student_id']] ?? [];
            }
        }

        return $needs;
    }

    /**
     * @param list<int> $site
     * @return list<SeatNeed>
     */
    private function inquiries(array $site, string $asOf): array
    {
        $needs = $subjects = [];
        $rows = AdmissionInquiry::query()->whereIn('campus_id', $site)
            ->whereIn('status', [AdmissionInquiry::STATUS_NEW, AdmissionInquiry::STATUS_CONTACTED])
            ->where('created_at', '>=', Carbon::parse($asOf)->subDays(self::RECENT_DAYS))
            ->orderBy('id')->get(['id', 'campus_id', 'grade', 'subject', 'preferred_slots']);
        foreach ($rows as $row) {
            $name = (string) $row->subject;
            $subject = $subjects[$name] ??= (int) FrontendSubjectIdResolver::resolve($name);
            if ($subject > 0) {
                $grade = (string) $row->grade;
                $needs[] = $this->need('trial', self::TRIAL, false, null, (int) $row->id, $subject, 'trial', null, '新生來問班，還沒安排試聽', [
                    'grade' => SeatFillSnapshotLoader::grade((['P' => 0, 'J' => 6, 'H' => 9][substr($grade, 0, 1)] ?? 99) + (int) substr($grade, 1)),
                    'wanted' => self::wantedTimes((array) $row->preferred_slots),
                    'home' => (int) $row->campus_id,
                ]);
            }
        }

        return $needs;
    }

    /**
     * @param array<int, string> $answers
     * @return list<Block>|null null = no usable answer, so any time may be proposed
     */
    private static function wantedTimes(array $answers): ?array
    {
        $blocks = [];
        foreach ($answers as $answer) {
            $hours = self::FORM_HOURS[mb_substr($answer, 2)] ?? null;
            foreach ($hours === null ? [] : self::FORM_DAYS[mb_substr($answer, 0, 2)] ?? [] as $day) {
                $blocks[] = ['weekday' => $day, 'start_min' => $hours[0], 'end_min' => $hours[1]];
            }
        }

        return $blocks ?: null;
    }

    /**
     * @param Collection<int, mixed> $grades
     * @param Collection<int, Collection<int, \stdClass>> $courses
     * @return list<SeatNeed>
     */
    private function triedNotEnrolled(Collection $grades, Collection $courses, string $asOf): array
    {
        $lesson = fn ($q) => $q->select(DB::raw(1))->from('ClassSession as cs')->whereColumn('cs.StudentClassID', 'sc.ID');
        $rows = DB::table('StudentClass as sc')->whereIn('sc.StudentID', $grades->keys())->where('sc.ClassType', 'trial')
            ->whereNull('sc.trial_converted_to_id')->whereIn('sc.trial_target_class_type', SeatFillOpenSeats::SHARED_TYPES)
            ->whereExists(fn ($q) => $lesson($q)->whereIn('cs.Status', ClassSession::HELD_STATUSES)
                ->where('cs.SessionDate', '>=', Carbon::parse($asOf)->subDays(self::RECENT_DAYS)->toDateString()))
            ->whereNotExists(fn ($q) => $lesson($q)->where('cs.SessionDate', '>=', $asOf)->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses()))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('admission_inquiries as i')->whereColumn('i.trial_student_class_id', 'sc.ID')
                ->whereIn('i.status', [AdmissionInquiry::STATUS_LOST, AdmissionInquiry::STATUS_ENROLLED]))
            ->orderBy('sc.ID')->get(['sc.ID', 'sc.StudentID', 'sc.SubjectID', 'sc.trial_target_class_type']);
        $needs = [];
        foreach ($rows as $row) {
            if (!$courses->get($row->StudentID, collect())->contains('SubjectID', $row->SubjectID)) {
                $needs[] = $this->need('after_trial', self::PAID_NEW, true, (int) $row->StudentID, (int) $row->ID, (int) $row->SubjectID, $row->trial_target_class_type, null, '試聽過這一科，還沒報名');
            }
        }

        return $needs;
    }

    /**
     * A student who already takes shared lessons, and a subject that same-grade students here take but this one does not.
     *
     * @param Collection<int, mixed> $grades
     * @param Collection<int, Collection<int, \stdClass>> $courses
     * @param Snapshot $snapshot
     * @return list<SeatNeed>
     */
    private function addSubject(Collection $grades, Collection $courses, array $snapshot): array
    {
        $common = [];
        foreach ($snapshot['lessons'] as $lesson) {
            if ($lesson['grade'] !== null && (int) $lesson['subject_id'] > 0 && $lesson['class_type'] !== 'trial') {
                $common[$lesson['grade']][(int) $lesson['subject_id']] = true;
            }
        }
        $needs = [];
        foreach (array_keys($this->stillComing($snapshot)) as $student) {
            $own = $courses->get($student, collect());
            $type = $own->whereIn('ClassType', SeatFillOpenSeats::SHARED_TYPES)->sortByDesc('ID')->value('ClassType');
            if ($type === null || !$grades->has($student)) {
                continue;
            }
            foreach (array_keys(array_diff_key($common[(int) $grades[$student]] ?? [], $own->pluck('ID', 'SubjectID')->all())) as $subject) {
                $needs[] = $this->need('add_subject', self::PAID_NEW, true, $student, null, $subject, $type, null, '同年級有人在上這一科，這位學生還沒有');
            }
        }

        return $needs;
    }

    /**
     * Leaves still waiting for a makeup (as LeaveAndMakeupList), minus those settled another way: a closed case, a lesson
     * the system already added at the end, or a monthly course, whose leave is simply not billed.
     *
     * @param list<int> $site
     * @param Collection<int, mixed> $grades
     * @return list<SeatNeed>
     */
    private function makeups(array $site, Collection $grades, string $asOf): array
    {
        $rows = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->whereIn(DB::raw(StudentClass::teachingCampusSql()), $site)->whereIn('sc.StudentID', $grades->keys())
            ->where('sc.Stop', 0)->whereIn('sc.ClassType', SeatFillOpenSeats::SHARED_TYPES)
            ->whereIn('cs.Status', [SessionStatus::LEAVE, SessionStatus::LEAVE_REQUESTED])
            ->whereBetween('cs.SessionDate', [Carbon::parse($asOf)->subDays(self::RECENT_DAYS)->toDateString(), Carbon::parse($asOf)->addDays(14)->toDateString()])
            ->orderBy('cs.id')
            ->get(['cs.id', 'cs.Status', 'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'sc.ID as course_id', 'sc.StudentID', 'sc.SubjectID', 'sc.ClassType', 'sc.ScheduleMode']);
        $cases = ExceptionWorkflow::query()->where('type', 'student_leave')->whereIn('class_session_id', $rows->pluck('id'))->orderBy('id')->get()->keyBy('class_session_id');
        $replaced = [];
        $notes = DB::table('ClassSession')->whereIn('StudentClassID', $rows->pluck('course_id')->unique())
            ->where('Note', 'like', '%'.CourseLeaveCascadeService::NOTE_AUTO_EXTENDED.'%')->whereNotIn('Status', [SessionStatus::CANCELLED, SessionStatus::VOIDED])->pluck('Note');
        foreach ($notes as $note) {
            preg_match_all('/:ls=(\d+)/', (string) $note, $m);
            $replaced += array_fill_keys($m[1], true);
        }
        $needs = [];
        foreach ($rows as $row) {
            $case = $cases->get($row->id);
            // Only an open case says that such a leave really is to be made up.
            $needsCase = $row->Status === SessionStatus::LEAVE_REQUESTED || strtolower((string) $row->ScheduleMode) === 'date';
            if (isset($replaced[$row->id]) || ($case !== null ? $case->directorBlockedReason() !== null : $needsCase)) {
                continue;
            }
            $minutes = (int) SeatFillTime::minutes($row->EndTime) - (int) SeatFillTime::minutes($row->StartTime);
            $needs[] = $this->need('makeup', self::OWED, false, (int) $row->StudentID, (int) $row->id, (int) $row->SubjectID, $row->ClassType, $minutes, '請假還沒補課（還課，不是新收入）',
                ['not_date' => substr((string) $row->SessionDate, 0, 10)]);
        }

        return $needs;
    }

    /**
     * Lessons left on a contract with nothing planned, only for students who still come. Bringing back students who
     * stopped coming is a closed decision and not done here.
     *
     * @param list<int> $site
     * @param Collection<int, mixed> $grades
     * @param Snapshot $snapshot
     * @return list<SeatNeed>
     */
    private function unscheduled(array $site, Collection $grades, array $snapshot): array
    {
        $coming = $this->stillComing($snapshot);
        $rows = collect($site)->flatMap(fn (int $campus) => array_merge(...array_values($this->stranded->rows($campus))))
            ->filter(fn (array $r) => (int) $r['remaining'] > 0 && !$r['balance_unsure'] && isset($coming[$r['student_id']]) && $grades->has($r['student_id']));
        $courses = DB::table('StudentClass')->whereIn('ID', $rows->pluck('student_class_id'))->whereIn('ClassType', SeatFillOpenSeats::SHARED_TYPES)
            ->get(['ID', 'ClassType', 'SessionDuration'])->keyBy('ID');
        $needs = [];
        foreach ($rows as $row) {
            $course = $courses->get($row['student_class_id']);
            if ($course !== null) {
                $needs[] = $this->need('unscheduled', self::OWED, false, (int) $row['student_id'], (int) $row['student_class_id'], (int) $row['subject_id'], $course->ClassType,
                    (int) $course->SessionDuration ?: null, '還有 '.$row['remaining'].' 堂沒排課（還課，不是新收入）');
            }
        }

        return $needs;
    }

    /**
     * @param Snapshot $snapshot
     * @return array<int, true> students with a regular lesson lately or coming up
     */
    private function stillComing(array $snapshot): array
    {
        $since = Carbon::parse($snapshot['as_of'])->subDays(StrandedBalances::STILL_ATTENDING_DAYS)->toDateString();
        $coming = [];
        foreach ($snapshot['lessons'] as $lesson) {
            if ($lesson['student_id'] !== null && $lesson['date'] >= $since && $lesson['class_type'] !== 'trial') {
                $coming[$lesson['student_id']] = true;
            }
        }

        return $coming;
    }

    /**
     * Times a director wrote down as impossible, plus the student's own weekly lessons (also those not yet on the calendar).
     *
     * @param Collection<int, SchedulingNote> $notes
     * @param Collection<int, mixed> $grades
     * @return array<int, list<Block>>
     */
    private function blockedTimes(Collection $notes, Collection $grades, string $asOf): array
    {
        $blocked = [];
        foreach ($notes as $note) {
            $blocked[(int) $note->student_id][] = ['weekday' => (int) $note->weekday, 'start_min' => SeatFillTime::minutes($note->start_time) ?? 0,
                'end_min' => SeatFillTime::minutes($note->end_time) ?? 1440];
        }
        $courses = StudentClass::applyHoldsTemplateSeat(DB::table('StudentClass'), 'StudentClass')->whereIn('StudentID', $grades->keys())->where('ClassType', '!=', 'trial')->get();
        foreach (ScheduleGuardService::templatesActiveInWindow($courses->all(), $asOf, null) as $course) {
            foreach ($this->slots->parse($course)['slots'] as $slot) {
                $start = (int) SeatFillTime::minutes($slot['start_hm']);
                $blocked[(int) $course->StudentID][] = ['weekday' => (int) $slot['iso_weekday'], 'start_min' => $start, 'end_min' => $start + max(30, (int) ($course->SessionDuration ?? 120))];
            }
        }

        return $blocked;
    }

    /**
     * @param array{home?:int,grade?:int|null,wanted?:list<Block>|null,not_date?:string} $extra
     * @return SeatNeed
     */
    private function need(string $kind, string $income, bool $weekly, ?int $student, ?int $source, int $subject, string $type, ?int $minutes, string $why, array $extra = []): array
    {
        return ['kind' => $kind, 'income' => $income, 'weekly' => $weekly, 'student_id' => $student, 'source_id' => $source, 'campus_id' => 0, 'home_campus_id' => $extra['home'] ?? 0,
            'grade' => $extra['grade'] ?? null, 'subject_id' => $subject, 'class_type' => $type, 'duration_min' => $minutes, 'unavailable' => [],
            'wanted' => $extra['wanted'] ?? null, 'not_date' => $extra['not_date'] ?? null, 'why' => $why];
    }
}
