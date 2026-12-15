## 2026-12-15 — 主任 AI 助理新增學生現況、請假待補課與帳務狀態唯讀查詢

<!-- release-notes: staff_update=staff-2026-12-15-director-ai-student-tools -->

- **上架 `student_snapshot`、`leave_and_makeup_list`、`billing_status_lookup`（`#6223`、`FSD-2026-12-15-MCP-MASKED-STUDENT`）**：四校試點主任與總部管理員現可透過外部 AI 助理唯讀查詢單一學生在學課程／排課／請假／帳務摘要、請假與待補課名單，以及當月已確認入帳／已回報待對帳／未繳狀態。
- **個資遮罩與 `#5187` 帳務口徑**：學生姓名固定遮罩（如 `王○明（#編號）`），不回傳電話、家長姓名、帳號後五碼或備註；已回報待對帳嚴格標為 `pending_reconciliation`，不計入已繳。
