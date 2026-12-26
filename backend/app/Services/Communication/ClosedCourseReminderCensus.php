<?php

namespace App\Services\Communication;

use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\StudentClass;
use App\Services\ActionInboxService;
use App\Services\BillingPayableResolver;
use App\Services\InvoiceAmountReconciliationService;
use App\Services\LessonBalance;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * #6187 item 4: read-only nightly count of terminally closed courses (`Stop = 1`,
 * `closed_reason` in TERMINAL_CLOSED_REASONS) that improperly remain on reminder
 * surfaces (renewal packages, director inbox notifications, open leave workflows).
 *
 * Per `docs/DIRECTOR_PAYMENT_ALERT_RULES.md` and `AlertController::tuition()` (F7 S3a),
 * non-waived closed courses that genuinely still owe money intentionally stay on
 * collection surfaces until paid or waived; those are reported separately under
 * `owed_closed_*` observation keys and do NOT inflate `mismatch_count`.
 *
 * Strictly bounded by `amount_parity.row_cap` / `amount_parity.time_limit_seconds` and
 * emits aggregate counts only (zero PII, zero writes).
 */
final class ClosedCourseReminderCensus
{
    /** @var list<string> */
    public const TERMINAL_CLOSED_REASONS = [
        'completed',
        'settled',
        'usage_settled',
        'waived',
        'refunded',
        'converted_trial',
    ];

    /** @var list<string> */
    private const REMINDER_NOTIFICATION_TYPES = ['tuition', 'low_sessions'];

    public function __construct(private BillingPayableResolver $payableResolver, private LessonBalance $lessons) {}

    /**
     * @return array{
     *   mismatch_count: int,
     *   unevaluated: int,
     *   truncated: bool,
     *   renewal_packages: int,
     *   director_inbox_notifications: int,
     *   director_inbox_cases: int,
     *   owed_closed_courses: int,
     *   owed_closed_packages: int,
     *   owed_closed_notifications: int,
     *   scanned_courses: int
     * }
     */
    public function run(): array
    {
        $rowCap = max(0, (int) config('amount_parity.row_cap', 2000));
        $chunk = max(1, (int) config('amount_parity.chunk', 200));
        $deadline = microtime(true) + max(0, (int) config('amount_parity.time_limit_seconds', 30));

        $result = [
            'mismatch_count' => 0,
            'unevaluated' => 0,
            'truncated' => false,
            'renewal_packages' => 0,
            'director_inbox_notifications' => 0,
            'director_inbox_cases' => 0,
            'owed_closed_courses' => 0,
            'owed_closed_packages' => 0,
            'owed_closed_notifications' => 0,
            'scanned_courses' => 0,
        ];

        $pendingReportClassSet = $this->pendingReportClassSet();
        $activeSessionPkgMemberSet = $this->countSessionPackageLeaks($result, $rowCap, $chunk, $deadline, $pendingReportClassSet);
        if (!$result['truncated']) {
            $this->countMonthlyPackageLeaks($result, $rowCap, $chunk, $deadline, $pendingReportClassSet);
        }
        if (!$result['truncated']) {
            $this->countDirectorInboxNotificationLeaks($result, $rowCap, $chunk, $deadline);
        }
        if (!$result['truncated']) {
            $this->countDirectorInboxCaseLeaks($result, $deadline);
        }
        if (!$result['truncated']) { // observation only: last, so a slow run still finishes the real checks
            $this->countOwedClosedCourses($result, $rowCap, $chunk, $deadline, $activeSessionPkgMemberSet);
        }

        $result['mismatch_count'] = $result['renewal_packages']
            + $result['director_inbox_notifications']
            + $result['director_inbox_cases'];

        return $result;
    }

    /** @return array<int, int> */
    private function pendingReportClassSet(): array
    {
        $ids = DB::table('payment_reports')
            ->where('status', 'pending')
            ->pluck('StudentClassID')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        return array_flip($ids);
    }

