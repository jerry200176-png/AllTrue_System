---
question: "月結學生為什麼不能請假？"
asks:
  - "月結可以請假嗎"
  - "月結請假會補課嗎"
  - "月結的課按不到請假"
  - "月結學生請假怎麼辦"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/course-management/SessionEditModal.vue:22-45"
  - "frontend/src/composables/course-management/useSessionEditFlow.js:233-262"
  - "frontend/src/composables/calendar/useCalendarLeaveExtra.js:172-222"
  - "backend/app/Services/CourseLeaveCascadeService.php:46-66"
  - "backend/app/Services/CourseLeaveCascadeService.php:235-265"
  - "backend/app/Http/Controllers/ClassSessionController.php:700-735"
  - "backend/app/Http/Controllers/ScheduleController.php:890-1030"
verified_at: "2026-12-27"
status: ready
---
月結學生可以請假，只是不補課、不延長結束日，請假那堂也不收費。最穩的做法：到「課程查找」那門課按「管理課程」，在「堂次」點那個日期，按「標記請假」。

常見被擋的原因：那天在行事曆上還只是「預排」，會說「找不到可請假的堂次」，改用上面的做法就會先建好那一堂；日期超過課程到期日，要先做「月結續約」。已經點過名的課會變成「補請假」，那堂的點名和評量會作廢，確定再按。都不是的話，請用「意見與建議」回報課程編號和日期。
