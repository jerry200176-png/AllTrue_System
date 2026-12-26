## 2026-12-26 — fix(calendar): 行事曆取消的是點到的那一堂，不再用合約預設時間猜（in-app #690）
<!-- release-notes: staff_update=staff-2026-12-26-calendar-cancel-clicked-lesson -->

- 同一份合約同一天有兩堂、合約預設時間剛好在中間時（15:00 與 17:00，預設 16:00），行事曆的「取消本堂」會取消到另一堂已點名的課：點名作廢、堂數沖回、還自動補建一堂。
- 原因：`SmartCalendar.vue` 的 `cancelTargetSession` 拿「合約＋日期＋合約預設時間」重找一次，兩堂距離相同時選已上課那一堂。點擊當下記下的那一堂（`historySessionId`）沒有被用到。「改到其他合約」讀同一個目標，風險相同。
- 現在取消與改派都用點到的那一堂（`resolveClickedSessionRow`）；只有不是從格子打開的視窗才退回時間比對。
- 確認視窗寫出要取消的日期與時間，已點名的課會標「已點名」。
- 沒有後端變更、沒有 migration。驗證：`classSessionPick.test.js`、`CalendarSessionEditModal.test.js`。
