<?php

namespace App\Http\Controllers;

use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\LearningRecordTeacherChange;
use App\Models\Notification;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\OccurrenceAssignmentService;
use App\Services\SubstituteService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * SubstituteController — 代課流程 UX 優化（PRD 9c058f19）
 *
 * - GET  /api/v1/teachers/{id}/availability            跨分校忙碌時段
 * - POST /api/v1/class-sessions/{id}/substitute/undo   時間窗內撤銷代課
 * - GET  /api/v1/substitutes/recent                    近 7 天代課記錄（主任儀表板）
 */
class SubstituteController extends Controller
{
    /**
     * Undo 時間窗設計（業界 Gmail Undo Send 模式）：
     *  - UI countdown = SystemSetting.substitute.undo_window_seconds（預設 5 秒）
     *  - Server grace = UI + SERVER_GRACE_SECONDS，容忍網路/時鐘偏差
     *  - 允許值：5 / 10 / 20 / 30
     */
    public const ALLOWED_UNDO_WINDOWS = [5, 10, 20, 30];
    public const DEFAULT_UNDO_WINDOW_SECONDS = 5;
    public const SERVER_GRACE_SECONDS = 60;
    public const SETTING_KEY = 'substitute.undo_window_seconds';

    public static function resolveUiUndoWindow(): int
    {
        $raw = (int) SystemSetting::get(self::SETTING_KEY, self::DEFAULT_UNDO_WINDOW_SECONDS);
        return in_array($raw, self::ALLOWED_UNDO_WINDOWS, true) ? $raw : self::DEFAULT_UNDO_WINDOW_SECONDS;
    }

    public static function resolveServerUndoWindow(): int
    {
        return self::resolveUiUndoWindow() + self::SERVER_GRACE_SECONDS;
    }

    /** Roles that may read a teacher's busy slots (single and batch availability). */
    private const AVAILABILITY_ROLES = ['director', 'super_admin', 'admin', 'teacher_admin'];

    /** Cap on one batch availability request (#5061); the day view shows far fewer teacher columns. */
    public const AVAILABILITY_BATCH_MAX = 30;

    private const AVAILABILITY_RULES = [
        'date' => 'required|date',
        'exclude_student_id' => 'nullable|integer|min:1',
        // Optional, non-PII context used only to correlate a future
        // reproduction with the exact availability check.
        'class_type' => 'nullable|string|max:40',
        'start_time' => 'nullable|date_format:H:i',
        'end_time' => 'nullable|date_format:H:i',
    ];

    public function availability(Request $request, int $teacherId)
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, self::AVAILABILITY_ROLES, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate(self::AVAILABILITY_RULES);

        // 授權：對象老師必須綁定任一 operator 管理分校
        if ($this->availabilityScopedTeacherIds($request, [$teacherId]) === []) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $decision = $this->availabilityDecision($teacherId, $data);
        Log::info('substitute.availability_decision', ['trace_id' => $request->attributes->get('trace_id')] + $decision['log']);

