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
        ['search_help', SearchHelp::class, '教職員更新', '查操作說明，依身分回傳更新標題、日期和摘要。無法查即時狀態或代操作。無相符說明請澄清。'],
        ['my_reports', MyReports::class, '意見與建議', '查本人近期回報與最後回覆時間，保留未讀。has_more 表示只列部分。logged_not_done 表示已記錄還沒做，resolved 待驗收，closed 結案未必修好。'],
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
