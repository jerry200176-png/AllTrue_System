---
question: "老師說看不到某堂課，但行事曆上有，怎麼查？"
asks:
  - "老師的課表少一堂"
  - "老師看不到學生"
  - "代課老師看不到課"
  - "主任看得到老師看不到"
audiences: [director]
screen: calendar
evidence:
  - "frontend/src/components/calendar/modals/CalendarSessionEditModal.vue:26-100"
  - "frontend/src/components/calendar/modals/CalendarSessionEditModal.vue:160-170"
  - "backend/app/Services/ClassSessionIndexReadService.php:172-196"
  - "backend/app/Http/Controllers/ClassSessionController.php:192-212"
verified_at: "2026-12-27"
status: ready
---
老師只看得到「那一堂由自己上」的課。到「班級行事曆」點那堂課，先看老師是誰。

常見原因：那堂已換代課老師，原本的老師就看不到；評量是別的老師寫的，課會算在寫的人名下；老師目前選的是另一間分校，或看的是別的週。老師掛錯，用「換代課老師」改那一堂；整門課都錯，到課程的「編輯」改老師。都沒錯還是看不到，請用「意見與建議」回報課程編號、日期和時間，請人查老師的帳號。
