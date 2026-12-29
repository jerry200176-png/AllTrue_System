## 2026-12-30 — refactor(packages): 改方案總堂數的規則搬到一個共用服務，畫面行為不變（#6850 第 1 張）
<!-- release-notes: silent_ship=silent-2026-12-30-package-total-sessions-service -->
<!-- silent-reason: 純重構，方案編輯畫面改總堂數的結果、訊息與回傳內容都和原本一樣 -->

- 原本「改總堂數」整段寫在 `CoursePackageController::update` 裡，別的入口用不到同一套規則。現在搬到 `PackageTotalSessionsService`，控制器改成呼叫它。
- 服務有三個入口：`refusal()` 回傳拒絕原因（月結方案、新總數小於已用堂數，文字不變）；`apply()` 在一個交易裡同步成員、取消多的預排、修剪共用方案，之後照舊從帳重算剩餘堂數；`preview()` 跑同一段再整筆復原，只回報會取消哪幾堂、會多排幾堂，不寫入。
- 服務自己不補堂。調升後的補堂仍由控制器在原本的時間點呼叫（新總數存好之後、修剪共用方案之前），所以「會自己補堂的檔案數」沒有增加（FIT-24）。
- 規則、訊息、狀態碼、回傳欄位都沒改；沒有碰金額、費率、帳單、扣堂帳。沒有 migration，沒有新路由。受管操作（第 2 張）不在這裡。
- 驗證：新增 `PackageTotalSessionsServiceTest`（先在原程式上鎖住畫面回傳，再比對預覽與實際取消的堂次完全相同、預覽前後資料相同）；既有 `PackageTotalSessionsSyncTest`、`SharedPoolRebalanceTest`、`PackageCreateWithScheduleTest`、`PackageManualOccurrenceBatchTest`、`CoursePackageTest`、`CoursePackageMonthlyBillingTest` 斷言未改、全過。
