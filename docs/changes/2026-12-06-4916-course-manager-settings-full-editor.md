## 2026-12-06 — 管理課程視窗：「只改上課時間」存完後，再按「設定」會回到完整編輯（#4916）
<!-- release-notes: staff_update=staff-2026-12-06-4916-course-manager-settings-full-editor -->

- 以前：在「管理課程」用「只改上課時間」存完，按「返回總覽」再按「設定」，畫面仍只顯示上課時間，看不到費用欄位。
- 現在：重新進入「設定」一律打開完整編輯（含費用與繳費）。
- CI 的 flag 開啟測試不再跳過「paid schedule-only entry」這一條。
