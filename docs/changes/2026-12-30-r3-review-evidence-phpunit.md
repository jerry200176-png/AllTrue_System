## 2026-12-30 — feat(review-gate): R3／T3 的隔離測試證據加上後端 PHPUnit，並修正控制面測試在容器裡的假失敗（#6872）
<!-- release-notes: silent_ship=silent-2026-12-30-r3-review-evidence-phpunit -->
<!-- silent-reason: 只改開發流程的覆核證據腳本與 GitHub Actions 工作流程，對使用者畫面與業務邏輯零變更 -->

- 修正 #6874：原本用的 `node:22-bookworm` 映像沒有 `jq` 與 `php`，4 個控制面測試檔（`bug-auto-intake-canonical`／`-family`／`-reopen`、`bug-writeback-workflow`）在容器裡會假失敗，改到它們的 R3 PR 會被誤判 `tests=fail`。現在改用預設分支上的 `.github/docker/review-evidence.Dockerfile` 在 runner 上自建映像（PHP 8.2、Node 22、jq、git、python3、composer；基底全部釘 digest）。真容器實測：全部 360 個控制面測試通過。另外，11 個控制面測試檔是「頂層斷言的腳本」（不用 `node:test`），原本會被當成空測試檔而標「無法驗證」；現在原始碼裡有斷言的腳本以結束碼為準，真正什麼都沒檢查的檔仍不算。
- 新增後端 PHPUnit：差異裡 `backend/tests/Unit`、`backend/tests/Feature` 的 `*Test.php` 會被實跑。資料庫是當場起、跑完即刪的 MySQL 8.0 容器（沒有任何網路、資料放記憶體、沿用 `phpunit.xml` 的拋棄式帳密）；PHPUnit 容器只共用它的 loopback，連不到任何其他主機。不跑任何 `migrate` 指令，資料表由測試自己建。跑法完全比照 `ci.yml` 的分片（paratest＋Laravel 平行執行器、每個工作行程一個資料庫），因為有測試只在這種跑法下成立。
- `composer install --no-scripts --no-plugins` 是唯一需要網路的一步：只下載 lock 檔列的套件、不執行 PR 的程式；`composer.json`／`composer.lock`、`phpunit.xml`、`tests/bootstrap.php`、`.env.example` 有改動就標「無法驗證」。
- 兩種測試都有改時兩邊都要過；任一邊失敗就是 `fail`，任一邊證明不了就是 `unverified`。證據文字分段列出各自的結果。
- 還沒做：反向驗收（下一張）；前端測試與 `backend/tests` 底下其他檔案（基底類別、輔助檔）仍標「無法驗證」。
