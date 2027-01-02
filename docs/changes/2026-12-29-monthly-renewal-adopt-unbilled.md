# 2026-12-29｜月結已收款課程遇合約日期外上課時，續報可直接併入新一期（#6779 第 8 項）

## 問題背景
月結課程若舊期已收款（例如 10 月 4 堂已全額繳清 $7,200），但在建立 11 月續報前老師已先點名 11/01 上課，主任會掉進雙向循環死路：
- 想改舊期結束日 → 被「已收款，請建立下一期」擋下；
- 想建立 11 月新一期 → 被 `monthly_completed_sessions_outside_contract` 擋下（原 `MonthlyRenewalPeriodService` 僅支援「未收款且舊期已計入該堂費用」的減價移轉模式）。

## 改了什麼
1. `backend/app/Services/MonthlyRenewalPeriodService.php`：
   - 區分兩種移轉模式：`move_only`（舊期合約日期內已包含全部 `SessionCount` 堂數且無超收，代表合約日期外堂次從未在舊期計費）與既有的 `adjust_source`（舊期未收款且有計入該堂費用，移轉時同步扣減舊帳單）。
   - `move_only` 保留既有全部安全鎖（非代課、非共用方案、落在下一期固定課表時段、舊期無超收／帳單未超過合約金額），不論舊期已收款或未收款皆可直接將堂次、點名紀錄與扣堂帳本移入新一期，**完全不更動舊期金額、堂數與已收帳單**。
   - 若舊期已計入該堂費用且已收款、或有超收／堂數無法對齊，仍嚴格 fail-closed 阻擋，避免重複收費。
2. `backend/app/Services/Billing/ContractRenewal.php`：
   - `renewal-preview` 依 `adopt_mode` 顯示正確提示（「舊期帳單維持 $X 不變」vs「舊期帳單改為 $X」）並納入 `state_hash`。
3. `backend/tests/Feature/MonthlyRenewAdoptTest.php`：
   - 補齊已收款舊期未計費堂次併入新期、未收款多堂加課保留舊帳單、超收防誤併（fail-closed）與堂數模糊阻擋測試。

## 回滾
直接 `git revert` 本 PR squash commit 即可恢復原狀，無資料庫 migration。
