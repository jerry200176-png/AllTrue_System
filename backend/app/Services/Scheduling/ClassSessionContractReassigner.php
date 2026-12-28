<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\ClassSessionReassignment;
use App\Models\CoursePackage;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\AttendanceSubjectGuard;
use App\Services\HeldClassSessionOverlap;
use App\Services\LessonBalance;
use App\Services\PackageDeductionService;
use App\Services\SessionDeductionService;
use App\Services\SubstituteScheduleService;
use App\Support\LearningRecordMutableOwnership;
use Illuminate\Support\Facades\DB;

/**
 * Moves one session (+ sign-in / ledger / learning record) to another contract of the same
 * student+subject, closed ones included (raw query builder: Eloquent guards block settled
 * contracts). Counters via SessionDeductionService; money untouched. `$dryRun` rolls back after
 * computing before/after. Moving back is the undo. Shared by the calendar's 改到其他合約 and
 * exact-case POP repairs (#4554); the caller checks access.
 *
 * One exception to same-subject: two courses drawing on the same count plan (shared pool). A director who
 * has the pool's other teacher take a lesson is really teaching the other subject, so the lesson may move to
 * that teacher's course in the pool. The pool balance does not change; the substitute pair is retired.
 *
 * $assignedTeacherId: a writer is giving the lesson to that teacher now. With $onlyIfTeaching (roll call) it may only
 * follow the timetable, never change it: under the locks that teacher must still teach it and the target still be unique.
 */
final class ClassSessionContractReassigner
{
    public const STATUSES = ['attended', 'completed', 'late', 'absent', 'leave', 'scheduled', 'cancelled'];

    /** #6665, head office only (ClassSessionWaivedMove): a held lesson leaves a 確認不收 contract, which counted it once whatever its evidence; so must the plan. */
    public const OUT_OF_WAIVED = 'out';
    /** The undo of OUT_OF_WAIVED: the lesson was there before, so its evaluation's teacher and its debits are not judged again. */
    public const BACK_TO_WAIVED = 'back';

    /**
     * @return array{error: string, conflict?: array<string, mixed>, existing_lesson?: array{course_id: int, session_id: int|null}}|array{locked: true}|array{old_student_class_id: int, new_student_class_id: int, before: array<string, mixed>, after: array<string, mixed>, warnings: list<string>}
     */
    public function reassign(int $sessionId, int $newId, string $reason, ?int $actorId, bool $dryRun, ?int $assignedTeacherId = null, bool $onlyIfTeaching = false, ?string $waived = null): array
    {
        DB::beginTransaction();
        try {
            $session = ClassSession::query()->where('id', $sessionId)->lockForUpdate()->first();
            $oldId = (int) ($session->StudentClassID ?? 0);
            $contracts = StudentClass::query()->whereIn('ID', [$oldId, $newId])->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
            $old = $contracts->get($oldId);
            $new = $contracts->get($newId);
            // Lock packages before the first plain read so REPEATABLE READ snapshots are newer than package locks (TD-102/TD-104).
            $oldPkgId = (int) ($old?->getAttribute('PackageID') ?? 0);
            $newPkgId = (int) ($new?->getAttribute('PackageID') ?? 0);
            $pkgIds = array_values(array_unique(array_filter([$oldPkgId, $newPkgId], static fn (int $id): bool => $id > 0)));
            if ($pkgIds !== []) {
                sort($pkgIds);
                CoursePackage::query()->whereIn('id', $pkgIds)->orderBy('id')->lockForUpdate()->get(['id']);
            }

            $error = null;
            if (!$old) {
                $error = '找不到堂次目前所屬的課程合約';
            } elseif (!$new) {
                $error = '找不到目標課程合約';
            } elseif ($newId === $oldId) {
                $error = '目標課程合約與目前課程合約相同，無需改派。';
            } elseif (($old->isTerminalMoneyClosure() && !($waived === self::OUT_OF_WAIVED && $old->isWaived()))
                || ($new->isTerminalMoneyClosure() && !($waived === self::BACK_TO_WAIVED && $new->isWaived()))) {
                $error = '確認不收的合約不能改派堂次。';
            } elseif ((int) $new->getAttribute('StudentID') !== (int) $old->getAttribute('StudentID')) {
                $error = '新舊課程合約的學生或科目不一致，拒絕改派。';
            } elseif ((int) $new->getAttribute('SubjectID') !== (int) $old->getAttribute('SubjectID')
                && is_string($pair = self::poolSubjectMove($session, $old, $new, $assignedTeacherId, $onlyIfTeaching))) {
                $error = $pair;
            } elseif ($waived !== self::BACK_TO_WAIVED && ($lockedLr = LearningRecordMutableOwnership::protectedRecordForSession((int) $session->id, true))
                && (int) $lockedLr->TeacherID !== (int) $new->getAttribute('TeacherID')) {
                // #3824: compare the assessment's recorded teacher, not the two contract defaults (review r4247040032).
                DB::rollBack();

                return ['locked' => true]; // #3824
            } elseif (!in_array(strtolower((string) $session->Status), self::STATUSES, true)) {
                $error = '此堂次狀態（' . $session->Status . '）不支援改派合約。';
            } elseif (strtolower((string) $session->Status) !== 'cancelled' && ($sameSlot = ClassSession::query()->where('StudentClassID', $newId)
                ->whereDate('SessionDate', $session->SessionDate)
                ->where('StartTime', $session->StartTime)
                ->where('id', '!=', $session->id)
                ->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'cancelled'))
                ->limit(2)->pluck('id'))->isNotEmpty()) {
                // #6783. Only after the teacher, student, subject and home-campus checks above. Never choose
                // between duplicate rows. The director can open the course to compare them without a write.
                if ($assignedTeacherId !== null && !$onlyIfTeaching && isset($pair)) {
                    $subject = $new->displaySubjectName();
                    $when = substr((string) $session->SessionDate, 0, 10) . ' ' . substr((string) $session->StartTime, 0, 5);
                    DB::rollBack();

                    return [
                        'error' => "同方案的{$subject}在 {$when} 已有堂次。這次沒有換老師，請先核對原課。",
                        'existing_lesson' => ['course_id' => $newId, 'session_id' => $sameSlot->count() === 1 ? (int) $sameSlot->first() : null],
                    ];
                }
                $error = '目標合約同一日期／時段已有其他有效堂次，拒絕改派。';
            } elseif ($conflict = app(HeldClassSessionOverlap::class)->moveConflict($session, $oldId, $newId)) {
                DB::rollBack(); // #6665: the update below goes past the model's guard

                return ['error' => $conflict->getMessage(), 'conflict' => $conflict->toResponseArray()];
            }
            if ($error) {
                DB::rollBack();

                return ['error' => $error];
            }

