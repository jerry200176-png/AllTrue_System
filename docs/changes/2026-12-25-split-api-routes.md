## 2026-12-25 — 拆開後端 API 路由檔減少多作業衝突 (#6617)
<!-- staff_update: silent_ship -->
<!-- silent-reason: pure structural split of backend/routes/api.php into domain route files with identical route:list output and expanded route-directory guardrails; zero user-facing or runtime behavior change -->

- 將 `backend/routes/api.php`（1,213 行）依角色與功能拆為 `backend/routes/api/` 下 7 個路由檔，由 `api.php` 依原順序載入，`php artisan route:list` 前後完全一致。
- 同步將 `scripts/governance/autonomy_gate.py`、`docs/governance/RISK_BASED_MERGE_POLICY.md`、`scripts/ci-preflight.mjs` 與 `LoggingFacadeNamespaceTest` 護欄擴大至整個 `backend/routes/` 目錄（依負責人 2026-12-25 選項 A 核准）。
