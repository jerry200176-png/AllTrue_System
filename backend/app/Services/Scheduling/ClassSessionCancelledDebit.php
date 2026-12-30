<?php

namespace App\Services\Scheduling;

use App\Models\BugReport;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LearningRecord;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\LessonBalance;
use App\Services\PackageDeductionService;
use App\Services\SessionDeductionMismatches;
use App\Services\SessionDeductionService;
use App\Support\RollbackWithResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * In-app #687: head office returns the one debit a cancelled lesson of a shared plan still carries, and can take that back.
 * The deduction services write the ledgers and the counts. A preview runs the same write and rolls it back, so the numbers
 * it shows are the ones a confirmation gives.
 */
final class ClassSessionCancelledDebit
{
    private const RETURNED = 'cancelled_debit.returned';
    private const UNDONE = 'cancelled_debit.return_undone';
    private const SOURCE = 'status_adjust';
    private const PLAN_DIFFERS = ['plan_count_differs', '方案記的已用、剩餘堂數與方案的扣堂紀錄不同，請先核對'];
    private const COURSE_DIFFERS = ['course_count_differs', '這門課記的已用、剩餘堂數或分鐘與依點名和扣堂重算的不同，請先核對'];
    private const SETTLED = ['course' => 0, 'minutes' => 0, 'plan' => 0];

    /**
     * @param array{basis: string, basis_note: string, bug_report_id: int} $basis
     * @return array{status: int, body: array<string, mixed>}
     */
    public function giveBack(int $lessonId, array $basis, bool $dryRun, ?string $token, int $actorId): array
    {
        return RollbackWithResult::transaction(function () use ($lessonId, $basis, $dryRun, $token, $actorId): array {
            ClassSessionHqCorrection::assertHeadOffice($actorId);
            [$lesson, $course, $plan, $campusId] = $this->lock($lessonId);
            if ($lesson === null || $course === null) {
                return ['status' => 404, 'body' => ['message' => '找不到這堂課']];
            }
            $refusal = $this->refusal($lesson, $course, $plan, $campusId, $basis['bug_report_id']);
            if ($refusal !== null || $plan === null) {
                return $this->refused($lessonId, $dryRun, $refusal ?? ['no_shared_plan', '這堂課的合約沒有連到共用方案']);
            }
            [$courseId, $planId] = [(int) $course->getKey(), (int) $plan->getKey()];
            $debit = $this->debit($lessonId, $course, $plan);
            $before = $this->counters($course, $plan);
            $old = LessonBalance::lockedContractCounts($courseId);
            $planOld = LessonBalance::lockedPlanCounts($plan);
            $refusal = match (true) {
                $debit === null => ['ledger_on_other_contract', '這堂課的扣堂紀錄有一部分記在別的合約或方案，請先釐清'],
                $debit === self::SETTLED => ['no_open_debit', '這堂課的扣堂已經退回，不用再沖回'],
                !$this->isOneLesson($debit, $course) => ['debit_not_one_lesson', '這堂課還沒退回的扣堂不是剛好一堂，請先核對扣堂紀錄'],
                PackageDeductionService::slotDebitHeir($planId, $lessonId) !== null
                    => ['slot_debit_shared', '方案在這個時段只扣一堂，而同時段還有別堂上過的課；這筆扣堂屬於那一堂，不能退回'],
                !$planOld['matches_ledger'] => self::PLAN_DIFFERS,
                default => null,
            };
            if ($refusal !== null) {
                return $this->refused($lessonId, $dryRun, $refusal);
            }
            $version = $this->version('return', $lessonId, $course, $plan, $basis);

            $recounted = SessionDeductionService::batchExpectedUsedSessions([$courseId])[$courseId] ?? -1;
            // As the row has it: empty means a whole lesson, whatever length the course gets later.
            $rowMinutes = DB::table('session_deduction_ledger')->where('class_session_id', $lessonId)->where('event_type', 'deduct')->orderByDesc('id')->sharedLock()->value('minutes');
            SessionDeductionService::reverseForSession($courseId, $lessonId, self::SOURCE, $actorId, $this->note('總部退回已取消堂次的扣堂', $basis));
            $this->recountCourse($course);
            $after = $this->counters($course, $plan);
            if ($this->debit($lessonId, $course, $plan) !== self::SETTLED) {
                throw new RollbackWithResult($this->refused($lessonId, $dryRun, ['debit_not_one_lesson', '這堂課的扣堂不能剛好退回一堂，請先核對扣堂紀錄']));
            }
            if (!$this->courseMovedByThisLessonOnly($course, 1, $recounted, $before, $after)) {
                throw new RollbackWithResult($this->refused($lessonId, $dryRun, self::COURSE_DIFFERS));
            }

            $body = $this->answer($lessonId, $dryRun, $course, $plan, $old, $planOld);
            $expected = $this->token($version, $body);
            if (!$dryRun && !hash_equals($expected, (string) $token)) {
                throw new RollbackWithResult($this->stale());
            }
            if ($dryRun) {
                throw new RollbackWithResult(['status' => 200, 'body' => $body + ['preview_token' => $expected]]);
            }

            return ['status' => 200, 'body' => $body + ['correlation_id' => $this->audit(self::RETURNED, $lessonId, $campusId, $actorId, $basis, null, [
                'course_id' => $courseId, 'plan_id' => $planId, 'debit' => $debit, 'row_minutes' => $rowMinutes, 'plan_ledger' => $this->planLedger($plan),
                'state' => ClassSessionHqCorrection::chargeState($lessonId), 'counters' => ['before' => $before, 'after' => $after]])]];
        });
    }

