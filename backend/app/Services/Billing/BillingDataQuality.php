<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;

/**
 * Billing data-quality scoreboard (Founder 2026-11-16, 帳務中心重整 G2): how many records of each known problem shape
 * every campus holds right now, so each step of the rework can be judged by a number going down instead of by feel.
 * run() counts per campus; rows() lists the rows behind one count from the same predicate (#6627). Read-only.
 * ponytail: computed on request (a handful of grouped counts over a few thousand bills); add a daily snapshot table
 * when a trend line is wanted.
 */
final class BillingDataQuality
{
    /** Rule key => what a director would call it. The order is the column order of the page. */
    public const RULES = [
        'zero_paid_bill' => '0 元卻標成已繳的帳單',
        'unpaid_over_60_days' => '開立超過 60 天還沒收齊的帳單',
        'ended_money_pending' => '已結束但帳還沒清的合約',
        'paid_flag_vs_bill' => '「已繳」標記和帳單對不上的合約',
        'monthly_bill_without_month' => '沒有所屬月份的月結帳單',
        'advance_monthly_bill' => '期間還沒結束就先開的月結帳單（未繳）',
        // 2026-11-17 census (學生帳務整理與資料治理計畫 §2): links that broke and to-dos nobody picked up.
        'bill_course_deleted' => '課程已刪除、還沒收齊的帳單',
        'receipt_payment_missing' => '已確認的收據，收款紀錄不見了',
        'receipt_on_void_bill' => '還有效的收據，帳單卻已作廢',
        'items_not_total' => '明細合計和應收對不上的帳單',
        'sessions_over_contract' => '已上堂數超過合約堂數的合約',
        'report_pending_14_days' => '待確認入帳超過 14 天的收據',
    ];

    /**
     * @return array{as_of: string, rules: list<array{key: string, label: string}>,
     *   campuses: list<array{campus_id: int, campus_name: string, counts: array<string, int>}>, totals: array<string, int>, unknown_campus_count: int}
     */
    public function run(): array
    {
        $zero = array_fill_keys(array_keys(self::RULES), 0);
        $counts = [];
        foreach ($this->rules() as $key => [$from, $where, $bindings]) {
            foreach (DB::select("SELECT s.CampusID AS campus_id, COUNT(*) AS c {$from} WHERE {$where} GROUP BY s.CampusID", $bindings) as $row) {
                $counts[(int) $row->campus_id][$key] = (int) $row->c;
            }
        }
        // Founder 2026-12-27: only a campus that exists, is switched on and is not a test campus is on the scoreboard and
        // in the totals. A student whose campus id has no Campus row is counted apart, to be checked.
        $known = DB::table('Campus')->get(['id', 'name', 'active', 'is_test'])->keyBy('id');
        $names = $known->filter(fn ($campus) => (bool) $campus->active && ! $campus->is_test)->map(fn ($campus) => (string) $campus->name)->all();
        $unknown = array_sum(array_map('array_sum', array_diff_key($counts, $known->all())));
        // Every campus in use has a row: a zero is a verified zero, not a missing campus.
        $counts = array_intersect_key($counts, $names) + array_fill_keys(array_keys($names), []);
        ksort($counts);
        $campuses = [];
        $totals = $zero;
        foreach ($counts as $campusId => $row) {
            $row += $zero;
            foreach ($row as $key => $count) {
                $totals[$key] += $count;
            }
            $campuses[] = ['campus_id' => $campusId, 'campus_name' => $names[$campusId], 'counts' => array_replace($zero, $row)];
        }

        return [
            'as_of' => now('Asia/Taipei')->toIso8601String(),
            'rules' => array_map(fn (string $key, string $label) => ['key' => $key, 'label' => $label], array_keys(self::RULES), self::RULES),
            'campuses' => $campuses,
            'totals' => $totals,
            // Problems found, not distinct records: one record can match two rules, as in the columns.
            'unknown_campus_count' => $unknown,
        ];
    }

