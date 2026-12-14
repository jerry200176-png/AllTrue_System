## 2026-12-14 — POP `inapp-report-decline-logged` 納入常駐自動核准並支援管理員自提單靜默移出
<!-- release-notes: silent_ship=silent-2026-12-14-inapp-decline-logged-standing -->
<!-- silent-reason: 後端 POP 常駐核准與管理員自提單靜默結案治理調整，無前台介面變動 -->

- **納入 `founder-standing-inapp-lifecycle`（`#6159`）**：當對應 GitHub Issue 已正式關為 `not_planned` 且全部機器預檢通過時，POP 依常駐授權自動核准並執行，不再需要管理員於系統畫面重複手動點第二次核准（仍保留所有 ADR-POP-015 kill-switch 與每日上限防護）。
- **管理員自提單靜默移出**：當「已記錄未做」回報本身即為 `super_admin` 本人所提時，直接寫入 `not_planned` 關閉紀錄並移出待做清單，不再發送多餘的自我回覆留言。
