---
question: "字太大或太小可以調嗎？"
asks:
  - "字太小看不清楚"
  - "字好小看不到"
  - "字體怎麼放大"
  - "字太大畫面擠"
  - "字級在哪裡調"
audiences: [director]
screen: profile
evidence:
  - "frontend/src/App.vue:425-440"
  - "frontend/src/components/TextSizeToggle.vue:1-33"
  - "frontend/src/composables/useTextSize.js:3-39"
  - "frontend/src/pages/DirectorDashboard.vue:23-25"
  - "frontend/src/pages/ProfileCenterPage.vue:24-28"
verified_at: "2026-12-27"
status: ready
---
可以，有「標準」「稍大」「大」三種。

點右上角自己的名字，在「字級」選一種，馬上生效，每一頁都會跟著變。「今日工作台」和「課程查找」的上方也有同樣的按鈕。

選「大」覺得畫面太擠，改用「稍大」。最小就是「標準」，系統沒有更小的選項；想再縮小，只能用瀏覽器的縮放功能。

這個設定記在你用的那台電腦或手機，換一台、換瀏覽器或清除瀏覽資料後，要再選一次。
