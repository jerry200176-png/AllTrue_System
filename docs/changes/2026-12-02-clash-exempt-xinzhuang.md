## 2026-12-02 — 新莊與新莊中平之間暫時不檢查「同時段在兩個分校」
<!-- release-notes: staff_update=staff-2026-12-02-clash-exempt-xinzhuang -->
- 新莊分校與新莊中平分校：排課、改時間、代課時，不再因為老師或學生「同一時段在另一個分校有課」而被擋。其他分校之間的檢查不變；同一分校內的人數與撞課檢查也不變。
- 這是過渡做法（Founder 2026-12-02）：兩校之間排錯也不會擋。正式版會把兩校當成同一個上課地點一起計算人數與教室。
- 設定在 `perfflags.clash_exempt_campus_pairs`（環境變數 `CLASH_EXEMPT_CAMPUS_PAIRS`，預設 `11-13`；清空即恢復檢查，不動任何資料）。
