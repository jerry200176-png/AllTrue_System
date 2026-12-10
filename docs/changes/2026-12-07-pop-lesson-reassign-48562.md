## 2026-12-07 — fix(ops): POP 單案更正——堂次 48562 改派至輔導合約 4955（尚未執行）
<!-- release-notes: silent_ship=silent-2026-12-07-pop-lesson-reassign-48562 -->
<!-- silent-reason: 只新增一個受審批的內部單案 POP 操作與測試，尚未對正式站執行（需 Jerry 核准），教職員看不到差異 -->
- 新 POP 操作 `lesson-reassign-48562-20261207`：依 Founder 2026-12-07 指示，將 2026-11-09 週一 16:00–18:00 堂次（`ClassSession 48562`）連同點名、評量與扣堂紀錄，透過既有 `ClassSessionContractReassigner` 從付費合約 `4804` 改派至免費輔導合約 `4955`，同步移除原跨日調課 `schedules`（`16255`/`16256`）、補回 `4804` 的 `2026-12-30` 排課、取消 `4955` 尾端多出的 `2027-01-11`（`50243`）並重算兩邊已用／剩餘堂數；不異動任何帳單或金額欄位。先試跑核對摘要後，由 Jerry 於 `production-activation` 核准才由 Pi 執行；執行紀錄保留完整修改前快照，無一鍵回復（還原需另開經審核的 POP 操作）。Runbook：`docs/incidents/RM-LESSON-REASSIGN-48562.md`。
