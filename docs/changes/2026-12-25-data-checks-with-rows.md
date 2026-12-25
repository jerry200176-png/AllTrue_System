## 2026-12-25 — feat(checks): 資料檢查附上名單，給程式讀；沒排課名單改看共用方案的剩餘堂數（#6627）
<!-- release-notes: staff_update=staff-2026-12-25-data-checks-with-rows -->

- 新增唯讀 `GET /api/v1/admin/data-checks`（主任看自己分校、超級管理員看全部）：每一條檢查附筆數、編號名單、比對的日期和數字，以及現有的處理路徑；沒有路徑就寫 `none_yet`。不含姓名、電話、信箱。
- 帳務檢查的筆數和名單用同一份條件；`admin/billing-data-quality` 的輸出不變。
- 只列學生目前所在分校的資料；連到別的學生的舊紀錄不跟、不列編號。整條判斷要靠那種紀錄時只算進 `excluded_foreign_links`；方案混到別的學生時，剩餘堂數回空白，並另列在 `plan_linked_to_other_student`。
- 新增課務檢查：過期沒點名、早於開課日、方案超排、方案用完還開著、有剩餘沒排課。
- 營運信任中心的沒排課名單：共用方案一個方案一筆，讀方案剩餘；30 天內有任何一科來上課就不列。文字不再寫「已付」，因為它沒有核對收款。
- 沒有 migration、不寫任何資料。驗證：`DataChecksTest`。
