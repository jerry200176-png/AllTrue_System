---
question: "學生跨分校調課、補課被擋，怎麼辦？"
asks:
  - "學生想去別的分校補課"
  - "跨校補課不能排"
  - "可以到另一間分校上課嗎"
  - "調課選不到別校老師"
  - "還有剩堂不能轉分校"
  - "轉分校不能轉"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/CourseEditForm.vue:87-101"
  - "frontend/src/components/UniversalClassScheduler.vue:506-520"
  - "frontend/src/components/calendar/modals/CalendarRescheduleModal.vue:8-60"
  - "frontend/src/pages/BranchManagementPage.vue:57-105"
  - "backend/app/Support/TeachingCampus.php:162-203"
  - "backend/app/Http/Controllers/CampusPartnerSettingController.php:16-56"
verified_at: "2026-12-27"
status: ready
---
目前不能只把單獨一堂課改到別的分校。「調課」只能換日期和時間，上課分校是跟著整門課走的。

整門課都要到另一間上，就到「課程查找」那門課的「編輯」改「上課分校」，學費和帳單仍留在原分校。只有總部設定過的合作分校才選得到；沒看到這個欄位，請聯絡總部設定。

只是臨時到別校補一堂，系統現在做不到。請用「意見與建議」回報課程編號、日期和要去的分校，不要另外開一門重複的課。
