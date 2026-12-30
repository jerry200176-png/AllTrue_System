---
question: "課上完了怎麼結案？不續報怎麼結案？"
asks:
  - "學生不續了怎麼關掉課程"
  - "結束課程在哪裡"
  - "不讀了要怎麼結案"
  - "課程結束要按哪裡"
  - "還有課沒上要怎麼結案"
  - "不續報，還有剩堂要怎麼結束課程"
  - "想放棄剩下的堂數，要如何結案"
  - "只想結束課程，該按哪裡"
  - "暫停的課程還有剩堂，可以直接結案嗎"
  - "不能跨科轉用，可以結案嗎"
  - "不用跨科轉用，要如何結案"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/lib/courseActions.js:37-72"
  - "frontend/src/pages/CourseManagement.vue:3350-3355"
  - "frontend/src/lib/closeCourseNoRenew.js:12-76"
  - "backend/app/Http/Controllers/StudentClassController.php:7360-7580"
  - "frontend/src/components/tuition/ContractCard.vue:16-29"
  - "docs/staff-updates/staff-2026-12-05-director-same-day-undo-close.yml:7-13"
verified_at: "2026-12-28"
status: ready
---
暫停的課程若確定不續課，也可以結案。請先核對剩餘堂數。還有剩堂時，結案會放棄剩堂並取消未來的課。還會回來上課就先保留。多科共用方案不能只結束其中一科，請到學生帳務的課程卡按「回報給總部」。

到「課程查找」那門課按「⋯」，選「結束課程（不再續課）」。看完提醒再按「結束課程」，上課和收款紀錄都會保留。帳單與學費不同時，依提示先「更正帳單」。還沒繳清的款項會留在帳務中心繼續處理。

按錯時，操作本人當天可按「恢復課程」。隔天起或別人結束的課，請用「回報問題」請總部協助。已結案的課要重新上課，請先核對原合約，再按「續課」。
