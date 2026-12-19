<?php

namespace App\Mcp;

use App\Mcp\Tools\AuditedTool;
use App\Services\StaffReads\BillingStatusLookup;
use App\Services\StaffReads\DirectorBriefing;
use App\Services\StaffReads\DirectorDay;
use App\Services\StaffReads\FindAvailableSlots;
use App\Services\StaffReads\LeaveAndMakeupList;
use App\Services\StaffReads\MyCampuses;
use App\Services\StaffReads\MyReports;
use App\Services\StaffReads\SearchHelp;
use App\Services\StaffReads\StudentSnapshot;

/** The stable operation ID is also the tool name. New routes cannot opt themselves in. */
final class StaffReadProduct
{
    /** @var list<array{0:string,1:class-string,2:string,3:string,4:list<string>|null}> */
    private const READS = [
        ['whoami', MyCampuses::class, '身分與分校', '查自己的角色與可見分校，含分校編號和名稱。', null],
        ['search_help', SearchHelp::class, '操作說明查詢', '查操作說明，依身分回傳更新標題、日期和摘要。無法查即時狀態或代操作。無相符說明請澄清。', null],
        ['my_reports', MyReports::class, '我的回報進度', '查本人近期回報與最後回覆時間，保留未讀。has_more 表示只列部分。logged_not_done 表示已記錄還沒做，resolved 待驗收，closed 結案未必修好。', null],
        ['director_day', DirectorDay::class, '今日點名摘要', '查台北今天授課分校的點名與預排，先用 whoami 確認單一分校。待點名含尚未開課及已結束待補登，不能相加。已處理含請假和缺席。', ['director', 'super_admin']],
        ['director_briefing', DirectorBriefing::class, '分校班務總覽', '查單一分校今日點名、未來 7 天排課覆蓋、未入帳課程數與優先待處理事項（含 AllTrue 直達連結，無學生個資）。先用 whoami 確認分校編號。', ['director', 'super_admin']],
        ['find_available_slots', FindAvailableSlots::class, '老師排課空檔', '查單一分校某日老師的可排課空檔與跨校忙碌容量，可指定老師姓名、時段與班型（老師姓名遮罩並附編號，無學生個資）。先用 whoami 確認分校編號。', ['director', 'super_admin']],
        ['student_snapshot', StudentSnapshot::class, '學生現況快覽', '查單一分校指定學生（姓名關鍵字或編號）的在學課程、剩餘堂數、近期排課、近期請假與帳務摘要。師生姓名遮罩並附編號，不含聯絡或銀行個資。', ['director', 'super_admin']],
        ['leave_and_makeup_list', LeaveAndMakeupList::class, '請假與待補課名單', '查單一分校指定期間的請假申請、待老師回覆與待補課名單（師生姓名遮罩並附編號）。等主任處理的案件，連結會直接打開該案件，主任在畫面上選時段按確認才會排補課。先用 whoami 確認分校編號。', ['director', 'super_admin']],
        ['billing_status_lookup', BillingStatusLookup::class, '分校帳務繳費狀態', '查單一分校指定月份帳單的已確認入帳、已回報待對帳與未繳狀態（不含預估與作廢帳單，學生姓名固定遮罩，已回報待對帳不得視為已繳）。', ['director', 'super_admin']],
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
