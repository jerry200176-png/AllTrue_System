---
question: "怎麼找出快上完的學生，提前通知繳費？"
asks:
  - "哪些學生快上完了"
  - "剩兩堂的學生怎麼找"
  - "快要續課的名單"
  - "提前通知家長續費"
  - "還剩幾堂就算快上完"
  - "剩下多少堂時會跳出續課提醒"
  - "還剩幾堂會提醒續課"
  - "剩幾堂該提醒家長繳費"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/tuition/BillList.vue:297-303"
  - "frontend/src/components/tuition/BillList.vue:334-336"
  - "frontend/src/pages/DirectorDashboard.vue:320-322"
  - "frontend/src/pages/DirectorDashboard.vue:1558-1575"
  - "backend/app/Http/Controllers/AlertController.php:717-746"
verified_at: "2026-12-27"
status: ready
---
到「帳務中心」→「帳單與收款」，按「要開帳單」。已繳清、剩 2 堂以下的會寫「續課待處理」，剩最少的排最前面，按「續課」就能加買。

要通知家長：到「今日工作台」的「繳費與續課」，剩堂少的那列按「複製通知」，會複製一段寫好剩幾堂的文字，貼到 LINE 給家長。系統不會自動通知家長。

還沒繳費的學生在「未繳」，不在「要開帳單」；可以把排序改成「剩餘堂數（少到多）」。提醒固定是剩 2 堂以下，目前不能自己改；想更早看到，請用「意見與建議」提出。
