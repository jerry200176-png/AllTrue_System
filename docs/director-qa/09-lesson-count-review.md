---
question: "「堂數待對帳／需核對」要核對什麼、去哪裡核對？"
asks:
  - "堂數待對帳是什麼"
  - "紅色的堂數待對帳怎麼消掉"
  - "剩餘堂數怪怪的要去哪看"
  - "堂數對不起來怎麼辦"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/course-management/CourseUsageReviewNotice.vue:1-18"
  - "frontend/src/lib/courseRowWarnings.js:25-75"
  - "frontend/src/pages/CourseManagement.vue:3078-3086"
  - "frontend/src/pages/CourseManagement.vue:4839-4846"
  - "backend/app/Http/Controllers/StudentClassController.php:576-606"
verified_at: "2026-12-27"
status: ready
---
要核對的是「實際上了幾堂」和「系統扣了幾堂」是不是一樣。到「課程查找」，那門課會有紅色的「堂數待對帳」和原因。

按「查看上課紀錄」，一堂一堂看：有來的是不是標已上、請假或取消的有沒有標錯，錯的點那一堂改正。每一堂都對、提示還在，請用「意見與建議」回報課程編號，請人核對扣堂紀錄。帳單或收款旁邊的「需核對」是在說錢，不是堂數，請按「查看學生帳務」處理。
