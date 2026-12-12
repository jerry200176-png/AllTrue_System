## 2026-12-12 — fix(inapp): 唯讀核對可直接篩出已記錄未完成的建議（#6154）
<!-- release-notes: silent_ship=silent-2026-12-12-triage-logged -->
<!-- silent-reason: 只調整唯讀分診清單與查詢手冊，教職員操作不變 -->

- 分診清單支援 `status=logged`，沿用意見信箱的待辦判定，免逐筆讀取已關閉案件。保留 `closed` 的完整歷史、分頁及回報人篩選。
