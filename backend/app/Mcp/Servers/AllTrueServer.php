<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\MyReportsTool;
use App\Mcp\Tools\SearchHelpTool;
use App\Mcp\Tools\WhoamiTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('AllTrue')]
#[Version('1.0.0')]
#[Instructions('AllTrue 補習班管理系統的助理。只讀：用 search_help 查系統怎麼用，用 my_reports 看使用者自己回報的進度，用 whoami 看使用者的身分與分校。用繁體中文回答。')]
class AllTrueServer extends Server
{
    protected array $tools = [WhoamiTool::class, SearchHelpTool::class, MyReportsTool::class];
}
