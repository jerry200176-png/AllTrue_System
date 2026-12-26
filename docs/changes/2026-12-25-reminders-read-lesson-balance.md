## 2026-12-25 — fix(billing): 催繳與低堂數提醒改看共用方案的剩餘堂數，同一方案只提醒一次（#6612 第 3 步之一）
<!-- release-notes: staff_update=staff-2026-12-25-reminders-read-lesson-balance -->

- 四個服務不再自己讀堂數欄位，改讀 `LessonBalance`：`DunningService`、`NotificationSyncService`、`ClosedCourseReminderCensus`、`ExceptionWorkflowCandidateGenerator`。沒有新公式、沒有 migration、不改資料。
- 共用方案：低堂數催繳與站內低堂數通知看方案剩餘，同一方案只發一則；冷卻期跟著方案算，換一科掛名不會重發。已停用的方案不提醒。
- 未繳費通知仍是每科一則（各科金額不同），裡面的剩餘堂數改成方案的數字。
- 堂數不明（欄位是空的）不再寫成「剩餘 0 堂」，改成不寫堂數。
- 單科合約的堂數來源不變，仍是欄位值；名單與補課時段不變。
- 兩處先不改、等決定：單科合約判斷「是否已續課」、以及單科合約補課時段避開已停課合約時，遇到共用方案的科目仍看那一科的欄位值。改了會讓單科合約的結果不同。
- FIT-23 基準 325 → 315。
- 驗證：`ReminderLessonBalanceTest`；單科案例在改動前的程式上同樣通過。
