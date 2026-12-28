## 2026-12-29 — feat(mcp): 允許 Muse 用 OAuth 登入唯讀 AI 接口（#6797）
<!-- release-notes: silent_ship=silent-2026-12-29-muse-connect -->
<!-- silent-reason: 只放行 Muse 的登入回傳網址，畫面不變；正式站實際連過一次後再補說明頁與公告 -->
- 只多放行一個完整網址（Meta 的 `agent.meta.ai` 回傳頁），不用萬用字元；相似網址仍拒絕。
- 誰能連、能查什麼、姓名遮罩都不變。說明頁等正式站用 Muse 實際連過一次再補。
- 測試：`McpConnectorTest`。
