---
question: "提醒要續課，但同科目還有剩堂，為什麼？"
asks:
  - "還有堂數為什麼叫我續課"
  - "續課提醒不對"
  - "同一科有兩門課一直提醒續課"
  - "已經續課了還在提醒"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/pages/CourseManagement.vue:4805-4838"
  - "frontend/src/pages/CourseManagement.vue:3046-3056"
  - "frontend/src/composables/course-management/useCourseRowActions.js:25-54"
  - "backend/app/Http/Controllers/AlertController.php:1285-1332"
  - "backend/app/Http/Controllers/AlertController.php:1439-1484"
verified_at: "2026-12-27"
status: ready
---
因為提醒是一門課一門課算的，不會把同科目兩門課的堂數加起來。舊的那門剩 2 堂以下，「課程查找」就會提醒，即使新的那門還有很多堂。

「帳務中心」會多看一步：同一位學生、同科目的另一門課還剩超過 2 堂，舊課就不再列為要續課。

處理：先看舊的那門。
・還有 1、2 堂沒上：照常上完，不用理它。
・已經上完：到「課程查找」那門課按「⋯」，選「結束課程（不再續課）」。還有剩堂時不要按，會放棄剩下的堂數。

如果兩門都剩很多還在提醒，請用「意見與建議」回報課程編號。
