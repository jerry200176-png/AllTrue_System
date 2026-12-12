## 2026-12-12 — fix(billing-ui): 繳費單先寫這筆錢是幾堂（#5379）
<!-- release-notes: staff_update=staff-2026-12-12-slip-lesson-count -->
- 還沒開帳單的堂數課，繳費單原本寫「剩餘 4 堂」，旁邊卻是整期 8 堂的金額。改成「共 8 堂（剩 4 堂）」。堂數由伺服器的 `charged_sessions` 提供；已開帳單、月結、共用方案、已結束的課照舊。金額不變。
