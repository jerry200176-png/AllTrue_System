<?php

namespace App\Services\StaffReads;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\LineParentMessage;
use App\Models\ScheduleAuditLog;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Services\Billing\TuitionListCounts;
use App\Services\BillingPayableResolver;
use App\Services\DirectorTodaySessions;
use App\Services\Line\ParentIntent;
use App\Services\Line\ParentMessageInbox;
use App\Services\Line\ParentMessageLog;
use App\Services\Line\ParentReplyDraft;
use App\Support\AttendanceStatus;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * #6797: the four things a director's secretary would say today. It only reads: no model, no message, no new rule.
 * LINE never tells us what a director typed in the LINE app, so nothing here knows a promise. It compares facts: a
 * parent brought something up, and afterwards nobody changed that child's lessons, or issued a bill or took a payment.
 * What the parent wrote never leaves here, only its subject.
 *
 * @phpstan-type Item array{student: string, sentence: string, when: string, link: string}
 * @phpstan-type Section array{status: 'ok'|'not_enabled', summary: string, total: int|null, truncated: bool, items: list<Item>}
 * @phpstan-type Asked array{at: CarbonInterface, children: array<int, string>, subjects: list<string>}
 */
final class DirectorSecretary implements ReadOperation
{
    private const MAX_ITEMS = 100;

    private const LOOKBACK_DAYS = 7;

    private const LOOKAHEAD_DAYS = 7;

    private const NOT_ENABLED = '這個分校還沒開啟家長訊息，所以查不到，不代表沒有事要處理。';

    /** Statuses a person gives a planned lesson. The rest are roll-call results: marking one arranges nothing. */
    private const PLANNED = [SessionStatus::SCHEDULED, SessionStatus::CANCELLED, SessionStatus::VOIDED, 'rescheduled', 'suspended'];

    public function __construct(
        private readonly DirectorTodaySessions $sessions,
        private readonly TuitionListCounts $tuition,
        private readonly ParentMessageInbox $inbox,
        private readonly ParentMessageLog $messages,
        private readonly BillingPayableResolver $payables,
    ) {}

    public function read(Request $actor, array $input): array
    {
        $branch = StaffCampusScope::assertBranchAccess($actor, $input['branch_id'] ?? null);
        $role = (string) $actor->attributes->get('auth_role');
        if (!in_array($role, ['director', 'super_admin'], true)) {
            throw new UnexpectedValueException('Directors only');
        }
        $now = Carbon::now('Asia/Taipei');
        $date = self::date($input['date'] ?? null, $now);
        [$notScheduled, $notBilled] = $this->asked($branch, $now);

        return [
            'branch_id' => $branch,
            'date' => $date->toDateString(),
            'coming_today' => $this->coming($branch, $date, $now, $role, array_values(array_map('intval', (array) $actor->attributes->get('auth_campus_ids', [])))),
            'renew_soon' => $this->renewals($branch, $now),
            'asked_not_scheduled' => $notScheduled,
            'asked_not_billed' => $notBilled,
        ];
    }

    /**
     * @param list<int> $campuses
     * @return Section
     */
    private function coming(int $branch, Carbon $date, Carbon $now, string $role, array $campuses): array
    {
        $lessons = $this->sessions->read($branch, $date, $role, $campuses);
        // Name and number from the same row; the lesson list itself carries only the name.
        $students = DB::table('StudentClass as sc')->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->whereIn('sc.ID', array_unique(array_column($lessons, 'student_class_id')))
            ->get(['sc.ID as course_id', 'st.id', 'st.name'])->keyBy('course_id');
        $link = StaffCampusScope::appUrl('/attendance');
        $items = [];
        foreach ($lessons as $lesson) {
            $student = $students[$lesson['student_class_id']] ?? throw new UnexpectedValueException('Lesson without a student');
            $starts = $date->copy()->setTimeFromTimeString($lesson['start_time']);
            $ends = $date->copy()->setTimeFromTimeString($lesson['end_time']);
            $items[] = [
                'student' => StudentNameMasker::mask($student->name, (int) $student->id),
                'sentence' => "{$lesson['start_time']}–{$lesson['end_time']} {$lesson['subject_name']}，" . self::rollCall($lesson) . '。',
                'when' => match (true) {
                    $starts->gt($now) => self::span($now, $starts) . '後開始',
                    $ends->gt($now) => '這個時段正在進行',
                    default => self::span($ends, $now) . '前結束',
                },
                'link' => $link,
            ];
        }
        $day = $date->isSameDay($now) ? '今天' : $date->format('n/j') . ' ';

        return self::section($items, $items === [] ? "{$day}沒有課。" : "{$day}有 " . count($items) . ' 堂課。');
    }

