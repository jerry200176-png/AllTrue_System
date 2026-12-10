## 2026-12-06 — 加課遇到同時操作時自動重試
<!-- release-notes: silent_ship=silent-2026-12-06-4939-add-session-deadlock-retry -->
<!-- silent-reason: 只在兩個操作同時鎖到資料時才有差別，正常畫面與結果不變 -->

- 加課遇到資料庫互鎖時，系統自動再試，不再直接出錯；重試前重新讀取課程資料（#4939）。
