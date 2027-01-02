## 2027-01-02 — fix(review-gate): 用文字寫「退修」也會擋住合併
<!-- release-notes: silent_ship=silent-2027-01-02-review-gate-send-back -->
<!-- silent-reason: 只改開發流程的覆核門鎖與文件，對使用者畫面與業務邏輯零變更 -->

- #6893 同一版先被退修（3 個 P1），之後另一份自動覆核通過，就排進合併佇列。門鎖只認 `verdict=fail` 標記，看不到文字寫的退修。合併前已擋下。
- 現在留言以「退修」開頭、且寫出完整版本號，就視同 fail：所有通過路線都擋，也不沿用到新版本。作者回覆「退修已修好」不算退修。
- 這是收緊，沒有放寬任何條件。驗證：`node --test scripts/tests/land-queue.test.mjs`。
