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
 * is possible. All reads are current, in the caller's transaction. Nothing it writes is kept.
 */
final class ClassSessionHqGroupPair
{
    /** Why inspect() refuses. The caller keeps its one refusal code; this is what was actually found. */
    private const REASONS = [
        'ownership_unknown' => '缺少學生、分校或共用方案的歸屬，無法核對',
        'other_student' => '兩堂課的合約不是同一位學生',
        'kept_in_a_plan' => '要留下的那堂也在共用方案裡；這裡只處理「留下單獨合約那堂、退回方案那堂」',
        'contract_unpaid' => '其中一份合約還沒有繳清',
        'contract_closed' => '其中一份合約已結清、確認不收，或方案裡的那門課已停課',
        'lesson_length_differs' => '兩份合約的每堂時間長度不同，或沒有設定',
        'subject_differs' => '兩堂課不是同一科，或沒有設定科目',
        'not_lesson_count' => '其中一份合約不是堂數制',
        'campus_differs' => '兩份合約的上課分校和學生的分校不同',
        'needs_director_statement' => '共用方案的退回要以主任陳述為依據，並附上同一分校的回報編號',
        'sign_in_not_single' => '兩堂課合計必須剛好一筆簽到，而且是留下那堂的有效簽到、已扣堂',
        'kept_debit_not_single' => '兩堂課在合約的扣堂紀錄必須剛好一筆，而且是留下那堂的完整一堂',
        'kept_has_plan_debit' => '要留下的那堂另有方案的扣堂紀錄',
        'kept_assessment_missing' => '要留下的那堂沒有老師寫好並已核准的評量',
        'dropped_assessment_written' => '要退回的那堂已有老師寫的、已核准或已作廢的評量',
        'plan_debit_not_single' => '要退回的那堂，方案的扣堂紀錄不是剛好一筆',
        'course_count_differs' => '方案裡那門課記的已用堂數，與依點名和扣堂重算的不同，請先核對',
        'course_count_would_not_drop' => '取消這堂後，方案裡那門課的已用堂數不會少一堂，因為另有扣堂沒有對應到上過的課，請先核對',
        'plan_not_eligible' => '方案不屬於這位學生的分校、未繳清、已停用，或不是一對二堂數制',
        'plan_member_differs' => '方案裡有別的學生、別的班型、非堂數制或別的分校的課',
        'time_or_status_differs' => '兩堂課的日期或起訖時間不同，或其中一堂不是已上課',
        'another_lesson_in_slot' => '這位學生同一時段還有第三堂課（含已取消或未上的）',
        'slot_debited_elsewhere' => '方案在同一時段另有別堂課的扣堂',
        'plan_count_differs' => '方案記的已用、剩餘堂數與方案的扣堂紀錄不同，請先核對',
    ];

