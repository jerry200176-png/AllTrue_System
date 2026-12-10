# Security audit events (#1420)

## Contract

`security_audit_events` is an append-only evidence table for authorization and LINE delivery investigations. It stores hashed references, not names, phone numbers, LINE user IDs, access tokens, message bodies, or raw provider payloads.

The first implementation covers:

- `parent.auth`: LINE profile rejection, unbound identity, and successful session creation.
- `parent.sibling_switch`: allowed and forbidden sibling-switch attempts.
- `line.binding.created`, `line.binding.validated`, and `line.binding.revoked`.
- `notification.delivery`: learning-feedback and tuition-reminder delivery outcomes per verified binding.
- `pii.export.students`: director/super_admin student Excel export (`ExportController::students`, #1812) with row/campus scope counts only.
- `student_class.session_balance_adjust`: director manual `SessionCount` / `RemainingSessions` edits (`StudentClassController::update`, #1811) with old→new counts only.
- `student_class.trial_subject_corrected`: a director changed the subject of a trial contract that already has a taught lesson (`StudentClassController::update`, in-app #637); ids only. Other contracts stay blocked (`student_class.edit_blocked`).
- `director.password.reset`: super_admin resetting a director password (`DirectorAccountController::resetPassword`, #1813); hashed actor/subject only — temporary password never stored. Since 2026-10-22 the director's sessions are ended in the same transaction, `revoked_session_count` is recorded, and the event is required (fail-closed).
- `staff.password.admin_changed`: a director or super_admin setting (`admin_password_set`, `PUT /profiles/{id}`) or resetting (`admin_password_reset`, `POST /profiles/{id}/reset-password`) another user's password (Founder 2026-10-22). Every session of the target ends in the same transaction; metadata holds `reason_code`, `method` (caller role), `source` and `revoked_session_count` — never the password, its hash or a token. Required (fail-closed). The AI triage read-only keys (Sanctum `personal_access_tokens`, super_admin only) are not ended by a password change; they are revoked separately in 個人資料 → 安全性.
- `director.account.approved` / `director.account.rejected`: super_admin director application decisions (`DirectorAccountController`, #1810) with hashed actor/subject and old→new `User.type` codes only.
- `staff.pin.changed`: a staff user setting (`pin_set`) or resetting (`pin_reset`) their own sensitive-page PIN, and a reset refused for a wrong account password (`pin_reset_password_invalid`, outcome `failure`) (`PinVerificationController`, #2332); hashed actor/subject (the same user), `reason_code`, role in `method`. The PIN, its hash and the password are never stored. Best-effort write.
- `staff.campus_link.approved` / `staff.campus_link.rejected`: a campus director (or super_admin) deciding a teacher's pending campus link (`POST /profiles/{id}/campus-links/{campusId}/approve|reject`, #4433, Founder policy 1). Hashed actor/subject, the campus id, `method` (caller role) and `source` only. Required (fail-closed) on that endpoint. The account approval (`PUT /profiles/{id}`, stored `pending` → `active`, source `profiles.update`) and `POST /teacher_branches` releasing a pending link (`teacher_branches.store`) write the same `approved` event best-effort.

Each event includes an event type, outcome, correlation UUID, optional campus, hashed actor/subject/binding references, allow-listed metadata, and a `retention_until` timestamp. The default retention window is 180 days and can only be changed through reviewed configuration/migration work.

## Privacy and access

- `SecurityAuditEvent::ref()` uses an application-key HMAC; raw identifiers never enter the table.
- Metadata is allow-listed. Unknown keys, names, phones, LINE IDs, tokens, and message content are discarded.
- The event writer is best-effort: a missing/unavailable evidence table cannot turn an authentication or notification path into a 500. Exception: admin password changes (`staff.password.admin_changed`, `director.password.reset`) pass `required: true`, so a failed audit insert rolls back the password change and the sign-out (500), as billing writes do.
- Query access remains restricted to authorized operational/security roles; no public API exposes this table.

## Verification and rollout

- Unit tests prove reference hashing and metadata PII exclusion.
- Parent LINE login feature tests prove success/failure events are emitted without raw identifiers.
- The migration is prepared in the Draft PR but must be run in production only through the Founder-gated migration process.
- Rollback is a code revert plus the normal migration rollback procedure; no production rollback was run by the agent.
