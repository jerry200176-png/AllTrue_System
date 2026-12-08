## 2026-12-08 — fix(schedule): 已刪除合約的排課紀錄不再占用時段
<!-- release-notes: staff_update=staff-2026-12-08-orphan-schedule-occupancy -->
- 修正逐堂調課和固定排課的衝堂檢查。指向已刪除合約的舊排課紀錄會從占用判斷排除。
- 仍有合約的課程、補課及代課依原有規則檢查時段，獨立排課也會保留占用。
