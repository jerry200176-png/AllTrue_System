# 帳務字典（Billing Data Dictionary）

> 資料治理 G1（Founder 2026-11-16，#4991）。一個數字只有**一個名字、一個意思、一個來源**。
> 畫面不自己算；要顯示就讀下表的來源。狀態用詞（未繳／已收／需核對…）另見 `docs/plans/2026-10-30-billing-copy-ux-spec.md` §2。

## 數字

| 名字 | 意思（一句） | 唯一來源 | 誰能改、怎麼改 |
|---|---|---|---|
| **合約金額** | 堂數制合約講好的總學費 | `StudentClass.Charge` | 主任：合約變更（`ContractAmendmentService`，留紀錄） |
| **單價** | 一堂（或一小時）多少錢，以**上課那天**生效的為準 | `StudentClassPricingService::forDate()` | 主任：改單價（`student_class_pricing_amendments` 留紀錄，不覆蓋舊的） |
| **應收** | 這張帳單要收多少 | `InvoiceAmountReconciliationService::resolve()` 的 `total_amount`。注意：`Invoice.TotalAmount` 是**存下來的原始金額**（留底用），兩個不一定相同——還沒收款的單月月結帳單，應收會照實際上課堂數重算，存的數字不會跟著改 | 不能直接改數字。開錯：作廢帳單再開；用「更正帳單」（`BillCorrection`，後端已有、預設關，分校清單 `billing.bill_correction_campus_ids`）：作廢舊帳單、開新帳單、已收的錢用 `transfer_out`／`transfer_in` 整筆轉過去，留 `invoice_corrections` 與稽核 |
| **已收** | 這張帳單實際收到多少＝收款紀錄加總，扣掉撤銷與退費 | `Payment` 的列（`Invoice::netPaidSql()`） | 主任：登記收款、撤銷收款。每一筆都留著，不刪 |
| **未繳** | 應收 − 已收，最小是 0 | 一張帳單：上面兩個相減。一份合約：`ContractMoneyVerdict`（`BillingPayableResolver` 的 `outstanding`） | 不能改；它是算出來的 |
| **預估** | 月結續報開的下個月帳單（`Invoice.Status = 'estimate'`，2026-12-06 起）：月底前只給家長看，不算待繳、不能收錢；月底自動依實際上課結算成正式繳費單（到期＝開單＋7 天） | `MonthlyEstimateFinalizer`；金額 `InvoiceAmountReconciliationService::resolve()` | 不能改；月底前顯示開單時的金額，結算轉正式時才依實際上課重算 |
| **餘額** | 多收的錢還沒抵掉的部分，留到下個月抵（預估不能先收，2026-12-06） | 還沒有。第 3 步（月底定案）新增一張只增不改的餘額帳 | — |
| **繳費狀態** | 這份合約現在是未繳、繳了一部分、待確認入帳、已收、免費、不收了、還是需核對 | `ContractMoneyVerdict::forCourse()` | 不能直接改；改上面的數字它就跟著變 |

## 四條規則

1. **錢的證據是收款紀錄。** `Invoice.Status`、`Invoice.PaidAmount`、`StudentClass.Paid` 都只是記號，會過期；對不上時以收款紀錄為準（Founder Q2、R28）。
2. **0 元帳單不是收款證據**（#3991）。真的免費要標「免費／贈送」或「全額折扣」。
3. **已定案的帳單金額不會自己變**（目標）。現在還有一個例外：上面說的「還沒收款的單月月結帳單會重算」；第 3 步（月底才定案）做完就拿掉。要改金額就走作廢或更正，留下原因和誰改的。
4. **畫面不自己算錢。** 前端只有「建課／續課預覽」可以用 `coursePricing.js` 試算；其他一律顯示伺服器給的數字。

## 不要再用的講法

| 不要用 | 統一為 |
|---|---|
| 未收、未付、未結清、尚未收款 | 未繳 |
| 已繳、已付、已收清 | 已收 |
| 應繳、應付 | 應收 |
| 估算、試算（指月結未定案金額時） | 預估 |

目前程式裡還有舊講法（2026-11-17 盤點：畫面檔「未收」28 處、「應繳」10 處、「估算」8 處）。改一個畫面就把那個詞加進 `frontend/src/components/__tests__/BillingVocabularyGuard.test.js`，讓它不會再回來。

## 怎麼知道資料乾不乾淨

**規劃中（#5395，合併並上線後才有）**：超級管理員的「個人資料 › 安全性」會有「帳務資料品質」表（`GET /api/v1/admin/billing-data-quality`）：每個分校六種問題各幾筆。數字往下走才算有改善。在那之前，用每晚的檢查結果（`bugs:verify-reproductions`）看。

## 最常問的 5 個數字（指標字典第一批，2026-12-24）

回答「這個數字是多少／怎麼算」時以本節為準。「未繳」的金額定義仍看上面的表。
本節是照 2026-12-24 `main` 的程式整理的現況，不是新規則；定義要改由負責人決定，改程式的 PR 同時改這裡。維護：值班 AI。
範例都是假設數字。

