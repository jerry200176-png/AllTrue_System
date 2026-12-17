# Settled receipt correction — #6398

One settled monthly contract was billed and receipted for lessons that were scheduled but never taught. The bill has no line, the receipt carries the wrong amount, and four surplus lessons are still on the calendar. The identity of the case is fixed in code (`SettledReceiptEvidence::expectedIdentity()`); the parameters can only confirm it, never select another contract.

## Native operation and scope

`reviewed-settled-receipt-correction` runs `SettledReceiptCorrectionStrategy` through the existing reviewed-financial path: exact mounted tuple, co-committed execute receipt, proof-bound retry and rollback.

It changes only this: four surplus `scheduled` lessons become `cancelled`; the bill gets one line for the two taught lessons and its total and paid amount; the mis-keyed receipt is restated by one internal void entry plus one confirmed entry on the original payment date; the course charge follows. The original payment row is never rewritten or deleted.

It never refunds, credits, re-bills, sends a notice, exports data, or touches attendance, deductions, learning records, payroll or any other contract. Any taught-lesson evidence on a surplus lesson, any extra bill, payment or report, or any drift from the previewed state refuses the whole request.

## Protected execution

1. Require final-head review, native checks, the canonical release and the deployed backend identity. Catalog v25 invalidates earlier catalog-bound requests and approvals: check that no request is waiting before the release, and redraft rather than replay.
2. A signed-in director of the student's campus (or headquarters) calls `POST /api/v1/pop/operations/reviewed-settled-receipt-correction/preview` with the six ids, `decision_reference: settled-receipt-v1` and an empty `expected_state_hash`. It returns the state hash, both amounts and the lesson counts. It writes nothing and authorizes nothing. A refused preview tells headquarters (never a director) the source line of the evidence check that refused, as `check`; it carries no data.
3. Put that hash in the final parameters. Headquarters mounts one expiring exact tuple with `pop-mount-reviewed-financial-once.yml` (operation, parameters hash, idempotency key, requester, approver, reference, expiry).
4. **The tuple names who may act.** The requester drafts and dry-runs; a headquarters `super_admin` approves with the exact reference. One headquarters `super_admin` may do both only when the mounted tuple names that person as requester and approver (Founder decision 2026-12-17: the mount approval is the second gate). Anyone the tuple does not name, and any director as approver, is refused. No machine can draft, approve or execute this operation.
5. Pi-local POP executes and verifies. Then read back the bill, its line, the three payment rows, both reports, the six lessons and what the parent and the counter see.

## Recovery

A failed execute leaves no partial write and is never retried by the scheduler; retry the same request explicitly. A lost response replays to the stored proof and cannot apply twice. Rollback restores the exact previous state from the proof and refuses if anything changed afterwards. After a rollback the same request cannot run again: a new correction needs a new code version, because the proof id is one per case.

## Verification

Synthetic fixtures only (`SettledReceiptCorrectionTest`, `SettledReceiptConcurrencyTest`, `SettledReceiptPopTest`): exact correction and rollback, every refusal, fault injection on each write and on the outer receipt, missing or wrong tuple, unnamed self-approval, the named single-person path, wrong campus, machine keys, and the read-only preview.
