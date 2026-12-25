## 2026-12-25 — fix(mcp): 連接 AI 的「允許」頁列出 AI 實際查得到的資料 (#6223)
<!-- release-notes: staff_update=staff-2026-12-25-mcp-consent-list -->
- 以前「允許」頁只寫身分分校、回報進度、使用說明和今日點名；主任實際開放的還有班務總覽、老師空檔、學生現況、請假補課名單和每月帳單。
- 現在頁面分「每個帳號」和「主任和管理員」逐項列出，內容和伺服器開放的工具出自同一份清單（`StaffReadProduct::READS`）。新增工具沒寫這一行，測試會失敗。
- 開放的資料、可連線的人、登入和密碼都沒有變。
- 驗證：`McpConnectorTest::test_the_sign_in_page_lists_every_read_the_server_really_gives_each_role`。
- 回滾：還原這個 PR；沒有資料庫變更。
