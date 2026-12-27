---
question: "家長怎麼綁定 LINE？有沒有更簡單的方法？"
asks:
  - "LINE 綁定怎麼做"
  - "家長綁不上 LINE"
  - "綁定 QR code 在哪"
  - "家長 LINE 怎麼連"
audiences: [director]
screen: binding-management
evidence:
  - "frontend/src/pages/BindingManagementPage.vue:60-70"
  - "frontend/src/pages/StudentsList.vue:683-695"
  - "frontend/src/components/LinePairingDialog.vue:1-26"
  - "backend/app/Http/Controllers/LineWebhookController.php:162-250"
  - "backend/app/Http/Controllers/LineWebhookController.php:285-333"
  - "backend/app/Http/Controllers/StudentController.php:772-805"
verified_at: "2026-12-27"
status: ready
---
家長先加入分校的 LINE 官方帳號，再傳「綁定 學生姓名 家長手機」，例如：綁定 王小明 0912345678。手機要和學生資料裡登記的家長手機一樣。

更簡單的是掃 QR：到「學生管理」編輯那位學生，在「LINE 綁定家長」按「產生綁定 QR」，家長用 LINE 掃描後按送出。一組只能用一次，只綁這一位學生，兄弟姊妹要各產生一組。看不到這個按鈕，代表分校還沒開放，請先用傳文字的方式。

綁不上：到「設定」→「家長 LINE 綁定」，打開「家長綁不上怎麼辦」照著核對。每個分校的 LINE 要分開綁。
