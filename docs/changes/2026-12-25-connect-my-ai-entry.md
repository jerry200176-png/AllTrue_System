## 2026-12-25 — feat(ai): 主任首頁可直接連接自己的 Claude 或 ChatGPT (#6223)
<!-- release-notes: staff_update=staff-2026-12-25-connect-my-ai -->
- 依據：負責人 12/25「主任用自己的 AI 先不要假設他們都用免費，我想要都能接」。
- 首頁加「連接我的 AI」，只有可以連線的帳號看得到，按下直接到個人中心的 AI 分頁。
- Claude：一顆按鈕開官方的預填連結（名稱「全真」、網址已填好）。ChatGPT：複製網址＋三步；寫明 Business、Enterprise 由管理者新增，Plus、Pro 還不確定（官方兩頁說法不一）。Gemini：Google 只開放美國英文版，寫明台灣目前無法連接，沒有按鈕。
- 更正兩個過時的設定連結與路徑（ChatGPT 改到 Plugins、Claude 改到 Customize › Connectors）。
- 登入、權限和伺服器都沒有改。
- 驗證：`AiConnect.test.js`、`McpConnectorPanel.test.js`。
- 回滾：還原這個 PR。
