## 2026-12-25 — feat(checks): 夜間檢查加「上了課沒有點名紀錄」（#6590 第 8 項）
<!-- release-notes: silent_ship=silent-2026-12-25-nightly-taught-session-without-sign-in -->
<!-- silent-reason: 只有維運用的夜間檢查多數一個數字，教職員畫面不變 -->
- 每晚多數一個數字：12/1 起、已超過 2 天、狀態是已上課的堂次，沒有任何有效（未作廢）簽到紀錄的堂數（`taught_session_without_sign_in`）。這類堂次的兼職鐘點可能漏算（不是完整薪資稽核：正職依已核准評量算時數，不靠點名）。
- 只讀、只觀察（`enforced => false`），不會讓夜間檢查失敗，也不改任何資料。
- 驗證：`VerifyBugReproductionsTest`；項目清單 `SchedulerEvidence` 與 `scripts/nightly_bug_conditions.json` 同步。
- 回滾：還原這個 PR；沒有資料庫變更。
