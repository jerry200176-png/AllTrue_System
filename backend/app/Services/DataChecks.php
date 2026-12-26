<?php

namespace App\Services;

use App\Models\CoursePackage;
use App\Models\StudentClass;
use App\Services\Billing\BillingDataQuality;
use App\Services\Scheduling\ContractScheduleUsedUpCensus;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Support\ContractPeriod;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * #6627: every data check of one campus with the rows behind its number, for a program to read. Ids, dates and the
 * numbers compared only: no names, phones or emails. Each rule reuses the definition the screens and the nightly job
 * use. A row belongs to the student's current campus, and a link to another student's record is never followed or shown. Read-only: `suggested_action` names a route that already exists, or `none_yet`; nothing here calls it.
 */
final class DataChecks
{
    public const DEFAULT_LIMIT = 200;
    public const MAX_LIMIT = 500;
    public const NO_ACTION = 'none_yet';
    /** Someone must fix it. */
    public const SEVERITY_ACTION = 'action';
    /** Historical or a reminder, for reference. */
    public const SEVERITY_INFO = 'info';

    /** Billing rule keys and labels come from BillingDataQuality::RULES. */
    private const LESSON_RULES = [
        'past_unmarked_lesson' => '日期已過、還沒點名、合約還開著的課（要有人說有沒有上）',
        'past_unmarked_lesson_closed_contract' => '日期已過、還沒點名、合約已經停止的課（要有人說有沒有上）',
        'lesson_before_contract_start' => '日期比合約開課日早、合約還開著的課',
        'lesson_before_contract_start_closed_contract' => '日期比合約開課日早、合約已經停止的課（參考用）',
        'plan_overplanned' => '未來排的課比剩餘堂數多的共用方案',
        'plan_used_up_still_open' => '堂數用完、60 天沒有課、科目還沒結束的共用方案',
        'used_up_contract_with_future_lesson' => '堂數已經用完、今天起還有排定課的合約或共用方案',
        'plan_linked_to_other_student' => '連到別的學生課程的方案，堂數不可靠（不列在其他方案檢查）',
        'balance_left_no_future_lesson' => '還有剩餘堂數（空白代表堂數不明）、沒有排未來的課',
        'balance_left_still_attending' => '還有剩餘堂數、沒有排未來的課，但 30 天內有來上課的共用方案（參考用，不算問題）',
        HeldClassSessionOverlap::RULE => '同一位學生同一天時間重疊、兩堂都算上過的課（不論哪一份合約、有沒有停止；團班方案同時開始的科目不算）',
        'settled_contract_count_mismatch' => '已結束超過 60 天、已用堂數和紀錄對不上的舊合約',
    ];

    /** A preview; the body takes class_session_ids and reason. It refuses a row with `has_sign_in`. */
    private const MARK_NOT_HELD = 'POST /api/v1/admin/lessons/mark-not-held?dry_run=1';

    /** `{column}` is filled from the row. A rule that is not here has no route that fixes it by itself. */
    private const ACTIONS = [
        'report_pending_14_days' => 'PUT /api/v1/payment-reports/{payment_report_id}/confirm',
        'past_unmarked_lesson' => self::MARK_NOT_HELD,
        'past_unmarked_lesson_closed_contract' => self::MARK_NOT_HELD,
        'lesson_before_contract_start' => 'PUT /api/v1/student-classes/{student_class_id}',
        'lesson_before_contract_start_closed_contract' => 'PUT /api/v1/student-classes/{student_class_id}',
        'plan_overplanned' => 'POST /api/v1/course-packages/{package_id}/rebalance?dry_run=1',
        'balance_left_no_future_lesson' => 'POST /api/v1/student-classes/{student_class_id}/add-session/check',
    ];

    /** Every other rule is SEVERITY_ACTION. */
    private const INFO = ['lesson_before_contract_start_closed_contract', 'plan_overplanned', 'advance_monthly_bill', 'balance_left_still_attending'];

    private const IDLE_DAYS = 60;

    public function __construct(
        private readonly BillingDataQuality $billing,
        private readonly LessonBalance $balances,
        private readonly StrandedBalances $stranded,
        private readonly SessionDeductionMismatches $mismatches,
        private readonly ContractScheduleUsedUpCensus $usedUp,
        private readonly HeldClassSessionOverlap $heldTwice,
    ) {
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return BillingDataQuality::RULES + self::LESSON_RULES;
    }

