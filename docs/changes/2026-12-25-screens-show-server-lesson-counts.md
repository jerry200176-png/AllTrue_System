## 2026-12-25 — fix(courses): 畫面不再自己加減堂數，只顯示系統給的已用與剩餘（#6612 第 4 步）
<!-- release-notes: staff_update=staff-2026-12-25-screens-show-server-lesson-counts -->
- 課程管理的共用方案「已用」改用系統回傳的 `package_used_sessions`，不再用總堂數減剩餘。方案上課超出購買時，以前最多只顯示到總堂數，現在顯示實際已用；「加購／設定總堂數」視窗同值，所以設定的總堂數不能小於實際已用。
- 單科合約的已用、剩餘改用 `sessions_used`、`remaining_sessions`；系統沒給時顯示「—」，不再數堂次補一個數字。學生列表的進度條同樣不再自己推算。
- 智慧行事曆刪掉已經沒有入口的舊新增／編輯表單送出程式：它會自己算剩餘堂數送回伺服器，而那個新增端點早已停用（回 410）。
- 新增 `lessonArithmeticRatchet.test.js`：`frontend/src` 自己加減堂數的行數只能變少。
- 回滾：還原這個 PR；沒有資料庫變更。
