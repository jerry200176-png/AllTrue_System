---
question: "免費課、輔導課在哪裡設定？為什麼出現在收款名單？"
asks:
  - "免費的課怎麼建"
  - "輔導課要不要繳費"
  - "輔導課為什麼顯示未繳"
  - "不收費的課怎麼設定"
audiences: [director]
screen: students
evidence:
  - "frontend/src/components/UniversalClassScheduler.vue:392-419"
  - "frontend/src/components/CourseEditForm.vue:68-77"
  - "frontend/src/components/CourseEditForm.vue:113-146"
  - "backend/app/Http/Controllers/AlertController.php:82-131"
  - "backend/app/Http/Controllers/AlertController.php:204-215"
  - "backend/app/Services/EnrollmentService.php:804-812"
  - "backend/app/Services/BillingPayableResolver.php:285-300"
verified_at: "2026-12-27"
status: ready
---
新增課程時，「上課類型」選「輔導」就是免費課，不用填金額，也不會列進未繳名單。

如果它出現在名單裡，先看那門課的類型：不是「輔導」而且填了費用，系統就會當成要收費。課程列若顯示「帳務資料需修正」，是輔導課底下還留著費用、帳單或收款，請到那位學生的帳務看是哪一筆。已經開過帳單或收過錢的課，不要只改類型，先處理帳單；不確定就用「意見與建議」回報課程編號。
