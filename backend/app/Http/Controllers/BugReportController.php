<?php

namespace App\Http\Controllers;

use App\Models\BugReportAttachment;
use App\Providers\AppServiceProvider;
use App\Services\BugReportService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BugReportController extends Controller
{
    public function store(Request $request)
    {
        $maxAtt = BugReportService::MAX_ATTACHMENTS;
        $request->validate([
            'title' => 'required|string|max:200',
            'description' => 'required|string|max:5000',
            'severity' => 'nullable|in:low,medium,high,critical',
            'page_key' => 'nullable|string|max:50',
            'url' => 'nullable|string|max:500',
            'client_info' => 'nullable|string|max:4000',
            'branch_id' => 'required|integer',
            'attachments' => "nullable|array|max:{$maxAtt}",
        ]);

        // Do not use Laravel's wildcard file validation here. Older Laravel
        // releases are vulnerable to crafted wildcard-like array keys in
        // `files.*` rules (CVE-2025-27515). Validate each uploaded object
        // under a fixed attribute name so the user-controlled key is never
        // interpreted by the framework's wildcard parser.
        // Validate the merged input/file bag: file() alone silently drops
        // non-file values, including mixed text/file arrays that must fail.
        $uploaded = $request->all()['attachments'] ?? [];
        if (is_array($uploaded)) {
            foreach ($uploaded as $key => $file) {
                $fileValidator = Validator::make(
                    ['attachment' => $file],
                    ['attachment' => 'file|mimes:jpeg,jpg,png,gif,webp|max:5120']
                );

                if ($fileValidator->fails()) {
                    throw ValidationException::withMessages([
                        "attachments.{$key}" => $fileValidator->errors()->first('attachment'),
                    ]);
                }
            }
        }

        $userId = $this->resolveUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $campusIds = $this->resolveCampusIds($request);
        $branchId = (int) $request->input('branch_id');

        if (!empty($campusIds) && !in_array($branchId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        // One submission per reporter at a time: the dedupe lookup, the create and the attachment writes are one
        // step, so a double tap or a retry overlapping a slow upload can't store duplicates or pass MAX_ATTACHMENTS.
        try {
            return Cache::lock("bug-submit:{$userId}", 60)->block(15, function () use ($request, $userId, $branchId, $uploaded) {
                // Soft dedupe: the same reporter sending the same title and description to the same campus within 10 minutes
                // (a double tap, a retry after a slow network) gets the report they already made, not a second one.
                $same = \App\Models\BugReport::query()->where('reporter_user_id', $userId)->where('CampusID', $branchId)
                    ->where('title', $request->input('title'))->where('description', $request->input('description'))
                    ->where('created_at', '>=', now()->subMinutes(10))->orderByDesc('id')->first();
                if ($same) {
                    // A retry after the row saved but screenshot storage failed: keep the evidence. Only a report with no
                    // attachments yet takes them, so a double tap never stores the same screenshots twice.
                    $attachmentErrors = 0;
                    if (is_array($uploaded) && $uploaded !== [] && !$same->attachments()->exists()) {
                        $attachmentErrors = BugReportService::attachUploadedFiles($same, $uploaded);
                    }

                    return response()->json(['id' => $same->id, 'status' => $same->status, 'created_at' => $same->created_at?->toIso8601String(),
                        'attachment_errors' => $attachmentErrors, 'duplicate' => true], 200);
                }

                $bug = BugReportService::create([
                    'CampusID' => $branchId,
                    'reporter_user_id' => $userId,
                    'title' => $request->input('title'),
                    'description' => $request->input('description'),
                    'severity' => $request->input('severity', 'medium'),
                    'status' => 'new',
                    'page_key' => $request->input('page_key'),
                    'url' => $request->input('url'),
                    'client_info' => $request->input('client_info'),
                ]);

                $attachmentErrors = 0;
                if (is_array($uploaded)) {
                    $attachmentErrors = BugReportService::attachUploadedFiles($bug, $uploaded);
                }

                return response()->json([
                    'id'               => $bug->id,
                    'status'           => $bug->status,
                    'created_at'       => $bug->created_at?->toIso8601String(),
                    'attachment_errors' => $attachmentErrors,
                ], 201);
            });
        } catch (LockTimeoutException) {
            return response()->json(['message' => AppServiceProvider::BUG_LIMIT_MESSAGE, 'code' => 'bug_report_rate_limited'], 429);
        }
    }

    public function index(Request $request)
    {
        $userId = $this->resolveUserId($request);
        $role = $request->attributes->get('auth_role');
        $campusIds = $this->resolveCampusIds($request);
        $isSuperAdmin = $role === 'super_admin';
        $seesAllBranchBugs = $isSuperAdmin;

        $filters = array_filter([
            'status' => $request->input('status'),
            'severity' => $request->input('severity'),
            'reporter' => $isSuperAdmin ? $request->input('reporter') : null,
            'keyword' => $request->input('keyword'),
            'date_from' => $request->input('date_from'),
            'date_to' => $request->input('date_to'),
            'sort' => $request->input('sort'),
        ]);
        $perPage = min((int) $request->input('per_page', 20), 100);

        // #378: 一般 reporter（teacher/director）看自己的回報時，跨分校顯示
        // （行業慣例：GitHub/Linear/Jira/ServiceNow 都讓 requester 看自己的全部）。
        // 仍受限於使用者目前 auth_campus_ids（離開的分校 = 失去存取）。
        $reporterCampusIds = $this->resolveReporterCampusIds($request);

        if ($userId) {
            BugReportService::markReporterInboxSeenFromList(
                $userId,
                $isSuperAdmin ? $campusIds : $reporterCampusIds
            );
        }

        if ($seesAllBranchBugs) {
            // super_admin reads every campus here. The requests waiting for this person are marked on the same list (#6933).
            $awaiting = app(\App\Operations\PendingCaseApproval::class)->waitingReportIds((int) $userId, (string) $role, $campusIds);
            if ($request->input('status') === 'awaiting_approval') {
                unset($filters['status']);
                $filters['ids'] = $awaiting;
            }

            $list = BugReportService::listForAdmin($campusIds, $filters, $perPage);
            $waiting = array_flip($awaiting);
            $list['data'] = array_map(fn (array $row): array => $row + ['awaiting_approval' => isset($waiting[(int) $row['id']])], $list['data']);

            return response()->json($list + ['awaiting_approval_count' => count($awaiting)]);
        }

        return response()->json(BugReportService::listForUser($userId, $reporterCampusIds, $filters, $perPage));
    }

    public function show(Request $request, $id)
    {
        $userId = $this->resolveUserId($request);
        $role = $request->attributes->get('auth_role');
        $campusIds = $this->resolveCampusIds($request);
        $isSuperAdmin = $role === 'super_admin';
        $seesAllBranchBugs = $isSuperAdmin;

        $bugId = (int) $id;

        if (!$this->canAccessBug($request, $bugId)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $detail = BugReportService::getDetail($bugId, $isSuperAdmin);
        if (!$detail) {
            return response()->json(['message' => 'Not found'], 404);
        }

        if (!$seesAllBranchBugs && (int) $detail['reporter_user_id'] !== (int) $userId) {
            return response()->json(['message' => 'Not found'], 404);
        }

        if ((int) $detail['reporter_user_id'] === (int) $userId) {
            BugReportService::markBugRead($userId, $bugId);
        }

        if ($isSuperAdmin && ($bug = \App\Models\BugReport::query()->find($bugId))) {
            // Automation is paused on this report until a super admin posts the release note (InappSafetyHold).
            $detail['safety_hold'] = \App\Operations\Inapp\InappSafetyHold::held($bug);
        }

        return response()->json($detail);
    }

    /**
     * GET /api/v1/bug-reports/{bugReport}/attachments/{attachment}?expires=&signature=
     * Signed attachment download/preview (#889): serves from private local disk with legacy public fallback.
     */
    public function showAttachment(Request $request, int $bugReport, int $attachment)
    {
        if (!URL::hasValidSignature($request, false)) {
            abort(403);
        }

        $record = BugReportAttachment::query()
            ->where('bug_report_id', $bugReport)
            ->whereKey($attachment)
            ->first();
        if (!$record instanceof BugReportAttachment) {
            abort(404);
        }

        $path = (string) $record->getAttribute('stored_path');
        $disk = BugReportService::resolveAttachmentDisk($path);
        if ($disk === null) {
            abort(404);
        }

        $fullPath = $disk->path($path);
        $detectedMime = @mime_content_type($fullPath) ?: (string) $record->getAttribute('mime_type');
        $safeInlineImages = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
        ];

        if (!in_array(strtolower($detectedMime), $safeInlineImages, true)) {
            $ext = preg_replace('/[^A-Za-z0-9]/', '', (string) pathinfo($path, PATHINFO_EXTENSION));
            $filename = "bug-{$bugReport}-attachment-{$attachment}" . ($ext !== '' ? ".{$ext}" : '');
            $headers['Content-Type'] = 'application/octet-stream';
            $headers['Content-Disposition'] = "attachment; filename=\"{$filename}\"";
        } else {
            $headers['Content-Type'] = strtolower($detectedMime);
        }

        $response = response()->file($fullPath, $headers);
        $response->setPrivate()->setMaxAge(300);

        return $response;
    }

    /** F13: own unfinished reports on this page, shown in the form before a duplicate is sent. */
    public function openOnPage(Request $request)
    {
        $userId = $this->resolveUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $pageKey = (string) $request->query('page_key', '');
        if ($pageKey === '' || strlen($pageKey) > 100) {
            return response()->json(['data' => []]);
        }
        // Only the campus the dialog is open in, so a hint never routes a problem into another campus's report.
        $branchId = (int) $request->query('branch_id', '0');
        $allowed = $this->resolveReporterCampusIds($request); // [] = super_admin, any campus
        if ($branchId < 1 || ($allowed !== [] && !in_array($branchId, $allowed, true))) {
            return response()->json(['data' => []]);
        }

        return response()->json([
            'data' => BugReportService::openOnPageForReporter($userId, [$branchId], $pageKey),
        ]);
    }

    public function unreadBadge(Request $request)
    {
        $userId = $this->resolveUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $role = (string) ($request->attributes->get('auth_role') ?? '');
        $isSuperAdmin = $role === 'super_admin';
        // #378: reporter 紅點計數要跨自己所有分校，否則切到 A 分校後 B 分校的回信變成「看不見的紅點」
        $campusIds = $isSuperAdmin
            ? $this->resolveCampusIds($request)
            : $this->resolveReporterCampusIds($request);

        return response()->json([
            'unread_count' => BugReportService::unreadBadgeCount($userId, $role, $campusIds),
        ]);
    }

    public function markInboxSeen(Request $request)
    {
        $userId = $this->resolveUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        BugReportService::markBugInboxSeenForSuperAdmin($userId);

        return response()->json(['ok' => true]);
    }

    public function addComment(Request $request, $id)
    {
        $request->validate([
            'body' => 'required|string|max:5000',
            'is_internal_note' => 'nullable|boolean',
        ]);

        $userId = $this->resolveUserId($request);
        $role = $request->attributes->get('auth_role');
        $bugId = (int) $id;
        $isSuperAdmin = $role === 'super_admin';

        if (!$this->canAccessBug($request, $bugId)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $detail = BugReportService::getDetail($bugId, true);
        if (!$detail) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $canComment = $isSuperAdmin || ((int) $detail['reporter_user_id'] === (int) $userId);
        if (!$canComment) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $isInternal = filter_var($request->input('is_internal_note', false), FILTER_VALIDATE_BOOLEAN);
        if ($isInternal && !$isSuperAdmin) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        if (!$isInternal && !$isSuperAdmin) {
            $comment = BugReportService::addReporterCommentAndReopen($bugId, (int) $userId, $request->input('body'));
        } elseif (!$isInternal && (int) $detail['reporter_user_id'] === (int) $userId) {
            $comment = BugReportService::addSelfFiledAdminPublicComment($bugId, (int) $userId, $request->input('body'));
        } else {
            $comment = BugReportService::addComment($bugId, $userId, $request->input('body'), $isInternal);
        }

        return response()->json([
            'id' => $comment->id,
            'created_at' => $comment->created_at->toIso8601String(),
        ], 201);
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:new,triaged,in_progress,resolved,closed',
            'note' => 'nullable|string|max:500',
            'production_revision' => 'nullable|string|max:40',
            'deploy_run_id' => 'nullable|string|max:64',
            'evidence_exception_reason' => 'nullable|string|max:500',
            'disposition' => 'nullable|string|in:bug,suggestion,ux_friction,duplicate,already_solved,not_planned,needs_info',
            'github_issue_url' => 'nullable|string|max:500',
            'github_pr_url' => 'nullable|string|max:500',
            'engineering_required' => 'nullable|boolean',
        ]);

        $userId = $this->resolveUserId($request);
        $bugId = (int) $id;

        if (!$this->canAccessBug($request, $bugId)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $role = $request->attributes->get('auth_role');
        $isSuperAdmin = $role === 'super_admin';

        $result = BugReportService::changeStatus(
            $bugId,
            $userId,
            $request->input('status'),
            $request->input('note'),
            [
                'production_revision' => $request->input('production_revision'),
                'deploy_run_id' => $request->input('deploy_run_id'),
                'evidence_exception_reason' => $request->input('evidence_exception_reason'),
                'allow_exception' => $isSuperAdmin,
                // GitHub #3750: staff resolves must name both reporter-verify outcomes.
                'require_both_outcomes_reply' => true,
                'disposition' => $request->input('disposition'),
                'github_issue_url' => $request->input('github_issue_url'),
                'github_pr_url' => $request->input('github_pr_url'),
                'engineering_required' => $request->has('engineering_required')
                    ? $request->boolean('engineering_required')
                    : null,
            ]
        );
        if (!$result['ok']) {
            return response()->json([
                'ok' => false,
                'code' => isset($result['code']) ? $result['code'] : 'invalid_transition',
                'message' => isset($result['message']) ? $result['message'] : 'Invalid status transition',
            ], 422);
        }

        return response()->json(['ok' => true]);
    }

    public function updateCommentVisibility(Request $request, $id, $commentId)
    {
        $request->validate([
            'is_internal_note' => 'required|boolean',
        ]);

        $bugId = (int) $id;
        $commentIdInt = (int) $commentId;

        if (!$this->canAccessBug($request, $bugId)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        try {
            $comment = BugReportService::updateCommentVisibility($bugId, $commentIdInt, $request->boolean('is_internal_note'), $this->resolveUserId($request));
        } catch (\DomainException $e) {
            $message = match ($e->getMessage()) {
                'cannot_hide_reply_while_resolved' => '回報是「已解決」狀態時，不能把最新一則公開回覆改成內部備註。',
                'cannot_hide_recorded_answer' => '要把這則答覆改為內部備註，請先將回報改為「處理中」。',
                default => throw $e,
            };
            return response()->json(['ok' => false, 'code' => $e->getMessage(), 'message' => $message], 422);
        }
        if (!$comment) {
            return response()->json(['message' => 'Not found'], 404);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Reporter confirms or rejects a resolved bug.
     * verdict=confirmed → closed; verdict=reopened → in_progress
     * Only the original reporter may call this; bug must be in 'resolved' state.
     */
    public function reporterVerify(Request $request, $id)
    {
        $request->validate([
            'verdict' => 'required|in:confirmed,reopened',
            'note'    => 'nullable|string|max:500',
        ]);

        $userId    = $this->resolveUserId($request);
        if (!$userId) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $bugId = (int) $id;

        if (!$this->canAccessBug($request, $bugId)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $detail = BugReportService::getDetail($bugId, false);
        if (!$detail) {
            return response()->json(['message' => 'Not found'], 404);
        }

        if ((int) $detail['reporter_user_id'] !== $userId) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        if ($detail['status'] !== 'resolved') {
            return response()->json(['message' => '只有狀態為「已解決」的回報才能驗收'], 422);
        }

        $newStatus = $request->input('verdict') === 'confirmed' ? 'closed' : 'in_progress';
        $note      = $request->input('note')
            ?: ($newStatus === 'closed' ? '回報者確認已修好' : '回報者反映問題仍存在');

        $result = BugReportService::changeStatus($bugId, $userId, $newStatus, $note);
        if (!$result['ok']) {
            return response()->json([
                'ok' => false,
                'code' => isset($result['code']) ? $result['code'] : 'invalid_transition',
                'message' => isset($result['message']) ? $result['message'] : 'Invalid status transition',
            ], 422);
        }

        return response()->json(['ok' => true, 'new_status' => $newStatus]);
    }

    // ── Helpers ───────────────────────────────────────────────────

    /**
     * #378: reporter 自己的回報跨分校可存取（仍須仍隸屬於該分校），
     * 與 index/show 一致；避免 branch_id 查詢參數讓 reporter-verify 誤 404。
     */
    private function canAccessBug(Request $request, int $bugId): bool
    {
        $userId = $this->resolveUserId($request);
        $role = $request->attributes->get('auth_role');
        $isSuperAdmin = $role === 'super_admin';

        if ($isSuperAdmin) {
            return BugReportService::belongsToCampus($bugId, $this->resolveCampusIds($request));
        }

        $reporterCampusIds = $this->resolveReporterCampusIds($request);
        if ($userId && BugReportService::belongsToCampusForReporter($bugId, $userId, $reporterCampusIds)) {
            return true;
        }

        return BugReportService::belongsToCampus($bugId, $this->resolveCampusIds($request));
    }

    private function resolveUserId(Request $request): ?int
    {
        $authUser = $request->attributes->get('auth_user');
        return $authUser?->id ? (int) $authUser->id : null;
    }

    private function resolveCampusIds(Request $request): array
    {
        $role = $request->attributes->get('auth_role');
        if ($role === 'super_admin') {
            return [];
        }
        $campusIds = array_map('intval', $request->attributes->get('auth_campus_ids', []));

        $branchId = (int) $request->input('branch_id', 0);
        if ($branchId > 0 && !empty($campusIds)) {
            if (!in_array($branchId, $campusIds, true)) {
                // Authorization is unchanged — the user still cannot act on a campus
                // outside their approved set. But the response is now actionable instead
                // of an opaque "Forbidden": this is the failure teachers hit when the
                // bug-report widget tags a branch the account is not authorized for
                // (e.g. a 新莊 teacher whose UserCampus row for that branch is pending).
                // See #1055.
                abort(response()->json([
                    'message' => '無法存取分校 #' . $branchId . '：此帳號未獲授權存取該分校。'
                        . '請改用您所屬分校操作，或聯繫管理員開通權限。',
                    'code' => 'campus_not_authorized',
                    'branch_id' => $branchId,
                    'allowed_campus_ids' => array_values($campusIds),
                ], 403));
            }
            return [$branchId];
        }

        return $campusIds;
    }

    /**
     * #378: 「我自己的 bug 回報」永遠以使用者全部 auth_campus_ids 計算，
     * 忽略 branch_id query。這是 reporter-mode 視角，與 store/super_admin 視角不同。
     *
     * 仍受 auth_campus_ids 限制（離開的分校不可看），避免越權。
     */
    private function resolveReporterCampusIds(Request $request): array
    {
        $role = $request->attributes->get('auth_role');
        if ($role === 'super_admin') {
            return [];
        }
        return array_map('intval', $request->attributes->get('auth_campus_ids', []));
    }
}
