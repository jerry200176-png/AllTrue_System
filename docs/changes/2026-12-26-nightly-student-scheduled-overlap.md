## 2026-12-26 — feat(ops): 夜間檢查加「同學生未來兩堂時間重疊」（#6590，只讀觀察）
<!-- release-notes: silent_ship=silent-2026-12-26-nightly-student-scheduled-overlap -->
<!-- silent-reason: 僅新增夜間資料品質只讀觀察檢查，不影響教職員畫面或正式寫入 -->

- 於 `bugs:verify-reproductions` 新增只讀觀察條件 `student_two_scheduled_lessons_overlap`（`enforced: false`）：同一位學生、今天起兩堂「已排課」在同一天、時間重疊（不論合約）。
- 同一個團班方案同時開始的科目算一堂（FR-003），不計；時間剛好相接、已取消、過去的不計。
- 同步登記 `SchedulerEvidence::BUG_CONDITION_CODES`、`scripts/nightly_bug_conditions.json` 與回歸測試。老師時段衝突、改固定時段後舊預排兩項仍未做。
- 回滾：還原這個 PR；無資料庫變更、無寫入路徑。
