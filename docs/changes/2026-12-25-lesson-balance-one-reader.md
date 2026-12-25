## 2026-12-25 — feat(billing): 剩餘堂數改由同一個地方讀，共用方案不再各科不同（#6612 第 2 步）
<!-- release-notes: staff_update=staff-2026-12-25-lesson-balance-one-reader -->

- 新增 `LessonBalance` 讀取服務：共用方案沿用 `SharedPackagePlanningService::summarizeMany`，單科合約沿用 `SessionDeductionService` 寫入的欄位，並附上它的唯讀重算值供比對。沒有新公式、沒有 migration、不改資料。
- 三個出口改讀它：AI 查學生現況、課程匯出、營收堂數加總。
- 共用方案的每一科都顯示方案剩餘；AI 結果多 `shared_plan_id`、匯出最後多一欄 `package_id`，同編號的剩餘不能相加。營收加總一個方案只算一次。
- 課程連到別的學生的方案、方案不在學生目前的分校、方案已不存在、或方案是月結時，不讀方案，只用該課程自己的欄位值。
- 課程匯出的方案剩餘與方案編號，只給有該分校權限的人看；其他分校的列維持原本的欄位值。
- 單科合約與月結課的數字不變，仍是欄位值。要不要改用重算值，等夜間比對知道有幾筆不一致再決定。
- 架構檢查加 FIT-23：服務以外自己讀寫或推算剩餘／已用堂數的地方只能變少（今天 325 行）。
- 驗證：`LessonBalanceTest`。
