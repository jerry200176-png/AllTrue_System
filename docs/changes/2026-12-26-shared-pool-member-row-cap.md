---
date: 2026-12-26
issues: ["#6673"]
audience: staff
---

# 共用方案排課上限改依方案剩餘堂數計算，並於平均排課預覽說明落差原因

- 修正共用堂數方案某科本身歷史課堂列數已達或超過方案總堂數時，輪流排課（`fillSharedPool`）與自動補排（`extendSessionsIfNeeded`）誤將該科可補名額算成 0、導致剩餘堂數全配給另一科或被漏排的問題；並防止提高總堂數續課時誤取消既有未來課堂。
- `POST /api/v1/course-packages/{id}/rebalance` 預覽與套用回傳新增 `not_held_sessions`、`past_unrecorded_sessions` 與 `shortfall_reason`，當實際可排堂數少於方案剩餘堂數時直接說明原因（例如已標記「未上課不補課」或部分科目為手動排課）。
- 不更動任何扣堂規則、費用、發票或既有帳本資料。
