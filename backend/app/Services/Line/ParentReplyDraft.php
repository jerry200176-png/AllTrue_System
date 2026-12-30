<?php

namespace App\Services\Line;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\LineParentMessage;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\BillingPayableResolver;
use App\Services\ClassSessionIndexProjectionService;
use App\Services\ClassSessionIndexReadService;
use App\Services\LessonBalance;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * #6440 step 3: a suggested reply to one kept parent message, for a director to read. It only reads: it sends nothing,
 * stores nothing and calls no model. Every number comes from the service the director's own screens read (calendar:
 * ClassSessionIndexReadService, lessons left: LessonBalance, money: BillingPayableResolver); nothing is worked out here.
 * Whenever the sentence or the records leave any doubt there is no text, only the reason a person has to answer.
 *
 * @phpstan-type Draft array{state: 'draft'|'human', intent: string, reason: ?string, text: ?string, student_ids: list<int>}
 */
final class ParentReplyDraft
{
    private const LOOKAHEAD_DAYS = 14;

    private const MAX_LESSONS = 5;

    private const WEEKDAYS = ['日', '一', '二', '三', '四', '五', '六'];

    private const SIGN_IN_DOUBT = '有一筆簽到掛錯學生或課程，課表可能不完整，請看出缺勤再回覆';

    private const ON_RECORD = '以上以系統紀錄為準，有疑問請再告訴我們。';

    /** Says a number is wrong, asks why, bargains, or reports having paid: only a person may answer about money. */
    private const MONEY_DOUBT = '/為什[麼么]|为什么|[為为]何|怎[麼么](?![繳缴付匯汇轉转])|不[對对符]|不一[樣样]|不是|明明|有[誤误]|[搞弄][錯错]'
        . '|太[貴贵]|[漲涨][價价]|折扣|[優优]惠|便宜|晚(?:[點点]|一[點点]|[幾几]天)|延[後后]|分期'
        . '|(?:[繳缴付匯汇交]|[轉转][帳账])(?:[費费款錢钱]|[學学][費费])?(?:[過过完好]|出去)*了(?!\s*(?:[嗎吗沒没ㄇ?？]|ㄌㄇ))/u';

    /** Asks how to pay or for a receipt, not how much is owed. */
    private const NOT_AMOUNT = '/[匯汇]款|[轉转][帳账]|[帳账][號号]|入[帳账]|收[據据]|[發发]票/u';

    /** Anything but "is my child in class today": another day, going home, being late, a record. */
    private const NOT_ARRIVAL = '/[簽签]退|下[課课]|[離离][開开]|走了|[遲迟池]到|早退|晚到|[紀纪記记][錄录]|昨|前天|明天|[後后]天|上次|[上下這这本][週周]'
        . '|星期|[禮礼]拜|[週周][一二三四五六日]|[0-9０-９]+\s*[\/月號号]/u';

    public function __construct(
        private readonly ParentMessageLog $messages,
        private readonly ClassSessionIndexReadService $lessons,
        private readonly ClassSessionIndexProjectionService $projection,
        private readonly LessonBalance $balances,
        private readonly BillingPayableResolver $payables,
    ) {}

