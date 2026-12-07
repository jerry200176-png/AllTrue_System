## 2026-12-07 — fix(ops): 堂次改派同步多科方案帳本 + 學生 2219 多科方案重建與合開繳費單 POP（尚未執行）
<!-- release-notes: silent_ship=silent-2026-12-07-pop-package-reassign-2219 -->
<!-- silent-reason: 修正堂次改派合約時同步更新多科方案帳本的後端缺口，並新增受審批的內部單案 POP 操作（尚未對正式站執行，需 Founder 核准），教職員畫面無變動 -->
- 修正 `ClassSessionContractReassigner` 與 `PackageDeductionService::syncReassignedSession()`：當改派堂次的來源或目標合約屬於多科方案（`CoursePackage`）時，於同一交易內鎖定方案並同步更新 `package_session_ledger` 與方案餘堂（含 FR-003 同槽去重與 dry-run 完整回滾）。
- 新增單案 POP 操作 `package-reassign-2219-20261207`：依 Founder 2026-12-07 指示，清理誤開之 `5319`/`5339`（含重複 `11/30` 堂次 `52818` 與空白待審評量 `28420`）及 3 筆過期殘留堂次，建立 16 堂多科方案（`$1,650/堂`，未來各排 7 堂），將 `11/28`（`48480`）與 `11/30`（`48876`）連同已核准評量改派入新方案（新方案為已用 2／剩 14，舊方案 `170` 結案於 16/16），並透過 `InvoiceIssuer` 合開一張未繳 `$26,400` 繳費單。Runbook：`docs/incidents/RM-PACKAGE-REASSIGN-2219.md`。
