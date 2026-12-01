## 2026-12-02 — chore(ops): POP 移除加購堂數時補建的過去堂次（in-app #619、#620，尚未執行）
<!-- release-notes: silent_ship=silent-2026-12-02-pop-backfilled-past-lessons-5803 -->
<!-- silent-reason: 只新增一個受審批的內部 POP 操作與測試，尚未對正式站執行（需 Jerry 審核），教職員看不到差異 -->
- 新 POP 操作 `backfilled-past-lessons-removal-5803`：以前加購堂數時，系統會把課程過去空著的每週時段補成「已完成」的堂次，並附一份空白待填評量；這些課其實沒上。操作只刪除沒被動過、課程本來就有更早堂次、沒有點名／扣堂／代課／薪資等任何紀錄指向、評量完全空白的那些堂次與評量；其他列出來給人看、不動。堂數、扣堂紀錄、金額、繳費都不寫。先試跑看筆數，Jerry 核准同一份摘要後才執行；執行紀錄保留整列資料；沒有正式站的一鍵回復，要還原需另開一個經 Jerry 審核的操作。Runbook：`docs/incidents/RM-BACKFILLED-PAST-LESSONS-5803.md`。Refs #5803 #5804
