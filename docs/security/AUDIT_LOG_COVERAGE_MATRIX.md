---
owner: jerry (CEO)
review_cycle: quarterly
last_reviewed: 2026-12-30
---

# Sensitive Action Audit Log Coverage Matrix

> Addresses [#890](https://github.com/jerry200176-png/AllTrue_System/issues/890). Reference model: SOX/SOC2 admin activity audit trail. Companion: [`docs/security/AUDIT_LOG_POLICY.md`](AUDIT_LOG_POLICY.md) (existing policy doc), [`PII_DATA_INVENTORY.md`](PII_DATA_INVENTORY.md).

The 2026-08-08 inventory established the baseline. The 2026-12-30 review checked the source paths below and the linked GitHub issues. No production records were read. “Covered” means the named code path records evidence for that action. It does not establish successful delivery, retention or coverage of every path in that category.

## Where to look

| Record | Scope |
|---|---|
| [SecurityAuditEvent](../../backend/app/Models/SecurityAuditEvent.php) | Event type and outcome, hashed references and permitted metadata. The default write is best effort. Check the caller for required writes and transaction boundaries. See [event guidance](SECURITY_AUDIT_EVENTS.md). |
| [ScheduleAuditLog](../../backend/app/Models/ScheduleAuditLog.php) | Scheduling changes, including updates in [ClassSessionObserver](../../backend/app/Observers/ClassSessionObserver.php). |
| [PayrollAuditLog](../../backend/app/Models/PayrollAuditLog.php) | Payroll changes recorded by [FinanceController](../../backend/app/Http/Controllers/FinanceController.php). |
| [StudentIdentityAuditLog](../../backend/app/Models/StudentIdentityAuditLog.php) | Links and unlinks in [StudentIdentityService](../../backend/app/Services/StudentIdentityService.php). |
| [BugReportStatusLog](../../backend/app/Models/BugReportStatusLog.php) and [BugReportComment](../../backend/app/Models/BugReportComment.php) | Status history and comment records are separate. |
| Payment report fields | [PaymentReportController](../../backend/app/Http/Controllers/PaymentReportController.php) records the actor, timestamp and reason on the voided report. |

## Coverage matrix — sensitive action categories

| Category | Covered? | Evidence |
|---|---|---|
| Schedule/reschedule changes | ✅ Yes | `ScheduleAuditLog` |
| Payroll rate changes | ✅ Yes | `PayrollAuditLog` |
| Student identity link and unlink | ✅ Yes | `StudentIdentityAuditLog` |
| Bug report status and comments | ✅ Yes | `BugReportStatusLog` and `BugReportComment` |
| Payment report void | ✅ Yes (inline) | `voided_by`/`voided_at`/`void_reason` columns |
| **PIN set/reset** (`PinVerificationController.php`) | ✅ Yes (#2332) | `SecurityAuditEvent` `staff.pin.changed` (`pin_set`, `pin_reset`, refused `pin_reset_password_invalid`). Actor and subject references are hashed. No PIN, PIN hash or password is recorded |
| Role/type changes (`User.type` director approve/reject) | ✅ Yes (#1810) | `SecurityAuditEvent` `director.account.approved` / `director.account.rejected` on `DirectorAccountController` (hashed actor/subject, old→new type codes, no names) |
| PII export (students.xlsx) | ✅ Yes (#1812) | `SecurityAuditEvent` `pii.export.students` on `GET /api/v1/students/export` (hashed actor, row/campus scope counts, no names/phones) |
| StudentClass SessionCount / RemainingSessions manual edit | ✅ Yes (#1811) | `SecurityAuditEvent` `student_class.session_balance_adjust` on `StudentClassController::update` when counts change (old→new ints only) |
| StudentClass subject correction on a taught one-lesson trial | ✅ Yes (in-app #637) | `SecurityAuditEvent` `student_class.trial_subject_corrected` on `StudentClassController::update` (IDs only). Other contracts are refused and logged as `student_class.edit_blocked` |
| super_admin director password reset | ✅ Yes (#1813) | `SecurityAuditEvent` `director.password.reset` on `DirectorAccountController::resetPassword` (hashed actor/subject, temporary password excluded from metadata) |
| director/super_admin sets or resets another staff password | ✅ Yes (2026-10-22) | `SecurityAuditEvent` `staff.password.admin_changed` on `ProfileController::update` / `resetPassword`. The target's sessions are revoked in the same transaction (`revoked_session_count`) |
| Staff campus membership decision | Yes | [ProfileController](../../backend/app/Http/Controllers/ProfileController.php) records `staff.campus_link.approved` or `staff.campus_link.rejected` for the decision. |
| Director linking or unlinking a teacher account | Yes | [DirectorTeacherLinkController](../../backend/app/Http/Controllers/DirectorTeacherLinkController.php) records `staff.teacher_link.created` or `staff.teacher_link.removed`. |
| Pilot capability grant or revocation | Yes | [Pilot script](../../scripts/ops/staff-multirole-pilot-grant.php) checks for `staff.capability.pilot.grant` or `staff.capability.pilot.revoke` in the same transaction. |
| MCP session revocation | Scoped | [AuthController::revokeSession](../../backend/app/Http/Controllers/AuthController.php) records `mcp.session.revoked` for MCP. Broader administrative session actions and impersonation remain unverified. |

## Follow-up to [#890](https://github.com/jerry200176-png/AllTrue_System/issues/890)

The original review requested separate follow-ups. The following issues have since closed, and each named event is present in the corresponding source.

- [#2332](https://github.com/jerry200176-png/AllTrue_System/issues/2332) covers PIN changes in [PinVerificationController](../../backend/app/Http/Controllers/PinVerificationController.php).
- [#1812](https://github.com/jerry200176-png/AllTrue_System/issues/1812) covers student spreadsheet export in [ExportController](../../backend/app/Http/Controllers/ExportController.php). Individual student views are outside this check.
- [#1810](https://github.com/jerry200176-png/AllTrue_System/issues/1810) covers director decisions in [DirectorAccountController](../../backend/app/Http/Controllers/DirectorAccountController.php). Other account type changes require separate evidence.

For future reviews, identify the action, controller, event and expected outcome from source and tests. Keep account identifiers, event payloads and private logs out of public issues.
