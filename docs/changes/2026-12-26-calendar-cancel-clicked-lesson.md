## 2026-12-26 — fix(calendar): 行事曆取消的是點到的那一堂，不再用合約預設時間猜（in-app #690）
<!-- release-notes: staff_update=staff-2026-12-26-calendar-cancel-clicked-lesson -->

- 同一份合約同一天有兩堂、合約預設時間剛好在中間時（15:00 與 17:00，預設 16:00），行事曆的「取消本堂」會取消到另一堂已點名的課：點名作廢、堂數沖回、還自動補建一堂。
- 原因：`SmartCalendar.vue` 的 `cancelTargetSession` 拿「合約＋日期＋合約預設時間」重找一次，兩堂距離相同時選已上課那一堂。點擊當下記下的那一堂（`historySessionId`）沒有被用到。「改到其他合約」讀同一個目標，風險相同。
- 現在取消與改派都用點到的那一堂（`resolveClickedSessionRow`）；只有不是從格子打開的視窗才退回時間比對。
- 點到的那一堂在畫面刷新後不見或被移到別天時，不會改選同一天的另一堂：取消鈕消失，要重新點選。按下確認時再核對一次編號、日期與狀態，對不上就不送出。
- 從行事曆格子打開時，直接用那一格自己的堂次編號，不再用時間去找；那一格沒有堂次（只是預排）就不能取消，也不會借用同一天的別堂。
- 按下確認時連上課時間一起核對：同一天被改過時間的課，要重新點選。
- 視窗上的點名狀態也改看點到的那一堂。
- 確認視窗寫出要取消的日期與時間，已點名的課會標「已點名」。
- 後端：`PATCH class-sessions/{id}` 可帶 `expected`（確認當下看到的日期、起訖時間、狀態），在鎖內比對，不同就回 409 `lesson_changed_since_confirm`，資料不變。不帶就和以前一樣。沒有 migration。驗證：`classSessionPick.test.js`、`CalendarSessionEditModal.test.js`。
