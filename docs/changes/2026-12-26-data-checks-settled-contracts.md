## 2026-12-26 — feat(checks): 資料檢查加上「舊合約堂數對不上」的名單（#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-data-checks-settled-contracts -->
<!-- silent-reason: 只有程式讀取的資料檢查多一條名單，教職員的畫面沒有改變 -->

- `GET /api/v1/admin/data-checks` 多一條 `settled_contract_count_mismatch`，和夜間堂數對帳用同一份比對，只列該分校。
- 點名、評量或扣堂連到別的學生的課時，那份合約或那堂課不靠重算判斷：舊合約和過期沒點名兩條不列，沒排課那條的剩餘堂數回空白，免得從名單看出別校的狀態。主任的沒排課名單同樣不再用這種重算。夜間對帳的口徑不變。
- 唯讀，沒有 migration。驗證：`DataChecksTest`。
