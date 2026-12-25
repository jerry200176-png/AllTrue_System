## 2026-12-25 — 拆開後端 API 路由檔減少多作業衝突（Slice 1，#6617）
<!-- release-notes: silent_ship=silent-2026-12-25-split-api-routes -->
<!-- silent-reason: pure structural split of backend/routes/api.php (slice 1: admin.php and director.php) with identical route:list output and expanded route-directory guardrails; zero user-facing or runtime behavior change -->

- Slice 1：將 `backend/routes/api.php` 內最常改動的超管／招生／公告與主任核心校務路由拆為 `backend/routes/api/admin.php` 與 `backend/routes/api/director.php`，由 `api.php` 依原順序載入，`php artisan route:list` 626 條路由前後完全一致。
- 同步將 `scripts/governance/autonomy_gate.py`、`docs/governance/RISK_BASED_MERGE_POLICY.md`、`scripts/ci-preflight.mjs` 與 `LoggingFacadeNamespaceTest` 護欄擴大至整個 `backend/routes/` 目錄（依負責人 2026-12-25 選項 A 核准）。
