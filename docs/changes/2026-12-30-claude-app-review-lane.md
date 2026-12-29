## 2026-12-30 — feat(review-gate): Claude 以獨立應用程式身分覆核 PR，門鎖認得並擋自審（#6858）
<!-- release-notes: silent_ship=silent-2026-12-30-claude-app-review-lane -->
<!-- silent-reason: 只改開發流程的覆核門鎖與 GitHub Actions 工作流程，對使用者畫面與業務邏輯零變更 -->

- 新增 `.github/workflows/claude-review.yml`：用官方 `anthropics/claude-code-action`（不傳權杖，以 Claude GitHub App 身分 `claude[bot]` 發文），在 PR 最終版本、全新上下文裡做一次獨立覆核。只從預設分支啟動、只取出預設分支、不執行 PR 程式碼；草稿、fork、必要檢查未綠、同一版本已覆核過都不跑；金鑰不存在時明確失敗。
- `review-gate.mjs` 新增 Claude 應用程式通道（只限 R0–R2）：留言必須是機器人帳號經應用程式 `claude` 發出、未編輯、對準最終版本，並對應到一次覆核工作成功的執行；PR 若由 `claude[bot]` 開立、撰寫或推送（或讀不到）就不算。雲端工作階段是「共用帳號經 Claude 連接器」發文，GitHub 記的應用程式同樣是 `claude`，所以只看應用程式代號分不出誰審誰；只認機器人帳號。R3／T3 的第二個覆核不變；Codex 的發現仍然否決；`claude[bot]` 的 fail 標記在任何等級都否決。
- 需要 Founder 做一次：建立金鑰（Claude GitHub App 已安裝在本庫）。在那之前行為與現在相同。
- 驗證：`node --test scripts/tests/land-queue.test.mjs`（96 通過）；逐條守門條件手動變異檢查無存活。實際以 `claude[bot]` 發文需金鑰，待實測。