    /**
     * @param array{basis: string, basis_note: string, bug_report_id: int} $basis
     * @return array{status: int, body: array<string, mixed>}
     */
    public function undo(int $lessonId, string $correlationId, array $basis, bool $dryRun, ?string $token, int $actorId): array
    {
        return RollbackWithResult::transaction(function () use ($lessonId, $correlationId, $basis, $dryRun, $token, $actorId): array {
            ClassSessionHqCorrection::assertHeadOffice($actorId);
            [$lesson, $course, $plan, $campusId] = $this->lock($lessonId);
            $event = DB::table('security_audit_events')->where('event_type', self::RETURNED)->where('correlation_id', $correlationId)->sharedLock()->first();
            $done = json_decode((string) data_get(json_decode((string) ($event->metadata ?? ''), true), 'restore_payload'), true);
            if ($lesson === null || $course === null || !is_array($done) || (int) $done['lesson_id'] !== $lessonId) {
                return ['status' => 404, 'body' => ['message' => '找不到這次退回扣堂的紀錄']];
            }
            if (DB::table('security_audit_events')->where('event_type', self::UNDONE)->where('binding_ref', SecurityAuditEvent::ref('binding', $correlationId))->sharedLock()->exists()) {
                return $this->refused($lessonId, $dryRun, ['already_undone', '這次退回已經撤回過']);
            }
            if ((int) $course->getKey() !== $done['course_id'] || (int) $course->getAttribute('PackageID') !== $done['plan_id']
                || ClassSessionHqCorrection::chargeState($lessonId) !== $done['state']) {
                return $this->refused($lessonId, $dryRun, ['changed_since_return', '這堂課的狀態、時間、點名、扣堂或所屬方案在退回後有變動，不能直接撤回']);
            }
            $refusal = $this->refusal($lesson, $course, $plan, $campusId, $basis['bug_report_id']);
            if ($refusal !== null || $plan === null) {
                return $this->refused($lessonId, $dryRun, $refusal ?? ['no_shared_plan', '這堂課的合約沒有連到共用方案']);
            }
            [$courseId, $planId] = [(int) $course->getKey(), (int) $plan->getKey()];
            $before = $this->counters($course, $plan);
            [$old, $planOld] = [LessonBalance::lockedContractCounts($courseId), LessonBalance::lockedPlanCounts($plan)];
            $refusal = match (true) {
                PackageDeductionService::slotChargedByAnother($planId, $lessonId) => ['slot_charged_since', '方案在這個時段已改由另一堂課扣堂，撤回會重複扣'],
                // An overdrawn plan had none left before the return either; then only an unchanged plan goes back.
                $this->planLedger($plan) !== $done['plan_ledger'] && $plan->computeRemainingFromLedger(true) < 1
                    => ['plan_has_no_lesson_left', '退回的那一堂已經用掉，方案沒有剩餘堂數可以扣回'],
                !$planOld['matches_ledger'] => self::PLAN_DIFFERS,
                default => null,
            };
            if ($refusal !== null) {
                return $this->refused($lessonId, $dryRun, $refusal);
            }
            $recounted = SessionDeductionService::batchExpectedUsedSessions([$courseId])[$courseId] ?? -1;
            $version = $this->version("undo:{$correlationId}", $lessonId, $course, $plan, $basis);

            $note = $this->note('總部撤回：已取消堂次的扣堂恢復', $basis);
            if ($done['debit']['course'] === 1) {
                SessionDeductionService::deductForSession($courseId, $lessonId, self::SOURCE, $actorId, $note, $done['row_minutes']);
            } else {
                PackageDeductionService::deductUnderSlotRule($planId, $courseId, $lessonId, self::SOURCE, $actorId, $note);
                PackageDeductionService::recomputeCounters($planId);
            }
            $this->recountCourse($course);
            // Counts nobody touched since go back to the very numbers they were; others may only move by this lesson.
            if ($before['StudentClass'] != $done['counters']['after']['StudentClass']
                && !$this->courseMovedByThisLessonOnly($course, -1, $recounted, $before, $this->counters($course, $plan))) {
                throw new RollbackWithResult($this->refused($lessonId, $dryRun, self::COURSE_DIFFERS));
            }
            ClassSessionHqCorrection::putBackCounters($done['counters']['before'], $done['counters']['after'], $before);
            if ($this->debit($lessonId, $course, $plan) !== $done['debit']) {
                throw new \RuntimeException("Lesson {$lessonId}: the restored debit differs from the returned one; rolling back.");
            }

            $body = $this->answer($lessonId, $dryRun, $course, $plan, $old, $planOld);
            $expected = $this->token($version, $body);
            if (!$dryRun && !hash_equals($expected, (string) $token)) {
                throw new RollbackWithResult($this->stale());
            }
            if ($dryRun) {
                throw new RollbackWithResult(['status' => 200, 'body' => $body + ['preview_token' => $expected]]);
            }

            return ['status' => 200, 'body' => $body + ['correlation_id' => $this->audit(self::UNDONE, $lessonId, $campusId, $actorId, $basis, $correlationId)]];
        });
    }

