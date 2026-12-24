<?php

namespace App\Http\Controllers;

use App\Services\AttendanceSubjectGuard;
use App\Services\Scheduling\ClassSessionContractReassigner;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Support\AttendanceStatus;
use App\Support\TeachingCampus;
use App\Support\DeadlockRetry;
use App\Models\PendingSwipe;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\ClassSessionMaterializationService;
use App\Services\AttendanceEffectsService;
use App\Services\CourseLeaveCascadeService;
use App\Services\LeaveAttendanceService;
use App\Services\LearningRecordBackfillService;
use App\Services\LearningRecordResurrectionPolicy;
use App\Services\SessionDeductionService;
use App\Services\SharedPackagePlanningService;
use App\Services\SubstituteScheduleService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AttendanceController extends Controller
{
    public function __construct(private LeaveAttendanceService $leaveAttendanceService)
    {
    }

    /** Minutes a teacher has to take back their own attendance mark; later corrections go through a director. */
    public const OWN_UNDO_MINUTES = 10;

    /** @param object $signin a StudentSingIn row (model or query row) */
    public static function teacherMayUndo(object $signin, int $userId): bool
    {
        return $userId > 0
            && (int) ($signin->RecordedByUserID ?? 0) === $userId
            && empty($signin->VoidedAt)
            // Only the marks the void flow returns to 還沒點名. A leave also moves the course end date (取消請假, director);
            // trial / tutoring / duty lessons keep their own lesson status after a void.
            && in_array($signin->Status ?? '', ['present', 'late', 'absent'], true)
            // RecordedAt is written once on insert; MDT moves on every later edit and would reopen the window.
            && ! empty($signin->RecordedAt)
            && Carbon::parse($signin->RecordedAt)->gte(now()->subMinutes(self::OWN_UNDO_MINUTES));
    }

    public function index(Request $request)
    {
        $query = DB::table('StudentSingIn as si')
            ->leftJoin('StudentClass as sc', 'sc.ID', '=', 'si.StudentClassID')
            ->leftJoin('ClassSession as cs', 'cs.id', '=', 'si.ClassSessionID')
            ->leftJoin('Student as st', 'st.id', '=', 'si.StudentID')
            ->leftJoin('User as u', 'u.id', '=', 'si.TeacherID')
            ->leftJoin('User as rbu', 'rbu.id', '=', 'si.RecordedByUserID')
            ->leftJoin('Campus as c', 'c.id', '=', 'si.CampusID')
            // Subject: prefer StudentClass (contract), fall back to snapshot on StudentSingIn
            // (many legacy rows have SubjectID on the sign-in only).
            ->leftJoin('Subject as sub_sc', 'sub_sc.id', '=', 'sc.SubjectID')
            ->leftJoin('Subject as sub_si', 'sub_si.id', '=', 'si.SubjectID')
            ->leftJoin('User as scu', 'scu.id', '=', 'sc.TeacherID')
            ->select([
                'si.*',
                'st.name as student_name',
                DB::raw("COALESCE(u.Name, '') as teacher_name"),
                'st.CampusID as student_campus_id',
                'c.name as campus_name',
                DB::raw('COALESCE(sub_sc.Subject_Name, sub_si.Subject_Name) as subject_name'),
                DB::raw("COALESCE(scu.Name, '') as course_teacher_name"),
                'rbu.Name as recorded_by_name',
                'sc.ClassType as class_type',
            ]);
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        $selectedCampusId = null;

        if ($request->filled('branch_id')) {
            $bid = (int) $request->input('branch_id');
            if ($role !== 'super_admin' && !empty($campusIds) && !in_array($bid, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $selectedCampusId = $bid;
        }

        if ($role === 'teacher') {
            $teacherId = $request->attributes->get('auth_teacher_id');
            if (!$teacherId) {
                return response()->json(['message' => 'Teacher not linked'], 403);
            }
            $query->where('si.TeacherID', $teacherId);
        }

        // Use the CampusID stored on the attendance record itself (snapshot at
        // sign-in time) instead of the student's current CampusID. This ensures
        // records stay with the correct branch even after a student transfers.
        if ($selectedCampusId !== null) {
            $query->where(function ($q) use ($selectedCampusId, $role) {
                $q->where('si.CampusID', $selectedCampusId)
                  // Same rule as store(): a teacher's lesson belongs to where it is taught (rows are already their own).
                  ->when($role === 'teacher', fn ($t) => $t->orWhere('sc.teaching_campus_id', $selectedCampusId))
                  ->orWhere(function ($q2) use ($selectedCampusId) {
                      // Fallback for legacy records that don't have CampusID set
                      $q2->whereNull('si.CampusID')
                         ->whereIn('si.StudentID', Student::where('CampusID', $selectedCampusId)->pluck('id'));
                  });
            });
        } elseif (!empty($campusIds)) {
            $query->where(function ($q) use ($campusIds, $role) {
                $q->whereIn('si.CampusID', $campusIds)
                  ->when($role === 'teacher', fn ($t) => $t->orWhereIn('sc.teaching_campus_id', $campusIds))
                  ->orWhere(function ($q2) use ($campusIds) {
                      // Fallback for legacy records that don't have CampusID set
                      $q2->whereNull('si.CampusID')
                         ->whereIn('si.StudentID', Student::whereIn('CampusID', $campusIds)->pluck('id'));
                  });
            });
        }

        if ($request->filled('student_id')) {
            $query->where('si.StudentID', $request->input('student_id'));
        }

        if ($request->filled('student_class_id')) {
            $query->where('si.StudentClassID', $request->input('student_class_id'));
        }

        // ClassSession is the authoritative occurrence identity for course
        // attendance. A cancelled session must not keep an active-looking
        // StudentSignIn in the operational list (for example after a stale
        // repair or a concurrent schedule change). Preserve self-study and
        // legacy ad-hoc rows, which intentionally have no ClassSessionID.
        $query->where(function ($q) {
            $q->whereNull('si.ClassSessionID')
                ->orWhere(function ($withSession) {
                    $withSession->whereNotNull('cs.id')
                        ->whereColumn('cs.StudentClassID', 'si.StudentClassID')
                        ->whereRaw("LOWER(COALESCE(cs.Status, '')) <> ?", ['cancelled']);
                });
        });

        // Date filtering: single `date` (legacy/single-day) OR `start_date`/`end_date` range.
        // When nothing is provided, default to the last 7 days so admins can see recent
        // attended records without having to manually pick a date every time.
        if ($request->filled('date')) {
            $day = Carbon::parse($request->input('date'))->toDateString();
            $query->whereBetween('si.SignInDT', [
                "{$day} 00:00:00",
                "{$day} 23:59:59",
            ]);
        } elseif ($request->filled('start_date') || $request->filled('end_date')) {
            $rangeStart = Carbon::parse($request->input('start_date', Carbon::now()->subDays(6)->toDateString()))->toDateString();
            $rangeEnd   = Carbon::parse($request->input('end_date', Carbon::now()->toDateString()))->toDateString();
            $query->whereBetween('si.SignInDT', [
                "{$rangeStart} 00:00:00",
                "{$rangeEnd} 23:59:59",
            ]);
        } else {
            // Default: last 7 days (today inclusive).
            $defaultStart = Carbon::now()->subDays(6)->toDateString();
            $defaultEnd = Carbon::now()->toDateString();
            $query->whereBetween('si.SignInDT', [
                "{$defaultStart} 00:00:00",
                "{$defaultEnd} 23:59:59",
            ]);
        }

        $query->whereNull('si.VoidedAt');
        $records = $query->orderByDesc('si.id')->paginate((int) ($request->input('per_page', 20)));

        // ── Supplemental: ClassSessions with leave status that have no active StudentSignIn ──
        // Wrapped in try/catch so a SQL failure here never breaks the main response.
        // Only runs for single-date queries; range/default mode skips this supplemental.
        if ($request->filled('date')) {
            try {
                $leaveDate = $request->input('date');
                $leaveQ = DB::table('ClassSession as cs')
                    ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
                    ->leftJoin('Student as st', 'st.id', '=', 'sc.StudentID')
                    ->leftJoin('Campus as c', 'c.id', '=', 'st.CampusID')
                    ->leftJoin('Subject as sub', 'sub.id', '=', 'sc.SubjectID')
                    ->leftJoin('User as scu', 'scu.id', '=', 'sc.TeacherID')
                    ->whereDate('cs.SessionDate', $leaveDate)
                    ->whereIn('cs.Status', ['leave', 'leave_adjusted'])
                    ->whereNotExists(function ($sub) {
                        $sub->select(DB::raw(1))
                            ->from('StudentSingIn as si_check')
                            ->whereColumn('si_check.ClassSessionID', 'cs.id')
                            ->whereNull('si_check.VoidedAt');
                    });

                if ($role === 'teacher') {
                    $teacherIdForLeave = $request->attributes->get('auth_teacher_id');
                    if ($teacherIdForLeave) {
                        $leaveQ->where('sc.TeacherID', $teacherIdForLeave);
                    }
                }
                if ($selectedCampusId !== null) {
                    $leaveQ->where('st.CampusID', $selectedCampusId);
                } elseif (!empty($campusIds)) {
                    $leaveQ->whereIn('st.CampusID', $campusIds);
                }

                $leaveRows = $leaveQ->select([
                    DB::raw('-cs.id as id'),
                    'sc.ID as StudentClassID',
                    'sc.StudentID',
                    'sc.TeacherID',
                    DB::raw('NULL as RecordedByUserID'),
                    DB::raw('NULL as GradeID'),
                    DB::raw('NULL as SubjectID'),
                    DB::raw('NULL as Get1byID'),
                    DB::raw('NULL as Hours'),
                    DB::raw('NULL as Memo'),
                    DB::raw("CONCAT(DATE(cs.SessionDate), ' ', COALESCE(cs.StartTime, '00:00:00')) as SignInDT"),
                    DB::raw('NULL as SignOutDT'),
                    DB::raw('NOW() as MDT'),
                    'cs.id as ClassSessionID',
                    DB::raw("'leave' as Status"),
                    DB::raw("CASE WHEN cs.Status = 'leave_adjusted' THEN 1 ELSE 0 END as retro_leave_without_sign_in"),
                    DB::raw("'student' as PersonType"),
                    'st.CampusID',
                    DB::raw('0 as SessionDeducted'),
                    DB::raw('NULL as VoidedAt'),
                    DB::raw('NULL as VoidedByUserID'),
                    DB::raw('NULL as VoidReason'),
                    'st.name as student_name',
                    DB::raw("COALESCE(scu.Name, '') as teacher_name"),
                    'st.CampusID as student_campus_id',
                    'c.name as campus_name',
                    'sub.Subject_Name as subject_name',
                    DB::raw("COALESCE(scu.Name, '') as course_teacher_name"),
                    'sc.ClassType as class_type',
                ])->get();

                if ($leaveRows->isNotEmpty()) {
                    $records->getCollection()->push(...$leaveRows->all());
                }
            } catch (\Exception $e) {
                Log::warning('AttendanceController supplemental query failed: ' . $e->getMessage());
            }
        }

        $statusLabelMap = [
            'present' => '到班',
            'late' => '遲到',
            'absent' => '缺席',
            'leave' => '請假',
            'excused' => '請假',
        ];

        $viewerUserId = $role === 'teacher' ? (int) ($request->attributes->get('auth_user')->id ?? 0) : 0;
        $records->getCollection()->transform(function ($row) use ($statusLabelMap, $viewerUserId) {
            $personType = strtolower((string) ($row->PersonType ?? 'student'));
            $isTeacher = $personType === 'teacher';
            $personName = $isTeacher
                ? ($row->teacher_name ?: ($row->student_name ?: '—'))
                : ($row->student_name ?: ($row->teacher_name ?: '—'));

            $row->retro_leave_without_sign_in = (bool) ($row->retro_leave_without_sign_in ?? false);
            $row->person_name = $personName;
            $row->person_type_label = $isTeacher ? '老師' : '學生';
            $row->status_label = $row->retro_leave_without_sign_in ? '補請假' : ($statusLabelMap[$row->Status] ?? $row->Status);
            if (empty($row->campus_name) && !empty($row->student_campus_id)) {
                $row->campus_name = '分校 #' . $row->student_campus_id;
            }
            $row->subject_name = $row->subject_name ?? '';
            $row->course_teacher_name = $row->course_teacher_name ?? '';
            $row->recorded_by_name = $row->recorded_by_name ?? '';
            $row->recorded_at = $row->MDT ?? null;
            $row->record_source = !empty($row->RecordedByUserID) ? 'manual' : 'automated';
            $row->can_undo_own = $viewerUserId > 0 && ! $row->retro_leave_without_sign_in && self::teacherMayUndo($row, $viewerUserId);
            $row->class_type = $row->class_type ?? '';
            return $row;
        });

        return response()->json($records);
    }

    /**
     * GET 已結束且尚未點名的節次（供「事後補點名」使用）
     *
     * Query params:
     *   branch_id  (required for non-super_admin; super_admin must also provide)
     *   start_date (optional, default: 7 days ago)
     *   end_date   (optional, default: today)
     *   per_page   (optional, default 50, max 200)
     *   page       (optional, default 1)
     */
    public function endedSessions(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        if ($request->filled('branch_id')) {
            $bid = (int) $request->input('branch_id');
            if ($role !== 'super_admin' && !in_array($bid, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $campusIds = [$bid];
        } elseif (empty($campusIds)) {
            return response()->json(['message' => '請選擇分校'], 422);
        }

        $startDate = $request->input('start_date', Carbon::now()->subDays(7)->toDateString());
        $endDate = $request->input('end_date', Carbon::now()->toDateString());
        $perPage = max(1, min((int) $request->input('per_page', 50), 200));
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $query = ClassSession::query()->join('StudentClass as sc', 'sc.ID', '=', 'ClassSession.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')->where('sc.Stop', 0)
            ->select('ClassSession.*', 'sc.TeacherID as contract_teacher')
            ->whereBetween('ClassSession.SessionDate', [$startDate, $endDate])->endedUnmarked($now)
            ->orderByDesc('ClassSession.SessionDate')->orderByDesc('ClassSession.StartTime')->orderByDesc('ClassSession.id');

        if ($role === 'teacher') {
            $teacher = (int) $request->attributes->get('auth_teacher_id', 0);
            $query->whereIn(DB::raw(StudentClass::teachingCampusSql()), $campusIds)
                ->where(function ($q) use ($teacher) {
                    $q->where('sc.TeacherID', $teacher)->orWhereExists(function ($rows) use ($teacher) {
                        $rows->selectRaw('1')->from('schedules as sched')->whereColumn('sched.student_course_id', 'sc.ID')
                            ->whereColumn('sched.schedule_date', 'ClassSession.SessionDate')
                            ->where('sched.teacher_id', $teacher)->whereIn('sched.status', ['scheduled', 'leave']);
                    })->orWhereExists(function ($rows) use ($teacher) {
                        $rows->selectRaw('1')->from('LearningRecord as lr')->whereColumn('lr.ClassSessionID', 'ClassSession.id')
                            ->whereNull('lr.VoidedAt')->where('lr.TeacherID', $teacher);
                    });
                });
            // Only the effective teacher at each date/start may see the student. Count after resolving
            // assignments, and retain just the requested page before loading student names.
            $page = LengthAwarePaginator::resolveCurrentPage();
            $offset = ($page - 1) * $perPage;
            $count = 0;
            $items = (new ClassSession)->newCollection();
            if ($teacher > 0) {
                $query->chunk(250, function ($chunk) use ($teacher, $offset, $perPage, &$count, $items) {
                    $assigned = $this->effectiveTeachersForSessions($chunk);
                    foreach ($chunk as $session) {
                        if ($assigned[$session->id] === $teacher) {
                            if ($count >= $offset && $items->count() < $perPage) {
                                $session->setAttribute('effective_teacher', $teacher);
                                $items->push($session);
                            }
                            $count++;
                        }
                    }
                });
            }
            $sessions = new LengthAwarePaginator($items, $count, $perPage, $page, ['path' => $request->url()]);
        } else {
            $sessions = $query->whereIn('st.CampusID', $campusIds)->paginate($perPage);
            $items = $sessions->getCollection();
            $assigned = $this->effectiveTeachersForSessions($items);
            foreach ($items as $session) {
                $session->setAttribute('effective_teacher', $assigned[$session->id]);
            }
        }
        $items->load('studentClass.student');

        $subjectIds = $items->pluck('studentClass.SubjectID')->filter()->unique()->values();
        $subjectNames = [];
        if ($subjectIds->isNotEmpty() && \Illuminate\Support\Facades\Schema::hasTable('Subject')) {
            $subjectNames = \Illuminate\Support\Facades\DB::table('Subject')
                ->whereIn('id', $subjectIds)
                ->pluck('Subject_Name', 'id')
                ->all();
        }

        $teacherIds = $items->pluck('effective_teacher')->filter()->unique()->values();
        $teacherNames = [];
        if ($teacherIds->isNotEmpty()) {
            $teacherNames = DB::table('User')->whereIn('id', $teacherIds)->pluck('Name', 'id')->all();
        }

        $review = AttendanceSubjectGuard::needingReview($items
            // endedUnmarked() already selects every eligible state, including taught lessons awaiting backfill.
            ->filter(fn ($cs) => (int) $cs->getAttribute('effective_teacher') !== (int) $cs->studentClass?->TeacherID)
            ->map(fn ($cs) => [(int) $cs->StudentClassID, (int) $cs->getAttribute('effective_teacher')]));
        $sessions->getCollection()->transform(function (ClassSession $cs) use ($subjectNames, $teacherNames, $review) {
            $sc = $cs->studentClass;
            $student = $sc ? $sc->student : null;
            $subjectId = $sc ? ($sc->SubjectID ?? 0) : 0;
            $teacherId = (int) $cs->getAttribute('effective_teacher');
            $sessionStatus = strtolower(trim((string) ($cs->Status ?? 'scheduled')));
            return [
                'id' => $cs->id,
                'class_session_id' => $cs->id,
                'student_class_id' => $cs->StudentClassID,
                'student_id' => $sc ? (int) $sc->StudentID : null,
                'teacher_id' => $teacherId,
                'session_date' => $cs->SessionDate ? Carbon::parse($cs->SessionDate)->toDateString() : null,
                'start_time' => $cs->StartTime,
                'end_time' => $cs->EndTime,
                'student_name' => $student ? $student->name : '—',
                'subject_name' => $subjectNames[$subjectId] ?? '—',
                'teacher_name' => $teacherNames[$teacherId] ?? '—',
                'session_status' => $sessionStatus,
                'subject_review_required' => isset($review[$cs->StudentClassID][$teacherId]),
            ];
        });

        return response()->json($sessions);
    }

    /**
     * 手動點名：依「該節」登記出缺勤。可帶 ClassSessionID 或 StudentClassID + SessionDate + StartTime + EndTime 唯一對應一節。
     * 預設僅該節結束後才可點名；老師可用 mark_mode=arrival 在到班時即點名核課。
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'StudentID' => 'required|integer',
            'StudentClassID' => 'required|integer',
            'TeacherID' => 'nullable|integer',
            'ClassSessionID' => 'nullable|integer',
            'SessionDate' => 'required_without:ClassSessionID|date',
            'StartTime' => 'required_without:ClassSessionID|date_format:H:i',
            'EndTime' => 'required_without:ClassSessionID|date_format:H:i',
            'SignInDT' => 'nullable|date',
            'SignOutDT' => 'nullable|date',
            'Hours' => 'nullable|integer',
            'Memo' => 'nullable|string|max:512',
            'Status' => 'nullable|in:present,absent,late,excused,leave,trial,trial_absent,tutoring,tutoring_absent,duty,makeup,suspended',
            'mark_mode' => 'nullable|in:arrival,ended',
        ]);

        $mark = function (array $data) {
            $studentClass = StudentClass::where('ID', (int) $data['StudentClassID'])
                ->lockForUpdate()
                ->firstOrFail();
            if ((int) $studentClass->StudentID !== (int) $data['StudentID']) {
                return response()->json(['message' => 'Student does not match class'], 422);
            }

            $role = request()->attributes->get('auth_role');
            $authUser = request()->attributes->get('auth_user');
            $recordedByUserId = (int) ($authUser->id ?? 0);
            $campusIds = $role === 'super_admin' ? [] : request()->attributes->get('auth_campus_ids', []);
            $authTeacherId = 0;
            if ($role === 'teacher') {
                $teacherId = (int) (request()->attributes->get('auth_teacher_id') ?? 0);
                $authTeacherId = $teacherId;
                if ($teacherId <= 0) {
                    return response()->json(['message' => '無法識別老師身分，請重新登入'], 403);
                }
                $sessionDateForSub = null;
                $sessionStartForSub = null;
                if (!empty($data['ClassSessionID'])) {
                    $tmpCs = ClassSession::find((int) $data['ClassSessionID']);
                    if ($tmpCs && (int) $tmpCs->StudentClassID === (int) $studentClass->ID) {
                        $sessionDateForSub = $tmpCs->SessionDate;
                        $sessionStartForSub = $tmpCs->StartTime;
                    }
                } elseif (!empty($data['SessionDate'])) {
                    $sessionDateForSub = $data['SessionDate'];
                    $sessionStartForSub = $data['StartTime'] ?? null;
                }
                $subTeacherId = $sessionDateForSub
                    ? $this->resolveSubstituteTeacherUserIdForSession((int) $studentClass->ID, $sessionDateForSub, $sessionStartForSub)
                    : null;
                $isContractTeacher = ((int) $studentClass->TeacherID === $teacherId);
                $isSubstituteTeacher = ($subTeacherId !== null && (int) $subTeacherId === $teacherId);
                $canMarkSession = $subTeacherId !== null
                    ? $isSubstituteTeacher
                    : $isContractTeacher;
                if (!$canMarkSession) {
                    return response()->json(['message' => '非該堂的授課老師，無法操作'], 403);
                }
            }

            $student = Student::find($data['StudentID']);
            $teachingCampus = $studentClass->teaching_campus_id;
            $requiredCampus = $role === 'teacher' && $teachingCampus ? $teachingCampus : $student?->CampusID;
            if ($role !== 'super_admin' && !in_array((int) $requiredCampus, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $classSession = null;

            if (!empty($data['ClassSessionID'])) {
                $classSession = ClassSession::findOrFail($data['ClassSessionID']);
                if ((int) $classSession->StudentClassID !== (int) $studentClass->ID) {
                    return response()->json(['message' => 'Session does not match class'], 422);
                }
            } else {
                $classSession = ClassSession::where('StudentClassID', $studentClass->ID)
                    ->whereDate('SessionDate', $data['SessionDate'])
                    ->whereRaw('SUBSTRING(StartTime, 1, 5) = ?', [substr((string) $data['StartTime'], 0, 5)])
                    ->orderBy('id')
                    ->first();
                if (!$classSession && $role === 'teacher' && $teachingCampus && !in_array((int) $student->CampusID, $campusIds, true)) {
                    return response()->json(['message' => '找不到已安排的跨校堂次。'], 422);
                }
                if (!$classSession) {
                    $classSession = app(ClassSessionMaterializationService::class)->upsertSlot([
                        'StudentClassID' => $studentClass->ID,
                        'SessionDate' => $data['SessionDate'],
                        'StartTime' => $data['StartTime'],
                        'EndTime' => $data['EndTime'],
                        'Status' => 'scheduled',
                        'Note' => '',
                    ])['session'];
                }
            }

            $markMode = (string) ($data['mark_mode'] ?? 'ended');
            $allowArrivalRoles = ['teacher', 'director', 'admin', 'super_admin'];
            $allowArrivalMark = in_array((string) $role, $allowArrivalRoles, true) && $markMode === 'arrival';
            // 預設規則：該節結束後才能點名；老師在 arrival 模式可到班即核課
            $sessionEnd = Carbon::parse($classSession->SessionDate . ' ' . $classSession->EndTime);
            if (!$allowArrivalMark && $sessionEnd->gt(now())) {
                return response()->json(['message' => '該節尚未結束，無法點名'], 422);
            }

            if ($classSession->id && $this->activeAttendanceExistsForSessionSlot($classSession)) {
                return response()->json(['message' => 'Attendance already recorded for this time slot'], 409);
            }

            $status = $data['Status'] ?? 'present';
            $effectiveTeacherId = (int) ($data['TeacherID'] ?? $studentClass->TeacherID);
            if ($authTeacherId > 0) {
                $effectiveTeacherId = $authTeacherId;
            }

            if ($status === 'excused') {
                $status = 'leave';
            }

            // The authenticated teacher takes precedence. A director can also select a teacher
            // without creating a substitution row. Validate both that selection and the occurrence.
            $deductible = in_array($status, AttendanceStatus::deductibleCodes(), true);
            if (($authTeacherId <= 0 && AttendanceSubjectGuard::incompatible($studentClass, $effectiveTeacherId))
                || (!$deductible && AttendanceSubjectGuard::blocked($studentClass, (int) $classSession->id))) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(
                    AttendanceSubjectGuard::response(AttendanceSubjectGuard::MESSAGE), 422));
            }
            if ($deductible && ($refusal = app(SharedPackagePlanningService::class)->lessonRefusal($studentClass, (int) $classSession->id ?: null))) {
                // Thrown, not returned: a lesson slot created above for this check-in must roll back with it.
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(AttendanceSubjectGuard::response($refusal), 422));
            }

            // Attendance writes must not revive a leave/cancelled occurrence
            // through this endpoint.  The only valid recovery path is the
            // dedicated leave/session recovery flow, which also handles its
            // tail and evaluation artifacts atomically.
            if ($status !== 'leave') {
                AttendanceEffectsService::assertCanRecordAttendance($classSession, $status);
            }

            // ── leave + 既有堂次 → KEEP dates + append tail（同課程管理 POST schedules leave）
            if ($status === 'leave' && !empty($data['ClassSessionID'])) {
                try {
                    $leaveDate = Carbon::parse($classSession->SessionDate)->toDateString();
                    $branchId = (int) ($student->CampusID ?? 0);
                    $subjectName = DB::table('Subject')
                        ->where('id', (int) ($studentClass->SubjectID ?? 0))
                        ->value('Subject_Name') ?? '';

                    Schedule::create([
                        'student_id'        => (int) $data['StudentID'],
                        'teacher_id'        => $effectiveTeacherId > 0 ? $effectiveTeacherId : null,
                        'subject'           => $subjectName,
                        'day_of_week'       => Carbon::parse($leaveDate)->dayOfWeekIso,
                        'start_time'        => $classSession->StartTime ? substr((string) $classSession->StartTime, 0, 5) : '16:00',
                        'end_time'          => $classSession->EndTime ? substr((string) $classSession->EndTime, 0, 5) : '18:00',
                        'class_type'        => (string) ($studentClass->ClassType ?: 'one_on_one'),
                        'status'            => 'leave',
                        'type'              => 'normal',
                        'deduction'         => 0,
                        'branch_id'         => $branchId,
                        'schedule_date'     => $leaveDate,
                        'student_course_id' => (int) $studentClass->ID,
                    ]);

                    [$rows, $extendedEndDate, $leaveSessionDate] =
                        CourseLeaveCascadeService::applyLeaveCascade((int) $studentClass->ID, $leaveDate, (int) $classSession->id); // #3914

                    $this->leaveAttendanceService->createClosedForSession(
                        $classSession,
                        $studentClass,
                        $recordedByUserId,
                        $effectiveTeacherId,
                        (int) ($student->CampusID ?? 0)
                    );

                    return response()->json([
                        'message'            => strtolower((string) ($studentClass->ScheduleMode ?? 'count')) === 'date'
                            ? '已請假：月結課程維持原合約日期區間，不補課、不延長到期日'
                            : '已請假：未來既有上課日不變，並於尾端補上堂次',
                        ...CourseLeaveCascadeService::leaveOutcomeForCourse($studentClass),
                        'policy'             => CourseLeaveCascadeService::POLICY_KEEP_FUTURE_DATES_APPEND_TAIL,
                        'status_label'       => '請假',
                        'person_name'        => $student->name ?? '',
                        'person_type_label'  => '學生',
                        'leave_session_date' => $leaveSessionDate,
                        'extended_end_date'  => $extendedEndDate,
                        'class_sessions'     => $rows,
                    ], 201);
                } catch (\InvalidArgumentException $e) {
                    throw $e;
                }
            }

            // ── 一般出缺勤；無輸入 ClassSessionID 的 leave 仍須走同一個
            // closed-interval producer，但不觸發上方的課程請假 cascade。
            if ($status === 'leave') {
                try {
                    $signIn = $this->leaveAttendanceService->createClosedForSession(
                        $classSession,
                        $studentClass,
                        $recordedByUserId,
                        $effectiveTeacherId,
                        (int) ($student->CampusID ?? 0)
                    );
                } catch (\InvalidArgumentException $e) {
                    throw $e;
                }
            } else {
                [$signInDT, $signOutDT, $hours] = $this->resolveTimes($data, $classSession);

                /** @var StudentSignIn $signIn */
                $signIn = StudentSignIn::query()->create([
                    'StudentClassID' => $studentClass->ID,
                    'StudentID' => $data['StudentID'],
                    'TeacherID' => $effectiveTeacherId,
                    'RecordedByUserID' => $recordedByUserId > 0 ? $recordedByUserId : null,
                    'GradeID' => $studentClass->GradeID,
                    'SubjectID' => $studentClass->SubjectID,
                    'Get1byID' => $studentClass->by1,
                    'Hours' => $data['Hours'] ?? $hours,
                    'Memo' => $data['Memo'] ?? '',
                    'SignInDT' => $signInDT,
                    'SignOutDT' => $signOutDT,
                    'MDT' => now(),
                    'ClassSessionID' => $classSession->id,
                    'Status' => $status,
                    'CampusID' => $student->CampusID ?? null,
                    'PersonType' => 'student',
                    'SessionDeducted' => false,
                ]);
            }

            $this->applyAttendanceEffects($classSession, $status);

            if (in_array($status, AttendanceStatus::deductibleCodes(), true)
                && !(bool) $signIn->getAttribute('SessionDeducted')) {
                SessionDeductionService::deductOnAttendance($studentClass, $signIn);
            }

            $payload = $signIn->toArray();
            $payload['mark_mode'] = $allowArrivalMark ? 'arrival' : 'ended';
            $payload['person_name'] = $student->name ?? '';
            $payload['person_type_label'] = '學生';
            $payload['status_label'] = match ($status) {
                'present' => '到班',
                'late' => '遲到',
                'absent' => '缺席',
                'leave' => '請假',
                default => (string) $status,
            };
            $payload['campus_name'] = null;
            if (!empty($student->CampusID)) {
                $payload['campus_name'] = optional(Campus::find((int) $student->CampusID))->name;
            }
            $payload['recorded_by_name'] = $recordedByUserId > 0 ? ($authUser->Name ?? '') : '';
            // Check-in still goes through past the pool (Founder 2026-11-01, choice A); the screen says so.
            $payload['package_notice'] = in_array($status, AttendanceStatus::deductibleCodes(), true)
                ? app(SharedPackagePlanningService::class)->usedUpNotice((int) $studentClass->getAttribute('PackageID'))
                : null;
            return response()->json($payload, 201);
        };

        // The facade's generic PHPDoc does not expose exceptions propagated
        // from its callback, but this boundary must map them after rollback.
        try {
            $poolTarget = $this->poolCourseForAttendance($request, $data);

            return DB::transaction(fn () => $poolTarget === null ? $mark($data)
                : app(ClassSessionContractReassigner::class)->moveThen((int) $data['ClassSessionID'], $poolTarget,
                    (int) ($request->attributes->get('auth_user')->id ?? 0) ?: null,
                    fn () => $mark(['StudentClassID' => $poolTarget[0], 'TeacherID' => $poolTarget[1]] + $data)),
                DeadlockRetry::ATTEMPTS); // re-reads its rows; batchMark calls it per item
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            return $e->getResponse(); // rolled back; batchMark reads it like any other refusal
        }
    }

    /**
     * #6530 S2: a shared pool's lesson that the timetable gives to the pool's other teacher is that teacher's lesson.
     * Only finds the course to move it to; $mark still does every permission, campus and time check, and a refusal
     * there undoes the move.
     *
     * @return array{int,int}|null
     */
    private function poolCourseForAttendance(Request $request, array &$data): ?array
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
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(
                ['code' => AttendanceSubjectGuard::CODE, 'message' => $refusal], 422));
        }
        if ($target !== null) {
            $data['ClassSessionID'] = (int) $session->id;
        }

        return $target;
    }

    /**
     * Batch mark attendance for multiple sessions in one request.
     * Each item is processed independently (partial success model).
     * Max 50 items per request. Auth/campus checks inherited from store().
     */
    public function batchMark(Request $request)
    {
        $request->validate([
            'items' => 'required|array|min:1|max:50',
            'items.*.ClassSessionID' => 'required|integer',
            'items.*.StudentID' => 'required|integer',
            'items.*.StudentClassID' => 'required|integer',
            'items.*.Status' => 'required|in:present,late,excused,absent,leave,trial,trial_absent,tutoring,tutoring_absent,duty,makeup,suspended',
            'items.*.TeacherID' => 'nullable|integer',
            'items.*.mark_mode' => 'nullable|in:arrival,ended',
        ]);

        $items = $request->input('items');
        $results = [];
        $savedInput = $request->all();

        Log::info('attendance.batch_mark', [
            'user_id' => $request->attributes->get('auth_user')?->id ?? null,
            'role' => $request->attributes->get('auth_role'),
            'count' => count($items),
        ]);

        foreach ($items as $item) {
            try {
                $request->replace($item);
                $response = $this->store($request);
                $body = json_decode($response->getContent(), true);
                $results[] = [
                    'class_session_id' => $item['ClassSessionID'],
                    'success' => $response->getStatusCode() < 400,
                    'status_code' => $response->getStatusCode(),
                    'data' => $body,
                ];
            } catch (\Throwable $e) {
                $statusCode = 500;
                $message = $e->getMessage();
                if ($e instanceof \Illuminate\Validation\ValidationException) {
                    $statusCode = 422;
                    $message = implode('; ', collect($e->errors())->flatten()->all());
                }
                $results[] = [
                    'class_session_id' => $item['ClassSessionID'] ?? 0,
                    'success' => false,
                    'status_code' => $statusCode,
                    'data' => ['message' => $message],
                ];
            }
        }

        $request->replace($savedInput);

        $successCount = count(array_filter($results, fn($r) => $r['success']));

        return response()->json([
            'total' => count($results),
            'success_count' => $successCount,
            'fail_count' => count($results) - $successCount,
            'results' => $results,
        ], $successCount > 0 ? 200 : 422);
    }

    public function swipe(Request $request)
    {
        $data = $request->validate([
            'RFID' => 'required|string|max:32',
            'SwipeAt' => 'nullable|date',
        ]);

        $swipeAt = !empty($data['SwipeAt']) ? Carbon::parse($data['SwipeAt']) : now();
        $apiCampusId = $request->attributes->get('api_campus_id');
        $student = null;
        $matchedPartnerSessions = null;
        if ($apiCampusId) {
            $student = Student::where('RFID', $data['RFID'])
                ->where('CampusID', (int) $apiCampusId)
                ->where('enable', 1)
                ->first();
            if (!$student) {
                $partnerIds = TeachingCampus::partnerIds((int) $apiCampusId);
                if ($partnerIds !== []) {
                    $partnerCandidates = Student::where('RFID', $data['RFID'])
                        ->whereIn('CampusID', $partnerIds)
                        ->where('enable', 1)
                        ->orderBy('id')
                        ->get();
                    $partnerWindowMinutes = $this->resolveSwipeWindowMinutes((int) $apiCampusId);
                    $inWindowMatches = [];
                    foreach ($partnerCandidates as $candidate) {
                        $candidateSessions = ClassSession::with('studentClass')
                            ->whereDate('SessionDate', $swipeAt->toDateString())
                            ->whereNotIn(DB::raw('LOWER(Status)'), array_merge(
                                [\App\Support\SessionStatus::CANCELLED],
                                \App\Support\SessionStatus::leaveFamily()
                            ))
                            ->whereHas('studentClass', function ($query) use ($candidate, $apiCampusId) {
                                $query->where('StudentID', $candidate->id)->where('Stop', 0);
                                TeachingCampus::scopeStudentCourseToCampus($query, (int) $candidate->CampusID, (int) $apiCampusId);
                            })
                            ->get();
                        if ($candidateSessions->isEmpty()) {
                            continue;
                        }
                        [$candidateMatched, $candidateStatus] = $this->matchClosestSession($candidateSessions, $swipeAt, $partnerWindowMinutes);
                        if (($candidateStatus === 'matched' && $candidateMatched) || $candidateStatus === 'ambiguous_session') {
                            $inWindowMatches[] = [$candidate, $candidateSessions, $candidateStatus];
                        }
                    }
                    if (count($inWindowMatches) === 1) {
                        if ($inWindowMatches[0][2] === 'ambiguous_session') {
                            return response()->json(['status' => 'pending', 'reason' => 'ambiguous_session'], 202);
                        }
                        [$student, $matchedPartnerSessions] = [$inWindowMatches[0][0], $inWindowMatches[0][1]];
                    } elseif (count($inWindowMatches) > 1) {
                        // Multiple partner students share this RFID and both have in-window classes: fail closed.
                        return response()->json(['status' => 'pending', 'reason' => 'ambiguous_student'], 202);
                    } elseif ($partnerCandidates->isNotEmpty()) {
                        // Partner student(s) exist but none has an in-window lesson at this campus:
                        // fail closed without exposing a billing-campus StudentID in partner PendingSwipe.
                        return response()->json(['status' => 'pending', 'reason' => 'no_session'], 202);
                    }
                }
            }
        }
        $student ??= Student::where('RFID', $data['RFID'])->first();

        if (!$student) {
            $this->recordPendingSwipe($data['RFID'], $swipeAt, null, $apiCampusId, 'student_not_found', $request->all());
            return response()->json(['status' => 'pending', 'reason' => 'student_not_found'], 202);
        }

        if ($apiCampusId && (int) $student->CampusID !== (int) $apiCampusId) {
            if (!TeachingCampus::arePartners((int) $student->CampusID, (int) $apiCampusId)) {
                $this->recordPendingSwipe($data['RFID'], $swipeAt, $student->id, $apiCampusId, 'campus_mismatch', $request->all());
                return response()->json(['status' => 'pending', 'reason' => 'campus_mismatch'], 202);
            }
            if ((int) ($student->enable ?? 0) !== 1) {
                $this->recordPendingSwipe($data['RFID'], $swipeAt, null, $apiCampusId, 'student_not_found', $request->all());
                return response()->json(['status' => 'pending', 'reason' => 'student_not_found'], 202);
            }
        }

        $campusId = (int) ($apiCampusId ?: $student->CampusID);
        $windowMinutes = $this->resolveSwipeWindowMinutes($campusId);
        $sessions = $matchedPartnerSessions ?? ClassSession::with('studentClass')
            ->whereDate('SessionDate', $swipeAt->toDateString())
            ->whereHas('studentClass', function ($query) use ($student, $campusId) {
                $query->where('StudentID', $student->id)
                    ->where('Stop', 0);
                TeachingCampus::scopeStudentCourseToCampus($query, (int) $student->CampusID, $campusId);
            })
            ->get();

        if ($sessions->isEmpty()) {
            $this->recordPendingSwipe($data['RFID'], $swipeAt, $student->id, $campusId, 'no_session', $request->all());
            return response()->json(['status' => 'pending', 'reason' => 'no_session'], 202);
        }

        [$matchedSession, $matchStatus] = $this->matchClosestSession($sessions, $swipeAt, $windowMinutes);

        if ($matchStatus !== 'matched' || !$matchedSession) {
            $this->recordPendingSwipe($data['RFID'], $swipeAt, $student->id, $campusId, $matchStatus, $request->all());
            return response()->json(['status' => 'pending', 'reason' => $matchStatus], 202);
        }

        // Wrap the attendance creation in a transaction with proper error
        // handling to prevent duplicate records from concurrent swipes.
        try {
            return DB::transaction(function () use ($matchedSession, $student, $swipeAt, $campusId) {
                // #4192: match selection happened before this transaction. Take
                // the authoritative parent lock before a current session read.
                $studentClass = StudentClass::query()->where('ID', $matchedSession->StudentClassID)
                    ->lockForUpdate()->first();
                if (!$studentClass) {
                    throw new \InvalidArgumentException('找不到原本的課程，請重新確認堂次。');
                }
                if (TeachingCampus::effectiveCampusId($studentClass, (int) $student->CampusID) !== $campusId) {
                    throw new \InvalidArgumentException('課程上課分校已變更，無法完成簽到。');
                }
                // Founder 2026-12-03: a used-up shared lesson plan takes no new lesson (course lock, then package).
                if ($refusal = app(SharedPackagePlanningService::class)->lessonRefusal($studentClass, (int) $matchedSession->id)) {
                    throw new \InvalidArgumentException($refusal);
                }
                $matchedSessionId = $matchedSession->id;
                $matchedSession = ClassSession::query()->where('StudentClassID', $studentClass->ID)
                    ->where('id', $matchedSessionId)->lockForUpdate()->first();
                if (!$matchedSession) {
                    throw new \InvalidArgumentException('找不到原本的堂次，請重新確認課程。');
                }
                $swipeTeacherId = (int) ($studentClass->TeacherID ?? 0);
                $subSwipeTid = $this->resolveSubstituteTeacherUserIdForSession(
                    (int) $studentClass->ID,
                    $matchedSession->SessionDate,
                    $matchedSession->StartTime
                );
                if ($subSwipeTid !== null && $subSwipeTid > 0) {
                    $swipeTeacherId = $subSwipeTid;
                }

                // Lock the session row to prevent concurrent duplicate check race
                $existing = StudentSignIn::where('ClassSessionID', $matchedSession->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return response()->json(['message' => 'Attendance already recorded'], 409);
                }

                $status = $this->resolveSwipeStatus($matchedSession, $swipeAt);
                AttendanceEffectsService::assertCanRecordAttendance($matchedSession, $status);

                $signIn = StudentSignIn::create([
                    'StudentClassID' => $studentClass->ID,
                    'StudentID' => $student->id,
                    'TeacherID' => $swipeTeacherId > 0 ? $swipeTeacherId : null,
                    'RecordedByUserID' => null,
                    'GradeID' => $studentClass->GradeID,
                    'SubjectID' => $studentClass->SubjectID,
                    'Get1byID' => $studentClass->by1,
                    'Hours' => null,
                    'Memo' => 'swipe',
                    'SignInDT' => $swipeAt,
                    'SignOutDT' => null,
                    'MDT' => now(),
                    'ClassSessionID' => $matchedSession->id,
                    'Status' => $status,
                    'CampusID' => $campusId,
                    'PersonType' => 'student',
                    'SessionDeducted' => false,
                ]);

                $this->applyAttendanceEffects($matchedSession, $status);

                // Swipe is also a valid attendance source; keep deduction
                // behavior consistent with manual attendance.
                if (in_array($status, AttendanceStatus::deductibleCodes(), true) && !$signIn->SessionDeducted) {
                    SessionDeductionService::deductOnAttendance($studentClass, $signIn);
                }

                return response()->json($signIn, 201);
            });
        } catch (\Illuminate\Database\QueryException $e) {
            // Handle unique constraint violation gracefully (concurrent swipe)
            if (str_contains($e->getMessage(), 'unique') || str_contains($e->getMessage(), 'duplicate')) {
                return response()->json(['message' => 'Attendance already recorded'], 409);
            }
            throw $e;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function resolveTimes(array $data, ClassSession $classSession): array
    {
        if (!empty($data['SignInDT'])) {
            $signIn = Carbon::parse($data['SignInDT']);
            $signOut = !empty($data['SignOutDT']) ? Carbon::parse($data['SignOutDT']) : null;
        } else {
            $signIn = Carbon::parse($classSession->SessionDate . ' ' . $classSession->StartTime);
            $signOut = Carbon::parse($classSession->SessionDate . ' ' . $classSession->EndTime);
        }

        // Preserve Carbon 2 absolute, whole-minute duration semantics.
        $minutes = $signOut ? max((int) $signOut->diffInMinutes($signIn, true), 0) : 0;
        $hours = $minutes > 0 ? (int) ceil($minutes / 60) : null;

        return [$signIn, $signOut, $hours];
    }

    private function applyAttendanceEffects(ClassSession $classSession, string $status): void
    {
        $sessionStatus = match ($status) {
            'present' => 'attended',
            'late' => 'late',
            'absent' => 'absent',
            'leave', 'excused' => 'leave',
            default => 'attended',
        };

        $classSession->Status = $sessionStatus;
        $classSession->save();
        LearningRecordResurrectionPolicy::restoreEligibleForSession($classSession);
        if (AttendanceStatus::requiresLog($status)) {
            app(LearningRecordBackfillService::class)->ensureRequiredForAttendanceSession($classSession);
        }
    }

    private function activeAttendanceExistsForSessionSlot(ClassSession $classSession): bool
    {
        $courseId = (int) ($classSession->StudentClassID ?? 0);
        $startTime = substr((string) ($classSession->StartTime ?? ''), 0, 5);
        if ($courseId <= 0 || $startTime === '') {
            return StudentSignIn::where('ClassSessionID', $classSession->id)
                ->whereNull('VoidedAt')
                ->lockForUpdate()
                ->exists();
        }

        try {
            $sessionDate = Carbon::parse((string) $classSession->SessionDate)->toDateString();
        } catch (\Throwable $e) {
            return StudentSignIn::where('ClassSessionID', $classSession->id)
                ->whereNull('VoidedAt')
                ->lockForUpdate()
                ->exists();
        }

        return DB::table('StudentSingIn as si')
            ->join('ClassSession as cs', 'cs.id', '=', 'si.ClassSessionID')
            ->where('si.StudentClassID', $courseId)
            ->whereNull('si.VoidedAt')
            ->whereDate('cs.SessionDate', $sessionDate)
            ->whereRaw('SUBSTRING(cs.StartTime, 1, 5) = ?', [$startTime])
            ->lockForUpdate()
            ->exists();
    }

    private function resolveSwipeStatus(ClassSession $classSession, Carbon $swipeAt): string
    {
        $startTime = Carbon::parse($classSession->SessionDate . ' ' . $classSession->StartTime);
        $graceMinutes = 15;

        return $swipeAt->greaterThan($startTime->copy()->addMinutes($graceMinutes)) ? 'late' : 'present';
    }

    private function resolveSwipeWindowMinutes(?int $campusId): int
    {
        if (!$campusId) {
            return 30;
        }

        $campus = Campus::find($campusId);
        if (!$campus || !$campus->SwipeWindowMinutes) {
            return 30;
        }

        return (int) $campus->SwipeWindowMinutes;
    }

    private function matchClosestSession($sessions, Carbon $swipeAt, int $windowMinutes): array
    {
        $closest = null;
        $closestDiff = null;
        $tie = false;

        foreach ($sessions as $session) {
            $startTime = Carbon::parse($session->SessionDate . ' ' . $session->StartTime);
            $diff = (int) $startTime->diffInMinutes($swipeAt, true);

            if ($diff > $windowMinutes) {
                continue;
            }

            if ($closestDiff === null || $diff < $closestDiff) {
                $closest = $session;
                $closestDiff = $diff;
                $tie = false;
            } elseif ($diff === $closestDiff) {
                $tie = true;
            }
        }

        if (!$closest) {
            return [null, 'no_match_in_window'];
        }

        if ($tie) {
            return [null, 'ambiguous_session'];
        }

        return [$closest, 'matched'];
    }

    private function recordPendingSwipe(
        string $rfid,
        Carbon $swipeAt,
        ?int $studentId,
        ?int $campusId,
        string $reason,
        array $payload
    ): void {
        PendingSwipe::create([
            'RFID' => $rfid,
            'StudentID' => $studentId,
            'CampusID' => $campusId,
            'SwipeAt' => $swipeAt,
            'Reason' => $reason,
            'Payload' => json_encode($payload),
        ]);
    }

    /**
     * DELETE /api/v1/attendance/{id}
     * 主任軟刪除（Void）出缺勤記錄。
     * 若已扣堂自動沖回；若 ClassSession 為出勤狀態則退回 scheduled。
     */
    public function destroy(Request $request, int $id)
    {
        $role      = $request->attributes->get('auth_role');
        $campusIds = $request->attributes->get('auth_campus_ids', []);
        $authUser  = $request->attributes->get('auth_user');
        // A teacher may only take back a mark they just made themselves (Founder 2026-12-04: 老師常按錯).
        $ownUndo = $role === 'teacher';
        $request->validate([
            'void_reason' => ($ownUndo ? 'nullable' : 'required') . '|string|min:2|max:500',
        ]);
        $voidReason = $request->input('void_reason') ?: '老師按錯，自行復原';

        $signin = StudentSignIn::whereNull('VoidedAt')->find($id);
        if (! $signin) {
            return response()->json(['message' => '記錄不存在或已刪除'], 404);
        }
        if ($ownUndo && ! self::teacherMayUndo($signin, (int) ($authUser->id ?? 0))) {
            return response()->json(['message' => '只能復原自己在 ' . self::OWN_UNDO_MINUTES . ' 分鐘內點的名；超過時間請洽主任。', 'code' => 'own_undo_expired'], 403);
        }

        // 分校隔離
        if ($role !== 'super_admin' && ! empty($campusIds)) {
            $campusId = $signin->CampusID;
            // Own undo follows store(): a teacher's lesson belongs to the campus where it is taught.
            $teachingCampus = $ownUndo && $signin->StudentClassID
                ? StudentClass::whereKey($signin->StudentClassID)->value('teaching_campus_id') : null;
            if ((! $campusId || ! in_array($campusId, $campusIds, true))
                && ! ($teachingCampus && in_array((int) $teachingCampus, array_map('intval', $campusIds), true))) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $sessionReversed       = false;
        $classSessionReverted  = false;

        try {
            $voided = DB::transaction(function () use ($signin, $authUser, $voidReason, $ownUndo, &$sessionReversed, &$classSessionReverted) {
                $sessionReversed = false;
                $classSessionReverted = false;
                $course = $signin->StudentClassID
                    ? StudentClass::whereKey($signin->StudentClassID)->lockForUpdate()->first()
                    : null;
                $session = $signin->ClassSessionID
                    ? ClassSession::whereKey($signin->ClassSessionID)->lockForUpdate()->first()
                    : null;
                $signin = StudentSignIn::whereKey($signin->id)->where('StudentClassID', $signin->StudentClassID)
                    ->where('ClassSessionID', $signin->ClassSessionID)->where('StudentID', $signin->StudentID)
                    ->where('CampusID', $signin->CampusID)->whereNull('VoidedAt')->lockForUpdate()->first();
                if (!$signin) {
                    return false;
                }
                // An approved evaluation already counts for payroll; a teacher may not take that lesson back. Read under
                // lock, after the course and lesson locks, so an approval landing meanwhile is seen.
                if ($ownUndo && $signin->ClassSessionID && LearningRecord::where('ClassSessionID', $signin->ClassSessionID)
                    ->active()->lockForUpdate()->get()->contains('Status', 'approved')) {
                    return 'evaluation_approved';
                }
                // ① Soft-delete
                $signin->VoidedAt        = now();
                $signin->VoidedByUserID  = $authUser?->id;
                $signin->VoidReason      = $voidReason;
                $signin->save();

                // Legacy duplicate sign-ins can share a single lesson debit. Keep it with the surviving attendance.
                $survivingPayable = false;
                if ($session && $course && (int) $session->StudentClassID === (int) $course->ID
                    && (int) $course->StudentID === (int) $signin->StudentID
                    && in_array($signin->Status, AttendanceStatus::payableCodes(), true)
                    && $session->Status !== 'cancelled') {
                    $survivors = StudentSignIn::where('ClassSessionID', $session->id)
                        ->where('StudentClassID', $signin->StudentClassID)->where('StudentID', $signin->StudentID)
                        ->where('CampusID', $signin->CampusID)->whereNull('VoidedAt')
                        ->whereIn('Status', AttendanceStatus::payableCodes())->orderBy('id')->lockForUpdate()->get();
                    if ($survivors->isNotEmpty()) {
                        $survivingPayable = true;
                        $deductible = $survivors->filter(fn ($row) => AttendanceStatus::isDeductible($row->Status));
                        if ($signin->SessionDeducted && $deductible->isNotEmpty() && !$deductible->contains('SessionDeducted', true)) {
                            $deductible->first()->update(['SessionDeducted' => true]);
                        }
                        $statuses = $survivors->map(fn ($row) => AttendanceStatus::sessionStatus($row->Status))->unique();
                        if ($statuses->count() === 1 && !($session->Status === 'completed' && $statuses->first() === 'attended')) {
                            $session->Status = $statuses->first();
                            $session->save();
                        }
                        if ($deductible->isNotEmpty() || !$signin->SessionDeducted) {
                            return true;
                        }
                    }
                }

                // ② 若已扣堂，沖回堂數
                $wasPaused = $signin->StudentClassID && (int) StudentClass::where('ID', $signin->StudentClassID)->value('Stop') === 1;
                if ($signin->SessionDeducted && $signin->StudentClassID) {
                    SessionDeductionService::reverseForSession(
                        (int) $signin->StudentClassID,
                        $signin->ClassSessionID ? (int) $signin->ClassSessionID : null,
                        // A remaining duty entry changes the lesson status and must reverse its prior teaching debit.
                        $survivingPayable ? 'status_adjust' : 'void_attendance',
                        $authUser?->id,
                        $voidReason
                    );
                    SessionDeductionService::recomputeCounters((int) $signin->StudentClassID);
                    $sessionReversed = true;
                    if ($wasPaused) {
                        // A manual pause survives the recompute (it resets Stop for a date-mode course).
                        StudentClass::where('ID', $signin->StudentClassID)->update(['Stop' => 1]);
                    }
                }

                if ($survivingPayable) {
                    return true;
                }

                // ③ 若 ClassSession 為出勤狀態，退回 scheduled
                if ($signin->ClassSessionID) {
                    // in-app #512: a lesson marked 'completed' (taught, no sign-in) that this sign-in debited has no
                    // basis left once the debit is reversed. A 'completed' lesson nobody debited stays as it was.
                    $stillSignedIn = StudentSignIn::where('ClassSessionID', $signin->ClassSessionID)->whereNull('VoidedAt')->exists();
                    if ($session && (in_array($session->Status, ['attended', 'late', 'absent'], true)
                        || ($session->Status === 'completed' && $sessionReversed && ! $stillSignedIn))) {
                        // Same cleanup as ClassSessionController::voidAttendanceArtifacts (attended-like -> scheduled): the
                        // lesson goes back to not-marked, so its live evaluation (pending or approved) must not stay
                        // approvable or reach payroll. Marking the lesson again restores it.
                        LearningRecord::where('ClassSessionID', $session->id)->active()->get()->each(function ($lr) use ($authUser) {
                            if ($lr->Status === 'approved') {
                                // Same rollback as LearningRecordController (delete of an approved record): re-marking restores
                                // the evaluation as pending and a new approval counts it again.
                                // System-created approved rows (auto-approval / back-fill) never added to the count.
                                if ($lr->TeacherID && ! \App\Support\LearningRecordMutableOwnership::isSystemFillContent((string) $lr->Content)) {
                                    \App\Models\User::where('id', $lr->TeacherID)->where('TeachingSessionCount', '>', 0)->decrement('TeachingSessionCount');
                                }
                            }
                            $lr->VoidedAt = now();
                            $lr->VoidedByUserID = $authUser?->id;
                            $lr->VoidReason = LearningRecordResurrectionPolicy::VOID_REASON_STATUS_ADJUST; // system reason, so re-marking restores it
                            $lr->save();
                        });
                        $revertedCompleted = $session->Status === 'completed';
                        $session->Status = 'scheduled';
                        $session->save();
                        $classSessionReverted = true;
                        if ($revertedCompleted && $signin->StudentClassID) {
                            // The earlier recompute still counted this debited lesson as completed. 
                            SessionDeductionService::recomputeCounters((int) $signin->StudentClassID);
                            if ($wasPaused) {
                                StudentClass::where('ID', $signin->StudentClassID)->update(['Stop' => 1]);
                            }
                        }
                    }
                }
                return true;
            }, DeadlockRetry::ATTEMPTS);
            if ($voided === false) {
                return response()->json(['message' => '這筆點名已變更，請重新整理後確認。'], 409);
            }
            if ($voided === 'evaluation_approved') {
                return response()->json(['message' => '這堂的評量已審核通過，請洽主任處理。', 'code' => 'own_undo_evaluation_approved'], 403);
            }
        } catch (\Throwable $e) {
            Log::error('[attendance-void] transaction failed', ['id' => $id, 'error' => $e->getMessage()]);
            return response()->json(['message' => '刪除失敗，請稍後再試'], 500);
        }

        Log::info('[attendance-void]', [
            'voided_id'      => $id,
            'by_user'        => $authUser?->id,
            'void_reason'    => $voidReason,
            'session_reversed'      => $sessionReversed,
            'class_session_reverted' => $classSessionReverted,
        ]);

        return response()->json([
            'ok'                     => true,
            'voided_id'              => $id,
            'session_reversed'       => $sessionReversed,
            'class_session_reverted' => $classSessionReverted,
        ]);
    }

    /**
     * PATCH /api/v1/attendance/{id}
     * 直接更新出缺勤記錄的狀態（主要用於自修記錄無堂次關聯的狀態修改）。
     * 限主任／管理員；不觸發堂數扣除或 ClassSession 同步（自修無堂次）。
     */
    public function update(Request $request, int $id)
    {
        $request->validate([
            'status' => 'required|in:present,late,absent,leave,excused,trial,trial_absent,tutoring,tutoring_absent,duty,makeup,suspended',
        ]);

        $role      = $request->attributes->get('auth_role');
        $campusIds = $request->attributes->get('auth_campus_ids', []);

        $signin = StudentSignIn::whereNull('VoidedAt')->find($id);
        if (! $signin) {
            return response()->json(['message' => '記錄不存在或已刪除'], 404);
        }

        if ($role !== 'super_admin' && ! empty($campusIds)) {
            $campusId = (int) ($signin->CampusID ?? 0);
            if (! $campusId || ! in_array($campusId, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $newStatus = $request->input('status');
        if ($newStatus === 'excused') {
            $newStatus = 'leave';
        }

        if ($newStatus === 'leave') {
            $classSessionId = (int) ($signin->getAttribute('ClassSessionID') ?? 0);
            if ($classSessionId > 0 && ClassSession::query()->whereKey($classSessionId)->exists()) {
                return response()->json([
                    'code' => 'leave_requires_session_workflow',
                    'message' => '有對應堂次的請假需由堂次流程處理，避免只改出缺勤記錄而漏掉堂次與評量狀態。',
                    'next_step' => 'leave_by_session',
                    'next_actions' => [[
                        'code' => 'leave_by_session',
                        'label' => '前往堂次請假',
                        'available' => true,
                        'class_session_id' => $classSessionId,
                    ]],
                ], 422);
            }
            try {
                $this->leaveAttendanceService->closeExistingForLeave($signin);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }
        $signin->Status = $newStatus;
        $signin->MDT = now();
        $signin->save();

        $statusLabelMap = [
            'present' => '到班',
            'late'    => '遲到',
            'absent'  => '缺席',
            'leave'   => '請假',
        ];

        return response()->json([
            'ok'           => true,
            'id'           => $signin->id,
            'status'       => $newStatus,
            'status_label' => $statusLabelMap[$newStatus] ?? $newStatus,
        ]);
    }

    /**
     * POST /api/v1/attendance/{id}/convert-to-attended
     * 將自修記錄（Memo='self_study'）轉換為正式到班並扣堂。
     * Q2 決策：同日已有 scheduled ClassSession 則複用，無則建立新的。
     */
    public function convertToAttended(Request $request, int $id)
    {
        $request->validate([
            'student_class_id' => 'required|integer',
        ]);

        $role      = $request->attributes->get('auth_role');
        $campusIds = $request->attributes->get('auth_campus_ids', []);
        $authUser  = $request->attributes->get('auth_user');
        $studentClassId = (int) $request->input('student_class_id');

        $signin = StudentSignIn::whereNull('VoidedAt')
            ->where('Memo', 'self_study')
            ->find($id);

        if (! $signin) {
            return response()->json(['message' => '此記錄不存在或非自修記錄'], 422);
        }

        $studentClass = StudentClass::find($studentClassId);
        if (! $studentClass) {
            return response()->json(['message' => '課程不存在'], 404);
        }

        // 分校隔離：透過 Student → CampusID
        if ($role !== 'super_admin' && ! empty($campusIds)) {
            $studentCampusId = (int) (Student::where('id', $studentClass->StudentID)->value('CampusID') ?? 0);
            if (! in_array($studentCampusId, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        if ((int) ($studentClass->RemainingSessions ?? 0) <= 0) {
            return response()->json(['message' => '此課程剩餘堂數不足'], 422);
        }

        $sessionDate = Carbon::parse($signin->SignInDT)->toDateString();
        $startTime   = Carbon::parse($signin->SignInDT)->format('H:i:s');

        $classSessionId    = null;
        $remainingSessions = 0;

        try {
            DB::transaction(function () use (
                $signin, $studentClass, $studentClassId, $sessionDate, $startTime,
                $authUser, &$classSessionId, &$remainingSessions
            ) {
                // ① 複用同日 scheduled ClassSession，或建立新的（Q2: 選項 A）
                // Locked lesson → course → package, the order the calendar status change uses.
                $existing = ClassSession::where('StudentClassID', $studentClassId)
                    ->whereDate('SessionDate', $sessionDate)
                    ->where('Status', 'scheduled')
                    ->lockForUpdate()
                    ->first();
                StudentClass::query()->whereKey($studentClassId)->lockForUpdate()->exists();

                // Founder 2026-12-03: a used-up shared lesson plan takes no new lesson. Checked here, under the package lock
                // held until the debit below, against the lesson this conversion lands on (its group slot may be paid).
                if ($refusal = app(SharedPackagePlanningService::class)->lessonRefusal($studentClass, $existing?->id)) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(AttendanceSubjectGuard::response($refusal), 422));
                }

                if ($existing) {
                    $existing->Status = 'attended';
                    $existing->save();
                    $classSessionId = $existing->id;
                } else {
                    $endTime = Carbon::parse($signin->SignInDT)->addHour()->format('H:i:s');
                    $session = app(ClassSessionMaterializationService::class)->upsertSlot([
                        'StudentClassID' => $studentClassId,
                        'SessionDate'    => $sessionDate,
                        'StartTime'      => $startTime,
                        'EndTime'        => $endTime,
                        'Status'         => 'attended',
                    ])['session'];
                    $classSessionId = $session->id;
                }

                // ② 更新 StudentSingIn
                $signin->ClassSessionID  = $classSessionId;
                $signin->StudentClassID  = $studentClassId;
                $signin->Memo            = null;
                $signin->SessionDeducted = true;
                $signin->save();

                // ③ 扣堂
                SessionDeductionService::deductForSession(
                    $studentClassId,
                    $classSessionId,
                    'convert_self_study',
                    $authUser?->id,
                    '自修轉到班'
                );
                SessionDeductionService::recomputeCounters($studentClassId);

                $remainingSessions = (int) (StudentClass::find($studentClassId)?->RemainingSessions ?? 0);
            });
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            return $e->getResponse(); // a refusal, rolled back
        } catch (\Throwable $e) {
            Log::error('[attendance-convert] transaction failed', ['id' => $id, 'error' => $e->getMessage()]);
            return response()->json(['message' => '轉換失敗，請稍後再試'], 500);
        }

        Log::info('[attendance-convert]', [
            'signin_id'        => $id,
            'student_class_id' => $studentClassId,
            'class_session_id' => $classSessionId,
            'by_user'          => $authUser?->id,
        ]);

        return response()->json([
            'ok'                => true,
            'class_session_id'  => $classSessionId,
            'remaining_sessions' => $remainingSessions,
        ]);
    }

    /**
     * Single-session substitute: schedules row (scheduled + original_schedule_id) carries 代課 User id.
     */
    private function resolveSubstituteTeacherUserIdForSession(int $studentClassId, $sessionDate, ?string $startTime = null): ?int
    {
        return SubstituteScheduleService::resolveSubstituteUserId($studentClassId, $sessionDate, $startTime);
    }

    /** @return array<int, int> session id => effective teacher, using the same precedence as attendance writes */
    private function effectiveTeachersForSessions($items): array
    {
        $slots = $items->map(fn ($session) => [
            'course_id' => (int) $session->StudentClassID, 'date' => substr((string) $session->SessionDate, 0, 10),
            'start_time' => $session->StartTime, 'contract_teacher_id' => (int) $session->contract_teacher,
        ]);
        $assigned = SubstituteScheduleService::teachersForOccurrences($slots);
        $out = [];
        foreach ($items as $session) {
            $key = SubstituteScheduleService::occurrenceKey($session->StudentClassID, (string) $session->SessionDate, $session->StartTime);
            $out[$session->id] = $assigned[$key];
        }
        return $out;
    }
}