            $plan = static fn (): ?array => app(LessonBalance::class)->forPlans([$newPkgId ?: $oldPkgId])[$newPkgId ?: $oldPkgId] ?? null; // entered, else left
            $before = ['old' => self::summary($old), 'new' => self::summary($new), 'plan' => $plan()];
            $stops = [$oldId => $old->getAttribute('Stop'), $newId => $new->getAttribute('Stop')];
            // Determine authoritative charge state before reversing anything (preserve uncharged `completed` lessons and
            // package-seeded `absent` lessons whose sole debit lives in package_session_ledger).
            $ledgerNet = (int) (DB::table('session_deduction_ledger')
                ->where('class_session_id', $session->id)
                ->selectRaw("SUM(CASE WHEN event_type = 'deduct' THEN 1 ELSE 0 END) - SUM(CASE WHEN event_type = 'reverse' THEN 1 ELSE 0 END) as net")
                ->value('net') ?? 0);
            $hasDeductedSignIn = DB::table('StudentSingIn')
                ->where('ClassSessionID', $session->id)
                ->whereNull('VoidedAt')
                ->where('SessionDeducted', 1)
                ->exists();
            $hasOldPackageDebit = PackageDeductionService::hasPackageDebit($oldPkgId, (int) $session->id);
            $isCharged = $waived === self::OUT_OF_WAIVED || in_array(strtolower((string) $session->Status), ['attended', 'late'], true)
                || $hasDeductedSignIn
                || $ledgerNet > 0
                || $hasOldPackageDebit;

