## 2026-12-30 — feat(review-gate): R3／T3 的 Claude 覆核要有「隔離環境實跑測試」的證據，門鎖才認（#6872）
<!-- release-notes: silent_ship=silent-2026-12-30-r3-review-test-evidence -->
<!-- silent-reason: 只改開發流程的覆核門鎖與 GitHub Actions 工作流程，對使用者畫面與業務邏輯零變更 -->

- `claude-review.yml` 多一個證據工作（只在 R3／T3 跑）：沒有金鑰、權杖只能讀、沒有 id-token。預設分支的 `.github/scripts/review-evidence.mjs` 從差異算出這張 PR 改了哪些控制面測試檔（`scripts/**`、`.github/scripts/**` 的 `*.test.mjs`），把 PR 的確切版本複製一份，放進斷網的容器裡用固定指令 `node --test` 跑。結果由容器外的腳本判讀，只有 `pass`／`fail`／`unverified` 三種。
- 沒有改測試、純文件、測試屬於還不支援的類別（後端 PHPUnit、前端）、動到會改變測試執行方式的檔（根目錄 `package.json` 等）、測試檔超過 40 個、容器出錯、測試檔裡一個測試都沒有：一律 `unverified`，不當通過。
- 覆核留言必須原樣包含那一行證據文字（含執行編號與完整版本）；R3／T3 而證據不是 `pass` 時，覆核結論不得是 pass。新增第三種結論 `unverified`：沒有阻擋性的發現，但測試沒驗到；它不算通過、也不否決。
- `review-gate.mjs`：R3／T3 的 Claude pass 只有在它引用的那次執行裡「Tests re-run on exact head」工作成功時才算；沒有就當作沒有這則覆核。R0–R2 不變。任何 fail 標記照舊否決。
- #6873 之後 R3／T3 可以只靠一則 Claude 覆核通過；這張讓那一則覆核必須有實跑通過的證據才算。
- 還沒做（下一張）：反向驗收（把修正拿掉、確認測試變紅）；後端 PHPUnit。證據文字目前固定寫 `revert-to-red=not-run`。
- 驗證：`node --test scripts/tests/review-evidence.test.mjs scripts/tests/land-queue.test.mjs`（111 通過）；逐條守門條件變異檢查見 PR。容器實際執行要合併後才看得到，待實測。
