## 2026-12-26 — feat(scheduling): 新增重疊課 manual_review 群組的管理員處理路徑（預設預覽、可復原，#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-duplicate-manual-review-resolve -->
<!-- silent-reason: 僅新增系統管理員專用的重疊課 manual_review 處理 API，現有主任畫面與審核規則不變 -->
- 新增 `POST /api/v1/admin/duplicate-sessions/p2-review/{groupId}/manual-resolve`（限 `super_admin`，預設 `dry_run: true` 僅預覽），供系統管理員指定保留合約與理由處理一般路徑回 422 的 `manual_review` 重疊課群組。
- 預覽列出將取消的堂次與將沖回的扣堂紀錄；若任一待取消堂次仍有有效簽到或有效學習紀錄、所屬合約已鎖定結算或無法復原，整組直接拒絕且零寫入。
- 寫入時驗證每筆取消堂次皆具備可復原的 `ScheduleAuditLog` 並記下 `SecurityAuditEvent`，取消的堂次可由既有 `POST /api/v1/class-sessions/{id}/restore` 還原。驗證：`DuplicateSessionManualResolveTest`。
