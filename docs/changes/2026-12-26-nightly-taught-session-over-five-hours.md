## 2026-12-26 — feat(checks): 夜間檢查加「已上課但單堂超過 5 小時」（#6590 第 4 項）
<!-- release-notes: silent_ship=silent-2026-12-26-nightly-taught-session-over-five-hours -->
<!-- silent-reason: 只有維運用的夜間檢查多數一個數字，教職員畫面不變 -->
- 每晚多數一個數字：已上課（出席／完成／遲到）、下課晚於上課、但單堂超過 5 小時的堂數，常見原因是下課時間打錯，會讓鐘點多算（`taught_session_over_five_hours`）。下課不晚於上課的另由 `taught_session_end_not_after_start` 數。
- 只讀、只觀察（`enforced => false`），不會讓夜間檢查失敗，也不改任何資料。
- 驗證：`VerifyBugReproductionsTest`；項目清單 `SchedulerEvidence` 與 `scripts/nightly_bug_conditions.json` 同步。
- 回滾：還原這個 PR；沒有資料庫變更。
