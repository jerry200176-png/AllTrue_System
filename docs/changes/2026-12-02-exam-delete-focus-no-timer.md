## 2026-12-02 — fix(exam): 刪除段考要填原因時，改成畫面更新後立刻把游標放進原因欄
<!-- release-notes: silent_ship=silent-2026-12-02-exam-delete-focus-no-timer -->
<!-- silent-reason: 游標一樣會跳到原因欄，使用者看不出差別；只是不再用 0.1 秒的計時器，修掉 CI 偶發的 document is not defined。 -->

- `ExamGradesPage.vue`：原本用 `setTimeout(…, 100)` 放游標，頁面關掉後計時器還會跑。測試結束、畫面環境收掉後才觸發，就讓整個前端測試工作失敗（3082 個測試都過、卻多 1 個未處理錯誤）。改用 `nextTick`。
