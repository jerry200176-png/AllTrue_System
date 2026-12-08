## 2026-12-08 — fix(schedule): 久未上課的堂數課不再卡老師在其他分校的時段（#5588 B3）
<!-- release-notes: staff_update=staff-2026-12-08-idle-count-slot -->

- 問題（#5588 B3）：堂數課還有剩餘堂數、但很久沒有上課時，它的每週固定時段會一直擋住同一位老師在其他分校排同一時段。
- Founder 2026-12-08 選項 1：最近 30 天沒有任何有效堂次（且開課超過 30 天）的堂數課，不再擋其他分校的每週時段；重新排課後照常保留。同分校規則不變。
- 改法：`StudentClass::applyNotIdleCountSeat()`，只用在 `ScheduleGuardService::loadTeacherRecurringCourses()` 的跨分校查詢。
