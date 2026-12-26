---
visibility: silent_ship
---
- 新增僅限 `super_admin` 的 `POST /api/v1/admin/duplicate-sessions/p2-review/{groupId}/manual-resolve`（預設 `dry_run: true`，需帶鎖內產生的 `preview_token` 與明確 `dry_run: false` 才寫入），用於安全處理一般審核端點拒絕的 `manual_review` 重疊課群組；檢核三方學生／分校／方案帳本歸屬、多筆扣堂與團體方案共享扣堂邊界，實際回補與預覽不符即整組回滾。
- 新增專用稽核反向還原端點 `POST /api/v1/admin/duplicate-sessions/p2-review/{groupId}/manual-resolve/undo`（同樣預設 `dry_run: true`＋`preview_token`），依 `correlation_id` 稽核快照精確還原原堂次狀態／備註、`Stop` 與該次回補的帳本淨額，不復活歷史作廢簽到／學習紀錄、不憑空補扣零扣堂堂次。
