---
question: "一科買的堂數可以給另一科用嗎？"
asks:
  - "數學剩的堂數想轉英文"
  - "堂數可以跨科用嗎"
  - "剩下的堂數換科目"
  - "不同科可以共用堂數嗎"
  - "多科共用方案還有剩堂，為什麼另一科排不進去"
  - "共用方案的科目為什麼不能轉科"
  - "英文課想改成數學課，用共用堂數還要轉嗎"
  - "一科還有剩堂，另一科不能再排，轉移科目也無法使用"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/course-management/SubjectCreditTransferModal.vue:1-46"
  - "frontend/src/lib/courseActions.js:37-56"
  - "frontend/src/pages/CourseManagement.vue:2477-2478"
  - "backend/app/Http/Controllers/SubjectCreditTransferController.php:36-66"
  - "backend/app/Services/Billing/SubjectCreditPreview.php:93-225"
  - "frontend/src/components/course-management/SharedPoolRebalanceButton.vue:16-32"
  - "frontend/src/components/course-management/PurchaseSessionsModal.vue:127-135"
  - "frontend/src/components/course-management/QuickAddSessionModal.vue:69-79"
  - "frontend/src/components/calendar/modals/CalendarSessionEditModal.vue:85-105"
verified_at: "2026-12-27"
status: ready
---
先到「課程查找」看是否為多科共用方案。已共用的科目用同一池堂數，不必跨科轉用。單堂改科可在行事曆點該堂的「改到其他合約」選方案內另一科。有剩堂卻不能排，先核對各科未來安排、已排課與預約占用；若堂數集中在一科，按「各科輪流排」，先看依日期輪流後各科的堂數。

單科轉另一科才用原科「⋯」的「跨科轉用與紀錄」。限同一學生、同一分校，原科只有一張已付清帳單，多科合收或有退費不能轉。目的科須有正式課程，試聽不算。選科、堂數、原因後按「試算轉用」：原科已排課先保留，可轉堂數按金額換算目的科整堂，不一定一堂換一堂；餘額留在原科，不退也不另收。核對時長、單價與堂數後按「確認跨科轉用」，新批次另排課。
