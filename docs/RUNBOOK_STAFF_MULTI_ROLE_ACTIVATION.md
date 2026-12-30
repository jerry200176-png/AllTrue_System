---
owner: platform
review_cycle: quarterly
last_reviewed: 2026-12-30
---

# RUNBOOK — 教職員「一個帳號、雙角色」試點：啟用與回滾（in-app #299）

> **REFERENCE ONLY — NO DECISION OR EXECUTION AUTHORITY.**
> 決策：Founder（2026-09-30 決定先在**一個分校**試點）。議題：GitHub #2908。
> 本次依 [試點工作流](../.github/workflows/staff-multirole-activation.yml) 與原始碼核對流程，未連線或驗證正式環境。身分／權限變更屬 T3，執行前須取得 Founder 明確核准。

## 先選對流程

- **分校試點**使用上述工作流管理 `STAFF_MULTI_ROLE_V1` 和指定帳號的主任、老師兩筆分校授權。[設定檔](../backend/config/staff_capabilities.php) 預設關閉，正式值以 `preflight` 回報為準。開關影響全站身分判斷。
- **主任自行連結老師帳號**自 2026-12-20 起另由「個人資料」提供（#6476）。[DirectorTeacherLinkController](../backend/app/Http/Controllers/DirectorTeacherLinkController.php) 在功能開啟時把主任權限授給老師帳號，保留老師原有分校，記錄 `granted_by`，並在連結成功時撤銷老師帳號原有登入憑證。解除連結請循原功能，勿用試點的 `revoke_pilot` 代替。

## 你需要的東西

1. GitHub 網頁 → 本專案 → **Actions** → 左邊清單點 **Staff Multi-Role Activation (Founder-gated)** → 右邊 **Run workflow**。
2. 要試點的人的 **User id**（數字）和 **分校 id**（Campus id，數字）。這個人必須：帳號類型是 D 或 T、狀態啟用、在該分校已核准。
3. 核對工作流所用的 GitHub Environment。`preflight`、`grant_pilot_dry_run` 使用 `production-ssh`，授權、撤銷與開關變更使用 `production-activation`。若顯示 Review deployments，等具權限的核准者處理。工作流檔本身無法證明目前有哪些核准者。

> **重要：選人時盡量選「只隸屬單一分校」的人。**
> 試點授權綁定指定分校。若原本有多間核准分校，開啟後可能發生**範圍縮小**，以差異報告為準。
> 系統不會默默縮小：授權時會擋下，要你把「他原本的分校清單」抄進確認字串才放行（見步驟 3）；開啟時還要再勾一次「acknowledge_narrowing」（見步驟 4）。

## 步驟（照順序）

### 步驟 1：preflight（只讀，不用確認字串）

- action：`preflight`，其他欄位留空 → Run workflow。
- 打開執行結果 → 看 log（或下載 artifact `staff-multirole-preflight-…`）。
- 記下 `production-head=` 後面那串 40 個字元 = **expected_head_sha**（步驟 4 要用）。
- 首次試點應見 `effective-config-value=false`、`health-status=ok`、`grants-table-exists=true`。若已啟用，先核對現有授權與核准範圍，勿重跑首次啟用流程。

### 步驟 2：看差異報告（最重要）

log 裡「role-resolution diff」區段：

- `diff-changed=` 開了開關後身分會變動的帳號數（**停用／停權帳號也會列出**，標 `inactive`，因為他們的登入憑證可能還在）。
- 每個會變的帳號一行：`diff-user id=… before=角色/老師id/[分校] after=…`（只有 id，沒有姓名電話）。
- 首次試點且沒有任何既有授權時，預期 `diff-changed=0`、`diff-unexpected=0`、`diff-result=OK`。
- [差異腳本](../scripts/ops/staff-multirole-role-diff.php) 只把同時持有未撤銷的 `director` 和 `teacher` 授權者列入 `diff-dual-user-ids`。自行連結只新增主任授權，單憑這筆不計入雙授權人數。重開前還要看 `diff-unexpected` 及分校差異。
- 若 `diff-unexpected` 不是 0：**停**，把 log 交給工程處理，不要往下。常見原因：某位老師沒有任何分校（開了之後 teacher id 會變空）。

### 步驟 3a：grant_pilot_dry_run（排練，不會寫入任何資料）

- action：`grant_pilot_dry_run`，填 user_id、campus_id，confirm 留空後執行。
- 在輸出中找到 `pilot-result=`，逐項核對。
  - `DRY-RUN-OK` 下，逐筆核對 `would-create`、`already-active` 或 `would-reactivate` 是否符合核准範圍。
  - `REFUSED reason=…`：照原因處理。**若是 `campus-narrowing-not-acknowledged`，log 會印 `expected-confirm-suffix=:narrow_from=1,2,3`，步驟 3b 要把這段接在確認字串後面。**
- 排練即使回報 `REFUSED`，工作流仍可能成功。以 [授權腳本](../scripts/ops/staff-multirole-pilot-grant.php) 的決定為準。若顯示旗標已開，先停下確認本次是否已獲准變更生效中的權限。

