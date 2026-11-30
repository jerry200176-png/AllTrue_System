## 2026-11-30 — perf(billing): 合約堂次明細批次讀取月結帳單資料
<!-- release-notes: silent_ship=silent-2026-11-30-monthly-slip-session-reads -->
<!-- silent-reason: 只減少查詢次數，顯示的堂次、收款狀態與金額規則相同。 -->
- 查看一門課多張月結帳單的堂次時，合併讀取收款及上課紀錄；跨月帳單仍依各自的服務期間選取堂次。
