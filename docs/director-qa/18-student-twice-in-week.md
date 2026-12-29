---
question: "同一週出現兩個同一位學生，為什麼？"
asks:
  - "行事曆上同一個學生出現兩次"
  - "一個學生怎麼有兩堂"
  - "課表重複出現同一個人"
  - "同時段有兩個一樣的學生"
audiences: [director]
screen: calendar
evidence:
  - "frontend/src/lib/calendarOccurrenceMerge.js:115-137"
  - "frontend/src/lib/directorDashboardTasks.js:184-190"
  - "frontend/src/components/calendar/modals/CalendarSessionEditModal.vue:26-75"
  - "frontend/src/pages/DuplicateSessionReviewPage.vue:1-75"
  - "backend/app/Http/Controllers/AdminDuplicateSessionController.php:1-75"
verified_at: "2026-12-27"
status: ready
---
多半是正常的：學生一週本來就上兩次、有兩門課，或那週有補課、調課。點開兩張課卡，比一比科目和時間，也可以按「看全部堂次」。

不正常的是「同一天同一時間」有兩堂，常見原因是續課開始了、舊課還沒結束。「今日工作台」若出現「重疊課程待審核」，按「前往審核」選要保留哪一堂，另一堂會被取消。沒有這個待辦、但確定是多的，就點開那堂按「取消本堂」。
