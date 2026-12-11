<?php

namespace App\Http\Controllers;

use App\Models\ClassSession;
use App\Models\Notification;
use App\Models\NotificationRead;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\NotificationSyncService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'branch_id' => 'nullable|integer',
            'type' => 'nullable|string|max:120',
            'read' => 'nullable|in:all,read,unread',
            'include_resolved' => 'nullable|boolean',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        [$campusIds] = $this->resolveCampusScope($request);
        $userId = $this->resolveAuthUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $perPage = (int) $request->input('per_page', 20);
        $readFilter = (string) $request->input('read', 'all');
        $includeResolved = filter_var($request->input('include_resolved', false), FILTER_VALIDATE_BOOLEAN);
        $types = $this->parseTypes($request->input('type'));

        $query = Notification::query()->visibleTo($userId)
            ->leftJoin('NotificationReads as nr', function ($join) use ($userId) {
                $join->on('Notifications.id', '=', 'nr.NotificationID')
                    ->where('nr.UserID', '=', $userId);
            })
            ->select([
                'Notifications.*',
                'nr.ReadAt as read_at',
                'nr.ArchivedAt as archived_at',
            ]);

        if (!empty($campusIds)) {
            $query->whereIn('Notifications.CampusID', $campusIds);
        }
        if (!empty($types)) {
            $query->whereIn('Notifications.Type', $types);
        }
        if (!$includeResolved) {
            $query->whereNull('Notifications.ResolvedAt');
        }
        if ($readFilter === 'unread') {
            $query->whereNull('nr.ReadAt');
        } elseif ($readFilter === 'read') {
            $query->whereNotNull('nr.ReadAt');
        }

        // 30 天封存：已讀且超過 30 天的通知預設不顯示（未讀永遠顯示）
        if ($readFilter !== 'unread') {
            $archiveCutoff = now()->subDays(30)->toDateTimeString();
            $query->where(function ($q) use ($archiveCutoff) {
                $q->whereNull('nr.ReadAt')
                    ->orWhere('Notifications.created_at', '>=', $archiveCutoff);
            });
        }

        $query->orderByRaw('CASE WHEN nr.ReadAt IS NULL THEN 0 ELSE 1 END ASC')
            ->orderByRaw("CASE Notifications.Severity
                WHEN 'high' THEN 0
                WHEN 'medium' THEN 1
                WHEN 'low' THEN 2
                ELSE 3
            END ASC")
            ->orderByRaw('COALESCE(Notifications.OccurredAt, Notifications.created_at) DESC')
            ->orderBy('Notifications.id', 'DESC');

        $rows = $query->paginate($perPage);
        $payload = $rows->toArray();
        $payload['unread_count'] = $this->countUnread($userId, $campusIds);
        $payload['urgent_unread_count'] = $this->countUrgentUnread($userId, $campusIds);

        return response()->json($payload);
    }

    public function sync(Request $request)
    {
        $request->validate([
            'branch_id' => 'nullable|integer',
            'force' => 'nullable|boolean',
        ]);

        [$campusIds, , $branchId] = $this->resolveCampusScope($request);
        $userId = $this->resolveAuthUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $syncResult = NotificationSyncService::syncThrottled($campusIds, $branchId, $request->boolean('force'));

        return response()->json([
            ...($syncResult ?? ['created' => 0, 'updated' => 0, 'resolved' => 0, 'active_count' => null, 'skipped' => true]),
            'unread_count' => $this->countUnread($userId, $campusIds),
            'urgent_unread_count' => $this->countUrgentUnread($userId, $campusIds),
        ]);
    }

    public function markRead(Request $request, int $notificationId)
    {
        [$campusIds] = $this->resolveCampusScope($request);
        $userId = $this->resolveAuthUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $notification = $this->findScopedNotification($notificationId, $campusIds, $userId);
        if (!$notification) {
            return response()->json(['message' => 'Notification not found'], 404);
        }

        NotificationRead::updateOrCreate(
            [
                'NotificationID' => $notification->id,
                'UserID' => $userId,
            ],
            [
                'ReadAt' => now(),
            ]
        );

        return response()->json([
            'status' => 'ok',
            'notification_id' => $notification->id,
            'unread_count' => $this->countUnread($userId, $campusIds),
            'urgent_unread_count' => $this->countUrgentUnread($userId, $campusIds),
        ]);
    }

    public function markAllRead(Request $request)
    {
        $request->validate([
            'branch_id' => 'nullable|integer',
            'type' => 'nullable|string|max:120',
            'include_resolved' => 'nullable|boolean',
            'resolved_only' => 'nullable|boolean',
        ]);

        [$campusIds] = $this->resolveCampusScope($request);
        $userId = $this->resolveAuthUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $includeResolved = filter_var($request->input('include_resolved', false), FILTER_VALIDATE_BOOLEAN);
        $resolvedOnly = filter_var($request->input('resolved_only', false), FILTER_VALIDATE_BOOLEAN);
        $types = $this->parseTypes($request->input('type'));

        $query = Notification::query()->visibleTo($userId)->select('id');
        if (!empty($campusIds)) {
            $query->whereIn('CampusID', $campusIds);
        }
        if (!empty($types)) {
            $query->whereIn('Type', $types);
        }
        if ($resolvedOnly) {
            $query->whereNotNull('ResolvedAt');
        } elseif (!$includeResolved) {
            $query->whereNull('ResolvedAt');
        }

        $notificationIds = $query->pluck('id')->all();
        if (empty($notificationIds)) {
            return response()->json([
                'status' => 'ok',
                'read_count' => 0,
                'unread_count' => $this->countUnread($userId, $campusIds),
                'urgent_unread_count' => $this->countUrgentUnread($userId, $campusIds),
            ]);
        }

        $now = now();
        $existing = NotificationRead::where('UserID', $userId)
            ->whereIn('NotificationID', $notificationIds)
            ->pluck('NotificationID')
            ->all();
        $existingSet = array_flip($existing);

        NotificationRead::where('UserID', $userId)
            ->whereIn('NotificationID', $notificationIds)
            ->update(['ReadAt' => $now, 'updated_at' => $now]);

        $insertRows = [];
        foreach ($notificationIds as $id) {
            if (isset($existingSet[$id])) {
                continue;
            }
            $insertRows[] = [
                'NotificationID' => $id,
                'UserID' => $userId,
                'ReadAt' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if (!empty($insertRows)) {
            DB::table('NotificationReads')->insert($insertRows);
        }

        return response()->json([
            'status' => 'ok',
            'read_count' => count($notificationIds),
            'unread_count' => $this->countUnread($userId, $campusIds),
            'urgent_unread_count' => $this->countUrgentUnread($userId, $campusIds),
        ]);
    }

    public function markTuitionPaid(Request $request, int $notificationId)
    {
        $data = $request->validate([
            'branch_id' => 'nullable|integer',
            'payment_date' => 'nullable|date|before_or_equal:today',
            'payment_method' => 'nullable|in:transfer,cash',
            'account_last5' => 'nullable|string|max:5|regex:/^[0-9]*$/',
            'amount' => 'nullable|integer|min:0|max:999999',
            'note' => 'nullable|string|max:500',
        ]);

        [$campusIds, , $branchId] = $this->resolveCampusScope($request);
        $userId = $this->resolveAuthUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $notification = $this->findScopedNotification($notificationId, $campusIds, $userId);
        if (!$notification) {
            return response()->json(['message' => 'Notification not found'], 404);
        }

        if (!in_array((string) $notification->SourceType, ['StudentClass', 'Invoice'], true)) {
            return response()->json(['message' => '此通知不支援繳費處理'], 422);
        }

        $payload = is_array($notification->Payload) ? $notification->Payload : [];

        $studentClassId = 0;
        $invoiceId = null;
        if ((string) $notification->SourceType === 'StudentClass') {
            $studentClassId = (int) ($notification->SourceID ?: ($payload['class_id'] ?? 0));
        } else {
            $invoiceId = (int) ($notification->SourceID ?: ($payload['invoice_id'] ?? 0));
            $invoice = Invoice::query()->find($invoiceId);
            if (!$invoice instanceof Invoice) {
                return response()->json(['message' => '找不到帳單資料'], 422);
            }
            $studentClassId = (int) $invoice->StudentClassID;
        }

        if ($studentClassId <= 0) {
            return response()->json(['message' => '找不到課程資料'], 422);
        }

        $amount = $data['amount'] ?? null;
        if ($amount === null || $amount === '') {
            return response()->json(['message' => '請填寫繳費金額'], 422);
        }

        $inner = Request::create('/api/v1/payment-reports/director-record', 'POST', array_filter([
            'student_class_id' => $studentClassId,
            'invoice_id' => $invoiceId,
            'payment_date' => $data['payment_date'] ?? Carbon::today()->toDateString(),
            'payment_method' => $data['payment_method'] ?? 'cash',
            'amount' => $amount,
            'account_last5' => $data['account_last5'] ?? null,
            'note' => $data['note'] ?? '通知中心已回報',
        ], static fn ($v) => $v !== null && $v !== ''));
        $inner->headers->set('Accept', 'application/json');
        foreach (['auth_user_id', 'auth_role', 'auth_campus_ids'] as $key) {
            $inner->attributes->set($key, $request->attributes->get($key));
        }

        $recordResponse = app(PaymentReportController::class)->directorRecord($inner);
        if ($recordResponse->getStatusCode() >= 400) {
            return $recordResponse;
        }

        NotificationRead::updateOrCreate(
            [
                'NotificationID' => $notification->id,
                'UserID' => $userId,
            ],
            [
                'ReadAt' => now(),
            ]
        );

        $syncResult = NotificationSyncService::sync($campusIds, $branchId);
        $body = json_decode($recordResponse->getContent(), true) ?: [];

        return response()->json([
            'status' => 'ok',
            'message' => '已送出，待確認入帳',
            'report_id' => $body['report_id'] ?? null,
            'sync' => $syncResult,
            'unread_count' => $this->countUnread($userId, $campusIds),
            'urgent_unread_count' => $this->countUrgentUnread($userId, $campusIds),
        ]);
    }

    public function unreadCount(Request $request)
    {
        [$campusIds, , $branchId] = $this->resolveCampusScope($request);
        $userId = $this->resolveAuthUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        NotificationSyncService::syncThrottled($campusIds, $branchId);

        $byType = $this->countUnreadByType($userId, $campusIds);

        $pendingQuery = DB::table('User')
            ->join('UserCampus', 'User.id', '=', 'UserCampus.UserID')
            ->where('User.type', 'T')
            ->where('UserCampus.Approved', false);
        if (!empty($campusIds)) {
            $pendingQuery->whereIn('UserCampus.CampusID', $campusIds);
        }
        $pendingCount = $pendingQuery->count();
        if ($pendingCount > 0) {
            $byType['pending_teachers'] = ['total' => $pendingCount, 'urgent' => 0];
        }
        $pendingAttendanceCount = $this->countPendingAttendance($campusIds)
            + ($request->attributes->get('auth_role') === 'teacher' ? 0 : $this->countEndedUnmarked($campusIds));
        if ($pendingAttendanceCount > 0) {
            $byType['attendance'] = ['total' => $pendingAttendanceCount, 'urgent' => $pendingAttendanceCount];
        }

        return response()->json([
            'unread_count'        => $this->countUnread($userId, $campusIds),
            'urgent_unread_count' => $this->countUrgentUnread($userId, $campusIds),
            'by_type'             => $byType,
        ]);
    }

    /**
     * @return array{0: array<int>, 1: bool, 2: ?int}
     */
    private function resolveCampusScope(Request $request): array
    {
        $role = $request->attributes->get('auth_role');
        $isSuperAdmin = $role === 'super_admin';
        $campusIds = $isSuperAdmin
            ? []
            : array_map('intval', $request->attributes->get('auth_campus_ids', []));

        $branchId = (int) $request->input('branch_id', 0);
        if ($branchId > 0) {
            if (!$isSuperAdmin && !in_array($branchId, $campusIds, true)) {
                abort(403, 'Forbidden');
            }
            $campusIds = [$branchId];
        }

        return [$campusIds, $isSuperAdmin, $branchId > 0 ? $branchId : null];
    }

    private function resolveAuthUserId(Request $request): ?int
    {
        $authUser = $request->attributes->get('auth_user');
        if ($authUser && isset($authUser->id)) {
            return (int) $authUser->id;
        }

        // SEC-AUDIT-001 (#970): the X-User-Id fallback is a dev/test affordance only.
        // In production, identity comes solely from the authenticated auth_user above;
        // trusting the header here would keep the impersonation bypass alive on
        // notification routes even after AttachAuthUser is hardened.
        if (app()->environment(['local', 'testing'])) {
            $headerId = (int) $request->header('X-User-Id', '0');
            return $headerId > 0 ? $headerId : null;
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function parseTypes($raw): array
    {
        if (!$raw) {
            return [];
        }

        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        $types = array_values(array_filter(array_map(function ($v) {
            return trim((string) $v);
        }, $parts)));

        if (empty($types)) {
            return [];
        }

        return array_values(array_unique($types));
    }

    private function countUnreadByType(int $userId, array $campusIds): array
    {
        $query = Notification::query()->visibleTo($userId)
            ->leftJoin('NotificationReads as nr', function ($join) use ($userId) {
                $join->on('Notifications.id', '=', 'nr.NotificationID')
                    ->where('nr.UserID', '=', $userId);
            })
            ->whereNull('Notifications.ResolvedAt')
            ->whereNull('nr.ReadAt')
            ->select([
                'Notifications.Type',
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN Notifications.Severity = 'high' THEN 1 ELSE 0 END) as urgent"),
            ])
            ->groupBy('Notifications.Type');

        if (!empty($campusIds)) {
            $query->whereIn('Notifications.CampusID', $campusIds);
        }

        $result = [];
        foreach ($query->get() as $row) {
            $result[$row->Type] = [
                'total'  => (int) $row->getAttribute('total'),
                'urgent' => (int) $row->getAttribute('urgent'),
            ];
        }
        return $result;
    }

    private function countUnread(int $userId, array $campusIds): int
    {
        $query = Notification::query()->visibleTo($userId)
            ->leftJoin('NotificationReads as nr', function ($join) use ($userId) {
                $join->on('Notifications.id', '=', 'nr.NotificationID')
                    ->where('nr.UserID', '=', $userId);
            })
            ->whereNull('Notifications.ResolvedAt')
            ->whereNull('nr.ReadAt');

        if (!empty($campusIds)) {
            $query->whereIn('Notifications.CampusID', $campusIds);
        }

        return (int) $query->count('Notifications.id');
    }

    private function countUrgentUnread(int $userId, array $campusIds): int
    {
        $query = Notification::query()->visibleTo($userId)
            ->leftJoin('NotificationReads as nr', function ($join) use ($userId) {
                $join->on('Notifications.id', '=', 'nr.NotificationID')
                    ->where('nr.UserID', '=', $userId);
            })
            ->whereNull('Notifications.ResolvedAt')
            ->whereNull('nr.ReadAt')
            ->where('Notifications.Severity', 'high');

        if (!empty($campusIds)) {
            $query->whereIn('Notifications.CampusID', $campusIds);
        }

        return (int) $query->count('Notifications.id');
    }

    private function countPendingAttendance(array $campusIds): int
    {
        $today = now()->toDateString();
        $query = DB::table('ClassSession')
            ->join('StudentClass', 'ClassSession.StudentClassID', '=', 'StudentClass.ID')
            ->join('Student', 'StudentClass.StudentID', '=', 'Student.id')
            ->whereDate('ClassSession.SessionDate', $today)
            ->where('ClassSession.Status', 'scheduled');

        if (!empty($campusIds)) {
            $query->whereIn('Student.CampusID', $campusIds);
        }

        return (int) $query->count('ClassSession.id');
    }

    /**
     * #4770: the 待補點名 list's default window (AttendanceController::endedSessions, the last 7 days) before today, so
     * a lesson left unmarked on an earlier day keeps the 出缺勤 badge on. Today's lessons are countPendingAttendance's.
     * ponytail: campus-wide, so directors only; a teacher's own list needs endedSessions' substitute scoping.
     */
    private function countEndedUnmarked(array $campusIds): int
    {
        $students = Student::query()->select('id')->when($campusIds !== [], fn ($q) => $q->whereIn('CampusID', $campusIds));

        return ClassSession::query()
            ->whereIn('StudentClassID', StudentClass::query()->select('ID')->where('Stop', 0)->whereIn('StudentID', $students))
            ->whereBetween('SessionDate', [now()->subDays(7)->toDateString(), now()->subDay()->toDateString()])
            ->endedUnmarked(now()->format('Y-m-d H:i:s'))
            ->count();
    }

    private function findScopedNotification(int $notificationId, array $campusIds, int $userId): ?Notification
    {
        $query = Notification::query()->visibleTo($userId)->where('id', $notificationId);
        if (!empty($campusIds)) {
            $query->whereIn('CampusID', $campusIds);
        }

        return $query->first();
    }
}
