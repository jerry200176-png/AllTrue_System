## 2026-12-09 — fix(schedule): 刪除合約時一併刪掉它的排課紀錄
<!-- release-notes: silent_ship=silent-2026-12-09-delete-course-removes-schedule-rows -->
<!-- silent-reason: 12-08 已公告「刪除合約後可重新使用排課時段」，這次只把源頭補上並加夜間計數，教職員操作不變 -->
- 刪除合約時，同一筆交易內刪掉這份合約的排課紀錄，不再留下佔住老師時段的舊紀錄（站內 #650、#651 的源頭）。
- 夜間檢查新增 `schedule_row_without_course`（只觀察）：找不到合約的排課紀錄有幾筆。
