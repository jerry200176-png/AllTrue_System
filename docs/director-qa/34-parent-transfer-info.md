---
question: "去哪裡看家長回報的匯款資訊？"
asks:
  - "家長匯款後五碼在哪看"
  - "家長說匯款了去哪裡查"
  - "匯款帳號後5碼"
  - "家長回報繳費在哪"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/pages/TuitionCollectionPage.vue:288-296"
  - "frontend/src/components/AccountingLedgerModal.vue:315-365"
  - "frontend/src/components/PaymentEntryModal.vue:50-59"
  - "frontend/src/components/parent/ParentBillingTab.vue:101-107"
  - "backend/routes/api/parent_and_comms.php:42-42"
  - "backend/routes/api/director.php:190-202"
  - "backend/app/Http/Controllers/PaymentReportController.php:629-660"
verified_at: "2026-12-27"
status: ready
---
家長現在不能自己在系統裡回報匯款；家長端的「繳費」頁只會請他聯絡補習班。所以要請家長把日期、金額和帳號後 5 碼傳給你，由你登記。

登記：「帳務中心」→「帳單與收款」，那列按「登記收款」，選「匯款」，填「帳號後5碼」和金額。

之後要查：
・「收款紀錄」：日期下方會寫「後5碼」和備註，可用學生、日期、付款方式篩選。
・學生帳務的「收款紀錄」：點開可以看每一筆。

以前留下、還沒處理的回報，在「待確認入帳」。系統不會自動比對銀行帳戶，錢有沒有進來要自己查。