        return response()->json($decision['payload']);
    }

    /**
     * #5061 (Sentry PHP-LARAVEL-3C): the calendar day view's cross-campus hints in one request instead of one per teacher.
     * Each id passes exactly the single route's campus check; an id the single route would refuse (403) is dropped.
     * Logs once per batch.
     *
     * The busy slots of all scoped teachers come from one batched read (#6417), through the same rule the write guard uses.
     */
    public function availabilityBatch(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, self::AVAILABILITY_ROLES, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate(self::AVAILABILITY_RULES + [
            'teacher_ids' => 'required|array|min:1|max:' . self::AVAILABILITY_BATCH_MAX,
            'teacher_ids.*' => 'required|integer|min:1',
        ]);
        $requested = array_values(array_unique(array_map('intval', $data['teacher_ids'])));
        $allowed = $this->availabilityScopedTeacherIds($request, $requested);

        // #6417 (Sentry PHP-LARAVEL-5J): read the day's sources once for every scoped teacher, not once per teacher.
        $busyByTeacher = app(SubstituteService::class)->busySlotsWithCapacityByTeacher($allowed, $data['date'], [],
            isset($data['exclude_student_id']) ? (int) $data['exclude_student_id'] : null);
        $teachers = [];
        $logs = [];
        foreach ($allowed as $teacherId) {
            $decision = $this->availabilityDecision($teacherId, $data, $busyByTeacher[$teacherId] ?? []);
            $teachers[] = $decision['payload'];
            $logs[] = $decision['log'];
        }
        Log::info('substitute.availability_batch_decision', [
            'trace_id' => $request->attributes->get('trace_id'),
            'requested_teacher_count' => count($requested),
            'dropped_teacher_ids' => array_values(array_diff($requested, $allowed)),
            'decisions' => $logs,
        ]);

        return response()->json([
            'date' => Carbon::parse($data['date'])->toDateString(),
            'teachers' => $teachers,
        ]);
    }

    /**
     * The ids (in request order) the single availability route would serve: with ?teaching_campus_id (#5776) only
     * teachers bound to that verified partner campus; otherwise super_admin sees any teacher and everyone else only
     * teachers bound to one of their managed campuses (no campus list = none).
     *
     * @param  list<int>  $teacherIds
     * @return list<int>
     */
    private function availabilityScopedTeacherIds(Request $request, array $teacherIds): array
    {
        $role = $request->attributes->get('auth_role');
        $managedCampusIds = $role === 'super_admin'
            ? []
            : array_map('intval', $request->attributes->get('auth_campus_ids', []));
        // 授權：對象老師必須綁定任一 operator 管理分校；或透過已驗證的合作上課分校查詢（#5776）
        if ($request->filled('teaching_campus_id')) {
            $partnerCampusId = \App\Support\TeachingCampus::pickerCampus($request);
            if ($partnerCampusId === null) {
                return [];
            }
            $managedCampusIds = [$partnerCampusId];
        } elseif ($role === 'super_admin') {
            return $teacherIds;
        } elseif (empty($managedCampusIds)) {
            return [];
        }
        $bound = UserCampus::whereIn('UserID', $teacherIds)
            ->whereIn('CampusID', $managedCampusIds)
            ->pluck('UserID')
            ->map(fn ($id) => (int) $id)
            ->flip();

        return array_values(array_filter($teacherIds, fn (int $id) => $bound->has($id)));
    }

    /**
     * One teacher's availability answer and its decision log context (no trace id).
     *
     * @return array{payload: array<string, mixed>, log: array<string, mixed>}
     */
    private function availabilityDecision(int $teacherId, array $data, ?array $busy = null): array
    {
        $svc = app(SubstituteService::class);

        // FR-005: use capacity-aware method so frontend can distinguish
        // "teacher has room" vs "teacher is truly full" without holding its own capacity map.
        // in-app #203：代課挑選時排除「同一學生」既有佔用，避免續約雙軌／自撞假衝堂。
        $excludeStudentId = isset($data['exclude_student_id']) ? (int) $data['exclude_student_id'] : null;
        $busy ??= $svc->collectTeacherBusySlotsWithCapacity(
            $teacherId,
            $data['date'],
            [],
            $excludeStudentId
        );

        // PRD 第 9 節 Info Disclosure：不含學生姓名 / 課程 ID 等 PII。
        // 新增 class_type（enum，無 PII）與 remaining_capacity（整數）供前端容量判斷。
        // #4368: `occupant` is a response-local number (same number = same student), not a student id, so the picker can count
        // distinct students in the requested span the way the write guard does.
        $ordinals = [];
        $response = array_map(static function ($s) use (&$ordinals) {
            return [
                'start_time'         => $s['start_time'],
                'end_time'           => $s['end_time'],
                'campus_id'          => (int) $s['campus_id'],
                // Campuses that are not "another campus" to this slot's (perfflags.clash_exempt_campus_pairs); ids only.
                'same_site_campus_ids' => \App\Support\TeachingCampus::sameSiteIds((int) $s['campus_id']),
                'class_type'         => (string) ($s['class_type']),
                'remaining_capacity' => (int) ($s['remaining_capacity']),
                'one_on_three'       => (bool) $s['one_on_three'],
                'occupant'           => $ordinals[$s['occupant_key']] ??= count($ordinals) + 1,
            ];
        }, $busy);

        // #265: preserve enough decision context to reconstruct a future
        // capacity mismatch. The diagnostic IDs stay in the existing log only;
        // the public response remains free of student/course identifiers.
        $diagnosticSlots = array_map(static fn ($s) => [
            'start_time'          => $s['start_time'],
            'end_time'            => $s['end_time'],
            'campus_id'           => (int) $s['campus_id'],
            'class_type'          => (string) ($s['class_type']),
            'configured_capacity' => (int) ($s['configured_capacity']),
            'occupied_capacity'   => (int) ($s['occupied_capacity']),
            'remaining_capacity'  => (int) ($s['remaining_capacity']),
            'course_ids'          => array_values(array_map('intval', $s['course_ids'])),
            'class_session_ids'   => array_values(array_map('intval', $s['class_session_ids'])),
            'schedule_ids'        => array_values(array_map('intval', $s['schedule_ids'])),
            'source_types'        => array_values(array_map('strval', $s['source_types'])),
        ], $busy);
        $campusIds = array_values(array_unique(array_map(
            static fn (array $slot): int => (int) $slot['campus_id'],
            $diagnosticSlots
        )));
        sort($campusIds, SORT_NUMERIC);
        $date = Carbon::parse($data['date'])->toDateString();

        return [
            'payload' => [
                'teacher_id' => $teacherId,
                'date' => $date,
                'busy_slots' => $response,
            ],
            'log' => [
                'teacher_id' => $teacherId,
                'date' => $date,
                'campus_ids' => $campusIds,
                'period' => [
                    'date' => $date,
                    'start_time' => $data['start_time'] ?? null,
                    'end_time' => $data['end_time'] ?? null,
                ],
                'requested_class_type' => $data['class_type'] ?? null,
                'requested_start_time' => $data['start_time'] ?? null,
                'requested_end_time' => $data['end_time'] ?? null,
                'exclude_student_present' => $excludeStudentId !== null,
                'decision' => count($diagnosticSlots) > 0 ? 'occupied_slots_found' : 'no_occupied_slot',
                'result' => 'ok',
                'busy_slot_count' => count($response),
                'busy_slots' => $diagnosticSlots,
            ],
        ];
    }

    public function undo(Request $request, int $classSessionId)
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'super_admin', 'admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $session = ClassSession::find($classSessionId);
        if (!$session) {
            return response()->json(['message' => '找不到該堂次'], 404);
        }

        $studentClass = StudentClass::find($session->StudentClassID);
        if (!$studentClass) {
            return response()->json(['message' => '找不到對應課程'], 404);
        }

        $student = Student::find($studentClass->StudentID);
        if (!$student) {
            return response()->json(['message' => '找不到學生資料'], 422);
        }

        $campusId = (int) ($student->CampusID ?? 0);
        $managedCampusIds = $role === 'super_admin' ? [] : array_map('intval', $request->attributes->get('auth_campus_ids', []));
        if (!empty($managedCampusIds) && !in_array($campusId, $managedCampusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        try {
            $sessionDate = Carbon::parse($session->SessionDate)->toDateString();
        } catch (\Throwable $e) {
            return response()->json(['message' => '堂次日期格式無效'], 422);
        }

        // 找到最近一次的代課通知（作為時間窗依據）
        $lastNotification = Notification::where('Type', 'substitute')
            ->where('SourceType', 'ClassSession')
            ->where('SourceID', $classSessionId)
            ->orderBy('id', 'desc')
            ->first();
        if (!$lastNotification) {
            return response()->json(['message' => '找不到可撤銷的代課記錄'], 404);
        }
        if ($lastNotification->ResolvedAt) {
            return response()->json(['message' => '此代課已被撤銷'], 409);
        }

        // A notification id is reused across substitutions. Bind the new client to its exact revision.
        $expected = $request->validate(['substitution_revision' => 'sometimes|required|uuid'])['substitution_revision'] ?? null;
        $revision = $lastNotification->Payload['substitution_revision'] ?? null;
        if ($expected !== null && $expected !== $revision) {
            return $this->substitutionChanged();
        }
        $createdAt = $lastNotification->created_at ? Carbon::parse($lastNotification->created_at) : null;
        $windowStart = $expected !== null && isset($lastNotification->Payload['substituted_at'])
            ? Carbon::parse($lastNotification->Payload['substituted_at']) : $createdAt;
        $serverWindow = self::resolveServerUndoWindow();
        if ($windowStart && (int) $windowStart->diffInSeconds(now(), true) > $serverWindow) {
            return response()->json([
                'message' => '已超過可撤銷時間窗',
                'server_window_seconds' => $serverWindow,
            ], 410);
        }

        // #6530: that substitution moved the lesson to the teacher's own subject in the same shared pool. Restoring
        // the old teacher here would leave them on the other subject's course, so this is not a plain undo any more.
        if ($createdAt && DB::table('class_session_reassignments')->where('class_session_id', $classSessionId)
            ->where('created_at', '>=', $createdAt->copy()->startOfSecond())->exists()) {
            return response()->json(['message' => '這堂的科目已被調整過，不能直接回復代課。請回報由系統管理員處理。'], 409);
        }

        $payload = is_array($lastNotification->Payload) ? $lastNotification->Payload : [];
        $operatorOfCreate = (int) ($payload['operator_id'] ?? 0);
        $authUser = $request->attributes->get('auth_user');
        $currentOperatorId = (int) ($authUser->id ?? 0);
        // Undo 僅限原操作者或同分校另一位 director（跨分校主任可撤銷自己管理分校的操作）
        if ($operatorOfCreate > 0 && $currentOperatorId !== $operatorOfCreate) {
            if ($role !== 'super_admin' && !in_array($campusId, $managedCampusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $oldTeacherId = (int) ($payload['old_teacher_id'] ?? 0);
        $newTeacherId = (int) ($payload['new_teacher_id'] ?? 0);
        $courseId = (int) $studentClass->ID;
        $startTime = $this->hhmm($session->StartTime);

        // PRD f0cce4d5 FR-008：若本次代課含「換時間」，需同時還原 ClassSession 的原始日期/時間。
        // 原始時間由 createParentNotification 在成功時寫入 Payload；無此欄位時視為純代課（回歸）。
        $operationType = (string) ($payload['operation_type'] ?? 'substitute');
        $origDate = trim((string) ($payload['original_session_date'] ?? ''));
        $origStart = $this->hhmm($payload['original_start_time'] ?? '');
        $origEnd = $this->hhmm($payload['original_end_time'] ?? '');
        $shouldRestoreTime = $operationType === 'substitute_with_reschedule'
            && $origDate !== '' && $origStart !== '' && $origEnd !== ''
            && ($origDate !== $sessionDate || $origStart !== $startTime || $origEnd !== $this->hhmm($session->EndTime));

        $protectedLr = \App\Support\LearningRecordMutableOwnership::protectedRecordForSession((int) $session->id);
        if ($protectedLr && ($oldTeacherId <= 0 || (int) $protectedLr->TeacherID !== $oldTeacherId)) {
            return \App\Support\LearningRecordMutableOwnership::lockedResponse(); // #3824; undo back to the author is fine
        }

        try {
            $result = DB::transaction(function () use (
                $session, $courseId, $sessionDate, $startTime, $oldTeacherId, $newTeacherId,
                $lastNotification, $currentOperatorId, $payload, $revision,
                $shouldRestoreTime, $origDate, $origStart, $origEnd, $campusId, $studentClass, $expected
            ) {
                $guard = app(\App\Services\SubstituteUndoGuard::class);
                $course = $guard->lockCourse($studentClass, $oldTeacherId);
                $restore = $shouldRestoreTime ? ['date' => $origDate, 'start' => $origStart, 'end' => $origEnd] : null;
                $locked = ClassSession::query()->whereKey($session->id)->lockForUpdate()->first();
                $latest = Notification::query()->where('Type', 'substitute')->where('SourceType', 'ClassSession')
                    ->where('SourceID', $session->id)->latest('id')->lockForUpdate()->first();
                if (!$locked || $locked->getRawOriginal() !== $session->getRawOriginal()
                    || !$latest || !$latest->is($lastNotification) || $latest->ResolvedAt
                    || ($latest->Payload['substitution_revision'] ?? null) !== $revision
                    || $latest->Payload !== $payload || !$course
                    || !$guard->matches($course, $locked, $payload, $campusId, $expected !== null)) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException($this->substitutionChanged());
                }
                if (!$guard->available($course, $locked, $restore, $payload['original_slot_context'] ?? null)) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                        'code' => 'schedule_conflict', 'message' => '原時段已有其他安排，未復原。請重新整理課表再選擇可用時段。',
                    ], 409));
                }
                \App\Support\LearningRecordMutableOwnership::assertTeacherChangeAllowed((int) $session->id, $oldTeacherId); // #3824
                // TD-076 B1: one writer restores the live row (and slot); fall back to the legacy pair.
                $rescheduled = null;
                $scheduledRow = OccurrenceAssignmentService::handles($session, $campusId)
                    ? app(OccurrenceAssignmentService::class)->restoreContractTeacher(
                        $session,
                        $currentOperatorId ?: null,
                        $restore
                    )
                    : null;
                if (!$scheduledRow) {
                    $assigned = OccurrenceAssignmentService::lockSingleAssignment($locked);
                    if ($assigned && $assigned->original_schedule_id && (int) $assigned->teacher_id === $newTeacherId) {
                        $anchor = Schedule::whereKey($assigned->original_schedule_id)
                            ->where('student_course_id', $courseId)->where('schedule_date', $sessionDate)
                            ->where('branch_id', $assigned->branch_id)
                            ->where('status', 'rescheduled')->lockForUpdate()->first();
                        if (!$anchor || Schedule::where('original_schedule_id', $anchor->id)
                            ->where('id', '<>', $assigned->id)->lockForUpdate()->exists()) {
                            throw new \Illuminate\Http\Exceptions\HttpResponseException($this->substitutionChanged());
                        }
                        $scheduledRow = $assigned;
                        if ($this->hhmm($anchor->start_time) === $startTime) {
                            $scheduledRow->delete();
                            $anchor->delete();
                            $rescheduled = $anchor;
                        } elseif (!$shouldRestoreTime) {
                            // A pure substitution reused the earlier move's target. Keep the move and restore its teacher.
                            $scheduledRow->update(['teacher_id' => $oldTeacherId ?: null]);
                        } else {
                            throw new \Illuminate\Http\Exceptions\HttpResponseException($this->substitutionChanged());
                        }
                    }
                }

                // 回復 LearningRecord.TeacherID（若有）
                $lrTable = (new LearningRecord())->getTable();
                $lrRowQuery = DB::table($lrTable)->where('ClassSessionID', $session->id);
                if (Schema::hasColumn($lrTable, 'VoidedAt')) {
                    $lrRowQuery->whereNull('VoidedAt');
                }
                $lrRow = $lrRowQuery->lockForUpdate()->first();
                $lrTeacher = (int) ($lrRow->TeacherID ?? 0);
                if ($lrRow && $oldTeacherId === 0 && $lrTeacher > 0 && $lrTeacher !== $newTeacherId) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException($this->substitutionChanged());
                }
                if ($lrRow && ($oldTeacherId > 0 || $lrTeacher === $newTeacherId)) {
                    $lrUpdate = [
                        'TeacherID' => $oldTeacherId,
                        'updated_at' => now(),
                    ];
                    // 合併代課+換時的 Undo：同步還原 LR 的時間欄位
                    if ($shouldRestoreTime) {
                        $lrUpdate['SessionDate'] = $origDate;
                        $lrUpdate['StartTime'] = $origStart;
                        $lrUpdate['EndTime'] = $origEnd;
                    }
                    DB::table($lrTable)->where('id', (int) $lrRow->id)->update($lrUpdate);
                    if (Schema::hasTable('learning_record_teacher_changes')) {
                        try {
                            LearningRecordTeacherChange::create([
                                'learning_record_id' => (int) $lrRow->id,
                                'old_teacher_id' => $newTeacherId > 0 ? $newTeacherId : null,
                                'new_teacher_id' => $oldTeacherId,
                                'changed_by' => $currentOperatorId,
                                'reason' => $shouldRestoreTime ? '代課+換時撤銷（Undo）' : '代課撤銷（Undo）',
                            ]);
                        } catch (\Throwable $e) {
                            Log::warning('substitute_undo: audit write skipped', ['message' => $e->getMessage()]);
                        }
                    }
                } elseif ($lrRow && $shouldRestoreTime) {
                    // 未指派的評量仍需同步還原時間。
                    DB::table($lrTable)->where('id', (int) $lrRow->id)->update([
                        'SessionDate' => $origDate,
                        'StartTime' => $origStart,
                        'EndTime' => $origEnd,
                        'updated_at' => now(),
                    ]);
                }

                // PRD f0cce4d5 FR-008：還原 ClassSession 時間欄位
                if ($shouldRestoreTime) {
                    // #1161: the original slot may have been reused since the substitute
                    // moved this session away; don't revert onto an occupied active slot
                    // (would 1062 under uq_class_session_slot). Surface a clear 422.
                    app(\App\Services\ClassSessionMaterializationService::class)->assertSlotAvailable(
                        (int) $session->StudentClassID,
                        $origDate,
                        $origStart,
                        (int) $session->id
                    );
                    $session->SessionDate = $origDate;
                    $session->StartTime = $origStart;
                    $session->EndTime = $origEnd;
                    $session->save();
                }

                // 作廢通知（FR-011）
                $newPayload = $payload;
                $newPayload['voided'] = true;
                $newPayload['voided_by'] = $currentOperatorId;
                $newPayload['voided_at_ms'] = (int) round(microtime(true) * 1000);
                $lastNotification->Payload = $newPayload;
                $lastNotification->ResolvedAt = now();
                $lastNotification->save();

                return [
                    'reverted_scheduled_id' => $scheduledRow ? (int) $scheduledRow->id : null,
                    'reverted_rescheduled_id' => $rescheduled ? (int) $rescheduled->id : null,
                    'restored_teacher_id' => $oldTeacherId,
                    'restored_time' => $shouldRestoreTime,
                    'restored_session_date' => $shouldRestoreTime ? $origDate : null,
                    'restored_start_time' => $shouldRestoreTime ? $origStart : null,
                    'restored_end_time' => $shouldRestoreTime ? $origEnd : null,
                    'voided_notification_id' => (int) $lastNotification->id,
                ];
            });
        } catch (\App\Exceptions\SlotOccupiedException $e) {
            // #1161: reverting onto an occupied slot is an expected domain outcome.
            return response()->json($e->toResponseArray(), 422);
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            return $e->getResponse(); // #3824 transactional recheck: keep the 409
        } catch (\App\Exceptions\ApprovedAssessmentTeacherLockedException $e) {
            return response()->json($e->toResponseArray(), 409);
        } catch (\Throwable $e) {
            Log::error('[substitute_undo] failed', [
                'class_session_id' => $classSessionId,
                'message' => $e->getMessage(),
            ]);

            return response()->json(['message' => '代課撤銷失敗，請稍後再試'], 500);
        }

        Log::info('[substitute_undo] applied', array_merge($result, [
            'class_session_id' => $classSessionId,
            'operator_id' => $currentOperatorId,
            'original_operator_id' => $operatorOfCreate,
            'campus_id' => $campusId,
        ]));

        return response()->json([
            'message' => '已復原代課',
            'substitution_revision' => $revision,
            'class_session_id' => $classSessionId,
        ] + $result);
    }

    private function substitutionChanged(): \Illuminate\Http\JsonResponse
    {
        return response()->json(['code' => 'substitution_changed', 'message' => '這堂課已有更新，請重新載入課表再確認。'], 409);
    }

    /**
     * GET /api/v1/system/settings/substitute-undo
     * 任何已登入 director+ 可讀，用來驅動前端 ToastWithUndo 的倒數時間。
     */
    public function getUndoSetting(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'super_admin', 'admin', 'teacher_admin', 'teacher'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return response()->json([
            'undo_window_seconds' => self::resolveUiUndoWindow(),
            'server_window_seconds' => self::resolveServerUndoWindow(),
            'allowed_values' => self::ALLOWED_UNDO_WINDOWS,
            'default' => self::DEFAULT_UNDO_WINDOW_SECONDS,
        ]);
    }

    /**
     * PUT /api/v1/system/settings/substitute-undo
     * 僅 super_admin 可改；value 必須為 ALLOWED_UNDO_WINDOWS 之一（Gmail Undo Send 模式）。
     */
    public function setUndoSetting(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        if ($role !== 'super_admin') {
            return response()->json(['message' => 'Forbidden — 僅 super_admin 可調整全域設定'], 403);
        }

        $data = $request->validate([
            'undo_window_seconds' => 'required|integer|in:'.implode(',', self::ALLOWED_UNDO_WINDOWS),
        ]);

        SystemSetting::set(self::SETTING_KEY, (string) $data['undo_window_seconds']);

        $operator = $request->attributes->get('auth_user');
        Log::info('[substitute_undo_setting_changed]', [
            'operator_id' => $operator->id ?? null,
            'new_value' => (int) $data['undo_window_seconds'],
        ]);

        return response()->json([
            'message' => '已更新 Undo 時間窗設定',
            'undo_window_seconds' => (int) $data['undo_window_seconds'],
            'server_window_seconds' => self::resolveServerUndoWindow(),
        ]);
    }

    public function recent(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'super_admin', 'admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $managedCampusIds = $role === 'super_admin' ? [] : array_map('intval', $request->attributes->get('auth_campus_ids', []));
        $branchId = (int) $request->input('branch_id', 0);
        if ($branchId > 0) {
            if ($role !== 'super_admin' && !in_array($branchId, $managedCampusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $scopeCampusIds = [$branchId];
        } else {
            $scopeCampusIds = $managedCampusIds;
        }

        $since = now()->subDays(7);
        $query = Notification::where('Type', 'substitute')
            ->where('created_at', '>=', $since)
            ->whereNull('ResolvedAt')
            ->orderBy('id', 'desc')
            ->limit(50);
        if (!empty($scopeCampusIds)) {
            $query->whereIn('CampusID', $scopeCampusIds);
        }
        $rows = $query->get();

        $items = $rows->map(function (Notification $n) {
            $p = is_array($n->Payload) ? $n->Payload : [];

            return [
                'id' => (int) $n->id,
                'class_session_id' => (int) ($n->SourceID ?? 0),
                'campus_id' => (int) $n->CampusID,
                'student_id' => $p['student_id'] ?? null,
                'student_name' => (string) ($p['student_name'] ?? ''),
                'subject' => (string) ($p['subject'] ?? ''),
                'session_date' => (string) ($p['session_date'] ?? ''),
                'start_time' => (string) ($p['start_time'] ?? ''),
                'end_time' => (string) ($p['end_time'] ?? ''),
                'old_teacher_id' => $p['old_teacher_id'] ?? null,
                'old_teacher_name' => (string) ($p['old_teacher_name'] ?? ''),
                'new_teacher_id' => $p['new_teacher_id'] ?? null,
                'new_teacher_name' => (string) ($p['new_teacher_name'] ?? ''),
                'reason' => (string) ($p['reason'] ?? ''),
                'cross_campus' => (bool) ($p['cross_campus'] ?? false),
                // PRD f0cce4d5 P1：儀表板顯示「含換時」chip 的資料來源
                'operation_type' => (string) ($p['operation_type'] ?? 'substitute'),
                'original_session_date' => (string) ($p['original_session_date'] ?? ''),
                'original_start_time' => (string) ($p['original_start_time'] ?? ''),
                'original_end_time' => (string) ($p['original_end_time'] ?? ''),
                'created_at' => optional($n->created_at)->toIso8601String(),
            ];
        })->values()->all();

        return response()->json([
            'items' => $items,
            'total' => count($items),
            'since' => $since->toIso8601String(),
        ]);
    }

    private function hhmm($value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof \Carbon\CarbonInterface) {
            return $value->format('H:i');
        }
        $s = trim((string) $value);
        if ($s === '') {
            return '';
        }
        if (preg_match('/(\d{1,2}):(\d{2})(?::\d{2})?/', $s, $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return $s;
    }
}
