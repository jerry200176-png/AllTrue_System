## 2026-12-12 — feat(courses): 上完又收齊的課，30 天後自動結案（#6187）
<!-- release-notes: staff_update=staff-2026-12-12-auto-close-finished -->

- `courses:auto-close-finished` 每晚 04:50 由試跑改為正式執行：堂數用完、已收齊、30 天內沒有任何課的堂數制課程，標為「已完課」。
- 欠費、單價待確認、試聽、多科共用方案都不動；每一筆都寫進稽核紀錄。
- 還原：`SchedulerEvidence::JOBS` 加回 `--dry-run`；已結案的課由總部恢復，或主任按「續課」。
