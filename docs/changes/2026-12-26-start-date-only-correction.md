## 2026-12-26 — feat(contracts): 只改開始日、不重排課的更正路徑（#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-start-date-only-correction -->
<!-- silent-reason: 只有程式能呼叫的新路徑，教職員的畫面沒有改變 -->

- 新增 `POST /api/v1/student-classes/{id}/start-date`（主任、總部；分校權限和改合約相同，鎖定學生後會再核對一次目前分校）。預設只預覽；寫入要 `dry_run: false`，並帶上預覽回傳的 `preview_token`，預覽後有變動就拒絕（`changed_since_preview`）。必須填原因。
- 只能往前改，而且不能晚於第一堂真的上過的課：狀態是已上課，並且有扣堂或簽到。只標成已上、沒有扣堂也沒有簽到的，不能當依據。
- 只寫開始日：課、堂數、學費、結束日、帳單、方案帳本都不動。
- 月結合約（含月結方案的成員）一律拒絕，因為開始日往前改就會擴大計費期間。其他拒絕：改晚、沒有上過的課、已結清鎖定、共用方案不屬於這位學生或他目前的分校。
- 還原：`POST /api/v1/student-classes/{id}/start-date/undo`（只限總部），要帶那次更正的 `correction_id` 和目前的開始日 `current_start_date`，改回稽核紀錄裡的原日期，不重排課，自己也寫一筆稽核。更正之後，開始日被別的路徑改過（改走再改回也算），或合約狀態、分校、上課依據、原開始日之前的任何一堂課有新增或變動，就拒絕。原日期存在稽核紀錄（預設保留 180 天）。沒有 migration。驗證：`StudentClassStartDateCorrectionTest`。
