## 2026-12-02 — fix(attendance): 待補點名按「查詢」不再重複加列（in-app #632）
<!-- release-notes: silent_ship=silent-2026-12-02-makeup-query-append -->
<!-- silent-reason: 待補點名按「查詢」時同一堂課會重複出現的畫面問題修正，資料沒有變動，主任不需要改變操作 -->
- `AttendancePage.vue` 的「查詢」按鈕把點擊事件當成頁碼傳進 `fetchMakeupSessions(page = 1)`，結果走到「載入更多」的附加分支；改成不帶參數呼叫。全站同型按鈕已掃過，沒有其他案例。Closes #5849
