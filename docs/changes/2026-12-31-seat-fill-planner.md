## 2026-12-31 — feat(seat-fill): 每晚可以排出補位建議，預設關閉（#6468）
<!-- release-notes: silent_ship=silent-2026-12-31-seat-fill-planner -->
<!-- silent-reason: 開關預設關閉、分校名單是空的，不會自動執行；主任和老師看到的畫面都沒有變 -->

- 新增後台指令 `seat-fill:plan`，替開放的分校列出補位建議。每一筆都先過原本的衝堂檢查，沒過的不列。
- 只列建議：不排課、不寫入資料、不發訊息。開關關閉時不會排進每晚的工作。沒有 migration。
