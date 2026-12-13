<?php

namespace App\Console\Commands;

use App\Mcp\StaffReadProduct;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class McpCatalog extends Command
{
    protected $signature = 'mcp:catalog {--json : Emit the approved MCP descriptors}';

    protected $description = 'Show approved read contracts without calling any tool or enabling the connector';

    public function handle(): int
    {
        $tools = array_map(static fn ($tool) => $tool->toArray(), StaffReadProduct::tools());
        $this->output->writeln(
            $this->option('json') ? self::json($tools) : $this->reference($tools),
            OutputInterface::OUTPUT_RAW
        );

        return self::SUCCESS;
    }

    private function reference(array $tools): string
    {
        $lines = [
            '# AllTrue 教職員唯讀工具',
            '',
            '> 由核准的讀取操作產生。從 backend 執行 `php artisan mcp:catalog > ../docs/REF_MCP_TOOLS.md` 更新。',
            '> 加上 --json 可取得 MCP 契約。這是開發用目錄，實際可用工具由連線時的權限決定。',
        ];
        foreach ($tools as $tool) {
            $lines[] = '';
            $lines[] = '## '.$tool['title'].' · '.$tool['name'];
            $lines[] = '';
            $lines[] = $tool['description'];
            $lines[] = '';
            $lines[] = '<details><summary>輸入與結果格式</summary>';
            $lines[] = '';
            $lines[] = '```json';
            $lines[] = self::json(['inputSchema' => $tool['inputSchema'], 'outputSchema' => $tool['outputSchema']]);
            $lines[] = '```';
            $lines[] = '';
            $lines[] = '</details>';
        }

        return implode("\n", $lines);
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
