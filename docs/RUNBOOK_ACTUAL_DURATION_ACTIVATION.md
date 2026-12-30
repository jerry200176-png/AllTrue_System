---
owner: platform
review_cycle: quarterly
last_reviewed: 2026-12-30
---

# RUNBOOK — 依實際時長扣堂：上線啟用與回滾

> **REFERENCE ONLY — NO DECISION OR EXECUTION AUTHORITY.**
> 產品契約：[`docs/architecture/RFC_NONSTANDARD_SESSION_DURATION_BILLING.md`](architecture/RFC_NONSTANDARD_SESSION_DURATION_BILLING.md)。
> 決策：Founder。**啟用執行：`.github/workflows/actual-duration-activation.yml`（Founder-gated，唯一啟用/回滾路徑）**。
> 一般部署：`deploy.yml`。回滾通則：[`RUNBOOK_ROLLBACK.md`](RUNBOOK_ROLLBACK.md)。

## 如何判定目前狀態

本次核對儲存庫中的工作流、前端及後端程式，未查詢正式站，也未執行驗收。以下五項須分開留證。

| 要確認的事 | 所需證據 |
|---|---|
| 程式已部署 | [部署工作流](../.github/workflows/deploy.yml) 實際發布的完整 SHA、部署後身分與健康檢查。合併 main 後還要等發布流程及適用核准。|
| 欄位已存在 | `verify_backend` 的 `schema-columns` 同時列出 `standard_lesson_minutes` 與 `deduction_basis`。|
| 後端已啟用 | 同一次查核的 `effective-config-value`、`effective-campus-ids` 和 `health-status`。|
| 前端選項可用 | 已發布版本的堂數制、非方案建課表單顯示選項，送出時仍須通過後端檢查。|
| 正式課程已驗收 | 另需核准過的指定測試課程、扣堂明細、鎖定檢查與暫停結果。|

**歷史紀錄**（2026-07-31）記載部署及欄位已完成，`enable_backend` 30629298501（當時版本縮寫 `dc88926e`）和獨立 `verify_backend` 30629362904 回報開關為 true、1,895 門課皆為 `fixed_session`。PR #1552 的前端部署 30629708223 記錄版本 `511ab1c7`。當時尚無正式課程驗收證據。後續操作須重新取得當次結果，勿沿用歷史數字或縮寫 SHA。

---

## 0. 這個功能到底改了什麼（一段話）

每一門課可以自己定義「標準一堂 = 幾分鐘」，點名時依**實際上課時長**按比例扣除額度。
「一堂」是**該課程自己的**定義，不是全公司的規定：同樣一次 180 分鐘的課，在標準 90 / 120 / 180 分鐘的課程裡分別扣 **2.00 / 1.50 / 1.00** 堂。
沒有選擇這個模式的課程，行為完全沒有改變。

---

## 1. 依序核對環境、分校、課程與前端

| 開關 | 位置 | 意義 | 預設 |
|---|---|---|---|
| `PERF_ACTUAL_DURATION_DEDUCTION` | Pi `/home/admin/backend/.env` → `config/perfflags.php` | 這個環境有沒有這個功能 | **false** |
| `PERF_ACTUAL_DURATION_CAMPUS_IDS` | `config/perfflags.php` → `actual_duration_campus_ids`（可由 `.env` 覆寫） | 哪些分校可以**新開**這個選項（#3834） | **`*`**＝全部（Founder 2026-12-10；試辦期為 `11,13`）；空白＝全部不開 |
| `StudentClass.deduction_basis` | 每門課一列 | 這門課要不要用 | `fixed_session` |
| `ACTUAL_DURATION_DEDUCTION_ENABLED` | [前端設定](../frontend/src/lib/perfFlags.js)（編譯期） | [建課表單](../frontend/src/components/UniversalClassScheduler.vue) 僅在堂數制且未使用共用方案時顯示 | **true** |

[扣堂服務](../backend/app/Services/SessionDeductionService.php) 同時檢查後端旗標和課程的 `deduction_basis`。停用後，已選 `actual_duration` 的課也會回到固定堂數規則，既有補課按分鐘的特例仍適用。切換前先核對既有課程，尤其是標準堂長與排課時長不同的課。

建課 API 也受環境旗標管制：旗標關閉時，API 會直接 422 拒絕建立 `actual_duration` 課程，而不是建立一門「契約寫著按時長計費、實際卻整堂扣」的課。

### 1.5 唯讀核對

在 Actions 的 **Actual-Duration Billing Activation (Founder-gated)** 選 `verify_backend`，不需確認字串。依上表核對 `production-head`、實際設定和欄位，另保留 `deduction_basis-distribution` 供前後比對。工作流會列出數字 ID，請勿把完整輸出貼至公開工單。

---

## 2. 啟用前必須先看的東西（Phase 0A 盤點）

**先跑唯讀盤點，再決定要不要開。** 走同一個 workflow：

```
Actions → Actual-Duration Billing Activation (Founder-gated) → Run workflow
  action  = inventory
  details = false（除非明確需要 StudentClassID／ClassSessionID／CampusID，才打開）
```

