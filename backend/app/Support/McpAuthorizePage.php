<?php

namespace App\Support;

/** #6223 the AI-connector sign-in page as plain HTML (no Blade: this app has no compiled-view directory). */
final class McpAuthorizePage
{
    /** @param array{fatal?: string, clientName?: string, params?: array<string, mixed>, error?: ?string, host?: ?string} $d */
    public static function html(array $d): string
    {
        $body = isset($d['fatal'])
            ? '<h1>無法連線</h1><div class="error">' . e($d['fatal']) . '</div>'
            : '<h1>讓「' . e($d['clientName']) . '」連到 AllTrue</h1>'
                . '<p><b>未驗證的應用程式</b>：登入後會回到 <b>' . e((string) $d['host']) . '</b>。不是你剛剛要連的軟體，請直接關閉這一頁。</p>'
                . '<p>用你平常的 AllTrue 帳號登入，按「允許」。AI 之後能看到你的身分和可以看的分校、你自己送出的回報進度、使用說明，以及所屬分校今日點名摘要（僅限主任與管理員）；不會改任何資料。</p>'
                . (($d['error'] ?? null) ? '<div class="error">' . e($d['error']) . '</div>' : '')
                . '<form method="post" action="' . e(url('/oauth/authorize')) . '">'
                . collect($d['params'])->map(fn ($v, $k) => '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">')->implode('')
                . '<label for="account">帳號</label><input id="account" name="account" autocomplete="username" required>'
                . '<label for="password">密碼</label><input id="password" name="password" type="password" autocomplete="current-password" required>'
                . '<label for="role">身分（有多個身分才需要選）</label><select id="role" name="role"><option value="">自動</option>'
                . '<option value="director">主任</option><option value="teacher">老師</option><option value="super_admin">管理員</option></select>'
                . '<button class="allow" type="submit" name="action" value="allow">登入並允許</button>'
                . '<button type="submit" name="action" value="deny" formnovalidate>不允許</button></form>';

        return '<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>AllTrue 連線 AI</title><style>'
            . 'body{font:16px/1.6 system-ui,"Noto Sans TC",sans-serif;margin:0;background:#f6f7f9;color:#1c2430}main{max-width:420px;margin:0 auto;padding:24px 16px}'
            . 'h1{font-size:20px;margin:0 0 8px}label{display:block;font-size:14px;margin:12px 0 4px}'
            . 'input,select,button{width:100%;box-sizing:border-box;padding:12px;font-size:16px;border:1px solid #c8cfd9;border-radius:8px}'
            . 'button{margin-top:16px;border:0;cursor:pointer;background:transparent}button.allow{background:#1f6feb;color:#fff}'
            . '.error{background:#fdecec;color:#8a1c1c;padding:12px;border-radius:8px;margin-bottom:16px}</style></head><body><main>'
            . $body . '</main></body></html>';
    }
}
