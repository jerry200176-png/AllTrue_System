## 2026-12-25 — fix(ui): 更多系統英文錯誤提示改成中文（TD-082，#6541）
<!-- release-notes: silent_ship=silent-2026-12-25-td082-api-error-copy -->
<!-- silent-reason: 只是少數錯誤提示的文字從英文換成中文，沒有任何流程或規則改變 -->

- 老師和主任遇到「請求資料有誤」「找不到課程包」「找不到通知」「找不到家長綁定」「這一輪目前不能輸入成績」等情況時，提示改為中文，不再顯示英文原文。
- 只改提示文字，沒有 migration。驗證：`HttpFailureMessage.test.js`。