    /** @return array{as_of: string, campus_id: int, limit: int, rules: list<array{key: string, label: string, severity: string, informational: bool, count: int, rows: list<array<string, mixed>>}>} */
    public function run(int $campusId, ?string $only, int $limit, ?string $severity = null): array
    {
        $rules = [];
        $plans = $stranded = null;
        foreach (self::labels() as $key => $label) {
            $level = in_array($key, self::INFO, true) ? self::SEVERITY_INFO : self::SEVERITY_ACTION;
            if (($only !== null && $only !== $key) || ($severity !== null && $severity !== $level)) {
                continue;
            }
            $found = match ($key) {
                'past_unmarked_lesson' => $this->unmarked($campusId, $limit, stopped: false),
                'past_unmarked_lesson_closed_contract' => $this->unmarked($campusId, $limit, stopped: true),
                'lesson_before_contract_start' => $this->beforeStart($campusId, $limit, stopped: false),
                'lesson_before_contract_start_closed_contract' => $this->beforeStart($campusId, $limit, stopped: true),
                'used_up_contract_with_future_lesson' => self::cut($this->usedUp->rows($campusId), $limit),
                'plan_overplanned', 'plan_used_up_still_open', 'plan_linked_to_other_student' => self::cut(($plans ??= $this->plans($campusId))[$key], $limit),
                'balance_left_no_future_lesson' => self::cut(($stranded ??= $this->strandedRows($campusId))['no_future'], $limit),
                'balance_left_still_attending' => self::cut(($stranded ??= $this->strandedRows($campusId))['still_attending'], $limit),
                HeldClassSessionOverlap::RULE => $this->heldTwice->rows($campusId, $limit),
                'settled_contract_count_mismatch' => self::cut($this->mismatches->closed($campusId)['settled'], $limit),
                default => $this->billing->rows($key, $campusId, $limit),
            };
            $rules[] = [
                'key' => $key,
                'label' => $label,
                'severity' => $level,
                'informational' => $level === self::SEVERITY_INFO,
                'count' => $found['count'],
                'rows' => array_map(static fn (array $row): array => $row + ['suggested_action' => self::action($key, $row)], $found['rows']),
            ];
        }

        return ['as_of' => now('Asia/Taipei')->toIso8601String(), 'campus_id' => $campusId, 'limit' => $limit, 'rules' => $rules];
    }

