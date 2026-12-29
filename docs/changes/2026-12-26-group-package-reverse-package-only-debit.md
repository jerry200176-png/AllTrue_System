---
date: 2026-12-26
issues: ["#6663", "#6671"]
audience: staff
---

<!-- release-notes: silent_ship=silent-2026-12-26-group-package-reverse-package-only-debit -->
<!-- silent-reason: backend package-ledger reversal fix for cancelled/reverted group-package lessons; no UI change -->

# 團班共用方案取消或改回已上課時正確沖回或移交方案扣堂（防孤立扣堂復發）

- 修正 `PackageDeductionService::reversePackageOnlyDebit()`：團班共用方案（`one_on_two`／`one_on_three`／`one_on_many`／`tutoring`）由建方案補登或單科轉方案產生的純方案扣堂，在後續取消、補請假或改回未點名時，若同時段已無其他有效已上課成員，會正確沖回方案扣堂；若同時段仍有其他有效已上課成員，會先將該時段單次扣堂移交給在場成員再沖回原堂，避免被取消的堂次留下孤立淨扣堂（`cancelled_session_with_net_debit`），同時排除 `manual-match` 自習堂次被誤當繼承者。
- 收緊 `ScheduleController::cancelExtraSchedule()`：取消補課時一併排除 `completed`、`late`、`absent` 堂次，避免略過扣堂沖回直接改為 `cancelled`。
- 不異動任何既有正式資料、發票或金額。
