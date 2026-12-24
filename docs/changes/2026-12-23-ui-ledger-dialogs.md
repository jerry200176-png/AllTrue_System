## 2026-12-23 — refactor(ui): 學生帳務視窗的三個內層對話框與載入／錯誤提示改用共用元件（#4989）
<!-- release-notes: silent_ship=silent-2026-12-23-ui-ledger-dialogs -->
<!-- silent-reason: 只把學生帳務視窗內的「已登記，待確認入帳」「開立這期帳單」與載入中對話框換成共用版型，文字、按鈕與操作順序不變，教職員無需改變操作方式 -->
- `AccountingLedgerModal` 的「已登記，待確認入帳」與「開立這期帳單？」改用共用 `FormDialog`，載入中改用共用 `Dialog` 與骨架；右側面板模式下兩個提示改為置中，移除 `AtDialog`／`AtButton` 相依。
- 帳務載入中、讀取失敗、操作失敗、填寫原因區塊與底部「登記收款」改用共用 `Skeleton`、`Alert`、`Label` 與 `Button`，按鈕高度至少 44px，並刪除對應 scoped CSS。
- `FormDialog` 新增 `cancelTestid`，讓遷移時可保留取消鈕的測試掛鉤。
- 版面守門新增 `tuition-ledger-issue-dialog`；整個視窗外殼與其他區塊（要先處理、合約、帳單表、收款紀錄）留待後續切片。
