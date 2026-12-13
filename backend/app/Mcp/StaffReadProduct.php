<?php

namespace App\Mcp;

use App\Mcp\Tools\AuditedTool;
use App\Services\StaffReads\MyCampuses;
use App\Services\StaffReads\MyReports;
use App\Services\StaffReads\SearchHelp;

/** The stable operation ID is also the tool name. New routes cannot opt themselves in. */
final class StaffReadProduct
{
    private const READS = [
        ['whoami', MyCampuses::class, '身分', '查自己的角色與可見分校，含分校編號和名稱。'],
        ['search_help', SearchHelp::class, '教職員更新', '用關鍵字搜尋適用的教職員功能更新，取得標題、日期和摘要。'],
        ['my_reports', MyReports::class, '意見與建議', '查自己回報的進度與最後回覆時間，不含內文，不標已讀。logged_not_done=true 表示已記錄、還沒做。resolved 是待驗收，closed 只表示結案，不能據此認定已修好。'],
    ];

    /** @return list<AuditedTool> */
    public static function tools(): array
    {
        $tools = [];
        foreach (self::READS as [$id, $operation, $title, $description]) {
            if (isset($tools[$id])) {
                throw new \LogicException("Duplicate staff operation: $id");
            }
            $tools[$id] = new AuditedTool($id, app($operation), $title, $description);
        }

        return array_values($tools);
    }
}
