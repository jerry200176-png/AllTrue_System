<?php

namespace App\Operations\Strategies;

use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Services\Scheduling\ClassSessionDeleteGuard;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * GitHub #5803 / #5804 (in-app #619, #620): before #5821 a bought-count raise back-filled empty PAST weekly slots of a course that
 * already had lessons with payable `completed` lessons (NOTE) plus one blank pending record each; they never happened. `delete`
 * needs every guard of build() (untouched, created on a later day, older course history, not settled, nothing points at it, blank
 * records); any other candidate is `review`: listed, never written. Execute is pinned to the dry run by `expected_digest`, deletes
 * records then lessons through the models and writes no counter, ledger or billing value (verify checks the counters did not move).
 * Rollback re-inserts the snapshot in request; a later undo is a new reviewed operation reading the stored snapshot (runbook).
 */
final class BackfilledPastLessonsRemovalStrategy
{
    private const REF = 'remove-backfilled-past-lessons-5803-20261202';
    private const NOTE = '系統補建堂次（增加已購堂數）';
    private const GENERATED = ['StartTimeHM' => true, 'ActiveSlotFlag' => true];
    private const COURSE_COLUMNS = ['ID', 'UsedSessions', 'RemainingSessions'];
    private const PACKAGE_COLUMNS = ['id', 'used_sessions', 'remaining_sessions'];
    /** Rows hanging off a learning record: a feedback, a teacher comment, an edit history, an author snapshot, a plan unit. */
    private const RECORD_CHILDREN = ['learning_record_feedbacks' => 'learning_record_id', 'learning_record_teacher_comments' => 'learning_record_id', 'learning_record_teacher_changes' => 'learning_record_id',
        'learning_record_author_snapshots' => 'learning_record_id', 'student_plan_units' => 'completed_record_id'];

