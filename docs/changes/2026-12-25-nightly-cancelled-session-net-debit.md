## 2026-12-25 — feat(checks): 夜間檢查加「已取消的課仍有淨扣堂」（#6590 第 3 項）
<!-- release-notes: silent_ship=silent-2026-12-25-nightly-cancelled-session-net-debit -->
<!-- silent-reason: 只有維運用的夜間檢查多數一個數字，教職員畫面不變 -->
- 每晚多數一個數字：狀態是「取消」的堂次（同一堂只算一次），在共用方案帳或課程扣堂帳上仍有淨扣堂的堂數（課程扣堂帳：每筆都有記分鐘時依分鐘沖回計算，部分沖回也算；只要有一筆沒記分鐘〔代表整堂〕，就只比對扣／沖的筆數，不換算分鐘，所以「沒記分鐘的整堂扣掉、再用分鐘沖一部分」這種差異目前不會被抓到，留在 #6590 待辦）（`cancelled_session_with_net_debit`）。
- 只讀、只觀察（`enforced => false`），不會讓夜間檢查失敗，也不改任何資料。請假堂次不算（請假是否扣堂依課程規則，另議）。
- 驗證：`VerifyBugReproductionsTest`；項目清單 `SchedulerEvidence` 與 `scripts/nightly_bug_conditions.json` 同步。
- 回滾：還原這個 PR；沒有資料庫變更。
