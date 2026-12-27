---
question: "學生都請假沒上課，為什麼還有未收金額？"
asks:
  - "都請假了為什麼還要繳"
  - "沒上課怎麼還有未繳"
  - "一堂都沒上還顯示欠費"
  - "請假的課要收錢嗎"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/tuition/ContractCard.vue:468-477"
  - "frontend/src/pages/TuitionCollectionPage.vue:1803-1813"
  - "frontend/src/components/tuition/WaiveCourseDialog.vue:1-27"
  - "backend/app/Services/Billing/WaiveGate.php:25-103"
  - "backend/app/Services/BillingPayableResolver.php:325-352"
  - "backend/app/Services/MonthlyBillingService.php:328-341"
verified_at: "2026-12-27"
status: ready
---
堂數制是先買堂數，請假只是把課往後移，買的堂數還在，所以仍要收。月結照實際上課算，整個月都請假，那個月就沒有學費；若還顯示金額或「需核對」，請打開學生帳務核對。

不上了、也不收了：
1. 到「課程查找」那門課按「⋯」，選「結束課程（不再續課）」。沒開過帳單、一堂都沒上，結束後就不會再列未收。
2. 已開過帳單的，再到「帳務中心」那列按「⋯」，選「改成不收」並寫原因。

已收過錢的不能改成不收；共用方案不能只結束一科，請按「回報給總部」。
