---
question: "續課時可以改時間、換老師嗎？"
asks:
  - "續報想換老師"
  - "下一期要改上課時間怎麼弄"
  - "續課可以換時段嗎"
  - "續課要換星期"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/course-management/RenewalTimeFields.vue:1-40"
  - "frontend/src/components/course-management/PurchaseSessionsModal.vue:1-28"
  - "frontend/src/components/course-management/RenewMonthlyModal.vue:5-80"
  - "backend/app/Http/Controllers/StudentClassController.php:3990-4068"
  - "backend/app/Services/Billing/ContractRenewal.php:907-931"
verified_at: "2026-12-27"
status: ready
---
堂數制可以，續課時一起改。到「課程查找」那門課選「續課」（主按鈕沒有就在「⋯」裡），視窗裡有「新批次老師」和「新批次上課時段」，改好再按「確認續課」。只影響新的一期，舊課不變。

「月結續約」和共用方案的續課沒有這兩個欄位：請先續，再到課程的「編輯」改老師或時段。老師名單只列上課分校的老師，新時段撞課時系統會擋下。
