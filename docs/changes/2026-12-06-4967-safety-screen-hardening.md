## 2026-12-06 — fix(inapp): harden BugSafetyScreen against single-Han brackets, enumeration chains, mixed symbol padding, and invalid UTF-8 (#4967)
<!-- release-notes: silent_ship=2026-12-06-4967-safety-screen-hardening -->
<!-- silent-reason: Internal L4 in-app intake safety screen hardening; no UI or user-facing workflow change -->

- Strips bracket pairs enclosing a single Han character and chains of 3+ single Han characters separated by `、` in `BugSafetyScreen::joinSplitHan()` (second copy only, preserving quoted multi-character UI labels and normal lists).
- Collapses runs of 4+ alternating or horizontally spaced non-alphanumeric symbols in `BugSafetyScreen::normalize()` so non-letter padding cannot stretch clauses past the 120-char window.
- Fails closed on invalid UTF-8 in both `screen()` and `screenReport()` before string/regex normalization.
