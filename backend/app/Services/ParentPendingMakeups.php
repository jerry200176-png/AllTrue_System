<?php

namespace App\Services;

use App\Models\ExceptionWorkflow;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ParentPendingMakeups
{
    /**
     * The session's own child can pick a slot. A different member's enrollment in the
     * same dashboard is not authorization to use that child's teacher-stage endpoints.
     * Reuse the visible course projection, including its resolved subject and campus.
     */
    public function forDashboard(int $studentId, Collection $visibleCourses): array
    {
        $courses = $visibleCourses->filter(static fn (array $course) =>
            (int) $course['student_id'] === $studentId && (int) $course['campus_id'] > 0
            && strtolower((string) $course['schedule_mode']) !== 'date'
        )->keyBy('id');
        if ($courses->isEmpty()) {
            return [];
        }

        // A live offer can outlast the original lesson or lie beyond the next 20.
        // The workflow owns expiry/escalation. The slots endpoint owns availability.
        $offers = DB::table('exception_workflows as w')
            ->join('ClassSession as lesson', 'lesson.id', '=', 'w.class_session_id')
            ->whereColumn('lesson.StudentClassID', 'w.student_class_id')
            ->where('lesson.Status', 'leave_requested')
            ->where('w.student_id', $studentId)
            ->where('w.status', ExceptionWorkflow::PARENT_CHOOSING)
            ->where('w.type', 'student_leave')
            ->whereNull('w.closed_at')
            ->whereIn('w.student_class_id', $courses->keys())
            ->orderBy('w.offered_at')->orderBy('w.id')
            ->get(['w.id', 'w.class_session_id', 'w.student_class_id', 'w.campus_id',
                'lesson.SessionDate', 'lesson.StartTime', 'lesson.EndTime']);

        $items = [];
        foreach ($offers as $offer) {
            $course = $courses->get((int) $offer->student_class_id);
            if (!$course || (int) $course['campus_id'] !== (int) $offer->campus_id) {
                continue;
            }
            $items[] = [
                'id' => (int) $offer->id,
                'session_id' => (int) $offer->class_session_id,
                'campus_id' => (int) $course['campus_id'],
                'campus_name' => $course['campus_name'],
                'subject' => $course['subject'],
                'session_date' => substr((string) $offer->SessionDate, 0, 10),
                'start_time' => substr((string) $offer->StartTime, 0, 5),
                'end_time' => substr((string) $offer->EndTime, 0, 5),
            ];
        }

        return $items;
    }
}
