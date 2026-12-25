## 2026-12-26 — feat(checks): 資料檢查加上「舊合約堂數對不上」的名單（#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-data-checks-settled-contracts -->
<!-- silent-reason: 只有程式讀取的資料檢查多一條名單，教職員的畫面沒有改變 -->

- `GET /api/v1/admin/data-checks` 多一條 `settled_contract_count_mismatch`，和夜間堂數對帳用同一份比對，只列該分校。
- 唯讀，沒有 migration。驗證：`DataChecksTest`。
