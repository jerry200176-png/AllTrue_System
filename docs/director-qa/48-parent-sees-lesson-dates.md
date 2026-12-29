---
question: "家長端看得到孩子上了幾堂、哪幾天嗎？"
asks:
  - "家長看得到上課日期嗎"
  - "家長怎麼查上了幾堂"
  - "家長可以看剩幾堂嗎"
  - "家長端有上課紀錄嗎"
audiences: [director]
screen: students
evidence:
  - "frontend/src/components/parent/ParentScheduleTab.vue:154-173"
  - "frontend/src/components/parent/ParentScheduleTab.vue:293-365"
  - "frontend/src/components/parent/ParentLearningExtras.vue:69-104"
  - "frontend/src/lib/parentCourseLessons.js:1-42"
  - "backend/app/Http/Controllers/ParentPortalController.php:564-690"
  - "backend/app/Http/Controllers/ParentPortalController.php:2535-2561"
verified_at: "2026-12-27"
status: ready
---
看得到。請家長打開家長入口，按下方的「課表」：
・「剩餘堂數」：每一科還剩幾堂。
・「進行中的課程」：堂數制會寫已上幾堂、買了幾堂，點「查看上課日期」就會列出每一堂的日期和時間。
・月結的課會寫這個月已上幾堂，不會在這裡列日期。

到課和請假的日期，在「學習」的「出缺勤紀錄」。

日期是照點名和上課紀錄來的，老師漏點名，家長那邊就會少。家長說不對，先到「出缺勤」核對那幾天。共用方案的剩餘堂數，是幾科合在一起算的。
