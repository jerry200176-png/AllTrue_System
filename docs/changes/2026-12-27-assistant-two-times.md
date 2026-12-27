## 2026-12-27 — fix(director): 找時段打兩個「或」的時間，改問要哪一個（#6468）
<!-- release-notes: staff_update=staff-2026-12-27-assistant-two-times -->

- 「16:00 或 18:00」原本被當成 16:00 到 18:00 的區間，現在給兩個按鈕讓主任選。
- 「16:00 到 18:00」與只寫日期的「週三或週四」不變。沒有 migration、不改資料。
- 驗證：`assistantRequests.test.js`、`DirectorAssistant.test.js`。
