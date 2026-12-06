## 2026-12-06 — fix(calendar): prevent cancelled cross-date destinations from resurfacing as projected chips (#5069)
<!-- release-notes: silent_ship=silent-2026-12-06-5069-cancelled-cross-date-projection -->
<!-- silent-reason: edge-case scheduling projection fix preventing cancelled cross-date reschedules with a different teacher from resurfacing; normal scheduling flows unchanged -->

- Cancel cross-date reschedule destination `schedules` rows when cancelling their materialized `ClassSession` regardless of teacher reassignment (keeping same-day substitute protection intact).
- Exclude cancelled `ClassSession` dates from monthly `ClassSessionIndexProjectionService` projections so pre-existing cancelled cross-date destinations also stay consumed and match `/student-classes/session-dates`.
