## 2026-12-25 — feat(checks): 夜間檢查加「帳單淨收款小於 0 或超過帳單金額」（#6590 第 4 項）
<!-- release-notes: silent_ship=silent-2026-12-25-nightly-invoice-net-payment -->
<!-- silent-reason: 只有維運用的夜間檢查多數一個數字，教職員畫面不變 -->
- 每晚多數一個數字：有效帳單的收款加沖銷後，小於 0 或大於帳單總額的張數（`invoice_net_payment_out_of_range`）。作廢、取消的帳單不算。
- 只讀、只觀察（`enforced => false`），不會讓夜間檢查失敗，也不改任何資料。
- 驗證：`VerifyBugReproductionsTest`；項目清單 `SchedulerEvidence` 與 `scripts/nightly_bug_conditions.json` 同步。
- 回滾：還原這個 PR；沒有資料庫變更。
