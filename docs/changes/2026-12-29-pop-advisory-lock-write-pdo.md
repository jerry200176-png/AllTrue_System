## 2026-12-29 — fix(ops): POP 與站內回報自動核准鎖固定走寫入連線（#6827 同家族根除）
<!-- release-notes: silent_ship=silent-2026-12-29-pop-advisory-lock-write-pdo -->
<!-- silent-reason: 內部維運排程 MySQL 連線鎖修復，無使用者畫面或操作流程變動 -->

- `PopOperationService`（執行排程與單筆鎖）與 `InappStandingPolicy`（自動核准鎖）的 MySQL `GET_LOCK`／`RELEASE_LOCK` 全部明確固定 `useReadPdo: false`，避免 Laravel sticky 讀寫分流在寫入後於另一條 PDO 釋放鎖造成連線層鎖外洩。
- 新增實庫 MariaDB sticky 讀寫連線回歸測試與全庫 `backend/app/` 靜態守護測試，防止日後任何新程式再漏掉 `useReadPdo: false`。
