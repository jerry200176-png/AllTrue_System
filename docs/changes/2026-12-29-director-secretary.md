## 2026-12-29 — feat(mcp): 主任 AI 新增「今天四件事」唯讀工具 (#6797 第一片)
<!-- release-notes: staff_update=staff-2026-12-29-director-secretary -->
- 主任與總部管理員的 AI 助理多一個 `director_secretary`：今天的課與點名狀態、堂數快用完該續課的課、家長在 LINE 提過排課／請假／補課但課表還沒變動的、提過費用但還沒開單或收款的。每一項有遮罩姓名、一句白話、多久前和 AllTrue 連結。
- 續課名單直接用帳務中心的「續課待處理」那幾列（`/alerts/tuition` 加 `BillRowText`），沒有第二個門檻。
- 後兩段是比對事實：系統不知道主任在 LINE 官方帳號答應了什麼，只看家長提過之後，有沒有人動過這位學生的課、開過繳費單或登記收款。系統自動補的課和老師點名不算。
- 分校沒開家長訊息時，後兩段說「還沒開啟」，總數是空的，不會變成 0 件。
- 不呼叫模型、不新增資料表、不傳訊息、不改路由；家長訊息原文不會離開系統。
- 驗證：`DirectorSecretaryTest`、`McpConnectorTest`、`TuitionListCountsTest`。
- 回滾：還原這個 PR；沒有資料庫變更。
