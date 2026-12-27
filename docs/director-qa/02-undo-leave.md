---
question: "不小心把學生按成請假，怎麼取消請假？"
asks:
  - "請假按錯了怎麼改回來"
  - "學生後來有來要怎麼取消請假"
  - "請假可以撤銷嗎"
  - "誤按請假怎麼救"
audiences: [director]
screen: attendance
evidence:
  - "frontend/src/pages/AttendancePage.vue:776-795"
  - "frontend/src/pages/AttendancePage.vue:2646-2680"
  - "frontend/src/components/course-management/SessionEditModal.vue:22-60"
  - "frontend/src/lib/leaveUndo.js:1-58"
  - "backend/app/Http/Controllers/ScheduleController.php:790-890"
  - "backend/app/Services/CourseLeaveCascadeService.php:1143-1215"
verified_at: "2026-12-27"
status: ready
---
可以取消，但只有主任能按。到「出缺勤」找到那筆請假紀錄，按「取消請假」；或到「課程查找」點那一堂，在「單堂檢視」按「取消請假」。那堂會變回還沒上，之前因請假補在最後的那一堂也會收回。學生其實有來的話，取消後再點名。

上完課才「補請假」的，或補在最後的那堂已經過期、上過了，系統不會讓你直接取消。請按畫面上的「填寫核對需求」，沒有這個按鈕就用「意見與建議」回報。
