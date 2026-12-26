<?php

namespace App\Services\Line;

use App\Helpers\FeatureFlag;
use App\Models\Campus;
use App\Models\LineParentMessage;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentLineBinding;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * #6440 step 4: the parent messages a director still has to answer, and the one way a reply leaves. Nothing here runs by
 * itself: reply() is called only by the director's 送出 button and sends exactly the text on that screen, once, to the
 * account that asked. Off with the campus switch of step 1.
 */
final class ParentMessageInbox
{
    private const PAGE = 10;
    private const UNSURE = '正在傳送，或不確定家長有沒有收到。這裡不會再傳，請到 LINE 官方帳號看。';

    public function __construct(
        private readonly ParentReplyDraft $drafts,
        private readonly ParentMessageLog $messages,
        private readonly ParentLinePush $parents,
        private readonly LinePush $line,
    ) {}

    public function enabled(int $campusId): bool
    {
        // The code is deployed before the columns are added.
        return FeatureFlag::enabled(ParentMessageLog::FLAG, $campusId) && Schema::hasColumn('line_parent_messages', 'handled_at');
    }

    /** @return array{total: int, items: list<array<string, mixed>>} the longest-waiting first */
    public function open(int $campusId): array
    {
        $waiting = LineParentMessage::query()->where('campus_id', $campusId)->whereNull('erased_at')
            ->where(fn ($open) => $open->whereNull('handled_at')->orWhere('handled_as', LineParentMessage::SENDING))
            ->where('sent_at', '>=', now()->subDays(ParentMessageLog::RETENTION_DAYS));
        $total = $waiting->count();
        $rows = $waiting->orderBy('sent_at')->orderBy('id')->limit(self::PAGE)->get();
        $names = Student::query()->where('CampusID', $campusId)->whereIn('id', $rows->flatMap(fn (LineParentMessage $row): array => $row->student_ids ?? []))->pluck('name', 'id');

        $items = [];
        foreach ($rows as $row) {
            $unsure = $row->handled_as === LineParentMessage::SENDING;
            $bound = $this->messages->stillBound($row); // before the draft: a child unlinked in between makes 送出 refuse
            $draft = ($unsure ? ['text' => null, 'reason' => self::UNSURE] : []) + $this->drafts->for($row);
            $items[] = [
                'id' => $row->id, 'bound' => $bound,
                'sent_at' => $row->sent_at->toIso8601String(),
                'body' => $row->body,
                'students' => array_values(array_filter(array_map(fn (int $id): ?string => $names[$id] ?? null, $draft['student_ids']))),
                'draft' => $draft['text'],
                'reason' => $draft['reason'],
                'can_reply' => !$unsure && $this->recipient($row) !== null,
            ];
        }

        return ['total' => $total, 'items' => $items];
    }

    /** @param list<int> $bound the children on the screen 送出 was pressed on; $shown the draft on it, null when there was none */
    public function reply(LineParentMessage $message, string $text, ?string $shown, array $bound, int $actorId): void
    {
        // Held in the database before anything leaves. Handed back only when LINE surely did not take it: a timeout, a 5xx
        // or a crash leaves it SENDING, and nothing here ever sends that one again.
        $this->take($message, LineParentMessage::SENDING, $actorId);
        $unsent = true;
        try {
            $draft = $this->drafts->for($message)['text'];
            $binding = $this->recipient($message->refresh());
            $token = (string) Campus::query()->whereKey($message->campus_id)->value('messaging_channel_token');
            if ($binding === null || $token === '') {
                throw new HttpException(422, '這裡傳不到這位家長，請到 LINE 官方帳號回覆。');
            }
            if ($draft !== $shown || $this->messages->stillBound($message) !== $bound) {
                throw new HttpException(409, '資料剛剛有變動，沒有傳送。請看更新後的內容再按一次。');
            }
            $unsent = false;
            $status = $this->push($message, $binding, $token, $text, $actorId);
            $unsent = $status >= 400 && $status < 500 && $status !== 408;
            if ($status < 200 || $status >= 300) {
                throw new HttpException(502, $unsent ? '傳送失敗，LINE 沒有收到。請稍後再試，或到 LINE 官方帳號回覆。' : self::UNSURE);
            }
        } catch (\Throwable $e) {
            if ($unsent) {
                LineParentMessage::query()->whereKey($message->id)->where('handled_as', LineParentMessage::SENDING)->update(['handled_at' => null, 'handled_by' => null, 'handled_as' => null]);
            }
            throw $e;
        }
        LineParentMessage::query()->whereKey($message->id)->update(['handled_as' => $draft === null ? LineParentMessage::TYPED : ($draft === $text ? LineParentMessage::SENT : LineParentMessage::EDITED)]);
        // Taken back by the parent, or the student deleted, while it was on its way: keep no text.
        LineParentMessage::query()->whereKey($message->id)->whereNull('erased_at')->update(['reply_body' => $text]);
    }

