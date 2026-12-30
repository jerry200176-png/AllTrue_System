---
question: "帳務和續課的正確流程是什麼？"
asks:
  - "收費流程怎麼跑"
  - "續課流程"
  - "從建課到收款的步驟"
  - "每個月帳務要做什麼"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/tuition/BillList.vue:264-277"
  - "frontend/src/components/PaymentEntryModal.vue:76-97"
  - "frontend/src/components/tuition/MonthlyDraftsPanel.vue:100-203"
  - "frontend/src/lib/billCorrectionCopy.js:18-19"
  - "backend/app/Http/Controllers/PaymentReportController.php:535-585"
  - "backend/app/Http/Controllers/AccountingController.php:46-96"
  - "docs/DIRECTOR_PAYMENT_ALERT_RULES.md:66-82"
verified_at: "2026-12-27"
status: ready
---
堂數制：
1. 建好課程，確認堂數和金額。
2. 到「帳務中心」→「帳單與收款」，按「⋯」選「傳繳費單」。
3. 收到錢按「登記收款」，送出就算已收，沒有帳單會一起開。
4. 剩 2 堂以下按「續課」，會開新的一期，再從第 2 步開始。

月結：
1. 平常把點名點完，金額照實際上課算。
2. 到「月結」分頁，核對「可開立」的下一期，按「確認開立」。這時是預估，還不能收款。
3. 月底結算成正式帳單後，再傳繳費單、登記收款。

順序重點：先確認堂數和金額，再收款。收款後才發現金額錯，會比較難改。
