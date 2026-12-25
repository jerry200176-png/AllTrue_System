## 2026-12-25 — feat(checks): 夜間檢查多兩個剩餘堂數的數字（#6612 第 5 步）
<!-- release-notes: silent_ship=silent-2026-12-25-nightly-lesson-balance-counts -->
<!-- silent-reason: 只有維運用的夜間檢查多數兩個數字，教職員畫面不變 -->
- `single_contract_balance_vs_recount`：單科合約（未結案、堂數制）存的剩餘堂數，和依上課紀錄重算的結果不同的張數。`stored_above`／`stored_below` 分開數存的比較多或比較少。既有的 `remaining_sessions_diverges_from_derived` 比的是兩個存的欄位，看不出這一種。
- `plan_member_balance_vs_plan`：共用方案的科目（未結案），自己的剩餘堂數欄位有值、而且和方案剩餘不同的筆數。這些是「直接讀欄位的畫面」會顯示錯的地方。
- 兩個數字都由 `LessonBalance` 讀，沒有新公式。欄位是空的不當成 0，也不算不一致：單科記在 `unevaluated`（不知道），方案科目記在 `empty`（本來就不該有自己的數字）。
- 只讀、只觀察（`enforced => false`），不會讓夜間檢查失敗，也不改任何資料；輸出只有數量，沒有識別碼或姓名。
- 還沒有的：每晚的 `business-health-daily.yml` 只印出「會告警」的項目，只觀察的項目（含這兩個）只會說有幾項沒量到，不印數字。要看數字目前得讀 `health/detailed` 或排程紀錄檔。這次不加新的通知。
- 順手修正：#6611 與 #6614 先後合併後，主分支的 FIT-23 是 327，超過基準 325。`ContractScheduleUsedUpCensus` 改由 `LessonBalance` 讀存的數字，回到 325；算法與結果不變。
- 驗證：`VerifyBugReproductionsTest`（兩個數字各有「明確空值」與「真的 0」）；項目清單 `SchedulerEvidence` 與 `scripts/nightly_bug_conditions.json` 同步。
- 回滾：還原這個 PR；沒有資料庫變更。
