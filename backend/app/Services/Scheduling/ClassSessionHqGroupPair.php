<?php

namespace App\Services\Scheduling;

use App\Models\BugReport;
use App\Models\LearningRecord;
use App\Models\StudentClass;
use App\Services\LessonBalance;
use App\Services\PackageDeductionService;
use App\Services\SessionDeductionService;
use App\Support\LearningRecordMutableOwnership;
use Illuminate\Support\Facades\DB;

/**
 * Only the explicit HQ pair flow may return a group debit, and only if no handoff
 * is possible. All reads are current, in the caller's transaction. No writes here.
 */
final class ClassSessionHqGroupPair
{
    /**
     * @param array{keep:int,drop:int,basis:array<string,mixed>} $pair
     * @return array{package_id:int,used_before:int,used_after:int,remaining_before:int,remaining_after:int,member_used_before:int,member_remaining_before:int,version:string}|null
     */
    public static function inspect(array $pair, StudentClass $course, StudentClass $kept, int $campus): ?array
    {
        $student = (int) $course->StudentID;
        $package = (int) $course->PackageID;
        $keep = $pair['keep'];
        $drop = $pair['drop'];
        if ($student < 1 || $campus < 1 || $package < 1 || (int) $kept->StudentID !== $student
            || (int) $kept->PackageID !== 0 || !$kept->Paid || $kept->isWaived() || $kept->isUsageSettlementLocked()
            || (int) $kept->SessionDuration !== (int) $course->SessionDuration || (int) $course->SessionDuration <= 0
            || $course->isWaived() || !$course->Paid || $course->Stop || $course->isUsageSettlementLocked()
            || (int) $course->SubjectID < 1 || (int) $course->SubjectID !== (int) $kept->SubjectID
            || $course->ScheduleMode !== 'count' || $kept->ScheduleMode !== 'count'
            || $course->teachingCampusId() !== $campus || $kept->teachingCampusId() !== $campus
            || ($pair['basis']['basis'] ?? '') !== 'director_statement'
            || !BugReport::query()->whereKey((int) ($pair['basis']['bug_report_id'] ?? 0))->where('CampusID', $campus)->sharedLock()->exists()) {
            return null;
        }

        // The retained standalone lesson must already have been signed, evaluated and
        // charged once. Never repoint teachers, void a second sign-in or discard writing.
        $signs = DB::table('StudentSingIn')->whereIn('ClassSessionID', [$keep, $drop])->sharedLock()->get();
        $charges = DB::table('session_deduction_ledger')->whereIn('class_session_id', [$keep, $drop])->sharedLock()->get();
        if ($signs->count() !== 1 || (int) $signs[0]->ClassSessionID !== $keep || $signs[0]->VoidedAt !== null
            || (int) $signs[0]->StudentID !== $student || (int) $signs[0]->StudentClassID !== (int) $kept->getKey()
            || !in_array($signs[0]->Status, ['present', 'late'], true) || !$signs[0]->SessionDeducted
            || $charges->count() !== 1 || (int) $charges[0]->class_session_id !== $keep
            || (int) $charges[0]->student_class_id !== (int) $kept->getKey() || $charges[0]->event_type !== 'deduct'
            || ($charges[0]->minutes !== null && (int) $charges[0]->minutes !== SessionDeductionService::billingStandardMinutes($kept))
            || DB::table('package_session_ledger')->where('class_session_id', $keep)->sharedLock()->exists()
            || !($assessment = LearningRecordMutableOwnership::protectedRecordForSession($keep, true))
            || !LearningRecordMutableOwnership::isFilledAndApproved($assessment)
            || (int) $assessment->StudentClassID !== (int) $kept->getKey() || (int) $assessment->StudentID !== $student) {
            return null;
        }
        $records = LearningRecord::query()->where('ClassSessionID', $drop)->sharedLock()->get();
        foreach ($records as $record) {
            if ($record->Status !== 'pending' || $record->ApprovedAt !== null || $record->VoidedAt !== null
                || (int) $record->StudentID !== $student || (int) $record->StudentClassID !== (int) $course->getKey()
                || LearningRecordMutableOwnership::isFilledByTeacher($record)) {
                return null;
            }
        }
        $packageRows = DB::table('package_session_ledger')->where('class_session_id', $drop)->sharedLock()->get();
        if ($packageRows->count() !== 1 || (int) $packageRows[0]->package_id !== $package
            || (int) $packageRows[0]->student_class_id !== (int) $course->getKey() || (int) $packageRows[0]->delta !== -1) {
            return null;
        }
        // Recounting must not silently correct pre-existing discrepancies on
        // the member as a side effect of returning one plan credit.
        $memberId = (int) $course->getKey();
        $counts = LessonBalance::lockedContractCounts($memberId);
        $memberUsed = $counts['used'] ?? -1;
        $memberLeft = $counts['remaining'] ?? -1;
        if ($memberUsed < 1 || $memberLeft < 0 || $memberUsed + $memberLeft !== (int) $course->SessionCount
            || (int) (SessionDeductionService::batchExpectedUsedSessions([$memberId])[$memberId] ?? -1) !== $memberUsed) {
            return null;
        }
        $state = self::current($package, $student, $campus, $keep, $drop, false);
        if ($state === null || $state['used'] < 1) {
            return null;
        }

        return [
            'package_id' => $package, 'used_before' => $state['used'], 'used_after' => $state['used'] - 1,
            'remaining_before' => $state['remaining'], 'remaining_after' => $state['remaining'] + 1,
            'member_used_before' => $memberUsed, 'member_remaining_before' => $memberLeft,
            'version' => hash('sha256', json_encode([$state['version'], $pair['basis']], JSON_THROW_ON_ERROR)),
        ];
    }

