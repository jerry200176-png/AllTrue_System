---
question: "刷卡到班、離班怎麼用 Telegram 通知家長？"
asks:
  - "到離班通知怎麼用 Telegram"
  - "可以用 Telegram 通知家長到班和離班嗎"
  - "怎麼讓家長用 Telegram 收到到班訊息"
  - "孩子到班提醒只想用 TG 通知怎麼開"
  - "用 TG 傳到離班通知"
  - "刷卡通知怎麼改用 Telegram，會附照片嗎"
  - "家長沒收到 Telegram 到班或刷退通知怎麼辦"
  - "家長怎麼綁 Telegram 通知"
  - "家長如何綁定 Telegram"
  - "已經有 Telegram 還需要重新綁定一次嗎"
  - "家長不想收 LINE 可以改 Telegram 嗎"
  - "家長的 Telegram 怎麼驗證"
  - "用 Telegram 接收到班離班通知，能省下 LINE 通知費用嗎"
  - "學生進出通知能改成 Telegram 嗎"
  - "同一個家長會同時收到 LINE 跟 Telegram 嗎"
audiences: [director]
screen: line-integration
evidence:
  - "frontend/src/lib/navigationRegistry.js:21-25"
  - "frontend/src/pages/LineIntegration.vue:110-129"
  - "frontend/src/pages/LineIntegration.vue:270-295"
  - "frontend/src/components/parent/ParentSettingsTab.vue:80-84"
  - "frontend/src/components/ParentTelegramBind.vue:49-58"
  - "backend/app/Support/LineNotifySettings.php:16-48"
  - "backend/app/Http/Controllers/TelegramBindCodeController.php:12-24"
  - "backend/app/Http/Controllers/TelegramWebhookController.php:85-108"
  - "backend/app/Services/ParentBinding/TelegramBindCodeService.php:13-46"
  - "backend/app/Services/ParentBinding/VerifiedTelegramRecipients.php:22-57"
  - "backend/app/Services/Line/SwipeTelegramDelivery.php:22-55"
verified_at: "2026-12-31"
status: ready
---
主任到「設定」→「家長 LINE 通知」→「家長通知管道」，開啟「優先用 Telegram 通知到班、離班」。各分校預設關閉。若無法開啟，請管理員先完成分校機器人與私聊驗證設定。

家長用已綁定孩子的 LINE 登入「家長入口」，完成監護人驗證，到「設定」按「綁定 Telegram 通知」。10 分鐘內私訊本校機器人，輸入「/start 綁定碼」，把綁定碼換成畫面上的代碼。不要貼到群組。可在原對話重新驗證。

開啟後，已為這名孩子完成本校私聊驗證的家長只收 Telegram 文字，不另傳 LINE 或照片。其他家長依分校的 LINE 設定通知。繳費單與收據另有開關。
