## 2026-12-26 — feat(checks): 資料檢查分「要處理」和「參考」，加「用完還有排課」（#6627、#6576）
<!-- release-notes: staff_update=staff-2026-12-26-data-check-rule-tuning -->

- `GET /api/v1/admin/data-checks` 每條規則多 `severity`：`action`（要有人處理）或 `info`（參考）。`?severity=action` 只回要處理的；不帶就照舊全部回。`informational` 改成和 `severity` 一致。
- 參考：已停止合約的開課日前課程、排太多的共用方案、先開的月結帳單、還在上課的共用方案。其餘都是要處理。
- `lesson_before_contract_start` 只列還開著的合約；已停止的改列 `lesson_before_contract_start_closed_contract`。
- 新規則 `used_up_contract_with_future_lesson`：堂數用完、今天起還有排定課的合約或共用方案，附堂次編號。和夜間檢查用同一份 `ContractScheduleUsedUpCensus`。
- 夜間的同名數字因此也算進共用方案（原本只看單一合約）；共用方案張數另列在 `shared_plans`。共用方案只看方案自己的剩餘，不看成員存的數字；連到別的學生的方案不判斷。
- `receipt_on_void_bill`：同合約已有付清的有效帳單，或合約已標已繳，就不再列。月繳帳單要兩張都有相同且有效的月份才算；沒填月份的照樣列出。按堂帳單沒有月份，不看月份。總部的帳務品質頁用同一條規則，數字會變少。
- 用「標成沒上課」處理過的課不再算過期沒點名，復原後會再出現（加測試固定）。
- 唯讀，沒有寫入路徑、沒有 migration。驗證：`DataChecksTest`、`BillingDataQualityTest`、`VerifyBugReproductionsTest`。
