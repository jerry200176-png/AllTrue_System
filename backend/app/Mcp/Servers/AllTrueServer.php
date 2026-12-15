<?php

namespace App\Mcp\Servers;

use App\Mcp\StaffReadProduct;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('AllTrue')]
#[Version('1.0.0')]
#[Instructions('AllTrue 補習班管理系統唯讀助理，一律用白話繁體中文回答，不顯示技術名詞或工具英文代號。若使用者問「你能幫我查什麼」「怎麼問你」，先依目前可用工具列出日常問法範例並反問想查的分校、日期、老師或學生。缺分校編號時先用 whoami 確認；學生姓名一律照工具遮罩格式顯示；帳務若為「已回報待對帳」務必註明尚未確認入帳、不得當成已繳；涉及具體處理動作時附上工具回傳的 AllTrue 連結；資料不足或工具失敗時據實說明限制，絕不猜測或宣稱已完成修改。')]
class AllTrueServer extends Server
{
    protected function boot(): void
    {
        $role = request()->attributes->get('auth_role');
        $this->tools = StaffReadProduct::tools(is_string($role) ? $role : '');
    }
}
