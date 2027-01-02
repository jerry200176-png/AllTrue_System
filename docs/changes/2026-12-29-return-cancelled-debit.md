## 2026-12-29 — fix(scheduling): 總部可以退回已取消堂次還留著的一堂扣堂，更正被擋時說得出原因（in-app #687，#6663）
<!-- release-notes: silent_ship=silent-2026-12-29-return-cancelled-debit -->
<!-- silent-reason: 只有總部用程式呼叫的路徑，教職員的畫面沒有改變 -->

- 問題：共用方案的已用堂數比課程多 1，多的那堂來自一堂已取消、扣堂卻沒退回的課。這時更正同時段的兩堂課，預覽說可以，確認卻回 500。
- 新增 `POST /api/v1/admin/lessons/{id}/return-cancelled-debit` 和 `/undo`，限總部。只收：堂次已取消、還沒退回的扣堂剛好一堂、沒有有效簽到與已核准評量、方案與課程是同一位學生同一分校。
- 不送 `dry_run: false` 就只是預覽；寫入要帶那次預覽的 `preview_token`，資料或依據有變動就回 409。必填 `basis`、`basis_note`、`bug_report_id`。重送不會多退；撤回要帶 `correlation_id`，退回後資料有變動就拒絕。
- 已結清或結案的合約、已停用或結案的方案、非堂數制方案、已結算的月份、紀錄連到別的學生、同時段另有上過的課靠這筆扣堂時，一律拒絕。
- 同時段留一堂（`keep-one`）遇到共用方案不能退回時，`refusals` 多了 `reason` 和對應的說明；是已取消堂次造成時，另附 `conflict_session_id`。原本的 `code` 不變，條件沒有放寬；原本確認時才失敗的情況，改在預覽就拒絕。
- 沒有 migration，也沒有改動任何現有資料。驗證：`ClassSessionCancelledDebitTest`、`ClassSessionHqCorrectionTest`。