    /**
     * @param array{keep:int,drop:int,basis:array<string,mixed>} $pair
     * @return array{package_id:int,used_before:int,used_after:int,remaining_before:int,remaining_after:int,member_used_before:int,member_remaining_before:int,version:string}|array{reason:string,message:string,conflict_session_id?:int}
     */
    public static function inspect(array $pair, StudentClass $course, StudentClass $kept, int $campus): array
    {
        $student = (int) $course->StudentID;
        $package = (int) $course->PackageID;
        $keep = $pair['keep'];
        $drop = $pair['drop'];
        $reason = match (true) {
            $student < 1 || $campus < 1 || $package < 1 => 'ownership_unknown',
            (int) $kept->StudentID !== $student => 'other_student',
            (int) $kept->PackageID !== 0 => 'kept_in_a_plan',
            !$kept->Paid || !$course->Paid => 'contract_unpaid',
            $kept->isWaived() || $kept->isUsageSettlementLocked() || $course->isWaived() || $course->Stop || $course->isUsageSettlementLocked() => 'contract_closed',
            (int) $kept->SessionDuration !== (int) $course->SessionDuration || (int) $course->SessionDuration <= 0 => 'lesson_length_differs',
            (int) $course->SubjectID < 1 || (int) $course->SubjectID !== (int) $kept->SubjectID => 'subject_differs',
            $course->ScheduleMode !== 'count' || $kept->ScheduleMode !== 'count' => 'not_lesson_count',
            $course->teachingCampusId() !== $campus || $kept->teachingCampusId() !== $campus => 'campus_differs',
            ($pair['basis']['basis'] ?? '') !== 'director_statement'
                || !BugReport::query()->whereKey((int) ($pair['basis']['bug_report_id'] ?? 0))->where('CampusID', $campus)->sharedLock()->exists() => 'needs_director_statement',
            default => null,
        };
        if ($reason !== null) {
            return self::refuse($reason);
        }

        // The retained standalone lesson must already have been signed, evaluated and
        // charged once. Never repoint teachers, void a second sign-in or discard writing.
        $signs = DB::table('StudentSingIn')->whereIn('ClassSessionID', [$keep, $drop])->sharedLock()->get();
        if ($signs->count() !== 1 || (int) $signs[0]->ClassSessionID !== $keep || $signs[0]->VoidedAt !== null
            || (int) $signs[0]->StudentID !== $student || (int) $signs[0]->StudentClassID !== (int) $kept->getKey()
            || !in_array($signs[0]->Status, ['present', 'late'], true) || !$signs[0]->SessionDeducted) {
            return self::refuse('sign_in_not_single');
        }
        $charges = DB::table('session_deduction_ledger')->whereIn('class_session_id', [$keep, $drop])->sharedLock()->get();
        if ($charges->count() !== 1 || (int) $charges[0]->class_session_id !== $keep
            || (int) $charges[0]->student_class_id !== (int) $kept->getKey() || $charges[0]->event_type !== 'deduct'
            || ($charges[0]->minutes !== null && (int) $charges[0]->minutes !== SessionDeductionService::billingStandardMinutes($kept))) {
            return self::refuse('kept_debit_not_single');
        }
        if (DB::table('package_session_ledger')->where('class_session_id', $keep)->sharedLock()->exists()) {
            return self::refuse('kept_has_plan_debit');
        }
        if (!($assessment = LearningRecordMutableOwnership::protectedRecordForSession($keep, true))
            || !LearningRecordMutableOwnership::isFilledAndApproved($assessment)
            || (int) $assessment->StudentClassID !== (int) $kept->getKey() || (int) $assessment->StudentID !== $student) {
            return self::refuse('kept_assessment_missing');
        }
        $records = LearningRecord::query()->where('ClassSessionID', $drop)->sharedLock()->get();
        foreach ($records as $record) {
            if ($record->Status !== 'pending' || $record->ApprovedAt !== null || $record->VoidedAt !== null
                || (int) $record->StudentID !== $student || (int) $record->StudentClassID !== (int) $course->getKey()
                || LearningRecordMutableOwnership::isFilledByTeacher($record)) {
                return self::refuse('dropped_assessment_written');
            }
        }
        $packageRows = DB::table('package_session_ledger')->where('class_session_id', $drop)->sharedLock()->get();
        if ($packageRows->count() !== 1 || (int) $packageRows[0]->package_id !== $package
            || (int) $packageRows[0]->student_class_id !== (int) $course->getKey() || (int) $packageRows[0]->delta !== -1) {
            return self::refuse('plan_debit_not_single');
        }
        // Recounting must not silently correct pre-existing discrepancies on
        // the member as a side effect of returning one plan credit.
        $memberId = (int) $course->getKey();
        $counts = LessonBalance::lockedContractCounts($memberId);
        $memberUsed = $counts['used'] ?? -1;
        $memberLeft = $counts['remaining'] ?? -1;
        if ($memberUsed < 1 || $memberLeft < 0 || $memberUsed + $memberLeft !== (int) $course->SessionCount
            || (int) (SessionDeductionService::batchExpectedUsedSessions([$memberId])[$memberId] ?? -1) !== $memberUsed) {
            return self::refuse('course_count_differs', $course);
        }
        // Other debits, sign-ins or lessons may hold the count where it is; memberMatches() would then fail after the
        // write. Say so in the preview (in-app #687).
        if (self::usedWithout($drop, $memberId) !== $memberUsed - 1) {
            return self::refuse('course_count_would_not_drop', $course);
        }
        $state = self::state($package, $student, $campus, $keep, $drop, false);
        if (is_string($state)) {
            return self::refuse($state);
        }
        if ($state['used'] < 1) {
            return self::refuse('plan_count_differs');
        }

        return [
            'package_id' => $package, 'used_before' => $state['used'], 'used_after' => $state['used'] - 1,
            'remaining_before' => $state['remaining'], 'remaining_after' => $state['remaining'] + 1,
            'member_used_before' => $memberUsed, 'member_remaining_before' => $memberLeft,
            'version' => hash('sha256', json_encode([$state['version'], $pair['basis']], JSON_THROW_ON_ERROR)),
        ];
    }

