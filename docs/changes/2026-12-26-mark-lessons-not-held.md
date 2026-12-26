## 2026-12-26 — feat(scheduling): 過期沒上的課可以批次標成沒上課，先預覽、可還原（#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-mark-lessons-not-held -->
<!-- silent-reason: 只有程式呼叫的路徑和資料檢查名單，教職員的畫面沒有改變 -->

- 新增 `POST /api/v1/admin/lessons/mark-not-held`（主任限自己分校、超級管理員）：把過期、沒人點名的課標成取消，不補課、不扣堂、不動金額。沒有明確送 `dry_run: false` 就只是預覽。
- 之後的自動排課（點名名單補堂、系統定期向前排課）也不會替這堂課補一堂；要補的話由主任手動加。還原後恢復原本算法。
- 預覽列的是「候選」，不是「確認沒上」。寫入要帶那次預覽的 `preview_token`，並為每一堂附 `confirmations`：`{class_session_id, basis, basis_note}`。沒附的那一堂不動，回 `unconfirmed`。寫入時會先鎖定那一堂，再重讀全部判斷依據；預覽後課、合約、點名（含已作廢）、扣堂紀錄或判斷結果有變動的，回 `changed_since_preview`。
- `basis` 只有三種：`founder_ruling`、`director_statement`（這兩種要寫 `basis_note`）、`contract_closed_before_lesson`（系統用結案紀錄查證：結案的日期和時刻要早於那堂課的開始時間。同一天但較晚結案、查不到結案紀錄、或只是現在已停止，都不算，要改用前兩種）。依據和說明記在異動紀錄。
- 有點名、有評量、已扣堂、已結清鎖定、連到別的學生的紀錄、綁著單次調課紀錄、或取消後無法復原的課，逐筆拒絕並回代碼。每一筆都能用原本的「復原取消」還原。
- 課程連到的共用方案不屬於這位學生、或不在學生目前的分校時，拒絕並回 `plan_not_owned`。別的學生或分校誤掛在方案上的課，也不會佔用這個方案的可排堂數。
- 資料檢查 `past_unmarked_lesson` 只列合約還開著的課；合約已停止的改列 `past_unmarked_lesson_closed_contract`。兩條都多一欄 `has_sign_in`，建議動作改成上面的預覽路徑。
- 「沒上課」的標記記在系統的異動紀錄，不寫在備註，改備註不會影響。
- 一般的改狀態、和已取消／請假課的備註編輯：讀取後狀態已被別人改掉時，回 409 請重新整理，不再蓋過去。
- 沒有 migration。驗證：`LessonNotHeldTest`、`DataChecksTest`。