    /**
     * Active session packages (`stop = false`) matching AlertController::tuition()'s full selector
     * and retention check, whose owned member courses are all terminally closed.
     *
     * Packages whose members are all waived or have no legitimate debt leak as `renewal_packages`
     * (counted in `mismatch_count`). Packages kept open solely for legitimate non-waived debt or
     * pending payment reports are counted separately in `owed_closed_packages`.
     *
     * Returns the owned member StudentClass IDs of active selected session packages so
     * `countOwedClosedCourses()` mirrors AlertController.php:508-514 and never double-counts them.
     *
     * @param  array<string, int|bool>  $result
     * @param  array<int, int>  $pendingReportClassSet
     * @return array<int, true>
     */
    private function countSessionPackageLeaks(
        array &$result,
        int $rowCap,
        int $chunk,
        float $deadline,
        array $pendingReportClassSet,
    ): array {
        $scanned = 0;
        $activePkgMemberSet = [];

        $pendingReportClassIds = array_keys($pendingReportClassSet);
        $pendingReportPkgIds = $pendingReportClassIds === []
            ? []
            : StudentClass::query()
                ->whereIn('ID', $pendingReportClassIds)
                ->whereNotNull('PackageID')
                ->pluck('PackageID')
                ->filter()
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
        $lowPlanIds = $this->lowPlanIds($result, $chunk, $deadline);

        CoursePackage::query()
            ->where('billing_mode', CoursePackage::BILLING_MODE_SESSION)
            ->where('stop', false)
            ->where(function ($q) use ($pendingReportPkgIds, $lowPlanIds): void {
                $q->where('paid', false)
                    ->orWhereNull('paid')
                    ->orWhereIn('id', $lowPlanIds)
                    ->orWhereExists(fn ($inv) => $inv->select(DB::raw(1))->from('Invoice')
                        ->join('StudentClass as owe_sc', 'owe_sc.ID', '=', 'Invoice.StudentClassID')
                        ->whereColumn('owe_sc.PackageID', 'course_packages.id')
                        ->whereColumn('owe_sc.StudentID', 'course_packages.student_id')
                        ->whereRaw("LOWER(TRIM(COALESCE(owe_sc.ClassType, ''))) <> ?", ['tutoring'])
                        ->whereRaw(Invoice::mayOweSql()));
                if ($pendingReportPkgIds !== []) {
                    $q->orWhereIn('id', $pendingReportPkgIds);
                }
            })
            ->orderByDesc('id')
            ->chunk($chunk, function (Collection $packages) use (&$result, &$scanned, &$activePkgMemberSet, $rowCap, $deadline, $pendingReportClassSet): bool {
                if (microtime(true) >= $deadline) {
                    $result['truncated'] = true;

                    return false;
                }

                $remaining = $rowCap - $scanned;
                if ($remaining <= 0) {
                    $result['truncated'] = true;

                    return false;
                }
                if ($packages->count() > $remaining) {
                    $packages = $packages->take($remaining);
                    $result['truncated'] = true;
                }
                $scanned += $packages->count();

                $pkgIds = $packages->pluck('id')->map(fn ($id) => (int) $id)->all();
                $ownerByPkg = $packages->pluck('student_id', 'id')->map(fn ($sid) => (int) $sid);
                $membersByPkg = StudentClass::query()
                    ->whereIn('PackageID', $pkgIds)
                    ->get()
                    ->filter(fn (StudentClass $m): bool => (int) $m->StudentID === ($ownerByPkg[(int) $m->PackageID] ?? -1))
                    ->groupBy('PackageID');

                foreach ($membersByPkg as $members) {
                    foreach ($members as $member) {
                        $activePkgMemberSet[(int) $member->ID] = true;
                    }
                }

                $terminalPackages = [];
                $allMemberIds = [];
                $allMembers = collect();
                foreach ($packages as $pkg) {
                    $members = $membersByPkg->get($pkg->id, collect());
                    if ($members->isEmpty()) {
                        continue;
                    }
                    $allTerminal = $members->every(
                        fn (StudentClass $m): bool => (int) $m->Stop === 1
                            && in_array((string) ($m->closed_reason ?? ''), self::TERMINAL_CLOSED_REASONS, true)
                    );
                    if (!$allTerminal) {
                        continue;
                    }
                    $terminalPackages[] = [$pkg, $members];
                    foreach ($members as $member) {
                        $allMemberIds[] = (int) $member->ID;
                        $allMembers->push($member);
                    }
                }

                if ($terminalPackages === []) {
                    return !$result['truncated'];
                }

                $courseStatuses = $this->payableResolver->courseStatusesByStudentClassIds(
                    array_values(array_unique($allMemberIds)),
                    $allMembers
                );

                $balances = $this->lessons->forPlans(array_map(static fn (array $row): int => (int) $row[0]->id, $terminalPackages));
                foreach ($terminalPackages as [$pkg, $members]) {
                    $memberIds = $members->pluck('ID')->map(fn ($id): int => (int) $id)->all();
                    $hasPendingReport = false;
                    foreach ($memberIds as $mid) {
                        if (isset($pendingReportClassSet[$mid])) {
                            $hasPendingReport = true;
                            break;
                        }
                    }

                    $invoiceOutstanding = collect($memberIds)
                        ->map(function (int $id) use ($courseStatuses): ?int {
                            $status = $courseStatuses[$id] ?? null;
                            if (($status['status'] ?? null) === 'review_required') {
                                return null;
                            }

                            return ($status['source'] ?? null) === 'invoice' ? (int) ($status['outstanding'] ?? 0) : null;
                        })
                        ->filter(fn (?int $o): bool => $o !== null);
                    $billedOwed = $invoiceOutstanding->isNotEmpty() ? (int) $invoiceOutstanding->sum() : null;
                    $hasReviewRequired = collect($memberIds)
                        ->contains(fn (int $id): bool => ($courseStatuses[$id]['status'] ?? null) === 'review_required');
                    $remaining = $balances[(int) $pkg->id]['remaining'] ?? null; // null = not known, which is no sign of running out

                    // AlertController::tuition()'s retention check, on the plan's ledger; that list still reads the cached counter (#6612).
                    if ((bool) $pkg->paid && ($remaining === null || $remaining > 2) && !$hasPendingReport && !($billedOwed > 0) && !$hasReviewRequired) {
                        continue;
                    }

                    $nonWaivedMembers = $members->reject(fn (StudentClass $m): bool => (string) ($m->closed_reason ?? '') === 'waived');
                    $legitimatelyOwed = $nonWaivedMembers->isNotEmpty() && (
                        $hasPendingReport
                        || ($billedOwed !== null && $billedOwed > 0)
                        || $hasReviewRequired
                        || (!(bool) $pkg->paid && $nonWaivedMembers->contains(
                            fn (StudentClass $m): bool => $this->courseOwes($m, $courseStatuses[(int) $m->ID] ?? [])
                        ))
                    );

                    if ($legitimatelyOwed) {
                        $result['owed_closed_packages'] = (int) $result['owed_closed_packages'] + 1;
                    } else {
                        $result['renewal_packages'] = (int) $result['renewal_packages'] + 1;
                    }
                }

                return !$result['truncated'];
            });

        return $activePkgMemberSet;
    }

