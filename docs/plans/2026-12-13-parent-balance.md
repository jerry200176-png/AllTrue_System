# 家長核對應繳學費（#4986）

<!-- plan:v1 -->
## 問題與證據
教務的 MonthlyInvoiceListTest 有一張合成月繳帳單，原始 6,000 元，實上五堂、每堂 1,500 元，主任查看時為 7,500 元。家長首頁與繳費頁使用原始帳單，且在帳單查詢異常時可能把空清單顯示成已繳清。核對範圍見 [動工紀錄](https://github.com/jerry200176-png/AllTrue_System/issues/4986#issuecomment-7660730472)。

## 不可變更清單
沿用家長登入、學生與分校範圍。不寫入應收、收款、退費、堂數或付款狀態。已收、折扣、跨月、合併帳單和預估帳單依照既有帳務規則。保留 #5939 已用完且仍欠費的課程，保留 #6002 預估不催繳。主管待確認的停課金額和標已繳卻缺收款依據的帳單不要求家長付款。

## 現有功能盤點
ParentPortalController::dashboard 已有學生與課程篩選。parentHome.js 的 pickAmountDue 和 invoiceMoney 各自讀帳單，ParentHome 和 ParentBillingTab 都由 ParentPortal.vue 載入。保留這次載入、卡片和原有切換，不另建頁面或請求。

## 範圍與不做的事
提供每張帳單的應繳、實收抵扣及目前學生在所選分校範圍內的應繳總額。首頁和繳費頁讀同一份結果。缺一部分資料時顯示「帳務確認中」，不顯示短少的總額。沿用原有的兩個入口，不增加設定、不傳提醒。匯款說明、課日明細和資料庫變更留在原工單另案處理。

## 參考與選擇
參考 [Stripe 帳單欄位](https://docs.stripe.com/api/invoices/object) 將剩餘應繳和已繳分開。前端加總原始金額無法處理月繳條件，改由後端沿用主任端 InvoiceAmountReconciliationService、BillingPayableResolver。選用 [Eloquent 預載關聯](https://github.com/laravel/docs/blob/8.x/eloquent-relationships.md#eager-loading)（Laravel MIT）與既有月繳批次查詢。參考 [Rust 列舉與模式比對](https://doc.rust-lang.org/book/ch06-02-match.html)（MIT 或 Apache 2.0），把有應繳額、無餘額、尚未開單與待核對分開。前端只在舊版回應保留原始金額相容處理。

## 驗收條件
- 主任、家長對同一個月份的金額一致，資料庫仍保留原始開單額。驗證部分收款、兩種沖銷、已繳標記不足、預估、作廢、未開單及已用完課程。
- 家長只能看目前學生及核准分校的帳單，金額隨查詢範圍一致。增加同一課程的帳單數不增加逐筆查詢。
- 手機及桌機從首頁進入繳費頁無第二次查詢或帳務寫入。帳務查詢失敗時不顯示已繳清。

## PR 拆分
同一批交付後端唯讀投影與家長兩個檢視。原有付款、通知及帳務更正操作留在原處。

## 上線與復原
先在隔離資料庫重現，驗證後經獨立審查、CI 與既有發布流程。撤回此批程式可恢復舊檢視，無需資料回填。

## 待 Founder 決定
本次沿用既有收費決策。沒有新增正式操作或權限。

## Agent 決定的事
確認中保留單一狀態與查看帳務入口，不再把需要核對的金額當付款指示。
