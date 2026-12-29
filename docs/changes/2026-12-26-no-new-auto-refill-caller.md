## 2026-12-26 — chore(arch): 自動補堂的呼叫點只減不增（#6686）
<!-- release-notes: silent_ship=silent-2026-12-26-no-new-auto-refill-caller -->
<!-- silent-reason: 只加一條送出前的架構檢查，系統行為和教職員的畫面都沒有改變 -->

- `scripts/arch-fitness-check.mjs` 新增 FIT-24：會呼叫「系統自己補堂」（`extendSessionsIfNeeded`、`fillSharedPool`、`appendTailAfterLeave`、`tryExtendOnLeave`）的檔案數，以目前的 8 個為上限，只能變少。
- 原因：站內 688、691 都是系統在沒有人要求的時候自己長出堂次。新增堂次應來自人的動作或夜間作業。
- 驗證：`node scripts/arch-fitness-check.mjs`。
