## 2026-12-25 — fix(course-management): 過去的日期不再顯示「預排」（#6582 第一項）
<!-- release-notes: staff_update=staff-2026-12-25-past-dates-not-preplanned -->
- 依據：負責人 12/25 回報「預排應該只指未來」。
- 一堂課調到別天後，原訂那天不再被推算成一堂（`ContractSessionSchedule::movedAwayDatesByClass`，看堂次列保留的 `OriginalSessionDate`）。課程管理（`session-dates`）與行事曆、月對帳表、老師今日課程共用的投影服務都用這一條規則。取消的堂次不算；現在排在固定上課時段上的堂次也不算（改上課星期時系統會重排堂次，那不是調課）；那天每個固定時段都從同一時間調走、也沒有另外排課，才不顯示；對不上就保留。
- 堂數制：調走的那堂仍算在購買堂數內，所以推算後的總堂數不變；以前原訂日會多占一格，把後面真正的一堂擠掉。
- 仍沒有堂次的過去日期改標「未點名」（清單、月曆、圖例、點開的視窗），點下去一樣可以補登。今天和未來照舊是「預排」；「今天」以台北日期為準。
- 驗證：`MovedLessonOriginProjectionTest`、`CourseSessionCalendar.test.js`、`CourseManager.test.js`、`sessionPlanningStatus.test.js`、`course-planning-clarity.spec.js`（375px、假資料）。
- 還沒做：方案上不完的提示（#6582 第二項）。
- 回滾：還原這個 PR；沒有資料庫變更。
