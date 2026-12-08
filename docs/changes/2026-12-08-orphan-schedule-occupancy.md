## 2026-12-08 — fix(schedule): 已刪除合約的排課紀錄不再占用時段
<!-- release-notes: staff_update=staff-2026-12-08-orphan-schedule-occupancy -->
- 修正逐堂調課和固定排課的衝堂檢查。稽核確認合約已刪除時，排除這份合約留下的舊排課紀錄。
- 找不到刪除證明的排課紀錄繼續占用，補課、代課和獨立排課依既有規則檢查。
