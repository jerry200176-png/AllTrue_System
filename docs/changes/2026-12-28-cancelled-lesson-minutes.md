## 2026-12-28 — 已取消的課程按原合約換算整堂扣還（#6590）
<!-- release-notes: silent_ship=silent-2026-12-28-cancelled-lesson-minutes -->
<!-- silent-reason: 只修正既有夜間檢查的觀察數，沒有改教職員畫面、扣堂、排程或通知。 -->

- `cancelled_session_with_net_debit` 依帳本上的合約和堂次分組。整堂與分鐘的淨額方向相反時，用該合約的 `SessionDeductionService::billingStandardMinutes()` 換算。例如一堂 60 分鐘只退 30 分鐘，仍有 30 分鐘要核對。
- 同一堂若有任一方案或合約仍扣堂，只計一次。必須換算卻找不到原合約，而且沒有別筆能確定仍扣堂時，計入 `unevaluated`。請假與找不到原堂次的資料另查。
- 仍為唯讀觀察項目。驗證見 `VerifyBugReproductionsTest`。回滾可還原此變更，無資料修復或結構變動。
