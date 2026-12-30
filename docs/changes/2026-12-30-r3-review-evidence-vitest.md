## 2026-12-30 — feat(review-gate): R3／T3 的隔離測試證據加上前端 vitest；後端測試輔助檔不再擋住驗證（#6872）
<!-- release-notes: silent_ship=silent-2026-12-30-r3-review-evidence-vitest -->
<!-- silent-reason: 只改開發流程的覆核證據腳本與 GitHub Actions 工作流程，對使用者畫面與業務邏輯零變更 -->

- 前端 vitest：差異裡 `frontend/src/components`、`frontend/src/composables` 底下 `__tests__` 目錄的 `*.test.js`（就是 `vitest.config.js` 的兩條萬用路徑）會在斷網容器裡實跑。指令寫死、只跑有改動的檔、沿用 CI 的 `--pool=threads`，並加 `--expect.requireAssertions`：沒有執行任何斷言的測試會失敗，所以通過代表每個測試都真的斷言過。整套前端測試（491 個檔、5896 個測試）在這個設定下全過。
- 相依套件：`npm ci --ignore-scripts` 是唯一有網路的一步，而且與 PR 分開——在只放 `package.json`、`package-lock.json` 的目錄裡下載，PR 的複本不掛進去，也不執行任何套件的安裝腳本。下載完才複製進複本（先移除 PR 可能自帶的同名項目）。
- 跑測試前比照 `npm run test:unit` 先跑「同步發布說明」那一步（斷網），因為有元件會匯入它產生的檔。
- `frontend/package.json`、`package-lock.json`、`vitest.config.js`、`frontend/.npmrc` 有改動就標「無法驗證」。
- 後端測試輔助檔（`backend/tests` 底下不是 `*Test.php` 的 PHP 檔：基底類別、夾具、工作程式）不再讓整張 PR「無法驗證」。它們是測試程式，跟著 PR 的版本跑；本身不被當成測試執行。
- 仍然不跑、照實標「無法驗證」：Playwright（`frontend/e2e*`）；`__tests__` 目錄以外的前端測試（例如 `frontend/src/lib` 底下用 node 直接跑的檔）；`backend/tests` 底下非 PHP 的檔。
- 測試檔載入失敗（例如匯入的檔不存在）算失敗；測試檔裡沒有任何測試算「無法驗證」。
- 與反向驗收（#6899）合在一起：前端測試通過後，同樣會把修正拿掉再跑一次；三種測試只要有一種變紅就算通過，證據行會逐一列出（例：`revert-to-red=red (node --test red, phpunit red, vitest red)`）。自我測試的第一個情境加了一組前端的「修正＋需要它的測試」來實跑這個組合。
- 修正（Codex 指出）：沒有任何測試的前端測試檔，vitest 把「No test suite found in file」印在 stderr，而腳本原本只留 stdout，結果會被判成 `fail`（等於否決）而不是「無法驗證」。現在每次容器呼叫都保留 stderr（不印出、不進證據文字），判讀時一併看。自我測試第四個情境加一個空的前端測試檔來實跑。
- 修正（Codex 第二點）：空的前端測試檔和有通過測試的檔一起改時，也要是「無法驗證」而不是 `fail`。判讀改成：沒有任何測試失敗、且每一個失敗的檔都被 vitest 點名為「沒有測試」時才算無法驗證；只要有一個失敗的檔不是空檔（載入失敗），照樣是 `fail`。