    /** @return Section */
    private function renewals(int $branch, Carbon $now): array
    {
        $rows = $this->tuition->renewals($branch);
        $courses = static fn (array $row): array => array_map('intval', $row['member_class_ids'] ?? [$row['id']]);
        $last = ClassSession::query()->whereIn('StudentClassID', array_merge([], ...array_map($courses, $rows)))
            ->whereIn('Status', ClassSession::HELD_STATUSES)->groupBy('StudentClassID')
            ->selectRaw('StudentClassID, MAX(SessionDate) as held_on')->pluck('held_on', 'StudentClassID');
        usort($rows, static fn (array $a, array $b): int => [$a['remaining_sessions'], $a['student_id']] <=> [$b['remaining_sessions'], $b['student_id']]);
        $link = StaffCampusScope::appUrl('/tuition-collection');
        $items = [];
        foreach ($rows as $row) {
            $held = collect($courses($row))->map(static fn (int $id) => $last[$id] ?? null)->filter()->max();
            $days = $held === null ? null : (int) Carbon::parse(substr((string) $held, 0, 10), 'Asia/Taipei')->diffInDays($now->copy()->startOfDay());
            $left = (int) $row['remaining_sessions'];
            // A shared plan's name is free text and can hold the student's name.
            $what = isset($row['package_id']) ? '共用方案' : (string) $row['subject'];
            $items[] = [
                'student' => StudentNameMasker::mask((string) $row['student_name'], (int) $row['student_id']),
                'sentence' => $left > 0 ? "{$what}剩 {$left} 堂，該準備續課。" : "{$what}的堂數用完了，該續課了。",
                'when' => match (true) {
                    $days === null => '還沒上過課',
                    $days <= 0 => '今天上過課',
                    default => "上次上課是 {$days} 天前",
                },
                'link' => $link,
            ];
        }

        return self::section($items, $items === [] ? '目前沒有堂數快用完的課。' : '有 ' . count($items) . ' 門課的堂數快用完，該準備續課。');
    }