    /** @return Draft */
    public function for(LineParentMessage $message): array
    {
        // Working from a stale card must not resurrect a question which is no longer available.
        $message = LineParentMessage::query()->whereKey($message->getKey())
            ->where('campus_id', $message->campus_id)->where('message_id', $message->message_id)
            ->where('line_user_id', $message->line_user_id)->whereNull('erased_at')
            ->whereNotNull('body')->first();
        if (!$message) {
            return ['state' => 'human', 'intent' => ParentIntent::INTENT_OTHER, 'reason' => '訊息已無法讀取', 'text' => null, 'student_ids' => []];
        }
        $body = trim((string) $message->body);
        $read = ParentIntent::classify($body);
        ['intent' => $intent, 'matched' => $matched] = $read;
        $human = static fn (string $reason, array $ids = []): array => [
            'state' => 'human', 'intent' => $intent, 'reason' => $reason, 'text' => null, 'student_ids' => $ids,
        ];

        $allowed = $this->messages->stillBound($message);
        if (in_array(ParentIntent::HANDOFF_TAG, $matched, true)) {
            return $human('這類事情請您親自回覆', $allowed);
        }
        if ($allowed === []) {
            return $human('這個 LINE 還沒有綁定學生');
        }
        if (ParentIntent::unclear($read)) {
            return $human('看不出家長要問什麼', $allowed);
        }
        if (in_array($intent, [ParentIntent::INTENT_BALANCE, ParentIntent::INTENT_UNPAID], true) && preg_match(self::MONEY_DOUBT, $body) === 1) {
            return $human('家長對費用或堂數有疑問，或說已經繳了，請您親自回覆', $allowed);
        }

        $students = self::meant(Student::query()->whereIn('id', $allowed)->orderBy('id')->get(['id', 'name'])->toBase(), $body);
        $ids = $students->pluck('id')->all();
        [$text, $reason] = match ($intent) {
            ParentIntent::INTENT_SCHEDULE => $this->schedule($students, $message),
            ParentIntent::INTENT_ATTENDANCE => $this->arrival($students, $message, $body),
            ParentIntent::INTENT_BALANCE => $this->lessonsLeft($students),
            ParentIntent::INTENT_UNPAID => $this->owed($students, $body),
            ParentIntent::INTENT_LEAVE => $this->leave($students, $message, $body),
            default => [self::letter(['收到您想補課或調課的訊息。', '請告訴我們幾個方便上課的日期和時間，我們確認老師的時段後再回覆您。']), null],
        };

        return $text === null ? $human((string) $reason, $ids)
            : ['state' => 'draft', 'intent' => $intent, 'reason' => null, 'text' => $text, 'student_ids' => $ids];
    }

    /**
     * The one child the sentence names, else all of this parent's children.
     *
     * @param Collection<int, Student> $students
     * @return Collection<int, Student>
     */
    private static function meant(Collection $students, string $body): Collection
    {
        $named = self::named($students, $body);

        return $named->count() === 1 ? $named : $students->values();
    }

    /**
     * Every child the sentence names.
     *
     * @param Collection<int, Student> $students
     * @return Collection<int, Student>
     */
    public static function named(Collection $students, string $body): Collection
    {
        return $students->filter(function (Student $student) use ($body): bool {
            $name = self::name($student);

            return mb_strlen($name) >= 2 && (str_contains($body, $name) || (mb_strlen($name) >= 3 && str_contains($body, mb_substr($name, 1))));
        })->values();
    }

    /** @param Collection<int, Student> $students @return array{0: ?string, 1: ?string} */
    private function schedule(Collection $students, LineParentMessage $message): array
    {
        $lines = [];
        foreach ($students as $student) {
            $rows = $this->upcoming($student, $message->campus_id);
            if ($rows === null) {
                return [null, self::SIGN_IN_DOUBT];
            }
            if ($rows === []) {
                return [null, '接下來兩週查不到已排的課，請看課表再回覆'];
            }
            $lines[] = self::name($student) . ' 接下來的課：';
            array_push($lines, ...array_map(self::lessonLine(...), array_slice($rows, 0, self::MAX_LESSONS)));
        }

        return [self::letter($lines), null];
    }

    /** @param Collection<int, Student> $students @return array{0: ?string, 1: ?string} */
    private function arrival(Collection $students, LineParentMessage $message, string $body): array
    {
        $now = Carbon::now('Asia/Taipei');
        if (preg_match(self::NOT_ARRIVAL, $body) === 1 || !$message->sent_at->copy()->setTimezone('Asia/Taipei')->isSameDay($now)) {
            return [null, '問的不是今天有沒有到，請查出缺勤再回覆'];
        }
        $lines = [];
        foreach ($students as $student) {
            $started = array_filter($this->rows($student, $message->campus_id, $now, $now),
                fn (object $row): bool => $row->start_time <= $now->format('H:i') && !in_array($row->status, ['cancelled', 'voided'], true));
            if ($started === []) {
                return [null, '今天還沒有開始的課，請直接回覆家長'];
            }
            foreach ($started as $row) {
                // Where a child is matters more than a fast reply: anything but a sign-in goes to a person.
                // The record itself, too: correcting it to absent does not change a lesson already marked as taught, and another child's can hang on it.
                $record = StudentSignIn::query()->where('ClassSessionID', $row->id)->where('StudentID', $student->getKey())->whereNull('VoidedAt')->orderByDesc('id')->first();
                if (!in_array($row->status, ClassSession::HELD_STATUSES, true) || (int) $record?->StudentClassID !== (int) $row->student_class_id || !in_array(strtolower((string) $record?->Status), ['present', 'late'], true)) {
                    return [null, '今天有課還沒看到簽到，請先確認學生在哪裡'];
                }
                $lines[] = self::name($student) . " 今天 {$row->start_time} 的{$row->subject_name}課已經簽到了。";
            }
        }

        return [self::letter($lines), null];
    }

