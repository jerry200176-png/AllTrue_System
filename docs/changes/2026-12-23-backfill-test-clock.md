## 2026-12-23 — 補建堂次清理測試固定時鐘（#6533）
<!-- release-notes: silent_ship=silent-2026-12-23-backfill-test-clock -->
<!-- silent-reason: 只改自動化測試的固定時鐘，教職員看不到差異 -->

- 僅測試：`BackfilledPastLessonsRemovalStrategyTest` 固定測試時間，避免依執行時刻而偶發失敗；無產品行為變更。
