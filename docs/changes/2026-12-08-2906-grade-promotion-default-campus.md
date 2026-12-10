## 2026-12-08 — chore(grade-promotion): scheduled preview on for campus 9 by default (#2906)
<!-- release-notes: silent_ship=silent-2026-12-08-2906-grade-promotion-default-campus -->
<!-- silent-reason: config default only; nothing changes on screen until the 2027-08-01 preview reminder -->

- Founder 2026-11-29 turned on the scheduled grade-promotion preview. `GRADE_PROMOTION_CAMPUS_ALLOWLIST` now defaults to `9` (plan initial rollout) instead of empty, so no production env edit is needed. The env line still overrides it; an empty value turns it off.
- Preview + reminder only, on the admin date (8/1, Asia/Taipei). `GRADE_PROMOTION_AUTO_CONFIRM` stays false; nothing is promoted without a person confirming.
