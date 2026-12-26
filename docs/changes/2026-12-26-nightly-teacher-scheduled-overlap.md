## 2026-12-26 — feat(ops): 夜間檢查加「同老師未來兩堂時間重疊」（#6590，只讀觀察）
<!-- release-notes: silent_ship=silent-2026-12-26-nightly-teacher-scheduled-overlap -->
<!-- silent-reason: 僅新增夜間資料品質只讀觀察檢查，不影響教職員畫面或正式寫入 -->

- 於 `bugs:verify-reproductions` 新增只讀觀察條件 `teacher_two_scheduled_lessons_overlap`（`enforced: false`）：同一位老師、今天起兩筆有日期的「已排課」在同一天、時間重疊但不是同一時段。
- 開始與結束時間完全相同的算同一堂團班，不計；時間剛好相接、已取消、過去、無日期的每週樣板列不計。
- 同步登記 `SchedulerEvidence::BUG_CONDITION_CODES`、`scripts/nightly_bug_conditions.json` 與回歸測試。改固定時段後舊預排一項仍未做。
- 回滾：還原這個 PR；無資料庫變更、無寫入路徑。
