<?php

namespace App\Services;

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
            ->where(fn ($path) => $path->where(self::unloggedTransfer(...))->orWhereExists(self::reassignedCourse()));
    }

    private static function unloggedTransfer(Builder $transfer): void
    {
        // Prior history can end at the feedback's original contract before submission.
        // A later move, or a different last destination, must pass the full chain check.
        $transfer->whereRaw('COALESCE((
                SELECT CASE WHEN previous_move.created_at <= lf.created_at AND previous_move.new_student_class_id = lf.student_class_id
                    THEN 1 ELSE 0 END
                FROM class_session_reassignments AS previous_move WHERE previous_move.class_session_id = lesson.id
                ORDER BY previous_move.id DESC LIMIT 1
            ), 1) = 1')
            ->where(fn ($subject) => $subject->whereColumn('original.SubjectID', 'sc.SubjectID')
                // A cutover to another subject links the replacement to the original contract group.
                ->orWhereExists(fn ($group) => $group->selectRaw('1')->from('course_contract_groups as cg')
                    ->join('course_contract_group_members as src', 'src.group_id', '=', 'cg.id')
                    ->join('course_contract_group_members as dest', 'dest.group_id', '=', 'cg.id')
                    ->whereColumn('cg.student_id', 'sc.StudentID')->whereColumn('cg.campus_id', 'st.CampusID')
                    ->whereColumn('src.student_class_id', 'original.ID')->whereNull('src.unlinked_at')
                    ->whereColumn('dest.student_class_id', 'sc.ID')->whereNull('dest.unlinked_at')
                    ->where('dest.relation_type', 'replacement')->whereColumn('dest.effective_from', '<=', 'lesson.SessionDate')));
    }

    /** Validate each recorded move. Contract teacher defaults can change after the lesson. */
    private static function reassignedCourse(): Builder
    {
        return DB::table('class_session_reassignments as origin')->selectRaw('1')
            ->whereColumn('origin.class_session_id', 'lesson.id')
            ->whereColumn('origin.old_student_class_id', 'lf.student_class_id')
            ->whereColumn('origin.created_at', '>=', 'lf.created_at')
            // An unrelated former owner cannot become the origin via a later visit to that contract.
            // Timestamps have second precision, so earlier moves in the submission second may precede the feedback.
            ->whereNotExists(function ($earlier) {
                $earlier->selectRaw('1')->from('class_session_reassignments as earlier')
                    ->whereColumn('earlier.class_session_id', 'lesson.id')
                    ->whereColumn('earlier.id', '<', 'origin.id')
                    ->whereColumn('earlier.created_at', '>', 'lf.created_at');
            })
            ->whereNotExists(function ($invalid) {
                $invalid->selectRaw('1')->from('class_session_reassignments as step')
                    ->whereColumn('step.class_session_id', 'lesson.id')
                    ->whereColumn('step.id', '>=', 'origin.id')
                    ->where(function ($q) {
                        // Every destination is the next source, ending at the live lesson contract.
                        $q->whereRaw('step.new_student_class_id <> COALESCE((
                            SELECT next_move.old_student_class_id FROM class_session_reassignments AS next_move
                            WHERE next_move.class_session_id = step.class_session_id AND next_move.id > step.id
                            ORDER BY next_move.id LIMIT 1
                        ), sc.ID)')
                            ->orWhereNotExists(function ($owner) {
                                $owner->selectRaw('1')->from('StudentClass as source_course')
                                    ->join('StudentClass as target_course', 'target_course.ID', '=', 'step.new_student_class_id')
                                    ->whereColumn('source_course.ID', 'step.old_student_class_id')
                                    ->whereColumn('source_course.StudentID', 'sc.StudentID')
                                    ->where(fn ($subject) => $subject->whereColumn('source_course.SubjectID', 'target_course.SubjectID')
                                        ->orWhereExists(self::sameSharedPlan()))
                                    ->whereRaw(StudentClass::teachingCampusSql('source_course').' = '.StudentClass::teachingCampusSql('sc'));
                            });
                    });
            });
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
