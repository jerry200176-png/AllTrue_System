## 2026-12-25 — fix(ops): 夜間「修過的錯」計數由系統自己回報（#6591）
<!-- release-notes: silent_ship=silent-2026-12-25-nightly-counts-self-report -->
<!-- silent-reason: 只有維運用的健康檢查資料與每日檢查，教職員畫面不變 -->
- 已登入的 `health/detailed`（主任、總管理者）多帶 `nightly_checks`：最近一晚每項計數的 key、數字、是否會告警、產生時間。只讀夜間排程已存的結果，不重算；讀不到就回 `unavailable`。沒有任何人、課或路徑資料。
- 每日 `business-health-daily.yml` 讀這一段：會告警的項目大於零或沒量到、結果超過 26 小時、讀不到、格式不對，都亮紅並沿用原本的告警單。上課紀錄檢查照舊。
- 注意：這裡照 #6591 用「大於零」，不看 `backend/config/reproduction_baselines.php` 的容許數；容許數內的既有筆數也會亮紅。
- 沒有新金鑰、排程、主機連線、資料表或資料庫變更。
- 回滾：還原這個 PR。
- 合併後、正式上線前：流程檔一合併就生效，但伺服器還沒有這一段，所以每晚會以「result unavailable」亮紅，上線後才會讀到數字。
- 項目清單與「會告警」以 `SchedulerEvidence` 為準；清單外的 key、重複、告警被降級都整段不採用，缺的項目列為沒量到（會告警的就亮紅）。每日檢查用的清單 `scripts/nightly_bug_conditions.json` 由測試保證與它一致。
