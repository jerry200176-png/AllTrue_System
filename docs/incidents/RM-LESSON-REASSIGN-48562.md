# Repair Manifest — reassign lesson 48562 from contract 4804 to tutoring contract 4955

Status: POP operation `lesson-reassign-48562-20261207`; nothing runs until a Founder-approved POP request. Risk: R3/T3 (production data repair, scheduling/entitlement).
Founder 2026-12-07: ClassSession 48562 (2026-11-09 16:00–18:00, campus 9, student 44, subject 66, teacher 53) was a Monday free tutoring session deducted from paid Wednesday contract 4804 by pulling its 2026-12-30 slot forward. Move 48562 to tutoring contract 4955, restore 4804's 2026-12-30 slot, and cancel 4955's surplus tail slot 50243 (2027-01-11) so both contracts hold 8 active lessons.

Scope: `ExactLessonContractReassignStrategy::MANIFESTS['reassign-lesson-48562-to-4955-20261207']`, one transaction:
- Reassign `ClassSession 48562` (with `StudentSingIn`, `LearningRecord`, `session_deduction_ledger`, and `class_session_reassignments` audit) from `StudentClass 4804` to `StudentClass 4955` through `ClassSessionContractReassigner`;
- Sync `StudentSingIn.Get1byID` on session 48562 to `4955.by1` (`4`);
- Delete legacy reschedule `schedules` pair `16256` (2026-11-09 destination) and `16255` (2026-12-30 anchor) on contract 4804;
- Create `ClassSession` on contract 4804 for `2026-12-30 18:00:00–20:00:00` (`Status=scheduled`, `IsContractException=false`, `OriginalSessionDate=2026-12-30`) through `ClassSession::create`;
- Set surplus tail `ClassSession 50243` (`2027-01-11 16:00`, contract 4955) `Status` from `scheduled` to `cancelled`;
- Align `StudentClass 4955` `StartDate` (`2026-11-16` → `2026-11-09`) and `EndDate` (`2027-01-11` → `2027-01-04`);
- Recompute `UsedSessions` and `RemainingSessions` on both contracts through `SessionDeductionService::recomputeCounters` (`4804`: 5/3 → 4/4; `4955`: 3/5 → 4/4).
Not written: `Invoice`, `InvoiceItem`, `Payment`, `payment_reports`, `Charge`, `Rate`, `Paid`, `Pay`, `PayDate`.
Audit: `pop.lesson_reassign_48562`, one strict row (ids and reference only; no names or amounts).

Guards (plan, and again under row locks in TD-102/TD-104 order `StudentClass -> ClassSession -> LearningRecord -> StudentSingIn -> schedules`; any miss or digest drift aborts and writes nothing):
- Student 44 on campus 9; courses 4804 (`count`, `one_on_three`, `SessionCount=8`, open, unpaid) and 4955 (`count`, `tutoring`, `Charge=0`, `Rate=0`, `by1>0`, `SessionCount=8`, open, unpaid), both student 44, subject 66, teacher 53, no package;
- Zero invoices, invoice items, or payment reports on 4804 or 4955;
- Lesson 48562 (`2026-11-09 16:00–18:00`, `attended`) has exactly one active `present` deducted sign-in, one active learning record for teacher 53, and one `deduct` ledger row;
- Tail lesson 50243 (`2027-01-11 16:00` on 4955) has zero sign-in, learning record, ledger, or reassignment rows;
- No other `schedules` row references `16255` or `16256`; no conflicting non-cancelled lesson on `4804`/`student 44` at `2026-12-30 18:00–20:00` or on `4955` at `2026-11-09`.

Run: `.github/workflows/pop-lesson-reassign-48562.yml`, `attempt=1`, `deployed_backend_sha` = production `backend_sha`.
1. `mode=dry-run`, confirm `DRY_RUN_LESSON_REASSIGN_48562` (no click; read-only). Expect `ok=True state=before errors=-` and `counts={"from_remaining": 3, "from_used": 5, "legacy_schedules": 2, "restored_slots": 0, "to_remaining": 5, "to_used": 3}`.
2. `mode=approve`, same `attempt`, confirm `APPROVE_LESSON_REASSIGN_48562`, Founder click on `production-activation`. Pi scheduler (`pop:execute-approved`) runs execute then verify; job ends `pi_execute=succeeded pi_verify=succeeded audit=verified rollback_snapshot=present`.

Read back (triage db, ids only): `ClassSession 48562`, its `StudentSingIn` (`Get1byID=4`), `LearningRecord 25465`, and `session_deduction_ledger 20690` all on `StudentClass 4955`; `class_session_reassignments` has `(48562, 4804, 4955)`; `StudentClass 4804` has `scheduled` lesson on `2026-12-30 18:00–20:00` and `UsedSessions=4, RemainingSessions=4`; `ClassSession 50243` is `cancelled`; `schedules` 16255/16256 absent; `StudentClass 4955` `StartDate=2026-11-09`, `EndDate=2027-01-04`, `UsedSessions=4, RemainingSessions=4`.

Rollback: no production rollback adapter (`reversible: false`, `rollback_supported: false`). The execute snapshot records the full before-state of both courses, lessons 48562 and 50243, sign-in, learning record, ledger, deleted `schedules` rows 16255/16256, and `created_session_id`. Undoing is a new Founder-reviewed POP operation restoring from state `after`: move 48562 back to 4804 (`Get1byID` back to `3`), delete `created_session_id`, set 50243 back to `scheduled`, re-insert `schedules` 16255/16256, restore 4955 dates (`2026-11-16..2027-01-11`), and recompute counters.
