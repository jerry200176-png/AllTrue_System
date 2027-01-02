<?php

namespace App\Mcp;

use App\Mcp\Tools\AuditedTool;
use App\Services\StaffReads\BillingStatusLookup;
use App\Services\StaffReads\DirectorBriefing;
use App\Services\StaffReads\DirectorDay;
use App\Services\StaffReads\DirectorSecretary;
use App\Services\StaffReads\ExamStudyPlanPreview;
use App\Services\StaffReads\FindAvailableSlots;
use App\Services\StaffReads\LeaveAndMakeupList;
use App\Services\StaffReads\MyCampuses;
use App\Services\StaffReads\MyReports;
use App\Services\StaffReads\SearchHelp;
use App\Services\StaffReads\StudentSnapshot;

/** The stable operation ID is also the tool name. New routes cannot opt themselves in. */
final class StaffReadProduct
{
    /**
     * Last field: what the sign-in page tells the person this read gives the AI. Update it when the output changes.
     *
     * @var list<array{0:string,1:class-string,2:string,3:string,4:list<string>|null,5:string}>
     */
    private const READS = [
        ['whoami', MyCampuses::class, '身分與分校', '查自己的角色與可見分校，含分校編號和名稱。', null,
            '你的身分，和你可以看的分校名稱'],
        ['search_help', SearchHelp::class, '操作說明查詢', '用完整問句或操作關鍵字查操作說明。依身分回傳問答庫的操作步驟或更新公告摘要，附標題和日期。查不到時可改用畫面或按鈕名稱，仍不確定請先澄清。無法查即時狀態或代操作。', null,
            '系統操作說明與更新公告'],
        ['my_reports', MyReports::class, '我的回報進度', '查本人近期回報與最後回覆時間，保留未讀。has_more 表示只列部分。logged_not_done 表示已記錄還沒做，resolved 待驗收，closed 結案未必修好。', null,
            '你自己送出的回報：編號、處理進度和回覆時間（不含內容）'],
        ['director_day', DirectorDay::class, '今日點名摘要', '查台北今天授課分校的點名與預排，先用 whoami 確認單一分校。待點名含尚未開課及已結束待補登，不能相加。已處理含請假和缺席。', ['director', 'super_admin'],
            '今日點名：已點名、待點名、請假申請、改期與停課的堂數'],
        ['director_briefing', DirectorBriefing::class, '分校班務總覽', '查單一分校今日點名、未來 7 天排課覆蓋、未繳與待確認入帳筆數（和帳務中心相同）與優先待處理事項（含 AllTrue 直達連結，無學生個資）。先用 whoami 確認分校編號。', ['director', 'super_admin'],
            '分校班務總覽：未來 7 天堂數、未繳和待確認入帳的筆數、已繳費未排課的堂數與待處理事項'],
        ['find_available_slots', FindAvailableSlots::class, '老師排課空檔', '查單一分校某日老師的可排課空檔與跨校忙碌容量，可指定老師姓名、時段與班型（老師姓名遮罩並附編號，無學生個資）。先用 whoami 確認分校編號。', ['director', 'super_admin'],
            '老師的空檔與忙碌時段，包含在其他分校的忙碌時段（姓名遮字，附編號）'],
        ['student_snapshot', StudentSnapshot::class, '學生現況快覽', '查單一分校指定學生（姓名關鍵字或編號）的在學課程、剩餘堂數、近期排課、近期請假與帳務摘要。師生姓名遮罩並附編號，不含聯絡或銀行個資。', ['director', 'super_admin'],
            '學生現況：在學課程、剩餘堂數、任課老師、近期上課與請假、繳費摘要與未繳金額（姓名遮字，附編號）'],
        ['leave_and_makeup_list', LeaveAndMakeupList::class, '請假與待補課名單', '查單一分校指定期間的請假申請、待老師回覆與待補課名單（師生姓名遮罩並附編號）。等主任處理的案件，連結會直接打開該案件，主任在畫面上選時段按確認才會排補課。先用 whoami 確認分校編號。', ['director', 'super_admin'],
            '請假與待補課名單：學生、老師、日期時間和處理進度（姓名遮字，附編號）'],
        ['billing_status_lookup', BillingStatusLookup::class, '分校帳務繳費狀態', '查單一分校指定月份帳單的已確認入帳、已回報待對帳與未繳狀態（不含預估與作廢帳單，學生姓名固定遮罩，已回報待對帳不得視為已繳）。', ['director', 'super_admin'],
            '每月帳單：每位學生的應繳、已繳金額、期限與繳費狀態，以及分校合計（姓名遮字，附編號）'],
        ['exam_study_plan', ExamStudyPlanPreview::class, '學生段考讀書規劃', '依單一分校指定學生的學籍學校與年級，查詢已登記的未來段考日期、考前實際可上堂數與學習計畫倒排進度（含複習堂保留與缺堂預警；缺學校、缺段考或無學習計畫時明確標示，不猜測考期也不改課）。師生姓名遮罩並附編號。先用 whoami 確認分校編號。', ['director', 'super_admin'],
            '學生段考讀書規劃：對照表內校名、已登記段考日期、各科考前課堂數與學習計畫倒排進度（姓名遮字，附編號）'],
        ['director_secretary', DirectorSecretary::class, '主任秘書：今天四件事', '查單一分校今天的四件事：今天的課與點名狀態、堂數快用完該續課的課、家長在 LINE 提過排課請假補課但課表還沒變動的、提過費用但還沒開單或收款的。後兩段是比對出來的「可能還沒處理」，不是確定漏做；status 為 not_enabled 時要說分校還沒開啟，不能說沒有事。學生姓名遮罩並附編號，不含家長訊息原文。先用 whoami 確認分校編號。', ['director', 'super_admin'],
            '今天四件事：學生的上課時間與點名狀態、快用完的堂數，以及哪些家長在 LINE 提過排課、請假、補課或費用而可能還沒處理（姓名遮字，附編號，不含訊息原文）'],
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

    /**
     * What the sign-in page must tell a person before "allow", grouped by who gets it (nobody is signed in there yet).
     * Null = every account. Built from the same rows as tools(), so the two cannot differ.
     *
     * @return list<array{roles:list<string>|null,lines:list<string>}>
     */
    public static function consent(): array
    {
        $roles = [];
        $lines = [];
        foreach (self::READS as $entry) {
            $key = implode(',', $entry[4] ?? []);
            $roles[$key] = $entry[4];
            $lines[$key][] = $entry[5];
        }

        return array_map(static fn (string $key): array => ['roles' => $roles[$key], 'lines' => $lines[$key]], array_keys($lines));
    }

    /** @return list<array{0:string,1:class-string,2:string,3:string,4:list<string>|null,5:string}> */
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
