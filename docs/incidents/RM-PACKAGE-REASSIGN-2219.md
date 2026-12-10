# RM-PACKAGE-REASSIGN-2219 — Student 2219 Package Rebuild, Lesson Reassign & Combined Invoice

Founder decision 2026-12-07 (campus 17, student 2219): old 16-session shared package `170` (`3328` subject 65 teacher 151 + `3327` subject 66 teacher 289) exhausted 16/16 on 2026-11-23, then two additional attended lessons (`48480` on 2026-11-28 10:00–12:00 and `48876` on 2026-11-30 17:00–19:00, both with approved learning records `27355` / `27568`) were recorded under `3328`/`3327`. Mistaken standalone renewals `5319` and `5339` created on 2026-12-07 had wrong start dates, no invoice, and a duplicate `completed` 2026-11-30 lesson (`52818`) with blank pending learning record (`28420`).

## Scope (`ExactPackageReassign2219Strategy::MANIFESTS['package-reassign-2219-20261207']`, one transaction)
- Cancel all 8 lessons on `5319` (`52762..52769`) and all 9 lessons on `5339` (`52818` completed, `52819` leave marked 2026-12-07 19:05, `52820..52825` + leave-extended `52963`), void `StudentSingIn 22138` (`leave`, 0 deduction), delete blank pending `LearningRecord 28420`, and close both contracts as `Stop=1`, `closed_reason='waived'`.
- Cancel 3 stale past `scheduled` lessons: `41726` (on `3328`), `52256` (on `5244`), `52264` (on `5245`).
- Create one new 16-session multi-subject package (`one_on_two`, NT$1,650/session, NT$26,400) with two member contracts:
  - Subject 65 (teacher 151): 7 future Friday slots `2026-12-11..2027-01-22` (`17:00–19:00`, incl. `2027-01-01`).
  - Subject 66 (teacher 289): 7 future Monday slots `2026-12-14..2027-01-25` (`19:00–21:00`, excluding `2026-12-07`).
- Reassign attended `48480` (from `3328`) and `48876` (from `3327`) into the new package members via `ClassSessionContractReassigner` (moving sign-in, approved learning record, deduction ledger, and syncing `package_session_ledger` to 2 used / 14 remaining while leaving package `170` settled at 16/16).
- Close settled package `170` (`stop=1`, `closed_reason='settled'`) and issue one combined unpaid NT$26,400 invoice via `InvoiceIssuer` (two NT$13,200 items covering both members).

## Pre-conditions (refuses on any drift)
- Student `2219` is on campus `17`; package `170` is `16/16` (`stop=0`); `3328` and `3327` have `UsedSessions=9`; no new package (`id > 170`) or unpaid invoice exists.
- `5319` and `5339` are open, unpaid, with zero invoices/items/payment_reports; `52818` has zero sign-ins/ledgers and `28420` is blank pending.

## Execution
Run `.github/workflows/pop-package-reassign-2219.yml` with `attempt=1` and `deployed_backend_sha` = production `backend_sha`:
1. `mode=dry-run`, confirm `DRY_RUN_PACKAGE_REASSIGN_2219` (no click; read-only). Expect `ok=True state=before errors=-`.
2. `mode=approve`, same `attempt`, confirm `APPROVE_PACKAGE_REASSIGN_2219`, Founder click on `production-activation`. Pi scheduler (`pop:execute-approved`) executes and verifies.

## Recovery / Undo
No production rollback adapter (`reversible: false`, `rollback_supported: false`). The execute snapshot stores full before-state and `created` IDs (`new_package_id`, `new_english_course_id`, `new_math_course_id`, `new_invoice_id`, `created_session_ids`). Undoing is a new Founder-reviewed POP operation restoring from the snapshot.
