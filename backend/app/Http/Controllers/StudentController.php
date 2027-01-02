<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLineBinding;
use App\Models\PaymentReport;
use App\Models\SecurityAuditEvent;
use App\Models\UserCampus;
use App\Services\Scheduling\RecentHeldLessons;
use App\Services\StudentClassActivity;
use App\Services\ParentBinding\BindingService;
use App\Services\ParentBinding\GuardianSyncService;
use App\Services\ParentBinding\LinePairingService;
use App\Support\Utf8mb3SearchSanitizer;
use Illuminate\Http\Request;
use App\Support\DeadlockRetry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class StudentController extends Controller
{
    private const GRADE_TO_CLASS = [
        'P1'=>1,'P2'=>2,'P3'=>3,'P4'=>4,'P5'=>5,'P6'=>6,
        'J1'=>7,'J2'=>8,'J3'=>9,'H1'=>10,'H2'=>11,'H3'=>12,
    ];

    private function classIdToGrade(?int $classId): string
    {
        static $map = null;
        if ($map === null) $map = array_flip(self::GRADE_TO_CLASS);
        return $map[$classId] ?? '';
    }

    private function applyCombinedSearch($query, ?string $term): void
    {
        if (trim((string) ($term ?? '')) === '') {
            return;
        }

        $sanitized = Utf8mb3SearchSanitizer::forLike($term);
        if ($sanitized === '') {
            $query->whereRaw('1 = 0');
            return;
        }

        $pattern = '%' . $sanitized . '%';
        $courseNumber = \App\Models\StudentClass::idFromSearch($term);
        $query->where(function ($group) use ($pattern, $courseNumber) {
            $group->where('name', 'like', $pattern)
                ->orWhere('SchoolName', 'like', $pattern);
            if ($courseNumber !== null) {
                // A course number finds the student who owns that contract (same group, so campus scoping still applies).
                $group->orWhereHas('classes', fn ($course) => $course->whereKey($courseNumber));
            }
        });
    }

    private function transformStudent($s, $boundIds = null): array
    {
        $lineBound = $boundIds !== null
            ? isset($boundIds[$s->id])
            : StudentLineBinding::where('student_id', $s->id)->verified()->exists();

        return [
            'id'            => $s->id,
            'name'          => $s->name,
            'grade'         => $this->classIdToGrade($s->ClassID),
            'school'        => $s->SchoolName ?? '',
            'phone'         => $s->Phone ?? '',
            'parent_name'   => $s->parent_name ?? '',
            'parent_phone'  => $s->parent_phone ?? '',
            'notes'         => $s->notes ?? '',
            'latest_payment_note' => (string) ($s->latest_payment_note ?? ''),
            'status'        => $s->status ?? 'active',
            'rfid'          => $s->RFID ?? '',
            'branch_id'     => (int) $s->CampusID,
            'RFID'          => $s->RFID ?? '',
            '_laravelId'    => $s->id,
            'line_bound'    => $lineBound,
        ];
    }

    public function index(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        $query = Student::query();
        $query->addSelect([
            'latest_payment_note' => PaymentReport::query()
                ->select('note')
                ->whereColumn('StudentID', 'Student.id')
                ->where('status', 'confirmed')
                ->whereNotNull('note')
                ->where('note', '!=', '')
                ->orderByDesc('payment_date')
                ->orderByDesc('id')
                ->limit(1),
        ]);

        if ($request->filled('campus_id') || $request->filled('branch_id')) {
            $cid = (int) ($request->input('campus_id') ?? $request->input('branch_id'));
            if ($role !== 'super_admin' && !empty($campusIds) && !in_array($cid, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $query->where('CampusID', $cid);
        } elseif (!empty($campusIds)) {
            $query->whereIn('CampusID', $campusIds);
        }

        if ($request->filled('siblings_of')) {
            $query->siblingsOf((int) $request->input('siblings_of'));
        }

        if ($request->filled('name')) {
            Utf8mb3SearchSanitizer::applyLike($query, 'name', $request->input('name'));
        }
        if ($request->filled('name__ilike')) {
            Utf8mb3SearchSanitizer::applyLike($query, 'name', $request->input('name__ilike'));
        }
        if ($request->filled('search')) {
            $this->applyCombinedSearch($query, $request->input('search'));
        }

        if ($request->filled('class_id')) {
            $query->where('ClassID', (int) $request->input('class_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('rfid')) {
            $query->where('RFID', $request->input('rfid'));
        }

        $perPage = $request->input('per_page');
        if ($perPage === 'all' || (int) $perPage >= 1000) {
            $students = $query->orderBy('name')->get();
            $boundIds = StudentLineBinding::whereIn('student_id', $students->pluck('id'))
                ->verified()
                ->pluck('student_id')->flip();
            return response()->json($students->map(fn($s) => $this->transformStudent($s, $boundIds))->values());
        }

        $paginated = $query->orderBy('name')->paginate(min((int) ($perPage ?? 50), 500));
        $boundIds = StudentLineBinding::whereIn('student_id', $paginated->getCollection()->pluck('id'))
            ->verified()
            ->pluck('student_id')->flip();
        $paginated->getCollection()->transform(fn($s) => $this->transformStudent($s, $boundIds));
        return response()->json($paginated);
    }

    public function show(Student $student)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }

        $student->setAttribute('latest_payment_note', PaymentReport::query()
            ->where('StudentID', $student->getKey())
            ->where('status', 'confirmed')
            ->whereNotNull('note')
            ->where('note', '!=', '')
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->value('note'));

        return response()->json($this->transformStudent($student));
    }

    /** #6665. Only the selected home campus, even if this director has several campuses. */
    public function recentHeldLessons(Request $request, Student $student, RecentHeldLessons $lessons)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }
        $input = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'subject_ids' => ['required', 'array', 'min:1', 'max:20'],
            'subject_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $branch = (int) $input['branch_id'];
        abort_unless((int) $student->CampusID === $branch, 404);

        return response()->json($lessons->read((int) $student->id, $branch, array_values(array_map('intval', $input['subject_ids']))))
            ->header('Cache-Control', 'private, no-store');
    }

    /** GET students/{student}/active-courses: 進行中 courses for the duplicate prompt (in-app #427, {@see StudentClassActivity}). */
    public function activeCourses(Request $request, Student $student)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }

        $isTeacher = $request->attributes->get('auth_role') === 'teacher';
        $running = StudentClass::query()->where('StudentID', $student->id)->where(fn ($q) => $q->where('Stop', 0)->orWhereNull('Stop'))
            // A teacher's pre-check stays within the courses their list shows (never another teacher's).
            ->when($isTeacher, fn ($q) => $q->visibleToTeacher((int) $request->attributes->get('auth_teacher_id')))
            ->orderByDesc('ID')->get();
        $verdicts = app(StudentClassActivity::class)->evaluate($running);
        $activeCourses = $running->filter(fn (StudentClass $sc) => $verdicts[(int) $sc->ID]['is_active_course'] ?? true)->values();

        $subjectNameCol = Schema::hasColumn('Subject', 'Subject_Name') ? 'Subject_Name' : 'name';
        $subjectIds = $activeCourses->pluck('SubjectID')->unique()->filter()->values()->all();
        $subjectMap = !empty($subjectIds)
            ? DB::table('Subject')->whereIn('id', $subjectIds)->pluck($subjectNameCol, 'id')
            : collect();

        $today = \Carbon\Carbon::today()->toDateString();
        $booking = app(\App\Services\ManualSessionBookingService::class);
        $courses = $activeCourses->map(function ($sc) use ($verdicts, $subjectMap, $today, $booking) {
            $verdict = $verdicts[(int) $sc->ID] ?? [];
            return [
                'id' => $sc->ID,
                'subject_id' => (int) $sc->SubjectID,
                'subject_name' => $subjectMap[$sc->SubjectID] ?? '',
                'teacher_id' => (int) $sc->TeacherID,
                // Same number as the course card: self-healed, or the shared pool for package members.
                'remaining_sessions' => (int) ($verdict['remaining_sessions'] ?? $sc->RemainingSessions ?? 0),
                'used_sessions' => (int) ($verdict['sessions_used'] ?? $sc->UsedSessions ?? 0),
                'session_count' => (int) ($sc->SessionCount ?? 0),
                'class_type' => $sc->ClassType ?? 'one_on_one',
                'payment_type' => ($sc->ScheduleMode ?? 'count') === 'count' ? 'session' : 'monthly',
                // in-app #382: lets the duplicate prompt offer 新增下一堂 for a manual course with nothing booked.
                'scheduling_policy' => (string) ($sc->scheduling_policy ?: 'auto_recurrence'),
                'future_session_count' => $sc->scheduling_policy === 'manual_occurrence' ? $booking->reservedSessionCount($sc, $today) : null,
            ];
        });

        // Scope metadata only: never disclose even the existence of another teacher's hidden course.
        // The create guard still checks all candidates; a teacher's precheck cannot certify completeness.
        return response()->json([
            'courses' => $courses,
            'precheck_scope' => $isTeacher ? 'teacher_courses' : 'visible_campuses',
        ]);
    }

    public function store(Request $request)
    {
        $request->validate(['name' => 'required|string|max:255']); // #6197: an empty body was a 500
        $input = $request->all();

        $campusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        $campusId = (int) ($input['branch_id'] ?? $input['campus_id'] ?? ($campusIds[0] ?? 0));
        // A director adds students only to a campus they run, as update() and the other student writes check.
        if ($request->attributes->get('auth_role') !== 'super_admin' && !in_array($campusId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $gradeCode = $input['grade'] ?? 'J1';
        $classId = self::GRADE_TO_CLASS[$gradeCode] ?? 7;

        $student = Student::create([
            'name'         => trim($input['name']),
            'CampusID'     => $campusId,
            'ClassID'      => $classId,
            'SchoolName'   => $input['school'] ?? $input['SchoolName'] ?? null,
            'Phone'        => $input['phone'] ?? $input['Phone'] ?? null,
            'parent_name'  => $input['parent_name'] ?? null,
            'parent_phone' => $input['parent_phone'] ?? null,
            'notes'        => $input['notes'] ?? null,
            'status'       => $input['status'] ?? 'active',
            'RFID'         => $input['rfid'] ?? null,
            'enable'       => 1,
            'MDT'          => now(),
            'TelegramID'   => '',
        ]);

        try {
            app(GuardianSyncService::class)->syncPrimaryFromStudent($student);
        } catch (\Throwable $e) {
            Log::warning('guardian.dual_write.store_failed', [
                'student_id' => (int) $student->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json($this->transformStudent($student), 201);
    }

    public function update(Request $request, Student $student)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }

        $input = $request->all();

        if (isset($input['name']))         $student->name = trim($input['name']);
        if (isset($input['school']))       $student->SchoolName = $input['school'];
        if (isset($input['SchoolName']))   $student->SchoolName = $input['SchoolName'];
        if (isset($input['phone']))        $student->Phone = $input['phone'];
        if (isset($input['Phone']))        $student->Phone = $input['Phone'];
        if (isset($input['parent_name']))  $student->parent_name = $input['parent_name'];
        if (isset($input['parent_phone'])) $student->parent_phone = $input['parent_phone'];
        // Use array_key_exists so a payload of {"notes": null} is treated as "clear the field"
        // rather than "skip update" (isset($x) is false when $x is null).
        if (array_key_exists('notes', $input)) $student->notes = $input['notes'] ?? '';
        if (isset($input['status']))       $student->status = $input['status'];
        if (isset($input['rfid']))         $student->RFID = $input['rfid'];

        if (isset($input['grade'])) {
            $student->ClassID = self::GRADE_TO_CLASS[$input['grade']] ?? $student->ClassID;
        }
        if (isset($input['GradeID'])) {
            $student->ClassID = (int) $input['GradeID'];
        }

        $student->save();

        if (isset($input['parent_name']) || isset($input['parent_phone']) || isset($input['phone']) || isset($input['Phone'])) {
            try {
                app(GuardianSyncService::class)->syncPrimaryFromStudent($student);
            } catch (\Throwable $e) {
                Log::warning('guardian.dual_write.update_failed', [
                    'student_id' => (int) $student->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (isset($input['grade']) || isset($input['GradeID'])) {
            \App\Models\StudentClass::where('StudentID', $student->id)
                ->where('Stop', 0)
                ->update(['GradeID' => $student->ClassID]);
        }

        return response()->json($this->transformStudent($student));
    }

    /**
     * A legacy review can name a student even when its course points elsewhere.
     * StudentID is not indexed on older installs. Discover IDs once per locked
     * batch without locking every family's rows. Do not filter on status here:
     * approval can have completed after the first consistent read.
     *
     * @return array<int,list<int>>
     */
    private function directReviewIds(array $studentIds): array
    {
        $ids = [];
        foreach (DB::table('LearningRecord')->whereIn('StudentID', $studentIds)->get(['id', 'StudentID']) as $row) {
            $ids[(int) $row->StudentID][] = (int) $row->id;
        }

        return $ids;
    }

    /** @param list<int> $ids */
    private function protectedStudentReview(int $studentId, array $ids, array $courseIds): bool
    {
        sort($ids, SORT_NUMERIC);
        foreach (array_chunk($ids, 100) as $batch) {
            $rows = DB::table('LearningRecord')->whereIn('id', $batch)->orderBy('id')->lockForUpdate()
                ->get(['StudentID', 'StudentClassID', 'Status', 'VoidedAt']);
            foreach ($rows as $row) {
                if ((int) $row->StudentID !== $studentId || $row->VoidedAt !== null) {
                    continue;
                }
                // A conflicting draft cannot be purged with its named student;
                // leaving it behind would let it be approved with a dangling ID.
                if (strtolower(trim((string) $row->Status)) === 'approved'
                    || !in_array((int) $row->StudentClassID, $courseIds, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Students with ANY billing history may not be purged: invoices (any status, anchored to the student or to one
     * of the student's contracts), payment reports, contracts carrying payment state (Paid/Pay/PayDate) or a package,
     * or a contract billed as a line on another invoice. Only students with no billing record at all (e.g. created
     * by mistake) are erasable; everything else must be closed through accounting. One rule instead of chasing shapes.
     */
    private function studentIdsWithCollectedMoney(array $studentIds, array $directReviews): array
    {
        $out = [];
        foreach ($studentIds as $studentId) {
            $studentId = (int) $studentId;
            $classIds = DB::table('StudentClass')->where('StudentID', $studentId)->orderBy('ID')->lockForUpdate()->pluck('ID')->map(fn ($id) => (int) $id)->all();
            $byStudentOrClass = fn ($q, string $studentCol, string $classCol) => $q->where($studentCol, $studentId)
                ->when($classIds !== [], fn ($w) => $w->orWhereIn($classCol, $classIds));
            $history = DB::table('Invoice')->where(fn ($q) => $byStudentOrClass($q, 'StudentID', 'StudentClassID'))->lockForUpdate()->exists()
                || DB::table('payment_reports')->where(fn ($q) => $byStudentOrClass($q, 'StudentID', 'StudentClassID'))->lockForUpdate()->exists()
                || ($classIds !== [] && DB::table('StudentClass')->whereIn('ID', $classIds)->where(fn ($q) => $q->where('Paid', 1)
                    ->orWhere('Pay', '>', 0)->orWhereNotNull('PayDate')->orWhere('PackageID', '>', 0))->lockForUpdate()->exists())
                || ($classIds !== [] && DB::table('InvoiceItem')->whereIn('StudentClassID', $classIds)->lockForUpdate()->exists())
                || DB::table('course_packages')->where('student_id', $studentId)->lockForUpdate()->exists()
                // Attendance / ledger history is authoritative too; same rule as contract delete.
                || StudentClass::hasOperationalHistory($classIds)
                || $this->protectedStudentReview($studentId, $directReviews[$studentId] ?? [], $classIds)
                || StudentClass::hasProtectedFeedback($classIds, $studentId)
                // Student-level history that has no contract id (self-study sign-ins, dunning, continuity groups).
                || DB::table('StudentSingIn')->where('StudentID', $studentId)->lockForUpdate()->exists()
                || DB::table('dunning_events')->where('student_id', $studentId)->lockForUpdate()->exists()
                || DB::table('course_contract_groups')->where('student_id', $studentId)->lockForUpdate()->exists()
                // Pass-through fees (代收, #439), voided ones included: the row is the only record of who was charged.
                || DB::table('fee_charges')->where('student_id', $studentId)->lockForUpdate()->exists();
            if ($history) {
                $out[] = $studentId;
            }
        }

        return $out;
    }

    private function purgeStudentRecords(int $studentId, ?array $directReviews = null): array
    {
        $deleted = [
            'StudentClass' => 0,
            'ClassSession' => 0,
            'LearningRecord' => 0,
            'learning_record_teacher_comments' => 0,
            'learning_record_feedbacks' => 0,
            'learning_record_feedback_replies' => 0,
            'feedback_push_log' => 0,
            'parent_feedback' => 0,
            'parent_feedback_replies' => 0,
            'student_line_bindings' => 0,
            'line_parent_messages' => 0,
            'StudentSingIn' => 0,
            'schedules' => 0,
            'Invoice' => 0,
            'InvoiceItem' => 0,
            'Payment' => 0,
            'ParentSession' => 0,
            'Student' => 0,
        ];

        static $tableExists = null;
        if ($tableExists === null) {
            $tableExists = [];
            foreach ([
                'StudentClass',
                'ClassSession',
                'LearningRecord',
                'learning_record_teacher_comments',
                'learning_record_feedbacks',
                'learning_record_feedback_replies',
                'feedback_push_log',
                'parent_feedback',
                'parent_feedback_replies',
                'student_line_bindings',
                'line_parent_messages',
                'StudentSingIn',
                'schedules',
                'Invoice',
                'InvoiceItem',
                'Payment',
                'ParentSession',
                'Student',
            ] as $table) {
                $tableExists[$table] = Schema::hasTable($table);
            }
        }

        DB::transaction(function () use ($studentId, &$deleted, $tableExists, $directReviews) {
            $deleted = array_fill_keys(array_keys($deleted), 0);
            // Student row first (same order as invoice creation) so a concurrent invoice cannot orphan (#3593).
            $owner = Student::query()->whereKey($studentId)->lockForUpdate()->first();
            if (!$owner || $this->denyOutsideCampus($owner)) {
                abort(403, 'Forbidden');
            }
            // A 確認不收 contract keeps its void invoices and audit trail; purging the student would strand them.
            if ($tableExists['StudentClass'] && DB::table('StudentClass')->where('StudentID', $studentId)
                ->where('closed_reason', 'waived')->lockForUpdate()->exists()) {
                abort(422, '此學生有已確認不收的合約，不能刪除');
            }
            // Lock the student's contracts, then invoices (payment flows use the same order) before the money check.
            DB::table('StudentClass')->where('StudentID', $studentId)->orderBy('ID')->lockForUpdate()->get(['ID']);
            DB::table('Invoice')->where('StudentID', $studentId)->orderBy('id')->lockForUpdate()->get(['id']);
            if ($this->studentIdsWithCollectedMoney([$studentId], $directReviews ?? $this->directReviewIds([$studentId])) !== []) {
                abort(422, '這位學生有課務或帳務紀錄，請改用「停用」保留紀錄。');
            }
            $studentClassIds = [];
            if ($tableExists['StudentClass']) {
                $studentClassIds = DB::table('StudentClass')
                    ->where('StudentID', $studentId)
                    ->orderBy('ID')->lockForUpdate()->pluck('ID')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }

            $learningRecordIds = [];
            if ($tableExists['LearningRecord'] && !empty($studentClassIds)) {
                $learningRecordIds = DB::table('LearningRecord')
                    ->whereIn('StudentClassID', $studentClassIds)
                    ->orderBy('id')->lockForUpdate()->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }

            if ($tableExists['learning_record_feedbacks']) {
                $lrFeedbackQuery = DB::table('learning_record_feedbacks')->where('student_id', $studentId);
                if (!empty($learningRecordIds)) {
                    $lrFeedbackQuery->orWhereIn('learning_record_id', $learningRecordIds);
                }
                $lrFeedbackIds = $lrFeedbackQuery->pluck('id')->map(fn ($id) => (int) $id)->all();

                if (!empty($lrFeedbackIds) && $tableExists['learning_record_feedback_replies']) {
                    $deleted['learning_record_feedback_replies'] = DB::table('learning_record_feedback_replies')
                        ->whereIn('feedback_id', $lrFeedbackIds)
                        ->delete();
                }

                if (!empty($lrFeedbackIds) && $tableExists['feedback_push_log']) {
                    $deleted['feedback_push_log'] = DB::table('feedback_push_log')
                        ->whereIn('feedback_id', $lrFeedbackIds)
                        ->delete();
                }

                if (!empty($lrFeedbackIds)) {
                    $deleted['learning_record_feedbacks'] = DB::table('learning_record_feedbacks')
                        ->whereIn('id', $lrFeedbackIds)
                        ->delete();
                }
            }

            if ($tableExists['learning_record_teacher_comments']) {
                $deleted['learning_record_teacher_comments'] = DB::table('learning_record_teacher_comments')
                    ->where(function ($q) use ($studentId, $learningRecordIds) {
                        $q->where('student_id', $studentId);
                        if (!empty($learningRecordIds)) {
                            $q->orWhereIn('learning_record_id', $learningRecordIds);
                        }
                    })
                    ->delete();
            }

            if ($tableExists['LearningRecord'] && !empty($studentClassIds)) {
                $deleted['LearningRecord'] = DB::table('LearningRecord')
                    ->whereIn('StudentClassID', $studentClassIds)
                    ->delete();
            }

            if ($tableExists['parent_feedback']) {
                $parentFeedbackIds = DB::table('parent_feedback')
                    ->where('student_id', $studentId)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                if (!empty($parentFeedbackIds) && $tableExists['parent_feedback_replies']) {
                    $deleted['parent_feedback_replies'] = DB::table('parent_feedback_replies')
                        ->whereIn('feedback_id', $parentFeedbackIds)
                        ->delete();
                }

                if (!empty($parentFeedbackIds)) {
                    $deleted['parent_feedback'] = DB::table('parent_feedback')
                        ->whereIn('id', $parentFeedbackIds)
                        ->delete();
                }
            }

            if ($tableExists['student_line_bindings']) {
                $deleted['student_line_bindings'] = DB::table('student_line_bindings')
                    ->where('student_id', $studentId)
                    ->delete();
            }

            // The parent's request holds their phone number and this child's name (#1442).
            if (Schema::hasTable('binding_requests')) {
                DB::table('binding_requests')->where('student_id', $studentId)->delete();
            }

            // A message may name any of the sender's children, so it is emptied with the first one deleted (#6440).
            if ($tableExists['line_parent_messages']) {
                $deleted['line_parent_messages'] = DB::table('line_parent_messages')
                    ->whereJsonContains('student_ids', $studentId)
                    ->update(\App\Services\Line\ParentMessageLog::erased());
            }

            if ($tableExists['ClassSession'] && !empty($studentClassIds)) {
                $deleted['ClassSession'] = DB::table('ClassSession')
                    ->whereIn('StudentClassID', $studentClassIds)
                    ->delete();
            }

            if ($tableExists['StudentSingIn']) {
                $deleted['StudentSingIn'] = DB::table('StudentSingIn')
                    ->where(function ($q) use ($studentId, $studentClassIds) {
                        $q->where('StudentID', $studentId);
                        if (!empty($studentClassIds)) {
                            $q->orWhereIn('StudentClassID', $studentClassIds);
                        }
                    })
                    ->delete();
            }

            if ($tableExists['schedules']) {
                $deleted['schedules'] = DB::table('schedules')
                    ->where(function ($q) use ($studentId, $studentClassIds) {
                        $q->where('student_id', $studentId);
                        if (!empty($studentClassIds)) {
                            $q->orWhereIn('student_course_id', $studentClassIds);
                        }
                    })
                    ->delete();
            }

            $invoiceIds = [];
            if ($tableExists['Invoice']) {
                $invoiceQuery = DB::table('Invoice')->where('StudentID', $studentId);
                if (!empty($studentClassIds)) {
                    $invoiceQuery->orWhereIn('StudentClassID', $studentClassIds);
                }
                $invoiceIds = $invoiceQuery->pluck('id')->map(fn ($id) => (int) $id)->all();

                if (!empty($invoiceIds) && $tableExists['Payment']) {
                    $deleted['Payment'] = DB::table('Payment')
                        ->whereIn('InvoiceID', $invoiceIds)
                        ->delete();
                }

                if (!empty($invoiceIds) && $tableExists['InvoiceItem']) {
                    $deleted['InvoiceItem'] = DB::table('InvoiceItem')
                        ->whereIn('InvoiceID', $invoiceIds)
                        ->delete();
                }

                if (!empty($invoiceIds)) {
                    $deleted['Invoice'] = DB::table('Invoice')
                        ->whereIn('id', $invoiceIds)
                        ->delete();
                }
            }

            if ($tableExists['StudentClass'] && !empty($studentClassIds)) {
                $deleted['StudentClass'] = DB::table('StudentClass')
                    ->whereIn('ID', $studentClassIds)
                    ->delete();
            }

            if ($tableExists['ParentSession']) {
                $deleted['ParentSession'] = DB::table('ParentSession')
                    ->where('StudentID', $studentId)
                    ->delete();
            }

            if ($tableExists['Student']) {
                $deleted['Student'] = DB::table('Student')
                    ->where('id', $studentId)
                    ->delete();
            }
        }, DeadlockRetry::ATTEMPTS);

        return $deleted;
    }

    public function destroy(Request $request, Student $student)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }

        $deleted = $this->purgeStudentRecords((int) $student->id);

        return response()->json([
            'message' => '學生已刪除',
            'deleted' => $deleted,
        ]);
    }

    public function bulkDestroy(Request $request)
    {
        $data = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:200'],
            'student_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ]);

        $studentIds = collect($data['student_ids'])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($studentIds->isEmpty()) {
            return response()->json(['message' => '沒有可刪除的學生 ID'], 422);
        }

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        $query = Student::query()->whereIn('id', $studentIds->all());
        if ($role !== 'super_admin') {
            if (empty($campusIds)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $query->whereIn('CampusID', $campusIds);
        }

        $students = $query->get(['id']);
        $foundIds = $students->pluck('id')->map(fn ($id) => (int) $id)->all();
        $invalidIds = array_values(array_diff($studentIds->all(), $foundIds));
        if (!empty($invalidIds)) {
            return response()->json([
                'message' => '部分學生不存在或無權限刪除',
                'invalid_ids' => $invalidIds,
            ], 403);
        }

        $deletedTotals = [
            'StudentClass' => 0,
            'ClassSession' => 0,
            'LearningRecord' => 0,
            'learning_record_teacher_comments' => 0,
            'learning_record_feedbacks' => 0,
            'learning_record_feedback_replies' => 0,
            'feedback_push_log' => 0,
            'parent_feedback' => 0,
            'parent_feedback_replies' => 0,
            'student_line_bindings' => 0,
            'line_parent_messages' => 0,
            'StudentSingIn' => 0,
            'schedules' => 0,
            'Invoice' => 0,
            'InvoiceItem' => 0,
            'Payment' => 0,
            'ParentSession' => 0,
            'Student' => 0,
        ];

        // All-or-nothing: preflight under lock and purge every student in one transaction, so a 確認不收
        // contract (here or waived concurrently) aborts the whole batch before anything is deleted.
        $refusal = DB::transaction(function () use ($foundIds, &$deletedTotals) {
            // Re-read the whole batch in lock order before the first purge, including on retry.
            $deletedTotals = array_fill_keys(array_keys($deletedTotals), 0);
            $owners = Student::query()->whereIn('id', $foundIds)->orderBy('id')->lockForUpdate()->get(['id', 'CampusID']);
            if ($owners->count() !== count($foundIds) || $owners->contains(fn ($owner) => $this->denyOutsideCampus($owner) !== null)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $waivedStudentIds = DB::table('StudentClass')->whereIn('StudentID', $foundIds)->orderBy('ID')->lockForUpdate()
                ->get(['StudentID', 'closed_reason'])->where('closed_reason', 'waived')->pluck('StudentID')
                ->map(fn ($id) => (int) $id)->unique()->values()->all();
            if ($waivedStudentIds !== []) {
                return response()->json(['message' => '部分學生有已確認不收的合約，不能刪除', 'waived_student_ids' => $waivedStudentIds], 422);
            }
            $directReviews = $this->directReviewIds($foundIds);
            if ($moneyStudentIds = $this->studentIdsWithCollectedMoney($foundIds, $directReviews)) {
                return response()->json(['message' => '部分學生有課務或帳務紀錄，這批學生都已保留。請改用「停用」。', 'paid_student_ids' => $moneyStudentIds], 422);
            }
            foreach ($foundIds as $studentId) {
                $deleted = $this->purgeStudentRecords((int) $studentId, $directReviews);
                foreach ($deleted as $table => $count) {
                    $deletedTotals[$table] += (int) $count;
                }
            }

            return null;
        }, DeadlockRetry::ATTEMPTS);
        if ($refusal !== null) {
            return $refusal;
        }

        return response()->json([
            'message' => '已批量刪除學生',
            'deleted_students' => count($foundIds),
            'deleted' => $deletedTotals,
        ]);
    }

    public function bindCard(Request $request, Student $student)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }

        $data = $request->validate([
            'rfid' => 'required|string|max:64',
        ]);

        $rfid = trim($data['rfid']);

        // TD-010: 同分校不允許重複綁定相同 RFID
        $conflict = Student::where('RFID', $rfid)
            ->where('CampusID', $student->CampusID)
            ->where('id', '!=', $student->id)
            ->first();

        if ($conflict) {
            return response()->json([
                'message' => "RFID [{$rfid}] 已綁定至同分校另一位學生（ID: {$conflict->id}），請先解除原有綁定",
                'error'   => 'rfid_already_bound',
            ], 422);
        }

        $student->RFID = $rfid;
        $student->save();

        return response()->json(['message' => '已綁定卡號', 'student_id' => $student->id]);
    }

    /** in-app #381: directors can release a lost or reassigned card; the card can then be bound elsewhere. */
    public function unbindCard(Student $student)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }

        // #3740 review (P1): an open sign-in today is closed by the next swipe of THIS card; releasing the
        // card first would leave it to the nightly orphan job. Ask for the swipe-out first.
        $openToday = \App\Models\StudentSignIn::query()->where('StudentID', $student->id)
            ->whereNull('SignOutDT')->whereNull('VoidedAt')
            ->where('SignInDT', '>=', now()->startOfDay()->toDateTimeString())->exists();
        if ($openToday) {
            return response()->json([
                'message' => '學生今天已刷卡進班、尚未刷退，請先刷退（或在出缺勤補登離班）再解除卡片綁定。',
                'error' => 'open_sign_in',
            ], 409);
        }

        $hadCard = (string) ($student->RFID ?? '') !== '';
        $student->RFID = null;
        $student->save();
        if ($hadCard) {
            // Who released which student's card, for later attendance/deduction disputes (card value not logged).
            SecurityAuditEvent::append('rfid.binding.revoked', 'success', [
                'campus_id' => (int) $student->getAttribute('CampusID'),
                'subject_type' => 'student',
                'subject_id' => $student->getKey(),
                'actor_type' => 'user',
                'actor_id' => request()->attributes->get('auth_user')?->getKey(),
            ], ['method' => 'director_api', 'reason_code' => 'manual_unbind']);
        }

        return response()->json(['message' => '已解除卡片綁定', 'student_id' => $student->id]);
    }

    public function lineBindings(Request $request, Student $student)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }

        $bindings = StudentLineBinding::where('student_id', $student->id)
            ->orderBy('bound_at', 'desc')
            ->get()
            ->map(fn ($b) => [
                'id'                   => $b->id,
                'line_user_id_masked'  => $this->maskLineUserId($b->line_user_id),
                'bound_at'             => $b->bound_at,
                'verified_at'          => $b->verified_at,
                'verification_method'  => $b->verification_method,
            ]);

        return response()->json([
            'bindings' => $bindings,
            ...(\App\Helpers\FeatureFlag::enabled(LinePairingService::FLAG, (int) $student->CampusID) ? ['can_issue_pairing_code' => true] : []),
        ]);
    }

    public function issueLinePairingCode(Request $request, Student $student, LinePairingService $pairing)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }
        $campusId = (int) $student->CampusID;
        if (!\App\Helpers\FeatureFlag::enabled(LinePairingService::FLAG, $campusId)) {
            return response()->json(['message' => 'Not found'], 404);
        }
        $ttl = (int) ($request->validate(['ttl_hours' => 'nullable|integer|in:' . implode(',', LinePairingService::TTL_HOURS)])['ttl_hours'] ?? 168);

        // Look the bot id up before creating the row, so an unavailable link leaves nothing behind.
        $campus = \App\Models\Campus::find($campusId);
        if (!$student->enable) {
            return response()->json(['message' => 'Student is not active'], 422);
        }
        // Without the channel secret the webhook refuses every message, so the parent would scan and hear nothing.
        if (!$campus || (string) ($campus->messaging_channel_secret ?? '') === '' || $pairing->basicId($campus) === null) {
            return response()->json(['message' => 'LINE link not available'], 503);
        }
        $actorId = $request->attributes->get('auth_user_id') ?? $request->attributes->get('auth_user')?->getKey(); // bearer logins set only auth_user
        $issued = $pairing->issue($student, $campusId, $actorId, $ttl);
        if (!$issued) {
            return response()->json(['message' => 'Too many active codes', 'code' => 'ACTIVE_CREDENTIAL_CAP'], 422);
        }
        $this->auditPairingCode('line.pairing_code.issued', $student, $actorId);

        return response()->json([
            'id' => $issued['id'],
            'url' => $pairing->linkFor($campus, $issued['code']),
            'expires_at' => $issued['expires_at'],
        ], 201);
    }

    public function linePairingCodes(Request $request, Student $student, LinePairingService $pairing)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }

        return response()->json(['codes' => $pairing->listActive((int) $student->id, (int) $student->CampusID)]);
    }

    public function revokeLinePairingCode(Request $request, Student $student, int $code, LinePairingService $pairing)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }
        $actorId = $request->attributes->get('auth_user_id') ?? $request->attributes->get('auth_user')?->getKey(); // bearer logins set only auth_user
        if (!$pairing->revoke($code, (int) $student->id, (int) $student->CampusID, $actorId)) {
            return response()->json(['message' => 'Code not found'], 404);
        }
        $this->auditPairingCode('line.pairing_code.revoked', $student, $actorId);

        return response()->json(['message' => 'ok']);
    }

    private function auditPairingCode(string $event, Student $student, $actorId): void
    {
        SecurityAuditEvent::append($event, 'success', [
            'campus_id' => (int) $student->getAttribute('CampusID'),
            'subject_type' => 'student',
            'subject_id' => $student->getKey(),
            'actor_type' => 'user',
            'actor_id' => $actorId,
        ], ['method' => 'director_api']);
    }

    public function removeLineBinding(Request $request, Student $student, int $bindingId)
    {
        if ($deny = $this->denyOutsideCampus($student)) {
            return $deny;
        }

        $binding = StudentLineBinding::where('id', $bindingId)
            ->where('student_id', $student->id)
            ->first();

        if (!$binding) {
            return response()->json(['message' => 'Binding not found'], 404);
        }

        $lineUserId = $binding->line_user_id;
        // #3933 + #4335: acquire per-LINE lock outside DB::transaction() before revoking & deleting.
        app(\App\Services\ParentBinding\LineSubjectAccessLock::class)->withLock((string) $lineUserId, function () use ($binding, $student, $lineUserId) {
            DB::transaction(function () use ($binding, $student, $lineUserId) {
                app(BindingService::class)->revokeGuardianAccess((int) $student->id, (string) $lineUserId);
                $binding->delete();
            });
        });

        SecurityAuditEvent::append('line.binding.revoked', 'success', [
            'campus_id' => (int) $student->getAttribute('CampusID'),
            'subject_type' => 'student',
            'subject_id' => $student->getKey(),
            'binding_id' => $bindingId,
            'actor_type' => 'user',
            'actor_id' => $request->attributes->get('auth_user_id'),
        ], ['method' => 'director_api', 'reason_code' => 'manual_revocation']);

        if ($student->LineID === $lineUserId) {
            $student->update(['LineID' => null]);
        }

        $userId = $request->attributes->get('auth_user_id');
        Log::info("Director {$userId} removed LINE binding {$bindingId} for student {$student->id}");

        return response()->json(['message' => '已解除綁定']);
    }

    private function maskLineUserId(string $uid): string
    {
        if (strlen($uid) <= 12) {
            return $uid;
        }
        return substr($uid, 0, 8) . '…' . substr($uid, -4);
    }

    /**
     * Single campus gate for every student-scoped endpoint. Super admins pass; anyone else needs
     * the student's campus in their authenticated campus list. An empty list grants no campus
     * (fail closed). bindCard used to skip this check entirely, so a director could write a card
     * onto another campus's student.
     */
    private function denyOutsideCampus(Student $student): ?\Illuminate\Http\JsonResponse
    {
        if (request()->attributes->get('auth_role') === 'super_admin') {
            return null;
        }
        $campusIds = array_map('intval', (array) request()->attributes->get('auth_campus_ids', []));
        if (!in_array((int) $student->CampusID, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        return null;
    }

}
