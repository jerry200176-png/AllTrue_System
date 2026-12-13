## 2026-12-13 — fix(security): logo 載入失敗的處理改用 Vue 寫法（#6305）
<!-- release-notes: silent_ship=silent-2026-12-13-csp-inline-logo -->
<!-- silent-reason: 畫面與行為不變，只是 CSP 不再記錄這四個地方 -->
- 網站防護（只記錄、不擋）上線後的 35 筆紀錄都來自 logo 圖片上的舊式 `onerror` 寫法。改成 Vue 的 `@error`，效果一樣，之後真的開始擋時也不會壞。
