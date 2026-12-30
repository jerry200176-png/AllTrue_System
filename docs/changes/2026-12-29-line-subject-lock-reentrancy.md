## 2026-12-29 — fix(parent-binding): 修復 LINE 帳號鎖讀寫連線分離與巢狀重入自身死鎖（#6827）
<!-- release-notes: silent_ship=silent-2026-12-29-line-subject-lock-reentrancy -->
<!-- silent-reason: 修復 LINE 鎖於讀寫 PDO 分離與巢狀解除綁定／綁定流程之自身死鎖逾時（#6827），無畫面或操作變更 -->

- 根因：`config/database.php` 設定 `'read' => []` 與 `'sticky' => true`，使 Laravel 為每個 `mysql` 連線建立獨立的 `readPdo` 與 `writePdo`。`LineSubjectAccessLock::withLocks()` 先前呼叫 `$connection->selectOne('SELECT GET_LOCK(...)')` 未指定 `$useReadPdo = false`，在無外層交易的新請求會先於 `readPdo` 取得鎖，進入 `DB::transaction()` 後巢狀呼叫（`deleteBinding` → `revokeGuardianAccess` → `GuardianSyncService::revoke` 等 6 處流程）切到 `writePdo` 再次 `GET_LOCK` 造成自身死鎖逾時；單層呼叫在交易寫入後亦會因 sticky 切換讓 `RELEASE_LOCK` 落到 `writePdo` 而漏鎖。
- 修復：`LineSubjectAccessLock` 固定於主寫入 PDO（`$useReadPdo = false`）執行 `GET_LOCK`／`RELEASE_LOCK`，並以 `WeakMap` 依底層 PDO 連線追蹤已持有的鎖，使同連線巢狀進入僅取得尚未持有的排序鎖並僅釋放當層取得的鎖，同時相容 `mysql` 與 `mariadb` driver。
- 驗證：新增單元測試 `LineSubjectAccessLockTest` 與實庫新連線整合測試 `LineSubjectAccessLockReentrancyTest`（涵蓋全部 6 處巢狀路徑與單層寫入釋放檢查），並通過既有關聯併發回歸測試。
