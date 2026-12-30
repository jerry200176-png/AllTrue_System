---
question: "「超排」是什麼？怎麼處理？"
asks:
  - "課表上寫超排是什麼意思"
  - "已超出購買堂數怎麼辦"
  - "排的課比買的多"
  - "超排要怎麼取消"
  - "學生還有剩堂不能再排，是因為超排嗎"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/lib/sessionPlanningStatus.js:118-180"
  - "frontend/src/composables/course-management/useCourseSessionsDisplay.js:301-332"
  - "frontend/src/composables/course-management/useCourseSessionsDisplay.js:414-452"
  - "frontend/src/components/course-management/SessionEditModal.vue:22-45"
  - "backend/app/Http/Controllers/ClassSessionController.php:1195-1222"
  - "backend/app/Services/CourseLeaveCascadeService.php:542-598"
verified_at: "2026-12-27"
status: ready
---
超排就是排的堂數比買的多，例如買 8 堂卻排了 9 堂，第 9 堂會標「超排」。只有堂數制會這樣標，月結不會。

處理方式二選一：學生要繼續上，就按「續課」加買；只是多排，就到「課程查找」那門課按「管理課程」，在「堂次」點標「超排」的那一堂，按「取消堂次」。共用方案不逐堂標，會顯示「共用方案預排超過剩餘」幾堂，請先續課，或取消多排的課。
