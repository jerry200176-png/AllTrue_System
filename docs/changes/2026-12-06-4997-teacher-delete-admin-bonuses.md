## 2026-12-06 — fix(profile): block hard-deleting a teacher with admin bonus rows (#4997)
<!-- release-notes: silent_ship=silent-2026-12-06-4997-teacher-delete-admin-bonuses -->
<!-- silent-reason: edge-case hard-delete safety guard for teachers with payroll admin bonus history; normal teacher management flows unchanged -->

- Include `parttime_payroll_admin_bonuses` in `ProfileController::getTeacherDependencyCounts()` so hard-deleting a teacher with only 行政加給 rows returns 409 instead of orphaning payroll history.