    /** @param list<int|string> $planIds */
    private static function usageNeedsReview(int $studentId, array $planIds): bool
    {
        // A member does not need a debit to affect what this plan means. A stopped course
        // or a course linked to the wrong student is absent from the child's active list.
        $seen = [];
        foreach (DB::table('StudentClass')->whereIn('PackageID', $planIds)
            ->get(['PackageID', 'StudentID', 'ScheduleMode']) as $member) {
            if ((int) $member->StudentID !== $studentId || $member->ScheduleMode !== 'count') {
                return true;
            }
            $seen[(int) $member->PackageID] = true;
        }
        if (count($seen) !== count($planIds)) {
            return true;
        }

        // Check every referenced course, including a lesson that moved. No guesses for missing historical links.
        return DB::table('package_session_ledger as l')
            ->leftJoin('StudentClass as owner', 'owner.ID', '=', 'l.student_class_id')
            ->leftJoin('ClassSession as lesson', 'lesson.id', '=', 'l.class_session_id')
            ->leftJoin('StudentClass as current_course', 'current_course.ID', '=', 'lesson.StudentClassID')
            ->whereIn('l.package_id', $planIds)
            ->where(fn ($q) => $q->where('owner.StudentID', '<>', $studentId)
                ->orWhere('current_course.StudentID', '<>', $studentId)
                ->orWhere(fn ($c) => $c->whereNotNull('l.student_class_id')->whereNull('owner.StudentID'))
                ->orWhere(fn ($c) => $c->whereNotNull('l.class_session_id')->whereNull('current_course.StudentID')))
            ->exists();
    }

    /** @param Collection<int, Student> $students @return array{0: ?string, 1: ?string} */
    private function lessonsLeft(Collection $students): array
    {
        $lines = [];
        foreach ($students as $student) {
            $courses = $this->courses($student)->where('Stop', 0);
            $plans = $courses->pluck('PackageID')->filter(fn ($id) => (int) $id > 0)->unique()->values()->all();
            if ($plans !== [] && self::usageNeedsReview((int) $student->id, $plans)) {
                return [null, '方案堂數要先核對，請看課程管理再回覆'];
            }
            $balances = $this->balances->forCourses($courses->pluck('ID')->all());
            $groups = [];
            foreach ($courses as $course) {
                $id = (int) $course->ID;
                $balance = $balances[$id] ?? null;
                $plan = $balance['package_id'] ?? null;
                if ((int) $course->PackageID > 0 && (int) $course->PackageID !== (int) $plan) {
                    return [null, '方案歸屬要先核對，請看課程管理再回覆'];
                }
                if ($balance !== null && $plan === null && $course->ScheduleMode !== 'count') {
                    $groups["c{$id}"] = [[$course->displaySubjectName()], '月結，不算剩餘堂數'];
                    continue;
                }
                // Not given is not zero; lessons past the purchase, or part-length ones, need a person to explain.
                if ($balance === null || $balance['remaining'] === null || $balance['purchased'] <= 0 || $balance['overused'] !== 0) {
                    return [null, '堂數要先核對，請看課程管理再回覆'];
                }
                $key = $plan === null ? "c{$id}" : "p{$plan}";
                $groups[$key] ??= [[], "還有 {$balance['remaining']} 堂"];
                $groups[$key][0][] = $course->displaySubjectName();
            }
            if ($groups === []) {
                return [null, '查不到進行中的課程，請看課程管理再回覆'];
            }
            $lines[] = self::name($student) . ' 目前的堂數：';
            foreach ($groups as [$subjects, $left]) {
                $subjects = array_unique($subjects);
                $lines[] = '．' . implode('、', $subjects) . (count($subjects) > 1 ? '（共用）' : '') . "：{$left}";
            }
        }

        return [self::letter([...$lines, self::ON_RECORD]), null];
    }

