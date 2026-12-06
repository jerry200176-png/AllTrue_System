## 2026-12-06 — fix(schools): store display school name on exam periods during merge and match it on undo (#5096)
<!-- release-notes: silent_ship=silent-2026-12-06-5096-school-merge-undo-normalized-period -->
<!-- silent-reason: aligns school exam period spelling during merge undo with SchoolExamPeriodController normalization; preserves later manual edits -->

- Store `SchoolNameGrouper::display($canonical)` when `SchoolMergeService::renamePeriods()` renames exam periods, and match either the raw canonical or its display spelling (binary exact match) on undo so later exam-date edits no longer cause periods to be skipped while manual spelling edits remain preserved.
