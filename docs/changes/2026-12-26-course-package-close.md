## 2026-12-26 — feat(enrollment): 新增堂數共用方案整包結束路徑（預設預覽、可復原，#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-course-package-close -->
<!-- silent-reason: 新增後端維運與主任使用的共用方案整包結束 API，現有畫面與排課流程不變 -->
- 新增 `POST /api/v1/course-packages/{id}/close`（預設 `dry_run: true`，需明確傳 `dry_run: false` 才寫入），僅在「堂數制共用方案餘額為 0、無超用、無未來排課、無過期未點名課、歸屬與分校一致」時，一次將方案與未結案成員合約設為結束（`closed_reason=completed`），不動金額、費率、堂數、結束日與帳本。
- 每個新結案成員同步寫入 `student_class.closed` 稽核事件，搭配 `PUT /api/v1/course-packages/{id}`（`stop: false` 清除方案 `closed_reason`）與既有 `POST /api/v1/student-classes/{id}/pause`（`action: resume`）可完整復原。
- 不符合條件時逐項回傳拒絕原因（預覽回 200、執行回 422 且不寫入任何資料）。驗證：`CoursePackageCloseTest`。
