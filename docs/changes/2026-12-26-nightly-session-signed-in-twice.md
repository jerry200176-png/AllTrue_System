---
visibility: silent_ship
---
- 夜間只讀檢查 `bugs:verify-reproductions` 新增觀察項目 `session_signed_in_twice`（`#6590` 第 5 項）：計數同一堂課具有超過 1 筆未作廢學生簽到紀錄的堂次數，同步登記 `SchedulerEvidence::BUG_CONDITION_CODES` 與 `scripts/nightly_bug_conditions.json`。