    /** @param array{member_used_before:int,member_remaining_before:int} $estimate */
    public static function memberMatches(int $courseId, array $estimate, bool $cancelled): bool
    {
        $member = LessonBalance::lockedContractCounts($courseId);
        $returned = $cancelled ? 1 : 0;

        return $member !== null && $member['used'] === $estimate['member_used_before'] - $returned
            && $member['remaining'] === $estimate['member_remaining_before'] + $returned;
    }

    /**
     * Rechecked after cancellation, before undo and after undo. Include member
     * ownership and both sides' lesson IDs; unrelated lessons cannot inherit the slot.
     * @return array{used:int,remaining:int,version:string}|null
     */
    public static function current(int $package, int $student, int $campus, int $keep, int $drop, bool $cancelled): ?array
    {
        $plan = DB::table('course_packages')->where('id', $package)->lockForUpdate()->first();
        if (!$plan || (int) $plan->student_id !== $student || (int) $plan->campus_id !== $campus
            || !$plan->enabled || $plan->stop || !$plan->paid || $plan->billing_mode !== 'count' || $plan->class_type !== 'one_on_two') {
            return null;
        }
        $members = DB::table('StudentClass')->where('PackageID', $package)->orderBy('ID')->sharedLock()
            ->get(['ID', 'StudentID', 'SubjectID', 'ClassType', 'teaching_campus_id', 'ScheduleMode', 'Stop']);
        foreach ($members as $member) {
            if ((int) $member->StudentID !== $student || $member->ClassType !== $plan->class_type
                || $member->ScheduleMode !== 'count' || (int) ($member->teaching_campus_id ?? $campus) !== $campus) {
                return null;
            }
        }
        $lessons = DB::table('ClassSession')->whereIn('id', [$keep, $drop])->sharedLock()->get()->keyBy('id');
        $a = $lessons->get($keep);
        $b = $lessons->get($drop);
        if (!$a || !$b || $a->SessionDate !== $b->SessionDate || $a->StartTime !== $b->StartTime
            || $a->EndTime !== $b->EndTime || !$b->StartTimeHM || !$b->EndTime || $b->StartTime >= $b->EndTime
            || !in_array($a->Status, ['attended', 'late'], true) || $b->Status !== ($cancelled ? 'cancelled' : 'attended')
            || !$members->contains('ID', $b->StudentClassID) || $members->contains('ID', $a->StudentClassID)) {
            return null;
        }

        // Check even scheduled or cancelled siblings. They can become eligible to
        // carry the charge later. Include detached ledger rows when checking the slot.
        $courses = DB::table('StudentClass')->where('StudentID', $student)->orderBy('ID')->sharedLock()->pluck('ID');
        $another = DB::table('ClassSession')->whereIn('StudentClassID', $courses)
            ->where('SessionDate', $b->SessionDate)->whereNotIn('id', [$keep, $drop])
            ->where(static fn ($q) => $q->where('StartTimeHM', $b->StartTimeHM)
                ->orWhere(static fn ($q) => $q->where('StartTime', '<', $b->EndTime)->where('EndTime', '>', $b->StartTime)))
            ->sharedLock()->exists();
        if ($another || PackageDeductionService::slotNet($package, [$b->SessionDate, $b->StartTimeHM], $drop, true) !== 0) {
            return null;
        }
        // Let MySQL use the package index. Sorting this locking read can scan
        // another plan's rows. The derived balances are keyed and sorted below.
        $ledger = DB::table('package_session_ledger')->where('package_id', $package)->sharedLock()
            ->get(['id', 'class_session_id', 'student_class_id', 'delta']);
        $stored = LessonBalance::stored([], [$package])['course_packages'][$package] ?? [];
        $used = (int) ($stored['used_sessions'] ?? -1);
        $remaining = (int) ($stored['remaining_sessions'] ?? -1);
        if ($used < 0 || $remaining < 0 || $used + $remaining !== (int) $plan->total_sessions || $used !== -(int) $ledger->sum('delta')
            || (int) $ledger->where('class_session_id', $drop)->sum('delta') !== ($cancelled ? 0 : -1)) {
            return null;
        }
        // Undo is append-only. A different lesson reversed and then restored must
        // not prevent undoing this pair. Compare other entries by owner + net,
        // never by the plan total alone. Pin this pair's full records including IDs.
        $nets = [];
        foreach ($ledger as $entry) {
            $key = $entry->student_class_id . ':' . $entry->class_session_id;
            $nets[$key] = ($nets[$key] ?? 0) + (int) $entry->delta;
        }
        ksort($nets);
        $pair = ClassSessionHqCorrection::version([$keep, $drop], [], []);
        $contracts = DB::table('StudentClass')->whereIn('ID', [$a->StudentClassID, $b->StudentClassID])
            ->orderBy('ID')->sharedLock()->get(['ID', 'StudentID', 'SubjectID', 'TeacherID', 'ClassType', 'Paid', 'PackageID',
                'SessionDuration', 'teaching_campus_id', 'Stop', 'closed_reason', 'ScheduleMode']);
        $keepSubject = (int) ($a->SubjectID ?? $contracts->firstWhere('ID', $a->StudentClassID)?->SubjectID);
        $dropSubject = (int) ($b->SubjectID ?? $contracts->firstWhere('ID', $b->StudentClassID)?->SubjectID);
        if ($keepSubject < 1 || $keepSubject !== $dropSubject) {
            return null;
        }

        $version = hash('sha256', json_encode([$members, $contracts, $nets, $plan->total_sessions, $pair], JSON_THROW_ON_ERROR));

        return compact('used', 'remaining', 'version');
    }
}
