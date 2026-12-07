## 2026-12-07 — fix(support): 需要改程式的體驗問題，修好上線後可以自動結案
<!-- release-notes: silent_ship=silent-2026-12-07-inapp-resolve-engineering-ux -->
<!-- silent-reason: internal POP resolve rule; reporters see the same resolve reply and retest buttons they already get for bugs -->

- 站內回報被分類成 `ux_friction`／`suggestion` 且 `engineering_required=true`、又從未以「已記錄」關閉的，修正上線後 `inapp-report-resolve-after-deploy` 走跟 bug 一樣的路：同樣的部署、版本、smoke、health、SourceRef、review proof 檢查，回覆要有「確認已修好／問題仍存在」，14 天沒回應由既有逾時關閉。
- 原因：641、505 這類「修好了但分類是體驗問題」的回報卡在 `non_bug_requires_review`，只能等人手動關。
- 不變：曾以「已記錄」關過（含重開）的建議、`engineering_required=false`、`duplicate`／`not_planned` 仍需人工。
