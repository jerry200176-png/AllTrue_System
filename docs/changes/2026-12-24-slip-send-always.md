# 繳費單「傳給家長」每張都有，不用先開帳單

- 日期：2026-12-24
- 依據：負責人 12/24「也不知道要怎麼給他開帳單，操作不友善；沒有綁 LINE 也要有傳給家長的按鈕，只是說明因為沒綁 LINE」（#6573）。這取代 #6425 當時「只有已開帳單才能傳」的做法。

## 改了什麼
- 繳費單視窗的「傳給家長」不再只在有帳單編號時出現。
- 還沒開帳單的繳費單：照課程傳出（新路徑 `POST alerts/tuition-slip/{id}/send-to-parents`）。能不能收由原本出繳費單的規則決定（預估、月份未結束、金額待確認、已繳、確認不收，一樣不出單也不傳）；課程已有帳單就照那張帳單傳。
- 兩種繳費單資料多一個 `parent_line_bound`（已綁定的家長數）。是 0 時，按下去直接說明原因，不詢問、不產圖、不傳。
- 傳送、10 分鐘防重複、圖片存放、紀錄共用一段（`BillingController::pushSlipToParents`）；金額算法沒有改。

## 對照
- Stripe／Invoice Ninja：按傳送時系統自己把草稿變正式，使用者不必先做一步。
- Odoo `account_move_send.py` `_get_alerts`：缺聯絡方式是提醒加下一步，不把按鈕藏起來。

## 驗證
`InvoiceSendToParentsTest::test_a_slip_is_sent_by_its_course_with_or_without_a_bill`、`PaymentSlipModal.test.js` 兩個 #6573 案例。尚未用真的家長實測。

## 回滾
還原這個 PR 即可；沒有資料庫變更。
