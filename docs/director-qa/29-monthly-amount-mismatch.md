---
question: "月結學生「帳單金額和堂數算出的金額不同」，月還沒過完也要核對嗎？"
asks:
  - "月結帳單和堂數金額不同"
  - "這個月還沒結束就叫我核對"
  - "月結需核對要做什麼"
  - "帳單金額跟上課堂數對不上"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/lib/courseMoneyState.js:265-297"
  - "frontend/src/lib/billRows.js:128-146"
  - "backend/app/Services/MonthlyPeriodPaymentService.php:104-150"
  - "backend/app/Services/MonthlyPeriodPaymentService.php:249-292"
  - "backend/app/Services/InvoiceAmountReconciliationService.php:120-172"
verified_at: "2026-12-27"
status: ready
---
只是因為還有課沒上，就不用急著核對。月底前「已上」本來就會比帳單少；課程月中停掉，會顯示「本月尚未結束」。

月底過後：
・還沒收款的帳單，會自動照實際上課堂數計算。
・已經收過款的帳單，金額不會自己變，才需要核對。

到「帳務中心」按「需核對」，打開學生帳務比對堂數。金額沒錯也收齊了，按「已核對」；金額要改，按「回報給總部」，不要先作廢帳單。

如果月中就出現，而且加上還沒上的課金額仍不同，多半是開帳單後加課或取消課，請先核對課表。
