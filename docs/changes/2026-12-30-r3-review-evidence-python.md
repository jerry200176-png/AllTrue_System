## 2026-12-30 — feat(review-gate): R3／T3 的隔離測試證據加上 Python 的 scripts/tests（#6872）
<!-- release-notes: silent_ship=silent-2026-12-30-r3-review-evidence-python -->
<!-- silent-reason: 只改開發流程的覆核證據腳本、沙箱映像與 GitHub Actions 工作流程註解，對使用者畫面與業務邏輯零變更 -->

- 原因：改到 `scripts/tests/test_*.py` 的 R3 PR（例：#6914）隔離證據只會是「無法驗證（不支援的測試）」，門鎖過不了，即使 CI 已經在同一個 head 跑過。
- 新的測試種類 `test:python`：`scripts/tests/test_*.py`（只限這一層，也就是 `ci.yml` 用 `python3 -m unittest discover -s scripts/tests -p 'test_*.py'` 會找到的檔）。
- 跑法：斷網、唯讀根檔案系統、非 root、只掛複本。指令寫死為 `python3 -c <固定程式> <有改動的檔名>`；固定程式用和 CI 相同的 discover（相同起始目錄，所以匯入方式相同）逐檔載入，最後印一行摘要（檔數、測試數、失敗數、略過數、沒有任何測試通過的檔數）。不跑 pip、不跑任何安裝腳本；測試需要的 PyYAML 與 `ssh-keygen` 由映像提供（`python3-yaml`、`openssh-client`）。
- 判讀：以結束碼為準，摘要必須與它一致、且涵蓋每一個被要求的檔。有失敗（含匯入失敗）→ `fail`；某個檔沒有任何測試通過（空檔、不是 unittest 寫的腳本、全部略過）→「無法驗證」。
- 反向驗收照做：通過後把修正拿掉再跑，要變紅才算通過。
- 跑不了的如實標示：`scripts/tests/test_alltrue_mtls_relay.py` 需要啟動 NGINX，而沙箱拿掉所有 capability 後 NGINX 起不來，所以列為「此處無法執行」，改到它仍是「無法驗證」，不會是 fail 或 pass。`scripts/requirements-credential-expiry.txt` 有改動也標「無法驗證」。`scripts/tests` 以外的 `test_*.py` 現在一律算測試檔（原本有些會被當成修正）。
- 真容器實測：`scripts/tests` 底下 83 個可跑的檔一次跑完，1023 個測試、0 失敗、2 個略過；其中 3 個檔（`test_dbhub_mysql_readonly.py`、`test_dbhub_readonly.py`、`test_inapp_issue_reconcile.py`）不是 unittest 寫法，discover 找不到測試，改到它們會是「無法驗證」。用 #6914 的實際 head 跑：`tests=pass`、234 個測試、`revert-to-red=red (python unittest red)`。
