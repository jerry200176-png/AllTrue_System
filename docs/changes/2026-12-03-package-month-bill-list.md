## 2026-12-03 — feat(billing): 待收清單可為月結共用方案已結束的月份「開整包帳單」（in-app #635）
<!-- release-notes: staff_update=staff-2026-12-03-package-month-bill -->
- 問題：月結共用方案的成員課程結束後沒有帳單，待收清單不會列出，主任沒有地方收這筆錢（#5866）。後端的整包帳單已在 #5870 加入，但沒有畫面入口。
- 修正：`GET /api/v1/alerts/tuition` 對「月結共用方案、月份已結束（2026-08 起）、成員有已上課堂次、該月沒有有效帳單、方案與成員都沒標記已繳」的每個月份多回一列（`package_id` + `package_month_period`，`id` 為 null，金額是 `PackageMonthBill::quote` 的實上堂數金額，方案是否停用都會列）。待收清單這一列顯示「N 堂，應收 NT$ X」與「開整包帳單」按鈕，按下確認後呼叫 `POST /api/v1/course-packages/{id}/month-bill`；被擋時顯示伺服器的原因。帳單開好後這一列消失，帳單的掛帳成員照一般待收合約列出，用原本的登記收款。
- 測試：`MonthlyPackageMonthBillTest::test_the_collection_list_offers_the_month_until_its_bill_exists_then_lists_the_bill`、`billRows.test.js`「finished package month with no bill」。
