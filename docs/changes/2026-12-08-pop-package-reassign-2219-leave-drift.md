## 2026-12-08 — fix(ops): 補齊學生 2219 單案 POP 對 5339 請假堂次 52819 與順延補課 52963 的清理
<!-- release-notes: silent_ship=silent-2026-12-08-pop-package-reassign-2219-leave-drift -->
<!-- silent-reason: 只調整受審批單案 POP 策略之前置檢核與清理清單，未更動任何教職員介面與正式資料 -->
- 配合 2026-12-07 19:05 誤開課 `5339` 堂次 `52819` 已標記為 `leave`（產生簽到 `22138` 並自動順延補課 `52963` 至 `2027-01-25`），更新 `ExactPackageReassign2219Strategy` 以一併取消 `52819` 與 `52963`、作廢未扣堂簽到 `22138` 並寫入執行前快照與漂移檢核。Runbook：`docs/incidents/RM-PACKAGE-REASSIGN-2219.md`。
