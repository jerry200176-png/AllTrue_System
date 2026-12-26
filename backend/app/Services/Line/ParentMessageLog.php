<?php

namespace App\Services\Line;

use App\Helpers\FeatureFlag;
use App\Models\LineParentMessage;
use App\Services\ParentBinding\ParentGuardianAccessService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * #6440 step 1: keeps what a parent wrote to the campus LINE account. It never replies.
 * Off for every campus unless FEATURE_LINE_PARENT_MESSAGES_CAMPUS_{id} is on. privacy:prune-logs deletes every row
 * after RETENTION_DAYS; a message the parent takes back in LINE is emptied at once, switch on or off.
 */
final class ParentMessageLog
{
    public const FLAG = 'line_parent_messages';

    public const RETENTION_DAYS = 90;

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
        $messageId = (string) ($event['message']['id'] ?? '');
        if ($messageId === '') {
            Log::warning('line.parent_message.no_message_id', ['campus_id' => $campusId]);

            return;
        }
        $sentAt = $this->eventTime($event);
        // A late redelivery must not bring back what the retention rule has already deleted.
        if ($sentAt->lt(now()->subDays(self::RETENTION_DAYS))) {
            return;
        }

        try {
            $lineUserId = (string) $event['source']['userId'];
            // studentsForLineUser() can return children of other campuses; this channel may only know its own.
            $studentIds = $this->access->studentsForLineUser($lineUserId)
                ->filter(fn ($s) => (int) $s->CampusID === $campusId)
                ->map(fn ($s) => (int) $s->id)->sort()->values()->all();

            // The unique key makes a redelivery a no-op, and so does the empty row left by an unsend or a deleted student.
            LineParentMessage::query()->createOrFirst(
                ['campus_id' => $campusId, 'message_id' => $messageId],
                [
                    'line_user_id' => $lineUserId,
                    'student_ids' => $studentIds,
                    'body' => self::mask($body),
                    'sent_at' => $sentAt,
                ],
            );
        } catch (\Throwable $e) {
            // The class only: a query error's message contains what the parent wrote.
            Log::error('line.parent_message.store_failed', ['campus_id' => $campusId, 'error_class' => $e::class]);
        }
    }

    /**
     * The parent took a message back: empty the row and keep only its id, so a late delivery cannot restore the text.
     *
     * @param array<string,mixed> $event a signature-checked LINE unsend event
     */
    public function forget(array $event, int $campusId): void
    {
        $messageId = (string) ($event['unsend']['messageId'] ?? '');
        if ($messageId === '' || ($event['source']['type'] ?? '') !== 'user') {
            return;
        }
        $key = ['campus_id' => $campusId, 'message_id' => $messageId];
        $empty = self::erased();

        try {
            // The unsend can arrive before the message. With the switch off nothing new is written, but a kept row is still emptied.
            if (FeatureFlag::enabled(self::FLAG, $campusId)) {
                LineParentMessage::query()->createOrFirst($key, $empty + ['sent_at' => $this->eventTime($event)]);
            }
            LineParentMessage::query()->where($key)->whereNull('erased_at')->update($empty);
        } catch (\Throwable $e) {
            Log::error('line.parent_message.unsend_failed', ['campus_id' => $campusId, 'error_class' => $e::class]);
        }
    }

    /**
     * What is left of a message that must go before its 90 days are over: the row and LINE's message id, so a
     * redelivery cannot bring the text back. The nightly delete removes the row itself.
     *
     * @return array<string,mixed>
     */
    public static function erased(): array
    {
        return ['line_user_id' => null, 'student_ids' => null, 'body' => null, 'erased_at' => now()];
    }

    /** E-mail addresses, phone and other long numbers, and 16-character binding codes; half or full width. */
    public static function mask(string $text): string
    {
        $digit = '[0-9０-９]';
        $gap = '[\s\-－–—().（）]{0,2}';

        // On a regex failure keep nothing rather than the unmasked text.
        return (string) preg_replace(
            [
                '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+/u',
                '/(?<![A-Za-z0-9])[A-Za-z0-9]{16}(?![A-Za-z0-9])/u',
                "/(?:[+＋]{$digit}{1,3}|(?<!{$digit})(?<!{$digit}[\/／])[（(]?[0０])(?:{$gap}{$digit}){8,10}(?!{$digit})/u", // phone, not the 03 of 1/03
                "/{$digit}{6,}/u", // one-time codes, ID and account numbers
            ],
            ['〔信箱〕', '〔代碼〕', '〔號碼〕', '〔號碼〕'],
            $text,
        );
    }

    /** @param array<string,mixed> $event */
    private function eventTime(array $event): Carbon
    {
        return is_numeric($event['timestamp'] ?? null)
            ? Carbon::createFromTimestampMs((int) $event['timestamp'])->setTimezone((string) config('app.timezone'))
            : now();
    }
}
