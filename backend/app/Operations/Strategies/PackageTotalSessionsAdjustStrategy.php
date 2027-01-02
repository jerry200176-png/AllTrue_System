<?php

// ABOUTME: Managed operation that lowers a lesson-count package's total through PackageTotalSessionsService, the rule the edit screen uses.
// ABOUTME: Checks the campus, the reviewed cancel list and the billing boundary itself, because the service checks none of them.

namespace App\Operations\Strategies;

use App\Models\BugReport;
use App\Models\BugReportContractLink;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\SecurityAuditEvent;
use App\Operations\Inapp\InappAgentClients;
use App\Operations\Inapp\InappReportResolveEvidence;
use App\Operations\Inapp\InappSafetyHold;
use App\Services\CoursePackageSessionHistory;
use App\Services\PackageTotalSessionsService;
use App\Services\Scheduling\ClassSessionDeleteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Authority: docs/governance/FOUNDER_STANDING_DECISIONS.md, section FSD-2026-12-30-PACKAGE-TOTAL-CUT (design: GitHub #6850).
 * "Clause N" below is item N of that section. Do not loosen a check here without a change to that section first.
 *
 * Hard checks (`errors`): a request that breaks one is refused whoever approves it, and nothing is written.
 *   clause 1  lesson-count packages only                     clause 2  the total may only go down
 *   clause 3  never below the lessons already used           clause 5  no invoice, payment, rate or ledger row changes
 *   clause 4  every lesson to cancel is in the future, planned, pointed at by nothing, and the list (ids, dates, times)
 *             equals the reviewed dry run, bound by `expected_digest` in the approved parameters
 *   clause 10 cancelled lessons stay as rows; the receipt and the audit row say how the request was approved
 *   campus    the package, its members' students and the cited report all belong to `campus_id`
 * Standing-rule checks (`policy_blockers`): they never refuse a request a person approves; they only tell a standing
 * rule that it may not approve this one (clause 6 report and open issue, clause 8 at most 30 lessons per request).
 * Clauses 7, 9 and 11 (daily caps, the off switch, the weekly sample) belong to the standing rule, which this class
 * does not contain: here every request needs a super admin (governs()).
 * Requests of the in-app agent: clause 6 refuses them too, and so do a report held for a person and a key that is no
 * longer valid for the campus. plan() runs at the dry run and again before execute, so both are checked twice.
 *
 * The lessons to cancel are never chosen here. PackageTotalSessionsService::preview() names them and apply() cancels
 * them, so the edit screen and this operation cannot drift apart. The service adds no lessons when no refill step is
 * passed, and none is passed. A raise is refused because it hands out lessons; that stays a person's action.
 *
 * Undo: there is no rollback phase. A person raises the total on the edit screen (clause 2) using the receipt, which
 * keeps the old total, each member's counts and every cancelled lesson row whole.
 */
final class PackageTotalSessionsAdjustStrategy
{
    public const OPERATION = 'package-total-sessions-adjust';
    public const APPROVAL_POLICY = 'super-admin-each-package-total-cut';
    /** Clause 8. A larger cut is still possible, but only with a person's approval. */
    public const STANDING_MAX_CUT = 30;

    public function __construct(private readonly PackageTotalSessionsService $totals, private readonly InappReportResolveEvidence $evidence) {}

    /** The only catalog shape PopOperationService accepts for this operation: one super admin approves each request. */
    public static function governs(array $entry): bool
    {
        return ($entry['id'] ?? null) === self::OPERATION && ($entry['strategy_class'] ?? null) === self::class
            && ($entry['approval_policy'] ?? null) === self::APPROVAL_POLICY
            && ($entry['founder_approval_required'] ?? null) === true && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && ($entry['approval_required'] ?? null) === true && ($entry['transaction_required'] ?? null) === true
            && ($entry['snapshot_required'] ?? null) === true && ($entry['verification_required'] ?? null) === true;
    }

    public function plan(array $p, array $context = []): array
    {
        if (!$this->wellFormed($p)) return ['ok' => false, 'errors' => ['parameters_invalid'], 'policy_blockers' => []];
        $seen = $this->inspect($p, false);
        $blockers = [];
        if ($seen['errors'] === []) {
            // Clause 6: the request must come from a report that is still open and whose tracking issue is still open.
            if ($p['bug_id'] === null) $blockers[] = 'report_evidence_missing';
            elseif (!in_array((string) BugReport::query()->whereKey($p['bug_id'])->first()?->getRawOriginal('status'), BugReportContractLink::OPEN_REPORT_STATUSES, true)) $blockers[] = 'report_not_open';
            elseif (!$this->evidence->issueOwnsReport((int) Str::afterLast($p['github_issue_url'], '/'), $p['bug_id'], true)) $blockers[] = 'tracking_issue_not_open';
            $seen['errors'] = $this->agentRefusals($p, $blockers, (string) ($context['operation_id'] ?? ''));
            // Clause 8.
            if ($seen['from_total'] - $p['new_total'] > self::STANDING_MAX_CUT) $blockers[] = 'cut_exceeds_standing_limit';
        }

        return ['ok' => $seen['errors'] === [], 'errors' => $seen['errors'], 'policy_blockers' => $blockers, 'digest' => $seen['digest'],
            'package_id' => $p['package_id'], 'campus_id' => $p['campus_id'], 'from_total' => $seen['from_total'], 'to_total' => $p['new_total'],
            'used_sessions' => $seen['used'], 'cancel_sessions' => $seen['rows'], 'parameters' => $p];
    }

    public function execute(array $plan, array $context): array
    {
        if (($plan['ok'] ?? false) !== true) throw new RuntimeException('package_total_adjust_plan_not_ready');
        $p = $plan['parameters'];

        return DB::transaction(function () use ($plan, $p, $context): array {
            // Lock the package and every lesson of its members, then look again: what was reviewed must still be true now.
            $package = CoursePackage::query()->whereKey($p['package_id'])->lockForUpdate()->first();
            $courseIds = DB::table('StudentClass')->where('PackageID', $p['package_id'])->lockForUpdate()->pluck('ID')->all();
            ClassSession::query()->whereIn('StudentClassID', $courseIds)->lockForUpdate()->get();
            $seen = $this->inspect($p, true);
            if (!$package || $seen['errors'] !== [] || $seen['digest'] !== $plan['digest']) throw new RuntimeException('package_total_adjust_drift');

            $ids = $p['expected_cancel_session_ids'];
            $snapshot = ['from_total' => $seen['from_total'],
                'members' => DB::table('StudentClass')->whereIn('ID', $courseIds)->orderBy('ID')->get(['ID', 'SessionCount', 'PackageTotalSessions', 'RemainingSessions'])->map(fn ($r) => (array) $r)->all(),
                'sessions' => DB::table('ClassSession')->whereIn('id', $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()];
            $lessonRows = DB::table('ClassSession')->whereIn('StudentClassID', $courseIds)->count();
            $boundary = $this->billingBoundary($p['package_id'], $courseIds);

            $done = array_map('intval', array_column($this->totals->apply($package, $p['new_total'])['cancelled_sessions'], 'session_id'));
            sort($done);

            // Clause 4: the service cancelled exactly the reviewed lessons. Clause 10: they are still rows, now cancelled, and no row was added or removed.
            if ($done !== $ids || DB::table('ClassSession')->whereIn('id', $ids)->where('Status', 'cancelled')->count() !== count($ids)
                || DB::table('ClassSession')->whereIn('StudentClassID', $courseIds)->count() !== $lessonRows) {
                throw new RuntimeException('package_total_adjust_cancel_result_mismatch');
            }
            // Clause 5: compared after the service's own recount, so a write hidden in any step it calls is caught.
            if ($this->billingBoundary($p['package_id'], $courseIds) !== $boundary) throw new RuntimeException('package_total_adjust_billing_boundary_changed');
            // Clause 10: `standing` marks a request a standing rule approved, so the weekly correction list can pick those out.
            $kind = DB::table('pop_approval_events')->where('operation_id', (string) ($context['operation_id'] ?? ''))
                ->where('event_type', 'approved')->where('approver_role', 'policy')->exists() ? 'standing' : 'human';
            $correlationId = (string) Str::uuid();
            SecurityAuditEvent::append('pop.package_total_sessions_adjust', 'success', ['actor_type' => 'pop-runner', 'subject_type' => 'course_package',
                'subject_id' => (string) $p['package_id'], 'correlation_id' => $correlationId],
                // Only keys the audit table keeps: verification_method is how the request was approved (human or standing).
                ['verification_method' => $kind, 'old_session_count' => $seen['from_total'], 'new_session_count' => $p['new_total'],
                    'row_count' => count($ids), 'reason_code' => $p['decision_reference']]);
            if (!DB::table('security_audit_events')->where('correlation_id', $correlationId)->exists()) throw new RuntimeException('package_total_adjust_audit_not_persisted');
            app(CoursePackageSessionHistory::class)->recordManagedCut($package, $seen['from_total'], $correlationId);

            return ['ok' => true, 'approval_kind' => $kind, 'to_total' => $p['new_total'], 'cancelled_session_ids' => $ids, 'snapshot' => $snapshot];
        }, 3);
    }

    public function verify(array $plan, array $result): array
    {
        $errors = ($result['ok'] ?? false) === true ? [] : ['execution_result_missing'];
        $packageId = (int) ($plan['parameters']['package_id'] ?? 0);
        $to = $result['to_total'] ?? null;
        $ids = (array) ($result['cancelled_session_ids'] ?? []);
        if (!is_int($to) || (int) DB::table('course_packages')->where('id', $packageId)->value('total_sessions') !== $to) $errors[] = 'total_not_applied';
        if (DB::table('StudentClass')->where('PackageID', $packageId)->where(fn ($q) => $q->where('SessionCount', '!=', $to)->orWhere('PackageTotalSessions', '!=', $to))->exists()) $errors[] = 'member_counts_differ';
        if (DB::table('ClassSession')->whereIn('id', $ids)->where('Status', 'cancelled')->count() !== count($ids)) $errors[] = 'cancelled_lessons_not_kept';

        return ['ok' => $errors === [], 'errors' => $errors, 'checks' => ['total', 'member_counts', 'cancelled_lessons_kept']];
    }

    /** No rollback phase (see the class comment): a raise is a person's action. */
    public function rollback(array $snapshot, array $context): array
    {
        throw new RuntimeException('package_total_adjust_rollback_is_a_person_raising_the_total');
    }

    /**
     * What refuses a request drafted by the in-app agent, whoever approves it. Any other requester: nothing here.
     *
     * @param list<string> $reportBlockers clause 6
     * @return list<string>
     */
    private function agentRefusals(array $p, array $reportBlockers, string $requestId): array
    {
        $actor = DB::table('pop_operation_requests')->where('id', $requestId)->value('actor');
        $client = InappAgentClients::forActor((string) $actor);
        if ($client === null) return [];
        if (InappAgentClients::denial($client) !== null || !in_array($p['campus_id'], InappAgentClients::campusIds($client), true)) return ['requester_outside_scope'];
        if ($reportBlockers !== []) return $reportBlockers;

        return InappSafetyHold::held(BugReport::query()->findOrFail($p['bug_id'])) ? ['safety_review_required'] : [];
    }

    /** Shape only; no database read. Ids must be ascending and distinct so one list has one spelling (it is part of the approved hash). */
    private function wellFormed(array $p): bool
    {
        $ids = $p['expected_cancel_session_ids'] ?? null;
        $sorted = is_array($ids) ? array_values(array_unique($ids)) : null;
        if ($sorted !== null) sort($sorted);
        $bug = $p['bug_id'] ?? null;
        $url = $p['github_issue_url'] ?? null;
        $issueUrl = '/^https:\/\/github\.com\/' . preg_quote((string) config('pop_inapp.github_repo'), '/') . '\/issues\/[1-9][0-9]{0,9}$/D';

        return array_filter(['campus_id', 'package_id', 'expected_total', 'new_total'], fn ($k) => !is_int($p[$k] ?? null) || $p[$k] < 1) === []
            && is_array($ids) && array_is_list($ids) && $ids === $sorted && array_filter($ids, fn ($id) => !is_int($id) || $id < 1) === []
            && is_string($p['decision_reference'] ?? null) && preg_match('/^[A-Za-z0-9_.:#\/-]{3,128}$/D', $p['decision_reference']) === 1
            && is_string($p['request_id'] ?? null) && preg_match('/^[a-z0-9][a-z0-9-]{2,63}$/D', $p['request_id']) === 1
            // null on a first look, which then fails and answers the digest to send (the HTTP layer turns an empty string into null).
            && (($p['expected_digest'] ?? null) === null || (is_string($p['expected_digest']) && preg_match('/^[0-9a-f]{64}$/D', $p['expected_digest']) === 1))
            // The report and its issue come together or not at all.
            && (($bug === null && $url === null) || (is_int($bug) && $bug > 0 && is_string($url) && preg_match($issueUrl, $url) === 1));
    }

    /**
     * The hard checks, on the data as it is now. `$lock` is for execute(): reads lock what they depend on and must run in its transaction.
     *
     * @return array{errors: list<string>, digest: string, from_total: int, used: int, rows: list<array<string,mixed>>}
     */
    private function inspect(array $p, bool $lock): array
    {
        $out = ['errors' => [], 'digest' => '', 'from_total' => 0, 'used' => 0, 'rows' => []];
        $package = CoursePackage::query()->whereKey($p['package_id'])->first();
        // The service checks no campus (#6852 review): a request names one campus and may touch nothing outside it.
        if (!$package || (int) $package->campus_id !== $p['campus_id'] || DB::table('StudentClass as sc')->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->where('sc.PackageID', $p['package_id'])->where('s.CampusID', '!=', $p['campus_id'])->exists()) {
            return ['errors' => ['package_outside_campus']] + $out;
        }
        if ($p['bug_id'] !== null && (int) BugReport::query()->whereKey($p['bug_id'])->first()?->getAttribute('CampusID') !== $p['campus_id']) $out['errors'][] = 'report_outside_campus';
        $out['from_total'] = (int) $package->total_sessions;
        // The stored counter and the ledger can disagree until the next recount; the larger one is the floor.
        $out['used'] = max((int) $package->used_sessions, $out['from_total'] - $package->computeRemainingFromLedger($lock));
        if ((string) $package->billing_mode !== CoursePackage::BILLING_MODE_SESSION) $out['errors'][] = 'monthly_package_refused'; // clause 1
        if ($p['expected_total'] !== $out['from_total']) $out['errors'][] = 'expected_total_mismatch';
        if ($p['new_total'] >= $out['from_total']) $out['errors'][] = 'only_a_cut_is_allowed'; // clause 2
        if ($p['new_total'] < $out['used'] || $this->totals->refusal($package, $p['new_total']) !== null) $out['errors'][] = 'below_used_sessions'; // clause 3
        if ($out['errors'] !== []) return $out;

        // Clause 4. The list is the service's own answer; every lesson on it is then checked row by row.
        $ids = array_map('intval', array_column($this->totals->preview($package, $p['new_total'])['cancelled_sessions'], 'session_id'));
        sort($ids);
        $lessons = ClassSession::query()->whereIn('id', $ids)->orderBy('id')->get();
        // Rows that point at a lesson by id, plus dated bookings (a substitute, a move, a make-up), which point at it by course and day.
        $referenced = ClassSessionDeleteGuard::referencedSessionIds($ids, $lock) + ClassSessionDeleteGuard::datedScheduleSessionIds($lessons, $lock);
        foreach ($lessons as $s) {
            $out['rows'][] = ['session_id' => (int) $s->id, 'course_id' => (int) $s->StudentClassID, 'date' => substr((string) $s->SessionDate, 0, 10), 'start' => substr((string) $s->StartTime, 0, 5),
                'end' => substr((string) $s->EndTime, 0, 5)];
            if ($s->Status !== 'scheduled' || substr((string) $s->SessionDate, 0, 10) <= now()->toDateString()) $out['errors'][] = 'cancel_session_not_future';
            if (isset($referenced[(int) $s->id])) $out['errors'][] = 'cancel_session_referenced';
        }
        if ($ids !== $p['expected_cancel_session_ids'] || $lessons->count() !== count($ids)) $out['errors'][] = 'cancel_list_mismatch';
        $out['errors'] = array_values(array_unique($out['errors']));
        // What the approver saw: the totals, every member course of the package (stopped ones too), and each lesson's id, day, start and end.
        $members = DB::table('StudentClass')->where('PackageID', $p['package_id'])->orderBy('ID')->pluck('ID')->map(fn ($id) => (int) $id)->all();
        $out['digest'] = hash('sha256', json_encode([$p['package_id'], $out['from_total'], $p['new_total'], $members, $out['rows']], JSON_THROW_ON_ERROR));
        // The approved parameters carry the digest of the dry run the approver saw (member courses; lesson ids, days, start and end times). The service plans
        // again right before execute, so without this a lesson moved after approval would be cancelled at a slot nobody reviewed.
        if ($p['expected_digest'] !== $out['digest']) $out['errors'][] = 'digest_mismatch';

        return $out;
    }

    /**
     * Clause 5: one hash over every billing-side row of this package's students and courses. Whole rows, so a new column
     * is covered without a change here. Lesson counts (SessionCount, remaining and used lessons) are what this operation
     * is for and are left out. A change by another request during the write also trips it: the request fails and is retried.
     *
     * @param list<int> $courseIds
     */
    private function billingBoundary(int $packageId, array $courseIds): string
    {
        $students = DB::table('StudentClass')->whereIn('ID', $courseIds)->pluck('StudentID')->unique()->all();
        $invoices = DB::table('Invoice')->whereIn('StudentID', $students)->pluck('id')->all();
        $rows = fn ($query): array => $query->get()->map(fn ($r) => json_encode($r))->sort()->values()->all();

        return hash('sha256', json_encode([
            $rows(DB::table('course_packages')->where('id', $packageId)->select(['rate', 'rate_unit', 'paid', 'billing_mode', 'class_type'])),
            $rows(DB::table('StudentClass')->whereIn('ID', $courseIds)->select(['ID', 'Charge', 'Rate', 'Pay', 'Paid'])),
            $rows(DB::table('package_session_ledger')->where('package_id', $packageId)),
            $rows(DB::table('session_deduction_ledger')->whereIn('student_class_id', $courseIds)),
            $rows(DB::table('Invoice')->whereIn('StudentID', $students)),
            $rows(DB::table('InvoiceItem')->whereIn('InvoiceID', $invoices)),
            $rows(DB::table('Payment')->whereIn('InvoiceID', $invoices)),
            $rows(DB::table('payment_reports')->whereIn('StudentID', $students)),
            $rows(DB::table('fee_charges')->whereIn('student_id', $students)),
        ], JSON_THROW_ON_ERROR));
    }
}
