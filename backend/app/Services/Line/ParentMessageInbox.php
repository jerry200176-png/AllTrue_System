<?php

namespace App\Services\Line;

use App\Helpers\FeatureFlag;
use App\Models\Campus;
use App\Models\LineParentMessage;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentLineBinding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * #6440 step 4: the parent messages a director still has to answer, and the one way a reply leaves. Nothing here runs by
 * itself: reply() is called only by the director's 送出 button and sends exactly the text on that screen, once, to the
 * account that asked. Off with the campus switch of step 1.
 */
final class ParentMessageInbox
{
    private const BUSY = [LineParentMessage::PREPARING, LineParentMessage::SENDING];
    private const PAGE = 10;
    private const UNSURE = '正在傳送，或不確定家長有沒有收到。這裡不會再傳，請到 LINE 官方帳號看。';

    public function __construct(
        private readonly ParentReplyDraft $drafts,
        private readonly ParentMessageLog $messages,
        private readonly ParentLinePush $parents,
        private readonly LinePush $line,
        private readonly ParentReplyDispatch $dispatch,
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
            ->where(fn ($open) => $open->whereNull('handled_at')->orWhereIn('handled_as', self::BUSY))
            ->where('sent_at', '>=', now()->subDays(ParentMessageLog::RETENTION_DAYS));
        $total = $waiting->count();
        $rows = $waiting->orderBy('sent_at')->orderBy('id')->limit(self::PAGE)->get();
        $names = Student::query()->where('CampusID', $campusId)->whereIn('id', $rows->flatMap(fn (LineParentMessage $row): array => $row->student_ids ?? []))->pluck('name', 'id');

        $items = [];
        foreach ($rows as $row) {
            $unsure = in_array($row->handled_as, self::BUSY, true);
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
        // The dispatch claim must commit before HTTP. A future caller must not
        // wrap this synchronous operation in an outer transaction it can roll back.
        $ready = false;
        DB::afterCommit(static function () use (&$ready): void { $ready = true; });
        if (!$ready) {
            throw new \LogicException('Parent replies must start outside a transaction.');
        }
        $this->take($message, LineParentMessage::PREPARING, $actorId);
        $started = false;
        $rejected = false;
        try {
            $draft = $this->drafts->for($message)['text'];
            $binding = $this->recipient($message);
            if ($binding === null || !Campus::query()->whereKey($message->campus_id)->value('messaging_channel_token')) {
                throw new HttpException(422, '這裡傳不到這位家長，請到 LINE 官方帳號回覆。');
            }
            if ($draft !== $shown || $this->messages->stillBound($message) !== $bound) {
                throw new HttpException(409, '資料剛剛有變動，沒有傳送。請看更新後的內容再按一次。');
            }
            $status = $this->push($message, $binding, $bound, $shown, $text, $actorId, $started);
            $rejected = $status >= 400 && $status < 500 && $status !== 408;
            if ($status < 200 || $status >= 300) {
                throw new HttpException(502, $rejected ? '傳送失敗，LINE 沒有收到。請稍後再試，或到 LINE 官方帳號回覆。' : self::UNSURE);
            }
        } catch (\Throwable $e) {
            // A timeout, a crash or a 5xx after dispatch is never safe to retry.
            if (!$started || $rejected) {
                ParentReplyDispatch::own($message, $started ? LineParentMessage::SENDING : LineParentMessage::PREPARING)
                    ->update(['handled_at' => null, 'handled_by' => null, 'handled_as' => null]);
            }
            throw $e;
        }
        $result = ['handled_as' => $draft === null ? LineParentMessage::TYPED : ($draft === $text ? LineParentMessage::SENT : LineParentMessage::EDITED)];
        // No unconditional write after the HTTP call. A close wins and an erased question stays empty.
        if (!ParentReplyDispatch::own($message, LineParentMessage::SENDING)->whereNull('erased_at')->update($result + ['reply_body' => $text])) {
            ParentReplyDispatch::own($message, LineParentMessage::SENDING)->whereNotNull('erased_at')->update($result);
        }
    }

    /** Answered some other way, or needs no answer. */
    public function close(LineParentMessage $message, int $actorId): void
    {
        $this->take($message, LineParentMessage::CLOSED, $actorId);
    }

    /**
     * @param list<int> $bound
     * @return int LINE's HTTP status, 0 when it never answered
     */
    private function push(LineParentMessage $message, StudentLineBinding $binding, array $bound, ?string $shown, string $text, int $actorId, bool &$started): int
    {
        $status = 0;
        $send = function (StudentLineBinding $to) use ($message, $bound, $shown, $text, &$status, &$started): bool {
            $token = $this->dispatch->begin($message, $to, $bound, $shown);
            $started = true;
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
        $stamp = ['handled_at' => now()->startOfSecond(), 'handled_by' => $actorId, 'handled_as' => $as];
        $taken = LineParentMessage::query()->whereKey($message->id)->where('campus_id', $message->campus_id)
            ->where('message_id', $message->message_id)->whereNull('erased_at')->where('sent_at', '>=', now()->subDays(ParentMessageLog::RETENTION_DAYS))
            // A send whose outcome stayed unknown can be put away, once it is surely no longer on its way.
            ->where(fn ($free) => $free->whereNull('handled_at')->when($as === LineParentMessage::CLOSED,
                fn ($q) => $q->orWhere(fn ($old) => $old->whereIn('handled_as', self::BUSY)->where('handled_at', '<', now()->subMinutes(5)))))
            ->update($stamp);
        if ($taken !== 1) {
            $message->refresh();
            throw new HttpException(409, match (true) {
                $message->erased_at !== null => '家長已經收回這則訊息。',
                in_array($message->handled_as, self::BUSY, true) => self::UNSURE,
                $message->handled_at !== null => '這則已經處理過了。',
                default => '這則訊息已經超過 90 天，不能再處理。',
            });
        }
        $message->forceFill($stamp);
    }

    /** Only the account that wrote it, and only while it is still bound to one of those children at this campus. */
    private function recipient(LineParentMessage $message): ?StudentLineBinding
    {
        return $message->line_user_id === null ? null : StudentLineBinding::query()->verified()->where('campus_id', $message->campus_id)->where('line_user_id', $message->line_user_id)
            ->whereIn('student_id', $this->messages->stillBound($message))->orderBy('student_id')->orderBy('id')->first();
    }
}
