<?php

namespace App\Operations\Strategies;

use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\SecurityAuditEvent;
use App\Services\PackageDeductionService;
use App\Services\Scheduling\ClassSessionDeleteGuard;
use App\Services\SessionDeductionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * GitHub #5803 / #5804 (in-app #619, #620): before #5821 a bought-count raise back-filled empty PAST weekly slots of a course that
 * already had lessons with payable `completed` lessons (NOTE) plus one blank pending record each; they never happened. `delete`
 * needs every guard of build() (untouched, created on a later day, older non-back-fill course history, course open, nothing points at
 * it, blank untouched records); any other candidate is `review`: listed, never written. Execute is pinned to the dry run (rows and the
 * affected courses' counters) by `expected_digest`, deletes records then lessons through the models, then runs the canonical counter
 * recompute of each affected course and package (the deleted `completed` lessons stop counting as used); no ledger or billing value is
 * written. Verify checks each stored counter equals a fresh recompute.
 * No production rollback adapter: the execute snapshot keeps lessons and records whole; undo is a new reviewed operation (runbook).
 */
final class BackfilledPastLessonsRemovalStrategy
{
    private const REF = 'remove-backfilled-past-lessons-5803-20261202';
    private const NOTE = '系統補建堂次（增加已購堂數）';
    private const COURSE_COLUMNS = ['ID', 'UsedSessions', 'RemainingSessions'];
    private const PACKAGE_COLUMNS = ['id', 'used_sessions', 'remaining_sessions'];
    /** Rows hanging off a learning record: feedback, teacher comment, edit history, author snapshot, plan unit, push, XP, correction. */
    private const RECORD_CHILDREN = [['learning_record_feedbacks', 'learning_record_id'], ['learning_record_teacher_comments', 'learning_record_id'],
        ['learning_record_teacher_changes', 'learning_record_id'], ['learning_record_author_snapshots', 'learning_record_id'], ['student_plan_units', 'completed_record_id'],
        ['feedback_push_log', 'learning_record_id'], ['user_engagement_xp_events', 'learning_record_id'], ['session_corrections', 'keeper_learning_record_id'],
        ['session_corrections', 'preserved_learning_record_id']];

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
        $digest = $this->digest($rows, $totals);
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
            // Courses (ID order) before packages (TD-102/TD-104), then the reviewed lessons and their records (a teacher's save locks only
            // its record): a concurrent sign-in, edit or assessment save waits for this transaction or is seen by the rebuild.
            DB::table('StudentClass')->whereIn('ID', array_column($plan['manifest'], 'course_id'))->orderBy('ID')->lockForUpdate()->get();
            DB::table('course_packages')->whereIn('id', array_filter(array_column($plan['manifest'], 'package_id')))->orderBy('id')->lockForUpdate()->get();
            ClassSession::query()->whereIn('id', array_column($plan['manifest'], 'session_id'))->orderBy('id')->lockForUpdate()->get();
            DB::table('LearningRecord')->whereIn('ClassSessionID', array_column($plan['manifest'], 'session_id'))->orderBy('id')->lockForUpdate()->get();
            [$rows, $totals] = $this->build();
            if ($this->digest($rows, $totals) !== $plan['digest']) {
                throw new RuntimeException('backfilled_past_lessons_digest_drift');
            }
            $todo = array_values(array_filter($rows, fn ($r) => $r['action'] === 'delete'));
            [$ids, $courses, $packages] = [array_column($todo, 'session_id'), array_column($todo, 'course_id'), array_filter(array_column($todo, 'package_id'))];
            $whole = fn (string $table, string $column) => DB::table($table)->whereIn($column, $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
            $snapshot = ['rows' => $whole('ClassSession', 'id'), 'records' => $whole('LearningRecord', 'ClassSessionID'),
                'courses' => $this->counters('StudentClass', self::COURSE_COLUMNS, $courses), 'packages' => $this->counters('course_packages', self::PACKAGE_COLUMNS, $packages)];
            LearningRecord::query()->whereIn('ClassSessionID', $ids)->orderBy('id')->get()->each->delete(); // one by one: the deleting hook runs
            ClassSession::query()->whereIn('id', $ids)->orderBy('id')->get()->each->delete(); // ClassSessionObserver::deleted audits each row
            if (count($snapshot['rows']) !== count($ids) || DB::table('ClassSession')->whereIn('id', $ids)->exists()
                || DB::table('LearningRecord')->whereIn('ClassSessionID', $ids)->exists()) {
                throw new RuntimeException('backfilled_past_lessons_delete_incomplete');
            }
            // The same recompute an attendance mark runs (course, then package); no counter is written by hand.
            array_map(fn ($c) => SessionDeductionService::recomputeCounters((int) $c), array_values(array_unique($courses)));
            array_map(fn ($p) => PackageDeductionService::recomputeCounters((int) $p), array_values(array_unique($packages)));
            $snapshot += ['courses_after' => $this->counters('StudentClass', self::COURSE_COLUMNS, $courses),
                'packages_after' => $this->counters('course_packages', self::PACKAGE_COLUMNS, $packages)];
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
        // Each affected counter as stored equals what the canonical recompute gives now (stable if another recompute ran since).
        foreach ([['courses', 'StudentClass', self::COURSE_COLUMNS, [SessionDeductionService::class, 'recomputeCounters']],
            ['packages', 'course_packages', self::PACKAGE_COLUMNS, [PackageDeductionService::class, 'recomputeCounters']]] as [$key, $table, $columns, $recompute]) {
            foreach (array_column($result['snapshot'][$key] ?? [], $columns[0]) as $id) {
                $stored = (array) DB::table($table)->where($columns[0], $id)->first($columns);
                $fresh = $this->dryRecompute(fn () => $recompute((int) $id), fn () => (array) DB::table($table)->where($columns[0], $id)->first($columns));
                foreach ($columns as $col) {
                    if ((string) ($stored[$col] ?? '') !== (string) ($fresh[$col] ?? '')) $errors[] = "{$key}_not_recomputed_{$id}:{$col}:" . ($stored[$col] ?? 'null') . '->' . ($fresh[$col] ?? 'null');
                }
            }
        }

        return ['ok' => $errors === [], 'errors' => array_values(array_unique($errors)), 'checks' => ['deleted', 'no_delete_candidate_left', 'counters_recomputed']];
    }

    /** Runs $recompute and reads $read inside a savepoint that is always rolled back: what a recompute would store, nothing kept. */
    private function dryRecompute(callable $recompute, callable $read): array
    {
        $fresh = [];
        try {
            DB::transaction(function () use ($recompute, $read, &$fresh): void {
                $recompute();
                $fresh = $read();
                throw new \LogicException('backfilled_dry_recompute');
            });
        } catch (\LogicException $e) {
            if ($e->getMessage() !== 'backfilled_dry_recompute') throw $e;
        }

        return $fresh;
    }

    private function digest(array $rows, array $totals): string
    {
        return hash('sha256', json_encode([$rows, $totals['by_course']], JSON_THROW_ON_ERROR));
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

    /**
     * Candidates whose course and day hold a standing booking (a dated `schedules` row with `deduction`, not moved on again: a make-up,
     * a move target, a substitute) and no other lesson to carry it (not a candidate, not cancelled or on leave): the candidate may be it.
     * A leave or move-origin row (`deduction` 0) or a booking moved on again says the slot was vacated, which is what the raise refilled:
     * all 40 rows the first run (2026-12-02) held for a dated row were such slots, 38 of them released by this rule.
     *
     * @return array<int, true> class_session_id => true
     */
    private function unbackedBookingSessionIds(\Illuminate\Support\Collection $sessions, array $ids): array
    {
        $day = fn (object $r, string $course, string $date): string => (int) $r->{$course} . '|' . substr((string) $r->{$date}, 0, 10);
        $courses = $sessions->pluck('StudentClassID')->unique()->values()->all();
        $booked = DB::table('schedules')->whereIn('student_course_id', $courses)->whereNotNull('schedule_date')->where('deduction', '>', 0)
            ->get(['id', 'student_course_id', 'schedule_date']);
        $movedOn = array_flip(DB::table('schedules')->whereIn('original_schedule_id', $booked->pluck('id')->all())->pluck('original_schedule_id')->all());
        $standing = array_flip($booked->reject(fn ($r) => isset($movedOn[$r->id]))->map(fn ($r) => $day($r, 'student_course_id', 'schedule_date'))->all());
        $carried = array_flip(DB::table('ClassSession')->whereIn('StudentClassID', $courses)->whereNotIn('id', $ids)->whereNotIn('Status', ['cancelled', 'leave'])
            ->get(['StudentClassID', 'SessionDate'])->map(fn ($r) => $day($r, 'StudentClassID', 'SessionDate'))->all());

        return array_fill_keys($sessions->filter(fn ($s) => isset($standing[$k = $day($s, 'StudentClassID', 'SessionDate')]) && !isset($carried[$k]))
            ->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
    }

    /** Ids-only rows (no names, no amounts), one per candidate: `delete`, or `review` with the first guard that fails. @return array{0: list<array<string,mixed>>, 1: array<string,mixed>} */
    private function build(): array
    {
        $sessions = DB::table('ClassSession as cs')->leftJoin('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->where('cs.Note', self::NOTE)->where('cs.Status', 'completed')->orderBy('cs.id')
            ->get(['cs.id', 'cs.StudentClassID', 'cs.SessionDate', 'cs.StartTime', 'cs.created_at', 'cs.updated_at', 'sc.PackageID',
                'sc.settlement_locked_at', 'sc.closed_reason', 'sc.Stop']);
        $ids = $sessions->pluck('id')->all();
        // LearningRecord is judged below (each lesson has its own blank one); every other pointer protects the lesson.
        $referenced = ClassSessionDeleteGuard::referencedSessionIds($ids, false, ['LearningRecord'])
            + $this->unbackedBookingSessionIds($sessions, $ids)
            + array_fill_keys(DB::table('student_plan_units')->whereIn('completed_session_id', $ids)->pluck('completed_session_id')->all(), true);
        $records = DB::table('LearningRecord')->whereIn('ClassSessionID', $ids)->get()->groupBy('ClassSessionID');
        $recordIds = $records->flatten(1)->pluck('id')->all();
        $withChild = [];
        foreach (self::RECORD_CHILDREN as [$table, $column]) {
            $withChild += array_fill_keys(DB::table($table)->whereIn($column, $recordIds)->pluck($column)->all(), true);
        }
        // Never saved again, pending, unapproved, not voided or deducted, counted by default, and blank in every written field.
        $blank = fn (object $lr): bool => strtolower((string) $lr->Status) === 'pending' && (string) $lr->updated_at === (string) $lr->created_at
            && $lr->ApprovedAt === null && empty($lr->ApprovedBy) && $lr->VoidedAt === null && !$lr->SessionDeducted && empty($lr->ExcludeFromSubjectCount)
            && !isset($withChild[$lr->id]) && collect([...LearningRecord::BODY_FIELDS, 'ReviewNote', 'VoidReason'])->every(fn ($f) => trim((string) ($lr->{$f} ?? '')) === '');
        $rows = [];
        foreach ($sessions as $s) {
            $date = substr((string) $s->SessionDate, 0, 10);
            // Same boundary as the nightly census (VerifyBugReproductions backfilled_past_lesson_unmarked); `$real` skips other untouched back-fills.
            $older = fn (bool $real) => $s->created_at !== null && DB::table('ClassSession')->where('StudentClassID', $s->StudentClassID)->where('id', '<>', $s->id)
                ->where('created_at', '<', Carbon::parse($s->created_at)->subSeconds(60))->when($real, fn ($q) => $q->where(fn ($w) => $w
                    ->where('Note', '<>', self::NOTE)->orWhereNull('Note')->orWhereColumn('updated_at', '<>', 'created_at')))->exists();
            // A legacy record with no lesson id, or a sign-in bound to no lesson, on that course and day counts as usage (ForwardExtraCancel).
            $loose = DB::table('LearningRecord')->where('StudentClassID', $s->StudentClassID)->whereNull('VoidedAt')
                ->where(fn ($q) => $q->whereNull('ClassSessionID')->orWhere('ClassSessionID', '<=', 0))->whereDate('SessionDate', $date)->exists()
                || DB::table('StudentSingIn as si')->leftJoin('ClassSession as c', 'c.id', '=', 'si.ClassSessionID')->where('si.StudentClassID', $s->StudentClassID)
                    ->whereNull('si.VoidedAt')->whereNull('c.id')->whereDate('si.SignInDT', $date)->exists();
            $reason = match (true) {
                (string) $s->updated_at !== (string) $s->created_at => 'touched',
                substr((string) $s->created_at, 0, 10) <= $date => 'not_backfilled_later',
                !$older(false) => 'no_older_history',
                !$older(true) => 'older_only_backfill',
                (int) $s->Stop === 1 || (string) $s->closed_reason !== '' || $s->settlement_locked_at !== null => 'course_closed',
                isset($referenced[(int) $s->id]) || $loose => 'referenced',
                !($records[$s->id] ?? collect())->every($blank) => 'record_not_blank',
                default => null,
            };
            $rows[] = ['session_id' => (int) $s->id, 'course_id' => (int) $s->StudentClassID, 'package_id' => $s->PackageID === null ? null : (int) $s->PackageID,
                'action' => $reason === null ? 'delete' : 'review', 'reason' => $reason ?? 'backfilled_phantom', 'month' => substr($date, 0, 7)];
        }
        $delete = array_filter($rows, fn ($r) => $r['action'] === 'delete');
        $byCourse = [];
        foreach (DB::table('StudentClass')->whereIn('ID', array_unique(array_column($delete, 'course_id')))->orderBy('ID')->get(['ID', 'SessionCount', ...array_slice(self::COURSE_COLUMNS, 1)]) as $c) {
            // Counters now; the recompute after the delete stops counting these lessons as used (remaining rises by up to `delete`).
            $byCourse[] = ['course_id' => (int) $c->ID, 'delete' => count(array_keys(array_column($delete, 'course_id'), (int) $c->ID)),
                'bought' => (int) $c->SessionCount, 'used' => (int) $c->UsedSessions, 'remaining' => (int) $c->RemainingSessions];
        }
        $totals = ['rows' => count($rows), 'delete' => count($delete), 'review' => count($rows) - count($delete), 'by_course' => $byCourse,
            'courses' => count(array_unique(array_column($delete, 'course_id'))), 'packages' => count(array_filter(array_unique(array_column($delete, 'package_id')))),
            'by_reason' => array_count_values(array_column($rows, 'reason')), 'by_month' => array_count_values(array_column($delete, 'month'))];
        ksort($totals['by_month']); ksort($totals['by_reason']);

        return [array_map(fn ($r) => array_diff_key($r, ['month' => 0]), $rows), $totals];
    }
}
