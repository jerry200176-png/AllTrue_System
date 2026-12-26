<?php

namespace App\Services\Line;

use App\Helpers\FeatureFlag;
use App\Models\Campus;
use App\Models\LineParentMessage;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentLineBinding;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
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
        $waiting = LineParentMessage::query()->where('campus_id', $campusId)->whereNull('handled_at')->whereNull('erased_at')
            ->where('sent_at', '>=', now()->subDays(ParentMessageLog::RETENTION_DAYS));
        $total = $waiting->count();
        $rows = $waiting->orderBy('sent_at')->orderBy('id')->limit(self::PAGE)->get();
        $names = Student::query()->where('CampusID', $campusId)
            ->whereIn('id', $rows->flatMap(fn (LineParentMessage $row): array => $row->student_ids ?? [])->unique()->all())->pluck('name', 'id');

        $items = [];
        foreach ($rows as $row) {
            $draft = $this->drafts->for($row);
            $items[] = [
                'id' => $row->id,
                'sent_at' => $row->sent_at->toIso8601String(),
                'body' => $row->body,
                'students' => array_values(array_filter(array_map(fn (int $id): ?string => $names[$id] ?? null, $draft['student_ids']))),
                'draft' => $draft['text'],
                'reason' => $draft['reason'],
                'can_reply' => $this->recipient($row) !== null,
            ];
        }

        return ['total' => $total, 'items' => $items];
    }

    /**
     * @param string $text what the director read and pressed 送出 on
     * @param string|null $shown the draft that was on the screen, null when there was none
     */
    public function reply(LineParentMessage $message, string $text, ?string $shown, int $actorId): void
    {
        // Two directors, a double tap or a lost answer: one reply. Released only when LINE surely did not take it.
        $key = "parent_message_reply:{$message->id}";
        if (!Cache::add($key, 1, now()->addMinutes(10))) {
            throw new HttpException(409, '這則正在傳送或剛傳過，10 分鐘內不會重複傳。');
        }
        try {
            $this->assertOpen($message->refresh());
            $binding = $this->recipient($message);
            $token = (string) Campus::query()->whereKey($message->campus_id)->value('messaging_channel_token');
            if ($binding === null || $token === '') {
                throw new HttpException(422, '這裡傳不到這位家長，請到 LINE 官方帳號回覆。');
            }
            $draft = $this->drafts->for($message)['text'];
            if ($draft !== $shown) {
                throw new HttpException(409, '資料剛剛有變動，沒有傳送。請看更新後的內容再按一次。');
            }
            $this->push($message, $binding, $token, $text, $actorId);
        } catch (ConnectionException) {
            // It may have arrived: the key stays, so nobody sends it again within ten minutes.
            throw new HttpException(502, '不確定家長有沒有收到。請先到 LINE 官方帳號看，沒有的話 10 分鐘後再傳。');
        } catch (\Throwable $e) {
            Cache::forget($key);
            throw $e;
        }
        LineParentMessage::query()->whereKey($message->id)->update(['handled_at' => now(), 'handled_by' => $actorId, 'handled_as' => match (true) {
            $draft === null => LineParentMessage::TYPED,
            $draft === $text => LineParentMessage::SENT,
            default => LineParentMessage::EDITED,
        }]);
        // Taken back by the parent, or the student deleted, while it was on its way: keep no text.
        LineParentMessage::query()->whereKey($message->id)->whereNull('erased_at')->update(['reply_body' => $text]);
    }

    /** Answered some other way, or needs no answer. */
    public function close(LineParentMessage $message, int $actorId): void
    {
        $closed = LineParentMessage::query()->whereKey($message->id)->whereNull('handled_at')
            ->update(['handled_at' => now(), 'handled_by' => $actorId, 'handled_as' => LineParentMessage::CLOSED]);
        if ($closed === 0) {
            $this->assertOpen($message->refresh());
        }
    }

    private function push(LineParentMessage $message, StudentLineBinding $binding, string $token, string $text, int $actorId): void
    {
        $lost = null;
        $send = function (StudentLineBinding $to) use ($token, $text, &$lost): bool {
            try {
                return $this->line->send($token, (string) $to->getAttribute('line_user_id'), [['type' => 'text', 'text' => $text]], 15)->successful();
            } catch (ConnectionException $e) {
                $lost = $e;

                return false;
            }
        };
        $sent = $this->parents->deliver(collect([$binding]), (int) $binding->getAttribute('student_id'), $message->campus_id, 'parent_message_reply', $send);
        // Who pressed it, never what was said.
        SecurityAuditEvent::append('parent_message.manual_reply', $sent > 0 ? 'success' : 'failure', [
            'campus_id' => $message->campus_id, 'subject_type' => 'line_parent_message', 'subject_id' => $message->id,
            'actor_type' => 'user', 'actor_id' => $actorId,
        ], ['row_count' => $sent, 'reason_code' => $lost === null ? 'answered' : 'no_answer']);
        if ($lost !== null) {
            throw $lost;
        }
        if ($sent === 0) {
            throw new HttpException(502, '傳送失敗，LINE 沒有收到。請稍後再試，或到 LINE 官方帳號回覆。');
        }
    }

    private function assertOpen(LineParentMessage $message): void
    {
        if ($message->handled_at !== null) {
            throw new HttpException(409, '這則已經處理過了。');
        }
        if ($message->erased_at !== null) {
            throw new HttpException(409, '家長已經收回這則訊息。');
        }
    }

    /** Only the account that wrote it, and only while it is still bound to one of those children at this campus. */
    private function recipient(LineParentMessage $message): ?StudentLineBinding
    {
        if ($message->line_user_id === null) {
            return null;
        }
        $still = array_intersect($message->student_ids ?? [], $this->messages->studentIdsHere($message->line_user_id, $message->campus_id));

        return StudentLineBinding::query()->verified()->where('campus_id', $message->campus_id)->where('line_user_id', $message->line_user_id)
            ->whereIn('student_id', $still)->orderBy('student_id')->orderBy('id')->first();
    }
}
