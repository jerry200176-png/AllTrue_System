## 2026-12-26 — fix(scheduling): 共用方案續課後，每一科都排得到剩下的堂數（#6673）
<!-- release-notes: staff_update=staff-2026-12-26-shared-plan-rebalance -->

- 共用堂數方案的自動排課改以「方案還剩幾堂」為上限，不再拿單一科目歷來的堂次列數去比方案總堂數；某科上過的堂數已超過總堂數時，也排得到剩下的堂數（`fillSharedPool`、`extendSessionsIfNeeded`）。
- 自動補排不再逐科取消未來課：提高總堂數不取消任何課；減少總堂數只從整個方案最後面的課收起。已取消的時段不會復活，手動安排的課和今天的課不動。
- 續課科目的候選日從今天起、只落在固定上課的星期；合約真正的首堂日照舊保留。
- 「平均排課」的預覽與套用多回傳 `not_held_sessions`、`past_unrecorded_sessions`、`shortfall_reason`（排不滿時的一句白話原因）。
- 不動扣堂規則、費用、帳單與帳本；無 migration。回滾：還原這個 PR。
