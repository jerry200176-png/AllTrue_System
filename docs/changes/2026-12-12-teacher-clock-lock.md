## 2026-12-12 — fix(attendance): 手機打卡同時送兩次只記一筆（#6173）
<!-- release-notes: silent_ship=silent-2026-12-12-teacher-clock-lock -->
<!-- silent-reason: 平常打卡的畫面和結果都不變，只擋同時送兩次造成的重複上班紀錄 -->

- `POST teacher-attendance/clock` 對同一位老師一次只處理一筆；等 3 秒還沒輪到回 409，沒有寫入。
