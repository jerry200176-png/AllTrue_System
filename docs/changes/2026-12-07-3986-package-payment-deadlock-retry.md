## 2026-12-07 — fix(billing): 共用方案同時登記收款／確認入帳／綁課，撞鎖時自動重試
<!-- release-notes: silent_ship=silent-2026-12-07-3986-package-payment-deadlock-retry -->
<!-- silent-reason: a rare concurrent 500 becomes a normal success; nothing on screen changes -->

- 問題：同一個共用方案，主任登記收款、確認入帳、把課程綁進方案，剛好同時發生時，資料庫可能互相等鎖（deadlock），其中一邊回 500。
- 改法：三個寫入的交易改用既有的 `DeadlockRetry::ATTEMPTS`；被資料庫選為犧牲者的那一邊整段重跑一次，不會寫兩次。
- 測試：`SharedPackageDeadlockRetryTest` 在登記、確認、綁課各注入一次 deadlock，確認請求成功且只有一筆回報。
