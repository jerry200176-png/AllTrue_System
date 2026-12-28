---
question: "課上完了怎麼結案？不續報怎麼結案？"
asks:
  - "學生不續了怎麼關掉課程"
  - "結束課程在哪裡"
  - "不讀了要怎麼結案"
  - "課程結束要按哪裡"
  - "還有課沒上要怎麼結案"
  - "不續報，還有剩堂要怎麼結束課程"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/lib/courseActions.js:37-72"
  - "frontend/src/pages/CourseManagement.vue:3337-3342"
  - "frontend/src/lib/closeCourseNoRenew.js:12-76"
  - "backend/app/Http/Controllers/StudentClassController.php:7360-7580"
  - "frontend/src/components/tuition/ContractCard.vue:16-29"
verified_at: "2026-12-28"
status: ready
---
到「課程查找」那門課按「⋯」，選「結束課程（不再續課）」，看完提醒再按「結束課程」。上課和收款紀錄都會保留。

按之前看清楚：還有剩堂先別急著按，按了會放棄剩下的堂數並取消未來的課；帳單和學費金額不同時，系統會請你先按「更正帳單」；還沒繳清，不會當作已收，會留在帳務中心繼續處理。剛才按錯了，按的本人當天可以按「恢復課程」；隔天起請總部處理。共用方案不能只結束其中一科，請到那位學生的帳務，在課程卡按「回報給總部」。
