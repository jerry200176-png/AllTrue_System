## 2026-12-27 — fix(tuition): 共用方案繳費單的「剩 N 堂」改讀方案帳本（#6612 第 3 步之三）
<!-- release-notes: staff_update=staff-2026-12-27-tuition-slip-plan-balance -->

- 繳費單（`AlertController::tuitionSlipData`）的剩餘堂數改讀 `LessonBalance::forCourses()`。共用方案的任一科都顯示整個方案剩幾堂，不再顯示該科自己的欄位。
- 剩餘堂數不明（欄位是空的）時，繳費單不寫堂數，不再寫成「剩餘 0 堂」。
- 單科合約的堂數、所有金額、日期清單與傳送條件都不變。沒有新公式、沒有 migration、不改資料。
- FIT-23 基準往下調到 299。
- 驗證：`SharedPackageSlipOneSlipTest`（科目欄位、方案快取與帳本不同；真的剩 0 堂；不明；單科）。
