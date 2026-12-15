## 2026-12-15 — 新店分校（9）預設啟用 `#6224` 老師接手請假補課試點

<!-- release-notes: staff_update=staff-2026-12-15-xindian-leave-pilot-on -->

- **新店分校試點預設啟用（`#6224`）**：`config/leave_teacher.php` 將 `LEAVE_TEACHER_STAGE_CAMPUS_IDS` 預設值設為 `9`（新店分校，沿用與 TrueFit／MCP 相同的無需手動編輯伺服器環境變數方式），其餘分校維持關閉不受影響，且仍可透過環境變數即時停用。
