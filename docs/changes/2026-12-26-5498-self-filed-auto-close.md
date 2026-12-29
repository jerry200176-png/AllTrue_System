## 2026-12-26 — fix(in-app): 代報又代修的回報，逐筆審查結案時判斷得更嚴（#5498）
<!-- release-notes: silent_ship=silent-2026-12-26-5498-self-filed-auto-close -->
<!-- silent-reason: internal close rule for answered reports; no staff or parent screen changes -->

- 內部流程，老師與主任畫面沒有變化。
- 每日自動結案（`bugs:close-stale-resolved --auto`）**不變**：同一個帳號代報又代修的回報，系統分不出哪一句是修的人說的、哪一句是回報人說的，所以不自動結案，由人逐筆審查（`--reviewed-ids`）。
- 逐筆審查路徑改嚴：只有「一則」算修好當下自己的回覆（同帳號、修好前後 2 秒內、請對方再試的句子）；同樣的句子有兩則就都不算；回報人其他任何公開留言都會擋下結案。
- 回報人帳號留的內部備註（回報人看不到）不再算回報人回覆。
- 驗證：`BugReporterTimeoutTest::test_5498_self_filed_resolve_closes_only_on_reviewed_apply_and_any_reporter_reply_blocks`。
