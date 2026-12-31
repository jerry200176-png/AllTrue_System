<?php

namespace App\Services\SeatFill;

use App\Models\AdmissionInquiry;
use App\Models\ClassSession;
use App\Models\ExceptionWorkflow;
use App\Models\SchedulingNote;
use App\Models\StudentClass;
use App\Services\Billing\ContractMoneyVerdict;
use App\Services\CourseLeaveCascadeService;
use App\Services\FrontendSubjectIdResolver;
use App\Services\ScheduleGuardService;
use App\Services\Scheduling\ContractSlotParser;
use App\Services\StrandedBalances;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ABOUTME: Collects who could use an open shared seat: add a subject, a trial, a makeup owed, lessons left unscheduled.
 * ABOUTME: Each need says whether it is new income, a trial (may be free) or a lesson already owed, and carries no name.
 * `since` is the day the family asked (trial) or came to try (after_trial).
 *
 * @phpstan-import-type Snapshot from SeatFillSnapshotLoader
 * @phpstan-type Block array{weekday:int,start_min:int,end_min:int}
 * @phpstan-type SeatNeed array{kind:string,income:string,weekly:bool,student_id:int|null,source_id:int|null,campus_id:int,home_campus_id:int,grade:int|null,subject_id:int,class_type:string,duration_min:int|null,unavailable:list<Block>,wanted:list<Block>|null,not_date:string|null,since:string|null,why:string}
 */
final class SeatFillNeedsLoader
{
    public const PAID_NEW = 'paid_new';
    public const TRIAL = 'trial';
    public const OWED = 'owed';
    /** Lessons agreed on, but no money for them is on the books. */
    public const UNPAID = 'unpaid';
    public const KINDS = ['trial', 'after_trial', 'add_subject', 'makeup', 'unscheduled'];

    /** Lessons the family already agreed on, paid or not: filling a seat with them brings no new income. */
    public const AGREED_KINDS = ['makeup', 'unscheduled'];

    /** Kinds that may take a seat which is free on one day only. */
    public const ONE_DAY_KINDS = ['trial', 'makeup'];

    /** Older inquiries and leaves are a different conversation from "there is a seat this week". */
    private const RECENT_DAYS = 56;

    /** A subject the student took or tried this recently is not suggested as something they do not have. */
    private const SUBJECT_KNOWN_DAYS = 90;

    /** The fixed answers of the public inquiry form: weekdays, and from/to in minutes. */
    private const FORM_DAYS = ['平日' => [1, 2, 3, 4, 5], '週六' => [6], '週日' => [7]];
    private const FORM_HOURS = ['上午' => [0, 720], '下午' => [720, 1080], '晚上' => [1020, 1440]];

    public function __construct(
        private readonly StrandedBalances $stranded,
        private readonly ContractSlotParser $slots,
        private readonly ContractMoneyVerdict $money,
    ) {
    }