    /**
     * Paid active session packages with 2 lessons or fewer left; the unpaid ones are selected anyway.
     *
     * @param  array<string, int|bool>  $result
     * @return list<int>
     */
    private function lowPlanIds(array &$result, int $chunk, float $deadline): array
    {
        $low = [];
        CoursePackage::query()
            ->where('billing_mode', CoursePackage::BILLING_MODE_SESSION)
            ->where('stop', false)
            ->where('paid', true)
            ->select('id')
            ->chunkById($chunk, function (Collection $packages) use (&$low, &$result, $deadline): bool {
                if (microtime(true) >= $deadline) {
                    $result['truncated'] = true;

                    return false;
                }
                foreach ($this->lessons->forPlans($packages->pluck('id')->all()) as $id => $balance) {
                    if ($balance['remaining'] !== null && $balance['remaining'] <= 2) {
                        $low[] = $id;
                    }
                }

                return true;
            });

        return $low;
    }

    /**
     * Active monthly packages (`billing_mode = monthly`, `stop = false`) whose owned members
     * are all terminally closed and that AlertController::tuition() currently renders via
     * `mapMonthlyAlert()`.
     *
     * Paid packages still surfacing `monthly_due_soon`, or packages whose members are all
     * `waived`, are counted as `renewal_packages` leaks; unpaid packages with non-waived debt
     * are counted separately in `owed_closed_packages`.
     *
     * @param  array<string, int|bool>  $result
     * @param  array<int, int>  $pendingReportClassSet
     */
    private function countMonthlyPackageLeaks(
        array &$result,
        int $rowCap,
        int $chunk,
        float $deadline,
        array $pendingReportClassSet,
    ): void {
        $scanned = 0;
        $today = Carbon::today((string) config('app.timezone', 'Asia/Taipei'));

        CoursePackage::query()
            ->where('billing_mode', CoursePackage::BILLING_MODE_MONTHLY)
            ->where('stop', false)
            ->whereNotNull('settlement_day')
            ->whereBetween('settlement_day', [1, 31])
            ->orderByDesc('id')
            ->chunk($chunk, function (Collection $packages) use (&$result, &$scanned, $rowCap, $deadline, $today, $pendingReportClassSet): bool {
                if (microtime(true) >= $deadline) {
                    $result['truncated'] = true;

                    return false;
                }

                $remaining = $rowCap - $scanned;
                if ($remaining <= 0) {
                    $result['truncated'] = true;

                    return false;
                }
                if ($packages->count() > $remaining) {
                    $packages = $packages->take($remaining);
                    $result['truncated'] = true;
                }
                $scanned += $packages->count();

                $pkgIds = $packages->pluck('id')->map(fn ($id) => (int) $id)->all();
                $ownerByPkg = $packages->pluck('student_id', 'id')->map(fn ($sid) => (int) $sid);
                $membersByPkg = StudentClass::query()
                    ->whereIn('PackageID', $pkgIds)
                    ->get()
                    ->filter(fn (StudentClass $m): bool => (int) $m->StudentID === ($ownerByPkg[(int) $m->PackageID] ?? -1))
                    ->groupBy('PackageID');

                $terminalPackages = [];
                $allMemberIds = [];
                $allMembers = collect();
                foreach ($packages as $pkg) {
                    $members = $membersByPkg->get($pkg->id, collect());
                    if ($members->isEmpty()) {
                        continue;
                    }
                    $allTerminal = $members->every(
                        fn (StudentClass $m): bool => (int) $m->Stop === 1
                            && in_array((string) ($m->closed_reason ?? ''), self::TERMINAL_CLOSED_REASONS, true)
                    );
                    if (!$allTerminal) {
                        continue;
                    }
                    $terminalPackages[] = [$pkg, $members];
                    foreach ($members as $member) {
                        $allMemberIds[] = (int) $member->ID;
                        $allMembers->push($member);
                    }
                }

                if ($terminalPackages === []) {
                    return !$result['truncated'];
                }

                $memberVerdicts = $this->payableResolver->courseStatusesByStudentClassIds(
                    array_values(array_unique($allMemberIds)),
                    $allMembers
                );

                foreach ($terminalPackages as [$pkg, $members]) {
                    $statuses = $members
                        ->filter(fn (StudentClass $m): bool => isset($memberVerdicts[(int) $m->ID]))
                        ->map(fn (StudentClass $m) => $memberVerdicts[(int) $m->ID]['status'] ?? null);

                    // Mirror AlertController.php:279-281.
                    $pkgPaid = $statuses->contains(fn ($s): bool => in_array($s, ['unpaid', 'partial', 'unbilled'], true))
                        ? false
                        : ($statuses->isNotEmpty() && $statuses->every(fn ($s): bool => in_array($s, ['paid', 'free'], true))
                            ? true
                            : (bool) $pkg->paid);

                    if (!$this->isMonthlyAlertVisible($today, (int) $pkg->settlement_day, $pkgPaid)) {
                        continue;
                    }

                    $nonWaivedMembers = $members->reject(fn (StudentClass $m): bool => (string) ($m->closed_reason ?? '') === 'waived');
                    $hasNonWaivedDebt = $nonWaivedMembers->contains(function (StudentClass $m) use ($memberVerdicts, $pendingReportClassSet): bool {
                        return isset($pendingReportClassSet[(int) $m->ID])
                            || $this->courseOwes($m, $memberVerdicts[(int) $m->ID] ?? []);
                    });

                    if ($nonWaivedMembers->isNotEmpty() && $hasNonWaivedDebt) {
                        $result['owed_closed_packages'] = (int) $result['owed_closed_packages'] + 1;
                    } else {
                        $result['renewal_packages'] = (int) $result['renewal_packages'] + 1;
                    }
                }

                return !$result['truncated'];
            });
    }