    /** @param Collection<int, Student> $students @return array{0: ?string, 1: ?string} */
    private function owed(Collection $students, string $body): array
    {
        if (preg_match(self::NOT_AMOUNT, $body) === 1) {
            return [null, '問的是匯款或收據，請您親自回覆'];
        }
        if (PaymentReport::query()->whereIn('StudentID', $students->pluck('id')->all())->where('status', 'pending')->exists()) {
            return [null, '有一筆繳費回報還沒核對，請先看帳務中心'];
        }
        $lines = [];
        foreach ($students as $student) {
            // Ended contracts too: "nothing to pay" must not overlook an old bill.
            $courses = $this->courses($student);
            // A live bill in another child's name on one of these courses: its amount must not be read as this family's.
            if (Invoice::query()->notVoided()->whereIn('StudentClassID', $courses->pluck('ID')->all())
                ->where(fn ($q) => $q->whereNull('StudentID')->orWhere('StudentID', '!=', $student->getKey()))->exists()) {
                return [null, '帳務要先核對，請看帳務中心再回覆'];
            }
            $verdicts = $this->payables->courseStatusesByStudentClassIds($courses->pluck('ID')->all(), $courses);
            $due = [];
            foreach ($courses as $course) {
                $verdict = $verdicts[(int) $course->ID] ?? null;
                if ($verdict === null || !self::quotable($course, $verdict) || $this->billsDisagree($verdict)) {
                    return [null, '帳務要先核對，請看帳務中心再回覆'];
                }
                if ((int) $verdict['outstanding'] > 0) {
                    $due[] = '．' . $course->displaySubjectName() . '：NT$ ' . number_format((int) $verdict['outstanding']);
                }
            }
            $loose = Invoice::query()->notVoided()->where('StudentID', $student->getKey())->where('Status', '!=', 'paid') // of none of these courses
                ->where(fn ($q) => $q->whereNull('StudentClassID')->orWhereNotIn('StudentClassID', $courses->pluck('ID')->all()))->exists();
            if ($courses->isEmpty() || $loose) {
                return [null, '帳務要先核對，請看帳務中心再回覆'];
            }
            $lines[] = self::name($student) . ($due === [] ? ' 目前沒有待繳的學費。' : ' 目前待繳的學費：');
            array_push($lines, ...$due);
        }

        return [self::letter([...$lines, self::ON_RECORD]), null];
    }

    /**
     * Settled, or a bill still open on a running course. Not billed yet, an estimate, a month not over, a debt left on an
     * ended course, or a running course paid by the old mark alone: the director's own screen says to check it first.
     *
     * @param array<string, mixed> $verdict
     */
    private static function quotable(StudentClass $course, array $verdict): bool
    {
        $running = (int) $course->Stop === 0 && !$course->isTerminalMoneyClosure();

        return match ($verdict['status']) {
            'free' => true,
            'paid' => (int) $verdict['outstanding'] === 0 && !($running && $verdict['source'] === 'legacy_flag'),
            'unpaid', 'partial' => $running && (int) $verdict['outstanding'] > 0,
            default => false,
        };
    }

    /**
     * An open bill whose own columns say money came in that the payment rows do not show, or whose total is in doubt. The
     * parent's own page withholds these amounts too (ParentBalanceSummary::needsReview): never ask for them again.
     *
     * @param array<string, mixed> $verdict
     */
    private function billsDisagree(array $verdict): bool
    {
        $open = collect($verdict['periods'])->filter(fn (array $period): bool => (int) $period['outstanding'] > 0);

        return $open->contains(fn (array $period): bool => (bool) $period['amount_discrepancy'])
            || Invoice::query()->whereIn('id', $open->pluck('open_invoice_ids')->flatten()->all())
                ->where(fn ($q) => $q->where('Status', 'paid')->orWhere(fn ($old) => $old->where('PaidAmount', '>', 0)->whereDoesntHave('payments')))->exists();
    }

    /** @param Collection<int, Student> $students @return array{0: ?string, 1: ?string} */
    private function leave(Collection $students, LineParentMessage $message, string $body): array
    {
        $rows = [];
        foreach ($students as $student) {
            $own = $this->upcoming($student, $message->campus_id);
            if ($own === null) {
                return [null, self::SIGN_IN_DOUBT];
            }
            foreach ($own as $row) {
                $rows[] = [self::name($student), $row];
            }
        }
        if ($rows === []) {
            return [null, '接下來兩週查不到已排的課，請看課表再回覆'];
        }
        $day = null;
        if (preg_match_all('/今天|明天|[後后]天/u', $body, $found) === 1) {
            // The parent's "tomorrow", counted from when it was written.
            $offset = ['今天' => 0, '明天' => 1][$found[0][0]] ?? 2;
            $day = $message->sent_at->copy()->setTimezone('Asia/Taipei')->addDays($offset)->toDateString();
        }
        $that = array_values(array_filter($rows, fn (array $r): bool => $r[1]->session_date === $day));
        if (count($that) === 1) {
            return [self::letter(["收到，{$that[0][0]} 要請假的是這一堂嗎？", self::lessonLine($that[0][1]), '我們登記好再回覆您。']), null];
        }
        $lines = ['收到您的請假訊息。請問要請哪一堂？'];
        foreach (collect($that ?: $rows)->groupBy(fn (array $r): string => $r[0]) as $name => $own) {
            array_push($lines, "{$name}：", ...$own->take(self::MAX_LESSONS)->map(fn (array $r): string => self::lessonLine($r[1]))->all());
        }

        return [self::letter($lines), null];
    }

