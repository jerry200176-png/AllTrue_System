## 2026-12-12 — fix(in-app): the safety screen reads Simplified Chinese fully (#4967)
<!-- release-notes: silent_ship=silent-2026-12-12-4967-screen-simplified -->
<!-- silent-reason: internal safety screen only; a report is at most held for a person, nothing changes on screen -->

- `BugSafetyScreen::S2T` gets the 37 characters and one phrase its word lists used but the table lacked (「我要退钱」 passed; two ordinary Simplified reports were held). The test now runs every example in Simplified too and fails when a list word's character is missing.
