---
question: "確認入帳後去哪裡開收據？繳費單、收據在哪裡？"
asks:
  - "收據在哪裡開"
  - "繳費單在哪裡"
  - "怎麼印收據"
  - "收據怎麼給家長"
  - "收據要去哪邊印"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/pages/TuitionCollectionPage.vue:329-350"
  - "frontend/src/components/tuition/BillList.vue:34-80"
  - "frontend/src/components/tuition/BillList.vue:150-160"
  - "frontend/src/components/ReceiptModal.vue:64-83"
  - "frontend/src/lib/billRows.js:152-162"
  - "backend/app/Http/Controllers/PaymentReportController.php:2044-2062"
verified_at: "2026-12-27"
status: ready
---
收據不用另外開，入帳後就有。都在「帳務中心」→「帳單與收款」。

收據：到「收款紀錄」找到那筆，按「查看收據」，可以「列印」「下載圖片」「複製文字」「複製圖片」。預設只列這個月。不記得日期，就按「查收款與收據」，輸入學生姓名，再按「帳單與收據」。

繳費單：在「帳單」找到那一列，按「⋯」選「傳繳費單」，可以傳給家長、複製或下載。

還沒入帳不會有收據；已繳清就不會有繳費單。要看以前的帳單，按那列的「收款與收據」。
