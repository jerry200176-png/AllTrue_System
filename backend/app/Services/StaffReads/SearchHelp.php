<?php

namespace App\Services\StaffReads;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use Symfony\Component\Yaml\Yaml;

final class SearchHelp implements ReadOperation
{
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
            $haystack = mb_strtolower($note['title'] . ' ' . $note['text']);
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
     * only on text we can actually return. Distinct neighbouring pairs give recall, longer phrases
     * add weight to wording like 點名進度. Cap suggestions to bound the reply.
     *
     * @param list<array{title:string, date:string, text:string, audiences:array}> $cards
     * @return list<array{int, array{title:string, date:string, text:string, audiences:array}}>
     */
    private static function questionHits(array $cards, string $question): array
    {
        // Script extensions also match punctuation such as 。 which changes the coverage threshold.
        preg_match_all('/(?=(\p{sc=Han}{2}))/u', $question, $pairs);
        $terms = array_unique($pairs[1]);
        if (count($terms) < 3) {
            return [];
        }
        preg_match_all('/(?=(\p{sc=Han}{4}))/u', $question, $phrases);
        $long = array_unique($phrases[1]);
        preg_match_all('/[a-z0-9_]+/', $question, $literal);
        // A question cue like 什麼時候 can match an unrelated article all by itself.
        $subject = array_diff($terms, ['什麼', '麼時', '時候', '怎麼', '如何', '在哪', '哪裡', '可以', '能不', '不能', '怎樣']);
        $minimum = max(3, (int) ceil(count($terms) * 0.4));
        $hits = [];
        foreach ($cards as $card) {
            $text = mb_strtolower($card['title'].' '.mb_substr($card['text'], 0, 300));
            $has = static fn (string $s): bool => str_contains($text, $s);
            $matches = count(array_filter($terms, $has));
            if ($matches < $minimum || !array_filter($subject, $has) || count(array_filter($literal[0], $has)) !== count($literal[0])) {
                continue;
            }
            $hits[] = [$matches + count(array_filter($long, $has)), $card];
        }

        return $hits;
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
     * ponytail: re-read per call (about 1000 cards); cache if it shows up in traces.
     *
     * @return list<array{title: string, date: string, text: string, audiences: list<string>}>
     */
    private function notes(): array
    {
        $notes = [];
        foreach ([...(glob(base_path('../docs/staff-updates/*.yml')) ?: []), base_path('../docs/STAFF_UPDATES.yml')] as $file) {
            try {
                $data = Yaml::parseFile($file);
            } catch (\Throwable) {
                continue;
            }
            foreach ((array) ($data['updates'] ?? []) as $u) {
                if (!is_array($u) || !is_string($u['title'] ?? null) || in_array('parent', (array) ($u['audiences'] ?? []), true)) {
                    continue;
                }
                $items = array_map(fn ($i) => is_array($i) ? (string) ($i['text'] ?? '') : '', (array) ($u['items'] ?? []));
                $notes[] = ['title' => $u['title'], 'date' => (string) ($u['published_at'] ?? ''), 'text' => trim((string) ($u['summary'] ?? '') . ' ' . implode(' ', $items)), 'audiences' => array_map('strval', (array) ($u['audiences'] ?? []))];
            }
        }
        return $notes;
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
