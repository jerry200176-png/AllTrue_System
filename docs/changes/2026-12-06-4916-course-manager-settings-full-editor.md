## 2026-12-06 — 管理課程視窗：「只改上課時間」存完後，再按「設定」會回到完整編輯（#4916）
<!-- release-notes: silent_ship=silent-2026-12-06-4916-course-manager-settings-full-editor -->
<!-- silent-reason: the new 管理課程 window is behind VITE_COURSE_MANAGER_V1, which is off in production; no staff screen changes until it is turned on -->

- 只影響還沒開放的新「管理課程」視窗（VITE_COURSE_MANAGER_V1，正式站關閉）。
- 以前：用「只改上課時間」存完，按「返回總覽」再按「設定」，仍只顯示時間，看不到費用欄位。
- 現在：重新進入「設定」一律打開完整編輯。
- CI 的 flag 開啟測試不再跳過「paid schedule-only entry」這一條。
