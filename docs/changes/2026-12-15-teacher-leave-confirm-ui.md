## 2026-12-15 — 教學工作台新增老師請假確認與提供補課時段介面（`#6224`）

<!-- release-notes: staff_update=staff-2026-12-15-teacher-leave-confirm-ui -->

- **串接 `#6224` 老師請假確認流程**：於 `TeacherHomePage.vue` 掛載 `TeacherLeaveConfirmCard.vue`，串接既有 `GET /api/v1/leave-cases/pending` 與 `POST /api/v1/leave-cases/{id}/teacher-confirm`，讓試點分校老師可直接確認請假並提供 1–5 個可補課時段（含防重送 `request_key` 與撞課錯誤提示）；無待處理案件時自動隱藏。
