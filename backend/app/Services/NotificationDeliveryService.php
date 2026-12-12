<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * #6224: append-only log of who was told about a workflow and how. v1 has only the no-op channel
 * (nothing leaves the system); v2 adds LINE behind the same record() call. Confirmation stays on the workflow.
 */
class NotificationDeliveryService
{
    public const CHANNEL_NONE = 'none';

    public function record(int $workflowId, string $recipientType, int $recipientId, string $channel = self::CHANNEL_NONE): void
    {
        $now = now();
        DB::table('notification_deliveries')->insert([
            'workflow_id' => $workflowId,
            'recipient_type' => $recipientType,
            'recipient_id' => $recipientId,
            'channel' => $channel,
            'sent_at' => $channel === self::CHANNEL_NONE ? null : $now,
            'provider_status' => $channel === self::CHANNEL_NONE ? 'noop' : null,
            'error' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
