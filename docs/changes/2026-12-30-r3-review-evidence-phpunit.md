## 2026-12-30 — feat(review-gate): R3／T3 的隔離測試證據加上後端 PHPUnit，並修正控制面測試在容器裡的假失敗（#6872）
<!-- release-notes: silent_ship=silent-2026-12-30-r3-review-evidence-phpunit -->
<!-- silent-reason: 只改開發流程的覆核證據腳本與 GitHub Actions 工作流程，對使用者畫面與業務邏輯零變更 -->

- 修正 #6874：原本用的 `node:22-bookworm` 映像沒有 `jq` 與 `php`，4 個控制面測試檔（`bug-auto-intake-canonical`／`-family`／`-reopen`、`bug-writeback-workflow`）在容器裡會假失敗，改到它們的 R3 PR 會被誤判 `tests=fail`。現在改用預設分支上的 `.github/docker/review-evidence.Dockerfile` 在 runner 上自建映像（PHP 8.2、Node 22、jq、git、python3、composer；基底全部釘 digest）。真容器實測：全部 360 個控制面測試通過。11 個控制面測試檔是「頂層斷言的腳本」（不用 `node:test`）：執行器無法顯示它們的斷言有沒有跑到，所以改到它們仍標「無法驗證」（不從原始碼推定）；它們失敗時照樣是 `fail`。
- 新增後端 PHPUnit：差異裡 `backend/tests/Unit`、`backend/tests/Feature` 的 `*Test.php` 會被實跑。資料庫是當場起、跑完即刪的 MySQL 8.0 容器（沒有任何網路、資料放記憶體、沿用 `phpunit.xml` 的拋棄式帳密）；PHPUnit 容器只共用它的 loopback，連不到任何其他主機。不跑任何 `migrate` 指令，資料表由測試自己建。跑法完全比照 `ci.yml` 的分片（paratest＋Laravel 平行執行器、每個工作行程一個資料庫），因為有測試只在這種跑法下成立。
- `composer install --no-scripts --no-plugins --no-autoloader` 是唯一需要網路的一步，而且與 PR 分開：在只放 `composer.json`、`composer.lock` 的目錄裡下載，PR 的複本不掛進去；下載完才把套件複製進複本，並在斷網容器裡產生類別對照表。`composer.json`／`composer.lock`、`phpunit.xml`、`tests/bootstrap.php`、`.env.example` 有改動就標「無法驗證」。
- 兩種測試都有改時兩邊都要過；任一邊失敗就是 `fail`，任一邊證明不了就是 `unverified`。證據文字分段列出各自的結果。
- PHPUnit 的摘要必須顯示有斷言實際執行（斷言數大於 0）才算通過；摘要裡有 Risky（沒有任何斷言的測試）也算「無法驗證」，避免它搭著別的測試的斷言過關。
- 不論怎麼結束（失敗、逾時、出錯），兩個容器與暫存複本都會被移除。
- 新增 `.github/workflows/review-evidence-selftest.yml`：PR 改到沙箱相關檔案時，在 GitHub runner 上真的建映像並跑一次（依序預期 pass、fail、unverified，且沒有殘留）。不帶任何 secret、不是必要檢查。
- 還沒做：反向驗收（下一張）；前端測試與 `backend/tests` 底下其他檔案（基底類別、輔助檔）仍標「無法驗證」。
