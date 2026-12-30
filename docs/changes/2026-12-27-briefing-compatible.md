## 2026-12-27 — 早會總覽相容舊連線（#6679）
<!-- release-notes: staff_update=staff-2026-12-27-briefing-compatible -->
- 舊連線仍會檢查舊版工具的必要欄位。保留 `unpaid_active_courses` 作為相容欄位，數值與 `unpaid_bills` 相同。兩者都代表帳單筆數，只報一次。
- 待確認入帳分開計算。課程剩餘堂數不影響未繳筆數。
- 驗證使用已發布的工具欄位清單和合成回應。退回本版後，舊連線需重新載入工具清單。
