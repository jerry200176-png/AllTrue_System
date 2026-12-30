---
question: "「等你確認」和「等你確認收款」差在哪？"
asks:
  - "等你確認是什麼"
  - "等你確認收款是什麼"
  - "待確認入帳是什麼意思"
  - "這兩個狀態差在哪"
  - "課已結束，合約有欠費要如何收款"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/lib/courseMoneyState.js:225-263"
  - "frontend/src/lib/courseMoneyState.js:299-307"
  - "frontend/src/components/tuition/ContractCard.vue:120-144"
  - "backend/app/Http/Controllers/AccountingController.php:236-262"
  - "backend/app/Http/Controllers/AccountingController.php:276-295"
verified_at: "2026-12-27"
status: ready
---
這兩個是舊的說法，現在畫面已經改掉：
・「等你確認」現在叫「待確認入帳」：有一筆繳費回報，還沒人按確認。錢真的收到就按「確認入帳」，才算已收；沒收到就按「退回」。
・「等你確認收款」原本是指課已經結束、錢還沒收，現在直接寫「未繳」。要收就按「登記收款」；確定不收，按那列的「⋯」選「改成不收」。

簡單分：前者是有人說繳了，等你核對；後者是還沒收到錢。兩種都在「帳務中心」的「帳單與收款」，用上方的「待確認入帳」和「未繳」篩選。
