## 2026-12-09 — fix(in-app): screen the reporter's comments as one text too (#4967)
<!-- release-notes: silent_ship=silent-2026-12-09-4967-joined-comment-screen -->
<!-- silent-reason: internal safety screen only; a report is at most held for a person, nothing changes on screen -->

- `BugSafetyScreen::screenReport` also screens the reporter's comments joined (no separator, capped at 20,000 characters), so an ask split across comments is caught. A false hit only holds the report for a person.
