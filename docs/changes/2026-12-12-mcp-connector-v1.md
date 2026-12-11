## 2026-12-12 — feat(ai): MCP 伺服器 v1，主任用自己的 AI 連 AllTrue（#6223，預設關閉）
<!-- release-notes: silent_ship=silent-2026-12-12-mcp-connector-v1 -->
<!-- silent-reason: 預設關閉的新入口，只有開關與白名單內的帳號才能連，教職員看不到任何差異；正式啟用另需 Founder 核准 -->
- 新增 `/mcp` 與簡易 OAuth 登入（PKCE），權杖是 auth_tokens 的 `mcp` 範圍，只能用在 /mcp，不能打 App 的 API。
- 三個唯讀工具：whoami（角色與分校）、search_help（教職員版本更新）、my_reports（自己的回報進度），每次呼叫寫一筆稽核。
- 開關 `MCP_ENABLED`（預設 false）加 `MCP_ALLOWED_USER_IDS` 白名單；新增兩張表與 auth_tokens 四個可空欄位，不動既有資料。
