---
question: "已登記繳費，去哪裡確認入帳？待查帳找不到怎麼辦？"
asks:
  - "確認入帳在哪裡"
  - "待查帳不見了"
  - "登記完要去哪裡確認"
  - "找不到待確認的收款"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/PaymentEntryModal.vue:76-97"
  - "frontend/src/components/PaymentEntryModal.vue:324-327"
  - "frontend/src/components/tuition/BillList.vue:22-60"
  - "frontend/src/pages/TuitionCollectionPage.vue:1354-1367"
  - "backend/app/Http/Controllers/PaymentReportController.php:715-862"
verified_at: "2026-12-27"
status: ready
---
現在主任按「登記收款」，送出就算已收，不用再確認一次，所以在待確認裡找不到是正常的。

要確認有沒有登記成功：到「帳務中心」→「帳單與收款」→「收款紀錄」，看那天的紀錄。預設只列這個月，繳費日期在別的月份，要先改起日和迄日再按「查詢」。

「待查帳」已改名為「待確認入帳」，只剩還沒處理的回報：在「帳單」上方按「待確認入帳」，核對後按「確認入帳」；不對就按「⋯」選「退回」。

兩邊都找不到，代表沒有登記成功，請重新登記一次。