    /**
     * Mirrors AlertController::mapMonthlyAlert() visibility window for a monthly package.
     */
    private function isMonthlyAlertVisible(Carbon $today, int $settlementDay, bool $isPaid): bool
    {
        if ($settlementDay < 1 || $settlementDay > 31) {
            return false;
        }

        $thisDue = $this->settlementDateInMonth((int) $today->year, (int) $today->month, $settlementDay);
        if (!$isPaid) {
            if ($today->lte($thisDue)) {
                return (int) $today->copy()->startOfDay()->diffInDays($thisDue->copy()->startOfDay(), false) <= 5;
            }

            return true;
        }

        if ($today->lte($thisDue)) {
            return (int) $today->copy()->startOfDay()->diffInDays($thisDue->copy()->startOfDay(), false) <= 5;
        }

        $nextMonth = $today->copy()->startOfMonth()->addMonthNoOverflow();
        $nextDue = $this->settlementDateInMonth((int) $nextMonth->year, (int) $nextMonth->month, $settlementDay);

        return (int) $today->copy()->startOfDay()->diffInDays($nextDue->copy()->startOfDay(), false) <= 5;
    }

    private function settlementDateInMonth(int $year, int $month, int $settlementDay): Carbon
    {
        $first = Carbon::create($year, $month, 1, 0, 0, 0, (string) config('app.timezone', 'Asia/Taipei'));
        $day = min($settlementDay, $first->daysInMonth);

        return $first->copy()->day($day);
    }

