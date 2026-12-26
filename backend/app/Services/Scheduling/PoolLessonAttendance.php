<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\AttendanceSubjectGuard;
use App\Services\SubstituteScheduleService;
use App\Support\LearningRecordMutableOwnership;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Roll call for a shared pool's lesson: which course it must move to first. */
final class PoolLessonAttendance
{
    /**
     * #6530 S2: a shared pool's lesson that the timetable gives to the pool's other teacher is that teacher's lesson.
     * Finds the course to move it to; the roll call itself still does every permission, campus and time check, and a
     * refusal there undoes the move (record()). Fills in ClassSessionID when the caller named the lesson by its slot.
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
        $date = substr((string) ($session->SessionDate ?? $data['SessionDate']), 0, 10);
        $start = (string) ($session->StartTime ?? $data['StartTime']);
        if ($role === 'teacher' && (int) $request->attributes->get('auth_teacher_id') !== SubstituteScheduleService::teacherForOccurrence(
            (int) $course->ID, $date, (int) $course->TeacherID, $start)) {
            return null; // not this teacher's lesson: the roll call answers 403
        }
        $target = ClassSessionContractReassigner::attendanceTarget($course, $date, $start);
        // Refused: nobody can tell which course it is; no lesson to move yet (creating it here would file it under the wrong
        // subject); or a director names the pool's other teacher for a lesson the timetable does not give them.
        $refusal = match (true) {
            is_string($target) => $target,
            $target !== null => $session ? null : ClassSessionContractReassigner::USE_SUBSTITUTE,
            $role === 'teacher' => null,
            default => ClassSessionContractReassigner::refusalForTeacher($course, (int) ($data['TeacherID'] ?? 0)),
        };
        if ($refusal !== null) {
            throw self::refuse($refusal);
        }
        if ($target !== null) {
            $data['ClassSessionID'] = (int) $session->id;
        }

        return $target;
    }

    /**
     * Inside the write transaction, before anything else in it: move the lesson to its teacher's course if it must, then
     * run $write; all or nothing. $target was read before the locks, so both answers are checked again: a move only
     * follows who teaches the lesson now, and a lesson recorded as it is must still not need one.
     *
     * @param array{int,int}|null $target from target() or ClassSessionContractReassigner::attendanceTarget()
     * @param callable(): Response $write
     */
    public static function record(?array $target, ?int $sessionId, ?int $actorId, callable $write): Response
    {
        if ($target !== null) {
            $moved = app(ClassSessionContractReassigner::class)->reassign((int) $sessionId, $target[0],
                '點名的老師是同方案另一科的老師，改記為該科', $actorId, false, $target[1], true);
            if (isset($moved['locked'])) {
                throw new HttpResponseException(LearningRecordMutableOwnership::lockedResponse());
            }
            if (isset($moved['error'])) {
                throw self::refuse($moved['error']);
            }
        }
        $response = $write();
        if ($target !== null && $response->getStatusCode() >= 400) {
            throw new HttpResponseException($response);
        }
        // A lesson named by its slot is known only once written: the sign-in in the response carries it.
        $sessionId ??= (int) (json_decode((string) $response->getContent(), true)['ClassSessionID'] ?? 0);
        if ($target === null && $sessionId > 0 && $response->getStatusCode() < 400) {
            $session = ClassSession::query()->findOrFail($sessionId);
            $course = StudentClass::query()->find((int) $session->StudentClassID);
            if ($course && ClassSessionContractReassigner::attendanceTarget($course, substr((string) $session->SessionDate, 0, 10), (string) $session->StartTime) !== null) {
                throw self::refuse('這堂課的老師剛剛有變動，請重新整理後再點名。', 409);
            }
        }

        return $response;
    }

    /**
     * A lost response can be retried after the substitute pair was retired. The old course then has
     * no lesson to find. Under its lock check the durable move and active sign-in before creating one.
     * Do not infer a move from another subject having a lesson at this time: group slots allow that.
     *
     * @param array<string, mixed> $data
     */
    public static function findBySlot(StudentClass $source, array $data): ?ClassSession
    {
        $moved = DB::table('class_session_reassignments as r')
            ->join('ClassSession as cs', 'cs.id', '=', 'r.class_session_id')
            ->join('StudentSingIn as si', 'si.ClassSessionID', '=', 'cs.id')
            ->where('r.old_student_class_id', $source->ID)
            ->where('cs.StudentClassID', '<>', $source->ID)
            ->where('si.StudentID', $source->StudentID)->whereNull('si.VoidedAt')
            ->whereDate('cs.SessionDate', $data['SessionDate'])
            ->whereRaw('SUBSTRING(cs.StartTime, 1, 5) = ?', [substr((string) $data['StartTime'], 0, 5)])
            ->lockForUpdate()->first(['cs.id']);
        if ($moved) {
            throw new HttpResponseException(response()->json([
                'code' => 'attendance_slot_reassigned',
                'message' => '這堂課已改掛並登記，這次沒有重複點名。請重新整理後核對。',
            ], 409));
        }

        return ClassSession::where('StudentClassID', $source->ID)
            ->whereDate('SessionDate', $data['SessionDate'])
            ->whereRaw('SUBSTRING(StartTime, 1, 5) = ?', [substr((string) $data['StartTime'], 0, 5)])
            ->orderBy('id')
            ->first();
    }

    /**
     * A request without an id identifies a lesson by its whole interval. The start-minute
     * lookup may have found a longer or shorter lesson, including after a concurrent move.
     * Throw inside record() so any provisional reassignment rolls back with the refusal.
     *
     * @param array<string, mixed> $submitted
     */
    public static function assertSlot(array $submitted, ClassSession $lesson): void
    {
        if (!empty($submitted['ClassSessionID'])) {
            return;
        }
        if (substr((string) $lesson->SessionDate, 0, 10) !== \Carbon\Carbon::parse($submitted['SessionDate'])->toDateString()
            || substr((string) $lesson->StartTime, 0, 5) !== $submitted['StartTime']
            || substr((string) $lesson->EndTime, 0, 5) !== $submitted['EndTime']) {
            throw new HttpResponseException(response()->json([
                'code' => 'attendance_slot_changed',
                'message' => '該時段已有起訖時間不同的課，這次未點名。請重新整理並核對課表。',
            ], 409));
        }
    }

    /**
     * Bind a successful pool move to the original selection and the persisted occurrence.
     * Both a sign-in and an existing-lesson leave can result from a quick mark by slot.
     *
     * @return array<string, array<string, int|string>>
     */
    public static function receipt(int $requested, StudentClass $course, ClassSession $session, string $status): array
    {
        if ($requested === (int) $course->ID) {
            return [];
        }

        return ['pool_reassignment' => [
            'from' => $requested, 'StudentClassID' => (int) $session->StudentClassID,
            'StudentID' => (int) $course->StudentID, 'ClassSessionID' => (int) $session->id,
            'SessionDate' => substr((string) $session->SessionDate, 0, 10),
            'StartTime' => substr((string) $session->StartTime, 0, 5),
            'EndTime' => substr((string) $session->EndTime, 0, 5), 'Status' => $status,
        ]];
    }

    private static function refuse(string $message, int $status = 422): HttpResponseException
    {
        return new HttpResponseException(response()->json(['code' => AttendanceSubjectGuard::CODE, 'message' => $message], $status));
    }
}
