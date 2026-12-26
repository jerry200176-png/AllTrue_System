## 2026-12-26 — feat(ops): 夜間檢查加「改固定時段後，舊預排沒跟上」（#6590，只讀觀察）
<!-- release-notes: silent_ship=silent-2026-12-26-nightly-scheduled-off-fixed-slot -->
<!-- silent-reason: 僅新增夜間資料品質只讀觀察檢查，不影響教職員畫面或正式寫入 -->

- 於 `bugs:verify-reproductions` 新增只讀觀察條件 `scheduled_lesson_off_fixed_slot`（`enforced: false`）：進行中的單獨一對一計次課程，今天起「已排課」的堂次，既不在目前任何一組固定星期＋時間上。
- 不計：沒設固定時段或時段填一半的課程、手動調過的堂次（調課或契約例外）、共用方案成員、已停課程、已取消或過去的堂次。計的是堂次數。
- 正常展開的固定課會保存原始日期和時間。原始時段等於目前時段，或兩欄都未留存的舊課，才對照合約。原始資料只剩一欄、同日換時間或已換日期的課次不列入。
- 同步登記 `SchedulerEvidence::BUG_CONDITION_CODES`、`scripts/nightly_bug_conditions.json` 與回歸測試。老師時段衝突、方案與帳單狀態不一致兩項仍未做。
- 回滾：還原這個 PR；無資料庫變更、無寫入路徑。
