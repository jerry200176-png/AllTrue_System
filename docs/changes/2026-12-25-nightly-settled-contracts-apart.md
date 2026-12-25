## 2026-12-25 — feat(checks): 夜間堂數對帳把早就結束的合約分開記（#6627）
<!-- release-notes: silent_ship=silent-2026-12-25-nightly-settled-contracts-apart -->
<!-- silent-reason: 只影響系統管理員的夜間檢查報告，主任和老師的畫面沒有改變 -->

- 已結束超過 60 天的合約改記在 `settled_contract_count_mismatch`，每天的 `mismatch_count` 只剩現行合約。
- 已停課、但結束未滿 60 天或查不到結束日的，另記在 `stopped_contract_other_mismatch`；以前完全沒有量。
- 每天的數字是 0、但舊合約有不符時，輸出和排程紀錄會寫出來，不再寫成全部相符。
- 比對搬到 `SessionDeductionMismatches`，規則不變；它也能列出單一分校的舊合約名單，之後接到資料檢查用。
- 不改任何堂數，沒有 migration。驗證：`NightlyReconcileTest`。
