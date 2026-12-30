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
  - "已結案還能跨科轉用嗎"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/course-management/SubjectCreditTransferModal.vue:1-46"
  - "frontend/src/lib/courseActions.js:37-56"
  - "frontend/src/pages/CourseManagement.vue:2490-2491"
  - "backend/app/Http/Controllers/SubjectCreditTransferController.php:36-66"
  - "backend/app/Services/Billing/SubjectCreditPreview.php:91-243"
  - "frontend/src/components/course-management/SharedPoolRebalanceButton.vue:2-4"
  - "frontend/src/components/course-management/SharedPoolRebalanceButton.vue:90-96"
  - "frontend/src/components/course-management/PurchaseSessionsModal.vue:127-135"
  - "frontend/src/components/course-management/QuickAddSessionModal.vue:69-79"
  - "frontend/src/components/calendar/modals/CalendarSessionEditModal.vue:85-105"
verified_at: "2026-12-29"
status: ready
---
到「課程查找」看原課。多科共用方案不用轉科。要讓各科輪流排，先按「預覽各科排課」，核對依日期輪流的安排，確定才按「重排未來課程」。單堂改科在行事曆選「改到其他合約」。

單科限同一學生、同一分校，原科只有一張已付清帳單。多科合收、退費或已排的堂不能轉。另一科須有正式課程，試聽不算。確定停課才按「暫停課程」取消未來排課。暫停中可轉，已結案不能轉。已開始未點名須先恢復，核對點名或取消再暫停。轉完恢復最多排回剩餘堂數。

先完成待同步的排課。原科「⋯」選「跨科轉用與紀錄」，選科、堂數和原因，按「試算轉用」。按金額換算整堂，未必一換一，餘額留在原科。試算通過並核對後按「確認跨科轉用」，新批次另排課。
