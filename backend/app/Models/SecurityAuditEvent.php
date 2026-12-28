<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Append-only, PII-minimized security evidence.
 *
 * Callers must pass identifiers through ref(); raw names, phones, LINE IDs,
 * tokens, and message bodies are intentionally not accepted as metadata.
 */
final class SecurityAuditEvent
{
    private const RETENTION_DAYS = 180;

    private const SAFE_METADATA_KEYS = [
        'allowed', 'attempt_count', 'binding_verified', 'campus_count',
        'campus_scope', 'column_count', 'delivery_status', 'export_format',
        'http_status', 'method', 'new_remaining_sessions', 'new_session_count',
        'new_charge', 'new_type', 'notification_type', 'old_remaining_sessions',
        'old_session_count', 'old_charge', 'old_type', 'outcome', 'provider_status',
        'reason_code', 'row_count', 'source', 'student_count', 'was_paused', 'prev_end',
        'verification_method',
        // Refund (#4843): money amounts only, never names.
        'amount', 'refundable', 'paid',
        'transferred_session_count', 'recovered_session_count', 'reason_hash',
        'acting_as', 'capability_campus_count', 'outstanding_amount',
        // Admin password change: how many of the target's sessions were ended (a count, never token values).
        'revoked_session_count',
        // Triage token access log: route name + HMAC refs only (never raw IDs/IPs).
        'route', 'client_ip_ref', 'attachment_ref', 'bug_report_ref',
        // AI connector (#6223): tool name, argument NAMES only (never values), size of the answer, OAuth client id.
        'tool', 'arg_keys', 'result_bytes', 'client_id', 'duration_ms',
        // School merge (#517): school spellings are not personal data; restore_payload is
        // {"s":{old_school:[student_id,...]},"p":{old_school:[period_id,...]}} so a merge can be undone.
        'canonical_name', 'restore_payload',
        // POP billing-period re-key (in-app #514): request id, YYYY-MM periods and a count; no names.
        'pop_operation_id', 'period_from', 'period_to', 'report_count',
        // Contract start-date correction (#6627): the two dates, so the earlier value can be put back,
        // and a sha256 of the state it checked, so an undo can tell that nothing changed since.
        'previous_start_date', 'new_start_date', 'state_hash',
        // Contract / sibling transfer (#6738): subject and teacher record ids before and after, no names.
        'subject_before', 'subject_after', 'teacher_before', 'teacher_after',
    ];

    /** Keys whose string value may exceed the usual 120-char cap (bounded; callers must check). */
    public const LONG_METADATA = ['restore_payload' => 60000];

    public static function ref(string $kind, int|string|null $value): ?string
    {
        if ($value === null || (string) $value === '') {
            return null;
        }

        $key = (string) (config('app.key') ?: 'alltrue-audit-key-not-configured');
        return hash_hmac('sha256', "alltrue-security-audit-v1|{$kind}|{$value}", $key);
    }

    /** @return array<string, bool|int|string> */
    public static function metadata(array $values): array
    {
        $safe = [];
        foreach ($values as $key => $value) {
            if (!in_array($key, self::SAFE_METADATA_KEYS, true) || !is_scalar($value)) {
                continue;
            }
            if ($key === 'duration_ms' && (!is_int($value) || $value < 0)) {
                continue;
            }
            if (is_string($value)) {
                $value = substr(preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?: '', 0, self::LONG_METADATA[$key] ?? 120);
            }
            $safe[$key] = $value;
        }
        return $safe;
    }

    /**
     * #2908: authenticated-request context (null values when the multi-role flag is off).
     *
     * @return array{acting_as: ?string, capability_campus_count: ?int}|array{}
     */
    private static function requestContext(): array
    {
        $attrs = app()->bound('request') ? request()->attributes : null;
        if (!$attrs || !$attrs->has('auth_user')) {
            return [];
        }
        $byCap = $attrs->get('auth_capability_campus_ids');

        return [
            'acting_as' => $attrs->get('auth_acting_as'),
            'capability_campus_count' => is_array($byCap) ? count(array_unique(array_merge(...array_values($byCap) ?: [[]]))) : null,
        ];
    }

    public static function append(
        string $eventType,
        string $outcome,
        array $context = [],
        array $metadata = [],
        bool $required = false
    ): void {
        try {
            $correlationId = (string) ($context['correlation_id'] ?? '');
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $correlationId)) {
                $correlationId = (string) \Illuminate\Support\Str::uuid();
            }

            DB::table('security_audit_events')->insert([
                'event_type' => substr($eventType, 0, 96),
                'correlation_id' => $correlationId,
                'occurred_at' => now(),
                'campus_id' => isset($context['campus_id']) ? (int) $context['campus_id'] : null,
                'actor_ref' => self::ref((string) ($context['actor_type'] ?? 'actor'), $context['actor_id'] ?? null),
                'subject_ref' => self::ref((string) ($context['subject_type'] ?? 'subject'), $context['subject_id'] ?? null),
                'binding_ref' => self::ref('binding', $context['binding_id'] ?? null),
                'outcome' => substr($outcome, 0, 32),
                'metadata' => json_encode(array_merge(self::metadata($metadata), self::requestContext()), JSON_THROW_ON_ERROR),
                'retention_until' => now()->addDays((int) config('audit.retention_days', self::RETENTION_DAYS)),
            ]);
        } catch (Throwable $e) {
            if ($required) {
                throw $e;
            }
            // Evidence must never turn a safe auth/notification action into a 500.
            Log::warning('security_audit.append_failed', ['error_class' => $e::class]);
        }
    }
}
