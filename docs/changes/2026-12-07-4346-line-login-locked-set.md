## 2026-12-07 — fix(security): 家長 LINE 登入只列出登入時已鎖住的綁定（#4346）
<!-- release-notes: silent_ship=silent-2026-12-07-4346-line-login-locked-set -->
<!-- silent-reason: concurrency hardening of an existing login response; no visible change for normal logins -->

- `ParentPortalController::loginWithLine`：建立 session 後的再讀，只保留「鎖定時就看得到」的學生。鎖定之後才寫入的綁定沒被鎖，同時進行的解除綁定可能先完成，所以不列在這次登入的回應裡（下一次登入就會出現）。
- 只動回應內容，不改 session、權限或資料。測試：`GuardianRevocationGapsTest::test_line_login_never_lists_a_binding_committed_after_the_lock`。
