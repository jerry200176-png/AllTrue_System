# 課表單堂檢視顯示家長留言（Refs #6346）

## 問題
老師在「我的課表」點擊課程進入單堂詳細資訊時，原本已透過 `/api/v1/learning-records` 載入評量紀錄，但前端 `toCalendarEvalRecords` 將 API 回傳的 `parent_feedback` 丟棄，導致老師在課表檢視中完全看不到家長留言。

## 修正
1. `frontend/src/lib/calendarEvalRecords.js`：保留評量紀錄中的 `parent_feedback`（內容、未讀狀態、尚未回覆旗標與回覆數）。
2. `frontend/src/components/calendar/modals/CalendarSessionEditModal.vue`：於既有的評量表紀錄區塊內呈現家長留言摘要與「前往家長回覆／前往家長留言」快捷按鈕，不重複建立回覆表單。
3. `frontend/src/pages/SmartCalendar.vue`：接線 `goto-parent-messages` 至既有的 `learning`（`focus: 'feedback'`）導頁入口。