    /**
     * The rows behind one campus's count, from the predicate that counts them. A match that rests on a record of
     * another student or campus (a stale link) is left out and not even counted: the number alone would tell its state.
     * The super admin's scoreboard, run(), still counts it.
     *
     * @return array{count: int, rows: list<array<string, mixed>>}
     */
    public function rows(string $rule, int $campusId, int $limit): array
    {
        [$from, $where, $bindings, $columns] = $this->rules()[$rule];
        $own = match ($rule) {
            'monthly_bill_without_month', 'advance_monthly_bill' => 'sc.StudentID = i.StudentID',
            // Whatever the linked bill's status: a guard that read it would leak it.
            'ended_money_pending', 'paid_flag_vs_bill' => 'NOT EXISTS (SELECT 1 FROM Invoice o JOIN Student os ON os.id = o.StudentID WHERE os.CampusID <> s.CampusID'
                . ' AND (o.StudentClassID = sc.ID OR EXISTS (SELECT 1 FROM InvoiceItem oi WHERE oi.InvoiceID = o.id AND oi.StudentClassID = sc.ID)))',
            'receipt_on_void_bill' => 'EXISTS (SELECT 1 FROM Invoice o WHERE o.id = r.InvoiceID AND o.StudentID = r.StudentID)',
            default => '1 = 1',
        };
        $scope = "{$from} WHERE ({$where}) AND s.CampusID = ? AND {$own}";
        $bindings[] = $campusId;

        return [
            'count' => (int) DB::selectOne("SELECT COUNT(*) AS c {$scope}", $bindings)->c,
            // Column 1 is always the id the rule counts.
            'rows' => array_map(static fn ($row): array => (array) $row, DB::select("SELECT {$columns} {$scope} ORDER BY 1 LIMIT {$limit}", $bindings)),
        ];
    }

