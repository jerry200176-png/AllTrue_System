---
question: "行事曆上「無評量紀錄」正常嗎？"
asks:
  - "尚無評量紀錄是什麼意思"
  - "行事曆點開沒有評量"
  - "評量怎麼沒有顯示"
  - "老師寫了評量但看不到"
audiences: [director]
screen: calendar
evidence:
  - "frontend/src/components/calendar/modals/CalendarSessionEditModal.vue:228-282"
  - "frontend/src/lib/calendarEvalRecords.js:1-31"
  - "frontend/src/pages/SmartCalendar.vue:2536-2563"
  - "backend/routes/api/teaching.php:112-113"
verified_at: "2026-12-27"
status: ready
---
還沒上過課的話是正常的。「尚無評量紀錄」是說這門課到今天為止沒有評量，例如新課還沒開始，或剛續課換成新的一期。

已經有評量的會列出來：老師還沒寫的是「未填」，寫好等你看的是「待審核」。上過課卻一筆都沒有，先確認那堂有沒有點名，再到「學習評量」用學生姓名查一次。那邊有、行事曆沒有，請用「意見與建議」回報課程編號和日期。看到「重新載入評量」，是剛才沒讀到資料，按一下就好。