            DB::table('ClassSession')->where('id', $session->id)->update(['StudentClassID' => $newId, 'updated_at' => now()]
                // A lesson that carries its own subject follows the course it now belongs to (timeline, learning plan).
                + (isset($pair) && $session->SubjectID !== null ? ['SubjectID' => (int) $new->getAttribute('SubjectID')] : []));
            // A cross-subject move means the target course's teacher taught it: the sign-in says so too, or part-time
            // pay would fall back to the old course's teacher once the substitute pair is retired.
            DB::table('StudentSingIn')->where('ClassSessionID', $session->id)->update(['StudentClassID' => $newId]
                + (isset($pair) ? ['SubjectID' => (int) $new->getAttribute('SubjectID')] : []));
            if (isset($pair)) {
                DB::table('StudentSingIn')->where('ClassSessionID', $session->id)->whereNull('VoidedAt')
                    ->update(['TeacherID' => (int) $new->getAttribute('TeacherID')]);
            }
            if (isset($pair) && is_array($pair) && $pair !== []) {
                SubstituteScheduleService::retireForCorrection($pair, $oldId, now()->toDateTimeString());
            }
            DB::table('session_deduction_ledger')->where('class_session_id', $session->id)->update(['student_class_id' => $newId]);
            // Preserve package-only charge evidence (e.g. creation-seeded absent lesson) when leaving the source package,
            // whether moving to a plain contract or to a group package whose target slot suppresses a duplicate debit.
            if ($waived !== self::BACK_TO_WAIVED && $oldPkgId !== $newPkgId && $hasOldPackageDebit && $ledgerNet <= 0 && !$hasDeductedSignIn) {
                DB::table('session_deduction_ledger')->insert([
                    'student_class_id' => $newId,
                    'class_session_id' => (int) $session->id,
                    'event_type' => 'deduct',
                    'source' => 'attendance',
                    'created_by' => $actorId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            // in-app #499: a teacher-filled assessment locks the teacher (checked above), so no snapshot / refill step remains.
            // With an assigned teacher there was no substitute step to hand the assessment over; a filled one by
            // someone else was refused above, so what is left is theirs to write.
            DB::table('LearningRecord')->where('ClassSessionID', $session->id)->update(['StudentClassID' => $newId]
                + ($assignedTeacherId !== null ? ['TeacherID' => (int) $new->getAttribute('TeacherID')] : []));
            ClassSession::resetSettlementLockCache();

            SessionDeductionService::recomputeCounters($oldId);
            SessionDeductionService::recomputeCounters($newId);
            PackageDeductionService::syncReassignedSession(
                (int) $session->id,
                $oldId,
                $oldPkgId,
                $newId,
                $newPkgId,
                $isCharged,
                $actorId,
                $reason
            );
            foreach ($stops as $cid => $stop) {
                DB::table('StudentClass')->where('ID', $cid)->update(['Stop' => $stop]);
            }
            $after = [
                'old' => self::summary(StudentClass::query()->where('ID', $oldId)->first()),
                'new' => self::summary(StudentClass::query()->where('ID', $newId)->first()),
                'plan' => $plan(),
            ];

            $warnings = [];
            foreach (['old' => '原', 'new' => '目標'] as $k => $label) {
                $rem = $after[$k]['remaining_sessions'];
                if (($after[$k]['closed'] && $rem > 0) || (!$after[$k]['closed'] && $rem < 0)) {
                    $warnings[] = "{$label}合約 #{$after[$k]['id']} " . ($rem > 0 ? "已結束但仍剩 {$rem} 堂" : '剩餘堂數為負') . '，請確認。';
                }
            }

            if ($dryRun) {
                DB::rollBack();
                ClassSession::resetSettlementLockCache();
            } else {
                ClassSessionReassignment::create([
                    'class_session_id' => $session->id,
                    'old_student_class_id' => $oldId,
                    'new_student_class_id' => $newId,
                    'reason' => $reason,
                    'performed_by' => $actorId,
                    'created_at' => now(),
                ]);
                SecurityAuditEvent::append('class_session.contract_reassigned', 'success', [
                    'actor_type' => 'user', 'actor_id' => $actorId,
                    'subject_type' => 'class_session', 'subject_id' => $session->id,
                    'campus_id' => (int) Student::query()->where('id', $old->getAttribute('StudentID'))->value('CampusID'),
                ], ['reason_hash' => sha1($reason), 'source' => "sc{$oldId}->sc{$newId}"]);
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            ClassSession::resetSettlementLockCache();
            throw $e;
        }

        return [
            'old_student_class_id' => $oldId,
            'new_student_class_id' => $newId,
            'before' => $before,
            'after' => $after,
            'warnings' => $warnings,
        ];
    }

    /**
     * #6530: a shared pool's lesson follows who teaches it. The one running course of the same pool that this teacher
     * teaches, or null (none, or two: never guess). Writers that give a lesson to a teacher ask ruleForTeacher().
     */
    public static function substituteTarget(StudentClass $old, int $teacherId): ?int
    {
        $targets = self::poolPeers($old)->filter(fn (StudentClass $c): bool => (int) $c->getAttribute('TeacherID') === $teacherId
            && (int) $c->getAttribute('Stop') === 0)->values();

        return $targets->count() === 1 ? (int) $targets[0]->getKey() : null;
    }

    /** Refusals of ruleForTeacher(): this writer cannot move the lesson itself / nobody can tell which course it is. */
    public const USE_SUBSTITUTE = '這位老師教的是同方案的另一科。要換老師請用「指定代課」，系統會把這堂改記到他那一科；要加課或補課，請到他那一科的課程安排。';
    public const UNCLEAR = '這位老師教的是同方案的另一科，但系統無法確定這堂要算哪一門課（那一科已結束、不只一門，或不在本分校上課）。請先核對方案中的課程。';

    /**
     * #6530, the one rule for every write that gives a lesson of $course to $teacherId (Founder 2026-12-23: a shared
     * pool's lesson follows who teaches it, whatever subjects the teacher is set up for).
     *
     * @return int|string|null null: nothing special; int: the lesson must become this course's; string: refuse, and why
     */
    public static function ruleForTeacher(StudentClass $course, int $teacherId): int|string|null
    {
        if ($teacherId <= 0 || (int) $course->getAttribute('PackageID') <= 0 || (int) $course->getAttribute('TeacherID') === $teacherId) {
            return null;
        }
        $theirs = StudentClass::query()->where('PackageID', $course->getAttribute('PackageID'))
            ->where('StudentID', $course->getAttribute('StudentID'))->where('TeacherID', $teacherId)
            ->where(fn ($q) => $q->whereNull('ClassType')->orWhere('ClassType', '<>', 'tutoring'))->pluck('SubjectID');
        // Not one of the pool's teachers, or one who also teaches this very subject in it: an ordinary substitute.
        if ($theirs->isEmpty() || $theirs->contains(fn ($s) => (int) $s === (int) $course->getAttribute('SubjectID'))
            || $course->getAttribute('ClassType') === 'tutoring'
            || CoursePackage::query()->whereKey($course->getAttribute('PackageID'))->value('billing_mode') !== 'count') {
            return AttendanceSubjectGuard::incompatible($course, $teacherId) ? AttendanceSubjectGuard::MOVE : null;
        }

        return self::substituteTarget($course, $teacherId) ?? self::UNCLEAR;
    }

    /** ruleForTeacher() for a writer that cannot move the lesson itself: the sentence to refuse with, or null. */
    public static function refusalForTeacher(?StudentClass $course, int $teacherId): ?string
    {
        $rule = $course ? self::ruleForTeacher($course, $teacherId) : null;

        return is_int($rule) ? self::USE_SUBSTITUTE : $rule;
    }

    /**
     * #6530 S2: marking attendance for a lesson the timetable gives to the pool's other teacher. [course to move it to,
     * that teacher]; a sentence when nobody can tell which course it is, so it must not be recorded; null to record it as it is.
     *
     * @return array{int,int}|string|null
     */
    public static function attendanceTarget(StudentClass $course, string $date, string $startTime): array|string|null
    {
        if ((int) $course->getAttribute('PackageID') <= 0) {
            return null;
        }
        $teacher = SubstituteScheduleService::teacherForOccurrence((int) $course->getKey(), $date, (int) $course->getAttribute('TeacherID'), $startTime);
        $rule = self::ruleForTeacher($course, $teacher);

        return is_int($rule) ? [$rule, $teacher] : $rule;
    }

    /** Other courses of the same count plan (shared pool) with a different subject; the only cross-subject targets. */
    public static function poolPeers(StudentClass $old): \Illuminate\Support\Collection
    {
        $pkg = (int) ($old->getAttribute('PackageID') ?? 0);
        if ($pkg <= 0 || CoursePackage::query()->whereKey($pkg)->value('billing_mode') !== 'count') {
            return collect();
        }

        // Paid per-lesson courses taught at the student's own campus only: never a free study hall, a monthly course,
        // or a cross-campus course (the substitute lookup decides by the home campus).
        $home = (int) DB::table('Student')->where('id', $old->getAttribute('StudentID'))->value('CampusID');
        $plain = static fn (StudentClass $c): bool => $c->getAttribute('ScheduleMode') === 'count'
            && $c->getAttribute('ClassType') !== 'tutoring' && $c->teachingCampusId() === $home;
        if (!$plain($old)) {
            return collect();
        }

        return StudentClass::query()->where('PackageID', $pkg)->where('StudentID', $old->getAttribute('StudentID'))
            ->where('SubjectID', '!=', $old->getAttribute('SubjectID'))->orderBy('ID')->get()->filter($plain)->values();
    }

    /**
     * Cross-subject move inside one shared pool. Returns a refusal, or the live substitute pair to retire
     * ([] when the target teacher already is the lesson's own teacher). Rows are locked for the write.
     *
     * @return string|array{}|array{campus:int,anchor:int,substitute:int,moved:bool}
     */
    private static function poolSubjectMove(ClassSession $session, StudentClass $old, StudentClass $new, ?int $assignedTeacherId = null, bool $onlyIfTeaching = false): string|array
    {
        if (!self::poolPeers($old)->contains(fn (StudentClass $c) => (int) $c->getKey() === (int) $new->getKey())) {
            return '新舊課程合約的學生或科目不一致，拒絕改派。';
        }
        $oldId = (int) $old->getKey();
        $target = (int) $new->getAttribute('TeacherID');
        $date = substr((string) $session->SessionDate, 0, 10);
        // Never guess the subject: the lesson must already be taught by the target course's own teacher.
        $teacher = SubstituteScheduleService::teacherForOccurrence($oldId, $date, (int) $old->getAttribute('TeacherID'), (string) $session->StartTime, true);
        // The request was about this one teacher; the course may have been given to someone else since it was read.
        if ($assignedTeacherId !== null && $assignedTeacherId !== $target) {
            return '方案中這門課的老師剛剛有變動，請重新整理後再試。';
        }
        if ($onlyIfTeaching && ($teacher !== $target || self::substituteTarget($old, $target) !== (int) $new->getKey())) {
            return '這堂課的老師或方案的課程剛剛有變動，請重新整理後再點名。';
        }
        // Pay already locked for the month is never changed by a side effect; an administrator corrects it on purpose.
        if ($assignedTeacherId !== null && DB::table('payroll_run_lines as l')->join('payroll_runs as r', 'r.id', '=', 'l.run_id')
            ->where('l.class_session_id', $session->id)->where('r.status', 'locked')->exists()) {
            return '這堂課的鐘點已經結算，系統不自動改成另一科。請回報由系統管理員處理。';
        }
        // #6530: the target course's teacher is being assigned. A plain lesson simply becomes that teacher's own; one
        // that was moved here or already has a substitute gives up that one row first.
        if ($target > 0 && $assignedTeacherId === $target) {
            if (!SubstituteScheduleService::hasLiveRowAtSlot($oldId, $date, (string) $session->StartTime)) {
                return [];
            }

            // Any other live row (on leave, a make-up) would stay on the old course as a ghost lesson: that needs a person.
            return SubstituteScheduleService::livePairForCorrection($oldId, $date, (string) $session->StartTime, $teacher)
                ?? '這堂課請假、補課或有多筆調課紀錄，系統不能直接改成另一科。請回報由系統管理員處理。';
        }
        if ($target <= 0 || $teacher !== $target) {
            return '這堂課當天的老師不是目標課程的老師，不能改成另一科。請先確認當天由誰上課。';
        }
        if ($target === (int) $old->getAttribute('TeacherID')) {
            return [];
        }
        return SubstituteScheduleService::livePairForCorrection($oldId, $date, (string) $session->StartTime, $target)
            ?? '這堂課的代課紀錄不是單純的一筆，系統不自動改科目。請回報由系統管理員處理。';
    }

    /** @return array<string, mixed> */
    public static function summary(StudentClass $c): array
    {
        $closed = (int) $c->getAttribute('Stop') === 1 || $c->isUsageSettlementLocked() || trim((string) $c->getAttribute('closed_reason')) !== '';

        return [
            'id' => (int) $c->getKey(),
            'start_date' => substr((string) $c->getAttribute('StartDate'), 0, 10) ?: null,
            'end_date' => substr((string) $c->getAttribute('EndDate'), 0, 10) ?: null,
            'session_count' => (int) $c->getAttribute('SessionCount'),
            'used_sessions' => (int) $c->getAttribute('UsedSessions'),
            'remaining_sessions' => (int) $c->getAttribute('RemainingSessions'),
            'closed' => $closed,
            'subject_name' => (string) (DB::table('Subject')->where('id', $c->getAttribute('SubjectID'))->value('Subject_Name') ?? ''),
        ];
    }
}
