---
owner: jerry (CEO)
review_cycle: quarterly
last_reviewed: 2026-12-30
---

# Pricing Contract (Course Management)

Date: 2026-04-10

## Purpose

Prevent fee regressions where per-session price is accidentally treated as hourly price.

## Rule

- `price_per_session` / `rate_per_30min` is **per-session fee** by default.
- Only when request explicitly passes `rate_unit=hour`, system uses hourly pricing.
- Do not auto-infer hourly pricing from `day_time_slots` or `duration_minutes`.
- Enrollment defaults are set in [EnrollmentService](../backend/app/Services/EnrollmentService.php). The course view uses [coursePricing.js](../frontend/src/lib/coursePricing.js) to interpret the explicit unit.

## Formula

- Session pricing: `Charge = per_session_fee * SessionCount`
- Hour pricing (explicit only): `Charge = hourly_rate * total_session_hours`

## Unpaid corrections and historical prices (#6881)

- A director may correct the number of sessions. The server verifies the total against the stored rate times that count, rounded once. The monthly amount-only endpoint uses the count on the locked contract. If there is no reliable session count or the rate is hourly, the director must refer the amount to headquarters.
- A super administrator can enter a different positive amount for an eligible unpaid course and must give a reason. For count-based courses, preview and confirmation are required even when only the amount changes. Changing only the amount leaves the lessons and usage counters intact. The audit event records the actor, before and after values, and a digest of the reason.
- The monthly split screen only previews an allocation. Execution still requires the separate approved operation. Existing payment, free/gift, full-discount and package locks continue to apply.
- Do not send a discount on new transactions. Read the stored total on existing contracts and invoices, including agreements made before discounts were disabled. Never recalculate a historical amount merely because the current formula differs.

## Regression checklist

1. Create enrollment **without** `rate_unit`; verify `rate_unit=session`.
2. Verify total fee equals `per_session_fee * session_count`.
3. Create enrollment **with** `rate_unit=hour`; verify proportional hour-based charge.

See [StudentClassLookupTest](../backend/tests/Feature/StudentClassLookupTest.php) for hourly and per-session examples.
