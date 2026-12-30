## 2026-12-27 — refactor(ui): 學生帳務視窗移除最後一個舊說明元件（#4989）
<!-- release-notes: silent_ship=silent-2026-12-27-ui-ledger-why-disclosure -->
<!-- silent-reason: 只把「為什麼？」說明改成原地展開、共用方案提示改成一行文字，文字內容與操作不變，教職員無需改變操作方式 -->
- `AccountingLedgerModal` 的「為什麼？」改用原生展開（44px 點按區、Lucide 箭頭、減少動態時不轉動），說明在原位下推，不再浮在金額上方。
- 「共用方案」提示改成課程區上方的一行文字，不再藏在 ⓘ 後面。
- 移除最後一個 `AtHelpDisclosure` import，`AccountingLedgerModal` 移出 `ui-legacy-pages.json`；測試掛鉤（`ledger-conclusion`、`ledger-package-batch-note`、`summary[aria-label="為什麼？"]`）保留。
- 版面守門新增 `tuition-ledger-why`；視窗外殼（改用 `Sheet`）留待下一切片。
