<?php

namespace App\Console\Commands;

use App\Mcp\StaffReadProduct;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Counts observed attempts, including retries. External clients do not report the final task or model bill. */
final class McpUsage extends Command
{
    protected $signature = 'mcp:usage';

    protected $description = 'Summarize the last 24 hours of MCP audit evidence without user or request details';

    public function handle(): int
    {
        $end = now()->startOfSecond();
        $start = $end->copy()->subHours(24);
        $names = array_map(static fn ($tool) => $tool->name(), StaffReadProduct::tools());
        $refusals = $tools = [];
        $events = DB::table('security_audit_events')->where('event_type', 'mcp.call')
            ->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end)
            ->select(['id', 'outcome', 'metadata'])->lazyById();
        foreach ($events as $event) {
            $meta = json_decode((string) $event->metadata, true) ?: [];
            $reason = $meta['reason_code'] ?? null;
            // The gate can also reject discovery. These are not executed tools.
            if ($event->outcome === 'denied') {
                $key = in_array($reason, ['not_allowed', 'no_campus'], true) ? $reason : 'other';
                $refusals[$key] = ($refusals[$key] ?? 0) + 1;
                continue;
            }
            $name = in_array($meta['tool'] ?? null, $names, true) ? $meta['tool'] : 'other';
            $tools[$name] ??= [
                'attempts' => 0, 'successes' => 0, 'invalid_input' => 0, 'read_failed' => 0, 'other_failures' => 0,
                'timed' => 0, 'duration_ms' => 0, 'max_ms' => null, 'result_bytes' => 0,
            ];
            $tools[$name]['attempts']++;
            $status = $event->outcome === 'success' ? 'successes'
                : (in_array($reason, ['invalid_input', 'read_failed'], true) ? $reason : 'other_failures');
            $tools[$name][$status]++;
            $ms = $meta['duration_ms'] ?? null;
            if (is_int($ms) && $ms >= 0) {
                $tools[$name]['timed']++;
                $tools[$name]['duration_ms'] += $ms;
                $tools[$name]['max_ms'] = max($ms, $tools[$name]['max_ms'] ?? 0);
            }
            $bytes = $meta['result_bytes'] ?? null;
            if (is_int($bytes) && $bytes >= 0) {
                $tools[$name]['result_bytes'] += $bytes;
            }
        }
        foreach ($tools as $name => $counts) {
            $tools[$name]['mean_ms'] = $counts['timed'] ? round($counts['duration_ms'] / $counts['timed'], 2) : null;
            unset($tools[$name]['duration_ms']);
        }

        $this->line(json_encode([
            'since' => $start->toIso8601String(), 'before' => $end->toIso8601String(),
            'gate_refusals' => (object) $refusals, 'tools' => (object) $tools,
            'verified_tasks' => null, 'model_tokens' => null, 'model_cost' => null,
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
