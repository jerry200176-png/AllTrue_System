## 2026-12-26 — fix(ai): 早會總覽的未繳筆數改和帳務中心相同 (#6679)
<!-- release-notes: staff_update=staff-2026-12-26-briefing-unpaid-same-as-billing -->
- 以前把剩 2 堂以下、用完沒結案的合約和共用方案的每一科都算成「未入帳」，數字偏大。
- 主任 AI 的班務總覽、分校健康和營運摘要改用帳務中心同一份清單，分成「未繳」和「待確認入帳」兩個數字；舊欄位 `unpaid_active_courses` 移除。
- 「快沒堂數」不再混進未繳。分校健康的燈號本來就不看這個數字，門檻不變。
- 驗證：`TuitionListCountsTest`、`DirectorBriefingAndSlotsToolTest`、`OpsBusinessDigestTest`、`SchedulerEvidenceTest`。
- 回滾：還原這個 PR，沒有 migration。
