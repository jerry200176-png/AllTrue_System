<?php

namespace App\Services;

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
                        ->whereColumn('lf.student_class_id', 'sc.ID')
                        ->whereColumn('lf.teacher_id', 'lr.TeacherID')
                        ->whereColumn('lf.campus_id', 'st.CampusID')
                        ->where(function ($session) {
                            $session->whereNull('lf.class_session_id')
                                ->orWhereColumn('lf.class_session_id', 'lr.ClassSessionID');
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
