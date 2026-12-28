## 2026-12-28 — refactor(ui): 學生帳務視窗外殼改用共用側邊面板（#4989）
<!-- release-notes: silent_ship=silent-2026-12-28-ui-ledger-sheet-shell -->
<!-- silent-reason: 只把視窗外殼換成共用側邊面板，內容、欄位、金額與操作不變；面板仍從右側滑出、手機全寬，教職員無需改變操作方式 -->
- `AccountingLedgerModal` 的外殼改用共用 `Sheet`：右側面板最寬 720px，手機全寬並停在底部導覽上方；焦點陷阱、Esc、遮罩點擊關閉由 Reka UI 處理，移除自製的 Tab 迴圈與整段 scoped CSS。
- 登記收款的右側面板流程（`sheetEntry`）維持原行為：學生帳務在背景保持掛載但隱藏，內層的確認、收據與開帳單視窗各自成為獨立圖層。
- 標題改用 `SheetTitle`（`#ledger-modal-title` 與 `aria-labelledby` 保留）；標題列的上一位／下一位／關閉按鈕與 `ledger-*` 測試掛鉤保留，內建的第二個關閉鈕隱藏。
- 面板內「登記收款」固定底欄改用工具類別；版面守門新增 `tuition-ledger-sheet-shell`。
- 22 個把學生帳務當根元素掛載的單元測試改用 `teleport` stub（只換掛載設定，斷言不變）。
- 共用 `SheetContent` 新增選填的 `overlayClass`；學生帳務降一層（`--ds-z-overlay`），讓頁面層級的對話框（意見與建議）疊在它上面。
- 舊的 `ActionMenu`（•••）從對話框內開啟時，選單改傳送到該對話框，不再被 modal 的焦點鎖與滑鼠鎖擋住。
- 學生帳務現在是 modal：背後頁面對讀屏隱藏（符合一般 modal 行為），三支 e2e 以 `includeHidden` 查頁首。