### 步驟 3b：grant_pilot（真的授權）

- action：`grant_pilot`
- user_id：人的 id；campus_id：分校 id
- confirm：`GRANT_PILOT:user=<user_id>:campus=<campus_id>`（例：`GRANT_PILOT:user=12:campus=3`）
  - **分校會縮小時（排練有提示）**：後面加 `:narrow_from=<他原本所有分校，由小到大用逗號>`，例：`GRANT_PILOT:user=12:campus=3:narrow_from=1,3,5`。抄錯就會被拒絕。
  - **已獲准在旗標開啟期間操作時**：後面再加 `:flag=on`，否則會被拒絕。
- 送出後依前述核准規則等待放行。
- 核對主任和老師兩項授權各自的 `created`、`reactivated` 或 `already-active`，再確認 `pilot-result=SUCCESS`。交易內若未寫入稽核事件，整筆回滾並回報 `pilot-result=FAILED`。
- 授權動作不會改旗標。若旗標原已開啟，新授權可能立即生效。
- 再跑一次 **preflight**：現在 `diff-dual-holders=1`、`diff-dual-user-ids=` 應該就是你選的人；若該帳號身分有變動，該行會標 `expected-dual`，若分校範圍縮小會多標 `NARROWED`；其餘仍 `diff-unexpected=0`。

### 步驟 4：enable（正式打開）

- action：`enable`
- expected_head_sha：步驟 1 記下的 40 字元
- **expected_pilot_user_id：試點的人的 user id**。系統會檢查「同時擁有老闆＋老師授權的人」剛好就只有這一位；多一個、少一個都拒絕。
- **acknowledge_narrowing：** 只有在 preflight 看到 `NARROWED` 時才勾成 true，代表你知道他的分校會變少。沒縮小就別勾。
- confirm：`ENABLE_STAFF_MULTI_ROLE_V1:<expected_head_sha>`（冒號後面貼同一串 SHA）
- 再核對目前 production HEAD、授權清單和核准範圍後送出。
- 工作流依序檢查版本和權限差異，備份並核對 `.env` 校驗值，修改旗標，重建快取，檢查實際設定、健康狀態與登入測試（上限 300 秒）。
- 確認 `enable-result=SUCCESS`，並另看啟用後的 `diff-unexpected=0`、`diff-result=OK`。若任何標記缺失或異常，先停下核實。
- `REFUSED-…` 代表開關變更遭拒。改動後若執行中斷，工作流會嘗試還原。請以還原紀錄及重新執行的 `preflight` 確認結果。遇到 `ROLLBACK-FAILED` 或沒有結果，立即升級處理。

### 步驟 5：在 App 驗證

1. 用試點帳號登入 → 應該看得到「老闆 / 老師」切換。
2. 切到老師 → 只看到老師工作區；切到老闆 → 只看到老闆功能。
3. 用一個**沒被授權**的老師帳號和一個老闆帳號登入 → 畫面和以前完全一樣。
4. 若權限或分校範圍異常，停止試點並依核准範圍處理回滾。

## 核准後回滾

1. **關閉旗標**前確認全站影響。選 `disable` 並填 `DISABLE_STAFF_MULTI_ROLE_V1`，依前述核准流程執行。確認 `disable-result=SUCCESS`、`effective-config-value=false` 及 `health-status=ok`。關閉成功後，身分改依原帳號類型判斷，授權紀錄保留。若關閉途中失敗，重新核實設定。
2. **撤銷試點授權**須另核對兩筆授權的來源，尤其是已存在的授權。腳本依使用者、分校及權限找出有效記錄，並不限定建立來源。若包含非本次試點的權限，請先停止並請負責人釐清。核准後選 `revoke_pilot`，依步驟 3 填寫兩個 ID 和 `REVOKE_PILOT:user=<user_id>:campus=<campus_id>`，確認各項撤銷筆數及 `pilot-result=SUCCESS`。撤銷會留下紀錄。若已獲准在旗標開啟期間撤銷，確認字串尾端需加 `:flag=on`。
3. **撤銷後，試點的人必須先登出再重新登入**（手機／網頁都要），**然後才可以再次 enable**。原因：他的畫面可能還記著「老師／老闆」模式；權限撤銷後舊模式會被伺服器拒絕。App 遇到這種「模式已失效」的 403 會自動清掉舊模式並重試一次，但仍請他重新登入確認。

## 核對稽核證據

- 只有 `enable` 與 `disable` 需要備份 `.env`，備份失敗會回報 `REFUSED-BACKUP-FAILED`。啟用失敗時的還原程序核對校驗值、實際設定及健康狀態。關閉流程有獨立的失敗標記。
- 工作流用 `php artisan optimize` 重建快取，OPcache 重設失敗只會警告。禁止在正式主機手動清快取或改設定。
- 各動作的稽核附件設定保留 90 天。授權、撤銷另在同一交易核對 `staff.capability.pilot.grant` 或 `staff.capability.pilot.revoke`。附件可能含帳號及分校 ID，僅在授權範圍內查閱。
