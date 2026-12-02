## 2026-12-03 — fix(billing): 夜間檢查納入月結共用方案成員；「確認不收」金額與待收一致（in-app #635）
<!-- release-notes: silent_ship=silent-2026-12-03-package-month-check-waive-amount -->
<!-- silent-reason: 夜間唯讀檢查新增一項計數；確認不收記錄的沖銷金額改成與待收清單相同，主任操作方式不變 -->
- 夜間檢查新增 `monthly_package_lessons_without_bill`（只觀察、不擋）：未繳的月結共用方案，其成員合約在已結束的月份有上課卻沒有該月帳單。這類合約 Charge 為 0，結案時被寫成 `settled`，不會出現在待收清單，原本的 `monthly_lessons_without_bill` 又排除方案成員，所以沒有任何檢查看得到。收款規則待決定（#5866）。
- `AccountingController::waivableAmount`：沒有帳單的月結合約，「確認不收」沖銷的金額改用待收清單的金額（月份結束後＝實際上課堂數），不再用合約預定金額。
- 測試：`VerifyBugReproductionsTest::test_monthly_billing_candidates_double_bill_and_lessons_without_bill`（新增方案成員計數）、`AccountingWaiveCourseTest::test_waiving_an_unbilled_ended_month_records_the_held_lesson_amount`。