    /** Answered some other way, or needs no answer. */
    public function close(LineParentMessage $message, int $actorId): void
    {
        $this->take($message, LineParentMessage::CLOSED, $actorId);
    }

    /** @return int LINE's HTTP status, 0 when it never answered */
    private function push(LineParentMessage $message, StudentLineBinding $binding, string $token, string $text, int $actorId): int
    {
        $status = 0; // until LINE answers
        $send = function (StudentLineBinding $to) use ($token, $text, &$status): bool {
            try {
                $status = $this->line->send($token, (string) $to->getAttribute('line_user_id'), [['type' => 'text', 'text' => $text]], 15)->status();
            } catch (\Throwable) {}

            return $status >= 200 && $status < 300;
        };
        $sent = $this->parents->deliver(collect([$binding]), (int) $binding->getAttribute('student_id'), $message->campus_id, 'parent_message_reply', $send);
        // Who pressed it, never what was said.
        SecurityAuditEvent::append('parent_message.manual_reply', $sent > 0 ? 'success' : 'failure', [
            'campus_id' => $message->campus_id, 'subject_type' => 'line_parent_message', 'subject_id' => $message->id,
            'actor_type' => 'user', 'actor_id' => $actorId,
        ], ['row_count' => $sent, 'reason_code' => $status === 0 ? 'no_answer' : 'answered']);

        return $status;
    }

    /** One conditional update decides who gets it: 送出 and 不用回 can never both have the same message. */
    private function take(LineParentMessage $message, string $as, int $actorId): void
    {
        $taken = LineParentMessage::query()->whereKey($message->id)->whereNull('erased_at')->where('sent_at', '>=', now()->subDays(ParentMessageLog::RETENTION_DAYS))
            // A send whose outcome stayed unknown can be put away, once it is surely no longer on its way.
            ->where(fn ($free) => $free->whereNull('handled_at')->when($as === LineParentMessage::CLOSED,
                fn ($q) => $q->orWhere(fn ($old) => $old->where('handled_as', LineParentMessage::SENDING)->where('handled_at', '<', now()->subMinutes(5)))))
            ->update(['handled_at' => now(), 'handled_by' => $actorId, 'handled_as' => $as]);
        $message->refresh();
        if ($taken !== 1) {
            throw new HttpException(409, match (true) {
                $message->erased_at !== null => '家長已經收回這則訊息。',
                $message->handled_as === LineParentMessage::SENDING => self::UNSURE,
                $message->handled_at !== null => '這則已經處理過了。',
                default => '這則訊息已經超過 90 天，不能再處理。',
            });
        }
    }

    /** Only the account that wrote it, and only while it is still bound to one of those children at this campus. */
    private function recipient(LineParentMessage $message): ?StudentLineBinding
    {
        return $message->line_user_id === null ? null : StudentLineBinding::query()->verified()->where('campus_id', $message->campus_id)->where('line_user_id', $message->line_user_id)
            ->whereIn('student_id', $this->messages->stillBound($message))->orderBy('student_id')->orderBy('id')->first();
    }
}
