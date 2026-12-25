## 2026-12-25 — `ui.css` 改用目錄級 `@source` 消除多作業改同檔衝突 (#6617)
<!-- release-notes: silent_ship=silent-2026-12-25-ui-css-dir-sources -->
<!-- silent-reason: replaces 112 per-file @source lines in frontend/src/ui.css with directory-level @source "./components" and @source "./pages" while keeping prefix(tw) and source(none); eliminates merge conflicts with zero visual or runtime behavior change -->

- 將 `frontend/src/ui.css` 內 112 行逐檔 `@source` 收斂為 `@source "./App.vue"`、`@source "./components"`、`@source "./pages"`，檔案由 283 行減至 173 行，後續新增或遷移元件／頁面不再互撞 `ui.css`。
- 維持 `prefix(tw)` 與 `source(none)`，僅掃描 `tw:` 工具類，不影響舊版無前綴樣式。