| 指標 | 定義（分子／分母、排除） | 範例 | 來源與更新時間 |
|---|---|---|---|
| **剩餘堂數**（堂數制） | 購買堂數 − 已上堂數，最小 0。已上堂數取四種紀錄的最大值且不超過購買數：有扣堂的點名、狀態為 `attended`／`late`／`completed` 的堂次、沒掛堂次的已核准評量、扣堂帳淨額。**日期**：掛在堂次上的紀錄只算到今天（含）；沒掛堂次的扣堂點名、評量、扣堂帳，程式沒有用日期排除。有「部分時數」時改以扣堂帳分鐘計，再四捨五入成堂。共用方案看方案的剩餘（總堂數＋方案扣堂帳淨額，不分日期） | 買 8 堂、已上 6 堂、另有 1 堂請假未扣堂 → 剩 2 | `SessionDeductionService::recomputeCounters()`，寫入 `StudentClass.RemainingSessions`；方案為 `CoursePackage::recomputeCounters()`。點名、扣堂等動作發生時重算 |
| **未繳**（狀態與金額） | 依收款紀錄判定還有欠款；沒有帳單的舊合約才看 `StudentClass.Paid`。判定為 `review_required`（需核對）時**不能當成已繳或已排除**，要講明「需核對」（提醒清單此時沿用舊算法）。只有舊「已收」標記、沒有付款紀錄的，畫面標「需核對」，不算欠款。**輔導課（`ClassType = tutoring`）一律不列催繳**。這不等於「繳費提醒清單筆數」：清單另看 `Paid != 1` 或未結帳單，月結制未逾期者只在繳費日前 0～4 天列入 | 應收 4,000、已收 1,000 → 未繳 3,000 | `ContractMoneyVerdict`；[`DIRECTOR_PAYMENT_ALERT_RULES.md`](DIRECTOR_PAYMENT_ALERT_RULES.md) §一頁摘要（含輔導課例外）、§單科合約的 payment_status、§只有舊「已收」標記。開頁時即時算 |
| **續課提醒**（常被叫「續班」） | 堂數制、進行中、剩餘 ≤ 2 堂；**輔導課不列**。同一列同時未繳時以「未繳」呈現。單科：同一學生同科已有另一門進行中且剩餘 > 2 的課程，不再提醒。共用方案以整包一列、看方案剩餘。成員帳務判定需核對時，方案列保留不排除。**系統目前沒有「續班率」**，不可自行推算後當成正式數字回答 | 國文剩 1 堂、已另開新一期 8 堂 → 不提醒 | `AlertController::tuition`（`suppressRenewedLowSessionAlerts`）；[`DIRECTOR_PAYMENT_ALERT_RULES.md`](DIRECTOR_PAYMENT_ALERT_RULES.md) §一頁摘要、§多科共用堂數方案。開頁時算；通知由 `NotificationSyncService` 同步 |
| **出席**（算一堂有上） | 扣堂看點名狀態：到班、遲到、補課扣堂；缺席、請假、停課、試聽、輔導、值班不扣。**系統目前沒有正式的「出席率」** | 到班 1、遲到 1、缺席 1 → 算上了 2 堂 | `App\Support\AttendanceStatus::META`、`ClassSession::HELD_STATUSES`。點名當下 |
| **老師時數** | 本週已上、兼職薪資：有效點名且狀態可計薪（到班、遲到、試聽有到、值班、補課）、堂次未取消；一堂長度以合約約定時長優先。科目數統計（全職）：已核准評量（排除不計科目數的補登），輔導另看堂次狀態。兩者基礎不同，**不可互相對帳** | 老師本週 3 堂點名有效、每堂 2 小時 → 6 小時 | `FinanceController`：`myWeekHours`／`parttimeBaseQuery`、`subjectUnits`。開頁時算；鎖帳月份讀鎖帳快照 |

### 已知不一致（兩處算法不同，回答時要講明是哪一個）

1. **帳務中心的「未繳」筆數不含「要開帳單」和「需核對」**：主任 AI 早會總覽、分校健康和營運摘要的 `unpaid_bills`／`awaiting_confirmation_bills`，就是帳務中心「未繳」「待確認入帳」的筆數（`TuitionListCounts`，2026-12-26 起，#6679；舊的 `unpaid_active_courses` 已移除）。每月帳單查詢（`billing_status_lookup`）只看單一月份的帳單，數字會不同。
2. **哪些堂次狀態算「有上」不一致**：扣堂含 `attended`／`late`／`completed`；評量完成率的分母只含 `attended`／`late`（`AdoptionInsightsController`）；科目數的輔導時數只含 `attended`／`completed`，不含遲到（`FinanceController::subjectUnits`）。
3. **剩餘 0 堂**：繳費提醒清單會列，低堂數通知只發 1–2 堂（程式註明是刻意的）。
4. **剩餘堂數的顯示**：課程管理列表開頁時用實際上課紀錄重算（`StudentClassActivity::selfHealedUsage`），提醒清單讀存下來的 `RemainingSessions`；兩邊不同時視為需核對。
