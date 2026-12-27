---
question: "課程查找和學生管理差在哪？新增課程去哪一頁？"
asks:
  - "新增課程在哪裡"
  - "要去哪一頁幫學生開課"
  - "學生管理跟課程查找有什麼不同"
  - "怎麼幫學生加一門課"
audiences: [director]
screen: students
evidence:
  - "frontend/src/pages/CourseManagement.vue:3-55"
  - "frontend/src/pages/CourseManagement.vue:3344-3352"
  - "frontend/src/pages/StudentsList.vue:1-8"
  - "frontend/src/pages/StudentsList.vue:225-248"
  - "frontend/src/lib/navigationRegistry.js:60-67"
  - "backend/app/Services/EnrollmentService.php:716-775"
verified_at: "2026-12-27"
status: ready
---
「學生管理」管人：學生資料、家長和聯絡方式；「課程查找」管課：找課、排課、堂次和續課。

新增課程兩頁都可以，開的是同一張表單。在「學生管理」找到學生，按「課程/購課」展開，再按「新增課程」，學生會先帶好；在「課程查找」按上方的「新增課程」，要自己選學生。學生還沒建檔，請先到「學生管理」按「新增學生」。
