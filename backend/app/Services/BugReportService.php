<?php

namespace App\Services;

use App\Models\BugReport;
use App\Models\BugReportAttachment;
use App\Models\BugReportComment;
use App\Models\BugReportEvidence;
use App\Models\BugReportStatusLog;
use App\Models\BugReportUserRead;
use App\Models\User;
use App\Operations\Inapp\InappRetestReply;
use App\Operations\Inapp\InappStandingPolicy;
use App\Operations\Inapp\InappSupportCommentOrigin;
use App\Operations\Inapp\NativeInappCommentOrigin;
use App\Operations\Inapp\RetestDelivery;
use App\Operations\Inapp\SelfFiledInvitation;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class BugReportService
{
    public const MAX_ATTACHMENTS = 5;

    public const ATTACHMENT_URL_TTL_MINUTES = 30;

    public const REPORTER_TIMEOUT_MIN_DAYS = 3;

    /** Structured status-log marker for product disposition (no schema migration). */
    public const DISPOSITION_MARKER = '[product_disposition]';

    /** Structured status-log marker for production resolve evidence. */
    public const RESOLUTION_EVIDENCE_MARKER = '[resolution_evidence]';

    /**
     * Product disposition kinds (semantic completeness for closed-loop V1).
     * Maps to INAPP_PRODUCT_LOOP_EXECUTION_POLICY_V1 classes without requiring a new enum column.
     *
     * @var list<string>
     */
    public const DISPOSITION_KINDS = [
        'bug',
        'suggestion',
        'ux_friction',
        'duplicate',
        'already_solved',
        'not_planned',
        'needs_info',
    ];

    /** Suggestion-style outcomes that close the in-app ticket; the GitHub issue is the backlog of record (F12). */
    public const LOGGED_CLOSE_KINDS = ['suggestion', 'ux_friction', 'not_planned', 'duplicate'];
    /** Machine marker line on the close log; stripped from note_display like the other markers. */
    public const CLOSED_AS_LOGGED_NOTE = '[closed_as_logged]';

    /**
     * Both reporter-verify outcomes (GitHub #3750). Resolving through the staff API requires the
     * latest public reply to name both, so the reporter knows how to accept or reopen the fix.
     * Labels match the reporter-verify buttons; the frontend template is checked against this list.
     */
    public const RESOLVE_REPLY_OUTCOMES = ['confirm' => '確認已修好', 'reopen' => '問題仍存在'];

    /** The instruction text inside the prefilled resolve reply (frontend/src/lib/bugResolveReply.js); it must be replaced before sending. */
    public const RESOLVE_REPLY_PLACEHOLDER = '（請用一句話說明修了什麼）';

    public const RESOLVE_REPLY_REQUIRED_PHRASES = [
        self::RESOLVE_REPLY_OUTCOMES['confirm'],
        self::RESOLVE_REPLY_OUTCOMES['reopen'],
    ];

    public const AWAITING_REPORTER_TIMEOUT_DAYS = 14;
    public const RETEST_REQUEST_PATTERN = InappRetestReply::RETEST_REQUEST_PATTERN;
    public const AWAITING_REPORTER_QUESTION_PATTERN = '/(?<![申邀聲])(?:請(?![求款假])|麻煩).{0,60}?(?:回覆|回答|確認|提供|告訴|告知|說明|補|上傳)|[？?]/u';

    public static function asksForRetest(string $reply): bool
    {
        return InappRetestReply::invites($reply, self::RESOLVE_REPLY_OUTCOMES);
    }

    private const VALID_TRANSITIONS = [
        'new' => ['triaged', 'in_progress', 'closed'],
        'triaged' => ['in_progress', 'closed'],
        'in_progress' => ['resolved', 'closed'],
        'resolved' => ['in_progress', 'closed'],
        'closed' => ['in_progress'],
    ];

    /** Disposition kinds that normally do not require engineering work. */
    private const NON_ENGINEERING_DISPOSITIONS = [
        'duplicate',
        'already_solved',
        'not_planned',
        'needs_info',
    ];

    public static function create(array $data): BugReport
    {
        return BugReport::create($data);
    }

    /**
     * Store uploaded files and return the count of failures.
     * If the storage disk is unavailable, the failure is logged and the bug
     * report itself is preserved (graceful degradation).
     *
     * @param  array<int, UploadedFile>  $files
     * @return int  Number of attachments that failed to store
     */
    public static function attachUploadedFiles(BugReport $bug, array $files): int
    {
        $files = array_values(array_filter($files, fn ($f) => $f instanceof UploadedFile && $f->isValid()));
        $files = array_slice($files, 0, self::MAX_ATTACHMENTS);
        if (empty($files)) {
            return 0;
        }

        // Slow filesystem I/O must not hold a database row lock. Each attempt owns
        // an unpredictable directory so a rejected retry can never delete a
        // previously accepted file, including when an UploadedFile is reused.
        $directory = 'bug-reports/'.$bug->id.'/'.Str::uuid();
        $staged = [];
        $ownedPaths = [];
        $failCount = 0;
        foreach ($files as $file) {
            $ownedPath = null;
            try {
                $ownedPath = $directory.'/'.$file->hashName();
                $ownedPaths[] = $ownedPath;
                $storedPath = $file->store($directory, 'local');
                if ($storedPath !== $ownedPath
                    || !\App\Support\PrivateAttachmentFolders::finishNewFile(Storage::disk('local'), $storedPath)) {
                    throw new \RuntimeException('Attachment storage did not complete');
                }
                $staged[] = [
                    'bug_report_id' => $bug->id,
                    'stored_path' => $storedPath,
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getClientMimeType(),
                    'size' => (int) $file->getSize(),
                    'created_at' => Carbon::now(),
                ];
            } catch (\Throwable $e) {
                $failCount++;
                if ($ownedPath !== null) {
                    self::discardAttachmentFiles($bug, [$ownedPath]);
                }
                \Illuminate\Support\Facades\Log::warning('[BugReport] attachment storage failed', [
                    'bug_id'   => $bug->id,
                    'filename' => $file->getClientOriginalName(),
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        \App\Support\PrivateAttachmentFolders::openAll();

        if ($staged === []) {
            return $failCount;
        }

        $discardPaths = $ownedPaths;
        try {
            $admitted = DB::transaction(function () use ($bug, $staged) {
                $locked = BugReport::query()->whereKey($bug->id)->lockForUpdate()->firstOrFail();
                // Both callers attach to an empty report. A current presence
                // read is required even after the parent lock: an outer caller
                // may already have an old RR snapshot that still counts zero.
                if ($locked->attachments()->select('id')->lockForUpdate()->first() !== null) {
                    return false;
                }
                foreach ($staged as $attachment) {
                    BugReportAttachment::create($attachment);
                }
                return true;
            });
        } catch (\Throwable $e) {
            $admitted = false;
            $failCount += count($staged);
            Log::warning('[BugReport] attachment admission interrupted', ['bug_id' => $bug->id, 'error_type' => $e::class]);
            try {
                // The old server transaction may still be committing after an
                // acknowledgement error. Wait on the same parent as admission,
                // then use current reads (also safe in an outer caller's old RR
                // snapshot). If settlement cannot be verified, retain the files.
                $referenced = DB::transaction(function () use ($bug, $ownedPaths) {
                    BugReport::query()->whereKey($bug->id)->lockForUpdate()->firstOrFail();
                    return BugReportAttachment::query()->useWritePdo()
                        ->where('bug_report_id', $bug->id)->whereIn('stored_path', $ownedPaths)
                        ->lockForUpdate()->pluck('stored_path')->all();
                });
                $discardPaths = array_values(array_diff($ownedPaths, $referenced));
            } catch (\Throwable $verificationError) {
                $discardPaths = [];
                Log::warning('[BugReport] attachment cleanup deferred', ['bug_id' => $bug->id]);
            }
        }

        if (!$admitted && !self::discardAttachmentFiles($bug, $discardPaths)) {
            $failCount = count($files);
        }
        $bug->unsetRelation('attachments');

        return $failCount;
    }

    /** Delete only exact paths owned by this attempt, never a report directory or another worker's files. */
    private static function discardAttachmentFiles(BugReport $bug, array $paths): bool
    {
        if ($paths === []) {
            return true;
        }
        $ok = true;
        foreach (['local', 'public'] as $diskName) {
            try {
                $disk = Storage::disk($diskName);
                $existing = array_values(array_filter($paths, static fn (string $p): bool => $disk->exists($p)));
                if ($existing !== [] && !$disk->delete($existing)) {
                    $ok = false;
                }
            } catch (\Throwable $e) {
                $ok = false;
                // The report/accepted metadata remains intact; cleanup failure is observable.
            }
        }
        if ($ok) {
            return true;
        }
        Log::warning('[BugReport] attachment cleanup failed', ['bug_id' => $bug->id]);
        return false;
    }

    private const SORT_WHITELIST = [
        'created_at_desc' => ['created_at', 'DESC'],
        'created_at_asc'  => ['created_at', 'ASC'],
        'updated_at_desc' => ['activity_at', 'DESC'],
        'severity_desc'   => null, // handled specially
    ];

    public static function listForUser(int $userId, array $campusIds, array $filters = [], int $perPage = 20, ?int $page = null): array
    {
        $query = BugReport::query()->where('reporter_user_id', $userId)
            ->withCount(['attachments', 'comments' => fn ($q) => $q->where('is_internal_note', false)])->withPublicActivity();

        if (!empty($campusIds)) {
            $query->whereIn('CampusID', $campusIds);
        }

        self::applyFilters($query, $filters);
        self::applySort($query, $filters['sort'] ?? null, false);

        // Keep the newest case first on timestamp ties. Tool callers pin the page independently of the HTTP query.
        $rows = $query->orderByDesc('id')->paginate($perPage, page: $page);

        return self::formatPaginated($rows);
    }

    /**
     * @param  array<int, int>|null  $awaitingApproval  reports with a request waiting for the head-office approver who is asking (#6933)
     */
    public static function listForAdmin(array $campusIds, array $filters = [], int $perPage = 20, ?array $awaitingApproval = null): array
    {
        $query = BugReport::query()->withCount(['attachments', 'comments'])->withPublicActivity();

        if (!empty($campusIds)) {
            $query->whereIn('CampusID', $campusIds);
        }

        self::applyFilters($query, $filters);
        self::applySort($query, $filters['sort'] ?? null, true);

        $rows = $query->paginate($perPage);

        $payload = self::formatPaginated($rows);
        if ($awaitingApproval !== null) {
            $waiting = array_flip($awaitingApproval);
            $payload['data'] = array_map(fn (array $row): array => $row + ['awaiting_approval' => isset($waiting[(int) $row['id']])], $payload['data']);
            $payload['awaiting_approval_count'] = count($awaitingApproval);
        }

        return $payload;
    }

    public static function getDetail(int $bugId, bool $includeInternalNotes = false): ?array
    {
        $bug = BugReport::find($bugId);
        if (!$bug) {
            return null;
        }

        // Capture before assembling detail so later changes can only invalidate the proof.
        $writebackEvidence = BugReportWritebackEvidence::capture($bug);

        $commentsQuery = $bug->comments()->with('author')->orderBy('id');
        if (!$includeInternalNotes) {
            $commentsQuery->where('is_internal_note', false);
        }
        $commentModels = $commentsQuery->get();
        $lastPublicReply = $commentModels->where('is_internal_note', false)->max('created_at');
        $support = InappSupportCommentOrigin::ids($bug, $commentModels);
        $comments = $commentModels->map(fn ($c) => [
            'id' => $c->id,
            'author_user_id' => $c->author_user_id,
            'author_name' => $c->author?->Name ?? '',
            'origin' => isset($support[$c->id]) ? 'support' : ((int) $c->author_user_id === (int) $bug->reporter_user_id ? 'reporter' : 'staff'),
            'body' => $c->body,
            'is_internal_note' => $c->is_internal_note,
            'created_at' => $c->created_at->toIso8601String(),
        ])->all();

        // A review can append a second close in the same second. Match latestLoggedClose's ID tie-break.
        $statusLogModels = $bug->statusLogs()->with('changedByUser')->orderBy('created_at')->orderBy('id')->get();
        $statusLogs = $statusLogModels->map(fn ($l) => [
            'from_status' => $l->from_status,
            'to_status' => $l->to_status,
            'changed_by_name' => $l->changedByUser?->Name ?? '',
            'note' => $l->note,
            'note_display' => self::stripMachineMarkers((string) ($l->note ?? '')),
            'created_at' => $l->created_at?->toIso8601String(),
        ])->all();

        // Root-relative temporary signed URL so images load on the same host the browser uses
        // (LAN IP / reverse proxy) while keeping attachments off the public web disk (#889).
        $attachments = $bug->attachments()->orderBy('id')->get()->map(fn ($a) => [
            'id' => $a->id,
            'url' => self::signedAttachmentUrl((int) $bug->id, (int) $a->id),
            'original_name' => $a->original_name,
            'mime_type' => $a->mime_type,
        ])->all();

        // Public evidence is opt-in by type. Ship this boundary before any internal append-only producer,
        // so rolling that producer back never exposes its provenance metadata or inflates delivery evidence.
        $evidenceRows = $bug->evidence()->where('evidence_type', BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION)->orderBy('id')->get()->map(fn ($e) => [
            'id' => $e->id,
            'evidence_type' => $e->evidence_type,
            'production_revision' => $e->production_revision,
            'deploy_run_id' => $e->deploy_run_id,
            'source_ref' => $e->source_ref,
            'verified_by' => $e->verified_by,
            'verified_at' => $e->verified_at?->toIso8601String(),
            'metadata' => $e->metadata,
        ])->all();

        $productLoop = self::buildProductLoopProjection(
            $bug,
            $comments,
            $statusLogModels->all(),
            $evidenceRows
        );

        return [
            'writeback_evidence' => $writebackEvidence,
            'id' => $bug->id,
            'campus_id' => $bug->CampusID,
            'reporter_user_id' => $bug->reporter_user_id,
            'reporter_name' => $bug->reporter?->Name ?? '',
            'title' => $bug->title,
            'description' => $bug->description,
            'severity' => $bug->severity,
            'status' => $bug->status,
            'page_key' => $bug->page_key,
            'url' => $bug->url,
            'client_info' => $bug->client_info,
            'created_at' => $bug->created_at?->toIso8601String(),
            'updated_at' => max($bug->updated_at, $lastPublicReply)?->toIso8601String(),
            'comments' => $comments,
            'status_logs' => $statusLogs,
            'attachments' => $attachments,
            'evidence' => $evidenceRows,
            'product_loop' => $productLoop,
            // GitHub #3750: the staff UI builds its resolve reply from the running backend's list.
            'resolve_reply_outcomes' => self::RESOLVE_REPLY_OUTCOMES,
        ];
    }

    public static function addComment(int $bugId, int $authorId, string $body, bool $isInternal = false): BugReportComment
    {
        return DB::transaction(function () use ($bugId, $authorId, $body, $isInternal) {
            $bug = BugReport::whereKey($bugId)->lockForUpdate()->firstOrFail();
            $comment = BugReportComment::create([
                'bug_report_id' => $bugId, 'author_user_id' => $authorId, 'body' => $body,
                'is_internal_note' => $isInternal, 'created_at' => Carbon::now(),
            ]);
            if (!$isInternal && !InappRetestReply::usesLegacyFormat($body) && self::asksForRetest($body)) {
                RetestDelivery::record($bug, $comment, $authorId);
            }

            return $comment;
        });
    }

    /**
     * Determine whether a current production verification event can satisfy
     * the reporter-timeout evidence gate for a historical resolve.
     */
    public static function hasValidAppendOnlyResolutionEvidence(int $bugId, Carbon $resolvedAt): bool
    {
        return BugReportEvidence::query()
            ->where('bug_report_id', $bugId)
            ->where('evidence_type', BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION)
            ->whereNotNull('production_revision')
            ->where('verified_at', '>=', $resolvedAt)
            ->get()
            ->contains(static function (BugReportEvidence $evidence): bool {
                $revision = $evidence->getAttribute('production_revision');
                $verifiedAt = $evidence->getAttribute('verified_at');

                return is_string($revision)
                    && preg_match('/^[0-9a-f]{7,40}$/i', $revision) === 1
                    && $verifiedAt instanceof Carbon;
            });
    }

    public static function updateCommentVisibility(int $bugId, int $commentId, bool $isInternal, int $actorId = 0): ?BugReportComment
    {
        return DB::transaction(function () use ($bugId, $commentId, $isInternal, $actorId) {
            // Same parent-first order as reviewed closes. The API supplies the acting administrator.
            $bug = BugReport::whereKey($bugId)->lockForUpdate()->first();
            if (!$bug) return null;
            $comment = BugReportComment::whereKey($commentId)->where('bug_report_id', $bugId)->lockForUpdate()->first();
            if (!$comment) return null;
            if ($isInternal && !$comment->is_internal_note) {
                if ($bug->status === 'resolved') {
                    // Keep the last posted reply protected, and any older note just made public after it.
                    [$public] = RetestDelivery::publicReplies($bug, lock: true);
                    if ((int) $public->max('id') === $commentId || (int) $public->first()?->id === $commentId) {
                        throw new \DomainException('cannot_hide_reply_while_resolved');
                    }
                }
                if ($bug->status === 'closed') {
                    $close = self::loggedCloseDisposition($bugId);
                    if (($close['kind'] ?? null) === 'answered' && ($close['answer_comment_id'] ?? null) === $commentId) {
                        throw new \DomainException('cannot_hide_recorded_answer');
                    }
                }
            }
            $comment->is_internal_note = $isInternal;
            if (!$comment->save()) throw new \RuntimeException('Comment visibility was not saved.');
            if (!$isInternal && $comment->wasChanged('is_internal_note')) RetestDelivery::record($bug, $comment, $actorId);

            return $comment;
        });
    }

    /**
     * Change bug status. When transitioning to `resolved`, requires Evidence Contract fields
     * via $options (see assertResolvedEvidence).
     *
     * Optional product-loop fields (no schema migration — stored as structured status-log markers):
     * - disposition: one of DISPOSITION_KINDS
     * - github_issue_url / github_pr_url: engineering references
     * - engineering_required: bool (defaults from disposition kind)
     *
     * @param  array{
     *   production_revision?: ?string,
     *   deploy_run_id?: ?string,
     *   evidence_exception_reason?: ?string,
     *   allow_exception?: bool,
     *   require_both_outcomes_reply?: bool,
     *   reopen_by_timeout?: bool,
     *   disposition?: ?string,
     *   github_issue_url?: ?string,
     *   github_pr_url?: ?string,
     *   engineering_required?: bool|null
     * }  $options
     * @return array{ok: bool, code?: string, message?: string}
     */
    public static function changeStatus(
        int $bugId,
        int $changedBy,
        string $newStatus,
        ?string $note = null,
        array $options = []
    ): array {
        $bug = BugReport::find($bugId);
        if (!$bug) {
            return ['ok' => false, 'code' => 'not_found', 'message' => 'Bug not found'];
        }

        $fromStatus = (string) $bug->getRawOriginal('status');
        $allowed = self::VALID_TRANSITIONS[$fromStatus] ?? [];
        if ($fromStatus === 'closed' && !empty($options['reopen_by_timeout'])) {
            // Only reopenIfClosedByTimeout passes this; the admin status API never does.
            $allowed[] = 'triaged';
        }
        if (!in_array($newStatus, $allowed, true)) {
            return ['ok' => false, 'code' => 'invalid_transition', 'message' => 'Invalid status transition'];
        }

        $dispositionPayload = null;
        if (array_key_exists('disposition', $options) && $options['disposition'] !== null && $options['disposition'] !== '') {
            $dispositionPayload = self::normalizeDispositionOptions($options);
            if (!$dispositionPayload['ok']) {
                return $dispositionPayload;
            }
        } elseif (!empty($options['github_issue_url']) || !empty($options['github_pr_url'])) {
            // Validate URLs first. Resolve-time PR is persisted on [resolution_evidence]
            // below — never write a null-kind disposition for PR-only updates.
            $linkCheck = self::normalizeDispositionOptions(array_merge($options, [
                'disposition' => null,
                'link_only' => true,
            ]));
            if (!$linkCheck['ok']) {
                return $linkCheck;
            }

            // Accepted input: attach/update issue URL without re-stating disposition.
            // Merge into the latest non-null disposition kind so the link is persisted
            // without clobbering product_loop.disposition to null.
            if (!empty($options['github_issue_url'])) {
                $prior = self::latestDispositionWithKind($bugId);
                if ($prior === null || empty($prior['kind'])) {
                    return [
                        'ok' => false,
                        'code' => 'disposition_required_for_issue_link',
                        'message' => 'github_issue_url without disposition requires a prior product disposition on this feedback',
                    ];
                }
                $mergeOpts = [
                    'disposition' => $prior['kind'],
                    'github_issue_url' => $options['github_issue_url'],
                    'engineering_required' => array_key_exists('engineering_required', $prior)
                        ? $prior['engineering_required']
                        : null,
                ];
                // Keep prior PR on the disposition record unless caller supplies a new one
                // outside the resolve path (resolve PR goes to resolution evidence).
                if (!empty($options['github_pr_url']) && $newStatus !== 'resolved') {
                    $mergeOpts['github_pr_url'] = $options['github_pr_url'];
                } elseif (!empty($prior['github_pr_url'])) {
                    $mergeOpts['github_pr_url'] = $prior['github_pr_url'];
                }
                $dispositionPayload = self::normalizeDispositionOptions($mergeOpts);
                if (!$dispositionPayload['ok']) {
                    return $dispositionPayload;
                }
            }
        }

        $statusNote = $note;
        $resolutionPayload = null;
        if ($newStatus === 'resolved') {
            $evidence = self::assertResolvedEvidence($bugId, array_merge($options, [
                'resolver_user_id' => $changedBy,
                'reporter_user_id' => (int) $bug->reporter_user_id,
            ]));
            if (!$evidence['ok']) {
                Log::info('bug_resolve_rejected', [
                    'bug_id' => $bugId,
                    'code' => isset($evidence['code']) ? $evidence['code'] : 'evidence_rejected',
                    'from_status' => $fromStatus,
                ]);
                return $evidence;
            }
            $resolutionPayload = [
                'production_revision' => $evidence['production_revision'] ?? null,
                'deploy_run_id' => $evidence['deploy_run_id'] ?? null,
                'evidence_exception_reason' => $evidence['evidence_exception_reason'] ?? null,
                'resolver_user_id' => $changedBy,
                'resolved_at' => Carbon::now()->toIso8601String(),
            ];
            if (!empty($options['github_pr_url'])) {
                $prUrl = self::normalizeGithubUrl((string) $options['github_pr_url'], 'pull');
                if ($prUrl === null) {
                    return [
                        'ok' => false,
                        'code' => 'invalid_github_pr_url',
                        'message' => 'github_pr_url must be an https GitHub pull request URL',
                    ];
                }
                $resolutionPayload['github_pr_url'] = $prUrl;
            }
            $encoded = self::RESOLUTION_EVIDENCE_MARKER . json_encode($resolutionPayload, JSON_UNESCAPED_UNICODE);
            $statusNote = $note ? ($encoded . "\n" . $note) : $encoded;
        }

        if ($dispositionPayload !== null && ($dispositionPayload['payload'] ?? null) !== null) {
            $encodedDisposition = self::DISPOSITION_MARKER
                . json_encode($dispositionPayload['payload'], JSON_UNESCAPED_UNICODE);
            $statusNote = $statusNote
                ? ($encodedDisposition . "\n" . $statusNote)
                : $encodedDisposition;
        }

        $createdLogId = null;
        DB::transaction(function () use (
            $bug,
            $changedBy,
            $newStatus,
            $statusNote,
            $resolutionPayload,
            &$createdLogId
        ) {
            $fromStatus = $bug->status;
            $bug->status = $newStatus;
            $bug->save();

            $log = BugReportStatusLog::create([
                'bug_report_id' => $bug->id,
                'changed_by' => $changedBy,
                'from_status' => $fromStatus,
                'to_status' => $newStatus,
                'note' => $statusNote,
                'created_at' => Carbon::now(),
            ]);
            $createdLogId = (int) $log->id;

            // Append-only production evidence when resolve includes a verified SHA.
            // Exception-only resolves keep the legacy status-log marker only.
            if (
                $newStatus === 'resolved'
                && !empty($resolutionPayload['production_revision'])
            ) {
                $evidence = new BugReportEvidence();
                $evidence->fill([
                    'bug_report_id' => $bug->id,
                    'evidence_type' => BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION,
                    'production_revision' => $resolutionPayload['production_revision'],
                    'deploy_run_id' => $resolutionPayload['deploy_run_id'] ?? null,
                    'source_ref' => 'live_resolve:status_log:' . $createdLogId,
                    'verified_by' => $changedBy,
                    'verified_at' => Carbon::now(),
                    'metadata' => [
                        'status_log_id' => $createdLogId,
                        'github_pr_url' => $resolutionPayload['github_pr_url'] ?? null,
                    ],
                    'created_at' => Carbon::now(),
                ]);
                $evidence->save();
            }
        });

        return ['ok' => true];
    }

    /**
     * Evidence Contract: public reply + production revision (or approved exception).
     * Does not parse free-form "done" claims as evidence.
     *
     * When `require_both_outcomes_reply` is set (staff API path only, GitHub #3750), the latest
     * qualifying public comment must also contain every RESOLVE_REPLY_REQUIRED_PHRASES entry.
     * Qualifying = posted after the latest reopen (transition out of resolved/closed), and not
     * authored by the reporter unless the reporter is the resolver.
     *
     * @param  array{
     *   production_revision?: ?string,
     *   deploy_run_id?: ?string,
     *   evidence_exception_reason?: ?string,
     *   allow_exception?: bool,
     *   require_both_outcomes_reply?: bool,
     *   resolver_user_id?: int,
     *   reporter_user_id?: int
     * }  $options
     * @return array{ok: bool, code?: string, message?: string, production_revision?: ?string, deploy_run_id?: ?string, evidence_exception_reason?: ?string}
     */
    public static function assertResolvedEvidence(int $bugId, array $options = []): array
    {
        $hasPublic = BugReportComment::query()
            ->where('bug_report_id', $bugId)
            ->where('is_internal_note', false)
            ->exists();
        if (!$hasPublic) {
            return [
                'ok' => false,
                'code' => 'missing_public_reply',
                'message' => 'resolved requires a public (non-internal) comment visible to the reporter',
            ];
        }

        if (!empty($options['require_both_outcomes_reply'])) {
            // A previous cycle's reply does not count once the reporter reopened (same rule as Phase-C).
            $reopenedAt = BugReportStatusLog::query()
                ->where('bug_report_id', $bugId)
                ->whereIn('from_status', ['resolved', 'closed'])
                ->max('created_at');
            $reporterId = (int) ($options['reporter_user_id'] ?? 0);
            $resolverId = (int) ($options['resolver_user_id'] ?? 0);
            $latest = BugReportComment::query()
                ->where('bug_report_id', $bugId)
                ->where('is_internal_note', false)
                ->when($reopenedAt, fn ($q) => $q->where('created_at', '>', $reopenedAt))
                ->orderByDesc('id')
                ->first(['author_user_id', 'body']);
            // The reporter's own comment is never the staff reply, even when it quotes the button labels; and
            // when the reporter wrote after the staff reply, staff must answer that first (#3959).
            if ($latest && $reporterId > 0 && $reporterId !== $resolverId && (int) $latest->author_user_id === $reporterId) {
                return [
                    'ok' => false,
                    'code' => 'missing_both_outcomes_reply',
                    'message' => '回報者在最後一則公開回覆之後又留言了。請先回覆這則留言（回覆中要寫出「'
                        . implode('」與「', self::RESOLVE_REPLY_REQUIRED_PHRASES) . '」），再標記已解決。',
                ];
            }
            $latestPublicBody = (string) ($latest->body ?? '');
            if (mb_strpos($latestPublicBody, self::RESOLVE_REPLY_PLACEHOLDER) !== false) {
                return [
                    'ok' => false,
                    'code' => 'resolve_reply_placeholder',
                    'message' => '最新一則公開留言還留著範本文字' . self::RESOLVE_REPLY_PLACEHOLDER . '。請改成實際修了什麼，再標記已解決。',
                ];
            }
            $missing = array_values(array_filter(
                self::RESOLVE_REPLY_REQUIRED_PHRASES,
                static fn (string $phrase): bool => mb_strpos($latestPublicBody, $phrase) === false
            ));
            if ($missing !== []) {
                $quoted = implode('與', array_map(static fn (string $p): string => '「' . $p . '」', self::RESOLVE_REPLY_REQUIRED_PHRASES));
                return [
                    'ok' => false,
                    'code' => 'missing_both_outcomes_reply',
                    'message' => '標記已解決前，最新一則公開留言必須同時寫出' . $quoted
                        . '，讓回報者知道怎麼驗收或退回（缺少：' . implode('、', $missing) . '）。',
                ];
            }
        }

        $revision = isset($options['production_revision']) ? trim((string) $options['production_revision']) : '';
        $deployRunId = isset($options['deploy_run_id']) ? trim((string) $options['deploy_run_id']) : '';
        $exception = isset($options['evidence_exception_reason'])
            ? trim((string) $options['evidence_exception_reason'])
            : '';
        $allowException = !empty($options['allow_exception']);

        if ($revision !== '') {
            if (!preg_match('/^[0-9a-f]{7,40}$/i', $revision)) {
                return [
                    'ok' => false,
                    'code' => 'invalid_production_revision',
                    'message' => 'production_revision must be a git SHA (7–40 hex chars)',
                ];
            }
            return [
                'ok' => true,
                'production_revision' => strtolower($revision),
                'deploy_run_id' => $deployRunId !== '' ? $deployRunId : null,
                'evidence_exception_reason' => null,
            ];
        }

        if ($exception !== '') {
            if (!$allowException) {
                return [
                    'ok' => false,
                    'code' => 'exception_forbidden',
                    'message' => 'evidence_exception_reason requires super_admin',
                ];
            }
            if (mb_strlen($exception) < 20) {
                return [
                    'ok' => false,
                    'code' => 'exception_too_short',
                    'message' => 'evidence_exception_reason must be at least 20 characters',
                ];
            }
            return [
                'ok' => true,
                'production_revision' => null,
                'deploy_run_id' => $deployRunId !== '' ? $deployRunId : null,
                'evidence_exception_reason' => $exception,
            ];
        }

        return [
            'ok' => false,
            'code' => 'missing_production_evidence',
            'message' => 'resolved requires production_revision (SHA) or approved evidence_exception_reason',
        ];
    }

    public static function belongsToCampus(int $bugId, array $campusIds): bool
    {
        if (empty($campusIds)) {
            return true;
        }
        return BugReport::where('id', $bugId)->whereIn('CampusID', $campusIds)->exists();
    }

    /**
     * #378: reporter mode — bug 屬於 reporter 自己，且 bug 所在分校仍是 reporter
     * 隸屬的某個分校。允許 reporter 跨 branch_id 開自己的舊單。
     *
     * 不會放過：別人的單、reporter 已離開的分校的單。
     */
    public static function belongsToCampusForReporter(int $bugId, ?int $reporterUserId, array $reporterCampusIds): bool
    {
        if (!$reporterUserId) {
            return false;
        }
        if (empty($reporterCampusIds)) {
            // reporter 沒有任何分校（理論上不該發生），保守拒絕
            return false;
        }
        return BugReport::where('id', $bugId)
            ->where('reporter_user_id', $reporterUserId)
            ->whereIn('CampusID', $reporterCampusIds)
            ->exists();
    }

    /**
     * Reporter opened bug detail — clears unread badge for this bug (replies + status changes).
     */
    public static function markBugRead(int $userId, int $bugReportId): void
    {
        $bug = BugReport::find($bugReportId);
        if (!$bug || (int) $bug->reporter_user_id !== (int) $userId) {
            return;
        }

        BugReportUserRead::updateOrCreate(
            ['user_id' => $userId, 'bug_report_id' => $bugReportId],
            ['read_at' => Carbon::now()]
        );
    }

    /**
     * Reporter opened the bug list — treat all own reports in scope as read (sidebar badge).
     */
    public static function markReporterInboxSeenFromList(int $userId, array $campusIds): void
    {
        $now = Carbon::now();
        $query = BugReport::query()->where('reporter_user_id', $userId);
        if (!empty($campusIds)) {
            $query->whereIn('CampusID', $campusIds);
        }
        $query->orderBy('id')->chunkById(500, function ($bugs) use ($userId, $now) {
            $payload = $bugs->map(fn ($b) => [
                'user_id' => $userId,
                'bug_report_id' => $b->id,
                'read_at' => $now,
            ])->all();
            if ($payload !== []) {
                BugReportUserRead::upsert($payload, ['user_id', 'bug_report_id'], ['read_at']);
            }
        });
    }

    /**
     * Super admin opened Bug 回報 list — clears "new submission" badge for this user.
     */
    public static function markBugInboxSeenForSuperAdmin(int $userId): void
    {
        $maxId = (int) (BugReport::query()->max('id') ?? 0);
        User::where('id', $userId)->update([
            'bug_inbox_last_seen_at' => Carbon::now(),
            'bug_inbox_last_seen_bug_id' => $maxId,
        ]);
    }

    public static function unreadBadgeCount(int $userId, string $role, array $campusIds): int
    {
        $reporter = self::countReporterReplyUnread($userId, $campusIds, $role === 'super_admin');
        if ($role === 'super_admin') {
            return $reporter + self::countNewBugsForSuperAdminInbox($userId, $campusIds);
        }

        return $reporter;
    }

    /**
     * Reporter-facing unread: public comments or status changes by someone else after last list or detail view.
     */
    private static function countReporterReplyUnread(int $userId, array $campusIds, bool $allCampuses = false): int
    {
        $query = BugReport::query()->where('reporter_user_id', $userId);
        if (!empty($campusIds)) {
            $query->whereIn('CampusID', $campusIds);
        }

        $epoch = '1970-01-01 00:00:00';
        $ownUnread = clone $query;
        $query->where(function ($outer) use ($userId, $epoch) {
            $outer->whereExists(function ($q) use ($userId, $epoch) {
                $q->selectRaw('1')
                    ->from('bug_report_comments as c')
                    ->whereColumn('c.bug_report_id', 'bug_reports.id')
                    ->where('c.is_internal_note', false)
                    ->where('c.author_user_id', '!=', $userId)
                    ->whereRaw(
                        'c.created_at >= bug_reports.created_at AND c.created_at > COALESCE((SELECT r.read_at FROM bug_report_user_reads r WHERE r.bug_report_id = bug_reports.id AND r.user_id = ?), ?)',
                        [$userId, $epoch]
                    );
            })->orWhereExists(function ($q) use ($userId, $epoch) {
                $q->selectRaw('1')
                    ->from('bug_report_status_logs as s')
                    ->whereColumn('s.bug_report_id', 'bug_reports.id')
                    ->where('s.changed_by', '!=', $userId)
                    ->whereRaw(
                        's.created_at >= bug_reports.created_at AND s.created_at > COALESCE((SELECT r.read_at FROM bug_report_user_reads r WHERE r.bug_report_id = bug_reports.id AND r.user_id = ?), ?)',
                        [$userId, $epoch]
                    );
            });
        });

        $otherUnreadIds = $query->pluck('id')->all();
        if ($campusIds === [] && !$allCampuses) return count($otherUnreadIds);
        $unreadComments = static fn ($q) => $q->where('is_internal_note', false)->where('author_user_id', $userId)
            ->whereRaw('created_at > COALESCE((SELECT r.read_at FROM bug_report_user_reads r WHERE r.bug_report_id = bug_report_comments.bug_report_id AND r.user_id = ?), ?)', [$userId, $epoch]);
        $supportUnread = 0;
        foreach ($ownUnread->whereNotIn('id', $otherUnreadIds)->whereHas('comments', $unreadComments)->with(['comments' => $unreadComments])->get() as $bug) {
            if (InappSupportCommentOrigin::ids($bug, $bug->comments) !== []) $supportUnread++;
        }
        return count($otherUnreadIds) + $supportUnread;
    }

    private static function countNewBugsForSuperAdminInbox(int $userId, array $campusIds): int
    {
        $user = User::find($userId);
        if (!$user) {
            return 0;
        }

        $q = BugReport::query()->where('status', 'new');
        if (!empty($campusIds)) {
            $q->whereIn('CampusID', $campusIds);
        }
        // Only filter by id after super_admin has opened Bug 回報 at least once
        if ($user->bug_inbox_last_seen_at !== null) {
            $seenMax = (int) ($user->bug_inbox_last_seen_bug_id ?? 0);
            $q->where('id', '>', $seenMax);
        }

        return (int) $q->count();
    }

    /**
     * Founder 2026-12-04: a suggestion that was only written down (closed as logged, nothing shipped for that close) is
     * "已記錄，還沒做". Completed answers, declines and duplicates have no pending implementation.
     * ponytail: reads every latest close log (hundreds of rows); move to a stored flag if reports reach tens of thousands.
     *
     * @param  array<int, int>|null  $onlyIds
     * @return array<int, int>
     */
    public static function loggedNotDoneIds(?array $onlyIds = null): array
    {
        return self::loggedStates($onlyIds)['pending'];
    }

    /** Read the current close once per page for both the list badge and the pending filter.
     * @return array{pending:list<int>, answered:array<int,true>}
     */
    private static function loggedStates(?array $onlyIds): array
    {
        $latest = DB::table('bug_report_status_logs')->where('to_status', 'closed')
            ->when($onlyIds !== null, fn ($q) => $q->whereIn('bug_report_id', $onlyIds))
            ->groupBy('bug_report_id')->selectRaw('MAX(id) as id')->pluck('id');
        $rows = DB::table('bug_report_status_logs as l')->join('bug_reports as b', 'b.id', '=', 'l.bug_report_id')
            ->whereIn('l.id', $latest)->where('b.status', 'closed')
            ->where('l.note', 'like', '%' . self::CLOSED_AS_LOGGED_NOTE . '%')
            ->get(['l.id', 'l.bug_report_id', 'l.from_status', 'l.note']);
        $logged = collect();
        $answered = [];
        foreach ($rows as $row) {
            if (!str_contains((string) $row->note, self::CLOSED_AS_LOGGED_NOTE)) continue;
            $kind = self::parseMarkerPayload((string) $row->note, self::DISPOSITION_MARKER)['kind'] ?? null;
            if ($kind === 'answered' && $row->from_status === 'closed') {
                $answered[(int) $row->bug_report_id] = true;
            } elseif (!in_array($kind, ['not_planned', 'duplicate'], true)) {
                $logged[(int) $row->bug_report_id] = (int) $row->id;
            }
        }
        foreach (DB::table('bug_report_evidence')->whereIn('bug_report_id', $logged->keys())
            ->where('source_ref', 'like', 'logged_ship:%')->get(['bug_report_id', 'source_ref']) as $e) {
            if (isset($logged[$e->bug_report_id]) && str_starts_with((string) $e->source_ref, 'logged_ship:' . $logged[$e->bug_report_id] . ':')) {
                unset($logged[$e->bug_report_id]); // shipped for this close: done
            }
        }

        return ['pending' => $logged->keys()->all(), 'answered' => $answered];
    }

    private static function applyFilters($query, array $filters): void
    {
        if (array_key_exists('ids', $filters)) {
            $query->whereIn('id', $filters['ids']);
        }
        if (!empty($filters['status'])) {
            // `logged` = written down, not built; `closed` no longer includes those.
            $statuses = array_intersect(explode(',', $filters['status']), ['new', 'triaged', 'in_progress', 'resolved', 'closed', 'logged']);
            $plain = array_values(array_diff($statuses, ['closed', 'logged']));
            if (count($statuses) > 0 && count($plain) === count($statuses)) {
                $query->whereIn('status', $plain);
            } elseif (count($statuses) > 0) {
                $logged = self::loggedNotDoneIds();
                $query->where(function ($q) use ($statuses, $plain, $logged) {
                    $q->whereIn('status', $plain);
                    if (in_array('closed', $statuses, true)) {
                        $q->orWhere(fn ($c) => $c->where('status', 'closed')->whereNotIn('id', $logged));
                    }
                    if (in_array('logged', $statuses, true)) {
                        $q->orWhereIn('id', $logged);
                    }
                });
            }
        }
        if (!empty($filters['severity'])) {
            $query->where('severity', $filters['severity']);
        }
        if (!empty($filters['reporter'])) {
            $query->whereHas('reporter', function ($q) use ($filters) {
                $q->where('Name', 'like', '%' . $filters['reporter'] . '%');
            });
        }
        if (!empty($filters['keyword'])) {
            $kw = $filters['keyword'];
            // People quote a report by its number ("687" or "#687"), so the number finds it too (#6933).
            $number = preg_match('/^#?(\d{1,9})$/D', trim((string) $kw), $m) === 1 ? (int) $m[1] : null;
            $query->where(function ($q) use ($kw, $number) {
                $q->where('title', 'like', "%{$kw}%")
                  ->orWhere('description', 'like', "%{$kw}%")
                  ->orWhere('page_key', 'like', "%{$kw}%");
                if ($number !== null) {
                    $q->orWhere('id', $number);
                }
            });
        }
        if (!empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }
    }

    private static function applySort($query, ?string $sort, bool $isAdmin): void
    {
        if ($sort && isset(self::SORT_WHITELIST[$sort])) {
            if ($sort === 'severity_desc') {
                $query->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 WHEN 'low' THEN 3 END ASC");
                $query->orderByDesc('created_at');
            } else {
                [$col, $dir] = self::SORT_WHITELIST[$sort];
                $query->orderBy($col, $dir);
                if ($sort === 'updated_at_desc') $query->orderByDesc('latest_public_comment_id');
            }
            return;
        }

        if ($isAdmin) {
            $query->orderByRaw("CASE status WHEN 'new' THEN 0 WHEN 'triaged' THEN 1 WHEN 'in_progress' THEN 2 WHEN 'resolved' THEN 3 WHEN 'closed' THEN 4 END ASC");
            $query->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 WHEN 'low' THEN 3 END ASC");
            $query->orderByDesc('created_at');
        } else {
            $query->orderByDesc('created_at');
        }
    }

    /**
     * Root-relative temporary signed URL for a bug report attachment (#889).
     */
    public static function signedAttachmentUrl(int $bugId, int $attachmentId): string
    {
        return URL::temporarySignedRoute(
            'bug-reports.attachment.show',
            now()->addMinutes(self::ATTACHMENT_URL_TTL_MINUTES),
            ['bugReport' => $bugId, 'attachment' => $attachmentId],
            false
        );
    }

    /**
     * Locate a stored attachment on the private local disk first, falling back to legacy public disk.
     */
    public static function resolveAttachmentDisk(string $storedPath): ?\Illuminate\Contracts\Filesystem\Filesystem
    {
        if ($storedPath === '' || str_contains($storedPath, '..') || str_starts_with($storedPath, '/')) {
            return null;
        }
        foreach (['local', 'public'] as $diskName) {
            $disk = Storage::disk($diskName);
            if ($disk->exists($storedPath)) {
                return $disk;
            }
        }

        return null;
    }

    /** 列表用摘要：說明第一個非空行、純文字、最多 60 字。 */
    private static function descriptionSnippet(?string $description): string
    {
        foreach (preg_split('/\R/u', strip_tags((string) $description)) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                return mb_strlen($line) > 60 ? mb_substr($line, 0, 60) . '…' : $line;
            }
        }

        return '';
    }

    private static function formatPaginated($rows): array
    {
        $payload = $rows->toArray();
        $states = self::loggedStates(array_column($payload['data'], 'id'));
        $logged = array_flip($states['pending']);
        $payload['data'] = collect($payload['data'])->map(fn ($r) => [
            'logged_not_done' => isset($logged[(int) $r['id']]),
            'answered' => isset($states['answered'][(int) $r['id']]),
            'id' => $r['id'],
            'campus_id' => $r['CampusID'],
            'reporter_user_id' => $r['reporter_user_id'],
            'title' => $r['title'],
            'severity' => $r['severity'],
            'status' => $r['status'],
            'page_key' => $r['page_key'],
            'description_snippet' => self::descriptionSnippet($r['description'] ?? null),
            'attachments_count' => (int) ($r['attachments_count'] ?? 0),
            'comments_count' => (int) ($r['comments_count'] ?? 0),
            'created_at' => $r['created_at'],
            'updated_at' => $r['activity_at'],
            'latest_public_comment_id' => $r['latest_public_comment_id'],
        ])->all();

        return $payload;
    }

    /**
     * Bugs eligible for Evidence Contract reporter-verify timeout.
     * Requires status=resolved, last resolve and public staff retest request
     * both ≥ $days ago, no reporter reply since resolve, and verified production
     * evidence. This is only a candidate list; cross-issue regression review is
     * still required before a manual apply.
     *
     * @return list<array{bug_id:int,resolved_at:string,retest_requested_at:string,days_resolved:int}>
     */
    public static function listEligibleForReporterTimeout(
        int $days = 7, ?Carbon $now = null, bool $ownResolveReply = false,
        ?int $onlyBugId = null, ?int $onlyPublicationId = null
    ): array {
        $days = max(self::REPORTER_TIMEOUT_MIN_DAYS, $days);
        $now = $now ?: Carbon::now();
        $cutoff = $now->copy()->subDays($days);

        $resolvedBugs = BugReport::query()->where('status', 'resolved')
            ->when($onlyBugId !== null, fn ($q) => $q->whereKey($onlyBugId))
            ->get(['id', 'reporter_user_id', 'CampusID']);
        $out = [];
        foreach ($resolvedBugs as $bug) {
            $bugId = (int) $bug->id; $rawReporterId = (int) $bug->reporter_user_id;
            $resolveLog = BugReportStatusLog::query()
                ->where('bug_report_id', $bugId)
                ->where('to_status', 'resolved')
                ->orderByDesc('id')
                ->first();
            $resolvedAt = Carbon::make($resolveLog?->created_at);
            if (!$resolveLog || $resolvedAt === null) {
                continue;
            }
            if ($resolvedAt->gt($cutoff)) {
                continue;
            }
            $note = (string) ($resolveLog->note ?? '');
            $hasLegacyEvidence = str_contains($note, self::RESOLUTION_EVIDENCE_MARKER);
            $hasAppendOnlyEvidence = self::hasValidAppendOnlyResolutionEvidence($bugId, $resolvedAt);
            if (!$hasLegacyEvidence && !$hasAppendOnlyEvidence) {
                // Exclusion: production-unverified resolve (legacy / pre-enforcement)
                continue;
            }
            // The existing lifecycle posts the public reply just before resolve.
            // A bounded window prevents an old triage comment from qualifying.
            [$public, $publications] = RetestDelivery::publicReplies($bug, $resolvedAt->copy()->subDay());
            $visibleAt = static fn (BugReportComment $c) => $publications[$c->id]->verified_at ?? $c->created_at;
            // #5498 (Founder GO 2026-12-05): on a self-filed report the account that resolved it is the reporter's, so
            // the reply posted with that resolve carries the reporter's id and has no origin receipt (written before
            // #5515). That reply is the ONE comment by that account within 2 seconds of the resolve that asks for a
            // retest. Two such comments cannot be told apart, so neither counts; any other comment by the reporter,
            // inside the window or later, is the reporter answering and still blocks.
            $ownReplies = !$ownResolveReply || (int) $resolveLog->changed_by !== $rawReporterId ? collect()
                : $public->filter(static fn (BugReportComment $comment): bool => (int) $comment->author_user_id === $rawReporterId
                    && abs($comment->created_at->getTimestamp() - $resolvedAt->getTimestamp()) <= 2
                    && abs($visibleAt($comment)->getTimestamp() - $resolvedAt->getTimestamp()) <= 2
                    && !InappRetestReply::usesLegacyFormat((string) $comment->getAttribute('body'))
                    && self::asksForRetest((string) $comment->getAttribute('body')));
            $ownReplyId = $ownReplies->count() === 1 ? (int) $ownReplies->first()->id : null;
            $ownReply = static fn (BugReportComment $comment): bool => $ownReplyId !== null && (int) $comment->id === $ownReplyId;
            $support = InappSupportCommentOrigin::ids($bug, $public);
            // #6886: a provable invitation that is still the newest public comment starts the wait; nothing answered it.
            $selfInvited = SelfFiledInvitation::isLatest($bug, $public->first(), $resolveLog);
            if (!$selfInvited && $public->contains(fn (BugReportComment $comment) => (int) $comment->author_user_id === $rawReporterId
                && $visibleAt($comment)->gte($resolvedAt) && !isset($support[$comment->id]) && !$ownReply($comment))) {
                continue;
            }

            $retestRequestedAt = null;
            foreach ($public as $comment) {
                if (!$selfInvited && (int) $comment->author_user_id === $rawReporterId && !isset($support[$comment->id]) && !$ownReply($comment)) {
                    continue;
                }
                // The latest public support message supersedes every earlier invitation.
                // An unclassified update must not silently keep an old deadline alive.
                $body = (string) $comment->getAttribute('body');
                if (self::asksForRetest($body)) {
                    // Two invitations can share a timestamp. Verify only the actual latest public invitation.
                    if ($onlyPublicationId !== null && ($publications[$comment->id]->id ?? null) !== $onlyPublicationId) break;
                    $retestRequestedAt = RetestDelivery::requestedAt($bug, $comment, $resolveLog, $publications[$comment->id] ?? null);
                }
                break;
            }
            if (!$retestRequestedAt || $retestRequestedAt->gt($cutoff)) {
                continue;
            }

            $out[] = [
                'bug_id' => $bugId,
                'resolved_at' => $resolvedAt->toIso8601String(),
                'retest_requested_at' => $retestRequestedAt->toIso8601String(),
                'days_resolved' => (int) $resolvedAt->diffInDays($now, true),
            ];
        }

        return $out;
    }

    /**
     * Triaged bugs where staff publicly asked something >= 14 days ago and the
     * reporter has not replied since (latest public comment is staff's).
     *
     * @return list<array{bug_id:int,asked_at:string,days_waiting:int}>
     */
    public static function listEligibleForAwaitingReporterTimeout(?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now();
        $out = [];
        foreach (BugReport::query()->where('status', 'triaged')->pluck('reporter_user_id', 'id') as $bugId => $reporterId) {
            $row = self::awaitingReporterRow((int) $bugId, (int) $reporterId, $now);
            if ($row !== null) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * Single-report awaiting-reporter predicate (shared by the list and the locked apply recheck).
     *
     * @return array{bug_id:int,asked_at:string,days_waiting:int}|null
     */
    private static function awaitingReporterRow(int $bugId, int $reporterId, Carbon $now): ?array
    {
        $cutoff = $now->copy()->subDays(self::AWAITING_REPORTER_TIMEOUT_DAYS);
        $last = BugReportComment::query()
            ->where('bug_report_id', $bugId)
            ->where('is_internal_note', false)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
        $bug = BugReport::find($bugId);
        $support = $bug && $last ? InappSupportCommentOrigin::ids($bug, [$last]) : [];
        if (!$last || ((int) $last->author_user_id === $reporterId && !isset($support[$last->id])) || $last->created_at->gt($cutoff)) {
            return null;
        }
        // Only a real question waits on the reporter; "noted your suggestion" waits on us (in-app #290).
        // ponytail: keyword heuristic, a candidate filter only; individual review before apply is the real gate.
        if (preg_match(self::AWAITING_REPORTER_QUESTION_PATTERN, (string) $last->body) !== 1) {
            return null;
        }

        return [
            'bug_id' => $bugId,
            'asked_at' => $last->created_at->toIso8601String(),
            'days_waiting' => (int) $last->created_at->diffInDays($now, true),
        ];
    }

    private static function addReporterReply(BugReport $bug, int $actorId, string $body): BugReportComment
    {
        $comment = self::addComment($bug->id, $actorId, $body);
        // legacyResolvedRow uses updated_at as the resolution clock when the status log is missing.
        if ($bug->status !== 'resolved' || $bug->statusLogs()->where('to_status', 'resolved')->exists()) {
            $bug->touch();
        }

        return $comment;
    }

    /**
     * Reporter public comment + timeout reopen in one locked transaction; a failed reopen rolls the comment back.
     */
    public static function addReporterCommentAndReopen(int $bugId, int $reporterId, string $body): BugReportComment
    {
        return DB::transaction(function () use ($bugId, $reporterId, $body) {
            $bug = BugReport::query()->whereKey($bugId)->lockForUpdate()->firstOrFail();
            $comment = self::addReporterReply($bug, $reporterId, $body);
            $res = self::reopenIfClosedByTimeout($bugId, $reporterId);
            if ($res !== null && !$res['ok']) {
                throw new \RuntimeException($res['message'] ?? 'reopen failed');
            }

            return $comment;
        });
    }

    /** Public HTTP reply by a self-filing admin: recheck the resolved timeout, logged suggestion or its later decline under the existing row lock. */
    public static function addSelfFiledAdminPublicComment(int $bugId, int $actorId, string $body): BugReportComment
    {
        return DB::transaction(function () use ($bugId, $actorId, $body) {
            $bug = BugReport::query()->whereKey($bugId)->lockForUpdate()->firstOrFail();
            if ((int) $bug->getAttribute('reporter_user_id') === $actorId && $bug->getAttribute('status') === 'closed') {
                $close = BugReportStatusLog::query()->where('bug_report_id', $bugId)->where('to_status', 'closed')->latest('id')->lockForUpdate()->first();
                $note = (string) ($close->note ?? '');
                $kind = self::parseMarkerPayload($note, self::DISPOSITION_MARKER)['kind'] ?? null;
                $reviewed = in_array($kind, ['not_planned', 'answered'], true) && $close?->from_status === 'closed';
                $timedOut = str_starts_with($note, 'closed_by_timeout — Evidence Contract');
                if ($timedOut || str_contains($note, self::CLOSED_AS_LOGGED_NOTE) && ($reviewed || in_array($kind, ['suggestion', 'ux_friction'], true))) {
                    return self::addReporterCommentAndReopen($bugId, $actorId, $body);
                }
            }

            return self::addReporterReply($bug, $actorId, $body);
        });
    }

    /**
     * A reporter reply on a timeout- or logged-closed bug reopens it (triaged, or in_progress for resolved-verification timeouts).
     */
    /** @return array{ok: bool, code?: string, message?: string}|null null when nothing to reopen */
    public static function reopenIfClosedByTimeout(int $bugId, int $reporterId): ?array
    {
        $bug = BugReport::query()->where('id', $bugId)->first();
        if (!$bug || $bug->status !== 'closed') {
            return null;
        }
        $closeLog = BugReportStatusLog::query()
            ->where('bug_report_id', $bugId)
            ->where('to_status', 'closed')
            ->orderByDesc('id')
            ->first();
        $note = (string) ($closeLog->note ?? '');
        if (str_contains($note, 'closed_by_timeout') || str_contains($note, self::CLOSED_AS_LOGGED_NOTE)) {
            // Resolved-verification timeouts return to in_progress (regression state); the rest to triaged.
            $target = str_contains($note, 'Evidence Contract') ? 'in_progress' : 'triaged';
            return self::changeStatus($bugId, $reporterId, $target, 'reopened_by_reporter_reply', ['reopen_by_timeout' => true]);
        }

        return null;
    }

    /**
     * F12: close a suggestion / ux / not-planned / duplicate report once it is logged, with one public reply,
     * in one transaction. Idempotent: an already-closed report is left alone. A reporter reply reopens it.
     *
     * @return array{ok: bool, action?: string, code?: string, message?: string}
     */
    public static function closeAsLogged(int $bugId, int $actorId, string $kind, string $issueUrl, string $publicReply): array
    {
        if (!in_array($kind, self::LOGGED_CLOSE_KINDS, true)) {
            return ['ok' => false, 'code' => 'invalid_kind', 'message' => 'kind must be one of ' . implode(',', self::LOGGED_CLOSE_KINDS)];
        }
        if ($issueUrl === '') {
            return ['ok' => false, 'code' => 'github_issue_required', 'message' => 'a logged close needs its GitHub issue (not_planned too: record the reason there)'];
        }
        if (trim($publicReply) === '') {
            return ['ok' => false, 'code' => 'public_reply_required', 'message' => 'public reply is required'];
        }

        return DB::transaction(function () use ($bugId, $actorId, $kind, $issueUrl, $publicReply) {
            $bug = BugReport::query()->where('id', $bugId)->lockForUpdate()->first();
            if (!$bug) {
                return ['ok' => false, 'code' => 'not_found', 'message' => 'Bug not found'];
            }
            if ($bug->getAttribute('status') === 'closed') {
                $prior = self::loggedCloseDisposition($bugId);
                $same = $prior !== null
                    && ($prior['kind'] ?? null) === $kind
                    && ($prior['github_issue_url'] ?? null) === $issueUrl;

                return $same
                    ? ['ok' => true, 'action' => 'already_closed']
                    : ['ok' => false, 'code' => 'closed_otherwise', 'message' => 'report is closed by another path or with another issue'];
            }
            // A reporter reply reopened it: staff must answer that reply before closing again,
            // so a replayed dispatch cannot bury the reporter's new message.
            $reopened = BugReportStatusLog::query()->where('bug_report_id', $bugId)
                ->where('note', 'reopened_by_reporter_reply')->exists();
            if ($reopened) {
                $last = BugReportComment::query()->where('bug_report_id', $bugId)
                    ->where('is_internal_note', false)->orderByDesc('id')->first();
                $support = $last ? InappSupportCommentOrigin::ids($bug, [$last]) : [];
                if ($last && (int) $last->author_user_id === (int) $bug->getAttribute('reporter_user_id') && !isset($support[$last->id])) {
                    return ['ok' => false, 'code' => 'reporter_reply_unanswered', 'message' => 'answer the reporter reply before closing again'];
                }
            }
            $options = ['disposition' => $kind, 'github_issue_url' => $issueUrl];
            $res = self::changeStatus($bugId, $actorId, 'closed', self::CLOSED_AS_LOGGED_NOTE . "\n已收進產品清單", $options);
            if (!$res['ok']) {
                return $res;
            }
            self::addComment($bugId, $actorId, $publicReply);

            return ['ok' => true, 'action' => 'closed'];
        });
    }

    /**
     * Disposition payload of the latest close when it was a closeAsLogged close, else null.
     *
     * @return array<string,mixed>|null
     */
    public static function loggedCloseDisposition(int $bugId): ?array
    {
        return self::latestLoggedClose($bugId)['disposition'] ?? null;
    }

    /** @return array{id:int, kind:string}|null */
    public static function shippableLoggedClose(int $bugId, string $issueUrl): ?array
    {
        $close = self::latestLoggedClose($bugId);
        $kind = $close['disposition']['kind'] ?? null;
        if ($close === null || !in_array($kind, InappStandingPolicy::LOGGED_DISPOSITIONS, true)
            || ($close['disposition']['github_issue_url'] ?? null) !== $issueUrl) {
            return null;
        }

        return ['id' => $close['id'], 'kind' => $kind];
    }

    /** Read the ID and disposition from the same row, even if the report is reopened during planning.
     * @return array{id:int, disposition:array<string,mixed>}|null
     */
    public static function latestLoggedClose(int $bugId): ?array
    {
        $closeLog = BugReportStatusLog::query()
            ->where('bug_report_id', $bugId)
            ->where('to_status', 'closed')
            ->orderByDesc('id')
            ->first();
        $note = (string) ($closeLog->note ?? '');
        if (!$closeLog || !str_contains($note, self::CLOSED_AS_LOGGED_NOTE)) {
            return null;
        }

        return [
            'id' => (int) $closeLog->getKey(),
            'disposition' => self::parseMarkerPayload($note, self::DISPOSITION_MARKER) ?? [],
        ];
    }

    /**
     * #6159: a logged report the product decided not to build. Appends a closed→closed log that keeps the logged marker
     * (a reporter reply still reopens it) with kind not_planned for the same issue, then posts the public reply. Not through
     * changeStatus(), which refuses closed→closed. Idempotent: an already declined close for this issue posts nothing.
     *
     * @return array{ok: bool, action?: string, comment_id?: ?int, silent?: bool, code?: string, message?: string}
     */
    public static function declineLogged(int $bugId, int $actorId, string $issueUrl, string $publicReply): array
    {
        if (trim($publicReply) === '') {
            return ['ok' => false, 'code' => 'public_reply_required', 'message' => 'public reply is required'];
        }

        return DB::transaction(function () use ($bugId, $actorId, $issueUrl, $publicReply) {
            $bug = BugReport::query()->where('id', $bugId)->lockForUpdate()->first();
            $logged = $bug?->getAttribute('status') === 'closed' ? self::loggedCloseDisposition($bugId) : null;
            if (!$bug || $logged === null || ($logged['github_issue_url'] ?? null) !== $issueUrl) {
                return ['ok' => false, 'code' => 'not_logged', 'message' => 'report is not closed as logged for this issue'];
            }
            if (($logged['kind'] ?? null) === 'not_planned') {
                return ['ok' => true, 'action' => 'already_declined'];
            }
            if (!in_array($bugId, self::loggedNotDoneIds([$bugId]), true)) {
                return ['ok' => false, 'code' => 'not_pending', 'message' => 'report is already shipped or decided'];
            }
            $isSelfReporter = (int) $bug->getAttribute('reporter_user_id') === $actorId;
            if ($isSelfReporter && !User::query()->whereKey($actorId)->where('type', 'S')->exists()) {
                return ['ok' => false, 'code' => 'reply_would_be_reporters_own', 'message' => 'another administrator must approve this reply'];
            }
            $disposition = self::normalizeDispositionOptions(['disposition' => 'not_planned', 'github_issue_url' => $issueUrl]);
            if (!$disposition['ok']) {
                return $disposition;
            }
            BugReportStatusLog::create([
                'bug_report_id' => $bugId,
                'changed_by' => $actorId,
                'from_status' => 'closed',
                'to_status' => 'closed',
                'note' => self::DISPOSITION_MARKER . json_encode($disposition['payload'], JSON_UNESCAPED_UNICODE)
                    . "\n" . self::CLOSED_AS_LOGGED_NOTE . ($isSelfReporter ? "\n決定不做（自提靜默結案）" : "\n決定不做"),
                'created_at' => Carbon::now(),
            ]);
            $commentId = null;
            if (!$isSelfReporter) {
                $comment = self::addComment($bugId, $actorId, $publicReply);
                $commentId = (int) $comment->id;
            }
            $bug->touch(); // list unread state follows updated_at, as for the ship notice

            return ['ok' => true, 'action' => 'declined', 'comment_id' => $commentId, 'silent' => $isSelfReporter];
        });
    }

    /** A new deploy does not start a new reporting cycle. Match the literal underscore and full close ID. */
    public static function hasLoggedShipNotice(int $bugId, int $closeId): bool
    {
        $prefix = 'logged_ship:' . $closeId . ':';

        return BugReportEvidence::query()->where('bug_report_id', $bugId)->pluck('source_ref')
            ->contains(static fn ($ref): bool => is_string($ref) && str_starts_with($ref, $prefix));
    }

    /**
     * F12 ship notice: a logged suggestion shipped. Records append-only production evidence and posts
     * the public notice in one transaction. Only for reports closed as logged with this same issue.
     *
     * @return array{ok: bool, action?: string, code?: string, message?: string}
     */
    public static function notifyLoggedSuggestionShipped(
        int $bugId,
        int $actorId,
        string $issueUrl,
        string $productionRevision,
        string $deployRunId,
        string $publicReply
    ): array {
        $productionRevision = strtolower($productionRevision);
        if (preg_match('/^[0-9a-f]{40}$/', $productionRevision) !== 1 || preg_match('/^\d+$/', $deployRunId) !== 1) {
            return ['ok' => false, 'code' => 'invalid_evidence', 'message' => 'production_revision must be the full 40-char git SHA and deploy_run_id numeric'];
        }
        if (trim($publicReply) === '') {
            return ['ok' => false, 'code' => 'public_reply_required', 'message' => 'public reply is required'];
        }

        return DB::transaction(function () use ($bugId, $actorId, $issueUrl, $productionRevision, $deployRunId, $publicReply) {
            $bug = BugReport::query()->where('id', $bugId)->lockForUpdate()->first();
            if (!$bug || $bug->getAttribute('status') !== 'closed') {
                return ['ok' => false, 'code' => 'not_logged', 'message' => 'report is not closed as a logged suggestion'];
            }
            $logged = self::shippableLoggedClose($bugId, $issueUrl);
            if ($logged === null) {
                return ['ok' => false, 'code' => 'not_logged', 'message' => 'report is not closed as a logged suggestion for this issue'];
            }
            // Bound to this close cycle: a later reopen + re-close does not inherit the old ship.
            $closeId = $logged['id'];
            if (self::hasLoggedShipNotice($bugId, $closeId)) {
                return ['ok' => true, 'action' => 'already_notified'];
            }
            $sourceRef = 'logged_ship:' . $closeId . ':' . $productionRevision;
            $evidence = new BugReportEvidence();
            $evidence->fill([
                'bug_report_id' => $bugId,
                'evidence_type' => BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION,
                'production_revision' => $productionRevision,
                'deploy_run_id' => $deployRunId,
                'source_ref' => $sourceRef,
                'verified_by' => $actorId,
                'verified_at' => Carbon::now(),
                'metadata' => ['github_issue_url' => $issueUrl],
                'created_at' => Carbon::now(),
            ]);
            $evidence->save();
            self::addComment($bugId, $actorId, $publicReply);
            $bug->touch(); // list unread state follows updated_at

            return ['ok' => true, 'action' => 'notified'];
        });
    }

    /**
     * F13: the reporter's own unfinished reports on one page, so the form can offer "add to this one".
     * Read-only (does not mark the inbox seen).
     *
     * @return list<array{id: int, title: string, status: string, created_at: ?string}>
     */
    public static function openOnPageForReporter(int $reporterId, array $campusIds, string $pageKey, int $limit = 3): array
    {
        return BugReport::query()
            ->where('reporter_user_id', $reporterId)
            ->when($campusIds !== [], fn ($q) => $q->whereIn('CampusID', $campusIds))
            ->where('page_key', $pageKey)
            ->whereIn('status', ['new', 'triaged', 'in_progress', 'resolved'])
            ->orderByDesc('id')
            ->limit($limit)
            ->toBase()
            ->get(['id', 'title', 'status', 'created_at'])
            ->map(fn (object $b) => [
                'id' => (int) $b->id,
                'title' => (string) $b->title,
                'status' => (string) $b->status,
                'created_at' => $b->created_at ? Carbon::parse($b->created_at)->toIso8601String() : null,
            ])
            ->all();
    }

    public const LEGACY_CLOSE_MIN_DAYS = 60;

    /**
     * Founder GO 2026-10-31 (one reviewed batch): a resolve logged before the Evidence Contract carries no
     * production evidence, so the reporter timeout above never closes it, even after the reporter confirmed.
     *
     * @return list<array{bug_id:int,resolved_at:string,reporter_replied:bool}>
     */
    public static function listLegacyResolvedWithoutEvidence(?Carbon $now = null): array
    {
        $out = [];
        foreach (BugReport::query()->where('status', 'resolved')->orderBy('id')->pluck('reporter_user_id', 'id') as $bugId => $reporterId) {
            if ($row = self::legacyResolvedRow((int) $bugId, (int) $reporterId, $now ?: Carbon::now())) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /** @return array{bug_id:int,resolved_at:string,reporter_replied:bool}|null */
    private static function legacyResolvedRow(int $bugId, int $reporterId, Carbon $now): ?array
    {
        $log = BugReportStatusLog::query()->where('bug_report_id', $bugId)->where('to_status', 'resolved')->orderByDesc('id')->first();
        // A report set to resolved before status logs existed has no log (in-app 127): its last update is when it was resolved.
        $resolvedAt = Carbon::make($log->created_at ?? BugReport::query()->whereKey($bugId)->value('updated_at'));
        if ($resolvedAt === null || $resolvedAt->gt($now->copy()->subDays(self::LEGACY_CLOSE_MIN_DAYS))
            || str_contains((string) $log?->note, self::RESOLUTION_EVIDENCE_MARKER)
            || self::hasValidAppendOnlyResolutionEvidence($bugId, $resolvedAt)) {
            return null;
        }

        return [
            'bug_id' => $bugId,
            'resolved_at' => $resolvedAt->toIso8601String(),
            'reporter_replied' => BugReportComment::query()->where('bug_report_id', $bugId)->where('author_user_id', $reporterId)
                ->where('is_internal_note', false)->where('created_at', '>=', $resolvedAt)->exists(),
        ];
    }

    /**
     * Close one listed legacy resolve with the timeout reply. The closed_by_timeout note keeps the existing
     * reopen-on-reporter-reply path (back to in_progress); the row is re-checked under its lock.
     *
     * @return array{ok:bool,action:string,code?:string}
     */
    public static function closeLegacyResolved(int $bugId, int $actorUserId, bool $dryRun = false): array
    {
        $eligible = static fn (?BugReport $bug) => $bug && $bug->status === 'resolved'
            && self::legacyResolvedRow($bugId, (int) $bug->reporter_user_id, Carbon::now()) !== null;
        if (!$eligible(BugReport::query()->find($bugId))) {
            return ['ok' => false, 'action' => 'skip', 'code' => 'not_eligible'];
        }
        if ($dryRun) {
            return ['ok' => true, 'action' => 'would_close'];
        }
        $result = DB::transaction(function () use ($bugId, $actorUserId, $eligible) {
            $locked = BugReport::query()->where('id', $bugId)->lockForUpdate()->first();
            if (!$eligible($locked)) {
                return ['ok' => false, 'code' => 'not_eligible'];
            }
            $comment = self::addComment($bugId, $actorUserId, '這張回報之前已處理完成，先結案。還有問題直接在這裡回覆就會重開。');
            $note = 'closed_by_timeout — Evidence Contract legacy batch: resolve without production evidence (Founder GO 2026-10-31)';
            $res = self::changeStatus($bugId, $actorUserId, 'closed', $note);
            if (!$res['ok']) {
                throw new \RuntimeException($res['message'] ?? 'close failed');
            }

            NativeInappCommentOrigin::recordTimeout($locked, $comment, 'legacy_resolved', null, $note);

            return $res;
        });
        Log::info('bug_closed_legacy_batch', ['bug_id' => $bugId, 'actor_user_id' => $actorUserId, 'ok' => $result['ok']]);

        // A failed close throws inside the transaction; the only false result is the locked recheck.
        return $result['ok'] ? ['ok' => true, 'action' => 'closed'] : ['ok' => false, 'action' => 'skip', 'code' => 'not_eligible'];
    }

    /**
     * Close one eligible bug with closed_by_timeout note. Idempotent if already closed.
     *
     * @return array{ok:bool,action:string,code?:string,message?:string}
     */
    public static function closeByReporterTimeout(
        int $bugId,
        int $actorUserId,
        bool $dryRun = false,
        int $days = 7,
        bool $ownResolveReply = false
    ): array {
        $bug = BugReport::query()->where('id', $bugId)->first();
        if (!$bug) {
            return ['ok' => false, 'action' => 'skip', 'code' => 'not_found', 'message' => 'Bug not found'];
        }
        if ($bug->status === 'closed') {
            $already = BugReportStatusLog::query()
                ->where('bug_report_id', $bugId)
                ->where('to_status', 'closed')
                ->where('note', 'like', '%closed_by_timeout%')
                ->exists();
            return [
                'ok' => true,
                'action' => $already ? 'already_closed_by_timeout' : 'already_closed',
            ];
        }
        $awaiting = $bug->status === 'triaged';
        if ($bug->status !== 'resolved' && !$awaiting) {
            return ['ok' => false, 'action' => 'skip', 'code' => 'not_resolved', 'message' => 'Bug is not resolved'];
        }

        $eligibleIds = array_column(
            $awaiting ? self::listEligibleForAwaitingReporterTimeout() : self::listEligibleForReporterTimeout($days, null, $ownResolveReply),
            'bug_id'
        );
        if (!in_array($bugId, $eligibleIds, true)) {
            return [
                'ok' => false,
                'action' => 'skip',
                'code' => 'not_eligible',
                'message' => 'Not eligible (age, evidence, public retest request, reporter reply, or exclusion)',
            ];
        }

        if ($dryRun) {
            return ['ok' => true, 'action' => 'would_close'];
        }

        if ($awaiting) {
            $note = 'closed_by_timeout — awaiting reporter reply ' . self::AWAITING_REPORTER_TIMEOUT_DAYS . ' days';
            // Lock + recheck so comment and status commit together and a duplicate apply is a no-op.
            $result = DB::transaction(function () use ($bugId, $actorUserId, $note) {
                $locked = BugReport::query()->where('id', $bugId)->lockForUpdate()->first();
                $stillEligible = $locked && $locked->status === 'triaged'
                    && self::awaitingReporterRow($bugId, (int) $locked->reporter_user_id, Carbon::now()) !== null;
                if (!$stillEligible) {
                    return ['ok' => false, 'code' => 'not_eligible', 'message' => 'No longer eligible'];
                }
                $comment = self::addComment($bugId, $actorUserId, '超過 ' . self::AWAITING_REPORTER_TIMEOUT_DAYS . ' 天沒收到回覆，先結案。直接在這裡回覆就會重開。');
                $res = self::changeStatus($bugId, $actorUserId, 'closed', $note);
                if (!$res['ok']) {
                    throw new \RuntimeException($res['message'] ?? 'close failed');
                }

                NativeInappCommentOrigin::recordTimeout($locked, $comment, 'awaiting_reporter', self::AWAITING_REPORTER_TIMEOUT_DAYS, $note);

                return $res;
            });
        } else {
            $note = 'closed_by_timeout — Evidence Contract ' . $days . '-day reporter-verify timeout; no reporter reply';
            // Same lock + recheck as above: reply and status commit together, a duplicate or racing run is a no-op.
            $result = DB::transaction(function () use ($bugId, $actorUserId, $note, $days, $ownResolveReply) {
                $locked = BugReport::query()->where('id', $bugId)->lockForUpdate()->first();
                $stillEligible = $locked && $locked->status === 'resolved'
                    && in_array($bugId, array_column(self::listEligibleForReporterTimeout($days, null, $ownResolveReply), 'bug_id'), true);
                if (!$stillEligible) {
                    return ['ok' => false, 'code' => 'not_eligible', 'message' => 'No longer eligible'];
                }
                $comment = self::addComment($bugId, $actorUserId, '超過 ' . $days . ' 天沒收到回覆，先結案。直接在這裡回覆就會重開。');
                $res = self::changeStatus($bugId, $actorUserId, 'closed', $note);
                if (!$res['ok']) {
                    throw new \RuntimeException($res['message'] ?? 'close failed');
                }

                NativeInappCommentOrigin::recordTimeout($locked, $comment, 'resolved', $days, $note);

                return $res;
            });
        }
        if (!$result['ok']) {
            return [
                'ok' => false,
                'action' => 'failed',
                'code' => $result['code'],
                'message' => $result['message'],
            ];
        }

        Log::info('bug_closed_by_timeout', ['bug_id' => $bugId, 'actor_user_id' => $actorUserId]);

        return ['ok' => true, 'action' => 'closed'];
    }

    /**
     * Latest product disposition marker with a non-null kind, newest status log first.
     *
     * @return array<string,mixed>|null
     */
    /**
     * Record a verified product disposition on a report that is already past `new`
     * (e.g. auto-intake moved it to `triaged` before anyone classified it). Appends a
     * same-status log carrying the disposition marker; the status itself is unchanged.
     * Idempotent: an identical latest disposition is not written again.
     *
     * @param  array{disposition?: ?string, github_issue_url?: ?string, github_pr_url?: ?string, engineering_required?: bool|null}  $options
     * @return array{ok: bool, code?: string, message?: string, skipped?: bool}
     */
    public static function restateDisposition(int $bugId, int $changedBy, array $options, ?string $note = null): array
    {
        $bug = BugReport::query()->find($bugId);
        if (!$bug) {
            return ['ok' => false, 'code' => 'not_found', 'message' => 'Bug not found'];
        }
        $normalized = self::normalizeDispositionOptions($options);
        if (!$normalized['ok'] || ($normalized['payload'] ?? null) === null) {
            return $normalized['ok'] ? ['ok' => false, 'code' => 'disposition_required', 'message' => 'disposition is required'] : $normalized;
        }
        $payload = $normalized['payload'];
        $latest = self::latestDispositionWithKind($bugId);
        if ($latest !== null && ($latest['kind'] ?? null) === ($payload['kind'] ?? null)
            && ($latest['github_issue_url'] ?? null) === ($payload['github_issue_url'] ?? null)) {
            return ['ok' => true, 'skipped' => true];
        }
        $status = (string) $bug->getRawOriginal('status');
        $encoded = self::DISPOSITION_MARKER . json_encode($payload, JSON_UNESCAPED_UNICODE);
        BugReportStatusLog::query()->create([
            'bug_report_id' => $bugId,
            'changed_by' => $changedBy,
            'from_status' => $status,
            'to_status' => $status,
            'note' => $note ? ($encoded . "\n" . $note) : $encoded,
            'created_at' => Carbon::now(),
        ]);

        return ['ok' => true];
    }

    public static function latestDispositionWithKind(int $bugId): ?array
    {
        $logs = BugReportStatusLog::query()
            ->where('bug_report_id', $bugId)
            ->orderByDesc('id')
            ->get();
        foreach ($logs as $log) {
            $parsed = self::parseMarkerPayload((string) ($log->note ?? ''), self::DISPOSITION_MARKER);
            if ($parsed !== null && !empty($parsed['kind'])) {
                return $parsed;
            }
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array{ok:bool,code?:string,message?:string,payload?:?array<string,mixed>}
     */
    public static function normalizeDispositionOptions(array $options): array
    {
        $linkOnly = !empty($options['link_only']);
        $kind = isset($options['disposition']) ? trim((string) $options['disposition']) : '';

        if (!$linkOnly) {
            if ($kind === '' || !in_array($kind, self::DISPOSITION_KINDS, true)) {
                return [
                    'ok' => false,
                    'code' => 'invalid_disposition',
                    'message' => 'disposition must be one of: ' . implode(', ', self::DISPOSITION_KINDS),
                ];
            }
        } elseif ($kind !== '' && !in_array($kind, self::DISPOSITION_KINDS, true)) {
            return [
                'ok' => false,
                'code' => 'invalid_disposition',
                'message' => 'disposition must be one of: ' . implode(', ', self::DISPOSITION_KINDS),
            ];
        }

        $issueUrl = null;
        if (!empty($options['github_issue_url'])) {
            $issueUrl = self::normalizeGithubUrl((string) $options['github_issue_url'], 'issues');
            if ($issueUrl === null) {
                return [
                    'ok' => false,
                    'code' => 'invalid_github_issue_url',
                    'message' => 'github_issue_url must be an https GitHub issues URL',
                ];
            }
        }

        $prUrl = null;
        if (!empty($options['github_pr_url'])) {
            $prUrl = self::normalizeGithubUrl((string) $options['github_pr_url'], 'pull');
            if ($prUrl === null) {
                return [
                    'ok' => false,
                    'code' => 'invalid_github_pr_url',
                    'message' => 'github_pr_url must be an https GitHub pull request URL',
                ];
            }
        }

        if ($linkOnly && $kind === '' && $issueUrl === null && $prUrl === null) {
            return ['ok' => true, 'payload' => null];
        }

        $engineeringRequired = array_key_exists('engineering_required', $options)
            && $options['engineering_required'] !== null
            ? (bool) $options['engineering_required']
            : ($kind !== '' ? !in_array($kind, self::NON_ENGINEERING_DISPOSITIONS, true) : ($issueUrl !== null || $prUrl !== null));

        $payload = [
            'kind' => $kind !== '' ? $kind : null,
            'engineering_required' => $engineeringRequired,
            'github_issue_url' => $issueUrl,
            'github_pr_url' => $prUrl,
            'recorded_at' => Carbon::now()->toIso8601String(),
        ];

        return ['ok' => true, 'payload' => $payload];
    }

    public static function stripMachineMarkers(string $note): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $note) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $trim = ltrim($line);
            if (str_starts_with($trim, self::DISPOSITION_MARKER)
                || str_starts_with($trim, self::RESOLUTION_EVIDENCE_MARKER)
                || str_starts_with($trim, self::CLOSED_AS_LOGGED_NOTE)
            ) {
                continue;
            }
            $kept[] = $line;
        }

        return trim(implode("\n", $kept));
    }

    /**
     * @param  list<array{body?:string}>  $comments
     * @param  list<BugReportStatusLog>  $statusLogs
     * @param  list<array<string,mixed>>  $evidenceRows
     * @return array<string,mixed>
     */
    public static function buildProductLoopProjection(
        BugReport $bug,
        array $comments,
        array $statusLogs,
        array $evidenceRows
    ): array {
        $disposition = null;
        foreach (array_reverse($statusLogs) as $log) {
            $parsed = self::parseMarkerPayload((string) ($log->note ?? ''), self::DISPOSITION_MARKER);
            // Skip link-only / null-kind markers so they cannot wipe a prior disposition.
            if ($parsed !== null && !empty($parsed['kind'])) {
                $disposition = $parsed;
                break;
            }
        }

        $resolution = null;
        foreach (array_reverse($statusLogs) as $log) {
            if ((string) $log->getAttribute('to_status') !== 'resolved') {
                continue;
            }
            $parsed = self::parseMarkerPayload((string) ($log->note ?? ''), self::RESOLUTION_EVIDENCE_MARKER);
            if ($parsed !== null) {
                $resolution = $parsed;
                break;
            }
        }

        $githubIssueUrl = is_array($disposition) ? ($disposition['github_issue_url'] ?? null) : null;
        $githubPrUrl = is_array($disposition) ? ($disposition['github_pr_url'] ?? null) : null;
        if (is_array($resolution) && !empty($resolution['github_pr_url'])) {
            $githubPrUrl = $resolution['github_pr_url'];
        }

        if (!$githubIssueUrl || !$githubPrUrl) {
            $fallback = self::extractGithubUrlsFromTextCorpus($comments, $statusLogs);
            $githubIssueUrl = $githubIssueUrl ?: $fallback['issue'];
            $githubPrUrl = $githubPrUrl ?: $fallback['pr'];
        }

        $latestEvidence = null;
        foreach (array_reverse($evidenceRows) as $row) {
            if (($row['evidence_type'] ?? null) === BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION) {
                $latestEvidence = $row;
                break;
            }
        }

        $productionRevision = $latestEvidence['production_revision']
            ?? ($resolution['production_revision'] ?? null);
        $deployRunId = $latestEvidence['deploy_run_id']
            ?? ($resolution['deploy_run_id'] ?? null);

        $status = (string) $bug->getAttribute('status');
        // F12: a logged suggestion that shipped stays closed but carries ship evidence.
        $latestCloseLogId = 0;
        foreach ($statusLogs as $log) {
            if ((string) $log->getAttribute('to_status') === 'closed') {
                $latestCloseLogId = max($latestCloseLogId, (int) $log->getKey());
            }
        }
        $latestRef = (string) ($latestEvidence['source_ref'] ?? '');
        $loggedShipped = $status === 'closed'
            && str_starts_with($latestRef, 'logged_ship:' . $latestCloseLogId . ':');
        if (!$loggedShipped && str_starts_with($latestRef, 'logged_ship:')) {
            // Ship evidence from an earlier close cycle must not describe the current one.
            $productionRevision = null;
            $deployRunId = null;
        }
        $semantic = 'SUBMITTED';
        if ($loggedShipped) {
            $semantic = 'SHIPPED';
        } elseif ($status === 'closed') {
            $semantic = 'CLOSED';
        } elseif ($status === 'resolved' && $productionRevision) {
            $semantic = 'SHIPPED';
        } elseif ($status === 'resolved') {
            $semantic = 'RESOLVED_PENDING_VERIFY';
        } elseif ($status === 'in_progress') {
            $semantic = 'IN_PROGRESS';
        } elseif (is_array($disposition)) {
            $semantic = 'DISPOSITIONED';
        } elseif ($status === 'triaged') {
            $semantic = 'TRIAGED';
        }

        $reporterFeedbackType = null;
        $clientInfo = $bug->getAttribute('client_info');
        if (is_string($clientInfo) && $clientInfo !== '') {
            $decoded = json_decode($clientInfo, true);
            if (is_array($decoded) && isset($decoded['feedbackType']) && is_string($decoded['feedbackType'])) {
                $reporterFeedbackType = $decoded['feedbackType'];
            }
        }

        $states = self::loggedStates([(int) $bug->getKey()]);
        return [
            'feedback_id' => (int) $bug->getKey(),
            'status' => $status,
            'semantic_phase' => $semantic,
            'reporter_feedback_type' => $reporterFeedbackType,
            'disposition' => is_array($disposition) ? $disposition['kind'] : null,
            'disposition_recorded_at' => is_array($disposition) ? ($disposition['recorded_at'] ?? null) : null,
            'engineering_required' => is_array($disposition)
                ? (bool) ($disposition['engineering_required'] ?? false)
                : null,
            'github_issue_url' => $githubIssueUrl,
            'github_pr_url' => $githubPrUrl,
            'production_revision' => $productionRevision,
            'deploy_run_id' => $deployRunId,
            'shipped' => $loggedShipped
                || ($status === 'resolved' && is_string($productionRevision) && $productionRevision !== ''),
            'closed' => $status === 'closed',
            'logged_not_done' => $states['pending'] !== [],
            'answered' => isset($states['answered'][(int) $bug->getKey()]),
            'evidence_count' => count($evidenceRows),
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function parseMarkerPayload(string $note, string $marker): ?array
    {
        foreach (preg_split('/\r\n|\r|\n/', $note) ?: [] as $line) {
            $trim = ltrim($line);
            if (!str_starts_with($trim, $marker)) {
                continue;
            }
            $json = substr($trim, strlen($marker));
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param  list<array{body?:string}>  $comments
     * @param  list<BugReportStatusLog>  $statusLogs
     * @return array{issue:?string,pr:?string}
     */
    private static function extractGithubUrlsFromTextCorpus(array $comments, array $statusLogs): array
    {
        $issue = null;
        $pr = null;
        $blobs = [];
        foreach ($comments as $c) {
            if (!empty($c['body'])) {
                $blobs[] = (string) $c['body'];
            }
        }
        foreach ($statusLogs as $log) {
            $blobs[] = (string) ($log->note ?? '');
        }
        foreach ($blobs as $text) {
            if (preg_match_all('#https://github\.com/[\w.-]+/[\w.-]+/(issues|pull)/\d+#i', $text, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $url = $m[0];
                    if (strtolower($m[1]) === 'issues' && $issue === null) {
                        $issue = $url;
                    }
                    if (strtolower($m[1]) === 'pull' && $pr === null) {
                        $pr = $url;
                    }
                }
            }
        }

        return ['issue' => $issue, 'pr' => $pr];
    }

    private static function normalizeGithubUrl(string $raw, string $kind): ?string
    {
        $url = trim($raw);
        if ($url === '') {
            return null;
        }
        if ($kind === 'issues') {
            if (preg_match('#^https://github\.com/[\w.-]+/[\w.-]+/issues/\d+$#i', $url)) {
                return $url;
            }
        }
        if ($kind === 'pull') {
            if (preg_match('#^https://github\.com/[\w.-]+/[\w.-]+/pull/\d+$#i', $url)) {
                return $url;
            }
        }

        return null;
    }
}
