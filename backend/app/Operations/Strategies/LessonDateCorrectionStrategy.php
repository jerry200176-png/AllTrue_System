<?php

namespace App\Operations\Strategies;

use App\Models\BugReport;
use App\Operations\Inapp\InappReportResolveEvidence;
use App\Operations\Inapp\InappSafetyHold;
use App\Services\Scheduling\ClassSessionDateCorrection;
use App\Support\RollbackWithResult;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * #6921. Put one unmarked, undebited lesson that was booked on the wrong date on the past day it was taught, or back.
 * ClassSessionDateCorrection owns the rules and the move; who may ask and approve is CancelledLessonDebitReturnStrategy's rule. No
 * standing approval.
 */
final class LessonDateCorrectionStrategy
{
    public const OPERATION = 'lesson-date-correction';
    private const IDS = ['campus_id', 'bug_id', 'issue_number', 'lesson_id', 'course_id'];
    private const DATES = ['old_date' => 'Y-m-d', 'old_start_time' => 'H:i', 'new_date' => 'Y-m-d', 'new_start_time' => 'H:i'];

    public function __construct(private readonly ClassSessionDateCorrection $corrections, private readonly InappReportResolveEvidence $evidence)
    {
    }

    /** @param array<string, mixed> $entry @return list<string> */
    public static function requiredRoles(array $entry): array
    {
        $required = [
            'id' => self::OPERATION, 'strategy_class' => self::class, 'parameter_keys' => [...self::IDS, ...array_keys(self::DATES)],
            'approver_roles' => ['super_admin'], 'approval_policy' => 'founder-exact-lesson-date-correction',
            'risk' => 'critical', 'blast_radius' => 'one_unmarked_lesson_date', 'execution_authority' => 'pop-pi-local',
            'founder_approval_required' => true, 'reversible' => true, 'snapshot_required' => true, 'transaction_required' => true,
            'rollback_supported' => true, 'verification_required' => true, 'approval_required' => true,
        ];
        foreach ($required as $key => $value) {
            if (($entry[$key] ?? null) !== $value) {
                throw new RuntimeException('Lesson date correction contract unavailable.');
            }
        }

        return ['super_admin'];
    }

    /** @param array<string, mixed> $p */
    public static function requester(string $actor, ?string $role, array $p, ?string $owner = null, bool $lock = false): int
    {
        if (count($p) !== count(self::IDS) + count(self::DATES)) {
            throw new RuntimeException('Unexpected request parameters.');
        }
        foreach (self::IDS as $key) {
            if (!is_int($p[$key] ?? null) || $p[$key] < 1) {
                throw new RuntimeException('Expected one positive identifier per field.');
            }
        }
        foreach (self::DATES as $key => $format) {
            $value = $p[$key] ?? null;
            $parsed = is_string($value) ? \DateTimeImmutable::createFromFormat('!' . $format, $value) : false;
            if ($parsed === false || $parsed->format($format) !== $value) {
                throw new RuntimeException('Expected an exact date and time.');
            }
        }

        return CancelledLessonDebitReturnStrategy::client($actor, $role, $p['campus_id'], $owner, $lock);
    }

    /**
     * Runs the real correction and rolls it back, so what head office reads is what an approval gives.
     * @param array<string, mixed> $p
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function plan(array $p, array $context = []): array
    {
        $request = $this->request($context);
        $issuer = self::requester($request->actor, 'pop_machine', $p);
        if (!$this->evidence->issueOwnsReport($p['issue_number'], $p['bug_id'], open: true)) {
            return ['ok' => false, 'errors' => ['open_issue_required']];
        }

        return RollbackWithResult::transaction(function () use ($p, $request, $issuer): array {
            try {
                $result = $this->correct($request, $p, $issuer, lock: false);
            } catch (\Throwable $error) {
                // Laravel skips the savepoint rollback for a nested lock timeout, and safePlan() turns errors into an answer:
                // as another error, it undoes the simulated write first.
                throw new RuntimeException('Lesson date correction preview aborted.', 0, $error);
            }
            unset($result['undo']);

            throw new RollbackWithResult($result);
        });
    }

    /** @param array<string, mixed> $plan @param array<string, mixed> $context @return array<string, mixed> */
    public function execute(array $plan, array $context): array
    {
        $request = $this->request($context);
        $preview = DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'dry-run')
            ->where('result', 'succeeded')->orderByDesc('attempt_no')->value('payload');
        $digest = json_decode((string) $preview, true)['plan']['digest'] ?? null;
        if (!is_string($digest) || $digest !== ($plan['digest'] ?? null)) {
            return ['ok' => false, 'errors' => ['preview_stale']];
        }

