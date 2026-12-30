## 2026-12-30 — feat(review-gate): R3／T3 只要一則有效的 Claude 應用程式覆核就算通過覆核要求（#6858）
<!-- release-notes: silent_ship=silent-2026-12-30-r3-claude-single-review -->
<!-- silent-reason: 只改開發流程的覆核門鎖與文件，對使用者畫面與業務邏輯零變更 -->

- 這是放寬 AI 能力的變更。負責人 2026-12-30（由協調對話轉述，紀錄在 #6858）：「也讓claude」；被告知自動覆核不跑測試、不建議單一來源後：「claude一個就夠」。
- `review-gate.mjs`：R3／T3 的第二個覆核除了既有的連接器標記，也接受一則有效的 `claude[bot]` 通過標記。判斷沿用同一個 `claudePass()`，條件一條都沒動：機器人帳號、應用程式 `claude`、對準最終版本、未編輯、綁定一次核對過的成功執行、`claude[bot]` 沒參與實作（讀不到就當作有）。
- 結果：R3 的覆核來源可以只有 Claude 一個，不另外要求連接器標記，也不要求 Codex 審完。
- 不變：任何 fail 標記否決；Codex 在最終版本有未解發現或正在審時不放行；Claude 的結論不沿用到新版本；共用帳號經 Claude 連接器發的留言仍不算；必要檢查、未解討論串、暫停標記照舊；連接器路徑行為不變。
- 已知弱點：Claude 覆核目前只讀差異與檢查結果、不跑測試。後續見 #6872。
- 驗證：`node --test scripts/tests/land-queue.test.mjs`（98 通過）；21 個守門條件變異全部被 R3 測試抓到。
