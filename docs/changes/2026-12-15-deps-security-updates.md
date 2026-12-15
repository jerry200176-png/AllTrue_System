## 2026-12-15 — 後端資安修補（Guzzle 7.18.0）與前後端套件小版升級

<!-- release-notes: silent_ship=deps-security-2026-12-15 -->
<!-- silent-reason: pure dependency lockfile security and minor-patch updates with no user-visible behavior change -->

- **安全性與穩定性套件更新（承接 `#6356`、`#6357`）**：更新 `guzzlehttp/guzzle`（`7.17.0 → 7.18.0`，修補 `GHSA-q8xj-qg45-4pvq` HTTP 回應標頭折疊漏洞）、`laravel/framework`（`12.76.0 → 12.77.0`）、`league/commonmark`（`2.10.11 → 2.10.12`），以及前端 6 項 minor/patch 套件（`vue 3.5.47`、`tailwind-merge 3.7.3`、`@lucide/vue 1.88.0`、`@vitejs/plugin-vue 6.1.1`、`vue-eslint-parser 10.5.1`、`rollup`）。開發端 `phpstan`/`larastan` 與 `@playwright/test`（`1.65.1`）維持與現行靜態檢查基線及 CI 瀏覽器映像檔一致。
