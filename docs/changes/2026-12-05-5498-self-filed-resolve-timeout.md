## 2026-12-05 — 自己回報、自己帳號結案的舊回報，可以經逐筆審查後逾時結案（#5498）
<!-- release-notes: silent_ship=silent-2026-12-05-5498-self-filed-resolve-timeout -->
<!-- silent-reason: internal admin command for closing old reports; no staff or parent screen changes -->

- 內部流程，老師畫面沒有變化。
- 回報者帳號與處理帳號相同時，「已修好，請確認」那句回覆會被算成回報者留言，這類回報永遠不會逾時結案（2026-12-05 共 125 筆）。
- 手動、逐筆審查的結案（`bugs:close-stale-resolved --reviewed-ids`）現在把「同一帳號結案的 2 秒內」的留言視為那次結案的回覆；之後任何留言仍然會擋下。每日自動結案（`--auto`）規則不變。
- 結案後回報者回覆仍會重開（既有行為）。
