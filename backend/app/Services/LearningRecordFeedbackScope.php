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
            ->where(function ($q) {
                $q->whereNull('lf.id')->orWhere(function ($aligned) {
                    $aligned->whereColumn('lf.student_id', 'sc.StudentID')
                        ->where(fn ($course) => $course->whereColumn('lf.student_class_id', 'sc.ID')
                            ->orWhereExists(self::reassignedCourse()))
                        ->whereColumn('lf.teacher_id', 'lr.TeacherID')
                        ->whereColumn('lf.campus_id', 'st.CampusID')
                        ->where(function ($session) {
                            $session->whereNull('lf.class_session_id')
                                ->orWhereColumn('lf.class_session_id', 'lr.ClassSessionID');
                        });
                });
            });
    }

    /**
     * The immutable feedback snapshot can name an earlier contract of this same lesson.
     * Follow committed moves in session order, including renewals that happened before this check existed.
     */
    private static function reassignedCourse(): Builder
    {
        return DB::table('class_session_reassignments as origin')
            ->selectRaw('1')
            ->join('ClassSession as lesson', 'lesson.id', '=', 'origin.class_session_id')
            ->whereColumn('lesson.id', 'lf.class_session_id')
            ->whereColumn('lesson.StudentClassID', 'sc.ID')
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
                                    ->whereColumn('source_course.SubjectID', 'sc.SubjectID')
                                    // A substitute may have written the assessment on another teacher's contract.
                                    // The reassigner locks each destination to that assessment's author.
                                    ->whereColumn('target_course.TeacherID', 'lr.TeacherID')
                                    ->whereRaw(StudentClass::teachingCampusSql('source_course').' = '.StudentClass::teachingCampusSql('sc'));
                            });
                    });
            });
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
