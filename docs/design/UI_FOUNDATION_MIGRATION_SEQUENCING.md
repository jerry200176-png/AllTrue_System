# UI Foundation — migration sequencing

Companion to [`ALLTRUE_UI_FOUNDATION.md`](ALLTRUE_UI_FOUNDATION.md) (look and rules) and [`UI_AUDIT_2026-07-26.md`](UI_AUDIT_2026-07-26.md). Decision: #4659 (shadcn-vue template, Apple-style look). This is the single order; the older At*-pilot wave tables and the five waves in #4989 are retired.

Every PR touching `frontend/` gets a preview of the whole app (demo logins 主任/老師/家長, fake data) from the `ui-preview` workflow's sticky PR comment; review there in addition to the screenshots that [`PAGE_TEMPLATE.md`](PAGE_TEMPLATE.md) §9 requires (the one evidence rule).

## Order

One order, most used first (Founder decision 2026-11-13, #4989). It replaces the earlier step table and the wave lists in #4989; a page's PRs merge in this order unless a bug forces otherwise.

1. Director: 帳務中心 → 課程查找 → 學生管理 → 班級行事曆 → 出缺勤 → 學習評量 / 段考成績 → 報表與薪資 → 設定.
2. Teacher: 老師工作台 and its daily flow (點名, 評量, 課表).
3. Parent: 家長入口 (overview, 課表, 繳費, 學習), track #4986.
4. Whatever is left in `scripts/ui-legacy-pages.json`.

A routed page that is not in the nav registry is checked for usage first; an unused one is removed, not migrated.

### Where each page stands

Leaving `scripts/ui-legacy-pages.json` only means the page no longer imports `At*`. A page is done when it follows [`PAGE_TEMPLATE.md`](PAGE_TEMPLATE.md) and its §8 checklist passed. Update this table in the PR that changes a page's state.

| Page | State (2026-11-19) | Next |
|---|---|---|
| Template foundation (shadcn-vue on `--ds-*`) | done, #4951 | |
| Shared page parts (`components/ui/page`) | done, #5265 | add parts only on first need |
| 全站介面（`App.vue`） | 載入較久時在頁首顯示提示，完成後收起。操作結果在手機導覽上方顯示，可直接關閉。已移除最後一個 `At*` 元件。主畫面模式的頁首捷徑與底部導覽使用 Lucide 圖示，字型載入失敗時可繼續點按。 | 依 PAGE_TEMPLATE §8 驗收全站導覽 |
| 今日工作台 (`DirectorDashboard.vue`) | 版型參考頁。「今天」與「完整營運」採共用分頁，支援手機大字級點按與鍵盤切換，首屏顯示今天的待辦。待辦列已顯示的未讀通知和待審評量數，在今日摘要省略重複顯示 | 正式發佈後用主任身分唯讀驗證 |
| 課程查找 (`CourseManagement.vue`) | 主要版型已完成（#5295）。學生帳務會標出已併入同一期共用月結帳單的課程，並指向收款應使用的課程列。課程設定的分區標題、欄位與說明跟隨字級，手機控制至少 44px。 | 課程設定待正式版驗收。合約調整視窗：`ContractAmendmentModal`（提前結束／調整合約總堂數）與 `ContractAmendmentRevertModal`（撤銷調整）已改用共用 `FormDialog`，影響預覽、警示與錯誤留在視窗內，手機直向主要操作留在畫面內，移出 `ui-legacy-pages.json`、刪除全部 scoped CSS，版面守門 `course-contract-amendment-dialog`、`course-contract-revert-dialog`（`feat/ui-tpl-contract-amendment-dialogs`）；課程查找其餘 child modals 依序處理。 |
| 學生管理 (`StudentsList.vue`) | slices 1-10 merged: list, course cards, history section, student and course dialogs, renewal and promotion dialogs; slice 11 (cleanup: scoped CSS removed, last `At*` import removed, page left `ui-legacy-pages.json`) merged in #5831 | 整間分校及單一學生的月結續報在手機直向換行，取消及續報按鈕至少 44px；其他 child modals (`course-management/*`, `UniversalClassScheduler`) belong to 課程查找 and 帳務中心; next page: 帳務中心 |
| 帳務中心 (`TuitionCollectionPage.vue`) | done (#5859, #5861, #5862 + CSS cleanup): 帳單、月對帳表、登帳引導、收款紀錄、已結清課程與全部 5 個頁內彈窗皆改用 shadcn-vue / `components/ui/page`，移除全部 `At*` import（已移出 `ui-legacy-pages.json`）與 ~1,246 行舊 CSS | 子面板：`RefundDialog` 已改用共用 `FormDialog`（`feat/ui-tpl-refund-dialog`，版面守門 `tuition-refund-dialog`）；`FeeLedgerPanel`（代收代付）已改用共用版型：三張表在 1024px 以下逐筆堆疊、新增／收款／作廢用 `FormDialog`、移出 `ui-legacy-pages.json`，版面守門 `tuition-fee-ledger`、`tuition-fee-ledger-dialog`（`feat/ui-tpl-fee-ledger-panel`）；`LegacyPaidFlagActions`（「改成未繳」視窗）已改用 `FormDialog`、移出 `ui-legacy-pages.json`，版面守門 `tuition-legacy-flag-dialog`（`feat/ui-tpl-legacy-flag-dialog`）；`MonthlyBillingReview`（月結待核對課程）已改用共用卡片與表格、移出 `ui-legacy-pages.json`，版面守門 `tuition-monthly-review`（`feat/ui-tpl-monthly-billing-review`）；`ContractCard`（合約卡）已改用共用按鈕、欄位、`ConfirmDialog`（確認入帳）與 `FormDialog`（退回這筆）、移出 `ui-legacy-pages.json`、刪除全部 scoped CSS，版面守門 `tuition-contract-card`、`tuition-contract-card-reject-dialog`（`feat/ui-tpl-contract-card`）；`MonthlyDraftsPanel`（本月待開帳單）已改用共用卡片、表格、篩選晶片、選取列與 `ConfirmDialog`（確認開立）、移出 `ui-legacy-pages.json`，1024px 以下逐筆堆疊並提供可見的全選，版面守門 `tuition-monthly-drafts`（`feat/ui-tpl-monthly-drafts-panel`）；`PaymentAllocation`（登記收款）已改用共用按鈕、欄位與 `Alert`、移出 `ui-legacy-pages.json`、刪除全部 scoped CSS，合約改為一組以細線分隔的清單，手機直向每份合約的金額欄為整列寬，版面守門 `tuition-payment-allocation`（`feat/ui-tpl-payment-allocation`）；`BillQuickView.vue` 已不存在，其過期的 legacy 清單項目一併移除；帳務中心子面板全部完成，next page: 班級行事曆 / 出缺勤 整頁驗收；登記收款視窗 `PaymentEntryModal`（置中與右側面板）已改用 `Dialog` / `SheetContent` + `components/ui` 欄位與 `Alert`，移出 `ui-legacy-pages.json`、刪除 scoped CSS，版面守門 `tuition-payment-entry-center`、`tuition-payment-entry-right`（`feat/ui-tpl-payment-entry-sheet`）；`PaymentSlipModal`（繳費單預覽）已改用共用 `Dialog`（Esc、焦點、關閉後回到開啟處）、載入骨架與視窗內錯誤／再試一次，移除舊樣式，版面守門 `tuition-payment-slip-dialog-loaded`、`tuition-payment-slip-dialog-failed`（`feat/ui-tpl-payment-slip-dialog`）；`ReceiptModal`（電子收據）已改用共用 `Dialog`（Esc 只關收據、焦點回到開啟處、載入骨架、載入失敗可在視窗內再試一次、警示改用 `Alert`、五個操作至少 44px、紙張在預覽區內左右捲動、列印規則改用 `print:` 工具類別），移除全部 scoped CSS，版面守門 `tuition-receipt-dialog-loaded`、`tuition-receipt-dialog-failed`（`feat/ui-tpl-receipt-dialog`）；剩餘帳務子視窗：`AccountingLedgerModal`（分段進行）：切片 1 已把三個內層 `AtDialog`（已登記待確認入帳、開立這期帳單、載入中）改用共用 `FormDialog` / `Dialog`，載入骨架、讀取與操作失敗 `Alert`、填寫原因區塊與底部「登記收款」改用共用元件並刪除對應 scoped CSS，版面守門 `tuition-ledger-issue-dialog`（`feat/ui-tpl-accounting-ledger-shell`）；切片 2：標題列（切換學生、關閉）、未繳摘要、「要先處理」清單（細線分隔、操作改用共用 `Button`）與「合約」標題區改用共用元件並刪除對應 scoped CSS，版面守門 `tuition-ledger-overview`（`feat/ui-tpl-ledger-overview`）；切片 3：帳單表（逐筆堆疊的 `components/ui/table`）、收款時間線、已刪除課程的帳單備註與收款紀錄改用共用 `Table` / `StatusBadge` / `Button`，刪除對應 scoped CSS，版面守門 `tuition-ledger-invoices`（`feat/ui-tpl-ledger-invoices`）；切片 4：最後一個 `AtHelpDisclosure` 已移除（「為什麼？」改為原地展開、共用方案提示改為一行文字），`AccountingLedgerModal` 已移出 `ui-legacy-pages.json`，版面守門 `tuition-ledger-why`（`feat/ui-tpl-ledger-shell`）；切片 5：視窗外殼改用共用 `Sheet`（右側最寬 720px、手機全寬停在底部導覽上方、Esc／焦點由 Reka UI 處理，自製 Tab 迴圈與全部 scoped CSS 移除；登記收款面板模式下學生帳務保持掛載但隱藏），22 個單元測試改用 `teleport` stub，版面守門 `tuition-ledger-sheet-shell`（`feat/ui-tpl-ledger-sheet-shell`）；`AccountingLedgerModal` 全部完成，next page: 班級行事曆 / 出缺勤 整頁驗收|
| 當月學收 | migrated in #5270, page removed in #5464 | |
| 段考成績 (`ExamGradesPage.vue`) | slices 1-2 done: shell, header, round list, score table; the six `AtDialog` overlays are now `ConfirmDialog` (close, delete, discard unsaved scores), `FormDialog` (create/edit, delete reason) and `components/ui/dialog` (score entry); correction reason and edit history are inline panels in the score dialog (no stacked dialog). 手機登分依學生逐科直向排列，儲存錯誤留在視窗下方。App 中可直接跳到這一頁的主要內容。 | slice 3 split: 3a 各校段考日期 panel done (school cards, slot rows, template controls); 3b 教材範本庫 panel done (one list card, hairline rows with status badge, inline editor card, archive and unit-remove confirms); 3c 分數格 `ExamScoreCell` done (shared 44px row actions, ink pill for the picked score, scoped CSS removed; layout guard `exam-grades-scores` checks the 清除 size); 段考成績 left: whole-page §8 acceptance; next page: 學習評量 whole-page acceptance, then 報表與薪資 |
| 班級行事曆 (`SmartCalendar.vue`) | 頁首、列印與檢視切換、日期導覽、篩選工具列、日檢視日期列及載入／空白／重試狀態已遷移；老師清單可展開，窄螢幕課程列會堆疊顯示；有課日／週檢視的課程卡已補齊讀屏名稱，文字對比依老師底色調整；老師欄和週表頭支援三種字級並對齊時間欄；單堂詳情已改用 DetailSheet，保留主任／老師角色操作；課程卡支援滑鼠和鍵盤大字預覽，手機點選可閱讀完整姓名與科目；請假登記與舊版換代課視窗已改用 `FormDialog`（`feat/ui-tpl-calendar-leave-substitute`）；調課與加課視窗也改用 `FormDialog`，補登已結束時段改用站內確認，`calendarModalRwd.css` 已移除（`feat/ui-tpl-calendar-reschedule-extra`） | 本頁主要檢視與單堂檢視已遷移。`CalendarSessionEditModal` 使用共用 `DetailSheet`，已以手機直向驗證操作。列印視窗 `CalendarPrintDialog` 已改用共用 `Dialog`（Esc、焦點、手機兩欄設定、預覽紙張在內部橫向捲動；列印規則放在 utilities 層以勝過 !important 工具類別，已用 print 媒體 PDF 驗證只輸出紙張），版面守門新增 `calendar-print-dialog`（`feat/ui-tpl-calendar-print-dialog`）。本頁已全部遷移，待整頁驗收。下一頁：出缺勤整頁驗收 |
| 出缺勤 (`AttendancePage.vue`) | 頁首與重新整理、主任工作區分頁、今日點名與老師打卡摘要、待點名區塊、全選、批次到班送出、逐堂操作、出缺勤紀錄、待補點名、主任手動登記、未識別刷卡清單、主任查閱的老師打卡紀錄、異常與未簽退追蹤、每日老師人數與行政簽到時間、補卡表單、批次點名結果、逐堂請假／缺席確認、刪除紀錄及自修轉到班視窗已遷移；老師直接進入學生點名；堂次資料不完整時可重新整理。老師月出勤支援直向逐日查閱；歷史打卡分頁補卡後保留原閱讀位置。手動登記換校會清除先前選取的學生與課程；老師補建表單採共用欄位，欄位跟隨字級，手機直向並列開始與結束時間，載入課程失敗可就地重試。未識別刷卡依所選分校列出，忽略前在站內確認並遮罩卡號，失敗可重試。歷史點名修改在原列顯示錯誤，請假確認保留堂數與月結影響說明，切換查詢日期後立即關閉舊編輯列。四個摺疊入口的標題與說明依使用者字級放大，手機直向可展開及收合；主任可在站內核對分校與月份後確認出勤，或填寫原因重新開啟，失敗可原地重試。課表出入回報支援直向填寫與站內撤銷確認，關閉後回到原堂次或缺課回報按鈕。今日已標記堂次使用共用狀態標籤，姓名、科目與備註支援直向換行及字級調整。App 中可直接跳到這一頁的主要內容，手機兩側沿用共用版型的 16px 留白。 | 依 PAGE_TEMPLATE §8 完成整頁驗收 |
| 學習評量 | 頁首使用共用模板，學習評量與家長留言之間使用 shadcn-vue Tabs，配合站內共用底線與字級；老師直向第一屏可從課表填寫；主任及老師的審核狀態列、主任填寫狀態與批次選取入口已支援手機直向換行與三種字級。評量圖匯出支援手機直向、查詢取消及錯誤重試，並沿用學生範圍、讀完整段日期；進階篩選具共用開合控制、欄位標籤、字級及日期錯誤說明 | 老師課表直向列出七天，逐堂狀態與填寫入口支援三種字級；關閉編輯可回原堂次。評量表單的輸入欄、選項、快速語句與操作支援直向及三種字級；評量及留言快速篩選使用共用控制項，長學生範圍可直向換行及取消；列表內的完整評量可在原處展開，正文與欄名支援直向版面與三種字級；評量卡片操作及批次選取區域達 44px，姓名與課程資訊依字級換行；批次工具列使用共用選取元件，支援鍵盤全選與已選件數，兩個批次操作皆有 44px 點按高度；上一堂評量的空狀態沿用表單字級；草稿清單支援直向捲動、長姓名換行與站內清除確認，關閉後回到草稿按鈕；主任評語以共用表單呈現，儲存失敗保留原文並可重試；單筆及批次「需修改」也使用站內表單，送出失敗保留評語；唯讀原作者內容支援長文換行、站內重試及關閉後返回同一份評量；主任可從手機卡片換老師，直向選擇單堂或連同後續堂次；評量編輯與檢視使用共用對話框，關閉後返回原堂次、清單按鈕或家長留言回覆入口；主任列表檢視的學生分組改用共用卡片與 `CollapsibleGroup`（新增 `lead` 欄放學生名按鈕，在展開鈕之前），科目小標題與狀態分佈改用 `StatusBadge` 並以細線分隔、不再卡片套卡片，移除 `AtDisclosureCard` 與其舊樣式、頁面移出 `ui-legacy-pages.json`，版面守門 `learning-groups-director`（`feat/ui-tpl-learning-records-groups`）；列表檢視的評量表格（日期、學生、授課老師、填寫、狀態、操作）已改用 `components/ui/table` 與 `dataTable`、`StatusBadge`：1024px 以下逐筆堆疊、姓名不換行、列內按鈕 44px，移除重複的「科目」欄與未填整列底色及表格專用舊樣式，版面守門 `learning-groups-director` 涵蓋（`feat/ui-tpl-learning-records-table`）；下一步：依 PAGE_TEMPLATE §8 完成整頁驗收，其餘 `ui-legacy-pages.json` 項目依序處理 |
| 報表與薪資 | 科目數統計使用共用樣式，手機直向可切月份、看老師貢獻、點選每日趨勢及查閱日明細；計算方式與資料範圍可展開閱讀；載入、重試及桌面欄位跟隨使用者字級，頁面已移除舊元件與 scoped CSS。兼職老師薪資的頁首、月份、老師搜尋、摘要、載入與鎖帳狀態已遷移，點名異常與未點名各有一則可直向查閱的提示；鎖帳前可在站內核對分校、月份及快照影響，切換查詢範圍會關閉原確認視窗；老師清單在手機完整列出各學段時數、堂次及應付薪資。逐堂明細在手機可讀取科目、課型、時薪、併堂與小計。分校薪資設定的欄位與操作支援直向，並保留儲存失敗的內容。重開月結使用共用對話框，手機直向可填寫原因、取消及重試。個別費率可在手機直向查看和設定生效日，恢復分校預設前有站內確認。薪資搜尋區分當月無紀錄、找不到老師及載入失敗，提示跟隨使用者字級 | 科目數統計及兼職薪資待整站預覽驗收，接續設定 |
| 設定 | 手機共用分頁列為兩欄，八個設定入口都可直接點選，並沿用使用者字級與既有鍵盤操作；報表與薪資、系統管理使用相同分頁列。老師管理使用共用頁首、搜尋與科目選擇。單筆新增、編輯及批次新增使用共用對話框，欄位可捲動，底部保留主要操作。批次新增的預覽及結果在手機排成清單，可直接下載 CSV 或保留失敗筆重試。老師卡片的長帳號與分校資訊可換行，卡片操作至少 44px。分校加入審核在站內確認分校，送出失敗可在原視窗重試。快速篩選可直向多選與清除，三個老師狀態數量以共用摘要顯示。正式、待審核及停用分頁使用共用元件，跟隨字級並支援鍵盤操作。解除 LINE 綁定的確認視窗可核對分校與遮罩後的 LINE ID，手機直向的取消及確認至少 44px。家長 LINE 綁定的姓名搜尋移到前面，分校與狀態同列，篩選及說明跟隨字級；綁定率直接顯示，詳細統計可展開。綁定清單使用共用卡片、表格與狀態標籤，手機直向可讀取分校及遮罩後的 LINE ID，並由共用排版測試驗證。衝突審查在手機逐一顯示各 LINE 帳號的分校和綁定時間，確認時可再核對，取消後回到原按鈕。綁定健康度依目前分校列出綁定與近期嘗試摘要，手機直向保留所有統計，載入失敗可原頁重試。公告編輯會把標題欄帶入手機視窗，取消回到原列，停用失敗可就地重試。家長 LINE 通知使用共用頁首與欄位，連線摘要在手機直向依序讀取，整列可切換刷卡通知，設定步驟與 Webhook 網址支援直向閱讀及複製。教室與科目使用共用頁首及單一清單，手機以直向列表顯示，載入、空清單與重試留在原區塊。教室狀態使用共用標籤，科目類型以文字標示。教室儲存、啟停及刪除失敗在原表單或資料列提示，科目刪除失敗會留在確認視窗可重試 | 已用合成資料驗證八個設定頁在主畫面模式下的分頁切換與主要操作，涵蓋兩款 iPhone 的直向尺寸和三種字級。待正式發布後驗證 |
| 家長入口 (`ParentPortal.vue`, #4986) | done (#5840–#5853): Apple-style 5-tab layout (`ParentHome`, `ParentScheduleTab`, `ParentBillingTab`, `ParentLearningRecordsCard`, `ParentLearningExtras`, `ParentLoginCard`, `ParentSettingsTab`), WCAG A/AA 0 violations, retired 1,121 lines of legacy `.pp-*` CSS  | 獨立家長入口的頁面導覽移至手機頁首，關閉後回到入口按鈕，並保留原分頁。待正式發布驗收。 |
| 教學工作台 (`TeacherHomePage.vue`) | 頁首與重新整理使用共用元件，標題跟隨三種字級。本月打卡和待辦排序規則可在手機直向展開、收合，觸控區至少 44px。首屏優先顯示今日待辦與主要操作，排序規則和打卡紀錄在下方。今日待辦的載入、空白、部分載入與失敗提示使用共用樣式，重新整理時焦點留在待辦區。逐堂待辦的說明、期限與操作跟隨字級，手機直向能讀取長姓名與科目，並從待辦進入點名或評量。課表只保留所選週的成功資料，其他週讀取失敗時仍可處理今天的待辦。跨校課表的時間、長姓名與科目跟隨字級，手機直向可查看課程詳情、評量與回報。今日打卡狀態與時間跟隨字級，點卡片可進入出缺勤 | 待整站直向驗收 |
| 意見與建議 (`BugReportsPage.vue`) | 頁首與快速狀態篩選使用共用元件，支援手機直向及三種字級。搜尋與進階篩選具欄位名稱、字級與可收合條件。清單標題可換行，狀態、嚴重度及日期跟隨字級。回報列表以 Reka UI 分頁，頁碼支援直向換行，失敗可重試同一頁。詳情標題可換行，快速切換時顯示最後選取的回報，關閉詳情後回到清單中的原回報。描述、留言、狀態及證據欄可在直向操作並跟隨字級。已解決、已關閉及已記錄的通知使用共用提示，說明隨字級並保留換行。從主畫面開啟 App 時，圖片可在站內查看並返回原回報；家長回饋的長文與連結可在直向依字級換行，篩選與已讀狀態有文字標示；處理中心以共用底線分頁區別兩種回饋，支援方向鍵與按鍵確認。切換分校後，家長回饋清單、未讀數與已讀操作均對應新分校。家長回饋載入失敗可原地保留篩選與頁碼重試。新增回報使用共用視窗，欄位跟隨字級設定，捲動時底部操作仍可使用，關閉確認可返回草稿。空清單、詳情載入錯誤及家長回饋翻頁使用共用元件，頁面已移除 At 元件。回報者確認修復的說明和按鈕跟隨字級，兩個動作在手機直向上下排列。修復結果、安全鎖定說明與詳情操作跟隨字級，管理操作使用共用按鈕 | 已移除頁面 scoped CSS，狀態、回覆通知與家長回饋使用共用樣式。待預覽、審查及正式版驗收 |

Page layout (shell, header, summary strip, cards, list vs table, name cells, required screenshots) is one contract: [`PAGE_TEMPLATE.md`](PAGE_TEMPLATE.md), taken from 今日工作台. A migration that only swaps components without that layout is not done.

The Apple-style look is delivered per page, not by changing global tokens; global `--ds-*` values stay until the last pages migrate. Every migrated page uses `components/ui` and the shared page parts; the layout reference is 今日工作台 ([`PAGE_TEMPLATE.md`](PAGE_TEMPLATE.md)). Parent pages keep the `ParentHome.vue` pattern (small label over big value, one dark primary pill) inside the same shell. `At*` components are not restyled; they retire as pages move.

## Constraints that outlive the waves

- SmartCalendar: visual change only, no occurrence merge / G-007 paths.
- Billing / tuition: no payment, `Paid` or invoice logic changes.
- Attendance: no RFID / deduction path changes.
- Director home keeps its work-queue structure: priority data first, secondary analysis on demand, no duplicate counts, primary CTA visible at 390.

## Definition of done per page

1. Uses `components/ui` + foundation tokens (no new literals, no unused primitives).
2. Unit/a11y coverage for new controls.
3. Evidence as in [`PAGE_TEMPLATE.md`](PAGE_TEMPLATE.md) §9 (screenshots at 1536 and 375 at each 字級, layout guard entry), plus `toHaveScreenshot` baselines at 1280 and 390 (`npm run test:visual:update`, reviewer looks at the PNG diff).
4. Fixtures stay out of `public/` / `dist_build`.
5. No API / DB / permission / billing logic changes.
6. No unintended horizontal overflow at 390/412/768/1280/1440; primary CTA visible at the two mobile widths; for the director home, a production read-only smoke walk after deploy.
7. Fixed acceptance items (each one cost a fix round on 2026-11-11; cite the PR in the plan's 驗收條件):
   - Every page-guide selector still works, with a mounted test (#5186 → #5189).
   - Landmarks and semantic root elements kept; assert exactly one `main` (#5195).
   - Toasts and overlays are not hidden behind the phone bottom nav (#5186).
   - Collapsibles are not placed inside the title row (#5186).
   - Global `th` / element rules are overridden explicitly (#5186, #5195).
   - Phone gutter is exactly 16px, measured in the real shell in container coordinates (#5189).
   - Page title is `h2`; toggles have an accessible name (#5181, #5189).
   - The old scoped style is removed in the same PR, or the migration does not start (#5186).
   - Baselines come only from CI's own render (#5181).
   - Declare the risk class AFTER adding baselines (#5189, #5195).
   - No staff card unless staff would notice and act on it (#5189).
8. Design QA (in this order, vendored under `.claude/skills/`): `impeccable` critique/audit, then polish; the `make-interfaces-feel-better` checklist; the existing `web-design-guidelines` review; `ui-ux-pro-max` for data-heavy pages (tables, forms, charts). Brand: ink #0B0B0C + gold #F7D917/#F2C40F, amber #E9A51A, red only for danger; body >=16px, touch targets >=44px.
9. The three questions, answered in the PR body before the page is built ([`PAGE_TEMPLATE.md`](PAGE_TEMPLATE.md) §8): where the heavy colour lands, what gets the first screen, what was removed.

## Motion layer

Copy-paste source like shadcn, never npm dependencies. Sources: Inspira UI (`unovue/inspira-ui`, MIT), Vue Bits (`DavidHDev/vue-bits`, MIT + Commons Clause: use in the app is fine, reselling is not), Uiverse (`uiverse-io/galaxy`, MIT, CSS). Each copied component carries a header comment naming upstream, SHA and licence.

- Where: Login; parent home; director home (number count-up, gold shine border on the primary action, blur-fade entrance); page and dialog transitions; notifications list.
- `prefers-reduced-motion` turns all motion off.
- No WebGL or particle backgrounds on daily staff work screens (attendance, calendar, billing, course management). Motion never delays input.
- UI feedback is at most 300 ms.
- Brand colours only: ink and gold.
- Visual baselines are captured with motion disabled.


## Overlays

Census (#4989), generated from `2290c431b` by `node scripts/design/overlay-census.mjs --md`. Run `--json` for locations, triggers and destructive flags. Counts are direct syntax matches, including separate wrapper and content tags where applicable. Gallery: `ui-foundation-overlay-gallery` saves overlays it can open at 1280 and 375 in the CI evidence artifact (`overlays/`).

| system | count |
|---|---|
| AtDialog | 20 |
| raw-teleport | 7 |
| shadcn | 100 |
| hand-rolled | 30 |
| window.confirm | 30 |
| ActionMenu | 10 |
| prompt | 8 |
| AtRowMenu | 2 |

| page / component | systems (count) | destructive |
|---|---|---|
| `components/AccountingLedgerModal.vue` | AtDialog(3) | 0 |
| `components/ActionMenu.vue` | raw-teleport(1) | 0 |
| `components/BillCorrectionDialog.vue` | shadcn(2) | 1 |
| `components/BugReportAttachment.vue` | shadcn(2) | 0 |
| `components/BugReportLauncher.vue` | shadcn(2) | 0 |
| `components/EngagementRankStrip.vue` | hand-rolled(1) | 0 |
| `components/EnrollmentConflictDecisionModal.vue` | hand-rolled(1) | 0 |
| `components/LatestPaymentInfoModal.vue` | hand-rolled(1) | 0 |
| `components/PaymentSlipModal.vue` | hand-rolled(1) | 0 |
| `components/PopInappAgentKeyPanel.vue` | AtDialog(2) | 1 |
| `components/ReceiptModal.vue` | hand-rolled(1) | 0 |
| `components/ReceiptMoveDialog.vue` | shadcn(2) | 2 |
| `components/ReportDiscrepancyModal.vue` | shadcn(2) | 0 |
| `components/TeacherMonthlyAttendance.vue` | shadcn(2) | 0 |
| `components/UniversalClassScheduler.vue` | hand-rolled(1) window.confirm(3) | 1 |
| `components/app-overlay/ActionMenu.vue` | shadcn(4) | 0 |
| `components/app-overlay/ConfirmDialog.vue` | shadcn(2) | 0 |
| `components/app-overlay/DetailSheet.vue` | shadcn(2) ActionMenu(1) | 0 |
| `components/app-overlay/FormDialog.vue` | shadcn(2) | 0 |
| `components/app-overlay/ToastStack.vue` | raw-teleport(1) | 0 |
| `components/calendar/CalendarPrintDialog.vue` | raw-teleport(1) | 0 |
| `components/calendar/TeacherColumnHeader.vue` | shadcn(2) | 0 |
| `components/course-management/BulkLeaveModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/ContractAdjustmentChoiceModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/ContractAmendmentModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/ContractAmendmentRevertModal.vue` | hand-rolled(1) | 1 |
| `components/course-management/CourseManager.vue` | ActionMenu(1) | 0 |
| `components/course-management/CourseTransferModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/LeaveModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/MakeupSlotsModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/ManualSessionModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/MonthlyBatchRenewModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/MonthlyCorrectionPreviewModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/PackageConversionPreviewModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/PurchaseSessionsModal.vue` | AtDialog(1) hand-rolled(1) | 0 |
| `components/course-management/QuickAddSessionModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/RenewMonthlyModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/RescheduleModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/RestoreCancelledSessionDialog.vue` | AtDialog(1) | 0 |
| `components/course-management/SessionEditModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/SiblingTransferModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/SubjectCreditTransferModal.vue` | hand-rolled(1) | 0 |
| `components/course-management/TransferSessionsModal.vue` | hand-rolled(1) | 0 |
| `components/design-system/AtDialog.vue` | raw-teleport(1) | 0 |
| `components/learning-records/LearningRecordExportModal.vue` | shadcn(2) | 0 |
| `components/students/IdentityLinkModal.vue` | hand-rolled(1) | 0 |
| `components/students/StudentLearningPlanGantt.vue` | shadcn(6) | 2 |
| `components/students/StudentLearningTimeline.vue` | shadcn(2) | 0 |
| `components/students/StudentStudyWeek.vue` | shadcn(4) | 0 |
| `components/tuition/BillList.vue` | ActionMenu(2) | 0 |
| `components/tuition/BillQuickView.vue` | AtDialog(3) ActionMenu(1) | 1 |
| `components/tuition/ContractCard.vue` | ActionMenu(1) AtDialog(2) | 0 |
| `components/tuition/FeeLedgerPanel.vue` | AtDialog(1) | 0 |
| `components/tuition/LegacyPaidFlagActions.vue` | AtDialog(1) | 0 |
| `components/tuition/MonthlyDraftsPanel.vue` | AtDialog(1) | 0 |
| `components/tuition/RefundDialog.vue` | AtDialog(1) | 1 |
| `composables/useLearningRecordRollback.js` | prompt(1) | 0 |
| `lib/scheduleDisplay.js` | window.confirm(1) | 0 |
| `pages/AttendancePage.vue` | raw-teleport(1) shadcn(4) window.confirm(1) | 3 |
| `pages/BindingManagementPage.vue` | shadcn(2) | 0 |
| `pages/BranchManagementPage.vue` | hand-rolled(2) | 1 |
| `pages/ChatPage.vue` | AtDialog(3) | 1 |
| `pages/CourseManagement.vue` | ActionMenu(2) shadcn(12) | 3 |
| `pages/DirectorAccountsPage.vue` | AtDialog(1) window.confirm(3) | 2 |
| `pages/DirectorDashboard.vue` | hand-rolled(1) window.confirm(1) prompt(5) | 1 |
| `pages/DuplicateSessionReviewPage.vue` | raw-teleport(1) | 0 |
| `pages/ExamGradesPage.vue` | ActionMenu(1) shadcn(2) | 2 |
| `pages/LearningRecordsPage.vue` | hand-rolled(1) shadcn(10) window.confirm(4) | 2 |
| `pages/NotificationsCenter.vue` | AtRowMenu(2) prompt(1) | 0 |
| `pages/ParttimePayrollPage.vue` | shadcn(6) | 0 |
| `pages/ScheduleDiscrepancyPage.vue` | raw-teleport(1) | 0 |
| `pages/SmartCalendar.vue` | window.confirm(5) | 2 |
| `pages/StudentsList.vue` | ActionMenu(1) shadcn(10) window.confirm(7) | 4 |
| `pages/TeacherEligibilityPage.vue` | window.confirm(1) prompt(1) | 0 |
| `pages/TeachersList.vue` | shadcn(6) window.confirm(4) | 3 |
| `pages/TuitionCollectionPage.vue` | shadcn(10) | 4 |

Shared wrappers verified at their call sites:

- `App.vue` uses `ToastStack` built on Reka UI Toast.
- `BugReportLauncher.vue` uses the shared `Dialog` and `ConfirmDialog` for the compose and discard flows.
- `CalendarSessionEditModal.vue` uses `DetailSheet` for the individual lesson.
- `TeacherAdjustModal.vue` uses `FormDialog`.

Target: one template per kind, built only on `components/ui` (Reka UI handles focus trap, Esc, aria, scroll lock). References: shadcn-vue, Material 3 (dialog vs side sheet vs full-screen on phone), Apple HIG (alerts, sheets), Atlassian modal sizes, GitLab Pajamas (button order, when not to use a modal).

| Kind | Template (`components/app-overlay/`) | Built on | Use for |
|---|---|---|---|
| Confirm | `ConfirmDialog` + `useConfirm()` | `alert-dialog` | yes/no on one action; replaces `window.confirm` and `prompt(` |
| Form | `FormDialog` (sm / md) | `dialog` | short create/edit; unsaved-changes guard |
| Detail | `DetailSheet` | `sheet` (right on desktop, full-screen on phone) | view/edit one record with tabs |
| Menu | `ActionMenu` (same props) | `dropdown-menu` | row and overflow actions |
| Result | `useToast()` + `ToastStack` | Reka UI Toast | success results only; errors stay inline in the form |

Pattern rules:

1. At most one overlay deep; only a confirm may stack on top.
2. Labels are verbs (「儲存」, not 「確定」). Footer order: [取消] on the left, primary on the right; destructive primary is red.
3. Confirm = question title, one consequence line, [取消] [verb].
4. The X is top-right. Focus starts on the first field (confirm: on 取消).
5. Esc and outside click close, except a dirty form (guard) and a confirm (no outside click).
6. Motion 200 ms or less, none under `prefers-reduced-motion`.
7. Do not use a modal for something a page section, inline expand or inline error can do.
8. New code may not add `class="modal`, `window.confirm`, `prompt(` or raw `<Teleport` in `pages/` or `components/` (ratchet, can only go down).
