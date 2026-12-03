## 2026-12-03 — fix(billing): 掛帳成員另有自己的未繳帳單時，整包帳單仍列在待收清單 (#5866 follow-up)
<!-- release-notes: silent_ship=silent-2026-12-03-package-bill-listed-with-own-open-bill -->
<!-- silent-reason: 少見組合（進行中的掛帳成員同時有自己的未繳帳單）才會遇到，操作方式不變。 -->
- 問題：待收清單每門課只讀一張未繳帳單（到期日最早或沒有到期日的優先）。進行中的掛帳成員若另有自己的未繳帳單排在前面，整包帳單就不會被認出來，這一列會被當成方案成員濾掉。
- 修正：`AlertController::openInvoiceByStudentClassIds` 遇到整包帳單（`PackageMonthBill::isOf`）時優先採用它。非方案課程不受影響。
- 測試：`MonthlyPackageMonthBillTest::test_the_collection_list_offers_the_month_until_its_bill_exists_then_lists_the_bill` 補一段。
