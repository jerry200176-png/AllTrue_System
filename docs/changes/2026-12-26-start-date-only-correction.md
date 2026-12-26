## 2026-12-26 — feat(contracts): 只改開始日、不重排課的更正路徑（#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-start-date-only-correction -->
<!-- silent-reason: 只有程式能呼叫的新路徑，教職員的畫面沒有改變 -->

- 新增 `POST /api/v1/student-classes/{id}/start-date`（主任、總部；分校權限和改合約相同）。預設只預覽；寫入要 `dry_run: false`，並帶上預覽回傳的 `version`，預覽後合約有變動就拒絕。必須填原因。
- 只能往前改，而且不能晚於第一堂沒取消的課。只寫開始日：課、堂數、學費、結束日、帳單、方案帳本都不動。
- 月結合約只能改成第一堂課的日期，而且那堂課要已經上過。
- 拒絕：改晚、晚於第一堂課、沒有任何課、已結清鎖定、已有帳單／收款／繳費回報的月結合約。
- 還原：`POST /api/v1/student-classes/{id}/start-date/undo`（只限總部），把指定的那次更正改回原本的日期，同樣不重排課；開始日之後又被改過就拒絕。原本的日期存在稽核紀錄。沒有 migration。驗證：`StudentClassStartDateCorrectionTest`。
