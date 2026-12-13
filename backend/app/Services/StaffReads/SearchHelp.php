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
        $role = (string) $actor->attributes->get('auth_role');
        foreach ($this->notes() as $note) {
            if (!self::visibleTo($note['audiences'], $role)) {
                continue;
            }
            $haystack = mb_strtolower($note['title'] . ' ' . $note['text']);
            $score = count(array_filter($terms, fn (string $t) => str_contains($haystack, $t)));
            if ($score > 0) {
                $hits[] = [$score, $note];
            }
        }
        usort($hits, fn ($a, $b) => [$b[0], $b[1]['date']] <=> [$a[0], $a[1]['date']]);

        return ['results' => array_map(fn ($h) => ['title' => $h[1]['title'], 'date' => $h[1]['date'], 'text' => mb_substr($h[1]['text'], 0, 300)], array_slice($hits, 0, $limit))];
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
        $files = glob(base_path('../docs/staff-updates/*.yml'));
        if (!$files) {
            throw new \RuntimeException('Staff help files unavailable.');
        }
        $files[] = base_path('../docs/STAFF_UPDATES.yml');
        $notes = [];
        foreach ($files as $file) {
            // A missing or malformed source must not turn a catalog failure into a successful miss.
            $entries = Yaml::parseFile($file)['updates'] ?? null;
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
                $notes[] = ['title' => $card['title'], 'date' => $card['published_at'], 'text' => implode(' ', $text), 'audiences' => $audiences];
            }
        }

        return $notes;
    }

    public function input(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->min(1)->max(100)->description('要查的詞，例如「請假」「各科輪流排」')->required(),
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
