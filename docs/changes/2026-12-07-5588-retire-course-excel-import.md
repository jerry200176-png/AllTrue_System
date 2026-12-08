## 2026-12-07 — fix(security): 停用沒有分校檢查的 Excel 課程匯入接口
<!-- release-notes: silent_ship=silent-2026-12-07-5588-retire-course-excel-import -->
<!-- silent-reason: no screen calls this endpoint; courses are still created in the course screens -->

- 問題（#5588 A 最後一項）：`POST student-classes/import` 依 Excel 的學生編號直接建合約與堂次，不檢查學生屬於哪個分校，也不經過排課守門（跨分校撞課、同時段重複）。前端沒有任何畫面呼叫它。
- 改法：接口回 410 `student_class_import_retired`，刪除 `StudentClassesImport`。建課一律走課程畫面（`POST class-sessions/batch`）與既有守門。
- 測試：`StudentImportTest::test_course_excel_import_is_retired_and_writes_nothing`。
