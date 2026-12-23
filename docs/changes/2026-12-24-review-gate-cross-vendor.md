# 覆核關卡：通過標記要由另一家 AI 的連接器貼出才算

- 日期：2026-12-24
- 依據：負責人 12/23「兩個 AI 看過要不同的 AI，不然就是自己審自己」；交接庫 #89 B 階段。

## 改了什麼
`.github/scripts/review-gate.mjs`：`independent-review` 與 `gate:security-data-reviewer` 的通過標記，只有在 GitHub 記錄「這則留言是透過另一家的連接器貼的」時才算（`performed_via_github_app.slug` 為 `chatgpt-codex-connector` 或 `meta-muse-ai`）。用共用帳號的金鑰直接貼、或透過 Claude 自己的連接器貼，一律不算。不通過標記照舊，誰貼都能擋。

## 為什麼
所有 AI 共用同一個帳號，舊規則只看帳號，寫程式的那一家自己貼標記也會過。留言上的連接器欄位是 GitHub 寫的，留言的人改不了，所以可以拿來分辨是哪一家。

## 已知限制
- 假設 PR 都是 Claude 寫的（目前屬實）。若日後由那兩家寫 PR，要再加「作者是哪一家」的檢查。
- 每家各自的帳號（交接庫 #85）到位後，這條可以改成看帳號。

## 驗證
`node --test scripts/tests/land-queue.test.mjs`（81 項）、`node --test scripts/ci/pr-digest.test.mjs`（28 項）全過；新增一組測試涵蓋：兩家連接器通過、無連接器／Claude／未知連接器不通過、R3 同規則、不通過標記仍可擋、舊版本標記不沿用。
