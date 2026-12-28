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
  - "backend/app/Services/Billing/SubjectCreditPreview.php:91-243"
  - "frontend/src/components/course-management/SharedPoolRebalanceButton.vue:16-32"
  - "frontend/src/components/course-management/PurchaseSessionsModal.vue:127-135"
  - "frontend/src/components/course-management/QuickAddSessionModal.vue:69-79"
  - "frontend/src/components/calendar/modals/CalendarSessionEditModal.vue:85-105"
verified_at: "2026-12-28"
status: ready
---
到「課程查找」看原課。多科共用方案不必跨科轉用。單堂改科在行事曆選「改到其他合約」。排不進去先核對各科未來安排，可按「各科輪流排」預覽依日期輪流後的堂數。

單科限同學生、同分校，原科只有一張已付清帳單，多科合收或退費不能轉。另一科須有正式課程，試聽不算。原科已排的堂不能轉。確定要停那科，按「暫停課程」取消未來排課。暫停中可轉，已結案不能轉。若有已開始未點名的課，先恢復、核對點名或取消，再暫停。轉完恢復最多排回剩餘堂數。

在原科「⋯」選「跨科轉用與紀錄」，選科、堂數和原因，按「試算轉用」。按金額換算整堂，不一定一堂換一堂，餘額留在原科。核對後按「確認跨科轉用」，新批次另排課。
