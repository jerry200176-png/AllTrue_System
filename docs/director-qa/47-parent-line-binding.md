---
question: "家長怎麼綁定 LINE？有沒有更簡單的方法？"
asks:
  - "LINE 綁定怎麼做"
  - "家長綁不上 LINE"
  - "綁定 QR code 在哪"
  - "家長 LINE 怎麼連"
  - "家長沒登記手機怎麼綁定"
  - "家長還沒綁定過，主任要先把手機號碼輸入系統嗎"
audiences: [director]
screen: binding-management
evidence:
  - "frontend/src/pages/LineIntegration.vue:184-211"
  - "frontend/src/pages/LineIntegration.vue:503-567"
  - "frontend/src/pages/BindingManagementPage.vue:61-70"
  - "frontend/src/pages/StudentsList.vue:683-695"
  - "frontend/src/components/LinePairingDialog.vue:1-26"
  - "backend/app/Http/Controllers/LineWebhookController.php:181-245"
  - "backend/app/Http/Controllers/LineWebhookController.php:247-275"
  - "backend/app/Http/Controllers/LineWebhookController.php:331-390"
verified_at: "2026-12-31"
status: ready
---
家長加了好友後還要綁定孩子，請在各分校的 LINE 官方帳號分別操作。

若歡迎訊息有「綁定孩子」，點開填孩子姓名、關係和家長手機，回 LINE 按「傳送」，等分校確認。

未登記手機可用專屬碼，不用先輸入家長手機。到「學生管理」編輯學生，在「LINE 綁定家長」按「產生綁定 QR」。家長用 LINE 掃碼後送出。要幫兩個孩子綁定 LINE 就分別產生，一碼限用一次。沒看到按鈕請私訊分校。

已登記手機可私訊「綁定 學生姓名 家長手機」，各空一格。收到「綁定成功」後核對姓名和分校。綁不上請到「設定」→「家長 LINE 綁定」看「家長綁不上怎麼辦」。
