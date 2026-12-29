## 2026-12-27 — fix(tuition): 共用方案繳費單的「剩 N 堂」改讀方案帳本（#6612 第 3 步之三）
<!-- release-notes: staff_update=staff-2026-12-27-tuition-slip-plan-balance -->

- 繳費單（`AlertController::tuitionSlipData`）的剩餘堂數改讀 `SharedPackagePlanningService`（方案帳本）。使用中的共用方案，任一科都顯示整個方案剩幾堂，不再顯示該科自己的欄位。
- 方案已停用、課程已停或是月結時，繳費單本來就只列那一科，堂數也維持那一科的數字。
- 堂數只用已核對過分校的那份資料，課程中途改歸屬也不會帶出別的學生的堂數。
- 剩餘堂數不明（欄位是空的）時，繳費單不寫堂數，不再寫成「剩餘 0 堂」。
- 單科合約的堂數、所有金額、日期清單與傳送條件都不變。沒有新公式、沒有 migration、不改資料。
- FIT-23 基準往下調到 300。
- 驗證：`SharedPackageSlipOneSlipTest`（科目欄位、方案快取與帳本不同；真的剩 0 堂；不明；單科；方案停用；讀取途中改歸屬）。
