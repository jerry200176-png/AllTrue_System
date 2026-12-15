## 2026-12-15 — 修正 POP 常駐政策遇舊版 `catalog_version` 請求時卡死佇列頭端的問題
<!-- release-notes: silent_ship=silent-2026-12-15-pop-stale-catalog-hol -->
<!-- silent-reason: 後端 POP 常駐核准佇列防卡死修補，無前台介面變動 -->

- **`InappStandingPolicy::evaluate()` 補上 `catalog_version` 與 `lifecycle` 檢查**：當 `operations/catalog.yaml` 升版後仍有舊版 `awaiting_approval` 請求留在佇列最前面時，改為正常標記 `policy_denied`（`catalog_version_stale`），不再於 `recordApproval()` 拋出未捕捉例外而永久卡住後續新版請求。
