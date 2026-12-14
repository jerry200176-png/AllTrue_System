<!-- release-notes: staff_update=staff-2026-12-14-calendar-parent-feedback -->

## 2026-12-14 — 課表單堂檢視顯示家長留言（Refs #6346）

### 變更摘要
- `frontend/src/lib/calendarEvalRecords.js`：保留 `/api/v1/learning-records` 回傳的 `parent_feedback`（內容、未讀、待回覆與回覆數）。
- `frontend/src/components/calendar/modals/CalendarSessionEditModal.vue`：於既有的評量表紀錄區塊呈現家長留言預覽與「前往家長回覆／前往家長留言」快捷按鈕，不重複建立回覆表單。
- `frontend/src/pages/SmartCalendar.vue`：接線 `@goto-parent-messages` 至既有的 `learning`（`focus: 'feedback'`）導頁入口。
