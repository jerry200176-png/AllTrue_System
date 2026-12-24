<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\AttendanceSubjectGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/** Roll call for a shared pool's lesson: which course it must move to first. */
final class PoolLessonAttendance
{
    /**
     * #6530 S2: a shared pool's lesson that the timetable gives to the pool's other teacher is that teacher's lesson.
     * Only finds the course to move it to; the roll call itself still does every permission, campus and time check, and a refusal
     * there undoes the move. Fills in ClassSessionID when the caller named the lesson by its slot.
     *
     * @param array<string, mixed> $data validated roll call input
     *
     * @return array{int,int}|null
     */
    public static function target(Request $request, array &$data): ?array
    {
        $course = StudentClass::query()->find((int) $data['StudentClassID']);
        if (!$course || (int) $course->PackageID <= 0 || (int) $course->StudentID !== (int) $data['StudentID']) {
            return null;
        }
        $role = $request->attributes->get('auth_role');
        $campus = (int) Student::query()->whereKey($course->StudentID)->value('CampusID');
        if ($role !== 'super_admin' && !in_array($campus, $request->attributes->get('auth_campus_ids', []), true)) {
            return null;
        }
        $session = ClassSession::query()->where('StudentClassID', $course->ID)
            ->when(!empty($data['ClassSessionID']), fn ($q) => $q->whereKey((int) $data['ClassSessionID']),
                fn ($q) => $q->whereDate('SessionDate', $data['SessionDate'])
                    ->whereRaw('SUBSTRING(StartTime, 1, 5) = ?', [substr((string) $data['StartTime'], 0, 5)])->orderBy('id'))
            ->first();
        if (!$session && !empty($data['ClassSessionID'])) {
            return null;
        }
        $target = ClassSessionContractReassigner::attendanceTarget($course,
            substr((string) ($session->SessionDate ?? $data['SessionDate']), 0, 10), (string) ($session->StartTime ?? $data['StartTime']),
            $role === 'teacher' ? (int) $request->attributes->get('auth_teacher_id') : 0);
        // Refused: no lesson to move yet (creating it here would file it under the wrong subject), or a director names the
        // pool's other teacher for a lesson the timetable does not give them.
        $refusal = $target !== null ? ($session ? null : ClassSessionContractReassigner::USE_SUBSTITUTE)
            : ($role === 'teacher' ? null : ClassSessionContractReassigner::refusalForTeacher($course, (int) ($data['TeacherID'] ?? 0)));
        if ($refusal !== null) {
            throw new HttpResponseException(response()->json(
                ['code' => AttendanceSubjectGuard::CODE, 'message' => $refusal], 422));
        }
        if ($target !== null) {
            $data['ClassSessionID'] = (int) $session->id;
        }

        return $target;
    }
}
