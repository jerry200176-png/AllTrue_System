---
question: "一科買的堂數可以給另一科用嗎？"
asks:
  - "數學剩的堂數想轉英文"
  - "堂數可以跨科用嗎"
  - "剩下的堂數換科目"
  - "不同科可以共用堂數嗎"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/course-management/SubjectCreditTransferModal.vue:1-46"
  - "frontend/src/lib/courseActions.js:37-56"
  - "frontend/src/pages/CourseManagement.vue:2477-2478"
  - "backend/app/Http/Controllers/SubjectCreditTransferController.php:36-66"
  - "backend/app/Services/Billing/SubjectCreditPreview.php:91-243"
verified_at: "2026-12-28"
status: ready
---
可以，但要同一位學生、同一分校，而且原本那科只有一張帳單並已付清。到「課程查找」原本那科按「⋯」選「跨科轉用與紀錄」，選要轉到哪一科、堂數和原因，按「試算轉用」。兩科單價或時長不同時，不一定一堂換一堂，看清楚會變成幾堂、多少錢，再按「確認跨科轉用」。

原本那科如果還有課排在課表上，那幾堂不能轉。要停掉那科，先按「暫停課程」取消未來的排課，再轉用；暫停中可以轉，已經結案的不行。轉完再恢復，最多只會排回剩下的堂數。

另一科要先有正式課程，試聽課不算。轉過去會開成新的一批，要另外排課。多科合收或有退費的帳單不能轉，畫面會說明原因。一開始就想各科共用，新增課程時請選「多科共用方案」。