    /**
     * Lesson, contract, the plan's other contracts, plan, student; locking reads only. The deduction services lock the plan's
     * contracts before the plan too.
     * @return array{0: ?ClassSession, 1: ?StudentClass, 2: ?CoursePackage, 3: ?int} the student's campus last
     */
    private function lock(int $lessonId): array
    {
        $lesson = ClassSession::query()->whereKey($lessonId)->lockForUpdate()->first();
        $course = StudentClass::query()->whereKey((int) $lesson?->getAttribute('StudentClassID'))->lockForUpdate()->first();
        $planId = (int) $course?->getAttribute('PackageID');
        if ($planId > 0) {
            StudentClass::query()->where('PackageID', $planId)->orderBy('ID')->lockForUpdate()->pluck('ID');
        }
        $plan = $planId > 0 ? CoursePackage::query()->whereKey($planId)->lockForUpdate()->first() : null;
        $campus = $course === null ? null : Student::query()->whereKey($course->getAttribute('StudentID'))->lockForUpdate()->value('CampusID');

        return [$lesson, $course, $plan, $campus === null ? null : (int) $campus];
    }

    /**
     * The rules a return and its undo share.
     * @return array{0: string, 1: string}|null
     */
    private function refusal(ClassSession $lesson, StudentClass $course, ?CoursePackage $plan, ?int $campusId, int $reportId): ?array
    {
        $lessonId = (int) $lesson->id;

        return match (true) {
            strtolower(trim((string) $lesson->Status)) !== 'cancelled' => ['lesson_not_cancelled', '只能退回已取消堂次的扣堂'],
            $plan === null => ['no_shared_plan', '這堂課的合約沒有連到共用方案'],
            !$plan->isOwnedBy((int) $course->getAttribute('StudentID'), $campusId) || $course->teachingCampusId() !== $campusId
                => ['plan_not_owned', '課程和方案不是同一位學生、同一分校'],
            !BugReport::query()->whereKey($reportId)->where('CampusID', $campusId)->sharedLock()->exists() => ['report_of_another_campus', '回報編號不是這個分校的回報'],
            $plan->getAttribute('billing_mode') !== CoursePackage::BILLING_MODE_SESSION => ['plan_not_lesson_count', '這個方案不是堂數制，沒有可以退回的堂數'],
            $plan->stop || !$plan->enabled || (string) $plan->getAttribute('closed_reason') !== '' => ['plan_closed', '這個方案已停用或結案，堂數不能再變動'],
            $course->isUsageSettlementLocked() || (string) $course->getAttribute('closed_reason') !== '' => ['contract_settled', "合約 #{$course->getKey()} 已結清或結案，堂數不能再變動"],
            StudentSignIn::query()->active()->where('ClassSessionID', $lessonId)->sharedLock()->exists() => ['lesson_has_sign_in', '這堂課還有有效的簽到，請先核對是否真的沒上'],
            LearningRecord::query()->where('ClassSessionID', $lessonId)->whereNull('VoidedAt')->where('Status', 'approved')->sharedLock()->exists()
                => ['lesson_has_approved_record', '這堂課還有已核准的評量，請先核對是否真的沒上'],
            isset(SessionDeductionMismatches::foreignEvidence(null, $lessonId)['lessons'][$lessonId]) => ['linked_to_other_student', '這堂課的紀錄連到別的學生，請先釐清'],
            ClassSessionHqCorrection::monthLocked([$lessonId], [(int) $campusId], (string) $lesson->SessionDate) => ['month_locked', '這個月的薪資或帳務已結算，不能再改'],
            default => null,
        };
    }