    /** @return Collection<int, StudentClass> */
    private function courses(Student $student): Collection
    {
        return StudentClass::query()->where('StudentID', $student->getKey())->orderBy('ID')->get()->toBase();
    }

    /** @return list<object>|null lessons not over yet, earliest first; null when a sign-in of someone else hangs on one */
    private function upcoming(Student $student, int $campusId): ?array
    {
        $now = Carbon::now('Asia/Taipei');

        $until = $now->copy()->addDays(self::LOOKAHEAD_DAYS);
        $rows = $this->rows($student, $campusId, $now, $until);
        // The calendar reads a lesson's status from its latest sign-in, whoever it names: a stray one would hide the lesson.
        if (StudentSignIn::query()->whereNull('VoidedAt')->whereIn('ClassSessionID', array_column($rows, 'id'))
            ->where(fn ($q) => $q->whereNull('StudentID')->orWhere('StudentID', '!=', $student->getKey())->orWhereNotExists(
                fn ($own) => $own->selectRaw('1')->from('ClassSession as cs')->whereColumn('cs.id', 'StudentSingIn.ClassSessionID')->whereColumn('cs.StudentClassID', 'StudentSingIn.StudentClassID')
            ))->exists()) {
            return null;
        }
        // Weekly lessons not written as rows yet, planned exactly as the calendar and the monthly roster plan them.
        $planned = $this->projection->buildProjectedByClassForIndex(self::scope($campusId), collect($rows)->groupBy('student_class_id')->map->all()->all(),
            $now->toDateString(), $until->toDateString(), $this->courses($student)->where('Stop', 0)->pluck('ID')->all(), true);
        foreach (array_merge(...array_values($planned)) as $slot) {
            $rows[] = (object) (['status' => 'scheduled', 'subject_name' => $slot['subject_name'] ?? '課程'] + $slot);
        }

        return collect($rows)->filter(fn (object $row): bool => in_array($row->status, ['scheduled', 'rescheduled', 'leave_requested'], true)
            && "{$row->session_date} {$row->end_time}" > $now->format('Y-m-d H:i'))
            ->sortBy(fn (object $row): string => "{$row->session_date} {$row->start_time}")->values()->all();
    }

    /** The calendar's own rows for this child, wherever the lesson is taught. @return array<int, object> */
    private function rows(Student $student, int $campusId, Carbon $from, Carbon $to): array
    {
        return $this->lessons->fetchTransformedRows(self::scope($campusId, [
            'student_id' => $student->getKey(), 'student_class_ids' => $this->courses($student)->pluck('ID')->all(),
            'start' => $from->toDateString(), 'end' => $to->toDateString(), 'exclude_history_future' => true,
        ]));
    }

    /** @param array<string, mixed> $filters */
    private static function scope(int $campusId, array $filters = []): Request
    {
        $scope = Request::create('/', 'GET', ['branch_id' => $campusId] + $filters);
        $scope->attributes->add(['auth_role' => 'director', 'auth_campus_ids' => [$campusId]]);

        return $scope;
    }

    private static function lessonLine(object $row): string
    {
        $date = Carbon::parse($row->session_date);

        return '．' . $date->format('n/j') . '（' . self::WEEKDAYS[$date->dayOfWeek] . "）{$row->start_time}–{$row->end_time} {$row->subject_name}"
            . ($row->status === 'leave_requested' ? '（請假處理中）' : '');
    }

    private static function name(Student $student): string
    {
        return trim((string) $student->getAttribute('name'));
    }

    /** @param list<string> $lines */
    private static function letter(array $lines): string
    {
        return implode("\n", ['您好，', ...$lines]);
    }
}