    /** @return array{0: Section, 1: Section} */
    private function asked(int $branch, Carbon $now): array
    {
        if (!$this->inbox->enabled($branch)) {
            $off = ['status' => 'not_enabled', 'summary' => self::NOT_ENABLED, 'total' => null, 'truncated' => false, 'items' => []];

            return [$off, $off];
        }
        $days = self::LOOKBACK_DAYS;
        $arrange = $bill = [];
        $unbound = ['arrange' => 0, 'bill' => 0];
        $rows = LineParentMessage::query()->where('campus_id', $branch)->whereNull('erased_at')->whereNotNull('body')
            ->whereBetween('sent_at', [$now->copy()->subDays($days), $now])->orderBy('sent_at')->orderBy('id')->get();
        foreach ($rows as $row) {
            $body = (string) $row->body;
            $subjects = self::toArrange($body);
            $money = self::asksMoney($body);
            if ($subjects === [] && !$money) {
                continue;
            }
            $ids = $this->messages->stillBound($row);
            if ($ids === []) {
                $unbound['arrange'] += $subjects === [] ? 0 : 1;
                $unbound['bill'] += $money ? 1 : 0;
                continue;
            }
            $students = Student::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'name'])->toBase();
            $named = ParentReplyDraft::named($students, $body);
            // Each named child is a request of its own; with no name nobody can tell which child it is.
            foreach ($named->isEmpty() ? [$students] : $named->chunk(1) as $group) {
                $children = [];
                foreach ($group as $child) {
                    $children[(int) $child->getKey()] = (string) $child->getAttribute('name');
                }
                if ($subjects !== []) {
                    $arrange[] = ['at' => $row->sent_at, 'children' => $children, 'subjects' => $subjects];
                }
                if ($money) {
                    $bill[] = ['at' => $row->sent_at, 'children' => $children, 'subjects' => ['費用']];
                }
            }
        }

        return [
            self::stillOpen($arrange, self::lessonsChanged($arrange, $branch), $now, $unbound['arrange'], '/calendar',
                static fn (string $subjects): string => "家長提到{$subjects}，之後課表還沒有變動。",
                static fn (int $n): string => $n === 0 ? "最近 {$days} 天沒有查到家長提過、課表還沒變動的事。" : "最近 {$days} 天有 {$n} 件家長提過、課表還沒變動的事，可能還沒處理。"),
            self::stillOpen($bill, self::billedOrPaid($bill, $this->payables), $now, $unbound['bill'], '/tuition-collection',
                static fn (string $subjects): string => "家長提到{$subjects}，之後還沒有新的繳費單或收款。",
                static fn (int $n): string => $n === 0 ? "最近 {$days} 天沒有查到家長提過費用、還沒開單或收款的事。" : "最近 {$days} 天有 {$n} 件家長提過費用、還沒開單或收款的事，可能還沒處理。"),
        ];
    }

    /**
     * One item per child, or per family when no child was named, waiting since the first message nobody has acted on. A message that names no child is
     * settled by a change for any of them.
     *
     * @param list<Asked> $asked oldest first
     * @param array<int, CarbonInterface> $settled student id => the last time it was dealt with
     * @param callable(string): string $sentence
     * @param callable(int): string $summary
     * @return Section
     */
    private static function stillOpen(array $asked, array $settled, Carbon $now, int $unbound, string $page, callable $sentence, callable $summary): array
    {
        $open = [];
        foreach ($asked as $message) {
            foreach (array_keys($message['children']) as $id) {
                if (isset($settled[$id]) && $settled[$id]->gte($message['at'])) {
                    continue 2;
                }
            }
            $key = implode(',', array_keys($message['children']));
            $open[$key] ??= $message;
            $open[$key]['subjects'] = array_values(array_unique([...$open[$key]['subjects'], ...$message['subjects']]));
        }
        $items = [];
        foreach ($open as $message) {
            $items[] = [
                'student' => implode(' 或 ', array_map(StudentNameMasker::mask(...), $message['children'], array_keys($message['children']))),
                'sentence' => $sentence(implode('、', $message['subjects'])),
                'when' => self::span($message['at'], $now) . '前',
                'link' => StaffCampusScope::appUrl($page),
            ];
        }

        return self::section($items, $summary(count($items))
            . ($unbound > 0 ? "另有 {$unbound} 則訊息的 LINE 還沒綁定學生，沒辦法核對。" : ''));
    }

    /**
     * The last time a person added, moved, cancelled or put on leave a lesson of each child.
     *
     * @param list<Asked> $asked oldest first
     * @return array<int, CarbonInterface>
     */
    private static function lessonsChanged(array $asked, int $branch): array
    {
        if ($asked === []) {
            return [];
        }
        $owners = DB::table('StudentClass')->whereIn('StudentID', self::childIds($asked))->pluck('StudentID', 'ID');
        $changed = [];
        $logs = ScheduleAuditLog::query()->where('branch_id', $branch)->where('created_at', '>=', $asked[0]['at'])
            ->select(['id', 'action_type', 'operator_id', 'old_data', 'new_data', 'created_at'])->lazyById(500);
        foreach ($logs as $log) {
            $lesson = $log->getAttribute('new_data') ?? $log->getAttribute('old_data');
            $student = $owners[(int) ($lesson['StudentClassID'] ?? 0)] ?? null;
            if ($student !== null && self::arranges($log)) {
                $changed[(int) $student] = $log->getAttribute('created_at'); // ids ascend, so the last one stays
            }
        }

        return $changed;
    }

    /** Not the nightly generator or an opened calendar filling in lessons, nor a teacher taking the roll. */
    private static function arranges(ScheduleAuditLog $log): bool
    {
        $old = (array) $log->getAttribute('old_data');
        $new = (array) $log->getAttribute('new_data');
        $before = strtolower((string) ($old['Status'] ?? ''));
        $after = strtolower((string) ($new['Status'] ?? ''));
        // A parent asking for leave in the portal has no staff account.
        if (!$log->getAttribute('operator_id') && $after !== SessionStatus::LEAVE_REQUESTED) {
            return false;
        }
        if ($log->getAttribute('action_type') === 'delete') {
            return true;
        }
        if ($old === []) {
            // Taking the roll of a lesson that was only projected also creates its row, but once it has begun.
            return in_array($after, [...self::PLANNED, ...SessionStatus::leaveFamily()], true)
                && !str_contains((string) ($new['Note'] ?? ''), 'read-repair')
                && Carbon::parse(substr((string) $new['SessionDate'], 0, 10) . ' ' . $new['StartTime'], 'Asia/Taipei')->gt($log->getAttribute('created_at'));
        }
        $slot = static fn (array $row): array => [(int) ($row['StudentClassID'] ?? 0), substr((string) ($row['SessionDate'] ?? ''), 0, 10),
            substr((string) ($row['StartTime'] ?? ''), 0, 5), substr((string) ($row['EndTime'] ?? ''), 0, 5)];

        return $slot($old) !== $slot($new) || ($before !== $after && (SessionStatus::isLeaveLike($after)
            || (in_array($after, self::PLANNED, true)
                // Back to scheduled from a roll-call result only takes the roll call back.
                && ($after !== SessionStatus::SCHEDULED || in_array($before, self::PLANNED, true) || SessionStatus::isLeaveLike($before)))));
    }

    /**
     * The last bill or payment of each child. A receipt follows a payment that was not reversed (the resolver's ledger).
     * Monthly estimates become formal bills in place. Older bills may carry only their issue date.
     *
     * @param list<Asked> $asked
     * @return array<int, CarbonInterface>
     */
    private static function billedOrPaid(array $asked, BillingPayableResolver $resolver): array
    {
        if ($asked === []) {
            return [];
        }
        $bills = Invoice::query()->whereIn('StudentID', self::childIds($asked))->whereNotIn('Status', ['void', Invoice::STATUS_ESTIMATE])
            ->get(['id', 'StudentID', 'IssueDate', 'ScheduleModeAtIssue', 'created_at']);
        // The ledger orders receipts by PaidAt, a day staff type in, and returns its first 10 characters. Here it gets the
        // moment the payment was entered, as a 10-digit timestamp, so a payment earlier the same day is told apart.
        $payments = DB::table('Payment as pay')->leftJoin('payment_reports as report', 'report.id', '=', 'pay.payment_report_id')
            ->whereIn('pay.InvoiceID', $bills->pluck('id'))
            ->get(['pay.id', 'pay.InvoiceID', 'pay.Amount', 'pay.Method', 'pay.created_at', 'pay.payment_report_id', 'report.payment_id as report_payment_id'])
            ->each(static function (object $row): void {
                $row->PaidAt = $row->created_at === null ? '' : (string) Carbon::parse($row->created_at)->getTimestamp();
            })->groupBy('InvoiceID');
        $invoiceRefs = $bills->where('ScheduleModeAtIssue', 'date')->mapWithKeys(static fn (Invoice $bill): array =>
            [(int) $bill->getKey() => SecurityAuditEvent::ref('invoice', $bill->getKey())]);
        $issuedAt = DB::table('security_audit_events')->where('event_type', Invoice::ESTIMATE_ISSUED_EVENT)
            ->where('occurred_at', '>=', $asked[0]['at']->copy()->startOfDay())
            ->whereIn('subject_ref', $invoiceRefs->values())->where('outcome', 'success')
            ->selectRaw('subject_ref, MAX(occurred_at) AS issued_at')->groupBy('subject_ref')->pluck('issued_at', 'subject_ref');
        $today = Carbon::today('Asia/Taipei')->toDateString();
        $last = [];
        foreach ($bills as $bill) {
            $created = (string) $bill->created_at;
            $issued = substr((string) $bill->IssueDate, 0, 10);
            $finalized = $bill->ScheduleModeAtIssue === 'date' && $issued > substr($created, 0, 10) && $issued <= $today ? "{$issued} 00:00:00" : '';
            $finalized = $issuedAt->get($invoiceRefs->get($bill->id)) ?? $finalized;
            $receipt = isset($payments[$bill->id]) ? $resolver->latestStandingReceipt($payments[$bill->id]) : null;
            $paid = $receipt === null ? '' : Carbon::createFromTimestamp((int) $receipt['paid_at'], 'Asia/Taipei')->toDateTimeString();
            $at = max($created, $finalized, $paid);
            if ($at !== '' && (!isset($last[$bill->StudentID]) || $last[$bill->StudentID]->lt($at))) {
                $last[$bill->StudentID] = Carbon::parse($at);
            }
        }

        return $last;
    }

    /**
     * @param list<Asked> $asked
     * @return list<int>
     */
    private static function childIds(array $asked): array
    {
        return array_values(array_unique(array_merge([], ...array_map(static fn (array $message): array => array_keys($message['children']), $asked))));
    }

    /** @return list<string> what the parent brought up, in plain words. 「幾點上課」 only asks for the timetable. */
    private static function toArrange(string $body): array
    {
        $topics = ParentIntent::topics($body);

        return array_keys(array_filter([
            '排課' => in_array('排課', $topics[ParentIntent::INTENT_SCHEDULE] ?? [], true),
            '請假' => isset($topics[ParentIntent::INTENT_LEAVE]),
            '補課或調課' => isset($topics[ParentIntent::INTENT_MAKEUP]),
        ]));
    }

    /** A refund or a dispute is not waiting for a bill; the director answers those in 家長訊息. */
    private static function asksMoney(string $body): bool
    {
        return isset(ParentIntent::topics($body)[ParentIntent::INTENT_UNPAID])
            && !in_array(ParentIntent::HANDOFF_TAG, ParentIntent::classify($body)['matched'], true);
    }

    /** @param array<string, mixed> $lesson a row of DirectorTodaySessions */
    private static function rollCall(array $lesson): string
    {
        $status = (string) $lesson['status'];
        if (($lesson['ended_unmarked'] ?? false) === true) {
            return '已經下課，還沒點名';
        }
        foreach (AttendanceStatus::META as $meta) {
            if ($meta['session_status'] === $status) {
                return $meta['label'];
            }
        }

        return match (true) {
            $status === SessionStatus::SCHEDULED => '還沒點名',
            $status === 'projected' => '預排的課，還沒點名',
            $status === SessionStatus::LEAVE_REQUESTED => '請假申請中',
            $status === 'completed' => '到班',
            $status === 'rescheduled' => '已改期',
            SessionStatus::isLeaveLike($status) => '請假',
            default => throw new UnexpectedValueException('Unknown lesson status'),
        };
    }

    private static function span(CarbonInterface $from, CarbonInterface $to): string
    {
        $minutes = max(1, (int) $from->diffInMinutes($to, true));

        return match (true) {
            $minutes < 60 => "{$minutes} 分鐘",
            $minutes < 1440 => intdiv($minutes, 60) . ' 小時',
            default => intdiv($minutes, 1440) . ' 天',
        };
    }

    private static function date(mixed $raw, Carbon $now): Carbon
    {
        $today = $now->copy()->startOfDay();
        if ($raw === null || $raw === '') {
            return $today;
        }
        $date = is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $raw) === 1 ? Carbon::createFromFormat('!Y-m-d', $raw, 'Asia/Taipei') : null;
        if (!$date || $date->toDateString() !== $raw || $date->lt($today) || $date->gt($today->copy()->addDays(self::LOOKAHEAD_DAYS))) {
            throw new UnexpectedValueException('Date outside today and the next week');
        }

        return $date;
    }

    /**
     * @param list<Item> $items
     * @return Section
     */
    private static function section(array $items, string $summary): array
    {
        return ['status' => 'ok', 'summary' => $summary, 'total' => count($items), 'truncated' => count($items) > self::MAX_ITEMS,
            'items' => array_slice($items, 0, self::MAX_ITEMS)];
    }

    public function input(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->description('從 whoami 核對的單一分校編號')->required(),
            'date' => $schema->string()->description('選填，看哪一天的課，YYYY-MM-DD，今天起 7 天內（預設今天）。只影響課表那一段，其他三段都是現在的狀況'),
        ];
    }

    public function output(JsonSchema $schema): array
    {
        $section = static fn (string $about) => $schema->object([
            'status' => $schema->string()->enum(['ok', 'not_enabled'])->description('not_enabled 是分校還沒開啟，查不到，不能說成沒有事')->required(),
            'summary' => $schema->string()->description('這一段的一句話')->required(),
            'total' => $schema->integer()->min(0)->nullable()->description('總筆數；還沒開啟時是 null')->required(),
            'truncated' => $schema->boolean()->description('true 表示 items 只列前面一部分')->required(),
            'items' => $schema->array()->items($schema->object([
                'student' => $schema->string()->description('遮罩姓名加編號；家長沒說是哪個孩子時會列出每一個')->required(),
                'sentence' => $schema->string()->required(),
                'when' => $schema->string()->description('多久前或多久後')->required(),
                'link' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->required(),
        ])->withoutAdditionalProperties()->description($about)->required();

        return [
            'branch_id' => $schema->integer()->min(1)->required(),
            'date' => $schema->string()->description('課表那一段的台北日期')->required(),
            'coming_today' => $section('那一天的課：時間與點名狀態'),
            'renew_soon' => $section('堂數快用完、該準備續課的課，和帳務中心的「續課待處理」相同'),
            'asked_not_scheduled' => $section('家長在 LINE 提過排課、請假或補課，之後課表沒有變動'),
            'asked_not_billed' => $section('家長在 LINE 提過費用，之後沒有新的繳費單或收款'),
        ];
    }
}
