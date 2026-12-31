---
question: "收完錢怎麼傳收據？繳費單、收據在哪裡？"
asks:
  - "收據在哪裡開"
  - "繳費單在哪裡"
  - "怎麼印收據"
  - "收完錢就跳出收據，可以按一下傳給家長嗎"
  - "收據要去哪邊印"
  - "收款後怎麼傳收據給家長"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/AccountingLedgerModal.vue:1582-1629"
  - "frontend/src/components/ReceiptParentDelivery.vue:1-16"
  - "frontend/src/components/ReceiptParentDelivery.vue:49-81"
  - "frontend/src/components/ReceiptModal.vue:40-85"
  - "frontend/src/pages/TuitionCollectionPage.vue:329-350"
  - "frontend/src/components/tuition/BillList.vue:34-80"
  - "frontend/src/lib/billRows.js:152-162"
  - "backend/app/Http/Controllers/PaymentReportController.php:2047-2076"
  - "backend/app/Services/Billing/PaymentReceiptDelivery.php:50-72"
  - "backend/app/Services/Billing/PaymentReceiptDelivery.php:118-133"
verified_at: "2026-12-31"
status: ready
---
單筆登記收款並確認入帳後，可以一鍵傳收據。畫面會顯示這筆收據，核對孩子、實收金額和收件人後按「傳收據給家長」。系統不會自動傳。結果不明先問家長，別重送。

還在等入帳確認就沒有收據。若選「儲存並看下一筆未繳」，會直接進下一筆。

想重印收據，到「帳務中心」→「帳單與收款」→「收款紀錄」按「查看收據」，可補印之前的收據，也能下載或複製。要找上個月的收據或更早的紀錄，切回「帳單」按「查收款與收據」，輸入學生姓名，再按「帳單與收據」。

要傳未繳的繳費單，在「帳單」那列按「⋯」→「傳繳費單」。
