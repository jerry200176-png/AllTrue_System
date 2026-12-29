---
question: "怎麼把繳費單直接傳到家長的 LINE？為什麼有的學生不能傳？"
asks:
  - "繳費單傳給家長"
  - "LINE 傳繳費單"
  - "為什麼不能傳給家長"
  - "繳費單怎麼發 LINE"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/PaymentSlipModal.vue:35-66"
  - "frontend/src/components/PaymentSlipModal.vue:214-261"
  - "frontend/src/lib/billingDocState.js:10-21"
  - "backend/app/Http/Controllers/AlertController.php:1014-1043"
  - "backend/app/Http/Controllers/BillingController.php:824-868"
  - "backend/app/Http/Controllers/BillingController.php:905-972"
verified_at: "2026-12-27"
status: ready
---
到「帳務中心」→「帳單與收款」，那列按「⋯」選「傳繳費單」，看過內容按「傳給家長」，再按「傳送」。圖片和金額會用本校 LINE 傳出，傳出後收不回；系統不會自己傳。

不能傳的常見原因：
・家長還沒綁定本校 LINE。
・月結或共用方案還沒開帳單，金額只是預估。
・金額需要核對，或已繳清、已有回報等確認。
・10 分鐘內剛傳過同一張。

金額是預估或家長沒綁定時，可以改用「複製文字」或「下載圖片」自己傳；金額還要核對的，請先處理好再傳。
