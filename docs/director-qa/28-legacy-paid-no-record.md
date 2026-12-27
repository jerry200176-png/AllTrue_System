---
question: "「需核對（舊資料標已收，查無收款）」怎麼處理才算入帳？"
asks:
  - "舊資料標已收查無收款"
  - "標已收但查無收款怎麼辦"
  - "補登收款在哪裡"
  - "需核對要怎麼變成已收"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/lib/courseMoneyState.js:246-262"
  - "frontend/src/components/tuition/ContractCard.vue:513-545"
  - "frontend/src/components/tuition/LegacyPaidFlagActions.vue:1-34"
  - "frontend/src/components/PaymentEntryModal.vue:76-97"
  - "backend/app/Http/Controllers/PaymentReportController.php:882-1062"
verified_at: "2026-12-27"
status: ready
---
補登收款後才算入帳。先查收據或匯款紀錄，確認真的收過。

到「帳務中心」→「帳單與收款」，選「需核對」，按那列的「核對」打開學生帳務，在課程卡按「⋯」：
・收過：選「已收過，補登收款」，填當時的繳費日期、方式和實際金額，按「登記收款」。送出就入帳，沒有帳單會一起開；少於應收，剩下的會列未繳。
・沒收過：選「其實沒收，改成未繳」並寫原因，之後照一般方式收款。

共用方案改成未繳時，方案內所有課會一起改。不確定有沒有收過，先不要按，請用「意見與建議」回報課程編號。
