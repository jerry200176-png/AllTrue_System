---
question: "明明有空位卻顯示已滿或已有排課，怎麼查？"
asks:
  - "老師有空卻排不進去"
  - "顯示已達上限不能排"
  - "時段明明沒人卻說衝堂"
  - "為什麼不能加學生到這個時段"
  - "同一科還有堂數，怎麼不能再排"
  - "同一科排不進去"
  - "學生還有堂數，無法排課"
audiences: [director]
screen: calendar
evidence:
  - "frontend/src/lib/slotOccupancy.js:1-80"
  - "frontend/src/pages/SmartCalendar.vue:99-107"
  - "backend/app/Services/ScheduleGuardService.php:1749-1868"
  - "backend/app/Services/ScheduleGuardService.php:1902-1985"
verified_at: "2026-12-27"
status: ready
---
先看錯誤訊息，後面的「此時段已有」會寫出是哪位學生、哪一科占住。再到「班級行事曆」切到那一週，清掉老師、教室和學生的篩選看一次。

常見原因：那個時段已有一對一，就不能再加人；老師同時段最多 3 位學生，要排一對二時已有 2 位就算滿；教室容量要把老師也算進去；舊課沒有結束，還占著時段。舊課不上了，到「課程查找」選「結束課程（不再續課）」就會空出來。看起來都不對，請用「意見與建議」回報日期、時間和老師。
