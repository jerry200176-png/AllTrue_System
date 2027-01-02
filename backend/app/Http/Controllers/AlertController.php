<?php

namespace App\Http\Controllers;

use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\FeeCharge;
use App\Models\Invoice;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Billing\ContractMoneyState;
use App\Services\Billing\RecordGate;
use App\Services\InvoiceAmountReconciliationService;
use App\Services\MonthlyBillingService;
use App\Services\BillingPayableResolver;
use App\Services\SharedPackagePlanningService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AlertController extends Controller
{
    public function __construct(
        private MonthlyBillingService $monthlyBilling,
        private InvoiceAmountReconciliationService $invoiceAmounts,
        private BillingPayableResolver $payableResolver
    )
    {
    }

    /**
     * GET /api/v1/alerts/tuition
     * 主任儀表板「繳費提醒」資料源。規則見 docs/DIRECTOR_PAYMENT_ALERT_RULES.md
     *
     * 堂數制 (ScheduleMode=count)：未繳費，或剩餘堂數 <= 2（含 0 堂）。
     * 月結制 (ScheduleMode=date)：有設定 settlement_day，且 (a) 未繳費且已過本月繳費日 → 一律提醒；
     * (b) 未繳費且尚未到繳費日 → 距繳費日 <= 5 天提醒；(c) 已繳費 → 僅在「下一個」繳費日前 <= 5 天提醒。
     */
    public function tuition(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        if ($role !== 'super_admin' && empty($campusIds)) { // #3942 review: an empty campus scope never means "every campus"
            return response()->json(['message' => 'Forbidden'], 403);
        }

        if ($request->filled('branch_id')) {
            $bid = (int) $request->input('branch_id');
            if ($role !== 'super_admin' && !in_array($bid, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $campusIds = [$bid];
        }

        $studentIds = empty($campusIds) ? null : Student::whereIn('CampusID', $campusIds)->pluck('id');

        $today = Carbon::today();

        $pendingReportClassIds = DB::table('payment_reports')
            ->where('status', 'pending')
            ->pluck('StudentClassID')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $pendingReportPkgIds = !empty($pendingReportClassIds)
            ? StudentClass::query()
                ->whereIn('ID', $pendingReportClassIds)
                ->whereNotNull('PackageID')
                ->pluck('PackageID')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all()
            : [];

        $countQuery = StudentClass::query()
            ->where('Stop', 0)
            ->where('ScheduleMode', 'count')
            ->where(function ($q) {
                $q->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring']);
            })
            ->where(function ($q) use ($pendingReportClassIds) {
                $q->where('Paid', 0)
                  ->orWhereNull('Paid')
                  ->orWhere('RemainingSessions', '<=', 2)
                  // Founder Q2: invoices + payments are the truth; Paid=1 never hides a contract whose bill is still open.
                  ->orWhereExists(fn ($inv) => $inv->select(DB::raw(1))->from('Invoice')
                      ->whereColumn('Invoice.StudentClassID', 'StudentClass.ID')
                      ->whereRaw(Invoice::mayOweSql()));
                if (!empty($pendingReportClassIds)) {
                    $q->orWhereIn('ID', $pendingReportClassIds);
                }
            });
        if ($studentIds !== null) {
            $countQuery->whereIn('StudentID', $studentIds);
        }

        $dateQuery = StudentClass::query()
            ->where('Stop', 0)
            ->where('ScheduleMode', 'date')
            ->where(function ($q) {
                $q->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring']);
            })
            ->whereNotNull('settlement_day')
            ->whereBetween('settlement_day', [1, 31]);
        if ($studentIds !== null) {
            $dateQuery->whereIn('StudentID', $studentIds);
        }

        $countResults = $countQuery->with('student')->get();
        $dateResults  = $dateQuery->with('student')->get();
        // Stopped contracts that still owe per the invoices (resolver: unpaid/partial/unbilled with
        // outstanding > 0) stay actionable in 帳務中心, whatever closed_reason says (paused ones included).
        // waived = 確認不收 is history, never pending. F7 S3a.
        $stoppedResults = StudentClass::query()
            ->where('Stop', 1)
            ->where(function ($q) {
                $q->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring']);
            })
            ->where(function ($q) {
                $q->whereNull('closed_reason')->orWhere('closed_reason', '!=', 'waived');
            })
            ->with('student');
        if ($studentIds !== null) {
            $stoppedResults->whereIn('StudentID', $studentIds);
        }
        $stoppedRows = $stoppedResults->get();
        // In-app #440 (Founder 2026-10-29): a plain pause that never started is not owed while paused (StudentClass::unstartedPauseIds).
        $unstartedPauses = StudentClass::unstartedPauseIds($stoppedRows->pluck('ID')->all());
        $stoppedResults = $stoppedRows->reject(fn (StudentClass $c) => isset($unstartedPauses[(int) $c->ID]))->values();
        $stoppedStatuses = $this->payableResolver
            ->courseStatusesByStudentClassIds($stoppedResults->pluck('ID')->all(), $stoppedResults);
        // In-app #394: a review_required verdict built from issued invoices still owes their open balance.
        // Dropping it hid the student from the list (shown 已收) while the drawer showed 未繳 for the same bill.
        // Review without an issued invoice is an estimate only and stays in 已結清 → 待核對.
        $pendingSettlementResults = $stoppedResults
            ->filter(function (StudentClass $c) use ($stoppedStatuses) {
                $s = $stoppedStatuses[(int) $c->ID] ?? [];

                return (in_array($s['status'] ?? null, ['unpaid', 'partial', 'unbilled'], true) && (int) ($s['outstanding'] ?? 0) > 0)
                    || BillingPayableResolver::isAmountPendingConfirmation($c, $s);
            })
            ->values();

        $countPkgQuery = CoursePackage::query()
            ->where('billing_mode', CoursePackage::BILLING_MODE_SESSION)
            ->where('stop', false)
            ->where(function ($q) use ($pendingReportPkgIds) {
                $q->where('paid', false)
                  ->orWhereNull('paid')
                  ->orWhere('remaining_sessions', '<=', 2)
                  // #6001 (Founder Q2): a package marked paid still shows while a member bill may owe, as single courses do.
                  ->orWhereExists(fn ($inv) => $inv->select(DB::raw(1))->from('Invoice')
                      ->join('StudentClass as owe_sc', 'owe_sc.ID', '=', 'Invoice.StudentClassID')
                      ->whereColumn('owe_sc.PackageID', 'course_packages.id')
                      ->whereColumn('owe_sc.StudentID', 'course_packages.student_id') // only the owner's courses, as the row's money
                      ->whereRaw("LOWER(TRIM(COALESCE(owe_sc.ClassType, ''))) <> ?", ['tutoring']) // tutoring is never a tuition reminder
                      ->whereRaw(Invoice::mayOweSql()));
                if (!empty($pendingReportPkgIds)) {
                    $q->orWhereIn('id', $pendingReportPkgIds);
                }
            });
        if ($studentIds !== null) {
            $countPkgQuery->whereIn('student_id', $studentIds);
        }
        $countPkgs = $countPkgQuery->with('student')->get();
        $countPkgMemberIds = collect();
        $countPkgAnchorById = collect();
        $countPkgMembersByPkgId = collect();
        if ($countPkgs->isNotEmpty()) {
            // #4011: the row now reads every member's bills and receipts, so a member is only a course of the package's own
            // student. A stale PackageID on another student's course (legacy_flag_package_mismatch) never joins the row.
            $pkgOwner = $countPkgs->pluck('student_id', 'id')->map(fn ($id) => (int) $id);
            $members = StudentClass::whereIn('PackageID', $countPkgs->pluck('id'))
                ->orderBy('Stop')
                ->orderBy('ID')
                ->get(['ID', 'PackageID', 'Stop', 'StudentID'])
                ->filter(fn ($m) => (int) $m->StudentID === ($pkgOwner[(int) $m->PackageID] ?? -1))
                ->values();
            $countPkgMemberIds = $members->pluck('ID');
            $countPkgMembersByPkgId = $members->groupBy('PackageID');
            $countPkgAnchorById = $countPkgMembersByPkgId
                ->map(fn ($items) => $items->first());
        }

        $allClassIds = $countResults->pluck('ID')
            ->merge($dateResults->pluck('ID'))
            ->merge($pendingSettlementResults->pluck('ID'))
            ->merge($countPkgMemberIds)
            ->unique()
            ->values()
            ->all();
        $paidAtMap = $this->payableResolver->lastPaidAtByStudentClassIds($allClassIds);
        $paymentHistoryMap = $this->payableResolver->studentClassIdsWithPaymentHistory($allClassIds);
        $invoiceAggMap = $this->payableResolver->invoiceAggregateByStudentClassIds($allClassIds);
        $allResults = $countResults->merge($dateResults)->merge($pendingSettlementResults)->keyBy('ID');
        $payableMap = $this->payableResolver->byStudentClassIds($allClassIds, $allResults);
        // F7 S3b: `outstanding` is the course-level answer (all open periods); payable_outstanding stays per invoice.
        $courseStatuses = $this->payableResolver->courseStatusesByStudentClassIds($allClassIds, $allResults);
        // #3203: courses the resolver calls `free` (tutoring or zero-fee, e.g. a 0-total trial) owe nothing,
        // so they never appear as unpaid — the same rule the SQL above already applies to tutoring.
        // Founder 2026-12-06: a course whose bills are all 預估 owes nothing yet and is not "unbilled" either, so no row, no reminder.
        $freeIds = collect($courseStatuses)->filter(fn ($s) => in_array($s['status'] ?? null, ['free', 'estimate'], true))->keys()->map(fn ($k) => (int) $k)->all();
        if ($freeIds !== []) {
            $notFree = fn ($c) => !in_array((int) $c->ID, $freeIds, true);
            $countResults = $countResults->filter($notFree)->values();
            $dateResults = $dateResults->filter($notFree)->values();
            $pendingSettlementResults = $pendingSettlementResults->filter($notFree)->values();
        }
        $openMonthlyInvoiceMap = $this->openInvoiceByStudentClassIds($dateResults->pluck('ID')->unique()->values()->all());
        $pendingReportMap = self::latestPendingReportByStudentClassIds($allClassIds);
        // in-app #589: use the all-period verdict to preserve review and overdue work. Require active,
        // owner-matched settlement too: a stale invoice link must never hide another student's reminder.
        $settledDateCourses = $dateResults->filter(function (StudentClass $course) use ($today, $courseStatuses, $openMonthlyInvoiceMap, $pendingReportMap) {
            $id = (int) $course->ID;
            return $course->EndDate && substr((string) $course->EndDate, 0, 10) < $today->toDateString()
                && empty($openMonthlyInvoiceMap[$id]['due_date'])
                && !isset($pendingReportMap[$id])
                && $this->isInvoiceSettled($courseStatuses[$id] ?? null)
                && $course->isEffectivelyPaid();
        });
        $ownedSettledStatuses = $this->payableResolver->activeOwnedCourseStatuses($settledDateCourses->pluck('ID')->all(), $settledDateCourses);
        $closedMonthlyReminderIds = array_filter($ownedSettledStatuses, $this->isInvoiceSettled(...));
        $newerCourseMap = self::newerCourseByStudentClassIds($allClassIds);
        $subjectNameMap = $this->subjectNameMapForCourses($countResults->merge($dateResults)->merge($pendingSettlementResults));

        // ── Monthly billing package members: used to filter out member courses from individual alerts ──
        $monthlyPkgMemberIds = collect();
        $monthlyPkgAlerts = collect();

        $monthlyPkgQuery = CoursePackage::query()
            ->where('billing_mode', CoursePackage::BILLING_MODE_MONTHLY)
            ->where('stop', false);
        if ($studentIds !== null) {
            $monthlyPkgQuery->whereIn('student_id', $studentIds);
        }
        $monthlyPkgs = $monthlyPkgQuery->with('student')->get();

        if ($monthlyPkgs->isNotEmpty()) {
            $allMemberScIds = StudentClass::whereIn('PackageID', $monthlyPkgs->pluck('id'))
                ->pluck('ID');
            $monthlyPkgMemberIds = $allMemberScIds;

            // Count attended sessions this month (start of month to today) per member
            $startOfMonth = $today->copy()->startOfMonth()->toDateString();
            $todayStr = $today->toDateString();
            $attendedStatuses = ClassSession::HELD_STATUSES;

            $memberSessionCounts = DB::table('ClassSession')
                ->whereBetween('SessionDate', [$startOfMonth, $todayStr])
                ->whereIn('Status', $attendedStatuses)
                ->whereIn('StudentClassID', $allMemberScIds)
                ->select('StudentClassID', DB::raw('COUNT(*) as cnt'))
                ->groupBy('StudentClassID')
                ->pluck('cnt', 'StudentClassID')
                ->map(fn ($v) => (int) $v)
                ->toArray();

            $membersByPkg = StudentClass::whereIn('PackageID', $monthlyPkgs->pluck('id'))
                ->select('ID', 'PackageID')
                ->get()
                ->groupBy('PackageID');

            // #3985 (Founder 2026-10-29): the members' billing verdict, not the package flag or an open invoice alone, decides
            // whether the package row still owes (the window then follows its settlement day).
            $ownerOf = $monthlyPkgs->pluck('student_id', 'id'); // a course with a stale PackageID of another student never feeds the verdict
            $ownMemberIds = StudentClass::query()->whereIn('PackageID', $monthlyPkgs->pluck('id'))->get(['ID', 'PackageID', 'StudentID'])
                ->filter(fn ($m) => (int) $m->StudentID === (int) $ownerOf[(int) $m->PackageID])->pluck('ID')->map(fn ($id) => (int) $id)->all();
            $memberVerdicts = $this->payableResolver->courseStatusesByStudentClassIds($ownMemberIds);

            foreach ($monthlyPkgs as $pkg) {
                $members = $membersByPkg->get($pkg->id, collect());
                $statuses = $members->filter(fn ($m) => isset($memberVerdicts[(int) $m->ID]))->map(fn ($m) => $memberVerdicts[(int) $m->ID]['status']);
                $pkgPaid = $statuses->contains(fn ($s) => in_array($s, ['unpaid', 'partial', 'unbilled'], true)) ? false
                    : ($statuses->isNotEmpty() && $statuses->every(fn ($s) => in_array($s, ['paid', 'free'], true)) ? true : (bool) $pkg->paid);
                $monthlySessions = $members->sum(fn ($m) => $memberSessionCounts[(int) $m->ID] ?? 0);
                $rate = (float) $pkg->rate;
                $charge = round($monthlySessions * $rate, 2);

                $alertRow = $this->mapMonthlyAlert(
                    $this->makeFakeSCForPackage($pkg, $pkgPaid),
                    $today
                );
                if ($alertRow === null) {
                    continue;
                }

                $monthlyPkgAlerts->push(array_merge($alertRow, [
                    'id'               => null,
                    'package_id'       => $pkg->id,
                    'student_id'       => (int) $pkg->student_id,
                    'student_name'     => $pkg->student->name ?? 'Unknown',
                    'campus_id'        => (int) ($pkg->student->CampusID ?? 0),
                    'subject'          => $pkg->name,
                    'schedule_mode'    => 'date',
                    'monthly_sessions' => $monthlySessions,
                    'rate'             => round($rate, 2),
                    'charge'           => $charge,
                    'estimated_amount' => $charge,
                    'charge_semantics' => 'estimate_only',
                    'payable_amount'   => null,
                    'payable_outstanding' => null,
                    'payable_status'    => 'unbilled',
                    'payable_source'    => null,
                    'payable_invoice_id' => null,
                    'billing_period'    => null,
                    'outstanding'      => $pkgPaid ? 0 : $charge,
                    'paid'             => $pkgPaid,
                    'paid_at'          => $pkg->paid_at ? substr($pkg->paid_at, 0, 10) : null,
                    'last_paid_at'     => $pkg->paid_at ? substr($pkg->paid_at, 0, 10) : null,
                    'paid_amount'      => $pkgPaid ? (int) round($charge) : 0,
                    'payment_status'   => $pkgPaid ? 'monthly_due_soon' : 'unpaid',
                    'latest_payment_report_id' => null,
                    'has_newer_course'         => false,
                    'newer_course_id'          => null,
                    'newer_course_remaining'   => null,
                    'newer_course_start_date'  => null,
                ]));
            }
        }

        // Founder 2026-12-03 (#5866, in-app #635): a FINISHED month of a monthly package that held lessons and has no bill is one
        // row of its own, whatever the package's stop flag: the list's 開整包帳單 issues the bill (POST course-packages/{id}/month-bill).
        // After that the bill's header member is an ordinary owed contract (a stopped one via the stopped rows, a running one
        // via the monthly rows, where heading an open package month bill lifts the package-member exclusion); this row disappears.
        $owedPkgMonths = \App\Services\Billing\PackageMonthBill::owedMonths($studentIds?->all());
        $owedPkgs = CoursePackage::query()->with('student')->whereIn('id', $owedPkgMonths->pluck('package_id')->unique()->all())->get()->keyBy('id');
        // One session read for every offered month (Sentry #5061 family): the quotes below price from the preloaded lessons.
        $packageMonthBill = new \App\Services\Billing\PackageMonthBill($this->monthlyBilling, app(\App\Services\Billing\InvoiceIssuer::class));
        if ($owedPkgs->isNotEmpty()) {
            $this->monthlyBilling->preloadSessions(StudentClass::query()->whereIn('PackageID', $owedPkgs->keys()->all())->pluck('ID')->all());
        }
        foreach ($owedPkgMonths as $owed) {
            $pkg = $owedPkgs->get((int) $owed->package_id);
            $quote = $pkg ? $packageMonthBill->quote($pkg, (string) $owed->ym, false) : ['total' => 0, 'lines' => []];
            if ($quote['total'] <= 0) {
                continue;
            }
            [$y, $m] = array_map('intval', explode('-', (string) $owed->ym));
            $monthlyPkgAlerts->push([
                'id' => null, 'package_id' => (int) $pkg->id, 'package_month_period' => (string) $owed->ym,
                'student_id' => (int) $pkg->student_id, 'student_name' => $pkg->student->name ?? 'Unknown',
                'campus_id' => (int) ($pkg->student->CampusID ?? 0), 'subject' => sprintf('%s %d 年 %d 月整包', $pkg->name, $y, $m),
                'schedule_mode' => 'date', 'remaining_sessions' => 0, 'sessions_purchased' => 0, 'alert_type' => 'unpaid',
                'days_until_settlement' => null, 'settlement_day' => $pkg->settlement_day !== null ? (int) $pkg->settlement_day : null, 'due_date' => null,
                'monthly_sessions' => (int) array_sum(array_column($quote['lines'], 'sessions')), 'rate' => round((float) $pkg->rate, 2),
                'charge' => $quote['total'], 'estimated_amount' => $quote['total'], 'charge_semantics' => 'estimate_only',
                'payable_amount' => null, 'payable_outstanding' => null, 'payable_status' => 'unbilled', 'payable_source' => null,
                'payable_invoice_id' => null, 'billing_period' => (string) $owed->ym, 'outstanding' => $quote['total'],
                'paid' => false, 'paid_at' => null, 'last_paid_at' => null, 'paid_amount' => 0, 'payment_status' => 'unpaid',
                'latest_payment_report_id' => null, 'has_newer_course' => false, 'newer_course_id' => null,
                'newer_course_remaining' => null, 'newer_course_start_date' => null,
            ]);
        }
        $this->monthlyBilling->forgetPreloadedSessions();

        $countPkgAlerts = $countPkgs->map(function (CoursePackage $pkg) use (
            $countPkgAnchorById,
            $countPkgMembersByPkgId,
            $paidAtMap,
            $invoiceAggMap,
            $pendingReportMap,
            $payableMap,
            $courseStatuses
        ) {
            $anchor = $countPkgAnchorById->get($pkg->id);
            if (!$anchor) {
                return null;
            }
            $anchorId = (int) $anchor->ID;
            $charge = $this->packageCountModeCharge($pkg);
            $pkgMembers = $countPkgMembersByPkgId->get($anchor->PackageID, collect());
            $pkgMemberIds = $pkgMembers->pluck('ID')->map(fn ($id) => (int) $id)->all();
            // #4011 (Founder 2026-12-06): a shared package's money and receipt come from every member's current bill, anchor first.
            $ledgerIds = array_values(array_unique(array_merge([$anchorId], $pkgMemberIds)));
            // Same rule as a single row (ARCH2): an invoice-backed member counts its Verdict's applied Payment rows, not the
            // stored PaidAmount, so a stale cache cannot make received + outstanding exceed the bills.
            $paidAmount = (int) collect($ledgerIds)->sum(fn ($id) => ($courseStatuses[$id]['source'] ?? null) === 'invoice'
                ? (int) ($courseStatuses[$id]['applied'] ?? 0)
                : (int) ($invoiceAggMap[$id]['paid_amount'] ?? 0));
            $payable = $payableMap[$anchorId] ?? $this->payableResolver->unbilled();
            $payableClassId = $anchorId;
            if ((int) ($payable['payable_outstanding'] ?? 0) <= 0) {
                // the bill still owing money, so 收據 / 登記收款 stays reachable from the row
                foreach ($ledgerIds as $id) {
                    if ((int) ($payableMap[$id]['payable_outstanding'] ?? 0) > 0) {
                        $payable = $payableMap[$id];
                        $payableClassId = $id;
                        break;
                    }
                }
            }
            // review_required (e.g. only an unmarked NT$0 bill) decides nothing, as on single rows (R8 待核對).
            $invoiceOutstanding = collect($ledgerIds)
                ->map(fn ($id) => ($courseStatuses[$id]['status'] ?? null) === 'review_required' ? null : $this->courseOutstanding($courseStatuses[$id] ?? null))
                ->filter(fn ($o) => $o !== null);
            // #4011 review: once members have bills, the bills decide settled or not (a bill total above the package
            // estimate must not read as paid while a member bill still owes); the estimate stays for unbilled packages.
            $billedOwed = $invoiceOutstanding->isNotEmpty() ? (int) $invoiceOutstanding->sum() : null;
            // #4011 review (Codex P2): the members' open bills keep their own due dates, so a balance not yet due stays
            // 之後到期 on the student list (owedItems reads open_periods first). Same filter as a single row.
            $openPeriods = collect($ledgerIds)
                ->filter(fn ($id) => ($courseStatuses[$id]['source'] ?? null) === 'invoice' && ($courseStatuses[$id]['status'] ?? null) !== 'review_required')
                ->flatMap(fn ($id) => $courseStatuses[$id]['periods'] ?? [])
                ->filter(fn ($p) => ($p['invoice_ids'] ?? []) !== [] && (int) ($p['outstanding'] ?? 0) > 0)
                ->map(fn ($p) => ['billing_period' => $p['billing_period'], 'outstanding' => (int) $p['outstanding'], 'due_date' => $p['due_date'] ?? null])
                ->values()->all();
            $isPaid = $billedOwed !== null ? $billedOwed <= 0 : $this->isFullyPaid((bool) $pkg->paid, $paidAmount, $charge);
            $pendingReportId = null;
            foreach ($pkgMemberIds as $mid) {
                if (isset($pendingReportMap[$mid])) {
                    $pendingReportId = $pendingReportMap[$mid];
                    break;
                }
            }

            $remaining = max(0, (int) ($pkg->remaining_sessions ?? 0));
            // #6001 review: the may-owe SQL only nominates a paid package; once the member ledgers are resolved, a package
            // that owes nothing and has no other reason to be listed (unpaid, <= 2 lessons, pending report) is dropped.
            // A member waiting for review (R8 待核對) keeps the row: its members have no single rows of their own.
            if ((bool) $pkg->paid && $remaining > 2 && $pendingReportId === null && !($billedOwed > 0)
                && collect($ledgerIds)->every(fn ($id) => ($courseStatuses[$id]['status'] ?? null) !== 'review_required')) {
                return null;
            }

            return [
                'id'                 => $anchorId,
                'package_id'         => (int) $pkg->id,
                'member_class_ids'   => $pkgMemberIds,
                'student_id'         => (int) $pkg->student_id,
                'student_name'       => $pkg->student->name ?? 'Unknown',
                'campus_id'          => (int) ($pkg->student->CampusID ?? $pkg->campus_id ?? 0),
                'subject'            => $pkg->name,
                'schedule_mode'      => 'count',
                'remaining_sessions' => $remaining,
                'sessions_purchased' => (int) ($pkg->total_sessions ?? 0),
                'paid'               => $isPaid,
                'alert_type'         => $isPaid ? 'low_sessions' : 'unpaid',
                'days_until_settlement' => null,
                'settlement_day'     => null,
                'due_date'           => null,
                'open_periods'       => $openPeriods,
                'paid_at'            => $pkg->paid_at ? substr((string) $pkg->paid_at, 0, 10) : null,
                'last_paid_at'       => ($pkg->paid_at ? substr((string) $pkg->paid_at, 0, 10) : null) ?? ($paidAtMap[$anchorId] ?? null),
                'charge'             => $charge,
                'estimated_amount'   => $charge,
                'charge_semantics'   => 'estimate_only',
                'payable_amount'     => $payable['payable_amount'],
                'payable_outstanding' => $payable['payable_outstanding'],
                'payable_status'     => $payable['payable_status'],
                'payable_source'     => $payable['payable_source'],
                'payable_invoice_id' => $payable['payable_invoice_id'],
                // #4011: the course that bill belongs to; 登記收款 posts it (the row id stays the anchor)
                'payable_class_id'   => $payableClassId,
                'billing_period'    => $payable['payable_billing_period'],
                'billing_period_start' => $payable['payable_period_start'] ?? null,
                'billing_period_end' => $payable['payable_period_end'] ?? null,
                'paid_amount'        => $paidAmount,
                // F7 S3b: one outstanding answer = the resolver's course-level value; no invoice => estimate.
                'outstanding'        => $billedOwed ?? ($isPaid ? 0 : max(0, $charge - $paidAmount)),
                'payment_status'     => $billedOwed === null
                    ? $this->computePackageCountPaymentStatus($pkg, $paidAmount, $charge, $pendingReportId !== null)
                    : ($pendingReportId !== null ? 'pending_report'
                        : ($billedOwed > 0 ? ($paidAmount > 0 ? 'partial' : 'unpaid')
                            : ((int) ($pkg->remaining_sessions ?? 0) <= 2 ? 'renew_needed' : 'paid'))),
                'latest_payment_report_id' => $pendingReportId,
                'has_newer_course'         => false,
                'newer_course_id'          => null,
                'newer_course_remaining'   => null,
                'newer_course_start_date'  => null,
            ];
        })->filter()->values();

        // #5721: why 改成不收 would be refused, from the waive endpoint's own checks (WaiveGate, batched over these rows).
        $waiveBlocks = (new \App\Services\Billing\WaiveGate())->refusals($pendingSettlementResults);

        // #5061 (Sentry PHP-LARAVEL-40): the rows below price each monthly course (resolve() / summarize()) from its
        // period lessons; read every monthly course's lessons once instead of once per row. Same rows, read in memory.
        $monthlyIds = $allResults->filter(fn ($c) => (string) ($c->ScheduleMode ?? '') === 'date')->keys()->all();
        $this->monthlyBilling->preloadSessions($monthlyIds);
        $this->invoiceAmounts->preloadSessions($monthlyIds);

        $rows = collect()
            ->merge(
                $countResults
                    ->filter(fn ($c) => !$countPkgMemberIds->contains($c->ID))
                    ->map(fn ($c) => $this->mapCountModeAlert($c, $subjectNameMap, $courseStatuses[(int) $c->ID] ?? null))->filter()
            )
            ->merge(
                // Exclude monthly-package members from individual date-mode alerts
                $dateResults->filter(fn ($c) => (!$monthlyPkgMemberIds->contains($c->ID)
                        || \App\Services\Billing\PackageMonthBill::isOf($openMonthlyInvoiceMap[(int) $c->ID]['invoice'] ?? new Invoice())) // #5866: its open package month bill is collected here
                    && !isset($closedMonthlyReminderIds[(int) $c->ID]))
                    ->map(fn ($c) => $this->mapMonthlyAlert(
                        $c,
                        $today,
                        $openMonthlyInvoiceMap[(int) $c->ID] ?? null,
                        $subjectNameMap,
                        $courseStatuses[(int) $c->ID] ?? null
                    ))->filter()
            )
            ->merge(
                // #4011 review: a stopped package member's invoice balance is already in its package row; never a second row for
                // the same debt. Only what the row counts: a review_required amount or an unbilled estimate keeps its own row.
                $pendingSettlementResults->reject(fn ($c) => $countPkgMemberIds->contains($c->ID)
                    && ($courseStatuses[(int) $c->ID]['status'] ?? null) !== 'review_required'
                    && $this->courseOutstanding($courseStatuses[(int) $c->ID] ?? null) !== null)
                    ->map(fn ($c) => $this->mapPendingSettlementAlert($c, $subjectNameMap))
            )
            ->map(function ($row) use ($paidAtMap, $paymentHistoryMap, $allResults, $invoiceAggMap, $pendingReportMap, $newerCourseMap, $today, $openMonthlyInvoiceMap, $payableMap, $stoppedStatuses, $courseStatuses, $waiveBlocks) {
                $classId = (int) $row['id'];
                $sc = $allResults->get($classId);
                $directPaidAt = ($sc && $sc->PayDate) ? substr($sc->PayDate, 0, 10) : null;
                $invoicePaidAt = $paidAtMap[$classId] ?? null;

                $openInvoice = $openMonthlyInvoiceMap[$classId] ?? null;
                $invoiceProjection = $openInvoice && isset($openInvoice['invoice'])
                    ? $this->invoiceAmounts->resolve($openInvoice['invoice'], $sc)
                    : null;
                $charge = $sc && ($sc->ScheduleMode ?? 'count') === 'date'
                    ? ($invoiceProjection
                        ? (int) $invoiceProjection['total_amount']
                        : (int) $this->monthlyBilling->summarize($sc, $today)['charge'])
                    : $this->countModeCharge($sc);
                $invoiceAgg = $invoiceAggMap[$classId] ?? null;
                $payable = $payableMap[$classId] ?? $this->payableResolver->unbilled();
                // ARCH2: what is paid / what status = the Verdict (invoices + Payment rows), not the stored PaidAmount sum.
                $verdict = $courseStatuses[$classId] ?? null;
                $paidAmount = ($verdict['source'] ?? null) === 'invoice'
                    ? (int) $verdict['applied']
                    : ($invoiceAgg ? (int) $invoiceAgg['paid_amount'] : 0);
                $rawPaid = (int) ($sc->Paid ?? 0) === 1;
                $scIsPaid = $this->isFullyPaid($rawPaid || ($sc ? $sc->isEffectivelyPaid() : false), $paidAmount, $charge);
                // F7 S3b: one outstanding answer = the resolver's course-level value; no invoice => estimate.
                $outstanding = $this->courseOutstanding($courseStatuses[$classId] ?? null) ?? ($scIsPaid ? 0 : max(0, $charge - $paidAmount));

                $pendingReportId = $pendingReportMap[$classId] ?? null;

                $paymentStatus = ContractMoneyState::alertStatus($sc, $paidAmount, $charge, $pendingReportId !== null, $verdict['status'] ?? null);
                $amountPendingConfirmation = false;
                $reviewReasons = [];
                if ($row['alert_type'] === 'pending_reconciliation') {
                    // F7 S3a: stopped + still owing per the invoices. Every amount the UI reads comes from the
                    // resolver's cumulative totals (never the single-invoice payable or the contract price).
                    $stopped = $stoppedStatuses[$classId];
                    $charge = (int) $stopped['payable_total'];
                    $paidAmount = (int) $stopped['applied'];
                    $outstanding = (int) $stopped['outstanding'];
                    $payable = array_merge($payable, [
                        'payable_amount' => $charge,
                        'payable_outstanding' => $outstanding,
                        'payable_invoice_id' => $stopped['current_invoice_id'],
                    ]);
                    $paymentStatus = $pendingReportId !== null ? 'pending_report' : 'pending_reconciliation';
                    // Founder D2 (in-app #394): a review_required bill stays findable, but its amount is still to be
                    // confirmed. Its own status keeps it out of every confirmed-unpaid count and total. The amount is
                    // the resolver's `outstanding`, the same field 已結清 → 待核對 (AccountingController::settledCourses) shows.
                    if ($sc instanceof StudentClass && BillingPayableResolver::isAmountPendingConfirmation($sc, $stopped)) {
                        $amountPendingConfirmation = true;
                        // Read-only: why the amount is still to be confirmed (the resolver's own codes), so the list can say it
                        // and what to do instead of a bare 需核對. No condition of the list changes.
                        $reviewReasons = array_values((array) ($stopped['review_reasons'] ?? []));
                        // A pending parent report stays confirmable (確認入帳 / 待核對入帳); the amount is still unconfirmed.
                        $paymentStatus = $pendingReportId !== null ? 'pending_report' : 'amount_review';
                    }
                }

                $newerInfo = $newerCourseMap[$classId] ?? null;
                // in-app #495: the status stays (it drives the old contract's 結案 action, Codex P2 on #4887);
                // renewed_by_newer_course below tells the list not to count it as 需續課.

                // #1100 (FD-3): leave-cascade extension of this (A) course's EndDate must
                // never silently shift a pre-purchased (B) course's StartDate — surface an
                // explicit, director-facing overlap flag instead. Read-only: no date is
                // changed here, and no session/billing row is touched.
                $currentEndDate = $sc && $sc->EndDate ? substr((string) $sc->EndDate, 0, 10) : null;
                $newerCourseOverlap = $newerInfo
                    && !empty($newerInfo['overlap_start_date'])
                    && $currentEndDate !== null
                    && $currentEndDate >= $newerInfo['overlap_start_date'];

                return $row + [
                    'closed_reason'            => $sc?->getAttribute('closed_reason'),
                    'paid_at'                  => $directPaidAt,
                    // #4123: only a receipt still standing on the net Payment ledger gives 最近繳費. The legacy PayDate
                    // is a fallback only for contracts with no Payment history at all (any row, void/reversed included).
                    'last_paid_at'             => $invoicePaidAt ?? (isset($paymentHistoryMap[$classId]) ? null : $directPaidAt),
                    'charge'                   => $charge,
                    'estimated_amount'         => $charge,
                    'charge_semantics'         => 'estimate_only',
                    'payable_amount'           => $payable['payable_amount'],
                    'payable_outstanding'      => $payable['payable_outstanding'],
                    'payable_status'           => $payable['payable_status'],
                    // A bill estimate can be positive even when the stored count fee is unconfirmed.
                    'can_record_unbilled_count' => $sc instanceof StudentClass
                        && ($sc->ScheduleMode ?? 'count') === 'count'
                        && ! $sc->isPartOfPackage()
                        && (int) ($sc->Stop ?? 0) === 0
                        && ($verdict['status'] ?? null) === 'unbilled'
                        && $payable['payable_status'] === 'unbilled'
                        && $paymentStatus === 'unpaid',
                    'payable_source'           => $payable['payable_source'],
                    'payable_invoice_id'       => $payable['payable_invoice_id'],
                    'billing_period'           => $payable['payable_billing_period'],
                    'billing_period_start'     => $payable['payable_period_start'] ?? null,
                    'billing_period_end'       => $payable['payable_period_end'] ?? null,
                    'payable_amount_source'    => $payable['payable_amount_source'],
                    'paid_amount'              => $paidAmount,
                    'outstanding'              => $outstanding,
                    // Every period that still owes (not just the one bill `payable_*` describes): the student list sums these.
                    'open_periods'             => ($courseStatuses[$classId]['source'] ?? null) === 'invoice'
                        ? collect($courseStatuses[$classId]['periods'])
                            ->filter(fn ($p) => ($p['invoice_ids'] ?? []) !== [] && (int) ($p['outstanding'] ?? 0) > 0)
                            ->map(fn ($p) => ['billing_period' => $p['billing_period'], 'outstanding' => (int) $p['outstanding'], 'due_date' => $p['due_date'] ?? null])
                            ->values()->all()
                        : [],
                    'payment_status'           => $paymentStatus,
                    // Set on every stopped-and-owing row (a pending_report row is not offered 改成不收, but would be refused the same way).
                    'waive_block'              => $row['alert_type'] === 'pending_reconciliation' ? ($waiveBlocks[$classId] ?? null) : null,
                    'amount_pending_confirmation' => $amountPendingConfirmation,
                    'review_reasons' => $reviewReasons,
                    'pending_confirmation_amount' => $amountPendingConfirmation ? $outstanding : 0,
                    'latest_payment_report_id' => $pendingReportId,
                    'has_newer_course'         => $newerInfo !== null,
                    'renewed_by_newer_course'  => (bool) ($newerInfo['renewed'] ?? false),
                    'newer_course_id'          => $newerInfo['newer_id'] ?? null,
                    'newer_course_remaining'   => $newerInfo['remaining'] ?? null,
                    'newer_course_start_date'  => $newerInfo['start_date'] ?? null,
                    'newer_course_overlap_start_date' => $newerCourseOverlap ? $newerInfo['overlap_start_date'] : null,
                    'current_course_end_date'  => $currentEndDate,
                    'newer_course_overlap'     => $newerCourseOverlap,
                    'invoice_stored_amount'    => $invoiceProjection['stored_total_amount'] ?? null,
                    'invoice_computed_amount'  => $invoiceProjection['computed_total_amount'] ?? null,
                    'invoice_amount_source'    => $invoiceProjection['amount_source'] ?? null,
                    'invoice_amount_discrepancy' => $invoiceProjection['amount_discrepancy'] ?? false,
                    'invoice_period_sessions' => $invoiceProjection['period_sessions'] ?? null,
                    'course_start_date'         => $sc?->StartDate ? substr((string) $sc->StartDate, 0, 10) : null,
                    'course_end_date'           => $sc?->EndDate ? substr((string) $sc->EndDate, 0, 10) : null,
                ];
            })
            ->filter(fn ($row) => ($row['charge'] ?? 0) > 0)
            ->values();
        $this->monthlyBilling->forgetPreloadedSessions();
        $this->invoiceAmounts->forgetPreloadedSessions();

        $rows = $this->suppressRenewedLowSessionAlerts($rows);

        // Merge package-level alerts after individual rows are normalized.
        $rows = $rows->merge($countPkgAlerts)->merge($monthlyPkgAlerts)->values();

        // #3942: the 收據 entry opens a confirmed report. A confirmed partial payment keeps the bill `partial` but already has
        // a receipt, so the row carries the confirmed report of ITS CURRENT BILL, never an older term's receipt.
        // A report filed without InvoiceID but linked to a Payment on the bill (receipt_without_invoice) counts for that bill.
        $billOf = DB::raw('COALESCE(pr.InvoiceID, p.InvoiceID)');
        // #4011: a package row looks for the newest confirmed report across every member's current bill.
        $billsOfRow = fn (array $row) => isset($row['package_id'])
            ? collect($row['member_class_ids'] ?? [])->map(fn ($id) => $payableMap[(int) $id]['payable_invoice_id'] ?? null)->push($row['payable_invoice_id'] ?? null)->filter()->unique()->values()->all()
            : array_filter([$row['payable_invoice_id'] ?? null]);
        $receiptByInvoice = DB::table('payment_reports as pr')->leftJoin('Payment as p', 'p.id', '=', 'pr.payment_id')->where('pr.status', 'confirmed')
            ->whereIn($billOf, $rows->flatMap($billsOfRow)->unique()->values()->all())
            ->groupBy($billOf)->selectRaw('COALESCE(pr.InvoiceID, p.InvoiceID) AS bill_id, MAX(pr.id) AS report_id')->pluck('report_id', 'bill_id');
        $rows = $rows->map(function ($row) use ($receiptByInvoice, $billsOfRow) {
            $reportId = collect($billsOfRow($row))->map(fn ($id) => $receiptByInvoice[$id] ?? null)->filter()->max();

            return $row + ['has_confirmed_receipt' => $reportId !== null, 'receipt_report_id' => $reportId !== null ? (int) $reportId : null];
        })->values();

        return response()->json($this->markLegacyPaidFlagOnly($rows, $campusIds === [] ? null : array_map('intval', $campusIds)));
    }

    /**
     * #4114 (Founder Q3): a paid status (paid / renew_needed / monthly_due_soon) with no receipt standing on the contract or
     * its package rests on the legacy Paid / package `paid` flag alone. `payment_status` is unchanged, so the row is still
     * not owed and sends no reminder; `legacy_paid_flag_only` makes the list read 需核對 instead of 已收. Only a row whose
     * legacy flag is actually set qualifies (StudentClass.Paid=1 / its package paid, or the package row's own `paid`); package
     * evidence is read inside the caller's campuses only (#4174 review).
     *
     * @param int[]|null $campusIds null = super admin (every campus)
     */
    private function markLegacyPaidFlagOnly(\Illuminate\Support\Collection $rows, ?array $campusIds): \Illuminate\Support\Collection
    {
        $paidLike = fn (array $row) => in_array($row['payment_status'] ?? null, ['paid', 'renew_needed', 'monthly_due_soon'], true);
        $candidates = $rows->filter($paidLike);
        $isPackageRow = fn (array $row) => isset($row['package_id']);
        $packageFlag = CoursePackage::query()->whereIn('id', $candidates->filter($isPackageRow)->pluck('package_id')->map(fn ($id) => (int) $id)->all())
            // in-app #428: a trial package (create-multi-subject) that carries paid_at records its fee by that date alone.
            ->get(['id', 'paid', 'class_type', 'paid_at'])
            ->mapWithKeys(fn (CoursePackage $p) => [(int) $p->id => (bool) $p->paid && !$p->isTrialFeeRecordedByDate()])->all();
        $classFlag = StudentClass::query()->with(['coursePackage', 'student'])
            ->whereIn('ID', $candidates->reject($isPackageRow)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all())->get()
            // in-app #428: a trial that carries its payment date (no invoice by design) has no legacy flag to verify.
            ->mapWithKeys(fn (StudentClass $c) => [(int) $c->ID => $c->isEffectivelyPaid() && !$c->isTrialFeeRecordedByDate()])->all();
        $hasFlag = fn (array $row) => $isPackageRow($row)
            ? ($packageFlag[(int) $row['package_id']] ?? false)
            : ($classFlag[(int) ($row['id'] ?? 0)] ?? false);
        $flagged = $candidates->filter($hasFlag);
        // A package row asks about its package (the resolver reads only the owner's in-scope members), never about the raw
        // member_class_ids list, which is not campus-filtered.
        $evidence = $this->payableResolver->validPaymentEvidence(
            $flagged->reject($isPackageRow)->pluck('id')->filter()->all(),
            $flagged->filter($isPackageRow)->pluck('package_id')->filter()->all(),
            $campusIds,
        );

        return $rows->map(fn ($row) => $row + ['legacy_paid_flag_only' => $paidLike($row) && $hasFlag($row) && ($isPackageRow($row)
            ? !isset($evidence['packages'][(int) $row['package_id']])
            : !isset($evidence['classes'][(int) ($row['id'] ?? 0)]))])->values();
    }

    /** @param array<string, mixed>|null $verdict BillingPayableResolver course row; invoices that still owe beat the Paid flag (Founder Q2) */
    private function mapCountModeAlert(StudentClass $c, array $subjectNameMap = [], ?array $verdict = null): ?array
    {
        $remaining = max(0, (int) ($c->RemainingSessions ?? 0));
        $owesOnInvoices = ($verdict['source'] ?? null) === 'invoice' && in_array($verdict['status'] ?? null, ['unpaid', 'partial'], true);
        $isPaid = !$owesOnInvoices && ((int) ($c->Paid ?? 0) === 1 || $c->isEffectivelyPaid());
        $isUnpaid = !$isPaid;
        $isLowSessions = $remaining <= 2;

        if (!$isUnpaid && !$isLowSessions) {
            return null;
        }

        return [
            'id'                 => $c->ID,
            'student_id'         => (int) $c->StudentID,
            'student_name'       => $c->student->name ?? 'Unknown',
            'campus_id'          => (int) ($c->student->CampusID ?? 0),
            'subject'            => $this->subjectLabel($c, $subjectNameMap),
            'schedule_mode'      => 'count',
            'remaining_sessions' => $remaining,
            // in-app #554: the exact balance behind the rounded count above (30 minutes left of a 120-minute lesson
            // reads as 0 lessons). Display only: the list uses it to tell a finished course from a nearly finished one.
            'remaining_minutes'  => $c->RemainingMinutes === null ? null : max(0, (int) $c->RemainingMinutes),
            'sessions_purchased' => (int) ($c->SessionCount ?? 0),
            'paid'               => $isPaid,
            'alert_type'         => $isUnpaid ? 'unpaid' : 'low_sessions',
            'days_until_settlement' => null,
            'settlement_day'     => $c->settlement_day !== null ? (int) $c->settlement_day : null,
            'due_date'           => null,
        ];
    }

    private function mapPendingSettlementAlert(StudentClass $c, array $subjectNameMap = []): array
    {
        return [
            'id' => $c->getAttribute('ID'),
            'student_id' => (int) $c->getAttribute('StudentID'),
            'student_name' => $c->student->name ?? 'Unknown',
            'campus_id' => (int) ($c->student->CampusID ?? 0),
            'subject' => $this->subjectLabel($c, $subjectNameMap),
            'schedule_mode' => (string) (($c->ScheduleMode ?? 'count') === 'date' ? 'date' : 'count'),
            'remaining_sessions' => max(0, (int) ($c->RemainingSessions ?? 0)),
            'sessions_purchased' => (int) ($c->SessionCount ?? 0),
            'paid' => false,
            'alert_type' => 'pending_reconciliation',
            'days_until_settlement' => null,
            'settlement_day' => $c->getAttribute('settlement_day') ? (int) $c->getAttribute('settlement_day') : null,
            'due_date' => null,
        ];
    }

    private function packageCountModeCharge(CoursePackage $pkg): int
    {
        $sessions = max(0, (int) ($pkg->total_sessions ?? 0));
        $rate = (float) ($pkg->rate ?? 0);
        return (int) round($sessions * $rate);
    }

    /**
     * The contract's lesson count when price x lessons is exactly this amount, else null (#5379). The amount does not
     * always follow the count: a discount, an hourly contract cut from 8 to 6, an ended contract (#6071), a package.
     */
    private function lessonsPricedBy(StudentClass $course, int $amount): ?int
    {
        $lessons = (int) ($course->SessionCount ?? 0);
        if ($lessons <= 0 || $amount <= 0 || $course->isPartOfPackage()) {
            return null;
        }
        $hourly = strtolower(trim((string) ($course->rate_unit ?? 'session'))) === 'hour';
        $units = $hourly ? $lessons * max(30, (int) ($course->SessionDuration ?: 120)) / 60 : $lessons;
        // The planned duration is already precise. Never subtract a whole-hour rounding adjustment from it.
        $matches = (int) round((float) ($course->Rate ?? 0) * $units) === $amount
            || ($hourly && app(\App\Services\Billing\HourlyContractHours::class)->matchesLessonHours($course, $amount));

        return $matches ? $lessons : null;
    }

    /**
     * Founder Q3 (2026-10-11): a count-mode contract with no invoice owes StudentClass.Charge on every screen, the amount
     * ContractMoneyVerdict reports for it (this used to be Rate x sessions, #230). Where the two differ the director
     * confirms the contract. Two shapes keep the Rate x sessions figure, as an ESTIMATE only: a package member (its package
     * owns the amount; unchanged) and Charge = 0 beside a rate ("not filled in", the Verdict reads review_required), which
     * would otherwise drop out of the queue. The tuition slip never prices that second shape (see tuitionSlipData).
     */
    private function countModeCharge(StudentClass $course): int
    {
        $charge = max(0, (int) ($course->Charge ?? 0));
        $rate = (float) ($course->Rate ?? 0);
        $sessions = max(0, (int) ($course->SessionCount ?? 0));
        if (($charge > 0 && !$course->isPartOfPackage()) || $rate <= 0 || $sessions <= 0) {
            return $charge;
        }

        $rateUnit = strtolower(trim((string) ($course->rate_unit ?? 'session')));
        if ($rateUnit === 'hour') {
            $hours = (int) ($course->TotalHours ?? 0);
            if ($hours <= 0) {
                $duration = max(30, (int) ($course->SessionDuration ?? 120));
                $hours = (int) round(($sessions * $duration) / 60);
            }
            return max(0, (int) round($rate * $hours));
        }

        return max(0, (int) round($rate * $sessions));
    }

    private function computePackageCountPaymentStatus(CoursePackage $pkg, int $paidAmount, int $charge, bool $hasPendingReport): string
    {
        if ($hasPendingReport) {
            return 'pending_report';
        }
        $isPaid = $this->isFullyPaid((bool) $pkg->paid, $paidAmount, $charge);
        if (!$isPaid && $paidAmount > 0 && $charge > 0 && $paidAmount < $charge) {
            return 'partial';
        }
        if (!$isPaid) {
            return 'unpaid';
        }
        return (int) ($pkg->remaining_sessions ?? 0) <= 2 ? 'renew_needed' : 'paid';
    }

    /**
     * Every issued bill of the course is fully paid and no lesson is left without a bill. `review_required` counts
     * (in-app #605/#606) only under the same preconditions as the 已核對 button (`paymentReviewCheck`): no lesson outside
     * the bills and no month still in review; what is left is a remark such as "the bill's range starts after the
     * contract's start date", and asking for another bill there would double-charge. A month with lessons and no bill
     * stays listed. A legacy flag with no bill (source != invoice) never counts.
     */
    private function isInvoiceSettled(?array $verdict): bool
    {
        $status = $verdict['status'] ?? null;
        $reviewSettled = $status === 'review_required' && ($verdict['payable_total'] ?? 0) > 0
            && (int) ($verdict['uncovered_sessions'] ?? 1) === 0
            && !collect($verdict['periods'] ?? [])->contains(fn ($period) => ($period['status'] ?? null) === 'review_required');

        return ($status === 'paid' || $reviewSettled)
            && ($verdict['source'] ?? null) === 'invoice'
            && ($verdict['outstanding'] ?? null) === 0;
    }

    private function mapMonthlyAlert(StudentClass $c, Carbon $today, ?array $openInvoice = null, array $subjectNameMap = [], ?array $verdict = null): ?array
    {
        $settlementDay = (int) ($c->settlement_day ?? 0);
        if ($settlementDay < 1 || $settlementDay > 31) {
            return null;
        }

        if ($openInvoice !== null && !empty($openInvoice['due_date'])) {
            $invoiceDue = Carbon::parse($openInvoice['due_date'])->startOfDay();
            $daysUntilDue = (int) $today->copy()->startOfDay()->diffInDays($invoiceDue, false);
            if ($daysUntilDue > 5) {
                return null;
            }

            return $this->monthlyAlertRow($c, $invoiceDue, $daysUntilDue, $openInvoice, $subjectNameMap);
        }

        // #3873 item 2 (Founder Q2): Paid=1 never hides a bill the invoices + Payment rows say still owes.
        $billOwes = ($verdict['source'] ?? null) === 'invoice' && (int) ($verdict['outstanding'] ?? 0) > 0;
        $isPaid = !$billOwes && ((int) ($c->Paid ?? 0) === 1 || $c->isEffectivelyPaid());
        $thisDue = $this->settlementDateInMonth((int) $today->year, (int) $today->month, $settlementDay);

        if (!$isPaid) {
            if ($today->lte($thisDue)) {
                $daysLeft = (int) $today->copy()->startOfDay()->diffInDays($thisDue->copy()->startOfDay(), false);
                if ($daysLeft > 5) {
                    return null;
                }

                return $this->monthlyAlertRow($c, $thisDue, $daysLeft, null, $subjectNameMap);
            }
            $daysLate = (int) $thisDue->copy()->startOfDay()->diffInDays($today->copy()->startOfDay(), false);

            return $this->monthlyAlertRow($c, $thisDue, -$daysLate, null, $subjectNameMap);
        }

        // 已繳費：若尚未過「本月」繳費日，下一個截止日仍為本月；否則為下月同日（遇短月則取月底）
        if ($today->lte($thisDue)) {
            $daysLeft = (int) $today->copy()->startOfDay()->diffInDays($thisDue->copy()->startOfDay(), false);
            if ($daysLeft > 5) {
                return null;
            }

            return $this->monthlyAlertRow($c, $thisDue, $daysLeft, null, $subjectNameMap);
        }

        $nextMonth = $today->copy()->startOfMonth()->addMonthNoOverflow();
        $nextDue = $this->settlementDateInMonth((int) $nextMonth->year, (int) $nextMonth->month, $settlementDay);
        $daysLeft = (int) $today->copy()->startOfDay()->diffInDays($nextDue->copy()->startOfDay(), false);
        if ($daysLeft > 5) {
            return null;
        }

        return $this->monthlyAlertRow($c, $nextDue, $daysLeft, null, $subjectNameMap);
    }

    private function monthlyAlertRow(StudentClass $c, Carbon $dueDate, int $daysUntilSettlement, ?array $invoice = null, array $subjectNameMap = []): array
    {
        $isPaid = (int) ($c->Paid ?? 0) === 1 || $c->isEffectivelyPaid();

        $row = [
            'id'                 => $c->ID,
            'student_id'         => (int) $c->StudentID,
            'student_name'       => $c->student->name ?? 'Unknown',
            'campus_id'          => (int) ($c->student->CampusID ?? 0),
            'subject'            => $this->subjectLabel($c, $subjectNameMap),
            'schedule_mode'      => 'date',
            'remaining_sessions' => max(0, (int) ($c->RemainingSessions ?? 0)),
            'sessions_purchased' => (int) ($c->SessionCount ?? 0),
            'paid'               => $isPaid,
            'alert_type'         => 'monthly_due_soon',
            'days_until_settlement' => $daysUntilSettlement,
            'settlement_day'     => (int) ($c->settlement_day ?? 0),
            'due_date'           => $dueDate->toDateString(),
        ];

        if ($invoice !== null) {
            $row['invoice_id'] = (int) $invoice['id'];
            $row['billing_period'] = $invoice['billing_period'] ?? null;
            $row['invoice_status'] = $invoice['status'] ?? null;
        }

        return $row;
    }

    private function settlementDateInMonth(int $year, int $month, int $settlementDay): Carbon
    {
        $dim = Carbon::createFromDate($year, $month, 1)->daysInMonth;
        $d = max(1, min($settlementDay, $dim));

        return Carbon::createFromDate($year, $month, $d)->startOfDay();
    }

    private function openInvoiceByStudentClassIds(array $studentClassIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $studentClassIds)));
        if (empty($ids)) {
            return [];
        }

        $rows = Invoice::with(['items', 'payments' => function ($query) {
                $query->select(['id', 'InvoiceID', 'Amount', 'Method']);
            }])
            ->whereIn('StudentClassID', $ids)
            ->whereIn('Status', ['unpaid', 'partial'])
            ->orderBy('DueDate')
            ->orderBy('id')
            ->get(['id', 'StudentClassID', 'DueDate', 'billing_period', 'billing_snapshot', 'IssueDate', 'TotalAmount', 'Status']);

        $map = [];
        foreach ($rows as $invoice) {
            $classId = (int) $invoice->StudentClassID;
            // #5866: an open package month bill is the one the list must show for its header member, even when the member also
            // has an open bill of its own that sorts first (earlier or no due date); otherwise the package bill is listed nowhere.
            if (isset($map[$classId]) && \App\Services\Billing\PackageMonthBill::isOf($invoice) && !\App\Services\Billing\PackageMonthBill::isOf($map[$classId]['invoice'])) {
                unset($map[$classId]);
            }
            if (isset($map[$classId])) {
                continue;
            }
            $map[$classId] = [
                'id' => (int) $invoice->id,
                'due_date' => $invoice->DueDate ? substr((string) $invoice->DueDate, 0, 10) : null,
                'billing_period' => $invoice->billing_period,
                'status' => $invoice->Status,
                'invoice' => $invoice,
            ];
        }

        return $map;
    }

    /**
     * Build a minimal fake StudentClass object to drive mapMonthlyAlert for a CoursePackage.
     * Only settlement_day, Paid, ID, and student (for campus_id) are needed by mapMonthlyAlert.
     */
    private function makeFakeSCForPackage(\App\Models\CoursePackage $pkg, ?bool $paid = null): StudentClass
    {
        $sc = new StudentClass();
        $sc->ID = null;
        $sc->StudentID = $pkg->student_id;
        $sc->settlement_day = $pkg->settlement_day;
        $sc->Paid = ($paid ?? (bool) $pkg->paid) ? 1 : 0;
        $sc->Charge = 0;
        $sc->ScheduleMode = 'date';
        $sc->student = $pkg->student;

        return $sc;
    }

    /**
     * GET /api/v1/alerts/tuition-slip/{studentClassId}
     * Returns slip-ready DTO from StudentClass (no Invoice required).
     * Only allowed for Paid != 1 (unpaid).
     */
    /**
     * #6573 (Founder 2026-12-24): the send button is on every slip. A course whose bill exists is sent from that bill.
     * With no bill, only a confirmed amount is asked for: a count contract outside any package, at its own stored fee.
     * Every other shape (package member, monthly month with no bill, estimate) is still an estimate and sends nothing.
     */
    public function sendTuitionSlip(Request $request, int $studentClassId)
    {
        $request->validate(['image' => 'sometimes|file|mimes:jpeg,png|max:1024', 'snapshot' => 'required|string|max:64']);
        $response = $this->tuitionSlipData($request, $studentClassId); // authorizes first; refuses what has no slip at all
        if ($response->getStatusCode() !== 200) {
            return $response;
        }
        $slip = $response->getData(true);
        if ($request->input('snapshot') !== ($slip['send_snapshot'] ?? null)) {
            return BillingController::slipChanged();
        }
        // A course that has a bill is sent as that bill, from that bill's own slip: one payload for the picture, the
        // check and the text. The dialog loads it when it sees this answer.
        if ((int) ($slip['payable_invoice_id'] ?? 0) > 0) {
            return BillingController::slipChanged();
        }
        $amount = self::slipShownAmount($slip);
        $billing = app(BillingController::class);
        $sc = StudentClass::with('student')->findOrFail($studentClassId);
        $status = $this->payableResolver->courseStatusesByStudentClassIds([$studentClassId], [$sc])[$studentClassId]['status'] ?? null;
        if (!self::isConfirmedContractFee($sc, $status, $amount)) {
            return response()->json(['message' => '這張繳費單的金額還是預估，沒有傳送。請先到帳務中心核對正式帳單。', 'code' => 'slip_not_confirmed'], 422);
        }
        $tuition = BillingController::slipTuitionLines($slip, [['description' => $slip['subject'], 'amount' => $amount]]);
        $lines = ['親愛的家長您好，', '', "{$slip['student_name']} 同學的繳費單：", ...$tuition, '待繳金額：NT$ ' . number_format($amount)];
        array_push($lines, ...BillingController::slipClosingLines($slip));

        return $billing->pushSlipToParents($request, (int) $sc->student->id, (int) $sc->student->CampusID, implode("\n", $lines), 'student_class', $studentClassId,
            [BillingController::courseDebtKey($studentClassId, $amount)]);
    }

    /** #6814: the preview and the final recheck must agree on which unbilled fees are confirmed. */
    private static function isConfirmedContractFee(StudentClass $course, ?string $status, int $shown): bool
    {
        return $status === 'unbilled' && $shown > 0 && $course->currentContractCharge() === $shown;
    }

    /** The amount the slip picture shows (billingDocumentView.js paymentSlipView). */
    private static function slipShownAmount(array $slip): int
    {
        return ($slip['payable_status'] ?? null) === 'invoiced' && ($slip['payable_amount'] ?? null) !== null
            ? (int) ($slip['payable_outstanding'] ?? $slip['payable_amount'])
            : (int) ($slip['estimated_amount'] ?? 0);
    }

    public function tuitionSlipData(Request $request, int $studentClassId)
    {
        // Authorize first: a missing record, a record without a student and another campus's record all answer the same
        // bare 403, before any money is read (no status, amount or name can leak through a different error).
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? null : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        $sc = StudentClass::with(['student', 'coursePackage'])->find($studentClassId);
        $student = $sc?->student;
        if (!$sc instanceof StudentClass || !$student || ($campusIds !== null && !in_array((int) $student->CampusID, $campusIds, true))) {
            abort(403);
        }

        // A confirmed waiver leaves historical amounts intact; it is never a new request for payment (#551).
        if ((string) $sc->getAttribute('closed_reason') === 'waived') {
            return response()->json(['message' => '此課程已確認不收，不需要繳費單'], 422);
        }

        // ARCH2: a slip exists only while the Verdict says the contract owes. Paid=1 beside an unpaid invoice still gets
        // its slip (the money is owed); Payment rows that settle a Paid=0 contract refuse it. No Verdict answer
        // (review_required) keeps the legacy flag test.
        $verdict = $this->payableResolver->courseStatusesByStudentClassIds([$studentClassId], [$sc])[$studentClassId] ?? [];
        $settlement = $verdict['status'] ?? null;
        // Founder D2 (#4121 review): an issued bill whose amount is still to be confirmed never reaches a parent.
        if (BillingPayableResolver::isAmountPendingConfirmation($sc, $verdict)) {
            return response()->json(['message' => '金額待確認，請先確認應收金額'], 422);
        }
        if ($settlement === 'free') {
            return response()->json(['message' => '這門課是免費課程，不需要繳費單'], 422);
        }
        // Founder 2026-12-06: no payment slip for an estimate bill; the formal one is issued after the month's lessons are counted.
        if ($settlement === 'estimate') {
            return response()->json(['message' => '這是預估學費，月底依實際上課結算後才會開繳費單', 'code' => 'estimate_bill_not_collectible'], 422);
        }
        if ($settlement === 'month_open') { // Founder 2026-12-19 (#680): settled at month end
            return response()->json(['message' => '這個月還沒結束，月底照實際上課堂數結算後才能開繳費單', 'code' => 'month_not_ended'], 422);
        }
        // Founder 2026-10-14: a count-mode contract whose Charge is empty ("not filled in") is never priced from Rate on a slip
        // a parent can download; the queue row keeps its estimate until a director fills in the Charge.
        if ($settlement === 'review_required' && ($sc->ScheduleMode ?? 'count') === 'count' && !$sc->isPartOfPackage()
            && (int) ($sc->getAttribute('Charge') ?? 0) <= 0) {
            return response()->json(['message' => '金額待確認，請先確認應收金額'], 422);
        }
        $settled = in_array($settlement, ['unpaid', 'partial', 'unbilled'], true)
            ? false
            : ($settlement === 'paid' || (int) ($sc->getAttribute('Paid') ?? 0) === 1 || $sc->isEffectivelyPaid());
        if ($settled) {
            return response()->json(['message' => '此課程已繳費，不需產生繳費單'], 422);
        }

        $campus = Campus::find((int) $student->CampusID);
        $subject = $this->subjectLabel($sc);
        // The course's own count, from the row authorized above; null = not known, and the slip then prints no count.
        $remaining = $sc->RemainingSessions === null ? null : max(0, (int) $sc->RemainingSessions);
        $mode = $sc->ScheduleMode ?? 'count';
        // The heading and the dates of a shared count slip must use the same eligible courses.
        // Do not expand a stale package link or turn a historical course into a current package slip.
        $slipCourseIds = [(int) $sc->getKey()];
        $package = $sc->coursePackage;
        if ($mode === 'count' && $sc->isPartOfPackage() && $package && $package->enabled && !$package->stop
            && $package->billing_mode === CoursePackage::BILLING_MODE_SESSION
            && (int) $package->student_id === (int) $sc->StudentID && (int) $sc->Stop === 0
            && (int) $package->campus_id === (int) $student->CampusID) {
            $members = StudentClass::query()->where('PackageID', $package->id)->where('StudentID', $sc->StudentID)
                ->where('Stop', 0)->orderBy('ID')->get()
                ->filter(fn (StudentClass $m) => ($m->ScheduleMode ?? 'count') === 'count'
                    && strtolower(trim($m->ClassType ?? '')) !== 'tutoring');
            // With only the selected course, its own subject and dates are unchanged.
            if ($members->contains($sc)) {
                $slipCourseIds = $members->modelKeys();
                // #6612: the plan's slip says what the plan has left, from the package checked above. Never look the
                // balance up by course id again: a course moved meanwhile would bring another student's count.
                $remaining = app(SharedPackagePlanningService::class)->summarize($package)['remaining_sessions'];
                $subject = $members->map(fn (StudentClass $m) => $this->subjectLabel($m))->unique()->implode('、');
            }
        }
        $today = Carbon::today();
        $studentClassId = (int) $sc->getAttribute('ID');
        // The slip asks for the bill the queue shows (monthly = oldest owing period), so its period,
        // lessons and deadline come from that same bill, not the newest stored-open one.
        $payable = $this->payableResolver->byStudentClassIds([$studentClassId], [$sc])[$studentClassId]
            ?? $this->payableResolver->unbilled();
        if ($payable['payable_status'] === 'review_required') {
            return response()->json(['message' => '這門課已列在共用帳單，請在原帳單查看繳費單。', 'code' => 'course_on_shared_bill'], 422);
        }
        // With no owing bill, use the same uncovered month as the collection ledger (#432, #666).
        $unbilledPeriod = $mode === 'date' && (int) ($payable['payable_outstanding'] ?? 0) <= 0
            ? $this->monthlyBilling->unbilledPeriodFor($sc)
            : null;
        if ($unbilledPeriod !== null) {
            $payable = $this->payableResolver->unbilled();
        }
        $payablePeriod = (string) ($payable['payable_billing_period'] ?? '');
        // The payable bill itself (its item service range drives the lesson list); else the newest open one.
        $payableInvoice = $mode === 'date' && (int) ($payable['payable_invoice_id'] ?? 0) > 0
            ? Invoice::query()->where('StudentClassID', $studentClassId)->whereKey((int) $payable['payable_invoice_id'])->first()
            : null;
        $openInvoice = $mode === 'date'
            ? ($payableInvoice ?? Invoice::query()
                ->where('StudentClassID', $studentClassId)
                ->whereIn('Status', ['unpaid', 'partial'])
                ->orderByDesc('billing_period')
                ->orderByDesc('id')
                ->first())
            : null;
        // Only ignore a fallback bill if a new director payment would also skip it (#666).
        if ($unbilledPeriod !== null && $openInvoice !== null
            && app(RecordGate::class)->pickOpenInvoice($studentClassId, $sc, newEntry: true) === null) {
            $openInvoice = null;
        }
        $invoiceProjection = $payableInvoice
            ? $this->invoiceAmounts->resolve($payableInvoice->setRelation('studentClass', $sc), $sc)
            : null;
        $openBillingPeriod = $openInvoice
            ? $this->monthlyBilling->invoiceSlipBillingPeriod($openInvoice, $invoiceProjection['billing_period'] ?? $payablePeriod)
            : null;
        $billingPeriod = $mode === 'date'
            ? ($openBillingPeriod ?? $unbilledPeriod ?? $this->monthlyBilling->collectionPeriodFor($sc, $today))
            : null;
        $billing = $mode === 'date'
            ? $this->monthlyBilling->summarizePeriod($sc, $billingPeriod)
            : [
                // Same amount as the queue row and the Verdict (Founder Q3): the stored Charge.
                // #6071: an ended contract is asked for what the Verdict says it owes (lessons taught).
                'charge' => (int) $sc->Stop === 1 && $settlement === 'unbilled' ? (int) $verdict['payable_total'] : $this->countModeCharge($sc),
                'period_sessions' => null,
                'period_start' => null,
                'period_end' => null,
                'source' => 'stored_charge_count_mode',
            ];
        $wholeInvoiceTotal = $invoiceProjection !== null && !$invoiceProjection['repriceable'];
        if ($invoiceProjection !== null) {
            $payable['payable_amount'] = $invoiceProjection['total_amount'];
            $payable['payable_outstanding'] = $invoiceProjection['outstanding_amount'];
        }
        $charge = (int) $billing['charge'];
        // A multi-course bill is asked for at its stored total, not this course's own lessons (same as the queue and confirm).
        $multiCourseBill = $payableInvoice && $payableInvoice->items()->distinct()->count('StudentClassID') > 1;
        if ($multiCourseBill) {
            $charge = (int) $payable['payable_amount'];
        }
        // 單價 (Founder 2026-11-16), display only: this course's price over the dates the slip covers. A bill covers its
        // own service range (which can cross a month end), the same range the lesson list below uses; with no bill it
        // is the billing period. A bill for several courses is asked for at one total, so one course's price beside
        // it would mislead.
        [$priceFrom, $priceTo] = $openInvoice ? $this->monthlyBilling->serviceRangeForCourse($openInvoice, $studentClassId) : [null, null];
        // A fixed invoice total is a whole-cycle amount. The attendance list does not establish its priced quantity.
        $pricing = app(\App\Services\StudentClassPricingService::class);
        $breakdown = $mode === 'count' && !$multiCourseBill
            ? $pricing->slipBreakdown($sc, (int) ($payable['payable_amount'] ?? $charge)) : [];
        $unitPrice = $multiCourseBill || $wholeInvoiceTotal
            ? ['unit_price' => null, 'unit_price_unit' => 'session']
            : $pricing->slipUnitPrice(
                $sc,
                $invoiceProjection['period_start'] ?? $priceFrom ?? $billing['period_start'],
                $invoiceProjection['period_end'] ?? $priceTo ?? $billing['period_end'],
            );

        $dueDate = null;
        $daysUntilSettlement = null;

        $storedDue = $payableInvoice?->getAttribute('DueDate');
        if ($mode === 'date' && $storedDue) {
            // The payable bill's own deadline wins over today's settlement_day (Codex P1 r4254523790).
            $thisDue = Carbon::parse($storedDue)->startOfDay();
            $dueDate = $thisDue->toDateString();
            $daysUntilSettlement = $today->lte($thisDue) ? (int) $today->diffInDays($thisDue, false) : -(int) $thisDue->diffInDays($today, false);
        } elseif ($mode === 'date') {
            $sd = (int) ($sc->settlement_day ?? 0);
            if ($sd >= 1 && $sd <= 31) {
                // An older owing period is due on its own month's settlement day.
                $dueMonth = $billingPeriod !== null && $billingPeriod < $today->format('Y-m')
                    ? Carbon::createFromFormat('Y-m-d', $billingPeriod . '-01')
                    : $today;
                $thisDue = $this->settlementDateInMonth((int) $dueMonth->year, (int) $dueMonth->month, $sd);
                if ($today->lte($thisDue)) {
                    $dueDate = $thisDue->toDateString();
                    $daysUntilSettlement = (int) $today->diffInDays($thisDue, false);
                } else {
                    $dueDate = $thisDue->toDateString();
                    $daysUntilSettlement = -(int) $thisDue->diffInDays($today, false);
                }
            }
        }

        $authUser = $request->attributes->get('auth_user');
        Log::info('[TuitionSlip] generated', [
            'user_id' => $authUser?->id,
            'student_class_id' => $sc->ID,
            'student_id' => $student->id,
            'campus_id' => $student->CampusID,
        ]);

        $payload = [
            'student_class_id' => $sc->ID,
            'student_name'     => $student->name ?? '—',
            ...app(\App\Services\Line\ParentLinePush::class)->slipRecipients((int) $student->id, (int) $student->CampusID),
            'campus_name'      => $campus->name ?? '',
            'subject'          => $subject,
            'schedule_mode'    => $mode,
            // Planning metadata only: never cap dates or change payable amounts on a slip read (#548).
            'sessions_purchased' => (int) ($sc->SessionCount ?? 0),
            'charged_sessions' => $mode === 'count' && $settlement === 'unbilled' ? ($breakdown ? (int) $sc->SessionCount : $this->lessonsPricedBy($sc, $charge)) : null,
            ...$breakdown,
            ...$unitPrice,
            'package_id' => $sc->PackageID,
            'scheduling_policy' => (string) ($sc->scheduling_policy ?? 'auto_recurrence'),
            'deduction_basis' => $sc->deduction_basis,
            'remaining_sessions' => $remaining,
            'whole_invoice_total' => $wholeInvoiceTotal,
            'period_sessions' => $wholeInvoiceTotal ? null : ($invoiceProjection['period_sessions'] ?? $billing['period_sessions']),
            'billing_period_start' => ($wholeInvoiceTotal ? $priceFrom : null) ?? $billing['period_start'],
            'billing_period_end' => ($wholeInvoiceTotal ? $priceTo : null) ?? $billing['period_end'],
            'charge'           => $charge,
            'estimated_amount' => $charge,
            'charge_semantics' => 'estimate_only',
            'payable_amount'   => $payable['payable_amount'],
            'payable_outstanding' => $payable['payable_outstanding'],
            'payable_status'   => $payable['payable_status'],
            'payable_source'   => $payable['payable_source'],
            'payable_invoice_id' => $payable['payable_invoice_id'],
            'payable_billing_period' => $payable['payable_billing_period'],
            'billing_period'   => $billingPeriod,
            'due_date'         => $dueDate,
            'days_until_settlement' => $daysUntilSettlement,
            'note'             => $sc->Memo ?? '',
            'sessions' => match (true) {
                $invoiceProjection !== null => $this->monthlyBilling->invoiceCoveredSessions($payableInvoice, $invoiceProjection),
                $mode === 'date' => $this->monthlyBilling->slipSessionDetailsForPeriod($sc, $billingPeriod, $priceFrom, $priceTo),
                default => ClassSession::sessionsForPaymentSlip($slipCourseIds, $billing['period_start'], $billing['period_end']),
            },
        ] + FeeCharge::slipBlock((int) $student->id, (int) $student->CampusID, $billingPeriod); // #439: beside tuition, never in it

        if (empty($payload['payable_invoice_id']) && self::isConfirmedContractFee($sc, $settlement, self::slipShownAmount($payload))) {
            $payload['charge_semantics'] = 'contract_fee';
        }

        // #6573: the picture is drawn from this payload; a send must come back with the same snapshot.
        return response()->json($payload + ['send_snapshot' => BillingController::slipSnapshot($payload)]);
    }

    /**
     * Suppress low_sessions (續課提醒) for courses where the same student already
     * has a newer active course with the same subject and sufficient remaining
     * sessions — indicating a renewal has been created.
     */
    private function suppressRenewedLowSessionAlerts($rows)
    {
        $lowSessionIds = $rows->filter(fn ($r) => ($r['alert_type'] ?? '') === 'low_sessions')->pluck('id')->all();
        if (empty($lowSessionIds)) {
            return $rows;
        }

        $lowCourses = StudentClass::whereIn('ID', $lowSessionIds)->get(['ID', 'StudentID', 'SubjectID']);
        $renewedIds = [];

        // #5061 (Sentry PHP-LARAVEL-2A): one query for the page's student/subject pairs instead of one exists() per
        // course. Same rule: another course (not this one) of the same student and subject, Stop=0, RemainingSessions > 2.
        $pairKey = fn ($course) => (int) $course->StudentID . '|' . (int) $course->SubjectID;
        $activeByPair = [];
        StudentClass::whereIn('StudentID', $lowCourses->pluck('StudentID')->unique()->values())
            ->whereIn('SubjectID', $lowCourses->pluck('SubjectID')->unique()->values())
            ->where('Stop', 0)
            ->where('RemainingSessions', '>', 2)
            ->get(['ID', 'StudentID', 'SubjectID'])
            ->each(function ($candidate) use (&$activeByPair, $pairKey) {
                $activeByPair[$pairKey($candidate)][] = (int) $candidate->ID;
            });

        foreach ($lowCourses as $lc) {
            $others = array_diff($activeByPair[$pairKey($lc)] ?? [], [(int) $lc->ID]);
            if ($others !== []) {
                $renewedIds[$lc->ID] = true;
            }
        }

        if (empty($renewedIds)) {
            return $rows;
        }

        return $rows->filter(fn ($r) => !isset($renewedIds[$r['id']]))->values();
    }

    /**
     * @param  array<int, string>|null  $subjectNameMap  SubjectID => name, pre-batched by
     *                                                    subjectNameMapForCourses() to avoid
     *                                                    StudentClass::displaySubjectName()'s
     *                                                    per-row Subject/BaseData fallback
     *                                                    query (#984). Pass null (the single-
     *                                                    course call sites' default) to allow
     *                                                    the one-off per-row query; pass a map
     *                                                    (even an empty one, from the bulk
     *                                                    tuition() path) to force '課程' instead
     *                                                    of re-querying for an id the batch
     *                                                    lookup already tried and found nothing.
     */
    private function subjectLabel(StudentClass $c, ?array $subjectNameMap = null): string
    {
        $subject = $c->getAttribute('Subject');
        if ($subject !== null && $subject !== '') {
            return (string) $subject;
        }
        $id = (int) ($c->SubjectID ?? 0);
        if ($id <= 0) {
            return '課程';
        }
        if ($subjectNameMap === null) {
            return $c->displaySubjectName();
        }

        return $subjectNameMap[$id] ?? '課程';
    }

    /**
     * Batch-resolve subject display names for a set of courses in at most two
     * queries total, instead of StudentClass::displaySubjectName()'s per-row
     * Subject/BaseData fallback (#984 — was ~2 extra queries per unpaid course
     * whenever the StudentClass.Subject string column was empty).
     *
     * @param  \Illuminate\Support\Collection  $courses  Collection of StudentClass
     * @return array<int, string>  SubjectID => name
     */
    private function subjectNameMapForCourses(\Illuminate\Support\Collection $courses): array
    {
        $ids = $courses
            ->filter(fn ($c) => empty($c->getAttribute('Subject')))
            ->pluck('SubjectID')
            ->filter(fn ($id) => (int) $id > 0)
            ->unique()
            ->values()
            ->all();
        if (empty($ids)) {
            return [];
        }

        $fromSubject = DB::table('Subject')->whereIn('id', $ids)->pluck('Subject_Name', 'id')->all();
        $missing = array_diff($ids, array_keys($fromSubject));
        $fromBase = empty($missing)
            ? []
            : DB::table('BaseData')->where('Name', '課程')->whereIn('id', $missing)->pluck('Val', 'id')->all();

        return $fromSubject + $fromBase;
    }

    /** Course-level outstanding from the resolver; null (caller keeps its estimate) unless it is derived from invoices. */
    private function courseOutstanding(?array $status): ?int
    {
        return ($status['source'] ?? null) === 'invoice' ? (int) $status['outstanding'] : null;
    }

    /**
     * Thin delegate to StudentClass::isFullyPaid — single display-path truth (TD-083 B0).
     * Kept private on the controller so existing call sites stay local; do not
     * reimplement the predicate here.
     */
    private function isFullyPaid(bool $rawPaidFlag, int $paidAmount, int $charge): bool
    {
        return StudentClass::isFullyPaid($rawPaidFlag, $paidAmount, $charge);
    }

    /**
     * Batch-fetch the latest pending PaymentReport ID per StudentClass ID.
     *
     * @param  int[]  $studentClassIds
     * @return array<int, int>  keyed by StudentClassID => latest pending report id
     */
    public static function latestPendingReportByStudentClassIds(array $studentClassIds): array
    {
        if (empty($studentClassIds)) {
            return [];
        }

        $rows = DB::table('payment_reports')
            ->whereIn('StudentClassID', $studentClassIds)
            ->where('status', 'pending')
            ->select('StudentClassID', DB::raw('MAX(id) as latest_id'))
            ->groupBy('StudentClassID')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->StudentClassID] = (int) $row->latest_id;
        }

        return $map;
    }

    /**
     * Batch-detect newer same-subject courses for the given StudentClass IDs.
     * For each ID, finds another active (Stop=0) StudentClass with the same
     * StudentID + SubjectID but a higher ID.
     *
     * @param  int[]  $studentClassIds
     * @return array<int, array{newer_id: int, remaining: int, start_date: string|null, overlap_start_date: string|null, renewed: bool}>
     */
    public static function newerCourseByStudentClassIds(array $studentClassIds): array
    {
        if (empty($studentClassIds)) {
            return [];
        }

        $courses = StudentClass::whereIn('ID', $studentClassIds)->get(['ID', 'StudentID', 'SubjectID']);
        if ($courses->isEmpty()) {
            return [];
        }

        $pairs = $courses->map(fn ($c) => ['id' => $c->ID, 'sid' => $c->StudentID, 'sub' => $c->SubjectID]);

        $studentSubjectPairs = $pairs->map(fn ($p) => $p['sid'] . '-' . $p['sub'])->unique()->values();

        $candidates = StudentClass::where('Stop', 0)
            ->whereIn('StudentID', $pairs->pluck('sid')->unique())
            ->get(['ID', 'StudentID', 'SubjectID', 'RemainingSessions', 'StartDate', 'ClassType', 'Charge', 'Rate', 'ScheduleMode', 'RemainingMinutes']);
        $byKey = $candidates->groupBy(fn ($c) => $c->StudentID . '-' . $c->SubjectID);

        // Listed courses are candidates too (in-app #495). The nearest later course is the overlap
        // successor (#1100), so a third, newer course cannot hide it (Codex P2 on #4887).
        $map = [];
        foreach ($pairs as $p) {
            $later = ($byKey[$p['sid'] . '-' . $p['sub']] ?? collect())->filter(fn ($c) => $c->ID > $p['id'])->sortBy('ID');
            $newer = $later->first();
            if ($newer === null) {
                continue;
            }
            // in-app #601: a later 堂數制 contract with nothing left (a one-lesson add-on used the same day) is not a next
            // term this one can run into; the overlap check reads the nearest later contract that can still hold lessons.
            // An unset balance (import) or minutes left (actual-duration) still counts as "can hold lessons".
            $next = $later->first(fn ($c) => ($c->ScheduleMode ?? 'count') === 'date' || $c->RemainingSessions === null
                || (int) $c->RemainingSessions > 0 || (int) ($c->RemainingMinutes ?? 0) > 0);
            $map[$p['id']] = [
                'newer_id'   => (int) $newer->ID,
                'remaining'  => (int) ($newer->RemainingSessions ?? 0),
                'start_date' => $newer->StartDate ? substr($newer->StartDate, 0, 10) : null,
                'overlap_start_date' => $next?->StartDate ? substr($next->StartDate, 0, 10) : null,
                // Only a priced, non-tutoring course is a purchased renewal; free tutoring or a free trial is not (Codex P2s on #4887).
                'renewed'    => $later->contains(fn ($c) => strtolower(trim((string) ($c->ClassType ?? ''))) !== 'tutoring'
                    && ((float) ($c->Charge ?? 0) > 0 || (float) ($c->Rate ?? 0) > 0)),
            ];
        }

        return $map;
    }
}
