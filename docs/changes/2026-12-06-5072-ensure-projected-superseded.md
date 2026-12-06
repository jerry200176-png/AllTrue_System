## 2026-12-06 — fix(calendar): reject superseded cross-date reschedule destinations in ensure-projected (#5072)
<!-- release-notes: silent_ship=silent-2026-12-06-5072-ensure-projected-superseded -->
<!-- silent-reason: edge-case guard preventing legacy reschedule-of-reschedule stale slots from materializing ghost sessions; normal scheduling flows unchanged -->

- Reject a legacy cross-date reschedule destination in `ClassSessionController::isCrossDateRescheduleDestination()` when a newer `rescheduled` marker already exists for the same course, date, and start time.