這個底層指令 `sessions:report-nonstandard-duration` 不寫任何資料，輸出開頭明示 `READ_ONLY=true`；workflow 會把整段輸出連同 production HEAD、時間戳記、workflow run ID 一起存成 90 天的 audit artifact。`--details` 只會帶出 ID，**不會**輸出學生姓名、電話或 RFID。

輸出範例：

```
RFC non-standard-duration Phase 0A inventory (READ_ONLY=true)
generated_at=... courses_scanned=2
B1 mismatch vs each course own contract: courses_with_SessionDuration=2 affected_courses=0 | happened: sessions=0 courses=0 | planned: sessions=0 courses=0
B2 ledger adoption: rows_with_minutes=0 courses_with_minutes=0 courses_partial=0 reverse_net_minutes_nonzero=0
```

B1 是「排課時長與該課程自己的契約時長不符」的規模，並且分成**已發生**（happened，已經扣過堂）與**尚未發生**（planned，還能改）。B2 是分鐘制 ledger 的採用情形。

盤點結果顯示時長差異與帳本使用情形。另看 `verify_backend` 的課程分布，既有 `actual_duration` 契約在旗標開關時也會受影響。任何差異先與核准範圍核對。

---

## 3. 啟用步驟

> ⛔ **不透過本 workflow 的任何啟用方式一律禁止**：不 SSH 進 Pi 手動改 `.env`、不對 `.env` 做 `echo ... >>` 之類的直接追加、不在 Pi 上跑 `config:clear`／`route:clear`／`cache:clear`／`optimize:clear`（事故 B 教訓——用 `optimize` 重建，不是清除）。以下每一步都需要 Founder 明確授權。`enable_backend`／`disable_backend` 需要在 workflow 輸入打上完全一致的確認字串才會執行。

1. **核實目標。** 使用 §1.5 當次結果確認欄位、有效設定與核准範圍。若已啟用，跳過開啟步驟。
2. **開啟後端旗標。** 僅在核准的完整 SHA 與目前正式版本一致時送出。

   ```
   Actions → Actual-Duration Billing Activation (Founder-gated) → Run workflow
     action             = enable_backend
     confirm            = ENABLE ACTUAL DURATION BILLING     # 一字不差
     expected_head_sha  = <Founder 核准要生效的那個 main commit 的完整 40 碼 SHA>
   ```

   這個 workflow 會（全部稽核存證，見 workflow 檔內註解與 §「稽核與可回溯」）：
   - 先比對 production HEAD 是否等於 `expected_head_sha`，不符就直接拒絕，`.env` 不動
   - 備份 `.env`（含時間戳記與 checksum），**只**替換或新增這一行，絕不整檔覆寫，絕不留下重複的 key
   - 用既有安全序列重建快取（`php artisan optimize` + `opcache:reset`），不是 `config:clear`
   - 讀 Laravel **實際生效**的 config 值（不是只看 `.env` 文字）確認真的變成 `true`
   - 跑 health + 完整 authenticated smoke suite
   - 列出課程分布。存在其他扣堂方式時會警告，仍可能回報 `enable-result=SUCCESS`。請與啟用前的分布逐項核對。
   - 設定未生效、健康或登入測試失敗時，工作流會嘗試復原。若流程中斷或缺少結果，先停止後續變更，重新執行 §1.5 核實，勿假設已回復。

3. **獨立驗證。** 重跑 `verify_backend`，確認版本、開關、分校、課程分布及健康狀態。
4. **確認前端。** 以正式發布版本驗證符合資格的建課表單。後端開關無法更新前端編譯產物。
5. **另案核准正式驗收。** [驗收工作流](../.github/workflows/actual-duration-acceptance.yml) 預設 `dry_run=true`。只使用 Founder 明確指定的安全測試學生、老師及分校，禁止代選真實付費學生。正式執行會寫入一門課並補登堂次，工作流最後嘗試暫停，請另核對 `pause-http-code` 與停課結果，課程和帳本仍會保留。
   [驗收資料](../scripts/actual-duration-acceptance-payload.py) 買入 8 × 120 分鐘，一次補登 6 × 180 分鐘，含超額確認。這個案例無法單獨證明額度用盡後的下一次點名會被擋。

   建課後立即比對：
   - 課程列表顯示的 `remaining_lesson_equivalent` 與 `remaining_hours`
   - 每一次點名後 `RemainingMinutes` 的變化量 = 該次實際分鐘數
   - `session_deduction_ledger.minutes` 記到的是分鐘，不是堂數
   - 額度用盡後點名會被擋，提示先續課（Founder 2026-12-04「用完就擋」，取代 D5 的超額不擋點名）
   - 扣堂後修改標準堂長回 422（`BillingContractLockGuard`）

---

## 3P. 分校範圍（#3834）

2026-10-13 核准的新莊、新莊中平試辦範圍（`11,13`）於 10 月 28 日納入程式（#4581）。2026-12-10 起，[後端設定](../backend/config/perfflags.php) 預設改為 `*`（#6171）。環境變數可覆寫預設值。[分校檢查](../backend/app/Services/Scheduling/DeductionBasis.php) 接受所有有效分校、逗號分隔的指定 ID 或空白。空白代表不接受新的選用。

