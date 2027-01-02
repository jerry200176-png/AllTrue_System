## 2027-01-02 — fix(ui): 夜間模式共用外框與透明按鈕文字改用 foreground token（#6993）
<!-- release-notes: silent_ship=silent-2027-01-02-dark-mode-outline-button-contrast -->
<!-- silent-reason: 修正夜間模式下共用按鈕吃到瀏覽器預設黑字的可讀性缺陷，不變動操作流程與功能。 -->

- `frontend/src/ui.css`：新增零特異度 `:where(button[data-slot]) { color: var(--ui-foreground); }`，修正無 Tailwind preflight 時共用外框與透明按鈕（學生管理、帳務中心「登記收款」、今日工作台等）在夜間模式回落至瀏覽器預設黑字（對比 1.18 → 14.48）的問題，同時不覆蓋 `.action-btn.leave`／`.action-btn.attendance` 等具語意文字色的外框按鈕。
- `frontend/src/lib/tokenContrast.test.js` 與 `frontend/e2e/students-list-clarity.spec.js` 新增共用按鈕零特異度繼承檢查與夜間模式實測對比 ≥ 4.5 驗收。
