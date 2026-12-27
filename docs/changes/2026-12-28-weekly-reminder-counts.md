## 2026-12-28 — 站內週報列出結案後仍有提醒的七晚紀錄（#6187）
<!-- release-notes: silent_ship=silent-2026-12-28-weekly-reminder-counts -->
<!-- silent-reason: 僅補週報的匿名彙總，教職員畫面、通知、課程和結案規則不變。 -->

- 從現有排程完成紀錄和 `closed_course_in_reminders` 的輸出讀取台北日期最近七天，含報表當天。每天單列，避免同一提醒連續多晚出現時被當成多個案件。只輸出是否量完和筆數，不帶出明細。
- 量完才顯示 0。未量完而已發現問題時顯示至少幾筆。來源缺日、最後一輪未成功或日期對不上，該日標成無有效紀錄。舊版無欄位時標示尚無資料。
- 每日檢查、排程時段、權限與處理時限均保持原樣。提醒筆數與同類站內回報數分開驗收。
- 驗證見 `NightlyBugCountsHealthTest`、`test_weekly_privacy.py`、`test_inapp_weekly_onepager.py`。回滾以還原此提交處理，不需更動資料。
