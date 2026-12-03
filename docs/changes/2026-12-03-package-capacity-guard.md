## 2026-12-03 — fix(schedule): 建立共用方案時一律檢查老師時段是否已滿 (#5874)
<!-- release-notes: staff_update=staff-2026-12-03-package-capacity-guard -->
- 問題：建立共用方案時沒選教室、也沒有合作分校課程，只檢查跨分校撞課，不檢查老師同分校的時段容量；滿堂的時段也能建立，之後才撞課。
- 決定（Founder 2026-12-03）：補上檢查，所有分校一致。
- 修正：`CoursePackageController::createMultiSubject` 一律跑 `validateRecurringCourse` 完整容量檢查，建立後的逐堂複查也一樣；移除只查合作分校容量的分支。
- 測試：`PackageCreateWithScheduleTest::test_local_package_respects_incoming_partner_weekly_capacity_before_lessons_are_generated`。
