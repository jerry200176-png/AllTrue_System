<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Services\Scheduling\ClassSessionContractReassigner;
use Illuminate\Support\Facades\DB;

/** Finds lessons whose teacher is not set up for their subject. Who may take a lesson, and which course it then belongs to: ClassSessionContractReassigner::ruleForTeacher(). */
final class AttendanceSubjectGuard
{
    public const CODE = 'lesson_subject_conflict';
    public const MESSAGE = '這堂課的科目與老師的授課設定不符，請主任核對當天的課程後再點名。';
    public const MOVE = '調課或代課會保留原科目。這位老師的授課設定不含該科，請核對方案中的課程。';

    /** @return array{code:string,message:string} */
    public static function response(string $reason): array
    {
        return ['code' => $reason === self::MESSAGE ? self::CODE : 'package_used_up', 'message' => $reason];
    }

    /** Only authorized server-resolved (course, effective teacher) pairs; never a client teacher ID.
     * @param iterable<int, array{int,int}> $pairs
     * @return array<int,array<int,true>>
     */
    public static function conflicts(iterable $pairs): array
    {
        $wanted = $teachers = [];
        foreach ($pairs as [$course, $teacher]) {
            if ($course > 0 && $teacher > 0) {
                $wanted[$course][$teacher] = true;
                $teachers[$teacher] = true;
            }
        }
        if (!$wanted) return [];

        // Look for the teacher's other course only within this student's plan and both campus boundaries.
        // A count plan can still have lessons after a member's projected end date.
        $members = DB::table('StudentClass as src')
            ->join('Student as st', 'st.id', '=', 'src.StudentID')
            ->join('course_packages as p', 'p.id', '=', 'src.PackageID')
            ->join('StudentClass as peer', 'peer.PackageID', '=', 'src.PackageID')
            ->whereIn('src.ID', array_keys($wanted))->whereIn('peer.TeacherID', array_keys($teachers))
            ->where('p.billing_mode', 'count')->whereColumn('p.student_id', 'src.StudentID')
            ->whereColumn('p.campus_id', 'st.CampusID')->whereColumn('src.StudentID', 'peer.StudentID')
            ->whereRaw(StudentClass::teachingCampusSql('src').' = '.StudentClass::teachingCampusSql('peer'))
            ->whereColumn('src.TeacherID', '<>', 'peer.TeacherID')->whereColumn('src.SubjectID', '<>', 'peer.SubjectID')
            ->where(fn ($q) => $q->whereNull('peer.Stop')->orWhere('peer.Stop', 0))
            ->get(['src.ID as course', 'src.SubjectID as source', 'peer.SubjectID as other', 'peer.TeacherID as teacher']);
        if ($members->isEmpty()) return [];

        $ids = $members->pluck('teacher')->unique()->all();
        $scopes = TeacherScopeService::getScopesForTeachers($ids);
        $legacy = array_diff($ids, array_keys($scopes));
        if ($legacy) {
            foreach (DB::table('teacher_subjects')->whereIn('teacher_id', $legacy)->get(['teacher_id', 'subject_id']) as $row) {
                $scopes[(int) $row->teacher_id][] = ['subject_id' => (int) $row->subject_id, 'level' => ''];
            }
        }
        if (!$scopes) return [];
        $names = DB::table('Subject')->pluck('Subject_Name', 'id')
            ->map(fn ($name) => TeacherScopeService::normalizeSubjectName((string) $name))->all();
        $allowed = $out = [];
        foreach ($scopes as $teacher => $entries) {
            foreach ($entries as $entry) {
                $name = $names[$entry['subject_id']] ?? '';
                if ($name !== '') $allowed[$teacher][$name] = true;
            }
        }
        foreach ($members as $member) {
            $course = (int) $member->course;
            $teacher = (int) $member->teacher;
            $source = $names[$member->source] ?? '';
            $other = $names[$member->other] ?? '';
            if ($source !== '' && isset($wanted[$course][$teacher], $allowed[$teacher][$other])
                && !isset($allowed[$teacher][$source])) {
                $out[$course][$teacher] = true;
            }
        }
        return $out;
    }

    /**
     * The (course, teacher) pairs of a list that a director must sort out before anyone can mark them: those
     * ruleForTeacher() refuses. A lesson that roll call moves to its teacher's own course (#6530) is not one of them.
     *
     * @param iterable<int, array{int,int}> $pairs
     * @return array<int,array<int,true>>
     */
    public static function needingReview(iterable $pairs): array
    {
        $wanted = [];
        foreach ($pairs as [$course, $teacher]) {
            if ($course > 0 && $teacher > 0) $wanted[$course][$teacher] = true;
        }
        if (!$wanted) return [];
        // One query finds the few pairs where the teacher has a course of their own in the same plan.
        $peers = DB::table('StudentClass as src')->join('StudentClass as peer', fn ($j) => $j->on('peer.PackageID', '=', 'src.PackageID')
            ->on('peer.StudentID', '=', 'src.StudentID')->on('peer.SubjectID', '<>', 'src.SubjectID'))
            ->whereIn('src.ID', array_keys($wanted))->where('src.PackageID', '>', 0)->distinct()->get(['src.ID as course', 'peer.TeacherID as teacher']);
        $hits = $peers->filter(fn ($r) => isset($wanted[(int) $r->course][(int) $r->teacher]));
        $courses = $hits->isEmpty() ? collect() : StudentClass::query()->whereIn('ID', $hits->pluck('course')->unique()->all())->get()->keyBy('ID');
        $out = [];
        foreach ($hits as $hit) {
            if (is_string(ClassSessionContractReassigner::ruleForTeacher($courses[$hit->course], (int) $hit->teacher))) {
                $out[(int) $hit->course][(int) $hit->teacher] = true;
            }
        }
        return $out;
    }

    public static function incompatible(StudentClass $course, int $teacher): bool
    {
        if ((int) $course->PackageID <= 0 || (int) $course->TeacherID === $teacher) return false;
        $id = (int) $course->getKey();

        return isset(self::conflicts([[$id, $teacher]])[$id][$teacher]);
    }

    /** Recheck in the write transaction, including stale tabs and non-browser writers. */
    public static function blocked(StudentClass $course, ?int $sessionId, ?string $movingTo = null): bool
    {
        if (!$sessionId || (int) $course->PackageID <= 0) return false;
        $slot = ClassSession::query()->whereKey($sessionId)->where('StudentClassID', $course->getKey())
            ->lockForUpdate()->first(['Status', 'SessionDate', 'StartTime']);
        if (!$slot) return false;
        // Keep backfill eligibility aligned with endedUnmarked(), including already taught lessons.
        $status = strtolower(trim((string) $slot->Status));
        if ($status !== 'rescheduled' && !in_array($status, ClassSession::ENDED_UNMARKED_STATUSES, true)
            && !in_array($status, ClassSession::HELD_STATUSES, true)) return false;
        foreach (array_unique(array_filter([(string) $slot->StartTime, $movingTo])) as $start) {
            $teacher = SubstituteScheduleService::teacherForOccurrence((int) $course->getKey(), $slot->SessionDate,
                (int) $course->TeacherID, $start, true);
            if (self::incompatible($course, $teacher)) return true;
        }
        return false;
    }
}
