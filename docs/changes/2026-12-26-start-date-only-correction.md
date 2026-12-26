## 2026-12-26 — feat(contracts): 只改開始日、不重排課的更正路徑（#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-start-date-only-correction -->
<!-- silent-reason: 只有程式能呼叫的新路徑，教職員的畫面沒有改變 -->

- 新增 `POST /api/v1/student-classes/{id}/start-date`（主任、總部；分校權限和改合約相同）。預設只預覽，`dry_run: false` 才寫入，必須填原因。
- 只能往前改，而且不能晚於第一堂沒取消的課。只寫開始日：課、堂數、學費、結束日、帳單、方案帳本都不動。
- 拒絕：改晚、晚於第一堂課、沒有任何課、已結清鎖定、已有帳單／收款／繳費回報的月結合約。
- 稽核紀錄 `student_class.start_date_correction` 留下原本的開始日（`previous_start_date`）。沒有 migration。驗證：`StudentClassStartDateCorrectionTest`。
