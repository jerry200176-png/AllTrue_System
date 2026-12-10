## 2026-12-03 — fix(course): 跨科轉用說明還缺哪一步；試聽課填錯科目可直接改 (in-app #637)
<!-- release-notes: staff_update=staff-2026-12-03-credit-transfer-hints -->
- 問題一：跨科轉用視窗的「試算」「確認」按鈕在沒填原因時變灰，畫面沒說為什麼；下拉只列出一門試聽課，而伺服器一律拒絕把試聽課當轉入科目。
- 問題二：已上完的試聽課科目填錯時，改科目被 `subject_change_requires_transfer` 擋下並建議「轉課」，但上完的試聽課無堂可轉，沒有路可以更正。
- 修正：`useSubjectCreditTransfer` 新增 `hint`（缺科目／堂數／原因／試算）並排除試聽合約；空清單文字改成先開新科目課程。`StudentClassController::update` 對 `ClassType=trial` 放行科目更正並寫 `student_class.trial_subject_corrected` 稽核；其他合約仍須走轉課。
- 測試：`SubjectCreditTransferModal.test.js`（in-app #637）、`CourseSubjectChangeGuardTest::test_taught_trial_subject_can_be_corrected_and_is_audited`。
