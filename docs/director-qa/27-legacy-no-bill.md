---
question: "「舊制無帳單」「例外待處理」是什麼？怎麼處理？"
asks:
  - "舊制無帳單是什麼"
  - "例外待處理怎麼處理"
  - "已結清課程裡的標籤"
  - "舊資料沒有帳單怎麼辦"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/pages/TuitionCollectionPage.vue:102-105"
  - "frontend/src/pages/TuitionCollectionPage.vue:404-412"
  - "frontend/src/pages/TuitionCollectionPage.vue:459-490"
  - "frontend/src/components/tuition/ContractCard.vue:513-531"
  - "backend/app/Http/Controllers/AccountingController.php:180-250"
verified_at: "2026-12-27"
status: ready
---
・「舊制無帳單」：舊資料標了已收，但系統裡沒有帳單，也查不到收款。
・「例外待處理」：收到的錢比應收多。

兩個都在「帳務中心」→「帳單與收款」，清單最下面的「已結清課程」。按那列的「繳費明細」打開學生帳務：
・舊制無帳單：在課程卡按「⋯」，真的收過選「已收過，補登收款」；沒收過選「其實沒收，改成未繳」。
・例外待處理：看「要先處理」寫多收多少，重複登記的按「撤銷這筆收款」。

卡片上沒有這些選項，或分不出錢從哪來，請用「意見與建議」回報課程編號，由總部核對。
