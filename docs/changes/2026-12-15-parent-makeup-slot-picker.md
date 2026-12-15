## 2026-12-15 — 家長入口課表串接老師提供之補課時段自助挑選預約（`#6224`）

<!-- release-notes: staff_update=staff-2026-12-15-parent-makeup-slot-picker -->

- **完成 `#6224` 家長選補課時段閉環**：`ParentPortalController` 於課表堂次帶出 `LeaveWorkflowId`，並於 `ParentScheduleTab.vue` 新增 `ParentMakeupSlotPicker.vue`，串接既有 `GET /api/v1/parent/leave-cases/{id}/slots` 與 `POST /api/v1/parent/leave-cases/{id}/pick`（含防重送 `request_key` 與衝突重整）。
