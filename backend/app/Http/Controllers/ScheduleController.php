<?php

namespace App\Http\Controllers;

use App\Exceptions\SuccessorShiftRefused;
use App\Services\AttendanceSubjectGuard;
use App\Services\CourseLeaveCascadeSuccessorShiftService;

use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\ClassSessionMaterializationService;
use App\Services\CourseLeaveCascadeService;
use App\Services\LeaveAttendanceService;
use App\Services\ScheduleGuardService;
use App\Services\Scheduling\ClassSessionContractReassigner;
use App\Services\Scheduling\ContractSlotParser;
use App\Services\Scheduling\CancelledLessonCapacity;
use App\Services\Scheduling\LessonNotHeld;
use App\Services\Scheduling\ReleasedClassSession;
use App\Services\SessionDeductionService;
use App\Services\StaleScheduleExceptionFilter;
use App\Support\DeadlockRetry;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ScheduleController extends Controller
{
    private const LEAVE_UNDO_WINDOW_SECONDS = 30;

    public function __construct(
        private ScheduleGuardService $scheduleGuardService,
        private LeaveAttendanceService $leaveAttendanceService
    ) {
    }

    public function index(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        $query = Schedule::query()
            ->leftJoin('StudentClass as sched_sc', 'sched_sc.ID', '=', 'schedules.student_course_id')
            ->select('schedules.*');

        if ($request->filled('branch_id')) {
            $bid = (int) $request->input('branch_id');
            if ($role !== 'super_admin' && !empty($campusIds) && !in_array($bid, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $query->whereRaw('COALESCE(sched_sc.teaching_campus_id, schedules.branch_id) = ?', [$bid]);
        } elseif (!empty($campusIds)) {
            $cids = array_values(array_map('intval', $campusIds));
            $placeholders = implode(',', array_fill(0, count($cids), '?'));
            if ($request->filled('student_course_id') || $request->filled('student_id')) {
                $query->where(function ($q) use ($cids, $placeholders) {
                    $q->whereIn('schedules.branch_id', $cids)
                      ->orWhereRaw("COALESCE(sched_sc.teaching_campus_id, schedules.branch_id) IN ({$placeholders})", $cids);
                });
            } else {
                $query->whereRaw("COALESCE(sched_sc.teaching_campus_id, schedules.branch_id) IN ({$placeholders})", $cids);
            }
        }

        if ($request->filled('student_id')) {
            $query->where('schedules.student_id', $request->input('student_id'));
        }

        if ($request->filled('teacher_id')) {
            $query->where('schedules.teacher_id', $request->input('teacher_id'));
        }

        if ($request->filled('student_course_id')) {
            $query->where('schedules.student_course_id', $request->input('student_course_id'));
        }

        if ($request->filled('start_time')) {
            $query->whereRaw('SUBSTRING(schedules.start_time, 1, 5) = ?', [
                substr((string) $request->input('start_time'), 0, 5),
            ]);
        }

        if ($request->filled('status')) {
            $statusInput = $request->input('status');
            if (str_contains($statusInput, ',')) {
                $statuses = array_map('trim', explode(',', $statusInput));
                $query->whereIn('schedules.status', $statuses);
            } else {
                $query->where('schedules.status', $statusInput);
            }
        }

        if ($request->filled('type')) {
            $typeInput = $request->input('type');
            if (str_contains($typeInput, ',')) {
                $types = array_filter(array_map('trim', explode(',', $typeInput)), fn ($type) => $type !== '');
                if (!empty($types)) {
                    $query->whereIn('schedules.type', $types);
                }
            } else {
                $query->where('schedules.type', $typeInput);
            }
        }

        // day_of_week filter (used by DirectorDashboard recurring schedules)
        if ($request->filled('day_of_week')) {
            $query->where('schedules.day_of_week', $request->input('day_of_week'));
        }

        // schedule_date__is=null — match rows with NULL schedule_date
        if ($request->input('schedule_date__is') === 'null') {
            $query->whereNull('schedules.schedule_date');
        } elseif ($request->filled('schedule_date')) {
            $query->where('schedules.schedule_date', $request->input('schedule_date'));
        }

        // Date range filters (start/end)
        if ($request->filled('start')) {
            $query->where('schedules.schedule_date', '>=', $request->input('start'));
        }
        if ($request->filled('end')) {
            $query->where('schedules.schedule_date', '<=', $request->input('end'));
        }

        // __limit shortcut
        if ($request->filled('__limit')) {
            $query->limit((int) $request->input('__limit'));
        }

        $perPage = $request->input('per_page');
        if ($perPage === 'all' || (int) $perPage >= 1000) {
            $query->limit(5000);
            return response()->json($query->orderBy('schedule_date', 'asc')->get());
        }

        return response()->json($query->orderBy('schedule_date', 'asc')->paginate(min((int) ($perPage ?? 200), 1000)));
    }

    /** @var (callable():mixed)|null test seam: runs between update()'s pre-check and its student lock */
    public static $beforeStudentLockForTests = null;

    /** #3738: the per-student write lock shared with the forced renewal, so slot checks and bookings serialize. */
    private static function lockStudentForWrite(int $studentId): void
    {
        CancelledLessonCapacity::lockStudentForWrite($studentId);
    }

    private static function scheduleCourse(int $courseId, bool $lock = false): ?object
    {
        if (!$courseId) {
            return null;
        }
        return DB::table('StudentClass as sc')->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->where('sc.ID', $courseId)->when($lock, fn ($q) => $q->sharedLock())
            ->first(['sc.ID', 'sc.StudentID', 'sc.TeacherID', 'sc.ClassType', 'sc.room_id', 'sc.ScheduleMode',
                'sc.StartDate', 'sc.EndDate', 'sc.trial_target_class_type', 'sc.teaching_campus_id', 'st.CampusID',
                DB::raw(StudentClass::teachingCampusSql().' as teachingCampus')]);
    }

    /** Recheck the metadata used for campus access, occupancy and date boundaries before writing. */
    private static function checkScheduleCourse(?object $preview): void
    {
        if ($preview && self::scheduleCourse((int) $preview->ID, true) != $preview) {
            abort(response()->json(['message' => '課程設定已變動，請重新整理後再排課。', 'code' => 'schedule_course_changed'], 409));
        }
    }

    private static function assignmentRefusal(?object $course, int $teacher, array $campusIds): ?array
    {
        if ($course && $course->teaching_campus_id) {
            $message = TeachingCampus::partnerTeacherRefusal($teacher, (int) $course->CampusID, (int) $course->teachingCampus);
            return $message ? ['message' => $message, 'code' => 'teacher_not_assignable'] : null;
        }
        return app(\App\Services\SubstituteService::class)->assignableTeacherRefusal($teacher, (int) ($course->TeacherID ?? 0), $campusIds);
    }

    public function store(Request $request)
    {
        // Defensive unwrap: older frontend sends JSON array [{...}] instead of object.
        $all = $request->all();
        if (array_keys($all) === [0] && is_array($all[0])) {
            $request->replace($all[0]);
        }

        $data = $request->validate([
            'student_id'           => 'required|integer',
            'teacher_id'           => 'nullable|integer',
            'subject'              => 'nullable|string|max:32',
            'day_of_week'          => 'required|integer|min:0|max:7',
            'start_time'           => 'required|string|max:8',
            'end_time'             => 'required|string|max:8',
            'duration_hours'       => 'nullable|numeric',
            'class_type'           => 'nullable|string|max:32',
            'status'               => 'nullable|string|max:32',
            'type'                 => 'nullable|string|max:16',
            'deduction'            => 'nullable|integer',
            'branch_id'            => 'required|integer',
            'schedule_date'        => 'nullable|date',
            'student_course_id'    => 'nullable|integer',
            'original_schedule_id' => 'nullable|integer',
        ]);

        $role = $request->attributes->get('auth_role');
        $authUser = $request->attributes->get('auth_user');
        $recordedByUserId = $authUser instanceof \App\Models\User
            ? (int) $authUser->getAttribute('id')
            : 0;
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        $branchId = (int) ($data['branch_id'] ?? 0);
        $courseId = (int) ($data['student_course_id'] ?? 0);
        $courseMeta = self::scheduleCourse($courseId);
        $ownerCampus = (int) ($courseMeta->CampusID ?? $branchId);
        if ($role !== 'super_admin' && !in_array($ownerCampus, $campusIds, true)) {
            if ($courseMeta && in_array($branchId, $campusIds, true) && $branchId !== (int) $courseMeta->teachingCampus) {
                return response()->json(['message' => '課程不屬於該分校，無法調課'], 422);
            }
            return response()->json(['message' => 'Forbidden'], 403);
        }

        if ($role === 'teacher') {
            $authTeacherId = (int) ($request->attributes->get('auth_teacher_id') ?? 0);
            if ($authTeacherId <= 0) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            if (!empty($data['teacher_id']) && (int) $data['teacher_id'] !== $authTeacherId) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            if (empty($data['teacher_id'])) {
                $data['teacher_id'] = $authTeacherId;
            }
        }

        $studentCampusId = (int) (Student::where('id', (int) $data['student_id'])->value('CampusID') ?? 0);
        if ($studentCampusId > 0 && $studentCampusId !== $ownerCampus) {
            return response()->json(['message' => '學生不屬於該分校，無法建立調課紀錄'], 422);
        }

        $effectiveTeacherId = (int) ($data['teacher_id'] ?? 0);
        $effectiveClassType = (string) ($data['class_type'] ?? 'one_on_one');
        $effectiveRoomId = null;

        $ownerStudentId = (int) $data['student_id'];
        if ($courseId > 0) {
            if (!$courseMeta) {
                return response()->json(['message' => '找不到對應課程，無法調課'], 422);
            }
            if (!in_array($branchId, [$ownerCampus, (int) $courseMeta->teachingCampus], true)) {
                return response()->json(['message' => '課程不屬於該分校，無法調課'], 422);
            }
            // #4001: the payload student must be the course owner; the write lock below is taken on that student.
            if ((int) $courseMeta->StudentID !== (int) $data['student_id']) {
                return response()->json(['message' => '學生與課程不符，無法建立調課紀錄', 'code' => 'student_course_mismatch'], 422);
            }
            $data['branch_id'] = $ownerCampus;
            $branchId = (int) $courseMeta->teachingCampus;
            $ownerStudentId = (int) $courseMeta->StudentID;

            if ($effectiveTeacherId <= 0) {
                $effectiveTeacherId = (int) ($courseMeta->TeacherID ?? 0);
            }
            if (empty($data['class_type'])) {
                $effectiveClassType = (string) ($courseMeta->ClassType ?: 'one_on_one');
            }
            if (!empty($courseMeta->room_id)) {
                $effectiveRoomId = (int) $courseMeta->room_id;
            }
        }

        if (!$courseMeta?->teaching_campus_id && $role !== 'teacher' && $effectiveTeacherId > 0
            && ($refusal = self::assignmentRefusal($courseMeta, $effectiveTeacherId, $campusIds))) {
            return response()->json($refusal, 422);
        }
        if ($effectiveTeacherId > 0) {
            $data['teacher_id'] = $effectiveTeacherId;
        }
        if (empty($data['class_type'])) {
            $data['class_type'] = $effectiveClassType;
        }
        if (empty($data['status'])) {
            $data['status'] = 'scheduled';
        }

        $boundaryResponse = $this->validateDateModeScheduleBoundary(
            $courseMeta ?? null,
            $data['schedule_date'] ?? null,
            (string) ($data['type'] ?? 'normal')
        );
        if ($boundaryResponse) {
            return $boundaryResponse;
        }

        // Extract origId early so FR-001/FR-002 guards can use it.
        $origId = $data['original_schedule_id'] ?? null;

        // FR-001: When creating a same-day substitute exception (status=scheduled +
        // original_schedule_id present, and the new schedule_date matches the original
        // schedule's date), verify a live ClassSession exists on that date.
        // Prevents orphaned schedules rows from being written for pure substitute assignments.
        //
        // NOTE: This guard must NOT fire for cross-date reschedule (調課) operations where
        // schedule_date (new date) differs from the original schedule's date. In that case,
        // the ClassSession is still on the original date and will be moved to the new date
        // by the subsequent reschedule-session API call. Firing here would block valid 調課.
        if (($data['status'] ?? 'scheduled') === 'scheduled'
            && (int) ($origId ?? 0) > 0
            && $courseId > 0
            && !empty($data['schedule_date'])
        ) {
            $origSched = Schedule::where('id', (int) $origId)->first();
            $isSameDaySubstitute = $origSched && $origSched->schedule_date === $data['schedule_date'];

            if ($isSameDaySubstitute) {
                $sessionExists = ClassSession::where('StudentClassID', $courseId)
                    ->whereDate('SessionDate', $data['schedule_date'])
                    ->whereRaw('SUBSTRING(StartTime, 1, 5) = ?', [substr((string) ($data['start_time'] ?? ''), 0, 5)])
                    ->whereNotIn('Status', ['cancelled', 'voided'])
                    ->exists();
                if (!$sessionExists) {
                    return response()->json([
                        'message' => '目標日期尚無課堂紀錄，請先確認課堂已建立再指派代課。',
                        'code'    => 'no_class_session',
                    ], 422);
                }
            } elseif ($origSched && $origSched->schedule_date !== $data['schedule_date']) {
                // Cross-date legacy clients write the destination marker before
                // calling reschedule-session to move the source ClassSession.
                // Without a source row, that second call cannot succeed and the
                // marker becomes the orphan schedule-only occurrence from #2002.
                $sourceSessionExists = ClassSession::query()
                    ->where('StudentClassID', $courseId)
                    ->whereDate('SessionDate', $origSched->schedule_date)
                    ->whereRaw('SUBSTRING(StartTime, 1, 5) = ?', [substr((string) $origSched->start_time, 0, 5)])
                    ->whereNotIn('Status', ['cancelled', 'voided'])
                    ->exists();
                if (!$sourceSessionExists) {
                    return response()->json([
                        'message' => '原日期尚無可移動的課堂紀錄，無法建立調課目標。',
                        'code' => 'source_class_session_missing',
                    ], 422);
                }
            }
        }

        // FR-003: When the payload teacher_id equals the contract teacher AND there is
        // already a different substitute assigned for the same reschedule anchor, redirect
        // both the guard check and the written row to the substitute teacher.
        // Prevents the contract teacher's other classes from blocking a valid 調課 reschedule
        // operation when the frontend sends a stale (contract) teacher_id.
        if (
            ($data['status'] ?? 'scheduled') === 'scheduled'
            && (int) ($origId ?? 0) > 0
            && $courseId > 0
            && $effectiveTeacherId > 0
            && $effectiveTeacherId === (int) ($courseMeta->TeacherID ?? 0)
        ) {
            $existingSubTeacherId = (int) (Schedule::where('student_course_id', $courseId)
                ->where('status', 'scheduled')
                ->where('original_schedule_id', (int) $origId)
                ->where('teacher_id', '!=', $effectiveTeacherId)
                ->orderByDesc('id')
                ->value('teacher_id') ?? 0);
            if ($existingSubTeacherId > 0) {
                $effectiveTeacherId = $existingSubTeacherId;
                $data['teacher_id'] = $effectiveTeacherId;
            }
        }

        // FR-002: When replacing an existing substitute row, look up its id so we can
        // pass it as exclude_schedule_id to the guard — preventing self-referential conflicts.
        $excludeScheduledId = null;
        if (($data['status'] ?? 'scheduled') === 'scheduled'
            && (int) ($origId ?? 0) > 0
            && $courseId > 0
            && !empty($data['schedule_date'])
        ) {
            $excludeScheduledId = Schedule::where('student_course_id', $courseId)
                ->whereDate('schedule_date', $data['schedule_date'])
                ->where('status', 'scheduled')
                ->where('original_schedule_id', $origId)
                ->value('id');
        }

        // 「代課 + 調課」 UX：前端常把 schedules.teacher_id 預設成 StudentClass.TeacherID（正班）。
        // 但若該次調課 anchor 已有一份代課 scheduled 列，實際上課為代課老師，
        // 仍用正班TeacherID 做容量檢查會發生假性「撞課」。
        //
        // 防呆：沿用同一 original_schedule_id 鏈結上最近一次代課老師，
        // 僅在未明確指定第三位老師時覆寫（payload 留白或等於正班）。
        if ($courseId > 0
            && ($data['status'] ?? 'scheduled') === 'scheduled'
            && (int) ($origId ?? 0) > 0
        ) {
            $contractTeacherIdForAnchor = (int) ($courseMeta->TeacherID ?? 0);
            $priorSubstituteTeacherId = (int) Schedule::query()
                ->where('student_course_id', $courseId)
                ->where('status', 'scheduled')
                ->where('original_schedule_id', (int) $origId)
                ->when($excludeScheduledId, function ($query) use ($excludeScheduledId): void {
                    $query->where('id', '!=', (int) $excludeScheduledId);
                })
                ->orderByDesc('id')
                ->value('teacher_id');
            if ($priorSubstituteTeacherId > 0
                && $priorSubstituteTeacherId !== $contractTeacherIdForAnchor
                && ($effectiveTeacherId <= 0 || $effectiveTeacherId === $contractTeacherIdForAnchor)) {
                $effectiveTeacherId = $priorSubstituteTeacherId;
                $data['teacher_id'] = $priorSubstituteTeacherId;
            }
        }

        if ($effectiveTeacherId > 0 && $courseMeta?->teaching_campus_id
            && ($refusal = self::assignmentRefusal($courseMeta, $effectiveTeacherId, $campusIds))) {
            return response()->json($refusal, 422);
        }

        // #6530: a timetable row must not give a shared pool's lesson to the pool's other teacher. Checked after every
        // teacher redirect above. The lesson itself is moved by 指定代課 / reschedule-session, not here.
        if (strtolower((string) $data['status']) === 'scheduled' && ($refusal = ClassSessionContractReassigner::refusalForTeacher(
            $courseId > 0 ? StudentClass::find($courseId) : null, $effectiveTeacherId))) {
            return response()->json(['message' => $refusal, 'code' => AttendanceSubjectGuard::CODE], 422);
        }

        // #3824: a filled+approved occurrence keeps its teacher and its live row. Checked after the campus check and
        // after every teacher redirect above, so the teacher actually written is compared; any other status
        // (e.g. a rescheduled anchor) would delete the pin row.
        if ($courseId > 0
            && ($locked = \App\Support\LearningRecordMutableOwnership::protectedRecordForSlot($courseId, $data['schedule_date'] ?? null, $data['start_time']))
            && (($effectiveTeacherId > 0 && (int) $locked->TeacherID !== $effectiveTeacherId) || $data['status'] !== 'scheduled')) {
            return \App\Support\LearningRecordMutableOwnership::lockedResponse();
        }

        $capacityPayload = [
            'teacher_id'          => $effectiveTeacherId,
            'class_type'          => $effectiveClassType,
            // in-app #426: a linked trial course carries its target class type.
            'trial_target_class_type' => $effectiveClassType === 'trial' && $courseId > 0
                ? DB::table('StudentClass')->where('ID', $courseId)->value('trial_target_class_type')
                : null,
            'room_id'             => $effectiveRoomId,
            'branch_id'           => $branchId,
            'schedule_date'       => $data['schedule_date'] ?? null,
            'start_time'          => $data['start_time'] ?? null,
            'end_time'            => $data['end_time'] ?? null,
            'exclude_student_id'  => (int) ($data['student_id'] ?? 0),
            'exclude_schedule_id' => $excludeScheduledId,
        ];
        if (($data['status'] ?? 'scheduled') === 'scheduled') {
            $guardConflicts = $this->scheduleGuardService->validateScheduleOccurrence($capacityPayload);

            if (!empty($guardConflicts)) {
                Log::warning('Schedule create conflict', [
                    'student_id' => (int) ($data['student_id'] ?? 0),
                    'teacher_id' => $effectiveTeacherId,
                    'student_course_id' => $courseId > 0 ? $courseId : null,
                    'branch_id' => $branchId,
                    'schedule_date' => $data['schedule_date'] ?? null,
                    'start_time' => $data['start_time'] ?? null,
                    'end_time' => $data['end_time'] ?? null,
                    'class_type' => $effectiveClassType,
                    'conflict_count' => count($guardConflicts),
                    'conflict_types' => array_values(array_unique(array_filter(array_map(
                        static fn ($conflict) => $conflict['type'] ?? null,
                        $guardConflicts
                    )))),
                ]);
                return response()->json([
                    'message' => $guardConflicts[0]['message'] ?? 'Teacher scheduling conflict detected',
                    'conflicts' => $guardConflicts,
                    'suggested_actions' => $guardConflicts[0]['suggested_actions'] ?? [],
                ], 409);
            }
        }

        $status = strtolower((string) ($data['status'] ?? 'scheduled'));
        if ($status === 'leave') {
            if ($courseId <= 0 || empty($data['schedule_date'])) {
                return response()->json(['message' => '請假需指定課程與堂次日期'], 422);
            }

            try {
                return DB::transaction(function () use ($data, $courseId, $recordedByUserId, $courseMeta) {
                    self::checkScheduleCourse($courseMeta);
                    $schedule = Schedule::create($data);
                    // #3914: the calendar row's start time names the lesson when the date holds two.
                    [$rows, $extendedEndDate, $leaveSessionDate, $leaveSessionId] = CourseLeaveCascadeService::applyLeaveCascade((int) $courseId, (string) $data['schedule_date'],
                        CourseLeaveCascadeService::sessionIdAt((int) $courseId, (string) $data['schedule_date'], $data['start_time'] ?? null));
                    $course = StudentClass::where('ID', $courseId)->first();

                    /** @var ClassSession|null $leaveSession */
                    $leaveSession = ClassSession::query()->whereKey($leaveSessionId)->first();
                    if ($leaveSession) {
                        if ($course && !StudentSignIn::where('ClassSessionID', $leaveSession->id)->whereNull('VoidedAt')->exists()) {
                            $campusId = (int) (Student::where('id', (int) $course->StudentID)->value('CampusID') ?? 0);
                            $this->leaveAttendanceService->createClosedForSession(
                                $leaveSession,
                                $course,
                                $recordedByUserId,
                                null,
                                $campusId
                            );
                        }
                    }

                    return response()->json([
                        'message' => $course && strtolower((string) ($course->ScheduleMode ?? 'count')) === 'date'
                            ? '請假登記完成：本堂已標記請假，月結課程維持原合約日期區間，不補課、不延長到期日'
                            : '請假登記完成：本堂已標記請假，未來既有上課日不變，並於尾端補上堂次',
                        ...($course ? CourseLeaveCascadeService::leaveOutcomeForCourse($course) : []),
                        'policy' => CourseLeaveCascadeService::POLICY_KEEP_FUTURE_DATES_APPEND_TAIL,
                        'schedule' => $schedule,
                        'leave_session_date' => $leaveSessionDate,
                        'extended_end_date' => $extendedEndDate,
                        'class_sessions' => $rows,
                        'undo' => [
                            'schedule_id' => (int) $schedule->id,
                            'undo_window_seconds' => self::LEAVE_UNDO_WINDOW_SECONDS,
                            'undo_deadline_ms' => (int) round(microtime(true) * 1000) + self::LEAVE_UNDO_WINDOW_SECONDS * 1000,
                        ],
                    ], 201);
                });
            } catch (\InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        $standaloneMakeup = self::isExtraScheduleType($data['type'] ?? null)
            && !$origId && $courseId > 0 && !empty($data['schedule_date'])
            && in_array($status, ['scheduled', 'rescheduled'], true);

        // Reschedule markers are idempotent per concrete course/date/start slot.
        // The frontend may retry with a stale calendar snapshot; serializing on
        // the parent course prevents concurrent retries from creating another
        // marker. Exact-slot duplicate history is collapsed while distinct
        // same-day lessons remain untouched.
        if ($status === 'rescheduled' && !$standaloneMakeup && $courseId > 0 && !empty($data['schedule_date'])) {
            return DB::transaction(function () use ($courseId, $data, $courseMeta) {
                $lockedCourse = DB::table('StudentClass')
                    ->where('ID', $courseId)
                    ->lockForUpdate()
                    ->first();
                if (!$lockedCourse) {
                    return response()->json(['message' => '找不到對應課程，無法調課'], 422);
                }
                self::checkScheduleCourse($courseMeta);
                $startHm = substr((string) ($data['start_time'] ?? ''), 0, 5);

                Schedule::query()->where('student_course_id', $courseId)
                    ->whereDate('schedule_date', $data['schedule_date'])
                    ->where('status', 'scheduled')
                    ->whereRaw('SUBSTRING(start_time, 1, 5) = ?', [$startHm])
                    ->delete();

                $existing = Schedule::query()->where('student_course_id', $courseId)
                    ->whereDate('schedule_date', $data['schedule_date'])
                    ->where('status', 'rescheduled')
                    ->whereRaw('SUBSTRING(start_time, 1, 5) = ?', [$startHm])
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    $existing->update(array_filter($data, fn ($v) => $v !== null));
                    $duplicateIds = Schedule::query()->where('student_course_id', $courseId)
                        ->whereDate('schedule_date', $data['schedule_date'])
                        ->where('status', 'rescheduled')
                        ->whereRaw('SUBSTRING(start_time, 1, 5) = ?', [$startHm])
                        ->where('id', '!=', $existing->id)
                        ->pluck('id');
                    if ($duplicateIds->isNotEmpty()) {
                        Schedule::query()->whereIn('original_schedule_id', $duplicateIds)
                            ->update(['original_schedule_id' => $existing->id]);
                        Schedule::query()->whereIn('id', $duplicateIds)->delete();
                    }
                    $this->ensureClassSessionForScheduleData($existing->toArray());

                    return response()->json(array_merge($existing->toArray(), [
                        'write_disposition' => 'reused',
                    ]), 201);
                }

                $schedule = Schedule::query()->create($data);
                $this->ensureClassSessionForScheduleData($schedule->toArray());

                return response()->json(array_merge($schedule->toArray(), [
                    'write_disposition' => 'created',
                ]), 201);
            });
        }

        // Student mutex -> current covering metadata -> occupancy -> row write/projection, under one retry boundary.
        return DB::transaction(function () use ($status, $courseId, $origId, $data, $ownerStudentId, $courseMeta, $capacityPayload, $standaloneMakeup) {
            self::lockStudentForWrite($ownerStudentId);
            if (strtolower((string) $data['status']) === 'scheduled') {
                // Repeat the native capacity decision inside the write transaction. Student locks alone do not
                // serialize different students taking the same teacher slot; metadata precedes occupancy/course X.
                if ($courseMeta) {
                    $current = DB::table(DB::raw('StudentClass FORCE INDEX (idx_sc_current_metadata)'))
                        ->where('ID', $courseMeta->ID)->sharedLock()->first(['ID', 'StudentID', 'TeacherID', 'ClassType', 'room_id']);
                    foreach (['StudentID', 'TeacherID', 'ClassType', 'room_id'] as $field) {
                        if (!$current || (string) $current->$field !== (string) $courseMeta->$field) {
                            abort(response()->json(['message' => '課程設定已變動，請重新整理後再排課。', 'code' => 'schedule_course_changed'], 409));
                        }
                    }
                }
                $conflicts = $this->scheduleGuardService->validateScheduleOccurrence($capacityPayload, true);
                if ($conflicts !== []) abort(response()->json(['message' => $conflicts[0]['message'], 'conflicts' => $conflicts,
                    'suggested_actions' => $conflicts[0]['suggested_actions'] ?? []], 409));
                // #3974: a new booking (not a substitute or 調課) runs the canonical student slot guard for every date. The
                // materialization below skips it for past dates, so a booking on a lesson already held (a forced
                // renewal's completed row) could add a second lesson. Same exemptions (shared package, trial); student locked.
                if (!$origId && $courseId > 0 && !empty($data['schedule_date']) && ($course = StudentClass::find($courseId))
                    && ($slotConflict = app(ClassSessionMaterializationService::class)->findStudentSlotConflict(
                        $course, (string) $data['schedule_date'], (string) $data['start_time'], (string) $data['end_time'],
                        asOf: (string) $data['schedule_date'], lock: true))) {
                    throw $slotConflict;
                }
            }

            self::checkScheduleCourse($courseMeta);

            if ($standaloneMakeup) {
                $this->ensureStandaloneMakeupIsNew($data);
            }

            // Prevent duplicate scheduled rows for reschedule/substitute on same course+date+time.
            // If an identical row already exists, update it instead of creating a new one.
            // ($origId was already extracted above for FR-001/FR-002 guards.)
            if ($status === 'scheduled' && $courseId > 0 && !empty($data['schedule_date']) && $origId) {
                $existing = Schedule::where('student_course_id', $courseId)
                    ->whereDate('schedule_date', $data['schedule_date'])
                    ->whereRaw('SUBSTRING(start_time, 1, 5) = ?', [substr((string) ($data['start_time'] ?? ''), 0, 5)])
                    ->where('status', 'scheduled')
                    ->where(function ($query) use ($origId): void {
                        $query->where('original_schedule_id', $origId)
                            ->orWhereNull('original_schedule_id');
                    })
                    ->orderByRaw('CASE WHEN original_schedule_id = ? THEN 0 ELSE 1 END', [(int) $origId])
                    ->lockForUpdate()->first();
                if ($existing) {
                    $existing->update(array_filter($data, fn ($v) => $v !== null));
                    $this->ensureClassSessionForScheduleData($existing->toArray());
                    return response()->json(array_merge($existing->toArray(), [
                        'write_disposition' => 'reused',
                    ]), 201);
                }
            }

            $schedule = Schedule::create($data);
            // A new dated lesson can fill a vacancy. A move or a change to an existing schedule cannot.
            $this->ensureClassSessionForScheduleData($schedule->toArray(), !$origId && ($standaloneMakeup || $status === 'scheduled'));
            return response()->json(array_merge($schedule->toArray(), [
                'write_disposition' => 'created',
            ]), 201);
        }, 3);
    }

    /** Called under the student write lock, before changing a schedule or its projected lesson. */
    private function ensureStandaloneMakeupIsNew(array $data): void
    {
        $start = ContractSlotParser::normalizeHm($data['start_time']) ?? $data['start_time'];
        $date = Carbon::parse($data['schedule_date'])->toDateString();
        // A moved extra becomes a source marker. Its destination, not the marker, owns the booking.
        $candidates = Schedule::query()
            ->where('student_course_id', $data['student_course_id'])
            ->where('schedule_date', $date)
            ->where(fn ($q) => $q->whereRaw('LOWER(type) = ?', ['extra'])
                ->orWhere(fn ($dest) => $dest->where('status', 'scheduled')->where('original_schedule_id', '>', 0)))
            ->whereIn('status', ['scheduled', 'rescheduled'])
            ->whereNotExists(fn ($dest) => $dest->selectRaw('1')->from('schedules as dest')
                ->where('schedules.status', 'rescheduled')
                ->whereColumn('dest.student_course_id', 'schedules.student_course_id')
                ->whereColumn('dest.original_schedule_id', 'schedules.id'))
            ->get(['student_course_id', 'start_time', 'type', 'original_schedule_id'])
            ->filter(fn ($row) => (ContractSlotParser::normalizeHm($row->start_time) ?? $row->start_time) === $start);
        $live = app(StaleScheduleExceptionFilter::class)->rejectStale($candidates, $date);
        if ($this->includesMakeup($live, (int) $data['student_course_id'])) {
            abort(response()->json([
                'code' => 'makeup_already_scheduled',
                'message' => '這門課在同一時間已安排補課。請重新整理課表查看原有的補課時段。',
            ], 409));
        }
    }

    private static function isExtraScheduleType(?string $type): bool
    {
        return strtolower((string) $type) === 'extra';
    }

    /** Atomic moves store a normal destination linked to the previous schedule, including after another move. */
    private function includesMakeup(array $live, int $courseId): bool
    {
        $parents = [];
        foreach ($live as $row) {
            if (self::isExtraScheduleType($row->type)) {
                return true;
            }
            $parents[] = (int) $row->original_schedule_id;
        }
        if (!$parents) {
            return false;
        }

        // Only an occupied destination needs its lineage. Read links for this course once, even for a long chain.
        $links = DB::table('schedules')->where('student_course_id', $courseId)
            ->get(['id', 'type', 'original_schedule_id'])->keyBy('id');
        while ($parents) {
            $link = $links->pull(array_pop($parents));
            if ($link && self::isExtraScheduleType($link->type)) {
                return true;
            }
            if ($link && $link->original_schedule_id) {
                $parents[] = (int) $link->original_schedule_id;
            }
        }
        return false;
    }

    public function undoLeave(Request $request, Schedule $schedule)
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => '僅主任/管理員可撤銷請假'], 403);
        }

        $courseMeta = self::scheduleCourse((int) $schedule->student_course_id);
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        $branchId = (int) ($courseMeta->CampusID ?? $schedule->branch_id);
        if ($role !== 'super_admin' && !in_array($branchId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $status = strtolower((string) ($schedule->status ?? ''));
        if ($status !== 'leave') {
            return response()->json(['message' => '僅能撤銷一般請假記錄'], 422);
        }

        $courseId = (int) ($schedule->student_course_id ?? 0);
        $scheduleDate = $schedule->schedule_date ? Carbon::parse($schedule->schedule_date)->toDateString() : null;
        if ($courseId <= 0 || !$scheduleDate) {
            return response()->json(['message' => '缺少課程或請假日期，無法撤銷'], 422);
        }

        // #142 §1 / #596: 取消請假不再受 LEAVE_UNDO_WINDOW_SECONDS（前端 undo-toast 用途）限制。
        // 撤銷安全性由 CourseLeaveCascadeService::undoLeaveCascade 的「下游已上課堂次」護欄把關，
        // 與請假建立時間無關，主任因此可隨時取消尚未產生後續上課記錄的請假。
        try {
            $actorId = $request->attributes->get('auth_user')?->id;
            return DB::transaction(function () use ($schedule, $courseId, $scheduleDate, $courseMeta, $actorId) {
                $schedule = self::lockUnchangedSchedule($schedule);
                self::checkScheduleCourse($courseMeta);
                $lessonId = CourseLeaveCascadeService::sessionIdAt($courseId, $scheduleDate, $schedule->start_time ?? null);
                [$rows, $extendedEndDate, $leaveSessionDate, $recoveryWarning] = CourseLeaveCascadeService::undoLeaveCascade($courseId, $scheduleDate, $lessonId, $actorId);
                $schedule->delete();
                // Legacy leave markers can lack a start time when the day has a single active lesson.
                $restored = ClassSession::where('StudentClassID', $courseId)->where('SessionDate', $leaveSessionDate)
                    ->whereRaw("LOWER(COALESCE(Status, '')) != 'cancelled'")
                    ->when($lessonId, fn ($q) => $q->whereKey($lessonId))->sole();
                $this->scheduleGuardService->checkBookingChange(StudentClass::findOrFail($courseId), $restored, 'undo_leave_schedule_conflict');

                return response()->json([
                    'message' => $recoveryWarning === 'tail_missing'
                        ? '已撤銷請假；找不到原順延尾堂，系統未改動其他堂次，請再做堂數對帳。'
                        : '已撤銷請假，堂次與順延排程已回復',
                    'warning' => $recoveryWarning,
                    'leave_session_date' => $leaveSessionDate,
                    'extended_end_date' => $extendedEndDate,
                    'class_sessions' => $rows,
                ]);
            }, DeadlockRetry::ATTEMPTS);
        } catch (SuccessorShiftRefused $e) {
            return response()->json(['message' => $e->getMessage(),
                'code' => 'undo_leave_successor_shift_active',
                'affected_lessons' => $e->plan()['affected_lessons']], 422);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'undo_leave_blocked',
            ], 422);
        }
    }

    /**
     * Cancel a leave identified by its ClassSession id (the unit the calendar/
     * attendance UI actually holds). Resolves the course + date and reuses the
     * same cascade reversal + safety guard as undoLeave; cleans up the snake_case
     * schedules leave row(s). #142 §1 / #596.
     */
    public function undoLeaveBySession(Request $request)
    {
        return $this->handleLeaveUndo($request, false);
    }

    private function handleLeaveUndo(Request $request, bool $preview)
    {
        $data = $request->validate([
            'class_session_id' => 'required|integer',
        ]);
        $sessionId = (int) $data['class_session_id'];

        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => '僅主任/管理員可撤銷請假'], 403);
        }

        try {
            return DB::transaction(function () use ($sessionId, $request, $role, $preview) {
                $session = ClassSession::where('id', $sessionId)->lockForUpdate()->first();
                if (!$session) {
                    return response()->json(['message' => '找不到堂次'], 404);
                }

                $courseId = (int) $session->StudentClassID;
                $course = StudentClass::where('ID', $courseId)->lockForUpdate()->first();
                if (!$course) {
                    return response()->json(['message' => '找不到課程'], 404);
                }

                $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
                $studentCampusId = (int) (Student::where('id', (int) $course->StudentID)->value('CampusID') ?? 0);
                if ($role !== 'super_admin' && !in_array($studentCampusId, $campusIds, true)) {
                    return response()->json(['message' => 'Forbidden'], 403);
                }

                $csStatus = strtolower((string) ($session->Status ?? ''));
                // 請假的單一真相是 StudentSingIn.Status='leave'；部分路徑沒同步把 ClassSession.Status
                // 設為 leave（殘留 scheduled），舊邏輯只認 ClassSession.Status 會誤判「非請假」而擋下撤銷
                // （in-app #169：課表寫請假、點開非請假、收不回）。因此一併認列「該堂有未作廢請假簽到」。
                $hasLeaveSignIn = StudentSignIn::where('ClassSessionID', $sessionId)
                    ->whereNull('VoidedAt')
                    ->whereIn('Status', CourseLeaveCascadeService::LEAVE_SIGN_IN_STATUSES)
                    ->exists();

                // A supplementary leave has its own debit reversal and tail, even with a live leave sign-in.
                if ($csStatus === 'leave_adjusted') {
                    return response()->json(['message' => '這堂課已補請假，不能直接取消。請保留原紀錄，交由總部核對。', 'code' => 'undo_leave_blocked'], 422);
                }
                if ($csStatus !== 'leave' && !($csStatus === 'scheduled' && $hasLeaveSignIn)) {
                    return response()->json(['message' => '僅能撤銷請假狀態的堂次'], 422);
                }

                $sessionDate = Carbon::parse($session->SessionDate)->toDateString();

                $cascade = $csStatus === 'leave' || CourseLeaveCascadeSuccessorShiftService::shiftTail($courseId, $sessionId);
                if (!$cascade) {
                    CourseLeaveCascadeSuccessorShiftService::assertUndoAllowed($course, $sessionId);
                }
                if ($preview) {
                    $warning = $cascade ? CourseLeaveCascadeService::checkLeaveUndo($courseId, $sessionDate, $sessionId) : null;
                    return response()->json(['action' => 'undo_leave', 'available' => true, 'warning' => $warning]);
                }

                $actorId = $request->attributes->get('auth_user')?->id;
                if ($cascade) {
                    // 正常請假：走 cascade 反轉（含下游已上課護欄、回復順延尾堂）。
                    [$rows, $extendedEndDate, $leaveSessionDate, $recoveryWarning] = CourseLeaveCascadeService::undoLeaveCascade($courseId, $sessionDate, $sessionId, $actorId);
                } else {
                    // The occurrence is still scheduled. Only the orphaned leave sign-in needs voiding.
                    CourseLeaveCascadeService::voidLeaveSignIns($sessionId, $actorId, '撤銷請假（簽到/堂次狀態不一致修正）');
                    $rows = CourseLeaveCascadeService::fetchCourseSessionRows($courseId);
                    $extendedEndDate = null;
                    $leaveSessionDate = $sessionDate;
                }

                $this->deleteLeaveMarkers($courseId, $sessionDate, (string) $session->StartTime); // #3914 review: only this lesson's marker
                $this->scheduleGuardService->checkBookingChange($course, $session, 'undo_leave_schedule_conflict');

                return response()->json([
                    'message' => ($recoveryWarning ?? null) === 'tail_missing'
                        ? '已撤銷請假；找不到原順延尾堂，系統未改動其他堂次，請再做堂數對帳。'
                        : '已撤銷請假，堂次與順延排程已回復',
                    'warning' => $recoveryWarning ?? null,
                    'leave_session_date' => $leaveSessionDate,
                    'extended_end_date' => $extendedEndDate,
                    'class_sessions' => $rows,
                ]);
            }, DeadlockRetry::ATTEMPTS);
        } catch (SuccessorShiftRefused $e) {
            return response()->json(['message' => $e->getMessage(),
                'code' => 'undo_leave_successor_shift_active',
                'affected_lessons' => $e->plan()['affected_lessons']], 422);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'undo_leave_blocked',
            ], 422);
        }
    }

    public function retroLeave(Request $request)
    {
        $data = $request->validate([
            'student_course_id' => 'required|integer',
            'class_session_id'  => 'nullable|integer',
            'session_date'      => 'required|date',
            'reason'            => 'nullable|string|max:255',
        ]);

        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => '僅主任/管理員可執行補請假'], 403);
        }

        $authUser = $request->attributes->get('auth_user');
        $authUserId = (int) ($authUser->id ?? 0);
        $courseId = (int) $data['student_course_id'];
        $classSessionId = (int) ($data['class_session_id'] ?? 0);
        $sessionDate = Carbon::parse($data['session_date'])->toDateString();
        $reason = trim((string) ($data['reason'] ?? ''));

        try {
            return DB::transaction(function () use ($courseId, $classSessionId, $sessionDate, $reason, $authUserId, $role, $request) {
                $course = StudentClass::where('ID', $courseId)->lockForUpdate()->first();
                if (!$course) {
                    return response()->json(['message' => '找不到課程'], 404);
                }

                $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
                $studentCampusId = (int) (Student::where('id', (int) $course->StudentID)->value('CampusID') ?? 0);
                if ($role !== 'super_admin' && !in_array($studentCampusId, $campusIds, true)) {
                    return response()->json(['message' => 'Forbidden'], 403);
                }

                if ($classSessionId <= 0 && $this->dateHasTwoLessons($courseId, $sessionDate)) { // #3914 review: never pick the first
                    return response()->json(['message' => '這門課這天有兩堂以上，請從要請假的那一堂操作。', 'code' => 'lesson_required'], 422);
                }
                $sessionQuery = ClassSession::where('StudentClassID', $courseId)
                    ->whereRaw("DATE(SessionDate) = ?", [$sessionDate]);
                if ($classSessionId > 0) {
                    $sessionQuery->where('id', $classSessionId);
                }
                $session = $sessionQuery
                    ->lockForUpdate()
                    ->first();
                if (!$session) {
                    return response()->json(['message' => '找不到該日堂次'], 404);
                }

                $status = strtolower((string) ($session->Status ?? ''));

                if (in_array($status, ['leave', 'leave_adjusted', 'cancelled'], true)) {
                    return response()->json(['message' => '該堂已是請假/取消狀態'], 422);
                }

                $isAttended = in_array($status, ['attended', 'completed', 'late', 'present', 'absent'], true);

                if (!$isAttended && $status === 'scheduled') {
                    [$rows, $extendedEndDate, $leaveSessionDate] = CourseLeaveCascadeService::applyLeaveCascade($courseId, $sessionDate, (int) $session->id);
                    return response()->json([
                        'message'             => strtolower((string) ($course->ScheduleMode ?? 'count')) === 'date'
                            ? '請假登記完成：本堂已標記請假，月結課程維持原合約日期區間，不補課、不延長到期日'
                            : '請假登記完成：本堂已標記請假，未來既有上課日不變，並於尾端補上堂次',
                        ...CourseLeaveCascadeService::leaveOutcomeForCourse($course),
                        'policy'              => CourseLeaveCascadeService::POLICY_KEEP_FUTURE_DATES_APPEND_TAIL,
                        'leave_session_date'  => $leaveSessionDate,
                        'extended_end_date'   => $extendedEndDate,
                        'class_sessions'      => $rows,
                    ]);
                }

                // ── Void attendance records ──
                // Query ALL sign-ins (including already-voided) to decide whether
                // to create a new leave record or just void the active one.
                $allSignIns = StudentSignIn::where('ClassSessionID', $session->id)
                    ->lockForUpdate()
                    ->get();

                $activeSignIns = $allSignIns->filter(fn ($si) => $si->VoidedAt === null);

                foreach ($activeSignIns as $si) {
                    $si->VoidedAt = now();
                    $si->VoidedByUserID = $authUserId;
                    $si->VoidReason = $reason ?: '補請假：已上課改請假';
                    $si->save();
                }

                // ── Void learning records ──
                $learningRecords = LearningRecord::where('ClassSessionID', $session->id)
                    ->active()
                    ->lockForUpdate()
                    ->get();

                foreach ($learningRecords as $lr) {
                    $lr->VoidedAt = now();
                    $lr->VoidedByUserID = $authUserId;
                    $lr->VoidReason = $reason ?: '補請假：已上課改請假';
                    $lr->save();
                }

                // ── Reverse ledger entry ──
                SessionDeductionService::reverseForSession(
                    $courseId,
                    (int) $session->id,
                    'retro_leave',
                    $authUserId,
                    $reason ?: '補請假沖回'
                );

                $session->Status = 'leave_adjusted';
                $session->Note = CourseLeaveCascadeService::appendNote($session->Note, 'retro-leave');
                $session->save();

                // Founder Decision 2026-07-26: retro-leave also keeps future dates + append tail.
                [$rows, $extendedEndDate] = CourseLeaveCascadeService::appendTailAfterLeave($courseId, $sessionDate, $session);

                // ── Recompute counters from ledger ──
                SessionDeductionService::recomputeCounters($courseId);

                // Only create a new leave sign-in if no sign-in record exists at
                // all for this ClassSession.  Avoids unique-key collision on
                // ClassSessionID while keeping the voided audit trail intact.
                if ($allSignIns->isEmpty()) {
                    $campusId = (int) (Student::where('id', (int) $course->StudentID)->value('CampusID') ?? 0);
                    $this->leaveAttendanceService->createClosedForSession(
                        $session,
                        $course,
                        $authUserId,
                        null,
                        $campusId
                    );
                }

                return response()->json([
                        'message'             => strtolower((string) ($course->ScheduleMode ?? 'count')) === 'date'
                            ? '補請假完成：本堂標記請假，月結課程維持原合約日期區間，不補課、不延長到期日'
                            : '補請假完成：堂數已沖回、本堂標記請假；未來既有上課日不變，並於尾端補上堂次',
                    ...CourseLeaveCascadeService::leaveOutcomeForCourse($course),
                    'policy'              => CourseLeaveCascadeService::POLICY_KEEP_FUTURE_DATES_APPEND_TAIL,
                    'leave_session_date'  => $sessionDate,
                    'extended_end_date'   => $extendedEndDate,
                    'class_sessions'      => $rows,
                ]);
            }, \App\Support\DeadlockRetry::ATTEMPTS);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Dry-run leave plan for UI impact preview.
     * Ordinary leave uses KEEP_FUTURE_DATES_APPEND_TAIL (vacated/moves empty).
     * Does not write ClassSession / schedules.
     */
    public function leaveCascadePreview(Request $request)
    {
        if ($request->input('action') === 'undo_leave') {
            return $this->handleLeaveUndo($request, true);
        }

        $data = $request->validate([
            'student_course_id' => 'required|integer',
            'schedule_date' => 'required|date',
            'class_session_id' => 'nullable|integer',
            'policy' => 'nullable|string|in:KEEP_FUTURE_DATES_APPEND_TAIL,SHIFT_FUTURE_DATES_APPEND_TAIL',
        ]);

        $courseId = (int) $data['student_course_id'];
        $leaveDate = Carbon::parse($data['schedule_date'])->toDateString();
        $sessionId = isset($data['class_session_id']) ? (int) $data['class_session_id'] : 0;
        $policy = (string) ($data['policy'] ?? CourseLeaveCascadeService::DEFAULT_LEAVE_POLICY);

        $courseRow = DB::table('StudentClass')->where('ID', $courseId)->first();
        if (!$courseRow) {
            return response()->json(['message' => '找不到課程'], 404);
        }

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        $studentCampusId = (int) (DB::table('Student')->where('id', (int) $courseRow->StudentID)->value('CampusID') ?? 0);
        if ($role !== 'super_admin' && !empty($campusIds) && !in_array($studentCampusId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        try {
            $plan = CourseLeaveCascadeService::previewLeaveCascadeForCourse(
                $courseId,
                $leaveDate,
                $sessionId > 0 ? $sessionId : null,
                $policy
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($plan);
    }

    /**
     * Trigger leave cascade from a ClassSession ID.
     * Used when a session was already marked leave (e.g. via attendance)
     * but the cascade (shift + append) was not yet executed.
     */
    public function leaveBySession(Request $request)
    {
        $data = $request->validate([
            'class_session_id' => 'required|integer',
        ]);

        $sessionId = (int) $data['class_session_id'];

        try {
            return DB::transaction(function () use ($sessionId, $request) {
                $session = ClassSession::where('id', $sessionId)->lockForUpdate()->first();
                if (!$session) {
                    return response()->json(['message' => '找不到堂次'], 404);
                }

                $courseId = (int) $session->StudentClassID;
                $course   = StudentClass::where('ID', $courseId)->lockForUpdate()->first();
                if (!$course) {
                    return response()->json(['message' => '找不到課程'], 404);
                }

                $role      = $request->attributes->get('auth_role');
                $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
                $studentCampusId = (int) (Student::where('id', (int) $course->StudentID)->value('CampusID') ?? 0);
                if ($role !== 'super_admin' && !in_array($studentCampusId, $campusIds, true)) {
                    return response()->json(['message' => 'Forbidden'], 403);
                }

                $sessionDate = Carbon::parse($session->SessionDate)->toDateString();

                // Run cascade (accepts leave sessions where cascade hasn't run)
                [$rows, $extendedEndDate, $leaveSessionDate] =
                    CourseLeaveCascadeService::applyLeaveCascade($courseId, $sessionDate, (int) $session->id);

                $hasSignIn = StudentSignIn::where('ClassSessionID', (int) $session->id)
                    ->whereNull('VoidedAt')
                    ->exists();
                if (!$hasSignIn) {
                    $authUser = $request->attributes->get('auth_user');
                    $this->leaveAttendanceService->createClosedForSession(
                        $session,
                        $course,
                        (int) ($authUser->id ?? 0),
                        null,
                        $studentCampusId
                    );
                }

                // Record schedules leave entry (created after cascade so the "already cascaded"
                // detection in applyLeaveCascade doesn't fire on retries)
                CourseLeaveCascadeService::recordLeaveMarker($course, $session);

                return response()->json([
                    'message'            => strtolower((string) ($course->ScheduleMode ?? 'count')) === 'date'
                        ? '已請假：月結課程維持原合約日期區間，不補課、不延長到期日'
                        : '已請假：未來既有上課日不變，並於尾端補上堂次',
                    ...CourseLeaveCascadeService::leaveOutcomeForCourse($course),
                    'policy'             => CourseLeaveCascadeService::POLICY_KEEP_FUTURE_DATES_APPEND_TAIL,
                    'leave_session_date' => $leaveSessionDate,
                    'extended_end_date'  => $extendedEndDate,
                    'class_sessions'     => $rows,
                ]);
            });
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Bulk leave for a holiday period: mark all eligible sessions in the
     * given branch + date range as leave, with the same KEEP-dates + append logic.
     */
    public function bulkHolidayLeave(Request $request)
    {
        $data = $request->validate([
            'branch_id'  => 'required|integer',
            'start_date' => 'required|date',
            'end_date'   => 'required|date|after_or_equal:start_date',
        ]);

        $role = $request->attributes->get('auth_role');
        if ($role === 'teacher') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        $branchId = (int) $data['branch_id'];
        if ($role !== 'super_admin' && !empty($campusIds) && !in_array($branchId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $startDate = Carbon::parse($data['start_date'])->toDateString();
        $endDate = Carbon::parse($data['end_date'])->toDateString();

        $eligibleSessions = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->whereRaw(StudentClass::teachingCampusSql().' = ?', [$branchId])
            ->when($campusIds, fn ($q) => $q->whereIn('st.CampusID', $campusIds))
            ->whereBetween('cs.SessionDate', [$startDate, $endDate])
            ->whereNotIn(DB::raw('LOWER(cs.Status)'), ['completed', 'attended', 'cancelled', 'leave'])
            ->select(['cs.id as session_id', 'cs.StudentClassID as course_id', 'cs.SessionDate', 'cs.StartTime', 'cs.EndTime'])
            ->orderBy('cs.SessionDate')
            ->orderBy('cs.StudentClassID')
            ->get();

        $processed = 0;
        $skipped = [];
        $affectedCourseIds = [];
        $seen = [];

        foreach ($eligibleSessions as $row) {
            $courseId = (int) $row->course_id;
            $sessionDate = Carbon::parse($row->SessionDate)->toDateString();
            $key = "{$courseId}_{$row->session_id}"; // #3914: per lesson, so a date with two lessons gets both
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $hasApproved = LearningRecord::where('ClassSessionID', (int) $row->session_id)
                ->where('Status', 'approved')
                ->exists();
            if ($hasApproved) {
                $skipped[] = [
                    'course_id' => $courseId,
                    'session_date' => $sessionDate,
                    'reason' => '該堂已有核准評量',
                ];
                continue;
            }

            try {
                $leaveSessionId = (int) $row->session_id;
                DB::transaction(function () use ($courseId, $sessionDate, $branchId, $leaveSessionId, $campusIds) {
                    $course = StudentClass::whereKey($courseId)->lockForUpdate()->firstOrFail();
                    if ($course->teachingCampusId() !== $branchId || ($campusIds && !in_array(
                        (int) Student::whereKey($course->StudentID)->value('CampusID'), $campusIds, true))) {
                        throw new \InvalidArgumentException('課程所屬或上課分校已異動，請重新整理後再試。');
                    }
                    $session = ClassSession::whereKey($leaveSessionId)->lockForUpdate()->firstOrFail();
                    if ((int) $session->StudentClassID !== $courseId || Carbon::parse($session->SessionDate)->toDateString() !== $sessionDate
                        || in_array(strtolower((string) $session->Status), ['completed', 'attended', 'cancelled', 'leave'], true)
                        || LearningRecord::where('ClassSessionID', $session->id)->where('Status', 'approved')->exists()) {
                        throw new \InvalidArgumentException('堂次已有異動，請重新整理後再試。');
                    }
                    CourseLeaveCascadeService::applyLeaveCascade($courseId, $sessionDate, $leaveSessionId);
                    CourseLeaveCascadeService::recordLeaveMarker($course, $session);
                });

                $processed++;
                if (!in_array($courseId, $affectedCourseIds, true)) {
                    $affectedCourseIds[] = $courseId;
                }
            } catch (\Exception $e) {
                Log::warning('Bulk leave skip', [
                    'course_id' => $courseId,
                    'session_date' => $sessionDate,
                    'error' => $e->getMessage(),
                ]);
                $skipped[] = [
                    'course_id' => $courseId,
                    'session_date' => $sessionDate,
                    'reason' => $e->getMessage(),
                    // The make-up lesson landed on the student's other lesson (usually the renewal): the page can offer
                    // the existing 續約順延 preview for this one lesson. The preview decides; this is only the hint.
                    'class_session_id' => (int) $row->session_id,
                    'renewal_shift' => $e instanceof \App\Exceptions\SlotOccupiedException && $e->responseCode === 'student_slot_conflict',
                ];
            }
        }

        return response()->json([
            'message' => "批次請假完成：已處理 {$processed} 筆，略過 " . count($skipped) . ' 筆',
            'processed_count' => $processed,
            'skipped_count' => count($skipped),
            'skipped' => $skipped,
            'affected_course_ids' => $affectedCourseIds,
        ]);
    }

    private static function lockUnchangedSchedule(Schedule $preview): Schedule
    {
        $current = Schedule::whereKey($preview->getKey())->lockForUpdate()->first();
        if (!$current || $current->getRawOriginal() != $preview->getRawOriginal()) {
            abort(response()->json(['message' => '排課資料已變更，請重新整理後再操作。', 'code' => 'schedule_row_changed'], 409));
        }
        return $current;
    }

    private static function protectedScheduleEdit(Schedule $schedule, array $data, bool $lock = false): ?\Illuminate\Http\JsonResponse
    {
        // #3824: on a protected occurrence, only a teacher change back to the assessment's teacher is allowed;
        // moving / re-statusing the row would detach its pin too (review r4247039997).
        if ($locked = \App\Support\LearningRecordMutableOwnership::protectedRecordForSlot((int) $schedule->student_course_id, (string) $schedule->schedule_date, (string) $schedule->start_time, $lock)) {
            $moves = fn (string $k, int $len) => isset($data[$k]) && strtolower(substr((string) $data[$k], 0, $len)) !== strtolower(substr((string) $schedule->{$k}, 0, $len));
            // #3979: a type change moves a makeup row out of the makeup branch, so it detaches the pin too.
            if ($moves('schedule_date', 10) || $moves('start_time', 5) || $moves('status', 32) || $moves('type', 16)
                || (isset($data['teacher_id']) && (int) $data['teacher_id'] !== (int) $schedule->teacher_id && (int) $data['teacher_id'] !== (int) $locked->TeacherID)) {
                return \App\Support\LearningRecordMutableOwnership::lockedResponse();
            }
        }

        // #3824: moving ANOTHER row onto a protected occurrence must also carry the assessment's teacher.
        if ((isset($data['schedule_date']) || isset($data['start_time']))
            && ($dest = \App\Support\LearningRecordMutableOwnership::protectedRecordForSlot((int) $schedule->student_course_id, $data['schedule_date'] ?? (string) $schedule->schedule_date, $data['start_time'] ?? (string) $schedule->start_time, $lock))
            && (int) ($data['teacher_id'] ?? $schedule->teacher_id) !== (int) $dest->TeacherID) {
            return \App\Support\LearningRecordMutableOwnership::lockedResponse();
        }

        return null;
    }

    public function update(Request $request, Schedule $schedule)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        $courseId = (int) $schedule->student_course_id;
        $courseMeta = self::scheduleCourse($courseId);
        $ownerCampus = (int) ($courseMeta->CampusID ?? $schedule->branch_id);
        $branchId = (int) ($courseMeta->teachingCampus ?? $schedule->branch_id);
        if ($role !== 'super_admin' && !in_array($ownerCampus, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        if ($role === 'teacher') {
            $authTeacherId = (int) ($request->attributes->get('auth_teacher_id') ?? 0);
            if ($authTeacherId <= 0) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $incomingTeacherId = (int) ($request->input('teacher_id') ?? ($schedule->teacher_id ?? 0));
            if ($incomingTeacherId !== $authTeacherId) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $data = $request->validate([
            'status'        => 'nullable|string|max:32',
            'type'          => 'nullable|string|max:16',
            'schedule_date' => 'nullable|date',
            'start_time'    => 'nullable|string|max:8',
            'end_time'      => 'nullable|string|max:8',
            'teacher_id'    => 'nullable|integer',
            'class_type'    => 'nullable|string|max:32',
        ]);

        if ($protected = self::protectedScheduleEdit($schedule, $data)) {
            return $protected;
        }

        $merged = array_merge($schedule->toArray(), array_filter($data, fn ($v) => $v !== null));
        $effectiveTeacherId = (int) ($merged['teacher_id'] ?? 0);
        $effectiveClassType = (string) ($merged['class_type'] ?? 'one_on_one');
        $effectiveRoomId = null;
        if ($courseMeta) {
            $effectiveClassType = $merged['class_type'] ?: ($courseMeta->ClassType ?: 'one_on_one');
            $effectiveRoomId = $courseMeta->room_id ? (int) $courseMeta->room_id : null;
            $data['branch_id'] = $ownerCampus;
        }
        if (isset($data['teacher_id']) && (int) $data['teacher_id'] !== (int) $schedule->teacher_id
            && ($role !== 'teacher' || $courseMeta?->teaching_campus_id)
            && ($refusal = self::assignmentRefusal($courseMeta, (int) $data['teacher_id'], $campusIds))) {
            return response()->json($refusal, 422);
        }

        // #6530: same rule as store(), for an edit that puts the pool's other teacher on a live row. Other edits of an
        // existing row are not refused.
        if (strtolower((string) ($merged['status'] ?? 'scheduled')) === 'scheduled'
            && ($effectiveTeacherId !== (int) $schedule->teacher_id || strtolower((string) $schedule->status) !== 'scheduled')
            && ($refusal = ClassSessionContractReassigner::refusalForTeacher($courseId > 0 ? StudentClass::find($courseId) : null, $effectiveTeacherId))) {
            return response()->json(['message' => $refusal, 'code' => AttendanceSubjectGuard::CODE], 422);
        }

        $boundaryResponse = $this->validateDateModeScheduleBoundary(
            $courseMeta ?? null,
            $merged['schedule_date'] ?? null,
            (string) ($merged['type'] ?? 'normal')
        );
        if ($boundaryResponse) {
            return $boundaryResponse;
        }

        // #3914 review: a saved leave row is never moved to another lesson in place, whatever the new status
        // (the old lesson would stay on leave with its tail); cancel the leave first, then act on the intended lesson.
        $movesLesson = (!empty($data['schedule_date']) && Carbon::parse($data['schedule_date'])->toDateString() !== Carbon::parse($schedule->getAttribute('schedule_date'))->toDateString())
            || (!empty($data['start_time']) && substr((string) $data['start_time'], 0, 5) !== substr((string) $schedule->getAttribute('start_time'), 0, 5));
        if (strtolower((string) $schedule->getOriginal('status')) === 'leave' && $movesLesson) {
            return response()->json(['message' => '已請假的課表不能直接改到另一堂；請先取消這次請假，再到要請假的那一堂請假。', 'code' => 'leave_row_retarget_forbidden'], 422);
        }
        if (strtolower((string) ($merged['status'] ?? 'scheduled')) === 'leave' && $courseId > 0) {
            return $this->applyLeaveScheduleUpdate($schedule, $data, $courseId, $merged, $request, $courseMeta);
        }

        $conflict = fn (bool $lock = false) => $this->scheduleUpdateConflict($schedule, $merged, $effectiveTeacherId, $effectiveClassType, $courseMeta ?? null, $effectiveRoomId, $branchId, $courseId, $lock);
        if ($early = $conflict()) {
            return $early;
        }

        // #4001: serialize with renewal/store writes on the course owner, then recheck before save or materialize.
        $ownerId = (int) ($courseMeta->StudentID ?? $merged['student_id'] ?? 0);
        $hook = self::$beforeStudentLockForTests;
        $hook && $hook();

        return DB::transaction(function () use ($schedule, $data, $conflict, $ownerId, $courseMeta) {
            self::lockStudentForWrite($ownerId);
            $schedule = self::lockUnchangedSchedule($schedule);
            if ($protected = self::protectedScheduleEdit($schedule, $data, true)) {
                return $protected;
            }
            if ($late = $conflict(true)) {
                return $late;
            }
            self::checkScheduleCourse($courseMeta);
            $schedule->fill(array_filter($data, fn ($v) => $v !== null));
            $schedule->save();
            $this->ensureClassSessionForScheduleData($schedule->toArray());

            return response()->json($schedule);
        }, 3);
    }

    /** Teacher/room conflict of an updated schedule row as a 409, or null; shared by the pre-check and the post-lock recheck. */
    private function scheduleUpdateConflict(Schedule $schedule, array $merged, int $effectiveTeacherId, string $effectiveClassType, ?object $courseMeta, ?int $effectiveRoomId, int $branchId, int $courseId, bool $lock = false): ?\Illuminate\Http\JsonResponse
    {
        if (($merged['status'] ?? 'scheduled') !== 'scheduled') {
            return null;
        }
        $guardConflicts = $this->scheduleGuardService->validateScheduleOccurrence([
            'teacher_id' => $effectiveTeacherId,
            'class_type' => $effectiveClassType,
            'trial_target_class_type' => $courseMeta->trial_target_class_type ?? null,
            'room_id' => $effectiveRoomId,
            'branch_id' => $branchId,
            'schedule_date' => $merged['schedule_date'] ?? null,
            'start_time' => $merged['start_time'] ?? null,
            'end_time' => $merged['end_time'] ?? null,
            'exclude_student_id' => (int) ($merged['student_id'] ?? 0),
            'exclude_schedule_id' => (int) $schedule->id,
        ], $lock);
        if (!empty($guardConflicts)) {
            Log::warning('Schedule update conflict', [
                'schedule_id' => (int) $schedule->id,
                'student_id' => (int) ($merged['student_id'] ?? 0),
                'teacher_id' => $effectiveTeacherId,
                'student_course_id' => $courseId > 0 ? $courseId : null,
                'branch_id' => $branchId,
                'schedule_date' => $merged['schedule_date'] ?? null,
                'start_time' => $merged['start_time'] ?? null,
                'end_time' => $merged['end_time'] ?? null,
                'class_type' => $effectiveClassType,
                'conflict_count' => count($guardConflicts),
                'conflict_types' => array_values(array_unique(array_filter(array_map(
                    static fn ($conflict) => $conflict['type'] ?? null,
                    $guardConflicts
                )))),
            ]);
            return response()->json([
                'message' => $guardConflicts[0]['message'] ?? 'Teacher scheduling conflict detected',
                'conflicts' => $guardConflicts,
                'suggested_actions' => $guardConflicts[0]['suggested_actions'] ?? [],
            ], 409);
        }

        return null;
    }

    /**
     * Keep normal schedule/reschedule writes inside a date-mode course's
     * contract interval. Explicit extra/makeup rows retain their separate
     * exception semantics and are not part of recurring monthly generation.
     *
     * @param object|null $courseMeta
     */
    private function validateDateModeScheduleBoundary(?object $courseMeta, mixed $scheduleDate, string $type): mixed
    {
        if (!$courseMeta || !$scheduleDate || strtolower(trim($type)) === 'extra') {
            return null;
        }
        if (strtolower((string) ($courseMeta->ScheduleMode ?? 'count')) !== 'date') {
            return null;
        }

        $date = Carbon::parse((string) $scheduleDate)->toDateString();
        $startDate = $courseMeta->StartDate
            ? Carbon::parse((string) $courseMeta->StartDate)->toDateString()
            : null;
        $endDate = $courseMeta->EndDate
            ? Carbon::parse((string) $courseMeta->EndDate)->toDateString()
            : null;

        if (($startDate && $date < $startDate) || ($endDate && $date > $endDate)) {
            return response()->json([
                'message' => '月結課程排程日期必須在合約起訖日期內',
                'code' => 'course_date_boundary',
            ], 422);
        }

        return null;
    }

    /**
     * Ensure schedule-backed sessions are materialized into ClassSession so
     * SmartCalendar / 點名 / 評量 can render the same source of truth.
     */
    private function ensureClassSessionForScheduleData(array $schedule, bool $booking = false): void
    {
        $courseId = (int) ($schedule['student_course_id'] ?? 0);
        $sessionDateRaw = (string) ($schedule['schedule_date'] ?? '');
        $status = strtolower((string) ($schedule['status'] ?? 'scheduled'));
        $scheduleType = strtolower((string) ($schedule['type'] ?? 'normal'));

        if ($courseId <= 0 || $sessionDateRaw === '') {
            return;
        }

        // Keep legacy behavior for makeup destination (type=extra), and also
        // cover normal scheduled exceptions that previously stayed as "gray chips".
        $shouldEnsure = $status === 'scheduled'
            || ($scheduleType === 'extra' && in_array($status, ['scheduled', 'rescheduled'], true));
        if (!$shouldEnsure) {
            return;
        }

        $sessionDate = Carbon::parse($sessionDateRaw)->toDateString();
        $anchorId = (int) ($schedule['original_schedule_id'] ?? 0);
        if ($status === 'scheduled' && $anchorId > 0) {
            $anchorDateRaw = Schedule::query()->where('id', $anchorId)->value('schedule_date');
            $anchorDate = $anchorDateRaw ? Carbon::parse($anchorDateRaw)->toDateString() : null;
            if ($anchorDate && $anchorDate !== $sessionDate) {
                // Cross-date reschedule is a two-step legacy client flow. The
                // reschedule-session endpoint moves the existing ClassSession;
                // materializing the destination here creates a competing ghost
                // before that move and leaves it behind when the second step 422s.
                return;
            }
        }

        $startTime = substr((string) ($schedule['start_time'] ?? '00:00:00'), 0, 8);
        $endTime = substr((string) ($schedule['end_time'] ?? '00:00:00'), 0, 8);
        if (strlen($startTime) === 5) {
            $startTime .= ':00';
        }
        if (strlen($endTime) === 5) {
            $endTime .= ':00';
        }

        // Lock the lesson first and use the active row when an old cancellation shares the start time.
        $current = ClassSession::where('StudentClassID', $courseId)->whereDate('SessionDate', $sessionDate)
            ->where('StartTime', $startTime)->where('Status', '<>', 'cancelled')->lockForUpdate()->first();
        if ($current) {
            return;
        }
        $course = StudentClass::query()->whereKey($courseId)->lockForUpdate()->firstOrFail();
        $plan = $booking ? CancelledLessonCapacity::lockPlan($course) : null;
        if ($booking) {
            $target = new ClassSession(['StudentClassID' => $courseId, 'SessionDate' => $sessionDate, 'StartTime' => $startTime]);
            CancelledLessonCapacity::guard($course, $target, $plan, true);
        }
        $result = app(ClassSessionMaterializationService::class)->upsertSlot([
            'StudentClassID' => $courseId,
            'SessionDate'    => $sessionDate,
            'StartTime'      => $startTime,
            'SubjectID'      => $course->SubjectID ?: null,
            'EndTime'        => $endTime,
            'Status'         => 'scheduled',
            'Note'           => 'auto-materialized-from-schedule',
        ]);
        $existing = $result['session'];
        $adds = $result['created'];
        if (!$adds && $existing->Status === 'cancelled') {
            // A cancellation at this very slot already holds its own place. Reviving it must not take a second one.
            if ($booking) {
                LessonNotHeld::flag([$existing]);
                $adds = !$existing->notHeld;
            }
            $existing->update(['Status' => 'scheduled', 'EndTime' => $endTime]);
        }
        if ($booking && $adds) {
            ReleasedClassSession::take($course, $existing);
        }
    }

    /** #3914 review: does this course hold two or more (non-cancelled) lessons on the date? */
    private function dateHasTwoLessons(int $courseId, string $date): bool
    {
        return CourseLeaveCascadeService::courseHasTwoLessonsOn($courseId, $date);
    }

    /** #3914 review: delete the calendar's leave markers for one course/date; with two lessons that date, only this lesson's. */
    private function deleteLeaveMarkers(int $courseId, string $date, string $startTime): int
    {
        $query = Schedule::query()->where('student_course_id', $courseId)->whereDate('schedule_date', $date)->where('status', 'leave');
        if ($this->dateHasTwoLessons($courseId, $date)) {
            $query->where('start_time', 'like', substr($startTime, 0, 5) . '%');
        }

        return (int) $query->delete();
    }

    private function applyLeaveScheduleUpdate(
        Schedule $schedule,
        array $data,
        int $courseId,
        array $merged,
        Request $request,
        ?object $courseMeta
    ) {
        DB::beginTransaction();
        try {
            $schedule = self::lockUnchangedSchedule($schedule);
            if ($protected = self::protectedScheduleEdit($schedule, $data, true)) {
                abort($protected);
            }
            self::checkScheduleCourse($courseMeta);
            $schedule->fill(array_filter($data, fn ($v) => $v !== null));
            $schedule->save();
            $leaveDate = (string) ($merged['schedule_date'] ?? $schedule->getAttribute('schedule_date'));
            [$rows, $extendedEndDate, $leaveSessionDate, $leaveSessionId] = CourseLeaveCascadeService::applyLeaveCascade(
                $courseId,
                $leaveDate,
                CourseLeaveCascadeService::sessionIdAt($courseId, $leaveDate, $merged['start_time'] ?? $schedule->getAttribute('start_time')) // #3914
            );
            $course = StudentClass::query()->where('ID', $courseId)->first();
            /** @var ClassSession|null $leaveSession */
            $leaveSession = ClassSession::query()->whereKey($leaveSessionId)->first();
            if ($course && $leaveSession
                && !StudentSignIn::query()->where('ClassSessionID', $leaveSession->id)->whereNull('VoidedAt')->exists()) {
                $campusId = (int) (Student::query()->where('id', (int) $course->StudentID)->value('CampusID') ?? 0);
                $authUser = $request->attributes->get('auth_user');
                $this->leaveAttendanceService->createClosedForSession(
                    $leaveSession,
                    $course,
                    (int) ($authUser->id ?? 0),
                    null,
                    $campusId
                );
            }

            $response = response()->json([
                'message' => $course && strtolower((string) ($course->ScheduleMode ?? 'count')) === 'date'
                    ? '請假更新完成：月結課程只標記本堂，日期區間不變、不補尾'
                    : '請假更新完成：未來既有上課日不變，並於尾端補上堂次',
                ...($course ? CourseLeaveCascadeService::leaveOutcomeForCourse($course) : []),
                'policy' => CourseLeaveCascadeService::POLICY_KEEP_FUTURE_DATES_APPEND_TAIL,
                'schedule' => $schedule,
                'leave_session_date' => $leaveSessionDate,
                'extended_end_date' => $extendedEndDate,
                'class_sessions' => $rows,
            ]);
            DB::commit();
            return $response;
        } catch (\InvalidArgumentException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function destroy(Request $request, Schedule $schedule)
    {
        // Same caller rule as cancelMakeup(): a director of the row's campus (or super_admin), checked before the
        // assessment is read so another campus learns nothing about it (#3938 item 2).
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'super_admin'], true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        $courseMeta = self::scheduleCourse((int) $schedule->student_course_id);
        $campusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        if ($role !== 'super_admin' && !in_array((int) ($courseMeta->CampusID ?? $schedule->branch_id), $campusIds, true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        DB::transaction(function () use ($schedule, $courseMeta) {
            $schedule = self::lockUnchangedSchedule($schedule);
            self::checkScheduleCourse($courseMeta);
            // #3824: the pin row of a protected occurrence cannot be deleted (review r4247040009).
            $locked = \App\Support\LearningRecordMutableOwnership::protectedRecordForSlot((int) $schedule->student_course_id, (string) $schedule->schedule_date, (string) $schedule->start_time, true);
            // A makeup (type=extra) keeps the contract teacher on its row while the assessment records the substitute,
            // so an approved makeup is protected whoever the row names.
            if ($locked && ($schedule->type === 'extra' || (int) $locked->TeacherID === (int) $schedule->teacher_id)) {
                abort(\App\Support\LearningRecordMutableOwnership::lockedResponse());
            }
            $schedule->delete();
        });
        return response()->json(['message' => 'Deleted']);
    }

    public function cancelMakeup(Request $request, Schedule $schedule)
    {
        $role = $request->attributes->get('auth_role');
        $courseMeta = self::scheduleCourse((int) $schedule->student_course_id);
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        if (!in_array($role, ['director', 'super_admin', 'admin'], true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $branchId = (int) ($courseMeta->CampusID ?? $schedule->branch_id);
        if ($role !== 'super_admin' && !in_array($branchId, $campusIds, true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        if ($schedule->type !== 'extra') {
            return response()->json(['error' => 'Only extra (makeup) schedules can be cancelled via this endpoint'], 422);
        }

        if ($schedule->status !== 'scheduled') {
            return response()->json(['error' => 'Schedule is not in scheduled status'], 422);
        }

        DB::transaction(function () use ($schedule, $courseMeta) {
            $schedule = self::lockUnchangedSchedule($schedule);
            self::checkScheduleCourse($courseMeta);
            if (\App\Support\LearningRecordMutableOwnership::protectedRecordForSlot((int) $schedule->student_course_id,
                (string) $schedule->schedule_date, (string) $schedule->start_time, true)) {
                abort(\App\Support\LearningRecordMutableOwnership::lockedResponse());
            }
            $schedule->update(['status' => 'cancelled']);

            if ($schedule->student_course_id && $schedule->schedule_date && $schedule->start_time) {
                $candidates = ClassSession::where('StudentClassID', $schedule->student_course_id)
                    ->whereDate('SessionDate', $schedule->schedule_date)
                    ->where('StartTime', $schedule->start_time)
                    ->where('Status', 'scheduled')
                    ->orderBy('id')->lockForUpdate()->limit(2)->get();
                if ($candidates->count() > 1) {
                    abort(response()->json(['message' => '同一時間有多堂課，請先核對要取消的堂次。'], 409));
                }
                if ($lesson = $candidates->first()) {
                    $end = ContractSlotParser::normalizeHm((string) $schedule->end_time);
                    if ($end === null || $end !== ContractSlotParser::normalizeHm((string) $lesson->EndTime)) {
                        abort(response()->json(['message' => '補課結束時間已變動，請先核對課表再取消。'], 409));
                    }
                    $course = StudentClass::query()->whereKey($lesson->StudentClassID)->lockForUpdate()->firstOrFail();
                    CancelledLessonCapacity::lockPlan($course);
                    $lesson->update(['Status' => 'cancelled']);
                    ReleasedClassSession::mark($course, $lesson);
                }
            }
        }, DeadlockRetry::ATTEMPTS);

        return response()->json(['message' => 'Makeup class cancelled', 'id' => $schedule->id]);
    }
}