    /**
     * @param Snapshot $snapshot
     * @return list<SeatNeed>
     */
    public function load(int $campusId, array $snapshot): array
    {
        $site = TeachingCampus::sameSiteIds($campusId);
        $asOf = $snapshot['as_of'];
        $rows = self::enrolled()->whereIn('CampusID', $site)->get(['id', 'ClassID', 'CampusID']);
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
            $this->makeups($site, $grades, $snapshot),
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

    /** Students who have not left: the only ones the engine ever names. */
    public static function enrolled(): Builder
    {
        return DB::table('Student')->where('enable', 1)->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status')->orWhere('status', ''));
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
            ->orderBy('id')->get(['id', 'campus_id', 'grade', 'subject', 'preferred_slots', 'created_at']);
        foreach ($rows as $row) {
            $name = (string) $row->subject;
            $subject = $subjects[$name] ??= (int) FrontendSubjectIdResolver::resolve($name);
            if ($subject > 0) {
                $grade = (string) $row->grade;
                $needs[] = $this->need('trial', self::TRIAL, false, null, (int) $row->id, $subject, 'trial', null, '新生來問班，還沒安排試聽', [
                    'grade' => SeatFillSnapshotLoader::grade((['P' => 0, 'J' => 6, 'H' => 9][substr($grade, 0, 1)] ?? 99) + (int) substr($grade, 1)),
                    'wanted' => self::wantedTimes((array) $row->preferred_slots),
                    'home' => (int) $row->campus_id,
                    'since' => substr((string) $row->created_at, 0, 10),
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
     * Only trials of the last `after_trial_days`: experience says that whoever has not enrolled by then rarely does. When a
     * student tried a subject more than once, the latest trial decides, and one still to come means it is too early to ask.
     *
     * @param Collection<int, mixed> $grades
     * @param Collection<int, Collection<int, \stdClass>> $courses
     * @return list<SeatNeed>
     */
    private function triedNotEnrolled(Collection $grades, Collection $courses, string $asOf): array
    {
        $from = Carbon::parse($asOf)->subDays((int) config('seat_fill.after_trial_days'))->toDateString();
        $last = fn () => DB::table('ClassSession as cs')->selectRaw('MAX(cs.SessionDate)')->whereColumn('cs.StudentClassID', 'sc.ID');
        $trials = DB::table('StudentClass as sc')->whereIn('sc.StudentID', $grades->keys())->where('sc.ClassType', 'trial')
            ->select(['sc.ID', 'sc.StudentID', 'sc.SubjectID', 'sc.trial_target_class_type', 'sc.trial_converted_to_id'])
            ->selectSub($last()->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses()), 'last_on')
            ->selectSub($last()->whereIn('cs.Status', ClassSession::HELD_STATUSES), 'tried_on')
            ->having('last_on', '>=', $from)->orderBy('last_on')->orderBy('sc.ID')->get();
        $results = AdmissionInquiry::query()->whereIn('trial_student_class_id', $trials->pluck('ID'))->get(['trial_student_class_id', 'status', 'trial_result'])->keyBy('trial_student_class_id');
        $needs = [];
        foreach ($trials->groupBy(fn (\stdClass $trial): string => $trial->StudentID.'|'.$trial->SubjectID) as $group) {
            $latest = $group->last();
            $result = $results->get($latest->ID);
            $tried = $group->where('tried_on', '>=', $from)->last();
            $type = $tried?->trial_target_class_type;
            if ($tried === null || $latest->last_on >= $asOf || $group->whereNotNull('trial_converted_to_id')->isNotEmpty()
                || ($result !== null && (self::declined($result) || $result->status === AdmissionInquiry::STATUS_ENROLLED))
                || ($type !== null && !in_array($type, SeatFillOpenSeats::SHARED_TYPES, true))
                || $courses->get($tried->StudentID, collect())->contains('SubjectID', $tried->SubjectID)) {
                continue;
            }
            // A trial booked from an inquiry does not say which class type is wanted: the smaller group is the safe guess.
            $needs[] = $this->need('after_trial', self::PAID_NEW, true, (int) $tried->StudentID, (int) $tried->ID, (int) $tried->SubjectID, $type ?? 'one_on_two', null,
                '最近試聽過這一科，還沒報名'.($type === null ? '；沒有記錄想上哪一種班，先當作 1對2 找位子，請先問家長' : ''), ['since' => substr((string) $tried->tried_on, 0, 10)]);
        }

        return $needs;
    }

    /** The family said no after the trial, or the trial showed that the lessons do not suit the student. */
    private static function declined(AdmissionInquiry $inquiry): bool
    {
        return $inquiry->status === AdmissionInquiry::STATUS_LOST || $inquiry->trial_result === 'not_suitable';
    }

    /**
     * A student who already takes shared lessons, and a subject that same-grade students here take but this one does not:
     * no running course, nothing taken, tried or booked lately, and the family did not decline it after a trial.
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
        $known = $this->knownSubjects($grades, $snapshot['as_of']);
        $needs = [];
        foreach (array_keys($this->stillComing($snapshot)) as $student) {
            $own = $courses->get($student, collect());
            $type = $own->whereIn('ClassType', SeatFillOpenSeats::SHARED_TYPES)->sortByDesc('ID')->value('ClassType');
            if ($type === null || !$grades->has($student)) {
                continue;
            }
            foreach (array_keys(array_diff_key($common[(int) $grades[$student]] ?? [], $own->pluck('ID', 'SubjectID')->all(), $known[$student] ?? [])) as $subject) {
                $needs[] = $this->need('add_subject', self::PAID_NEW, true, $student, null, $subject, $type, null, '同年級有人在上這一科，這位學生目前沒有上');
            }
        }

        return $needs;
    }

    /**
     * @param Collection<int, mixed> $grades
     * @return array<int, array<int, true>> student => subjects taken or tried lately, booked, or declined after a trial
     */
    private function knownSubjects(Collection $grades, string $asOf): array
    {
        $since = Carbon::parse($asOf)->subDays(self::SUBJECT_KNOWN_DAYS)->toDateString();
        $rows = DB::table('StudentClass as sc')->whereIn('sc.StudentID', $grades->keys())
            ->where(fn ($q) => $q
                ->whereExists(fn ($e) => $e->select(DB::raw(1))->from('ClassSession as cs')->whereColumn('cs.StudentClassID', 'sc.ID')
                    ->where('cs.SessionDate', '>=', $since)->whereNotIn('cs.Status', [SessionStatus::CANCELLED, SessionStatus::VOIDED]))
                ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('admission_inquiries as i')->whereColumn('i.trial_student_class_id', 'sc.ID')
                    ->where(fn ($no) => $no->where('i.status', AdmissionInquiry::STATUS_LOST)->orWhere('i.trial_result', 'not_suitable'))))
            ->distinct()->get(['sc.StudentID', 'sc.SubjectID']);
        $known = [];
        foreach ($rows as $row) {
            $known[(int) $row->StudentID][(int) $row->SubjectID] = true;
        }

        return $known;
    }

    /**
     * Leaves still waiting for a makeup (as LeaveAndMakeupList), minus those settled another way: a closed case, a lesson
     * the system already added at the end, or a monthly course, whose leave is simply not billed. As with unscheduled
     * lessons, only for students who still come.
     *
     * @param list<int> $site
     * @param Collection<int, mixed> $grades
     * @param Snapshot $snapshot
     * @return list<SeatNeed>
     */
    private function makeups(array $site, Collection $grades, array $snapshot): array
    {
        $asOf = $snapshot['as_of'];
        $coming = $this->stillComing($snapshot);
        $rows = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->whereIn(DB::raw(StudentClass::teachingCampusSql()), $site)->whereIn('sc.StudentID', $grades->keys())
            ->where('sc.Stop', 0)->whereIn('sc.ClassType', SeatFillOpenSeats::SHARED_TYPES)
            ->whereIn('cs.Status', [SessionStatus::LEAVE, SessionStatus::LEAVE_REQUESTED])
            ->whereBetween('cs.SessionDate', [Carbon::parse($asOf)->subDays(self::RECENT_DAYS)->toDateString(), Carbon::parse($asOf)->addDays(14)->toDateString()])
            ->orderBy('cs.id')
            ->get(['cs.id', 'cs.Status', 'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'sc.ID as course_id', 'sc.StudentID', 'sc.SubjectID', 'sc.ClassType', 'sc.ScheduleMode'])
            ->filter(fn (\stdClass $row): bool => isset($coming[$row->StudentID]));
        $cases = ExceptionWorkflow::query()->where('type', 'student_leave')->whereIn('class_session_id', $rows->pluck('id'))->orderBy('id')->get()->keyBy('class_session_id');
        $replaced = $this->replacedLeaves($rows);
        $needs = [];
        foreach ($rows as $row) {
            $case = $cases->get($row->id);
            // Only an open case says that such a leave really is to be made up.
            $needsCase = $row->Status === SessionStatus::LEAVE_REQUESTED || strtolower((string) $row->ScheduleMode) === 'date';
            if (isset($replaced[$row->id]) || ($case !== null ? $case->directorBlockedReason() !== null : $needsCase)) {
                continue;
            }
            $minutes = SeatFillTime::end($row->EndTime) - (int) SeatFillTime::minutes($row->StartTime);
            $needs[] = $this->need('makeup', self::OWED, false, (int) $row->StudentID, (int) $row->id, (int) $row->SubjectID, $row->ClassType, $minutes, '請假還沒補課（還課，不是新收入）',
                ['not_date' => substr((string) $row->SessionDate, 0, 10)]);
        }

        return $needs;
    }

    /**
     * Leaves for which the leave rules already added a lesson at the end. Those rules name the leave in the added lesson's
     * note; the older notes without a lesson id are read by CourseLeaveCascadeService itself.
     *
     * @param Collection<int, \stdClass> $leaves
     * @return array<int, true> by id of the missed lesson
     */
    private function replacedLeaves(Collection $leaves): array
    {
        $added = ClassSession::query()->whereIn('StudentClassID', $leaves->pluck('course_id')->unique())
            ->where('Note', 'like', '%'.CourseLeaveCascadeService::NOTE_AUTO_EXTENDED.'%')->whereNotIn('Status', [SessionStatus::CANCELLED, SessionStatus::VOIDED])
            ->get(['id', 'StudentClassID', 'Note']);
        preg_match_all('/:ls=(\d+)/', $added->implode('Note', "\n"), $named);
        $replaced = array_fill_keys(array_map('intval', $named[1]), true);

        $unnamed = $added->reject(fn (ClassSession $lesson): bool => str_contains((string) $lesson->Note, ':ls='));
        $sessions = ClassSession::query()->whereIn('StudentClassID', $unnamed->pluck('StudentClassID')->unique())->get()->groupBy('StudentClassID');
        foreach ($unnamed as $lesson) {
            // That reader looks for lessons it could still take back; one already taught replaced the leave just as well.
            $sessions[$lesson->StudentClassID]->firstWhere('id', $lesson->id)->Status = SessionStatus::SCHEDULED;
        }
        foreach ($leaves as $leave) {
            if ($sessions->has($leave->course_id)
                && CourseLeaveCascadeService::findAppendedSessionForLeave($sessions[$leave->course_id], (string) $leave->SessionDate, (int) $leave->id) !== null) {
                $replaced[(int) $leave->id] = true;
            }
        }

        return $replaced;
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
        $courses = StudentClass::query()->whereIn('ID', $rows->pluck('student_class_id'))->whereIn('ClassType', SeatFillOpenSeats::SHARED_TYPES)->get()->keyBy('ID');
        $verdicts = $this->money->forCourses($courses);
        $needs = [];
        foreach ($rows as $row) {
            $course = $courses->get($row['student_class_id']);
            if ($course !== null) {
                $verdict = $verdicts[(int) $row['student_class_id']] ?? null;
                $received = $verdict !== null && ($verdict->applied > 0 || $verdict->isSettled());
                $needs[] = $this->need('unscheduled', $received ? self::OWED : self::UNPAID, false, (int) $row['student_id'], (int) $row['student_class_id'], (int) $row['subject_id'], $course->ClassType,
                    (int) $course->SessionDuration ?: null, '還有 '.$row['remaining'].' 堂沒排課'.($received ? '（還課，不是新收入）' : '，但這份合約還沒有入帳紀錄；請先核對繳費'));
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
                'end_min' => SeatFillTime::end($note->end_time)];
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
     * @param array{home?:int,grade?:int|null,wanted?:list<Block>|null,not_date?:string,since?:string} $extra
     * @return SeatNeed
     */
    private function need(string $kind, string $income, bool $weekly, ?int $student, ?int $source, int $subject, string $type, ?int $minutes, string $why, array $extra = []): array
    {
        return ['kind' => $kind, 'income' => $income, 'weekly' => $weekly, 'student_id' => $student, 'source_id' => $source, 'campus_id' => 0, 'home_campus_id' => $extra['home'] ?? 0,
            'grade' => $extra['grade'] ?? null, 'subject_id' => $subject, 'class_type' => $type, 'duration_min' => $minutes, 'unavailable' => [],
            'wanted' => $extra['wanted'] ?? null, 'not_date' => $extra['not_date'] ?? null, 'since' => $extra['since'] ?? null, 'why' => $why];
    }
}
