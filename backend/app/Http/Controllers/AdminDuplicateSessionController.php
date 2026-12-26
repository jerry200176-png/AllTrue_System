<?php

namespace App\Http\Controllers;

use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\StudentSignIn;
use App\Services\CrossContractSubjects;
use App\Services\DuplicateSessionGroups;
use App\Services\DuplicateSessionManualResolveService;
use App\Services\SessionDeductionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AdminDuplicateSessionController extends Controller
{
    /** Read-only groups (in-app 657, DuplicateSessionGroups::needsManualReview); an operator resolves them. */
    private const MANUAL_REVIEW_MESSAGE = '請聯絡系統管理員處理這組';

    private const ALREADY_RESOLVED_MESSAGE = '這組已經有人處理過了，請重新整理';

    private function allowedCampusIds(Request $request): array
    {
        return $request->attributes->get('auth_role') === 'super_admin'
            ? []
            : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
    }

    /**
     * allowedCampusIds() plus the optional ?campus_id= filter (in-app #216: the
     * dropdown sent this param but no caller ever read it, so picking a campus
     * silently did nothing for super_admin, who has no other restriction).
     * Non-super_admin can only narrow within their own allowed campuses, never escape it.
     */
    private function effectiveCampusIds(Request $request): array
    {
        $allowed = $this->allowedCampusIds($request);
        $requested = (int) $request->query('campus_id', '0');
        if ($requested <= 0) {
            return $allowed;
        }
        if ($request->attributes->get('auth_role') === 'super_admin') {
            return [$requested];
        }

        return in_array($requested, $allowed, true) ? [$requested] : $allowed;
    }

    private function encodeGroupId(int $studentId, string $date, string $time): string
    {
        return rtrim(strtr(base64_encode("{$studentId}:{$date}:{$time}"), '+/', '-_'), '=');
    }

    /**
     * @return array{int,string,string}
     */
    private function decodeGroupId(string $groupId): array
    {
        $decoded = base64_decode(strtr($groupId, '-_', '+/'));
        $parts = explode(':', $decoded, 3);
        if (count($parts) !== 3) {
            throw new \InvalidArgumentException('Invalid groupId format');
        }
        return [(int) $parts[0], $parts[1], $parts[2]];
    }

    /**
     * GET /api/v1/admin/duplicate-sessions/p2-review
     * Return cross-SC duplicate groups for director review.
     */
    public function p2Review(Request $request)
    {
        // In-app 657: same group source as the director 課表正確度 card, so the card never counts a
        // group this page hides. Ghost pairs (one side SessionCount=0; may be a real monthly contract)
        // and groups with no lesson left to keep are listed read-only as manual_review.
        $groups = app(DuplicateSessionGroups::class)->groups($this->effectiveCampusIds($request));
        $liveLr = $this->liveRecordLookup($groups);
        $p2Groups = [];

        foreach ($groups as $g) {
            $bySc = [];
            foreach ($g['rows'] as $row) {
                $bySc[(int) $row->StudentClassID][] = $row;
            }

            $sides = [];
            foreach ($bySc as $scId => $rows) {
                $sessionIds = [];
                $hasLiveLr = false;
                foreach ($rows as $row) {
                    $sessionIds[] = (int) $row->id;
                    $hasLiveLr = $hasLiveLr || isset($liveLr[(int) $row->id]);
                }
                $sides[] = [
                    'student_class_id' => $scId,
                    'teacher_name' => (string) ($rows[0]->teacher_name ?? ''),
                    'subject_name' => (string) ($rows[0]->subject_name ?? ''),
                    'session_count' => (int) $rows[0]->SessionCount,
                    'remaining_sessions' => $rows[0]->RemainingSessions !== null ? (int) $rows[0]->RemainingSessions : null,
                    'schedule_mode' => (string) ($rows[0]->ScheduleMode ?? ''),
                    'start_date' => (string) ($rows[0]->StartDate ?? ''),
                    'stop' => (int) $rows[0]->Stop,
                    'session_ids' => $sessionIds,
                    'has_live_lr' => $hasLiveLr,
                    // #6399: the screen offers 保留 only where the save would accept it.
                    'can_keep' => in_array((int) $scId, DuplicateSessionGroups::sidesWithTaughtLesson($bySc), true),
                    'statuses' => array_values(array_unique(array_map(
                        fn ($r) => strtolower((string) ($r->session_status ?? '')),
                        $rows
                    ))),
                ];
            }

            $p2Groups[] = [
                'id' => $this->encodeGroupId($g['student_id'], $g['date'], $g['hm']),
                'student_id' => $g['student_id'],
                'student_name' => $g['student_name'],
                'session_date' => $g['date'],
                'start_time' => $g['hm'],
                'sides' => $sides,
                'is_shared_package' => CrossContractSubjects::isSharedMultiSubject($bySc),
                'manual_review' => DuplicateSessionGroups::needsManualReview($bySc),
                'resolved_keeper_sc_id' => null,
            ];
        }

        return response()->json([
            'data' => [
                'groups' => $p2Groups,
                'total' => count($p2Groups),
            ],
        ]);
    }

    /**
     * PATCH /api/v1/admin/duplicate-sessions/p2-review/{groupId}
     * Combined decide + execute in one step.
     */
    public function patchP2Review(Request $request, string $groupId)
    {
        $request->validate([
            'keep_student_class_id' => 'required|integer',
            'reason' => 'nullable|string|max:500',
            'session_ids' => 'nullable|array',
            'session_ids.*' => 'integer',
        ]);

        try {
            [$studentId, $date, $time] = $this->decodeGroupId($groupId);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => '無效的群組識別碼'], 400);
        }

        $keepScId = (int) $request->input('keep_student_class_id');
        // Sessions the director saw on the page (in-app 657). Absent from older clients: then the
        // reviewed set is this request's own first read.
        $shownIds = $request->has('session_ids')
            ? collect((array) $request->input('session_ids'))->map(fn ($id) => (int) $id)->unique()->sort()->values()->all()
            : null;
        $campusIds = $this->allowedCampusIds($request);

        $loadGroupRows = fn () => DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->where('sc.StudentID', $studentId)
            ->where('cs.SessionDate', $date)
            ->whereRaw('SUBSTRING(cs.StartTime,1,5) = ?', [$time])
            ->where(DuplicateSessionGroups::eligibility())
            ->when(!empty($campusIds), fn ($q) => $q->whereIn('s.CampusID', $campusIds))
            ->select('cs.id', 'cs.StudentClassID', 'cs.SessionDate', 'cs.Status', 'cs.Status as session_status', 'cs.Note', 'sc.SessionCount', 'sc.StartDate')
            ->orderBy('cs.id')
            ->get();
        $rows = $loadGroupRows();

        if ($rows->isEmpty()) {
            return response()->json(['message' => '找不到對應的重複群組'], 404);
        }
        $rowsBySc = [];
        foreach ($rows as $row) {
            $rowsBySc[(int) $row->StudentClassID][] = $row;
        }
        if (count($rowsBySc) < 2) {
            // Already resolved elsewhere: one contract left, nothing to cancel.
            return response()->json(['message' => self::ALREADY_RESOLVED_MESSAGE], 409);
        }
        if (DuplicateSessionGroups::needsManualReview($rowsBySc)) {
            return response()->json(['message' => self::MANUAL_REVIEW_MESSAGE], 422);
        }
        if (!$rows->contains(fn ($row) => (int) $row->StudentClassID === $keepScId)) {
            return response()->json(['message' => 'keep_student_class_id 不在此重複群組內'], 422);
        }
        // Only a ghost pair: elsewhere the late side may be the one real lesson to keep (independent review P2).
        if (DuplicateSessionGroups::isGhostPair($rowsBySc) && DuplicateSessionGroups::sideStartingAfterLesson($rowsBySc) === $keepScId) {
            return response()->json(['message' => '這門課的開課日在這堂課之後，請保留另一側'], 422);
        }
        if (!$rows->contains(fn ($row) =>
            (int) $row->StudentClassID === $keepScId
            && in_array(strtolower((string) $row->Status), ['attended', 'completed'], true)
        )) {
            return response()->json(['message' => '保留側必須有仍有效的已上課堂次'], 422);
        }

        $cancelledCount = 0;
        $alreadyCancelledCount = 0;
        $keptSessionIds = [];
        $reversedCount = 0;
        $voidedLearningRecordCount = 0;
        $voidedSignInCount = 0;
        $affectedStudentClassIds = [];
        $conflict = false;
        $actorId = $request->attributes->get('auth_user')?->id;
        $reason = trim((string) $request->input('reason', '')) ?: '跨合約重複課程審核';

        DB::transaction(function () use (
            &$rows,
            &$conflict,
            $shownIds,
            $loadGroupRows,
            $keepScId,
            $actorId,
            $reason,
            &$cancelledCount,
            &$alreadyCancelledCount,
            &$keptSessionIds,
            &$reversedCount,
            &$voidedLearningRecordCount,
            &$voidedSignInCount,
            &$affectedStudentClassIds
        ) {
            // Reset out-parameters on every retry attempt after a deadlock (#6687).
            $conflict = false;
            $cancelledCount = 0;
            $alreadyCancelledCount = 0;
            $keptSessionIds = [];
            $reversedCount = 0;
            $voidedLearningRecordCount = 0;
            $voidedSignInCount = 0;
            $affectedStudentClassIds = [];
            // Two saves on one group must serialize: lock EVERY reviewed session (both sides) by primary key in
            // ascending id order before deciding, then re-derive the group. The pre-transaction read may be stale
            // (a concurrent save keeping the other side), so nothing below trusts it. Primary-key locks only:
            // a range lock on course/date would also hold other lesson times (deadlock with attendance undo).
            $reviewedIds = $shownIds ?? $rows->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            // Contracts first, then sessions: the same order as SessionEntitlementTransferService and
            // SessionDeductionService, so a concurrent transfer cannot form a lock cycle with this save.
            $scIds = $rows->pluck('StudentClassID')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            DB::table('StudentClass')->whereIn('ID', $scIds)->orderBy('ID')->lockForUpdate()->pluck('ID');
            DB::table('ClassSession')->whereIn('id', $reviewedIds)->orderBy('id')->lockForUpdate()->pluck('id');
            $rows = $loadGroupRows();
            $currentIds = $rows->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $lockedBySc = [];
            foreach ($rows as $row) {
                $lockedBySc[(int) $row->StudentClassID][] = $row;
            }
            $keeperLive = $rows->contains(fn ($row) => (int) $row->StudentClassID === $keepScId
                && in_array(strtolower((string) $row->Status), ['attended', 'completed'], true));
            // Membership must equal what the director reviewed: a lesson that joined or left the group since
            // the read is never cancelled or kept on a stale view.
            if ($currentIds !== $reviewedIds || count($lockedBySc) < 2 || !$keeperLive
                || DuplicateSessionGroups::needsManualReview($lockedBySc)
                || (DuplicateSessionGroups::isGhostPair($lockedBySc) && DuplicateSessionGroups::sideStartingAfterLesson($lockedBySc) === $keepScId)) {
                $conflict = true;

                return; // nothing written
            }

            foreach ($rows as $row) {
                if ((int) $row->StudentClassID === $keepScId) {
                    $keptSessionIds[] = (int) $row->id;
                    continue;
                }

                $session = ClassSession::query()->whereKey((int) $row->id)->lockForUpdate()->first();
                if (!$session) {
                    continue;
                }

                $studentClassId = (int) $session->StudentClassID;
                $affectedStudentClassIds[$studentClassId] = true;
                $voidReason = '跨合約重複課程：' . $reason;
                $wasCancelled = strtolower((string) $session->Status) === 'cancelled';

                // Cancelling a duplicate must undo every usage artifact that
                // belongs to the dropped contract. A raw ClassSession update
                // leaves the attendance ledger at +1, which is exactly why a
                // later unpaid-contract correction still sees the old count.
                $activeSignIns = StudentSignIn::query()
                    ->where('ClassSessionID', (int) $session->id)
                    ->whereNull('VoidedAt');
                $voidedSignInCount += (int) $activeSignIns->count();
                $activeSignIns->update([
                    'VoidedAt' => now(),
                    'VoidedByUserID' => $actorId ?: null,
                    'VoidReason' => $voidReason,
                ]);

                $activeLearningRecords = LearningRecord::query()
                    ->where('ClassSessionID', (int) $session->id)
                    ->whereNull('VoidedAt');
                $voidedLearningRecordCount += (int) $activeLearningRecords->count();
                $activeLearningRecords->update([
                    'VoidedAt' => now(),
                    'VoidedByUserID' => $actorId ?: null,
                    'VoidReason' => $voidReason,
                ]);

                if (!$wasCancelled) {
                    $session->Status = 'cancelled';
                    $session->Note = trim(((string) $session->Note) . ' 資料修復 #1130 — 主任審核決策保留 SC' . $keepScId);
                    $session->save();
                    $cancelledCount++;
                } else {
                    $alreadyCancelledCount++;
                }

                if (SessionDeductionService::reverseForSession(
                    $studentClassId,
                    (int) $session->id,
                    'duplicate_session',
                    $actorId ? (int) $actorId : null,
                    $voidReason
                )) {
                    $reversedCount++;
                }
            }

            // #6399: a review never reopens a course. The recount resets Stop on a 0-count (monthly) course,
            // so put back what it was (same as MonthlyContractCorrectionService::recount).
            $stops = DB::table('StudentClass')->whereIn('ID', array_keys($affectedStudentClassIds))->pluck('Stop', 'ID');
            foreach (array_keys($affectedStudentClassIds) as $studentClassId) {
                SessionDeductionService::recomputeCounters((int) $studentClassId);
                DB::table('StudentClass')->where('ID', $studentClassId)->update(['Stop' => (int) $stops[$studentClassId]]);
            }
        }, \App\Support\DeadlockRetry::ATTEMPTS);

        if ($conflict) {
            return response()->json(['message' => self::ALREADY_RESOLVED_MESSAGE], 409);
        }

        $decision = [
            'student_id' => $studentId,
            'date' => $date,
            'time' => $time,
            'keep_student_class_id' => $keepScId,
            'reason' => $reason,
            'decided_by' => $actorId,
            'decided_at' => now()->toIso8601String(),
        ];
        $path = storage_path('logs/duplicate-session-decisions.jsonl');
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($path, json_encode($decision, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
        Log::info('duplicate_session_decision', $decision);

        Log::info('duplicate_session_executed', [
            'student_id' => $studentId,
            'date' => $date,
            'time' => $time,
            'keep_sc_id' => $keepScId,
            'cancelled_count' => $cancelledCount,
            'already_cancelled_count' => $alreadyCancelledCount,
            'reversed_count' => $reversedCount,
            'voided_learning_record_count' => $voidedLearningRecordCount,
            'voided_sign_in_count' => $voidedSignInCount,
            'executed_by' => $actorId,
        ]);

        return response()->json([
            'data' => [
                'cancelled_count' => $cancelledCount,
                'already_cancelled_count' => $alreadyCancelledCount,
                'kept_session_ids' => $keptSessionIds,
                'reversed_count' => $reversedCount,
                'voided_learning_record_count' => $voidedLearningRecordCount,
                'voided_sign_in_count' => $voidedSignInCount,
            ],
        ]);
    }

    /**
     * POST /api/v1/admin/duplicate-sessions/p2-review/{groupId}/manual-resolve
     * #6627: super_admin-only preview (default) or resolution for manual_review duplicate groups.
     */
    public function manualResolveP2Review(Request $request, string $groupId, DuplicateSessionManualResolveService $resolver)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $input = $request->validate([
            'keep_student_class_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:1', 'max:180'],
            'dry_run' => ['sometimes', 'required', 'boolean'],
            'session_ids' => ['nullable', 'array'],
            'session_ids.*' => ['integer', 'min:1'],
            'preview_token' => ['nullable', 'string', 'size:64'],
        ]);

        try {
            [$studentId, $date, $time] = $this->decodeGroupId($groupId);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => '無效的群組識別碼'], 400);
        }

        // Only an explicit false writes.
        $dryRun = !in_array($input['dry_run'] ?? true, [false, 0, '0'], true);
        $shownIds = $request->has('session_ids')
            ? collect((array) $input['session_ids'])->map(static fn ($id): int => (int) $id)->unique()->sort()->values()->all()
            : null;
        $actorId = (int) ($request->attributes->get('auth_user')->id ?? 0);
        $previewToken = is_string($input['preview_token'] ?? null) ? $input['preview_token'] : null;

        $result = $resolver->run(
            $groupId,
            $studentId,
            $date,
            $time,
            (int) $input['keep_student_class_id'],
            trim((string) $input['reason']),
            $dryRun,
            $shownIds,
            $actorId,
            $previewToken
        );

        return response()->json($result['body'], $result['status']);
    }

    /**
     * POST /api/v1/admin/duplicate-sessions/p2-review/{groupId}/manual-resolve/undo
     * #6627: super_admin-only audited inverse bound to a manual-resolve correlation_id.
     */
    public function undoManualResolveP2Review(Request $request, string $groupId, DuplicateSessionManualResolveService $resolver)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $input = $request->validate([
            'correlation_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:1', 'max:180'],
            'dry_run' => ['sometimes', 'required', 'boolean'],
            'preview_token' => ['nullable', 'string', 'size:64'],
        ]);

        try {
            [$studentId, $date, $time] = $this->decodeGroupId($groupId);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => '無效的群組識別碼'], 400);
        }

        // Only an explicit false writes.
        $dryRun = !in_array($input['dry_run'] ?? true, [false, 0, '0'], true);
        $actorId = (int) ($request->attributes->get('auth_user')->id ?? 0);
        $previewToken = is_string($input['preview_token'] ?? null) ? $input['preview_token'] : null;

        $result = $resolver->undo(
            $groupId,
            $studentId,
            $date,
            $time,
            (string) $input['correlation_id'],
            trim((string) $input['reason']),
            $dryRun,
            $actorId,
            $previewToken
        );

        return response()->json($result['body'], $result['status']);
    }

    // ── Helpers ──

    /** @return array<int,true> Session ids from the already campus-scoped review groups. */
    private function liveRecordLookup(array $groups): array
    {
        $sessionIds = [];
        foreach ($groups as $group) {
            foreach ($group['rows'] as $row) {
                $sessionIds[] = (int) $row->id;
            }
        }
        $ids = [];
        foreach (array_chunk($sessionIds, 1000) as $batch) {
            $live = DB::table('LearningRecord')
                ->whereIn('ClassSessionID', $batch)
                ->whereNull('VoidedAt')
                ->distinct()
                ->pluck('ClassSessionID');
            foreach ($live as $id) {
                $ids[(int) $id] = true;
            }
        }
        return $ids;
    }
}
