## 2026-12-31 — sec(auth): 只採信 Cloudflare 與本機代理轉送的來訪位址
<!-- release-notes: silent_ship=silent-2026-12-31-trusted-proxy-ranges -->
<!-- silent-reason: 後端判斷來訪位址的設定，沒有畫面、按鈕或權限變動，正常登入的教職員與家長看不到差異 -->

- 登入次數限制與各項限次使用的來訪位址，改為只採信 Cloudflare 公布的位址段和本機代理轉送的標頭。
- 位址段集中在 `TrustProxies::CLOUDFLARE_RANGES`，附來源網址與抓取日期；Cloudflare 更新清單時只改這一處。
