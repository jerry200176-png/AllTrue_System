## 2026-12-26 — feat(scheduling): 過期沒上的課可以批次標成沒上課，先預覽、可還原（#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-mark-lessons-not-held -->
<!-- silent-reason: 只有程式呼叫的路徑和資料檢查名單，教職員的畫面沒有改變 -->

- 新增 `POST /api/v1/admin/lessons/mark-not-held`（主任限自己分校、超級管理員）：把過期、沒人點名的課標成取消，不補課、不扣堂、不動金額。沒有明確送 `dry_run: false` 就只是預覽。
- 之後的自動排課（點名名單補堂、系統定期向前排課）也不會替這堂課補一堂；要補的話由主任手動加。還原後恢復原本算法。
- 有點名、有評量、已扣堂、已結清鎖定、連到別的學生的紀錄、或取消後無法復原的課，逐筆拒絕並回代碼。每一筆都能用原本的「復原取消」還原。
- 資料檢查 `past_unmarked_lesson` 只列合約還開著的課；合約已停止的改列 `past_unmarked_lesson_closed_contract`。兩條都多一欄 `has_sign_in`，建議動作改成上面的預覽路徑。
- 沒有 migration。驗證：`LessonNotHeldTest`、`DataChecksTest`。
