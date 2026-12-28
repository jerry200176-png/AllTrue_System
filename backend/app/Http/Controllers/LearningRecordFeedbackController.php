<?php

namespace App\Http\Controllers;

use App\Exceptions\FeedbackBusy;
use App\Models\LearningRecord;
use App\Models\LearningRecordFeedback;
use App\Models\LearningRecordFeedbackReply;
use App\Models\ParentSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\LearningRecordFeedbackScope;
use App\Services\FeedbackPushNotifier;
use App\Services\ParentBinding\ParentGuardianAccessService;
use App\Services\ParentFeedbackAwaitingService;
use App\Services\StudentIdentityService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LearningRecordFeedbackController extends Controller
{
    public function parentShow(Request $request, LearningRecord $learningRecord)
    {
        return $this->withFeedbackLocks(fn () => $this->parentShowLocked($request, $learningRecord));
    }

    private function parentShowLocked(Request $request, LearningRecord $learningRecord)
    {
        $session = $this->resolveParentSession($request);
        if (!$session) return response()->json(['message' => 'Unauthorized'], 401);
        $auth = $this->authorizeParentRecord($session, $learningRecord);
        if (!is_array($auth)) return $auth;

        $feedback = $auth['feedback'];
        // 先以「讀取前」狀態組出回應（含新回覆紅點），再標記家長已讀，避免清掉本次紅點。
        $payload = $this->formatParentFeedback($feedback);
        if ($feedback) {
            DB::table($feedback->getTable())->where('id', $feedback->id)->update(['last_read_by_parent_at' => now()]);
        }

        return response()->json(['feedback' => $payload]);
    }

    /**
     * 家長追問：在既有回饋上追加一則家長回覆，並 touch feedback 讓員工重新未讀。
     */
    public function parentReply(Request $request, LearningRecord $learningRecord)
    {
        return $this->withFeedbackLocks(fn () => $this->parentReplyLocked($request, $learningRecord));
    }

    private function parentReplyLocked(Request $request, LearningRecord $learningRecord)
    {
        $session = $this->resolveParentSession($request);
        if (!$session) return response()->json(['message' => 'Unauthorized'], 401);
        $auth = $this->authorizeParentRecord($session, $learningRecord, true);
        if (!is_array($auth)) return $auth;

        $feedback = $auth['feedback'];
        if (!$feedback) {
            return response()->json(['message' => '尚未有回饋可回覆，請先送出回饋'], 409);
        }

        $content = trim((string) $request->input('content', ''));
        if ($content === '' || mb_strlen($content) > 500) {
            return response()->json(['message' => '內容需為 1-500 字'], 422);
        }

        $reply = LearningRecordFeedbackReply::create([
            'feedback_id' => $feedback->id,
            'author_user_id' => null,
            'author_role' => 'parent',
            'parent_session_id' => $session->id,
            'content' => $content,
        ]);

        // 家長追問 → touch updated_at 觸發員工未讀；家長自己視為已讀；清掉先前「不需回覆」標記。
        DB::table($feedback->getTable())
            ->where('id', $feedback->id)
            ->update([
                'updated_at' => now(),
                'last_read_by_parent_at' => now(),
                'awaiting_dismissed_at' => null,
                'awaiting_dismissed_by' => null,
            ]);

        $this->notifyAfterCommit($feedback, app(FeedbackPushNotifier::class)->notifyParentReplied(...));

        return response()->json([
            'reply' => $this->formatReply($reply),
            'message' => '已送出',
        ]);
    }

    /**
     * 員工（老師/主任）回覆家長。不 touch updated_at（避免讓其他員工產生假未讀）；
     * 家長端紅點改以「員工回覆 created_at > last_read_by_parent_at」判定。
     */
    public function staffReply(Request $request, LearningRecordFeedback $feedback)
    {
        return $this->withFeedbackLocks(fn () => $this->staffReplyLocked($request, $feedback));
    }

    private function staffReplyLocked(Request $request, LearningRecordFeedback $feedback)
    {
        $feedback = $this->lockedStaffFeedback($request, $feedback);
        if (!$feedback instanceof LearningRecordFeedback) return $feedback;

        $content = trim((string) $request->input('content', ''));
        if ($content === '' || mb_strlen($content) > 1000) {
            return response()->json(['message' => '回覆內容需為 1-1000 字'], 422);
        }

        $role = (string) $request->attributes->get('auth_role');
        $authUser = $request->attributes->get('auth_user');
        $replierRole = $role === 'teacher' ? 'teacher' : 'director';

        $reply = LearningRecordFeedbackReply::create([
            'feedback_id' => $feedback->id,
            'author_user_id' => $authUser ? (int) $authUser->id : null,
            'author_role' => $replierRole,
            'content' => $content,
        ]);

        // 回覆者該角色標記已讀（不影響另一員工角色、不 touch updated_at）。
        $readCol = $replierRole === 'teacher' ? 'last_read_by_teacher_at' : 'last_read_by_director_at';
        DB::table($feedback->getTable())->where('id', $feedback->id)->update([$readCol => now()]);

        $this->notifyAfterCommit($feedback, app(FeedbackPushNotifier::class)->notifyStaffReplied(...));

        return response()->json([
            'reply' => $this->formatReply($reply),
            'message' => '已回覆家長',
        ]);
    }

    /**
     * in-app #295: mark "no reply needed" without a public parent-visible reply.
     * Does not change mark-read semantics (E6); parent follow-up reopens awaiting.
     */
    public function dismissAwaiting(Request $request, LearningRecordFeedback $feedback)
    {
        return $this->withFeedbackLocks(fn () => $this->dismissAwaitingLocked($request, $feedback));
    }

    private function dismissAwaitingLocked(Request $request, LearningRecordFeedback $feedback)
    {
        $feedback = $this->lockedStaffFeedback($request, $feedback);
        if (!$feedback instanceof LearningRecordFeedback) {
            return $feedback;
        }

        $authUser = $request->attributes->get('auth_user');
        $role = (string) $request->attributes->get('auth_role');
        $readCol = $role === 'teacher' ? 'last_read_by_teacher_at' : 'last_read_by_director_at';

        $feedbackId = (int) $feedback->getKey();
        DB::table($feedback->getTable())->where('id', $feedbackId)->update([
            'awaiting_dismissed_at' => now(),
            'awaiting_dismissed_by' => $authUser ? (int) $authUser->id : null,
            $readCol => now(),
        ]);

        $this->notifyAfterCommit($feedback, app(FeedbackPushNotifier::class)->resolveStaffNotification(...));

        return response()->json([
            'message' => '已標記不需回覆',
            'awaiting_staff_reply' => false,
            'feedback_id' => $feedbackId,
        ]);
    }

    /**
     * 員工端取得某筆回饋的回覆串（modal 內顯示/重新整理用）。
     */
    public function replies(Request $request, LearningRecordFeedback $feedback)
    {
        return $this->withFeedbackLocks(fn () => $this->repliesLocked($request, $feedback));
    }

    private function repliesLocked(Request $request, LearningRecordFeedback $feedback)
    {
        $feedback = $this->lockedStaffFeedback($request, $feedback);
        if (!$feedback instanceof LearningRecordFeedback) return $feedback;

        return response()->json(['data' => $this->serializeReplies($feedback)]);
    }

    public function parentUpsert(Request $request, LearningRecord $learningRecord)
    {
        return $this->withFeedbackLocks(fn () => $this->parentUpsertLocked($request, $learningRecord));
    }

    private function parentUpsertLocked(Request $request, LearningRecord $learningRecord)
    {
        $session = $this->resolveParentSession($request);
        if (!$session) return response()->json(['message' => 'Unauthorized'], 401);
        $auth = $this->authorizeParentRecord($session, $learningRecord, true);
        if (!is_array($auth)) return $auth;

        $awaiting = app(ParentFeedbackAwaitingService::class);
        $content = $awaiting->normalizeContent((string) $request->input('content', ''));
        if ($content === '' || mb_strlen($content) > 500) {
            return response()->json(['message' => '回饋內容需為 1-500 字'], 422);
        }

        $ctx = $auth;
        $existing = $ctx['feedback'];

        // E4: identical normalized content → idempotent no-op (no unread reset, no notify, no event time bump).
        if ($existing && $awaiting->normalizeContent((string) $existing->content) === $content) {
            return response()->json([
                'feedback' => $this->formatParentFeedback($existing),
                'message' => '已送出給老師',
                'idempotent' => true,
            ]);
        }

        $isCreate = !$existing;
        $isContentChange = $existing && !$isCreate;

        if ($isCreate) {
            try {
                $feedback = LearningRecordFeedback::create([
                    'learning_record_id' => $learningRecord->id,
                    'student_id' => $ctx['student_id'],
                    'student_class_id' => $ctx['student_class_id'],
                    'class_session_id' => $ctx['class_session_id'],
                    'teacher_id' => $ctx['teacher_id'],
                    'campus_id' => $ctx['campus_id'],
                    'content' => $content,
                    'parent_session_id' => $session->id,
                    'last_read_by_teacher_at' => null,
                    'last_read_by_director_at' => null,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Another login may have created this thread after our first snapshot.
                // Start over and validate the winner's owners before reading or editing it.
                throw new FeedbackBusy('Concurrent first feedback', previous: $e);
            }
        } else {
            // E2: real content change — update body, clear staff unread, append parent reply for stable ordering.
            DB::table($existing->getTable())->where('id', $existing->id)->update([
                'content' => $content,
                'parent_session_id' => $session->id,
                'last_read_by_teacher_at' => null,
                'last_read_by_director_at' => null,
                'awaiting_dismissed_at' => null,
                'awaiting_dismissed_by' => null,
                'updated_at' => now(),
            ]);
            LearningRecordFeedbackReply::create([
                'feedback_id' => $existing->id,
                'author_user_id' => null,
                'author_role' => 'parent',
                'parent_session_id' => $session->id,
                'content' => $content,
            ]);
            $feedback = $existing->fresh();
        }

        $this->notifyAfterCommit($feedback, app(FeedbackPushNotifier::class)->notifyParentSubmitted(...));

        return response()->json([
            'feedback' => $this->formatParentFeedback($feedback),
            'message' => '已送出給老師',
            'idempotent' => false,
            'content_changed' => (bool) $isContentChange,
        ]);
    }

    public function index(Request $request)
    {
        $role = (string) $request->attributes->get('auth_role');
        $query = LearningRecordFeedback::query()
            ->whereIn('id', LearningRecordFeedbackScope::feedbackIds())
            ->with('learningRecord')
            ->orderBy('updated_at', 'desc');

        if ($role === 'teacher') {
            $teacherId = (int) $request->attributes->get('auth_teacher_id');
            if (!$teacherId) return response()->json(['message' => 'Teacher not linked'], 403);
            $query->where('teacher_id', $teacherId);
        } else {
            $campusIds = $role === 'super_admin' ? [] : array_map('intval', $request->attributes->get('auth_campus_ids', []));
            $branchId = (int) ($request->input('branch_id') ?: $request->input('campus_id'));
            if ($branchId > 0) {
                if ($role !== 'super_admin' && !in_array($branchId, $campusIds, true)) {
                    return response()->json(['message' => 'Forbidden: branch not accessible'], 403);
                }
                $query->where('campus_id', $branchId);
            } elseif ($role !== 'super_admin') {
                if (empty($campusIds)) return response()->json(['message' => 'Campus required'], 403);
                $query->whereIn('campus_id', $campusIds);
            }
            if ($request->filled('teacher_id')) {
                $query->where('teacher_id', (int) $request->input('teacher_id'));
            }
        }

        if ($request->boolean('unread')) {
            $col = $role === 'teacher' ? 'last_read_by_teacher_at' : 'last_read_by_director_at';
            $query->where(fn ($q) => $q->whereNull($col)->orWhereColumn($col, '<', 'updated_at'));
        }

        $perPage = min(max((int) $request->input('per_page', 50), 1), 100);
        $page = $query->paginate($perPage);
        $items = $page->getCollection()->map(fn ($f) => $this->formatStaffFeedback($f));

        return response()->json([
            'data' => $items->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function markRead(Request $request, LearningRecordFeedback $feedback)
    {
        return $this->withFeedbackLocks(fn () => $this->markReadLocked($request, $feedback));
    }

    private function markReadLocked(Request $request, LearningRecordFeedback $feedback)
    {
        $feedback = $this->lockedStaffFeedback($request, $feedback);
        if (!$feedback instanceof LearningRecordFeedback) return $feedback;
        $column = $request->attributes->get('auth_role') === 'teacher'
            ? 'last_read_by_teacher_at' : 'last_read_by_director_at';
        DB::table($feedback->getTable())->where('id', $feedback->id)->update([$column => now()]);

        return response()->json(['message' => 'ok']);
    }

    public function unreadCount(Request $request)
    {
        $role = (string) $request->attributes->get('auth_role');
        $query = LearningRecordFeedback::query()->whereIn('id', LearningRecordFeedbackScope::feedbackIds());

        if ($role === 'teacher') {
            $teacherId = (int) $request->attributes->get('auth_teacher_id');
            if (!$teacherId) return response()->json(['message' => 'Teacher not linked'], 403);
            $query->where('teacher_id', $teacherId);
            $readAtColumn = 'last_read_by_teacher_at';
        } else {
            $campusIds = $role === 'super_admin' ? [] : array_map('intval', $request->attributes->get('auth_campus_ids', []));
            $branchId = (int) ($request->input('branch_id') ?: $request->input('campus_id'));
            if ($branchId > 0) {
                if ($role !== 'super_admin' && !in_array($branchId, $campusIds, true)) {
                    return response()->json(['message' => 'Forbidden: branch not accessible'], 403);
                }
                $query->where('campus_id', $branchId);
            } elseif ($role !== 'super_admin') {
                if (empty($campusIds)) return response()->json(['message' => 'Campus required'], 403);
                $query->whereIn('campus_id', $campusIds);
            }
            $readAtColumn = 'last_read_by_director_at';
        }

        $count = $query
            ->where(fn ($q) => $q->whereNull($readAtColumn)->orWhereColumn($readAtColumn, '<', 'updated_at'))
            ->count();

        return response()->json(['count' => (int) $count]);
    }

    /**
     * Authoritative awaiting_reply_count (PRD). Scope matches inbox defaults:
     * teacher = all campuses for that teacher; director = current branch unless scope=all_authorized.
     * Does not reuse analytics.unreplied_records. P0 roles: teacher / director only (route group).
     */
    public function awaitingReplyCount(Request $request)
    {
        $role = (string) $request->attributes->get('auth_role');
        $service = app(ParentFeedbackAwaitingService::class);

        if ($role === 'teacher') {
            $teacherId = (int) $request->attributes->get('auth_teacher_id');
            if ($teacherId <= 0) {
                return response()->json(['message' => 'Teacher not linked'], 403);
            }
            $count = $service->countAwaitingForStaff('teacher', $teacherId);

            return response()->json([
                'awaiting_reply_count' => $count,
                'meta' => ['scope' => 'teacher_all_campuses', 'role' => 'teacher'],
            ]);
        }

        if ($role !== 'director') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $campusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        $branchId = (int) ($request->input('branch_id') ?: $request->input('campus_id'));
        $allAuthorized = $request->input('scope') === 'all_authorized'
            || $request->boolean('all_authorized_campuses');

        if ($allAuthorized) {
            if (empty($campusIds)) {
                return response()->json(['message' => 'Campus required'], 403);
            }
            $count = $service->countAwaitingForStaff('director', 0, $campusIds, 0, true);

            return response()->json([
                'awaiting_reply_count' => $count,
                'meta' => ['scope' => 'all_authorized_campuses', 'role' => 'director'],
            ]);
        }

        if ($branchId <= 0) {
            return response()->json(['message' => 'branch_id required'], 422);
        }
        if (!in_array($branchId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden: branch not accessible'], 403);
        }
        $count = $service->countAwaitingForStaff('director', 0, $campusIds, $branchId, false);

        return response()->json([
            'awaiting_reply_count' => $count,
            'meta' => ['scope' => 'current_campus', 'branch_id' => $branchId, 'role' => 'director'],
        ]);
    }

    public function analytics(Request $request)
    {
        $role = (string) $request->attributes->get('auth_role');
        $days = min(30, max(1, (int) $request->input('days', 7)));
        $windowStart = Carbon::now()->subDays($days - 1)->startOfDay();
        $windowEnd = Carbon::now()->endOfDay();
        $branchId = (int) ($request->input('branch_id') ?: $request->input('campus_id'));

        $campusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        if ($role !== 'super_admin' && $role !== 'teacher' && empty($campusIds)) {
            return response()->json(['message' => 'Campus required'], 403);
        }
        if ($role !== 'super_admin' && $role !== 'teacher' && $branchId > 0 && !in_array($branchId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden: branch not accessible'], 403);
        }

        $teacherId = 0;
        if ($role === 'teacher') {
            $teacherId = (int) $request->attributes->get('auth_teacher_id');
            if ($teacherId <= 0) {
                return response()->json(['message' => 'Teacher not linked'], 403);
            }
        }

        $approvedQuery = LearningRecordFeedbackScope::eligible()
            ->whereNotNull('lr.ApprovedAt')
            ->whereBetween('lr.ApprovedAt', [$windowStart, $windowEnd]);

        if ($teacherId > 0) {
            $approvedQuery->where('lr.TeacherID', $teacherId);
        } elseif ($role !== 'super_admin') {
            if ($branchId > 0) {
                $approvedQuery->where('st.CampusID', $branchId);
            } else {
                $approvedQuery->whereIn('st.CampusID', $campusIds);
            }
        } elseif ($branchId > 0) {
            $approvedQuery->where('st.CampusID', $branchId);
        }

        if ($branchId > 0 && $teacherId > 0) {
            $approvedQuery->where('st.CampusID', $branchId);
        }

        $approvedRows = $approvedQuery->get([
            'lr.id as learning_record_id',
            'lf.id as feedback_id',
            'lf.last_read_by_teacher_at',
            'lf.last_read_by_director_at',
            'lf.updated_at',
            'lr.TeacherID as teacher_id',
            'st.CampusID as campus_id',
            'lr.SessionDate as session_date',
            'lr.Subject as subject',
            'lr.ApprovedAt as approved_at',
            'st.name as student_name',
        ]);

        $approvedTotal = $approvedRows->count();
        if ($approvedTotal === 0) {
            return response()->json([
                'data' => [
                    'window' => ['start' => $windowStart->toDateString(), 'end' => $windowEnd->toDateString(), 'days' => $days],
                    'summary' => [
                        'approved_records' => 0,
                        'replied_records' => 0,
                        'reply_rate_pct' => 0.0,
                        'unreplied_records' => 0,
                        'new_replies_unread' => 0,
                    ],
                    'by_teacher' => [],
                    'pending_preview' => [],
                ],
                'meta' => ['scope_role' => $role, 'branch_id' => $branchId > 0 ? $branchId : null],
            ]);
        }

        $approvedIds = $approvedRows->pluck('learning_record_id')->map(fn ($id) => (int) $id)->all();
        $feedbackRows = $approvedRows->whereNotNull('feedback_id');
        $repliedIds = $feedbackRows->pluck('learning_record_id')->map(fn ($id) => (int) $id)->unique()->values();
        $repliedTotal = $repliedIds->count();
        $unrepliedSet = array_fill_keys(array_diff($approvedIds, $repliedIds->all()), true);
        $unrepliedTotal = count($unrepliedSet);
        $replyRate = round(($repliedTotal / $approvedTotal) * 100, 1);

        $unreadNew = $feedbackRows->filter(function ($row) use ($role) {
            $read = $role === 'teacher' ? $row->last_read_by_teacher_at : $row->last_read_by_director_at;
            return !$read || Carbon::parse($read)->lt($row->updated_at);
        })->count();

        $approvedByTeacher = [];
        $repliedByTeacher = [];
        foreach ($approvedRows as $row) {
            $tid = (int) $row->teacher_id;
            if ($tid <= 0) {
                continue;
            }
            $approvedByTeacher[$tid] = ($approvedByTeacher[$tid] ?? 0) + 1;
            if ($row->feedback_id !== null) {
                $repliedByTeacher[$tid] = ($repliedByTeacher[$tid] ?? 0) + 1;
            }
        }

        $teacherIds = array_keys($approvedByTeacher);
        $teacherNames = empty($teacherIds)
            ? collect()
            : DB::table('User')->whereIn('id', $teacherIds)->pluck('Name', 'id');

        $byTeacher = collect($teacherIds)->map(function ($tid) use ($approvedByTeacher, $repliedByTeacher, $teacherNames) {
            $approved = (int) ($approvedByTeacher[$tid] ?? 0);
            $replied = (int) ($repliedByTeacher[$tid] ?? 0);
            $unreplied = max(0, $approved - $replied);
            return [
                'teacher_id' => (int) $tid,
                'teacher_name' => (string) ($teacherNames[$tid] ?? ('#' . $tid)),
                'approved_records' => $approved,
                'replied_records' => $replied,
                'unreplied_records' => $unreplied,
                'reply_rate_pct' => $approved > 0 ? round(($replied / $approved) * 100, 1) : 0.0,
            ];
        })
            ->sortBy([
                ['unreplied_records', 'desc'],
                ['reply_rate_pct', 'asc'],
                ['teacher_name', 'asc'],
            ])
            ->values()
            ->all();

        $pendingPreview = [];
        foreach ($approvedRows as $row) {
            if (!isset($unrepliedSet[(int) $row->learning_record_id])) {
                continue;
            }
            if (count($pendingPreview) >= 5) {
                break;
            }
            $pendingPreview[] = [
                'learning_record_id' => (int) $row->learning_record_id,
                'student_name' => (string) ($row->student_name ?? ''),
                'teacher_id' => (int) $row->teacher_id,
                'teacher_name' => (string) ($teacherNames[(int) $row->teacher_id] ?? ('#' . (int) $row->teacher_id)),
                'session_date' => (string) ($row->session_date ?? ''),
                'subject' => (string) ($row->subject ?? ''),
                'approved_at' => optional($row->approved_at)->toIso8601String(),
            ];
        }

        return response()->json([
            'data' => [
                'window' => ['start' => $windowStart->toDateString(), 'end' => $windowEnd->toDateString(), 'days' => $days],
                'summary' => [
                    'approved_records' => $approvedTotal,
                    'replied_records' => $repliedTotal,
                    'reply_rate_pct' => $replyRate,
                    'unreplied_records' => $unrepliedTotal,
                    'new_replies_unread' => (int) $unreadNew,
                ],
                'by_teacher' => $byTeacher,
                'pending_preview' => $pendingPreview,
            ],
            'meta' => ['scope_role' => $role, 'branch_id' => $branchId > 0 ? $branchId : null],
        ]);
    }

    private function resolveParentSession(Request $request): ?ParentSession
    {
        return app(ParentGuardianAccessService::class)->liveSession($request->bearerToken(), lock: true);
    }

    private function authorizeParentRecord(ParentSession $session, LearningRecord $record, bool $requireActions = false)
    {
        $ctx = $this->recordContext($record);
        if (!$ctx) return response()->json(['message' => 'Learning record context missing'], 409);
        $identity = app(StudentIdentityService::class);
        $group = $identity->groupForStudent((int) $ctx['student_id']);
        $sameStudent = (int) $ctx['student_id'] === (int) $session->StudentID;
        $sameGroup = $group && (int) ($session->getAttribute('identity_group_id') ?: 0) === (int) $group->id;
        $mode = $group ? $identity->accessMode((int) $group->id) : StudentIdentityService::MODE_OFF;
        if (!$sameStudent && (!$sameGroup || $mode === StudentIdentityService::MODE_OFF
            || !app(ParentGuardianAccessService::class)->sessionMayReachStudent($session, (int) $ctx['student_id']))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if ($requireActions && $group && $identity->activeMembers((int) $group->id)->count() > 1 && $mode !== StudentIdentityService::MODE_ACTIONS) {
            return response()->json(['message' => 'Cross-campus actions are not enabled for this family.'], 403);
        }
        if ($record->VoidedAt !== null || (string) $record->Status !== 'approved') {
            return response()->json(['message' => 'Only approved records can receive feedback'], 409);
        }

        if (!LearningRecordFeedbackScope::lockStudent($ctx['student_id'], $ctx['campus_id'])) {
            return $this->feedbackConflict();
        }
        // An empty FOR UPDATE lookup would gap-lock unrelated students' first posts.
        // This snapshot only chooses a query. Never authorize an existing thread from it.
        $exists = LearningRecordFeedback::where('learning_record_id', $record->getKey())->exists();
        $query = $exists ? LearningRecordFeedbackScope::eligible()->whereNotNull('lf.id')
            : LearningRecordFeedbackScope::approvedLesson();
        $query->where('lr.id', $record->getKey())
            ->where('sc.StudentID', $ctx['student_id'])
            ->where('sc.ID', $ctx['student_class_id'])
            ->where('st.CampusID', $ctx['campus_id'])
            ->where('lr.TeacherID', $ctx['teacher_id'])
            ->where('lr.ClassSessionID', $record->ClassSessionID);
        $current = LearningRecordFeedbackScope::lockedRow($query, $exists ? ['lf.*'] : ['lr.id']);
        if (!$current) {
            return $this->feedbackConflict();
        }
        $ctx['feedback'] = $exists ? (new LearningRecordFeedback())->newFromBuilder((array) $current) : null;

        return $ctx;
    }

    private function withFeedbackLocks(\Closure $work)
    {
        try {
            return LearningRecordFeedbackScope::transaction($work);
        } catch (FeedbackBusy) {
            return response()->json(['message' => '這堂課正在更新，請稍後再試。'], 409);
        }
    }

    private function feedbackConflict()
    {
        return response()->json(['message' => '這筆回饋需要分校核對，請先聯絡主任。'], 409);
    }

    private function recordContext(LearningRecord $record): ?array
    {
        $class = StudentClass::query()->find($record->StudentClassID);
        if (!$class) return null;
        $studentId = (int) $class->StudentID;
        $snapshot = (int) $record->StudentID;
        if ($studentId <= 0 || ($snapshot !== 0 && $snapshot !== $studentId)) return null;
        $student = Student::query()->find($studentId);
        if (!$student) return null;

        return [
            'student_id' => $studentId,
            'student_class_id' => (int) $record->StudentClassID,
            'class_session_id' => $record->ClassSessionID ? (int) $record->ClassSessionID : null,
            'teacher_id' => (int) $record->TeacherID,
            'campus_id' => (int) $student->CampusID,
        ];
    }

    /** @param callable(LearningRecordFeedback): void $notify */
    private function notifyAfterCommit(LearningRecordFeedback $feedback, callable $notify): void
    {
        // Freeze only the ID and expected owners in the query bindings.
        $current = LearningRecordFeedbackScope::current($feedback);
        $studentId = (int) $feedback->student_id;
        $campusId = (int) $feedback->campus_id;
        DB::afterCommit(static function () use ($current, $notify, $studentId, $campusId) {
            try {
                // Only database work under this lock. The notifier defers LINE until this transaction commits.
                LearningRecordFeedbackScope::transaction(static function () use ($current, $notify, $studentId, $campusId) {
                    if (!LearningRecordFeedbackScope::lockStudent($studentId, $campusId, false)) return;
                    $row = LearningRecordFeedbackScope::lockedRow($current, ['lf.*'], false);
                    if ($row) {
                        $notify((new LearningRecordFeedback())->newFromBuilder((array) $row));
                    }
                });
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * 員工端回覆/讀取的分校與師別授權，鏡像 markRead 的隔離邏輯。
     * teacher 僅限自己 teacher_id；director 限 campus_id ∈ auth_campus_ids；super_admin 全部。
     *
     * @return LearningRecordFeedback|\Illuminate\Http\JsonResponse
     */
    private function lockedStaffFeedback(Request $request, LearningRecordFeedback $feedback)
    {
        $current = LearningRecordFeedbackScope::current($feedback);
        $role = (string) $request->attributes->get('auth_role');
        if ($role === 'teacher') {
            $teacherId = (int) $request->attributes->get('auth_teacher_id');
            if ($teacherId <= 0) return response()->json(['message' => 'Teacher not linked'], 403);
            if ($teacherId !== (int) $feedback->teacher_id) return response()->json(['message' => 'Forbidden'], 403);
            $current->where('lr.TeacherID', $teacherId);
        } elseif ($role !== 'super_admin') {
            $campusIds = array_map('intval', $request->attributes->get('auth_campus_ids', []));
            if (!in_array((int) $feedback->campus_id, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $current->whereIn('st.CampusID', $campusIds);
        }
        if (!LearningRecordFeedbackScope::lockStudent((int) $feedback->student_id, (int) $feedback->campus_id)) {
            return $this->feedbackConflict();
        }
        $row = LearningRecordFeedbackScope::lockedRow($current, ['lf.*']);

        return $row ? (new LearningRecordFeedback())->newFromBuilder((array) $row) : $this->feedbackConflict();
    }

    private function serializeReplies(LearningRecordFeedback $f): array
    {
        return LearningRecordFeedbackReply::where('feedback_id', $f->id)
            ->sharedLock()->get()->sortBy('id')->values()
            ->map(fn ($r) => $this->formatReply($r))
            ->all();
    }

    private function formatReply(LearningRecordFeedbackReply $r): array
    {
        $authorName = null;
        if ($r->author_role !== 'parent' && $r->author_user_id) {
            $authorName = DB::table('User')->where('id', $r->author_user_id)->value('Name');
        }
        return [
            'id' => (int) $r->id,
            'feedback_id' => (int) $r->feedback_id,
            'author_role' => (string) $r->author_role,
            'author_name' => $authorName,
            'content' => $r->content,
            'created_at' => optional($r->created_at)->toIso8601String(),
        ];
    }

    /**
     * 家長端「有新回覆」紅點：存在員工回覆其 created_at 晚於 last_read_by_parent_at（或從未讀過）。
     */
    private function hasUnreadReplyForParent(LearningRecordFeedback $f, ?array $replies = null): bool
    {
        $replies = $replies ?? $this->serializeReplies($f);
        $lastRead = $f->last_read_by_parent_at;
        foreach ($replies as $r) {
            if (($r['author_role'] ?? '') === 'parent') continue;
            if (empty($r['created_at'])) continue;
            if (!$lastRead) return true;
            if (Carbon::parse($r['created_at'])->gt($lastRead)) return true;
        }
        return false;
    }

    private function formatParentFeedback(?LearningRecordFeedback $f): ?array
    {
        if (!$f) return null;
        $replies = $this->serializeReplies($f);
        return [
            'id' => (int) $f->id,
            'learning_record_id' => (int) $f->learning_record_id,
            'content' => $f->content,
            'created_at' => optional($f->created_at)->toIso8601String(),
            'updated_at' => optional($f->updated_at)->toIso8601String(),
            'replies' => $replies,
            'has_unread_reply' => $this->hasUnreadReplyForParent($f, $replies),
            'awaiting_staff_reply' => app(ParentFeedbackAwaitingService::class)->isAwaitingStaffReply($f),
        ];
    }

    private function formatStaffFeedback(LearningRecordFeedback $f): array
    {
        $student = Student::find($f->student_id);
        $teacherName = \Illuminate\Support\Facades\DB::table('User')->where('id', $f->teacher_id)->value('Name');
        $record = $f->learningRecord;

        return [
            'id' => (int) $f->id,
            'learning_record_id' => (int) $f->learning_record_id,
            'student_id' => (int) $f->student_id,
            'student_name' => $student->name ?? null,
            'teacher_id' => (int) $f->teacher_id,
            'teacher_name' => $teacherName,
            'campus_id' => (int) $f->campus_id,
            'session_date' => $record?->SessionDate,
            'subject' => $record?->Subject,
            'content' => $f->content,
            'updated_at' => optional($f->updated_at)->toIso8601String(),
            'unread_for_teacher' => !$f->last_read_by_teacher_at || $f->last_read_by_teacher_at->lt($f->updated_at),
            'unread_for_director' => !$f->last_read_by_director_at || $f->last_read_by_director_at->lt($f->updated_at),
            'awaiting_staff_reply' => app(ParentFeedbackAwaitingService::class)->isAwaitingStaffReply($f),
        ];
    }
}
