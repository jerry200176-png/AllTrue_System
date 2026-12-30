---
name: verify
description: 用假資料把 AllTrue 前端真的開起來，走主任最常用的 5 個畫面並看截圖。改了 frontend/ 的畫面，commit 前使用。
---

# 驗證：把畫面真的打開看

只改文件、測試或 `backend/` 時跳過（這裡不跑後端；後端用 `alltrue-testing` 的 PHPUnit 指令）。

用的是 repo 既有的 PR 預覽版（`frontend/preview/`）：真的 App，加上瀏覽器內的假 API。不需要 `.env`、帳號密碼或資料庫，
也不連正式機或 staging（下面的指令看到任何外部連線就算失敗）。

## 1. 打包（約 20 秒）

```bash
cd "$(git rev-parse --show-toplevel)/frontend" && npm run build:preview
```

沒有 `node_modules` 時，先跑 `CLAUDE_CODE_REMOTE=true bash .claude/hooks/session-start.sh`（只限雲端 session）。

## 2. 開 5 個畫面（約 10 秒，跑完自己關掉伺服器）

一樣在 `frontend/` 執行。不要跑 `playwright install`，用容器內建的 Chromium。

```bash
node --input-type=module <<'JS'
import { existsSync, mkdtempSync } from 'node:fs';
import { preview } from 'vite';
import { chromium } from 'playwright';
const U = 'http://127.0.0.1:5190', dir = mkdtempSync('/tmp/verify-'), exe = '/opt/pw-browsers/chromium_headless_shell';
const server = await preview({ configFile: 'vite.preview.config.js', preview: { host: '127.0.0.1', port: 5190, strictPort: true } });
const browser = await chromium.launch(existsSync(exe) ? { executablePath: exe } : {});
const page = await browser.newPage({ viewport: { width: 1280, height: 1200 }, timezoneId: 'Asia/Taipei' });
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
page.on('request', (r) => { if (/^(http|ws)/.test(r.url()) && !r.url().startsWith(U)) errors.push(`外部連線 ${r.url()}`); });
const screens = [
  ['今日工作台', 'director', ['主任助理', '去點名', '今天待點名']],
  ['班級行事曆', 'calendar', ['班級行事曆 / 課表', '王小明'], '週檢視'],
  ['出缺勤', 'attendance', ['今日待點名堂次（2）', '測試學生乙']],
  ['學生管理', 'students', ['本分校 8 人', '測試學生01']],
  ['帳務中心', 'tuition-collect', ['到今天未收', '目前顯示 1 筆']],
];
let bad = 0;
await page.goto(U);
await page.getByRole('link', { name: '主任', exact: true }).click(); // 登入頁的示範入口
for (const [name, key, texts, click] of screens) {
  errors.length = 0;
  try {
    if (key !== 'director') await page.goto(`${U}/?app_page=${key}`);
    if (click) await page.getByRole('button', { name: click, exact: true }).click();
    for (const t of texts) await page.getByText(t).first().waitFor({ timeout: 10000 });
    await page.getByText('正在進入教務管理系統').waitFor({ state: 'hidden', timeout: 10000 }); // 登入後的歡迎畫面
  } catch (e) { errors.push(e.message.split('\n')[0]); }
  await page.screenshot({ path: `${dir}/${key}.png` });
  console.log(errors.length ? 'FAIL' : 'OK  ', name, `${dir}/${key}.png`, errors.join(' | '));
  bad += errors.length;
}
await browser.close();
server.httpServer.close();
process.exitCode = bad ? 1 : 0;
JS
```

## 3. 打開截圖看，再和這張表對

| 畫面 | 正常的樣子 |
|---|---|
| 今日工作台 | 「主任助理」輸入框、「今天的課」1 堂與「去點名」、右邊「今天要處理」清單有數字 |
| 班級行事曆 | 按「週檢視」後，週一有測試學生甲、週三有王小明的課卡 |
| 出缺勤 | 「今日待點名堂次（2）」，兩位測試學生各有到班／遲到／請假與「點名」 |
| 學生管理 | 「本分校 8 人」，列出測試學生01 起的名單、年級與堂數 |
| 帳務中心 | 上方三個數字、測試學生甲一列「需核對」、有「核對」按鈕 |

每張左下角都要有「預覽・假資料」。假 API 沒有做的端點，畫面會說載入失敗，這是目前的正常狀態：工作台的
「待補點名、重疊課程還沒確認」，出缺勤的「無法載入老師的更正申請」和「無法更新出缺勤紀錄」。多出別的紅字才是問題。

改的不是這 5 頁，就在 `screens` 加一行：`app_page` 的代號查 `frontend/src/lib/navigationRegistry.js`。
老師或家長的畫面，把「主任」入口換成「老師」或「家長」。

全部 OK 只代表畫面打得開、假資料排得出來；不代表後端、權限或金額正確，也不取代 CI。
