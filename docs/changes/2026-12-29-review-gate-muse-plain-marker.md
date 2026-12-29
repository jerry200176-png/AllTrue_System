# 2026-12-29｜review-gate 支援 `meta-muse-ai` 獨立純文字通過標記（不降任何防偽與否決不變式）

## 背景
2026-12-29 實測（`#6782`、`#6794`、`#6803`、`#6804`、`#6810`）發現，`meta-muse-ai` 連接器發文至 GitHub 時會剝除 HTML 註解包殼（`<!-- ` 與 ` -->`），導致 GitHub 記錄為未編輯且來自 `meta-muse-ai` 的獨立覆核留言（含完整 `independent-review:v1 sha=<40-hex> verdict=pass`）無法被 `review/final-head` 採認，卡住主線合併與正式部署。

## 改了什麼
1. `.github/scripts/review-gate.mjs`：
   - 僅針對 `PLAIN_PASS_APPS`（目前僅 `meta-muse-ai`）且已通過 `viaReviewer` 全部不變式（`owner` 帳號、GitHub 記錄之 `performed_via_github_app.slug`、不同於 PR 開單連接器 `authorApp`、GraphQL `unedited === true` 與 `created_at === updated_at`）的留言，採認**圍欄程式碼區塊外（```` ``` ```` / `~~~`）的單獨一行** `independent-review:v1 sha=<40-hex> verdict=pass`（適用於一般層、R3 及 `TRIVIAL_REBASE` 沿用）。
   - 同步強化 `hasFail()`：任何 `owner` 留言中的 HTML 註解 `verdict=fail` 或圍欄外單獨一行 `(gate:<role>|independent-review):v1 sha=<40-hex> verdict=fail` 皆維持 fail-closed 否決。
   - 其他連接器（如 `chatgpt-codex-connector`）、`gh` CLI（無 App）、已編輯留言、行內提及／引文／圍欄內範例、以及同廠牌自審皆一律拒絕。
2. `scripts/tests/land-queue.test.mjs`：補齊正向（一般／R3／沿用／首尾行／CRLF）與負向（防偽、自審、編輯、圍欄／行內／引言、Codex findings 否決、純文字 fail 否決）單元測試，共 113 項全綠。

## 回滾
直接 `git revert` 本 commit 即可恢復為僅接受 HTML 註解包殼。