- 名單限制新建課及改為 `actual_duration` 的申請。名單外送出會收到 422。既有課的扣堂依課程契約及全站旗標判斷。
- 部署前後核對 `effective-campus-ids` 與 `actual_duration-course-campus-ids-no-pii`。若名單外已有課，先交由 Founder 核對，勿因單一分校需要變動就停用全站。
- 變更預設值須走 PR、CI 與發布流程。若正式值由環境覆寫，修改程式預設值無法取代既有覆寫。禁止在主機手動改設定。

---

## 4. 回滾

核准全站停用後，使用同一工作流。此動作不會沖回已發生的扣堂或清除帳本。

```
Actions → Actual-Duration Billing Activation (Founder-gated) → Run workflow
  action  = disable_backend
  confirm = DISABLE ACTUAL DURATION BILLING     # 一字不差
```

這是**主要的執行期回滾路徑**：備份 `.env`、把 `PERF_ACTUAL_DURATION_DEDUCTION` 改回 `false`、重建快取、驗證 effective config 真的變回 `false`、驗證 health。此動作不要求 `expected_head_sha`。確認 `disable-result=SUCCESS`，並重跑 §1.5。若失敗，先查明有效設定及受影響課程。

關掉之後：
- 已經標記為 `actual_duration` 的課程，扣堂行為立刻回到 `fixed_session`
- 已經寫入 ledger 的分鐘數**不會**被改寫（那是歷史事實，不是要清理的髒資料）
- 建課 API 會開始拒絕新的 `actual_duration` 課程

如果需要連程式碼一起退掉，走 [`RUNBOOK_ROLLBACK.md`](RUNBOOK_ROLLBACK.md) §3a 的 revert PR 路徑。migration 本身是 additive 的，留著不會影響任何既有行為；**不建議**為了回滾而 drop 欄位（會讓已建立的課程失去契約紀錄）。

---

## 5. 已知限制（v1 刻意不做）

| 項目 | 狀態 | 原因 |
|---|---|---|
| 跨期借用／自動拆堂 | 不做 | D3。額度用完就是用完，不會回頭從別的期間補 |
| 共用課程包（CoursePackage） | 雙向排除，422 明確拒絕 | D4。共用池 ledger 只能表示整堂（TD-059） |
| 月結制課程 | 尚不支援，422 拒絕 | 月結的額度語意還沒定義 |
| 扣堂後修改契約 | 一般編輯表單鎖定 | 僅需加減堂數時，堂數制單科走「合約／堂次調整」，共用方案走「方案調整」。變更標準堂長或扣堂方式須另核對契約處理方式。|
| 額度授予 ledger | 延後 | D7 |

第一筆扣堂 ledger 寫入後，`standard_lesson_minutes`、`deduction_basis`、`SessionCount` 由 [BillingContractLockGuard](../backend/app/Services/Scheduling/BillingContractLockGuard.php) 在一般更新流程鎖定。前端把欄位變灰只是 UX，後端才是權威。

---

## 6. 監看什麼

| 訊號 | 正常 | 不正常時怎麼辦 |
|---|---|---|
| `RemainingMinutes` 為負 | 不應發生（floor 在 0） | 保留去識別化證據並升級處理，若需全站停用，依 §4 取得核准 |
| 點名被擋 | 額度用盡時為**預期** | Founder 2026-12-04「用完就擋」取代 D5。若疑似誤擋，先核對分鐘、課程狀態及錯誤碼，再依影響範圍升級 |
| `remaining_lesson_equivalent` 與 `RemainingMinutes` 不一致 | 不應發生 | 兩者同源，不一致代表換算有問題 |
| 建課 422 `overage_confirmation_required` | 正常，這是設計 | 核對超出分鐘數與契約後，再決定是否確認 |

---

## 7. 稽核與可回溯

- 四種動作都先經 `production-activation` 的 `guard`，當次動作再使用 `production-ssh`。由 GitHub 的環境設定與當次核准紀錄確認誰能放行。工作流文字無法證實目前的保護規則。
- 只有啟用與停用會先備份設定。盤點和驗證為唯讀。各動作的稽核附件設定保留 90 天，內容依動作而異。
- 留存核准依據、執行連結、完整版本與查驗結果。若發生中斷或設定不符，另記錄重查結果及後續決策。

---

## 8. 相關文件

- 產品契約與決策 D1–D7：[`architecture/RFC_NONSTANDARD_SESSION_DURATION_BILLING.md`](architecture/RFC_NONSTANDARD_SESSION_DURATION_BILLING.md)
- 啟用/回滾 workflow：[`.github/workflows/actual-duration-activation.yml`](../.github/workflows/actual-duration-activation.yml)
- 回滾通則：[`RUNBOOK_ROLLBACK.md`](RUNBOOK_ROLLBACK.md)
- 危險操作紅線：[`DANGEROUS_OPERATIONS.md`](DANGEROUS_OPERATIONS.md)
- 部署流程：[`DEPLOYMENT.md`](DEPLOYMENT.md)
