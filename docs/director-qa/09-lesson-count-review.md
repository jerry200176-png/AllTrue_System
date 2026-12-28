---
question: "「堂數待對帳／需核對」要核對什麼、去哪裡核對？"
asks:
  - "堂數待對帳是什麼"
  - "紅色的堂數待對帳怎麼消掉"
  - "剩餘堂數怪怪的要去哪看"
  - "堂數對不起來怎麼辦"
  - "取消後堂數沒補回來，要怎麼核對剩餘堂數"
  - "取消了，堂數還沒有加回去，該不該重新排課"
  - "同一堂課會不會被扣兩次，怎麼核對有沒有重複扣堂"
  - "取消的課還在扣堂"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/course-management/CourseUsageReviewNotice.vue:1-18"
  - "frontend/src/lib/courseRowWarnings.js:25-75"
  - "frontend/src/pages/CourseManagement.vue:3078-3086"
  - "frontend/src/pages/CourseManagement.vue:4839-4846"
  - "backend/app/Http/Controllers/StudentClassController.php:576-606"
  - "backend/app/Services/SessionDeductionService.php:80-95"
verified_at: "2026-12-27"
status: ready
---
到「課程查找」看那門課的「堂數待對帳」和原因，按「查看上課紀錄」，逐堂比對日期、時間、實際出席、請假、取消狀態與扣堂紀錄。狀態標錯，才點該堂改正。

如果堂次已取消，仍有出席紀錄或扣堂沒有沖回，先不要重排、補點名或改總堂數，以免重複扣堂。保留原紀錄，用「意見與建議」回報課程編號、堂次日期及未沖回的差異，請人核對。帳單或收款旁的「需核對」請按「查看學生帳務」。
