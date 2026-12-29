---
question: "已經收款了，為什麼還顯示未繳？"
asks:
  - "繳過了還是未繳"
  - "登記收款了還在未繳名單"
  - "明明收了錢怎麼還欠"
  - "家長繳了系統沒變"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/AccountingLedgerModal.vue:58-72"
  - "frontend/src/components/AccountingLedgerModal.vue:162-220"
  - "frontend/src/components/tuition/ContractCard.vue:488-503"
  - "backend/app/Http/Controllers/PaymentReportController.php:364-400"
  - "backend/app/Http/Controllers/PaymentReportController.php:721-862"
verified_at: "2026-12-27"
status: ready
---
通常是錢只收到一部分、記在另一門課或另一個月，或還停在「待確認入帳」。

到「帳務中心」的「帳單與收款」，搜尋學生、點姓名打開帳務，依序看：
1. 有「待確認入帳」：核對後按「確認入帳」，確認前不算已收。
2. 「帳單」表格：看是哪一科、哪個月還有「未繳」。每張帳單分開算，付了這張不會抵另一張。
3. 「收款紀錄」：看這筆錢記在哪一門課。

如果記錯課、記錯月份，或帳單已收齊卻仍寫未繳，請用「意見與建議」回報課程編號、哪裡錯、正確應該是多少，由總部更正。