    /**
     * Separate observation count (NOT part of `mismatch_count`): non-waived terminally closed
     * non-tutoring courses that legitimately remain in AlertController::tuition() pending-settlement
     * because they still owe or need amount confirmation (F7 S3a).
     *
     * Mirrors AlertController.php:508-514: excludes session-package members whose invoice balance
     * is already represented by their active package row (unless status === 'review_required' or
     * unbilled estimate).
     *
     * @param  array<string, int|bool>  $result
     * @param  array<int, true>  $activeSessionPkgMemberSet
     */
    private function countOwedClosedCourses(
        array &$result,
        int $rowCap,
        int $chunk,
        float $deadline,
        array $activeSessionPkgMemberSet,
    ): void {
        $nonWaivedTerminal = array_values(array_diff(self::TERMINAL_CLOSED_REASONS, ['waived']));

        StudentClass::query()
            ->where('Stop', 1)
            ->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring'])
            ->whereIn('closed_reason', $nonWaivedTerminal)
            ->orderByDesc('ID')
            ->chunk($chunk, function (Collection $courses) use (&$result, $rowCap, $deadline, $activeSessionPkgMemberSet): bool {
                if (microtime(true) >= $deadline) {
                    $result['truncated'] = true;

                    return false;
                }

                $remaining = $rowCap - (int) $result['scanned_courses'];
                if ($remaining <= 0) {
                    $result['truncated'] = true;

                    return false;
                }
                if ($courses->count() > $remaining) {
                    $courses = $courses->take($remaining);
                    $result['truncated'] = true;
                }

                $result['scanned_courses'] = (int) $result['scanned_courses'] + $courses->count();
                $ids = $courses->pluck('ID')->map(fn ($id) => (int) $id)->all();
                if ($ids === []) {
                    return !$result['truncated'];
                }

                $statuses = $this->payableResolver->courseStatusesByStudentClassIds($ids, $courses);

                foreach ($courses as $course) {
                    $courseId = (int) $course->ID;
                    $statusRow = $statuses[$courseId] ?? [];
                    if (!$this->courseOwes($course, $statusRow)) {
                        continue;
                    }

                    // Mirror AlertController.php:508-514: a stopped session-package member whose
                    // invoice balance is already in its active package row does not get a second row.
                    $invoiceOutstanding = ($statusRow['source'] ?? null) === 'invoice'
                        ? (int) ($statusRow['outstanding'] ?? 0)
                        : null;
                    if (
                        isset($activeSessionPkgMemberSet[$courseId])
                        && ($statusRow['status'] ?? null) !== 'review_required'
                        && $invoiceOutstanding !== null
                    ) {
                        continue;
                    }

                    $result['owed_closed_courses'] = (int) $result['owed_closed_courses'] + 1;
                }

                return !$result['truncated'];
            });
    }

