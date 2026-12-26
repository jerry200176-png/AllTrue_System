## 2026-12-26 — fix(in-app): 同一個帳號代報又代修的回報，三天沒回覆也會自動結案（#5498）
<!-- release-notes: silent_ship=silent-2026-12-26-5498-self-filed-auto-close -->
<!-- silent-reason: internal nightly close of answered reports; no staff or parent screen changes -->

- 內部流程，老師與主任畫面沒有變化。
- 以前每日自動結案（`bugs:close-stale-resolved --auto`）把「修好當下那一則自己的回覆」算成回報人回覆，所以同一個帳號代報又代修的回報永遠停在「已修好、等確認」，只能人工跑主機流程（2026-12-26：站內 524、590、668、683）。現在自動路徑和人工逐筆審查路徑用同一條規則：同帳號、修好後 2 秒內的那一則算客服回覆。
- 回報人帳號留的內部備註（回報人看不到）不再算回報人回覆。
- 不變：修好後超過 2 秒的公開留言照舊擋下；結案後回報人回覆照舊重開；每次最多 20 筆。
- 驗證：`BugReporterTimeoutTest::test_5498_self_filed_resolve_closes_on_auto_and_reviewed_apply_but_a_later_reply_blocks`。
