## 2027-01-02 — fix(ui): 夜間模式共用外框與透明按鈕文字改用 foreground token（#6993）
<!-- release-notes: silent_ship=silent-2027-01-02-dark-mode-outline-button-contrast -->
<!-- silent-reason: 修正夜間模式下共用按鈕吃到瀏覽器預設黑字的可讀性缺陷，不變動操作流程與功能。 -->

- `frontend/src/components/ui/button/index.js`：`outline` 與 `ghost` 變體補上 `tw:text-foreground`，修正學生管理、帳務中心「登記收款」與今日工作台等外框按鈕在夜間模式呈現黑字深底（對比 1.18 → 14.78）的問題。
- `frontend/src/ui.css`：`button[data-slot]` 補 `color: inherit;`，避免無 Tailwind preflight 時其他 shadcn-vue 按鈕元件回落至瀏覽器預設黑字。
- `frontend/src/lib/tokenContrast.test.js` 與 `frontend/e2e/students-list-clarity.spec.js` 新增共用按鈕前景宣告與夜間模式實測對比 ≥ 4.5 檢查。
