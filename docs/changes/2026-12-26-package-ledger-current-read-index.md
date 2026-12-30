## 2026-12-26 — fix(package): `currentLedger()` 改於 PHP 排序，避免 MySQL 鎖讀掃 PRIMARY 造成跨方案鎖等待
<!-- release-notes: silent_ship=silent-2026-12-26-package-ledger-current-read-index -->
<!-- silent-reason: 修正共用方案帳本鎖讀索引選擇回歸（#6687 後續），無介面或業務規則變更 -->

- `PackageDeductionService::currentLedger()` 移除 SQL `->orderBy('id')`，改為 `WHERE package_id = ?` 鎖讀後於 PHP 端 `->sortBy('id')->values()`，確保 InnoDB 走 `package_id` 索引、不掃描 `PRIMARY` 鎖到其他方案未提交列（修正 `PackageSlotCurrentReadTest` 1205 鎖等待）。
- 同步於 `PackageSlotCurrentReadTest` 鎖定 `package_session_ledger` 鎖讀查詢不得含 `ORDER BY`。
- 回滾：還原這個 PR；無資料庫變更。
