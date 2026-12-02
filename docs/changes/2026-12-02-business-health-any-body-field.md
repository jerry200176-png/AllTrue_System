## 2026-12-02 — fix(ops): 每日營運健檢的「今天有沒有寫課堂紀錄」不再誤報（#5380）
<!-- release-notes: silent_ship=silent-2026-12-02-business-health-any-body-field -->
<!-- silent-reason: 只修正內部每日健檢的計數條件，教職員與家長看不到差異 -->
- 健檢只把「Content 欄位有字」的課堂紀錄算作已填寫，但評量表只有在老師寫評語時才會存 Content，所以即使當天有已核准的紀錄，仍每天報「沒有人寫課堂紀錄」。現在任何一個填寫欄位有內容就算。Refs #5380
