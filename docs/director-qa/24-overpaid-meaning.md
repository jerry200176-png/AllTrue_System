---
question: "登記收款後顯示多收或多繳，是什麼意思？"
asks:
  - "多收是什麼"
  - "為什麼顯示多繳"
  - "多收的錢怎麼處理"
  - "收款金額登錯了怎麼改"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/AccountingLedgerModal.vue:59-115"
  - "frontend/src/components/AccountingLedgerModal.vue:937-958"
  - "frontend/src/pages/TuitionCollectionPage.vue:619-645"
  - "backend/app/Http/Controllers/AccountingController.php:640-705"
  - "backend/app/Http/Controllers/PaymentReportController.php:1762-1920"
  - "frontend/src/components/BillCorrectionDialog.vue:106-134"
verified_at: "2026-12-27"
status: ready
---
意思是收到的錢比那張帳單的應收多。常見是同一筆登了兩次，或帳單後來改少。多收不會自動抵其他帳單，也不會自動退費。

到「帳務中心」打開學生帳務，看「要先處理」：
・重複登記：按「撤銷這筆收款」並寫原因，紀錄會保留。
・錢真的多收：先不要撤銷，請回報總部核對。

已入帳的金額不能直接改數字。金額登錯、撤銷被擋，或不確定時，請用「意見與建議」回報課程編號、現在記多少、正確應該是多少，由總部更正。「更正帳單」改的是應收，不會改已收的錢。
