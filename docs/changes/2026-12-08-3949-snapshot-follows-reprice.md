## 2026-12-08 — fix(billing): 撤銷收款後重收，帳單的上課明細跟著新金額更新
<!-- release-notes: silent_ship=silent-2026-12-08-3949-snapshot-follows-reprice -->
<!-- silent-reason: the receipt's lesson list now matches the amount on a re-paid bill; no new screen or wording -->

- 問題（#3949 第 1 點）：月結帳單收款後被撤銷（回到未繳、淨額 0），課堂又改過，再收款時金額會依目前上過的課重算，但帳單上記錄的上課明細（收據讀的那份）還是第一次收款時的舊資料，兩者對不上。
- 改法：`BillingController::recordPayment` 與 `MonthlyBillFreeze::priceBeforeFirstPayment`（確認回報、收據搬移共用）在帳單「重新依課堂計價」時，若原有明細是同一種依課堂產生的明細（`monthly_billable_sessions`），就換成新的；套裝、折扣、預估等其他明細一律不動，已有款項的帳單也不重算、不換。
- 第 2 點（帳單掛別的學生的課）已在 `BillingController::store` 的 `invoice_course_student_mismatch` 與付款時的學生比對處理，並有 `FreeGiftZeroBillTest::test_an_invoice_for_another_students_course_is_rejected`。
- 測試：`InvoiceRecordPaymentProjectionTest` 新增兩例（直接收款路徑、確認回報共用路徑）。
