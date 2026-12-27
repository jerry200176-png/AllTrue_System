---
question: "老師說看不到某堂課，但行事曆上有，怎麼查？"
asks:
  - "老師的課表少一堂"
  - "老師看不到學生"
  - "代課老師看不到課"
  - "主任看得到老師看不到"
  - "老師今天的待點名清單找不到已經處理的課"
  - "固定每週的課表有排課，老師找不到點名"
  - "已經排課成功，老師點名時卻沒有這堂課"
  - "老師問有排課為什麼不能點名"
audiences: [director]
screen: calendar
evidence:
  - "frontend/src/components/calendar/modals/CalendarSessionEditModal.vue:26-100"
  - "frontend/src/components/calendar/modals/CalendarSessionEditModal.vue:160-170"
  - "backend/app/Services/ClassSessionIndexReadService.php:172-196"
  - "backend/app/Http/Controllers/ClassSessionController.php:192-212"
  - "frontend/src/lib/teacherDailyWorkflow.js:180-192"
  - "frontend/src/pages/AttendancePage.vue:432-451"
verified_at: "2026-12-27"
status: ready
---
先到「班級行事曆」核對分校、日期和時間。只有固定時段或預排，還沒產生實際堂次，就不會出現在正式待點名清單。老師可從「預排待核對」按「核對預排」到點名頁確認。

已有堂次，點開看當堂老師：換了代課老師或評量由別位老師填寫，會影響歸屬。單堂掛錯用「換代課老師」，整門課掛錯到課程「編輯」核對。若今天的堂次已標記狀態，請老師到點名頁「今日已標記狀態堂次」比對課表與評量，不要重複點名或補建。仍找不到，用「意見與建議」回報課程編號、日期和時間。
