<?php

namespace Tests\Feature;

use App\Services\StaffReads\SearchHelp;
use Illuminate\Http\Request;
use Tests\TestCase;

final class DirectorWorkflowHelpTest extends TestCase
{
    private function lookup(string $query, string $role = 'director'): array
    {
        $request = Request::create('/');
        $request->attributes->set('auth_role', $role);

        return (new SearchHelp())->read($request, ['query' => $query, 'limit' => 10])['results'];
    }

    private function checkFirst(array $queries, array $steps): void
    {
        foreach ($queries as $query) {
            $hit = $this->lookup($query)[0] ?? null;
            self::assertNotNull($hit, $query);
            foreach ($steps as $step) {
                self::assertStringContainsString($step, $hit['text'], $query);
            }
        }
    }

    public function test_payment_receipt_is_manual_and_distinct_from_an_unpaid_slip(): void
    {
        $this->checkFirst([
            '收據怎麼給家長', '收完錢怎麼傳收據', '收據要去哪邊印', '收款後怎麼傳收據給家長',
            '收款完成要怎麼把收據給家長', '能重印收據嗎', '怎麼找以前的收據',
            '收錢後可以一鍵傳收據嗎', '之前的收據如何補印', '幫家長找上個月的收據',
            '收完錢就跳出收據可以按一件傳送', '收完錢我就能一鍵把收據給家長嗎',
        ], ['確認入帳', '傳收據給家長', '查看收據', '不會自動', '結果不明', '傳繳費單']);

        $this->checkFirst([
            '繳費單傳給家長', 'LINE 傳繳費單', 'Telegram 帳單通知怎麼開', '繳費單怎麼發 LINE', '可以用 Telegram 傳繳費單嗎',
            '傳繳費單要點哪裡', '帳單可以用Telegram嗎', '傳給家長按不了',
            '繳費通知可以走 Telegram 嗎', '怎麼用 LINE 傳繳費單給家長', 'Telegram 帳單是不是會自動傳',
            '怎麼把繳費單直接傳到家長的 LINE？為什麼有的學生不能傳？',
            '帳單通知預設關閉怎麼手動打開', 'Telegram 帳單通知手動一鍵傳送繳費單跟收據',
        ], ['傳給家長', '預設關閉', '繳費單與收據優先用 Telegram', '已驗證', 'LINE', '10 分鐘', '每人只走一種管道']);
    }

    public function test_binding_guidance_depends_on_the_option_shown_at_the_campus(): void
    {
        $this->checkFirst([
            'LINE 綁定怎麼做', '家長綁不上 LINE', '家長沒登記手機怎麼綁定', '綁定 QR code 在哪', '家長 LINE 怎麼連',
            '家長沒留電話要怎麼綁 LINE', '怎麼幫家長產生綁定 QR', '新生綁定家長帳號',
            '家長加了好友就綁好了嗎', '媽媽要幫兩個孩子綁定 LINE', '家長沒有手機資料要怎麼綁定',
            '家長沒有綁定過手機要先請主任輸入嗎', 'LINE 官方帳號剛創立，家長沒綁定過怎麼辦',
            '家長沒登記手機也沒有綁定 QR 怎麼辦',
        ], [
            '若歡迎訊息有「綁定孩子」', '傳送', '分校確認', '有「產生綁定 QR」才可用專屬碼',
            '兩種入口都沒有', '私下核對', '綁定 學生姓名 家長手機', '綁定成功', '家長綁不上怎麼辦',
        ]);
    }

    public function test_new_round_presets_do_not_replace_existing_exam_subjects(): void
    {
        $this->checkFirst([
            '段考科目怎麼選', '段考分數在哪裡填', '國小段考科目太多', '老師看不到段考登分', '高中段考科目',
            '開新段考會帶什麼科目', '怎麼加段考科目', '小學段考怎麼登分',
            '國中段考先帶哪些科目', '開段考怎麼加物理', '段考選不同年級會怎樣',
            '段考科目有沒有辦法國小國中高中不要顯示那麼多', '小一小二段考可以只考國語數學嗎',
        ], ['開新段考', '國語、數學', '國文、英文、數學', '加科目', '發布', '登分', '儲存', '既有場次', '主任能改']);
    }

    public function test_swipe_notifications_and_parent_chat_setup_are_not_bill_instructions(): void
    {
        $this->checkFirst([
            '到離班通知怎麼用 Telegram', 'Telegram 通知家長到班', '怎麼用 Telegram 通知家長離班',
            '可以用Telegram通知家長到班嗎', '用 TG 傳到離班通知', '家長怎麼綁 Telegram',
            '刷卡通知怎麼改用 Telegram', '家長沒收到 Telegram 到班通知', '到班通知還會發 LINE 嗎',
            '學生進出通知能改用 Telegram 嗎', '家長收不到 Telegram 刷退通知',
        ], [
            '家長通知管道', '優先用 Telegram 通知到班、離班', '預設關閉', '綁定 Telegram 通知',
            '監護人驗證', '10 分鐘', '/start 綁定碼', '私訊', '不另傳 LINE 或照片', '繳費單與收據另有開關',
        ]);
    }

    public function test_sibling_question_explains_the_preview_and_one_transfer_limit(): void
    {
        $this->checkFirst([
            '轉給手足的功能現在如何使用', '轉給手足在哪裡', '剩下的堂數可以給妹妹嗎',
            '手足轉讓怎麼操作', '哥哥剩下的課可以轉給弟弟嗎', '轉給手足可以只轉幾堂嗎',
            '合約調整怎麼轉給手足', '轉給手足找不到按鈕',
            '可以分兩次轉給不同手足嗎', '轉給手足後上課時間會一起過去嗎',
        ], [
            '課程查找', '合約／堂次調整', '同分校', '已繳清', '留空會轉出全部', '只能轉一次',
            '下一步：看金額', '確認轉給手足', '原收據不變', '另排課',
        ]);
        $this->checkFirst(['數學剩的堂數想轉英文'], ['同一學生', '跨科轉用']);
        $this->checkFirst(['兩個孩子能一起綁嗎'], ['綁定', '家長手機']);
    }

    public function test_cached_director_answers_are_not_returned_to_other_roles(): void
    {
        foreach ([
            '收完錢怎麼傳收據', 'Telegram 帳單通知怎麼開', '家長沒登記手機怎麼綁定', '段考科目怎麼選',
            '到離班通知怎麼用 Telegram', '轉給手足的功能現在如何使用',
        ] as $query) {
            $answer = $this->lookup($query)[0] ?? null;
            self::assertNotNull($answer, $query);
            foreach (['teacher', 'parent', 'super_admin', 'director'] as $role) {
                $titles = array_column($this->lookup($query, $role), 'title');
                self::assertSame(in_array($role, ['director', 'super_admin'], true), in_array($answer['title'], $titles, true), $query.' / '.$role);
            }
        }
    }
}
