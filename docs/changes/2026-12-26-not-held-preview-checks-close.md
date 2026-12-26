## 2026-12-26 — fix(scheduling): 標記未上課的預覽就先核對「合約在上課前已結束」（#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-not-held-preview-checks-close -->
<!-- silent-reason: 只有程式能呼叫的既有路徑，教職員的畫面沒有改變 -->

- `POST /api/v1/admin/lessons/mark-not-held` 預覽時，`confirmations` 若為某堂課指定 `contract_closed_before_lesson`，會逐堂核對紀錄上的結案時刻。沒有紀錄，或沒有早於上課開始時間，該堂直接回 `eligible: false`、`contract_not_closed_before_lesson`；以前要到寫入才知道。
- 預覽拒絕的堂次，用同一次預覽寫入會得到同樣的拒絕；換別的依據要重新預覽（`changed_since_preview`）。
- 沒指定依據的預覽不變，仍是候選名單。寫入時照樣在鎖內重查。沒有新路徑、沒有 migration。驗證：`LessonNotHeldTest`。
