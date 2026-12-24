# 排課助理第一階段：各分校量得到「提了幾次、採用幾次」

- 日期：2026-12-24
- 依據：#6468 第一階段出場條件「試行分校實際使用兩週、至少 20 次提案」。盤點發現提案、採用、筆記三種紀錄都沒有記分校，「只有這次不行」完全沒記，也沒有地方看數字。

## 改了什麼
- 每筆紀錄都帶分校。
- 存了「不行」或刪了筆記之後系統自動再排一次，算同一次提案，不重複計數（`replan`）。
- 「只有這次不行，不用記」多記一筆（`POST schedule-chain/refuse`），只記數，不改課表也不存筆記。
- `GET schedule-chain` 回應多一個 `usage`：近 28 天該分校的提案、採用、存筆記拒絕、單次拒絕次數。
- 課表的「排課筆記」視窗多一行「近 4 週：系統提了 N 次排法，採用 M 次。」，沒有提案時不顯示。

## 限制
2026-12-24 以前的紀錄沒有分校，不計入。紀錄預設保留 180 天。

## 驗證
`RescheduleChainTest::test_proposals_and_their_outcomes_are_counted_per_campus`；`useRescheduleChain.test.js`、`SchedulingNotesDialog.test.js` 的 #6468 案例。

## 回滾
還原這個 PR 即可；沒有資料庫變更。
