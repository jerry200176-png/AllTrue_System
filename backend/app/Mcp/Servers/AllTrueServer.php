<?php

namespace App\Mcp\Servers;

use App\Mcp\StaffReadProduct;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('AllTrue')]
#[Version('1.0.0')]
#[Instructions('AllTrue 補習班管理系統。僅供查詢，用繁體中文回答。資料不足時說明限制，不推定工作已完成。')]
class AllTrueServer extends Server
{
    protected function boot(): void
    {
        $role = request()->attributes->get('auth_role');
        $this->tools = StaffReadProduct::tools(is_string($role) ? $role : '');
    }
}
