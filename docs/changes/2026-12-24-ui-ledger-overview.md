## 2026-12-24 — refactor(ui): 學生帳務視窗的標題列、未繳摘要、「要先處理」與「合約」區塊改用共用元件（#4989）
<!-- release-notes: silent_ship=silent-2026-12-24-ui-ledger-overview -->
<!-- silent-reason: 只把學生帳務視窗上半部換成共用按鈕、提示與字級，文字、按鈕與操作順序不變，教職員無需改變操作方式 -->
- `AccountingLedgerModal` 標題列的上一位／下一位學生與關閉鈕改用共用 `Button` 與 Lucide 圖示（44px），標題跟隨三種字級。
- 未繳摘要改用共用字級，未繳金額用危險色；舊資料多收提示改用共用 `Alert`。
- 「要先處理」改成以細線分隔的清單，每筆的操作（移到正確帳單、撤銷、回報給總部）與「還有 N 項」、「已結清的舊合約」改用共用 `Button`；「合約」標題與說明改用共用字級。測試掛鉤保留，撤銷鈕另加 `data-ledger-action="danger"`、「還有 N 項」加 `data-testid="ledger-exceptions-more"`。
- 刪除標題列、步進鈕、關閉鈕、未繳摘要與合約清單的 scoped CSS。
- 版面守門新增 `tuition-ledger-overview`；視窗外殼（側邊面板）、帳單表與收款紀錄留待後續切片。
