## 2026-12-07 — fix(tuition): 月對帳表「餘額」改為「未繳」（in-app #649）
<!-- release-notes: staff_update=staff-2026-12-07-roster-owed-wording -->

- 問題（#6033）：繳費頁月對帳表的紅色標籤「各期尚有餘額」容易被讀成「還有錢可用」，其實是「還有款項沒收」。
- 改法：`MonthlyRosterPanel.vue` 的課程列標籤、合計、各期小字、未開單欄與 Excel 欄名，把「餘額」一律改成「未繳」；金額與判斷不變。
