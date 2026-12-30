<?php

namespace App\Services\StaffReads;

use App\Services\TeacherScopeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Yaml\Yaml;

final class SearchHelp implements ReadOperation
{
    private const CATALOG_CACHE = 'mcp.staff-updates.parsed-v1';
    private const DEFAULT_LIMIT = 5;
    private const MAX_LIMIT = 10;

    public function read(Request $actor, array $input): array
    {
        $terms = preg_split('/\s+/u', mb_strtolower(mb_substr(trim((string) $input['query']), 0, 100)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $limit = min(max((int) ($input['limit'] ?? self::DEFAULT_LIMIT), 1), self::MAX_LIMIT);
        if ($terms === []) {
            return ['results' => []];
        }
        $hits = [];
        $visible = [];
        $allMatched = false;
        $role = (string) $actor->attributes->get('auth_role');
        foreach ($this->notes() as $note) {
            if (!self::visibleTo($note['audiences'], $role)) {
                continue;
            }
            $visible[] = $note;
            $haystack = self::searchText($note);
            $score = count(array_filter($terms, fn (string $t) => str_contains($haystack, $t)));
            $allMatched = $allMatched || $score === count($terms);
            if ($score > 0) {
                $hits[] = [$score, $note];
            }
        }
        if (!$allMatched) {
            $question = self::asQuestion($terms);
            if ($question !== null) {
                $hits = self::questionHits($visible, $question);
                $limit = min($limit, 3);
            }
        }
        usort($hits, fn ($a, $b) => [$b[0], $b[1]['date']] <=> [$a[0], $a[1]['date']]);

        return ['results' => array_map(fn ($h) => ['title' => $h[1]['title'], 'date' => $h[1]['date'], 'text' => mb_substr($h[1]['text'], 0, 300)], array_slice($hits, 0, $limit))];
    }

    /**
     * Keep short keyword searches (預排 點名) and complete literal matches. If a longer question
     * was split by typing pauses, one incidental keyword cannot stand in for the missing words.
     * Join only Han neighbours so two words or codes in Latin script stay distinct.
     *
     * @param list<string> $terms
     */
    private static function asQuestion(array $terms): ?string
    {
        if (count($terms) === 1) {
            return $terms[0];
        }
        $raw = implode(' ', $terms);
        if (!preg_match('/\p{sc=Han}/u', $raw)) {
            return null;
        }
        $joined = (string) preg_replace('/(?<=\p{sc=Han}) +(?=\p{sc=Han})/u', '', $raw);
        // Beyond a four-character phrase, or with a number or a question cue, check the entire request.
        return preg_match('/\p{sc=Han}{5}/u', $raw)
            || preg_match('/[?？0-9]|[嗎呢]$|怎麼|如何|哪|什麼|是否|還是|有沒有|(\p{sc=Han})不\1/u', $joined)
            ? $joined : null;
    }

    /**
     * A complete Chinese question often has no spaces. Only fall back without a complete literal match, and
     * only on text we can actually return or the reviewed phrasings of that same answer. Distinct neighbouring pairs give recall, longer phrases
     * add weight to wording like 點名進度. Cap suggestions to bound the reply.
     *
     * @param list<array{title:string, date:string, text:string, audiences:array, asks?:list<string>}> $cards
     * @return list<array{int, array{title:string, date:string, text:string, audiences:array, asks?:list<string>}}>
     */
    private static function questionHits(array $cards, string $question): array
    {
        // Counts describe the case. Keep every other number or identifier as a literal constraint.
        $count = '(?:[0-9]{1,3}|[零〇一二兩三四五六七八九十百]{1,5})';
        $balance = '(?:還有|尚有|還?剩[下餘]?)\h*(?:(?:最後)?'.$count.'|剩|餘|的|幾)?\h*堂(?:數)?';
        $withoutBalance = (string) preg_replace('/'.$balance.'/u', ' ', $question, -1, $balances);
        preg_match_all('/[a-z0-9_]+/', $withoutBalance, $literal);
        $blocked = '(?:排不|(?:不能|無法|不讓我?)(?:再|繼續)?排)';
        $sameSubject = false;
        if ($balances && preg_match('/'.$blocked.'/u', $question)) {
            // Use the reviewed scheduling and transfer vocabulary before counting Han pairs.
            $sameSubject = self::sameSubjectScheduling($question, $balance, $blocked);
            $question = (string) preg_replace('/'.$balance.'/u', $sameSubject ? '還有堂數' : '還有剩堂', $question);
        }
        // Script extensions also match punctuation such as 。 which changes the coverage threshold.
        preg_match_all('/(?=(\p{sc=Han}{2}))/u', $question, $pairs);
        $terms = array_unique($pairs[1]);
        if (count($terms) < 3) {
            return [];
        }
        preg_match_all('/(?=(\p{sc=Han}{4}))/u', $question, $phrases);
        $long = array_unique($phrases[1]);
        // A question cue like 什麼時候 can match an unrelated article all by itself.
        $subject = array_diff($terms, ['什麼', '麼時', '時候', '怎麼', '如何', '在哪', '哪裡', '可以', '能不', '不能', '怎樣']);
        $minimum = max(3, (int) ceil(count($terms) * 0.4));
        $hits = [];
        foreach ($cards as $card) {
            if ($sameSubject && preg_match('/跨科轉用|給另一科用/u', $card['title'])) {
                continue;
            }
            $text = self::searchText($card, 300);
            $has = static fn (string $s): bool => str_contains($text, $s);
            $matches = count(array_filter($terms, $has));
            if ($matches < $minimum || !array_filter($subject, $has) || count(array_filter($literal[0], $has)) !== count($literal[0])) {
                continue;
            }
            $hits[] = [$matches + count(array_filter($long, $has)), $card];
        }

        return $hits;
    }

    private static function sameSubjectScheduling(string $question, string $balance, string $blocked): bool
    {
        if (preg_match('/跨科|轉科|換科|(?:另一|其他|不同|別的)科|[轉換移](?:給|到|成|去|作|為|用)|給\p{sc=Han}{1,4}(?:科|課)?(?:用|上)|(?:想|要|能|可以?|改)(?:轉|換)(?!分校|班|老師|師|時段|時間|日期)\p{sc=Han}/u', $question)) {
            return false;
        }
        if (!preg_match('/^(.*?)'.$balance.'(.*?)'.$blocked.'(.*)$/u', $question, $m)) {
            return false;
        }

        $before = self::extractClauseSubject($m[1]);
        $between = self::extractClauseSubject($m[2]);

        // In「英文還有八堂，不能再排數學」the target follows the verb.
        // Only the existing subject vocabulary counts here, not ordinary suffixes like「進去」.
        if ($before !== '' && preg_match('/^(?:進去|進|上|到)?(\p{sc=Han}{2})/u', $m[3], $target)) {
            $aliases = TeacherScopeService::subjectNameAliases($target[1]);
            if ($aliases && !in_array(mb_substr($before, -2), $aliases, true)) {
                return false;
            }
        }

        if ($between === '') {
            return true;
        }

        return $before !== '' && ($before === $between || str_ends_with($before, $between));
    }

    private static function extractClauseSubject(string $fragment): string
    {
        $clean = (string) preg_replace(
            '/[\s，,。？！?!；;、]|可是|但是?|卻|然而|不過|而且|結果|明明|系統|一直|怎麼|為什麼|為何|還是|依然|仍然|現在|目前|就是|總是|竟然|居然|根本|完全|都|就|也/u',
            '',
            $fragment
        );
        $clean = (string) preg_replace('/^[a-z0-9_]+/iu', '', $clean);
        $clean = (string) preg_replace('/^(?:月結學生|月結|共用方案|學生|合約|課程|方案|老師|主任|我|今天|明天|昨天)+/u', '', $clean);
        $clean = (string) preg_replace('/(?:(?:這|同|原|原本|該)一?(?:個|門)?(?:科|課程?)|課程|合約|方案|(?<=..)[課科])$/u', '', $clean);

        return $clean;
    }

    /** @param array{title:string, text:string, asks?:list<string>} $card asks take part in matching and are never returned */
    private static function searchText(array $card, ?int $length = null): string
    {
        return mb_strtolower($card['title'].' '.mb_substr($card['text'], 0, $length)."\n".implode("\n", $card['asks'] ?? []));
    }

    /** The app's rule (frontend/src/lib/staffReleasePolicy.js roleMatchesNoteAudience): no audience = everyone staff; elevated roles also see director/teacher/super_admin cards. */
    private static function visibleTo(array $audiences, string $role): bool
    {
        if ($role === 'parent') {
            return false;
        }

        return $audiences === [] || in_array($role, $audiences, true)
            || ($role === 'super_admin' && array_intersect($audiences, ['director', 'teacher', 'super_admin']) !== []);
    }

    /**
     * Staff-facing release-note cards only (docs/staff-updates/*.yml plus the frozen docs/STAFF_UPDATES.yml): the user-visible
     * docs/changes fragments point at these cards, so fragment text is not searched. Silent-ship notes and engineering docs never appear.
     * docs/director-qa/*.md adds one reviewed answer per file (#6697). A ready answer may name
     * one obsolete staff update for help search only. Release history and read status are untouched.
     *
     * @return list<array{title: string, date: string, text: string, audiences: list<string>, asks?: list<string>}>
     */
    private function notes(): array
    {
        $files = glob(base_path('../docs/staff-updates/*.yml'));
        if (!$files) {
            throw new \RuntimeException('Staff help files unavailable.');
        }
        $files[] = base_path('../docs/STAFF_UPDATES.yml');
        $sources = [];
        foreach ($files as $file) {
            $raw = file_get_contents($file);
            if ($raw === false) {
                throw new \RuntimeException('Staff help source unavailable.');
            }
            $sources[] = $raw;
        }

        $answers = [];
        foreach (glob(base_path('../docs/director-qa/*.md')) ?: [] as $file) {
            $raw = file_get_contents($file);
            if ($raw === false) {
                throw new \RuntimeException('Staff help source unavailable.');
            }
            $answers[] = $raw;
        }

        // Check the exact bytes, including file boundaries and order. A release can preserve file size and mtime.
        $revision = hash('sha256', serialize(['current-answers-v1', $sources, $answers]));
        try {
            $entry = Cache::get(self::CATALOG_CACHE);
            if (($entry['revision'] ?? null) === $revision && is_array($entry['cards'] ?? null)
                && $entry['cards'] && array_is_list($entry['cards'])) {
                return $entry['cards'];
            }
        } catch (\Throwable) {
            // The files still work when the optional cache is unavailable.
        }

        $notes = [];
        $updateIndexes = [];
        foreach ($sources as $source) {
            $entries = Yaml::parse($source)['updates'] ?? null;
            if (!is_array($entries) || !$entries || !array_is_list($entries)) {
                throw new \RuntimeException('Staff help catalog unavailable.');
            }
            foreach ($entries as $card) {
                $audiences = $card['audiences'] ?? null;
                $items = $card['items'] ?? null;
                if (!is_array($audiences) || !$audiences || !array_is_list($audiences)
                    || array_filter($audiences, static fn ($a) => !in_array($a, ['director', 'teacher', 'super_admin'], true))
                    || !is_string($card['title'] ?? null) || trim($card['title']) === ''
                    || !is_string($card['summary'] ?? null) || trim($card['summary']) === ''
                    || !is_string($card['published_at'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $card['published_at'])
                    || !is_array($items) || !$items || !array_is_list($items)) {
                    throw new \RuntimeException('Invalid staff help card.');
                }
                $text = [$card['summary']];
                foreach ($items as $item) {
                    if (!is_string($item['text'] ?? null) || trim($item['text']) === '') {
                        throw new \RuntimeException('Invalid staff help item.');
                    }
                    $text[] = $item['text'];
                }
                if (is_string($card['id'] ?? null) && $card['id'] !== '') {
                    $updateIndexes[$card['id']][] = count($notes);
                }
                $notes[] = ['title' => $card['title'], 'date' => $card['published_at'], 'text' => implode(' ', $text), 'audiences' => $audiences];
            }
        }

        foreach ($answers as $answer) {
            $card = self::answerCard($answer);
            if ($card === null) {
                continue;
            }
            // Only retire an older update if every original reader can see this replacement.
            // Do not copy old prose or audiences into the answer. Current aliases live in its asks.
            foreach ($updateIndexes[$card['supersedes_update'] ?? ''] ?? [] as $index) {
                $old = $notes[$index] ?? null;
                if ($old === null || $old['date'] >= $card['date']) {
                    continue;
                }
                $uncovered = array_filter($old['audiences'], static fn (string $role) => !self::visibleTo($card['audiences'], $role));
                if (!$uncovered) {
                    unset($notes[$index]);
                }
            }
            unset($card['supersedes_update']);
            $notes[] = $card;
        }
        $notes = array_values($notes);

        try {
            // One shared set of validated staff cards. Role checks and search always run on this request.
            Cache::put(self::CATALOG_CACHE, ['revision' => $revision, 'cards' => $notes], 1800);
        } catch (\Throwable) {
            // Never discard a valid answer because the cache could not store the cards.
        }

        return $notes;
    }

    /**
     * YAML front matter, then the answer. A draft is null; a file we cannot read as ready or draft is an error.
     * audiences takes director and teacher; visibleTo() decides who reads the card.
     *
     * @return array{title: string, date: string, text: string, audiences: list<string>, asks: list<string>, supersedes_update: ?string}|null
     */
    private static function answerCard(string $raw): ?array
    {
        $meta = preg_match('/\A---\R(.+?)\R---\R(.*)\z/su', $raw, $parts) ? Yaml::parse($parts[1]) : null;
        $status = is_array($meta) ? ($meta['status'] ?? null) : null;
        if ($status === 'draft') {
            return null;
        }
        $filled = static fn ($v): bool => is_string($v) && trim($v) !== '';
        $list = static fn ($v): bool => is_array($v) && $v && array_is_list($v) && array_filter($v, $filled) === $v;
        $text = trim($parts[2] ?? '');
        if ($status !== 'ready' || !$filled($meta['question'] ?? null) || !$list($meta['asks'] ?? null)
            || !$list($meta['audiences'] ?? null) || array_diff($meta['audiences'], ['director', 'teacher']) || !$filled($meta['screen'] ?? null)
            || (array_key_exists('supersedes_update', $meta) && !$filled($meta['supersedes_update']))
            || !$list($meta['evidence'] ?? null) || !is_string($meta['verified_at'] ?? null)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $meta['verified_at'])
            || $text === '' || mb_strlen($text) > 300) {
            throw new \RuntimeException('Invalid director answer.');
        }

        return ['title' => $meta['question'], 'date' => $meta['verified_at'], 'text' => $text, 'audiences' => $meta['audiences'],
            'asks' => $meta['asks'], 'supersedes_update' => $meta['supersedes_update'] ?? null];
    }

    public function input(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->min(1)->max(100)->description('操作關鍵字或中文問句，例如「各科輪流排」「預排課會算進點名進度嗎？」')->required(),
            'limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->default(self::DEFAULT_LIMIT),
        ];
    }

    public function output(JsonSchema $schema): array
    {
        return ['results' => $schema->array()->max(self::MAX_LIMIT)->items($schema->object([
            'title' => $schema->string()->required(),
            'date' => $schema->string()->required(),
            'text' => $schema->string()->max(300)->required(),
        ])->withoutAdditionalProperties())->required()];
    }
}
