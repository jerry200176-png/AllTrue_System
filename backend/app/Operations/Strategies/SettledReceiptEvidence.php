<?php

namespace App\Operations\Strategies;

use App\Models\StudentClass;
use App\Services\MonthlyContractCorrectionService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Closed case identity and mutable ledger state are separate checks. Neither is an authorization. */
class SettledReceiptEvidence
{
    public const PREVIOUS = 10500;
    public const CORRECTED = 5000;
    public const HELD = ['2026-07-03', '2026-07-10'];
    public const SURPLUS = ['2026-07-16', '2026-07-22', '2026-07-29', '2026-08-05'];
    private const IDS = ['student_id', 'campus_id', 'course_id', 'invoice_id', 'report_id', 'payment_id'];

    /** Dates of the course's twelve booking rows. One more or one fewer is a different case. */
    private const BOOKED = ['2026-07-02', '2026-07-03', '2026-07-03', '2026-07-09', '2026-07-10', '2026-07-10', '2026-07-10',
        '2026-07-22', '2026-07-22', '2026-07-23', '2026-07-29', '2026-07-29'];

    /** Null except while refusing() lists failed checks instead of stopping at the first. */
    private ?array $collected = null;

    /** True once the identity pin held: the ids are the one reviewed case, not a record someone is probing. */
    private bool $pinned = false;

    protected function expectedIdentity(): string
    {
        return '4d83ddf862c24500ffef17cd9d9881b52279b522561ff6d789e5cc451bf6b147';
    }