    /**
     * What the lesson still has open: debits and minutes on its contract, lessons on its plan. Null when a row is on another one.
     * @return array{course: int, minutes: int, plan: int}|null
     */
    private function debit(int $lessonId, StudentClass $course, CoursePackage $plan): ?array
    {
        $unit = SessionDeductionService::billingStandardMinutes($course);
        $out = self::SETTLED;
        foreach (DB::table('session_deduction_ledger')->where('class_session_id', $lessonId)->sharedLock()->get() as $row) {
            if ((int) $row->student_class_id !== (int) $course->getKey()) {
                return null;
            }
            $sign = match ($row->event_type) {
                'deduct' => 1, 'reverse' => -1, default => 0,
            };
            $out['course'] += $sign;
            $out['minutes'] += $sign * (int) ($row->minutes ?? $unit);
        }
        foreach (DB::table('package_session_ledger')->where('class_session_id', $lessonId)->sharedLock()->get() as $row) {
            if ((int) $row->package_id !== (int) $plan->getKey() || (int) $row->student_class_id !== (int) $course->getKey()) {
                return null;
            }
            $out['plan'] += (int) $row->delta;
        }

        return $out;
    }

    /**
     * The plan is debited exactly once, and the contract once in full or not at all (a debit taken when the plan was created).
     * @param array{course: int, minutes: int, plan: int} $debit
     */
    private function isOneLesson(array $debit, StudentClass $course): bool
    {
        return $debit['plan'] === -1 && in_array($debit['course'], [0, 1], true)
            && $debit['minutes'] === $debit['course'] * SessionDeductionService::billingStandardMinutes($course);
    }

    /**
     * A recount rewrites all of the course's counts, so it could also correct a difference that is not this lesson's, unseen.
     * True when the stored count was right (or already as it is afterwards) and lessons and minutes moved by this lesson or not
     * at all. A minutes column that was never filled has no number to differ from.
     * @param int $gives 1: the lesson comes back; -1: it is debited again
     * @param int $recounted what the count should have been before the write
     * @param array{StudentClass: array<int, array<string, mixed>>, course_packages: array<int, array<string, mixed>>} $before
     * @param array{StudentClass: array<int, array<string, mixed>>, course_packages: array<int, array<string, mixed>>} $after
     */
    private function courseMovedByThisLessonOnly(StudentClass $course, int $gives, int $recounted, array $before, array $after): bool
    {
        $id = (int) $course->getKey();
        [$old, $new] = [LessonBalance::contractCounts($before, $id), LessonBalance::contractCounts($after, $id)];
        if ($old === null || $new === null || !in_array($old['used'], [$recounted, $new['used']], true)) {
            return false;
        }
        $back = $old['used'] - $new['used'];
        $buysLessons = $course->getAttribute('ScheduleMode') === 'count' && (int) $course->getAttribute('SessionCount') > 0; // else 0 stays left
        $gain = $buysLessons ? $back : 0;
        $moved = static fn (string $column, int $by): bool => $before['StudentClass'][$id][$column] === null
            || ($after['StudentClass'][$id][$column] !== null && (int) $after['StudentClass'][$id][$column] - (int) $before['StudentClass'][$id][$column] === $by);

        return in_array($back, [0, $gives], true) && $new['remaining'] - $old['remaining'] === $gain
            && $moved('RemainingMinutes', $gain * SessionDeductionService::billingStandardMinutes($course)) && $moved('PurchasedMinutes', 0);
    }

    /** A recount reopens a stopped contract that bought no lessons; returning a debit must not. */
    private function recountCourse(StudentClass $course): void
    {
        SessionDeductionService::recomputeCounters((int) $course->getKey());
        DB::table('StudentClass')->where('ID', $course->getKey())->update(['Stop' => $course->Stop]);
    }

