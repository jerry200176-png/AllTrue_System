## 2026-12-13 — feat(security): 網頁加上只記錄、不擋的 CSP（#6195）
<!-- release-notes: silent_ship=silent-2026-12-13-csp-report-only -->
<!-- silent-reason: 只記錄、不擋任何東西，畫面沒有變化 -->
- `index.html` 回應加 `Content-Security-Policy-Report-Only`。會被擋的來源由 `cspReports.js` 送到 Sentry 同一個 issue，只送被擋的來源網站，並拿掉 Sentry 預設附上的頁面網址與操作紀錄。
- 觀察一週。沒有誤報才另開 PR 討論改成強制；強制版曾在 2026-04-23 弄壞全站，而且列印視窗（`TuitionCollectionPage.vue` 的 `document.write`）用內嵌程式，強制前要先改掉。
