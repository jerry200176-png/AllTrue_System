## 2026-12-03 — feat(billing): 月結共用方案，已結束的月份整包開一張帳單（後端；in-app #635）
<!-- release-notes: silent_ship=silent-2026-12-03-monthly-package-month-bill -->
<!-- silent-reason: 只有後端入口與讀取規則，畫面上的「開整包帳單」按鈕在下一個 PR 才出現，主任目前看不到差異 -->
- Founder 2026-12-03 決定（#5866）：月結共用方案已結束的月份，收款改為「整包一張帳單」，不再是每門課各收。`RFC_SHARED_PACKAGE_COLLECTION` §5a Q3 已加註改定。
- 新增 `Billing/PackageMonthBill` 與 `POST /course-packages/{id}/month-bill`（主任限本校；可重複呼叫，回同一張）：帳單掛在其中一位成員課程上，每位當月有上課的成員一行，金額＝該成員當月實際上課堂數 × 自己的單價（與一般月結同一個算法）。只開帳單，不收款；收款沿用既有的登記收款／確認入帳。
- 不開：月份尚未結束、2026-08 以前的月份、當月沒有任何已上課堂數、當月已有成員開過帳單（表頭或明細行都算；帳單標的月份相同，或明細行的日期範圍涵蓋到當月）、有已上課堂次排在合約日期外（先改正日期）。已退費／確認不收的成員不列入。
- 讀取端：`MonthlyPeriodPaymentService` 不再把「自己方案的整包帳單」當成需核對的合併帳單，掛帳的那門課顯示整包未繳金額；`BillingPayableResolver` 讓其他成員跟著整包帳單走（未繳清前不重複列欠款，繳清後視為已繳）。
- 測試：`Billing/MonthlyPackageMonthBillTest`。
- 尚未做：待收清單的整包列與「開整包帳單」按鈕（下一個 PR）；既有資料不會自動開帳單。
