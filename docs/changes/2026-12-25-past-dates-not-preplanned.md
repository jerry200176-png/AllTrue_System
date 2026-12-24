## 2026-12-25 — fix(course-management): 過去的日期不再顯示「預排」（#6582 第一項）
<!-- release-notes: staff_update=staff-2026-12-25-past-dates-not-preplanned -->
- 依據：負責人 12/25 回報「預排應該只指未來」。
- 一堂課調到平常不上課的星期後，原訂那天不再被推算成一堂（`ContractSessionSchedule::movedAwayDatesByClass`，看堂次列保留的 `OriginalSessionDate`）。課程管理（`session-dates`）與行事曆、月對帳表、TrueFit 今日課程共用的投影服務都用這一條規則。取消的堂次不算；對不上原時段、或那天另有排課，就保留。
- 還會多顯示一格的情況：調到同一門課平常有上課的星期（TD-107）。
- 堂數制：調走的那堂剛好算一堂，所以推算後的總堂數不變；以前原訂日會多占一格，把後面真正的一堂擠掉。
- 仍沒有堂次的過去日期改標「未點名」（清單、月曆、圖例、點開的視窗），點下去一樣可以補登。今天和未來照舊是「預排」；「今天」以台北日期為準。
- 驗證：`MovedLessonOriginProjectionTest`、`CourseSessionCalendar.test.js`、`CourseManager.test.js`、`sessionPlanningStatus.test.js`、`course-planning-clarity.spec.js`（375px、假資料）。
- 還沒做：方案上不完的提示（#6582 第二項）。
- 回滾：還原這個 PR；沒有資料庫變更。