    final public function capture(array $p, bool $lock): array
    {
        foreach (self::IDS as $key) {
            $this->need(is_int($p[$key] ?? null) && $p[$key] > 0);
        }
        $this->need(count($p) === 8 && ($p['decision_reference'] ?? null) === 'settled-receipt-v1'
            && is_string($p['expected_state_hash'] ?? null) && preg_match('/\A(?:[a-f0-9]{64})?\z/', $p['expected_state_hash']) === 1);
        $this->need(!$lock || DB::transactionLevel() > 0);

        // Use the same student/course mutex as the ledger writers, then re-read the entire linked state.
        $owner = DB::table('Student')->where('id', $p['student_id'])->when($lock, fn ($q) => $q->lockForUpdate())->first(['CampusID']);
        $this->need((int) ($owner->CampusID ?? 0) === $p['campus_id']);
        $course = StudentClass::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($p['course_id']);
        $this->need($course instanceof StudentClass && (int) $course->getAttribute('StudentID') === $p['student_id']);
        $g = app(MonthlyContractCorrectionService::class)->snapshotGraph($course, null, $lock);
        $this->need(count($g['courses']) === 1 && count($g['student']) === 1 && count($g['invoices']) === 1
            && count($g['sessions']) === 8 && (int) $g['invoices'][0]['id'] === $p['invoice_id']
            && (int) $g['invoices'][0]['StudentID'] === $p['student_id'] && (int) $g['student'][0]['CampusID'] === $p['campus_id']);
        foreach (['external_schedule_links', 'pricing_amendments', 'group_members', 'occurrence_exceptions'] as $key) {
            $this->need($g[$key] === []);
        }
        // The real course keeps its dated booking rows. They stay untouched (checkOutcome) and must all be its own.
        $own = array_column($g['schedules'], 'id');
        $starts = [];
        foreach ($g['sessions'] as $row) {
            $starts[substr($row['SessionDate'], 0, 10)] = substr((string) $row['StartTime'], 0, 5);
        }
        $days = [];
        foreach ($g['schedules'] as $row) {
            $this->need((int) $row['student_course_id'] === $p['course_id'] && (int) $row['student_id'] === $p['student_id']
                && (int) $row['branch_id'] === $p['campus_id'] && $row['schedule_date'] !== null
                && ($row['original_schedule_id'] === null || in_array($row['original_schedule_id'], $own, false)));
            $day = substr($row['schedule_date'], 0, 10);
            // A booking at another time on a cancelled day would surface as a teacher lesson once the lesson stops hiding it.
            $this->need(!in_array($day, self::SURPLUS, true) || substr((string) $row['start_time'], 0, 5) === ($starts[$day] ?? ''));
            $days[] = $day;
        }
        sort($days);
        $this->need($days === self::BOOKED);

        $held = $surplus = $prior = [];
        foreach ($g['sessions'] as $row) {
            $day = substr($row['SessionDate'], 0, 10);
            $pair = [(int) $row['id'], $day];
            if (in_array($day, self::SURPLUS, true)) {
                $surplus[] = $pair;
            } elseif ($row['Status'] === 'attended') {
                $held[] = $pair;
            } else {
                $prior[] = (int) $row['id'];
            }
        }
        // IDs need not follow calendar order. Bind each held and surplus ID to its own date.
        $key = [$p['campus_id'], $p['course_id'], $p['invoice_id'], $p['report_id'], $p['payment_id'], $held, $surplus, $prior];
        // Always stops here, even while listing checks: nothing below may run against a record that is not the reviewed case.
        if (!hash_equals($this->expectedIdentity(), hash('sha256', 'alltrue/settled-receipt/v1/'.json_encode($key, JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('settled_receipt_not_eligible', __LINE__);
        }
        $this->pinned = true;
        $this->excludeInboundLinks($p, $g, array_column($surplus, 0), $lock);

        return $g;
    }

    /** Related rows outside snapshotGraph must not acquire a new receipt, teaching or payroll meaning. */
    private function excludeInboundLinks(array $p, array $g, array $surplus, bool $lock): void
    {
        $n = 0;
        $reject = function ($query) use ($lock, &$n): void {
            $n++;
            // 1000 + the position of the inbound-link check, so a headquarters preview can tell them apart.
            if ($query->when($lock, fn ($q) => $q->lockForUpdate())->first(['id']) !== null) {
                throw new RuntimeException('settled_receipt_not_eligible', 1000 + $n);
            }
        };
        $course = $p['course_id'];
        $bill = $p['invoice_id'];
        $payments = array_column($g['payments'], 'id');
        $reports = array_column($g['reports'], 'id');
        $reject(DB::table('InvoiceItem')->where('StudentClassID', $course)->whereNotIn('id', array_column($g['items'], 'id')));
        $reject(DB::table('payment_reports')->whereNotIn('id', $reports)
            ->where(fn ($q) => $q->where('InvoiceID', $bill)->orWhereIn('payment_id', $payments)));
        $reject(DB::table('Payment')->whereIn('payment_report_id', $reports)->whereNotIn('id', $payments));
        $reject(DB::table('bank_transactions')->whereIn('matched_payment_id', $payments));
        $reject(DB::table('payment_report_reassignments')->whereIn('from_report_id', $reports)->orWhereIn('to_report_id', $reports)
            ->orWhere('from_invoice_id', $bill)->orWhere('to_invoice_id', $bill));
        $reject(DB::table('invoice_corrections')->where('student_class_id', $course)->orWhere('original_invoice_id', $bill)
            ->orWhere('replacement_invoice_id', $bill)->orWhereIn('payment_report_id', $reports));
        foreach (['contract_subject_credit_transfers', 'contract_sibling_transfers'] as $table) {
            $q = DB::table($table)->where('source_student_class_id', $course)->orWhere('target_student_class_id', $course)
                ->orWhereIn('transfer_in_payment_id', $payments)->orWhereIn('transfer_out_payment_id', $payments);
            if ($table === 'contract_subject_credit_transfers') {
                $q->orWhere('template_student_class_id', $course)->orWhere('source_invoice_id', $bill)
                    ->orWhere('target_invoice_id', $bill)->orWhereIn('reverse_out_payment_id', $payments)->orWhereIn('reverse_in_payment_id', $payments);
            }
            $reject($q);
        }
        $sessions = array_column($g['sessions'], 'id');
        $reject(DB::table('session_entitlement_transfers')->whereIn('class_session_id', $sessions)
            ->orWhere('source_student_class_id', $course)->orWhere('target_student_class_id', $course));
        $reject(DB::table('class_session_reassignments')->whereIn('class_session_id', $sessions)
            ->orWhere('old_student_class_id', $course)->orWhere('new_student_class_id', $course));
        $records = array_column(array_filter(
            $g['mirrors']['LearningRecord'],
            fn ($lr) => in_array((int) $lr['ClassSessionID'], $surplus, true)
        ), 'id');
        foreach (['learning_record_teacher_comments', 'learning_record_feedbacks'] as $table) {
            $reject(DB::table($table)->whereIn('class_session_id', $surplus)->orWhereIn('learning_record_id', $records));
        }
        $reject(DB::table('LearningRecord')->whereIn('CheckOfRecordID', $records));
        $reject(DB::table('session_corrections')->whereIn('session_id', $sessions)->orWhereIn('replaced_by_session_id', $sessions)
            ->orWhereIn('preserved_learning_record_id', $records)->orWhereIn('keeper_learning_record_id', $records));
        $reject(DB::table('student_plan_units')->whereIn('completed_record_id', $records)->orWhereIn('completed_session_id', $surplus));
        foreach (['learning_record_teacher_changes', 'learning_record_author_snapshots', 'feedback_push_log'] as $table) {
            $reject(DB::table($table)->whereIn('learning_record_id', $records));
        }
        foreach (['payroll_run_lines', 'schedule_discrepancies', 'session_charge_backfill_log'] as $table) {
            $reject(DB::table($table)->whereIn('class_session_id', $surplus));
        }
        foreach (['exception_workflows', 'package_session_ledger'] as $table) {
            $reject(DB::table($table)->whereIn('class_session_id', $surplus)->orWhere('student_class_id', $course));
        }
        // An occurrence may already have teaching evidence without a ClassSession link.
        foreach (['session_coverages', 'truefit_lesson_preps', 'truefit_diagnoses', 'truefit_mastery_evidence',
            'truefit_observations', 'truefit_remediations'] as $table) {
            $column = $table === 'session_coverages' ? 'occurrence_date' : 'session_date';
            $reject(DB::table($table)->whereIn('class_session_id', $surplus)
                ->orWhere(fn ($q) => $q->where('student_class_id', $course)->whereIn($column, self::SURPLUS)));
        }
    }

    /** Return the only rows whose status may change. */
    final public function eligible(array $p, array $g): array
    {
        $this->need($g['items'] === [] && count($g['payments']) === 1 && count($g['reports']) === 1);
        [$c, $i, $r, $m] = [$g['courses'][0], $g['invoices'][0], $g['reports'][0], $g['payments'][0]];
        $this->need($c['ScheduleMode'] === 'date' && (int) $c['Paid'] === 1 && (int) $c['Stop'] === 1
            && $c['closed_reason'] === 'settled' && $c['rate_unit'] === 'session' && !$c['PackageID']
            && !in_array(strtolower(trim((string) $c['ClassType'])), ['', 'trial', 'tutoring'], true)
            && ($c['teaching_campus_id'] === null || (int) $c['teaching_campus_id'] === $p['campus_id'])
            && is_numeric($c['Rate']) && BigDecimal::of($c['Rate'])->isEqualTo(2500) && (int) $c['SessionCount'] === 0
            && ($c['Pay'] === null || BigDecimal::of($c['Pay'])->isEqualTo(0))
            && (int) $c['UsedSessions'] === 2 && (int) $c['RemainingSessions'] === 0
            && substr($c['StartDate'], 0, 10) === '2026-07-02' && substr($c['EndDate'], 0, 10) === '2026-09-04');
        foreach ([$c['Charge'], $i['TotalAmount'], $i['PaidAmount'], $m['Amount'], $r['reported_amount']] as $value) {
            $this->need(is_numeric($value) && BigDecimal::of($value)->isEqualTo(self::PREVIOUS));
        }
        // One fact per line: a refused headquarters preview names the line, so each line must mean one thing.
        $this->need($i['Status'] === 'paid' && $i['billing_period'] === '2026-09');
        $this->need(in_array($i['ScheduleModeAtIssue'], [null, 'date'], true) && !$i['zero_amount_reason']);
        // The real bill carries the lesson evidence its payment confirm stored. Accept none, or exactly that kind for the same
        // month and the same wrong amount; execute keeps the old value in its rollback proof and replaces it.
        $old = $i['billing_snapshot'] === null ? null : json_decode((string) $i['billing_snapshot'], true);
        $this->need($i['billing_snapshot'] === null || is_array($old));
        $old = is_array($old) ? $old : null;
        $this->need($old === null || ($old['source'] ?? null) === 'monthly_billable_sessions');
        $this->need($old === null || ($old['billing_period'] ?? null) === '2026-09');
        $this->need($old === null || (is_numeric($old['charge'] ?? null) && BigDecimal::of($old['charge'])->isEqualTo(self::PREVIOUS)));
        $this->need(substr($i['IssueDate'], 0, 10) === '2026-09-14');
        $this->need(!$i['reconciled_at'] || substr($i['reconciled_at'], 0, 10) === substr((string) $r['confirmed_at'], 0, 10));
        $this->need(!$i['reconciled_by'] || ($i['reconciled_at'] && (int) $i['reconciled_by'] === (int) $r['confirmed_by']));
        $this->need(!$m['receipt_url']);
        $this->need(!$r['rejection_note']);
        $this->need((int) $m['id'] === $p['payment_id'] && (int) $m['payment_report_id'] === $p['report_id']);
        $this->need($m['Method'] === 'transfer' && substr($m['PaidAt'], 0, 10) === '2026-09-04');
        $this->need((int) $r['id'] === $p['report_id'] && (int) $r['InvoiceID'] === $p['invoice_id']);
        $this->need((int) $r['payment_id'] === $p['payment_id'] && (int) $r['StudentID'] === $p['student_id']);
        $this->need($r['billing_period'] === null && $r['status'] === 'confirmed');
        $this->need($r['payment_method'] === 'transfer');
        $this->need($r['confirmed_at'] !== null && $r['voided_at'] === null && !$r['voided_by'] && !$r['void_reason']);
        $this->need(substr($r['payment_date'], 0, 10) === '2026-09-04');
        $planned = $held = $old = [];
        foreach ($g['sessions'] as $s) {
            $id = (int) $s['id'];
            $day = substr($s['SessionDate'], 0, 10);
            if ($s['Status'] === 'scheduled') {
                $this->need($s['StartTime'] === '13:00:00' && $s['EndTime'] === '15:00:00'
                    && ($s['OriginalSessionDate'] === null || $s['OriginalSessionDate'] === $day)
                    && ($s['OriginalStartTimeHM'] === null || $s['OriginalStartTimeHM'] === '13:00')
                    && $s['session_charge'] === null && !$s['IsContractException']);
                $planned[$id] = $day;
            } elseif ($s['Status'] === 'attended') {
                $this->need($s['session_charge'] === null || BigDecimal::of($s['session_charge'])->isEqualTo(2500));
                $held[$id] = $day;
            } elseif ($s['Status'] === 'cancelled') {
                $old[$id] = $day;
            } else {
                throw new RuntimeException('unexpected_lesson_state', __LINE__);
            }
        }
        $dates = static function (array $rows): array {
            sort($rows);
            return $rows;
        };
        $this->need($dates($planned) === self::SURPLUS && $dates($held) === self::HELD && $dates($old) === self::HELD);
        $this->learning($p, $g['mirrors'], $planned, $held);

        return array_keys($planned);
    }

    private function learning(array $p, array $mirrors, array $planned, array $held): void
    {
        $seen = [];
        foreach ($mirrors['LearningRecord'] as $r) {
            $id = (int) $r['ClassSessionID'];
            $this->need(!isset($seen[$id]) && (int) $r['StudentClassID'] === $p['course_id']
                && (!$r['StudentID'] || (int) $r['StudentID'] === $p['student_id']) && !$r['SessionDeducted']);
            $seen[$id] = true;
            if (isset($planned[$id])) {
                $this->need($r['Status'] === 'pending' && $r['VoidedAt'] && !$r['ApprovedAt'] && !$r['ApprovedBy']);
                foreach (['Content', 'AttachmentUrl', 'ReviewNote', 'HomeworkStatus', 'QuizScore', 'Progress',
                    'NextHomework', 'NextWeekTestScope', 'Performance', 'Comment', 'StuckPoints', 'Remedy', 'NextCheck',
                    'CheckedText', 'CheckedRemedy', 'CheckResult', 'CheckOfRecordID'] as $column) {
                    $this->need(trim((string) $r[$column]) === '');
                }
            } else {
                $this->need(isset($held[$id]) && $r['Status'] === 'approved' && !$r['VoidedAt']);
            }
        }
        $this->need(count($seen) === 6);
        foreach (['StudentSingIn' => 'ClassSessionID', 'session_deduction_ledger' => 'class_session_id'] as $table => $key) {
            $ids = array_map('intval', array_column($mirrors[$table], $key));
            sort($ids);
            $this->need($ids === array_keys($held));
        }
        foreach ($mirrors['StudentSingIn'] as $s) {
            $this->need($s['Status'] === 'present' && !$s['VoidedAt'] && (int) $s['StudentID'] === $p['student_id']
                && (int) $s['StudentClassID'] === $p['course_id'] && (!$s['CampusID'] || (int) $s['CampusID'] === $p['campus_id']));
        }
        foreach ($mirrors['session_deduction_ledger'] as $entry) {
            $this->need($entry['event_type'] === 'deduct' && (int) $entry['student_class_id'] === $p['course_id']);
        }
    }

    /** Source lines of every check that refuses, for a headquarters preview. Line numbers only, never data. */
    final public function refusing(array $p, bool $reviewedCaseOnly = false): ?array
    {
        $this->collected = [];
        $this->pinned = false;
        try {
            $this->eligible($p, $this->capture($p, false));
        } catch (\Throwable $e) {
            // A later check may not be reachable once an earlier one fails. Report what was seen.
            $this->collected[] = is_int($e->getCode()) && $e->getCode() > 0 ? $e->getCode() : 0;
        }
        $lines = array_values(array_unique($this->collected));
        $this->collected = null;
        sort($lines);

        // Line numbers about any other record would let a caller probe it. Say nothing unless this is the reviewed case.
        return $reviewedCaseOnly && !$this->pinHeld() ? null : $lines;
    }

    private function pinHeld(): bool
    {
        return $this->pinned;
    }

    private function need(bool $condition): void
    {
        if ($condition) {
            return;
        }
        $line = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line'];
        if ($this->collected !== null) {
            $this->collected[] = $line;

            return;
        }
        // The code carries the line of the failed check; only a headquarters preview ever shows it.
        throw new RuntimeException('settled_receipt_not_eligible', $line);
    }
}
