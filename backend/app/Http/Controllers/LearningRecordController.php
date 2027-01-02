<?php

namespace App\Http\Controllers;

use App\Models\ClassSession;
use App\Services\LearningRecordFeedbackScope;
use App\Services\OccurrenceAssignmentService;
use App\Models\LearningRecord;
use App\Models\LearningRecordFeedback;
use App\Models\LearningRecordTeacherComment;
use App\Models\LearningRecordTeacherChange;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use App\Exceptions\RescheduleSessionException;
use App\Services\ApprovalSessionSyncService;
use App\Services\Billing\ContractMoneyState;
use App\Services\ClassSessionMaterializationService;
use App\Services\LearningRecordBackfillService;
use App\Services\LearningRecordResurrectionPolicy;
use App\Services\NotificationSyncService;
use App\Services\SessionDeductionService;
use App\Services\RescheduleSessionService;
use App\Services\Scheduling\ClassSessionContractReassigner;
use App\Services\SubstituteScheduleService;
use App\Support\AttendanceStatus;
use App\Support\DeadlockRetry;
use App\Support\LearningRecordMutableOwnership;
use App\Support\TeacherProfileDirectory;
use App\Support\TeachingCampus;
use App\Support\Utf8mb3SearchSanitizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;

class LearningRecordController extends Controller
{
    private function hasLearningRecordSessionDeductedColumn(): bool
    {
        static $hasColumn = null;
        if ($hasColumn === null) {
            $hasColumn = Schema::hasColumn('LearningRecord', 'SessionDeducted');
        }
        return $hasColumn;
    }

    /**
     * 評量列／詳情顯示用（canonical effective instructor）：
     * formal substitute → historical occurrence instructor (LR / evidence) →
     * current contract teacher for mutable unperformed work.
     * Frontend/export 只消費本路徑輸出的 effective_teacher_id / teacher_name
     *（in-app #276 historical + in-app #314 Option 2B mutable ownership）。
     */
    /** @param array<string, int|null>|null $substitutes batch SubstituteScheduleService::substitutesForOccurrences() for list pages */
    private function resolveEffectiveInstructorUserId(LearningRecord $record, ?array $substitutes = null): int
    {
        $record->loadMissing('studentClass');
        $sc = $record->studentClass;
        $contractTid = $sc ? (int) ($sc->TeacherID ?? 0) : 0;
        $studentClassId = (int) ($record->StudentClassID ?? 0);
        if ($studentClassId <= 0) {
            return (int) ($record->TeacherID ?? 0);
        }

        $occurrence = $substitutes !== null ? self::substituteOccurrence($record) : null;
        $subTid = $substitutes !== null
            ? ($occurrence ? ($substitutes[SubstituteScheduleService::occurrenceKey($studentClassId, $occurrence['date'], $occurrence['start_time'])] ?? null) : null)
            : SubstituteScheduleService::resolveSubstituteUserId(
                $studentClassId,
                $record->SessionDate,
                $record->StartTime
            );
        if ($subTid !== null) {
            return $subTid;
        }

        $recordTeacherId = (int) ($record->TeacherID ?? 0);
        // Mutable unperformed placeholders follow the live contract teacher —
        // do not let a stale LR.TeacherID stamp override calendar ownership (#314).
        // canFollowCurrentCourseTeacher() minus its substitute lookup, which is already known to be none here (#5061).
        if ($recordTeacherId > 0 && LearningRecordMutableOwnership::hasAuthorshipOrAttendanceEvidence($record)) {
            return $recordTeacherId;
        }

        return $contractTid > 0 ? $contractTid : $recordTeacherId;
    }

    /** The slot resolveSubstituteUserId() looks up for this record; null where it would return null (no course or bad date). */
    private static function substituteOccurrence(LearningRecord $record): ?array
    {
        $courseId = (int) ($record->StudentClassID ?? 0);
        try {
            $date = Carbon::parse((string) $record->SessionDate)->toDateString();
        } catch (\Throwable) {
            return null;
        }

        return $courseId > 0 ? ['course_id' => $courseId, 'date' => $date, 'start_time' => $record->StartTime] : null;
    }

    /** substituteOccurrence() for a ClassSession: the occurrence syncRecordWithClassSession() resolves. */
    private static function sessionOccurrence(ClassSession $cs): ?array
    {
        $courseId = (int) ($cs->StudentClassID ?? 0);
        try {
            $date = Carbon::parse((string) $cs->SessionDate)->toDateString();
        } catch (\Throwable) {
            return null;
        }

        return $courseId > 0 ? ['course_id' => $courseId, 'date' => $date, 'start_time' => $cs->StartTime] : null;
    }

    /** Match the same instructor used by resolveEffectiveInstructorUserId before pagination. */
    private function constrainDisplayedTeacherIds(Builder $query, array $teacherIds): void
    {
        $lrTable = (new LearningRecord())->getTable();
        $placeholders = implode(', ', array_fill(0, count($teacherIds), '?'));
        // The latest scheduled substitute for this occurrence wins, as in
        // SubstituteScheduleService::resolveSubstituteUserId().
        // TD-076 flag on: the stamped live row outranks an older unstamped chain row (flag off: plain MAX(id)).
        $stampedFirst = \App\Services\SubstituteScheduleService::anyCampusOn() ? '(s.original_schedule_date IS NOT NULL) DESC, ' : '';
        $substituteSql = "(SELECT NULLIF(s.teacher_id, 0) FROM schedules AS s
            WHERE s.student_course_id = {$lrTable}.StudentClassID
              AND DATE(s.schedule_date) = DATE({$lrTable}.SessionDate)
              AND (NULLIF(TRIM({$lrTable}.StartTime), '') IS NULL
                   OR SUBSTRING(s.start_time, 1, 5) = SUBSTRING({$lrTable}.StartTime, 1, 5))
              AND s.status = 'scheduled' AND s.original_schedule_id IS NOT NULL
            ORDER BY {$stampedFirst}s.id DESC LIMIT 1)";

