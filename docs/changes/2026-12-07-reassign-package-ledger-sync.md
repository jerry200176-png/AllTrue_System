## 2026-12-07 — fix(scheduling): 堂次改派合約同步更新多科方案帳本（`package_session_ledger`）
<!-- release-notes: silent_ship=silent-2026-12-07-reassign-package-ledger-sync -->
<!-- silent-reason: 修補改派堂次合約時多科方案帳本未同步更新的後端資料一致性缺口，教職員畫面無變動 -->
- 新增 `PackageDeductionService::hasPackageDebit()` 與 `PackageDeductionService::syncReassignedSession()`，讓 `ClassSessionContractReassigner::reassign()` 在同一交易內於首次一般讀取前先依 `StudentClass → course_packages` 順序鎖定方案，並依既有權威扣堂證據同步更新來源與目標多科方案的 `package_session_ledger` 與餘堂（保留未扣堂 `completed` 堂次、保留僅於方案帳本扣堂的 `absent` 補登堂次、保留 FR-003 同槽繼承，且 `dry_run` 完整回滾）。
