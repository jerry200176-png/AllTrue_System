<?php

namespace App\Services;

use App\Exceptions\FeedbackBusy;
use App\Models\LearningRecordFeedback;
use App\Support\DeadlockRetry;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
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

    /** Recheck the same assessment and lesson even when no conversation exists yet. */
    public static function approvedLesson(): Builder
    {
        return self::approved()
            ->leftJoin('ClassSession as lesson', 'lesson.id', '=', 'lr.ClassSessionID')
            ->where(fn ($session) => $session->whereNull('lr.ClassSessionID')->orWhere('lr.ClassSessionID', 0)
                ->orWhereColumn('lesson.StudentClassID', 'sc.ID'));
    }

    /** A conflicting row must count as neither replied nor waiting for a reply. */
    public static function eligible(): Builder
    {
        return self::approvedLesson()
            ->leftJoin('learning_record_feedbacks as lf', 'lf.learning_record_id', '=', 'lr.id')
            ->leftJoin('StudentClass as original', 'original.ID', '=', 'lf.student_class_id')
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
     * Only moved lessons need a history. Treat submission as a checkpoint, starting from
     * the last prior reassignment when present. Validate every edge and the gap to the
     * next checkpoint, including the gap to the live contract. Bulk splits leave no log.
     */
    private static function transferredLesson(Builder $move): void
    {
        $move->whereColumn('original.StudentID', 'sc.StudentID')
            ->whereRaw('COALESCE(original.teaching_campus_id, st.CampusID) = COALESCE(sc.teaching_campus_id, st.CampusID)')
            ->whereRaw(<<<'SQL'
            (lf.id, lesson.id, original.ID, sc.ID) IN (
                WITH changed AS (
                    SELECT f.id fid, f.class_session_id lesson_id, f.student_id, f.campus_id, f.created_at posted,
                        f.student_class_id original_id, l.StudentClassID current_id, l.SessionDate lesson_date,
                        p.id prior_id, p.created_at prior_time, p.new_student_class_id prior_target,
                        COALESCE(live.teaching_campus_id, f.campus_id) teaching_site
                    FROM learning_record_feedbacks f JOIN ClassSession l ON l.id = f.class_session_id
                    JOIN StudentClass live ON live.ID = l.StudentClassID
                    LEFT JOIN class_session_reassignments p ON p.id = (
                        SELECT MAX(r.id) FROM class_session_reassignments r
                        WHERE r.class_session_id = l.id AND r.created_at < f.created_at)
                    WHERE f.student_class_id <> l.StudentClassID
                ), events AS (
                    SELECT fid, posted occurred, 'F' kind, 0 seq, original_id src, original_id dst, campus_id branch
                    FROM changed
                    UNION ALL
                    SELECT fid, r.created_at, 'R', r.id, r.old_student_class_id, r.new_student_class_id, campus_id
                    FROM changed JOIN class_session_reassignments r ON r.class_session_id = lesson_id
                    WHERE r.id >= prior_id OR r.created_at >= posted OR r.created_at IS NULL
                    UNION ALL
                    SELECT fid, a.created_at, 'T', a.id, JSON_UNQUOTE(JSON_EXTRACT(a.old_data, '$.StudentClassID')),
                        JSON_UNQUOTE(JSON_EXTRACT(a.new_data, '$.StudentClassID')), a.branch_id
                    FROM changed JOIN schedule_audit_logs a ON a.session_id = lesson_id AND a.action_type = 'update'
                    -- A head-office move writes both logs. Collapse only the matching pair.
                    LEFT JOIN class_session_reassignments r ON r.id = JSON_EXTRACT(a.new_data, '$.reassignment_id')
                        AND r.class_session_id = a.session_id AND a.branch_id = campus_id
                        AND r.old_student_class_id = JSON_EXTRACT(a.old_data, '$.StudentClassID')
                        AND r.new_student_class_id = JSON_EXTRACT(a.new_data, '$.StudentClassID')
                    WHERE r.id IS NULL AND a.created_at >= COALESCE(prior_time, posted)
                        AND NOT (JSON_EXTRACT(a.old_data, '$.StudentClassID') <=> JSON_EXTRACT(a.new_data, '$.StudentClassID'))
                ), history AS (
                    SELECT c.*, e.kind, e.branch, e.occurred, e.src, e.dst,
                        LEAD(e.src) OVER timeline next_id, LEAD(e.occurred) OVER timeline next_time,
                        MAX(e.kind = 'T') OVER (PARTITION BY c.fid) has_transfer,
                        MAX(e.kind = 'R' AND e.occurred >= posted) OVER (PARTITION BY c.fid) has_reassignment
                    FROM changed c JOIN events e ON e.fid = c.fid
                    WINDOW timeline AS (PARTITION BY c.fid ORDER BY e.occurred,
                        CASE WHEN e.kind = 'F' THEN 1 WHEN e.occurred = posted AND e.dst = original_id THEN 0 ELSE 2 END, e.kind, e.seq)
                )
                SELECT h.fid, h.lesson_id, h.original_id, h.current_id FROM history h
                LEFT JOIN StudentClass s ON s.ID = h.src
                LEFT JOIN StudentClass t ON t.ID = h.dst
                LEFT JOIN StudentClass n ON n.ID = COALESCE(h.next_id, h.current_id)
                LEFT JOIN course_packages pool ON pool.id = s.PackageID AND pool.id = t.PackageID
                GROUP BY h.fid, h.lesson_id, h.original_id, h.current_id
                HAVING MIN(IF(h.occurred IS NOT NULL AND h.branch = h.campus_id
                    AND CAST(s.ID AS CHAR) = h.src AND CAST(t.ID AS CHAR) = h.dst
                    AND s.StudentID = h.student_id AND t.StudentID = h.student_id
                    AND COALESCE(s.teaching_campus_id, h.campus_id) = h.teaching_site
                    AND COALESCE(t.teaching_campus_id, h.campus_id) = h.teaching_site
                    AND (s.SubjectID = t.SubjectID OR (h.kind = 'R' AND pool.student_id = h.student_id
                        AND pool.campus_id = h.campus_id AND h.teaching_site = h.campus_id
                        AND pool.billing_mode = 'count' AND s.ScheduleMode = 'count' AND t.ScheduleMode = 'count'
                        AND s.ClassType <> 'tutoring' AND t.ClassType <> 'tutoring'))
                    AND (t.ID = n.ID OR (t.SubjectID = n.SubjectID AND (h.has_reassignment OR NOT h.has_transfer)
                        AND (h.prior_id IS NULL OR h.prior_target = h.original_id))
                        OR EXISTS (
                            SELECT 1 FROM course_contract_groups g
                            JOIN course_contract_group_members a ON a.group_id = g.id
                            JOIN course_contract_group_members b ON b.group_id = g.id
                            JOIN course_contract_group_members m ON m.group_id = g.id AND m.sequence BETWEEN a.sequence + 1 AND b.sequence
                            JOIN StudentClass split ON split.ID = m.student_class_id
                            WHERE g.student_id = h.student_id AND g.campus_id = h.campus_id
                                AND a.student_class_id = t.ID AND b.student_class_id = n.ID
                                AND a.unlinked_at IS NULL AND b.unlinked_at IS NULL AND m.unlinked_at IS NULL
                                AND split.StudentID = h.student_id AND COALESCE(split.teaching_campus_id, h.campus_id) = h.teaching_site
                                AND m.relation_type = 'replacement' AND m.effective_from <= h.lesson_date AND m.created_at <= ?
                                AND m.created_at BETWEEN h.occurred AND COALESCE(h.next_time, m.created_at)
                            HAVING COUNT(DISTINCT m.sequence) = MAX(b.sequence - a.sequence)
                        )), 1, 0)) = 1
            )
            SQL, [now()]);
    }

    /**
     * The optimizer may visit the current and original contracts in either order.
     * In the caller's transaction take the common student first, then recheck all
     * owners under the same lock mode. Never upgrade a shared lock on a write path.
     */
    public static function lockStudent(int $studentId, int $campusId, bool $forUpdate = true): bool
    {
        return DB::table('Student')->where('id', $studentId)->where('CampusID', $campusId)
            ->lock($forUpdate)->first(['id']) !== null;
    }

    /**
     * Never wait for a lesson or a contract while holding its student. A reassignment
     * can already own those rows and need the student for its final overlap check.
     *
     * @param list<string> $columns
     */
    public static function lockedRow(Builder $query, array $columns, bool $forUpdate = true): ?object
    {
        $db = $query->getConnection();
        if (!$db instanceof MySqlConnection) {
            return $query->lock($forUpdate)->first($columns);
        }
        $lock = $forUpdate ? 'for update nowait' : ($db->isMaria() ? 'lock in share mode nowait' : 'for share nowait');
        try {
            return $query->lock($lock)->first($columns);
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), [3572, 1205], true)) {
                throw new FeedbackBusy('Lesson being updated', previous: $e);
            }
            throw $e;
        }
    }

    /** Retry only this DB unit, after rollback. Never repeat a delivered notification. */
    public static function transaction(\Closure $work): mixed
    {
        $remaining = DeadlockRetry::ATTEMPTS;
        while (true) {
            try {
                return DB::transaction(static function () use ($work, &$remaining) {
                    --$remaining;

                    return $work();
                }, $remaining);
            } catch (FeedbackBusy $e) {
                if (!$remaining || DB::transactionLevel() !== 0) {
                    throw $e;
                }
                usleep(random_int(15000, 45000));
            }
        }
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
