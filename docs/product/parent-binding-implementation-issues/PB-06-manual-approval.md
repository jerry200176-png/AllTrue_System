# PB-06 — BindingRequest self-serve

| Field | Value |
|-------|-------|
| Phase / Risk | 2 / T2 |
| Issue | [#1442](https://github.com/jerry200176-png/AllTrue_System/issues/1442) |
| Depends / Blocks | PB-04, PB-03 / PB-08 |
| Board | built 2026-12-31 (owner reopened it) |

**Scope:** `binding_requests` + states; **parent self-serve** requires auth LINE ParentIdentity; campus+claimed name; safe generic (no existence leak); RL+dedupe; masked staff evidence; staff proxy OK; approve atomic GSR; Inbox+SLA.  
**Non-scope:** Approval-as-primary for all; auto-approve; OTP; anon submit.

**AC:** Unauth rejected; no existence leak; double-approve idempotent; reject/expire clear pending; SLA elevates Inbox; campus isolation.  
**Tests:** auth/dedupe/approve/reject/IDOR/enum; Inbox once; no full phone.  
**Rollback:** `parent_binding_requests=off`.

**As built (2026-12-31):** the form only writes a message; the parent sends it from their own LINE, so LINE's signed webhook says who asks (no link identifies anyone, no LIFF needed). Unbinding also takes off a phone that an approval saved. Approval has the trust level of the one-time QR: one child, never siblings by the typed phone. Clear requests can be approved together (owner's order); the rest one by one. The review list shows the full phone, because the reviewer has to check it against their own list; to-do counts, logs and audit rows carry none. Rows are deleted after 90 days instead of an expiry state.
