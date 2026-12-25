## 2026-12-25 — refactor(ui): 學生帳務視窗的帳單、收款時間線、已刪除課程備註與收款紀錄改用共用元件（#4989）
<!-- release-notes: silent_ship=silent-2026-12-25-ui-ledger-invoices -->
<!-- silent-reason: 只把學生帳務視窗下半部換成共用表格、狀態標籤與按鈕，文字、金額、按鈕與操作順序不變，教職員無需改變操作方式 -->
- `AccountingLedgerModal` 的帳單表改用 `components/ui/table`：每張帳單逐筆堆疊（標題與期間、應繳日／應收／已收／未繳、狀態、操作），手機直向不需左右捲動，展開鈕至少 44px 並改用 Lucide 圖示。
- 帳單、收款時間線與收款紀錄的狀態改用共用 `StatusBadge`；更正帳單、作廢、查看收據、收錯帳單、展開上課日等操作改用共用 `Button`（44px）。
- 收款時間線與收款紀錄改成細線分隔的清單，不再有卡片內的卡片；多收的收款以警示底色標出。
- 區塊標題的收合鈕改用 Lucide 圖示；說明文字改用共用字級，不再使用小字。
- 刪除帳單表、時間線、收款紀錄、狀態標籤與空白提示的 scoped CSS；測試掛鉤（`ledger-table`、`ledger-detail-row`、`ledger-timeline__list`、`data-ledger-action="danger"`）保留。
- 版面守門新增 `tuition-ledger-invoices`；視窗外殼（側邊面板）留待下一切片。
