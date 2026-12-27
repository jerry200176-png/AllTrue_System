---
question: "「順延」是什麼？怎麼處理？"
asks:
  - "請假後最後多一堂是什麼"
  - "請假順延一堂是什麼意思"
  - "請假之後的課會往後移嗎"
  - "順延的課在哪裡看"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/course-management/LeaveModal.vue:1-75"
  - "frontend/src/pages/CourseManagement.vue:4146-4200"
  - "backend/app/Services/CourseLeaveCascadeService.php:475-598"
  - "backend/app/Services/CourseLeaveCascadeService.php:740-750"
  - "backend/app/Http/Controllers/ScheduleController.php:505-515"
verified_at: "2026-12-27"
status: ready
---
順延是：堂數制學生請假不扣堂，系統會在課程最後面自動補一堂，結束日跟著往後。中間原本排好的日期都不變，通常不用另外處理。補在哪一天，可以到「課程查找」按「管理課程」，在「堂次」看最後一堂。

月結請假只標記當天，不補課，也不延長。如果補的那天撞到學生其他課（常見是續課），系統不會完成請假，請先把撞到的那堂調開再試。
