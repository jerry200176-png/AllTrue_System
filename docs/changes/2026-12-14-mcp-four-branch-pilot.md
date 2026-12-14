## 2026-12-14 — 開放興隆、木柵、新店、大安主任連線 AI 唯讀工具（#6223）
<!-- release-notes: staff_update=staff-2026-12-14-mcp-four-branch-pilot -->

- 興隆、木柵、新店、大安四分校主任可用自己的 Claude 或 ChatGPT 連線 AllTrue（`/mcp`），查詢自己的分校身分、本人意見與建議進度，以及操作說明；不會修改任何資料，也不開放給其他分校或老師帳號。
- 沿用既有帳號密碼、分校權限與稽核紀錄；調離試點分校、停用帳號或在「個人資料 › 安全性」撤銷「AI 連線」會立即失效。
- 停用方式：設定 `MCP_ENABLED=false`（全部關閉）或清空 `MCP_ALLOWED_DIRECTOR_CAMPUS_IDS`（關閉分校範圍），或還原本 PR。