    /** @param array<string, mixed> $row */
    private static function action(string $key, array $row): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => (string) $row[$m[1]], self::ACTIONS[$key] ?? self::NO_ACTION);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{count: int, rows: list<array<string, mixed>>}
     */
    private static function cut(array $rows, int $limit): array
    {
        return ['count' => count($rows), 'rows' => array_slice($rows, 0, $limit)];
    }

    /** @return array{count: int, rows: list<array<string, mixed>>} */
    private function unmarked(int $campusId, int $limit, bool $stopped): array
    {
        // Whether another student's sign-in or debit marked the lesson is that student's state: such a lesson is left out.
        $found = $this->lessons(ContractSessionSchedule::pastUnrecordedQuery()->whereRaw(self::stoppedSql($stopped))
            ->whereNotIn('cs.id', array_keys(SessionDeductionMismatches::foreignEvidence($campusId)['lessons'])), $campusId, $limit);
        $signed = DB::table('StudentSingIn')->whereIn('ClassSessionID', array_column($found['rows'], 'class_session_id'))->whereNull('VoidedAt')
            ->distinct()->pluck('ClassSessionID')->map(static fn ($id): int => (int) $id)->all();
        $found['rows'] = array_map(static fn (array $row): array => $row + ['has_sign_in' => in_array($row['class_session_id'], $signed, true)], $found['rows']);

        return $found;
    }

    /** @return array{count: int, rows: list<array<string, mixed>>} */
    private function beforeStart(int $campusId, int $limit, bool $stopped): array
    {
        return $this->lessons(DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')->whereRaw(self::stoppedSql($stopped))
            ->whereRaw(ContractPeriod::SQL_BEFORE_START)->whereRaw("LOWER(COALESCE(cs.Status, '')) NOT IN ('cancelled', 'voided')"), $campusId, $limit);
    }

    private static function stoppedSql(bool $stopped): string
    {
        return 'COALESCE(sc.Stop, 0) ' . ($stopped ? '= 1' : '<> 1');
    }

    /** @return array{count: int, rows: list<array<string, mixed>>} oldest lesson first; `$query` has `cs` and `sc` */
    private function lessons(Builder $query, int $campusId, int $limit): array
    {
        $query->join('Student as s', 's.id', '=', 'sc.StudentID')->where('s.CampusID', $campusId)
            ->leftJoin('course_packages as cp', static fn ($j) => $j->on('cp.id', '=', 'sc.PackageID')->on('cp.student_id', '=', 's.id')->on('cp.campus_id', '=', 's.CampusID'));
        $count = $query->count();
        $rows = [];
        foreach ($query->orderBy('cs.SessionDate')->orderBy('cs.id')->limit($limit)
            ->get(['cs.id', 'cs.StudentClassID', 'sc.StudentID', 'cp.id as plan_id', 'cs.SessionDate', 'cs.Status', 'sc.StartDate', 'sc.Stop']) as $row) {
            $rows[] = [
                'class_session_id' => (int) $row->id,
                'student_class_id' => (int) $row->StudentClassID,
                'student_id' => (int) $row->StudentID,
                'package_id' => $row->plan_id === null ? null : (int) $row->plan_id,
                'lesson_date' => substr((string) $row->SessionDate, 0, 10),
                'lesson_status' => $row->Status,
                'contract_start_date' => $row->StartDate === null ? null : substr((string) $row->StartDate, 0, 10),
                'contract_stopped' => (int) $row->Stop === 1,
            ];
        }

        return ['count' => $count, 'rows' => $rows];
    }

    /**
     * The campus's lesson-count plans whose student is in that campus now, with two or more subjects of that student.
     *
     * @return array<string, list<array<string, mixed>>> by rule key
     */
    private function plans(int $campusId): array
    {
        $out = ['plan_overplanned' => [], 'plan_used_up_still_open' => [], 'plan_linked_to_other_student' => []];
        $cutoff = Carbon::today()->subDays(self::IDLE_DAYS)->toDateString();
        $plans = CoursePackage::query()->where('campus_id', $campusId)->where('billing_mode', CoursePackage::BILLING_MODE_SESSION)
            ->whereIn('student_id', DB::table('Student')->where('CampusID', $campusId)->select('id'))->orderBy('id')->get(['id', 'student_id']);
        foreach ($plans->chunk(500) as $chunk) {
            $ids = $chunk->pluck('id')->all();
            $members = StudentClass::query()->whereIn('PackageID', $ids)->orderBy('ID')->get(['ID', 'PackageID', 'StudentID', 'Stop'])->groupBy('PackageID');
            $lastLesson = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')->whereIn('sc.PackageID', $ids)
                ->whereRaw("LOWER(COALESCE(cs.Status, '')) NOT IN ('cancelled', 'voided')")
                ->groupBy('sc.PackageID')->selectRaw('sc.PackageID, MAX(cs.SessionDate) as d')->pluck('d', 'PackageID');
            $balances = $this->balances->forPlans($ids);
            $mixed = StrandedBalances::mixedPlans($ids);
            foreach ($chunk as $plan) {
                if (isset($mixed[$plan->id])) {
                    $out['plan_linked_to_other_student'][] = ['package_id' => $plan->id, 'student_id' => $plan->student_id];
                    continue;
                }
                $own = $members->get($plan->id, collect())->where('StudentID', $plan->student_id);
                $open = $own->filter(static fn (StudentClass $m): bool => (int) $m->Stop === 0);
                $balance = $balances[$plan->id];
                $last = isset($lastLesson[$plan->id]) ? substr((string) $lastLesson[$plan->id], 0, 10) : null;
                $row = [
                    'package_id' => $plan->id,
                    'student_id' => $plan->student_id,
                    'open_student_class_ids' => $open->pluck('ID')->values()->all(),
                    'purchased_sessions' => $balance['purchased'],
                    'remaining_sessions' => $balance['remaining'],
                    'future_planned_sessions' => $balance['planned'],
                ];
                if ($open->count() > 1 && $balance['planned'] > $balance['remaining']) {
                    $out['plan_overplanned'][] = $row + ['overage_sessions' => $balance['planned'] - $balance['remaining']];
                }
                if ($own->count() > 1 && $open->isNotEmpty() && $balance['purchased'] > 0 && $balance['remaining'] === 0 && ($last === null || $last < $cutoff)) {
                    $out['plan_used_up_still_open'][] = $row + ['last_lesson_date' => $last];
                }
            }
        }

        return $out;
    }

    /** @return array{no_future: list<array<string, mixed>>, still_attending: list<array<string, mixed>>} StrandedBalances without the names and prices */
    private function strandedRows(int $campusId): array
    {
        return array_map(static fn (array $rows): array => array_map(static fn (array $row): array => [
            'student_class_id' => $row['student_class_id'],
            'student_class_ids' => $row['student_class_ids'],
            'package_id' => $row['package_id'],
            'student_id' => $row['student_id'],
            'remaining_sessions' => $row['balance_unsure'] ? null : $row['remaining'],
            'last_attended_date' => $row['last_attended_date'],
            'days_since_last_attended' => $row['days_since_last_attended'],
        ], $rows), $this->stranded->rows($campusId));
    }
}
