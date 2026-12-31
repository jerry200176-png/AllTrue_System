<?php

namespace App\Services\StaffReads;

use App\Services\BusinessDigestService;
use App\Services\DirectorTodaySessions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use UnexpectedValueException;

/**
 * Director campus briefing (zero student PII): combines today's roll-call summary with
 * BusinessDigestService decision-center anomalies and direct AllTrue screen links.
 */
final class DirectorBriefing implements ReadOperation
{
    private const TARGET_PATHS = [
        'course-mgmt' => '/courses',
        'calendar' => '/calendar',
        'duplicate-review' => '/duplicate-sessions',
        'attendance' => '/attendance',
        'billing' => '/tuition-collection',
    ];

    public function __construct(
        private readonly DirectorTodaySessions $sessions,
        private readonly BusinessDigestService $digest,
    ) {}

    public function read(Request $actor, array $input): array
    {
        $branch = StaffCampusScope::assertBranchAccess($actor, $input['branch_id'] ?? null);
        $snapshot = $this->sessions->snapshot($actor, $branch);
        if ($snapshot === null) {
            throw new UnexpectedValueException('Director briefing unavailable');
        }
        $rollCall = DirectorDay::summarize($snapshot, $branch);
        $metrics = $this->digest->metrics($branch);
        $dc = (array) ($metrics['decision_center'] ?? []);

        $actionItems = [];
        foreach ((array) ($dc['decisions'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            // Strip any `people` list so zero student PII leaves AllTrue in the campus briefing.
            $target = (string) ($item['target'] ?? 'calendar');
            $actionItems[] = [
                'key' => (string) ($item['key'] ?? ''),
                'severity' => (string) ($item['severity'] ?? 'warning'),
                'title' => (string) ($item['title'] ?? ''),
                'next_step' => (string) ($item['next_step'] ?? ''),
                'link' => StaffCampusScope::appUrl(self::TARGET_PATHS[$target] ?? '/calendar'),
            ];
        }

        return [
            'branch_id' => $branch,
            'date' => (string) $rollCall['date'],
            'today_roll_call' => [
                'roll_call_total' => (int) $rollCall['roll_call_total'],
                'pending' => (int) $rollCall['pending'],
                'settled' => (int) $rollCall['settled'],
                'projected' => (int) $rollCall['projected'],
                'leave_requested' => (int) $rollCall['leave_requested'],
                'rescheduled' => (int) $rollCall['rescheduled'],
                'suspended' => (int) $rollCall['suspended'],
                'ended_unmarked' => (int) $rollCall['ended_unmarked'],
            ],
            'sessions_next_7d' => (int) ($metrics['coverage']['sessions_next_7d'] ?? 0),
            // Pre-#6680 clients validate the original required integer. Keep the single billing
            // source, and give those clients the unit even when their tool description is stale.
            'unpaid_active_courses' => (int) $metrics['revenue']['unpaid_bills'],
            'billing_count_note' => '未繳請用 unpaid_bills，單位是帳務中心未繳清單的列數（同一門課有好幾期欠款只算一列），不是帳單張數。舊欄位 unpaid_active_courses 是同一數字，請勿加總或報成課程數。待確認入帳另計。',
            'unpaid_bills' => (int) $metrics['revenue']['unpaid_bills'],
            'awaiting_confirmation_bills' => (int) $metrics['revenue']['awaiting_confirmation_bills'],
            'stranded_sessions' => (int) ($metrics['revenue']['stranded_sessions'] ?? 0),
            'trust_score' => (int) ($dc['score'] ?? 100),
            'trust_status' => (string) ($dc['status'] ?? 'green'),
            'critical_count' => (int) ($dc['critical_count'] ?? 0),
            'warning_count' => (int) ($dc['warning_count'] ?? 0),
            'action_items' => $actionItems,
            'links' => [
                'attendance' => StaffCampusScope::appUrl('/attendance'),
                'calendar' => StaffCampusScope::appUrl('/calendar'),
                'billing' => StaffCampusScope::appUrl('/tuition-collection'),
                'courses' => StaffCampusScope::appUrl('/courses'),
            ],
        ];
    }

    public function input(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->description('從 whoami 核對的單一分校編號')->required(),
        ];
    }

    public function output(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->required(),
            'date' => $schema->string()->description('台北日期')->required(),
            'today_roll_call' => $schema->object([
                'roll_call_total' => $schema->integer()->min(0)->required(),
                'pending' => $schema->integer()->min(0)->required(),
                'settled' => $schema->integer()->min(0)->required(),
                'projected' => $schema->integer()->min(0)->required(),
                'leave_requested' => $schema->integer()->min(0)->required(),
                'rescheduled' => $schema->integer()->min(0)->required(),
                'suspended' => $schema->integer()->min(0)->required(),
                'ended_unmarked' => $schema->integer()->min(0)->required(),
            ])->withoutAdditionalProperties()->required(),
            'sessions_next_7d' => $schema->integer()->min(0)->description('未來 7 天已排定堂數')->required(),
            'unpaid_active_courses' => $schema->integer()->min(0)->description('僅供舊連線相容。與 unpaid_bills 相同，請只報一次未繳列數。'),
            'billing_count_note' => $schema->string()->description('早會回報未繳列數時的單位與舊欄位說明'),
            'unpaid_bills' => $schema->integer()->min(0)->description('還沒繳清的列數（同一門課好幾期欠款算一列），和「帳務中心」的「未繳」同一個數字；含還沒到期和已停課但還欠款的，不含要開帳單和需核對的')->required(),
            'awaiting_confirmation_bills' => $schema->integer()->min(0)->description('家長已回報繳費、等主任確認的列數，和「帳務中心」的「待確認入帳」同一個數字；不含在未繳裡')->required(),
            'stranded_sessions' => $schema->integer()->min(0)->description('還有剩餘但沒有排未來課的堂數（共用方案只算一次；沒有核對收款）')->required(),
            'trust_score' => $schema->integer()->min(0)->max(100)->required(),
            'trust_status' => $schema->string()->required(),
            'critical_count' => $schema->integer()->min(0)->required(),
            'warning_count' => $schema->integer()->min(0)->required(),
            'action_items' => $schema->array()->items($schema->object([
                'key' => $schema->string()->required(),
                'severity' => $schema->string()->required(),
                'title' => $schema->string()->required(),
                'next_step' => $schema->string()->required(),
                'link' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->required(),
            'links' => $schema->object([
                'attendance' => $schema->string()->required(),
                'calendar' => $schema->string()->required(),
                'billing' => $schema->string()->required(),
                'courses' => $schema->string()->required(),
            ])->withoutAdditionalProperties()->required(),
        ];
    }
}
