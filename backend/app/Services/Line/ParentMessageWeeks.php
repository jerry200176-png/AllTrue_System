<?php

namespace App\Services\Line;

use App\Helpers\FeatureFlag;
use App\Models\Campus;
use App\Models\LineParentMessage;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #6440 step 5: for headquarters, what parents asked in this week and the last, what directors did with it, and the
 * sentences the rules could not read, so rules can be added. Read-only. Only campuses whose switch is on are counted.
 * No parent, child, campus or message id leaves here, and known names are taken out of every sentence.
 *
 * @phpstan-type Week array{week_start: string, total: int, asked: array<string, int>, answered: array<string, int>}
 */
final class ParentMessageWeeks
{
    /** Refunds, complaints, health and safety: counted, their words are never listed. */
    public const HANDOFF = 'handoff';

    public const UNCLEAR = 'unclear';

    public const WAITING = 'waiting';

    private const TOP = 10;

    private const MAX_LENGTH = 60;

    /** @return array{enabled: bool, weeks: list<Week>, unclear: list<array{text: string, count: int}>} */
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
                $unclear[$row->campus_id][] = (string) $row->body;
            }
        }

        return ['enabled' => true, 'weeks' => array_values($weeks), 'unclear' => $this->top($unclear)];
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

    /**
     * @param array<int, list<string>> $byCampus
     * @return list<array{text: string, count: int}> the most repeated first, the same words with other punctuation as one
     */
    private function top(array $byCampus): array
    {
        $found = [];
        foreach ($byCampus as $campusId => $sentences) {
            $clean = $this->withoutNames($campusId);
            foreach ($sentences as $sentence) {
                $text = $clean($sentence);
                $key = 'k' . mb_strtolower((string) preg_replace('/[\s\p{P}\p{S}]+/u', '', $text));
                $found[$key] ??= ['text' => mb_strlen($text) > self::MAX_LENGTH ? mb_substr($text, 0, self::MAX_LENGTH - 1) . '…' : $text, 'count' => 0];
                $found[$key]['count']++;
            }
        }
        unset($found['k'], $found['k姓名']); // nothing left to read
        usort($found, fn (array $a, array $b): int => $b['count'] <=> $a['count']); // stable: ties stay as they were found

        return array_slice($found, 0, self::TOP);
    }

    /**
     * Takes out the names of this campus's children (also without the surname, as parents write them) and staff, and
     * whoever a parent says they are the parent of. A nickname nobody recorded cannot be recognised.
     *
     * @return \Closure(string): string
     */
    private function withoutNames(int $campusId): \Closure
    {
        $staff = DB::table('UserCampus')->join('User', 'User.id', '=', 'UserCampus.UserID')->where('UserCampus.CampusID', $campusId)->pluck('User.Name');
        $names = [];
        $surnames = [];
        foreach ([[Student::query()->where('CampusID', $campusId)->pluck('name'), false], [$staff, true]] as [$list, $isStaff]) {
            foreach ($list as $name) {
                $name = trim((string) $name);
                $names[] = $name;
                if (preg_match('/\A\p{Han}+\z/u', $name) !== 1) {
                    array_push($names, ...array_filter((array) preg_split('/[\s\-()（）]+/u', $name), fn ($part): bool => mb_strlen((string) $part) >= 3 || preg_match('/\A\p{Han}{2,}\z/u', (string) $part) === 1));
                } elseif (mb_strlen($name) >= 3) {
                    $names[] = mb_substr($name, -2);
                }
                if ($isStaff && preg_match('/\A\p{Han}/u', $name) === 1) {
                    $surnames[] = mb_substr($name, 0, 1);
                }
            }
        }
        $names = array_values(array_unique(array_filter($names, fn ($name): bool => mb_strlen((string) $name) >= 2)));
        usort($names, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $patterns = ['/(?<=我是)\p{Han}{2,4}?(?=的?(?:媽|爸|家長|阿嬤|阿公|奶奶|爺爺))/u'];
        if ($surnames !== []) {
            $patterns[] = '/[' . implode('', array_unique($surnames)) . '](?=老師|主任)/u';
        }

        // On a regex failure keep nothing rather than a sentence that may hold a name.
        return static fn (string $text): string => (string) preg_replace($patterns, '〔姓名〕',
            trim((string) preg_replace('/\s+/u', ' ', str_ireplace($names, '〔姓名〕', $text))));
    }
}
