# Runbook：方案總堂數調降（受管操作 `package-total-sessions-adjust`）

**依據：** `docs/governance/FOUNDER_STANDING_DECISIONS.md` 的 FSD-2026-12-30-PACKAGE-TOTAL-CUT；設計見 GitHub #6850。
**程式：** `backend/app/Operations/Strategies/PackageTotalSessionsAdjustStrategy.php`（每條檢查對應哪一條條文，寫在類別開頭的註解）。
**核准：** 每一筆都要超級管理員核准一次（`founder-go-` 開頭的核准編號）。常設核准的程式已在，但出貨時是關的（見文末「常設核准」）；關著的時候沒有任何請求會被免按核准。機器身分只能草擬和預演。

## 什麼時候用

主任回報方案總堂數多了（例如誤按續課），要把總堂數改小。只能改小：調升、月結方案、會動到金額的更正都不在這裡，照舊由人處理。

## 步驟

1. **草擬**：機器身分呼叫 `POST /api/v1/pop/machine/operations/package-total-sessions-adjust/draft`，參數：

   | 參數 | 內容 |
   |---|---|
   | `campus_id` | 方案所在分校。方案、成員學生、引用的回報都必須屬於這個分校 |
   | `package_id` | 方案編號 |
   | `expected_total` | 現在的總堂數（和現況不同就拒絕） |
   | `new_total` | 新的總堂數，必須比現在小、不小於已用堂數、至少 1 |
   | `expected_cancel_session_ids` | 會被取消的堂次編號，由小到大。第一次不知道就送 `[]` |
   | `expected_digest` | 預演回報的 `plan.digest`（成員課程、堂次編號、日期、起訖時間的雜湊）。第一次不知道就送 `null` |
   | `bug_id`、`github_issue_url` | 對應的站內回報與工單；沒有就兩個都送 `null` |
   | `decision_reference`、`request_id` | 依據（例如 `issue-6850`）與這次請求的代號 |

2. **預演**：`POST /api/v1/pop/machine/operations/requests/{id}/dry-run`。清單和現況不符時預演失敗（422），紀錄裡的 `plan.cancel_sessions` 列出實際會取消的堂次（只有編號、日期、起訖時間）。用這份清單和 `plan.digest` 重新草擬一筆再預演。
3. **核准**：超級管理員在受管操作核准畫面看「總堂數從幾到幾、取消哪幾堂」，核准一次。核准本身不寫入任何資料。
4. **執行**：正式主機上的本機執行器在下一分鐘執行，接著自動核對。

## 會被擋下的情況（整筆不寫入）

月結方案；調升或不變；小於已用堂數（計數欄位和扣堂帳取較大者）；方案、成員學生或回報不屬於 `campus_id`；`expected_total` 和現況不同；取消清單和現況算出來的不同；核准後有堂次被移到別的日期或起訖時間、或方案多了或少了成員課程（雜湊不同）；清單裡有任何一堂不是未來、不是已排，或已有點名、扣堂、評量、當天的代課／調課／補課預約等任何紀錄指向它；執行過程中帳單、收款、費率或扣堂帳有任何變動；被取消的堂次不見了（必須留著、狀態改成取消）。

預演結果裡的 `policy_blockers` 不會擋真人核准，只是列出「之後若有常設核准，這一筆不符合」的原因：沒有回報、回報已結、工單已關、一次調降超過 30 堂。

## 核對與回執

- 執行紀錄的回執保存：調降前的總堂數、每個成員課程原本的堂數欄位、每一堂被取消堂次的完整原始資料。
- 稽核紀錄 `pop.package_total_sessions_adjust` 標明這一筆是真人核准（`human`）還是常設核准（`standing`）、前後總堂數、取消幾堂。
- 核對：方案總堂數等於新總數、成員課程的堂數欄位一致、被取消的堂次都還在且狀態為取消。

## 改錯了怎麼辦

沒有自動回復。由主任或超級管理員在方案編輯畫面把總堂數調回（回執裡有原本的數字），被取消的堂次由畫面照規則重新排出；需要逐堂還原時對照回執裡的堂次資料。程式本身有問題就 revert 該 PR。

## 常設核准（預設關）

程式：`backend/app/Operations/PackageTotalCutStandingPolicy.php`。政策檔：`operations/policies/package-total-cut.yaml`。

**現在是關的，要兩個開關都開才會生效：**

1. 政策檔的 `lifecycle` 要是 `active`（出貨是 `frozen`）。只能用一張經過覆核的 PR 改，而且要等 `FOUNDER_STANDING_DECISIONS.md` 的 FSD-2026-12-30-PACKAGE-TOTAL-CUT 一節已經在 main 上。
2. 正式主機的環境變數 `POP_PACKAGE_TOTAL_CUT_STANDING_POLICY=true`（預設沒有設，等於關）。只有 `true` 算開；`1`、`yes`、`on` 或任何其他字都算關。

任一個沒開，每一筆都照舊要超級管理員核准。

**開了以後，免按核准的條件（全部通過才核准；任一不符記一筆拒絕，請求留給超級管理員）：**

- 上面「會被擋下的情況」全部通過（條文 1–5、10）。
- 有對應的站內回報且未結案、工單未關（條文 6）；一次調降不超過 30 堂（條文 8）。
- 當天（台北時間）同一分校已免按核准不到 3 筆、全公司不到 10 筆（條文 7）。上限在 `config/pop_package_total_cut.php`，只能調低；調高要先改條文。
- 草擬的是啟用中的控制面機器身分，且屬於同一分校；同一個請求代號沒有用過。
- 核准時看到的預演和現況算出來的一致。

**停用（條文 9）：** 把環境變數拿掉，或用 PR 把政策檔改回 `lifecycle: frozen`，任一個都立刻生效。已經免按核准但還沒執行的請求會在執行前被取消（留一筆 `policy_revoked`），不會寫入資料。

**每週更正清單與抽查（條文 10、11）：**

- `php artisan pop:package-total-cut-review` 列出過去 7 天由常設核准執行的每一筆（只有請求編號、分校、方案編號、前後總堂數、取消幾堂、時間、抽查結果），並從還沒抽查的當中隨機指定一筆 `sample`。
- 另一個獨立的 Agent 對照原回報複查那一筆後，用 `php artisan pop:package-total-cut-review --request=<請求編號> --result=pass|fail` 登記結果。每一筆只能登記一次。
- 登記 `fail` 的當下，常設核准立刻停用，回到每筆要人核准。之後只有把政策檔的 `version` 加一（一張經過覆核的 PR）才會恢復；只開環境變數沒有用。
- 這兩個指令要在正式主機上執行。Agent 不得直接在正式主機跑指令，所以啟用常設核准之前，要先有一個經過核准的工作流程來代跑；這張沒有做這個工作流程。
