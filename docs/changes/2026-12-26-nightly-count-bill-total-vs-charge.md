## 2026-12-26 — feat(checks): 夜間檢查加「堂數課單一未收足帳單金額與合約費用不符」（#6590 第 2 項）
<!-- release-notes: silent_ship=silent-2026-12-26-nightly-count-bill-total-vs-charge -->
<!-- silent-reason: 只有維運用的夜間檢查多數一個數字，教職員畫面與功能不變 -->
- 每晚多數一個數字：非共用方案堂數課（不含輔導課、免繳、退費）僅有一張有效、無明細、尚未依 `Payment` 收足的正額帳單，且帳單金額與合約費用不符的筆數（`count_bill_total_vs_contract_charge`）。
- 只讀、只觀察（`enforced => false`），不會讓夜間檢查失敗，也不改任何資料。
- 驗證：`VerifyBugReproductionsTest`；項目清單 `SchedulerEvidence` 與 `scripts/nightly_bug_conditions.json` 同步。
- 回滾：還原這個 PR；沒有資料庫變更。
