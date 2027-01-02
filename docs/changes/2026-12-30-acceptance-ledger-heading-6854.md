## 2026-12-30 — fix(acceptance): 上線後驗收在學生帳務面板開啟時改用含隱藏節點的方式查課程頁標題（#6854）
<!-- release-notes: silent_ship=silent-2026-12-30-acceptance-ledger-heading-6854 -->
<!-- silent-reason: 只改上線後驗收腳本與它的假資料，產品畫面與行為不變，教職員無感 -->
- 根因：#6806 把學生帳務改成 modal 側邊面板後，背後頁面對讀屏隱藏；`calendar-course-consistency.spec.js` 仍用 `getByRole('heading')` 查「課程查找」標題，所以「在這裡看帳務」之後找不到標題（`coursePaymentEntry.js:138`）。產品沒有回歸。
- 修法：這支驗收在帳務面板開啟時用 `includeHidden` 查標題（與 #6806 對另外三支 e2e 的做法相同）；標題仍須實際畫在畫面上，其他斷言不變。
- 防再犯：in-app 396 這一項加入 PR 上跑的假資料驗收（`test:e2e:calendar-course-local` 與 `acceptance-report-gate` 的 `calendar-synthetic` 清單），假帳務回應補上學生姓名與兩張合約卡。之前這一項只在上線後才跑，所以 #6806 的 PR 看不到它會壞。
