---
question: "可以只印當天課表嗎？列印日期為什麼和標題不同？"
asks:
  - "只想印今天的課表"
  - "列印出來是整週怎麼改"
  - "印出來的日期不對"
  - "課表怎麼印單日"
audiences: [director]
screen: calendar
evidence:
  - "frontend/src/components/calendar/CalendarPrintDialog.vue:22-45"
  - "frontend/src/components/calendar/CalendarPrintDialog.vue:146-151"
  - "frontend/src/components/calendar/CalendarPrintDialog.vue:176-215"
  - "frontend/src/pages/SmartCalendar.vue:630-640"
  - "frontend/src/lib/calendarPrint.js:26-50"
  - "backend/app/Http/Controllers/ClassSessionController.php:192-225"
verified_at: "2026-12-27"
status: ready
---
可以。到「班級行事曆」按「列印課表」，把「範圍」從「本週」改成「當日」，確認旁邊的「日期」，再按「列印／另存 PDF」。

日期不同通常有兩個原因。第一，列印視窗的日期不會跟著行事曆切換，你在行事曆翻到別天，視窗裡可能還是原本那天，印之前請自己改「日期」。第二，選「本週」時標題會寫週一到週日的範圍，不是單一天。標題後面的「生成」是列印當下的時間，不是上課日期。
