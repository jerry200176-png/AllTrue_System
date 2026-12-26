---
visibility: silent_ship
---
- 新增 `POST /api/v1/course-packages/{id}/close`（預設 `dry_run: true`，需帶鎖內產生的 `preview_token` 與明確 `dry_run: false` 才寫入），僅在「堂數制共用方案餘額為 0、無超用、無未來排課、無過期未點名課、歸屬與分校一致」時，一次將方案與未結案成員合約設為結束（未收清保留 `settled_pending`），不動金額、費率、堂數、結束日與帳本。
- 新增專用反向還原端點 `POST /api/v1/course-packages/{id}/close/undo`（同樣預設 `dry_run: true`＋`preview_token`），依 `correlation_id` 稽核快照精確還原該次整包結案改動的 `stop` 與 `closed_reason`，絕不觸動歷史取消堂次、結束日或帳本。