    public function plan(array $parameters): array
    {
        $want = (string) ($parameters['expected_digest'] ?? '');
        $errors = [];
        if (($parameters['decision_reference'] ?? null) !== self::REF) $errors[] = 'case_parameters_mismatch';
        if ($want !== '' && !preg_match('/^[0-9a-f]{64}$/', $want)) $errors[] = 'digest_format';
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'state' => 'invalid'];
        }
        [$rows, $totals] = $this->build();
        $digest = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        $state = $want === '' ? 'unpinned' : (!in_array('delete', array_column($rows, 'action'), true) ? 'after' : ($want === $digest ? 'pinned' : 'digest_mismatch'));

        return ['ok' => $state !== 'digest_mismatch', 'errors' => $state === 'digest_mismatch' ? ['digest_mismatch'] : [],
            'state' => $state, 'digest' => $digest, 'totals' => $totals, 'manifest' => $rows];
    }

    public function execute(array $plan, array $context): array
    {
        if (($plan['ok'] ?? false) && ($plan['state'] ?? null) === 'after') {
            // Nothing left (retry after the execution record failed to persist): the deleted rows are in schedule_audit_logs. Operator resolves.
            return ['ok' => true, 'already_applied' => true, 'deleted' => 0, 'snapshot' => ['rows' => [], 'records' => [], 'incomplete' => true]];
        }
        if (!($plan['ok'] ?? false) || ($plan['state'] ?? null) !== 'pinned') {
            throw new RuntimeException('backfilled_past_lessons_plan_not_pinned');
        }

        return DB::transaction(function () use ($plan, $context): array {
            // Courses (ID order) before packages (TD-102/TD-104), then the reviewed lessons; a concurrent sign-in or edit waits or is seen.
            DB::table('StudentClass')->whereIn('ID', array_column($plan['manifest'], 'course_id'))->orderBy('ID')->lockForUpdate()->get();
            DB::table('course_packages')->whereIn('id', array_filter(array_column($plan['manifest'], 'package_id')))->orderBy('id')->lockForUpdate()->get();
            ClassSession::query()->whereIn('id', array_column($plan['manifest'], 'session_id'))->orderBy('id')->lockForUpdate()->get();
            [$rows] = $this->build();
            if (hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)) !== $plan['digest']) {
                throw new RuntimeException('backfilled_past_lessons_digest_drift');
            }
            $todo = array_values(array_filter($rows, fn ($r) => $r['action'] === 'delete'));
            $ids = array_column($todo, 'session_id');
            $whole = fn (string $table, string $column) => DB::table($table)->whereIn($column, $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
            $snapshot = ['rows' => $whole('ClassSession', 'id'), 'records' => $whole('LearningRecord', 'ClassSessionID'),
                'courses' => $this->counters('StudentClass', self::COURSE_COLUMNS, array_column($todo, 'course_id')),
                'packages' => $this->counters('course_packages', self::PACKAGE_COLUMNS, array_filter(array_column($todo, 'package_id')))];
            LearningRecord::query()->whereIn('ClassSessionID', $ids)->orderBy('id')->get()->each->delete(); // one by one: the deleting hook runs
            ClassSession::query()->whereIn('id', $ids)->orderBy('id')->get()->each->delete(); // ClassSessionObserver::deleted audits each row
            if (count($snapshot['rows']) !== count($ids) || DB::table('ClassSession')->whereIn('id', $ids)->exists()
                || DB::table('LearningRecord')->whereIn('ClassSessionID', $ids)->exists()) {
                throw new RuntimeException('backfilled_past_lessons_delete_incomplete');
            }
            $this->audit(['reason_code' => self::REF, 'operation_id' => (string) ($context['operation_id'] ?? ''), 'row_count' => count($ids),
                'record_count' => count($snapshot['records']), 'review_count' => count($rows) - count($ids), 'outcome' => 'success']);

            return ['ok' => true, 'deleted' => count($ids), 'records_deleted' => count($snapshot['records']), 'snapshot' => $snapshot];
        }, 3);
    }

    public function verify(array $plan, array $result): array
    {
        $errors = ($result['ok'] ?? false) ? [] : ['execution_result_missing'];
        if (($result['snapshot']['incomplete'] ?? false) === true) $errors[] = 'snapshot_incomplete_manual_resolution';
        if (DB::table('ClassSession')->whereIn('id', array_column($result['snapshot']['rows'] ?? [], 'id'))->exists()) $errors[] = 'deleted_rows_present';
        if (DB::table('LearningRecord')->whereIn('id', array_column($result['snapshot']['records'] ?? [], 'id'))->exists()) $errors[] = 'deleted_records_present';
        foreach ($this->build()[0] as $r) {
            if ($r['action'] === 'delete') $errors[] = "still_deletable_{$r['session_id']}";
        }
        // No counter may move (the removed lessons carried no ledger row); name the column and both values (numbers only).
        foreach (['courses' => ['StudentClass', self::COURSE_COLUMNS], 'packages' => ['course_packages', self::PACKAGE_COLUMNS]] as $key => [$table, $columns]) {
            foreach ($result['snapshot'][$key] ?? [] as $before) {
                $now = (array) DB::table($table)->where($columns[0], $before[$columns[0]])->first($columns);
                foreach ($columns as $col) {
                    if ((string) ($now[$col] ?? '') !== (string) ($before[$col] ?? '')) $errors[] = "{$key}_changed_{$before[$columns[0]]}:{$col}:" . ($before[$col] ?? 'null') . '->' . ($now[$col] ?? 'null');
                }
            }
        }

        return ['ok' => $errors === [], 'errors' => array_values(array_unique($errors)), 'checks' => ['deleted', 'no_delete_candidate_left', 'counters_unchanged']];
    }

    /** Re-inserts the deleted lessons, then their records; a lesson whose id or slot is taken since is skipped (with its records) and reported. */
    public function rollback(array $snapshot, array $context): array
    {
        if (($snapshot['incomplete'] ?? false) === true) {
            return ['ok' => false, 'partial' => true, 'restored' => 0, 'errors' => ['snapshot_incomplete_manual_resolution']];
        }
        if (!is_array($snapshot['rows'] ?? null) || !is_array($snapshot['records'] ?? null)) {
            throw new RuntimeException('backfilled_past_lessons_rollback_snapshot_invalid');
        }

        return DB::transaction(function () use ($snapshot): array {
            ClassSession::resetSettlementLockCache();
            [$restored, $skipped] = [[], []];
            foreach ($snapshot['rows'] as $r) {
                try {
                    $present = DB::table('ClassSession')->where('id', $r['id'])->lockForUpdate()->exists();
                    $present || (new ClassSession())->forceFill(array_diff_key($r, self::GENERATED))->save(); // creating guard: settled course, student slot
                } catch (ValidationException|HttpResponseException) {
                    $present = true;
                }
                $present ? ($skipped[] = (int) $r['id']) : ($restored[(int) $r['id']] = true);
            }
            $records = array_filter($snapshot['records'], fn ($r) => isset($restored[(int) $r['ClassSessionID']]));
            foreach ($records as $r) {
                (new LearningRecord())->forceFill($r)->save();
            }
            $this->audit(['reason_code' => self::REF, 'row_count' => count($restored), 'record_count' => count($records),
                'skipped' => count($skipped), 'outcome' => 'success'], '.rollback');

            return ['ok' => $skipped === [], 'partial' => $skipped !== [], 'restored' => count($restored), 'records_restored' => count($records), 'skipped_ids' => $skipped];
        }, 3);
    }

    private function counters(string $table, array $columns, array $ids): array
    {
        return DB::table($table)->whereIn($columns[0], array_unique($ids))->orderBy($columns[0])->get($columns)->map(fn ($r) => (array) $r)->all();
    }

    private function audit(array $metadata, string $suffix = ''): void
    {
        $correlationId = (string) Str::uuid();
        SecurityAuditEvent::append('pop.backfilled_past_lessons_removal' . $suffix, 'success', ['actor_type' => 'pop-runner',
            'subject_type' => 'class_session_batch', 'correlation_id' => $correlationId], $metadata);
        if (!DB::table('security_audit_events')->where('correlation_id', $correlationId)->exists()) {
            throw new RuntimeException('backfilled_past_lessons_audit_not_persisted');
        }
    }

    /** Ids-only rows (no names, no amounts), one per candidate: `delete`, or `review` with the first guard that fails. @return array{0: list<array<string,mixed>>, 1: array<string,mixed>} */
    private function build(): array
    {
        $sessions = DB::table('ClassSession as cs')->leftJoin('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->where('cs.Note', self::NOTE)->where('cs.Status', 'completed')->orderBy('cs.id')
            ->get(['cs.id', 'cs.StudentClassID', 'cs.SessionDate', 'cs.StartTime', 'cs.created_at', 'cs.updated_at', 'sc.PackageID',
                'sc.settlement_locked_at', 'sc.closed_reason']);
        $ids = $sessions->pluck('id')->all();
        // LearningRecord is judged below (each lesson has its own blank one); every other pointer protects the lesson.
        $referenced = ClassSessionDeleteGuard::referencedSessionIds($ids, false, ['LearningRecord'])
            + ClassSessionDeleteGuard::datedScheduleSessionIds($sessions)
            + array_fill_keys(DB::table('student_plan_units')->whereIn('completed_session_id', $ids)->pluck('completed_session_id')->all(), true);
        $records = DB::table('LearningRecord')->whereIn('ClassSessionID', $ids)->get()->groupBy('ClassSessionID');
        $recordIds = $records->flatten(1)->pluck('id')->all();
        $withChild = [];
        foreach (self::RECORD_CHILDREN as $table => $column) {
            $withChild += array_fill_keys(DB::table($table)->whereIn($column, $recordIds)->pluck($column)->all(), true);
        }
        $blank = fn (object $lr): bool => strtolower((string) $lr->Status) === 'pending' && $lr->ApprovedAt === null && $lr->VoidedAt === null
            && !$lr->SessionDeducted && !isset($withChild[$lr->id])
            && collect(LearningRecord::BODY_FIELDS)->every(fn ($f) => trim((string) ($lr->{$f} ?? '')) === '');
        $rows = [];
        foreach ($sessions as $s) {
            $date = substr((string) $s->SessionDate, 0, 10);
            $older = $s->created_at !== null && DB::table('ClassSession')->where('StudentClassID', $s->StudentClassID)->where('id', '<>', $s->id)
                ->where('created_at', '<=', Carbon::parse($s->created_at)->subSeconds(60))->exists();
            // A legacy record with no lesson id, or a sign-in bound to no lesson, on that course and day counts as usage (ForwardExtraCancel).
            $loose = DB::table('LearningRecord')->where('StudentClassID', $s->StudentClassID)->whereNull('VoidedAt')
                ->where(fn ($q) => $q->whereNull('ClassSessionID')->orWhere('ClassSessionID', '<=', 0))->whereDate('SessionDate', $date)->exists()
                || DB::table('StudentSingIn as si')->leftJoin('ClassSession as c', 'c.id', '=', 'si.ClassSessionID')->where('si.StudentClassID', $s->StudentClassID)
                    ->whereNull('si.VoidedAt')->whereNull('c.id')->whereDate('si.SignInDT', $date)->exists();
            $reason = match (true) {
                (string) $s->updated_at !== (string) $s->created_at => 'touched',
                substr((string) $s->created_at, 0, 10) <= $date => 'not_backfilled_later',
                !$older => 'no_older_history',
                $s->settlement_locked_at !== null || in_array($s->closed_reason, StudentClass::USAGE_LOCK_CLOSURES, true) => 'course_settled',
                isset($referenced[(int) $s->id]) || $loose => 'referenced',
                !($records[$s->id] ?? collect())->every($blank) => 'record_not_blank',
                default => null,
            };
            $rows[] = ['session_id' => (int) $s->id, 'course_id' => (int) $s->StudentClassID, 'package_id' => $s->PackageID === null ? null : (int) $s->PackageID,
                'action' => $reason === null ? 'delete' : 'review', 'reason' => $reason ?? 'backfilled_phantom', 'month' => substr($date, 0, 7)];
        }
        $delete = array_filter($rows, fn ($r) => $r['action'] === 'delete');
        $totals = ['rows' => count($rows), 'delete' => count($delete), 'review' => count($rows) - count($delete),
            'courses' => count(array_unique(array_column($delete, 'course_id'))), 'packages' => count(array_filter(array_unique(array_column($delete, 'package_id')))),
            'by_reason' => array_count_values(array_column($rows, 'reason')), 'by_month' => array_count_values(array_column($delete, 'month'))];
        ksort($totals['by_month']); ksort($totals['by_reason']);

        return [array_map(fn ($r) => array_diff_key($r, ['month' => 0]), $rows), $totals];
    }
}
