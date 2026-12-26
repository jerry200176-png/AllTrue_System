## 2026-12-26 — feat(ops): 夜間檢查補齊共用方案少扣堂 package_under_debit（#6590 第 8 項）
<!-- release-notes: silent_ship=silent-2026-12-26-nightly-package-under-debit -->
<!-- silent-reason: 僅新增夜間資料品質只讀觀察檢查，不影響教職員畫面或正式寫入 -->

- 於 `bugs:verify-reproductions` 新增只讀觀察條件 `package_under_debit`（`enforced: false`），檢查 2026-04-15 共用方案帳本啟用後的堂數制共用方案已上課堂次／團班時段是否缺少 `package_session_ledger` 淨扣堂。
- `completed` 堂次可能是刻意不扣（刷卡配對、搬進方案的未扣堂次；是否扣堂尚待帳務決定），只有課程帳本仍有扣堂、方案帳本卻沒有時才計入。
- 團班方案依 FR-003 以 `(package_id, SessionDate, HH:MM)` 單一時段計一次，排除月結與停用方案；同步登記 `SchedulerEvidence::BUG_CONDITION_CODES`、`scripts/nightly_bug_conditions.json` 與回歸測試。
- 回滾：還原這個 PR；無資料庫變更、無寫入路徑。
