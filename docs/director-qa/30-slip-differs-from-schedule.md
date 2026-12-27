---
question: "繳費單的金額或堂數和排的課不一樣，為什麼？"
asks:
  - "繳費單堂數不對"
  - "繳費單金額跟課表對不起來"
  - "繳費單怎麼少幾堂"
  - "繳費單上有請假的課"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/lib/billingDocumentView.js:8-35"
  - "frontend/src/lib/billingDocumentView.js:148-255"
  - "backend/app/Http/Controllers/AlertController.php:1053-1265"
  - "backend/app/Http/Controllers/BillingController.php:636-800"
  - "backend/app/Models/ClassSession.php:270-300"
verified_at: "2026-12-27"
status: ready
---
因為繳費單的金額看帳單，下面的日期看課表，兩邊不一定同時變。
・堂數制：金額是整份購買的堂數，不是已排的堂數。還沒排完會寫尚有幾堂「待排課」；請假也會列在日期裡，但不多收。
・月結：金額照那個月的上課；已收過款的帳單，金額固定。
・還沒開帳單：會寫「預估金額（尚無帳單）」。

課排錯，到「課程查找」改堂次後重開繳費單。帳單金額錯，到學生帳務「帳單」那列按「更正帳單」。看不出原因，請用「意見與建議」回報課程編號、哪裡錯、正確應該是多少。
