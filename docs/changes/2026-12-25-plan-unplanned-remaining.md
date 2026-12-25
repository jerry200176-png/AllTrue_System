## 2026-12-25 — fix(course-management): 共用方案上不完時，直接說「照現在的排法會剩幾堂」（#6582 第二項）
<!-- release-notes: staff_update=staff-2026-12-25-plan-unplanned-remaining -->
- 依據：負責人 12/25 回報「不知道堂數上不上得完」。
- 共用方案剩餘堂數大於已排的未來堂數時，課程管理的提示改成「照現在的排法會剩幾堂」，並帶「補排堂次」入口（`sessionPlanningStatus.js`）。
- 「已排」只算已建立的堂次，不含依固定時段推算的「預排」日期；後端的 `package_future_planned_sessions` 本來就這樣算。
- 沒有方案彙總數字時，行為不變。
- 驗證：`sessionPlanningStatus.test.js`。
