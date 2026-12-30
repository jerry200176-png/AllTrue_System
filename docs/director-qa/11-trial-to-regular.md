---
question: "試聽或先卡位的課怎麼轉成正式課程？"
asks:
  - "試聽完要報名怎麼弄"
  - "試聽轉正式"
  - "先幫學生留的時段怎麼變正式課"
  - "卡位的課要怎麼轉"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/pages/CourseManagement.vue:3380-3440"
  - "frontend/src/pages/CourseManagement.vue:3505-3567"
  - "frontend/src/pages/AdmissionInquiriesPage.vue:206-240"
  - "frontend/src/components/calendar/TrialHoldDialog.vue:58-98"
  - "backend/app/Http/Controllers/StudentClassController.php:4070-4112"
  - "backend/app/Services/Billing/ContractRenewal.php:1174-1274"
verified_at: "2026-12-27"
status: ready
---
試聽課：到「課程查找」那門試聽選「轉為正式課程」，填堂數和開始日期，按「確認轉為正式」。試聽紀錄會保留。這樣轉出來先是一對一，班型不同再到「編輯」改。從「新生問班」來的學生，試聽結果記「已出席」後，按「轉正式報名」。

行事曆上的「試聽暫留」只是幫老師留時段，不能直接變正式課：請到「新生問班」安排試聽時選那筆暫留，試聽完再轉。月結、共用方案或已收款的試聽不能直接轉，請用「意見與建議」回報。
