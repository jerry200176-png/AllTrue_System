<?php

namespace App\Services\Billing;

use App\Models\CoursePackage;
use App\Models\ExceptionWorkflow;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\StudentClass;
use App\Services\ActionInboxService;
use App\Services\BillingPayableResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * #6187 item 4: read-only nightly count of terminally closed courses (`Stop = 1`,
 * `closed_reason` in TERMINAL_CLOSED_REASONS) that still leak into any of the three
 * reminder surfaces (tuition collection alerts, package renewal reminders, director inbox).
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
        'waived',
        'refunded',
        'converted_trial',
    ];

    /** @var list<string> */
    private const REMINDER_NOTIFICATION_TYPES = ['tuition', 'low_sessions'];

    public function __construct(private BillingPayableResolver $payableResolver) {}

    /**
     * @return array{
     *   mismatch_count: int,
     *   unevaluated: int,
     *   truncated: bool,
     *   tuition_alerts: int,
     *   renewal_packages: int,
     *   director_inbox_notifications: int,
     *   director_inbox_cases: int,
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
            'tuition_alerts' => 0,
            'renewal_packages' => 0,
            'director_inbox_notifications' => 0,
            'director_inbox_cases' => 0,
            'scanned_courses' => 0,
        ];

        $this->countTuitionAlertLeaks($result, $rowCap, $chunk, $deadline);
        if (!$result['truncated']) {
            $this->countRenewalPackageLeaks($result, $rowCap, $chunk, $deadline);
        }
        if (!$result['truncated']) {
            $this->countDirectorInboxNotificationLeaks($result, $rowCap, $chunk, $deadline);
        }
        if (!$result['truncated']) {
            $this->countDirectorInboxCaseLeaks($result, $deadline);
        }

        $result['mismatch_count'] = $result['tuition_alerts']
            + $result['renewal_packages']
            + $result['director_inbox_notifications']
            + $result['director_inbox_cases'];

        return $result;
    }

    /**
     * Mirrors AlertController::tuition() pending-settlement inclusion on stopped rows:
     * waived courses are excluded by AlertController itself; any other terminally closed
     * non-tutoring course with an open balance or amount-pending-confirmation verdict leaks.
     *
     * @param  array<string, int|bool>  $result
     */
    private function countTuitionAlertLeaks(array &$result, int $rowCap, int $chunk, float $deadline): void
    {
        $nonWaivedTerminal = array_values(array_diff(self::TERMINAL_CLOSED_REASONS, ['waived']));

        StudentClass::query()
            ->where('Stop', 1)
            ->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring'])
            ->whereIn('closed_reason', $nonWaivedTerminal)
            ->orderByDesc('ID')
            ->chunk($chunk, function (Collection $courses) use (&$result, $rowCap, $deadline): bool {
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

                $unstartedPauses = StudentClass::unstartedPauseIds($ids);
                $candidates = $courses
                    ->reject(fn (StudentClass $c): bool => isset($unstartedPauses[(int) $c->ID]))
                    ->values();
                if ($candidates->isEmpty()) {
                    return !$result['truncated'];
                }

                $statuses = $this->payableResolver->courseStatusesByStudentClassIds(
                    $candidates->pluck('ID')->map(fn ($id) => (int) $id)->all(),
                    $candidates
                );

                foreach ($candidates as $course) {
                    $statusRow = $statuses[(int) $course->ID] ?? [];
                    $status = $statusRow['status'] ?? null;
                    if (in_array($status, ['free', 'estimate'], true)) {
                        continue;
                    }
                    $owes = in_array($status, ['unpaid', 'partial', 'unbilled'], true)
                        && (int) ($statusRow['outstanding'] ?? 0) > 0;
                    if ($owes || BillingPayableResolver::isAmountPendingConfirmation($course, $statusRow)) {
                        $result['tuition_alerts'] = (int) $result['tuition_alerts'] + 1;
                    }
                }

                return !$result['truncated'];
            });
    }

    /**
     * Active session packages (`stop = false`) matching AlertController::tuition()'s full selector
     * (unpaid, remaining <= 2, owner-matched non-tutoring member invoice satisfying Invoice::mayOweSql(),
     * or pending payment report) and retention check, whose owned member courses are all terminally closed.
     *
     * @param  array<string, int|bool>  $result
     */
    private function countRenewalPackageLeaks(array &$result, int $rowCap, int $chunk, float $deadline): void
    {
        $scanned = 0;

        $pendingReportClassIds = DB::table('payment_reports')
            ->where('status', 'pending')
            ->pluck('StudentClassID')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $pendingReportClassSet = array_flip($pendingReportClassIds);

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

        CoursePackage::query()
            ->where('billing_mode', CoursePackage::BILLING_MODE_SESSION)
            ->where('stop', false)
            ->where(function ($q) use ($pendingReportPkgIds): void {
                $q->where('paid', false)
                    ->orWhereNull('paid')
                    ->orWhere('remaining_sessions', '<=', 2)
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
            ->chunk($chunk, function (Collection $packages) use (&$result, &$scanned, $rowCap, $deadline, $pendingReportClassSet): bool {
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

                $courseStatuses = $this->payableResolver->courseStatusesByStudentClassIds(
                    array_values(array_unique($allMemberIds)),
                    $allMembers
                );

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
                    $remainingSessions = max(0, (int) ($pkg->remaining_sessions ?? 0));

                    // Mirror AlertController::tuition() retention check: a paid package above 2 remaining
                    // sessions stays in tuition alerts only if it still has a pending report, billed balance,
                    // or review_required member.
                    if ((bool) $pkg->paid && $remainingSessions > 2 && !$hasPendingReport && !($billedOwed > 0) && !$hasReviewRequired) {
                        continue;
                    }

                    $result['renewal_packages'] = (int) $result['renewal_packages'] + 1;
                }

                return !$result['truncated'];
            });
    }

    /**
     * Unresolved director-inbox notifications (`tuition` / `low_sessions`) referencing a
     * terminally closed StudentClass directly or via its Invoice.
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

                $terminalIds = StudentClass::query()
                    ->whereIn('ID', $allCourseIds)
                    ->where('Stop', 1)
                    ->whereIn('closed_reason', self::TERMINAL_CLOSED_REASONS)
                    ->pluck('ID')
                    ->map(fn ($id): int => (int) $id)
                    ->flip()
                    ->all();

                if ($terminalIds === []) {
                    return !$result['truncated'];
                }

                foreach ($notifications as $notification) {
                    $sourceId = (int) $notification->SourceID;
                    $courseId = $notification->SourceType === 'StudentClass'
                        ? $sourceId
                        : ($invoiceCourseMap[$sourceId] ?? 0);
                    if ($courseId > 0 && isset($terminalIds[$courseId])) {
                        $result['director_inbox_notifications'] = (int) $result['director_inbox_notifications'] + 1;
                    }
                }

                return !$result['truncated'];
            });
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
}
