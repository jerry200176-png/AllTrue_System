<?php

namespace App\Mcp;

use App\Mcp\Tools\AuditedTool;
use App\Services\StaffReads\DirectorDay;
use App\Services\StaffReads\MyCampuses;
use App\Services\StaffReads\MyReports;
use App\Services\StaffReads\SearchHelp;

/** The stable operation ID is also the tool name. New routes cannot opt themselves in. */
final class StaffReadProduct
{
    /** @var list<array{0:string,1:class-string,2:string,3:string,4:list<string>|null}> */
    private const READS = [
        ['whoami', MyCampuses::class, '身分', '查自己的角色與可見分校，含分校編號和名稱。', null],
        ['search_help', SearchHelp::class, '教職員更新', '查操作說明，依身分回傳更新標題、日期和摘要。無法查即時狀態或代操作。無相符說明請澄清。', null],
        ['my_reports', MyReports::class, '意見與建議', '查本人近期回報與最後回覆時間，保留未讀。has_more 表示只列部分。logged_not_done 表示已記錄還沒做，resolved 待驗收，closed 結案未必修好。', null],
        ['director_day', DirectorDay::class, '今日點名摘要', '查台北今天授課分校的點名與預排，先用 whoami 確認單一分校。待點名含尚未開課及已結束待補登，不能相加。已處理含請假和缺席。', ['director', 'super_admin']],
    ];

    /** @return list<AuditedTool> */
    public static function tools(?string $role = null): array
    {
        $tools = [];
        foreach (self::visibleReads($role) as [$id, $operation, $title, $description]) {
            if (isset($tools[$id])) {
                throw new \LogicException("Duplicate staff operation: $id");
            }
            $tools[$id] = new AuditedTool($id, app($operation), $title, $description);
        }

        return array_values($tools);
    }

    /** @return list<array{id:string,title:string,description:string}> */
    public static function describe(?string $role = null): array
    {
        return array_map(
            static fn (array $entry): array => [
                'id' => $entry[0],
                'title' => $entry[2],
                'description' => $entry[3],
            ],
            self::visibleReads($role)
        );
    }

    /** @return list<array{0:string,1:class-string,2:string,3:string,4:list<string>|null}> */
    private static function visibleReads(?string $role): array
    {
        if ($role === null) {
            return self::READS;
        }

        $visible = [];
        foreach (self::READS as $entry) {
            if ($entry[4] === null || in_array($role, $entry[4], true)) {
                $visible[] = $entry;
            }
        }

        return $visible;
    }
}