        return DB::transaction(fn (): array => $this->applyReviewed($request, $digest));
    }

    /** @return array<string, mixed> */
    private function applyReviewed(object $request, string $digest): array
    {
        $p = $this->parameters($request);
        $actor = CancelledLessonDebitReturnStrategy::approver($request);
        self::requester($request->actor, 'pop_machine', $p, lock: true);
        $result = $this->correct($request, $p, $actor, lock: true);
        if (($result['digest'] ?? null) !== $digest) {
            throw new RuntimeException('Lesson date correction diverged from its preview.');
        }
        ClassSessionDateCorrection::audit(ClassSessionDateCorrection::CORRECTED, $p['lesson_id'], $p['campus_id'], $actor, $request->id);
        // The approval or the requesting client's scope may have expired while waiting on a write.
        CancelledLessonDebitReturnStrategy::approver($request);
        self::requester($request->actor, 'pop_machine', $p, lock: true);

        return ['ok' => true, 'snapshot' => ['request_id' => $request->id, 'undo' => $result['undo']]];
    }

    /** @param array<string, mixed> $plan @param array<string, mixed> $result @return array<string, mixed> */
    public function verify(array $plan, array $result): array
    {
        $snapshot = $result['snapshot'] ?? null;
        $ok = is_array($snapshot) && ($result['ok'] ?? false) === true && DB::transaction(fn (): bool => $this->corrections->stands($snapshot['undo']))
            && DB::table('security_audit_events')->where('correlation_id', $snapshot['request_id'])->where('event_type', ClassSessionDateCorrection::CORRECTED)->exists();

        return ['ok' => $ok, 'checks' => ['one_lesson_moved_unmarked' => $ok]];
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $context @return array<string, mixed> */
    public function rollback(array $snapshot, array $context): array
    {
        $request = $this->request($context);
        $p = $this->parameters($request);
        if (($snapshot['request_id'] ?? null) !== $request->id || ($snapshot['undo']['lesson_id'] ?? null) !== $p['lesson_id']) {
            return ['ok' => false, 'errors' => ['snapshot_mismatch']];
        }

        return DB::transaction(function () use ($snapshot, $request, $p): array {
            $actor = CancelledLessonDebitReturnStrategy::approver($request);
            $done = $this->corrections->undo($snapshot['undo'], $actor);
            if (isset($done['refused'])) {
                return self::refusal($done['refused']);
            }
            ClassSessionDateCorrection::audit(ClassSessionDateCorrection::UNDONE, $p['lesson_id'], $p['campus_id'], $actor, $request->id);
            CancelledLessonDebitReturnStrategy::approver($request);

            return ['ok' => true, 'time' => $done['time']];
        });
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function correct(object $request, array $p, int $actor, bool $lock): array
    {
        $report = BugReport::query()->whereKey($p['bug_id'])->where('CampusID', $p['campus_id'])->whereIn('status', ['triaged', 'in_progress'])->lockForUpdate()->first();
        if ($report === null || InappSafetyHold::held($report)) {
            return ['ok' => false, 'errors' => ['report_changed'], 'reason' => '回報不在這個分校、已結案或不能處理，請重新核對。'];
        }
        $done = $this->corrections->correct($p, $actor, $lock);
        if (isset($done['refused'])) {
            return self::refusal($done['refused']);
        }
        // Any edit of the report or reply on it makes a preview stale.
        $source = [$report->getAttributes(), DB::table('bug_report_comments')->where('bug_report_id', $p['bug_id'])->orderBy('id')->sharedLock()->get()->all()];
        ['before' => $before, 'after' => $after, 'evaluations' => $evaluations] = $done;
        $digest = hash('sha256', json_encode([$request->id, $request->parameters_hash, $source, $done['state'], $before, $after, $evaluations], JSON_THROW_ON_ERROR));

        return ['ok' => true, 'before' => $before, 'after' => $after, 'evaluations' => $evaluations, 'conflicts' => [], 'summary' => self::summary($before, $after, $evaluations),
            'digest' => $digest, 'undo' => $done['undo']];
    }

    /** @return array<string, mixed> */
    private static function refusal(string $code): array
    {
        return ['ok' => false, 'errors' => [$code], 'reason' => ClassSessionDateCorrection::REASONS[$code], 'conflicts' => str_ends_with($code, '_conflict') ? [$code] : []];
    }

    /**
     * What head office reads before approving.
     * @param array{time: array{date: string, start: string, end: string}, lessons: array{used: ?int, remaining: ?int}} $before
     * @param array{time: array{date: string, start: string, end: string}, lessons: array{used: ?int, remaining: ?int}} $after
     * @return list<string>
     */
    private static function summary(array $before, array $after, int $evaluations): array
    {
        $time = static fn (array $of): string => "{$of['time']['date']} {$of['time']['start']}–{$of['time']['end']}";
        $count = static fn (string $key): string => ($before['lessons'][$key] ?? '未記錄') . ' → ' . ($after['lessons'][$key] ?? '未記錄') . '（不變）';

        return ['原時間：' . $time($before), '新時間：' . $time($after), '已用堂數：' . $count('used'), '剩餘堂數：' . $count('remaining'),
            $evaluations > 0 ? "評量：{$evaluations} 份，跟著這堂課走" : '評量：沒有', '時段衝突：無', '更正後：待補點名，補點名時才扣堂'];
    }

    /** @param array<string, mixed> $context */
    private function request(array $context): object
    {
        return DB::table('pop_operation_requests')->where('id', $context['operation_id'] ?? '')
            ->where('operation_id', self::OPERATION)->where('strategy_id', self::class)->sole();
    }

    /** @return array<string, mixed> */
    private function parameters(object $request): array
    {
        return json_decode($request->parameters, true, 512, JSON_THROW_ON_ERROR);
    }
}
