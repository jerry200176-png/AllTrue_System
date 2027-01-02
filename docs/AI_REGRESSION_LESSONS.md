---
owner: jerry (CEO)
review_cycle: quarterly
last_reviewed: 2026-12-05
---

# AI／工程師防再犯紀錄（必讀）

**F3 手動排課的確認需要核對時間與表單（#6884／#6893，2027-01-02）**　依[手動排課規則](MANUAL_SCHEDULE_DATE_SEMANTICS.md)，按預排時核對整日分類，按建立時再核對每個時段。若新增已下課時段，須先確認補登。分校、表單、頁面或使用者變更就捨棄舊同意。已建課的提醒遇 KeepAlive 切頁，回原表單才接續，不能當成已讀或重送。見 `UniversalClassSchedulerInlineFeedback.test.js` 的跨時、取消、同日兩堂、分校去回與離頁測試。

補登判斷須對照實際送出的時長和後端還原的日期。測試需涵蓋非固定星期的月結課偏短及偏長、剛好午夜及跨日。分校切回原值不代表請求有效，拒絕和重複建課回應也要先比對原表單與請求版本。

歷史事故中的指令與路徑用於追溯。現在的正式站操作、權限、部署與復原依 [AGENTS.md](../AGENTS.md) 和 [交付流程](sop/DELIVERY_LIFECYCLE.md)。

**F1：評量匯出沿用目前學生與課程範圍（#5927，2026-12-05）**：畫面已篩選學生時，匯出仍須帶上姓名或指定課程條件，並讀完所選日期內的已核准評量。關閉視窗或切換分校時中止查詢，已取消的結果不可下載。回歸涵蓋跨頁、取消及失敗後重試。

**營運：主機 `.env` 開關要在部署快取設定前就加好（in-app #522／#5514，2026-11-19）**：正式機只讀部署時 `php artisan optimize` 快取下來的設定。部署中或部署後才改 `/home/admin/backend/.env`，新值要等下一次部署才會生效。這次部署在 05:06:23Z 快取設定，分校開關 05:10Z 才加，所以程式上線了，入口仍是關的。分校開關或限額要改時，順序是：先改 `.env`，用 `sudo -u admin grep` 確認，再核准上線。結案要看「開關加好之後的那次部署」，以及其後通過的 acceptance；不能用程式上線時間代替。

**F1：`ask_hq` 不代表伺服器拒絕（#5514，2026-11-19）**：`ledgerReceiptHelp()`（`studentClassDisplay.js`）對每一張「收據對不上」卡片都設 `ask_hq: true`，它只是通用建議。要判斷伺服器是否已改成只能人工核對，讀 anomaly action 是不是 `manual_review`（#5516），或讀收據列的 `history_read_only`。拿 `ask_hq` 擋入口，所有卡片的動作會一起被藏掉。回歸見 `ReceiptMoveDialog.test.js`：唯讀的歷史收據沒有入口，旁邊的一般收據仍有。

**F7：家長繳費單的金額、數量與服務期間須共用計費依據（#5866，2026-12-03）**：#5429 修了帳務明細的跨月帳單範圍，#5552 修了按堂重算的帳單明細。家長繳費單的跨月整張計收仍把整張應收和單月堂數、單價排在同列。由應收帳單決定日期及金額，整張計收時明列完整服務期間，堂次另以出席與排課紀錄呈現。回歸涵蓋課程及帳單兩個入口、單月按堂與跨月整張計收，以及複製的家長文字。Eris 以多組跨月日期與原帳金額檢查兩個入口的服務範圍與應收一致，原帳可逐筆讀回。

**F1／F7：方案列不是成員列（#5494，2026-11-18）**：提醒列的 `id` 是可變的代表成員，不是方案 ID。對它送單科結案會回成功，但方案仍啟用，刷新後換另一成員再出現。依既有 shared-package RFC 的保守邊界，伺服器在授權／鎖內、推定原因之後拒絕成員結案；前端不提供假整包成功入口，保留說明與帳款。測試必須寫後重讀：比較單科及兩成員方案，涵蓋省略原因、月結、放棄餘額與未來排課不變。真正整包 lifecycle 仍須獨立具體決策，不能以藏列或只設 package.stop 代替。

**F11：新內部稽核格式先保護舊版讀取（#5498，2026-11-18）**：既有 API 若把所有 evidence type 與 metadata 直接序列化，新增 append-only 內部格式後回退程式會重新公開它。先部署公開類型 allowlist，再啟用 producer；producer 的退版下限須保留讀取防護。測試同時驗證未知類型不外露／不計入交付、已知證據不變及原始稽核列仍在，不能用刪稽核或放寬計數收尾。

**F1／F7：取消狀態先更新快取，再過濾顯示（in-app #568／#5439，2026-11-18）**：先把新回覆裡的取消堂次濾掉，會讓同 ID 的舊有效課卡永遠留在快取；續報課調進同一時段就變成兩張卡。沿用既有實體堂次合併，再套顯示過濾，保留其他週／其他課程與歷史；不得用同學生去重吞掉真正的兩筆有效堂次。回歸見 `useCalendarCancelledCache.test.js` 與 `calendar-reschedule-cache-528.spec.js` 的完整調課流程。

**PR 送件先跑現成的說明／生成檢查（#5474，2026-11-18）**：本機程式測試綠燈仍漏了近期改寫宣告、發布分類及新增路由索引，導致原生檢查先擋住、部分 PHPUnit 根本未執行。送件前以實際 PR body 跑既有 `check-recent-work-revert.py`、`check-production-release-classification.mjs` 與 release-notes coverage；動路由時用 `generate-ref-api-routes.sh` 生成並檢查。沿用現成檢查，不另造規則，也不把未執行或 skipped 當作測試通過。

**F32／F7：新畫面顯示合約「欠多少／收齊了沒」，先加入 `ContractMoneyCallersAgreeTest`（#5428／#5430，2026-11-17）**：月對帳表第一版自己判斷狀態，Codex 分 7 輪才抓完它跟學生帳務的落差：要核對被未繳蓋掉、只有舊 Paid 標記當已收齊、確認不收（waived）仍顯示未繳、免費課寫已收齊、手機看不到單價與每堂狀態。根因是另寫一套判斷，沒有接上共用的 `ContractMoneyVerdict`。新畫面一律讀 Verdict 的 `status`／`outstanding`，例外（waived、legacy_flag 但試聽費依日期已記、free）由伺服器給欄位，前端不重算；同一個 PR 把新 API 加進 `ContractMoneyCallersAgreeTest`（120 份隨機合約），讓之後的漂移在 CI 失敗，而不是等主任或 review 一個一個找。

**F1：課程連結的目標不可由教室或第一頁推定（#5415，2026-11-17）**：`branch_id` 是教室資料，無教室時可為空；課程擁有校區讀既有 `student.CampusID`。指定課程以原校區／學生範圍加精確 ID 查詢，不以第一頁 50 筆代表全部。新的明確導覽先使舊抽屜與舊列表失效，晚回覆仍由既有 request ID 擋下。回歸須含無教室、不同教室校區、超過一頁、錯學生／無校區、A→錯連結及 A→延遲 B→A；見 `StudentClassCourseLinkLookupTest` 與課程付款入口 browser spec。這是定位正確性，不新增查看或資料修改權限。

**F7：小時計價合約的金額跟各堂實際時數走，只有一個算法（#6879，2026-12-30）**：`TotalHours` 是建課時存的整數，會寫堂次時間的程式約 30 處，只有課堂編輯器會把差額寫回 `Charge`；合約 5427 因此多算 1 小時。權威在 `App\Services\Billing\HourlyContractHours`：金額 = 單價 × 各堂實際分鐘加總（已上的計入；取消、請假不計），差額記在 `StudentClass.actual_hours_adjustment`。新增會改堂次時間或狀態的寫入路徑時，在同一個交易結尾呼叫 `settle()`，不要自己算；要整筆重算 `Charge` 請走 `StudentClass::chargeAfterChange()`（它會保留這筆差額），其餘寫法一律用加減。有帳單、收款或繳費回報的合約 `settle()` 不改金額，只回報不一致。測試：`HourlyContractActualHoursTest`。

**F7／R7：時長與計價數量必須一起驗（#5379，2026-11-16）**：`SessionDuration` 已更新不代表 `TotalHours` 已同步。未開單、未收款／上課的堂數制小時計費編輯，沿用 `ContractRenewal::plannedBatchHours` 的實際混合時長規劃與既有捨入，再交回 `chargeAfterChange`；不可只重算繳費單。測試須含僅改時長、重存既有錯配、改堂數、混合時長、手動差額及他校拒絕。既有帳單／回報／使用紀錄、月結與共用方案不以這個修復追溯改價；B3 小數時數仍另列原計畫。

**F1／F7：收據回覆必須屬於目前選取（#4148，2026-11-16）**：關閉、切換或重開同一份收據，都要使上一個讀取失效。`ReceiptModal` 使用 watch cleanup 與原生取消；fetch、JSON、catch、finally 都以當前選取檢查後才更新，不能只取消尚未完成的 fetch。回歸需保留舊成功／失敗晚回、JSON 晚回、同 ID 重開、較新讀取仍在等待及當前錯誤；見 `ReceiptModal.test.js`。這是文件選取正確性，不代表 API 越權或帳務資料已被修改。

**F7／POP 回滾重試（#4271）**：原子撤回與失敗紀錄都正確，仍可能因快取失敗 receipt 永久失去回復路徑。回歸必須在 fault injection 後實際重試，驗證有效核准、失敗紀錄保留、成功冪等重播與序列化。拒絕測試的 `$this->fail()` 必須在 RuntimeException catch 外：PHPUnit 的 AssertionFailedError 也繼承 RuntimeException，否則 helper 會捕獲自己的失敗而假通過。見 [invoice alignment plan](plans/2026-10-18-unpaid-invoice-alignment.md)。

**F7 補充：還原函式通過不代表原生入口可用（#5481，2026-11-18）**：新增單案須從無參數 Pi 排程測到本人核准的還原；`ok=true/status=skipped` 不是還原成功。狀態與 receipt／原始 snapshot 必須共同提交，執行核准不得兼作還原；部分還原後停止，下一次須綁新核准。擴充共用 strategy 時以精確 operation／參數限制新能力，不把舊案件或財務 proof 一起放寬。見 `PastScheduledCancelNativeRecoveryTest`。

同一修復加外層交易後，原本的普通 count／校區查詢可能落在 `REPEATABLE READ` 舊快照：堂次有鎖也會漏掉剛提交的點名、評量、扣堂或轉校區。新單案先鎖合約再鎖堂次，活動與校區也用 current locking read；回歸必須用已提交 fixture 與第二條真實連線，在規劃後提交異動，並驗證另一方先拿鎖時會擋住寫入。不可移除共同提交來消除競態。

**F7／跨科額度的雙向預約邊界（#5197，in-app #535）**：轉用讀取端不能只看已物化堂次，須保留已提交但尚待投影的排課。反向也要保護：轉用耗盡來源、或還原後歸零的新批次，既有排課與直接堂次物化入口都須以 current locking read 拒絕新增使用，不能信任舊 preload 或僅以停課標記判斷。回歸須涵蓋雙方先贏的時序、原收據缺帳單編號、補償失敗後重試；不得把內部轉出當收據撤銷。完整邊界見 [同單位轉用計畫](plans/2026-11-15-same-unit-subject-credit-transfer.md)。跨價轉用（FSD-2026-12-19-BATCH 第一項）以金額換整堂，餘額留在來源合約：凡以「單價×堂數＝實收」驗證來源、或算可退金額的地方，都要扣掉 `SubjectCreditTransfer::keptRemainder()`，否則會誤擋再轉或把餘額退掉。暫停中的來源可以轉用（#6778），所以「恢復課程」的整批還原不走 `ClassSession` 額度檢查這件事變得要緊：任何整批把已取消堂次改回已排的寫法，都要先用 `ContractRenewal::restorePauseCancelledSessions()` 的剩餘堂數上限。

**佇列跨版本升級（#4103）**：PR 自己通過 CI，不代表從舊版 main 啟動的合併佇列能替它跑組合測試。刪除 dispatch 目標前，先將呼叫端更新合併到 main；過渡版本保留手動 dispatch 相容性，等新版佇列生效再刪檔。`land-queue-dispatch-contract.test.mjs` 核對已安裝 main 的 dispatch 目標仍存在，避免佇列在升級自己時找不到 workflow。

### in-app #565. 時段人數上限要算「同一時間最多幾人」，不是「碰到這個時段的全部人」（2026-11-17）

- **現象**：一對三老師 18–20 有 2 人、20–22 有 1 人，要排 19–21 的第 3 人被擋：「此時段已有 3 位學生，上限為 3 位」。其實同一時間最多 2 人。
- **根因**：`ScheduleGuardService::countDistinctStudents()` 把所有與新時段重疊的學生加總，前後接續、彼此不重疊的課也算在一起。老師人數與教室人數都用它。
- **強制規則**：人數上限一律比「同一時刻在場的不重複學生數」的最大值（區間半開：20:00 結束的課不算在 20:00 開始的時段裡）。同一位學生的合約與堂次仍算一人（#406）。
- **測試必補**：`ScheduleGuardrailsTest::test_inapp_565_capacity_counts_students_present_at_the_same_time`（前後接續可排、真正同時 3 人仍擋、同一人兩筆算一人）。

### R157. MariaDB 上不可直接重放 MySQL 8 形狀的 SHOW GRANTS（staged DB principal rotation Phase 1，run 38724893175／#4160，2026-10-15）

- **現象**：`deploy.yml` 的 `phase1-create` 以 `SHOW GRANTS contains authentication material; refusing unsafe replay` fail closed。正式機是 MariaDB，它會在 `GRANT USAGE` 行後面附上舊帳號的 `IDENTIFIED BY PASSWORD '*…'`／`IDENTIFIED VIA <plugin> USING '…'`；轉換器卻假設 MySQL 8 的形狀（GRANT 行不帶認證子句）。另外，轉換器在檢查 GRANT 之前就先印出 `CREATE USER`，所以拒絕時那一行仍可能送進 `mysql`，再被 cleanup trap 靜默 DROP，log 無法證明最後狀態。
- **根因**：內嵌在 workflow 的轉換器沒有任何可執行測試，也沒有 MariaDB 樣本；而且輸出是邊檢查邊寫，不是全部通過才寫。
- **強制規則**：只剝除緊接在被授權者後面的認證子句。剝除後若仍有 `IDENTIFIED`、`PASSWORD(` 或像 hash 的字串一律拒絕。全部輸入驗證通過前不得輸出任何位元組。建立新帳號前，先以舊帳號跑唯讀、可完整列舉的預檢：用 `mysql.global_priv`／`mysql.user` 計算 `atr_*` 帳號數，排除 `CURRENT_USER()` 的精確 user@host 與 Phase 3 已 `ACCOUNT LOCK` 的前任；讀不到鎖定狀態就把前任也算進去，讀不到 `mysql.user` 就 fail closed，不可退回只列可見授權的 `information_schema`。log 只記數量，不記名稱或 hash。
- **強制規則（續）**：會寫正式憑證的 job 必須 `needs:` 其合約測試且要求 `result == 'success'`，不可與測試平行跑。
- **測試必補**：`scripts/tests/test_principal_rotation_grant_replay.py` 直接抽出 `deploy.yml` 裡實際出貨的轉換器與預檢程式來跑：MariaDB `BY PASSWORD`／`VIA … USING … OR`、MySQL 8 不變、殘留認證字串拒絕、拒絕時 stdout 為零位元組、預檢的殘留拒絕／排除目前帳號／已鎖定前任＋目前帳號通過／未鎖定非目前 `atr_*` 拒絕／讀不到鎖定狀態時前任仍算／讀不到 `mysql.user` 拒絕／數量格式錯誤拒絕；`test_deploy_activation_state.py` 斷言輪替 job `needs: contract-test`。

### R158. workflow 的 `run:` 含 `${{ }}` 時整段是一個運算式，超過 21,000 位元組會讓整個 workflow 靜默停擺（#4051／#4066／#4085，2026-10-15）

- **現象**：deploy.yml 的 Deploy 步驟（內嵌送到 Pi 的整份部署腳本）量到約 20,677 位元組；#3890 多加幾行註解就越線，GitHub 不再解析 deploy.yml，每次 push 只出現一個 0 job 的失敗 run。若合併，所有部署與 release train 都會停。
- **根因**：GitHub 把含 `${{ }}` 的 `run:` 整段轉成一個 `format()` 運算式，上限 21,000 位元組；原本只有 deploy.yml 內部的合約測試量大小，而 deploy.yml 解析失敗時那個測試根本不會跑。
- **強制規則**：長腳本放進 checked-in 檔案（Deploy 的遠端腳本在 `scripts/production-deploy/pi-remote-deploy.sh`，原 `${{ }}` 值由 step `env:` 傳入、以 `render_pi_remote_deploy.py` 純文字代換，Pi 收到的位元組不變）。`scripts/ci/workflow_expression_size.py` 在每個 PR（Control Plane Contract Lint）量所有 workflow，含 `${{ }}` 的區塊達 18,000 位元組即失敗；它無法精確量的寫法（anchor／alias／tag、`|2` 這類明確縮排）一律 fail closed。不含 `${{ }}` 的區塊不是運算式、不受此限（但加一個 `${{ }}` 就會被量到）。
- **測試必補**：`test_deploy_activation_state.py` 的 expression-size、`fails_over_the_limit_and_on_unmeasurable_forms`、`sends_the_checked_in_remote_script_without_expressions`、`renders_like_github_text_substitution` 與 runner 區塊 rc 測試。

### R159. 「authorization hardening」不是 silent ship 的理由：改到 UI／API 的變更要發教職員卡（2026-10-23）

- **現象**：2026-10-22／23 上線的權限、帳務與畫面變更（老師管理、科目更名按鈕變灰、共用方案扣堂、重複課程提示等）都標成 `silent_ship`（多半寫「authorization hardening」），App 內「版本更新」一張都沒有。
- **根因**：CHECK 4A（`scripts/check-release-notes-coverage.mjs`）只檢查「有沒有決策」，任何 `silent-reason` 都能過，不看 PR 是否改到 UI／API。
- **防護**：CHECK 4A 新規則：PR 新增的 `silent_ship` fragment 若同 PR 改到 `frontend/src`（非測試）、`backend/app/Http/Controllers`、`backend/routes`，須貼 label `release-note-none`＋PR body 一行原因，否則失敗（self-test 涵蓋前端、測試檔、Controllers、label、staff_update 五種情況）。漏掉的卡由 #4462 補發。

### #4192. 刷卡候選不是出勤權威：先鎖合約，再鎖定重讀堂次（2026-10-16）

- **根因**：`RecordStudentSwipe`（簽到）、`AttendanceController::swipe` 選到堂次後，以及簽退／`student-signin:close-orphans` 共用的 `StudentPresenceBackfillService::backfill` 撈到候選堂次後，取消交易可能先提交；InnoDB REPEATABLE READ 的普通查詢仍可讀到舊狀態，之後的 UPDATE 卻覆寫已取消堂次。
- **守門**：與 `AttendanceController::store`／`SessionDeductionService`／堂數更正共用 `StudentClass FOR UPDATE` → `ClassSession FOR UPDATE` 順序，再以重讀的物件驗證、建立出勤與扣堂；不可在鎖定後又換回普通快照查詢的堂次物件。簽退補登在鎖定後若堂次已非 `scheduled`、合約已停或已有簽到，就略過該堂（簽退本身照常成功）。RFID 簽到的重複簽到檢查也改為鎖定讀取。
- **測試**：`SwipeCancellationConcurrencyTest` 用獨立連線在候選查詢後提交取消，兩條簽到路徑須拒絕（422）、RFID 簽退須成功但不補登該堂，並驗證取消、出勤、學習紀錄與扣堂 ledger 的持久狀態。`close-orphans` 走同一個 backfill 服務，但沒有自己的並行測試；`AttendanceController::swipe` 的簽退分支不呼叫 backfill。只在 CI 隔離 MySQL 執行；RFID 真機 hold 不因測試通過而解除。

### R156. 不再提供交易折扣；任何會產生折扣的入口一律在寫入前擋下（#4018／#4020，2026-10-14）

- **現象**：100% 或等於原價的固定折扣讓續約產生 NT$0 帳單，但沒有任何流程能把它記成已結清：帳單維持未繳、課程卡一直提示「登記這筆」；而且這筆課有費用，所以「免費／贈送」也被拒絕（#4018）。
- **根因**：折扣是可選功能，卻沒有定義「全額折扣」在帳務上的意義。每加一個邊界情況（0 元、套裝、續約預覽），就多一種沒人能結清的狀態。
- **強制規則**：Founder 2026-10-14「不要有折扣功能了」。`TransactionDiscountCalculator::calculate()` 是所有定價路徑共用的唯一入口（建課 batch、加購、續約預覽／確認、月結續約）。只要 `billing.transaction_discounts_enabled` 為 false（預設，不讀 env），非零折扣一律回 422 `discount`，而且要在任何寫入之前。任何畫面都不可再出現折扣欄位。舊課程已存的 `pricing_snapshot` 只供查詢，不可重算。要讓 NT$0 成立，唯一的路是明確標記「免費／贈送」（#3999）。
- **測試必補**：`TransactionDiscountDisabledTest`（預設關閉；計算器拒絕固定／百分比／100%；不帶折扣時原價不變；加購 422 且不寫入）、`StudentClassTransactionDiscountTest` 的 `test_disabled_discount_*`（建課 batch、續約預覽、已存舊預覽的確認、月結續約都回 422，課程／堂次／學習紀錄／帳單數量都不變），以及前端 `TransactionDiscount.test.js`（各入口原始碼都不得有「交易折扣」或 `allow-financial-discount`）。

### R155. 月結「當日自動物化」不可替已改時段的堂再補一堂（in-app #393／#3901，2026-10-13）

- **現象**：月結課某堂改到別的時段後請假，老師當日課表讀取時依合約時段又補出一堂「預排」，主任看到請假後又冒出一堂，只好改用取消。
- **根因**：`autoMaterializeTeacherMonthlySessionsForRange` 只用「課程｜開始時間」判斷該時段有沒有堂次；改過時間的堂（請假／取消）不在合約時間上，被當成空缺。
- **強制規則**：改過時間的堂仍代表它原本的合約時段：有出生時段（`OriginalStartTimeHM`）或可追溯調課 marker 就用獨立識別；舊資料兩者都沒有時仍只佔用實際同時段，不猜測最近合約時段；只補真正沒有對應堂次的時段，額外加的補課（`type=extra`）不代表任何合約時段。月結請假仍只改該堂（R136）。
- **測試必補**：`MonthlyCalendarLeaveNoBackfillTest`（含兩時段只物化一段仍會補、有獨立識別的調課不遮蔽另一時段、改到另一合約時段仍保留原時段、預設／自訂備註的舊加課不遮蔽固定課）。

### R154. 「學生在此時段已有其他課程」要說是哪一科，主任才知道打開哪一堂（課程查找 C-PR6 同族，2026-10-11）

- **現象**：#3846 讓「新增單堂」的衝堂提示點名了學生／科目／時間；但同一個 `SlotOccupiedException`（`student_slot_conflict`）從行事曆改時間、轉移堂次、重排、補尾等入口丟出時，訊息只有一句「已有其他課程」，主任得自己去翻學生的每一門課。
- **根因**：訊息在例外類別裡是寫死字串，只有 `conflict_course_id` 在回應裡，沒有人把它翻成科目。
- **強制規則**：衝堂訊息由 `SlotOccupiedException` 自己用 `conflict_course_id` 查科目名（「國文」）；所有入口共用，不要在各畫面各拼各的。查不到時維持原句，不可因此拋錯。
- **測試必補**：`ClassSessionMaterializationServiceTest::test_student_overlap_message_names_the_blocking_subject_and_course`。

### R148. 「這一堂老師 ≠ 合約老師」不等於代課；歷史釘選的堂不可「回正班老師」（#3780 P1，2026-10-08）

- **現象**：#3780 讓行事曆在「這一堂老師 ≠ 合約 `StudentClass.TeacherID`」時就顯示「回正班老師」。換合約老師後，已上過的堂被刻意釘在前任老師（history pin，#207／TD-076 `pin`），也符合這個條件；按下去會刪釘選、改 `LearningRecord.TeacherID`、調 `TeachingSessionCount`，改寫誰上過課與薪資。
- **根因**：用 ID 不相等推論「代課來源」。代課與釘選在 `schedules` 長得一樣（`scheduled` + `original_schedule_id` + 非合約老師），只有代課會在同一交易寫未解決的 `Notifications`（`SourceKey = substitute:<ClassSession id>`，undo／restore 才設 `ResolvedAt`）。
- **強制規則**：`restoreOriginalTeacherFromSubstitute()` 先查這筆未解決代課通知，沒有就回 409（不動排程、LR、堂數）；`class-sessions` 輸出 `substitute_notice`，前端「回正班老師」只看它，不看 ID 不相等。誰真的上課仍以 `SubstituteScheduleService::teacherForOccurrence` 為準（ADR-EFFECTIVE-TEACHER）。
- **測試必補**：`OccurrenceResolverV2Test`：釘選堂（flag 關／開）回 409 且全部不變；真代課仍可回正班老師；`useCalendarSubstitute.test.js`／`SubstituteTeacherPickerModal.test.js`：無通知不顯示按鈕。

### R153. 伺服器拒絕不可被 catch 吞成「網路錯誤」／「未知錯誤」；非 2xx 的錯誤本文要容忍非 JSON（in-app #375 同族，2026-10-11）

- **現象**：#3467 修了老師補卡；同一頁「手動登記」被 502/HTML 或空本文拒絕時，`await res.json()` 在 else 分支丟例外，落到 catch 顯示「網路錯誤」；其他按鈕遇到沒有 message 的 5xx 只顯示「未知錯誤」，主任不知道是自己的資料問題還是系統問題。
- **根因**：各處各自寫 `err.message || '未知錯誤'`，沒有共用的「非 2xx 怎麼說」。
- **強制規則**：非 2xx 一律 `res.json().catch(() => ({}))` 後用 `httpFailureMessage(res.status, body)`（先欄位錯誤、再 message、最後點名 HTTP 狀態）；catch 區塊只留給真的連不上。
- **測試必補**：`HttpFailureMessage.test.js`（欄位錯誤優先、message、空本文／HTML 本文顯示 HTTP 狀態）。
- **分頁補充（#4490，2026-10-25）**：後續頁非 2xx 不可吞成空陣列後回報完整讀取成功；格式錯誤、未知頁數或超出既有頁數上限也須拒絕。`calendarCourseLoad.test.js` 以真實 loader 覆蓋 0／1／500／501／1001 筆及缺頁時 `apiSucceeded=false`，不提高上限或改授權範圍。

### R149. 提前結束的合約底下，過期仍「預排」的堂次要用精確名單的 POP 取消，不可手改或放寬守門（in-app #341，2026-10-08）

- **現象**：合約提前結束後，只會取消「未來」的預排堂；已過期卻仍是 `scheduled` 的三堂留著，課程顯示超排。
- **根因**：提前結束工具只掃未來日期，過期預排堂沒有任何入口可清；ClassSession 模型又會擋已結清課程的編輯。
- **強制規則**：這類清理走 POP（精確堂次名單、鎖內重查「無簽到／評量／扣堂」、只改 Status、可回復、dry-run 只印 ID＋digest），先 Pi 唯讀確認再做；不可直接 UPDATE 正式站，也不可為此放寬模型守門。
- **測試必補**：名單外的同課堂次不動、帳務欄位（Charge／Paid／SessionCount）不變、有扣堂或日期未過的堂次被拒、重跑冪等、回復跳過已有活動的堂次。

### R147. 代課選擇器要同時拿到「合約老師」與「這一堂的老師」，否則「回正班老師」永遠不出現（in-app #376，2026-10-07）

- **現象**：行事曆上 10/09 已代課的那堂，主任想改回正班老師卻找不到按鈕，後端改回其實可用。
- **根因**：`SubstituteTeacherPickerModal` 只在 `original_teacher_id !== current_teacher_id` 時顯示「回正班老師」；行事曆拖曳路徑兩者都填這一堂的老師，點選路徑完全沒傳 `current_teacher_id`。
- **強制規則**：開代課選擇器一律用 `substituteTeacherIds(這一堂老師, 合約老師)`；合約老師取 base course（`student_course_id`），這一堂老師取 occurrence 自己的 `teacher_id`。
- **測試必補**：已代課的那堂從點選與拖曳兩條路徑開啟時，context 的 original=合約老師、current=代課老師。

### R146. 老師送出評量後不可只從待辦消失；`missing` 字串不可擋住 LR 列表狀態（#3760，2026-10-07）

- **現象**：老師送出評量後覺得「沒有任何資料」，主任待審佇列卻看得到同一張已填評量表（中平等分校反覆出現）。
- **根因層級**：雙讀模型＋UX——主任用 `GET /learning-records` 看 `pending`；老師首頁「今天要完成」只列 `missing`／`changes_requested`，送出後從待辦消失且無「已送出待審」確認態。輔因：`class-sessions` 把無 LR 合成字串 `'missing'`（truthy），`resolveLearningSessionState` 的 `learningRecordStatus || recordStatus` 永遠不回退到已載入的 LR `Status`，課表 chip 仍顯示「未填」。
- **強制規則**：`normalizeLearningRecordStatus` 須把 `'missing'` 當空；課表／評量合併以真實 LR 狀態為準。TeacherHome 對 `pending` 顯示「已送出待審」＋查看 CTA；「今天要完成」仍只列未填／需修改。送出成功後切到評量待辦「待審核」、清「未填優先」、toast「已送出，等待主任核准」。
- **測試必補**：`sessionConsistency.test.js`（missing + recordStatus pending → 待審）；`teacherHomeSessionContract.test.js`；`learningRecordsSubmitVisibility.test.js`。
- **唯讀定罪**：需要時另開 PR 加 `production-case-dump` case `teacher_lr_visibility`（需 `student_id`，IDs only）；本修以前端雙讀模型＋UX 為準。

### R144. 月結合約沒有帳單時，計費月份不可用「今天」（in-app #377/#378，2026-10-07）

- **現象**：9 月月結合約（9/1–9/30，3 堂已上）已結束、沒有帳單；10 月主任打開繳費單或登記收款，系統用 10 月計價，繳費單金額不符、登記 9 月實收 $3,900／$5,400 被擋（「月結本期應收為 NT$…」）。
- **根因**：繳費單、付款連結、主任登記在「沒有未繳帳單」時，計費月份退回 `today`／`payment_date` 的月份，沒有限制在合約自己的 `StartDate..EndDate`。月結是一期一張合約，舊期結束後一定會落到不屬於它的月份。
- **強制規則**：月結預設計費月份一律走 `MonthlyBillingService::defaultPeriodFor()`（錨定日夾在合約期間內）；新增任何「沒有帳單時用哪個月」的路徑都要呼叫它，不可再寫 `today()->format('Y-m')`。
- **測試必補**：已結束月結合約、無帳單、今天在下個月：繳費單依該合約當月已上堂數計價，主任登記該金額成功。

### R145. 帳單迴圈必須 eager-load items；`resolve()` 會逐張帳單 lazy-load（GitHub #3454，2026-10-07）

- **現象**：帳務中心、繳費提醒、付款回報、課程帳單列表的查詢數隨帳單數線性成長（8 列時提醒 34 次、帳本 16 次 InvoiceItem 查詢）。
- **根因層級**：`InvoiceAmountReconciliationService::resolve()` 在 `items` 關聯未載入時逐張查詢；各呼叫端的 `Invoice::with([...])` 漏了 `items`。
- **強制規則**：任何把多張帳單送進 `resolve()`（或經 `BillingPayableResolver`）的迴圈，查詢必須 `with('items')`。
- **測試必補**：`InvoiceItemsEagerLoadQueryCountTest`——帳單數增加時 InvoiceItem 查詢數不得成長；守護端點：`alerts/tuition`、`accounting/settled-courses`、`accounting/ledger`、`payment-reports`、`student-classes/{id}/invoices`（逐一移除其 `items` eager-load 已驗證會失敗）。未覆蓋：`AccountingController::waiveCourse`（寫入路徑）與 `UnpaidHiddenClosuresStrategy`（維運清單），新增類似迴圈須自行補測。

### R142. 系統自選的補尾／向前堂次必須用寫入守門的同一規則避開學生占用（in-app #380，2026-10-07）

- **2026-10-19 current-read 補充**：鎖定查詢不能依賴小型 fixture 的幸運 join plan；以有其他校區／老師資料及合法 correlated-EXISTS plan 的獨立 PDO 寫入驗證鎖範圍。existing proposed course 的老師／班型／教室也須在 caller 當前交易內重讀；不可沿用 model 原 connection，否則可能跨連線等自己的鎖。

**2026-10-18 current-read 補充**：apply 不能沿用 RR 舊快照的老師占用；canonical ScheduleGuard 的 current mode 必須貫穿 schedules、ClassSession、stale filter、course metadata 與代課 LearningRecord/occurrence provenance。只鎖最外層查詢不能保證子查詢也讀最新。以獨立 PDO 先證明一般查詢仍舊，再確認 current guard 讀到已提交預約；preview 預設不鎖，不改 global isolation，仍守校區與 self exclusion。

- **現象**：把已上的 10/1 轉到續約合約時，來源合約自動補回的尾端堂次落在續約合約第一堂（同一週固定時段），寫入守門判定學生時段重疊，整筆轉移 422，主任看到「課程重疊」但畫面上看不出重疊。
- **根因**：自行挑時段的規劃器只比對自己合約的 `date|start`，沒看學生其他合約；向前生成與 ensure-horizon 雖有跨合約檢查，卻只比「同開始時間」，部分重疊仍會在 `upsertSlot()` 拋出 `student_slot_conflict`。
- **強制規則**：系統自選時段時，不可只比自己合約的 `date|start`。轉移補尾：與目標合約（續約）存活堂次「時間重疊」就跳過（不看資料庫回傳哪一筆衝突，結果才穩定），與無關課程衝突仍整筆回滾。向前生成／horizon：保留 R20 同開始時間檢查（較嚴，含同方案包），再加問寫入守門 `ClassSessionMaterializationService::findStudentSlotConflict()`，部分重疊也跳過；兩者任一說忙就跳過。主任自己指定的時段衝突仍要回報。
- **測試必補**：轉入續約後補尾跳過續約自己的堂次；向前生成與 ensure-horizon 遇到部分重疊時跳過該日、其餘照常建立。

### R150. 暫停課程的預排日期要有單堂取消入口，且只寫一筆取消列、不碰帳務（in-app #340，2026-10-08）

- **現象**：暫停中的月結課出現預排日期時，點下去只有「知道了」，後端 ensure-projected 也因 Stop=1 一律 422，無法取消單堂。
- **根因**：Stop=1 的守門把「建立可編輯堂次」與「取消這一堂」混成同一件事；#3495 之後虛擬預排雖不再產生，仍可能在舊畫面或快取中出現。
- **強制規則**：Stop=1 的例外只開給「暫停中（無 closed_reason、未提前結清）的月結課」＋明確的 `cancel` 旗標，直接寫一筆 `cancelled` 堂次；已有正式堂次的日期回 409 不更動；啟用中的課程不可用此旗標（出缺勤副作用留在一般編輯流程）；已結案的課程仍全部拒絕。
- **測試必補**：暫停課程取消後僅多一筆取消列、帳務欄位／扣堂／帳單不變；無旗標仍 422；已結案、啟用中、已有正式堂次三種都被擋。

### R152. 帳單總額被自動重算後，明細、快照與課程費用要用精確守門的 POP 一起對齊（in-app #369，2026-10-08）

- **現象**：帳單 1997 總額已是 5 堂的 7500 並已收款，但明細仍 6000、快照仍 4 堂、課程 Charge 仍 6000，讓 `Charge − Rate×堂數` 變成假的 −1500 手動調整（G-009）。
- **根因**：重算只更新了帳單總額；其他三處是各自存的副本。
- **強制規則**：用 POP（精確名單、目前值逐項守門、不動付款／總額／已繳旗標）一次對齊三處，驗證 `Charge − Rate×堂數 = 0`；不可手改正式資料。
- **測試必補**：值漂移即中止、付款與總額不變、重跑冪等、回復只在值仍為修復後狀態時執行。

### R143. 建立後「沒有任何堂次」的課必須從建立的入口直接排第一堂（in-app #382，2026-10-07）

- **現象**：主任在行事曆用「逐堂手動排課」新增 1 堂輔導，課程建立了但行事曆上看不到；再排一次跳出「此學生已有進行中的課程」，只提供加購或仍要新增。
- **根因**：`manual_occurrence` 課程刻意建立 0 筆 `ClassSession`（由「新增下一堂」逐堂排），但行事曆沒有課程卡、沒有「新增下一堂」；重複課程 409 也沒說「這是還沒排堂的手動課」，把人導去加購／建第二筆空課。
- **強制規則**：任何建立入口建立了「0 堂可見」的課（手動排課等），成功後必須直接帶到排第一堂的流程（行事曆、學生管理 → 課程查找 `intent: 'manual-session'`）；重複課程回應要帶 `scheduling_policy` 與 `future_session_count`（與手動排課服務同一組存活狀態），各頁一律用 `normalizeDuplicateConflicts()` 保留伺服器欄位（不可手寫只挑幾個欄位的 map），由共用 `needsFirstManualLesson()` 判斷「手動、未來堂次=0、仍有剩餘」提供「新增下一堂」；`future_session_count` 用 `ManualSessionBookingService::reservedSessionCount()`（方案包共用）。
- **測試必補**：手動輔導建立後 0 堂、第二次送出 409 且 conflict 帶 `scheduling_policy=manual_occurrence`、`future_session_count=0`；行事曆成功後導向 manual-session、重複視窗顯示「新增下一堂」、課程查找載入後開啟該課的新增下一堂。

### R141. 正式站唯讀驗收不可把可變資料量當成固定契約（2026-10-01）

- **現象**：列印驗收拒絕主任首頁新增的合法營運信任事件；輔導課驗收因分校沒有進行中輔導課而在產品斷言前失敗，兩項在前一版已重複出現。
- **強制規則**：同一頁面的 telemetry 使用共用、逐事件嚴格 schema；未知事件與額外欄位仍失敗。正式站唯讀驗收對可能為零的業務樣本記錄覆蓋缺口並執行其餘控制，不能假造 production 資料或跳過整個案例；正向排除規則由固定資料的後端測試守住。
- **測試必補**：合法主任信任事件通過而未知／多餘欄位失敗；有與沒有輔導課樣本時，普通未繳課與 AR 仍被檢查，有輔導課時提醒或 AR 混入仍失敗。完整 API 加 UI 的案例需有有界時限與不含個資的階段證據，UI 樣本須從授權分校內選取；展開明細後的操作須限定於該學生容器，已有進行中課程時先經過唯讀的續報入口，再檢查表單並給每個點擊明確時限。

### R151. 守門擋下時，訊息要用白話說明原因並直接給下一步入口（in-app #379，2026-10-08）

- **現象**：轉課到已滿 8/8 的目標課程時，訊息寫「可用堂數不足…超過上限」，主任看不出該怎麼辦，回報成錯誤。
- **根因**：後端守門本來正確（不自動加堂），但訊息是給工程師的說法，也沒有告訴前端下一步是什麼。
- **強制規則**：保護金額／堂數的守門維持擋下，但回應必須含白話原因與 `next_actions`（帶目標 ID），前端接既有入口（這裡是加購），不另做新流程、不自動改堂數。
- **測試必補**：滿額、未滿但不夠兩種訊息各一個；`next_actions` 帶正確的目標 ID；前端有該動作才顯示按鈕，點擊 emit 目標 ID，找不到目標時留在視窗提示。

### R140. 月結預排堂數不可當成包堂餘額對帳（2026-10-01）

- **現象**：木柵化學月結課由週四改週一，10/05 起的新一期有 4 個預排堂次、`SessionCount=4`、`UsedSessions=0`、`RemainingSessions=0`，課程查找誤標「⚠ 堂數待對帳」。
- **根因**：列表將所有課程的 `SessionCount` 當作已購買額度，拿 `SessionCount - expected_used` 比對 `RemainingSessions`，並把這個差額投影到畫面。`ScheduleMode=date` 的堂數是當期預排數，沒有包堂餘額語義。
- **強制規則**：對帳判定以課程模式分流並由列表與編輯前檢共用。只有 `ScheduleMode=count` 比對購買堂數與剩餘堂數；所有模式仍檢查已用堂數與取消堂次的扣堂／出席殘留。月結的 `expected_remaining_sessions` 回傳 `null`，前端不可把 `null` 轉成 0。讀取列表不可改寫資料庫。
- **測試必補**：月結正 `SessionCount`、新週一預排且零已用時不報錯；月結真實已用異常與取消殘留仍報錯；包堂餘額漂移及部分時數原有行為不變；前端提示對 `null` 不顯示包堂餘額文案。
- **參考**：Stripe recurring pricing 與 usage credits 分開；Lago subscription period 與 wallet balance 分開；Frappe Education 排課與收費結構分開。此處是依本系統 `ScheduleMode` 語義採用分流，未移植外部程式碼。

### R139. 固定調課與未來堂次必須同次提交並驗證（2026-09-30）

- **現象**：木柵固定數學課調到週六新時段後，10/03 只留下單堂例外，固定時段及後續堂次仍是舊時間；學生管理可能顯示儲存成功，但課表未對齊。
- **根因**：課程更新同時帶未變動的開課日與 `force_rebuild_if_mismatch`，當第一筆實際堂次晚於開課日且已有歷史，後端跳過固定時段同步。課程查找再送第二次 `force_partial_rebuild`，形成可部分成功的兩次寫入；學生管理沒有第二次寫入，也曾把未變動的繳費日期送進付款守衛。
- **強制規則**：同一次課程更新交易必須完成固定時段與可修改未來堂次同步；開課日偏移不能遮蔽固定時段變更。已點名、已核准與真正單堂例外保留；回應須指出仍未對齊的堂次。前端只能在使用者確實改動排課或繳費欄位時送該欄位，API 失敗不得退回舊資料寫入路徑。
- **測試必補**：已有歷史、開課日不等於第一堂、10/03 單堂例外恰好符合新固定時段、後續舊時段需同步；另測部分堂次鎖定時仍回傳警示。UI 必須在錯誤發生處可見原因。
- **2026-11-16（in-app #561/#562）**：日期／時間意圖不可導向付費堂數更正。已付款固定時段捷徑只送排課欄位，不重送單價、堂數、收款或合約日期；第一列時間更新必須與頂層開始時間同次 emit。既有 cadence remap 會依新星期重配時長，捷徑限已核對相同堂長，混合／不明堂長沿用單堂調課；不能只 disabled 時長欄就宣稱保留。以實際頁面 PUT、衝堂 409 與已付款折扣合約的原始帳單／收款／已上堂快照回歸，避免只驗證可見欄位。

### R138. 儲存成功驗證的 fixture 必須使用後端真實序列化欄位（in-app #282/#283，2026-09-12）

- **現象**：評量已由後端成功寫入，前端卻顯示「無法確認儲存結果」，讓使用者可能重複提交。
- **根因層級**：F1 API 回應契約測試失真；前端驗證器與單元 fixture 都假設回應含 `StudentID`，但 `LearningRecordController::hydrateRecordForResponse()` 實際附加的是 `student_id`，合成測試因此綠燈而 production-shaped 回應被拒絕。
- **強制規則**：成功確認必須以實際 controller serialization 為準；相容別名只可映射到同一權威身分，若同時出現且值衝突必須 fail closed。不得用放寬身分、老師、堂次或狀態驗證來消除錯誤提示。
- **測試必補**：至少覆蓋 production-shaped `student_id` 成功、學生不符拒絕，以及 `StudentID`／`student_id` 同時存在但衝突時拒絕；合成成功 fixture 不得只覆蓋前端自行假設的 casing。

### R137. Parent binding 不可用 display projection 判斷 guardian contact existence（2026-09-05）

- **現象**：多監護人開啟時，主要監護人沒有手機但 secondary active／read_only guardian 有手機；LINE／Portal classifier 仍可能回 `CONTACT_PHONE_MISSING` 或 `PHONE_MISMATCH`。
- **根因層級**：F1 身份／狀態邊界的架構設計缺口；`StudentContactPhone::forStudent()` 是 primary／legacy display projection，卻被當成 auth existence predicate。這是 R10 legacy projection 與 R10b multi-guardian canonical access 的交界回歸，不是單一學生資料錯誤。
- **強制規則**：display source 與 auth source 必須分開；auth existence／match 只能使用 active／read_only guardian phone 集合，並維持 revoked／suspended／pending 不得授權與 active guardian 存在時 legacy 不得繞過的規則。LINE 與 Portal classifier 必須共用同一 predicate。
- **參考做法**：OWASP Authentication Cheat Sheet 將 digital identity 與 authenticator 分開；Keycloak authentication flow 支援 alternative authenticators。AllTrue 對應為 primary display projection 與多 guardian access set 分離，避免單欄位造成合法 authenticator 遺失。
- **測試必補**：primary、non-primary active／read_only、legacy flag-off、revoked、missing；姓名與 Student ID classifier 都要驗證。Production probe 必須只輸出 PII-safe parity／aggregate evidence。

### R136. 月結請假不得以 legacy 堂數補尾延長合約（2026-09-04）

- **現象**：月結課程在月底請假後，下一個月出現自動補堂，且 `StudentClass.EndDate` 被改到跨月；實際月結堂數因此可能被錯誤計費。
- **根因層級**：F1 狀態收尾與 F3 recurring 生成共用堂數制的 append-tail writer；`ScheduleMode=date` 的 legacy 正 `SessionCount` 讓月結誤入堂數制路徑，讀帳務又只看月份而不看課程合約區間。
- **強制規則**：`ScheduleMode=date` 的 `StartDate/EndDate` 是自動 recurring 與月結帳務的權威邊界；一般請假只改目標堂狀態，不移動未來堂、不補跨界尾堂、不改 `EndDate`。調課越界必須 fail closed；堂數制與具名的整體停課順延例外分開處理。
- **測試必補**：月末請假、最後一堂請假、多次請假、跨月 stray `ClassSession` 不得進月結帳務，以及月結調課越界回 422；至少一條測試必須保留 legacy 正 `SessionCount` 以防回歸。

### R135. POP 失敗 dry-run 必須可在不改 caller key 下受控重試（2026-09-03）

- **現象**：策略暫時失敗的 dry-run 被相同 idempotency key 永久 replay，策略恢復後仍無法重新產生 plan。
- **根因層級**：request identity 與 execution attempt identity 共用同一個唯一鍵；失敗結果被誤當成成功結果的冪等快取。
- **強制規則**：成功 dry-run 才能 replay；失敗 dry-run 必須在 request／operation／strategy／參數 hash／catalog version／必要 context 未漂移時，以 append-only attempt identity 受控重試。caller idempotency key 不得改寫；execute／verify／rollback 仍只能 exact replay mutation attempt。
- **測試必補**：失敗後策略恢復可成功、成功不重跑、payload／catalog／context drift fail closed，以及 execute 不可重複 mutation。

### R132. 課程查找 billing unit 必須從編輯 round-trip 到總額計算（2026-09-02）

- **現象**：大安黃品皓課程切換為每小時 750 後，課程查找仍顯示「每堂 750」，總費用也以堂數計算。
- **根因層級**：F7 繳費金額／狀態雙真相家族的架構設計缺口；`rate_unit` 已存在於 DB，但課程查找編輯 hydration／PUT payload 遺漏，後端只在 Rate／堂數變更時重算，前端又以 `payment_type=session` 蓋掉 hour 單位。
- **強制規則**：billing cadence 與 price unit 必須分開；`rate_unit` 是 canonical contract，須從 DB → API → 編輯 round-trip → UI label → total fee calculator 全程保留。`hour` 使用實際總課程時數，`session` 使用購買堂數；不得只改文字或 hardcode 個案。
- **測試必補**：`StudentClassRateUnitUpdateTest` 覆蓋 PUT／DB／index 的 hour 與 session 對照；`coursePricing.test.js` 覆蓋每小時 750 × 16 小時與每堂 750 × 8 堂；課程查找 contract test 鎖定 form payload 與 label helper。
- **參考**：#509、#798、§R76；Stripe Price 將 unit amount 與 quantity 的語意分離，AllTrue 對應為 `rate_unit` 與計價數量 basis。

### R131. 新增課程「去加購」必須同時認 `id` 與 `existing_course_id`（2026-08-29）

- **現象**：學生管理 → 新增課程 → 衝突視窗點「去加購」沒有反應，視窗直接關掉。
- **根因**：`GET /students/{id}/active-courses` 回傳 `id`；排課 409 回傳 `existing_course_id`。前端只用 `c.id === conflict.existing_course_id`，對不到就靜默 return。
- **強制規則**：攔截後要加購時必須走 `resolveConflictCourseId` / `findCourseForPurchase`（兩種欄位 + 數字比對）。找不到課程要提示，禁止靜默關閉。
- **測試必補**：active-courses `{ id }` 能對到課程列 `{ id: "42" }`；`StudentsList.vue` / `CourseManagement.vue` 不得再出現 `c.id === conflict.existing_course_id`。

### R130. `/me` profile refresh 不可覆寫使用者已選頁面（2026-08-29）

- **現象**：登入後立刻點側欄「我的課表／課程查找」，畫面停在教學工作台／主任總覽；UI smoke 斷言 nav `active` 失敗。
- **根因**：`fetchProfile`（含 `onAuthStateChange` 再取 `/me`）無條件把 `active` 設回 `teacher-home`／`director`，蓋掉剛完成的導航。
- **強制規則**：profile refresh 只允許 (1) 強制改密 → `profile`、(2) bootstrap `director` → 老師首頁、(3) 角色不符的 `teacher-home` → 主任首頁。其餘保留 `currentActive`。邏輯集中在 `resolveActiveAfterProfileLoad`。
- **測試必補**：`resolveActiveAfterProfileLoad.test.js` 覆蓋 calendar／course-mgmt 不被 clobber；UI smoke `navTo` 限定側欄並短重試。

### R129. 請假復原不可用一般狀態修改繞過 cascade；試聽轉正式不可搬移已上堂次（2026-08-28）

- **現象**：請假堂次因缺少順延尾堂而無法撤銷，主任改用「已上→未上」繞過；試聽續報再轉移試聽堂，造成正式合約超排與重疊警告。
- **根因層級**：F1 狀態收尾與 F3 排課生成的流程邊界缺口；一般 PATCH 沒有封鎖 leave→attendance-like，續報也沒有「試聽轉換」這個明確生命週期動作。
- **強制規則**：leave 只能透過專用撤銷端點復原；缺尾堂時只復原目標堂並回報對帳警示。試聽轉正式須保留原堂歷史、取消未來試聽排課、建立不含試聽堂的正式課程，且必須具備冪等來源關聯。
- **測試必補**：直接 leave→attended/scheduled 回 422；缺尾堂專用撤銷成功且不刪其他堂；試聽轉正式保留已上試聽堂、取消未來試聽堂、正式課程堂數與實際排課一致，重送回 409。
- **2026-12-15 補充（#6359）** 當主任要取消請假時，單堂與出缺勤頁共用同一個按需預覽。先用原堂次 ID 核對，再確認，寫入時重新鎖定檢查。後續可能已點名，固定提示會誤導使用者去修改其他堂。驗證預覽前後資料相同、跨校不可見、換堂後不送出、確認前後新點名仍能擋下。取消成功須同時檢查原堂次恢復、請假簽到不再有效。只有排課中且有請假簽到可走不同步修復，避免誤改已沖帳的補請假。
- **2026-11-10 補充（#5124／in-app #527 防再發）**：一般狀態 PATCH 的拒絕不涵蓋調課 API。`RescheduleSessionService` 只在目標尚未結束時重設未上狀態；須先完成既有時間 fallback，以目標 clone 沿用 `shouldResetToScheduled`，僅在請假會恢復未上時、建立任何排程前回 `leave_requires_cascade_undo`。過去／今日已結束時段仍可更正且保留請假，不能全面凍結。回歸要先重現「購買堂數個可扣堂＋請假紀錄」調課後多出一個可扣堂，並保留其他已上課、評量與台帳；不得把合成重現當作正式個案的修復清單。
- **延伸（2026-10-03，F1 狀態收尾）**：`convertTrial` 在交易內先結案試聽、取消未來堂次，之後衝堂／`purchaseBatch` 失敗以 `return` 回 409/422/500，交易照常 commit，試聽被停用卻無正式課程。交易內「已變更狀態後」的錯誤出口必須 throw（如 `HttpResponseException`）才會 rollback，不可 return；測試須斷言失敗後來源 `Stop`／`closed_reason`／未來堂次不變（`TrialConversionTest::test_schedule_conflict_rolls_back_source_trial_mutations`）。

### R130. 補課候選預覽必須先檢查學生跨合約占用（2026-08-29）

- **現象**：舊合約請假後，補課候選只檢查教師容量；新合約若由另一位教師在同日同時段已有堂次，主任仍會先看到可選，直到確認建立 ClassSession 才被最後防線擋下。
- **強制規則**：補課候選預覽必須以學生＋日期＋重疊時間區間檢查其他合約的 active ClassSession 與尚未物化的 schedules；同一共享方案的平行科目仍依既有 package 邊界處理。候選只是快照，確認時仍必須重新驗證並維持原子交易。
- **測試必補**：不同教師的跨合約已物化堂次不應出現在候選；預覽後才新增衝突堂次時，確認回 student_slot_conflict，案件／原請假堂不變且不得留下半筆補課 schedule。

本檔記錄**已發生過的產品／實作缺口**，避免下次改壞或改漏。  
**任何 AI Agent 或新進開發者**：請與 `AGENTS.md` 的 First-read 順序一併閱讀；修改下列模組前**先對照本檔**。

> 詳細事故記錄（33 條）→ [AI_REGRESSION_LESSONS_ARCHIVE.md](archive/AI_REGRESSION_LESSONS_ARCHIVE.md)
>
> **🔁 高復發檢討**：改排課/扣堂/月結/行事曆/停用課程前，先讀本檔 **§復發家族（Recurring Defect Families）** 認領 F1～F16，對照不變式並補回歸測試 —— 否則點修會再復發。

---

# ⛔⛔⛔ 開工前必讀摘要（30 秒讀完）⛔⛔⛔

## 紅線（⛔ 違反 = P0 故障，零容忍）

**共用堂數的科目跟著實際上課的老師走（Founder 2026-12-23，#6530）。** 任何把堂次交給某位老師的寫入，都要先問 `ClassSessionContractReassigner::ruleForTeacher()`：同方案另一科的老師 → 在同一筆交易改記到他那一科；無法確定是哪一門（兩門課、已結束）→ 擋下並說明。不可只用 `AttendanceSubjectGuard::incompatible()`：老師沒設定授課科目時它一律放行，2026-12-23 的漏網堂次就是這樣來的。固定週課表只能協助核對，不可據此自動改科。改過日期的堂次改科時，只收掉新日期的代課列，原日期的 `rescheduled` 列要留著，否則原格會再長出一堂。驗收請同時檢查單筆、批次與直接改狀態，確認被攔的堂次沒有簽到、評量或扣堂，且同方案的正確堂次重送只扣一次。主任直接指定的老師及正式代課安排都要驗證。補登既有堂次與評量核准依堂次、課程、方案順序鎖定，避免交叉等待。見 `AttendanceEndedSessionsSubstituteTest` 與 `AddSessionConflictTest`。

### R0b. Artifact 已產生 ≠ 已交付給真人（2026-07-22）

- 需要主任／家長／真人接收的 workflow：啟用前必須過 [`OUTBOUND_READINESS_GATE.md`](governance/OUTBOUND_READINESS_GATE.md)（recipient／channel health／test delivery／ack path／PII）。
- `skipped_no_line`、缺 `staff_line_group_id`、僅 Actions artifact → **Operational Delivery BLOCKED**，即使 Engineering PASS。
- #1342：`awaiting_delivery` 直到交檔；簽收後才 `awaiting_review`；逾 ack 未簽收 = `deadline_at_risk`（≠ 內容未審）。

### R1. `/home/admin` 就是 production — 在 Pi 改檔案 = 改線上

```
/home/admin/backend/  ← nginx 直接 serve 的 document root
/home/admin/frontend/ ← npm run deploy 後 copy 到 backend/public/
```

- **只要 cwd 在 `/home/admin` production working tree，任何分支修改既有 .php/.vue/config 檔 = 即時影響 production**
- 在 Pi 上 `git checkout -b` 不會隔離 working tree；WSL2 **task worktree**（非 `/home/jerry/alltrue`）才是安全開發路徑 — 見 `docs/governance/WORKTREE_POLICY.md`
- 唯一安全的寫入：**新增** test file（`tests/` 目錄）、新增 Export class、新增 migration
- 事故：§P0-005、§事故F

### R2. 禁止在 Pi 上跑測試（已發生 3 次 DB 清空事故）

```
❌ cd /home/admin/backend && php artisan test     ← 會 DROP production DB
❌ cd /home/admin/backend && vendor/bin/phpunit   ← 同上
❌ cd /home/admin/backend && php artisan config:clear  ← 全站 401
```

- 測試只可在 WSL2 本地 `AllTrue_test` 或 GitHub Actions CI 跑；Pi production 絕對不可跑
- debug CI 失敗 → 先用 `./scripts/presubmit-local.sh` 排除本地可重現問題，再改檔案 → push → 看 CI log
- **包括「只跑單一測試檔」也禁止** — `RefreshDatabase` trait 不管你跑幾個檔案都會 DROP 全部表

### R3. CI 全綠前禁止改 production 既有檔案

```
✅ 正確順序：
   1. 新增 test file → push → CI RED
   2. 改 production code → push → CI GREEN
   3. PR merge → deploy.yml 自動部署（有 deployable diff 才跑）
   4. AI 自己監控 CI / deploy / health check

❌ 錯誤：直接改 Controller/Route/Config 再補測試
❌ 錯誤：CI 還在跑就通知使用者
❌ 錯誤：PR 還沒 merge 就 npm run deploy
```

### R4. 還原必須完全還原

```
❌ 部分還原（「看起來有問題的先拿掉，其他留著」）→ 二次故障
✅ git checkout HEAD -- <file>  完整還原
```

### R5. 禁止 git push --force / 禁止直接 push main

- 見 `docs/DANGEROUS_OPERATIONS.md`
- `scripts/git-sync.sh` 已加入守門：在 main branch 執行直接 abort（2026-04-24）

### R6. deploy.yml 禁止用 `optimize:clear`，改用 `config:cache && route:cache`

```bash
# ❌ 危險：先清後不補，清除瞬間所有 API 可能 404/500
php artisan optimize:clear

# ✅ 正確：直接重建，無空白期
php artisan config:cache && php artisan route:cache
```

- 事故記錄：`optimize:clear` 包含 config + route + view cache 複合清除，清除後若有任何延遲就會導致 API 失敗（2026-04-24 修正）

### R7. Pi SSH public key 拒絕 → 根因是 home 目錄 775（group-writable）

```
症狀：Permission denied (publickey,password) — key 正確、格式正確，仍被拒
根因：/home/admin 權限 775 (admin:www-data)，SSH StrictModes 預設拒絕 group-writable home
修法：/etc/ssh/sshd_config 加入 StrictModes no（因為 www-data 需要寫入 home，無法改 755）
```

- **禁止**：看到 `Permission denied (publickey)` 就換 key — 先查 `ls -la /home/ | grep admin` 確認 home 權限
- **確認修復**：`sudo systemctl restart sshd` 後，GitHub Actions Deploy run 應無 `Permission denied`
- **Pi 環境特殊說明**：`/home/admin` 為 `admin:www-data 775`，是刻意設計讓 Apache 可寫；`StrictModes no` 是正確解法，不是暫時 workaround（2026-04-24）

### R8. Pi 部署禁止 `composer install --no-dev`（含 deploy.yml 與手動 incident deploy）

```bash
# ❌ 造成 "Class NunoMaduro\Collision not found" → health check 500
composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev

# ✅ 正確：Pi 已有 dev 套件，--no-dev 無法乾淨移除，保留 dev 套件不影響生產
composer install --no-interaction --prefer-dist --optimize-autoloader
```

- 原因：Pi 本機 vendor 有舊 dev 安裝，`--no-dev` 雖移除 Collision 的檔案，但 `php artisan optimize` bootstrap 時仍讀到舊 `packages.php` 中的 provider 登記，導致 class not found
- 結果：health check 失敗 → 自動 rollback 觸發 → 服務短暫中斷（2026-04-24 事故）
- 2026-04-30 再犯：手動部署 PR #222 時誤用 `composer install --no-dev`，Telegram health 監控與 Sentry 同時收到短暫 500；即使是手動 emergency deploy 也必須用不含 `--no-dev` 的 composer 指令

### R8b. Actions minutes 用完時的緊急手動「前端」部署（2026-06-27, in-app #174）

依 `OPERATIONS_RUNBOOK.md` §139：Actions minutes 用完且 deploy workflow 不可用時，**純前端**修復可走緊急手動前端部署。安全作法（本次實證 OK）：

- **不要在 Pi 做 git 操作**（Pi working tree 可能停在舊 feature branch 且有 runtime storage 改動；`git reset --hard` 會清掉 runtime 上傳的 avatar/附件）。
- 流程：本機 `npm run build`（綠＝CI 替代）→ `rsync dist_build` 到 Pi `/home/admin/frontend/dist_build` → Pi 跑既有 `node scripts/copy-to-backend.cjs`（內含 `verifyIndexHtmlReferencesAssets` 一致性 guard + OPcache flush），**只覆蓋 `backend/public` 前端 bundle**。
- 先備份現有 `backend/public/{index.html,version.json,assets}` 到 `backups/emergency/pre*_TS`（rollback 用）。
- 驗證：health ok、`version.json` 更新、`index.html` 引用的 `assets/*.js` 皆 200 `text/javascript`（非 `text/html`＝避免事故 D 白屏）、served chunk 含修正碼。
- 事後補：CHANGELOG + 本檔記錄例外，Actions 恢復後補 PR 回 main（否則下次 `git reset --hard origin/main` 會把熱修還原）。

**契約教訓**：後端新增錯誤碼/契約（如 #805 `overlapping_active_course` 409）時，**前端對應分支要一起加**；本案前端只認 `duplicate_active_course`，新碼落到原生 `alert()` → 使用者被叫去勾不存在的「強制建立」＝死路。GitHub #931。

**延伸（2026-07-22）**：generic「我知道，仍要新增課程」不可作為長期 bypass。正式課衝突須決策（加購／下一期續報／獨立＋原因／取消）；試聽文案須為「建立試聽」。`force=true` 必須帶 `force_reason` + actor／existing_contract_ids 審計（#1379 follow-up）。Course Continuity 才是最終關聯模型。
**延伸（2026-07-22）**：`overlapping_active_course` 是「續報重疊」守衛，**不可套用到 `class_type=trial`**（試聽＝旁聽正式課堂，見 `ScheduleGuardService` FR-002）。另：`SmartCalendar` 快速排課若未接 `@duplicate-course`，409 會被 `emit` 後靜默吞掉——所有掛 `UniversalClassScheduler` 的入口都必須有 force modal（學生管理／課程管理／行事曆三者對齊）。

### R10. 家長入口登入：必須同時讀 `parent_phone` 與 `Phone`

```
UI「家長手機」欄 → 儲存到 Student.parent_phone
登入驗證         → 原本只讀 Student.Phone → 永遠不符 → 401
```

- **禁止**：只用 `$s->Phone` 驗證家長身份
- **正確**：`resolveContactPhone()` 優先 `parent_phone`，空才 fallback `Phone`
- **LINE OA 綁定**（2026-06-28）：`LineWebhookController` 的「綁定 姓名 手機」也必須走同一邏輯（`StudentContactPhone`），不可只查 `Phone`
- 修復：PR #38，2026-04-24；LINE bind 對齊 PR #1037

### R10b. 多家長 LINE：通知 fan-out、偏好 per-binding、勿把 `Student.LineID` 當真相

- **DB**：`student_line_bindings` UNIQUE `(student_id, line_user_id)` → 同一學生可有多位 verified LINE 家長
- **禁止**：重要推播（學費等）對 bindings `->first()`；通知偏好 `where(student_id)->update` 一次改掉所有家長
- **正確**：推播遍歷該生 campus 內所有 verified bindings；偏好只改 session 的 `line_user_id` 對應 binding；canonical 是 SLB，綁定時不要覆寫 legacy `Student.LineID`
- 回歸：`MultiParentLineBindingConsistencyTest`
- **家長回饋（#6707）**：第一位收件人的 LINE 請求可能很慢。每位送出前各用短交易重查原回饋歸屬、同校有效綁定和偏好，交易結束後才送。測試用 `Http::fake` 記錄交易層數，並在第一位送出時更動下一位的綁定或評量歸屬。

### R9. deploy.yml `git pull` 改為 `git fetch + reset --hard`

```bash
# ❌ Pi 有本地 auto-commit（nightly tag、hourly sync），造成 divergent branches，git pull 卡住
git pull origin main

# ✅ 強制對齊 origin/main，忽略 Pi 本地 commit
git fetch origin main
git reset --hard origin/main
```

- Pi 上有 `nightly-backup.sh`、hourly auto-sync 等 cron 腳本會產生本地 commit；deploy 必須用 reset --hard 確保版本一致（2026-04-24）

---

## 黃線（⚠️ 違反 = CI 反覆失敗、浪費時間）

### Y1. 寫測試前先查 NOT NULL 欄位

```sql
SELECT COLUMN_NAME FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA='AllTrue' AND TABLE_NAME='<表名>'
  AND IS_NULLABLE='NO' AND EXTRA NOT LIKE '%auto_increment%'
  AND COLUMN_DEFAULT IS NULL;
```

- 常漏：`schedules` 的 **S.D.B.**（`student_id`, `day_of_week`, `branch_id`）
- `Campus` 有 10+ 個 NOT NULL 欄位，用 `firstOrCreate` 別 raw insert

### Y2. 測試用 `now()` + `addHours(N)` 跨午夜 → CI 22:00+ TWN 之後失敗

```php
// ❌ 危險：now() + 2h 在 22:01 TWN = 00:01 次日，EndTime "00:01" < "22:01" → session 窗口失敗
$endTime = now()->addHours(2)->format('H:i:s');

// ✅ 正確：setUp() 固定 10:00 AM，EndTime 永遠落在中午
Carbon::setTestNow(Carbon::today()->setTime(10, 0)); // in setUp()
// tearDown() 記得 Carbon::setTestNow()
```

- 同理：`start_time='23:00'` + `duration_minutes=30` → EndTime=23:30；CI 在 23:31 跑 → 計數差一

### Y2b. 測試用 `addDays(1)` 跨週 → 週日執行時次日落入下週，`weeklyScheduled` 少一

```php
// ❌ 危險：today=週日，addDays(1)=週一 → Carbon::now()->endOfWeek() 是週日 → 下週 session 不計入
ClassSession::create([..., 'SessionDate' => $today->copy()->addDays(1)->toDateString(), 'Status' => 'scheduled']);
$this->assertGreaterThanOrEqual(2, $weeklyScheduled); // CI 週日跑 → 1 < 2 → FAIL

// ✅ 正確：兩個 session 都在 today（永遠在當週），future session 用 23:00 符合 Y2 規則
ClassSession::create([..., 'SessionDate' => $today->toDateString(), 'StartTime' => '08:00', 'Status' => 'attended']);
ClassSession::create([..., 'SessionDate' => $today->toDateString(), 'StartTime' => '23:00', 'Status' => 'scheduled']);
```

**強制規則**：測試中需要「當週 N 筆」時，所有 session 日期用 `$today` 或 `Carbon::now()->startOfWeek()->addDays(X)` + 確認 `addDays(X)` 不超出週末（X ≤ 6）。

### Y3. PhpSpreadsheet sheet 名稱不能為空

- 動態 sheet name 必須 guard 空字串，fallback 到 `"Sheet"` 或 `"老師{$id}"`

### Y4. 前端改了必須 build 才生效

- `npm run deploy` 只能在 **main branch + PR merged 後** 執行

### Y5. DB::table() raw queries 不受 Eloquent global scope 保護

```php
// ❌ campus 過濾漏掉 → 跨分校資料洩漏
// ✅ 使用 resolveEffectiveCampusIds() 統一驗證，空 auth_campus_ids 非 super_admin → 403
```

### Y6. 多 agent／多 session 並行 → 用 git worktree 隔離，勿在 forbidden dirty tree `/home/jerry/alltrue`（或解析到該路徑的 `~/alltrue`）共改

- 本專案常多個 AI agent 並行（#692／#699／maturity／ops…）。**共用同一個 forbidden/dirty working tree（歷史上常是 `~/alltrue` → `/home/jerry/alltrue`）會 race**：別的 agent 一 `git checkout`／切分支，就把你**尚未 commit 的改動還原成 HEAD**。症狀：`git status` 顯示乾淨、但你的編輯不見了；branch ref 在不同 commit 間跳動。
- ✅ 正確：每個任務在**獨立 worktree** 做（已有 `alltrue-maturity-docs`、`alltrue-ops-split` 範例）：

```bash
git worktree add /tmp/<task> origin/main -b <type>/<slug>
cd /tmp/<task>   # 在此改 / commit / push / 開 PR，不受主 working tree checkout 影響
# 完成後：git worktree remove /tmp/<task> --force
```

- `gh pr create` 要從 worktree 內跑，或加 `--head <branch>`，否則會誤用主 working tree 當前分支（曾誤抓到並行 agent 的 `feat/699`）。
- 教訓來源：2026-06-06 docs 治理在主 working tree 改，被並行 #692 agent 反覆沖掉、重做兩次後改用 worktree 才完成。

---

# 🔁 復發家族（Recurring Defect Families）— 高復發檢討

> **為什麼一再復發？**（2026-06-06 批次檢討，8 件回報中 7 件有前例）
> 過去多是**點修**：只改觸發那一個畫面/那一筆資料，沒有把「狀態變更後其衍生資料要對齊」這條**不變式**補成回歸測試。
> 下次改下列模組，**先認領家族 → 對照不變式 → 補該家族的回歸測試**，不要只修單一 symptom。
> 追蹤 Epic：見 GitHub `[Epic] 復發家族根治`。各家族成員 issue 與 production 佐證寫在該 Epic。

Intake consolidation regression (2026-10-17): the oldest trusted SourceRef issue may be a deliberately closed duplicate. Resolve explicit trusted same-repo canonical metadata and verify target SourceRef before reopening; do not substitute open-state preference or arbitrary redirect URLs. Behavioral shell tests cover trust, exact numeric IDs, one-hop validation, lookup failure and concurrent creation (`scripts/ci/bug-auto-intake-canonical.test.mjs`).

| 家族 | 共同根因（不變式被違反） | 前例 | 必補回歸測試守門 |
|------|--------------------------|------|------------------|
| **F1 狀態收尾缺口** | 主檔狀態變更（`Stop=1` / 老師 `suspended` / 月結結算）後，**未對齊未來 `ClassSession.scheduled` / `schedules` / 老師名額**，殘留堂次續顯示；**反面**：堂數制仍有 `RemainingSessions` 時不得把請假順延尾堂當幽靈取消 | #151、#427、#99、**#1839**、行290、§R32、§R59、**§R109** | 停用/結算課程或老師後，未來 scheduled 堂次不得再出現在行事曆/名額；已上堂次須保留；**count + RemainingSessions>0 禁止 settled/completed 除非 `forfeit_remaining`** |
| **F2 月結續期語意** | 續期未依**當期實際堂數**重算金額/堂次；收據未綁 `billing_period` | #149、§R22、§R26、#554、#594 | 續期＝新一期+結算舊期；收據金額=當期堂數×費率、含結算月 |
| **F3 排課堂次生成** | 建課後未依 `week/time` 契約**推算/補齊完整未來堂次**（只生成片段） | #148、#497、#539、#424、§R22、§R23、§R64（週日 slot 全滅→0 元月結） | 建課後即依契約生成完整未來 ClassSession；預排日不得反白/dead-end；weekday 比對先 `isoWeekday()` 正規化 |
| **F25 先查是否已修**（2026-10-07） | in-app #345「已結算月結課仍顯示月結」：差點為已在 #3320（9/29）修好的行為再改一次，還會撞上 #3731 刻意保留歷史徽章的設計 | `StudentsListSettledMonthlyChips.test.js`（pre-#3320 程式輸出「生物 月結」→ 失敗；現行輸出「歷史 · 已結算」→ 通過） | 修 bug 前先用回歸測試跑「回報當時」與「現行」兩版：現行已過＝只補測試＋Phase-C，不寫新程式。in-app #545：舊12欄表格已修，不代表展開週明細可讀；整頁未超寬仍可能在卡片內裁字，月對帳表等寬摘要欄也會裁金額尾數；既有 layout guard 要展開明細、涵蓋三字級，並量每格數字與實際文字片段邊界 |
| **F24 提到就算擁有**（2026-10-07） | Phase-C 的 close-issue 與 reconcile 把 issue 內文／留言中**任何** `alltrue:bug_report:N` 都當成「這張 issue 也追蹤 N」；交叉引用（Related earlier SourceRef、Cross-SourceRef）讓已解決的回報 issue 永遠被「還有未解決的 in-app」擋住不關 | #3084 #3148 #3204 #3227 #3228 #3229（in-app 已 resolved、issue 仍開） | 擁有＝標題 `in-app #N` 或「行首」`SourceRef: alltrue:bug_report:N`；兩處共用同一規則，`test_inapp_issue_reconcile.py` 與 `bug-writeback-workflow.test.mjs` 守住 |
| **F20 只有綁定、沒有解除**（2026-10-07） | 學生／老師 RFID 欄位唯讀、只有「綁定／重新綁定」，沒有解除；`bindCard` 的 422 還寫「請先解除原有綁定」但沒有入口 → 遺失或換人的卡無法釋出 | in-app #381 | 學生 `DELETE students/{id}/bind-card`（共用 `denyOutsideCampus`）＋老師分校卡「解除綁定」（存檔寫 NULL）；`RfidUniqueConstraintTest` 守解除後可再綁給別人、跨校 403，`SecurityHardeningTest` 守老師卡清除。新增任何「綁定」功能要同時給「解除」 |
| **F4 共用堂數（一對三）** | `Charge` 未計算（=0）；**購買堂數 vs 實體 ClassSession 數**呈現混淆；把方案池總堂數當成員課程應物化列數 → 假「不一致」警告；堂數制 projected chip 誤呼叫 ensure-projected；把方案池剩餘數當成員可排能力；夜間向前生成讀成員自己的 `RemainingSessions` 而非方案池未排堂數（in-app #530：成員計數歸零就停排） | #147、#553、#430、#448、#440、§R21、§R24、#1465、#5151；架構後續見 **ADR-006**（Commitment→materialize→pool coverage；非餘額猜堂） | 池／成員排課／已用分欄；package under→info 且**成員課程 UI 不顯示方案池剩餘**；無 allocation aggregate 前不推導尚可排／未排 N；count projected 不呼叫 ensure-projected；物化 affordance 僅 `ScheduleMode=date` |
| **F5 行事曆合併** | week 檢視 merge/去重/過濾**排除有效堂次**（含歷史已上） | #152、§R47、§R49、§R50、行544、§G-007 | 唯一走 `calendarOccurrenceMerge.js`；`npm run test:calendar`；歷史已上堂次仍顯示 |
| **F7 繳費金額/狀態雙真相** | `Charge` 與 `Rate×數量` 的差額、`StudentClass.Paid` 與 Invoice/Payment 各有兩套真相；點修單邊會「改了又跳回」 | #112、#425、#509、#798、#799、§G-009 | Charge 差額必須可追溯到 `session_charge` 調整；有效收款紀錄存在時課程不得被改為未繳費（解鈴走帳單作廢），任何降級路徑都要明確回饋不得靜默 |
| **F8 佔位／容量多來源**（2026-10-02） | 老師時段容量從週模板、`ClassSession`、`schedules`、跨校列各算各的；容量表 `capacityForClassType` 複製 3 份；**堂數已用完但 `Stop=0` 的課仍佔週模板位** | in-app #373/#372、#338、#347、#363、#253、§R72、§R114、§R116 | 佔位一律經同一個「誰佔位」判斷；三個入口（ScheduleGuard／Substitute／ExceptionWorkflow）同 fixture 必須算出同人數；用完堂數的課不佔位（`ScheduleGuardrailsTest::test_used_up_count_course_does_not_hold_recurring_seat`） |
| **F9 事件沒人接（靜默死按鈕）**（2026-10-02） | 子元件 `emit('navigate'…)`，父層掛載時沒有 `@navigate`；Vite build 與 `no-undef` lint 都抓不到 | in-app #371（#3326 引入）、#260、#263、#323 | `scripts/ci/check-unhandled-emits.mjs`（navigate/close/saved 等結果事件必須有 listener）；新元件不得加入 baseline |
| **F10 回報缺線索**（2026-10-02） | in-app 回報只有截圖／自由文字，沒有路由參數、最後失敗的 API、版本號 → 每筆都要寫專用正式站 probe | in-app #369、#333、#338、#363、§R51、§R53 | 回報自動附 recent failed requests（含 `X-Request-Id`）、`build_sha`、路由參數；`client_info` 先刪欄位再序列化，不可截斷成壞 JSON |
| **F11 回報流程沒有出口**（2026-10-03） | 「等回報者」「已修待確認」沒有時鐘；回報者留言不會重開 → open 32 筆中 26 筆卡在等人，resolved 108 筆只有 3 筆能結（dry-run 37092145562） | in-app 340–369 多筆、§R51、§R53、`docs/plans/INAPP_ROOTCAUSE_V2_20261003.md` | 每個等人狀態都有天數出口（沿用 `bugs:close-stale-resolved` 逐筆 review）；`closed_by_timeout` 單子回報者留言 → 自動回 `triaged`；Phase-C 回覆一律附「請重新測試」 |
| **F12 建議沒有出口**（2026-10-03） | 新功能／改善建議走 bug 狀態機：沒有修好→部署可等，也沒有提問可計時 → 永遠 `triaged`（#290 自 9/13） | in-app #290、#299、#322、#357、#360、`docs/plans/INAPP_ROOTCAUSE_V3_20261003.md` | 分診完用 `BugReportService::closeAsLogged`（Phase-A `close_as_logged`）結案，GitHub issue 是產品清單；回報者留言自動重開；上線後 `bug-followup-comment`（`expected_status=closed` + 部署 SHA／run）通知並寫 production evidence |
| **F13 同一件事重複回報**（2026-10-03） | 回報視窗看不到自己在同頁已送、還在處理的回報 → 同一件事送 4 次（#359/#363/#364/#365），回覆與分診都做 4 次 | in-app #359–#365、#340–#357 | 回報視窗列出自己同頁未結案回報（`GET /bugs/open-on-page`），可直接補充；不擋送出 |
| **F14 issue 與 in-app 不會一起結束**（2026-10-04） | 上線（Phase-C）只回寫 in-app；PR 多寫 `Refs` 不寫 `Closes` → issue 永遠開著。10-04 盤點：54 張 issue 對應的 in-app 已 resolved／closed 但還開著，backlog 淹掉真的工作 | open 160 張中 54 張、`docs/plans/INAPP_ROOTCAUSE_V3_20261003.md` 後續 | Phase-C 成功後由獨立 `issues: write` job 關 issue（epic 除外）；`bug-queue-dump` 每次附 `scripts/inapp-issue-reconcile.py` 不一致報表 |
| **F15 用提問代替調查**（2026-10-04） | 分診回覆列一串問題（按了哪個鈕、畫面寫什麼、哪一堂），回報者不會回 → 單子卡 14 天後被時鐘關掉，問題沒修。根因：回報沒帶「按過什麼、看到什麼」，而且 detail dump 根本沒匯出 `client_info` | in-app #340–#345、#354–#357 等 25 筆等回報者 | 回報自動附最近 15 個按鈕標籤與 5 則錯誤／警告 toast（Sentry breadcrumbs 做法；不記 alert／confirm，登出／切分校清除）；只在後台分診卡顯示（repo 公開，不把 `client_info` 放進 Actions log／artifact）；SOP A5b「先查、不問」 |
| **F16 角色判斷各頁各寫一份**（2026-10-06） | 每個頁面各自重拼「誰是主任」的角色字串清單（`role === 'director' \|\| …`）；題庫／評量／`canWaive` 漏列 `admin` → admin 帳號在這幾頁被當成非主任，功能缺失，其他頁卻正常 | #3554、`frontend/src/lib/roleCapabilities.js` | 唯一權威 `isDirectorRole`（`roleCapabilities.js`）；新頁面／新判斷一律 import，**禁止在頁面內 inline 比對角色字串**；`roleCapabilities.test.js` 角色×能力矩陣（含 `admin`）revert 即 fail |
| **F18 每個端點各自手抄分校檢查**（2026-10-07） | `StudentController` 7 個學生端點各自複製「學生是否在我的分校」的 if；`bindCard` 漏抄 → 主任可把卡號寫到別分校學生（跨校寫入）。手抄版還用 `!empty($campusIds) &&`，空清單＝全放行 | in-app #381 調查時發現（bindCard） | 單一 `denyOutsideCampus()`（super_admin 放行，其他人空清單＝無分校，fail closed），7 個端點全改用；`RfidUniqueConstraintTest` 守跨校 bind 403、show／line-bindings 共用同一閘 |
| **F21 對外訊息先送、狀態後寫，失敗重試就重複發**（2026-10-07） | Phase-C writer 先 `addComment` 公開回覆、再逐步改狀態／寫證據，只有 reuse-notice 項目包交易；中途失敗時回覆已發出、狀態沒變，重跑再發一次同樣訊息 | #3742（審查發現） | 每筆結案一個鎖列交易（回覆＋轉態＋證據一起 commit／rollback），且同內容公開回覆已存在就不再發；`bug-writeback-workflow.test.mjs` 守單一交易、每個出口關交易、重複回覆偵測。對外通知一律「冪等鍵＋與狀態同交易」 |
| **F19 批次操作只有「全選後逐一取消」**（2026-10-07） | 年級升級預覽預設全選、只能一筆一筆取消；新學年只想升其中一批時，容易把已準備好新學年資料的學生一起升級 | in-app #360 | 「只升級這些年級」年級篩選（`excludeOutsideGrades`，不選＝全部、只動可執行列）；`gradePromotionUi.test.js` 守篩選語意與 modal 接線。之後新增批次動作先給「依條件選取」再確認 |
| **F17 新回報沒人收件就堆積**（2026-10-07） | 分診（開 issue + Phase-A 回覆 + `triaged`）只能人工 `workflow_dispatch`，沒人跑就一直是 `new`；回報者看不到任何回應，issue 也不存在，後續修好也無處掛 | in-app #376–#382 等多筆 `new` 未收件 | `bug-auto-intake.yml` 每小時為 `new` 建／重用 IDs-only issue（SourceRef 去重）並寫內部收件記錄；安全標記回報保留中性公開回覆；**狀態維持 `new`**（收件不等於分診，否則 SLA 違約被藏起來）；`BugAutoIntakeCommandTest` 守 candidates 只列未確認的 `new`、不含自由文字、ack 冪等、不寫 status log |
| **F23 免費只認輔導課**（2026-10-07） | 付款回報閘門與學費提醒只用 `ClassType=tutoring` 判斷「不用繳」；金額 0 的試聽課在 resolver 已是 `free`，但仍可建立付款回報、可能出現在學費提醒 | in-app #361（#3203） | 付款閘門與 `/alerts/tuition` 改看 resolver 的 `free`（輔導課＋0 元課一起）；`StudentClassTutoringPaymentPolicyTest::test_zero_fee_trial_has_no_payment_obligation`。「是否要收錢」一律問 resolver，不另寫班型判斷 |
| **F22 合併 ≠ 寫入**（2026-10-07） | Phase-C 白名單 PR 合併只新增 ID；寫入 workflow 只看 `workflow_dispatch` 或 request 檔，不看白名單變更 → 當天 10 筆已合併的結案全部仍是 `triaged`，回報者沒收到回覆 | in-app 319/327/334/338/343/347/359/363/364/365 | `bug-phase-c-autodispatch.yml`：白名單在 main 變更 → 只對新增 ID 逐筆 dispatch、等完成、核對 writer 回報 resolved，失敗即停；`bug-writeback-workflow.test.mjs` 實跑 before/after 差異。**每次回報「完成」必附 in-app DB 狀態查核** |
| **F27 列印篩選把「正常堂」當成要勾的狀態**（2026-10-08） | 行事曆列印的狀態勾選只有 請假／補課／代課／調課／已取消；篩選規則是「沒全勾就只留有勾到的異動標記」，所以取消任一個勾，沒有任何異動標記的一般堂（含已點名）整排消失。另外列印直接用行事曆課程的 `subject`（只剩英文代碼 `Math`，`subject_name` 在 `mapCalendarCourse` 被丟掉），並多印了分校 | in-app #385 | `filterPrintRows`：勾選只管有異動標記的列，一般列永遠保留；科目走 `getStudentCourseSubjectDisplayLabel`（代碼→中文）；移除分校欄。`calendarPrint.test.js`（取消勾選仍留已點名、`Math`→數學、不含 campusLabel）。同類：行事曆其他畫面若直接顯示 `course.subject` 都要過同一個中文標籤函式 |
| **F28 彙總數字沒有逐筆明細**（2026-10-08） | 科目數統計把同一位老師、同一天、同一科目的堂數合成一列，只顯示加總；同一時段有兩位一對三學生時顯示 2.00，老師看日曆只看到一位，以為算多了；另一位主任也直接問「每個數字是哪幾堂加起來的」 | in-app #387、#389（#3802） | `SubjectUnitsTimelineService` 每列附 `lessons`（時間、學生、班型、小時、加權），頁面「看是哪幾堂」展開；只加顯示，不改任何計算。`FinanceSubjectUnitsTimelineTest`（兩位學生同時段＝兩行，各行加權相加＝列的核薪科目數）。同類：任何「老師×日期×科目」類彙總畫面，新增彙總欄位時一併給可展開的逐筆來源 |
| **F26 超級管理員沒有分校列就被擋（403）**（2026-10-08） | 超級管理員帳號沒有 `UserCampus` 列；`GradePromotionController` 預覽／確認自己比對 `auth_campus_ids`、沒有 `super_admin` 例外，所以按「年級升級」只看到 Forbidden（校區頁其他功能都有例外） | in-app #386 | 兩個端點補 `super_admin` 放行（與 `RequireRole`、`StudentController` 一致）；`GradePromotionApiTest::test_super_admin_without_campus_rows_can_preview_and_confirm`＋`test_director_still_blocked_from_other_campus`。同類檢查：其他 `in_array(...auth_campus_ids)` 檢查（Admission／Attendance／LearningRecord／AccountingController 等）都已先放行 super_admin，只有這支漏。新增分校檢查時一律先看 `auth_role === 'super_admin'` |
| **F6 輸入邊界 collation／長度** | utf8mb3 文字欄遇 **4-byte 字元（emoji）** → `like` collation 1267 crash；**寫入**同根因 → `Incorrect string value` 1366（`StudentClass.Memo`）；另 **VARCHAR(512) 溢位** → SQLSTATE 22001 Data too long（貼繳費說明）；一般 collation 的 `=` 忽略大小寫／重音，會把後續人工修改誤當未改 | #657、**#1378**、**#1732**、#5104 | 搜尋：先濾 4-byte；**寫入**：canonical 修 charset→utf8mb4（禁默默刪 emoji）；過渡期回 422 `memo_charset_incompatible` 且 transaction 回滾；超長備註須 422 `memo_too_long`，禁止 500；復原的「仍是原值」條件用參數綁定的精確比較，`SchoolMergeApiTest::test_undo_preserves_exact_manual_school_spelling` 以真實 HTTP＋exact PHP string 守學生／段考的大小寫及重音修改 |
| **F29 「已上課」有多個寫入口，沒走同一條核准管線**（2026-11-05） | 新增課程勾「已上過」、系統判定補登、加課自動核准，各自寫「已核准評量＋扣堂」，卻沒有寫出席（sign-in）；兼職薪資與出缺勤只讀出席 → 已上、已扣堂，卻沒有薪資 | in-app #460、#502、#504 | 三個入口都改走 `ApprovalSessionSyncService::syncOnApprove`（和核准評量同一條）；「待補點名」（`ClassSession::scopeEndedUnmarked`）與兼職薪資「沒點名」用同一組狀態（含 completed / attended），補登即補出席；`EnrollmentConfirmedAttendancePayrollTest` 斷言一筆出席、一次扣堂、兼職薪資算得到；新增「直接建已核准評量」的入口必須走同一個函式。行事曆改「已上／遲到」（#4931）也走同一個 `ApprovalSessionSyncService::payableSignIn`：已有出席就沿用那一筆（缺席不再被核准多加一筆到班），沒有才新增，每堂只有一筆可計薪出席 |
| **F30 「今天」用了 UTC 日期，台北早上 8 點前變成昨天**（2026-11-06） | 前端用 `new Date().toISOString().slice(0, 10)` 當「今天」：`toISOString` 是 UTC，台北 00:00–08:00 回傳昨天；收款日預設、帳單逾期判斷、請假／調課／代課預設日、點名日期都可能差一天（21 個前端檔） | #4991（OSS 正確性 rollout，§1 S2） | 一個 `ymdInTaipei(date = new Date())`（`lib/sessionDates.js`，`Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Taipei' })`）取代所有「今天／現在加減天數」；ESLint `no-restricted-syntax` 禁止 `toISOString().slice(0, 10)` 與 `.split('T')`，確實是格式化 UTC 日期或正午錨定日曆走訪的地方才用 eslint-disable 並寫理由；`TodayTaipei4991.test.js` 用假時鐘 `2026-11-06T23:30:00Z`（台北 11-07）斷言收款日與請假日。新增任何「今天」預設值一律呼叫 `ymdInTaipei()` |
| **F31 共用驗收防護改了，只在上線後跑的 spec 沒跟著改**（2026-11-11） | `readOnlyAppGuard` 新增阻擋 `GET /class-sessions`、`/class-sessions/projection`（單日視窗會讓伺服器建立 `ClassSession`），但 `calendar-course-consistency.spec.js` 只在上線後用正式站主任 session 跑，PR CI 一律 skip：每次合併後驗收都紅，且行事曆檢查其實在看一個沒收到資料的畫面（空畫面永遠通過） | #5147、#5175 | 改共用 e2e fixture 前先 `grep` 所有 import 它的 spec，逐一確認被擋的請求由誰回應；需要資料的檢查必須有「畫面真的收到資料」的正向斷言（`calendar_day_sessions`）；`classSessionReadResponder.test.js`、`class-session-read-responder.spec.js` 鎖住「瀏覽器的讀取不送出、其餘仍被擋」；`ClassSessionsMultiDayReadDoesNotMaterializeTest` 鎖住多日讀取不寫入；PR 階段跑這支 spec 的缺口見 #5178 |
| **F32 畫面彼此不一致（screens disagree）：未知被當成歷史**（2026-11-13） | 課程查找把「有剩堂、有未來課」的課程列在歷史課程；伺服器判定正確，備用清單的列缺分類欄位時會落到「已結束」預設值（`closedReason` 的非堂數分支） | in-app #540、#5231、#4991 | unknown is not history：缺資料的列留在進行中並標「分類資料不足」；歷史列要寫出原因；課程查找的回報帶分類輸入（`pageSnapshot`：清單來源、歷史列 id／原因／狀態／堂數）；`courseListSnapshot.test.js` 鎖住；#559：顯示排序不可反過來切碎同一學生的歷史入口；合併顯示時保留 server 分類、需留意摘要與原操作，勿把 `settled_pending` 或未知列搬成歷史。 |

**通用防再犯規則（跨家族）：**
1. 任何「**狀態變更**」（停用、結束、結算、續期、調課）寫主檔時，必須在**同一交易內**決定其衍生 `ClassSession`/`schedules`/名額/金額如何對齊，並寫測試覆蓋「變更後衍生資料正確」。
2. 任何「**列表/行事曆/收據**」呈現課程資料時，先確認資料來源是否涵蓋 **歷史/停用/未來/月結推算** 四種狀態，缺一即為潛在 F1/F2/F5 復發。
3. 修任一家族成員，PR 必須引用本節家族代號（F1～F16）並附「**revert 後會 fail**」的回歸測試；否則視為點修，會再復發。
4. DB 文字欄若為 `utf8mb3`：查詢 `like` **先濾**非 BMP（F6 搜尋）；**寫入**路徑則必須升級欄位 charset 至 utf8mb4（#1378），禁止永久靜默刪 emoji。
5. **一件事只能有一個算法（2026-10-02 根因盤點）**：約 230 張 in-app issue 中，帳務（F7，~45）、佔位（F8，~35）、生命週期（F1，~30）、剩餘堂數（F4，~35）的共同根是「同一個業務值在多處各算一次」。新增或修改這類值時，先找既有權威（例：佔位→`ScheduleGuardService` 的共用判斷、行事曆→`calendarOccurrenceMerge.js`、應繳→`BillingPayableResolver`），**改權威、讓畫面去讀**，不得在 controller／頁面另寫一份；找不到權威就在 PR「防再犯」欄寫明並開 tech-debt。

**延伸（2026-07-22 / #1378）**：production `StudentClass.Memo` 為 utf8mb3 時，備註含 📅 會讓建課 transaction 整筆失敗。CI DB 預設 utf8mb4 → 測不到。修法：migration `2026_07_22_130000_convert_student_class_free_text_to_utf8mb4` + `StudentClassMemoUtf8mb4Test`；Founder GO → [`docs/runbooks/1378-memo-utf8mb4-execution-package.md`](runbooks/1378-memo-utf8mb4-execution-package.md)。

**延伸（2026-08-17 / #1732）**：VARCHAR(512) 備註被貼上整封繳費說明 → `StudentClassController::update` 無長度驗證、直接 500。修法：Memo→TEXT + `MEMO_MAX_LENGTH` 422；見 §R111。

**度量與工具（業界對齊，2026-06-06）：**
- **復發率＝主指標**：同根因 6 個月內再現的比例（業界 postmortem 通用 KPI）。本節家族成員再現即計入；目標逐季下降。
- **修 bug 前流程**：見本檔 §復發家族（先查 closed issues + 認領家族 + MemPalace + Sentry regression）。
- **Sentry**：crash 類請用 Sentry「Resolve」——resolved 後再現會**自動標 regression** 並通知；issue 連回對應 GitHub issue 保留脈絡（this failed before, see #N）。
- **本節即本專案的 known-issues registry**（OSS 無獨立工具）；新家族成員修完務必回寫本節，讓下一個 AI 不重學。

---

### R11. 家長入口評量科目名稱：LearningRecord.Subject 必須過 mapSubjectLabel
- 歷史資料中 `LearningRecord.Subject` 可能存 `English` / `英文課` 等非標準值
- **禁止**直接回傳 `$rec->Subject` 原始值給前端
- 修法：優先用 `resolveSubjectName(StudentClass)` 課程名稱（非 '課程' 時）；課程無科目時用 `mapSubjectLabel` 轉換；最後才用原始值
- `mapSubjectLabel` 需同時涵蓋英文 key (`English`) 和中文別名 (`英文課`)（PR #39，2026-04-24）

---

### R12. 出勤頁「已記錄出缺勤紀錄」只顯示今天 — 管理員無法查昨天是否已點名

- `fetchRecords` 寫死 `date: localTodayYmd()`，查不到過去日期
- 「待補點名」只顯示**尚未點名**的堂次；已點名的只能去行事曆看綠勾才知道
- **修法**：加 `recordsDate` ref + 日期選擇器，讓管理員可查詢指定日期的出勤紀錄（2026-04-24，fix/makeup-attendance-flow）
- **防再犯**：凡是「出勤確認」類 UI 新增任何日期查詢，都必須支援指定日期，不可寫死今天

---

### R13. ScheduleController::store 補課 schedule 不建立 ClassSession

- `POST /api/v1/schedules`（status=rescheduled 或 type=extra）只寫 `schedules`，不建 `ClassSession`
- 出勤（`GET /api/v1/class-sessions`）、評量（LearningRecordsPage）、待補點名 — 三處全部依賴 ClassSession，補課日完全不可見
- **修法**：`ScheduleController::store` 在建立補課 schedule 後加 `ClassSession::firstOrCreate`（冪等）（2026-04-24）
- **防再犯**：任何新增「補課/調課目標日期」的 API 都必須同步建立 ClassSession，不可只寫 schedules

---

### R14. submitQuickAttend 缺 StudentID + 日期寫死 today

- `AttendancePage.vue` 的老師「補建並點名」送出的 body 沒有 `StudentID`，後端驗證必填 → 422 靜默失敗
- `SessionDate` 寫死 `localTodayYmd()`，老師無法補登昨天的補課堂次
- **修法**：從 teacherCourses 補上 StudentID；加日期選擇器（最多回溯 14 天）（2026-04-24）
- **防再犯**：任何呼叫 `POST /api/v1/attendance` 的地方，都必須帶 StudentID；任何老師補登入口都必須支援選日期

---

### R15. 出勤頁「出缺勤紀錄」預設只顯示今天，管理員看不到歷史已到班紀錄

- `fetchRecords` 固定傳 `date: 今天`；`AttendanceController::index` 只支援單日 `date` 參數 → 管理員需一天一天手動切換才能看過去紀錄
- **修法**：後端加 `start_date`/`end_date` 區間參數，無參數預設最近 7 天；前端管理員加「最近 7 天 / 今天」快捷切換（2026-04-24，`fix/attendance-range-view`）
- **防再犯**：任何「列表型」API（attendance、class-sessions 等）若依賴日期篩選，必須支援區間查詢並設合理預設窗口（≤ 14 天），不得預設只回今天

### R16. ⛔ `<script setup>` 中 `const` 初始化時呼叫尚未宣告的 `const` → TDZ 整頁空白（P0）

- `quickForm = ref({ date: localTodayYmd() })` 在 line 1473，但 `localTodayYmd` const arrow 在 line 1620 → JavaScript TDZ → `ReferenceError: Cannot access 'Xt' before initialization`（minified）→ Vue `setup()` 中止 → 整頁空白（P0 regression，PR #41 引入）
- **根本原因**：`const`/`let` 宣告在其 binding 初始化前無法存取（Temporal Dead Zone），`function` 宣告才有 hoisting；minifier 只改名字，不改執行順序，TDZ 問題在 production 同樣觸發
- **修法**：將 `localTodayYmd` 宣告移到首次使用之前（2026-04-24，`hotfix/attendance-tdz-blank-page`，PR #45）
- **防再犯**：
  1. 在 `<script setup>` 中，任何工具函式（helper function）如果在 **`ref()`/`reactive()`/`computed()` 初始化時**被直接呼叫，必須確保該函式在呼叫點**之前**宣告
  2. 宣告順序優先：工具函式（`localTodayYmd` 類）→ 時間無關的常數（`quickMinDate` 類）→ 用到工具函式的 reactive state（`quickForm`、`recordsDate` 類）
  3. 如需 hoisting 特性，改用 `function` declaration 而非 `const` arrow function

---

### R17. 家長/學生資料 API：先檢查 ownership，再檢查狀態

- 家長端若先回 `pending/approved/voided` 狀態錯誤，再檢查 `StudentID` 歸屬，攻擊者可用猜測 ID 從 `403/409` 差異推測別人評量狀態。
- **正確順序**：解析 session → 找 record context → `StudentID === session.StudentID` → 才判斷 `Status/VoidedAt`。
- **家長回饋併發（#6707）**  同一登入可能先被排隊。測試要用不同登入同時讀寫改掛過的同一堂課。驗權後先按學生及分校鎖定同一列，再以相同鎖型核對當前及原始合約，避免兩次聯表查詢反向取鎖。
- **家長回饋與轉堂（#6707）**：`reassign-contract` 寫入 `class_session_reassignments`，`transfer-sessions` 由 `ClassSessionObserver` 寫入 `schedule_audit_logs`。回歸須涵蓋改掛後轉堂、建立留言、再轉堂，用同堂同校的前後合約核對留言當時的歸屬，不能只比最後一次改掛或同生同科。
- **測試必補**：同一個外部 token 對「別人的 pending record」也必須回 `403`，不可回 `409`。（PR #51，2026-04-25）

---

### R18. GitHub Actions SSH Secrets 三組值必須同步維護，且格式嚴格

**事故日期**：2026-04-26（今天，由前一個 session 的 debug 操作造成）

**根本錯誤**：
1. `PI_USER` 被設成 `admin@pi.lifenet.com.tw`（完整連線字串）而非 `admin`（純帳號）→ sshd 收到 username=`admin@admin`，Invalid user
2. `PI_SSH_KEY` 被換成新生成的 private key，但對應 public key 未加入 Pi `authorized_keys` → Permission denied

**診斷關鍵**：`sudo journalctl -u ssh` 的 `Invalid user admin@admin` 比 SSH verbose log 更快指出真正問題。

**強制規則**：
- `PI_USER` / `PI_SSH_USER`：只能存**純帳號**（`admin`），不可含 `@hostname`
- `PI_HOST` / `PI_SSH_HOST`：只能存**純主機名**（`pi.lifenet.com.tw`），不可含 `user@`
- `PI_SSH_KEY`：換 key 前必須同步在 Pi `~/.ssh/authorized_keys` 加入對應公鑰，並先以 pi-health.yml 驗證連線再換
- 原始 deploy key pair 放在 Pi `~/.ssh/rpi_actions_deploy`（私）/ `rpi_actions_deploy.pub`（公），公鑰指紋 `SHA256:B/tQBH...95g`，永遠保留在 authorized_keys 第一行

**修復 SOP**（SSH deploy 失敗時）：
1. `sudo journalctl -u ssh` 看 sshd 實際收到的 username → 若含 `@` 就是 Secret 格式錯
2. 看 CI log `debug1: Offering public key` 的指紋 → 對照 Pi `authorized_keys` 的公鑰指紋
3. 用 `rpi_actions_deploy` 私鑰重設 `PI_SSH_KEY`，確認 `PI_USER`/`PI_HOST` 純格式

---

### R19. 家長回饋 mark-read 不可更新 `updated_at`

- `learning_record_feedbacks.updated_at` 代表家長最後送出/修改回饋的時間，未讀判斷用 `last_read_by_*_at < updated_at`。
- 若 staff mark-read 用 Eloquent `save()`，會同步更新 `updated_at`，造成「讀完刷新又變未讀」。
- **強制規則**：mark-read 只能更新 `last_read_by_teacher_at` / `last_read_by_director_at`，不可碰 `updated_at`；測試必斷言 `updated_at` 不變。
- **雙向回覆延伸（2026-05-31）**：`learning_record_feedback_replies` 上線後，未讀語意分三條，勿混淆：
  - 員工回覆（teacher/director）：**只**標記該角色 `last_read_by_*_at`，**不可** touch `updated_at`（否則另一員工角色會被假未讀）。
  - 家長追問（author_role=parent）：**必須** touch `updated_at`（重新觸發員工未讀，沿用 `me/unread-feedback-count`）。
  - 家長端「有新回覆」紅點：用「員工回覆 `created_at` > `last_read_by_parent_at`」判定，**不可**沿用 `updated_at`（因員工回覆刻意不 touch `updated_at`）。`parentShow` 須先組回應再標記家長已讀。

---

### R20. 課程結案不可只改 `StudentClass.Stop`

- 歷史課程狀態（`Stop=1` / `closed_reason`）若只改主檔，未來 `ClassSession.Status='scheduled'` 會殘留，老師/主任仍可能看到待上或待填項目。
- **快速診斷**：今日點名總表學生重複，但個人紀錄只有一次時，先查同一學生同日 `ClassSession` 是否同時存在 active 與 `Stop=1` 舊 `StudentClass` 的 `scheduled` 堂次；例：2026-04-29 大直周宏謙，舊課 `StudentClass#527 Stop=1` 殘留 `ClassSession#6239 scheduled`，與新課 `#902/#7959` 重疊。
- **資料修復守則**：修單筆殘留堂次前先備份 DB + code；UPDATE 必須鎖定 `ClassSession.id`、`StudentClassID`、日期、時間與 `Status='scheduled'`，只改成 `cancelled` 並保留 Note 稽核，不可刪 row。
- **強制規則**：任何入口把課程改為 inactive / settled / completed，都必須共用「取消未來 scheduled 堂次」邏輯；不可只更新 `StudentClass`。
- **測試必補**：直接 `PUT /student-classes/{id}` with `status=inactive` 與 `/pause` endpoint 都要驗證 future scheduled 變 `cancelled`，歷史 attended 不變。
- **2026-07-18 延伸（新店黃芝琳／學生戊／學生丁）**：出缺勤 pending 去重必須用 `student_id|date|start`（不可只用 `student_class_id`）；`GET /api/v1/class-sessions` 預設排除 `Stop=1`+`scheduled`；forward-gen 遇跨 SC 同 slot 必須 skip + `cross_sc_slot_conflict` log；digest 監控 `scheduled_cross_sc` / `orphan_stop_scheduled`。TeacherHome 已用 student-slot 去重，故同 bug 可能只在出缺勤爆。

---

### R21. 堂數制加購是新批次，不是追加原課程

- `POST /student-classes/{id}/purchase-batch` 會新建一筆未繳 `StudentClass` 與對應 `ClassSession`，原課程 `SessionCount` / `RemainingSessions` 不會被改寫。
- **強制規則**：加購 UI、README、操作提示都必須說「新批次課程」；成功後要用 response 的 `new_course.id` 引導主任查看新批次詳情，不可暗示原課程詳情會追加上課日期。
- **測試必補**：`purchase-batch` response 必須保留 `new_course.id`、`created_sessions`、`first_session_date`、`last_session_date`，讓前端能定位與說明新增批次。

---

### R22. 月結詳情不可只依賴已存在 `ClassSession`

- Legacy 月結課可能 `ScheduleMode='date'` 且有 `week/time` 固定時段，但 `EndDate` 或 `monthly_sessions` 缺失，只看已存在 `ClassSession` 會漏顯該月固定週課。
- **強制規則**：課程詳情與 `student-classes/session-dates` 對月結課必須以 `week/time` 契約推算查詢月份日期，再與既有 `ClassSession` / `schedules` 合併；不可因已有部分實體堂次就跳過推算。
- **測試必補**：模擬 legacy 月結 `EndDate=NULL` 且只有部分 `ClassSession`，API 仍須回傳當月所有固定星期日期。

---

### R23. 推算日期不可成為 dead-end chip

- 課程詳情若顯示 `_synthetic` 推算堂次但沒有 `ClassSession.id`，主任會看得到日期卻無法做單堂編輯。
- **強制規則**：任何顯示在「上課日期」區塊的 chip 都必須可操作；若是推算資料，點擊時應先經由受權限保護的 endpoint 冪等建立實體 `ClassSession`，再進既有編輯流程。
- **測試必補**：同一推算日期重複 materialize 不可建立重複 `ClassSession`；已結案課程不可建立新堂次。

---

### R24. 多科固定時段優先走一般課程

- 一般課程建立已支援每個固定時段覆寫科目與老師；若再把「多科共用方案」放在日常新建入口，主任容易誤以為多科排課必須建立共享付款池。
- **強制規則**：一般多科固定時段仍優先走一般課程；多科共用方案可作為「進階選項」使用，但文案必須明確說明「多科共享同一個堂數池、續報加購加到方案總堂數」。
- **加購規則**：`PackageID` 課程不可再走單科 `student-classes/{id}/purchase-batch`；必須改走 package 層 `PUT /course-packages/{id}` 更新 `total_sessions`，避免共用池被拆回單科新契約。
- **舊課程綁定規則**：`bind-courses` 必須擋跨學生、跨分校、月結、停用、已屬其他 package 的課程；dry-run 發現任何 blocked course 時不可寫入。
- **變更限制**：不可刪除既有 `CoursePackage` API、ledger 或財務歷史；若要資料轉換，需另開 PRD 與 migration plan。

---

### R25. 智慧行事曆請假優先於 scheduled 例外

- 同一課程同日可能同時存在 `schedules.status='leave'` 與歷史調課留下的 `scheduled` 例外；若 scheduled 例外先吃掉基底格，請假卡與「假」角標會整格消失（學生甲 4/29）。
- **強制規則**：`SmartCalendar` 合併例外時，同 course/date 有 `leave` 必須讓請假基底卡優先；`scheduled` 例外不可再 suppress 同時段 base slot，也不可另渲染成正常課。
- **測試必補**：新增或修改智慧行事曆例外合併邏輯時，必須覆蓋 leave + scheduled 同 course/date 的衝突案例。

---

### R25b. 智慧行事曆不可再用分散 if 合併三個資料源

- `StudentClass`（常態規則）、`ClassSession`（實際堂次）、`schedules`（請假/調課/代課例外）若在 Vue component 內分段合併，容易出現「base 先跳過、exception 又跳過」導致課消失，或同一堂同時掛兩位老師（吳艾潼 SC#382 / 2026-05-10）。
- **強制規則**：週檢視必須經由 `calendarOccurrenceMerge` 產生單一 occurrence list；同一 `ClassSession.id` 只能輸出一張卡，`scheduled` 例外若匹配同一堂只能 overlay 老師/時段，不可另渲染第二張。
- **測試必補**：任何修改 calendar merge 行為，都必須先跑 `npm run test:calendar`，並覆蓋「不重複、不消失、leave 不被遮蔽」三種 fixture。

---

### R26. 月結續報與堂數額度不可混在同一語意

**2026-09-29 收費及續約預覽補充（in-app #369，待部署）**：零已上課不能與「完全缺歷史」共用預排金額 fallback。有明確 scheduled／cancelled／leave 等資料但沒有 attended/completed/late 的本期，未繳且無實收帳單投影為零；已收款 audit amount、明訂跨月週期及共用方案保留。Renew preview/execute 必須共用新起日、以起日取 billing month，短月結算日 clamp 月底；來源合約日期外已有已上堂次時先核對，不自動續建或搬移。估算不可標為實收；尚未載入、錯誤、blocked 或日期不同的 preview 不得提交。根因為既有月結實際費用 fallback 與續約日期權威分散的 UX／邏輯缺口；回歸覆蓋零堂轉 attended、月底、跨月 preview/execute 一致與越界 blocked，不能把單筆人工修復當成預防。

**2026-09-29 跨期補充（待部署）**：月結 `Paid=1` 不能證明下一期已收款；付款依帳單服務期間核對，非日曆月結算週期與合法多期帳單不得被自動拆分。（**2026-12-06 Founder 更新**：月結一期不可跨月，新的續報只到該月月底；既有的跨月週期仍不得「自動」拆分，一律走受控資料操作＋Founder GO。續報開的下一期帳單是預估、月底自動結算，見 `DIRECTOR_PAYMENT_ALERT_RULES.md`「月結制逐期帳單」。）已收款期間延長走續報；歷史堂次拆分需保留 ID、出勤、評量、扣堂與實收，經不可變清單與 Founder GO 執行。缺少正式付款歸屬只能列待確認，不能猜測主任操作或自動修復。

- 月結續報若延長原 `StudentClass`，舊期已繳與新期待繳會混在同一課程，主任無法判斷哪一期已結算。
- 堂數制若直接列出所有有效 `ClassSession`，購買 8 堂也可能看到第 9 堂，造成家長對帳與少收費風險。
- **強制規則**：月結續報必須建立新一期課程並結算舊期；堂數 chip 序號只給購買額度內堂次，`IsContractException=1` 顯示為例外堂，超出 `SessionCount` 的非例外堂必須顯示為超排異常。
- **強制規則**：月結提醒若已有未結清逐期 `Invoice`，必須用該 Invoice 的 `DueDate`/`billing_period` 當真實應繳日，不可用今天月份重新推導。
- **測試必補**：`renew-monthly` 必須驗證新舊 `StudentClass` 分離與舊期 future scheduled 取消；`class-sessions` 必須回傳例外旗標供前端分流；未來期月結 Invoice 不可被當成本月逾期。

---

### R27. 課程編輯新增同日多時段必須重排未來堂次

- 編輯課程把正班老師改掉並新增同一天第二個固定時段時，若後端只依「星期是否相同」判斷同步，會把所有未來堂次留在第一個時段，看起來像一週只能有一段。
- 編輯課程選了多個星期但 `day_time_slots` 暫時只含原本星期時，若前端 parent sync 或後端 mapping 只信 `day_time_slots`，新勾選的星期會被吃掉（例：週三+週日只存週三）。
- 只靠上方 weekday chips 推導時段會讓使用者不知道如何新增週日；固定時段應以「每列可選星期/時間/時長」為主，chips 只能當輔助顯示。
- 後端在儲存排課契約後若再用既有未來 `ClassSession` 反寫 `week/time`，舊堂次仍只有週三時會把剛新增的週日洗掉；改正式老師時若剩餘未來堂次很少也會重現。
- **強制規則**：`StudentClassController::syncFutureScheduledSessionTimes` 除了偵測星期新增/移除，也要偵測同一星期的固定時段數是否增加；增加時必須用 `buildSessionsForCount` cadence 重排未來未上堂次。
- **強制規則**：課程編輯 payload 必須以 `days_of_week` 補齊缺漏的 `day_time_slots`；前端開啟編輯時不可讓既有 slot 覆蓋 parent 傳入的 selected days。
- **強制規則**：`CourseEditForm` 的時段列 weekday select 必須列出週一到週日，不可只列已勾選星期；新增/改列星期時必須同步更新 `days_of_week`。
- **強制規則**：本次 `PUT` 明確帶排課欄位時，`ClassSession` 只能被同步到新契約，不可再反向覆蓋 `StudentClass.week/time` 契約欄位；`force_partial_rebuild` 也不可反寫主檔契約。
- **強制規則**：手機版 modal 必須蓋過 `.mobile-bottom-nav`，且底部要包含 `safe-area-inset-bottom`；不可讓 iPhone mini 等小螢幕的底部導覽擋住「儲存」。
- **測試必補**：課程已有歷史出勤、未來 scheduled 從週六 13:00 改成週六 13:00+17:00 時，未來堂次必須分布成同日兩段；`days_of_week=[3,7]` 但 slots 只有週三時，主檔仍必須保存週日；若開課日 mismatch 或只改正式老師且舊未來堂次只有週三，`week1` 仍必須是 7。

---

### R28. 已繳課程不可再次核帳建立新付款

**2026-10-18 關聯不一致診斷**：strict probe 因付款關聯中止時，不可推定帳務根因。既有個案的明確 inspection mode 可保留已驗證歸屬資料與固定異常代碼，但不可追查／輸出外部引用資料；ownership、查詢錯誤、row budget 仍清空 payload。任何 link issue 必為 incomplete，不可當改帳或實收證據。

**2026-10-18 唯讀個案查核校區補充**：不得從舊 probe 名稱或前端 fallback 推定現行分校 ID。先核對 production `/branches`，再以 Campus.id + name 及 Student.CampusID 三者綁定；新莊為11，舊 campus9 probe 查空不是「個案不存在」。編號只識別候選，帳單／回報／Payment 必須在同一 server READ ONLY snapshot 校驗 ownership、row budget 與未歸屬帳單；缺漏不推導可改帳。加密全文僅在既有授權的私密保管環境處理；本機不是必要 runtime。既有 dump 金鑰的窄範圍雲端遷移依 `FOUNDER_STANDING_DECISIONS.md` 2026-10-19 與 `docs/sop/DELIVERY_LIFECYCLE.md` Cloud decryption custody；環境不符或 readiness 未知不算成功，原始金鑰保留至驗收成功，公開僅 PASS／FAIL，不公布私密案件／artifact 參照。Enum 必須核對 schema/controller（date/count、regular/tutoring），不可猜 monthly；report.payment_id 與 Payment.payment_report_id 要雙向核對同張帳單，NULL 歸屬明細不能算完整。 真正 READ ONLY 測試不能套在外層寫入交易；用具名、不同學生／課程的情境共用一次 schema generation，破壞 schema 的案例另開一代，避免每項 migrate:fresh 擠爆既有 CI15分鐘預算。保留全部斷言與 server 拒寫證據，不延長或略過關卡。


- 主任核帳若找不到未繳 Invoice 就自動新建 Invoice/Payment，會讓同一筆課被重複入帳，畫面出現多筆繳費。
- 已繳課程底下若殘留 unpaid Invoice，不能把該 Invoice 當成「可核帳目標」；這通常代表歷史錯帳或續報/帳單建立時期的殘留資料，應先作廢或修補資料。
- **Founder Q2（2026-10-11，#3797／#3864）取代舊規則**：帳單＋Payment 紀錄才是真相，`Paid=1` 旁邊還欠的帳單**可以**收款；但只能收**目標帳單**依 Payment 紀錄（`InvoiceAmountReconciliationService`）算出的未收額（鎖住帳單後在 `directorRecord`／batch／`confirm` 都重算，超過回 422「這張帳單只欠 NT$X…」），不可用整門課的總未收額，也不可用儲存的 `PaidAmount`；`confirm` 寫回的 `PaidAmount`／`Status` 一律從 Payment 紀錄重算。Payment 紀錄已收足的帳單（即使 Status 過期仍是 unpaid）一律拒收；課程已收齊（resolver `paid`）且沒有未結帳單時仍回 422。
- **#3875 補強**：可不可收、收哪張，一律看非作廢帳單的 Payment 紀錄投影，**不看儲存的 `Status=paid`**（指定帳單與自動找帳單皆然；作廢、別門課帳單仍拒絕）。NT$0 帳單不收正數金額；對還欠錢的帳單不收 0 元回報（intake 與 confirm 都擋）。待收名單顯示的帳單＝投影仍欠的那張，前端單筆與批次都必須把該 `payable_invoice_id` 帶進 request，不可讓後端 fallback 另選帳單。
- **強制規則**：`PaymentReportController::confirm` 必須套用同一個已繳防重 guard；家長回報 pending report 不可繞過 `directorRecord` 的防護而新建第二筆帳。
- **強制規則**：帳單畫面顯示付款筆數時，只能計算正向有效付款；`Method='void'` 或負數沖銷不可算成「繳費次數」。
- **強制規則**：歷史錯帳更正不可刪除 `Payment` 或手改金額；必須從收款/收據紀錄逐筆撤銷，建立負值沖銷並保存 `void_reason` 稽核。
- **強制規則**：帳務中心的「收款流水筆數」不可被解讀成「已繳課程數」；畫面必須分開顯示有效收款流水、對應課程數、同課程多筆收款。
- **強制規則**：歷史錯帳只能作廢，不可刪除；`Invoice.Status='void'` 不得進入家長應收、課程帳單列表、主任催繳/未結清加總。
- **強制規則**：系統內 Invoice 作廢入口只能處理未收款錯帳（非 paid/partial、`PaidAmount=0`、無正向 Payment），必填原因並記錄操作者；已收款帳單必須走收款撤銷/沖銷，不可直接 void Invoice。
- **強制規則**：已收款錯帳若需作廢，必須建立負值 `Payment` 沖銷（`Method='void'`）並保留原始正向 Payment/收據；UI 必須顯示 ledger 派生狀態（例如「已收足額 · 狀態待修復」），不可只照 `Invoice.Status` 顯示成未繳。
- **強制規則**：對帳視窗若列出可處理的 Invoice，就必須同頁提供正確操作；一般作廢只看 `can_direct_void`，沖銷作廢只看 `can_exception_void`，不可用 anomaly 標籤自行推導按鈕。
- **強制規則**：未收款錯帳不可因使用者按到沖銷作廢而卡住；後端若判斷淨收款與 `PaidAmount` 都是 0，必須安全降級為一般作廢。
- **R28 補充（2026-11-18，更正帳單）**：已收款的帳單只能由「更正帳單」（`BillCorrection`）作廢，而且要先把錢轉出去（`transfer_out`／`transfer_in`，`[bill_correction:{id}]`）；不可直接把已收款帳單 `Status` 改成 void。錢轉走之後撤銷原收據，`PaymentReportController::void()` 必須沿著 `invoice_corrections` 追到有錢的那張帳單，從最新一段起寫 `transfer_reversal_out`／`transfer_reversal_in`，再寫正常沖銷；那張帳單的已收會變負、或錢已退費，就拒絕撤銷（不能回「已撤銷」卻沒把錢拿掉）。`InvoiceAmountReconciliationService::resolve()` 不為更正加特例。
- **測試必補**：已繳課程重複呼叫 `directorRecord` 或 `confirm` 不得新增第二張 Invoice 或第二筆 Payment；已繳課程殘留 unpaid Invoice 時仍必須拒絕；invoice API 必須排除 void payment count 與 void invoice，並回傳付款/沖銷明細供稽核；Invoice 作廢 API 必須覆蓋 paid/partial/cross-campus/teacher forbidden。
- **單課作廢要加入費用更正的課程鎖，並重查歸屬（#4247／#4262）**：從 DB 讀取當前 header/item 課程，鎖單課後再鎖帳單；以 fresh invoice/item locking reads 比對歸屬，漂移回409且不寫款項。多課合併帳單雖不符合新 fee API 資格，既有 count correction 仍可用 header 找到它，作廢至少要鎖 header owner；不可新增會與轉移相反的多課鎖集；直接收款保留既有 sorted course locks。測試以 PROCESSLIST 觀測真實等待查詢及 post-query marker 未出現，不能只憑 beforeExecuting 訊號宣稱已阻塞。

- **Preview／冪等 hash 必須用同一份已驗證正規值（#4259）**：原因先確認是字串才 trim，拒絕 array/object 等型別；接受 integer 與 numeric-string 的單據 ID 要先轉成相同整數再簽章／比對，避免同一請求回409或產生無意義 audit reason。

- **隔離 HTTP 驗證（#4253）**：沿用已合併的 before-provider DB guard，僅用 loopback synthetic schema；token/allowlist 改放每輪0700目錄與0600檔案，重用目錄前 fail closed。使用真實入站 API/MySQL，出站 Laravel transports fake 並 assert nothing sent/pushed；不 mock 成功回應。fixture seed 與 API 串成同一測試保留斷言，避免重建 schema 擠爆 CI；測試 helper 用 runSeed 等名稱，勿覆寫 Laravel TestCase 既有 seed()。

---

### R29. 請假入口不可 fallback 直接寫 `schedules`

- `CourseLeaveCascadeService` 才是堂數制請假順延的唯一權威路徑；只寫 `schedules.status='leave'` 會產生「行事曆有請假、`ClassSession` 沒順延、課程管理少一堂」的半套資料。
- **強制規則**：任何請假 UI 的 API 失敗都必須明確報錯並停止，不可 fallback 到 Supabase-style `schedules` insert。
- **相同失敗邊界（2026-11-09，in-app #529／#5149）**：學生頁的 API-compatible client 仍呼叫同一個 Laravel endpoint，不是第二個資料來源。首次 DELETE 被拒絕／連線結果未知時，不可 fallback 重送；wrapper 的 `error` 必須顯示。已知刪除成功後的清單刷新失敗，也不能當作重送刪除的理由。以原 handler＋實際 wrappers 和真 Vue 錯誤提示做 RED→GREEN，保留全部 server 刪除資格與授課／帳務 guards；此證據不代表正式個案的拒絕原因已查明。
- **修復/補救**：既有 `ClassSession.Status='leave'` 但有效堂次少於購買堂數的資料，應透過受權限保護的 `leave-by-session` / cascade 路徑冪等修復，不可手動直接改 production DB。
- **測試必補**：新增或修改請假流程時，必須覆蓋「已存在 leave 但尚未 cascade」重跑後只補一次尾堂，且有效堂次數等於購買堂數。

---

### R30. 帳務入口必須能 drill down 到同一份 AR ledger

- 帳務中心「待收與核帳」是提醒/催繳 queue，「收款與收據紀錄」是 receipt/payment 流水，課程管理帳單是單一課程 Invoice；三者若各自顯示不同口徑且不能互相 drill down，主任會無法對齊同一學生的帳。
- **強制規則**：所有帳務入口若呈現應收、已收、收據或帳單狀態，必須能連到同一份以 `Invoice` 為中心的學生 AR ledger，並同時顯示 `PaymentReport` 收據、`Payment` 套用、void/reversal 與未結清金額。
- **強制規則**：歷史錯帳不可用「畫面看起來一致」掩蓋；ledger 必須標示同帳單多筆正向收款、收據未套帳單、收據缺 Payment、Payment 缺收據、帳單狀態與付款流水不一致等異常。
- **2026-11-19／in-app #576**：來源課程不在本學生授權 ledger 時，異常保留並導向既有「回報給總部」，不可先提供必定失敗的撤銷；合併多個異常卡時，server `manual_review` 優先於通用撤銷提示。使用已載入的學生課程集合，不新增跨校查詢；顯示修正不代表歷史收據已對帳。
- 舊課程已移除不代表帳單消失：沿用既有 invoice API 的學生／校區權威，將確實失去來源且不含有效外人課程的原帳單留供核對，不能要求先重分配收據或改金額。歷史唯讀標記同時限制帳單更正、撤銷、溢收與 0 元收款操作；不可只擋其中一個入口。
- **測試必補**：至少一個 regression case 驗證同一學生/課程可從 `student_class_id` 打開 ledger，且 Invoice、Payment、PaymentReport 的 receipt no 與異常標籤能對齊；跨分校 ledger 必須 403。

---

### R31. Ledger 不可把溢收顯示成同一帳單還要再繳

- 同一張 Invoice 可能因歷史錯帳有多筆正向 Payment；若畫面把每筆都用 `+金額` 顯示且全部加進已套用，主任會解讀成「同一課程要繳三次」。
- **強制規則**：AR ledger 必須用 cash application 口徑：一張 Invoice 的已套用最多等於 `TotalAmount`，超過部分要進 `overpaid_amount` 並標示「溢收/待沖銷」，不可算進未結清或已套用。
- **強制規則**：Payment 明細必須顯示套用狀態（已套用、部分套用、溢收/待沖銷、已沖銷），並使用正式業務編號（如 `INV-*`、`RCPT-*`、`COURSE-*`）作為主要顯示，不可只顯示 DB id。
- **強制規則**：「待收/待核」是工作 queue，不可拿來當完整已繳查詢；已結清課程必須由 Invoice/Payment/Receipt 與課程主檔彙整，堂數制已繳且剩餘堂數充足也要查得到。
- **強制規則**：Ledger 的例外帳不可只顯示警告；可處理的 confirmed receipt 必須提供撤銷/沖銷入口，不能自動處理的 legacy/payment 關聯缺口才標示需人工修復。
- **測試必補**：同一 Invoice 三筆收款且合計超過應收時，API 必須回傳已套用等於應收、溢收等於超額、第三筆為 `overpayment_pending_review`。
- **2026-11-19／in-app #577**：登記金額不同於既有未收餘額時先明示差額並要求核對；部分收款仍有效，不可自動改輸入金額或把估算變成硬性帳單上限。金額、帳單、學生、模式或比較值改變後確認必須失效，補登與「儲存並看下一筆」也不得繞過；未知金額不可當成 0。

---

### R32. 已上課歷史評量不可因課程後來停用而消失

- `StudentClass.Stop=1` 用來關閉未來待上／待填事項，但不能遮掉已出勤（`ClassSession.Status in attended/late/absent`）的歷史待填或待審評量；既有 `completed` 停用課程 pending 仍維持隱藏。
- **強制規則**：評量列表可排除停用課程的未上課 pending，但必須保留已上課堂次；`ensure-past` 也必須能替已上課的停用歷史課補建 `LearningRecord`。`POST /learning-records/batch-approve` 必須用同一套 `excludePausedCoursePendingReview` 口徑，禁止再以 `StudentClass.Stop=0` 整批擋掉已上課待審列（會對主任回 422、一筆都不核）。
- **測試必補**：停用課程 + 已上課堂次的 pending LR 仍出現在列表；無 LR 時 `ensure-past` 會補建且不處理停用課程的未上課堂次。

---

### R33. 老師每分校 RFID 不可被學生 RFID 靜默吃掉

- `SwipeRfidController` 若先查 `Student.RFID`，同一張卡同時綁到學生與 `UserCampus.RFID` 時，老師本人刷卡會被寫成 `StudentSingIn`，不會建立 `TeacherSingIn`，主任「老師打卡」列表看不到。
- **強制規則**：同分校 `UserCampus.RFID` 明確命中有效老師時，必須優先走老師打卡；`Teacher.RFID` 已由 `UserCampus.RFID` 完全取代，runtime 不可再 fallback 到 `Teacher` table。
- **強制規則**：`StudentClass.TeacherID`、`StudentSingIn.TeacherID`、`TeacherSingIn.TeacherID`、`schedules.teacher_id` 一律存 `User.id`。老師姓名/手機/LINE 取 `User`，老師分校/RFID 取 `UserCampus`；`Teacher` table 只可作 migration backfill/legacy archive 來源。
- **補救規則**：修復前已被吃掉的歷史資料不可手工直接改 DB；先跑 `teacher-signin:recover-rfid-collisions --date=YYYY-MM-DD --teacher-id=<id>` dry-run，確認候選後才可在備份後加 `--apply`，且工具只新增 `TeacherSingIn`，不刪除原始 `StudentSingIn`。
- **測試必補**：RFID 同時存在於同分校學生與老師 `UserCampus.RFID` 時，API 回 `type=teacher` 且只建立 `TeacherSingIn`。

---

### R34. 備份健康檢查不可只看 mtime

- `pi-health.yml` 若只用 `stat -c %Y` 判斷最新 sixhour 備份，檔案被同步或 touch 後會顯示「0 小時」，但檔名時間可能已是多天前，造成備份假綠。
- **強制規則**：sixhour 備份新鮮度必須優先從 `alltrue_6h_YYYY-MM-DD_HHMM.sql.gz` 檔名解析；還原驗證也應以檔名排序選最新備份。
- **測試/驗證必補**：手動觸發 backup restore workflow 時，log 中的「使用備份」檔名日期必須合理接近當前時間；Pi health 不得只用 mtime 當唯一依據。

---

### R35. 註冊密碼規則不可前端 4 碼、後端 8 碼

- `AuthController::register`、`ProfileController::store`、`DirectorAccountController::register` 皆要求 `password min:8`；若前端提示或預檢仍寫 4 碼，使用者會以為可送出但後端回 422。
- **快速診斷**：「老師自行註冊失敗／主任新增老師失敗」先查前端 `Register.vue`、`TeachersList.vue`、`DirectorRegister.vue` 的密碼提示與送出前檢查是否仍為 4；臨時 workaround 是密碼用 8 碼以上（如 `teacher123`）。
- **強制規則**：改任一註冊/建帳入口的密碼 policy，三個前端入口與三個後端 validator 必須同步；測試或 build 後需檢查 production bundle/version 是否已上線。

---

### R36. 個別資料有課但老師今日名單缺漏，要分清「契約推算」與 `ClassSession`

- 課程詳情可由 `student-classes/session-dates` 按契約推算 `_synthetic` 堂次；老師工作台與出缺勤待點名只吃 `GET /api/v1/class-sessions` 的實體 `ClassSession`。
- **快速診斷**：遇到「學生個別資料有課、老師今日名單沒有」時，先用老師身分查 `/api/v1/class-sessions?start=<today>&end=<today>`。若 API 有回，優先懷疑前端快取/日期/分校/登入帳號；若 API 沒回，再查是否缺實體堂次或被 `cancelled/leave` 排除。
- **反例記錄**：2026-04-29 大直鄭宇婷 15:00-17:00 林宇芹/簡采柔，production DB 與老師身分 API 均正常回傳 `scheduled`，因此不應做 DB 修復，應先要求老師端重整與確認登入/分校。

---

### R37. 學生 CSV/XLSX 匯入 0 筆時先查 `ImportJob.ErrorLog`

- `ImportController::students` 會把每次匯入寫入 `ImportJob`；使用者說「CSV 有資料但匯入 0 筆」時，不要先猜編碼或資料庫問題，先查最新 `ImportJob.Status/Summary/ErrorLog`。
- **快速診斷**：若 `ErrorLog` 是「找不到學生/姓名欄位」，通常是檔案前面有校名/匯出資訊列，或姓名欄叫「學生姓名」而非嚴格的「學生/姓名」；匯入器必須能掃前幾列找真正標題。
- **強制規則**：匯入解析失敗不可回 HTTP 200 偽裝成功；前端必須顯示 `ErrorLog`/`error`，不可讓主任看到「新增 0 / 更新 0 / 略過 0」而無法自救。
- **測試必補**：新增或修改學生匯入時，必須覆蓋「前兩列是標題說明、第三列才是學生姓名欄」與「缺姓名欄回 422」兩個案例。

---

### R38. 家長端繳費提醒不可直接套主任端續課提醒

- 主任端 `alerts/tuition` 的堂數制低堂數（`RemainingSessions <= 2`）是營運續課提醒；家長端「繳費提醒」是付款/確認動作，兩者語意不同。
- 月結課程顯示月份必須用課程帳期／服務月份（優先 `Invoice.billing_period`，fallback `StudentClass.StartDate`），不可用瀏覽當天月份推導，否則 5 月課在 4 月底會顯示「4月已上」。
- `Paid=1` 與 `Stop=1` 必須分層顯示：付款狀態是「已繳費」，課程生命週期可輔助顯示「課程已結束」；不可用紅色「已停課」覆蓋已繳費語意。
- **強制規則**：家長端 `payment_alerts` 只放需要家長付款/確認的項目；已繳費但剩 1～2 堂的舊堂數課不可出現在家長待繳費區。若要提示家長，只能另用「課程即將結束／櫃台會協助安排」等非繳費文案。
- **測試必補**：家長 dashboard 必須覆蓋未來月份月結課、`Stop=1 + Paid=1`、`Paid=1 + remaining=1` 不列入家長待繳費、`Paid=0 + remaining=1` 仍列入。

---

### R39. 代課老師評量權限不可只用課程 + 日期判定

- 同一個 `StudentClass` 同一天可能有多個 `ClassSession`；若 `LearningRecord` 列表或儲存權限只用 `student_course_id + schedule_date` 找代課老師，會讓代課老師看到非自己時段的評量，或儲存時遇到 `Forbidden`。
- `schedules` 的單堂代課記錄必須以 `student_course_id + schedule_date + start_time` 精準對齊 `ClassSession.StudentClassID + SessionDate + StartTime`；時間格式要用 `SUBSTRING(...,1,5)` 同時支援 `HH:MM` 與 `HH:MM:SS`。
- **強制規則**：改 `LearningRecordController`、`SubstituteScheduleService`、老師評量頁、代課/調課流程時，凡是查代課歸屬都要帶入 `ClassSession.StartTime`；只有無 ClassSession context 的舊查詢才可退回 date-only。
- **測試必補**：新增或修改代課評量權限時，必須覆蓋「同一課程同一天 15:00 正班 + 20:00 代課」案例：代課老師只看得到/可編輯 20:00，不可看到或修改 15:00。

---

### R40. 點名扣堂不可只用 `ClassSessionID` 防重

- 歷史補建或例外流程可能讓同一個 `StudentClass` 同一天同開始時間出現兩筆不同 `ClassSession.id`；若點名只檢查 `ClassSessionID`，前端會列兩堂，批次點名會扣兩堂。
- **強制規則**：出缺勤建立與扣堂前，必須以 `StudentClassID + SessionDate + StartTime` 做時段級防重；`ClassSessionID` 只能當其中一層識別，不可作為唯一防線。
- **前端規則**：待點名列表顯示同一天課表時，應以同課程/日期/開始時間去重，避免全選批次送出重複堂。
- **測試必補**：新增或修改點名/補點名/批次點名時，必須覆蓋「兩筆不同 ClassSession id 但同課程同日期同開始時間」只能成功一筆且只扣一堂。

---

### R41. 補請假不可只用課程 + 日期找堂次

- 同一個 `StudentClass` 同一天可能有兩堂不同時間的課；若補請假只用 `student_course_id + session_date` 找第一筆 `ClassSession`，會誤把較早堂次改成補請假，實際要處理的晚堂仍顯示已上。
- **強制規則**：從出缺勤頁或任何已知堂次 context 發起補請假時，必須傳入並優先使用 `ClassSessionID`；日期只能做相容舊入口的 fallback，不可作為唯一定位。
- **測試必補**：修改 `retroLeave`、出缺勤狀態修改或同日多堂流程時，必須覆蓋「同一課程同日 18:30 與 20:00 兩堂，補請假 20:00 不可誤改 18:30」。

---

### R42. 行事曆堂次顯示老師不可被舊評量老師覆蓋

- `ClassSession` 列表同時回傳堂次顯示老師與 `learning_record_teacher_id`；若 `teacher_name` 優先取 `LearningRecord.TeacherID`，課程主檔改老師後，行事曆會出現 `teacher_id` 是新老師但名稱仍是舊老師的錯覺。
- **強制規則**：`GET /class-sessions` 給行事曆/點名的顯示老師必須與 `teacher_id` 一致，優先順序為「代課老師 > 現任課程老師」；評量歷史歸屬只放在 `learning_record_teacher_id` 或評量頁專用欄位。
- **測試必補**：修改 `ClassSessionController::index`、行事曆堂次顯示或課程改老師流程時，必須覆蓋「評量仍屬舊老師，但 StudentClass.TeacherID 已改新老師，class-sessions 應顯示新老師」。

---

### R43. 調課目標 `scheduled` 例外必須以 anchor 去重

- 拖曳移動課表時，前端會先寫 `schedules.status='rescheduled'` 原堂 marker，再寫 `scheduled` 目標堂；若同一 anchor 因重試、同日改時段或 stale POST 留下多筆 `scheduled`，行事曆會多畫一堂。
- **強制規則**：同步 `reschedule-session` 時，同一 `student_course_id + original_schedule_id` 在目標日期只能保留一筆 `scheduled`；跨日期與同日改時段都要清除 stale duplicates。

---

### R44. 工作流入口不可只顯示通知，必須保留可定位的下一步

- 家長請假已存在 `ExceptionWorkflow` 與主任決策 API，但課程管理若只顯示「請到主任收件匣」，使用者仍會不知道在哪裡按 approve／退回；這是 workflow discoverability 與跨頁 navigation contract 缺口，不是再新增一套業務流程。
- **強制規則**：任何跨頁待辦摘要必須至少顯示對象、原事件、狀態、下一步與明確動詞 CTA；CTA 必須攜帶可驗證的 entity/workflow ID，導向目標頁的指定區段/案件。字串頁面導覽與 object deep-link 必須由 adapter 統一處理，不能直接把 object 塞進 active page state。
- **可及性規則**：主要 CTA 不可藏在水平滑動區；手機可見、可鍵盤 focus；不可產生巢狀 interactive element（例如 button 裡再放 button）。
- **測試必補**：每個跨頁 workflow 至少覆蓋 normal／empty／loading／API error／long text、390／412／768／1280／1440、無水平 overflow、deep-link payload 與返回/重試路徑。
- **前端規則**：`SmartCalendar` 渲染 scheduled exceptions 時，必須以 `student_course_id + schedule_date + start_time + original_schedule_id` 做顯示去重，避免歷史髒資料直接放大成畫面 bug。
- **測試必補**：修改拖曳調課、`syncSchedulesAfterReschedule` 或行事曆例外合併時，必須覆蓋「同日改時段已有重複 scheduled row，修正後只剩一筆且保留代課老師」。

---

### R44. 代課顯示不可讓原老師 stale row 搶贏

- 同一堂代課可能因重試或歷史流程留下兩筆 `schedules.status='scheduled'`：一筆 `teacher_id` 是原課程老師，一筆才是真正代課老師；若 `ClassSessionController::index` 單純取 `MAX(id)`，較新的原老師 stale row 會讓課表仍掛在原老師欄。
- **強制規則**：查詢代課顯示老師時，`scheduled` 例外必須優先選 `teacher_id != StudentClass.TeacherID` 的紀錄；找不到不同老師時才退回課程老師。
- **前端規則**：`SmartCalendar` 同日同時段例外排序時，必須讓「不同於課程老師」的 scheduled exception 先渲染，避免顯示去重保留錯誤那筆。
- **2026-10-05 復發（新莊 session 41612）**：「先渲染」不夠。同一時段若有兩條鏈（舊調課 12695→12696 掛合約老師、代課 12697→12698），兩筆 `original_schedule_id` 不同、去重 key 不同，`mergeWeekCalendarOccurrences` 會依序把兩筆都 overlay 到同一張 ClassSession 卡，後 overlay 的合約老師蓋掉代課。後端 `GET /class-sessions` 其實已回 `substitute_teacher_id`；課程查找顯示正確、行事曆錯。
- **前端強制規則**：session row 帶後端解析的 `substitute_teacher_id` 時，任何 `teacher_id` 不同的同時段 `schedules` overlay 一律不得改寫老師（`calendarOccurrenceMerge.js` 的 base 與 overlay 兩處）。前端不得自行從 `schedules` 鏈重算「誰上課」。根治見 TD-076（`RFC_SCHEDULE_OCCURRENCE_IDENTITY.md`）：一堂一筆 live row，代課改為 UPDATE 而非新增鏈。
- **測試必補**：修改 `ClassSessionController::index`、代課流程或行事曆例外合併時，必須覆蓋「同一堂同時存在原老師 stale scheduled row 與代課 scheduled row，API/畫面仍顯示代課老師」。

---

### R46. 主任端評量「授課老師」不可只信 LearningRecord.TeacherID

- **觸發情境**：單堂已指派代課，主任在學習評量表仍見正班老師，與行事曆／代課認知不一致。
- **根因（與過往同族）**：「這一堂誰授課」存在多個寫入來源——合約在 `StudentClass.TeacherID`、單堂代課在 `schedules`（見 §R39、§R44）、評量列上又有物化的 `LearningRecord.TeacherID`（報表／審核用）。若列表／表單只 join `LearningRecord.TeacherID`，就會在代課列已寫入但 LR 尚未自癒時顯示錯誤。**歷史類似紀錄**：`CHANGELOG`／archive 曾載代課與 `schedules` 不同步時「畫面仍顯示原老師」；§R42 處理的是 **行事曆** `GET /class-sessions` 不可被舊評量姓名蓋掉顯示老師，本條處理 **評量 API／主任列表與編輯表單** 必須與代課列對齊。
- **業界對齊（一句）**：多來源 domain 常見做法是選定 **權威事件或權威表**（此處單堂代課以 `schedules` 為準），物化欄位與其短暫不一致時，在 **讀取路徑做 reconciliation**（回應時重算）或 **交易內／背景作業同步**；本專案評量列表採與 `SubstituteScheduleService::effectiveInstructorUserId` 一致的 read reconciliation（`effective_teacher_id` + `teacher_name`），並保留 `ensure-past`／`syncRecordWithClassSession` 寫回自癒 DB。
- **強制規則**：`LearningRecordController::decorateRecords`／`hydrateRecordForResponse` 之 `teacher_name` 與 `effective_teacher_id` 必須來自上述 effective 解析；前端開啟評量／更換授課老師預設以 `effective_teacher_id` 為準。禁止改回「主任列表只顯示 `LearningRecord.TeacherID` 對應姓名」。
- **測試必補**：`SubstituteTeacherTest::test_director_learning_records_list_shows_substitute_when_lr_teacher_id_drifts`；任何代課或評量 hydrate 路徑變更須維持「LR.TeacherID 刻意漂移時列表仍顯示代課老師」。

---

### R47. 行事曆 ClassSession 路徑不可因同日 `rescheduled` 幽靈 marker 整格跳過

- **觸發情境**：課程管理／`ClassSession` 有某日（例 5/17 週日）排課，智慧行事曆週檢視該格空白；超排幽靈問題已因換週 refetch 等其他修正緩解後仍可能單獨出現。
- **根因**：`mergeWeekCalendarOccurrences` 在具 `courseSessionSet`（ClassSession API 已補齊日期）時，若 `schedules` 上仍残留 `status=rescheduled` 於**同一 course/同日**，舊邏輯無條件 `continue`，無視同日是否仍有 `scheduled` 之 `ClassSession`。**與 §R43（調課目標多重 scheduled）、§R39 同族：多寫入來源導致標記與物化堂次短暫不一致。**
- **強制規則**：僅當該日 **`liveRowsForDate`（非 cancelled）為空** 時，才可因 `hasReschedule` 略過該日之 base 合成；仍有堂次列時必須繼續輸出（時段匹配、`leave`、`scheduled` overlay 等規則仍適用）。
- **測試必補**：`calendarOccurrenceMerge.test.js` 覆蓋「同日 rescheduled + scheduled ClassSession」；`npm run test:calendar`。

---

### R48. 代課點名權限必須以時段級 effective teacher 為準

- **觸發情境**：單堂已指定代課老師後，原老師的行事曆仍顯示待點名，且手動點名 API 仍可由原老師送出。
- **根因**：前端老師週曆只抓本老師 `schedules`，原老師視角看不到「已交給代課老師」的 scheduled 例外，合併器無法移除原老師底卡；後端 `AttendanceController::store` 以「合約老師 OR 代課老師」放行，未在有代課時排除合約老師。
- **強制規則**：點名寫入權限必須採用時段級 effective teacher：`schedules.status='scheduled' + original_schedule_id` 且 `student_course_id + schedule_date + start_time` 命中時，只允許該 `teacher_id`；無代課才允許 `StudentClass.TeacherID`。
- **前端規則**：`SmartCalendar` teacher 週檢視必須載入足夠的同校區代課 exception 供 `mergeWeekCalendarOccurrences()` 合併後再依 `teacherScopeId` 過濾；不可先用 teacher_id 把「別人代課的例外」濾掉。
- **測試必補**：`calendarOccurrenceMerge.test.js` 覆蓋原老師被濾掉/代課老師可見；`AttendanceEndedSessionsSubstituteTest` 覆蓋原老師 403、代課老師成功、同日非代課堂原老師仍可點名。

---

### R49. 智慧行事曆同學生同時段去重不可用 StudentClassID 當唯一 key

- **觸發情境**：木柵今日行事曆同一學生同時段顯示兩張卡；API 查 `ClassSession` 沒重複，但 active legacy 月結契約與新堂次制實體堂次並存。
- **根因**：`calendarOccurrenceMerge.dedupeByStudentSlot()` 舊 key 優先使用 `student_course_id`，不同 `StudentClass` 的同學生同日同開始時間不會互相去重。
- **強制規則**：週檢視 occurrence 去重的學生時段 key 必須用學生識別 + 日期/星期 + 開始時間；`class_session_id` backed occurrence 優先於 exception/base/synthetic contract。
- **測試必補**：`calendarOccurrenceMerge.test.js` 覆蓋 legacy active contract + current `ClassSession` 同學生同時段只留實體堂次。
- **延伸（2026-10-11 / in-app #389 / GitHub #3847）**：去重只用來剔除 template／legacy 殘影，**不可吞掉兩筆都是真實 `ClassSession`（不同 id、不同 `StudentClass`）的同學生同時段**——例：續約課程起日與舊課程最後一堂重疊，同一學生同格有 2 堂 attended，舊邏輯只剩 1 張卡，科目數卻算 2，使用者看不出重複扣堂。現在兩張都顯示（請假與非請假混合仍收斂）；真正要處理的是重複堂次資料，由主任判斷。測試見 `calendarOccurrenceMerge.test.js` #3847 段。

---

### R68. 排程任務上線必須驗證主機 driver 存在（`schedule:list` 顯示 Next Due ≠ 有在執行）

- **觸發情境**：2026-07-10 稽核發現 production Pi **從未有** `php artisan schedule:run` cron／systemd timer／daemon——`Kernel.php` 8 個夜間任務（reconcile、close-orphans、stranded 稽核、LR 回填、復現閘門…）全部從未執行。`schedule:list` 印出 Next Due 讓所有文件（含 G-010）誤信「已排程」。後果：LR 缺口重新累積 43 筆、stranded 352→387 無人反制，靜默數週。
- **根因**：Laravel scheduler 是兩層架構——Kernel 定義「何時跑什麼」，主機 cron 每分鐘 `schedule:run` 是唯一驅動器。只驗證了前者。
- **強制規則**：
  1. 新增/修改任何 `Kernel.php` 排程任務時，必須同時驗證 Pi 上 `crontab -l | grep schedule:run` 存在，並於次日檢查 `/home/admin/logs/schedule.log` 有該任務的執行痕跡。
  2. 「已排程」的證據 = 執行 log，不是 `schedule:list` 輸出、不是程式碼。
  3. `pi-health.yml` §3b 心跳檢查（schedule.log 10 分鐘內必須有更新）為此的自動防線，不得移除。
  4. 心跳只證明 driver 活著，不能證明每個任務完成；每個排程任務必須保留私有 output 與 PII-free completion ledger，並由 `scheduler:evidence-summary` 在次日 health check 驗證「每任務恰好一次、成功、輸出可解析」及對應 aggregate postcondition。
  5. POP 2026-09-29 實例：driver 心跳正常，但 FPM 所有的 file-cache mutex 目錄阻塞 cron；以 `sha1('framework/schedule-' + sha1(expression + command))` 對上 health 的不可寫路徑才確認根因。POP 既有 MySQL claim lock 保留，避免重複執行；舊版本／過期 DB 核准不得擋住新版本的精確核准，不修改或借用舊核准。
- **測試必補**：pi-health scheduler 心跳 critical（本條隨 #1127 併入）。

---

### R69. 多堂 reflow 不可用會被前一步改寫的 natural key 逐筆同步 `schedules`

- **觸發情境**：契約由週六＋週日壓縮成只剩週六時，`ClassSession` 依序 4/19→4/25、4/25→5/2。舊同步邏輯先把 4/19 的 schedule 改成 4/25，下一輪又以 `schedule_date=4/25` 查詢，導致同一 schedule 被二次搬到 5/2；堂次與評量日期正確，但例外／代課 anchor 靜默錯位。
- **根因**：bulk permutation 在同一交易中以「舊日期＋時間」作 mutable natural key；前一個 update 產生的值恰好是下一個 move 的查詢條件。
- **強制規則**：reflow 寫入前先 snapshot 每個 move 對應的 `schedules.id`，後續只按 immutable ID 更新；`ClassSession` park/place、active `LearningRecord` 與 schedule anchor 必須在同一 domain service／transaction 完成。禁止在逐筆 move 中重新用已可能改寫的日期查 schedule。
- **測試必補**：`RealignReflowTwoPhaseTest` 同時斷言 ClassSession 最終 slot 唯一、LearningRecord 跟隨其 ClassSession、4/19 schedule **只**移到 4/25（不可連鎖到 5/2）。

---

### R70. 維運診斷面板預設唯讀；禁止由 mock 發明不存在的修復 API

- **觸發情境**：#1188 夜間對帳面板前端把後端 `{data: report}` 外層誤當 report，畫面因此沒有摘要／明細；同時提供「逐筆／全部重算」，但 `POST /admin/reconcile/recompute` 從未存在。前端 mock 全綠，真實 API 契約與資料修復安全閘門都未被驗證。
- **根因**：frontend-only PR 只 mock composable 下游，沒有 producer/consumer contract test；UI 把「診斷」和「修改 production 計數器」混成同一流程，違反 #1188 的 read-only first 與備份／核准／回滾要求。
- **強制規則**：
  1. 維運／資料品質面板預設唯讀；任何 production 資料修復必須另有 dry-run、備份、明確核准、audit 與 rollback package，禁止先放按鈕再等後端補路由。
  2. API client 必須測試真實 envelope（如 `{data: ...}`）與 404/500；composable mock 測試不能取代 producer/consumer contract test。
  3. 排程／GitHub evidence 只能輸出固定 key 的 PII-free aggregate；姓名、分校等顯示資料僅在已授權 API request-time enrich，不寫入 scheduler evidence。
- **測試必補**：`AdminReconcileControllerTest`（super_admin enrich 且磁碟報告無姓名）、`api.reconcile.test.js`（unwrap/404/error）、`NightlyReconcileTest`（原因分類與正確 super_admin `User.type='S'` 通知）。

---

### R71. 請假出缺勤是封閉的課堂佔位，不是等待簽退的 presence interval

- **觸發情境**：02:30 orphan repair 已成功執行，05:15 health 卻仍看到一筆前一日未簽退；下一個夜間週期又修正 20 筆。所有修正列都屬請假，其中唯一跨夜 survivor 是 02:30 後補登的歷史請假。
- **根因**：多條請假寫入路徑只填 `SignInDT`、把 `SignOutDT` 留空；補登歷史堂次時 `SignInDT` 是過去、`MDT` 是現在，因此必然逃過已完成的夜間批次。repair 能清資料，但不能阻止 producer 每天重建同類 orphan。
- **強制規則**：`StudentSingIn.Status='leave'` 代表課堂狀態佔位，建立時必須同時保存該 `ClassSession` 的 start/end；任何 active leave 缺 `SignOutDT` 必須 fail closed。非 Eloquent 寫入仍須由同日、全日期的 PII-free health aggregate 偵測，不能等隔夜 repair 才看見。
- **測試必補**：所有請假入口都斷言 `SignOutDT=ClassSession.EndTime`；另覆蓋 02:30 後補登前一日堂次、status edit fallback、model guard，以及 raw writer bypass 會使 scheduler evidence unhealthy。

---

### R67. deploy SSH script 內關鍵步驟失敗必須讓 run 標紅（migration 失敗曾被吞成綠燈）

- **觸發情境**：#957 D1 unique index migration 在 production 依設計 fail-closed 拋錯（#1118），但 `deploy.yml` SSH 區塊無 `set -e`，`php artisan migrate --force` 失敗後照印「✅ Migration 完成」、deploy run 綠燈——與 R62「綠燈 ≠ 已出貨」同族。
- **根因**：heredoc SSH script 預設不因中途指令失敗而中止；成功訊息寫在指令後面而非以 exit code 分支。
- **強制規則**：deploy SSH script 內任何關鍵步驟（fetch/reset、composer、migrate、build）必須以 exit code 分支處理；失敗要嘛立即 `exit 1`，要嘛記 flag 並於結尾標紅。禁止在指令之後無條件印「✅ 完成」。**D1（Founder 2026-10-13）起：migration 或 `migrate:status` 失敗一律 `abort_deploy`**（走既有 `rollback_deploy` 還原舊 code，不跑 build／health／smoke／success 標記）；不得再「code 繼續上線、run 結尾才紅」。
- **測試必補**：`scripts/tests/test_deploy_activation_state.py`（`_execute_isolated_migration` 實際執行 migration 區塊：失敗即中止、status 失敗不得當成 0 筆 pending；success 標記步驟不得有 `if:`／`continue-on-error`）。
- **同族告警（#4370）**：HTTP 呼叫完成不等於通知被接收。`monitor-alert.sh` 必須同時驗 HTTP 與 provider 成功回應；失敗回傳非零且不印成功，不輸出憑證／原始回應，也不自動重送可能已接收的 POST。`scripts/tests/test_monitor_alert_notify.py` 用 stub 驗證拒收、timeout、回應契約與清理，禁止對正式通知通道跑測試。

- **同族告警（#5070，2026-11-18）**：`deploy.yml` 外層成功可能只有 skipped 的正式 job。`production-identity.sh` 必須核對原生 Actions main／workflow 與唯一成功的 `Deploy to Production` job，並以 resolver 的唯一實際 target 對照 runtime manifest（不可拿 workflow revision 代替），保留 job ID／完成時間；缺失、模糊、失敗或仍執行均不得報已交付。未驗證的 rollback target 保持 unknown，不能填目前版本。`test_production_identity.py` 實際執行 helper，用合成 transport 驗證此邊界與原有健康／排程故障，避免只比對原始碼字串。

---

### R139. 給創辦人的週報只能由正式站唯讀編號組成，且同週重跑必須是更新（in-app 閉環 2A，2026-10-08）

- **現象**：回報量大時，創辦人沒有一頁看得到「這週進來／修好／卡住／又壞」；若直接把回報內容貼進公開 repo 的 issue，會洩漏人名與個資。
- **強制規則**：週報資料只來自 `bug-sla-weekly-report` 正式站唯讀查詢的整數編號；渲染器遇到非正整數一律失敗（fail closed）。issue 以標題 `in-app 週報 YYYY-Www`（台北時區）作鍵，只重用機器人自己建立的那張，重跑改用 `gh issue edit`。
- **測試必補**：`scripts/tests/test_inapp_weekly_onepager.py`（週別、各段落、空週、壞資料）與 `scripts/ci/bug-sla-weekly-workflow.test.mjs`（查詢不含文字欄位、issue 權限只在 issue job）。

### R65. 新增 session 狀態值必須同步全部消費端（`leave_requested` 兩畫面認定分歧）

- **觸發情境**：家長入口送出請假、主任未審核期間（`ClassSession.Status='leave_requested'`，**無** `StudentSingIn` 列）：出缺勤管理把整列過濾掉（看起來已請假），課表與評量／今日待填卻列為待填評量（in-app #194／GitHub #1099，學生丁 7/4 週六 15-17 案例）。
- **根因**：請假審核流（#690）新增 `leave_requested` 狀態時，只改了寫入端與審核端；讀取端各自維護狀態白名單——`AttendancePage` 的 skip 集合有它、`sessionConsistency.NON_FILLABLE_LEARNING_STATUSES` 沒有它、`LearningRecord::scopeExcludeLeaveSessionPendingReview` 只認 sign-in 列的 `leave/excused`（此流程根本不建 sign-in 列）→ 各消費端對同一狀態的語意解讀不一致。
- **強制規則**：
  1. 任何人新增/擴充 `ClassSession.Status` 或 `StudentSingIn.Status` 枚舉值時，必須 grep 全部狀態白名單消費端並逐一決策：`sessionConsistency.js`（NON_FILLABLE + 兩個 label fn + classifyAttendanceSessionRows）、`LearningRecord` scopes、`AttendancePage`、`TeacherHomePage`、`LearningRecordsPage`、`ClassSessionController` 各 index filter。
  2. 「請假家族」語意集合 = `leave` / `leave_requested` / `leave_adjusted` / `excused`；判斷「這堂要不要點名/填評量」一律用集合，禁止散落硬寫單值。
  3. 只有 approve 後才寫 `StudentSingIn`；任何以「有無 sign-in 列」推斷請假狀態的邏輯，必須同時檢查 `ClassSession.Status`。
- **測試必補**：`sessionConsistency.test.js`（leave_requested 鎖填寫 + attendance 可見不待點名）＋ `LearningRecordLeaveExclusionTest::test_pending_lr_on_leave_requested_session_is_excluded`。

---

### R140. 同類型回報的分類規則只能有一份設定，且只能提醒、不能自動關單（in-app 閉環 2A，2026-10-08）

- **現象**：同一類問題（例如繳費顯示）被分開當成多張單各修一次，修完又在隔壁頁面再壞（F13 的跨頁版本）。
- **強制規則**：類別判斷只讀 `backend/config/bug_families.php`，在正式站內算出，只輸出類別名稱；公開 repo 看不到回報文字。連結提醒只對 owner／機器人建立的 issue、用標記留言保持冪等，並且永遠不得自動關閉或合併「疑似重複」的單。
- **測試必補**：`BugFamilyTest`（分數、平手、無類別、設定檔名稱可當標籤）、`BugAutoIntakeCommandTest`（候選只多 `family`）、`scripts/ci/bug-auto-intake-family.test.mjs`（標籤白名單、dry-run 不寫、失敗不擋收單、不得有關單指令）。

### R64. 星期欄位有兩套慣例並存，比對前必先正規化（ISO 7=週日 vs JS 0=週日）

- **觸發情境**：新店月結課（週日 10-12／13-15）續約後繳費通知金額顯示 0 元（in-app #190／GitHub #1096）。`StudentClass` 鏈 1695/1696→2026/2027 連續兩期 `SessionCount=0、Charge=0`，Invoice `TotalAmount=0`；主任被迫手動核帳又登進 0 元。
- **根因**：`buildSessionsFromWeeklySchedule` 以 Carbon `dayOfWeek`（0=日…6=六）比對 slot weekday，但所有活躍呼叫端（`resolveScheduleSlotsForRebuild` 讀 `week` 欄、`day_time_slots`、EnrollmentService `days_of_week`）都傳 ISO（1=一…7=日）。週一～六兩套慣例數值恰好相同 → 平日全部正常、**只有週日**永不匹配，錯誤潛伏到有人排週日月結課才爆。
- **強制規則**：
  1. DB `week/week1-6` 欄位與 `day_time_slots.day` 一律存 **ISO 1-7（7=週日），不可存 0**（production 無 `week=0` 資料）。
  2. 任何 weekday 比對前先過 `StudentClassController::isoWeekday()`（0→7），再與 `dayOfWeekIso` 比；禁止裸用 `->dayOfWeek` 對 slot。
  3. 新增/修改排課生成邏輯時，測試必含**週日 slot** 案例（兩套慣例只在週日分歧，平日測試永遠測不出）。
- **測試必補**：`WeeklyScheduleSundayBuilderTest`（ISO 7、legacy 0、平日不變、混合）＋ `MonthlyRenewTest::test_renew_monthly_sunday_course_computes_sessions_and_charge`（invoice 金額不為 0）。


---

### R141. 無人值守的結案必須固定視窗、限量、鎖內重查，並保留回報者重開出口（in-app 閉環 2A，2026-10-08）

- **現象**：逾時結案原本只能人工逐筆審核，沒人跑就永遠堆著（F11）；改成排程後，若沿用人工參數或沒有上限，一個資格判斷的錯誤會一次關掉一大批單。
- **強制規則**：`--auto` 視窗固定為 `AUTO_DAYS`（2026-12-19 起 3 天）、只處理「已修好」佇列、不接受 `--days`／`--reviewed-ids`；單次資格筆數超過上限就整批不動並失敗。寫入在列鎖內重查資格，與白話回覆同一交易，重跑不重複。正式站指令不支援 `--auto` 時 workflow 失敗而不是猜測。回報者留言或按「問題仍存在」必須仍能重開。
- **測試必補**：`BugReporterTimeoutTest` 的 auto 三個案例（`AUTO_DAYS` 視窗／回覆排除／冪等／重開、旗標誤用與超量不動、reporter-verify 重開端對端）與 `scripts/ci/bug-reporter-timeout-workflow.test.mjs` 的 auto 契約。

### R66. session-dates projected 不可因排除 leave materialized 而在同日合成幽靈時段

- **觸發情境**：週日 10-12 堂次制課程登記請假後，課程詳情「上課日期」除正確的 10-12 請假 chip 外，又多出半透明 16-18 請假（in-app #196／GitHub #1101，劉芯岑 SC2653）；DB 查無 16-18 ClassSession。
- **根因**：`SessionProjectionReadService::collectMaterializedFromRows` 把 `leave` 排除 → 請假日無 materialized → `buildProjectedFromEffectiveDates` 仍從契約日期合成 projected；POST `session-dates` 的 `bodyClasses` select 缺 `time`/`SessionDuration` → `resolveSlotTimesForCourseDate` fallback 全域預設 16:00。
- **強制規則**：
  1. `leave`/`leave_requested`/`leave_adjusted`/`excused` 等有實體 ClassSession 的狀態必須進 **materialized** bucket（只排除 `cancelled`）。
  2. 任何 `StudentClass::select()` 用於 slot time 解析時，必須含 `time`/`time1-6` + `SessionDuration`/`duration1-6`。
  3. 修改 projected 邏輯時，測試必含「請假日只有真實 leave 列、projected 為空、無 16:00 fallback」。
- **測試必補**：`SessionProjectionLeaveGhostTest::test_leave_session_materialized_and_no_phantom_projected_slot`。

---

### R63. 未合併分支的 migration 絕不可先在 production 執行（schema drift = 全域隱形地雷）

- **觸發情境**：2026-06-30 某 session 在未合併分支 `815ad275`（借用舊分支名 `fix/branch-list-trust-api` push）直接於 production 執行 `drop_student_class_room_id_legacy` 等 2 個 migration（batch 107/108），`StudentClass.RoomID` 欄位被移除；分支其後從未 merge。2026-07-08 才發現 main 程式碼仍在讀寫 RoomID：課程匯出（明確 SELECT）必 500、多個寫入路徑靠 fillable 靜默丟棄或 `createStudentClassResilient` 的 retry 掩蓋。CI 測試 DB 與 production schema 不一致長達 8 天。
- **根因**：Actions minutes 凍結時期的手動部署便宜行事：migration 跟著工作分支上了 production，但 code 沒有跟著走完 PR→merge，違反 R5（migrate 只能在 PR merge 後由 deploy.yml 執行）。復原時只 `git reset --hard origin/main` 還原 code，卻無法還原「migration 已執行」的事實。
- **強制規則**：
  1. migration 檔案在 production 執行的唯一合法前提＝**該檔案已在 `origin/main`**。
  2. 發現 schema drift 時，修復方向優先「把 migration + 配套 code port 回 main」，不是回滾 production schema（資料已依新 schema 寫入）。
  3. 手動緊急部署（minutes 凍結）也必須：merge 進 main 之後才跑 migrate —— 見 `docs/archive/cursor-plans/urgent_login_attendance_leave_handoff_2026-06-20.md` §0 的授權流程。
  4. 接手任何 session 前先 `git log origin/main..<分支>` 檢查有無「已在 prod 生效但未合併」的 migration。
- **測試必補**：`StudentClassRoomIdSchemaDriftTest` 鎖 `Schema::hasColumn('StudentClass','RoomID') === false`＋Export SELECT/headings 對齊；未來刪欄位一律加同型 drift 測試。
- **既有欄位採用案例（#4136，2026-10-24）**：`up()` 因欄位已存在而跳過，不代表該 migration 擁有欄位；套件版本或 model cast 也不能證明刪除權。依既有 guarded-adoption 規則保留空 `down()`，回歸須先建立既有欄位與值，再驗證 `up()`／`down()` 後仍保留。原 migration 已在離線測試重現刪除既有 expiry 的問題，候選修補通過六個情境；尚未整合／合併，auth-table migration 核准與歷史 TTL 證據缺口仍保留。

---

### R50. 智慧行事曆載入不可 REST 成功後再跑 legacy fallback

- **觸發情境**：SmartCalendar 初次載入或切週體感偏慢，多個分校老師反映等待時間過長。
- **根因**：`SmartCalendar.loadCourses()` 已從 Laravel REST 取得 `student-classes` / `schedules` 後，仍執行 legacy Supabase fallback；同時週資料窗口為 ±42 天，導致 `/class-sessions` payload 過大。
- **強制規則**：Laravel REST 成功時不可再查 legacy Supabase fallback；週檢視 `ClassSession` / `schedules` prefetch buffer 預設為 ±21 天，若要放寬必須有回歸測試與實測理由。
- **測試必補**：`calendarLoadPerformance.test.js` 覆蓋 fetch window 與 fallback gating；修改 SmartCalendar 載入路徑時必跑 `npm run test:calendar`。

---

### R51. AI 處理 in-app bug 回報必須先讀 `bug_report_attachments` 與 reporter 全部歷史

- **觸發情境**：2026-05-17 AI 處理 in-app bug #107 時只看 `bug_reports.description`，未查 `bug_report_attachments`，導致回覆裡叫使用者「請補一張截圖」——但其實 reporter 提交時就已經附了 2 張截圖（attachment id 75/76）。使用者必須再提醒 AI 一次，浪費往返。
- **根因**：AI 預設用最少欄位推論，`bug_report_attachments` 是另一張表（不在 `bug_reports` 主 row 上），需要 JOIN 才看得到。同時也忘記檢查 reporter 的歷史回報（同性質的 #101 兩小時前才剛 resolved）與跨分校狀態（reporter 切分校會看不到舊單，#106 的根因）。
- **強制規則**：處理任何 in-app bug 回報前一定要 SQL 撈：
  1. `bug_report_attachments WHERE bug_report_id = ?` — 有附件就 SCP 下來看
  2. `bug_reports WHERE reporter_user_id = ? ORDER BY id DESC` — 看是不是跨分校或同主題回歸
  3. `bug_report_comments` / `bug_report_status_logs` 全部歷史 — 看之前怎麼回過、PR 修了什麼
- **動作流程**：撈完資料 → 用 SQL 驗證假設 → 再留言／開 GitHub issue。**禁止**只憑程式碼推論就回覆使用者。
- **強制更新**：如果發現附件，GitHub issue 要寫進 attachment id 與內容描述，方便下個 AI 不必重撈也能讀懂。
- **詳細 SOP**：見 `docs/CHAT_BUG_SYSTEM.md` §3.6–§3.7。

---

### R53. 修完 in-app bug 上線後必須回寫 Bug 回報系統（不可只關 GitHub）

- **舊範本的公開時間（#6720）**：內部備註改為公開時會保留原建立時間。舊範本的文字通過檢查後，只在本次解決紀錄和成功的 POP 回條能證明當時公開新增同一則留言時，從後續驗證成功起算。用剛轉公開的舊備註及驗證後滿 72 小時的前一秒做回歸測試。
- **驗收邀請（#6720）**：同一則公開留言的後文也能撤銷邀請。從第一個明確重試要求檢查到文末，遇到無法判定的後文就停止計時。新增可用文案時，在 `backend/tests/Fixtures/inapp_retest_replies.json` 補正反例，讓草稿、預演和逾時結案讀同一組案例，包含按鈕後更正與重新邀請後等滿 72 小時。
- **觸發情境**：2026-05-23 分診流程已建立「開 issue + in-app 回覆」，但 AI 容易在 PR merge 後只更新 GitHub／CHANGELOG，忘記在 App 內留言請回報者驗收，老師以為沒下文。
- **強制規則**：
  1. **分診**（未改 code）：`triaged` + **公開**留言（含 GitHub 連結、已看附件 id）— 見 `CHAT_BUG_SYSTEM.md` §3.7 Phase A。
  2. **上線後**（有 deployable 修復）：`resolved` + **公開**留言（請按「確認已修好／問題仍存在」）— 見 §3.7 Phase C；等 `reporter-verify` 才視為結案。
  3. 禁止只 `Closes #nnn` 而不動 in-app 狀態／留言。
- **詳細 SOP**：`docs/CHAT_BUG_SYSTEM.md` §3.7（Claude／Codex 同適用）。

---

- **來源判定補充（#5498，2026-11-18）**：自填回報的系統通知不能因 actor 相同就算成人員回覆。原生 producer 的來源憑據須與新留言／狀態同交易寫入，採內部類型且不計入上線或驗收。讀取同時驗 body／actor／校區／context／狀態紀錄，拒絕缺漏／模糊；相同字句與時間的真人留言仍是本人回覆。時間雜湊綁儲存值，不綁顯示時區；意外讀取失敗只記去識別診斷，不吞掉錯誤或輸出原文。既有歷史修復另走授權，不可補造同交易證明。

### R59. 共用 `useScrollLock` 的 lock/unlock 必須在元件卸載時平衡（否則整頁灰白遮罩、無法點選）

- **觸發情境**：2026-05-31 in-app #143 / GitHub #600：主任先展開／聚焦某學生課程後切換頁面，整頁變灰白、無法點選也無法捲動。
- **根因**：`useScrollLock` 是**模組級 reference count**，`lockScroll()` 對 `body` 套 `position:fixed; overflow:hidden`。`CourseManagement.vue` 聚焦學生時 `lockScroll()`，但 `focusedStudentKey` watcher 只在 `key→null` 解鎖；使用者在「聚焦中」直接換頁 → `onUnmounted` 不觸發 watcher → count 不歸零、body 永久凍結，且因 count 是跨元件共用，之後每一頁都被凍結。
- **強制規則**：
  - 任何呼叫 `lockScroll()` 的元件／composable，必須保證**所有離開路徑**（含 `onUnmounted`、錯誤 early-return、route 切換）都有對應的 `unlockScroll()`；不要假設 watcher 一定會在卸載時觸發。
  - App 層換頁（`watch(active)`）應呼叫 `forceUnlockScroll()` 作為防護網，確保任何頁洩漏的鎖都不會殘留到下一頁。
  - 開啟 modal/overlay 用 `body position:fixed` 鎖捲動時，務必 lock 與 unlock 成對；多個 overlay 疊加靠 reference count，但「洩漏一次」就會永久卡死。
- **測試必補**：`frontend/src/lib/useScrollLock.test.js`：基本平衡、nested count（兩 lock 需兩 unlock）、`forceUnlockScroll` 能清除洩漏；納入 `build` 測試鏈於 CI。
- **大廠對齊**：body-scroll-lock 類函式庫（如 `body-scroll-lock`、Radix `RemoveScroll`）都以 reference count + 明確 `enable/disable` 成對使用為前提；元件卸載必清，否則 SPA 換頁後鎖殘留是已知陷阱。

---

### R61. UI 去 AI 化大量 codemod／逐頁治理的踩坑合輯（2026-06-14 #687 系列）

一輪治理 ~25 個前端檔 + 多功能 PR 時反覆踩到，記錄防再犯：

- **design hex guard 必須只計可執行內容，不計註解**：舊 detector 曾把註解裡 3–4 位十六進制 issue 編號（如 `// #765`）當成色票，造成無關 CI failure（#1155）。`scripts/design-hex-counter.mjs` 現在先以 comment-aware scanner 排除 Vue HTML、JS/CSS 註解，再計 CSS 合法的 3/4/6/8 位 hex；測試必須同時保證註解 `#NNN` 不計數、真實 `#ff0000` 與全數字色票 `#123456` 仍被攔截。
- **codemod 必須限定區域**：自動把 hex→`var(--ds-*)` 的 codemod**只能作用於 `<style>` 區塊 + inline `style=""`/`:style` 綁定**；絕不可全檔替換，否則會改到 (a) 註解／正文的 `#NNN` issue 引用、(b) JS 功能色板（avatar/teacher/軍階識別色）、(c) chart canvas 色（canvas 不吃 CSS var）。功能性多態識別色（如 `TEACHER_AVATAR_PALETTE`、`RocRankBadge` 軍階色）刻意保留 raw hex，屬 TD-064 例外。
- **branch 命名**：presubmit CHECK 1 只允許 `feat|fix|hotfix|chore|exp` + `td-batch<N>-` + `dependabot/`。**`docs/`、`ci/` 都會被擋** → 文件/CI 改動用 `chore/`。
- **PR size**：presubmit CHECK 2 有硬上限（算法與數字只看 `docs/governance/FOUNDER_STANDING_DECISIONS.md` 2026-10-28（二）第 3 條）。3 頁合一的治理 PR 容易爆（曾 868 行被擋）→ 一頁/數個小元件一 PR。
- **single-line JSON baseline 衝突**：`docs/design-hex-baseline.json` 是單行；多個治理 PR 各自 relock 會在合併時衝突。**逐頁/批次 PR 不要各自帶 baseline**，全部 merge 後做**一次** `bash scripts/design-hex-count.sh > docs/design-hex-baseline.json` 統一 relock。
- **`backend/public/storage` symlink 會卡住 `git reset --hard` / `git merge`**（WSL/Windows 掛載：`Function not implemented` / `File exists`）→ 改用 `git reset --mixed` 移 HEAD（不寫工作樹）再清殘留；勿對 protected 路徑設 `assume-unchanged`（R58 + pre-commit hook 會擋）。
- **merge-train 稅（拓撲部分已 superseded）**：strict required checks 仍會讓其他 PR 在 main 前進後變 `BEHIND` 並重跑 CI；不可用 `gh pr merge --admin` 繞過。2026-07-14 起所有 jobs 已改用 GitHub-hosted runner，可平行執行，不再受單一 WSL2 runner 序列化；現況見 [`REF_CI_RUNNER_TOPOLOGY.md`](REF_CI_RUNNER_TOPOLOGY.md)。
- **同名測試 DB 的隔離取決於 runner 儲存邊界（#732 已 superseded）**：`backend/phpunit.xml` 仍以 `force="true"` 設定 `DB_DATABASE=AllTrue_test`，但每個 GitHub-hosted PHPUnit job 都有獨立 MySQL service container，因此同名 schema 不會跨 run 互相清表。若未來改回共享 self-hosted MySQL，必須先提供 run-scoped schema 或等價隔離，不能只改 runner label。
- **測試開關須還原原始環境三個管道（#4262）**：ClassSession 唯一索引測試的 `putenv`／`$_ENV`／`$_SERVER` 只在該案例啟用；teardown 還原原值，重複 enable 只捕捉一次。否則中途 remigrate 會把測試索引帶進後續舊 fixture，讓相同時段的 leave/leave_adjusted 以1062失敗；不得刪索引斷言或只重跑 CI。
- **測試 DDL 也要先驗證 resolved connection（#4256）**：沿用 synthetic schema／loopback allowlist，拒絕 URL、socket、read/write 與 PDO init-command 等替代目標；`migrate:fresh` 前驗證、DDL 前拒絕 open transaction。MySQL DDL 會 implicit commit，不可在 `RefreshDatabase` 外層交易中臨時補欄位。
- **隔離啟動要拒絕設定快取重導（#4253）**：只查 `bootstrap/cache/config.php` 會漏掉 `APP_CONFIG_CACHE`。在 Laravel 啟動前拒絕替代快取；用 provider canary 證明錯誤設定未進入服務註冊，再用既有 ephemeral DB wrapper 驗證同程序 Migrator 與重放。
- **測試 extension 不可污染下一個 RefreshDatabase，也不應每例重建全庫**：一般案例在 Laravel rollback callback 之後撤回 test-only DDL，核對 base 欄位與唯一索引才重用 generation；中途 DDL／部分 schema／committed lifecycle／cleanup 失敗保持 generation 無效，交回完整重建。改善效能必須保留實際 teardown 的 row/schema 隔離回歸及原 CI 門檻。
- **Laravel 8 Schema 要直接 mock connection 的 builder（#4256）**：其 facade accessor 回傳物件，不是一般 binding 名稱。`Schema::swap()` 會出現 illegal offset，`Schema::shouldReceive()` 也可能先觸發未設定的 `getSchemaBuilder()`；這些初始化失敗不算有效 RED。先查該版本開源實作，再讓 connection 的 `getSchemaBuilder()` 回傳 builder mock，直接在 builder 設期待，並核對失敗 stack 確實進入受測路徑。
- **更新 PR 證據內文時保留機器欄位（#4257）**：`Risk-Class`、`Autonomy-Tier`、`Release-Impact` 不可被自由文字摘要取代；可用既有 `check_pr_declaration.py` 先驗證。僅內文修正造成的失敗重跑原 Presubmit job，避免留下同名成功／失敗 check；程式碼未變不必重跑完整 PHPUnit。

---

### R60. 新增 API 路由必須確認落在 `role` + `require_campus` 認證群組內（不可裸放在群組外）

- **觸發情境**：2026-05-31 開發家長回饋雙向回覆時審查發現，System B 的 `parent-feedback/{for-teacher,read,reply,replies}`（#409/#410）被加在所有 `role:`/`require_campus` 群組**之外**，只剩全域 `AttachAuthUser`（只附掛 user、不強制認證/授權）→ 等同未認證即可呼叫的端點。所幸前端 0 引用，未被利用。
- **根因**：`routes/api.php` 很長且巢狀多個 `Route::middleware([...])->group(...)`；在群組**結束後**（`});` 之外）接著寫新路由，會誤以為仍在群組內，實際已落到無認證區。
- **強制規則**：
  - 新增任何需登入的端點後，**必看它前後的 `});` 與縮排**，確認確實在預期的 `role`/`require_campus` 群組內；員工端最少 `role:...` + `require_campus`，家長端 parent token + ownership + `throttle`。
  - 寫權限/越權測試（403 跨師、403 跨校）才算完成；不要只測 happy path。
  - Code review 對 `routes/api.php` 的 diff 必須逐條確認所屬群組，不可只看路由字串對不對。
- **本次處置**：四個 System B 端點收斂進 `role:teacher,director,super_admin`+`require_campus`+`require_password_change`；PR #1056 再以 `authorizeStaffParentFeedback` 補齊 teacher/student 與 director/campus 的 per-row ownership（TD-056 Done）。System A 回覆端點同樣位於既有 staff middleware 群組並以 `authorizeStaffFeedback` 做 row-level ownership。
- **大廠對齊**：OWASP API Top 10 之 API1 BOLA / API5 Broken Function Level Authorization — 端點預設拒絕、明確授權；路由表應以「群組預設帶 auth」而非「逐條補 auth」設計，降低漏網。

---

### R57. `StudentClassController::sessionDates()` self-week fallback 不可用 array key 存取（merge 會 reindex）

- **觸發情境**：2026-05-23 in-app #126 / GitHub #497：施景媛 SC#1841 設定好的 24 堂課，課程管理只顯示已實體化的 ClassSession 日期，後續週期堂次全部消失。
- **根因 1**：`sessionDates()` body path 的 fallback 鏈只覆蓋 (a) request `days_of_week` (b) 同 package sibling 的 days，沒覆蓋 (c) 該課自身 `week, week1..week6`；月度課的 `bodyCourses[].days_of_week` 為空時整批掉空。
- **根因 2**：上方 `$bodyClasses = $bodyClasses->merge($packageSiblings)` 會走 `array_merge`，把整數鍵全部重新索引成 `[0, 1, 2, ...]`；新加的 fallback 若用 `$bodyClasses[(int) $cid]` 永遠拿不到該課（測試一直回 0）。
- **強制規則**：
  - sessionDates fallback 鏈必須包含 self-week (`week, week1..week6`) 這層；不能假設前端一定會帶 `days_of_week`。
  - 任何在 `merge()` 之後對 collection 的 key lookup，一律用 `firstWhere('ID', $id)` 或自己 `keyBy('ID')` 一次，**不可用** array key 存取整數 ID。
- **測試必補**：`SessionDatesSelfWeekFallbackTest` 三案：(1) self-week 24 堂全產出 (2) sibling fallback（#440 回歸）仍生效 (3) request `days_of_week` 仍 precedence 最高；fixture 必須 `ScheduleMode='count'`，否則 GET path 會用 ClassSession 覆寫成空。

---

### R56. 課程管理 / 行事曆不可顯示內部 `cancelled-duplicate-reschedule-placeholder`

- **觸發情境**：2026-05-23 in-app #124 / GitHub #496：調課完成後課程管理同時段多出一筆「取消」狀態的同課堂次，老師誤以為系統 double book。
- **根因**：調課流程會在 `ClassSession` 留下 `Status='cancelled'` + `Note='...cancelled-duplicate-reschedule-placeholder'` 的內部 bookkeeping row，但 `ClassSessionController::index()` 直接連這些 row 一起回給前端。
- **強制規則**：所有走 `GET /api/v1/class-sessions` 的列表（課程管理、行事曆、補課空檔）預設必須過濾掉 `Status='cancelled' AND Note LIKE '%cancelled-duplicate-reschedule-placeholder%'`；只有稽核需要時用顯式 `include_internal_placeholder=1` 帶回。
- **測試必補**：`ClassSessionPlaceholderHideTest`：(1) 預設不回傳 placeholder (2) 一般取消堂次仍可見 (3) 顯式 opt-in 才回 placeholder。

---

### R55. 學習評量 `VoidedAt` 必須與 `ClassSession.Status` 對齊（resurrect-on-write）

- **觸發情境**：2026-05-23 in-app #125 / GitHub #495：沈宇璿評量提交 409，原因是先前因「一般請假」自動連動 cascade void 了 LR，但同堂 ClassSession 後續又被改回 `attended/scheduled`，DB 留下 `VoidedAt!=NULL` 但堂次活著的孤兒 LR。
- **2026-05-31 延伸 in-app #146 / GitHub #618**：陳嘉軒 5/31 12:30-14:30（LR#7737, CS#9426）評量被作廢無法填寫。根因同類但 **VoidReason 不只「一般請假」**：`ClassSessionController` attended→scheduled 以 `voidAttendanceArtifacts('由已上調整狀態')` 作廢並沖回堂數；之後 scheduled→attended 走 generic 分支不還原（`restoreVoidedLearningRecord` 僅 `leave→attended` 觸發）。原 `=== '一般請假'` 字串相等判斷漏掉 `'由已上調整狀態'` → 老師永久 409。
- **強制規則**：`LearningRecordController::store()` 遇到既有 LR `VoidedAt!=NULL` 時，必須檢查 `VoidReason` 屬 **`SYSTEM_RESURRECTABLE_VOID_REASONS` 白名單**（`一般請假`/`由已上調整狀態`/`補請假：已上課改請假`/`單堂標記請假`，皆為系統 cascade 作廢且作廢當下已沖回堂數或該堂未扣堂）且 `ClassSession.Status` 屬於 fillable（`attended/scheduled/completed/late`）→ 自動 resurrect（清 void 欄位、轉 `pending`、用新 payload 覆寫）；其他情境（手動作廢、真實取消 / leave）維持 409 拒絕。**新增系統作廢原因時，務必同步加入此白名單**（用 `in_array` 不要再寫死單一字串）。**`ClassSessionController` scheduled→attended/late 與點名寫入路徑也必須呼叫同一份 `restoreEligibleForSession`**，不可只靠老師重送 store（張韙 2026-08-14：attended→scheduled→attended 後老師端沒有草稿可點）。
- **測試必補**：`LearningRecordVoidedResurrectTest`：(1) cascade voided（一般請假）+ 堂次 attended → 200 + LR 復活 (2) 手動作廢（VoidReason 非白名單）仍 409 (3) 堂次仍 leave/cancelled 仍 409 (4) #146：`由已上調整狀態` + 堂次 attended → 200 + 復活 + `SessionDeducted=false`。
- **副作用提醒**：resurrect 後不可自動再扣 `RemainingSessions`（扣堂仍走 `LearningRecord approved → AttendanceEffectsService` 路徑）；本規則只是把卡關打開，不改業務語意。白名單原因在作廢時都已沖回堂數，resurrect→pending→核准會 net-correct 扣 1 堂。
- **2026-07-28 結構性補強**：架構稽核複查發現 `ClassSessionController::restoreVoidedLearningRecord()`（leave→attended 自動復活路徑）從未檢查 `VoidReason`，只要 session 曾經是 `leave` 現在轉回 attended-like，就無條件復活該堂任何已作廢 LR——與 `LearningRecordController::store()` 的白名單判斷各自維護，兩者可能漂移（同一類根因見 R83/R84、TD-060）。已抽出共用 `LearningRecordResurrectionPolicy::isEligibleForResurrect()`，兩處都改呼叫同一份判斷；`CourseLeaveCascadeService` 的請假撤銷復原（只認 `VoidReason='一般請假'`）維持原樣不動，因為那是刻意窄範圍（只復原「這次請假」本身作廢的記錄，非任意系統白名單原因）。

---

### R58. 禁止對 tracked 原始碼使用 `assume-unchanged` / `skip-worktree`（2026-05-24 #527 延伸）

- **觸發情境**：`CourseManagement.vue`、`branch-hygiene.sh` 被設 `assume-unchanged`（`git ls-files -v` 顯示 `h`），working tree 已改但 `git status` 乾淨 → #527 主任端 UI 未進 PR #530，本地 WIP 被 AI 誤判「已上線」。
- **根因**：`git update-index --assume-unchanged` 原設計給**本機暫時**加速大 repo diff，不是 team 工作流；GitHub／Google 等皆靠 **PR + CI** 看 diff，不靠隱藏 index。
- **強制規則**：
  - ⛔ 禁止對 `backend/`、`frontend/`、`scripts/`、`.github/`、`docs/` 下任何 tracked 檔設 `--assume-unchanged` 或 `--skip-worktree`。
  - 開工前／§B5 週例：`./scripts/git-index-audit.sh`（或 `git ls-files -v | grep '^[hs]'` 必須為空）。
  - AI 若 `git show HEAD:path` 與磁碟 `path` 不一致但 `git status` 無該檔 → **先** `git update-index --no-assume-unchanged path` 再繼續。
- **大廠對齊**：可見 diff + required checks（§B5）；本地藏檔 = 繞過 review gate，等同未審即改 production 路徑。

---

### R54. Bug 回報 `reporter-verify` 必須與 `show()` 共用跨分校授權（#378 延伸）

- **觸發情境**：2026-05-23 回報者對 `resolved` 單按「確認已修好」出現 HTTP 404；列表／詳情可開，但 `POST reporter-verify?branch_id=` 當前分校與回報分校不同時誤拒。
- **強制規則**：`reporter-verify`、`addComment`（回報者）等寫入路徑必須走與 `show()` 相同的 `canAccessBug`／`belongsToCampusForReporter`；不可只用 `resolveCampusIds` + `belongsToCampus`。
- **測試必補**：`BugReportApiTest::test_reporter_can_verify_resolved_bug_from_another_branch_with_branch_id`。

---

### R52. 代課／調課例外必須保留原 occurrence anchor（不可讓 `scheduled.original_schedule_id` 為 NULL）

- **觸發情境**：2026-05-17 in-app bug #108：吳艾潼 5/17 10:00 化學一對二已先調課、再追加代課給鄭翔祐；`schedules` 留下 `scheduled.original_schedule_id=NULL` 的代課 row，導致行事曆仍掛在鄒宇旻欄，但代課候選又把鄭翔祐算成已滿／衝堂。
- **根因**：單堂 exception 沒有穩定 anchor。Google Calendar / Microsoft Graph / CalDAV 都用 `recurringEventId + originalStartTime`、`seriesMasterId + originalStartTime` 或 `UID + RECURRENCE-ID` 對齊「原本那一堂」；AllTrue 對應欄位就是 `schedules.original_schedule_id`。
- **強制規則**：任何 `schedules.status='scheduled'` 且 `teacher_id != StudentClass.TeacherID` 的代課例外，都必須有非 NULL `original_schedule_id` 指向同課程同日的 `rescheduled` anchor；寫入路徑必須吸收並修補歷史 NULL anchor row，不可新增第二筆幽靈代課 row。
- **資料修復規則**：歷史資料只可用 `schedules:backfill-substitute-anchors --dry-run` 先列清單，再備份 `schedules` 表後 `--apply`；此 command 只可更新 `schedules.original_schedule_id` 與刪除同 anchor 的 ghost `rescheduled` row，不可碰 `ClassSession`、堂數或評量。
- **測試必補**：修改 `ClassSessionController::substitute`、`SubstituteService::collectTeacherBusySlotsWithCapacity` 或行事曆代課顯示時，必須覆蓋「先 pure reschedule、再 substitute」的 chained path，驗證不 409、不重複、不留下 NULL anchor。

---

### R45. 家長入口版本公告必須分眾（不可套用教職員 CHANGELOG／關鍵字推導）

**觸發情境**：2026-05-10 家長反映「版本更新太長、與家長無關」；2026-07-26 Founder 核准 B+：關鍵字自動標 `audience:parent` 仍會把主任／代課／帳務內部卡洗進家長首頁。

**根因（演進）**：
1. 早期：`notesForRole('parent')` 複製 director/teacher 全集。
2. 中期：以「請假|評量|帳務|課表…」關鍵字替日卡加 `parent` → false positive（日卡粒度 + 寬關鍵字）。
3. 詳情曾用 staff `summary`，與 teaser 不同源。

**強制規則（B+，2026-07-26）**：

- **家長更新唯一來源**：`docs/PARENT_UPDATES.yml` → `frontend/src/lib/parentUpdates.generated.js`（`npm run sync-release-notes`）。
- **禁止**從 `docs/CHANGELOG.md` 以關鍵字／bullet 推導家長內容；staff 卡 `audience` 僅 `teacher`/`director`。
- `notesForRole('parent')` 只回傳未過期的 explicit projection（`title`/`summary`/`details`）；**不得** fallback 到 staff summary／sections／items。
- 無家長更新時 `[]` 合法；`ParentPortal` 隱藏整塊「與您有關的更新」。
- 普通更新建議 `expires_at` = 發布後 30 天；首頁最多兩則。
- **需家長行動**（重新綁定／登入／付款／資料可見性）→ 通知中心／持續 Banner，不放更新卡，也不受 `slice(0,2)`／過期排序影響。
- 改 YAML 或產生器後：`cd frontend && npm run sync-release-notes`，**提交** generated 檔；CI `git diff --exit-code` 防漂移。
- 測試：`npm run test:release-notes`（空清單合法；禁 staff jargon 進 parent projection）。

### R85. 教職員「版本更新」必須顯式核准（不可由 CHANGELOG 自動發布）

**觸發情境**：2026-07-29 Founder 拍板：工程紀錄與使用者公告拆成兩個內容產品。既有 `changelog-to-release-notes` 自動刮字會造成日期亂序、「55 復活／IsContractException／Phase 3A」等一般人看不懂的卡。

**強制規則**：

- **教職員公告唯一來源**：`docs/STAFF_UPDATES.yml` → `frontend/src/lib/staffUpdates.generated.js`。
- **禁止**把 `docs/CHANGELOG.md` 自動投影當正式發布來源；CHANGELOG 僅可產生 `changelogDraft.generated.js` 供起草。
- `notesForRole(teacher|director|…)` 只讀 STAFF_UPDATES；排序權威＝`published_at` DESC（產生器強制 sort，不依賴 YAML／Markdown 順序）。
- 語言閘門 `scripts/lib/userFacingCopyGate.mjs`：偵測工程黑話／殘詞 → **fail**，不得再當自動改寫器。
- STAFF 檔 **禁止** `parent` audience；家長仍只走 R45／`PARENT_UPDATES.yml`。
- 預設 `importance: digest`（週摘要）；重大／需行動才 `major`／`action_required`。
- 操作指南：`docs/GUIDE_STAFF_UPDATES.md`。

### R86. Composable 的「鏡像測試」不算測試——沒 import 真正模組就攔不住 ReferenceError（P0 整頁空白）

**觸發情境**：2026-07-29 07:39 部署（#1409）後，主任回報課程管理頁**整頁空白**（外層 topbar／分校選單仍在，內容區完全沒渲染），所有角色、所有分校都一樣壞。

**根因**：`useCourseSessionsDisplay.js` 的 `return {…}` 物件末端引用了 `SESSION_NOT_OCCUPYING_QUOTA`——這個常數在重構時被搬進 `sessionOccurrenceFilter.js`（且未 `export`），但composable 自己的 return 忘了一起清掉。`CourseManagement.vue` 每次 `setup()` 呼叫 `useCourseSessionsDisplay()` 執行到這行就丟 `ReferenceError: SESSION_NOT_OCCUPYING_QUOTA is not defined`，整個 Vue 元件掛載中斷。

**CI 為何沒攔住**：唯一看似覆蓋這支 composable 的 `useCourseSessionsDisplay.occurrence.test.js`，檔頭其實寫明「Plain node assertions **mirroring** sessionOccurrenceFilter」——它是把過濾邏輯複製一份重新斷言，從未 `import` 真正的 `useCourseSessionsDisplay.js`。`vite build` 只打包不執行 composable 本體。兩者合計＝這個 return 陳述式從沒被任何自動化流程真的跑過一次。

**強制規則**：

- 任何 `use*.js` composable，只要有被頁面 `setup()` 直接呼叫，就必須有至少一個 vitest 測試**真的 import 並呼叫它**（如 `useRescheduleAndMakeup.test.js` 的寫法），斷言不拋錯 + 回傳 API 形狀正確。純邏輯的 node-assert 鏡像測試（`*.occurrence.test.js` 這類）只能當補充，不可視為對 composable 本體的覆蓋。
- Code review／PR 自查：composable 的 `return {…}` 物件裡每個識別字都要能在檔案內找到宣告或 import；`grep -n "^import\|^const\|^function"` 對照 return list 是最低成本的手動檢查。
- 已修復：刪除未使用、未宣告的殘留引用；新增 `useCourseSessionsDisplay.test.js`（CI `test:unit:cov` 既有 glob `src/composables/**/__tests__/**/*.test.js` 自動涵蓋，無需另外接線）。

### R87. `vite build` / dev-server 測試綠燈 ≠ 正式站真的部署到——`copy-to-backend.cjs` 是另一份獨立白名單

**觸發情境**：2026-07-29 #1512 把 Material Symbols Outlined 圖示字型從即時連 Google Fonts CDN 改為自架（新增 `frontend/public/fonts/material-symbols-outlined.woff2` + `@font-face` 指向 `/fonts/...`）。#1512／#1514／#1515 三個 PR 都用「真實 Vue 元件 + mocked API + 390/768/1440px 截圖」驗證過圖示正確渲染，`vite build` 也全綠，但正式站部署後全站圖示仍然顯示英文原名（`event`、`calendar_today`、`warning`…）。使用者反映「到處都是英文」才被發現——已經連續 3 次部署都受影響。

**根因**：正式站部署（`deploy.yml` SSH 到 Pi 後執行 `npm run deploy` = `vite build && node scripts/copy-to-backend.cjs`）用的是 `frontend/scripts/copy-to-backend.cjs` 這支獨立腳本，把 `dist_build/` 選擇性複製到 `backend/public/`——只複製寫死的 `ROOT_ASSETS` 清單（`manifest.json`／`logo.png`／icon 圖／`version.json`）+ `PUBLIC_DIRS`（原本只有 `['audio']`）+ `assets/`（hash 檔名的 JS/CSS）+ `index.html`。新增的 `fonts/` 目錄從未被列入任何白名單，`vite build` 本身雖然把 `frontend/public/` 完整複製進 `dist_build/`（含 `fonts/`），但這份完整輸出**從來沒有整個被部署**——只有白名單內的子集會被複製到 `backend/public/`。

**為何 CI／測試都沒攔住**：`vite.ui-foundation.config.js`（Playwright 視覺驗證用）與一般 `vite build` 都是直接讀 `frontend/public/` 或建置到 `dist_build/`，從來不經過 `copy-to-backend.cjs` 這個「部署時才跑」的第二層過濾。也就是說，全部驗證路徑測的都是「build 出來的東西對不對」，沒有一個測過「build 出來的東西是否真的會被複製到正式站 serve 的目錄」。這兩者是**兩份獨立的真相來源**，改 A 不代表 B 會同步更新。

**強制規則（未來在 `frontend/public/` 下新增任何目錄、且會被 CSS/JS 用絕對路徑 `url('/xxx/...')` 引用時必讀）**：

- 新增 `frontend/public/<newdir>/` 且有程式碼用絕對路徑引用（`@font-face` `src`、`<img src="/...">`、`fetch('/...')` 等）→ **同一個 PR 必須**把 `<newdir>` 加進 `frontend/scripts/copy-to-backend.cjs` 的 `PUBLIC_DIRS`。
- 驗證方式**不能只看** `vite build` 綠燈或 Playwright 截圖——這兩者都不經過部署腳本。必須額外執行 `node scripts/copy-to-backend.cjs`（對照已存在的 `dist_build/` 輸出）並確認 `backend/public/<newdir>/` 真的產生了對應檔案。
- merge 後除了看 CI／`deploy.yml` 綠燈，**必須額外對正式站該資源路徑 `curl` 確認回 200**（例如 `curl -I https://<prod-domain>/fonts/xxx.woff2`），不可只憑「deploy job 顯示成功」就當作驗證完成——deploy 綠燈只代表 SSH script 沒有 non-zero exit，不代表新資源真的到位。
- 一般原則：任何「本地/CI 建置產物」與「正式站實際部署產物」之間存在額外複製/過濾腳本的專案，該腳本本身就是一個需要被納入變更檢查清單的「白名單型設定檔」，跟 `.env`／`routes/api.php` 一樣，新增資源時要主動想到它可能漏收，而不是等使用者回報才發現。

**修復**：PR #1516（`PUBLIC_DIRS` 加入 `'fonts'`）。

**追加教訓（同日）**：PR #1516 merge、deploy 綠燈、正式站 `curl` 也回 200 之後，使用者手機 PWA 實測**仍然**顯示英文。根因是 `/fonts/material-symbols-outlined.woff2` 這個路徑**沒有內容雜湊**（不像 `assets/` 下所有 JS/CSS 都是 Vite 自動加雜湊檔名）——同一個 URL 在 bug 存在期間可能已被使用者裝置或 CDN 邊緣節點快取過失敗回應，事後把伺服器端修好，不保證所有已快取的用戶端會重新抓取；PWA「加到主畫面」在 iOS/Android 上更有獨立於一般瀏覽器分頁的快取分區，一般「強制重新整理」不保證清得到。**正確修法不是說服使用者清快取，是讓 URL 本身在內容改變時自動改變**：把字型檔搬進 `frontend/src/assets/fonts/`、`@font-face` 改用相對路徑讓 Vite 建置自動雜湊檔名（`material-symbols-outlined-D6tU34w1.woff2`），使其與其餘所有 bundle 資產享有同一套天然免疫快取的機制，同時也不再需要 `copy-to-backend.cjs` 的白名單特殊處理。**強制規則追加**：任何會被使用者裝置快取、且未來可能改內容的靜態資產（字型／圖示／PWA icon 等），一律透過 Vite 資產管線（`src/` 內以相對路徑 `import`／CSS `url()` 引用）取得自動內容雜湊，不要放進 `frontend/public/` 用固定檔名直通——`public/` 只留給内容本來就不會變、或本來就需要固定檔名的資源（`manifest.json`、`favicon` 等瀏覽器規範要求固定路徑者）。**修復**：同日追加 commit（`frontend/src/assets/fonts/`＋`styles.css` 相對路徑），已用真實 headless 瀏覽器驗證 `document.fonts` 狀態為 `loaded`。

**追加教訓 2（同日，同一個錯誤犯了兩次）**：squash-merge 的 PR（如 #1516）merge 後，continuation branch 若沒有先 `git fetch origin main && git checkout -B <branch> origin/main` 就繼續在同一個本機分支上疊加新 commit，本機分支祖先仍是「squash 前」的多筆原始 commit，跟 origin/main 上「squash 後」的單一 commit 內容相同但**物件不同**——GitHub 會回報 `mergeable_state: dirty`（假衝突：diff 內容其實一致，git 只是認不出兩段不同 commit 歷史代表同一份改動）。這件事在 #1517 開 PR 時發生過一次、已排除故障；**同一個 session 裡緊接著開 #1518 時又犯了一次**，因為在完成 #1517 的除錯後，沒有把「PR merge 後先重啟分支」這個動作變成每次的固定反射，而是回頭直接在舊的（尚未重啟的）本機分支上繼續加下一個 commit。**強制規則**：每次某個 PR 被 squash-merge、且還要在同一個 designated branch 上繼續做下一項工作時，**開新 commit 之前**一律先跑 `git fetch origin main && git checkout -B <branch> origin/main`（若有未推送的本機 commit，先 `git cherry-pick` 疊上去，勿用 `git merge` 硬併兩段歷史）。不是「遇到 dirty 才修」，是「每次 merge 後都預防性重啟」，才不會靠事後補救。

### R88. 「參考 star 的 repo」指真的去讀原始碼，`RFC_PLATFORM_OPTIMIZATION_FROM_STARS_2026.md` 只是索引不是替代品

**觸發情境**：2026-07-29 DirectorDashboard Wave A/B/C 全數依 `RFC_PLATFORM_OPTIMIZATION_FROM_STARS_2026.md` 的參考表（一行摘要，如「pacifio/ui → Dense ops UI：多表面、資訊密度」）產出設計方向，未實際讀過任何一個參考 repo 的原始碼。使用者事後追問兩次「你知道我叫你參考 star 的 repo 是什麼意思嗎」，才澄清：意思是真的去讀那些 repo 的實際內容，不是憑 RFC 文件裡別人（或前一個 agent）彙整過的摘要句子做設計判斷。

**根因**：RFC 文件本身承認自己是二手彙整（文件末 `Document control`：「Authors: Agent（Composer）依 Founder star 清單與既有 RFC/roadmap 彙整」），但先前的工作流程把它當一手事實使用——只讀一行「要學什麼」欄位就直接套用，從未驗證彙整是否準確、是否夠具體到能落地成程式碼層級的決策（例如圓角該用幾 px、一個 dashboard 該放幾個統計格）。

**強制規則**：當任務指示「參考 X repo」或指向一份「已彙整參考清單」的文件時：
- 不可只讀彙整文件的摘要句子就動手；必須 `git clone --depth 1`（大型 monorepo 用 `--filter=blob:none --sparse` 只 checkout 需要的子目錄，見下方指令）把 repo 的**真實原始碼／設計 token／規則文件**（如 `lessons.md`、`patterns.md`、實際 `.scss`／`.vue`／`.tsx` 元件）讀進來，用真實內容找出具體、可比對的落差（例如「這個 repo 的圓角只有 3/4/6/9999px 四種，我們寫死了 16px」），而不是憑一行摘要腦補設計判斷。
- GitHub MCP tool（`search_code`／`get_file_contents` 等）的 repo scope 綁定在本 session 的授權清單，讀取清單外的 repo（例如 star 清單裡的第三方開源專案）一律走 `git clone`（純 git 走 proxy 不受此限），不要嘗試用 `add_repo` 跨 owner 加（v1 不支援 cross-tier add）；直接打 `api.github.com` REST 也會被 proxy policy 擋（403），不是 GitHub 端問題。
- 找到的落差要能具體引用來源（哪個 repo、哪個檔案、哪一行規則），寫進 commit/PR/CHANGELOG，讓「參考了什麼」可稽核，而不是只寫「參考大公司軟體」這種無法驗證的空話。
- 讀完不代表照搬：仍要對照 `RULE_DESIGN_SYSTEM.md`／AllTrue 既有 token／既有互動語意（例如某清單是「點擊導頁」而非「打勾完成」，即使參考 repo 有現成的打勾 UI 也不該硬套，語意不同）。

**修復／落地案例**：Wave D（DirectorDashboard）——實際 clone `pacifio/ui`／`primer/css`／`carbon-design-system/carbon`（sparse）／`microsoft/fluentui`（sparse）／`vbenjs/vue-vben-admin`，用其中 `pacifio/ui` 的 `kitchen-sink/app/patterns/dashboard/page.tsx`（4 metrics max 規則）與 `skills/atlas/references/lessons.md` #16（圓角只能 3/4/6/9999px）兩項具體、可引用的真實規則，對照出 `progress-board` 6 格過多、`AtCard`/`AtMetric` 圓角寫死 12px 未接 AllTrue 自己既有 token 兩項落差並修正。

### R59. 扣堂改分鐘制權威後，`RemainingSessions` 是 ROUND_HALF_UP 衍生顯示值（#613）

**觸發情境**：2026-05-31 #613 落地「補課非標準時長按實際分鐘扣堂」；2026-07-19 延伸涵蓋**加長**補課（契約 2h、補課 3h）。

**根因 / 設計**：扣堂權威單位由「堂數」改為「分鐘」。權威來源＝`StudentClass.PurchasedMinutes/RemainingMinutes` + `session_deduction_ledger.minutes`；`RemainingSessions` 變成由 `ROUND_HALF_UP(RemainingMinutes / perSessionMinutes)` 衍生的整數**顯示值**（整數運算、無浮點）。

**強制規則（改扣堂/堂數顯示前必讀）**：
- **唯一權威扣堂路徑**＝`SessionDeductionService::recomputeCounters()`；分鐘換算 chokepoint＝`deductOnAttendance` → `resolvePartialMakeupMinutes`（`type=extra` 且時長 ≠ perSession 記實際分鐘；剛好完整時長傳 `null`＝整堂）。
- **補課非標準時長**（短於**或長於**契約每堂分鐘）走實際分鐘；正常課堂一律整堂。**禁止**擴大到非 `extra`；**禁止** clamp 回 perSession。
- 任何讀取端**不可**用 count-based observed 值覆寫 fractional 餘額；精確值用 `remaining_minutes`。
- 新的讀取端要顯示剩餘／已用堂數，一律讀 `LessonBalance::forCourses()`（共用方案回方案餘額，加總時同 `package_id` 只算一次）；自己讀欄位或相減會被 FIT-23 擋下（#6612）。
- `LessonBalance` 的 `remaining` 是 null＝不明，**不可** `?? 0` 或 `(int)` 當成剩 0 堂；低堂數提醒對同一 `package_id` 只發一次、冷卻期跟著方案算（#6612，`ReminderLessonBalanceTest`）。
- 共用方案成員的 `RemainingSessions` 是方案剩餘，`UsedSessions` 是該科已用：拿「購買 − 已用 ≠ 剩餘」當對帳條件，正常方案也會被列為異常。對帳前先用 `LessonBalance::forCourses()` 的 `package_id` 排除成員（#6612，`DormantPlanBalanceTest`）。
- `reverseForSession` 必須沖回對應 deduct 的 `minutes`。
- ⚠️ `PackageDeductionService` 尚未分鐘感知（TD-059）。預付包堂加長補課扣 entitlement 分鐘 ≠ 自動加收現金（Charge 見 §R76）。

**測試**：`SessionDeductionMinutesEngineTest`、`PartialMakeupDeductionTest`（90／120／180 分）。

---

### R76. 單堂改時段費用：前後端必須同一套 session／hour 規則（F7）

- **觸發情境**：2026-07-19 主任／老師回報「兩小時收費、排三小時，費用與總時數不會自動扣」；調查發現畫面文案與後端寫入不一致，讓人以為系統壞了。
- **根因**：`SessionEditModal`／SmartCalendar 已依「按堂固定／按時比例」說明，但 `ClassSessionController::syncSessionChargeForTimeChange` 曾對 session mode 仍用 `Rate × actual/standard` 縮放，且 hour mode 文案寫「不會改總費用」卻會改 `StudentClass.Charge`。
- **強制規則**：
  - session mode：`session_charge = round(Rate)`；時段調整**不得**因時長產生新 Charge delta（僅修正舊偏差）。
  - hour mode：`session_charge = round(Rate × actual_minutes / 60)`；儲存後**必須**把 delta 寫回課程總費用；前端文案不得寫「僅供參考／不改總費用」。
  - 改計費分支時前後端與 `ClassSessionChargeTest` 必須同 PR 對齊；詳見 Archive §單堂費用固定。
- **與扣堂分工**：預付包堂 entitlement 的加長／縮短補課扣分鐘見 §R59；本條只管 Charge，不可把「扣堂分鐘」誤當「立刻加收現金」。

---

### R77. 請假順延必須依目標星期對齊契約時段（多星期不同鐘點）

- **觸發情境**：2026-07-19 老師回報「三 5–7、六 10–12，請了三，六會變成 5–7」。
- **根因（Fact）**：`CourseLeaveCascadeService::shiftAndAppendAfterLeave` 只改 `SessionDate`、保留原列 `StartTime`/`EndTime`。多星期契約日期往前推後，異星期鐘點會落到錯誤日期。
- **強制規則**：順延／撤銷／append 後必須對齊目標日契約 `week*/time*`；`IsContractException=1` 不重寫；歷史漂移用 `repair:leave-cascade-slot-times`（預設 dry-run）。
- **2026-07-19 Founder**：禁止對 dry-run 96 筆直接 `--execute --force`；改主任可審核 CSV／明確 `--session-ids` 執行。Closeout：`docs/incidents/leave-cascade-slot-times-closeout-2026-07-19.md`。
- **測試必補**：`LeaveCascadeMultiWeekdaySlotTimesTest`、`RepairLeaveCascadeSlotTimesTest`。

---

### R78. 評量 nightly backfill 不可把「作廢列」當成已有有效評量（#1078）

- **觸發情境**：2026-07-19 business digest `dq_attended_no_LR=3`（enforced #1078／#1080 應為 0）。老師無法填已上課堂次的評量。
- **根因（Fact）**：digest／`bugs:verify-reproductions` 只認 `VoidedAt IS NULL`；`LearningRecordBackfillService::createPendingForSession` 卻用任意列 `exists()` 即跳過。請假 cascade 作廢後若堂次已回到 attended，unique(`ClassSessionID`) 禁止新建，nightly job 永遠清不掉缺口；`ensurePastRecords` 已有 un-void，兩路徑漂移。
- **強制規則**：create／restore 必須共用 `LearningRecordBackfillService`；已上（attended／completed／late／absent）且僅有作廢 LR → **in-place restore**；leave 堂次作廢列不得 resurrect；禁止為同一 ClassSession 再 INSERT。
- **測試必補**：`LearningRecordBackfillMissingTest::test_backfill_restores_voided_lr_for_past_attended_session`。

### R79. 前端不得在後端 API contract 未進 main 前改打新路徑（收據 404 / #1197）

- **觸發情境**：2026-07-21 帳務中心點「收據」一律「請求失敗（404）」。`ReceiptModal` 打 `/api/v1/receipts*` 與 campus `legal-info`，但 production 僅有 `GET /api/v1/payment-reports/{id}/receipt`。
- **根因**：PR #1197（commit `f73177a9`）以「P0 前端」單獨 merge，假設 Receipt domain 後端已存在；後端從未進 main → 全分校收據入口路由層 404。同批 `BatchInvoiceModal` / `OverdueBucketsPanel` 亦為孤兒前端。
- **強制規則**：
  - 前端改呼叫新 API 的 PR，必須與後端 route／controller／migration **同 PR 或後端已在 main**；禁止「前端先上、後端後補」。
  - 收據查看唯一合法路徑（hotfix 後）：`GET /api/v1/payment-reports/{reportId}/receipt`；response 只可使用真實欄位，經 adapter 映射 UI，禁止偽造法定欄位或半套 stub route。
  - 錯誤必須分類：403 權限／跨校、404 找不到核帳、422 尚未核帳；不得一律「請求失敗（status）」。
  - 完整 Receipt domain（immutable snapshot／PDF／void／legal-info）屬 T3，另開 PLAN／ARCH／SEC，未經批准不得實作。
- **測試必補**：`ReceiptModal.test.js` endpoint contract（禁止 `/api/v1/receipts*`）、success／403／404／422、**invalid reportId fail-fast（禁止 NaN URL）**、切換 reportId 不殘留上一筆；`TuitionCollectionReceiptEntry.test.js` 確認入口只傳 `report-id`。**禁止**用 `describe.skip` 留置已廢棄的 `/receipts` 規格測試——應刪除或移入 T3 PLAN 文件。
- **產品語意**：T3 完成前 UI 標題用「電子收據／收款收據」，勿用「正式收據」暗示 legal snapshot／PDF／void 已完備。

---

### R71. 調課不可由前端串三次寫入並吞掉最後一步錯誤

- **觸發情境**：2026-07-18 學生戊 7/14 未上課，但課程管理顯示「已上」且待點名／評量仍存在；應改至 7/18 13:00–15:00。畫面可同時出現原日已上、另一時段取消與待處理，無法判斷是系統或人工作業。
- **根因**：三個前端入口先後寫 `rescheduled`、`scheduled`，再呼叫 `reschedule-session`；最後一步曾 `.catch(() => {})`，即使 ClassSession 沒移動仍關 modal 並顯示成功。這是 F1 狀態收尾缺口，並與 R13/R43/R47/R52 的多來源漂移同族。
- **強制規則**：調課必須由單一後端 domain service 在同一交易更新 schedule chain、ClassSession 與衍生評量／點名／扣堂；前端不得直寫兩張 schedule 後自行補償。只有 API 明確回 `committed=true` 才能顯示成功。
- **定位規則**：必傳 `old_date + old_start_time`；同課程同日多堂時不可 date-only 猜第一筆。相同請求重試必須冪等，不可新增第二個 anchor/target。
- **稽核規則**：判斷誤點或系統問題時，先看 `StudentSingIn.RecordedByUserID/recorded_by_name/MDT`；有人員即人工登記，NULL 則屬系統／刷卡路徑，再對照 `schedule_audit_logs.operator_id + old_data/new_data`。
- **測試必補**：成功時四類資料一起提交；晚期 slot conflict 時 schedules 必須為 0 且 ClassSession 原位；相同 payload retry 仍只有一組；前端收到 2xx 但無 `committed=true` 仍視為失敗。

- **延伸（2026-11-18／#5404 前置）**：一般新增／沿用 `scheduled` 也不可先提交 Schedule 才補 ClassSession。原生 student／metadata／occupancy 鎖與整個寫入投影須在同一個有界重試交易；投影或沿用更新失敗時，全部回復。afterCommit 觀察點必須已看見投影，不可把已移除的中間缺口當測試契約。保留跨日 anchor 的既有例外；測試見 `ScheduleStoreAtomicProjectionTest`、`SubjectCreditConcurrencyTest`。

- **延伸（#6468）** 調課提案與筆記只屬於打開畫面時的帳號和分校。切換後拒絕晚到回覆及舊操作。確認時在交易內重核每堂課的學生現屬分校，任一不合就整組不動。刪除要等伺服器明確確認，結果不明只重讀。以 `RescheduleChainTest` 和 `calendar-reschedule-cache-528.spec.js` 守住跨校及切換帳號案例。

### R72. 已取消 ClassSession 不得讓 schedules.scheduled 例外繼續佔用代課老師

- **觸發情境**：2026-07-18 in-app #203／GitHub #1296：主任代課時挑選器顯示老師「已滿／衝堂」，但該時段僅有 `schedules.status=scheduled` 例外 row，對應 ClassSession 已全部 `cancelled`。
- **根因**：取消／結算／去重等寫路徑取消 ClassSession 時未收尾 linked schedules 例外（F1）。`SubstituteService`／`ScheduleGuardService` 無條件信任 `schedules.status=scheduled`，假佔用永遠卡住代課。
- **強制規則**：讀取老師佔用時，若同 `student_course_id + 日期 + HH:MM` 存在 ClassSession 且全部為 cancelled／leave／leave_adjusted／excused，該 scheduled 例外必須剔除。無 ClassSession 證據的 row（補課 R13）仍為真實佔用。
- **寫入側後續**：永久解法仍需 cancel 路徑 cascade 關閉 schedules 例外；讀側過濾不可省略，否則歷史殘留會再炸。
- **測試必補**：stale 例外 → availability 不 busy 且 substitute 成功；active ClassSession 例外仍 busy；無 ClassSession 的 makeup schedule 仍 busy。
- **延伸（2026-08-17 / in-app #238 / GitHub #1885）**：二次同日調課會在中間時段留下 `scheduled` 殘影；同 key 沒有 ClassSession，R72 原規則會當成 R13 補課而佔用。若同課程同日已有 **active** ClassSession（其他 HH:MM），該殘影必須剔除。見 §R114。

### R73. 跨老師拖曳的 domain intent 優先於日期／時間，寫入必須 atomic 或可證明補償（in-app #201/#202）

- **觸發情境**：主任把歷史單堂從原老師 17:30 拖到代課老師 18:00，畫面曾走一般調課而非代課；重試後留下多筆 `rescheduled` marker、NULL anchor 與取消目的堂，但實際授課老師仍未完整轉移。
- **根因**：跨老師判斷錯綁「同日＋同整點」UI 條件；compatibility QueryBuilder 的 `.select()` 把 mutation 重設成 GET；前端又把 Laravel direct-object response 當 `{ data }` 讀取而丟失 anchor。Legacy 調課先後寫兩筆 `schedules` 再移動 `ClassSession`，卻未檢查最後 response，造成部分成功與 stale retry 放大。
- **強制規則**：
  - calendar drop 只要 `target_teacher_id != effective_teacher_id`，一律由 atomic substitute workflow 擁有；日期／時間是否改變只是同一 operation 的選填參數，不可降級成 plain reschedule。
  - mutation 後需要回傳 row 時，adapter 必須保留原 HTTP method，並把 Laravel direct object 正規化成一致的 `data`；`.insert().select().single()`／`.maybeSingle()` 必須有 contract test。
  - `rescheduled` marker 的 idempotency key 至少為 `student_course_id + schedule_date + start_time`，以 parent course row lock 序列化；清除舊重複 anchor 前必須先把 descendant `original_schedule_id` 重掛到保留列。
  - 優先使用單一 DB transaction。若仍有 legacy 兩階段 flow，第一階段不可先物化 cross-date destination `ClassSession`；第二階段 422 只補償本次 `write_disposition=created` 的 row，network/5xx 結果不確定時不得猜測刪除；缺 token 必須零寫入 fail-closed。
  - 同一課程同日多堂時，查找與移動必須帶 `old_start_time`，不可 date-only 猜堂次。
- **測試必補**：跨老師＋改時間 routing、歷史同日 correction、mutation-return adapter、重試 idempotency＋descendant re-anchor、cross-date 不預建 ghost ClassSession、最後 move 422 精準補償，以及 production build。

### R74. 代課衝突檢查必須排除「同一學生」既有佔用（續約雙軌自撞）

- **觸發情境**：2026-07-18 in-app #203（R72 後仍回報）：沈宇璿換代課給鄭翔祐，7/18 13:00 顯示衝堂。Production 同時存在舊約 cancelled ClassSession + 續約 scheduled 例外（schedules #6034/#6079），代課老師已是續約列的 `teacher_id`。
- **根因**：`ScheduleGuardService` 已支援 `exclude_student_id`，但代課 POST／availability 未傳入；availability 亦不接受該參數。挑選器把「同一學生」續約佔用當成他人衝堂。
- **強制規則**：
  - 為學生 S 指派代課時，availability 與 capacity／跨分校檢查必須 `exclude_student_id=S`（或等價排除 S 的 schedules／ClassSession）。
  - 其他學生的佔用不得被排除。
  - R72 stale 過濾仍必須保留；本規則解決「非 stale、但是同一學生」的假衝堂。
- **測試必補**：`SameStudentExcludeBusyTest` — exclude 後 13:00 不 busy；substitute 成功；其他學生佔用仍 busy。

### R75. 請假順延 vacated 預覽（in-app #204）— SUPERSEDED 2026-07-26 by §R82

- 舊一般 leave SHIFT/vacated week 語意已廢止；vacated 僅剩 explicit pause。
- Preview/apply 仍須同源。歷史 vacated → PR2 `repair:leave-vacated-weeks`。

### R82. 堂數制一般請假保留未來日期、只補尾堂（Founder Decision 2026-07-26）

- 一般 leave：標 leave、不移未來日期、尾端最多 append 一堂；`vacated=[]`。
- Explicit pause：`applyExplicitCoursePauseShift` / preview `policy=SHIFT_FUTURE_DATES_APPEND_TAIL`。
- 歷史 silent vacated week：`php artisan repair:leave-vacated-weeks`（預設 dry-run；runbook `docs/runbooks/REPAIR_LEAVE_VACATED_WEEKS.md`）。
- 測試：`test_count_based_leave_keeps_*`；`LeaveKeepDatesAppendTailTest`（repair dry-run／apply idempotent）。
- **產品規格教訓**：測試與文件只能證明符合既有規格，不能證明規格正確；營運一致反對時必須升級 Founder Decision，不可用舊測試關閉問題。

### R83. 原子調課必須標記 IsContractException（否則 realign 拉回契約時段）

- **觸發情境**：智慧行事曆／課程管理「調課」把單堂從契約時段（例週五 20:00）改到非契約時段（15:00），畫面曾正確；重整或課程「編輯→儲存／同步堂次偏移」後又回到 20:00。截圖常見同日同時出現 15:00 例外卡與 20:00 實體堂。
- **根因（F1 / #556 缺口）**：`PATCH class-sessions` 改時間會設 `IsContractException=1`，但 `RescheduleSessionService`（`ensure_schedule_exception` 原子調課）只移動 `ClassSession` 時段、**未**標記例外 → `schedule_drift` 誤判 → `force_partial_rebuild`／`syncFutureScheduledSessionTimes` 把堂次 realign 回 `StudentClass.week/time`。
- **強制規則**：任何把 occurrence 移出契約 weekday+clock 的寫入路徑（含 `reschedule-session`）必須呼叫同一套 contract matcher 設／清 `IsContractException`；改回契約時段則清 0。禁止只靠前端 schedules 例外撐顯示。
- **資料修復**：已遭 realign 的個案需對照 `schedule_audit_logs`／`schedules`（rescheduled→scheduled chain）確認目標時段後，再以批准的 repair 把 `ClassSession` 移回並設 flag；不可盲目整批。
- **測試必補**：`RescheduleMarksContractExceptionTest` — 原子同日 20:00→15:00 後 flag=1，且 `force_partial_rebuild` 後仍為 15:00。
- **後續結構性修復見 §R84**：本條的「強制規則」當時只能靠每個寫入路徑自己記得呼叫 matcher，事後 grep 全庫發現至少 3 個既有重複實作（`ClassSessionController`／`StudentClassController` 加課／`RescheduleSessionService`）與 2 個完全沒接的缺口（`SubstituteController` 代課復原、`ClassSessionContractReflowService`）。R84 把這個不變量搬進 `ClassSessionObserver`，不再依賴人（或 AI）記得。

### R84. IsContractException 不再靠呼叫者記得——搬進 ClassSessionObserver 結構性保證（R83 根治）

- **觸發情境**：R83 修完 `reschedule-session` 這一個路徑後，複查全庫發現同一個 bug class（「移動 ClassSession 時間卻忘記同步 IsContractException」）在寫這個 PR 之前已經以 3 種略有差異的複製貼上形式存在（PATCH class-sessions、加課 add-session、原子調課），而且另外兩處會動到 ClassSession 時間的寫入路徑（`SubstituteController` 代課撤銷還原時間、`ClassSessionContractReflowService::move()` 本身）完全沒設這個 flag，只是「目前唯一呼叫者剛好有先篩掉」才沒出事——換句話說，下一個新寫入路徑（含 AI 新增功能時）只要忘記呼叫，同一個症狀會用新的樣貌回來，而且舊測試不會發現，因為舊測試只覆蓋既有路徑。
- **根因**：這個不變量（「ClassSession 時間吻不吻合契約」）被當成「每個呼叫者自己記得算」，而不是「model 層自動保證」——衍生欄位（derived column）的一致性不該依賴呼叫端紀律。
- **修復**：把計算搬進 `ClassSessionObserver::saving()`（`ClassSession::observe()` 已註冊、原本就用來寫 `ScheduleAuditLog`）。任何 `ClassSession->save()`，只要 `SessionDate/StartTime/EndTime` 有變動、且該次寫入沒有明確指定 `IsContractException`，就自動用 `ContractScheduleMatcher::applyExceptionFlag()` 重算並覆蓋；若呼叫者在同一次寫入明確指定了 `IsContractException`（例如 `ExceptionWorkflowController` 確認候補時段時強制標記例外），尊重明確意圖、不覆蓋。
- **同時刪除的重複實作**：`ClassSessionController::syncContractExceptionFlag/sessionMatchesContract`、`StudentClassController::sessionMatchesContract`（含 add-session 的手動重算區塊）、`RescheduleSessionService` 對 `ContractScheduleMatcher::syncExceptionFlag` 的顯式呼叫——全部改由 Observer 自動處理，`ContractScheduleMatcher` 只剩一份 `matchesContract()`／`applyExceptionFlag()`。
- **強制規則**：未來任何會改到 `ClassSession.SessionDate/StartTime/EndTime` 的新程式碼，**不需要、也不應該**自己呼叫 contract matcher——只要走 Eloquent `->save()`，Observer 會自動處理。唯一要小心的是若用 `DB::table('ClassSession')->update(...)` 繞過 Eloquent（例如某些 repair command 的批次更新），Observer 不會觸發，仍需手動確認契約吻合狀態。
- **測試**：`ClassSessionObserverContractExceptionTest` —— 直接對 model 做 plain attribute assignment + save()（刻意不經過任何 controller/service），驗證 flag 自動設起/清除；驗證明確指定值不被覆蓋；驗證非時間欄位變動不誤觸發。既有 `StudentClassScheduleDriftExceptionTest`／`RescheduleMarksContractExceptionTest` 全數維持通過（行為不變，只是計算的地方換了）。

### R80. 排課摘要「補登已上（堂）」不可用 dates.length

- **觸發情境**：新建課程 modal 同日兩個固定時段；補登 3 天其中兩天雙時段時，摘要顯示 3、實際應為 5；未排／總堂數仍正確。
- **根因**：摘要用 `confirmedDates.length`（天數），內部 `manualSessionCount`／submit 已按時段展開。
- **防再犯**：摘要與 `session_plan` 必須共用 `schedulerSessionExpand`；顯示用「X 堂（Y 天）」；測試鎖定 summary count = confirmed plan rows；後端 batch 雙時段 confirmed 建 2 筆 ClassSession。
- **測試**：`frontend/src/lib/schedulerSessionExpand.test.js`；`ClassSessionBatchApiTest::test_confirmed_session_plan_dual_slot_same_day_creates_two_class_sessions`。

### R81. 家長請假不可雙寫 Notifications（Action Inbox B-lite + D）

- **強制**：請假真相=`exception_workflows`；唯讀 ActionInbox；禁雙寫 Notification。Badge=`badge_total`；紅燈僅 `urgent_total`；空 campus_ids 對非 super_admin **fail-closed**。 Fail-soft 僅同 authorization scope。
- **測試**：`ActionInboxApiTest`（零校區/未授權 403、pagination 51+、DTO、結案消失、老師 403、count）。
- **決策**：`docs/archive/cursor-plans/action-inbox-b-lite-d_2026-07-22.md`

---

### R167. 只列編號、只給數字，也會透出別校的狀態：關聯先看「是誰的」，不看對方狀態（#6634／#6642，2026-12-25）
- 分校條件只管「列」屬於哪一校。同一列若沿著舊連結（方案、帳單、收據、點名、評量、扣堂）去讀別的學生的紀錄，那一列出不出現、數字是 0 或 1，就等於說出對方的狀態。同一張 PR 因此被退回兩次，接著那張又一次。
- 規則：給單一分校看的檢查，連到別的學生的紀錄先排除或標不明；判斷只用歸屬（`StudentID`／`CampusID`），不可用對方的狀態或日期。被排除的筆數也不要回傳。
- 共用的重算（`batchExpectedUsedSessionDiagnostics`）是全域口徑，會跟著連結走；拿來給單一分校看時，要先用 `SessionDeductionMismatches::foreignEvidence()` 擋。
- 一筆紀錄可能有三個主人：紀錄自己寫的學生、合約的學生、堂次的學生；兩兩都要比，堂次是空的或已不存在也要比（只比合約和堂次又被退回一次）。
- 測試寫法：翻轉別校紀錄的狀態和日期，斷言本校整份回傳完全相同，再斷言全域數字真的有變（證明比對不是空的）。見 `DataChecksTest::test_the_answer_does_not_change_with_another_campus_*`。

## 模組對照索引（改特定模組前讀 Archive 對應條目）

> 改下列模組前，**先回本檔 §復發家族** 認領對應 F1～F16（狀態收尾/月結續期/排課生成/共用堂數/行事曆合併/輸入邊界/繳費雙真相/佔位多來源/事件沒人接/回報缺線索），再讀以下細項。

| 模組 | 必讀條目（在 Archive） |
|------|----------|
| 堂數 / 扣堂 | §2026-04-17 繳費日期、§單堂費用固定、**§R59（分鐘制權威：RemainingSessions 為 ROUND_HALF_UP 衍生值，讀取端勿用 count 覆寫 fractional）**、§R70（對帳面板唯讀＋真實 API contract test）、**§R76（單堂改時段費用前後端必須一致）** |
| 繳費 / 學收 | §繳費狀態 paid_at、§歷史課程漏算、§催繳名單六狀態、§幽靈課程、§R30（帳務入口共用 AR ledger）、**§R76（session／hour 費用文案與 Charge 寫入）**、**§R79（收據前端不得超前後端 contract；合法路徑=payment-reports/{id}/receipt）**、**#1827／RFC_REPORTED_PAID_ACCOUNTING_SPLIT（行政已回報 ≠ Paid；收據僅 confirm 後）**、**§R115（堂數制↔月結轉換封存未入帳、禁止沖銷已確認收款）**、**§R117（帳務中心收據 API 不可 require_pin 而前端無輸入框）**、**§R118（收據流水必須標班型／0元原因／首堂來源，禁止只寫尚未排課）** |
| 薪資 / 併堂 | §兼職薪資 concurrency、§同層級併堂 v1.4、§契約時長為準 |
| 代課 / 調課 | §代課Undo通知、§合併Undo還原時間、§雙層防護重複行、§atomic transaction、§R13（補課 schedule 不建 ClassSession）、§R39（代課評量權限需匹配時段）、§R43（調課目標 scheduled 例外以 anchor 去重）、§R44（代課顯示不可讓原老師 stale row 搶贏）、§R46（主任評量列表授課老師須與 effective 代課一致）、§R48（代課點名權限必須以時段級 effective teacher 為準）、§R52（代課 scheduled 例外不可缺 original_schedule_id anchor）、§R71（調課單一交易＋前端 committed gate）、§R83（原子調課必須標記 IsContractException）、**§R84（IsContractException 搬進 ClassSessionObserver 結構性保證）**、§R72（cancelled ClassSession 不得讓 scheduled 例外佔用代課老師）、**§R114（同日二次調課中間 scheduled 殘影不得佔用）**、**§R116（混班型剩餘依被代課班型）**、§R73（跨老師 gesture 必走 atomic substitute；legacy 兩階段精準補償）、§R74（代課衝突排除同一學生續約佔用） |
| 請假 / 順延 | §R29、**§R82（KEEP dates+append）**、§R75（SUPERSEDED）、§R77、§R81、**§R109（結案不可吃掉請假順延尾堂）** |
| 評量 / 家長回饋 | §同天多堂課 buildEvents、§請假後不填評量、§R17（ownership 先於狀態判斷）、§R19（mark-read 不可更新 updated_at）、§R32（停用課程已上課評量不可消失）、§R39（代課評量權限需匹配時段）、§R46（主任評量列表授課老師須與 effective 代課一致）、§R65（新增 session 狀態值必須同步全部消費端；leave 家族用集合判斷）、**§R78（nightly backfill 須 in-place restore 作廢評量，不可把 voided 當已有）**、**§R110（課程管理已上堂數須與日期晶片同源）**、**§R112（預排不可佔第 N 堂）**、**§R146（送出後須「已送出待審」；`missing` 字串不可擋 LR 列表狀態）** |
| 效能 / Eloquent 事件 | **§R113（ClassSession creating/updating 禁逐筆 StudentClass exists；請求內一次載入已結清課程 ID）** |
| 家長入口 UI / `releaseNotes` | §R10、§R11、§R18、§R38、§R45（家長卡僅 `PARENT_UPDATES.yml` 顯式投影 + `sync-release-notes`）、**§R85（教職員卡僅 `STAFF_UPDATES.yml`；CHANGELOG 不得自動發布）** |
| 課表回報 | §2026-04-17 回報系統（14 條禁止項） |
| 排課 | §start_time 格式、§智慧排課誤標取消、§R25（請假優先於 scheduled 例外）、§R29（請假不可 fallback 只寫 schedules）、§R43（調課目標 scheduled 例外以 anchor 去重）、§R44（代課顯示不可讓原老師 stale row 搶贏）、§R47（rescheduled 幽靈不可蓋掉同日 ClassSession）、§R49（同學生同時段去重不可用 StudentClassID 當唯一 key）、§R50（行事曆載入不可 REST 成功後再跑 fallback）、§R69（bulk reflow 先 snapshot schedule IDs，禁止 mutable natural key 連鎖更新）、§R71（mutation contract／slot idempotency／兩階段補償）、**§R80（排課摘要補登堂數≠天數；須與 session_plan 同源 expand）**、§R83（調課後 IsContractException 防 realign）、**§R84（IsContractException 結構性保證，不再靠呼叫者記得）**、**§R116（混班型剩餘依即將加入班型；禁止較嚴上限蓋一對三）** |
| 出缺勤 / 分校隔離 | §SEC-001、§分校隔離後端強制、§R12（查詢日期寫死今天）、§R14（submitQuickAttend 缺 StudentID）、§R15（出勤頁預設只顯示今天，歷史到班紀錄不可見）、§R16（`script setup` const TDZ 初始化順序 → 整頁空白）、**§R86（composable return 引用未宣告識別字 → ReferenceError 整頁空白；鏡像測試攔不住）**、§R33（老師每分校 RFID 優先）、§R36（個別資料有課但老師今日名單缺漏）、§R40（點名扣堂不可只用 ClassSessionID 防重）、§R41（補請假不可只用課程+日期找堂次）、§R42（行事曆堂次顯示老師不可被舊評量老師覆蓋）、§R48（代課點名權限必須以時段級 effective teacher 為準）、§R71（請假寫入即封閉 interval；禁止留待隔夜 repair）、**§R107（projected 堂次必須帶 branch_id；教師首頁禁 Branch #N）**|
| 月結制 / 加購 / 多科固定時段 | §b3 inactive 歷史、§b4 加購分流、§R21（堂數制加購是新批次）、§R22（月結詳情不可只依賴 ClassSession）、§R23（推算日期不可成為 dead-end chip）、§R24（多科固定時段優先走一般課程）、§R26（月結續報與堂數額度不可混在同一語意）、§R38（家長端繳費提醒不可套主任續課提醒）、**§R130（去加購必須同時認 `id` 與 `existing_course_id`，禁止靜默關閉）** |
| routes/api.php | §AI 靜默回退路由（改前必讀完整檔案 + route:list） |
| 備份 / nightly | §nightly 覆蓋修正、§備份還原演練、§R34（備份新鮮度不可只看 mtime）、§R71（repair 與 producer prevention 分離；同日全日期 health aggregate） |
| Bug 回報 / 附件存檔 | §R11 storage symlink（Archive）、§R51（分診前必查 attachments + reporter 歷史 + 跨分校）、§R53（上線後必回 in-app）、`docs/CHAT_BUG_SYSTEM.md` §3.6–§3.7、**§R108（utf8mb3 姓名 LIKE 禁 4-byte）**、**§R111（課程備註長度 TEXT+422，禁 SQL 500）** |
| Git / PR 工作流 | §R58（禁止 assume-unchanged 藏檔）、`scripts/git-index-audit.sh`、Epic #535 Phase 0、**§R87 追加教訓 2（squash-merge 後繼續在同一 designated branch 開下一個 commit 前，一律先 `git fetch + checkout -B <branch> origin/main` 重啟，勿等 `mergeable_state: dirty` 才修）** |
| Migration / schema drift | §R63（未合併分支的 migration 禁上 production；drift 修復＝port 回 main＋drift 測試） |
| 前端 UI 參考 star repo / RFC 落地 | **§R88（「參考 star 的 repo」＝真的 `git clone` 讀原始碼，`RFC_PLATFORM_OPTIMIZATION_FROM_STARS_2026.md` 的一行摘要只是索引不是替代品；落差要能具體引用來源檔案/規則）** |
| 前端 UI 遷移（樣板頁／換元件） | 遷移 PR 必須用真實瀏覽器、真實中文資料（2–4 字姓名、長科目名、20 列、可選與不可選的列混合）在桌面與手機寬度、且每一個字級設定（標準／大）看過；只看程式碼或 CI 綠不夠（in-app #541／#542／#543：`overflow-wrap:anywhere` 與 grid 欄寬讓姓名欄縮成一個字寬）。新樣板頁把一個固定資料加進 `frontend/e2e/ui-foundation-layout-guard.spec.js` 的 `PAGES`（必跑 ui-foundation job）。姓名一律不逐字折行（`whitespace-nowrap` 或 `word-break:keep-all`＋最小寬度）、表格欄寬穩定、勾選欄固定保留 |
| 部署 pipeline | §R62（deploy 必須 fetch fail-fast + reset 到 CI `head_sha` 並校驗 HEAD；禁止 `reset --hard origin/main` 靠 stale tracking ref 靜默出貨舊版；Pi repo config 出現 `http.sslbackend=schannel` = 已被 Windows 工具污染，先 unset）、§R67（SSH script 關鍵步驟失敗必須標紅；migration 失敗不得吞成綠燈）、§R68（排程任務上線必須驗證 schedule:run driver 存在；證據=執行 log 而非 schedule:list）、**§R87（`copy-to-backend.cjs` 是獨立白名單；新增 `frontend/public/` 子目錄必須同步加進 `PUBLIC_DIRS`，且驗證需實際跑複製腳本＋正式站 curl，不能只看 `vite build`／dev-server 截圖）**、**§R106（具名 DB principal 輪替時 username/password 必須同源，禁止 production `.env` 密碼配寫死帳號）** |

---

> 新增事故：請直接寫到 [AI_REGRESSION_LESSONS_ARCHIVE.md](archive/AI_REGRESSION_LESSONS_ARCHIVE.md)，並更新上方黃/紅線（若升級為通用規則）。

### R18. 家長入口 sibling 偵測必須驗證 LINE user ID 格式

**觸發情境**：2026-04-25 家長登入看到 7 個不相關學生可切換

**根因**：2026-04-16 backfill migration 把 `Student.LineID` 直接複製進 `student_line_bindings`，
未驗證是否為有效 LINE user ID 格式（U + 32 hex）。多個不同分校的學生共享同一 LineID（舊系統錯誤資料），
造成跨家庭 PII 洩漏。

**強制規則**：
- `StudentLineBinding` 查詢用於 sibling 偵測前，必須 `.filter(fn($id) => isValidLineUserId($id))`
- backfill migration 複製 `LineID` 欄位時，必須加 `AND LineID REGEXP '^U[0-9a-f]{32}$'` 條件
- 同一 `line_user_id` 出現在多個不同 `CampusID` 的學生 = 資料錯誤，不得作為 sibling 群組

**修復**：PR #74 (code guard) + PR #75 (data cleanup migration)
### R89. Billing read model 與批次 mutation 必須使用同一個 explicit selection contract

- **事件**：2026-08-01 in-app #212/#213。帳單列表沿用 `Invoice.TotalAmount`，課堂頁卻依 `ClassSession` 顯示實際堂次；批次核准則遺漏 `ids`，後端依篩選條件核准整批資料。
- **根因**：同一個業務動作由多個 controller/UI 自行推導數字或範圍，缺少 canonical read DTO 與 fail-closed mutation contract。
- **規則**：月結帳單讀取必須帶 `billing_period`，回傳 stored/computed/source/discrepancy；批次 mutation 必須要求 distinct explicit IDs，server-side 完整比對後才進 transaction。
- **驗收**：所有 batch response 的實際變更數量必須與 request IDs 相等；帳單畫面必須能呈現「堂數 × 單價 = 金額」及差異原因；production evidence 必須保留 API 回應與 UI 證據。
- **參考**：`docs/incidents/2026-08-01-billing-and-batch-approval.md`、`docs/PRICING_CONTRACT.md`、`docs/ADR_003_layering_and_controller_db_ban.md`。

### R90. Billing 修正必須逐一驗證所有 production read surfaces

- **事件**：#213 的課程管理明細已顯示 NT$7,500，但正式帳務中心仍顯示歷史 `Invoice.TotalAmount = NT$6,000`。
- **根因**：修正只覆蓋一個 controller/UI surface；帳務中心、繳費單、發票列表與對帳查詢仍各自讀取不同來源。
- **強制規則**：任何 billing 修正必須列出 route/API/UI surface matrix，所有 surface 共用同一個 read model；驗收必須逐一以同一案例驗證，不能以單一畫面或單一測試代表全站。
- **停止條件**：任一 surface 的 stored/computed/source/discrepancy 欄位缺失、金額不一致或 production smoke 未覆蓋，禁止標記 resolved 或上線結案。
### R91. 行事曆必須區分載入、錯誤與空資料，並在行動版驗證實際可見的案件明細（2026-08-01）

- 行事曆 API 失敗後若只繼續渲染「目前沒有資料」，使用者會把系統錯誤誤判成真的空課表；資料載入狀態、API error、empty state 必須是互斥且可重新整理的 UI 狀態。
- 任何日期型工作台都要在第一眼顯示目前檢視、可見日期範圍與回到今天；只顯示「週／日」而不顯示實際日期，會讓使用者無法確認自己正在處理哪一週。
- Playwright 的 mobile 驗收不可只用全頁第一個 selector：桌面表格與行動卡片可能同時存在於 DOM，測試必須依 viewport scope 到實際可見的 `.sdp-mcard`／明細，否則會出現測試看似點了 CTA 卻驗證到隱藏桌面內容的假綠燈。
- 狀態型案件的主要動作要使用下一步動詞（接手處理、繼續處理、查看處理結果），不是所有狀態都顯示模糊的「展開」；動作標籤、`aria-expanded`、tabpanel 關係與實際可見區塊必須同時維護。

### R92. 多筆內容預覽必須是 read-only projection，且 row preview 要跟同一筆資料綁定（2026-08-01）

- 老師要快速比較多堂學習評量時，不能要求逐筆開啟編輯 modal；列表應先提供可掃讀的內容 projection，編輯、核准與退回仍維持原本的高風險操作邊界。
- 預覽欄位必須由純函式／presentational component 統一整理，不能在 table、card 各自複製欄位映射；空內容要明確顯示尚未填寫，不能以空白或錯誤狀態代替。
- Vue `v-for` 的同筆預覽 row 必須使用 `<template v-for="record">` 同時包住主 row 與 preview row；把 sibling 放在 loop 外會在桌面 render 讀到 undefined，手機因走另一個 render branch 可能掩蓋此錯誤。
- 驗收必須包含 390／412／768／1280／1440px，並同時檢查真正可見的 card/table branch、內容摘要、開關狀態、`scrollWidth <= clientWidth` 與 browser page error；只驗 API 200 或單一 selector 不足以證明 preview 可用。

### R93. 專用 UI foundation spec 不得混入 production smoke（2026-08-02）

- 使用 pilot mount／mock API 的頁面證據測試，必須由專用 Playwright config 明確收斂；default production smoke config 必須 `testIgnore`，避免在沒有 fixture server 時把測試誤當 production smoke 執行。
- 新增任何 foundation spec 後，必須同時驗證專用 config 會執行它、default config 不會執行它，並在 CI 的 UI Smoke 與 Vite Frontend Build gate 中各自確認結果。
- 主任受影響路徑的合成 calendar fixture 也須涵蓋實站仍使用的唯讀 POST（`student-classes/session-dates`）：只回傳同一組合成堂次、鎖定已綁定校區與合成課程 ID，絕不放行到正式 API。2026-11-18 的 smoke44147730799 因漏攔此唯讀形狀而失敗；不可刪除 rejected-count／寫入阻擋斷言，應以拒絕真實寫入、錯校區及非合成 ID 的測試固定邊界。不同版本前端可能不再呼叫此查詢，不能把呼叫次數正值當成產品契約。

---

### R94. `AlertController::computePaymentStatus()` 只認 `StudentClass.Paid`，漏了帳單足額收款（F7 新成員，2026-08-06）

- 主任回報：一名學生的堂數制課程已用帳單收款紀錄結清（`charge === paid_amount`、`outstanding = 0`），課程管理頁面正確顯示「已繳費」，帳務中心卻仍列為「未繳費」——同一課程、同一頁面群組，兩套真相互相矛盾，正是 **F7「繳費金額/狀態雙真相」** 家族的又一個成員。
- 根因：`computePaymentStatus()` 判斷 `$isPaid` 時只看 `StudentClass.Paid` 這個欄位；`StudentClassController` 的對應邏輯早就是「`Paid=1` **或** 有記錄帳單收款」，但這條 OR 規則從未同步搬進 `AlertController`。
- **修法**：`$isPaid = Paid=1 或 (charge > 0 且 paid_amount >= charge)`。刻意用「足額」而非「有任一筆收款」判斷——後者會把只付一部分的 `partial` 狀態也誤判為已繳，見 `docs/DIRECTOR_PAYMENT_ALERT_RULES.md` §「堂數制單科課程的 payment_status 未計入帳單收款」。
- **測試**：`TuitionAlertsApiTest::test_payment_status_paid_when_invoice_fully_paid_without_paid_flag`、`test_payment_status_renew_needed_not_unpaid_when_invoice_fully_paid_and_zero_remaining`（revert 後兩者皆 fail）。
- **防再犯**：任何新增「這筆是否已繳費」的判斷邏輯，一律先查 F7 家族既有的 `Paid OR 足額收款` 規則是否已在別處實作，不要重新發明；`AlertController::tuition` 屬 `docs/DIRECTOR_PAYMENT_ALERT_RULES.md` 明文列管的檔案，改動前需先取得產品方同意（本次已取得）。
- **後續盤點**：修好後掃了一次「已繳費」判斷在全 `backend/app` 被重寫幾次，結果是至少 8 個檔案、4 種互不相同的變體（見 R95）；`AlertController.php` 內部自己就重複了兩次（`computePaymentStatus()` 與 `computePackageCountPaymentStatus()`），已在同一 PR 抽成單一私有方法 `isFullyPaid()`。

### R95. 「已繳費」判斷全專案盤點：至少 8 個檔案、4 種變體，沒有任何集中實作（2026-08-06）

- 承 R94 修復後的盤點：`backend/app/Models/StudentClass.php`、`Invoice.php` 都沒有 `isPaid()`／`isFullyPaid()` 這類集中存取器；`StudentClassController`（`Paid==1` 或任一筆收款）、`AlertController` 內部另兩處（`mapCountModeAlert`／`monthlyAlertRow`，僅 `Paid==1`——但這兩處是刻意保留給列入提醒條件用，依規則不可與顯示用 `payment_status` 混改）、`NotificationSyncService`、`DunningService`（明文凍結）、`PaymentReportController`、`ParentPortalController`（同檔案內三種寫法）、`NotificationController`、`AccountingController`、`SendTuitionReminders` 各自獨立重新推導「已繳費」，條件互不相同。
- 這不是巧合，是 `TD-073`（重複業務邏輯無自動偵測機制）論點在同一天第三次被驗證——已將 TD-073 優先級由 P2 調升為 P1，並記錄於 `docs/SYSTEM_TECH_GUIDE.md` §12.5。
- **本次範圍**：只收斂了 `AlertController.php` 內部的兩處重複（同一檔案、同一 PR #1648，風險可控）。**沒有**跨檔案把其餘 8 處也改成呼叫單一 model 方法——那會是一次橫跨通知/催繳/帳單/家長入口/報表的大範圍金流邏輯變更，其中 `DunningService.php` 又被 `docs/DIRECTOR_PAYMENT_ALERT_RULES.md` 明文凍結需產品方核准，未經明確授權不得一次性大改。
- **防再犯**：日後若要清償 TD-073 這個具體子項，先跟產品方逐一確認要收斂的檔案範圍與驗收方式，分批進行並各自補齊回歸測試，不要一次全部重寫。

### R96. 課程管理「預排」日期：把「查詢範圍內剛好有歷史堂次」當成「該不該投影未來日期」的資格判斷（in-app #222，2026-08-06）

- 主任回報（陳依娟／興隆分校）：「為何預排只能打一個」——課程列表裡大多數課程完全沒有「預排」日期，只有剛好有堂次紀錄的那一門有。
- 根因：`ClassSessionController::buildProjectedByClassForIndex()` 用 `array_keys($materializedByClass)` 當作「要不要幫這門課算預排」的候選清單，而 `$materializedByClass` 只包含這次查詢範圍內**已經有實體堂次紀錄**的課程。一門沒有歷史紀錄的課程（剛排好、第一堂還沒到）連候選資格都沒有，跟它的排課星期/時段本該投影幾筆未來日期完全無關。
- 這是「把資料可得性當成業務資格」的反模式：「這門課有沒有歷史堂次」只是這次剛好查到什麼的技術副產物，跟「這門課排課上該不該有預排日期」是兩個獨立問題，見 `docs/SYSTEM_TECH_GUIDE.md` §12.6。
- **修法**：候選課程清單改為「已有歷史堂次的課程」聯集「請求明確帶入的 `student_class_id`/`student_class_ids`」。
- **測試**：`SessionProjectionSplitTest::test_class_sessions_index_projects_course_with_no_materialized_rows_in_range`（revert 後 fail）。
- **防再犯**：任何「候選清單」／「該不該處理這筆」的判斷，先問清楚「這是業務規則決定的資格，還是剛好這次查詢有沒有抓到資料」——不要把後者直接拿來當前者用；尤其是分頁/範圍查詢場景，資料存在與否很容易受查詢範圍影響，跟業務資格無關。

### R97. 「調課」與「備註 / 時段」按鈕命名／視覺無法區分「能不能換日期」（2026-08-06）

- 主任回報（興隆分校，非 in-app 工單）：某學生課程從星期六 13:00–15:00 改星期四 15:30–17:30「改不過去」，CEO 自己操作卻成功。後端 API 行為一致，差異在使用者點了哪個按鈕。
- 根因：`SessionEditModal.vue` 的單堂操作選單裡，「調課」（可換任何日期＋時段）與「備註 / 時段」（`PATCH /class-sessions/{id}`，驗證規則完全沒有 `session_date` 欄位，物理上不能換日期）視覺樣式相近、命名都圍繞「時間／時段」，沒有任何提示區分兩者能力差異。使用者若誤點「備註 / 時段」，會打開一個沒有日期欄位的表單，連嘗試都無從嘗試。
- 詳細根因分析（含業界對照：Google Calendar/Calendly 一律用單一入口同時處理日期+時間、Nielsen Norman「Recognition rather than recall」原則）：`docs/SYSTEM_TECH_GUIDE.md` §13。
- **修法**：按鈕文字明確化（「調課」→「🔄 調課（換日期）」；「備註 / 時段」→「備註 / 當天時段」）、各自加 `title` tooltip 講清楚能不能換日期、選單下方加一行指引、「調課」改用品牌主色系避免視覺上輸給「備註 / 時段」。純文案／視覺調整，不改後端行為。
- **測試**：`SessionEditModal.test.js`——鎖住兩按鈕文字互斥（其中一個含「換日期」，另一個不含）、各自的 tooltip 內容、選單提示文字存在。
- **防再犯**：新增任何「能力有限縮」的操作入口（例如「只能同一天」「只能單筆」），一律要求：(1) 按鈕文字本身要排除掉最直覺的誤讀，(2) 加 tooltip 明講限制，(3) 若旁邊有能力更完整的入口，要讓使用者看得出兩者差異，不能只靠使用者自己試錯發現。

### R98. 主任／管理員角色的行事曆整週看起來全空：schedules 端點被自己的 user ID 誤當 teacher_id 過濾（in-app #219 追加根因，2026-08-06）

- in-app #219（鄭宇志回報試聽課不顯示）第一輪修復（補齊 `ClassSessionController` 的預排候選清單、修正課程 3153 損毀的 `StartDate`）上線後，回報者反映問題仍存在。用 Super Admin 測試看起來資料正確，但這是**假陰性**——Super Admin 是最不可靠的角色測試代理，因為它不受 `CampusID`／`TeacherID` 任何範圍限制。改用真實建立（測完即刪）的主任帳號實測後，發現整週（非僅回報的那一天）0 堂課，即使載入進度顯示所有項目都抓到了。
- 根因：`frontend/src/lib/calendarCourseLoad.js` 的 `buildSchedulesApiUrl()`（以及 `useCalendarDataLoad.js` 內同邏輯的 legacy fallback 分支）條件寫反——非老師角色（主任／管理員）呼叫 `/api/v1/schedules` 時，把**自己的登入者 user ID** 當成 `teacher_id` 帶進查詢字串（`!isTeacher && userId` 應為 `isTeacher && userId`；同檔案 `buildStudentClassesApiUrl()` 的對應邏輯是對的，可比對）。後端 `ScheduleController::index()` 對 `teacher_id` 參數是無條件 `where()`，不分角色、不檢查這個 ID 是否真的是老師。主任的 user ID 不可能等於任何老師的 ID，於是 schedules 這層對主任／管理員角色永遠回傳空陣列。
- 行事曆週檢視的真相來源是「schedules 模板／例外層」+「class-sessions 已物化層」合併（見 G-007），只要某筆課程當週只活在還沒物化的 schedules 模板裡，主任視角就會直接看不到整筆——這解釋了「主任改不過去、CEO（Super Admin）改得過去」的根本原因，範圍比 in-app #219 原始回報的單一學生個案大得多。
- **修法**：兩處 `teacher_id` 判斷條件改為 `isTeacher && userId`，與 `student-classes` 端點的既有正確邏輯一致。
- **測試**：`calendarCourseLoad.test.js` 新增回歸測試，鎖住「主任/管理員視角的 schedules URL 絕不能帶 teacher_id」。
- **防再犯**：(1) 同一份程式碼裡，兩個平行端點（`student-classes` vs `schedules`）的「依角色決定要不要帶某個過濾參數」邏輯必須用同一套條件寫法抽出來共用或至少互相對照測試，不能各自複製一份、其中一份手滑寫反卻沒有測試守住；(2) 驗證角色限定的可見性 bug，Super Admin 不能作為任何角色的替身測試——它是唯一不受範圍限制的角色，「Super Admin 測試通過」只能證明資料本身存在，不能證明目標角色真的看得到；務必用該角色真實帳號（測完即刪）驗證。

### R99. 同一位老師掛兩個帳號、UI 合併顯示成一欄時，「輸家」帳號的課程在日檢視消失（in-app #219/#223，2026-08-06）

- R98 上線後，回報者（鄭宇志）用附截圖的方式再次確認：6/17、6/18 高為澎老師的試聽學生（吳宥萱）仍未顯示在課表，但**同一天同一位老師欄位底下其他學生的課程都正常顯示**——這個細節是關鍵，代表問題範圍已經跟 R98（整層資料消失）不同，是精準卡在單一課程。
- 查證發現：系統裡「高為澎」其實掛了兩個獨立帳號（ID 73，account `Xizhi01`，`teaching_session_count` 268，實際在用的主帳號；ID 260，account `Kao`，`teaching_session_count` 0，幾乎沒用過的重複帳號）。吳宥萱的試聽課程（`StudentClass.ID` 3153）`TeacherID` 是 260。
- 根因：`SmartCalendar.vue` 的 `filterTeacherOptions`（週/日檢視共用的老師欄位清單）刻意把顯示名稱相同的帳號合併成一欄（`alias_ids`），欄位代表 ID 取「目前載入範圍內課程數較多」的那個帳號（73）——這個合併機制本身是為了解決「同一人多帳號、UI 不要出現兩個一樣的老師欄」而設計，行為正確。但日檢視實際渲染課程用的 `getCoursesForTeacherAt()` 與計算容量徽章的 `getSlotOccupancy()`，比對的是 `course.teacher_id === 合併後的代表 ID`（單一 ID 嚴格比對），從未展開別名帳號集合。課程 3153 的 `teacher_id` 是 260（輸家帳號），欄位代表 ID 是 73，兩者永遠對不上，課程就直接消失——即使畫面上那一欄明明白白寫著「高為澎」。同一支檔案裡，週檢視「選老師 chip」篩選用的 `weekViewExpandedTeacherIdSet` 其實已經正確展開別名集合（`courses.value.filter(... aliasSet.has(...))`），只是日檢視這兩處被遺漏，沒有跟著套用同一套邏輯。
- **修法**：抽出共用的 `frontend/src/lib/teacherAliasMatch.js`（`resolveTeacherAliasIds` 取得某老師欄位的完整別名 ID 集合、`courseBelongsToTeacherAlias` 判斷課程是否屬於該集合），`getCoursesForTeacherAt()`、`getSlotOccupancy()`、`visibleTeachers` 排序用的 `teacherHasCourseToday()` 三處都改為比對別名集合而非單一 ID。
- **測試**：新增 `teacherAliasMatch.test.js`，鎖住「課程掛在合併後的輸家帳號仍要能命中該欄位」的核心案例。
- **防再犯**：(1) 「同一份資料在 UI 上被合併展示（多對一）」的功能，任何後續依這份合併結果做篩選/比對的程式碼，都必須走同一套展開邏輯，不能各自用合併後的單一代表值直接比對原始欄位——這是典型的「合併轉換做了，但下游比對忘記跟著改」；寫這類合併邏輯時，最好直接抽成共用函式讓所有比對點都吃同一份輸入，而不是分散在多個函式裡各自 inline。(2) 「同一顯示名稱、不同帳號 ID」本身也是一個值得盤點的資料品質問題——找找系統裡還有沒有其他重複帳號（例如 bulk onboarding 造成的），確認是否該直接停用/合併，而不是永遠指望前端 alias 合併機制兜底。

### R100. 批次 `Model::where(...)->delete()` 繞過 Eloquent model events，既有審計基礎設施形同虛設（自我檢討，2026-08-06）

- 稍早修復 in-app #219 時，我對課程 3153 執行了一次已徵得使用者同意的資料修正（改回正確的開課日），結果意外觸發 `maybeRebuildSessionsAfterUpdate()` 的整批重建路徑，刪除並重建了該課程的 `ClassSession` 與 `LearningRecord`。事後想找回被刪除的評量記錄內容時才發現：系統其實已經有 `ScheduleAuditLog`／`ClassSessionObserver::deleted()` 這套審計機制，理論上任何 `ClassSession` 被刪除都該留下 `old_data` 快照——但這次刪除完全沒有留下任何記錄。
- 根因：整批重建路徑用的是 `ClassSession::where('StudentClassID', ...)->delete()` 與 `LearningRecord::whereIn(...)->delete()` 這種 query builder 批次刪除，Laravel/Eloquent 的批次刪除**不會**觸發 model events（`deleting`/`deleted`），所以掛在 `deleted` 事件上的審計記錄完全沒被呼叫到。這不是審計機制本身有 bug，是呼叫方式繞過了它。
- 影響：不只是這一次事件——任何走這條整批重建路徑的刪除都沒有審計記錄，一旦刪錯，完全無法追溯或還原，這是系統性缺口，不是單一事故。
- **修法**：`LearningRecord` 在刪除前先手動寫一筆 `ScheduleAuditLog` 快照（`old_data` = 完整內容）；`ClassSession::where(...)->delete()` 改成 `ClassSession::where(...)->get()->each->delete()`（逐筆刪除），讓既有 `ClassSessionObserver::deleted()` 正常觸發，不需要另外重寫一套邏輯。
- **測試**：`RebuildDestructiveDeleteAuditTest`——驗證整批重建刪除 `ClassSession`／`LearningRecord` 前，`schedule_audit_logs` 都留下可還原的快照。
- **防再犯**：(1) 任何要刪除「有價值內容」（使用者填寫的文字、審核紀錄等）的 Model 時，先確認是走 `->delete()`（觸發 events，既有 observer 可攔截）還是 `Model::where(...)->delete()`（query builder，繞過所有 events）——後者只適合「純粹衍生、可重算」的資料，不適合任何帶內容的紀錄。(2) 做任何有風險的 production 資料修正前，先確認「如果這個修正觸發了非預期的連鎖反應，有沒有辦法事後查到發生了什麼」——這次剛好系統已經有審計機制，只是被繞過，算是運氣好；下次不能只靠運氣，修正前應該先確認目標資料表有沒有審計/備份機制、機制實際上會不會被觸發。(3) `LearningRecord` 本身完全沒有任何審計/歷史版本機制（不像 `ClassSession` 有 `ScheduleAuditLog`），這次事件確認了一旦內容被覆蓋或刪除就無法還原——這是後續可評估是否要補上的技術債，記在 `docs/TECH_DEBT.md`。
- **這次遺失的評量內容如何結案**：吳宥萱 6/18 試聽課的評量記錄已確認無法還原（無備份、無法聯繫到當事老師 高為澎 核實），CEO 已核准直接結案，不再追查；堂數與收費不受影響，純粹是這一筆評量文字內容遺失。
- **2026-11-20 後續**：防再犯 (3) 已做完（TD-074），見 R163。

### R101. 「這個行事曆格子對應哪一筆 ClassSession」在同一份檔案裡有兩套獨立比對邏輯，其中一套沒跟著新功能更新（in-app #224，2026-08-07）

- in-app #224（張進鴻 8/8 17-19 那堂課無法移動或刪除）B1 偵查發現：`frontend/src/pages/SmartCalendar.vue::findSessionRowForCell()`（供「取消本堂」按鈕可見性、點名/評量角標使用）比對某日期對應哪一筆 `ClassSession` 時，先要求 row 的 `start_time` 完全等於 `course.start_time`（課程契約預設時段），只有調課例外（`is_exception=true`）才會退回「同日任一筆」。同一份檔案裡，**負責實際畫出行事曆方塊**的 `resolveAllCourseGridTimesForDate()` 從來沒有這個限制——只要當日有已物化、非取消的 row 就會用它的實際時間畫出方塊。兩套邏輯對「這個格子是哪一筆」給出不同答案。
- 這個落差本來不會被踩到，直到 #211（逐堂手動排課，2026-08-02 上線）讓使用者可以自由輸入新堂次的開始時間、不必等於課程預設時段——這類堂次 `is_exception` 是 `false`，`findSessionRowForCell()` 的 exact-match 找不到、也不會退回，直接回傳 `null`。使用者看得到方塊（渲染路徑沒問題），但點開後「取消本堂」按鈕整顆消失、點名/評量角標也不顯示，畫面上沒有任何錯誤訊息解釋原因——體感就是「這堂課沒辦法動」。
- 根因層級：**架構缺口**，不是單純邏輯錯字。專案裡其實已經有一套正確、有測試的同類實作——`frontend/src/lib/classSessionPick.js::resolveSessionIdForSubstitute()`（換代課老師流程用，同日 exact-time 優先、找不到才退回 `pickBestSessionRow(sameDateRows)`）——但 `findSessionRowForCell()` 是另一份 page-local 的獨立實作，沒有共用它。這正是**GitHub #1041**「Consolidate frontend session pick/dedupe logic (classSessionPick vs page-local copies)」點名、當時尚未收斂的技術債之一；本次是它第一次造成使用者可見的回報。
- **大廠參考**：Google Calendar Events API 用穩定的 `recurringEventId` + `originalStartTime` 維持一堂次的身分，即使該堂次被改到別的時間，仍能透過原始序列位置找到它，而不是靠「現在應該是幾點」反推。本次修法方向一致：找「這個格子是哪一筆」時，身分依據是「這一天 + 已物化的 row」，不是「課程預設時段」。
- **修法**：`classSessionPick.js` 新增 `resolveSessionRowForCell()`（回傳完整 row，供 `resolveSessionIdForSubstitute()` 內部共用），`SmartCalendar.vue::findSessionRowForCell()` 改為直接呼叫它，移除「只有 `is_exception` 才退回」的限制，讓一般（非例外）逐堂手動排課堂次也能走到同日退回比對。純前端顯示/互動修正，未觸碰任何後端扣堂/寫入路徑。
- **測試**：`classSessionPick.test.js` 新增「時段偏離課程預設仍能找到 row」「exact match 不受影響」「跨日期不誤命中」等 case；`npm run test:calendar` 全綠。
- **防再犯**：(1) 同一個概念（「這個格子對應哪一筆 row」）在同一份檔案裡出現第二套獨立比對邏輯時，應該立刻懷疑而非視為正常——尤其該概念已經有共用實作存在的情況下；(2) 任何新增「使用者可自由輸入時間、不受課程契約時段限制」的功能（如 #211）上線前，應該搜尋所有假設「同一課程同一天只會有一個固定時段」的既有比對邏輯（`grep course.start_time`／`grep courseStart` 一類），逐一確認是否也需要跟著放寬；(3) GitHub #1041 這類「已知但尚未收斂」的技術債，一旦某個 page-local 副本開始造成使用者可見的回報，應優先收斂那一份，而不是就地加 patch 再產生第三份重複邏輯。

### R102. 連續調課（調課的調課）在原始時間重新提交時，後端精確時段比對的防重複刪除抓不到舊紀錄；月結課被誤套「購買堂數」上限（木柵吳艾潼 SC#2688，2026-08-08）

- 現象：主任回報「課程管理只有一堂，行事曆卻出現兩個時段」，且這門月結課被標成「超排」。
- **根因 1（重複時段）**：`schedules` 表這門課 8/8 當晚被連續調課兩次；第二次調課的目的地時間跟第一次相同（都是 14:30），`ScheduleController::store()` 建立 `status=rescheduled` 標記時的防重複刪除（`where('status','scheduled')->whereRaw('SUBSTRING(start_time,1,5)=?', [$startHm])->delete()`）是照「這個 rescheduled 標記自己的時間」去比對要刪掉哪筆舊的 `scheduled` 紀錄——正常情況下這個時間就是被取代掉的舊時段，能抓到；但當使用者把同一堂課「重新調到同一個時間」時，這個比對邏輯理論上仍應該匹配（新舊時間相同），卻沒有生效，確切觸發條件（race / lock 順序）未完全查明，不排除是併發或交易時序的邊界情況。結果是舊的 `scheduled` 紀錄（id 7584）沒被刪除，跟最新的（id 7589）並存，`shouldRenderScheduledException()` 沒有處理「同課程同日多筆 scheduled」的情況，兩筆都被畫成行事曆方塊。
- **根因 2（月結誤判超排）**：`StudentClassController` 不分課程類型，一律把 `sessions_purchased` 設成 `SessionCount`；`isOverQuotaSession()` 只排除包堂（`PackageID`）課程，沒有排除月結（`payment_type !== 'session'`）課程。月結課根本沒有「購買堂數上限」的概念，`SessionCount` 對月結課而言不代表硬性上限，但只要材質化堂數超過這個數字就會被誤標。
- **修法（第一版，已被下面的第二版取代邏輯本身，非取代教訓）**：前端 `calendarExceptionMerge.js::shouldRenderScheduledException()` 加上「同課程同日多筆 `scheduled` 標記時，只採信 id 最大（最新）那筆」的防禦；`useCourseSessionsDisplay.js::isOverQuotaSession()` 加上 `isSessionMode(course)` 檢查（沿用既有的月結/堂數制判斷函式，不是新發明的邏輯），月結課程一律略過超排判斷。均為前端顯示層防禦性修正，未動 production 的 `schedules`/`ClassSession` 資料，也未動後端刪除邏輯本身。
- **同日上線後幾分鐘，同分校另一案例（in-app #225，木柵陳宥翰 SC#1249）證明第一版規則不夠**：這次調課連續改了三次，最後一次的目的地落在**不同一天**（8/7 被取代的紀錄，最終改到 8/8）。「同一天取最新」抓不到這種情況——8/7 那筆被取代的 `scheduled` 標記（id 7208）在 8/7 這天沒有「更新的 scheduled 標記」可以贏過它，因為真正取代它的下一步改到了 8/8，不在同一天可比較的範圍內。
- **修法（第二版，正式版）**：規則從「同課程同日期取最新」精修為「同課程＋同日期＋同時段，若存在一筆更新（id 更大）的 `rescheduled` 標記，代表這個 `scheduled` 標記已被取代」——不看「同一天有沒有更新的 scheduled」，而是直接問「這個確切時段本身有沒有被更新的改期紀錄標記為已取代」，不管新目的地落在哪一天都能正確判斷。這是比第一版更貼近問題本質的規則：一個 `scheduled` 標記的身分是它自己的「課程＋日期＋時段」，取代它的訊號應該直接看這個身分本身有沒有被蓋掉，而不是「同一天還有沒有別的更新標記」這種間接推論。
- **未解決**：後端 `ScheduleController::store()` 那段防重複刪除為何在原始案例（吳艾潼）沒生效，需要更多真實案例或加 log 才能確定；目前前端防禦已能保證畫面正確，暫不追根究柢阻擋修法上線。
- **業務判斷，非本次範圍**：吳艾潼那門課目前實際有 5 筆佔堂數紀錄對上 `SessionCount=4`，是否為合理的補課多算、還是請假轉補課少頂替了原堂號，需主任/owner 確認，不是可以由 AI 判斷的技術問題。
- **大廠對標（待落地，未在本次一併實作）**：這整類問題的架構性根因是 `schedules` 表用「不可變紀錄鏈」（每次改期都是新增一對 rescheduled/scheduled 紀錄，靠 `original_schedule_id` 串起來）表達「這一堂被改期了」，但語意上這應該是**單一堂次的目前狀態**，不是一串需要正確走訪的歷史鏈。
  - **RFC 5545（iCalendar）**：一個重複事件系列共用一個 `UID`；被改期的某一次用 `RECURRENCE-ID` 綁定「這是原始重複規則算出的哪一個時間點」（值永遠不變，即使該堂次被移到別的時間），對同一個 occurrence 的第二次修改是**更新同一個 VEVENT 元件**（同一組 UID+RECURRENCE-ID，`SEQUENCE` 遞增），不是疊加第二層 override。（[§3.8.4.4](https://icalendar.org/iCalendar-RFC-5545/3-8-4-4-recurrence-id.html)）
  - **Google Calendar Events API**：完全對應同一套模型，`recurringEventId` + `originalStartTime` 是穩定不變的身分鍵；移動該堂次是對「這一個 instance 自己的資源 URL」`PATCH`，再移動一次是對**同一個** instance 資源再 `PATCH`，不會生出第二個 instance 物件。（[Recurring events guide](https://developers.google.com/workspace/calendar/api/guides/recurringevents)）
  - **Cal.com（開源，本專案 `RFC_PLATFORM_OPTIMIZATION_FROM_STARS_2026.md` 已引用的排程參考）**：用的是跟 AllTrue 一樣的「鏈」模型（`Booking.rescheduledToUid` 正向指標，AllTrue 是反向的 `original_schedule_id`），**且已知在 production 出過同一類 bug**——[cal.com issue #12922](https://github.com/calcom/cal.com/issues/12922)：「對已經改期過的 Booking 再次改期，會產生多筆同時有效的 Booking」，跟本次 AllTrue 的事故是同一種根因形狀。這是「鏈模型本身容易在二次改期時出錯」的獨立佐證，不是 AllTrue 特有的失誤。
  - **落地方向**：根治計畫已寫成 [`docs/architecture/RFC_SCHEDULE_OCCURRENCE_IDENTITY.md`](architecture/RFC_SCHEDULE_OCCURRENCE_IDENTITY.md)（工程主線 [`ALLTRUE_ENGINEERING_NORTH_STAR.md`](architecture/ALLTRUE_ENGINEERING_NORTH_STAR.md)）。Agent 不得在未讀 RFC、未獲 Founder GO 前改 `schedules` 寫入形狀。前端 dedupe 仍是治標，直到 Phase 4+。
- **測試**：`calendarExceptionMerge.test.js`、`calendarOccurrenceMerge.test.js`、`useCourseSessionsDisplay.test.js` 均以本案真實資料（SC#2688 schedules id 7583/7584/7588/7589、ClassSession id 24169；SC#1249 schedules id 7138/7139/7207/7208/7422/7423）新增回歸案例。
- **延伸（2026-08-14，大安翟君和社會）**：R102 只擋了月結「超排」標記，課程管理「上課日期」標題仍走 `packageMemberSessionSummary()` 的堂數制「已上 / 購買」文案，月結課 `SessionCount` 被讀成購買上限。老師清單也不走週檢視的 `dedupeCalendarRowsByStudentSlot()`，同一學生同時段的兩筆 active 契約會並列。修法：月結標題改「已上 N 堂」；老師清單套用同一套學生+星期+開始時間去重。

- **同類症狀、不同已證原因（2026-11-09，in-app #528／#5145）**：合成資料可獨立重現同一課程、同一實體 `ClassSession.id` 改時段後，快取仍以可變的日期／時間保留兩個 snapshot，消費端最後畫回舊時段。只在 `mergeSessionViewModels` 先合併已知同課程正整數實體 ID，再沿用既有 slot/status 規則；不得用課程全量覆蓋來刪除未涵蓋週次或授課歷史。回歸必須先 RED，再以真 Vue 調課 modal、committed mock POST 與新 projection 驗證只顯新卡。此證據不證明正式回報寫入成功，也不處理舊 HTTP 晚回；不得把全域 latest-request 丟棄不同週合法結果當作順帶修正。

### R103. in-app #225 的症狀被誤標成 R102 的鬼影方框問題；真正症狀（行事曆有、課程管理沒有）到今天才被正確分診（in-app #225/#226/#227，2026-08-08）

- **自我檢討**：處理 in-app #225 時，直接沿用 R102／TD-076（#1687）既有記錄「in-app #225 = 木柵陳宥翰 SC#1249 鬼影方框」去開 GitHub issue、回覆使用者「已修好」，**沒有先跑 `bug-detail-dump` 撈 #225 在資料庫裡實際的 `description` 欄位**。事後撈證據才發現 #225 真正回報的是完全不同的症狀：「8/7 李維 陳宥翰的數學課程在行事曆有 但是課程管理沒有」——跟 R102 修的「同一堂課出現兩個方框」無關。已發公開留言更正，改開正確 issue（#1690）。**教訓**：既有文件對某個 bug ID 的描述，不能取代重新撈那個 bug 的實際證據；§3.6 規則「先撈附件與描述再分診」對「看起來已經有前例」的 bug 一樣適用，越是看起來眼熟的 bug 越容易因為省略這一步而分診錯目標。
- **現象（更正後的真正症狀）**：#225（10:03，早於當天任何部署）、#226（10:39）、#227（11:00）三筆回報，同一分校（campus_id=16），文字幾乎一模一樣：「行事曆有，課程管理沒有」，三個不同學生/老師。#225 早於當天任何一次部署，確定是既有問題，非 R102 那兩次修復造成的回歸。
- **根因**：`calendarOccurrenceMerge.js` 的 exception-only 合併迴圈，會把一筆 `status='scheduled'` 且帶 `original_schedule_id`（代表自己是某次改期的目的地）的例外，在**找不到對應的已物化 `ClassSession`** 時仍然合成一個行事曆 occurrence（`class_session_id: null`）。課程管理只讀 `/api/v1/class-sessions` 回來的已物化列，`sessionViewModelFromClassSessionsRow()` 會擋掉沒有真正 session id 的列——同一份 `schedules` 資料，行事曆多畫了一堂課程管理看不到的孤兒堂次。這是 R102／#180 的同一個「行事曆與課程管理沒有共用同一套 occurrence 真相來源」架構問題的第三種變體（#180 是課程管理有、行事曆漏；R102 是同一堂重複畫兩次；這次是行事曆畫了課程管理否認存在的一堂）。
- **修法**：`mergeWeekCalendarOccurrences()` 內既有的「materialized-completeness」檢查旁，加一道守衛：`scheduled` 且為改期目的地（`original_schedule_id` 存在）卻找不到對應 `sessionRow` 時，直接跳過、不合成 occurrence。純前端顯示層防禦，未動 `schedules`/`ClassSession` 資料或後端邏輯。
- **測試**：`calendarOccurrenceMerge.test.js` 新增合成案例（無法取得 #226/#227 真實 production id，明確標註為 synthetic，區別於 R102 用真實 id 的案例）；revert-proof 已人工驗證（移除守衛後測試從 pass 變 `1 !== 0` fail，restore 後再度 pass）。
- **大廠對標**：同 R102 已引用的 RFC 5545 `RECURRENCE-ID`、Google Calendar `recurringEventId`/`originalStartTime`、cal.com 同款鏈模型 bug（[calcom/cal.com#12922](https://github.com/calcom/cal.com/issues/12922)）——不重複列出，見 R102。TD-076（#1687）持續追蹤架構根治（穩定 occurrence identity + 更新既有紀錄取代新增鏈節點），本次僅治標。
- **未解決**：孤兒 `scheduled` 例外（有 `original_schedule_id` 卻無對應 `ClassSession`）是怎麼產生的，需要後端／DB 層才能確認（是否跟 R102 提到的「防重複刪除沒生效」是同一根因），本次無 DB 存取權限，僅能防禦性隱藏顯示，未追根究柢。

### R104. `1387-db-password-rotation.yml` 的 `ALTER USER '<name>'@'localhost'` 跟連線時實際使用的 host 不一致，Founder 觸發時失敗（2026-08-07 觸發、2026-08-08 診斷修復）

- **現象**：SEC-ALLTRUE-003（production DB 密碼與 CI log 洩漏事件關聯）的最後一步——Founder 觸發 `1387 DB Password Rotation` workflow——2026-08-07 執行失敗，`rotate` job 的「Generate and apply new credential」步驟報 `ERROR 1396 (HY000): Operation ALTER USER failed for '***'@'localhost'`。
- **根因**：腳本用 `mysql -h 127.0.0.1 -u "$DB_USER" ...` 連線，MySQL 會用 `DB_USER@'127.0.0.1'` 或 `DB_USER@'%'` 這個帳號列做驗證（TCP 連線不會匹配 `@'localhost'` 那一列，那是給 Unix socket 連線或明確存在對應 grant 列時才會匹配的獨立帳號身分）。但緊接著的 `ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY ...` 卻寫死要改 `@'localhost'` 這個帳號——如果 MySQL 裡實際上沒有這一列（只有 `@'%'` 或 `@'127.0.0.1'`），對 MySQL 來說這是在改一個不存在的帳號，回 1396。
- **修法**：把 `ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY ...` 改成 `ALTER USER CURRENT_USER() IDENTIFIED BY ...`——`CURRENT_USER()` 一定解析成「這個連線實際驗證通過的那個帳號」，不管它的 host pattern 是 `%`、`127.0.0.1` 還是 `localhost`，從根本上消除這種「連線用一個身分、改密碼卻寫死另一個身分」的錯位可能性。
- **範圍**：只修了 workflow 腳本本身的 bug，**沒有觸發這個 workflow**——實際的密碼輪替仍是 Founder-only 動作，AI agent 不應該也沒有執行它。
- **測試**：`python3 -c "import yaml; yaml.safe_load(...)"` 確認 YAML 語法合法；`ALTER USER CURRENT_USER() IDENTIFIED BY '...'` 是 MySQL 官方文件記載的標準寫法（自我改密碼不需要知道自己帳號的 host pattern），無法在不觸發真正 production 輪替的前提下端對端測試，這點是本次修復的已知限制，留給 Founder 下次觸發時驗證。

### R105. 補課候選日期必須晚於原堂，不能只從今天起算

- **觸發情境**：今天是 8/8、學生請假原堂是 8/20，主任的補課候選卻從 8/9 開始，容易安排成原堂前的錯誤時序。
- **根因**：主任儀表板原本固定用「今天 +1～+14 天」呼叫候選 API，候選產生器也沒有以 `class_session.SessionDate` 做日期邊界驗證。
- **強制規則**：補課候選查詢起點必須是 `max(今天+1、原堂日+1)`；前端只負責提供正確視窗，後端候選產生器必須再次夾限，避免舊客戶端或手動 request 繞過規則。
- **測試必補**：原堂 8/20、request window 8/9～8/23 時，第一個候選為 8/21，且所有候選日期都大於 8/20。

### R106. 換成具名 DB principal 時，不能只搜尋 `DB_PASSWORD`；username/password 必須同源切換（2026-08-08）

- **觸發情境**：SEC-ALLTRUE-003 改採新 principal 的三階段輪替後，盤點發現 7 個 production workflow 與 3 支 production-oriented script 雖然每次都從 `/home/admin/backend/.env` 讀最新 `DB_PASSWORD`，MySQL 指令卻仍寫死 `-u admin`。只改 `.env` 的 `DB_USERNAME`/`DB_PASSWORD` 會讓這些路徑把「新密碼＋舊帳號」配在一起，下一次備份、deploy migration backup、診斷或 repair 才延遲爆炸。
- **強制規則**：任何 DB credential 輪替盤點都要把 `DB_USERNAME`、`DB_PASSWORD` 與 DSN 當成同一個 identity tuple；所有 production CLI consumer 必須從同一個 effective config 同時取得 username/password。CI service/local-dev 的隔離 fixture 必須另外分類，不可誤當 production consumer 批次改名。
- **驗收**：除了 app health，必須用 fresh Laravel connection 查 `CURRENT_USER()` 並比對新 username；另掃描 production workflow/script 不得再出現搭配 production `.env` password 的 `-u admin`。舊 principal 只可在人類確認 observation window 後由獨立 gate 鎖定。
- **範圍**：本次只準備 workflow/scripts/runbook，未觸發 Actions、SSH、DB 或 production mutation；實際 grant replay、server account-lock 支援與 cron/backup observation 仍是 Founder-only evidence。

### R107. 教師首頁 projected 堂次必須帶 branch_id，缺分校不可顯示內部編號（in-app #235，2026-08-15）

- **現象**：#1739／第一次欄位對齊修法上線後，回報者兩次按「問題仍存在」。週課表仍出現「Branch #0」。
- **根因**：已物化堂次有 `branch_id`；`SessionProjectionReadService::projectedSlot()` 從未回傳，前端 `s.branchId || 0`。另外 `getBranchName` 對不到名單時輸出 `Branch #N`，今日待辦另走一份未正規化 JSON。
- **修法**：projected slot 從學生 `CampusID` 帶 `branch_id`；`sessionDates` 與 index 路徑 eager-load `student`；教師首頁今日待辦改走 `fetchClassSessions`；缺分校隱藏或顯示「未設定」。
- **測試**：`SessionProjectionReadServiceTest`、`classSessionsApi.test.js`、`useBranches.test.js`、`teacherHomeSessionContract.test.js`。
- **驗收**：deploy 後請 in-app #235 回報者再按確認；GitHub #1739 已關，不可再提前標 resolved。

### R108. utf8mb3 姓名欄位不可把 4-byte Unicode 直接丟進 LIKE（GitHub #1788，2026-08-15）

- **現象**：學生名單搜尋 `蔡🏠` 直接 SQLSTATE 1267（utf8mb3 vs utf8mb4 collation）。
- **根因**：`Student.name` 仍是 utf8mb3；課程名單已用 `Utf8mb3SearchSanitizer`，`StudentController::index` 漏掉。
- **修法**：搜尋 term 先去掉 4-byte 字元；只剩 emoji 則空結果。欄位 charset 升級另案，不在這次。
- **測試**：`Utf8mb3SearchSanitizerTest`、`StudentNameSearchUtf8mb3Test`。

### R109. 堂數制請假順延尾堂不可被結案取消（GitHub #1839，2026-08-17）

- **現象**：木柵 SC#2155 連續請假自動順延到 EndDate 之後；繳費頁結案（`reason=settled`）把最後一堂標 `[結案取消]`，但 `RemainingSessions` 仍為 1。主任調課被 `ManualSessionBookingService` `course_stopped` 擋死。
- **根因層級**：F1 狀態收尾的**反面缺口**——R20 要求停用必須清未來 scheduled，但沒有「還欠堂數」守衛，結案把請假鏈尾堂當成幽靈堂次吃掉。對標：餘額未用完不可 close（Stripe subscription cancel at period end / remaining credits）。G-010／ADR-006 向前生成仍是架構債，本次不處理。
- **強制規則**：
  1. count-mode `RemainingSessions > 0` 時，`togglePause` 的 `settled`／`completed` 必須 422 `remaining_sessions_unscheduled`，除非顯式 `forfeit_remaining=true`。
  2. 已誤結案且仍有餘額時，`ManualSessionBookingService` 不得 `course_stopped`，也不得用 `EndDate` 擋住補課日。
  3. 繳費催繳「結案」按鈕在剩餘堂數 > 0 時不可送出。
- **測試必補**：`StudentClassCloseFutureSessionsTest` 結案 422 且尾堂仍 scheduled；`forfeit_remaining` 才取消。`ManualSessionBookingTest` Stop=1 + remaining>0 可排在 EndDate 之後；remaining=0 仍擋。

### R110. 課程管理「已上 N 堂」必須跟日期晶片同一套資料（in-app #237 / GitHub #1834，2026-08-17）

- **現象**：木柵吳艾潼物理月結課，卡片「已上 6 堂」但展開明細第 7 堂 08/16 已標「已上」，該堂評量也打不開。
- **根因**：標頭 `getCompletedSessionCount` 只數 `materializedSessionsOnly` 的 attended；晶片走 `primarySessionUnits`（含 session-dates 合併）+ `getSessionState`。列表載入還用「今天前後兩個月」切窗，展開詳情若已有日期快取就不再重抓。月結若缺 `payment_type` 只剩 `SessionCount`，標題會誤寫「購買 N 堂」。
- **強制規則**：已上堂數必須數使用者看得到的「已上」晶片；展開詳情必須重抓該課全部 ClassSession；`isSessionModeCourse` 遇 `ScheduleMode=date` 不得當堂數制。
- **測試必補**：7 筆 attended 晶片 → `getCompletedSessionCount === 7`；`ScheduleMode=date` 且無 payment_type 時 summary 不得出現「購買」。

### R111. 課程備註超長必須 422，不可讓 MySQL 截斷變 500（GitHub #1732，2026-08-17）

- **現象**：主任把給家長的繳費說明貼進課程備註，儲存直接 SQLSTATE 22001 Data too long for column `Memo`（Sentry PHP-LARAVEL-2B）。編輯表單沒有字數上限；`update()` 也沒驗證 Memo。
- **根因**：F6 輸入邊界的長度面——欄位仍是 VARCHAR(512)，寫入路徑假設「備註很短」。#1378 只修 charset，沒修長度。
- **強制規則**：
  1. `StudentClass.Memo` 用 TEXT（utf8mb4）；長度上限單一常數 `StudentClass::MEMO_MAX_LENGTH`。
  2. 更新／建課 API 超長回 422 `memo_too_long`，禁止落到 SQL 500。
  3. 前端 textarea `maxlength` 必須跟後端常數同一數字。
- **測試必補**：600 字中文備註 PUT 成功；上限 +1 → 422 且資料未改；MySQL `DATA_TYPE` 為 text。

### R112. 預排晶片不可佔「第 N 堂」（課程管理日期列，2026-08-17）

- **現象**：方案課「本科已上 5 堂」，但中間一筆尚未建成 ClassSession 的預排被標成第 3 堂，後面已上的變成第 4–6 堂。
- **根因**：`getSessionNumber` 對 `sessionUnits()` 逐筆加一，只跳過請假／超排。預排是 session-dates 展開（`isProjected`），不是已確認堂次，卻跟已上／已排共用序號。
- **對標**：RFC 5545 `STATUS:TENTATIVE` 與 Google Calendar `status=tentative` 不是 confirmed；Open edX 未發布草稿不進學習序；Frappe Education 行事曆只列已存 `CourseSchedule`。本系統評量 `batchSessionNumbers` 也只數實體 ClassSession。
- **強制規則**：第 N 堂只給已物化且佔堂數的列；`isProjected` 回 `null`（畫面只留「預排」）。已排未點名的 `scheduled` 仍編號。
- **測試必補**：已上、預排、已上 → 預排無序號，後一筆已上為 3。

### R113. ClassSession 寫入不可對 StudentClass 逐筆 `exists()`（Sentry N+1 #1731，2026-08-17）

- **現象**：Sentry `PHP-LARAVEL-2A` 標成 N+1 Query，offending span 為 `select exists(select * from StudentClass …)`。
- **根因**：`ClassSession::creating`／`updating` 的結清鎖定檢查對**每一筆**堂次跑 `StudentClass::where('ID', $courseId)->exists()`。行事曆物化、補登、批次改狀態會在同一請求寫入多筆，查詢數隨堂次數線性成長。Laravel 官方建議關聯與不變式檢查用 eager load／一次載入，而不是 model event 裡逐列查（[Eloquent eager loading](https://laravel.com/docs/eloquent-relationships#eager-loading)；Sentry [N+1 Query Detection](https://docs.sentry.io/product/insights/backend/issues/n-plus-one-queries/)）。
- **強制規則**：未走 `setPreloadedCourseSettlementLock` 時，同一請求只查一次已結清課程 ID 集合；`StudentClass` 改 `settlement_locked_at`／`closed_reason` 必須清快取。測試之間也要清，避免 RefreshDatabase 殘留。
- **測試必補**：一次建立 8 筆不同課程堂次，不得再出現 per-ID `exists(StudentClass)`，結清鎖定查詢 ≤ 1。

### R114. 同日二次調課的中間 `scheduled` 殘影不得佔用老師時段（in-app #238 / GitHub #1885，2026-08-17）

- **現象**：主任在行事曆看到老師時段已滿，並以為是其他分校佔用。Production（campus 3、2026-08-20）availability 把 17:00 算成 3 人已滿，但當天該時段只有 1 筆 live ClassSession；另外 2 人的堂次已在 19:00。
- **根因（F1 / R72 缺口）**：`StaleScheduleExceptionFilter` 只在「同課程＋同日＋**同時段** ClassSession 全數 inactive」時剔除 `schedules.status=scheduled`。二次調課會在中間時段留下 scheduled 殘影，該 key **沒有** ClassSession，原規則當成 R13 補課而保留。#1733 closeout 用「scheduled 是否被其他列的 original_schedule_id 指到」找孤兒，找不到這種「不是當前鏈父節點」的殘影。
- **強制規則**：同課程同日若已有 **active** ClassSession（非 cancelled/leave/leave_adjusted/excused），只有起始時間對得上那些堂次的 scheduled 列可佔用。零 ClassSession（R13 補課）仍佔用。僅有請假堂次時，另約時段的 makeup scheduled 仍佔用。
- **前端**：日檢視週課模板若當天 active ClassSession 在別的整點，不可再算進容量徽章／該格課程卡。
- **治本**：TD-076 / RFC_SCHEDULE_OCCURRENCE_IDENTITY（穩定 occurrence identity，調課 UPDATE 同一列）。本次為讀側治標。
- **測試必補**：`StaleScheduleExceptionBusyTest::test_same_day_second_reschedule_leftover_scheduled_is_not_busy`（17:00 不 busy、19:00 busy）；leave+makeup 17:00 仍 busy；`weeklyTemplateOccupiesHour` 單元測試。Revert 後前者必須 fail。

### R115. 堂數制↔月結轉換必須封存未入帳帳單，且不可沖銷已確認收款（GitHub #934，2026-08-17）

- **現象**：課程改計費模式後，舊發票／收據仍顯示轉換前金額（學生乙 8000 vs 4000）。#1804 已在收據標 `billing_mode_changed`，但未入帳帳單與待確認回報仍留在畫面上；舊列 `ScheduleModeAtIssue` 為 NULL 時也不會亮燈。
- **強制規則**：
  1. `StudentClass.ScheduleMode` 真正變更時，未入帳且無收款的 Invoice 作廢；`pending` PaymentReport 標 `voided`。
  2. `confirmed` 回報、已 paid／partial／有 Payment 的帳單**禁止**自動作廢或寫負向 Payment；`StudentClass.Paid` 與金額不變（G-009）。
  3. NULL `ScheduleModeAtIssue` 只回填**轉換前**模式，讓後續收據能標 `billing_mode_changed`；禁止回填新模式。
- **測試必補**：`BillingModeConversionArchiveTest` — unpaid+pending 作廢、paid+confirmed 保留、legacy snapshot 回填後收據亮燈、PUT `payment_type` 會走封存。

### R116. 混班型時段剩餘必須依即將加入／被代課班型計算（in-app #238 剩餘 / GitHub #1889，2026-08-17）

- **現象**：大直主任看 8/20 15:00 徽章 `2/2` 已滿、加一對三被擋、代課卡已滿；以為是其他分校佔用。實際是 1 位一對二 + 1 位一對三，一對三還能再收 1。幽靈殘影已由 §R114 處理，不可回退、不可重開 in-app #238。
- **根因**：unique 學生數拿去跟「該格出現過的最嚴班型容量」或「任一重疊列 remaining=0」比。`getSlotOccupancy` 見到一對二就把 max 設 2；`checkConflict`／`ScheduleGuardService::buildTeacherCapacityConflict` 用既有課程班型上限擋新課；代課 picker 任一 remaining=0 就標衝突。
- **強制規則**：剩餘＝`capacity(即將加入或被代課班型) − unique 學生`。一對一仍獨佔；老師實體上限 3。徽章有一對三且無一對一時 max=3，count 不 clamp 成較嚴班型。佔用全在目前分校時，文案寫本分校，不寫他校。禁止用別的班型的滿席蓋掉一對三空位。禁止禁混班（正式站已有混班）。
- **測試必補**：`AvailabilityCapacityTest::test_mixed_one_on_two_and_one_on_three_remaining_follows_row_class_type`；`ScheduleGuardrailsTest::test_mixed_one_on_two_full_still_allows_one_on_three_third_seat`；`frontend/src/lib/slotOccupancy.test.js`；picker 混班案例。Revert 後上述至少一項必須 fail。

### R117. 帳務中心收據紀錄不可只要求 PIN 卻沒有輸入框（2026-08-19）

- **現象**：主任進帳務中心「收據流水紀錄」，畫面顯示「請輸入 PIN 碼以存取此頁」，但沒有 PIN 輸入視窗。
- **根因**：#769 後端把 `accounting/payments*`、`accounting/settled-courses` 掛 `require_pin`。後來帳務中心從 `PIN_PROTECTED_PAGES` 拿掉（催繳不可整頁空白），`PinLockModal` 不再出現，API 仍回 423。
- **強制規則**：`tuition-collect` 前端不擋 PIN 時，該頁專用 API 也不得掛 `require_pin`。薪資／當月學收／老師管理仍走 PIN。前後端保護清單必須同步；禁止只在錯誤字串要求 PIN。
- **測試必補**：`PinVerificationTest` 將 accounting payments／settled-courses／ledger 列為共享端點不得掛 `require_pin`；`pinGate.test.js` `tuition-collect` 不顯示 modal。

### R118. 收據流水必須能分辨同科兩筆、0 元原因與首堂來源（2026-08-19）

- **現象**：同一科目拆成兩筆看不出一對一／輔導／試聽；0 元不知是試聽還是輔導；歷史課只寫「尚未排課」，要切到課程管理才懂。
- **根因**：列表只顯示 `displaySubjectName()`，收據項目沒帶 `ClassType`；`first_session_date` 只取未取消 ClassSession，完課後堂次取消就變空。
- **強制規則**：收據列表與電子收據項目必須帶班型。0 元標試聽／輔導／0元。`first_session_date` 仍只給有效堂次（預收判定不變）；畫面用 `first_session_display`＋說明（取消堂次或合約開課日）。禁止用課程內部編號當主文案。
- **測試必補**：`AccountingCourseClarityTest`；`PaymentReportApiTest::test_accounting_payments_labels_zero_tutoring_and_history_first_session`；`studentClassDisplay.test.js`／收據 adapter 試聽輔導文案。

### R119. 未收款課程堂數更正必須走具名流程，不得放寬一般契約鎖定（GitHub #1901，2026-08-22）

- **月結調課鏈核對（2026-09-29）**：拆約須保留同一期完整調課鏈及原始 ID／內容；核對原堂次狀態、學生、分校、合約、期間和所有入／出連結，拒絕跨期、斷鏈、循環及範圍外連結。完整鏈與外部連結識別納入 signed graph，預覽後新增連結須使簽章失效；不可只刪掉調課鏈 guard，或以 API 未列出關聯推定沒有關聯。

- **月結更正補充（2026-09-29）**：必須用 authenticated preview 核對來源與目標的父帳單明細，不得由合約摘要推定來源沒有 InvoiceItem。單一 null-owner 明細可在父帳單歸屬、原金額與期間一致時簽章綁定 ID，沿用該 ID 更正並保留原始 audit snapshot；多項或其他 owner 仍拒絕。這不授權一般編輯繞過契約鎖定或修復核准。
- **現象**：洪睿淵理化課實際應收 7 堂，但課程已產生扣堂紀錄且仍維持 8 堂；一般編輯回 `billing_contract_locked`，主任無法產生正確 7 堂／7,700 元收據。
- **根因層級**：F1／F7 的流程架構缺口——契約鎖定正確保護歷史，但缺少「尚未收款的錯誤購買堂數」安全更正邊界；若直接移除 guard，會讓已收款或已使用額度也能被追溯改寫。
- **強制規則**：只允許 director／super_admin 更正未收款、非共用、按堂課程；無有效 Payment、無 pending／confirmed PaymentReport；新堂數不得低於 observed used；金額必須等於單堂費率×新堂數。保留已上課／ledger，僅取消超額 scheduled，重算餘額並寫 PII-minimized audit。
- **對標**：Stripe credit note 與 ERPNext amend／immutable ledger 將帳務修正與原始交易分離；本系統以具名 command 實作同一邊界，不把一般 PUT 變成萬用修正入口。
- **測試必補**：`StudentClassBillingCorrectionTest` 覆蓋 8→7／7,700、低於已使用、已收款、待對帳與 audit；一般 PUT 的 `billing_contract_locked` golden test 維持。

### R120. DB credential 輪替必須以實際 `User@Host` 為唯一身分，不能把 `localhost` 當預設（production outage #1387，2026-08-22）

- **現象**：正式站所有查 DB API 回 HTTP 500，Laravel／MySQL 回報 `Access denied for user 'admin'@'localhost'`。唯讀盤點 `mysql.user` 後發現 production 實際只有 `admin@'%'`，沒有 `admin@'localhost'`；用不存在的 host row 執行 `ALTER USER 'admin'@'localhost'` 回 `ERROR 1396`。修復實際 `admin@'%'` 後，fresh TCP `SELECT 1` 與 `/api/v1/branches` 均恢復 200。
- **根因**：輪替／repair 流程把 DB username、password、connection DSN 與 MySQL grant host 拆開處理；雖然 TCP 連線可由 `%` row 驗證，修復卻硬寫 `@localhost`。此外只測 `/health` 會把「PHP 活著」誤當成「DB credential 正常」。
- **強制規則**：`DB_USERNAME`、`DB_PASSWORD`、`DB_HOST`、`DB_PORT` 與 `CURRENT_USER()` 必須視為同一個 identity tuple；任何修改密碼前，先以既有帳密取得唯一實際 `User@Host`，若不是唯一就 fail closed，不猜 host、不自動建立另一列。
- **防再犯**：舊式 in-place rotation 已停用；正式輪替只能走 `deploy.yml` 的 Phase 1 → Phase 2 → Phase 3 staged path。repair workflow 必須列舉並驗證實際 host row，成功條件必須同時包含 fresh DB `SELECT 1`、Laravel fresh connection／`CURRENT_USER()` 與真正查 DB 的 API（例如 `/api/v1/branches`）。
- **安全界線**：事故期間沒有把密碼寫入文件、log 或對話；修復只對既有 `admin@'%'` 改密碼，沒有改資料表、grant 權限或資料內容。

### R121. 合約拆分必須先轉移已使用堂次，再更正原合約（2026-08-23）

- **現象**：未收款合約要拆出已使用堂次時，若先把原合約堂數改小，契約鎖會以「新堂數低於已使用堂數」拒絕；若先建立完整新合約，又可能把未使用額度重複物化。
- **強制規則**：拆分流程必須在同一交易內先鎖定並轉移明確選取的已使用 `ClassSession`／學習紀錄／簽到，再以「剩餘原額度＋轉入額度」計算新約，最後更正原約與未來預排堂次。任一步驟失敗都不得留下半套資料。
- **安全邊界**：只允許未收款、非月結／方案、無有效付款或待對帳回報的按堂合約；預排或尚未使用的堂次不可被當成已使用堂次轉移。前端金額與堂數只顯示後端 preview，不能自行取代伺服器計算。
- **測試必補**：8 堂已使用 8 堂拆 3 堂時，原約與新約各為 5 堂／正確金額，3 筆堂次與關聯紀錄一起轉移；選到未來 scheduled 堂次、已付款或交易中途失敗時，資料維持原狀。

### R122. 學生重疊課程必須在 ClassSession 寫入邊界攔截（2026-08-23）

- **現象**：排課與課程建立流程各自有部分衝突檢查，仍可能在不同入口建立同一學生同時段的兩堂課；既有「重疊課程」分頁只能事後找出並修復。
- **根因**：檢查散落在入口層，沒有保護所有 `ClassSession` 物化路徑；尚未物化的 `schedules` 也可能繞過只查 `ClassSession` 的檢查。
- **強制規則**：未來 `scheduled`／`rescheduled` 堂次在寫入前必須檢查同學生、同日、時間區間重疊的有效 `ClassSession` 與 `schedules`；同課程冪等重送先回傳，取消／請假狀態依 `SessionStatus` 排除，歷史 `attended`／`completed` 匯入保留既有資料修復彈性，試聽例外維持既有政策。
- **明確例外**：同一 `PackageID` 的共用方案成員是刻意的平行科目軌，不互相擋；主任若選擇獨立平行課，必須先通過既有 `force_reason`／`force_note` 審計閘門，只有該建課流程的物化寫入可放行。月結續約則先結束舊期並取消其越界未來堂次，再物化新期。
- **防再犯**：新增跨課程重疊回歸測試；課程管理展開摘要的非方案課程必須使用後端已用／剩餘口徑，不能只數當前載入的日期晶片。讀側投影若為維持批次查詢預算而不擋，必須保留重疊稽核入口，不可拿投影當預約檢查。

### R123. 已取消堂次若仍有歷史證據，不得在合約移轉流程中變成死資料（2026-08-25）

- **現象**：原合約的已完成堂次因狀態調整被標成 `cancelled`，評量／點名列可能同時被作廢；課程管理只允許 `attended`／`completed`／`late` 移轉，主任看到取消堂次卻無法操作，評量也像消失。
- **根因**：一般移轉規則正確地拒絕所有取消堂次，但讀側沒有回傳「是否存在任何歷史評量／點名」的證據旗標，缺少一條需要人工確認原因的恢復例外。
- **強制規則**：一般移轉不得放寬；只有 `cancelled` 且存在歷史 `LearningRecord` 或 `StudentSingIn` 的堂次才可進入具名恢復端點，必須要求原因，交易內同時恢復堂次狀態、解除作廢、轉移兩種紀錄與扣堂台帳，再重算來源／目標餘額。取消且無證據、排課中、請假或缺席仍應阻擋。
- **測試必補**：有作廢評量／點名的取消堂次可恢復移轉且內容不變；無任何歷史證據仍回 422；缺少原因不寫入；目標同時段衝突時整批不變；前端只顯示可恢復候選並要求恢復原因。

### R124. 讀側堂次投影衝突不得中斷整個待點名列表（GitHub #2051／#2052，2026-08-26）

- **現象**：主任讀取分校待點名堂次時，單一歷史學生時段重疊會讓整個 `class-sessions` 查詢回 HTTP 422，畫面因此無法載入。
- **根因**：讀側為補齊按堂／月結堂次而觸發物化；既有資料衝突雖然應由寫入邊界攔截，卻把例外一路拋到列表 API，形成讀取請求的全量失敗。
- **強制規則**：讀側投影只能對單一物化單位隔離已知的 `SlotOccupiedException`，記錄不含個資的診斷線索後繼續其他課程／日期；不得放寬正式建立或調整堂次的學生重疊寫入防護，也不得用靜默忽略取代稽核紀錄。
- **測試必補**：主任同日列表遇到跨課程歷史重疊時仍回 200、衝突堂次不被強制建立、其他可物化資料仍照常處理；回歸測試必須在移除隔離邏輯後失敗。

### R125. Bug 回報附件必須支援貼上、拖曳與選檔三條入口（2026-08-26）

- **現象**：Bug 回報只有檔案選擇器，使用者必須先把截圖另存到檔案，再重新挑選，導致回報流程中斷。
- **強制規則**：貼上圖片、拖曳圖片與選檔必須進入同一套格式／大小／數量驗證與預覽生命週期；貼上純文字不可 `preventDefault`，以免破壞描述欄輸入。圖片預覽使用的 object URL 在移除、關閉、送出成功與元件卸載時都必須釋放；後端驗證仍是最終權威。
- **對標**：GitHub、GitLab、Jira 都把拖曳／貼上／選檔作為同一個附件工作流；Uppy 與 react-dropzone 的維護測試也分別覆蓋貼上檔案、drop pipeline、文字貼上不攔截與限制驗證。
- **測試必補**：圖片貼上會阻止預設行為並顯示預覽；純文字貼上保持原事件；拖曳圖片可加入；非法格式／超過 5MB／超過 5 張會顯示原因；送出傳遞原始 `File` 且預覽 URL 會 revoke。移除任一入口後，對應測試必須失敗。

### R126. PaymentReport 長備註確認入帳不可因 legacy Payment.Note 溢位失敗（in-app #244／GitHub #2065，2026-08-26）

- **現象**：洪家溱的付款回報含跨課程核帳說明，主任按「確認入帳」無反應；Sentry #2064 記錄 Payment.Note SQLSTATE 22001／1406。唯讀 production probe 顯示 report #1557 仍 pending、沒有 Payment／Invoice 半套資料，確認交易已正確回滾。
- **根因層級**：F6 輸入邊界的架構設計缺口，`payment_reports.note` 已允許 500 字，但下游 `Payment.Note` 仍是 VARCHAR(255)；另外 confirm 在 transaction 外先讀 pending，沒有把狀態鎖定與重查放在同一交易內。
- **對標**：Stripe 的付款狀態生命週期與 idempotent retry、Laravel Cashier Stripe 與 Saleor 的受控交易／狀態模型都要求狀態轉換可重試且不可重複；本系統以 Payment.Note TEXT 保留完整來源備註，並在確認 transaction 內 `lockForUpdate`，不截斷、不重複入帳。
- **強制規則**：任何付款回報可接受的備註長度，所有下游付款紀錄欄位都必須可承載；確認請求必須在 transaction 內鎖定 PaymentReport 並重新確認 pending。migration rollback 不得為了回復 VARCHAR 而截斷帳務備註。
- **測試必補**：500 字中文備註可確認且 Payment.Note 完整相等；確認重試回 422 且 payment_report_id 只有一筆 Payment；交易失敗後 PaymentReport／Payment／Invoice／Paid 維持原子狀態。
### R127. 堂次轉移必須同步扣堂台帳與衍生計數（2026-08-27）

- **共用方案個案（F4，2026-12-21）**：同一位老師可以真正代課，不能只憑老師或科目不同推斷轉課。已確認的跨科更正須限定堂次和所有關聯列，保留評量原作者與內容。單科歷史已完成堂次與共用帳淨扣堂可能不同，重算單科後還要核對方案帳、兩科可用餘額與固定時段，避免誤釋出座位。回歸見 `ExactPackageSubjectCorrectionTest`。

- **現象**：舊版轉移流程只搬 `ClassSession`、評量與點名，`session_deduction_ledger` 仍留在來源合約，造成新合約已上堂數與扣堂紀錄不一致，並使課程被標為待對帳。
- **強制規則**：轉移以 `ClassSession` 所屬合約為唯一擁有者；同一交易內同步評量、點名、扣堂台帳，最後只能透過 `SessionDeductionService` 重算來源／目標計數。既有資料修復須使用明確 allowlist、dry-run、備份、交易與 post-check，不得直接改 `UsedSessions`。
- **測試必補**：轉移含扣堂 ledger 的已上課堂次後，ledger owner 與來源／目標 `UsedSessions` 必須一致；目標同時段衝突或來源／目標學生科目不符時整批不變。

### R128. 取消或請假堂次的評量必須在寫入與既有資料掃描兩層清理（2026-08-27）

- **現象**：堂次已取消或請假，行事曆與課程不再列為有效上課，但仍殘留 pending `LearningRecord`；夜間堂數對帳因把來源衝突當成差異，可能顯示「差異 0」的項目。
- **根因**：部分取消路徑只更新 `ClassSession.Status`，未同步作廢評量；對帳報告又把非數字的來源完整性問題混進數字差異清單，且已寫出的快照不會因資料修復自動重寫。
- **強制規則**：取消／請假／停課的 model-save 與 nightly sweep 都必須作廢 live 評量／簽到；`attended`／`completed`／`late` 才是評量填寫率的有效分母。夜間堂數對帳只呈現 `abs(expected-recorded) > threshold` 的數字差異，其他資料完整性問題走獨立清理與稽核。
- **防再犯**：主任總覽的填寫率要顯示整體分母、待填堂數與需跟進老師，並放在預設可見的位置；不能只放在折疊的「近期分析」或只顯示百分比。
- **測試必補**：scheduled→cancelled、同狀態 cancelled 重送、nightly stale sweep、API 既有快照零差異過濾，以及評量填寫率排除取消／請假並保留遲到／完成案例。

### R129. 已上誤改回未上必須是完整的可稽核反向交易（2026-08-28）

- **現象**：同一堂課在請假、未上、已上之間被反覆操作時，若只改 `ClassSession.Status`，評量、點名與扣堂台帳會留在舊狀態，進而污染已上堂數與科目／評量統計。
- **強制規則**：`attended`／`late`／`completed` → `scheduled` 必須在同一交易內作廢該堂 live 評量與點名、以原扣堂分鐘寫入一次反向台帳、重算課程計數並留下稽核快照；不得直接改 `UsedSessions`，不得產生第二筆評量。固定事故修復只能使用 allowlist 命令，身份、日期、時段與目前狀態任一漂移就停止。
- **防再犯**：正常狀態 API 與受控資料修復都要共用「非出席不得有 live 評量／點名」不變式；請假撤銷只能走專用 cascade，不得用「先改已上再改未上」繞過流程。
- **測試必補**：反向交易乾跑不寫入；執行後狀態、評量、點名、台帳與課程堂數一致；重跑不增加 reverse 或稽核列；目標身份／狀態漂移時整批不變。

### R132. 跨日調課目標必須先確認原堂次存在，避免留下日曆孤兒（GitHub #2002，2026-08-29）

- **現象**：舊版跨日調課先寫入 `schedules.status=scheduled` 目標，再由另一個請求移動 `ClassSession`；若原堂次不存在或後續請求失敗，會留下有 `original_schedule_id` 但沒有對應 `ClassSession` 的排程。日曆為避免提供無法點名／代課的 ghost，會刻意不顯示它，造成排課與衝堂讀取結果不一致。
- **根因層級**：跨請求的兩階段寫入沒有在第一個寫入邊界驗證可移動的原堂次；讀側隱藏 ghost 是必要防護，但不能取代寫入前的不變式。
- **強制規則**：跨日 `scheduled` 目標只有在 `original_schedule_id` 指向的原日期／開始時間存在未取消、未作廢的 `ClassSession` 時才能寫入；沒有原堂次時回傳可理解的 422，且不得留下目標排程。已有原堂次的合法 legacy flow 維持相容。
- **安全邊界**：本修復只攔截新的無效寫入，不修復或刪除既有 production orphan；既有日曆仍不把無 `ClassSession` 的跨日目標畫成可操作課卡。
- **測試必補**：無原堂次的跨日目標回 `source_class_session_missing` 且無 schedule row；有原堂次仍回 201；移除 guard 後前者必須失敗。

### R130. Laravel 記錄器呼叫必須走 Facade namespace，錯誤處理不可因記錄失敗再崩潰（GitHub #1959/#1967，2026-08-29）

- **現象**：Sentry 連續記錄 `Class "Log" not found`；公開分校清單與內部 opcache／排課／薪資例外路徑在原始錯誤發生後，又因呼叫全域 `\\Log` 而拋出第二個錯誤，遮蔽原始原因並把預期 fallback 變成 HTTP 500。
- **根因層級**：應用程式 namespace／錯誤處理的工程一致性缺口；Laravel 的 `Log` 是 `Illuminate\\Support\\Facades\\Log`，裸 `\\Log` 不是可攜的 framework facade。
- **強制規則**：`backend/app` 與 `backend/routes` 的記錄呼叫必須使用明確的 Laravel facade（import 或完整 namespace）；全域 `\\Log::` 禁止重新出現。錯誤路徑至少要有一個測試證明原本的 fallback／錯誤回應仍可返回。
- **測試必補**：`LoggingFacadeNamespaceTest` 掃描應用程式與 API route；`CampusControllerTest::test_list_public_returns_empty_array_when_schema_probe_fails` 固定 public branch fallback 不被 logging exception 破壞。

### R131. 固定排課重整必須先攔截重複目標，不能把唯一索引錯誤當成正常流程（GitHub #2043，2026-08-29）

- **現象**：固定排課重整產生兩筆相同日期／開始時間的移動目標時，兩階段暫存雖能避免交換碰撞，第二筆落位仍會觸發 `uq_class_session_slot` 的 raw 1062，主任只看到伺服器錯誤。
- **根因層級**：排課設定輸入與批次重整邊界缺少「批次內目標唯一」前置不變式；外部已佔用檢查不會看見同一批次中另一筆尚未落位的目標。
- **強制規則**：`ClassSessionContractReflowService` 在任何暫存／寫入前，必須以課程、日期、開始時間檢查批次目標唯一；重複目標走既有可理解的時段衝突 422，不能放寬資料庫唯一索引或讓交易部分提交。
- **測試必補**：兩筆未鎖定堂次收斂到同一目標時，測試必須證明回傳 `SlotOccupiedException`，且來源日期與所有關聯資料維持原狀；移除前置檢查後測試應重現 `uq_class_session_slot` 1062。

### R132. 工作台部分資料失敗不得隱藏仍可處理的待辦（GitHub #1618，2026-08-29）

- **現象**：老師今日點名／評量資料正常，但家長回覆計數 endpoint 回傳 500 時，工作台把所有待辦誤顯示為「待確認」，連仍可執行的「修改評量」也被隱藏。
- **根因層級**：不同重要性的資料來源共用一個 OR 錯誤旗標；可選的回覆摘要失敗被當成整個主要工作佇列失敗。
- **強制規則**：點名、評量、逾期補填與今日課表等關鍵來源失敗時仍須 fail closed，不能顯示全清；回覆摘要單獨失敗且已有其他待辦時，必須保留可行動項目並顯示部分載入提示；只有在沒有其他可行動項目時才顯示不完整狀態。
- **測試必補**：real Vue Playwright 必須覆蓋「只有回覆計數失敗」情境，證明主待辦與 CTA 仍可見、部分錯誤可讀，且不誤顯示「今天沒有待完成工作」。
- **2026-09-24 延伸（in-app #319）**：等待中的補填提醒／回覆計數也不得在關鍵點名與課表來源完成、且已有可行動項目時，把整張今日待辦卡留在 skeleton。此時可顯示已知項目與 CTA，但數量須標「至少」、順序標為暫定；關鍵來源仍在載入或失敗、或尚無已知任務時，維持載入／不完整狀態，禁止假全清。回歸需以延遲補充來源的實際 Vue 畫面驗證。

### R133. 移除固定時段不得把保留堂次當成新增衝堂（2026-09-02）

- **現象**：固定課程由週三＋週四編輯為只剩週三時，重整未來堂次可能把週四堂壓到已有的週三堂，衝堂檢查因此阻擋整個儲存。
- **根因層級**：固定合約同步把「刪除舊時段造成的排程重排」與「新增／移動到新時段」共用同一個目標占用語意；保留的鎖定堂次不是新預約，卻被 reflow 當成外部目標。
- **強制規則**：先比較編輯前後固定時段。純移除只能跳過保留的鎖定自有目標並把未鎖定堂次放到下一個有效週期；新增或變更到新時段仍必須走完整衝堂檢查，不能用課程 ID 一律放寬。
- **測試必補**：週三＋週四移除週四可存、保留週三不自撞、真正新增到已占用時段仍回 `SlotOccupiedException`；移除 pure-removal 分支後前兩者必須失敗。

### R134. 老師工作台重整不可用 loading 取代既有課表（2026-09-02）

- **現象**：老師切換週次／分校或背景刷新時，課表先消失成 skeleton，工作佇列也同步閃爍；課表事件雖有資料，導向卻因缺少 `classSessionId`／學生 ID 而無法開啟對應詳情。
- **根因層級**：非同步重載狀態與「尚未有任何成功資料」共用同一個 render branch，且 SessionViewModel 到工作台 event 的映射漏掉既有導向契約欄位。
- **強制規則**：第一次載入才顯示 skeleton；後續刷新保留 last-known-good projection，以 busy／可重試狀態呈現更新。課程格必須使用既有 session 導向，不能另造只改文字的 click handler；TeacherHome 變更不得改變 admin／director 的 mount guard。
- **測試必補**：成功後刷新不顯示 skeleton、失敗保留課表並可重試、課程格帶完整 session target、sticky 標題在手機／桌面規則一致，以及 admin／director mount guard 維持原狀。

### R135. 付款結清與待核對回報狀態應各自獨立，且誤填日期必須有安全更正入口（in-app #249, #252，2026-09-06）

- **現象**：
  1. 共用方案已完成收款（Paid=1）的課程，若存在一筆尚未審核的待處理回報（pending_report），課程列表會被 `pending_report` 覆蓋而顯示為未結清，導致同方案科目付款狀態不一致（#249）。
  2. 排課或編輯課程時，若誤填了繳費日期，畫面上缺少直接清空改為未繳費的安全操作；而若已有正式收款台帳，直接清空又會破壞稽核紀錄（#252）。
- **根因層級**：
  1. 結清事實（Settlement fact）與回報審核流程（Report review workflow）被耦合在單一屬性賦值上；讀取端直接把 `pending_report` 優先於 `isFullyPaid`，遮蔽了已結清狀態。且提醒列表僅以 anchor class 查詢回報，漏掉同方案非 anchor 成員的回報。
  2. 日期輸入欄位在前端缺少 draft 狀態的清空按鈕，且與帳務台帳鎖定（locked）狀態未區分引導，缺少前往帳務更正的直接連結。
- **強制規則**：
  1. 結清事實優先（`isFullyPaid` 成立時為 `paid`），同時保留 `latest_payment_report_id` 與摘要供顯式審核；方案下任一成員有待審回報時，提醒列表與導向必須能辨識整個方案與所有成員。
  2. 前端繳費日期欄位提供獨立的草稿清空能力；當處於帳務鎖定時，明確提示不可直接清空並提供「前往帳務更正」按鈕，且在切換前防範未存草稿遺失。
- **測試必補**：
  - `StudentClassPaidStatusTest::test_paid_course_keeps_pending_report_visible_without_losing_paid_status`
  - `TuitionAlertMixedScenarioTest::test_paid_package_with_non_anchor_pending_report_appears_in_tuition_alerts`
  - `CoursePaymentDateField.test.js` 覆蓋草稿清空、鎖定時引導更正與未就緒時 fail-closed。

### R136. 老師容量與排程例外必須在所有寫入邊界共用，且物化堂次要精確到開始時間（in-app #253，2026-09-07）

- **現象**：一對一與一對二課程在同一老師、同一時段重疊，行事曆顯示超過容量；同一天另一個開始時間已有堂次時，舊的同日代課例外檢查仍可能放行錯誤的孤立 scheduled row。
- **根因層級**：批次建課、快速加課、課程編輯各自有寫入路徑，未全部呼叫同一個 teacher／class-type capacity guard；同日例外守衛只比對日期，將「同一天但不同開始時間」誤當成目標堂次已物化。
- **強制規則**：所有建立或改動老師／時段的寫入都必須在 mutation 前呼叫共享容量守衛；同日代課例外只有在同一課程、同一日期、同一開始時間存在未取消的 `ClassSession` 時才能建立。讀側可隱藏歷史 orphan，但不得以資料修復取代新的寫入不變式。
- **對標**：Google Calendar FreeBusy、Microsoft Graph `getSchedule` 都以具體時間區間查詢可用性；Cal.com 的 reservation／conflict tests 也使用半開區間與原子保留語意。本修復只採用這些邊界原則，不複製外部程式碼。
- **測試必補**：批次 enrollment、add-session 與 check、course teacher update、同日不同開始時間的 substitute target 都必須證明衝突回應／無部分寫入；移除任一寫入邊界 guard 時對應測試必須失敗。

### R137. Bug follow-up 幂等键不能只用共享 issue URL（2026-09-07）

- **現象**：Phase-A acknowledgement 與 Phase-C follow-up 都包含同一個 GitHub issue URL；若 workflow 只用 URL 判斷「已留言」，post-deploy 的公開驗收留言會被錯誤跳過。
- **強制規則**：同一 bug 的不同生命週期留言必須以完整、精確的留言 payload（或明確的事件 marker）區分；shared URL 只能驗證連結存在，不能作為留言幂等鍵。
- **測試必補**：已有相同 issue URL 的舊留言時，follow-up workflow 仍必須新增一次精確 payload；同一 payload 重跑才可安全 skip。

### R138. 唯讀堂數投影不可在覆寫後遺失原始漂移（in-app #281，2026-09-12）

- **現象**：課程卡依出席證據顯示 4／4 堂已用完，但營運信任中心仍以資料表殘留的 `RemainingSessions=1` 顯示「已付未排」Critical；課程 API 又先覆寫回傳堂數再比對，因而把原始漂移標為正常。
- **根因層級**：同一個唯讀請求混用了持久化計數器與 canonical 出席／扣堂投影，且沒有在投影前保留兩者，造成營運決策與課程卡呈現雙重真相。
- **強制規則**：投影前先保留 stored counters，回傳 canonical 顯示值時仍須以 stored-versus-canonical 判定 `review_required`；營運收入風險不得把 canonical 已耗盡的整堂課列為 stranded，但資料品質警示必須保留。部分分鐘餘額仍是權威，不得套用整堂排除。
- **安全邊界**：GET、摘要與診斷只能讀取和標示，不得自動更改課程、出席、扣堂或付款資料；跨校摘要必須維持 campus scope，批次診斷不可退化成逐課 N+1。
- **未來堂次邊界（2026-11-15，#5197）**：canonical 已用堂數排除未來日期的出席／扣堂證據。若提前標記為 attended／late／completed，不得又從保留排課排除而釋出額度；唯讀轉用預覽須拒絕此不一致狀態，並保留已發生課程的正常扣堂。三種狀態都要有回歸，不修改權威的日期截止規則來配合預覽。
- **測試必補**：同一筆 stored 餘額漂移要同時證明 Critical 消失、對帳警示仍在、API 顯示 canonical 餘額並回傳 stored 診斷，而且資料庫原值不變；另以部分分鐘案例證明不會被錯誤排除。

### R139. `IsContractException` 是「不在每週固定時段」，不是「在合約期間外」；期間外一律讀取時推導（in-app #536，2026-11-13）

- **現象**：一堂已上的課被單堂改派到開始日較晚的合約，課程管理顯示的開課日晚於這堂課，使用者以為資料錯。
- **根因層級**：歸屬（誰擁有這堂課）家族。改派服務允許此事（Founder 決定 #5198 選項 A：不擋、不動開始日），但沒有任何畫面說明；排查時差點把期間外塞進 `IsContractException`，而該旗標的定義是 `ContractScheduleMatcher::matchesContract`（星期／開始時間／時長是否對得上合約固定時段），而且前端 `rowOccupiesPurchasedQuota` 會用它決定是否佔額度。
- **強制規則**：不可重用或改寫 `IsContractException` 表示期間外。「堂次日期早於合約 `StartDate`」只在讀取時由 `App\Support\ContractPeriod` 推導（API 欄位 `before_contract_start`，畫面標籤「合約期間外」），不儲存、不影響額度與扣堂。規則只定義在這一處，SQL 與 PHP 共用。
- **另記（未在此修）**：改派服務用 query update 搬堂次，不會觸發 `ClassSessionObserver::syncContractExceptionFlag`；改派後每週時段旗標可能與目標合約的時段不一致。凡以 query update 繞過 observer 的服務，必須自己重算 observer 推導的狀態。
- **測試**：`ClassSessionBeforeContractStartTest`（改派成功、開始日不動、`IsContractException` 不變、API 推導旗標）。

### R140. SQL 裡的「今天／現在」必須是 app 時鐘的綁定值；`CURDATE()`／`NOW()` 跟資料庫 session 時區（夜間檢查 16:00–24:00 UTC 差一天，2026-11-13）

- **現象**：`VerifyBugReproductionsTest::test_shared_pool_member_generation_stopped…` 在 UTC 16:00–24:00 之間（台北 00:00–08:00）跑 CI 時隨機失敗（0 !== 1），與 PR 內容無關。
- **根因層級**：時間來源。堂次日期（`ClassSession.SessionDate`）與 app 都用 Asia/Taipei，但 `bugs:verify-reproductions` 的 SQL 用 `CURDATE()`／`NOW()`，那是資料庫 session 時區（CI 的 MySQL 是 UTC）。兩個日曆差一天時，「昨天的課」被算成「今天」；夜間排程剛好就在這個時段跑。
- **強制規則**：唯讀檢查／盤點的 SQL 以 `App\Support\AppClockSql::bind()` 的 `:app_today`／`:app_now` 取值（同一個瞬間、app 時區、綁定參數），不寫 `CURDATE()`／`NOW()`／`CURRENT_DATE`。`AppClockSqlTest` 會掃 `app/Console/Commands` 與 `app/Support`。
- **另記（未在此修，交易性程式）**：`GenerateForwardSessions.php:110`、`BusinessDigestService.php`（多處）、`AttendanceController.php:200`、`TeacherAttendanceController.php:241`；後兩者是 DB 時鐘寫入／比較，需先確認再改。
- **測試**：凍結在台北 00:30（= UTC 前一天 16:30）與 12:00，同一組資料算出相同筆數。

### R160. 清理腳本只能刪「可重新產生」的東西，且要用明確的白名單與目錄邊界（`prune-agent-worktrees.sh`，retro #5201，2026-11-14）

- **現象**：清理 agent worktree 的腳本第一版把整個 `backend/storage/` 當快取，會刪掉 `storage/app/` 下的修復快照與公開檔案；快取樣式沒有目錄邊界時，`frontend/node_modules-notes.txt` 這類檔名也會被當成快取；使用者設定 `status.showUntrackedFiles=no` 時，未追蹤檔案不會出現在 `git status`。
- **根因層級**：刪除型工具把「忽略清單」當成「可丟棄清單」，並信任使用者環境的 git 設定。
- **強制規則**：只排除明確列出的可重生快取（`storage/framework/{cache,sessions,views,testing}`、`storage/logs`、依賴與建置產物），每個樣式以 `/` 結尾或整名比對；`git status` 一律明確帶 `--untracked-files=all`；`status` 失敗就保留 worktree。
- **測試**：`scripts/tests/test_prune_agent_worktrees.py`（暫存 repo；未追蹤檔、`storage/app/repair-snapshots`、`storage/app/public`、`node_modules-notes.txt` 都保留，只有快取的 worktree 才會被移除）。協調者流程見 [`docs/agents/orchestration.md`](agents/orchestration.md)。

### R161. 實作者 agent 的常設規則只放一份：`IMPLEMENTER_BRIEF.md`（retro #5201，2026-11-14）

- **現象**：同一天有三個測試在空清單上通過、共用元件改動漏列使用者、對話框搬進共用 Dialog 後層級／焦點錯誤；每次都靠協調者臨時在任務說明裡重複交代。
- **強制規則**：實作者的通用做法（起手、測試、UI 證據、共用元件使用者清單、巢狀對話框檢查）只寫在 [`docs/agents/IMPLEMENTER_BRIEF.md`](agents/IMPLEMENTER_BRIEF.md)，協調者的檢查表在 [`docs/agents/orchestration.md`](agents/orchestration.md)；本檔不重複條文。新的實作者踩坑，先補那兩份檔，再在這裡記一條指向它們的紀錄。
- **2026-11-17 實例（in-app #564）**：帳務卡片改呈現排序時，定位仍用舊首列判斷，選中課程移後會跳過捲動。`AccountingLedgerContractOrder.test.js` 與實際 viewport 回歸涵蓋「舊首列移到末列」；共用方案收款主卡與批次分配仍讀原有集合。此為上述 UI 任務證據與共用使用者檢查的案例。

### R162. `AppServiceProvider::boot()` 裡直接註冊的 model observer 從未觸發；推理說「有效」不算證據（TD-065，2026-11-19）

- **現象**：員工高嚴重度通知的 LINE 推播（`Notification::observe(...)`）寫好半年，CI 診斷證明從來沒有 listener（`has_created=false`）。#766 的 `ClassSession` 稽核是同一個坑。過程中我先用 provider 載入順序「推理」出它有效，還據此推翻了 Founder 的刪除決定，後來被 CI 證明是錯的。
- **根因**：`bootstrap/app.php` 在 kernel bootstrap 之前就 `register` 了 `AppServiceProvider`，它的 `boot()` 會比 `DatabaseServiceProvider::boot()`（設定 `Model::setEventDispatcher`）早執行，所以在這裡呼叫 `X::observe()` 什麼都不會做，也不會報錯。
- **強制規則**：observer 只能在 `$this->app->booted(...)` 裡註冊，或寫在 model 自己的 `booted()` 裡。要判斷「某段程式碼在正式環境有沒有執行」，先看實際證據（CI 診斷、log、資料列），再下結論或去修正別人的決定。
- **測試**：`tests/Unit/AppServiceProviderObserverRegistrationTest`：`boot()` 裡在 `$this->app->booted(` 之前出現 `::observe(` 就失敗。

### R163. 評量記錄的刪除與覆寫一律留快照，query-builder 刪除由測試擋住（TD-074，R100 結案，2026-11-20）

- **現象**：R100 只修好課程重建的其中一條路。請假重建、另一段課程重建、drift 修復孤兒仍然用 `LearningRecord::where(...)->delete()` 或 `DB::table('LearningRecord')->...->delete()` 直接刪掉老師寫的內容；改內容時也不留舊版。
- **修法**：把快照放進 `LearningRecord::booted()`。`deleting` 在有老師正文或主任留言時寫一列；`updating` 在老師正文欄位有變更、且舊版是老師寫的內容時寫一列。兩種都寫進 `learning_record_author_snapshots`，`new_teacher_id=0`。大量刪除改成 `->get()->each->delete()`。畫面與作者證據只讀 `new_teacher_id > 0` 的列，所以行為不變。
- **坑**：model hook 裡要讀關聯，必須用 `loadMissing()`。非正式環境開了 `Model::preventLazyLoading`，多列 `get()` 回來的 model 一 lazy load 就丟例外，正式環境反而看不出來。
- **測試**：`tests/Unit/LearningRecordDeleteThroughModelTest` 掃 `backend/app`：出現 LearningRecord 的 query-builder 刪除就失敗，只允許 `ResetDataController` 與 `StudentController::purgeStudentRecords`。`FilledAssessmentTeacherLockTest` 驗證刪除與覆寫的快照。

### R164. 等 Founder 按的 release train 鎖定舊 SHA；之後合併的東西不會跟著上（2026-11-20）

- **現象**：一班 train 目標是較早的 SHA，Founder 還沒按 approve；排程看到「已有 train 在等」就不再發新的。結果之後合併的 13 個 PR（包含 Founder 已批准的 drop migration）都卡在後面，一次核准只能上一小段。
- **作法**：請 Founder 按之前，先比對 train 的 `Resolved activation target` 與 `origin/main`。如果 train 還沒核准、而且已經落後，就取消它（`waiting` 狀態要用 `actions/runs/{id}/force-cancel`），再 dispatch `release-train`，讓一次核准涵蓋全部。drop／contract migration 要等移除讀取端的 PR 先上線，才能合併（expand → contract），不可以跟讀取端移除排在同一班。

### R165. 補排只能挪「沒人排過」的堂；第二次補排不可把第一次挪回去（in-app #679／#6442，2026-12-19）

- **現象**：堂數固定、沒有空堂的課，在「預排」日期按「補排此堂」，系統把最後一堂未上課挪過去；再補排另一個日期時，又挪了剛補排好的那堂，前一個日期退回「預排」。
- **強制規則**：`StudentClassController::detectAddSessionConflict` 選要挪的堂（add-session 與 add-session/check 共用）只取 `systemMayMoveSession()` 為真的堂：不在固定時段外（`IsContractException`），且備註沒有 add-session 的標記「系統加課／系統調整堂次」。add-session 新增或挪動一堂時，主任填的備註放前面、標記一定附在後面（超過 255 留尾端）。沒有可挪的堂時照容量回 `SESSIONS_FULL`（訊息與建議用「續課」，跟按鈕同名）；補課表單與行事曆加課視窗收到它時把沒用的「重新檢查」換成「續課」（老師沒有續課入口，按鈕直接拿掉），不加說明文字。
- **補排前先查空位**（#6790、#6791，F3，2026-12-28）。非方案堂數制一律用 `ContractScheduleQuota::roomForNewLessons` 核對已排與扣堂，有空位就新增。不要先數所有未取消的列，否則其他日期已核准的請假也佔位。沒有可挪堂次仍須核對扣堂，避免已扣堂但沒有對應堂次的簽到被當成空位。只檢查「剛補好的日期還在」會漏掉另一堂被移走的狀況。`AddSessionConflictTest::test_confirming_the_sixth_projected_lesson_preserves_the_other_five` 送出後重讀預排，核對每個舊日期的堂次編號，再重送一次確認沒有多排。
- **禁止**：不要用 `OriginalSessionDate`（出生日）判斷「人排過」。改上課星期、加減星期或改開始日時，系統會原地重排堂次而出生日不變，會把沒人碰過的堂當成人排過，補排變成誤擋並叫人續課（審查兩次退回）。
- **已知缺口**：行事曆「調課」挪到固定時段的堂次沒有標記，補排仍可能挪它（#6442 之前就如此），見 TECH_DEBT TD-106。
- **測試**：`AddSessionConflictTest::test_second_makeup_never_moves_*`（依回報順序重現；日期都在合約星期上；含主任填備註的新增與挪動）、`test_makeup_still_moves_a_lesson_a_weekday_edit_re_dated`（改星期、加星期）、`QuickAddSessionModal.test.js`、`CalendarExtraLessonModal.test.js`。

### R166. 每週時段投影要扣掉「已調到別天」的原訂日，而且調走的那堂剛好算一堂（#6582，2026-12-25，F5）
- 調走的堂次只留 `OriginalSessionDate`，原訂日沒有列；投影只看「那天有沒有列」就會再排一次，還會把後面真正的一堂擠出購買堂數。
- 唯一規則：`ContractSessionSchedule::movedAwayDatesByClass`，`session-dates` 與 `ClassSessionIndexProjectionService` 都用它；堂數制把結果交給 `computeEffectiveSessionDates` 的 `$moved`，不要在外面自己扣日期。外面扣會多算或少算：新日期若也有 `schedules` 列，走訪會把同一堂算兩次（#6589 第二次覆核退回）。
- 不確定就保留日期：現在排在固定上課星期（改上課星期會原地重排、出生日不變，R165）、那天有固定時段沒被調走、課程沒有自己的時段、那天另有 `schedules` 排課。比個數或整天刪會藏掉真課（第一次覆核退回）。代價見 TECH_DEBT TD-107。
- 沒有列的過去日期是「未點名」，不是「預排」：畫面一律用 `projectedSessionLabel()`。`MovedLessonOriginProjectionTest` 鎖住，含所有調課組合的總堂數。
- 固定星期中途新增（#6802、in-app #698）要分開查實體與投影。對照課程設定 PUT 前後的 ClassSession／評量，以及 session-dates：原有未點名仍可補登，新增星期從台北編輯日算起；舊課第一次設定也要保留原本空白的期間。同星期的時段增減須比對過往的開始與結束時間，另驗證單日點名及補登把投影轉為實體的路徑。堂數制要在計入購買堂數之前選當日適用的星期，單日實際排課、移堂原日與取消仍各走既有規則。
- #6802 續驗（F3）。先編輯固定星期，再開單日點名，最後重讀課程管理。四堂課若有三天尚未點名且沒有實體列，最多只可再排一堂。4/22 編輯新增的第四堂在 12 時結束，須分別模擬 11 時 59 分 59 秒、12 時整與 4/27 才首次點名。已結束的 4/22 仍可補登，不能換成 4/27。預覽和補建都要用同一組生效日期，已點名、改期、取消、請假及待補建的行事曆預約各自核對，避免重複占位。另改開課日後，只有完整重建才清除舊時段歷程。保護已點名資料的部分同步仍要保留原歷程。見 `MovedLessonOriginProjectionTest`。

### R168. 先預覽再寫入的批次動作：判斷依據要在鎖內讀，也要全部算進預覽版本（#6627／#6650，2026-12-26）
- 進交易前算好的名單，鎖定後已經過期。先鎖完所有列，再做第一次一般讀取，之後才判斷。
- 預覽版本只含那一列本身不夠：點名被作廢、扣堂被沖銷後，原本被拒絕的會變成可寫。版本要包含所有依據（含已作廢）和判斷結果。
- 「合約已結案」的時間要連時刻一起比；只比日期，會把早上上課、傍晚才結案當成課前已結案。
- 碰共用方案前，用 `CoursePackage::isOwnedBy()` 確認方案屬於這位學生和他目前的分校。`LessonNotHeldTest` 鎖住以上各點。

**共用方案預覽（2026-12-26）**　課中與下課後的可排日期可能不同，即使各科堂數完全一樣。套用時須在交易內核對學生校區、成員歸屬、操作者及原課表，重算後比對新增與移除的日期和時段。舊預覽失效就重新確認。測試見 `SharedPoolRebalanceTest`。

### R169. 共用方案的上限只看方案剩餘預算，不可拿單科列數去比方案總堂數（#6673，2026-12-26）
- `SessionCount` 在共用方案成員上是「整個方案買幾堂」。續課後單科列數會超過它；用它截斷會補 0，用它「取消多的」會把剛補好的未來課取消掉。兩邊都要改：只改補排、沒改 `applyExtension` 的收尾，第一版就這樣被退回。
- 共用方案要收課只走 `SharedPackagePlanningService::sharedPoolExcess`（從整個方案的尾端收）；已取消的時段不復活、不拿來湊數。
- `buildSessionsForCount()` 一定會排「給它的那一天」，不論星期。只有合約真正的首堂日可以直接給；用今天當起點時先移到固定星期（`SharedPoolFill::candidateStart`）。
- 測試要凍結時間並逐堂比對日期與時間，只比堂數會漏掉排錯星期。`SharedPoolRebalanceTest` 鎖住。

### R170. 復原不分「取消前是預排或已點名」，都要先核對名額（#6911，2026-12-30，F1）
- 取消會釋出名額。之後另一科點名或補排到別天，名額就用掉了；復原已點名的課會再扣一次。只在 `previousStatus === 'scheduled'` 核對，就會讓買 1 堂的方案扣 2 堂。
- 任何把取消的堂次變回有效的入口，都先過 `CancelledLessonCapacity::guard`（先學生鎖，再課程、方案），不可依先前狀態跳過。
- 測試要含「名額被別人用掉」：同方案另一科、同科補排，並驗證拒絕後堂次、點名與餘額都沒變。`CancelledLessonCapacityTest` 鎖住。

### R171. 回滾重建前端，要和正式 build 用同一份設定，並比對產物（#6912、in-app #704，2026-12-30）
- 前端旗標只在 build 當下寫進產物，讀不到就是關。12/29 一次 build 失敗後的回滾沒重寫設定，三個前端旗標跟著掉，「管理課程」按鈕消失約 23 小時；health 和版本號都正常，所以沒人發現。
- 正式 build 與回滾重建都只走 `write_frontend_build_env`。回滾先還原後端旗標再重建；只改旗標的那班失敗也要重建。
- 「版本對」不等於「功能在」：`post-deploy-verify.py frontend-flags` 比對產物與後端設定。回滾不符就標未完成；smoke 只在這班有重建前端時擋下。
- 新增前端旗標時，部署腳本、`FRONTEND_FLAGS`、`perfFlags.js` 要一起改，`test_frontend_flag_lists_stay_in_step` 鎖住。
