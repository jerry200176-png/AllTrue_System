## 2026-12-28 — fix(course): 上過課後要改購買堂數，直接帶到合約／堂次調整（#6779 第 13 項）
<!-- release-notes: staff_update=staff-2026-12-28-lesson-count-exit -->
- 問題：上過課的課改購買堂數會被拒絕，訊息叫主任結案後另開新課程；照做會放棄剩餘堂數。已收款的課，預檢面板的按鈕還會帶到只收未付款的更正流程，再被擋一次。
- 修正：訊息改指向既有的「合約／堂次調整」（減堂、更正未付款堂數、續課都在裡面）。課程設定的堂數欄旁直接有「加減堂數」；學生管理存檔被擋時，錯誤旁有按鈕開到那門課。
- 後端仍拒絕一般編輯改堂數（`billing_contract_locked` 不變），減堂、更正、續課的規則與金額算法都沒改。標準堂長與扣堂方式的訊息不變。沒有 migration、不改既有資料。
- 測試：`ActualDurationContractFieldsTest`、`StudentClassBillingCorrectionTest`、`LockedLessonCountExit.test.js`。
