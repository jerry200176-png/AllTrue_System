## 2026-12-30 — fix(packages): 改方案總堂數時，已用堂數以扣堂帳本為準（#6612 盤點表第 7 列）
<!-- release-notes: staff_update=staff-2026-12-30-package-total-ledger -->

- 修改方案總堂數時，「新總數不可小於已使用堂數」原本看方案上另存的已用堂數；它和扣堂帳本不同時，會擋錯或放錯。現在改讀 `LessonBalance`（帳本），和畫面顯示的已用堂數同一個來源。
- 存檔過程中的剩餘堂數也改由帳本重算（沿用 `CoursePackage::recomputeCounters()`），不再用另存的數字相減。存檔後的最終數字本來就會從帳本重算，這點不變。
- 另存的數字和帳本相同的方案，結果、訊息、回傳欄位都不變。金額、費率、扣堂帳都沒有動；沒有 migration。
- 驗證：`PackageTotalSessionsServiceTest`（共用方案，另存的數字比帳本少、比帳本多各一種）；FIT-23 基準 294 → 292。
