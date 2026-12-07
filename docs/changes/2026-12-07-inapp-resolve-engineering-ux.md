## 2026-12-07 — fix(support): 修好上線的回報，不管當初怎麼分類，都能自動結案
<!-- release-notes: silent_ship=silent-2026-12-07-inapp-resolve-engineering-ux -->
<!-- silent-reason: internal POP resolve rule; reporters see the same resolve reply and retest buttons they already get for bugs -->

- 問題：系統只會自動結案「分類成 bug」的回報。分類成體驗問題、建議、需要資訊、已解決過的回報，就算修好上線、也回覆了，還是一直卡在「處理中」，只能等人手動關（站內 631、634、641 卡了好幾天）。
- 改法：`inapp-report-resolve-after-deploy` 只要通過原本全部證據（修正 PR 有寫這張 issue、修正在正式版、部署成功、上線後 smoke、health、SourceRef、審閱證明），就照 bug 結案：回覆含「確認已修好／問題仍存在」，回報者確認或 14 天逾時後關閉。
- 不變：`duplicate`／`not_planned`、曾以「已記錄」關閉（含重開）的建議，仍需人工；逾時關閉後被回報者重開的不算「已記錄」。
- 另修：五月以前直接改成「已解決」、沒有狀態紀錄的舊回報（站內 127），舊回報批次關閉找不到它；現在沒有紀錄時用回報最後更新時間當解決時間，一樣要 60 天以上、逐筆審過才會關。
- 依據：Founder 2026-12-07「照你推薦」（`FOUNDER_STANDING_DECISIONS.md` FSD-2026-12-07-INAPP-SHIPPED-FIX-RESOLVE）；ADR-POP-015 新增一節；catalog21／policy9 升版，舊的待審請求要重建。
