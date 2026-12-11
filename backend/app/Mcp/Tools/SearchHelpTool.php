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
    protected function run(Request $request, HttpRequest $http): array
    {
        $terms = array_values(array_filter(preg_split('/\s+/u', mb_strtolower(trim((string) $request->get('query')))) ?: []));
        $limit = min(max((int) ($request->get('limit') ?? 5), 1), 10);
        if ($terms === []) {
            return ['results' => []];
        }
        $hits = [];
        foreach ($this->notes() as $note) {
            $haystack = mb_strtolower($note['title'] . ' ' . $note['text']);
            $score = count(array_filter($terms, fn (string $t) => str_contains($haystack, $t)));
            if ($score > 0) {
                $hits[] = [$score, $note];
            }
        }
        usort($hits, fn ($a, $b) => [$b[0], $b[1]['date']] <=> [$a[0], $a[1]['date']]);

        return ['results' => array_map(fn ($h) => ['title' => $h[1]['title'], 'date' => $h[1]['date'], 'text' => mb_substr($h[1]['text'], 0, 300)], array_slice($hits, 0, $limit))];
    }

    /**
     * Staff-facing release notes only. Every docs/changes/*.md fragment that is user-visible points at one of these cards
     * (staff_update marker), so the cards are the whole staff-facing set; silent-ship and engineering docs never appear.
     * ponytail: re-read per call (about 700 small files); cache if it shows up in traces.
     *
     * @return list<array{title: string, date: string, text: string}>
     */
    private function notes(): array
    {
        $notes = [];
        foreach (glob(base_path('../docs/staff-updates/*.yml')) ?: [] as $file) {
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
                $notes[] = ['title' => $u['title'], 'date' => (string) ($u['published_at'] ?? ''), 'text' => trim((string) ($u['summary'] ?? '') . ' ' . implode(' ', $items))];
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