    /** The course's recount with this lesson cancelled: the service's own formula, on a savepoint that is always rolled back. */
    private static function usedWithout(int $lessonId, int $courseId): int
    {
        DB::beginTransaction();
        try {
            DB::table('ClassSession')->where('id', $lessonId)->update(['Status' => 'cancelled']);

            return (int) (SessionDeductionService::batchExpectedUsedSessions([$courseId])[$courseId] ?? -1);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param ?StudentClass $course name its cancelled lesson whose debit is still open, the one to settle first
     * @return array{reason:string,message:string,conflict_session_id?:int}
     */
    private static function refuse(string $reason, ?StudentClass $course = null): array
    {
        $lesson = $course === null ? null : ClassSessionWaivedMove::cancelledDebit($course, null);

        return ['reason' => $reason, 'message' => self::REASONS[$reason] . ($lesson === null ? '' : "（已取消的堂次 #{$lesson} 扣堂還沒退回）")]
            + ($lesson === null ? [] : ['conflict_session_id' => $lesson]);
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
        $state = self::state($package, $student, $campus, $keep, $drop, $cancelled);

        return is_string($state) ? null : $state;
    }

    /** @return array{used:int,remaining:int,version:string}|string the state, or the REASONS key it fails on */
    private static function state(int $package, int $student, int $campus, int $keep, int $drop, bool $cancelled): array|string
    {
        $plan = DB::table('course_packages')->where('id', $package)->lockForUpdate()->first();
        if (!$plan || (int) $plan->student_id !== $student || (int) $plan->campus_id !== $campus
            || !$plan->enabled || $plan->stop || !$plan->paid || $plan->billing_mode !== 'count' || $plan->class_type !== 'one_on_two') {
            return 'plan_not_eligible';
        }
        $members = DB::table('StudentClass')->where('PackageID', $package)->orderBy('ID')->sharedLock()
            ->get(['ID', 'StudentID', 'SubjectID', 'ClassType', 'teaching_campus_id', 'ScheduleMode', 'Stop']);
        foreach ($members as $member) {
            if ((int) $member->StudentID !== $student || $member->ClassType !== $plan->class_type
                || $member->ScheduleMode !== 'count' || (int) ($member->teaching_campus_id ?? $campus) !== $campus) {
                return 'plan_member_differs';
            }
        }
        $lessons = DB::table('ClassSession')->whereIn('id', [$keep, $drop])->sharedLock()->get()->keyBy('id');
        $a = $lessons->get($keep);
        $b = $lessons->get($drop);
        if (!$a || !$b || $a->SessionDate !== $b->SessionDate || $a->StartTime !== $b->StartTime
            || $a->EndTime !== $b->EndTime || !$b->StartTimeHM || !$b->EndTime || $b->StartTime >= $b->EndTime
            || !in_array($a->Status, ['attended', 'late'], true) || $b->Status !== ($cancelled ? 'cancelled' : 'attended')
            || !$members->contains('ID', $b->StudentClassID) || $members->contains('ID', $a->StudentClassID)) {
            return 'time_or_status_differs';
        }

        // Check even scheduled or cancelled siblings. They can become eligible to
        // carry the charge later. Include detached ledger rows when checking the slot.
        $courses = DB::table('StudentClass')->where('StudentID', $student)->orderBy('ID')->sharedLock()->pluck('ID');
        $another = DB::table('ClassSession')->whereIn('StudentClassID', $courses)
            ->where('SessionDate', $b->SessionDate)->whereNotIn('id', [$keep, $drop])
            ->where(static fn ($q) => $q->where('StartTimeHM', $b->StartTimeHM)
                ->orWhere(static fn ($q) => $q->where('StartTime', '<', $b->EndTime)->where('EndTime', '>', $b->StartTime)))
            ->sharedLock()->exists();
        if ($another) {
            return 'another_lesson_in_slot';
        }
        if (PackageDeductionService::slotNet($package, [$b->SessionDate, $b->StartTimeHM], $drop, true) !== 0) {
            return 'slot_debited_elsewhere';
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
            return 'plan_count_differs';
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
            return 'subject_differs';
        }

        $version = hash('sha256', json_encode([$members, $contracts, $nets, $plan->total_sessions, $pair], JSON_THROW_ON_ERROR));

        return compact('used', 'remaining', 'version');
    }
}
