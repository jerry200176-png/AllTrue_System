<?php

// ABOUTME: Reads the request on one in-app report that waits for an individual head-office approval (#6913).
// ABOUTME: Returns only what the approver has to review; approval and execution keep their own checks.

namespace App\Operations;

use App\Models\{BugReport, ClassSession, CoursePackage, StudentClass};
use App\Operations\Inapp\{FirstAnswerReview, InappRequesterGuard, InappSafetyHold};
use App\Operations\Strategies\{CancelledLessonDebitReturnStrategy, InappReportFollowupCommentStrategy};
use App\Support\DeadlockRetry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class PendingCaseApproval
{
    /**
     * BugReportWritebackEvidence accepts a source reading for 15 minutes, at approval and again at execution.
     * Two minutes are left for the executor, which polls once a minute.
     */
    private const APPROVE_WITHIN_MINUTES = 13;

    /** The preview locks the lesson, course and plan it simulates. Opening a report must not queue behind attendance or a cancellation. */
    private const LOCK_WAIT_SECONDS = 2;

    /** A draft or a refused preview never reached head office, and a cancelled request cannot return. */
    private const NEVER_OFFERED = ['draft', 'failed', 'cancelled'];

    private const KINDS = [
        CancelledLessonDebitReturnStrategy::OPERATION => 'debit_return',
        InappReportFollowupCommentStrategy::OPERATION => 'public_reply',
    ];

    public function __construct(
        private readonly PopOperationCatalog $catalog,
        private readonly PopOperationService $service,
        private readonly InappRequesterGuard $requester
    ) {}

    /**
     * The newest request of each kind counts; an older one was replaced by it. A request that can be approved comes first.
     * @param array<int,int> $campusIds
     * @return array<string,mixed>|null
     */
    public function forReport(int $bugId, int $actorId, string $role, array $campusIds): ?array
    {
        if ($role !== 'super_admin' || $actorId <= 0) throw new RuntimeException('Human reviewer required.');
        $bug = BugReport::find($bugId);
        if (!$bug || $bug->status === 'closed' || InappSafetyHold::held($bug)) return null;

        $notice = null;
        foreach (self::KINDS as $operation => $kind) {
            $request = DB::table('pop_operation_requests')->where('operation_id', $operation)->where('parameters->bug_id', $bugId)
                ->whereNotIn('status', self::NEVER_OFFERED)->orderByDesc('created_at')->orderByDesc('id')->first();
            if (!$request || $request->status !== 'awaiting_approval' || $request->actor === 'user:'.$actorId) continue;
            $parameters = json_decode((string) $request->parameters, true, 512, JSON_THROW_ON_ERROR);
            PopRequestScope::assertCampusScope($parameters, $role, $campusIds);
            if ((int) $bug->getAttribute('CampusID') !== ($parameters['campus_id'] ?? null)) continue;

            $review = $this->review($request, $parameters, $kind, $actorId);
            if ($review !== null && $review['state'] === 'ready') return $review;
            $notice ??= $review;
        }

        return $notice;
    }

    /** @param array<string,mixed> $parameters @return array<string,mixed>|null */
    private function review(object $request, array $parameters, string $kind, int $actorId): ?array
    {
        $issuerOnly = FirstAnswerReview::required($request, $parameters);
        if ($issuerOnly && $this->requester->attributionUserId($request) !== $actorId) return ['kind' => $kind, 'state' => 'other_approver'];

        $content = $this->isCurrent($request, $parameters)
            ? ($kind === 'debit_return' ? $this->debitReturn($request, $parameters) : $this->publicReply($parameters)) : null;
        if ($content === null) {
            // The standing rule may still answer an open report by itself, so its expired draft needs nobody.
            return $kind === 'debit_return' || $issuerOnly ? ['kind' => $kind, 'state' => 'stale'] : null;
        }

        return ['kind' => $kind, 'state' => 'ready', 'request_id' => (string) $request->id,
            'commit_sha' => $this->service->localDeploymentSha()] + $content;
    }

    /** The same preview again must give the result head office is about to approve. @param array<string,mixed> $parameters */
    private function isCurrent(object $request, array $parameters): bool
    {
        if ((int) $request->catalog_version !== $this->catalog->version()) return false;
        $entry = $this->catalog->operation((string) $request->operation_id);
        $reviewed = $this->previewed($request)['digest'] ?? null;
        if (($entry['lifecycle'] ?? null) !== 'active' || !is_string($reviewed)) return false;
        $configured = (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds', [], false)->seconds;
        DB::statement('SET SESSION innodb_lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);
        try {
            $plan = app((string) $entry['strategy_class'])->plan($parameters, ['operation_id' => (string) $request->id]);
        } catch (Throwable $error) {
            // The lesson is in use right now: nothing is known to have changed, so ask to read again.
            for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
                if (DeadlockRetry::causedBy($cause)) throw new RuntimeException('Case data is in use.', 0, $error);
            }

            return false;
        } finally {
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.$configured);
        }

        return ($plan['ok'] ?? false) === true && hash_equals($reviewed, (string) ($plan['digest'] ?? ''));
    }

    /** @return array<string,mixed> */
    private function previewed(object $request): array
    {
        $payload = DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'dry-run')
            ->where('result', 'succeeded')->orderByDesc('attempt_no')->value('payload');

        return is_string($payload) ? (json_decode($payload, true, 512, JSON_THROW_ON_ERROR)['plan'] ?? []) : [];
    }

    /** @param array<string,mixed> $parameters @return array<string,mixed>|null */
    private function publicReply(array $parameters): ?array
    {
        $deadline = Carbon::parse($parameters['writeback_proof']['captured_at'])->addMinutes(self::APPROVE_WITHIN_MINUTES);
        if (!$deadline->isFuture()) return null;

        return ['reissue' => $parameters['expected_status'] === 'resolved', 'public_reply' => $parameters['public_reply'],
            'approve_before' => $deadline->setTimezone(config('app.timezone'))->toIso8601String()];
    }

    /** Head office has to recognise the lesson, not only the numbers. @param array<string,mixed> $parameters @return array<string,mixed>|null */
    private function debitReturn(object $request, array $parameters): ?array
    {
        $lesson = ClassSession::query()->whereKey($parameters['lesson_id'])->where('StudentClassID', $parameters['course_id'])->first();
        $course = StudentClass::query()->with('student')->whereKey($parameters['course_id'])->first();
        $plan = CoursePackage::query()->whereKey($parameters['package_id'])->where('campus_id', $parameters['campus_id'])->first();
        if (!$lesson || !$course || !$plan) return null;
        $preview = $this->previewed($request);
        $counts = static fn (array $side): array => ['used' => $side['plan']['used'], 'remaining' => $side['plan']['remaining']];

        return ['student' => $course->student?->name, 'subject' => $course->displaySubjectName(), 'plan' => $plan->name,
            'lesson_date' => Carbon::parse($lesson->SessionDate)->toDateString(),
            'lesson_start' => substr((string) $lesson->StartTime, 0, 5), 'lesson_end' => substr((string) $lesson->EndTime, 0, 5),
            'before' => $counts($preview['before']), 'after' => $counts($preview['after'])];
    }
}
