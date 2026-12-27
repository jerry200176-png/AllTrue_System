---
question: "合約堂數可以改多嗎？"
asks:
  - "堂數可以直接加嗎"
  - "8堂想改成12堂"
  - "買的堂數打錯了怎麼改"
  - "總堂數可以調整嗎"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/course-management/ContractAdjustmentChoiceModal.vue:1-104"
  - "frontend/src/components/course-management/ContractAmendmentModal.vue:18-60"
  - "backend/app/Http/Controllers/StudentClassController.php:2818-2855"
  - "backend/app/Services/Billing/BillingCorrection.php:352-462"
  - "backend/app/Http/Controllers/ContractAmendmentController.php:36-58"
verified_at: "2026-12-27"
status: ready
---
要加之後的課，請用「續課」：會另外開一期新的堂數和帳單，不是把原本的合約改多。共用方案按「續課」則是增加方案總堂數。

堂數打錯、還沒收款也還沒開帳單，可以直接更正：到「課程查找」那門課按「⋯」選「合約／堂次調整」，再選「未付款，更正堂數」，加或減都行。要改少或提前結束，同一個視窗選「提前結束／調整合約總堂數」。

已收款或已有繳費回報的，更正堂數會被擋下，請先到帳務中心處理。
