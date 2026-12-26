## 2026-12-26 — fix(parent): 家長端的共用方案堂數改讀方案帳本，不再讀快取欄位（#6612 第 3 步之二）
<!-- release-notes: staff_update=staff-2026-12-26-parent-portal-plan-balance -->

- 家長端首頁（課程卡、總剩餘堂數、科目剩餘明細、繳費提醒、近期課程）的共用方案堂數改讀 `LessonBalance::forCourses()`。沒有新公式、沒有 migration、不改資料。
- 「方案共幾堂」改用方案的總堂數，不再用那一科自己的欄位。
- 課程若連到別的學生、別校或月結制的方案，不再顯示那個方案的名稱與堂數，改當單科顯示。
- 單科合約的數字不變。
- `LessonBalance` 查學生分校時包含測試分校，家長端的測試帳號才會和正式分校走同一條路。
- FIT-23 基準往下調到 301。
- 驗證：`ParentPortalSharedPackageTest`（帳本與快取不同、真的剩 0 堂、連錯方案、測試分校）。