    /**
     * One definition per rule: FROM, WHERE, its bindings, and the columns rows() lists. `s` is always the Student.
     *
     * @return array<string, array{0: string, 1: string, 2: list<string>, 3: string}>
     */
    private function rules(): array
    {
        $today = now('Asia/Taipei')->toDateString();
        $cutoff = now('Asia/Taipei')->subDays(60)->toDateString();
        $pendingCutoff = now('Asia/Taipei')->subDays(14)->toDateTimeString();
        $report = 'FROM payment_reports r JOIN Student s ON s.id = r.StudentID';
        $contract = 'FROM StudentClass sc JOIN Student s ON s.id = sc.StudentID';
        $bill = 'FROM Invoice i JOIN Student s ON s.id = i.StudentID';
        $monthlyBill = $bill . ' JOIN StudentClass sc ON sc.ID = i.StudentClassID';
        // Payment rows are the truth (Founder Q2, R28), never a stored Status or closure flag.
        $owes = "i.TotalAmount > " . Invoice::netPaidSql('i') . " AND COALESCE(i.Status, '') <> 'estimate'"; // a 預估 bill is shown, not owed (Founder 2026-12-06)
        // What rows() shows beside the predicate: ids, dates and the numbers it compared. Never a name, and a link to
        // another student's record shows as null (a link to a record that no longer exists keeps its id).
        $ownId = static fn (string $link, string $other, string $student): string => "CASE WHEN EXISTS (SELECT 1 FROM {$other} AND o.StudentID <> {$student}) THEN NULL ELSE {$link} END";
        $courseOf = static fn (string $t): string => $ownId("{$t}.StudentClassID", "StudentClass o WHERE o.ID = {$t}.StudentClassID", "{$t}.StudentID");
        $ownPlan = '(SELECT cp.id FROM course_packages cp WHERE cp.id = sc.PackageID AND cp.student_id = s.id AND cp.campus_id = s.CampusID)';
        $billCols = 'i.id AS invoice_id, ' . $courseOf('i') . ' AS student_class_id, i.StudentID AS student_id, i.IssueDate AS issue_date, i.TotalAmount AS total_amount, '
            . Invoice::netPaidSql('i') . ' AS net_paid';
        $reportCols = 'r.id AS payment_report_id, ' . $ownId('r.InvoiceID', 'Invoice o WHERE o.id = r.InvoiceID', 'r.StudentID') . ' AS invoice_id, '
            . $ownId('r.payment_id', 'Payment p JOIN Invoice o ON o.id = p.InvoiceID WHERE p.id = r.payment_id', 'r.StudentID') . ' AS payment_id, '
            . $courseOf('r') . ' AS student_class_id, r.StudentID AS student_id, r.created_at AS reported_at';
        $contractCols = 'sc.ID AS student_class_id, sc.StudentID AS student_id, ' . $ownPlan . ' AS package_id, sc.EndDate AS end_date, sc.Paid AS paid_flag';
        $link = PaidFlagInvoiceMismatch::linkSql();
        // The mode the bill was issued under; a course later converted keeps its old bills as they were (#934).
        $monthly = "COALESCE(i.ScheduleModeAtIssue, sc.ScheduleMode) = 'date'";
        $month = '^[0-9]{4}-(0[1-9]|1[0-2])$';
        $issuedMonthly = static fn (string $t): string => "(COALESCE({$t}.ScheduleModeAtIssue, sc.ScheduleMode, 'count') = 'date')";
        return [
            // An old 「0 元」 登記: not payment evidence (#3991). A refunded bill is NT$0 too, but money moved on it.
            'zero_paid_bill' => [$bill, "i.Status = 'paid' AND i.TotalAmount = 0 AND i.zero_amount_reason IS NULL"
                . ' AND NOT EXISTS (SELECT 1 FROM Payment p WHERE p.InvoiceID = i.id AND p.Amount <> 0)', [], $billCols],
            'unpaid_over_60_days' => [$bill, "COALESCE(i.Status, '') <> 'void' AND {$owes} AND i.IssueDate < ?", [$cutoff], $billCols],
            // Still pending unless its bills exist and Payment rows cover every one (then 已結清 keeps it in history).
            'ended_money_pending' => [$contract, "sc.closed_reason = 'settled_pending'"
                . " AND NOT (EXISTS (SELECT 1 FROM Invoice i WHERE {$link}) AND NOT EXISTS (SELECT 1 FROM Invoice i WHERE {$link} AND {$owes}))", [], $contractCols],
            // The nightly G-009 predicate, per campus.
            'paid_flag_vs_bill' => [$contract, PaidFlagInvoiceMismatch::whereSql(), [], $contractCols],
            'monthly_bill_without_month' => [$monthlyBill, "{$monthly} AND COALESCE(i.Status, '') <> 'void'"
                . " AND (i.billing_period IS NULL OR i.billing_period NOT REGEXP '{$month}')", [], $billCols . ', i.billing_period'],
            // Root cause A of the rework: a bill issued before its period was over, still unpaid.
            'advance_monthly_bill' => [$monthlyBill, "{$monthly} AND i.Status = 'unpaid'"
                . ' AND EXISTS (SELECT 1 FROM InvoiceItem ii WHERE ii.InvoiceID = i.id AND ii.PeriodEnd >= ?)', [$today],
                $billCols . ', (SELECT MAX(ii.PeriodEnd) FROM InvoiceItem ii WHERE ii.InvoiceID = i.id) AS period_end'],
            // The main list is built from courses, so money owed on a deleted course shows only inside one student's account.
            // A bill issued with no course on its header (BillingController::store allows it) is not a deleted course.
            'bill_course_deleted' => [$bill, "COALESCE(i.Status, '') <> 'void' AND {$owes} AND COALESCE(i.StudentClassID, 0) > 0"
                . ' AND NOT EXISTS (SELECT 1 FROM StudentClass sc WHERE sc.ID = i.StudentClassID)', [], $billCols],
            'receipt_payment_missing' => [$report, "r.status = 'confirmed'"
                . ' AND NOT EXISTS (SELECT 1 FROM Payment p WHERE p.id = r.payment_id)', [], $reportCols],
            // Left out once settled some other way (#6627): the student's own contract is marked paid, or another live bill
            // on it, issued under the same mode, is covered by its Payment rows. Two monthly bills must name the same valid
            // month: a missing one proves nothing. Count bills carry none.
            'receipt_on_void_bill' => [$report, "r.status = 'confirmed'"
                . " AND EXISTS (SELECT 1 FROM Invoice v WHERE v.id = r.InvoiceID AND v.Status = 'void'"
                . ' AND NOT EXISTS (SELECT 1 FROM StudentClass sc WHERE sc.ID = COALESCE(v.StudentClassID, r.StudentClassID) AND sc.StudentID = r.StudentID'
                . " AND (sc.Paid = 1 OR EXISTS (SELECT 1 FROM Invoice i WHERE {$link} AND i.StudentID = r.StudentID AND i.billing_period <=> v.billing_period"
                . " AND {$issuedMonthly('i')} = {$issuedMonthly('v')} AND (NOT {$issuedMonthly('v')} OR v.billing_period REGEXP '{$month}')"
                . " AND COALESCE(i.Status, '') <> 'estimate' AND i.TotalAmount <= " . Invoice::netPaidSql('i') . '))))', [], $reportCols],
            'items_not_total' => [$bill, "COALESCE(i.Status, '') <> 'void'"
                . ' AND EXISTS (SELECT 1 FROM InvoiceItem ii WHERE ii.InvoiceID = i.id)'
                . ' AND (SELECT SUM(ii.Amount) FROM InvoiceItem ii WHERE ii.InvoiceID = i.id) <> i.TotalAmount', [],
                $billCols . ', (SELECT SUM(ii.Amount) FROM InvoiceItem ii WHERE ii.InvoiceID = i.id) AS items_total'],
            'sessions_over_contract' => [$contract,
                // Count mode only: a monthly contract bills each lesson held, so passing its planned count is normal.
                "COALESCE(sc.ScheduleMode, 'count') = 'count' AND sc.SessionCount > 0 AND sc.UsedSessions > sc.SessionCount", [], $contractCols . ', sc.SessionCount AS session_count, sc.UsedSessions AS used_sessions'],
            'report_pending_14_days' => [$report, "r.status = 'pending' AND r.created_at < ?", [$pendingCutoff], $reportCols],
        ];
    }
}
