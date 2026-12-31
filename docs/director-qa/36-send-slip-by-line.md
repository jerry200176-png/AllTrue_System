---
question: "怎麼把繳費單直接傳到家長的 LINE 或 Telegram？為什麼不能傳給家長？"
asks:
  - "繳費單傳給家長"
  - "LINE 傳繳費單要點哪裡"
  - "傳給家長按不了"
  - "繳費單怎麼發 LINE"
  - "Telegram 帳單通知怎麼開？可以手動一鍵傳送繳費單跟收據嗎"
  - "可以用 Telegram 傳繳費單嗎"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/lib/billRows.js:152-164"
  - "frontend/src/lib/billingDocState.js:10-22"
  - "frontend/src/components/PaymentSlipModal.vue:33-75"
  - "frontend/src/components/PaymentSlipModal.vue:294-351"
  - "frontend/src/pages/LineIntegration.vue:110-120"
  - "frontend/src/pages/LineIntegration.vue:287-297"
  - "backend/app/Support/LineNotifySettings.php:16-35"
  - "backend/app/Services/Billing/TelegramBillingRoute.php:43-84"
  - "backend/app/Http/Controllers/BillingController.php:922-943"
  - "backend/app/Http/Controllers/LineWebhookController.php:497-534"
verified_at: "2026-12-31"
status: ready
---
到「帳務中心」→「帳單與收款」，在帳單那列按「⋯」→「傳繳費單」。核對金額、人數和管道，按「傳給家長」。舊預覽若再跳出確認，核對後按「傳送」。

Telegram 帳單通知預設關閉。到「家長 LINE 通知」→「家長通知管道」，開啟「繳費單與收據優先用 Telegram」。如無法開啟，先完成分校機器人和私聊驗證設定。開啟不會自動傳。同校已驗證私聊的家長優先收 Telegram，其他符合資格者收 LINE，每人只走一種管道。

不能傳時，查看家長是否已驗證、是否已開單、金額是否待核對、已回報或已繳清。10 分鐘內不重送同一張，結果不明先問家長。
