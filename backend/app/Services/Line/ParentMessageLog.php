<?php

namespace App\Services\Line;

use App\Helpers\FeatureFlag;
use App\Models\LineParentMessage;
use App\Services\ParentBinding\ParentGuardianAccessService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * #6440 step 1: keeps what a parent wrote to the campus LINE account. It never replies.
 * Off for every campus unless FEATURE_LINE_PARENT_MESSAGES_CAMPUS_{id} is on.
 */
final class ParentMessageLog
{
    public const FLAG = 'line_parent_messages';

    public function __construct(private readonly ParentGuardianAccessService $access) {}

    /** @param array<string,mixed> $event a signature-checked LINE message event */
    public function record(array $event, int $campusId): void
    {
        // Only the one-to-one chat: a group (for example the teachers' group) is not a parent writing to the campus.
        if (!FeatureFlag::enabled(self::FLAG, $campusId) || ($event['source']['type'] ?? '') !== 'user') {
            return;
        }
        $body = ($event['message']['type'] ?? '') === 'text' ? trim((string) ($event['message']['text'] ?? '')) : '';
        // Binding commands are answered by the webhook and carry a phone number or a one-time code: never keep them.
        if ($body === '' || str_starts_with($body, '綁定')) {
            return;
        }

        try {
            $eventId = (string) ($event['webhookEventId'] ?? $event['message']['id'] ?? '');
            if ($eventId === '') {
                Log::warning('line.parent_message.no_event_id', ['campus_id' => $campusId]);

                return;
            }
            $lineUserId = (string) $event['source']['userId'];
            // studentsForLineUser() can return children of other campuses; this channel may only know its own.
            $studentIds = $this->access->studentsForLineUser($lineUserId)
                ->filter(fn ($s) => (int) $s->CampusID === $campusId)
                ->map(fn ($s) => (int) $s->id)->sort()->values()->all();
            $sentAt = is_numeric($event['timestamp'] ?? null)
                ? Carbon::createFromTimestampMs((int) $event['timestamp'])->setTimezone((string) config('app.timezone'))
                : now();

            // The unique key (campus_id, event_id) makes LINE's redelivery a no-op, also when two arrive together.
            LineParentMessage::query()->createOrFirst(
                ['campus_id' => $campusId, 'event_id' => $eventId],
                [
                    'line_user_id' => $lineUserId,
                    'student_ids' => $studentIds,
                    'body' => $body,
                    'sent_at' => $sentAt,
                ],
            );
        } catch (\Throwable $e) {
            // The class only: a query error's message contains what the parent wrote.
            Log::error('line.parent_message.store_failed', ['campus_id' => $campusId, 'error_class' => $e::class]);
        }
    }
}
