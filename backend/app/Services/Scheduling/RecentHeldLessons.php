<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use Illuminate\Support\Facades\DB;

/**
 * #6665. The seven days apply to the end of the contract, not the dates of the lessons.
 * A suggestion only. The existing reassign-contract dry run decides if any one lesson can move.
 */
final class RecentHeldLessons
{
    private const LIMIT = 50;

    /** @param list<int> $subjects */
    public function read(int $student, int $branch, array $subjects): array
    {
        $now = now('Asia/Taipei');
        $recent = $now->copy()->subDays(7);
        $courses = DB::table('StudentClass as c')
            ->join('Student as s', 's.id', '=', 'c.StudentID')
            ->leftJoin('course_packages as p', 'p.id', '=', 'c.PackageID')
            ->where('s.CampusID', $branch)->where('c.StudentID', $student)
            ->where('c.Stop', 1)->whereNotNull('c.closed_reason')->whereIn('c.SubjectID', $subjects)
            ->where(fn ($q) => $q->whereNull('c.PackageID')->orWhere('c.PackageID', 0)
                ->orWhere(fn ($p) => $p->where('p.student_id', $student)->where('p.campus_id', $branch)))
            ->pluck('c.ID');

        // Narrow by the audit time first. Only the most recent event matters. Use the same
        // proof as mark-not-held so neither a legacy monthly pause nor a reopened close counts.
        $references = [];
        foreach ($courses as $id) {
            $references[SecurityAuditEvent::ref('student_class', (int) $id)] = (int) $id;
        }
        $events = DB::table('security_audit_events')
            ->whereIn('subject_ref', array_keys($references))->where('event_type', 'student_class.closed')
            ->whereBetween('occurred_at', [$recent, $now])->orderByDesc('id')
            ->get(['subject_ref', 'occurred_at', 'campus_id', 'outcome'])->unique('subject_ref');
        $closed = [];
        foreach ($events as $event) {
            $id = $references[$event->subject_ref];
            if ($event->outcome === 'success' && ($event->campus_id === null || (int) $event->campus_id === $branch)
                && StudentClass::recordedCloseTime($id) === (string) $event->occurred_at) {
                $closed[$id] = substr((string) $event->occurred_at, 0, 10);
            }
        }

        $rows = DB::table('ClassSession as l')
            ->join('StudentClass as c', 'c.ID', '=', 'l.StudentClassID')
            ->join('Student as s', 's.id', '=', 'c.StudentID')
            ->leftJoin('course_packages as p', 'p.id', '=', 'c.PackageID')
            ->where('c.StudentID', $student)->where('s.CampusID', $branch)->where('c.Stop', 1)
            ->where(fn ($q) => $q->whereNull('c.PackageID')->orWhere('c.PackageID', 0)
                ->orWhere(fn ($p) => $p->where('p.student_id', $student)->where('p.campus_id', $branch)))
            ->whereIn('c.SubjectID', $subjects)->whereIn('c.ID', array_keys($closed))
            ->whereIn('l.Status', ClassSession::HELD_STATUSES)
            ->orderByDesc('l.SessionDate')->orderByDesc('l.StartTime')->orderByDesc('l.id')->limit(self::LIMIT + 1)
            ->get(['l.id', 'l.StudentClassID', 'c.SubjectID', 'c.closed_reason', 'l.SessionDate', 'l.StartTime', 'l.EndTime']);

        return [
            'truncated' => $rows->count() > self::LIMIT,
            'data' => $rows->take(self::LIMIT)->map(static fn ($r) => [
                'class_session_id' => (int) $r->id,
                'student_class_id' => (int) $r->StudentClassID,
                'subject_id' => (int) $r->SubjectID,
                // Same hard stop as ClassSessionContractReassigner. Don't offer an impossible move.
                'locked' => in_array($r->closed_reason, StudentClass::TERMINAL_MONEY_CLOSURES, true),
                'closed_on' => $closed[(int) $r->StudentClassID],
                'date' => substr((string) $r->SessionDate, 0, 10),
                'start_time' => substr((string) $r->StartTime, 0, 5),
                'end_time' => substr((string) $r->EndTime, 0, 5),
            ])->values()->all(),
        ];
    }
}
