## 2026-12-26 — fix(attendance): 總部可以更正記錯合約、或同時段重複的已上課（#6665）
<!-- release-notes: silent_ship=silent-2026-12-26-held-lesson-hq-corrections -->
<!-- silent-reason: 只有總部用程式呼叫的路徑，教職員的畫面沒有改變 -->

- 新增 `POST /api/v1/admin/lessons/keep-one`：同一位學生同時段有兩堂已上課時，依主任陳述留一堂。另一堂取消、扣堂退回；它的點名和學習紀錄不刪除：留下的那堂沒有點名時，點名改掛過去（老師跟著留下的那堂），其餘標作廢、留在原堂次當稽核附件。老師鐘點只算留下的那堂。還原沿用 `manual-resolve/undo`。
- 新增 `POST /api/v1/admin/lessons/{id}/move-from-waived` 和 `/undo`：把已上課的堂次從「確認不收」的合約，搬到同一位學生同科目的另一份合約。目標方案照規則扣堂；不收金額、帳單、單價都不變。同時段已有另一堂已上課時拒絕，要先決定留哪一堂。
- 三條都限總部，不送 `dry_run: false` 就只是預覽；寫入要帶那次預覽的 `preview_token`，資料有任何變動就回 409。必填 `basis`、`basis_note`；依據是主任陳述時還要 `bug_report_id`。依據記在那堂課的異動紀錄。
- 當月薪資或帳務已結算、合約已結清或退費、紀錄連到別的學生、方案不屬於這位學生時，一律拒絕，還原也一樣。
- 一般的「改到其他合約」對確認不收的合約照舊拒絕；它的預覽多回傳方案的已用、剩餘堂數。
- 沒有 migration，也沒有改動任何現有資料。驗證：`ClassSessionHqCorrectionTest`。
