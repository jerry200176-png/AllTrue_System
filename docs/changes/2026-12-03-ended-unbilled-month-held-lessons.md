## 2026-12-03 — fix(billing): 已結束、還沒開帳單的月結，待收金額改照實際上課堂數（in-app #635）
<!-- release-notes: staff_update=staff-2026-12-03-ended-unbilled-month -->
- 問題：月結合約結束後若還沒有帳單，待收清單顯示的是合約的預定金額（例如 4 堂），但「登記收款」只接受實際上課堂數算出來的金額（例如請假 1 堂後的 3 堂），兩邊對不起來，主任照清單金額登記會被擋下。
- 修正：`MonthlyPeriodPaymentService` 對「單一月份、沒有帳單、尚未標記已繳、月份已結束」的月結合約，改用 `MonthlyBillingService::summarizePeriod`（登記收款用的同一個算法）計價；`BillingPayableResolver` 的未開單金額改讀這個月份金額。月份還在進行中、已繳、堂數制、共用方案成員：不變。月份已結束卻沒有任何一堂點名上課的，不會算成 0 元已繳，而是列為需核對（原因 `no_held_lesson`，畫面會提示補點名或確認不收）。
- 測試：`MonthlyPeriodPaymentTest::test_an_ended_unbilled_month_is_owed_at_its_held_lessons_not_the_planned_charge`。
- 未處理（另行追蹤於 #5866）：月結共用方案成員結束後沒有帳單時不會出現在待收清單。
