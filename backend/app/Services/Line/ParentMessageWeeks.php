<?php

namespace App\Services\Line;

use App\Helpers\FeatureFlag;
use App\Models\Campus;
use App\Models\LineParentMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * #6440 step 5: for headquarters, what parents asked in this week and the last, what directors did with it, and what
 * the sentences the rules could not read were about, so rules can be added. Read-only. Only campuses whose switch is on
 * are counted. Numbers and the fixed words below leave here, never a part of what a parent wrote: no list of names or
 * illnesses can tell that a sentence is safe to pass on.
 *
 * @phpstan-type Week array{week_start: string, total: int, asked: array<string, int>, answered: array<string, int>}
 */
final class ParentMessageWeeks
{
    /** Refunds, complaints, health and safety: counted on their own. */
    public const HANDOFF = 'handoff';

    public const UNCLEAR = 'unclear';

    public const WAITING = 'waiting';

    public const NO_TOPIC = '其他';

    /** What an unclear sentence can be about: the first that fits. Harmless subjects only; anything else is NO_TOPIC. */
    private const TOPICS = [
        '試聽、報名' => '/試聽|试听|報名|报名|招生/u',
        '接送、停車' => '/接送|停車|停车|來接|来接/u',
        '遺失物' => '/忘在|忘了拿|忘記拿|弄丟|不見了|遺失|失物/u',
        '作業、教材' => '/作業|作业|功課|功课|講義|讲义|教材|課本|课本/u',
        '考試、成績' => '/考試|考试|段考|小考|成績|成绩|分數|分数/u',
        '老師' => '/老師|老师/u',
        '營業時間、放假' => '/幾點開|几点开|營業|营业|放假|颱風|台风|停課|停课/u',
        '教室環境' => '/冷氣|冷气|教室|座位/u',
        '繳費方式' => '/匯款|汇款|轉帳|转账|刷卡|收據|收据|發票|发票/u',
        '打招呼、道謝' => '/謝謝|谢谢|感謝|感谢|您好|你好|早安|晚安|收到/u',
    ];

    /** @return array{enabled: bool, weeks: list<Week>, unclear: list<array{topic: string, count: int}>} */
    public function summary(): array
    {
        // The code is deployed before the columns are added.
        $campuses = Schema::hasColumn('line_parent_messages', 'handled_as')
            ? Campus::query()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)
                ->filter(fn (int $id): bool => FeatureFlag::enabled(ParentMessageLog::FLAG, $id))->values()->all()
            : [];
        if ($campuses === []) {
            return ['enabled' => false, 'weeks' => [], 'unclear' => []];
        }

        $thisWeek = now()->startOfWeek(Carbon::MONDAY);
        $weeks = [];
        foreach ([$thisWeek, $thisWeek->copy()->subWeek()] as $monday) {
            $weeks[$monday->toDateString()] = [
                'week_start' => $monday->toDateString(),
                'total' => 0,
                'asked' => array_fill_keys([...array_diff(ParentIntent::INTENTS, [ParentIntent::INTENT_OTHER]), self::HANDOFF, self::UNCLEAR], 0),
                'answered' => array_fill_keys([LineParentMessage::SENT, LineParentMessage::EDITED, LineParentMessage::TYPED, LineParentMessage::CLOSED, self::WAITING], 0),
            ];
        }

        $unclear = [];
        $rows = LineParentMessage::query()->whereIn('campus_id', $campuses)->whereNull('erased_at')->whereNotNull('body')
            ->where('sent_at', '>=', $thisWeek->copy()->subWeek())->where('sent_at', '<', $thisWeek->copy()->addWeek())
            ->select(['id', 'campus_id', 'body', 'sent_at', 'handled_as'])->lazyById(500);
        foreach ($rows as $row) {
            $week = $row->sent_at->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
            $asked = self::asked((string) $row->body);
            $answered = array_key_exists((string) $row->handled_as, $weeks[$week]['answered']) ? (string) $row->handled_as : self::WAITING;
            $weeks[$week]['total']++;
            $weeks[$week]['asked'][$asked]++;
            $weeks[$week]['answered'][$answered]++;
            if ($asked === self::UNCLEAR) {
                $topic = self::topic((string) $row->body);
                $unclear[$topic] = ($unclear[$topic] ?? 0) + 1;
            }
        }

        arsort($unclear);

        return ['enabled' => true, 'weeks' => array_values($weeks),
            'unclear' => array_map(fn (string $topic, int $count): array => ['topic' => $topic, 'count' => $count], array_keys($unclear), $unclear)];
    }

    /** Unclear exactly when the draft tells the director so. */
    private static function asked(string $body): string
    {
        $read = ParentIntent::classify($body);

        return match (true) {
            in_array(ParentIntent::HANDOFF_TAG, $read['matched'], true) => self::HANDOFF,
            ParentIntent::unclear($read) => self::UNCLEAR,
            default => $read['intent'],
        };
    }

    /** Always one of the fixed words above, whatever the sentence holds. */
    private static function topic(string $body): string
    {
        foreach (self::TOPICS as $topic => $pattern) {
            if (preg_match($pattern, $body) === 1) {
                return $topic;
            }
        }

        return self::NO_TOPIC;
    }
}
