<?php

namespace App\Services\Line;

use App\Helpers\FeatureFlag;
use App\Models\LineParentMessage;
use App\Models\Student;
use App\Models\StudentLineBinding;
use App\Services\ParentBinding\ParentGuardianAccessService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * #6440 step 1: keeps what a parent wrote to the campus LINE account. It never replies.
 * Off for every campus unless FEATURE_LINE_PARENT_MESSAGES_CAMPUS_{id} is on, and the switch does nothing while
 * privacy:prune-logs is not scheduled: that command deletes every row after RETENTION_DAYS; a message the parent takes back in LINE is emptied at once, switch on or off.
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
        if (($event['source']['type'] ?? '') !== 'user' || !$this->capturing($campusId)) {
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
            $studentIds = $this->studentIdsHere($lineUserId, $campusId);
            $row = [
                // Not bound here: the masked text only, nothing that points to a person.
                'line_user_id' => $studentIds === [] ? null : $lineUserId,
                'student_ids' => $studentIds,
                'body' => self::mask($studentIds === [] ? $this->withoutStudentNames($body, $campusId) : $body),
            ];

            DB::transaction(function () use ($lineUserId, $campusId, $messageId, $studentIds, $row, $sentAt): void {
                if ($studentIds !== []) {
                    // Deleting a student takes this lock first, so it either waits and then empties this row, or it is
                    // already done and the second look sees that. Then only the message id is kept.
                    Student::query()->whereIn('id', $studentIds)->orderBy('id')->lockForUpdate()->get(['id']);
                    if (array_diff($studentIds, $this->studentIdsHere($lineUserId, $campusId)) !== []) {
                        $row = self::erased();
                    }
                }
                LineParentMessage::query()->create($row + ['campus_id' => $campusId, 'message_id' => $messageId, 'sent_at' => $sentAt]);
            });
        } catch (UniqueConstraintViolationException) {
            // A redelivery, or the empty row left by an unsend or a deleted student: what is there stays.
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

        try {
            if (!Schema::hasTable('line_parent_messages')) {
                return;
            }
            $empty = self::erased();
            // The unsend can arrive before the message, and the switch can be turned on in between: keep the id either way.
            LineParentMessage::query()->createOrFirst($key, $empty + ['sent_at' => $this->eventTime($event)]);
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
        return ['line_user_id' => null, 'student_ids' => null, 'body' => null, 'erased_at' => now()]
            // The code is deployed before the column is added (#6440 step 4).
            + (Schema::hasColumn('line_parent_messages', 'reply_body') ? ['reply_body' => null] : []);
    }

    /** @return list<int> the children the message was about that its writer may still ask about: bindings are read again */
    public function stillBound(LineParentMessage $message): array
    {
        if ($message->line_user_id === null) {
            return [];
        }
        $allowed = array_intersect($message->student_ids ?? [], $this->studentIdsHere($message->line_user_id, $message->campus_id));

        return StudentLineBinding::query()->verified()->whereIn('student_id', $allowed)
            ->where('campus_id', $message->campus_id)->where('line_user_id', $message->line_user_id)
            ->whereHas('student', fn ($query) => $query->where('CampusID', $message->campus_id)->where('enable', 1))
            ->orderBy('student_id')->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return list<int> the children the message was about that its writer may still ask about: bindings are read again */
    public function stillBound(LineParentMessage $message): array
    {
        if ($message->line_user_id === null) {
            return [];
        }
        $allowed = array_intersect($message->student_ids ?? [], $this->studentIdsHere($message->line_user_id, $message->campus_id));

        return StudentLineBinding::query()->verified()->whereIn('student_id', $allowed)
            ->where('campus_id', $message->campus_id)->where('line_user_id', $message->line_user_id)
            ->whereHas('student', fn ($query) => $query->where('CampusID', $message->campus_id)->where('enable', 1))
            ->orderBy('student_id')->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * studentsForLineUser() can return children of other campuses; this channel may only know its own.
     *
     * @return list<int>
     */
    private function studentIdsHere(string $lineUserId, int $campusId): array
    {
        return $this->access->studentsForLineUser($lineUserId)
            ->filter(fn ($s) => (int) $s->CampusID === $campusId)
            ->map(fn ($s) => (int) $s->id)->sort()->values()->all();
    }

    /** The campus switch, and only when the table is there (code is deployed before it migrates) and will be purged. */
    private function capturing(int $campusId): bool
    {
        if (!FeatureFlag::enabled(self::FLAG, $campusId)) {
            return false;
        }
        try {
            if (Schema::hasTable('line_parent_messages') && $this->purgeIsScheduled()) {
                return true;
            }
            Log::error('line.parent_message.switch_refused', ['campus_id' => $campusId]);
        } catch (\Throwable $e) {
            Log::error('line.parent_message.switch_refused', ['campus_id' => $campusId, 'error_class' => $e::class]);
        }

        return false;
    }

    /** Asks the console kernel's real schedule; a constant or a config value could disagree with what cron runs. */
    private function purgeIsScheduled(): bool
    {
        foreach (app(Kernel::class)->resolveConsoleSchedule()->events() as $event) {
            if (str_contains((string) $event->command, 'privacy:prune-logs') && $event->runsInEnvironment(app()->environment())) {
                return true;
            }
        }

        return false;
    }

    /** Compared in PHP: a 4-byte emoji in the text makes MySQL refuse the comparison with the name column (#5572). */
    private function withoutStudentNames(string $text, int $campusId): string
    {
        $names = Student::query()->where('CampusID', $campusId)->pluck('name')
            ->map(fn ($name) => trim((string) $name))
            ->filter(fn (string $name) => mb_strlen($name) >= 2)
            ->sortByDesc(fn (string $name) => mb_strlen($name))->values()->all();

        return str_ireplace($names, '〔姓名〕', $text);
    }

    /** E-mail addresses, phone and other long numbers, one-time and 16-character binding codes; half or full width. */
    public static function mask(string $text): string
    {
        $digit = '[0-9０-９]';
        $gap = '[\s\-－–—().（）]{0,2}';
        $clock = '(?:[01０１][0-9０-９]|[2２][0-3０-３])[0-5０-５][0-9０-９]'; // 0900-1030 is a time, 2345-6789 a phone

        // On a regex failure keep nothing rather than the unmasked text.
        return (string) preg_replace(
            [
                '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+/u',
                '/(?<![A-Za-z0-9])[A-Za-z0-9]{16}(?![A-Za-z0-9])/u',
                "/(?:[+＋]{$digit}{1,3}|(?<!{$digit})(?<!{$digit}[\/／])[（(]?[0０])(?:{$gap}{$digit}){8,10}(?!{$digit})/u", // phone, not the 03 of 1/03
                "/(?:驗證碼|認證碼|確認碼|密碼|otp|code)[^0-9０-９a-z]{0,6}\K{$digit}(?:{$gap}{$digit}){3,}/iu", // also 4 or 5 digits
                "/{$digit}{6,}/u", // one-time codes, ID and account numbers
                "/(?<!{$digit})(?!{$clock}[\-－–—]{$clock}){$digit}{4}[\-－–—]{$digit}{4}(?!{$digit})/u", // phone without area code
                "/(?<!{$digit}){$digit}{3}[\s\-－–—]{$digit}{3}(?!{$digit})/u", // a code written 482 913
                "/\A{$digit}{4,5}\z/u", // nothing but a short code
            ],
            ['〔信箱〕', '〔代碼〕', '〔號碼〕', '〔號碼〕', '〔號碼〕', '〔號碼〕', '〔號碼〕', '〔號碼〕'],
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