    /**
     * Unresolved director-inbox notifications (`tuition` / `low_sessions`) referencing a
     * terminally closed StudentClass directly or via its Invoice.
     *
     * - `low_sessions` on any terminally closed course is always a leak (`director_inbox_notifications`).
     * - `tuition` on a `waived` course, a bill already paid, a bill not yet due, or a course-level notice
     *   (the sync only makes those for open courses) is a leak (`director_inbox_notifications`).
     * - `tuition` on a bill of a non-waived course that is past due and still owes is counted separately in
     *   `owed_closed_notifications` (NOT `mismatch_count`).
     *
     * @param  array<string, int|bool>  $result
     */
    private function countDirectorInboxNotificationLeaks(array &$result, int $rowCap, int $chunk, float $deadline): void
    {
        $scanned = 0;

        Notification::query()
            ->whereNull('ResolvedAt')
            ->whereIn('Type', self::REMINDER_NOTIFICATION_TYPES)
            ->whereIn('SourceType', ['StudentClass', 'Invoice'])
            ->orderByDesc('id')
            ->chunk($chunk, function (Collection $notifications) use (&$result, &$scanned, $rowCap, $deadline): bool {
                if (microtime(true) >= $deadline) {
                    $result['truncated'] = true;

                    return false;
                }

                $remaining = $rowCap - $scanned;
                if ($remaining <= 0) {
                    $result['truncated'] = true;

                    return false;
                }
                if ($notifications->count() > $remaining) {
                    $notifications = $notifications->take($remaining);
                    $result['truncated'] = true;
                }
                $scanned += $notifications->count();

                $directCourseIds = $notifications
                    ->where('SourceType', 'StudentClass')
                    ->map(fn (Notification $n): int => (int) $n->SourceID)
                    ->filter(fn (int $id): bool => $id > 0)
                    ->unique()
                    ->values()
                    ->all();

                $invoiceIds = $notifications
                    ->where('SourceType', 'Invoice')
                    ->map(fn (Notification $n): int => (int) $n->SourceID)
                    ->filter(fn (int $id): bool => $id > 0)
                    ->unique()
                    ->values()
                    ->all();

                $invoiceCourseMap = $invoiceIds === []
                    ? []
                    : Invoice::query()
                        ->whereIn('id', $invoiceIds)
                        ->pluck('StudentClassID', 'id')
                        ->map(fn ($id): int => (int) $id)
                        ->all();

                $allCourseIds = array_values(array_unique(array_filter(array_merge(
                    $directCourseIds,
                    array_values($invoiceCourseMap)
                ), fn (int $id): bool => $id > 0)));

                if ($allCourseIds === []) {
                    return !$result['truncated'];
                }

                $terminalCourses = StudentClass::query()
                    ->whereIn('ID', $allCourseIds)
                    ->where('Stop', 1)
                    ->whereIn('closed_reason', self::TERMINAL_CLOSED_REASONS)
                    ->get()
                    ->keyBy('ID');

                if ($terminalCourses->isEmpty()) {
                    return !$result['truncated'];
                }

                // Judge the one bill, as NotificationSyncService::buildInvoiceOverdueNotifications does, not the whole course.
                $closedInvoiceIds = array_values(array_filter(
                    $invoiceIds,
                    fn (int $id): bool => $terminalCourses->has($invoiceCourseMap[$id] ?? 0)
                ));
                $overdueOwedInvoiceSet = $this->overdueOwedInvoiceSet($closedInvoiceIds);
                foreach ($notifications as $notification) {
                    $sourceId = (int) $notification->SourceID;
                    $courseId = $notification->SourceType === 'StudentClass'
                        ? $sourceId
                        : ($invoiceCourseMap[$sourceId] ?? 0);
                    /** @var StudentClass|null $course */
                    $course = $courseId > 0 ? $terminalCourses->get($courseId) : null;
                    if ($course === null) {
                        continue;
                    }

                    if ((string) $notification->Type === 'low_sessions') {
                        $result['director_inbox_notifications'] = (int) $result['director_inbox_notifications'] + 1;
                        continue;
                    }

                    // Type === 'tuition'
                    // A StudentClass tuition notice is only made for Stop=0 courses, so here it is always a leftover.
                    $isWaived = (string) ($course->closed_reason ?? '') === 'waived';
                    if (!$isWaived && $notification->SourceType === 'Invoice' && isset($overdueOwedInvoiceSet[$sourceId])) {
                        $result['owed_closed_notifications'] = (int) $result['owed_closed_notifications'] + 1;
                    } else {
                        $result['director_inbox_notifications'] = (int) $result['director_inbox_notifications'] + 1;
                    }
                }

                return !$result['truncated'];
            });
    }