    /** @return array{StudentClass: array<int, array<string, mixed>>, course_packages: array<int, array<string, mixed>>} */
    private function counters(StudentClass $course, CoursePackage $plan): array
    {
        return LessonBalance::stored([(int) $course->getKey()], [(int) $plan->getKey()]);
    }

    /**
     * The counts are part of what was previewed: they also follow the course's other lessons, whose rows are not in the version.
     * @param array<string, mixed> $body
     */
    private function token(string $version, array $body): string
    {
        return hash_hmac('sha256', json_encode([$version, $body['before'], $body['after']], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /**
     * What the plan holds, not capped at 0 as its counts are: lessons bought and the sum of its ledger.
     * @return array{int, int}
     */
    private function planLedger(CoursePackage $plan): array
    {
        return [(int) $plan->getAttribute('total_sessions'), (int) DB::table('package_session_ledger')->where('package_id', $plan->getKey())->sharedLock()->sum('delta')];
    }

    /** @param array{basis: string, basis_note: string, bug_report_id: int} $basis */
    private function version(string $operation, int $lessonId, StudentClass $course, CoursePackage $plan, array $basis): string
    {
        return hash('sha256', json_encode(['cancelled_debit', $operation, $lessonId, $basis,
            ClassSessionHqCorrection::version([$lessonId], [(int) $course->getKey()], [(int) $plan->getKey()])], JSON_THROW_ON_ERROR));
    }

    /** @param array{basis: string, basis_note: string, bug_report_id: int} $basis */
    private function note(string $what, array $basis): string
    {
        return mb_substr("{$what}（{$basis['basis']}，回報 #{$basis['bug_report_id']}）：{$basis['basis_note']}", 0, 255);
    }

    /**
     * Not a schedule_audit_logs row: restoring a cancelled lesson needs the cancellation to stay its latest one there.
     * The basis note is in the ledger rows; here only its hash.
     * @param array{basis: string, basis_note: string, bug_report_id: int} $basis
     * @param array<string, mixed> $restore
     */
    private function audit(string $event, int $lessonId, ?int $campusId, int $actorId, array $basis, ?string $undoes, array $restore = []): string
    {
        $id = (string) Str::uuid();
        SecurityAuditEvent::append($event, 'success', ['correlation_id' => $id, 'binding_id' => $undoes, 'actor_type' => 'user', 'actor_id' => $actorId,
            'subject_type' => 'class_session', 'subject_id' => $lessonId, 'campus_id' => $campusId],
            ['reason_code' => $basis['basis'], 'source' => 'cancelled_debit', 'reason_hash' => sha1($basis['basis_note']),
                'restore_payload' => json_encode(['lesson_id' => $lessonId, 'bug_report_id' => $basis['bug_report_id']] + $restore, JSON_THROW_ON_ERROR)], true);

        return $id;
    }

    /**
     * Counts before (as read then) and after (as they are now).
     * @param array{used: int, remaining: int}|null $course0
     * @param array{used: int, remaining: int, matches_ledger: bool} $plan0
     * @return array<string, mixed>
     */
    private function answer(int $lessonId, bool $dryRun, StudentClass $course, CoursePackage $plan, ?array $course0, array $plan0): array
    {
        $counts = static fn (?array $c, array $p): array => ['course' => ['id' => (int) $course->getKey()] + ($c ?? []),
            'plan' => ['id' => (int) $plan->getKey(), 'used' => $p['used'], 'remaining' => $p['remaining']]];

        return ['dry_run' => $dryRun, 'eligible' => true, 'refusals' => [], 'class_session_id' => $lessonId, 'before' => $counts($course0, $plan0),
            'after' => $counts(LessonBalance::lockedContractCounts((int) $course->getKey()), LessonBalance::lockedPlanCounts($plan))];
    }

    /**
     * @param array{0: string, 1: string} $refusal
     * @return array{status: int, body: array<string, mixed>}
     */
    private function refused(int $lessonId, bool $dryRun, array $refusal): array
    {
        return ['status' => $dryRun ? 200 : 422, 'body' => ['dry_run' => $dryRun, 'eligible' => false, 'class_session_id' => $lessonId,
            'refusals' => [['code' => $refusal[0], 'message' => $refusal[1]]]]];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function stale(): array
    {
        return ['status' => 409, 'body' => ['dry_run' => false, 'eligible' => false, 'code' => 'stale_preview', 'message' => '資料在預覽後有變動，或沒有帶預覽憑證，請重新預覽']];
    }
}
