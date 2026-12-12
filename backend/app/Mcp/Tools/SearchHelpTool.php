<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Symfony\Component\Yaml\Yaml;

#[Name('search_help')]
#[Description('搜尋系統的使用說明與功能更新（給主任、老師看的版本更新紀錄）：回傳標題、日期和簡短說明。')]
#[IsReadOnly]
class SearchHelpTool extends AuditedTool
{
    protected array $args = ['query', 'limit'];

    protected function run(Request $request, HttpRequest $http): array
    {
        $terms = array_values(array_filter(preg_split('/\s+/u', mb_strtolower(mb_substr(trim((string) $request->get('query')), 0, 100))) ?: []));
        $limit = min(max((int) ($request->get('limit') ?? 5), 1), 10);
        if ($terms === []) {
            return ['results' => []];
        }
        $hits = [];
        $role = (string) $http->attributes->get('auth_role');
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

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->min(1)->max(100)->description('要查的詞，例如「請假」「各科輪流排」')->required(),
            'limit' => $schema->integer()->min(1)->max(10)->description('最多幾筆，預設 5'),
        ];
    }
}
