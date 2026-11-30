# Repair Manifest — contract Charge correction (#3868)

Status: POP operation `contract-charge-correction-3868`; nothing runs until a Founder-approved POP request. Risk: R3/T3 (production data repair).
Founder 2026-10-29 (#3868): StudentClass 2569 Charge 8000 to 4000; StudentClass 3288 Charge 8800 to 1100. Both new values equal Rate x sessions. No other contract changes.

Scope: `ContractChargeCorrectionStrategy::MANIFESTS`, `StudentClass.Charge` of those two rows, nothing else (no invoice, payment, report, session, Paid or counter write). Audit: `pop.contract_charge_correction`, one strict row per course with old and new Charge.

Guards (plan, and again under the course row locks; any difference fails the whole plan, codes carry the course id): `schedule_mode` (count), `package`, `settlement_locked`, `charge_drifted` (not the manifest from or to), `rate_quantity_drifted` (Rate x sessions, or x hours for hourly, is not the manifest base), `invoice_present` (any non-void invoice, anchored or linked by an item), `payment_evidence` (report, paid invoice or non-void payment, also on a voided or item-linked invoice), `paid_flag` (Paid, Pay or PayDate), `pricing_amendment_active`, `session_charge_adjustments`, `mixed_state`. G-009: after the repair `Charge - Rate x quantity` is 0, so a later edit cannot re-apply the old difference; the dry-run prints `preserved_delta_if_applied`.

Run: `.github/workflows/pop-contract-charge-correction-3868.yml`, `direction=repair`, `attempt=1`, `mode=dry-run` (no click; read-only), then `mode=approve` (Founder click on `production-activation`, same `attempt`). If an approval expires unconsumed, rerun both modes with the next `attempt` (a fresh request and approval). Dry-run expects `ok=true state=before`, `counts courses=2 to_change=2`, and per course the live Charge, Rate x quantity and the invoice/payment/amendment counts (all 0). The Pi scheduler (`pop:execute-approved`) runs execute, then verify (Charge applied, guards still clean).

Rollback: the reverse manifest `rollback-contract-charge-3868-20261029` (2569 4000 to 8000, 3288 1100 to 8800) through the same operation and workflow (`direction=rollback`, dry-run then approve). Pi-local rollback phase is not used for this strategy, as for the other exact POP repairs.

## Case 4138 (#4138 item 4, Founder 2026-10-29)

The campus-2 director entered the per-lesson price 455 as the total. StudentClass 4050 and 4051 go from Charge 455 to 9100, which is Rate 455 × 20 sessions. The operation, guards and audit are the ones above. Run the same workflow with `contract_case=4138` and confirm `DRY_RUN_CONTRACT_CHARGE_4138_REPAIR`, then `APPROVE_CONTRACT_CHARGE_4138_REPAIR` (Founder click). Rollback is `rollback-contract-charge-4138-20261029` (9100 back to 455), via `direction=rollback`.

## Case 472 (in-app #472, GitHub #4841, Founder 2026-11-04)

調整總堂數 cut StudentClass 2525 from 80 to 76 lessons before #4846, so its Charge stayed 88000 instead of Rate 1100 × 76 = 83600. The contract's bill is already right: Invoice 2466 totals 83600 and is paid by Payment 2423 (read-only dump, 2026-11-04). Only Charge changes, 88000 → 83600; the bill, payment and report are read, never written.

This is the one case that allows existing bills (`BILLED_AT_RATE_TIMES_QUANTITY`). The plan fails unless every live bill is paid, bills and non-void payments both total exactly Rate × quantity, and no payment report is pending. All other guards above still apply. Run the workflow with `contract_case=472`, confirm `DRY_RUN_CONTRACT_CHARGE_472_REPAIR`, then `APPROVE_CONTRACT_CHARGE_472_REPAIR` (Founder click). Rollback is `rollback-contract-charge-472-20261104` (83600 back to 88000), via `direction=rollback`.

## Case 5153 (GitHub #5162, #5782)

One unpaid hourly contract stores 13,500. Seven two-hour lessons and two one-hour lessons at 825 total 13,200. The nominal 18 hours and the two existing lesson charges are retained. The plan checks the active course, all nine unused scheduled lessons, the absence of sign-ins, invoices, payments and amendments, and the exact stored total. The transaction rechecks the lesson fingerprint under lock and writes only the contract total, with an audit record.

Select case 5153 and direction repair for the dry-run. Expect one course, one change, 960 minutes and a 300 decrease. Actual execution requires the case-specific Founder approval. The reverse direction restores 13,500 after the same evidence checks. If the plan reports new attendance or billing activity, review the new state before attempting a repair.
