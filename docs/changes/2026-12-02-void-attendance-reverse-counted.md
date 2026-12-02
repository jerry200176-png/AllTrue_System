## 2026-12-02 — fix(deduction): 作廢點名後，已用堂數會把那一堂還回來（in-app #631）
<!-- release-notes: silent_ship=silent-2026-12-02-void-attendance-reverse-counted -->
<!-- silent-reason: 作廢已扣堂的點名後堂數沒有還回來的計算錯誤修正；主任操作方式不變，受影響的兩門課由總部另行更正 -->
- `SessionDeductionService`：計算已用堂數時，帳本的「作廢點名沖回」（來源 `void_attendance`）沒有被算進去，所以作廢過點名的課會一直多算一堂；作廢後重新點名就變成多扣一堂，課程可能被當成已上完而讓最後一堂從行事曆消失。四處來源清單改用同一個常數並納入 `void_attendance`，以及它可能沖回的「自修轉到班」扣堂（`convert_self_study`），兩邊才會對得起來。
- 測試：`AttendanceVoidTest::test_void_of_a_ledger_backed_debit_no_longer_counts_as_used`（舊測試沒有帳本紀錄，所以沒抓到）。
- 既有資料：全系統 8 筆作廢沖回，其中 2 門課目前多算 1 堂，上線後需重算（另行處理）。Refs #5847
