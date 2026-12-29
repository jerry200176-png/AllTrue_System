---
question: "已取消的課可以復原嗎？"
asks:
  - "取消錯了怎麼救回來"
  - "不小心按到取消堂次"
  - "取消的課想恢復"
  - "刪掉的那堂課可以加回來嗎"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/components/course-management/CourseManager.vue:368-379"
  - "frontend/src/components/course-management/CourseManager.vue:434-438"
  - "frontend/src/components/course-management/RestoreCancelledSessionDialog.vue:1-99"
  - "backend/app/Http/Controllers/ClassSessionController.php:1269-1390"
  - "backend/app/Models/ScheduleAuditLog.php:51-56"
verified_at: "2026-12-27"
status: ready
---
可以，多數誤取消的課能復原。到「課程查找」那門課按「管理課程」，切到「堂次」，按「含幾堂已調走／取消」展開，再按那一堂的「復原」，填原因後按「復原這堂課」。排課、點名、評量和堂數會一起回來。

取消時系統可能已在最後補了一堂，復原後請看有沒有多排，多的那堂要自己取消。同一時段已排別的課、或課程已結算，會被擋下並說明原因。畫面寫「目前無法直接復原」時，請用「意見與建議」回報課程編號和日期。
