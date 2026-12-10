## 2026-12-06 — fix(inapp): harden BugSafetyScreen against single-Han brackets, comma chains, mixed symbol padding, and invalid UTF-8 (#4967)
<!-- release-notes: silent_ship=2026-12-06-4967-safety-screen-hardening -->
<!-- silent-reason: Internal L4 in-app intake safety screen hardening; no UI or user-facing workflow change -->

- Hardens `BugSafetyScreen::deobfuscate()` (screened as a secondary copy only, so it can only add flags and never erase syntax-based injection markers on the primary copy):
  - Strips bracket pairs enclosing a single Han character (including inner spaces) and chains of 3+ single Han characters separated by `、` while preserving quoted multi-character UI labels and normal lists.
  - Collapses runs of 4+ alternating or horizontally spaced non-alphanumeric symbols (including `,`, `，`, `:`, `：`) so non-letter padding cannot stretch clauses past the 120-char window.
- Fails closed on invalid UTF-8 in both `screen()` and `screenReport()` before normalization/slicing.