    /** Bills the sync would still remind about today (unpaid/partial, past due, balance left). @return array<int, true> */
    private function overdueOwedInvoiceSet(array $invoiceIds): array
    {
        $onResolver = (bool) config('billing.paid_status_outbound_notifications', true);
        $amounts = app(InvoiceAmountReconciliationService::class);
        // With the resolver off the sync keeps every unpaid/partial overdue bill; mirror it.
        return $invoiceIds === [] ? [] : Invoice::query()->with($onResolver ? ['studentClass', 'payments'] : [])
            ->whereIn('id', $invoiceIds)->whereNotNull('DueDate')->whereIn('Status', ['unpaid', 'partial'])
            ->whereDate('DueDate', '<', now()->toDateString())->get()
            ->filter(fn (Invoice $i): bool => !$onResolver || (int) $amounts->resolve($i)['outstanding_amount'] > 0)
            ->mapWithKeys(fn (Invoice $i): array => [(int) $i->id => true])->all();
    }

    /**
     * Open director-inbox exception workflow cases (`student_leave`) still attached to a
     * terminally closed StudentClass.
     *
     * @param  array<string, int|bool>  $result
     */
    private function countDirectorInboxCaseLeaks(array &$result, float $deadline): void
    {
        if (microtime(true) >= $deadline) {
            $result['truncated'] = true;

            return;
        }

        $result['director_inbox_cases'] = (int) DB::table('exception_workflows as ew')
            ->join('StudentClass as sc', 'sc.ID', '=', 'ew.student_class_id')
            ->where('ew.type', 'student_leave')
            ->whereIn('ew.status', ActionInboxService::OPEN_CASE_STATUSES)
            ->where('sc.Stop', 1)
            ->whereIn('sc.closed_reason', self::TERMINAL_CLOSED_REASONS)
            ->count();
    }

    /**
     * Matches AlertController::tuition() pending-settlement inclusion predicate (F7 S3a + in-app #394).
     *
     * @param  array<string, mixed>  $statusRow
     */
    private function courseOwes(StudentClass $course, array $statusRow): bool
    {
        $status = $statusRow['status'] ?? null;
        if (in_array($status, ['free', 'estimate'], true)) {
            return false;
        }
        $owes = in_array($status, ['unpaid', 'partial', 'unbilled'], true)
            && (int) ($statusRow['outstanding'] ?? 0) > 0;

        return $owes || BillingPayableResolver::isAmountPendingConfirmation($course, $statusRow);
    }
}
