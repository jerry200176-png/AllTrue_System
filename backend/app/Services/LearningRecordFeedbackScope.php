<?php

namespace App\Services;

use App\Models\LearningRecordFeedback;
use App\Models\StudentClass;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A corrected assessment cannot move an existing family conversation.
 * The unique feedback row per record makes the left join one-to-one.
 * Use this scope for display and actions, never for deletion or retention.
 */
final class LearningRecordFeedbackScope
{
    public static function approved(): Builder
    {
        return DB::table('LearningRecord as lr')
            ->join('StudentClass as sc', 'sc.ID', '=', 'lr.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->where(function ($q) {
                $q->whereNull('lr.StudentID')->orWhere('lr.StudentID', 0)
                    ->orWhereColumn('lr.StudentID', 'sc.StudentID');
            })
            ->whereNull('lr.VoidedAt')
            ->where('lr.Status', 'approved');
    }

    /** A conflicting row must count as neither replied nor waiting for a reply. */
    public static function eligible(): Builder
    {
        return self::approved()
            ->leftJoin('learning_record_feedbacks as lf', 'lf.learning_record_id', '=', 'lr.id')
            ->leftJoin('ClassSession as lesson', 'lesson.id', '=', 'lr.ClassSessionID')
            ->leftJoin('StudentClass as original', 'original.ID', '=', 'lf.student_class_id')
            ->where(fn ($session) => $session->whereNull('lr.ClassSessionID')->orWhere('lr.ClassSessionID', 0)
                ->orWhereColumn('lesson.StudentClassID', 'sc.ID'))
            ->where(function ($q) {
                $q->whereNull('lf.id')->orWhere(function ($aligned) {
                    $aligned->whereColumn('lf.student_id', 'sc.StudentID')
                        ->whereColumn('lf.teacher_id', 'lr.TeacherID')
                        ->whereColumn('lf.campus_id', 'st.CampusID')
                        ->where(fn ($session) => $session->whereNull('lf.class_session_id')
                            ->orWhereColumn('lesson.id', 'lf.class_session_id'))
                        ->where(fn ($course) => $course->whereColumn('lf.student_class_id', 'sc.ID')
                            ->orWhere(self::transferredLesson(...)));
                });
            });
    }

    /**
     * Transfers and splits move both the lesson and its assessment without a reassignment row.
     * Require the original contract's owner too. Never bypass a conflicting reassignment history.
     */
    private static function transferredLesson(Builder $move): void
    {
        // Keep both contracts and the lesson in the outer locking read for replies and notifications.
        $move->whereNotNull('lf.class_session_id')->whereNotNull('lesson.id')
            ->whereColumn('original.StudentID', 'sc.StudentID')
            ->whereRaw(StudentClass::teachingCampusSql('original').' = '.StudentClass::teachingCampusSql('sc'))
            ->where(fn ($path) => $path->where(self::unloggedTransfer(...))->orWhereExists(self::reassignedCourse())
                ->orWhereExists(self::transfersAcrossSubmission()));
    }

    private static function unloggedTransfer(Builder $transfer): void
    {
        // Prior history can end at the feedback's original contract before submission.
        // A later move, or a different last destination, must pass the full chain check.
        $transfer->whereRaw('COALESCE((
                SELECT CASE WHEN previous_move.created_at < lf.created_at AND previous_move.new_student_class_id = lf.student_class_id
                    THEN 1 ELSE 0 END
                FROM class_session_reassignments AS previous_move WHERE previous_move.class_session_id = lesson.id
                ORDER BY previous_move.id DESC LIMIT 1
            ), 1) = 1')
            ->where(fn ($gap) => self::connects($gap, 'original', 'sc'));
    }

    /** A recorded transfer needs an exact predecessor or a linked cutover, even within one subject. */
    private static function connects(Builder $gap, string $from, string $to, ?string $window = null): void
    {
        $key = $window ? 'ID' : 'SubjectID';
        $gap->whereColumn("$from.$key", "$to.$key")
            ->orWhereExists(fn ($group) => $group->selectRaw('1')->from('course_contract_groups as cg')
                ->join('course_contract_group_members as src', 'src.group_id', '=', 'cg.id')
                ->join('course_contract_group_members as dest', 'dest.group_id', '=', 'cg.id')
                ->whereColumn('cg.student_id', 'sc.StudentID')->whereColumn('cg.campus_id', 'st.CampusID')
                ->whereColumn('src.student_class_id', "$from.ID")->whereNull('src.unlinked_at')
                ->whereColumn('dest.student_class_id', "$to.ID")->whereNull('dest.unlinked_at')
                ->where('dest.relation_type', 'replacement')->whereColumn('dest.effective_from', '<=', 'lesson.SessionDate')
                ->when($window, fn ($link, $time) => $link->whereRaw('dest.sequence = src.sequence + 1')
                    ->where('dest.created_at', '<=', now())->whereRaw($time)));
    }

    private static function reassignedCourse(): Builder
    {
        return DB::table('class_session_reassignments as origin')->selectRaw('1')
            ->whereColumn('origin.class_session_id', 'lesson.id')
            ->whereColumn('origin.created_at', '>=', 'lf.created_at')
            ->whereRaw('origin.id = (SELECT MIN(earlier.id) FROM class_session_reassignments AS earlier
                WHERE earlier.class_session_id = lesson.id AND (earlier.created_at IS NULL OR earlier.created_at >= lf.created_at))')
            ->whereNotExists(function ($invalid) {
                $invalid->selectRaw('1')->from('class_session_reassignments as step')
                    ->whereColumn('step.class_session_id', 'lesson.id')
                    ->whereColumn('step.id', '>=', 'origin.id')
                    ->whereNotExists(self::verifiedMove());
            });
    }

    /** Prove the continuous transfer path from the last reassignment through the feedback contract. */
    private static function transfersAcrossSubmission(): Builder
    {
        $changes = fn (string $alias) => DB::table("schedule_audit_logs as $alias")
            ->whereColumn("$alias.session_id", 'lesson.id')->where("$alias.action_type", 'update')
            ->whereColumn("$alias.created_at", '>=', 'step.created_at')
            ->whereNot(fn ($same) => $same->whereColumn("$alias.old_data->StudentClassID", '<=>', "$alias.new_data->StudentClassID"));
        $previous = $changes('prior')->select('prior.id')
            ->whereColumn('prior.id', '<', 'move.id')->latest('prior.id')->limit(1);
        $last = $changes('latest')->select('latest.id')->latest('latest.id')->limit(1);

        // The anchor is either the arrival at the feedback contract or its departure after a bulk cutover.
        $valid = self::verifiedCoursePair(true)
            ->leftJoin('schedule_audit_logs as prev', fn ($join) => $join->where('prev.id', '=', $previous))
            ->join('StudentClass as predecessor', fn ($join) => $join->whereRaw(
                "predecessor.ID = COALESCE(JSON_UNQUOTE(JSON_EXTRACT(prev.new_data, '$.StudentClassID')), step.new_student_class_id)"))
            ->whereColumn('move.branch_id', 'st.CampusID')
            ->where(fn ($link) => self::connects($link, 'predecessor', 'source_course',
                'dest.created_at BETWEEN COALESCE(prev.created_at, step.created_at) AND move.created_at
                AND IF(move.id <= anchor.id, dest.created_at <= lf.created_at, dest.created_at >= lf.created_at)'))
            ->whereRaw('IF(move.id < anchor.id OR (move.id = anchor.id AND target_course.ID = original.ID),
                move.created_at <= lf.created_at, move.created_at >= lf.created_at)');

        return DB::table('class_session_reassignments as step')->selectRaw('1')
            ->whereColumn('step.class_session_id', 'lesson.id')
            ->whereColumn('step.created_at', '<', 'lf.created_at')
            ->whereColumn('step.new_student_class_id', '<>', 'original.ID')
            ->whereNotExists(fn ($other) => $other->selectRaw('1')->from('class_session_reassignments as other')
                ->whereColumn('other.class_session_id', 'lesson.id')
                ->where(fn ($conflict) => $conflict->whereColumn('other.id', '>', 'step.id')
                    ->orWhereNull('other.created_at')->orWhereColumn('other.created_at', '>=', 'lf.created_at')))
            ->whereExists(self::verifiedCoursePair())
            ->join('schedule_audit_logs as tail', fn ($join) => $join->where('tail.id', '=', $last))
            ->join('StudentClass as terminal', 'terminal.ID', '=', 'tail.new_data->StudentClassID')
            ->where(fn ($link) => self::connects($link, 'terminal', 'sc',
                'dest.created_at >= GREATEST(lf.created_at, tail.created_at)'))
            ->whereExists($changes('anchor')->selectRaw('1')
                ->where(fn ($at) => $at->whereColumn('anchor.new_data->StudentClassID', 'original.ID')
                    ->orWhereColumn('anchor.old_data->StudentClassID', 'original.ID'))
                ->whereNotExists($changes('move')->selectRaw('1')->whereNotExists($valid)));
    }

    private static function verifiedCoursePair(bool $transfer = false): Builder
    {
        return DB::table('StudentClass as source_course')->selectRaw('1')
            ->join('StudentClass as target_course', 'target_course.ID', '=', $transfer ? 'move.new_data->StudentClassID' : 'step.new_student_class_id')
            ->whereColumn('source_course.ID', $transfer ? 'move.old_data->StudentClassID' : 'step.old_student_class_id')
            ->whereColumn('source_course.StudentID', 'sc.StudentID')
            ->whereColumn('target_course.StudentID', 'sc.StudentID')
            ->whereRaw(StudentClass::teachingCampusSql('source_course').' = '.StudentClass::teachingCampusSql('sc'))
            ->whereRaw(StudentClass::teachingCampusSql('target_course').' = '.StudentClass::teachingCampusSql('sc'))
            ->when($transfer, fn ($pair) => $pair
                ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(move.new_data, '$.StudentClassID')) = CAST(target_course.ID AS CHAR)")
                ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(move.old_data, '$.StudentClassID')) = CAST(source_course.ID AS CHAR)"))
            ->where(fn ($subject) => $subject->whereColumn('source_course.SubjectID', 'target_course.SubjectID')
                ->unless($transfer, fn ($change) => $change->orWhereExists(self::sameSharedPlan())));
    }

    private static function verifiedMove(): Builder
    {
        return self::verifiedCoursePair()
            ->join('StudentClass as following_course', fn ($join) => $join->whereRaw('following_course.ID = COALESCE((
                SELECT next_move.old_student_class_id FROM class_session_reassignments AS next_move
                WHERE next_move.class_session_id = step.class_session_id AND next_move.id > step.id
                ORDER BY next_move.id LIMIT 1
            ), sc.ID)'))
            ->whereColumn('step.created_at', '>=', 'lf.created_at')
            ->where(fn ($start) => $start->whereColumn('step.id', '<>', 'origin.id')
                ->orWhere(fn ($gap) => self::connects($gap, 'original', 'source_course'))
                // A shared-plan change may have just reached the feedback contract in this second.
                ->orWhere(fn ($arrival) => $arrival->whereColumn('step.created_at', 'lf.created_at')
                    ->whereColumn('target_course.ID', 'original.ID')))
            ->where(fn ($gap) => self::connects($gap, 'target_course', 'following_course'));
    }

    /** ClassSessionContractReassigner::poolPeers allows subject changes within one shared plan. */
    private static function sameSharedPlan(): Builder
    {
        return DB::table('course_packages as pool')->selectRaw('1')
            ->whereColumn('pool.id', 'source_course.PackageID')->whereColumn('pool.id', 'target_course.PackageID')
            ->whereColumn('pool.student_id', 'sc.StudentID')->whereColumn('pool.campus_id', 'st.CampusID')
            ->where('pool.billing_mode', 'count')
            ->where('source_course.ScheduleMode', 'count')->where('target_course.ScheduleMode', 'count')
            ->where('source_course.ClassType', '!=', 'tutoring')->where('target_course.ClassType', '!=', 'tutoring')
            ->whereRaw(StudentClass::teachingCampusSql('sc').' = st.CampusID');
    }

    public static function current(LearningRecordFeedback $feedback): Builder
    {
        return self::eligible()
            ->where('lf.id', $feedback->getKey())
            ->where('lf.learning_record_id', $feedback->learning_record_id)
            ->where('lf.student_id', $feedback->student_id)
            ->where('lf.student_class_id', $feedback->student_class_id)
            ->where('lf.class_session_id', $feedback->class_session_id)
            ->where('lf.teacher_id', $feedback->teacher_id)
            ->where('lf.campus_id', $feedback->campus_id);
    }

    public static function feedbackIds(): Builder
    {
        return self::eligible()->whereNotNull('lf.id')->select('lf.id');
    }

    public static function unreadForDirector(int $campusId): int
    {
        return self::eligible()->where('st.CampusID', $campusId)->whereNotNull('lf.id')
            ->where(fn ($q) => $q->whereNull('lf.last_read_by_director_at')
                ->orWhereColumn('lf.last_read_by_director_at', '<', 'lf.updated_at'))
            ->count();
    }
}
