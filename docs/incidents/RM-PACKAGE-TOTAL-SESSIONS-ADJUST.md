# Runbook：方案總堂數調降（受管操作 `package-total-sessions-adjust`）

**依據：** `docs/governance/FOUNDER_STANDING_DECISIONS.md` 的 FSD-2026-12-30-PACKAGE-TOTAL-CUT；設計見 GitHub #6850。
**程式：** `backend/app/Operations/Strategies/PackageTotalSessionsAdjustStrategy.php`（每條檢查對應哪一條條文，寫在類別開頭的註解）。
**核准：** 每一筆都要超級管理員核准一次（`founder-go-` 開頭的核准編號）。這個操作目前沒有任何常設核准；機器身分只能草擬和預演。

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

## 由站內服務帳號草擬時

處理站內回報的服務帳號可以用自己的金鑰走上面第 1、2 步，只能預演自己的申請。核准仍由在職總部管理員逐筆做，執行仍由正式主機的執行器做。

它的申請另外要符合下列全部條件，預演和執行前各查一次，任一不符就拒絕，真人核准也不會執行：

- 引用同分校、還沒結的站內回報，以及指向該回報、還開著的工單（`report_evidence_missing`、`report_not_open`、`tracking_issue_not_open`、`report_outside_campus`）。
- 回報沒有被標為要由人處理（`safety_review_required`）。
- 金鑰仍有效，分校仍在它的清單內（`requester_outside_scope`）。核准後才撤銷金鑰，那筆申請也不會執行。

第一次預演失敗的回應裡就有 `plan.cancel_sessions` 和 `plan.digest`，用它們重新草擬。

## 核對與回執

- 執行紀錄的回執保存：調降前的總堂數、每個成員課程原本的堂數欄位、每一堂被取消堂次的完整原始資料。
- 稽核紀錄 `pop.package_total_sessions_adjust` 標明這一筆是真人核准（`human`）還是常設核准（`standing`）、前後總堂數、取消幾堂。
- 核對：方案總堂數等於新總數、成員課程的堂數欄位一致、被取消的堂次都還在且狀態為取消。

## 改錯了怎麼辦

沒有自動回復。由主任或超級管理員在方案編輯畫面把總堂數調回（回執裡有原本的數字），被取消的堂次由畫面照規則重新排出；需要逐堂還原時對照回執裡的堂次資料。程式本身有問題就 revert 該 PR。