        $query->where(function ($scope) use ($lrTable, $placeholders, $substituteSql, $teacherIds) {
            $scope->whereRaw("{$substituteSql} IN ({$placeholders})", $teacherIds)
                ->orWhere(function ($withoutSubstitute) use ($lrTable, $placeholders, $substituteSql, $teacherIds) {
                    $withoutSubstitute->whereRaw("{$substituteSql} IS NULL")
                        ->where(function ($owner) use ($lrTable, $placeholders, $teacherIds) {
                            $owner->where(function ($historical) use ($lrTable, $teacherIds) {
                                $historical->whereIn("{$lrTable}.TeacherID", $teacherIds);
                                LearningRecordMutableOwnership::constrainWhereTeacherIdIsHistoricalOwner($historical, $lrTable);
                            })->orWhere(function ($mutable) use ($lrTable, $placeholders, $teacherIds) {
                                $mutable->whereExists(function ($sc) use ($lrTable, $placeholders, $teacherIds) {
                                    $sc->select(DB::raw(1))->from('StudentClass as sc')
                                        ->whereColumn('sc.ID', "{$lrTable}.StudentClassID")
                                        ->whereRaw("sc.TeacherID IN ({$placeholders})", $teacherIds);
                                });
                                LearningRecordMutableOwnership::constrainWhereTeacherIdIsMutableOwner($mutable, $lrTable);
                            })->orWhere(function ($missingStamp) use ($lrTable, $placeholders, $teacherIds) {
                                $missingStamp->where(function ($stamp) use ($lrTable) {
                                    $stamp->whereNull("{$lrTable}.TeacherID")
                                        ->orWhere("{$lrTable}.TeacherID", 0);
                                })->whereExists(function ($sc) use ($lrTable, $placeholders, $teacherIds) {
                                    $sc->select(DB::raw(1))->from('StudentClass as sc')
                                        ->whereColumn('sc.ID', "{$lrTable}.StudentClassID")
                                        ->whereRaw("sc.TeacherID IN ({$placeholders})", $teacherIds);
                                });
                            });
                        });
                });
        });
    }

    private function campusIdForLearningRecord(LearningRecord $learningRecord): int
    {
        $studentClassId = (int) ($learningRecord->StudentClassID ?? 0);
        if ($studentClassId <= 0) {
            return 0;
        }
        $studentId = (int) (DB::table('StudentClass')->where('ID', $studentClassId)->value('StudentID') ?? 0);
        if ($studentId <= 0) {
            return 0;
        }

        return (int) (DB::table('Student')->where('id', $studentId)->value('CampusID') ?? 0);
    }

    /**
     * Review actions (approve, reject, roll back, delete, backfill) stay within the caller's campuses, like update()
     * and updateTeacher(); super_admin sees all. Fails closed when the record has no campus.
     */
    private function campusRefusal(Request $request, int $campusId): ?\Illuminate\Http\JsonResponse
    {
        if ($request->attributes->get('auth_role') === 'super_admin') {
            return null;
        }
        $allowed = $campusId > 0 && in_array($campusId, array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])), true);

        return $allowed ? null : response()->json(['message' => 'Forbidden'], 403);
    }

    /** Batch review: the whole batch is refused when any requested record is outside the caller's campuses. */
    private function batchCampusRefusal(Request $request, array $ids): ?\Illuminate\Http\JsonResponse
    {
        if ($request->attributes->get('auth_role') === 'super_admin') {
            return null;
        }
        $campuses = DB::table('LearningRecord as lr')
            ->leftJoin('StudentClass as sc', 'sc.ID', '=', 'lr.StudentClassID')
            ->leftJoin('Student as st', 'st.id', '=', 'sc.StudentID')
            ->whereIn('lr.id', array_map('intval', $ids))
            ->pluck('st.CampusID');
        foreach ($campuses as $campusId) {
            if ($refusal = $this->campusRefusal($request, (int) ($campusId ?? 0))) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * The reviewer recorded on a review action (ApprovedBy, CreatedByUserID, the approval sign-in and ledger actor)
     * is the server-verified login (Founder 2026-10-22). The client-sent DirectorID is still accepted for older
     * clients but never read: it let a caller record another user as the approver.
     */
    private function reviewerUserId(Request $request): ?int
    {
        $id = (int) ($request->attributes->get('auth_user')->id ?? 0);

        return $id > 0 ? $id : null;
    }

    /** 需修改 的說明就是主任評語：寫一次，老師在同一個地方看到（Founder 2026-12-04）。 */
    private function noteToTeacher(LearningRecord $record, ?int $reviewerId, string $note): void
    {
        $note = trim($note);
        if ($note !== '' && $reviewerId) {
            LearningRecordTeacherComment::saveFor($record, $reviewerId, $note);
        }
    }

    /**
     * Bug #495 / in-app #125：cascade-void 復原 helper。
     *
     * 條件已在呼叫端經 LearningRecordResurrectionPolicy::isEligibleForResurrect() 確認。
     * 此處只負責 in-place 更新欄位，保留 LR id 與審計時間戳。
     */
    private function resurrectVoidedLearningRecord(
        LearningRecord $voided,
        StudentClass $studentClass,
        ClassSession $classSession,
        array $data
    ): LearningRecord {
        $authUser = request()->attributes->get('auth_user');
        $content = $data['Content'] ?? ($data['Progress'] ?? '') ?: '（評量表）';
        $sessionDate = $this->normalizeDateValue($classSession->SessionDate) ?? ($data['SessionDate'] ?? null);
        $startTime = $this->normalizeTimeValue($classSession->StartTime) ?? ($data['StartTime'] ?? null);
        $endTime = $this->normalizeTimeValue($classSession->EndTime) ?? ($data['EndTime'] ?? null);

        $lrTeacherId = SubstituteScheduleService::effectiveInstructorUserId(
            (int) $studentClass->ID,
            $classSession->SessionDate,
            (int) ($studentClass->TeacherID ?? 0),
            $classSession->StartTime
        );
        if ($lrTeacherId <= 0) {
            $lrTeacherId = (int) ($data['TeacherID'] ?? $voided->TeacherID ?? 0);
        }

        $voided->fill([
            'StudentClassID' => $studentClass->ID,
            'TeacherID' => $lrTeacherId,
            'CreatedByUserID' => $authUser ? (int) $authUser->id : $voided->CreatedByUserID,
            'Content' => $content,
            'AttachmentUrl' => $data['AttachmentUrl'] ?? null,
            'Subject' => $data['Subject'] ?? $voided->Subject,
            'SessionDate' => $sessionDate,
            'StartTime' => $startTime,
            'EndTime' => $endTime,
            'HomeworkStatus' => $data['HomeworkStatus'] ?? null,
            'QuizScore' => $data['QuizScore'] ?? null,
            'Progress' => $data['Progress'] ?? null,
            'NextHomework' => $data['NextHomework'] ?? null,
            'NextWeekTestScope' => $data['NextWeekTestScope'] ?? null,
            'Performance' => $data['Performance'] ?? null,
            'Comment' => $data['Comment'] ?? null,
            'Status' => 'pending',
            'VoidedAt' => null,
            'VoidedByUserID' => null,
            'VoidReason' => null,
            'ApprovedBy' => null,
            'ApprovedAt' => null,
            'ReviewNote' => null,
            'SessionDeducted' => false,
        ]);
        $voided->fill(collect([...LearningRecord::LOOP_FIELDS, ...LearningRecord::CHECK_LINK_FIELDS])
            ->mapWithKeys(fn ($f) => [$f => $data[$f] ?? null])->all());
        $voided->save();

        return $voided;
    }

    private function hydrateRecordForResponse(LearningRecord $record): LearningRecord
    {
        $record->loadMissing('studentClass.student');
        $record->student_name = $record->studentClass->student->name ?? '—';
        $record->student_id = $record->studentClass->student->id ?? null;
        // The legacy column defaults to 0 and is not maintained by save paths.
        // Both response aliases must describe the authoritative course student.
        // This hydration runs after persistence; it does not repair stored rows.
        $record->setAttribute('StudentID', $record->student_id);
        $subjectId = $record->studentClass->SubjectID ?? null;
        $subjectName = $subjectId
            ? DB::table('Subject')->where('id', $subjectId)->value('Subject_Name')
            : null;
        $record->student_class_label = $subjectName ?? $record->Subject;
        $effTid = $this->resolveEffectiveInstructorUserId($record);
        $record->effective_teacher_id = $effTid;
        $record->teacher_name = TeacherProfileDirectory::nameFor((int) $effTid, '未指派');
        $comment = LearningRecordTeacherComment::where('learning_record_id', $record->id)->first();
        $record->setAttribute('author_snapshot_count', DB::table('learning_record_author_snapshots')->where('learning_record_id', $record->id)->where('new_teacher_id', '>', 0)->count());
        $record->teacher_comment = $comment ? $this->formatTeacherCommentForRecord($comment, [
            (int) $comment->author_user_id => DB::table('User')->where('id', $comment->author_user_id)->value('Name'),
        ]) : null;
        return $record;
    }

    public function index(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        if ($request->boolean('for_conflict_lookup') && $request->filled('class_session_id')) {
            return $this->learningRecordsForClassSessionConflictLookup($request, $role, $campusIds);
        }

        $query = LearningRecord::active()->withCount(['authorSnapshots as author_snapshot_count' => fn ($q) => $q->where('new_teacher_id', '>', 0)]); // #3824: UI note only, never the content; TD-074 edit history (new_teacher_id=0) excluded

        if ($role === 'teacher') {
            $teacherId = $request->attributes->get('auth_teacher_id');
            if (!$teacherId) {
                return response()->json(['message' => 'Teacher not linked'], 403);
            }
            $this->applyTeacherScopedLearningRecordConstraint($query, (int) $teacherId);
            $query->excludeCancelledClassSessionForTeacherList();
        }

        if ($role !== 'teacher' && ($request->filled('branch_id') || $request->filled('campus_id'))) {
            $requestedCampus = (int) ($request->input('branch_id') ?? $request->input('campus_id'));
            if ($role !== 'super_admin' && !empty($campusIds) && !in_array($requestedCampus, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden: branch not accessible'], 403);
            }
            if ($requestedCampus > 0) {
                $campusIds = [$requestedCampus];
            }
        }

        $fillRateAttendance = in_array($role, ['director', 'super_admin'], true) && $request->boolean('fill_rate_attendance');
        if ($fillRateAttendance) {
            // The director card counts the latest active evaluation of each attended lesson.
            $query->whereHas('classSession', fn ($session) => $session
                ->whereIn(DB::raw('LOWER(Status)'), AttendanceStatus::requiresLogSessionStatuses()))
                ->whereNotExists(fn ($newer) => $newer->selectRaw('1')->from('LearningRecord as newer')
                    ->whereColumn('newer.ClassSessionID', 'LearningRecord.ClassSessionID')
                    ->whereColumn('newer.id', '>', 'LearningRecord.id')->whereNull('newer.VoidedAt'));
        }
        if ($request->filled('student_class_ids')) {
            $scIds = array_filter(array_map('intval', explode(',', $request->input('student_class_ids'))));
            if (!empty($scIds)) {
                $query->whereIn('StudentClassID', $scIds);
            }
        }
        // The campus scope applies with or without a course filter: student_class_ids narrows it, never widens it.
        if (!empty($campusIds) && $role !== 'teacher') {
            $studentIds = Student::whereIn('CampusID', $campusIds)->pluck('id');
            $classIds = StudentClass::whereIn('StudentID', $studentIds)->pluck('ID');
            if ($classIds->isNotEmpty()) {
                $query->whereIn('StudentClassID', $classIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($request->filled('status')) {
            $statusInput = $request->input('status');
            if (is_string($statusInput) && strpos($statusInput, ',') !== false) {
                $statuses = array_map('trim', explode(',', $statusInput));
                $statuses = array_filter($statuses, fn ($s) => $s !== '');
                if (!empty($statuses)) {
                    $query->whereIn('Status', $statuses);
                }
            } else {
                $query->where('Status', $statusInput);
            }
        }

        // Optional: only records that carry parent feedback (#138/#139).
        // The director "家長回饋待看" CTA needs the records WITH feedback regardless of the
        // default 90-day window or pagination page — counts/lists are otherwise derived from a
        // single client page and silently hide older feedback. `feedback=unread` narrows to the
        // viewer's unread state; `feedback=has` returns any record that has parent feedback;
        // `feedback=awaiting_reply` is authoritative awaiting_staff_reply (PRD 2026-07-28).
        if ($request->filled('feedback')) {
            $fbMode = (string) $request->input('feedback');
            if (in_array($fbMode, ['has', 'unread', 'awaiting_reply'], true)) {
                $lrTbl = (new LearningRecord())->getTable();
                if ($fbMode === 'awaiting_reply') {
                    app(\App\Services\ParentFeedbackAwaitingService::class)
                        ->constrainLearningRecordsAwaitingReply($query, "{$lrTbl}.id");
                } else {
                    $query->whereExists(function ($sub) use ($lrTbl, $fbMode, $role) {
                        $sub->select(DB::raw(1))
                            ->from('learning_record_feedbacks as lrf')
                            ->whereIn('lrf.id', LearningRecordFeedbackScope::feedbackIds())
                            ->whereColumn('lrf.learning_record_id', "{$lrTbl}.id");
                        if ($fbMode === 'unread') {
                            $col = $role === 'teacher'
                                ? 'lrf.last_read_by_teacher_at'
                                : 'lrf.last_read_by_director_at';
                            $sub->where(function ($q) use ($col) {
                                $q->whereNull($col)
                                    ->orWhereColumn($col, '<', 'lrf.updated_at');
                            });
                        }
                    });
                }
            }
        }

        if ($request->filled('teacher_id')) {
            $filterTid = (int) $request->input('teacher_id');
            $lrTable = (new LearningRecord())->getTable();
            $query->where(function ($q) use ($filterTid, $lrTable) {
                $q->where(function ($histTid) use ($filterTid, $lrTable) {
                    $histTid->where('TeacherID', $filterTid);
                    LearningRecordMutableOwnership::constrainWhereTeacherIdIsHistoricalOwner($histTid, $lrTable);
                })
                    ->orWhereExists(function ($sub) use ($filterTid, $lrTable) {
                        $sub->select(DB::raw(1))
                            ->from('ClassSession as cs')
                            ->join('schedules as s', function ($join) use ($filterTid) {
                                $join->on('s.student_course_id', '=', 'cs.StudentClassID')
                                    ->whereRaw('DATE(s.schedule_date) = DATE(cs.SessionDate)')
                                    ->whereRaw('SUBSTRING(s.start_time, 1, 5) = SUBSTRING(cs.StartTime, 1, 5)')
                                    ->where('s.status', '=', 'scheduled')
                                    ->whereNotNull('s.original_schedule_id')
                                    ->where('s.teacher_id', '=', $filterTid);
                            })
                            ->whereColumn('cs.id', "{$lrTable}.ClassSessionID");
                    })
                    // #314: mutable unperformed work follows live contract teacher even
                    // when LR.TeacherID is a stale stamp.
                    ->orWhere(function ($mutable) use ($filterTid, $lrTable) {
                        $mutable->whereExists(function ($scSub) use ($filterTid, $lrTable) {
                            $scSub->select(DB::raw(1))
                                ->from('StudentClass as sc')
                                ->whereColumn('sc.ID', "{$lrTable}.StudentClassID")
                                ->where('sc.TeacherID', '=', $filterTid);
                        });
                        LearningRecordMutableOwnership::constrainWhereTeacherIdIsMutableOwner($mutable, $lrTable);
                    });
            });
        }

        if ($request->filled('teacher_name')) {
            $name = Utf8mb3SearchSanitizer::forLike((string) $request->input('teacher_name'));
            $matchingTeacherIds = $name === '' ? collect() : DB::table('User')
                ->where('Name', 'like', '%' . $name . '%')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values();
            if ($matchingTeacherIds->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                $this->constrainDisplayedTeacherIds($query, $matchingTeacherIds->all());
            }
        }

        if ($request->filled('student_class_id')) {
            $query->where('StudentClassID', $request->input('student_class_id'));
        }

        if ($request->has('student_id')) {
            $student = $request->validate(['student_id' => ['required', 'integer', 'min:1']]);
            $query->whereIn('StudentClassID', StudentClass::query()->select('ID')->where('StudentID', $student['student_id']));
        }

        if ($request->filled('student_name')) {
            $nameQ = Utf8mb3SearchSanitizer::forLike((string) $request->input('student_name'));
            if ($nameQ === '') {
                $query->whereRaw('1 = 0');
            } else {
                $matchingStudentIds = Student::where('name', 'like', "%{$nameQ}%")->pluck('id');
                $matchingClassIds = StudentClass::whereIn('StudentID', $matchingStudentIds)->pluck('ID');
                if ($matchingClassIds->isNotEmpty()) {
                    $query->whereIn('StudentClassID', $matchingClassIds);
                } else {
                    $query->whereRaw('1 = 0');
                }
            }
        }

        if ($request->filled('start_date')) {
            $query->where('SessionDate', '>=', $request->input('start_date'));
        }
        if ($request->filled('end_date')) {
            $query->where('SessionDate', '<=', $request->input('end_date'));
        }

        // Optional: only return records whose class session has already ended.
        // Useful when the product explicitly wants "post-class" slices.
        if ($request->boolean('only_due', false)) {
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $query->whereRaw("CONCAT(SessionDate, ' ', COALESCE(EndTime, '23:59:59')) <= ?", [$now]);
        }

        // Optional: session start time has passed (director dashboard "待審" 自開課起可見).
        if ($request->boolean('only_started', false)) {
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $query->whereRaw("CONCAT(SessionDate, ' ', COALESCE(StartTime, '00:00:00')) <= ?", [$now]);
        }

        $query->excludePausedCoursePendingReview(includeFillRateLessons: $fillRateAttendance);
        $query->excludeLeaveSessionPendingReview();

        // Optional: per-status totals over the full filtered scope (#139/#595). The eval page
        // derives its review-tab badges from a single client page, so the counts never matched the
        // director dashboard (server-side total). When `with_status_counts=1` (and no status filter),
        // return authoritative per-status counts so badges become a single source of truth.
        $statusCounts = null;
        if ($request->boolean('with_status_counts') && !$request->filled('status')) {
            $statusCounts = (clone $query)
                ->select('Status', DB::raw('COUNT(*) as aggregate'))
                ->groupBy('Status')
                ->pluck('aggregate', 'Status');
        }

        $defaultPerPage = config('perfflags.learning_records_default_per_page', 50);
        $maxPerPage = config('perfflags.learning_records_max_per_page', 200);
        $perPage = max(1, min((int) $request->input('per_page', $defaultPerPage), $maxPerPage));

        // Keyset (cursor) pagination branch: when `before_id` is supplied the caller is walking the
        // dataset backwards using a stable anchor (the smallest `id` seen so far). This avoids
        // the OFFSET "sliding window" problem when rows are inserted between calls
        // (see Slack Engineering: "Evolving API Pagination at Slack"). When this branch is taken
        // the `page` parameter is completely ignored — the two pagination modes never share state.
        //
        // Ordering is `id DESC` (not SessionDate DESC) because the anchor lives on `id` alone.
        // Using SessionDate as primary sort would break keyset semantics for back-dated rows
        // (e.g. director backdoor-creating an old record gets a new id with an old SessionDate),
        // where `min(id)` of a page would leave gaps. Callers (frontend loadAllRecords) re-sort
        // the merged set client-side by SessionDate, so API-side ordering has no UX impact.
        if ($request->filled('before_id')) {
            $beforeId = (int) $request->input('before_id');
            if ($beforeId > 0) {
                $query->where('id', '<', $beforeId);
            }

            $rows = $query->with('studentClass.student')
                ->orderBy('id', 'desc')
                ->limit($perPage + 1)
                ->get();

            $hasMore = $rows->count() > $perPage;
            if ($hasMore) $rows->pop();
            $this->decorateRecords($rows);

            $minId = $rows->isNotEmpty() ? (int) $rows->min('id') : null;
            return response()->json([
                'data'          => $rows->values(),
                'per_page'      => $perPage,
                'pagination'    => 'keyset',
                'before_id'     => $beforeId,
                'next_before_id' => $minId,
                'has_more'      => $hasMore,
            ]);
        }

        // Legacy OFFSET pagination path (used by the standard "load next page" flow).
        $records = $query->with('studentClass.student')
            ->orderBy('SessionDate', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($perPage);

        $collection = $records->getCollection();
        $this->decorateRecords($collection);

        if ($statusCounts !== null) {
            $payload = $records->toArray();
            $payload['status_counts'] = $statusCounts;

            return response()->json($payload);
        }

        return response()->json($records);
    }

    /**
     * Non-voided records of one course, in the scope 上一堂摘要 has always used: a teacher sees what the learning-record
     * list shows them, other staff their campuses. Null when a teacher account is not linked.
     *
     * @return Builder<LearningRecord>|null
     */
    private function courseRecordsVisibleTo(Request $request, int $studentClassId): ?Builder
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : (array) $request->attributes->get('auth_campus_ids', []);
        $query = LearningRecord::active()->where('StudentClassID', $studentClassId);
        if ($role === 'teacher') {
            $teacherId = (int) $request->attributes->get('auth_teacher_id', 0);
            if ($teacherId <= 0) {
                return null;
            }
            $this->applyTeacherScopedLearningRecordConstraint($query, $teacherId);
            $query->excludeCancelledClassSessionForTeacherList();
        } elseif ($role !== 'super_admin' && !empty($campusIds)) {
            $query->whereHas('studentClass.student', fn ($q) => $q->whereIn('CampusID', $campusIds));
        }

        return $query;
    }

    /**
     * #6094: a CheckResult names the record whose NextCheck it grades (check_of_record_id): a non-voided record of
     * the same course, not on a cancelled lesson, earlier than this lesson (date, then start time), visible to the saver.
     * The graded check text and that lesson's remedy are copied (CheckedText / CheckedRemedy), so a later edit of the
     * earlier record never changes what this result proved. Re-saving the same pair keeps the copy. No result, no link.
     * Throws a 422 ValidationException, so a caller's transaction rolls back (e.g. a session store() just created).
     *
     * @return array{CheckResult: ?string, CheckOfRecordID: ?int, CheckedText: ?string, CheckedRemedy: ?string}
     */
    private function checkResultLink(Request $request, array $data, int $studentClassId, $sessionDate, $startTime, ?LearningRecord $self = null): array
    {
        $result = $data['CheckResult'] ?? null;
        if ($result === null) {
            return ['CheckResult' => null, 'CheckOfRecordID' => null, 'CheckedText' => null, 'CheckedRemedy' => null];
        }
        $targetId = (int) ($data['check_of_record_id'] ?? 0);
        $sent = trim((string) ($data['check_text'] ?? ''));
        $samePair = $self !== null && (int) ($self->CheckOfRecordID ?? 0) === $targetId && trim((string) $self->CheckedText) !== '';
        // An unchanged saved grade stays as it is, even if a lesson was moved since (an unrelated edit must not 422).
        if ($samePair && $self->CheckResult === $result && ($sent === '' || $sent === trim((string) $self->CheckedText))) {
            return ['CheckResult' => (string) $result, 'CheckOfRecordID' => $targetId, 'CheckedText' => $self->CheckedText, 'CheckedRemedy' => $self->CheckedRemedy];
        }
        $date = $this->normalizeDateValue($sessionDate);
        $time = substr((string) ($this->normalizeTimeValue($startTime) ?? ''), 0, 5);
        $query = $targetId > 0 && $date !== null ? $this->courseRecordsVisibleTo($request, $studentClassId) : null;
        /** @var LearningRecord|null $target */
        $target = $query?->excludeCancelledClassSessionForTeacherList()->whereKey($targetId)->where('id', '!=', (int) ($self->id ?? 0))
            ->where(fn ($q) => $q->whereDate('SessionDate', '<', $date)
                ->orWhere(fn ($same) => $same->whereDate('SessionDate', '=', $date)
                    ->whereRaw("SUBSTRING(COALESCE(StartTime, ''), 1, 5) < ?", [$time])))
            ->first();
        $text = $samePair ? (string) $self->CheckedText : trim((string) ($target->NextCheck ?? ''));
        if ($target === null || $text === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'check_of_record_id' => ['找不到這次驗收對應的上一堂紀錄，請重新開啟評量表再選一次。'],
            ]);
        }
        // The teacher graded the text the form showed (check_text); if what would be saved differs, grade again.
        // A re-save of the same pair may omit it; when sent it must match the saved copy too (two editors racing).
        if ((!$samePair || $sent !== '') && $sent !== $text) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'check_text' => ['上一堂的驗收內容剛被修改，請重新開啟評量表再選一次。'],
            ]);
        }

        return [
            'CheckResult' => (string) $result, 'CheckOfRecordID' => $targetId, 'CheckedText' => $text,
            'CheckedRemedy' => $samePair ? $self->CheckedRemedy : (trim((string) ($target->Remedy ?? '')) ?: null),
        ];
    }

    public function latestApprovedSummary(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'student_class_id' => 'required|integer|min:1',
            'session_date' => 'nullable|date',
            'exclude_id' => 'nullable|integer|min:1',
            'start_time' => ['nullable', 'string', 'regex:/^\d{1,2}:\d{2}/'],
        ]);

        $base = $this->courseRecordsVisibleTo($request, (int) $data['student_class_id']);
        if ($base === null) {
            return response()->json(['message' => 'Teacher not linked'], 403);
        }
        if (!empty($data['exclude_id'])) {
            $base->where('id', '!=', (int) $data['exclude_id']);
        }
        $query = (clone $base)->where('Status', 'approved');
        if (!empty($data['session_date'])) {
            $query->whereDate('SessionDate', '<=', $data['session_date']);
        }

        // TrueFit V1 (#4970): the previous lesson of this course (any status, not on a cancelled lesson) and the check
        // it set: an earlier date, or the same day with an earlier start time (the save check's rule).
        $earlier = (clone $base)->excludeCancelledClassSessionForTeacherList();
        if (!empty($data['session_date'])) {
            $date = $data['session_date'];
            $start = !empty($data['start_time']) ? substr((string) $this->normalizeTimeValue($data['start_time']), 0, 5) : '';
            $earlier->where(fn ($q) => $q->whereDate('SessionDate', '<', $date)
                ->when($start !== '', fn ($w) => $w->orWhere(fn ($same) => $same->whereDate('SessionDate', '=', $date)
                    ->whereRaw("SUBSTRING(COALESCE(StartTime, ''), 1, 5) < ?", [$start]))));
        }
        // #6094: a record that already graded a check keeps showing it (with the text it graded) while that record
        // still qualifies; otherwise the nearest previous check is offered and the editor asks for a new grade.
        /** @var LearningRecord|null $editing */
        $editing = !empty($data['exclude_id']) ? $this->courseRecordsVisibleTo($request, (int) $data['student_class_id'])
            ?->whereKey((int) $data['exclude_id'])->first(['id', 'CheckOfRecordID', 'CheckedText']) : null;
        $linkedId = (int) ($editing->CheckOfRecordID ?? 0);
        $latest = fn ($q) => $q->orderBy('SessionDate', 'desc')->orderBy('StartTime', 'desc')->orderBy('id', 'desc')->first();
        /** @var LearningRecord|null $previous */
        $previous = ($linkedId > 0 ? (clone $earlier)->whereKey($linkedId)->first() : null) ?? $latest($earlier);
        $linkedText = $previous && (int) $previous->id === $linkedId ? trim((string) ($editing->CheckedText ?? '')) : '';
        $previousCheck = $previous ? [
            'id' => (int) $previous->id,
            'session_date' => $previous->SessionDate ? Carbon::parse($previous->SessionDate)->toDateString() : null,
            'next_check' => $linkedText !== '' ? $linkedText : (string) ($previous->NextCheck ?? ''),
        ] : null;

        /** @var LearningRecord|null $record */
        $record = $query
            ->with('studentClass.student')
            ->orderBy('SessionDate', 'desc')
            ->orderBy('id', 'desc')
            ->first();

        if (!$record) {
            return response()->json(['summary' => null, 'previous_check' => $previousCheck]);
        }

        $subjectId = $record->studentClass->SubjectID ?? null;
        $subjectName = $subjectId
            ? DB::table('Subject')->where('id', $subjectId)->value('Subject_Name')
            : null;
        $regularTeacherId = (int) ($record->studentClass->TeacherID ?? 0);
        $effectiveTeacherId = $this->resolveEffectiveInstructorUserId($record);
        $teacherName = TeacherProfileDirectory::nameFor((int) $effectiveTeacherId, '未指派');

        return response()->json([
            'summary' => [
                'id' => (int) $record->id,
                'student_class_id' => (int) $record->StudentClassID,
                'session_date' => $record->SessionDate ? Carbon::parse($record->SessionDate)->toDateString() : null,
                'effective_teacher_id' => $effectiveTeacherId,
                'teacher_name' => $teacherName,
                'is_substitute' => $regularTeacherId > 0 && $effectiveTeacherId > 0 && $regularTeacherId !== $effectiveTeacherId,
                'subject' => $subjectName ?? $record->Subject,
                'homework_status' => (string) ($record->HomeworkStatus ?? ''),
                'quiz_score' => (string) ($record->QuizScore ?? ''),
                'progress' => (string) ($record->Progress ?? ''),
                'next_homework' => (string) ($record->NextHomework ?? ''),
                'next_week_test_scope' => (string) ($record->NextWeekTestScope ?? ''),
                'comment' => (string) ($record->Comment ?? ''),
            ],
            'previous_check' => $previousCheck,
        ]);
    }

    /**
     * 供前端 409 後精準拉取「該堂次」評量（含作廢列），不受分頁／active 清單限制。
     */
    private function learningRecordsForClassSessionConflictLookup(Request $request, string $role, array $campusIds): \Illuminate\Http\JsonResponse
    {
        $csid = (int) $request->input('class_session_id');
        if ($csid <= 0) {
            return response()->json(['message' => 'Invalid class_session_id'], 422);
        }

        $query = LearningRecord::query()->where('ClassSessionID', $csid);

        if ($role === 'teacher') {
            $teacherId = (int) ($request->attributes->get('auth_teacher_id') ?? 0);
            if ($teacherId <= 0) {
                return response()->json(['message' => 'Teacher not linked'], 403);
            }
            $this->applyTeacherScopedLearningRecordConstraint($query, $teacherId);
        } elseif ($role === 'super_admin') {
            // no extra campus filter
        } elseif (!empty($campusIds)) {
            $query->whereHas('studentClass.student', function ($q) use ($campusIds) {
                $q->whereIn('CampusID', $campusIds);
            });
        } else {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $rows = $query->with('studentClass.student')->orderBy('id', 'desc')->limit(5)->get();
        $this->decorateRecords($rows);

        return response()->json([
            'data' => $rows->values(),
            'pagination' => 'conflict_lookup',
            'for_conflict_lookup' => true,
        ]);
    }

    /**
     * 老師儀表板角標：pending／需修改評量數 + 今日堂次尚未建立評量筆數（與前端教學工作台加總規則一致）。
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function teacherPendingBadgeSummary(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        if ($role === 'super_admin') {
            return response()->json([
                'pending_learning_records'         => 0,
                'today_sessions_without_record' => 0,
                'total'                           => 0,
            ]);
        }
        if ($role !== 'teacher') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');
        if ($teacherId <= 0) {
            return response()->json(['message' => 'Teacher not linked'], 403);
        }

        $branchId = (int) $request->input('branch_id', 0);
        $campusIds = $request->attributes->get('auth_campus_ids', []);
        if ($branchId > 0 && !empty($campusIds) && !in_array($branchId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden: branch not accessible'], 403);
        }

        $lrQuery = LearningRecord::active();
        $this->applyTeacherScopedLearningRecordConstraint($lrQuery, $teacherId);
        $lrQuery->whereIn('Status', ['pending', 'changes_requested']);
        $lrQuery->excludePausedCoursePendingReview();
        $lrQuery->excludeLeaveSessionPendingReview();
        $lrQuery->excludeCancelledClassSessionForTeacherList();
        if ($branchId > 0) {
            $lrQuery->whereHas('studentClass.student', fn ($stu) => $stu->where('CampusID', $branchId));
        }
        $pendingLr = (int) $lrQuery->count();
        $changesRequestedLr = (int) (clone $lrQuery)->where('Status', 'changes_requested')->count();

        $today = Carbon::today()->toDateString();
        $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY)->toDateString();
        $lrSubSql = '(SELECT lr_inner.* FROM `LearningRecord` lr_inner INNER JOIN (SELECT ClassSessionID, MAX(id) AS max_id FROM `LearningRecord` WHERE VoidedAt IS NULL GROUP BY ClassSessionID) lr_latest ON lr_inner.id = lr_latest.max_id)';

        $missingSessionBase = function () use ($teacherId, $branchId, $lrSubSql) {
            $query = DB::table('ClassSession as cs')
                ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
                ->join('Student as s', 's.id', '=', 'sc.StudentID')
                // #1185: TD-058 derived-table pattern (see #985 / ClassSessionController::index)
                // replaces the per-row correlated MAX(sub2.id) subquery — latest substitute
                // schedule per (student_course_id, schedule_date, start-time) resolved once.
                ->leftJoin(DB::raw(\App\Services\SubstituteScheduleService::substituteScheduleDerivedSql('', false) . ' as sub_sched'), function ($join) {
                    $join->on('sub_sched.student_course_id', '=', 'sc.ID')
                        ->whereRaw('DATE(sub_sched.schedule_date) = DATE(cs.SessionDate)')
                        ->whereRaw('SUBSTRING(sub_sched.start_time, 1, 5) = SUBSTRING(cs.StartTime, 1, 5)');
                })
                ->leftJoin(DB::raw($lrSubSql . ' AS lr'), 'lr.ClassSessionID', '=', 'cs.id')
                ->where(function ($outer) use ($teacherId) {
                    $outer->where(function ($inner) use ($teacherId) {
                        $inner->whereNull('sub_sched.teacher_id')
                            ->where('sc.TeacherID', $teacherId);
                    })->orWhere('sub_sched.teacher_id', $teacherId);
                })
                ->whereNull('lr.id');

            if ($branchId > 0) {
                $query->where('s.CampusID', $branchId);
            }

            return $query;
        };

        $missingToday = (int) $missingSessionBase()
            ->whereDate('cs.SessionDate', '=', $today)
            ->whereRaw('LOWER(cs.Status) IN ("scheduled","attended")')
            ->distinct()
            ->count(DB::raw('cs.id'));

        $pastWeekMissing = 0;
        if ($weekStart < $today) {
            $pastWeekMissing = (int) $missingSessionBase()
                ->whereBetween('cs.SessionDate', [$weekStart, Carbon::today()->subDay()->toDateString()])
                ->whereRaw('LOWER(cs.Status) IN ("attended","late")')
                ->distinct()
                ->count(DB::raw('cs.id'));
        }

        $total = $pendingLr + $missingToday + $pastWeekMissing;

        return response()->json([
            'pending_learning_records'         => $pendingLr,
            'changes_requested_learning_records' => $changesRequestedLr,
            'today_sessions_without_record' => $missingToday,
            'week_attended_sessions_without_record' => $pastWeekMissing,
            'total'                           => $total,
        ]);
    }

    /**
     * 老師個人進度摘要（僅 teacher）：
     * - expected_sessions: 區間內已到班/遲到堂次（含代課歸屬）；
     * - completed_sessions: 上述堂次中 latest LearningRecord.Progress 非空；
     * - by_day: 每日 expected/completed 與完成率；
     * - streak_days: 從結束日往前，連續「當日有 expected 且 100% 完成」天數。
     */
    public function teacherLearningProgressSummary(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        if ($role !== 'teacher') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');
        if ($teacherId <= 0) {
            return response()->json(['message' => 'Teacher not linked'], 403);
        }

        $validated = $request->validate([
            'branch_id' => 'nullable|integer|min:1',
            'days' => 'nullable|integer|min:1|max:31',
        ]);

        $branchId = (int) ($validated['branch_id'] ?? 0);
        $days = (int) ($validated['days'] ?? 7);
        $campusIds = $request->attributes->get('auth_campus_ids', []);
        if ($branchId > 0 && !empty($campusIds) && !in_array($branchId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden: branch not accessible'], 403);
        }

        $end = Carbon::today();
        $start = $end->copy()->subDays($days - 1);

        $rows = $this->buildTeacherSessionProgressRowsQuery($teacherId, $start, $end, $branchId)
            ->select([
                DB::raw('DATE(cs.SessionDate) AS session_date'),
                DB::raw('COUNT(*) AS expected_total'),
                DB::raw('SUM(CASE WHEN lr.id IS NOT NULL AND TRIM(IFNULL(lr.Progress, "")) != "" THEN 1 ELSE 0 END) AS completed_total'),
            ])
            ->groupBy(DB::raw('DATE(cs.SessionDate)'))
            ->orderBy(DB::raw('DATE(cs.SessionDate)'))
            ->get();

        $dailyMap = [];
        foreach ($rows as $row) {
            $date = (string) ($row->session_date ?? '');
            if ($date === '') {
                continue;
            }
            $expected = (int) ($row->expected_total ?? 0);
            $completed = (int) ($row->completed_total ?? 0);
            $dailyMap[$date] = [
                'date' => $date,
                'expected_sessions' => $expected,
                'completed_sessions' => $completed,
                'completion_rate_pct' => $expected > 0 ? (int) round(100 * $completed / $expected) : 0,
            ];
        }

        $byDay = [];
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            $date = $cursor->toDateString();
            $byDay[] = $dailyMap[$date] ?? [
                'date' => $date,
                'expected_sessions' => 0,
                'completed_sessions' => 0,
                'completion_rate_pct' => 0,
            ];
            $cursor->addDay();
        }

        $expectedTotal = (int) collect($byDay)->sum('expected_sessions');
        $completedTotal = (int) collect($byDay)->sum('completed_sessions');
        $completionRate = $expectedTotal > 0 ? (int) round(100 * $completedTotal / $expectedTotal) : 0;

        $today = $end->toDateString();
        $todayRow = collect($byDay)->firstWhere('date', $today) ?? [
            'expected_sessions' => 0,
            'completed_sessions' => 0,
            'completion_rate_pct' => 0,
        ];

        $streakDays = 0;
        for ($i = count($byDay) - 1; $i >= 0; $i--) {
            $d = $byDay[$i];
            $expected = (int) $d['expected_sessions'];
            $completed = (int) $d['completed_sessions'];
            if ($expected <= 0 || $completed < $expected) {
                break;
            }
            $streakDays++;
        }

        return response()->json([
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'days' => $days,
            'branch_id' => $branchId > 0 ? $branchId : null,
            'summary' => [
                'expected_sessions' => $expectedTotal,
                'completed_sessions' => $completedTotal,
                'completion_rate_pct' => $completionRate,
                'today_expected_sessions' => (int) ($todayRow['expected_sessions']),
                'today_completed_sessions' => (int) ($todayRow['completed_sessions']),
                'today_completion_rate_pct' => (int) ($todayRow['completion_rate_pct']),
                'streak_days' => $streakDays,
            ],
            'by_day' => $byDay,
        ]);
    }

    private function buildTeacherSessionProgressRowsQuery(
        int $teacherId,
        Carbon $start,
        Carbon $end,
        int $branchId = 0
    ) {
        $lrSubSql = '(SELECT lr_inner.* FROM `LearningRecord` lr_inner INNER JOIN (SELECT ClassSessionID, MAX(id) AS max_id FROM `LearningRecord` WHERE VoidedAt IS NULL GROUP BY ClassSessionID) lr_latest ON lr_inner.id = lr_latest.max_id)';

        $query = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            // #1185: TD-058 derived-table pattern (see #985 / ClassSessionController::index)
            // replaces the per-row correlated MAX(sub2.id) subquery — latest substitute
            // schedule per (student_course_id, schedule_date, start-time) resolved once.
            ->leftJoin(DB::raw(\App\Services\SubstituteScheduleService::substituteScheduleDerivedSql('', false) . ' as sub_sched'), function ($join) {
                $join->on('sub_sched.student_course_id', '=', 'sc.ID')
                    ->whereRaw('DATE(sub_sched.schedule_date) = DATE(cs.SessionDate)')
                    ->whereRaw('SUBSTRING(sub_sched.start_time, 1, 5) = SUBSTRING(cs.StartTime, 1, 5)');
            })
            ->leftJoin(DB::raw($lrSubSql . ' AS lr'), 'lr.ClassSessionID', '=', 'cs.id')
            ->whereBetween(DB::raw('DATE(cs.SessionDate)'), [$start->toDateString(), $end->toDateString()])
            ->whereRaw('LOWER(cs.Status) IN ("attended","late")')
            ->where(function ($outer) use ($teacherId) {
                $outer->where(function ($inner) use ($teacherId) {
                    $inner->whereNull('sub_sched.teacher_id')
                        ->where('sc.TeacherID', $teacherId);
                })->orWhere('sub_sched.teacher_id', $teacherId);
            });

        if ($branchId > 0) {
            $query->where('s.CampusID', $branchId);
        }

        return $query;
    }

    /**
     * 與 GET learning-records 老師視角一致的 OR 範圍（代課可見性）。
     * in-app #314: mutable unperformed LRs follow StudentClass.TeacherID —
     * a stale LR.TeacherID stamp alone must not keep the former teacher in queue.
     */
    public static function applyTeacherScopedLearningRecordConstraint(Builder $query, int $teacherId): void
    {
        // 與 class-sessions 可見性一致：
        // 1) 若該堂存在代課（teacher_id != 正班老師），僅代課老師可見；
        // 2) 無代課時：正班老師可見；歷史 LR 歸屬老師可見；mutable stale stamp 不可見。
        $lrTable = (new LearningRecord())->getTable();
        $query->where(function ($q) use ($teacherId, $lrTable) {
            $q->where(function ($baseScope) use ($teacherId, $lrTable) {
                $baseScope->where(function ($owner) use ($teacherId, $lrTable) {
                    $owner->whereExists(function ($scSub) use ($teacherId, $lrTable) {
                        $scSub->select(DB::raw(1))
                            ->from('StudentClass as sc')
                            ->whereColumn('sc.ID', "{$lrTable}.StudentClassID")
                            ->where('sc.TeacherID', '=', $teacherId);
                    })->orWhere(function ($histOwner) use ($teacherId, $lrTable) {
                        $histOwner->where('TeacherID', $teacherId);
                        LearningRecordMutableOwnership::constrainWhereTeacherIdIsHistoricalOwner($histOwner, $lrTable);
                    });
                })->whereNotExists(function ($sub) use ($lrTable) {
                    $sub->select(DB::raw(1))
                        ->from('ClassSession as cs')
                        ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
                        ->join('schedules as s', function ($join) {
                            $join->on('s.student_course_id', '=', 'cs.StudentClassID')
                                ->whereRaw('DATE(s.schedule_date) = DATE(cs.SessionDate)')
                                ->whereRaw('SUBSTRING(s.start_time, 1, 5) = SUBSTRING(cs.StartTime, 1, 5)')
                                ->where('s.status', '=', 'scheduled')
                                ->whereNotNull('s.original_schedule_id')
                                ->whereColumn('s.teacher_id', '!=', 'sc.TeacherID');
                        })
                        ->whereColumn('cs.id', "{$lrTable}.ClassSessionID");
                });
            })->orWhereExists(function ($sub) use ($teacherId, $lrTable) {
                $sub->select(DB::raw(1))
                    ->from('ClassSession as cs')
                    ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
                    ->join('schedules as s', function ($join) use ($teacherId) {
                        $join->on('s.student_course_id', '=', 'cs.StudentClassID')
                            ->whereRaw('DATE(s.schedule_date) = DATE(cs.SessionDate)')
                            ->whereRaw('SUBSTRING(s.start_time, 1, 5) = SUBSTRING(cs.StartTime, 1, 5)')
                            ->where('s.status', '=', 'scheduled')
                            ->whereNotNull('s.original_schedule_id')
                            ->whereColumn('s.teacher_id', '!=', 'sc.TeacherID')
                            ->where('s.teacher_id', '=', $teacherId);
                    })
                    ->whereColumn('cs.id', "{$lrTable}.ClassSessionID");
            });
        });
    }

    /**
     * Attach derived fields (student_name, subject label, teacher name, session_number) to a
     * collection of LearningRecords in a single pass, avoiding per-record N+1 queries.
     * Shared by the OFFSET and keyset pagination paths.
     */
    private function decorateRecords($collection): void
    {
        if ($collection->isEmpty()) {
            return;
        }

        $collection->loadMissing('studentClass.student');

        $subjectIds = $collection->pluck('studentClass.SubjectID')->filter()->unique()->values();
        $subjectMap = $subjectIds->isNotEmpty()
            ? DB::table('Subject')->whereIn('id', $subjectIds)->pluck('Subject_Name', 'id')
            : collect();

        $teacherIds = $collection->pluck('TeacherID')->filter()->unique()->values();
        $teacherComments = LearningRecordTeacherComment::whereIn('learning_record_id', $collection->pluck('id'))
            ->get()
            ->keyBy('learning_record_id');
        // #5061: one substitute lookup and one ClassSession read for the page, not one of each per record.
        $substitutes = SubstituteScheduleService::substitutesForOccurrences(
            $collection->map(fn ($r) => self::substituteOccurrence($r))->filter()->values()
        );
        $sessionIds = $collection->pluck('ClassSessionID')->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
        $sessions = $sessionIds->isEmpty() ? collect() : ClassSession::query()->whereIn('id', $sessionIds)->get()->keyBy(fn ($s) => (int) $s->id);
        $effTidByRecordId = [];
        foreach ($collection as $r) {
            // #3059: hand the ownership check the comment we already loaded instead of one exists() per record.
            $r->setRelation('teacherComment', $teacherComments->get((int) $r->id));
            $r->setRelation(LearningRecordMutableOwnership::PRELOADED_SESSION, $sessions->get((int) $r->ClassSessionID));
            $effTidByRecordId[(int) $r->id] = $this->resolveEffectiveInstructorUserId($r, $substitutes);
            $r->unsetRelation('teacherComment'); // the response carries the formatted teacher_comment attribute instead
            $r->unsetRelation(LearningRecordMutableOwnership::PRELOADED_SESSION);
        }
        $effectiveIds = collect($effTidByRecordId)->filter(fn ($id) => $id > 0)->values();
        $allNameIds = $teacherIds->merge($effectiveIds)->unique()->values();
        $teacherNameMap = collect();
        if ($allNameIds->isNotEmpty()) {
            $teacherNameMap = collect(TeacherProfileDirectory::names($allNameIds->all()));
        }

        $sessionNumbers = static::batchSessionNumbers($collection);
        $feedbacks = LearningRecordFeedback::whereIn('learning_record_id', $collection->pluck('id'))
            ->whereIn('id', LearningRecordFeedbackScope::feedbackIds())
            ->get()
            ->keyBy('learning_record_id');
        // 批次載入回覆串（避免 N+1），依 feedback_id 分組。
        $repliesByFeedback = \App\Models\LearningRecordFeedbackReply::whereIn('feedback_id', $feedbacks->pluck('id'))
            ->orderBy('id')
            ->get()
            ->groupBy('feedback_id');
        $replyAuthorIds = $repliesByFeedback->flatten(1)->pluck('author_user_id')->filter()->unique()->values();
        $replyAuthorNames = $replyAuthorIds->isNotEmpty()
            ? DB::table('User')->whereIn('id', $replyAuthorIds)->pluck('Name', 'id')->toArray()
            : [];
        $authorIds = $teacherComments->pluck('author_user_id')->filter()->unique()->values();
        $authorNameMap = $authorIds->isNotEmpty()
            ? DB::table('User')->whereIn('id', $authorIds)->pluck('Name', 'id')->toArray()
            : [];

        $collection->transform(function ($record) use ($subjectMap, $teacherNameMap, $sessionNumbers, $feedbacks, $teacherComments, $authorNameMap, $effTidByRecordId, $repliesByFeedback, $replyAuthorNames) {
            $record->student_name = $record->studentClass->student->name ?? '—';
            $record->student_id = $record->studentClass->student->id ?? null;
            $subjectId = $record->studentClass->SubjectID ?? null;
            $record->student_class_label = ($subjectId && isset($subjectMap[$subjectId]))
                ? $subjectMap[$subjectId]
                : $record->Subject;
            $effTid = $effTidByRecordId[(int) $record->id] ?? (int) ($record->TeacherID ?? 0);
            $record->effective_teacher_id = $effTid;
            $record->teacher_name = $teacherNameMap[$effTid] ?? '未指派';
            $record->session_number = $sessionNumbers[(int) $record->id] ?? null;
            $fb = $feedbacks->get((int) $record->id);
            $fbReplies = $fb ? ($repliesByFeedback->get((int) $fb->id) ?? collect()) : collect();
            $awaiting = $fb
                ? app(\App\Services\ParentFeedbackAwaitingService::class)->isAwaitingStaffReply($fb, $fbReplies)
                : false;
            $record->parent_feedback = $fb ? [
                'id' => (int) $fb->id,
                'content' => $fb->content,
                'updated_at' => optional($fb->updated_at)->toIso8601String(),
                'unread_for_teacher' => !$fb->last_read_by_teacher_at || $fb->last_read_by_teacher_at->lt($fb->updated_at),
                'unread_for_director' => !$fb->last_read_by_director_at || $fb->last_read_by_director_at->lt($fb->updated_at),
                'awaiting_staff_reply' => (bool) $awaiting,
                'reply_count' => $fbReplies->count(),
                'replies' => $fbReplies->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'author_role' => (string) $r->author_role,
                    'author_name' => $r->author_role !== 'parent' && $r->author_user_id
                        ? ($replyAuthorNames[$r->author_user_id] ?? null) : null,
                    'content' => $r->content,
                    'created_at' => optional($r->created_at)->toIso8601String(),
                ])->values()->all(),
            ] : null;
            $comment = $teacherComments->get((int) $record->id);
            $record->teacher_comment = $comment
                ? $this->formatTeacherCommentForRecord($comment, $authorNameMap)
                : null;
            return $record;
        });
    }

    private function formatTeacherCommentForRecord(LearningRecordTeacherComment $comment, array $authorNameMap): array
    {
        return [
            'id' => (int) $comment->id,
            'content' => $comment->content,
            'author_user_id' => (int) $comment->author_user_id,
            'author_name' => $authorNameMap[(int) $comment->author_user_id] ?? null,
            'updated_at' => optional($comment->updated_at)->toIso8601String(),
            'unread_for_teacher' => !$comment->last_read_by_teacher_at || $comment->last_read_by_teacher_at->lt($comment->updated_at),
        ];
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'StudentID' => 'required|integer',
            'ClassSessionID' => 'nullable|integer',
            'TeacherID' => 'required|integer',
            'Content' => ['nullable', 'string', 'max:65535', fn ($a, $v, $fail) => str_starts_with(trim((string) $v), '（系統') ? $fail('內容不能以「（系統」開頭') : null], // system markers are written by code only
            'AttachmentUrl' => ['nullable', 'string', 'max:255', 'regex:#^(https?://|/(?!/))#i'], // #3824: http(s) or site-relative only
            'Subject' => 'nullable|string|max:32',
            'SessionDate' => 'nullable|date',
            'StartTime' => 'nullable|string|max:8',
            'EndTime' => 'nullable|string|max:8',
            'HomeworkStatus' => 'nullable|string|max:16',
            'QuizScore' => 'nullable|string|max:32',
            'Progress' => ['nullable', 'string', 'max:2000', fn ($a, $v, $fail) => str_starts_with(trim((string) $v), '（系統') ? $fail('內容不能以「（系統」開頭') : null], // can fall back into Content
            'NextHomework' => 'nullable|string|max:2000',
            'NextWeekTestScope' => 'nullable|string|max:2000',
            'Performance' => 'nullable|string|max:16',
            'Comment' => 'nullable|string|max:2000',
            'StuckPoints' => 'nullable|string|max:2000',
            'Remedy' => 'nullable|string|max:2000',
            'NextCheck' => 'nullable|string|max:2000',
            'CheckResult' => ['nullable', 'string', \Illuminate\Validation\Rule::in(LearningRecord::CHECK_RESULTS)],
            'check_of_record_id' => 'nullable|integer|min:1',
            'check_text' => 'nullable|string|max:2000',
        ]);

        return DB::transaction(function () use ($data) {
            $studentId = $data['StudentID'];
            $subjectName = $data['Subject'] ?? '數學';
            $subjectId = \Illuminate\Support\Facades\DB::table('Subject')->where('Subject_Name', 'like', "%$subjectName%")->value('id') ??
                \Illuminate\Support\Facades\DB::table('BaseData')->where('Name', '課程')->where('Val', 'like', "%$subjectName%")->value('id') ?? 1;

            $studentClass = null;
            $classSessionIdEarly = !empty($data['ClassSessionID']) ? (int) $data['ClassSessionID'] : 0;
            if ($classSessionIdEarly > 0) {
                $csEarly = ClassSession::find($classSessionIdEarly);
                if ($csEarly) {
                    $scCandidate = StudentClass::find($csEarly->StudentClassID);
                    if ($scCandidate && (int) $scCandidate->StudentID === (int) $studentId) {
                        $studentClass = $scCandidate;
                    }
                }
            }

            if (!$studentClass) {
                $studentClass = StudentClass::where('StudentID', $studentId)
                    ->where('TeacherID', $data['TeacherID'])
                    ->where('SubjectID', $subjectId)
                    ->where('Stop', 0)
                    ->first();
            }

            if (!$studentClass) {
                $studentClass = StudentClass::where('StudentID', $studentId)
                    ->where('TeacherID', $data['TeacherID'])
                    ->where('Stop', 0)
                    ->first();
            }

            if (!$studentClass) {
                $studentClass = StudentClass::where('StudentID', $studentId)->first();
            }

            if (!$studentClass) {
                return response()->json(['message' => '找不到學生的班級資料，無法建立紀錄'], 422);
            }

            $role = request()->attributes->get('auth_role');
            $campusIds = $role === 'super_admin' ? [] : request()->attributes->get('auth_campus_ids', []);

            if ($role !== 'teacher' && !empty($campusIds)) {
                $allowed = Student::whereIn('CampusID', $campusIds)
                    ->where('id', $studentId)
                    ->exists();
                if (!$allowed) {
                    return response()->json(['message' => 'Forbidden'], 403);
                }
            }

            $classSessionId = !empty($data['ClassSessionID']) ? (int) $data['ClassSessionID'] : 0;
            if ($classSessionId > 0) {
                $classSession = ClassSession::find($classSessionId);
                if (!$classSession || (int) $classSession->StudentClassID !== (int) $studentClass->ID) {
                    return response()->json(['message' => 'Session does not match class'], 422);
                }
            } else {
                $classSession = app(ClassSessionMaterializationService::class)->upsertSlot([
                    'StudentClassID' => $studentClass->ID,
                    'SessionDate' => $data['SessionDate'] ?? now()->toDateString(),
                    'StartTime' => $data['StartTime'] ?? '00:00',
                    'EndTime' => $data['EndTime'] ?? '00:00',
                    'Status' => 'completed',
                ])['session'];
                $classSessionId = $classSession->id;
            }

            if ($role === 'teacher') {
                $authTid = (int) (request()->attributes->get('auth_teacher_id') ?? 0);
                if (!$authTid || !$this->teacherAllowedToCreateLearningRecord($studentClass, $classSession, $authTid, (int) $data['TeacherID'])) {
                    return response()->json(['message' => 'Forbidden'], 403);
                }
            }

            $timeGateResponse = $this->validateSessionStartedForWrite(
                $classSession->SessionDate ?? ($data['SessionDate'] ?? null),
                $classSession->StartTime ?? ($data['StartTime'] ?? null)
            );
            if ($timeGateResponse) {
                return $timeGateResponse;
            }
            $data = array_merge($data, $this->checkResultLink(request(), $data, (int) $studentClass->ID, $classSession->SessionDate, $classSession->StartTime));

            // 409：同一 ClassSession 僅能一筆 LearningRecord（unique）；作廢列仍占用鍵值。
            $rowForSession = LearningRecord::where('ClassSessionID', $classSessionId)
                ->orderByDesc('id')
                ->first();
            if ($rowForSession) {
                if ($rowForSession->VoidedAt) {
                    // Bug #495 / in-app #125 / #146：系統 cascade（請假 / 狀態調整）作廢的 LR，
                    // 若該 ClassSession 已被回復為 fillable 狀態 (attended/scheduled/completed/late)，
                    // 自動 resurrect 舊 LR，避免老師被永久 409 擋住。人工作廢（其他 VoidReason）維持原
                    // 409，不覆寫管理員決策。R84/TD-060 同款教訓：判斷邏輯收在
                    // LearningRecordResurrectionPolicy，restoreVoidedLearningRecord()（leave→attended
                    // 自動復活路徑）也共用同一份判斷，避免兩處各自維護、各自漂移。
                    if (LearningRecordResurrectionPolicy::isEligibleForResurrect(
                        $rowForSession->VoidReason,
                        $classSession->Status
                    )) {
                        $resurrected = $this->resurrectVoidedLearningRecord(
                            $rowForSession,
                            $studentClass,
                            $classSession,
                            $data
                        );
                        return response()->json($this->hydrateRecordForResponse($resurrected), 200);
                    }

                    return response()->json([
                        'message' => '此堂評量已作廢，無法從此入口重複建立。請聯絡分校主任協助處理。',
                        'existing_id' => (int) $rowForSession->id,
                        'existing_record_id' => (int) $rowForSession->id,
                        'voided' => true,
                    ], 409);
                }

                $eid = (int) $rowForSession->id;

                return response()->json([
                    'message' => '此堂評量表已存在，請重新整理頁面後查看。',
                    'existing_id' => $eid,
                    'existing_record_id' => $eid,
                ], 409);
            }

            $sessionStatus = strtolower((string) ($classSession->Status ?? ''));
            if (!in_array($sessionStatus, AttendanceStatus::requiresLogSessionStatuses(), true)) {
                return response()->json([
                    'message' => '這堂課尚未確認為已到課，請先完成出缺勤點名；請假、缺席與取消堂次不建立評量表。',
                    'code' => 'learning_record_requires_attendance',
                ], 422);
            }

            $authUser = request()->attributes->get('auth_user');
            $content = $data['Content'] ?? ($data['Progress'] ?? '') ?: '（評量表）';
            $sessionDate = $this->normalizeDateValue($classSession->SessionDate) ?? ($data['SessionDate'] ?? null);
            $startTime = $this->normalizeTimeValue($classSession->StartTime) ?? ($data['StartTime'] ?? null);
            $endTime = $this->normalizeTimeValue($classSession->EndTime) ?? ($data['EndTime'] ?? null);

            $lrTeacherId = SubstituteScheduleService::effectiveInstructorUserId(
                (int) $studentClass->ID,
                $classSession->SessionDate,
                (int) ($studentClass->TeacherID ?? 0),
                $classSession->StartTime
            );
            if ($lrTeacherId <= 0) {
                $lrTeacherId = (int) ($data['TeacherID'] ?? 0);
            }

            try {
                $record = LearningRecord::create([
                    'StudentClassID' => $studentClass->ID,
                    'ClassSessionID' => $classSessionId,
                    'TeacherID' => $lrTeacherId,
                    'CreatedByUserID' => $authUser ? (int) $authUser->id : null,
                    'Content' => $content,
                    'AttachmentUrl' => $data['AttachmentUrl'] ?? null,
                    'Subject' => $data['Subject'] ?? null,
                    // Keep LearningRecord strictly bound to ClassSession date/time.
                    'SessionDate' => $sessionDate,
                    'StartTime' => $startTime,
                    'EndTime' => $endTime,
                    'HomeworkStatus' => $data['HomeworkStatus'] ?? null,
                    'QuizScore' => $data['QuizScore'] ?? null,
                    'Progress' => $data['Progress'] ?? null,
                    'NextHomework' => $data['NextHomework'] ?? null,
                    'NextWeekTestScope' => $data['NextWeekTestScope'] ?? null,
                    'Performance' => $data['Performance'] ?? null,
                    'Comment' => $data['Comment'] ?? null,
                    'StuckPoints' => $data['StuckPoints'] ?? null,
                    'Remedy' => $data['Remedy'] ?? null,
                    'NextCheck' => $data['NextCheck'] ?? null,
                    'CheckResult' => $data['CheckResult'] ?? null,
                    'CheckOfRecordID' => $data['CheckOfRecordID'] ?? null,
                    'CheckedText' => $data['CheckedText'] ?? null,
                    'CheckedRemedy' => $data['CheckedRemedy'] ?? null,
                    'Status' => 'pending',
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                // Race condition or duplicate submission: another record was inserted between
                // the active() check above and this INSERT. Return the existing record instead.
                if ($e->errorInfo[1] === 1062) {
                    $dup = LearningRecord::where('ClassSessionID', $classSessionId)->first();
                    $dupId = $dup ? $dup->id : null;
                    return response()->json([
                        'message' => '此堂評量表已存在，請重新整理頁面後查看。',
                        'existing_id' => $dupId,
                        // 舊版前端鍵名，與 active() 檢查路徑一致
                        'existing_record_id' => $dupId,
                    ], 409);
                }
                throw $e;
            }

            return response()->json($this->hydrateRecordForResponse($record), 201);
        });
    }

    public function update(Request $request, LearningRecord $learningRecord)
    {
        $data = $request->validate([
            'Content' => ['nullable', 'string', 'max:65535', fn ($a, $v, $fail) => str_starts_with(trim((string) $v), '（系統') ? $fail('內容不能以「（系統」開頭') : null], // system markers are written by code only
            'AttachmentUrl' => ['nullable', 'string', 'max:255', 'regex:#^(https?://|/(?!/))#i'], // #3824: http(s) or site-relative only
            'Subject' => 'nullable|string|max:32',
            'SessionDate' => 'nullable|date',
            'StartTime' => 'nullable|string|max:8',
            'EndTime' => 'nullable|string|max:8',
            'HomeworkStatus' => 'nullable|string|max:16',
            'QuizScore' => 'nullable|string|max:32',
            'Progress' => ['nullable', 'string', 'max:2000', fn ($a, $v, $fail) => str_starts_with(trim((string) $v), '（系統') ? $fail('內容不能以「（系統」開頭') : null], // can fall back into Content
            'NextHomework' => 'nullable|string|max:2000',
            'NextWeekTestScope' => 'nullable|string|max:2000',
            'Performance' => 'nullable|string|max:16',
            'Comment' => 'nullable|string|max:2000',
            'StuckPoints' => 'nullable|string|max:2000',
            'Remedy' => 'nullable|string|max:2000',
            'NextCheck' => 'nullable|string|max:2000',
            'CheckResult' => ['nullable', 'string', \Illuminate\Validation\Rule::in(LearningRecord::CHECK_RESULTS)],
            'check_of_record_id' => 'nullable|integer|min:1',
            'check_text' => 'nullable|string|max:2000',
        ]);

        // #4661: lock and re-read the row before the ownership checks, so an edit and a concurrent change serialize.
        return DB::transaction(fn () => $this->updateLocked(
            $request, $data, LearningRecord::query()->whereKey($learningRecord->getKey())->lockForUpdate()->firstOrFail()
        ));
    }

    private function updateLocked(Request $request, array $data, LearningRecord $learningRecord)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        if ($role === 'teacher') {
            $teacherId = (int) ($request->attributes->get('auth_teacher_id') ?? 0);
            if (!$teacherId || !$this->teacherIsInstructorForLearningRecord($learningRecord, $teacherId)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        if (!empty($campusIds)) {
            $classIds = StudentClass::whereIn('StudentID', Student::whereIn('CampusID', $campusIds)->pluck('id'))
                ->pluck('ID');
            if (!$classIds->contains($learningRecord->StudentClassID)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $isDirector = in_array($role, ['director', 'super_admin', 'admin'], true);

        if (!$isDirector) {
            $isOwner = $role === 'teacher' &&
                $this->teacherIsInstructorForLearningRecord(
                    $learningRecord,
                    (int) ($request->attributes->get('auth_teacher_id') ?? 0)
                );
            $editableStatuses = $isOwner
                ? ['pending', 'rejected', 'changes_requested']
                : ['rejected', 'changes_requested'];
            if (!in_array($learningRecord->Status, $editableStatuses, true)) {
                return response()->json(['message' => 'Record is not editable'], 409);
            }
        }

        $boundSession = null;
        $boundSessionId = (int) ($learningRecord->ClassSessionID ?? 0);
        if ($boundSessionId > 0) {
            $boundSession = ClassSession::find($boundSessionId);
        }
        $timeGateResponse = $this->validateSessionStartedForWrite(
            $boundSession->SessionDate ?? $learningRecord->SessionDate ?? ($data['SessionDate'] ?? null),
            $boundSession->StartTime ?? $learningRecord->StartTime ?? ($data['StartTime'] ?? null)
        );
        if ($timeGateResponse) {
            return $timeGateResponse;
        }

        if (array_key_exists('CheckResult', $data)) {
            $link = $this->checkResultLink($request, $data, (int) $learningRecord->StudentClassID,
                $boundSession->SessionDate ?? $learningRecord->SessionDate, $boundSession->StartTime ?? $learningRecord->StartTime, $learningRecord);
            $data = array_merge($data, $link);
            $learningRecord->fill(['CheckOfRecordID' => $link['CheckOfRecordID'], 'CheckedText' => $link['CheckedText'], 'CheckedRemedy' => $link['CheckedRemedy']]);
        }

        // #3979: protection comes from the assessment text, so an approved record may not be edited down to no content.
        $wasProtected = LearningRecordMutableOwnership::isFilledAndApproved($learningRecord);
        $learningRecord->Content = $data['Content'] ?? $learningRecord->Content;
        $learningRecord->AttachmentUrl = $data['AttachmentUrl'] ?? null;
        // SessionDate/StartTime/EndTime are derived from ClassSession and are intentionally
        // not writable from payload anymore (kept only as compatibility mirror columns).
        foreach (['Subject', 'HomeworkStatus', 'QuizScore', 'Progress', 'NextHomework', 'NextWeekTestScope', 'Performance', 'Comment', ...LearningRecord::LOOP_FIELDS] as $key) {
            if (array_key_exists($key, $data)) {
                $learningRecord->$key = $data[$key];
            }
        }
        // Checked before the mirror sync below, which saves the record when it heals a mirror (Codex r4347282693).
        if ($wasProtected && !LearningRecordMutableOwnership::isFilledAndApproved($learningRecord)) {
            return response()->json([
                'message' => '已核准的評量至少要保留一項內容。若要清空，請先按「退回待審」再修改。沒有變更任何資料。',
                'code' => 'approved_assessment_content_required',
            ], 422);
        }

        $this->syncRecordWithClassSession($learningRecord);

        if ($isDirector && $learningRecord->Status === 'approved') {
            // Director editing an approved record keeps it approved
        } else {
            $learningRecord->Status = 'pending';
            $learningRecord->ReviewNote = null;
            $learningRecord->ApprovedBy = null;
            $learningRecord->ApprovedAt = null;
        }
        $learningRecord->save();

        return response()->json($this->hydrateRecordForResponse($learningRecord));
    }

    public function updateTeacher(Request $request, LearningRecord $learningRecord)
    {
        $data = $request->validate([
            'TeacherID' => 'required|integer|exists:User,id',
            'reason' => 'nullable|string|max:255',
            'update_class' => 'nullable|boolean',
        ]);

        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'super_admin', 'admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        $studentClass = StudentClass::find($learningRecord->StudentClassID);
        $student = $studentClass ? Student::find($studentClass->StudentID) : null;
        $targetCampusId = (int) ($student->CampusID ?? 0);
        if ($targetCampusId <= 0) {
            return response()->json(['message' => 'Student campus not found'], 422);
        }

        if (!empty($campusIds) && !in_array($targetCampusId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $newTeacherId = (int) $data['TeacherID'];
        $oldTeacherId = (int) ($learningRecord->TeacherID ?? 0);
        if ($newTeacherId === $oldTeacherId) {
            return response()->json([
                'message' => '授課老師未變更',
                'errors' => [
                    'TeacherID' => ['請選擇不同的授課老師。'],
                ],
            ], 422);
        }

        $updateClass = (bool) ($data['update_class'] ?? false);
        $preRoomId = $updateClass ? (int) (StudentClass::whereKey($learningRecord->StudentClassID)->value('room_id') ?? 0) : 0;

        return DB::transaction(function () use ($request, $learningRecord, $newTeacherId, $oldTeacherId, $data, $updateClass, $targetCampusId, $preRoomId) {
            DB::table('User')->where('id', $newTeacherId)->lockForUpdate()->value('id');
            if ($preRoomId > 0) {
                app(\App\Services\ScheduleGuardService::class)->lockRoomForBooking($preRoomId);
            }
            $course = StudentClass::whereKey($learningRecord->StudentClassID)->lockForUpdate()->firstOrFail();
            $contractTeacherChanged = $updateClass && (int) $course->TeacherID !== $newTeacherId;
            if ($contractTeacherChanged && (int) ($course->room_id ?? 0) !== $preRoomId) {
                return response()->json(['code' => 'course_schedule_changed', 'message' => '評量或課程剛剛異動，請重新整理後再試。'], 409);
            }
            $sessionId = (int) $learningRecord->ClassSessionID;
            $session = $sessionId ? ClassSession::whereKey($sessionId)->lockForUpdate()->first() : null;
            $learningRecord = LearningRecord::whereKey($learningRecord->id)->lockForUpdate()->firstOrFail();
            if ((int) $learningRecord->StudentClassID !== (int) $course->ID || (int) $learningRecord->ClassSessionID !== $sessionId
                || (int) $learningRecord->TeacherID !== $oldTeacherId || ($session && (int) $session->StudentClassID !== (int) $course->ID)
                || (int) Student::whereKey($course->StudentID)->value('CampusID') !== $targetCampusId) {
                return response()->json(['code' => 'course_schedule_changed', 'message' => '評量或課程剛剛異動，請重新整理後再試。'], 409);
            }
            if ($course->teaching_campus_id) {
                $refusal = TeachingCampus::partnerTeacherRefusal($newTeacherId, $targetCampusId, $course->teachingCampusId());
                if ($refusal) {
                    return response()->json(['message' => $refusal, 'errors' => ['TeacherID' => [$refusal]]], 422);
                }
            } elseif (!UserCampus::where('UserID', $newTeacherId)->where('CampusID', $targetCampusId)->exists()) {
                return response()->json(['message' => 'Teacher is not assigned to the target campus.',
                    'errors' => ['TeacherID' => ['所選老師未綁定此分校。']]], 422);
            }
            // #6530: the assessment of a shared pool's lesson cannot be handed to the pool's other teacher while the lesson keeps its subject.
            if (!$updateClass && ($refusal = ClassSessionContractReassigner::refusalForTeacher($course, $newTeacherId))) {
                return response()->json(['message' => $refusal, 'errors' => ['TeacherID' => [$refusal]]], 422);
            }
            LearningRecordMutableOwnership::assertTeacherChangeAllowed($sessionId);
            $occurrenceV2 = OccurrenceAssignmentService::enabledFor($targetCampusId);
            if ($occurrenceV2 && $session && !OccurrenceAssignmentService::onLeave($session)
                && \App\Services\Scheduling\ContractTeacherChangeCascade::isPinnableOccurrence($session)) {
                $conflicts = OccurrenceAssignmentService::futureConflicts($session, $newTeacherId, true);
                if ($conflicts) {
                    return response()->json(['message' => $conflicts[0]['message'] ?? '老師此時段與既有課程衝突', 'conflicts' => $conflicts], 409);
                }
            }
            if ($occurrenceV2 && $updateClass) {
                if ((int) $course->TeacherID > 0 && (int) $course->TeacherID !== $newTeacherId) {
                    \App\Services\Scheduling\ContractTeacherChangeCascade::pinTaughtOccurrencesBeforeContractTeacherChange(
                        $course, $newTeacherId, null, (int) ($request->attributes->get('auth_user')->id ?? 0) ?: null
                    );
                }
            }
            $learningRecord->TeacherID = $newTeacherId;
            $learningRecord->save();
            // A director comment follows the record's teacher, or the new teacher gets 403 marking it read.
            DB::table('learning_record_teacher_comments')->where('learning_record_id', (int) $learningRecord->id)->update(['teacher_id' => $newTeacherId]);

            if ($contractTeacherChanged) {
                $course->TeacherID = $newTeacherId;
                $course->save();
            }

            if ((string) $learningRecord->Status === 'approved') {
                if ($oldTeacherId > 0) {
                    User::where('id', $oldTeacherId)
                        ->where('TeachingSessionCount', '>', 0)
                        ->decrement('TeachingSessionCount');
                }
                User::where('id', $newTeacherId)->increment('TeachingSessionCount');
            }

            $authUser = $request->attributes->get('auth_user');
            $changedBy = (int) ($authUser->id ?? 0);
            if ($changedBy <= 0) {
                $changedBy = (int) ($request->attributes->get('auth_teacher_id') ?? 0);
            }

            if ($occurrenceV2 && $session && !OccurrenceAssignmentService::onLeave($session) && \App\Services\Scheduling\ContractTeacherChangeCascade::isPinnableOccurrence($session)) {
                // The occurrence row agrees with the corrected LR (also for update_class=true, after its pin pass).
                app(OccurrenceAssignmentService::class)->assignTeacher($session, $newTeacherId, (int) ($request->attributes->get('auth_user')->id ?? 0) ?: null);
            }

            if ($contractTeacherChanged) {
                app(\App\Services\Scheduling\TeachingCampusScheduleService::class)
                    ->validateUpcomingLessons($course, [], campusChanged: false, contractTeacherChanged: true);
            }

            LearningRecordTeacherChange::create([
                'learning_record_id' => (int) $learningRecord->id,
                'old_teacher_id' => $oldTeacherId > 0 ? $oldTeacherId : null,
                'new_teacher_id' => $newTeacherId,
                'changed_by' => $changedBy,
                'reason' => $data['reason'] ?? null,
            ]);

            $response = $this->hydrateRecordForResponse($learningRecord->fresh());
            if ($updateClass) {
                $response['class_teacher_updated'] = true;
            }
            return response()->json($response);
        }, DeadlockRetry::ATTEMPTS);
    }

    public function destroy(Request $request, LearningRecord $learningRecord)
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'super_admin', 'admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if ($refusal = $this->campusRefusal($request, $this->campusIdForLearningRecord($learningRecord))) {
            return $refusal;
        }
        if (LearningRecordMutableOwnership::isFilledAndApproved($learningRecord)) {
            // #3824: deleting would unprotect the occurrence without rolling back the teacher's count or audit.
            return response()->json(['message' => '這堂評量已填寫並核准，不能刪除。請先退回核准再處理。', 'code' => 'approved_assessment_teacher_locked'], 409);
        }
        $expectedCourseId = (int) $learningRecord->StudentClassID;
        $expectedStatus = strtolower(trim((string) $learningRecord->Status));
        $reviewerId = $this->reviewerUserId($request);

        return DB::transaction(function () use ($request, $learningRecord, $expectedCourseId, $expectedStatus, $reviewerId) {
            $locked = LearningRecord::query()->whereKey($learningRecord->getKey())->lockForUpdate()->first();
            if (!$locked) {
                return response()->json(['message' => 'Deleted']);
            }
            if ((int) $locked->StudentClassID !== $expectedCourseId) {
                return response()->json(['message' => '評量歸屬已變更，請重新整理後再試'], 409);
            }
            if ($refusal = $this->campusRefusal($request, $this->campusIdForLearningRecord($locked))) {
                return $refusal;
            }
            if (LearningRecordMutableOwnership::isFilledAndApproved($locked)) {
                return response()->json([
                    'message' => '這堂評量已填寫並核准，不能刪除。請先退回核准再處理。',
                    'code' => 'approved_assessment_teacher_locked',
                ], 409);
            }
            if (strtolower(trim((string) $locked->Status)) !== $expectedStatus) {
                return response()->json(['message' => '評量狀態已變更，請重新整理後再試'], 409);
            }
            // Same rollback as rollbackApproval(), for any approved record (blank body + director comment included).
            if (strtolower(trim((string) $locked->Status)) === 'approved') {
                // System-created approved rows (auto-approval / back-fill) never added to the count.
                if (!LearningRecordMutableOwnership::isSystemFillContent((string) $locked->Content)) {
                    User::where('id', $locked->TeacherID)->where('TeachingSessionCount', '>', 0)->decrement('TeachingSessionCount');
                }
                $sc = StudentClass::find($locked->StudentClassID);
                if ($sc) {
                    ApprovalSessionSyncService::syncOnRollback($locked, $sc, (int) ($reviewerId ?? 0));
                }
            }
            $locked->delete(); // the model keeps the teacher's text as a snapshot (#4907, TD-074)

            return response()->json(['message' => 'Deleted']);
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * Same serialization point as student and course deletion. Owner ids are
     * hints from before the transaction. Trust only the locked rows.
     *
     * @param array<int, int> $owners course id => student id
     * @return array<int, StudentClass>|\Illuminate\Http\JsonResponse
     */
    private function lockReviewCourses(Request $request, array $owners, int $branchId = 0)
    {
        $students = DB::table('Student')->whereIn('id', array_unique(array_values($owners)))
            ->orderBy('id')->lockForUpdate()->pluck('CampusID', 'id');
        $courses = StudentClass::query()->whereIn('ID', array_keys($owners))
            ->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
        foreach ($owners as $id => $studentId) {
            $course = $courses->get($id);
            if (!$course || (int) $course->StudentID !== (int) $studentId || !$students->has($studentId)) {
                return response()->json(['message' => '課程已異動，請重新整理後再核准。', 'approved' => 0], 422);
            }
            $currentCampus = (int) $students->get($studentId);
            if ($refusal = $this->campusRefusal($request, $currentCampus)) {
                return $refusal;
            }
            if ($branchId > 0 && $branchId !== $currentCampus) {
                return response()->json(['message' => '課程校區已變更，請重新整理。', 'approved' => 0], 422);
            }
        }

        return $courses->all();
    }

    private function reviewTargetChanged(LearningRecord $original, LearningRecord $locked): bool
    {
        return (int) $original->StudentClassID !== (int) $locked->StudentClassID
            || (int) $original->ClassSessionID !== (int) $locked->ClassSessionID
            || (int) $original->TeacherID !== (int) $locked->TeacherID;
    }

    public function approve(Request $request, LearningRecord $learningRecord)
    {
        $request->validate([
            'DirectorID' => 'nullable|integer', // accepted for older clients, never read (reviewerUserId)
        ]);
        $campusId = $this->campusIdForLearningRecord($learningRecord);
        if ($refusal = $this->campusRefusal($request, $campusId)) {
            return $refusal;
        }
        $reviewerId = $this->reviewerUserId($request);

        $courseId = (int) $learningRecord->StudentClassID;
        $ownerId = (int) DB::table('StudentClass')->where('ID', $courseId)->value('StudentID');
        $response = DB::transaction(function () use ($request, $learningRecord, $reviewerId, $courseId, $ownerId, $campusId) {
            $courses = $this->lockReviewCourses($request, [$courseId => $ownerId], $campusId);
            if (!is_array($courses)) return $courses;
            // Check for voided or moved reviews after acquiring the owner locks.
            $locked = LearningRecord::whereKey($learningRecord->id)->lockForUpdate()->firstOrFail();
            if ($this->reviewTargetChanged($learningRecord, $locked)) {
                return response()->json(['message' => '評量已異動，請重新整理後再核准。'], 409);
            }
            $learningRecord = $locked;
            if ($learningRecord->VoidedAt !== null) {
                return response()->json(['message' => '這堂的點名已被復原或刪除，評量已作廢。請重新整理。', 'code' => 'evaluation_voided'], 409);
            }
            if ($learningRecord->Status === 'approved') {
                return response()->json(['message' => 'Already approved'], 409);
            }

            if (!in_array($learningRecord->Status, ['pending', 'changes_requested'], true)) {
                return response()->json(['message' => 'Record cannot be approved'], 409);
            }

            $learningRecord->Status = 'approved';
            $learningRecord->ApprovedBy = $reviewerId;
            $learningRecord->ApprovedAt = now();
            $learningRecord->ReviewNote = null;
            $learningRecord->save();

            // 給授課老師加一堂課 (業績+1)
            User::where('id', $learningRecord->TeacherID)->increment('TeachingSessionCount');

            ApprovalSessionSyncService::syncOnApprove($learningRecord, $courses[$courseId], (int) ($reviewerId ?? 0));
            return response()->json($learningRecord->fresh());
        }, DeadlockRetry::ATTEMPTS); // #4939: a deadlocked approval re-runs (the closure re-reads the row under lock)

        // in-app #300: clear learning_review ops cards after approve (post-commit).
        if ($response->getStatusCode() < 400 && $campusId > 0) {
            NotificationSyncService::sync([$campusId], $campusId);
        }

        return $response;
    }

    public function rollbackApproval(Request $request, LearningRecord $learningRecord)
    {
        $data = $request->validate([
            'DirectorID' => 'nullable|integer', // accepted for older clients, never read (reviewerUserId)
            'ReviewNote' => 'nullable|string|max:255',
        ]);
        if ($refusal = $this->campusRefusal($request, $this->campusIdForLearningRecord($learningRecord))) {
            return $refusal;
        }
        $reviewerId = $this->reviewerUserId($request);

        return DB::transaction(function () use ($request, $learningRecord, $data, $reviewerId) {
            $courseId = (int) $learningRecord->StudentClassID;
            $sc = StudentClass::query()->whereKey($courseId)->lockForUpdate()->first();
            // Route bindings predate the transaction and may wait behind another rollback.
            $learningRecord = LearningRecord::query()->whereKey($learningRecord->getKey())->lockForUpdate()->first();
            if (!$learningRecord || (int) $learningRecord->StudentClassID !== $courseId) {
                return response()->json(['message' => '評量歸屬已變更，請重新整理後再試'], 409);
            }
            if ($refusal = $this->campusRefusal($request, $this->campusIdForLearningRecord($learningRecord))) {
                return $refusal;
            }
            if ($learningRecord->Status !== 'approved') {
                return response()->json(['message' => 'Only approved records can be rolled back'], 409);
            }

            if ($refusal = ContractMoneyState::waivedRefusal($sc, '此合約已確認不收，不能退回核准', 'course_waived')) {
                return $refusal;
            }

            $learningRecord->Status = 'pending';
            $learningRecord->ReviewNote = $data['ReviewNote'] ?? null;
            $learningRecord->ApprovedBy = null;
            $learningRecord->ApprovedAt = null;
            $learningRecord->save();

            // Roll back previously-added approved session count.
            User::where('id', $learningRecord->TeacherID)
                ->where('TeachingSessionCount', '>', 0)
                ->decrement('TeachingSessionCount');

            if ($sc) {
                ApprovalSessionSyncService::syncOnRollback($learningRecord, $sc, (int) ($reviewerId ?? 0));
            }

            return response()->json($learningRecord);
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * 主任一鍵審核：將目前篩選範圍內所有待審核評量表一次核准。
     * POST /api/v1/learning-records/batch-approve
     */
    public function batchApprove(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|distinct',
            'DirectorID' => 'nullable|integer', // accepted for older clients, never read (reviewerUserId)
            'branch_id' => 'nullable|integer',
            'teacher_id' => 'nullable|integer',
        ]);

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        if (!empty($data['branch_id'])) {
            if ($role !== 'super_admin' && !empty($campusIds) && !in_array((int) $data['branch_id'], $campusIds, true)) {
                return response()->json(['message' => 'Forbidden: branch not accessible'], 403);
            }
            $campusIds = [(int) $data['branch_id']];
        }

        $classQuery = StudentClass::query();
        if (!empty($campusIds)) {
            $studentIds = Student::whereIn('CampusID', $campusIds)->pluck('id');
            $classQuery->whereIn('StudentID', $studentIds);
        }
        $classOwners = $classQuery->pluck('StudentID', 'ID');
        $classIds = $classOwners->keys();
        if ($classIds->isEmpty()) {
            return response()->json([
                'message' => '部分勾選資料已不存在、無權限或不可核准，未執行任何變更。請重新整理後再試。',
                'requested' => count($data['ids']),
                'eligible' => 0,
                'approved' => 0,
            ], 422);
        }

        $query = LearningRecord::active()
            ->whereIn('id', $data['ids'])
            ->whereIn('StudentClassID', $classIds)
            ->whereIn('Status', ['pending', 'changes_requested'])
            ->excludePausedCoursePendingReview(includeFillRateLessons: true)
            ->excludeLeaveSessionPendingReview();

        if (!empty($data['teacher_id'])) {
            $filterTid = (int) $data['teacher_id'];
            $lrTable = (new LearningRecord())->getTable();
            $query->where(function ($q) use ($filterTid, $lrTable) {
                $q->where('TeacherID', $filterTid)
                    ->orWhereExists(function ($sub) use ($filterTid, $lrTable) {
                        $sub->select(DB::raw(1))
                            ->from('ClassSession as cs')
                            ->join('schedules as s', function ($join) use ($filterTid) {
                                $join->on('s.student_course_id', '=', 'cs.StudentClassID')
                                    ->whereRaw('DATE(s.schedule_date) = DATE(cs.SessionDate)')
                                    ->where('s.status', '=', 'scheduled')
                                    ->whereNotNull('s.original_schedule_id')
                                    ->where('s.teacher_id', '=', $filterTid);
                            })
                            ->whereColumn('cs.id', "{$lrTable}.ClassSessionID");
                    });
            });
        }

        $records = $query->get();
        $requestedIds = collect($data['ids'])->map(fn ($id) => (int) $id)->values();
        $eligibleIds = $records->pluck('id')->map(fn ($id) => (int) $id)->values();

        // Batch mutations must fail closed. The client explicitly selected these
        // records; never silently broaden the query or partially approve them.
        if ($requestedIds->count() !== $eligibleIds->count() || $requestedIds->diff($eligibleIds)->isNotEmpty()) {
            return response()->json([
                'message' => '部分勾選資料已不存在、無權限或不可核准，未執行任何變更。請重新整理後再試。',
                'requested' => $requestedIds->count(),
                'eligible' => $eligibleIds->count(),
                'approved' => 0,
            ], 422);
        }
        $reviewerId = $this->reviewerUserId($request);
        $approved = 0;
        $syncCampusIds = !empty($campusIds) ? array_values(array_unique(array_map('intval', $campusIds))) : [];

        $owners = $classOwners->only($records->pluck('StudentClassID')->all())->all();
        $selected = $records->keyBy('id');
        $branchId = (int) ($data['branch_id'] ?? 0);
        $response = DB::transaction(function () use ($request, $owners, $branchId, $selected, $records, $reviewerId, &$approved) {
            $approved = 0; // #4939: a deadlock re-runs this closure
            $courses = $this->lockReviewCourses($request, $owners, $branchId);
            if (!is_array($courses)) return $courses;
            // Same guard as approve(): current rows under lock, before any write. An evaluation voided or already
            // reviewed since the selection fails the whole batch closed. The writes use these fresh rows, so a re-run
            // never saves a model the rolled-back attempt already marked clean.
            $locked = LearningRecord::whereIn('id', $records->pluck('id'))->orderBy('id')->lockForUpdate()->get();
            if ($locked->count() !== $records->count() || $locked->contains(fn ($row) => $row->VoidedAt !== null
                || !isset($courses[(int) $row->StudentClassID])
                || $this->reviewTargetChanged($selected[$row->id], $row)
                || !in_array($row->Status, ['pending', 'changes_requested'], true))) {
                return response()->json([
                    'message' => '部分勾選資料已不存在、無權限或不可核准，未執行任何變更。請重新整理後再試。',
                    'requested' => $records->count(), 'eligible' => 0, 'approved' => 0,
                ], 422);
            }
            foreach ($locked as $learningRecord) {
                $learningRecord->Status = 'approved';
                $learningRecord->ApprovedBy = $reviewerId;
                $learningRecord->ApprovedAt = now();
                $learningRecord->ReviewNote = null;
                $learningRecord->save();

                User::where('id', $learningRecord->TeacherID)->increment('TeachingSessionCount');

                ApprovalSessionSyncService::syncOnApprove($learningRecord, $courses[(int) $learningRecord->StudentClassID], (int) ($reviewerId ?? 0));
                $approved++;
            }
            return response()->json(['message' => "已核准 {$approved} 筆評量", 'approved' => $approved]);
        }, DeadlockRetry::ATTEMPTS);

        // in-app #300: reconcile ops inbox after batch approve.
        if ($response->getStatusCode() < 400) {
            if (!empty($syncCampusIds)) {
                NotificationSyncService::sync($syncCampusIds);
            } else {
                NotificationSyncService::sync([]);
            }
        }

        return $response;
    }

    public function batchReject(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
            'ReviewNote' => 'nullable|string|max:255',
            'DirectorID' => 'nullable|integer', // accepted for older clients, never read (reviewerUserId)
        ]);

        $role = $request->attributes->get('auth_role');
        if ($role === 'teacher') {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if ($refusal = $this->batchCampusRefusal($request, $data['ids'])) {
            return $refusal;
        }
        $reviewerId = $this->reviewerUserId($request);

        $records = LearningRecord::active()
            ->whereIn('id', $data['ids'])
            ->whereIn('Status', ['pending', 'changes_requested'])
            ->get();

        $rejected = 0;
        DB::transaction(function () use ($records, $data, $reviewerId, &$rejected) {
            foreach ($records as $record) {
                $record->Status = 'rejected';
                $record->ReviewNote = $data['ReviewNote'] ?? '';
                $record->ApprovedBy = $reviewerId;
                $record->ApprovedAt = null;
                $record->save();
                $rejected++;
            }
        });

        return response()->json(['message' => "已退回 {$rejected} 筆評量", 'rejected' => $rejected]);
    }

    public function batchRequestChanges(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
            'ReviewNote' => 'nullable|string|max:255',
            'DirectorID' => 'nullable|integer', // accepted for older clients, never read (reviewerUserId)
        ]);

        $role = $request->attributes->get('auth_role');
        if ($role === 'teacher') {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if ($refusal = $this->batchCampusRefusal($request, $data['ids'])) {
            return $refusal;
        }
        $reviewerId = $this->reviewerUserId($request);

        $records = LearningRecord::active()
            ->whereIn('id', $data['ids'])
            ->whereIn('Status', ['pending', 'changes_requested'])
            ->get();

        $changed = 0;
        DB::transaction(function () use ($records, $data, $reviewerId, &$changed) {
            foreach ($records as $record) {
                $record->Status = 'changes_requested';
                $record->ReviewNote = $data['ReviewNote'] ?? '';
                $record->ApprovedBy = $reviewerId;
                $record->ApprovedAt = null;
                $record->save();
                $this->noteToTeacher($record, $reviewerId, $data['ReviewNote'] ?? '');
                $changed++;
            }
        });

        return response()->json(['message' => "已標記 {$changed} 筆需修改", 'changed' => $changed]);
    }

    public function backdoorApprove(Request $request)
    {
        $data = $request->validate([
            'StudentClassID' => 'required|integer',
            'TeacherID' => 'required|integer',
            'DirectorID' => 'nullable|integer', // accepted for older clients, never read (reviewerUserId)
            'SessionDate' => 'required|date'
        ]);
        // A missing course keeps its 422 below; an existing course is checked, and fails closed without a student.
        $course = DB::table('StudentClass')->where('ID', (int) $data['StudentClassID'])->first(['StudentID']);
        if ($course !== null && ($refusal = $this->campusRefusal($request, (int) (DB::table('Student')->where('id', (int) ($course->StudentID ?? 0))->value('CampusID') ?? 0)))) {
            return $refusal;
        }
        $today = now()->toDateString();
        if ($data['SessionDate'] > $today) {
            return response()->json(['message' => '補登僅限今天或已過的日期，今天以後的課尚不需補登'], 422);
        }
        $reviewerId = $this->reviewerUserId($request);

        if (!$course) return response()->json(['message' => '找不到學生課程'], 422);
        return DB::transaction(function () use ($request, $data, $reviewerId, $course) {
            $id = (int) $data['StudentClassID'];
            $courses = $this->lockReviewCourses($request, [$id => (int) $course->StudentID]);
            if (!is_array($courses)) return $courses;
            $studentClass = $courses[$id];

            $expectedDateSet = $this->buildBackfillExpectedDateSet($studentClass);
            $classSession = $this->findEffectiveClassSessionForDate($studentClass->ID, $data['SessionDate']);
            if (!$classSession) {
                if (!$this->canBackfillCreateClassSession($data['SessionDate'], $expectedDateSet)) {
                    return response()->json([
                        'message' => '該日期沒有可補登的上課堂次（可能為請假/停課），未建立評量表',
                    ], 422);
                }
                $slot = $this->resolveBackfillSlotForDate($studentClass, $data['SessionDate']);
                $classSession = app(ClassSessionMaterializationService::class)->upsertSlot([
                    'StudentClassID' => $studentClass->ID,
                    'SessionDate' => $data['SessionDate'],
                    'StartTime' => $slot['start'],
                    'EndTime' => $slot['end'],
                    'Status' => $data['SessionDate'] <= now()->toDateString() ? 'completed' : 'scheduled',
                    'Note' => 'auto-created by backfill',
                ])['session'];
            }

            $existing = LearningRecord::where('ClassSessionID', $classSession->id)->active()->lockForUpdate()->first();
            if ($existing) {
                if ($existing->Status !== 'approved') {
                    $existing->Status = 'approved';
                    $existing->ApprovedBy = $reviewerId;
                    $existing->ApprovedAt = now();
                    $existing->TeacherID = (int) ($data['TeacherID'] ?? $existing->TeacherID);
                    $this->syncRecordWithClassSession($existing, $classSession, (int) ($data['TeacherID'] ?? 0));
                    $existing->save();
                } elseif (!LearningRecordMutableOwnership::isFilledAndApproved($existing)) { // #3824
                    $this->syncRecordWithClassSession($existing, $classSession, (int) ($data['TeacherID'] ?? 0));
                }

                return response()->json($existing->fresh(), 201);
            }

            $recordPayload = [
                'StudentClassID' => $studentClass->ID,
                'ClassSessionID' => $classSession->id,
                'TeacherID' => $data['TeacherID'],
                'CreatedByUserID' => $reviewerId,
                'Content' => '（系統補登/扣除堂數）',
                'Subject' => $studentClass->Subject ?? '系統扣堂',
                'SessionDate' => $this->normalizeDateValue($classSession->SessionDate),
                'StartTime' => $this->normalizeTimeValue($classSession->StartTime),
                'EndTime' => $this->normalizeTimeValue($classSession->EndTime),
                'Status' => 'approved',
                'ApprovedBy' => $reviewerId,
                'ApprovedAt' => now(),
            ];
            // Some deployments may not have this optional column yet.
            if (\Illuminate\Support\Facades\Schema::hasColumn('LearningRecord', 'ExcludeFromSubjectCount')) {
                $recordPayload['ExcludeFromSubjectCount'] = 1; // 補登空白評量(單一課程) 不算入老師科目數
            }
            $record = LearningRecord::create($recordPayload);

            return response()->json($record->fresh(), 201);
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * 主任一鍵補登：依多個上課日期一次建立多筆已核准空白評量並扣堂（系統使用前已上課適用）。
     * POST /api/v1/learning-records/bulk-backdoor-approve
     */
    public function bulkBackdoorApprove(Request $request)
    {
        return response()->json([
            'message' => 'Legacy bulk backfill endpoint retired. Use POST /api/v1/class-sessions/batch.',
            'code' => 'legacy_bulk_backfill_retired',
        ], 410);

        $data = $request->validate([
            'StudentClassID' => 'required|integer',
            'TeacherID' => 'required|integer',
            'DirectorID' => 'nullable|integer', // accepted for older clients, never read (reviewerUserId)
            'session_dates' => 'required|array',
            'session_dates.*' => 'required|date',
            'teacher_per_date' => 'nullable|array',
            'teacher_per_date.*' => 'integer',
            'auto_project_future' => 'nullable|boolean',
        ]);

        $sessionDates = array_values(array_unique($data['session_dates']));
        $teacherPerDate = $data['teacher_per_date'] ?? [];
        $autoProjectFuture = array_key_exists('auto_project_future', $data)
            ? (bool) $data['auto_project_future']
            : true;
        if (count($sessionDates) > 200) {
            return response()->json(['message' => '單次補登最多 200 堂'], 422);
        }
        $today = now()->toDateString();
        $future = array_filter($sessionDates, fn ($d) => $d > $today);
        if (!empty($future)) {
            return response()->json(['message' => '補登僅限今天或已過的日期，請移除未來日期'], 422);
        }

        $studentClass = StudentClass::find($data['StudentClassID']);
        if (!$studentClass) {
            return response()->json(['message' => '找不到學生課程'], 422);
        }

        $subjectName = \Illuminate\Support\Facades\DB::table('Subject')->where('id', $studentClass->SubjectID)->value('Subject_Name')
            ?? \Illuminate\Support\Facades\DB::table('BaseData')->where('Name', '課程')->where('id', $studentClass->SubjectID)->value('Val')
            ?? '補登';

        $created = 0;
        $approved = 0;
        $projectedFutureDates = [];
        $skippedDates = [];
        $projectionAnchorDate = null;
        $expectedDateSet = $this->buildBackfillExpectedDateSet($studentClass);
        $reviewerId = $this->reviewerUserId($request);
        return DB::transaction(function () use (
            $data,
            $reviewerId,
            $studentClass,
            $subjectName,
            $sessionDates,
            $teacherPerDate,
            $autoProjectFuture,
            &$created,
            &$approved,
            &$projectedFutureDates,
            &$skippedDates,
            &$projectionAnchorDate,
            $expectedDateSet
        ) {
            $today = now()->toDateString();
            foreach ($sessionDates as $sessionDate) {
                $teacherId = isset($teacherPerDate[$sessionDate]) ? (int) $teacherPerDate[$sessionDate] : (int) $data['TeacherID'];
                if ($projectionAnchorDate === null || strcmp($sessionDate, $projectionAnchorDate) > 0) {
                    $projectionAnchorDate = $sessionDate;
                }
                $classSession = $this->findEffectiveClassSessionForDate($studentClass->ID, $sessionDate);
                if (!$classSession) {
                    if (!$this->canBackfillCreateClassSession($sessionDate, $expectedDateSet)) {
                        $skippedDates[] = $sessionDate;
                        continue;
                    }

                    $slot = $this->resolveBackfillSlotForDate($studentClass, $sessionDate);
                    $classSession = app(ClassSessionMaterializationService::class)->upsertSlot([
                        'StudentClassID' => $studentClass->ID,
                        'SessionDate' => $sessionDate,
                        'StartTime' => $slot['start'],
                        'EndTime' => $slot['end'],
                        'Status' => $sessionDate <= $today ? 'completed' : 'scheduled',
                        'Note' => 'auto-created by backfill',
                    ])['session'];
                }
                $effectiveDate = $this->normalizeDateValue($classSession->SessionDate) ?: $sessionDate;
                if ($projectionAnchorDate === null || strcmp($effectiveDate, $projectionAnchorDate) > 0) {
                    $projectionAnchorDate = $effectiveDate;
                }

                $record = LearningRecord::where('ClassSessionID', $classSession->id)->active()->first();
                if ($record) {
                    if ($record->Status === 'approved') {
                        $this->syncRecordWithClassSession($record, $classSession, $teacherId);
                        continue;
                    }
                    $record->Status = 'approved';
                    $record->ApprovedBy = $reviewerId;
                    $record->ApprovedAt = now();
                    if ($teacherId && $record->TeacherID != $teacherId) {
                        $record->TeacherID = $teacherId;
                    }
                    $this->syncRecordWithClassSession($record, $classSession, $teacherId);
                    $record->save();
                    $approved++;
                    continue;
                }

                $record = LearningRecord::create([
                    'StudentClassID' => $studentClass->ID,
                    'ClassSessionID' => $classSession->id,
                    'TeacherID' => $teacherId,
                    'CreatedByUserID' => $reviewerId,
                    'Content' => '（系統補登）',
                    'Subject' => $subjectName,
                    'SessionDate' => $this->normalizeDateValue($classSession->SessionDate),
                    'StartTime' => $this->normalizeTimeValue($classSession->StartTime),
                    'EndTime' => $this->normalizeTimeValue($classSession->EndTime),
                    'Status' => 'approved',
                    'ApprovedBy' => $reviewerId,
                    'ApprovedAt' => now(),
                ]);
                $created++;
            }

            if ($autoProjectFuture) {
                $studentClass->refresh();
                $remainingToProject = $this->resolveRemainingSessionsForProjection($studentClass);
                if ($remainingToProject > 0) {
                    $projectedFutureDates = $this->projectFutureClassSessions(
                        $studentClass,
                        $remainingToProject,
                        $projectionAnchorDate
                    );
                }
            }

            $total = $created + $approved;
            if ($total > 0) {
                $parts = [];
                if ($created > 0) $parts[] = "新增 {$created} 筆";
                if ($approved > 0) $parts[] = "核准待審 {$approved} 筆";
                if (count($skippedDates) > 0) $parts[] = '略過無課堂 ' . count($skippedDates) . ' 筆';
                if (count($projectedFutureDates) > 0) $parts[] = '推算未來 ' . count($projectedFutureDates) . ' 堂';
                $message = '已完成：' . implode('、', $parts);
            } else {
                if (count($projectedFutureDates) > 0) {
                    $message = '歷史補登無異動，已推算未來 ' . count($projectedFutureDates) . ' 堂';
                } elseif (count($skippedDates) > 0) {
                    $message = '所選日期皆無可補登課堂（請假/停課），未建立評量';
                } else {
                    $message = '所選日期皆已為已核准紀錄，未變更';
                }
            }
            return response()->json([
                'message' => $message,
                'created' => $created,
                'approved' => $approved,
                'skipped_missing_session_count' => count($skippedDates),
                'skipped_missing_session_dates' => array_values($skippedDates),
                'projected_future_count' => count($projectedFutureDates),
                'projected_future_dates' => array_values($projectedFutureDates),
            ], 201);
        });
    }

    /**
     * 調課/加課時同步更新或建立 ClassSession，確保 RFID 刷卡可匹配並正確扣課。
     * POST /api/v1/learning-records/reschedule-session
     *
     * Body:
     *   student_class_id  (required)
     *   new_date          (required, Y-m-d) — 新上課日期 (加課 = 加課日期)
     *   old_date          (nullable, Y-m-d) — 原上課日期，若提供則將該 ClassSession 移至 new_date
     *   start_time        (nullable, H:i)
     *   end_time          (nullable, H:i)
     */
    public function rescheduleSession(Request $request, RescheduleSessionService $rescheduleService)
    {
        $data = $request->validate([
            'student_class_id' => 'required|integer',
            'old_date' => 'nullable|date',
            'new_date' => 'required|date',
            'start_time' => 'nullable|string|max:8',
            'end_time' => 'nullable|string|max:8',
            'old_start_time' => 'nullable|string|max:8',
            'teacher_id' => 'nullable|integer',
            'subject' => 'nullable|string|max:32',
            'ensure_schedule_exception' => 'nullable|boolean',
        ]);

        $studentClass = StudentClass::find((int) $data['student_class_id']);
        if (!$studentClass) {
            return response()->json(['message' => '找不到課程'], 404);
        }

        $role = (string) $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin'
            ? []
            : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        $courseCampusId = (int) (Student::where('id', (int) $studentClass->StudentID)->value('CampusID') ?? 0);
        if ($role !== 'super_admin' && ($courseCampusId <= 0 || !in_array($courseCampusId, $campusIds, true))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        // In-app #441: never store a teacher_id that is not a teacher of the caller's campuses (a phantom owner hides the lesson).
        if (!empty($data['teacher_id']) && ($refusal = app(\App\Services\SubstituteService::class)
                ->assignableTeacherRefusal((int) $data['teacher_id'], (int) $studentClass->TeacherID, $campusIds))) {
            return response()->json($refusal, 422);
        }

        // #3824: the atomic reschedule writes teacher_id onto the live row; a protected occurrence keeps its teacher.
        // An omitted teacher_id would fall back to the target/contract teacher, so pin the protected record's teacher.
        // Same source as RescheduleSessionService::findSession(): without old_start_time it moves the first session of old_date.
        $sourceStart = $data['old_start_time'] ?? (empty($data['old_date']) ? null : ClassSession::query()->where('StudentClassID', (int) $studentClass->ID)->whereDate('SessionDate', $data['old_date'])->orderBy('id')->value('StartTime'));
        if ($locked = LearningRecordMutableOwnership::protectedRecordForSlot((int) $studentClass->ID, $data['old_date'] ?? null, $sourceStart)) {
            if (isset($data['teacher_id']) && (int) $locked->TeacherID !== (int) $data['teacher_id']) {
                return LearningRecordMutableOwnership::lockedResponse();
            }
            $data['teacher_id'] = (int) $locked->TeacherID;
        }

        $authUser = $request->attributes->get('auth_user');
        try {
            return response()->json(
                $rescheduleService->execute($data, (int) ($authUser->id ?? 0)),
                200
            );
        } catch (RescheduleSessionException $e) {
            $payload = ['message' => $e->getMessage()];
            if ($e->errorCode()) {
                $payload['code'] = $e->errorCode();
            }
            return response()->json(
                array_merge($payload, $e->context()),
                $e->httpStatus()
            );
        }
    }

    public function requestChanges(Request $request, LearningRecord $learningRecord)
    {
        $data = $request->validate([
            'DirectorID' => 'nullable|integer', // accepted for older clients, never read (reviewerUserId)
            'ReviewNote' => 'nullable|string|max:255',
        ]);
        if ($refusal = $this->campusRefusal($request, $this->campusIdForLearningRecord($learningRecord))) {
            return $refusal;
        }

        if ($learningRecord->Status === 'approved') {
            return response()->json(['message' => 'Record already approved'], 409);
        }

        $reviewerId = $this->reviewerUserId($request);
        DB::transaction(function () use ($learningRecord, $data, $reviewerId) {
            $learningRecord->Status = 'changes_requested';
            $learningRecord->ReviewNote = $data['ReviewNote'] ?? '';
            $learningRecord->ApprovedBy = $reviewerId;
            $learningRecord->ApprovedAt = null;
            $learningRecord->save();
            $this->noteToTeacher($learningRecord, $reviewerId, $data['ReviewNote'] ?? '');
        });

        return response()->json($learningRecord);
    }

    public function reject(Request $request, LearningRecord $learningRecord)
    {
        $data = $request->validate([
            'DirectorID' => 'nullable|integer', // accepted for older clients, never read (reviewerUserId)
            'ReviewNote' => 'nullable|string|max:255',
        ]);
        if ($refusal = $this->campusRefusal($request, $this->campusIdForLearningRecord($learningRecord))) {
            return $refusal;
        }

        if ($learningRecord->Status === 'approved') {
            return response()->json(['message' => 'Record already approved'], 409);
        }

        $learningRecord->Status = 'rejected';
        $learningRecord->ReviewNote = $data['ReviewNote'] ?? '';
        $learningRecord->ApprovedBy = $this->reviewerUserId($request);
        $learningRecord->ApprovedAt = null;
        $learningRecord->save();

        return response()->json($learningRecord);
    }

    /**
     * Auto-generate pending LearningRecord entries for all past ClassSessions
     * that don't yet have one, within a given branch.
     *
     * POST /api/v1/learning-records/ensure-past
     * Body: { branch_id: int }
     */
    public function ensurePastRecords(Request $request)
    {
        $branchId = (int) $request->input('branch_id', 0);
        if ($branchId <= 0) {
            return response()->json(['created' => 0]);
        }

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        if ($role !== 'super_admin' && !empty($campusIds) && !in_array($branchId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');
        $windowDays = (int) config('perfflags.learning_records_default_window_days', 90);

        $studentIds = Student::where('CampusID', $branchId)->pluck('id');
        if ($studentIds->isEmpty()) {
            return response()->json(['created' => 0]);
        }

        $classes = StudentClass::whereIn('StudentID', $studentIds)->get();
        if ($classes->isEmpty()) {
            return response()->json(['created' => 0]);
        }

        $classById = $classes->keyBy(static fn ($sc) => (int) $sc->ID);
        $sessionQuery = ClassSession::whereIn('StudentClassID', $classes->pluck('ID'))
            ->whereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted'])
            ->whereRaw("CONCAT(SessionDate, ' ', COALESCE(StartTime, '00:00:00')) <= ?", [$now]);
        if ($windowDays > 0) {
            $sessionQuery->whereDate('SessionDate', '>=', Carbon::now()->subDays($windowDays)->toDateString());
        }
        $sessions = $sessionQuery->get();
        if ($sessions->isEmpty()) {
            return response()->json(['created' => 0]);
        }

        $existingBySessionId = LearningRecord::query()
            ->whereIn('ClassSessionID', $sessions->pluck('id')->all())
            ->get()
            ->keyBy(static fn ($row) => (int) $row->ClassSessionID);

        $subjectNameMap = DB::table('Subject')->pluck('Subject_Name', 'id')->all();
        $backfill = app(LearningRecordBackfillService::class);
        $created = 0;
        // #5061 (Sentry PHP-LARAVEL-4J): one substitute lookup for the records re-synced below, not one per record.
        // Read before the loop. The loop writes only LearningRecord rows; the resolver reads them only for a flag-on makeup
        // slot (its teacher comes from the slot's latest record), so two duplicate sessions on one makeup slot could differ.
        // ponytail: rare duplicate case accepted; resolve per row there if it ever matters.
        $substitutes = SubstituteScheduleService::substitutesForOccurrences($sessions
            ->filter(fn ($cs) => $existingBySessionId->has((int) $cs->id))
            ->map(fn ($cs) => self::sessionOccurrence($cs))->filter()->values());

        foreach ($sessions as $cs) {
            $sc = $classById->get((int) $cs->StudentClassID);
            if (!$sc) {
                continue;
            }
            $courseStopped = (int) ($sc->Stop ?? 0) === 1;
            if ($courseStopped && !in_array(strtolower((string) $cs->Status), ['attended', 'late', 'absent'], true)) {
                continue;
            }

            $existing = $existingBySessionId->get((int) $cs->id);
            if ($existing && !$existing->isVoided()) {
                // Self-heal legacy drift: if record date/time no longer matches ClassSession,
                // force them back to ClassSession so CourseManagement and LearningRecords stay aligned.
                $this->syncRecordWithClassSession($existing, $cs, (int) ($sc->TeacherID ?? 0), $substitutes);
                continue;
            }

            // Single source for create + voided-restore lives in LearningRecordBackfillService
            // so interactive ensure-past and nightly backfill-missing never drift (#1078).
            if ($backfill->createPendingForSession($sc, $cs, $subjectNameMap)) {
                $created++;
            }
        }

        return response()->json(['created' => $created]);
    }

    /** @param array<string, int|null>|null $substitutes batch SubstituteScheduleService::substitutesForOccurrences() (ensure-past) */
    private function syncRecordWithClassSession(
        LearningRecord $record,
        ?ClassSession $classSession = null,
        ?int $fallbackTeacherId = null,
        ?array $substitutes = null
    ): void {
        $sessionId = (int) ($record->ClassSessionID ?? 0);
        if ($sessionId <= 0) {
            return;
        }

        $classSession = $classSession ?: ClassSession::find($sessionId);
        if (!$classSession) {
            return;
        }

        $targetDate = $this->normalizeDateValue($classSession->SessionDate);
        $targetStart = $this->normalizeTimeValue($classSession->StartTime);
        $targetEnd = $this->normalizeTimeValue($classSession->EndTime);
        $recordDate = $this->normalizeDateValue($record->SessionDate);
        $recordStart = $this->normalizeTimeValue($record->StartTime);
        $recordEnd = $this->normalizeTimeValue($record->EndTime);

        $dirty = false;

        if ((int) $record->StudentClassID !== (int) $classSession->StudentClassID) {
            $record->StudentClassID = (int) $classSession->StudentClassID;
            $dirty = true;
        }
        if ($targetDate !== $recordDate) {
            $record->SessionDate = $targetDate;
            $dirty = true;
        }
        if ($targetStart !== $recordStart) {
            $record->StartTime = $targetStart;
            $dirty = true;
        }
        if ($targetEnd !== $recordEnd) {
            $record->EndTime = $targetEnd;
            $dirty = true;
        }
        $occurrence = $substitutes !== null ? self::sessionOccurrence($classSession) : null;
        $subTid = $substitutes !== null
            ? ($occurrence ? ($substitutes[SubstituteScheduleService::occurrenceKey($occurrence['course_id'], $occurrence['date'], $occurrence['start_time'])] ?? null) : null)
            : SubstituteScheduleService::resolveSubstituteUserId(
                (int) $classSession->StudentClassID,
                $classSession->SessionDate,
                $classSession->StartTime
            );
        $contractTid = (int) ($fallbackTeacherId ?? 0);
        $effectiveTeacherId = $subTid !== null ? $subTid : max(0, $contractTid);
        // #3824: a filled+approved assessment keeps its recorded teacher; only the session mirrors heal here.
        // in-app #499: so does any taught / authored / approved / signed-in record. Only a substitute row or a mutable
        // (unperformed) placeholder may be restamped; the current contract teacher must never rewrite history.
        if ($effectiveTeacherId > 0 && (int) $record->TeacherID !== $effectiveTeacherId && !LearningRecordMutableOwnership::isFilledByTeacher($record)
            && ($subTid !== null || ($substitutes !== null
                // canFollowCurrentCourseTeacher() minus its substitute lookup: the record now sits on this session's slot,
                // whose substitute is already known to be none (#5061).
                ? !LearningRecordMutableOwnership::hasAuthorshipOrAttendanceEvidence($record)
                : LearningRecordMutableOwnership::canFollowCurrentCourseTeacher($record)))) {
            $record->TeacherID = $effectiveTeacherId;
            $dirty = true;
        }

        if ($dirty) {
            $record->save();
        }
    }

    /**
     * 正班／歷史 LR 歸屬／mutable 合約合約老師，或單堂代課老師可編輯該筆評量。
     * in-app #314: display / queue / edit must agree on actionable owner.
     */
    private function teacherIsInstructorForLearningRecord(LearningRecord $lr, int $authTeacherId): bool
    {
        return LearningRecordMutableOwnership::isActionableOwner($lr, $authTeacherId);
    }

    private function teacherAllowedToCreateLearningRecord(StudentClass $sc, ClassSession $cs, int $authTeacherId, int $payloadTeacherId): bool
    {
        if ($authTeacherId <= 0) {
            return false;
        }
        if ((int) ($sc->TeacherID ?? 0) === $authTeacherId) {
            return true;
        }
        $sub = SubstituteScheduleService::resolveSubstituteUserId((int) $sc->ID, $cs->SessionDate, $cs->StartTime);
        if ($sub !== null && $sub === $authTeacherId) {
            return true;
        }

        return $payloadTeacherId === $authTeacherId;
    }

    private function findEffectiveClassSessionForDate(int $studentClassId, string $sessionDate, ?string $startTime = null): ?ClassSession
    {
        $query = ClassSession::where('StudentClassID', $studentClassId)
            ->where('SessionDate', $sessionDate)
            ->whereNotIn('Status', ['leave', 'cancelled']);

        if ($startTime) {
            $normalizedTime = $this->normalizeProjectionTime($startTime);
            if ($normalizedTime) {
                $exact = (clone $query)->where('StartTime', $normalizedTime)->orderBy('id', 'desc')->first();
                if ($exact) {
                    return $exact;
                }
            }
        }

        return $query->orderBy('id', 'desc')->first();
    }

    public function validateSessionStartedForWrite($sessionDate, $startTime): ?\Illuminate\Http\JsonResponse
    {
        $date = $this->normalizeDateValue($sessionDate);
        $time = $this->normalizeProjectionTime($startTime);
        if (!$date) {
            return null;
        }

        try {
            $timezone = config('app.timezone', 'Asia/Taipei');
            $today = now($timezone)->toDateString();
            if ($date > $today) {
                return response()->json([
                    'message' => '課程尚未開始，請於上課時間後再填寫評量表',
                    'session_start_at' => "{$date} 00:00:00",
                ], 422);
            }
            if (!$time) {
                return null;
            }
            $sessionStartAt = Carbon::createFromFormat('Y-m-d H:i:s', "{$date} {$time}", $timezone);
            if (now($timezone)->lessThan($sessionStartAt)) {
                return response()->json([
                    'message' => '課程尚未開始，請於上課時間後再填寫評量表',
                    'session_start_at' => $sessionStartAt->toDateTimeString(),
                ], 422);
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /**
     * @return array<string, bool>
     */
    private function buildBackfillExpectedDateSet(StudentClass $studentClass): array
    {
        $startDate = $this->normalizeDateValue($studentClass->StartDate ?? null);
        $sessionCount = max(0, (int) ($studentClass->SessionCount ?? 0));
        $daysOfWeek = $this->resolveStudentClassWeekdays($studentClass);
        if (!$startDate || $sessionCount <= 0 || empty($daysOfWeek)) {
            return [];
        }

        $leaveSet = [];
        $scheduledSet = [];
        $exceptions = Schedule::whereNotNull('student_course_id')
            ->where('student_course_id', (int) $studentClass->ID)
            ->select('schedule_date', 'status')
            ->get();
        foreach ($exceptions as $row) {
            $date = $this->normalizeDateValue($row->schedule_date ?? null);
            if (!$date) {
                continue;
            }
            if ((string) $row->status === Schedule::STATUS_SUPERSEDED) {
                continue;
            }
            if ((string) $row->status === 'scheduled') {
                $scheduledSet[$date] = true;
            } else {
                $leaveSet[$date] = true;
            }
        }

        $dates = $this->computeEffectiveSessionDatesForBackfill(
            $startDate,
            $sessionCount,
            $daysOfWeek,
            $leaveSet,
            $scheduledSet
        );

        return collect($dates)->mapWithKeys(fn ($d) => [(string) $d => true])->all();
    }

    /**
     * @param array<string, bool> $expectedDateSet
     */
    private function canBackfillCreateClassSession(string $sessionDate, array $expectedDateSet): bool
    {
        $normalized = $this->normalizeDateValue($sessionDate);
        if (!$normalized) {
            return false;
        }
        if (empty($expectedDateSet)) {
            return true;
        }
        return isset($expectedDateSet[$normalized]);
    }

    /**
     * @return array{start:string,end:string}
     */
    private function resolveBackfillSlotForDate(StudentClass $studentClass, string $sessionDate): array
    {
        $isoDow = (int) Carbon::parse($sessionDate)->dayOfWeekIso;
        $pairs = [
            ['week', 'time'],
            ['week1', 'time1'],
            ['week2', 'time2'],
            ['week3', 'time3'],
            ['week4', 'time4'],
            ['week5', 'time5'],
            ['week6', 'time6'],
        ];

        $start = null;
        foreach ($pairs as [$weekField, $timeField]) {
            $dow = (int) ($studentClass->{$weekField} ?? 0);
            if ($dow !== $isoDow) {
                continue;
            }
            $start = $this->normalizeProjectionTime($studentClass->{$timeField} ?? null);
            if ($start) {
                break;
            }
        }
        if (!$start) {
            $start = $this->normalizeProjectionTime($studentClass->time ?? null)
                ?? $this->normalizeProjectionTime($studentClass->time1 ?? null)
                ?? '16:00:00';
        }

        $durationMinutes = $this->resolveBackfillDurationMinutes($studentClass);
        $end = Carbon::createFromFormat('H:i:s', $start)
            ->addMinutes($durationMinutes)
            ->format('H:i:s');

        return ['start' => $start, 'end' => $end];
    }

    private function resolveBackfillDurationMinutes(StudentClass $studentClass): int
    {
        $sessionDuration = (int) ($studentClass->SessionDuration ?? 0);
        if ($sessionDuration > 0) {
            if ($sessionDuration <= 8) {
                return $sessionDuration * 60;
            }
            if ($sessionDuration <= 12 * 60) {
                return $sessionDuration;
            }
        }

        $learnTimeId = (int) ($studentClass->LearnTimeID ?? 0);
        if ($learnTimeId > 0 && $learnTimeId <= 8) {
            return $learnTimeId * 60;
        }

        return 120;
    }

    /**
     * @param array<int> $daysOfWeek
     * @param array<string, bool> $leaveSet
     * @param array<string, bool> $scheduledSet
     * @return array<int, string>
     */
    private function computeEffectiveSessionDatesForBackfill(
        string $startDate,
        int $sessionCount,
        array $daysOfWeek,
        array $leaveSet,
        array $scheduledSet
    ): array {
        $list = [];
        if ($sessionCount <= 0 || empty($daysOfWeek)) {
            return $list;
        }

        $cursor = Carbon::parse($startDate . ' 12:00:00');
        $end = $cursor->copy()->addYears(2);
        while ($cursor->lte($end) && count($list) < $sessionCount) {
            $ymd = $cursor->toDateString();
            $dow = (int) $cursor->dayOfWeekIso;
            $isRegular = in_array($dow, $daysOfWeek, true);
            $isLeave = isset($leaveSet[$ymd]);
            $isScheduledExtra = isset($scheduledSet[$ymd]);

            if ($isRegular && !$isLeave) {
                $list[] = $ymd;
            } elseif ($isScheduledExtra && !$isRegular) {
                $list[] = $ymd;
            }

            $cursor->addDay();
        }

        return array_slice($list, 0, $sessionCount);
    }

    private function resolveRemainingSessionsForProjection(StudentClass $studentClass): int
    {
        $sessionCount = (int) ($studentClass->SessionCount ?? 0);
        $remainingSessions = $studentClass->RemainingSessions !== null
            ? max(0, (int) $studentClass->RemainingSessions)
            : null;
        $usedSessions = max(0, (int) ($studentClass->UsedSessions ?? 0));

        // 堂數制以「總堂數 - 已使用(出缺勤扣堂)」推導。
        if ($sessionCount > 0) {
            $derivedRemaining = max(0, $sessionCount - $usedSessions);

            if ($remainingSessions === null) {
                return $derivedRemaining;
            }

            return min($remainingSessions, $derivedRemaining);
        }

        return $remainingSessions ?? 0;
    }

    /**
     * 推算剩餘堂數的未來日期：
     * 起點 = 最後一筆 ClassSession 日期之後
     * 規則 = 僅依固定星期幾往未來排，不回補歷史空檔
     */
    private function projectFutureClassSessions(StudentClass $studentClass, int $count, ?string $anchorDate = null): array
    {
        if ($count <= 0) {
            return [];
        }

        $lastSession = ClassSession::where('StudentClassID', $studentClass->ID)
            ->orderBy('SessionDate', 'desc')
            ->orderBy('id', 'desc')
            ->first();

        $weekdays = $this->resolveStudentClassWeekdays($studentClass);
        $effectiveAnchor = null;
        if ($lastSession && !empty($lastSession->SessionDate)) {
            $effectiveAnchor = Carbon::parse($lastSession->SessionDate)->toDateString();
        }
        $normalizedAnchor = $anchorDate ? $this->normalizeDateValue($anchorDate) : null;
        if ($normalizedAnchor && ($effectiveAnchor === null || strcmp($normalizedAnchor, $effectiveAnchor) > 0)) {
            $effectiveAnchor = $normalizedAnchor;
        }
        if (!$effectiveAnchor) {
            return [];
        }

        if (empty($weekdays)) {
            $weekdays = [(int) Carbon::parse($effectiveAnchor)->dayOfWeekIso];
        }

        $fallbackStart = $this->normalizeProjectionTime(
            $studentClass->time1 ?? $studentClass->time ?? '16:00'
        ) ?? '16:00:00';
        $fallbackSeedSession = $lastSession ?: new ClassSession([
            'StudentClassID' => $studentClass->ID,
            'SessionDate' => $effectiveAnchor,
            'StartTime' => $fallbackStart,
            'EndTime' => null,
        ]);
        $slots = $this->resolveProjectionSlotsByWeekday($studentClass, $weekdays, $fallbackSeedSession);
        $fallbackSlot = reset($slots) ?: ['start' => $fallbackStart, 'end' => '18:00:00'];

        $existingDates = ClassSession::where('StudentClassID', $studentClass->ID)
            ->pluck('SessionDate')
            ->filter()
            ->map(fn ($d) => (string) $d)
            ->flip()
            ->all();

        $cursor = Carbon::parse($effectiveAnchor)->startOfDay()->addDay();
        $projected = [];
        $guard = 0;
        $guardMax = 4000;

        while (count($projected) < $count && $guard < $guardMax) {
            $guard++;
            $isoDow = (int) $cursor->dayOfWeekIso;
            if (!in_array($isoDow, $weekdays, true)) {
                $cursor->addDay();
                continue;
            }

            $date = $cursor->toDateString();
            if (isset($existingDates[$date])) {
                $cursor->addDay();
                continue;
            }

            $slot = $slots[$isoDow] ?? $fallbackSlot;
            app(ClassSessionMaterializationService::class)->upsertSlot([
                'StudentClassID' => $studentClass->ID,
                'SessionDate' => $date,
                'StartTime' => $slot['start'],
                'EndTime' => $slot['end'],
                'Status' => 'scheduled',
                'Note' => 'auto-projected by backfill',
            ]);

            $existingDates[$date] = true;
            $projected[] = $date;
            $cursor->addDay();
        }

        return $projected;
    }

    /**
     * @return array<int>
     */
    private function resolveStudentClassWeekdays(StudentClass $studentClass): array
    {
        $weekdays = [];
        foreach (['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'] as $field) {
            $dow = (int) ($studentClass->{$field} ?? 0);
            if ($dow >= 1 && $dow <= 7) {
                $weekdays[$dow] = $dow;
            }
        }
        ksort($weekdays);
        return array_values($weekdays);
    }

    /**
     * @param array<int> $weekdays
     * @return array<int, array{start:string,end:string}>
     */
    private function resolveProjectionSlotsByWeekday(
        StudentClass $studentClass,
        array $weekdays,
        ClassSession $fallbackSession
    ): array {
        $durationMinutes = $this->resolveProjectionDurationMinutes($studentClass, $fallbackSession);
        $fallbackStart = $this->normalizeProjectionTime($fallbackSession->StartTime) ?? '16:00:00';
        $fallbackEnd = $this->normalizeProjectionTime($fallbackSession->EndTime)
            ?? Carbon::createFromFormat('H:i:s', $fallbackStart)->addMinutes($durationMinutes)->format('H:i:s');

        $slots = [];
        foreach ($weekdays as $dow) {
            $slots[$dow] = ['start' => $fallbackStart, 'end' => $fallbackEnd];
        }

        $pairs = [
            ['week', 'time'],
            ['week1', 'time1'],
            ['week2', 'time2'],
            ['week3', 'time3'],
            ['week4', 'time4'],
            ['week5', 'time5'],
            ['week6', 'time6'],
        ];

        foreach ($pairs as [$weekField, $timeField]) {
            $dow = (int) ($studentClass->{$weekField} ?? 0);
            if ($dow < 1 || $dow > 7 || !isset($slots[$dow])) {
                continue;
            }

            $start = $this->normalizeProjectionTime($studentClass->{$timeField} ?? null)
                ?? $this->normalizeProjectionTime($studentClass->time ?? null)
                ?? $fallbackStart;

            $end = Carbon::createFromFormat('H:i:s', $start)
                ->addMinutes($durationMinutes)
                ->format('H:i:s');

            $slots[$dow] = ['start' => $start, 'end' => $end];
        }

        return $slots;
    }

    private function resolveProjectionDurationMinutes(StudentClass $studentClass, ClassSession $fallbackSession): int
    {
        $fallbackStart = $this->normalizeProjectionTime($fallbackSession->StartTime);
        $fallbackEnd = $this->normalizeProjectionTime($fallbackSession->EndTime);
        if ($fallbackStart && $fallbackEnd) {
            try {
                $start = Carbon::createFromFormat('H:i:s', $fallbackStart);
                $end = Carbon::createFromFormat('H:i:s', $fallbackEnd);
                if ($end->lessThanOrEqualTo($start)) {
                    $end->addDay();
                }
                $diff = (int) $start->diffInMinutes($end);
                if ($diff > 0 && $diff <= 12 * 60) {
                    return $diff;
                }
            } catch (\Throwable $e) {
                // ignore and continue fallback rules
            }
        }

        $sessionDuration = (int) ($studentClass->SessionDuration ?? 0);
        if ($sessionDuration > 0) {
            if ($sessionDuration <= 8) {
                return $sessionDuration * 60;
            }
            if ($sessionDuration <= 12 * 60) {
                return $sessionDuration;
            }
        }

        $learnTimeId = (int) ($studentClass->LearnTimeID ?? 0);
        if ($learnTimeId > 0 && $learnTimeId <= 8) {
            return $learnTimeId * 60;
        }

        return 120;
    }

    private function normalizeProjectionTime($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }
        if (preg_match('/^\d{1,2}:\d{2}$/', $str)) {
            [$h, $m] = explode(':', $str);
            return sprintf('%02d:%02d:00', (int) $h, (int) $m);
        }
        if (preg_match('/^\d{1,2}:\d{2}:\d{2}$/', $str)) {
            [$h, $m, $s] = explode(':', $str);
            return sprintf(
                '%02d:%02d:%02d',
                (int) $h,
                (int) $m,
                (int) $s
            );
        }
        try {
            return Carbon::parse($str)->format('H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function normalizeDateValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function normalizeTimeValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }
        return substr($str, 0, 5);
    }

    /**
     * Batch-compute session numbers for a collection of LearningRecords.
     *
     * For each record's StudentClass, all ClassSessions are ordered chronologically.
     * Non-leave/non-cancelled sessions are numbered sequentially (1, 2, 3…).
     * Leave/cancelled sessions get null (they don't occupy a slot).
     *
     * @param  \Illuminate\Support\Collection  $records  Collection of LearningRecord models
     * @return array<int, int|null>  Map of LearningRecord.id => session_number (null if not determinable)
     */
    public static function batchSessionNumbers($records): array
    {
        $skipStatuses = ['cancelled', 'leave', 'leave_adjusted', 'excused'];

        $classSessionIds = $records->pluck('ClassSessionID')->filter()->unique()->values();
        if ($classSessionIds->isEmpty()) {
            return [];
        }

        $studentClassIds = $records->pluck('StudentClassID')->filter()->unique()->values();
        if ($studentClassIds->isEmpty()) {
            return [];
        }

        $allSessions = ClassSession::whereIn('StudentClassID', $studentClassIds)
            ->orderBy('SessionDate', 'asc')
            ->orderBy('StartTime', 'asc')
            ->orderBy('id', 'asc')
            ->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'Status']);

        // Build map: classSessionId => session_number per StudentClassID
        $sessionNumberMap = [];
        $grouped = $allSessions->groupBy('StudentClassID');
        foreach ($grouped as $scId => $sessions) {
            $num = 0;
            foreach ($sessions as $cs) {
                $status = strtolower(trim((string) ($cs->Status ?? '')));
                $isSkip = in_array($status, $skipStatuses, true);
                if (!$isSkip) {
                    $num++;
                }
                $sessionNumberMap[(int) $cs->id] = $isSkip ? null : $num;
            }
        }

        $result = [];
        foreach ($records as $rec) {
            $csId = (int) ($rec->ClassSessionID ?? 0);
            $result[(int) $rec->id] = $csId > 0 ? ($sessionNumberMap[$csId] ?? null) : null;
        }

        return $result;
    }
}
