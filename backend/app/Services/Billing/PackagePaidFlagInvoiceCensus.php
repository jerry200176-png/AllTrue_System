<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;

/**
 * #6590. One observation per active session package with an attributable bill.
 * The historical paid-package exception (#3785) is unresolved. Never change a
 * paid flag or infer what a family owes from this diagnostic.
 */
final class PackagePaidFlagInvoiceCensus
{
    /** @return array{mismatch_count:int,unevaluated:int,paid_with_open_bill:int,unpaid_with_all_covered:int,scanned_packages:int,truncated:bool} */
    public function run(): array
    {
        $result = [
            'mismatch_count' => 0, 'unevaluated' => 0,
            'paid_with_open_bill' => 0, 'unpaid_with_all_covered' => 0,
            'scanned_packages' => 0, 'truncated' => false,
        ];
        $cap = max(0, (int) config('amount_parity.row_cap'));
        $seconds = max(0, (int) config('amount_parity.time_limit_seconds'));
        if ($cap === 0 || $seconds === 0) {
            $result['truncated'] = true;
            return $result;
        }
        $until = microtime(true) + $seconds;

        // The current course is mutable. Include the issuance side of a transfer,
        // even when no course on that invoice still belongs to the original plan.
        // Never let MySQL turn a partial numeric string into another plan's id.
        $issuedId = "JSON_UNQUOTE(JSON_EXTRACT(b.billing_snapshot, '$.package_id'))";
        $issuedLinks = DB::table('Invoice as b')
            ->whereNotNull('b.billing_snapshot')->where('b.TotalAmount', '>', 0)
            ->whereIn(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(b.billing_snapshot, '$.source'))"), [
                'package_obligation', PackageMonthBill::SOURCE,
            ])
            ->whereRaw("$issuedId REGEXP '^[1-9][0-9]{0,19}$' AND $issuedId NOT REGEXP '[^0-9]'")
            ->selectRaw("CAST($issuedId AS DECIMAL(20,0)) AS package_id, b.id AS bill_id");

        // UNION gives one (package, bill) even if several siblings and the header
        // name it. A receipt on one invoice never pays the balance on another.
        $links = DB::table('Invoice as h')->join('StudentClass as c', 'c.ID', '=', 'h.StudentClassID')
            ->where('c.PackageID', '>', 0)->select(['c.PackageID as package_id', 'h.id as bill_id'])
            ->union(DB::table('InvoiceItem as l')->join('StudentClass as c', 'c.ID', '=', 'l.StudentClassID')
                ->where('c.PackageID', '>', 0)->where('l.Amount', '>', 0)->select(['c.PackageID', 'l.InvoiceID']))
            ->union($issuedLinks);

        // An ambiguous owner, term or positive line sets aside the whole package.
        // A package with no live positive bill is out of scope, never assumed paid.
        $snapshotId = "JSON_UNQUOTE(JSON_EXTRACT(i.billing_snapshot, '$.package_id'))";
        $monthly = PackageMonthBill::SOURCE;
        $unresolved = <<<SQL
            NOT (s.CampusID <=> p.campus_id) OR s.id IS NULL
            OR NOT (i.StudentID <=> p.student_id)
            OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(i.billing_snapshot, '$.source')), '') = '$monthly'
            OR ($snapshotId IS NOT NULL AND $snapshotId <> CAST(p.id AS CHAR))
            OR (COALESCE(i.StudentClassID, 0) <> 0 AND NOT (header.PackageID <=> p.id))
            OR (COALESCE(i.StudentClassID, 0) = 0 AND NOT EXISTS (
                SELECT 1 FROM InvoiceItem evidence WHERE evidence.InvoiceID = i.id AND evidence.Amount > 0
            ))
            OR COALESCE(NULLIF(i.ScheduleModeAtIssue, ''), 'count') <> 'count'
            OR EXISTS (
                SELECT 1 FROM StudentClass m WHERE m.PackageID = p.id
                  AND (NOT (m.StudentID <=> p.student_id) OR COALESCE(m.ScheduleMode, '') <> 'count')
            )
            OR EXISTS (
                SELECT 1 FROM InvoiceItem item
                LEFT JOIN StudentClass member_course ON member_course.ID = item.StudentClassID
                WHERE item.InvoiceID = i.id AND item.Amount > 0 AND NOT (member_course.PackageID <=> p.id)
            )
            SQL;
        $milliseconds = $seconds * 1000;
        $net = Invoice::netPaidSql('i');
        $rows = DB::query()->fromSub($links, 'pairs')
            ->join('course_packages as p', 'p.id', '=', 'pairs.package_id')
            ->join('Invoice as i', 'i.id', '=', 'pairs.bill_id')
            ->leftJoin('Student as s', 's.id', '=', 'p.student_id')
            ->leftJoin('StudentClass as header', 'header.ID', '=', 'i.StudentClassID')
            ->where('p.enabled', 1)->whereRaw('COALESCE(p.stop, 0) = 0')
            ->whereRaw("COALESCE(NULLIF(p.billing_mode, ''), 'count') = 'count'")
            ->whereRaw("LOWER(TRIM(COALESCE(p.class_type, ''))) <> 'trial'")
            ->where('i.TotalAmount', '>', 0)
            ->whereRaw("LOWER(TRIM(COALESCE(i.Status, ''))) NOT IN ('void','cancelled','estimate')")
            ->selectRaw("/*+ MAX_EXECUTION_TIME($milliseconds) */ p.paid, MAX($unresolved) AS unclear, MAX(i.TotalAmount > $net) AS owes")
            ->groupBy('p.id', 'p.paid')->orderByDesc('p.id')->limit($cap + 1)->cursor();

        foreach ($rows as $row) {
            if ($result['scanned_packages'] >= $cap || microtime(true) >= $until) {
                $result['truncated'] = true;
                break;
            }
            $result['scanned_packages']++;
            if ($row->unclear || $row->paid === null) {
                $result['unevaluated']++;
            } elseif ($row->paid && $row->owes) {
                $result['paid_with_open_bill']++;
            } elseif (!$row->paid && !$row->owes) {
                $result['unpaid_with_all_covered']++;
            }
        }
        $result['mismatch_count'] = $result['paid_with_open_bill'] + $result['unpaid_with_all_covered'];
        $result['truncated'] = $result['truncated'] || microtime(true) >= $until;
        return $result;
    }
}
