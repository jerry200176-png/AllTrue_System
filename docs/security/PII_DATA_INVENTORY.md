---
owner: jerry (CEO)
review_cycle: quarterly
last_reviewed: 2026-12-15
---

# PII Data Inventory & Classification

> Addresses [#889](https://github.com/jerry200176-png/AllTrue_System/issues/889). Reference model: Deloitte / DAMA-DMBOK Data Privacy & GDPR Art. 30 / Taiwan PDPA inventory.
>
> **Single Source of Truth**: Runtime retention rules, implemented privacy controls, and privacy request procedures live in [`docs/REF_PRIVACY_DATA_INVENTORY.md`](../REF_PRIVACY_DATA_INVENTORY.md) and [`docs/sop/PRIVACY_REQUEST_SOP.md`](../sop/PRIVACY_REQUEST_SOP.md). This file maintains the table/field-level classification map synchronized as of **2026-11-29**.

## 1. Field-level inventory (core tables)

Column baseline from `Schema::getColumnListing()` (2026-08-08), reconciled with implemented privacy controls shipped through **2026-11-29**:

| Table | PII columns | Classification | Access & Isolation Control | Implemented Mitigations |
|---|---|---|---|---|
| `Student` | `name`, `Phone`, `parent_name`, `parent_phone`, `RFID`, `LineID`, `TelegramID*`, `Notify_Token`, `SchoolName` | **L4 / High** (minors + guardian identity) | `director`/`teacher` scoped to `auth_campus_ids`; `super_admin` full | Hard-delete purge (`StudentController::purgeStudentRecords` / `bulkDestroy`) atomically clears 7 satellite orphan PII tables (`student_line_bindings`, `parent_feedback*`, `learning_record_feedback*`, `feedback_push_log`, `learning_record_teacher_comments`) — **shipped PR #5736** (`8dc07bbba`). `notes` remains free-text protected by RBAC. |
| `User` | `Name`, `LoginName`, `phone`, `PSW` (hashed), `pin_hash`, `LineID`, `TelegramID*`, `AvatarUrl`, `Notify_Token`, `RfidLegacy` | **L4 / High** (staff identity + credentials) | Self + `super_admin` | `PublicAvatarUrl::forBrowser()` prevents raw storage-path leakage (`CLAUDE.md` §頭像); replacing/clearing `AvatarUrl` immediately deletes the user's old file on `public` disk and `privacy:prune-logs` sweeps unreferenced orphan files under `public/avatars/` nightly (`#6278`); PIN audit events logged (`2026-11-27`). |
| `Teacher` | `T_Name`, `Phone`, `RFID`, `LineID`, `TelegramID*`, `Notify_Token` | **L4 / High** | Campus-scoped + `super_admin` | `Teacher.id === User.id` (G-001). |
| `StudentClass` | `Memo` (incidental free-text) | **L3 / Medium** (financial + incidental identity) | Campus + role scoped | Protected by campus RBAC; 6 billing data quality invariants tracked live in super_admin scoreboard (`2026-11-17`). |
| `payment_reports` | `reported_by_name`, `account_last5`, amounts, `void_reason` | **L3 / High** (financial) | `super_admin` + own submissions | Bank account already minimized to `account_last5`. |
| `bug_reports` / `bug_report_attachments` | `description`, `client_info` (no IP), screenshot attachments | **L3–L4 / High** (screenshots may show on-screen PII) | Reporter + `super_admin` / audited `triage_token` | New uploads stored on private `local` disk (`storage/app/bug-reports`) and served only via 30-minute root-relative signed URLs (`Cache-Control: private, max-age=300`, `nosniff`, non-image forced download) with `public` fallback and GDrive backup sync — **shipped PR #5746** (`a8b0d7215`). |
| `chat_messages` | `body`, `sender_name_snapshot`, `media_url`/`media_name` | **L3–L4 / Medium–High** | Active thread members (`left_at IS NULL`) + campus check | New attachments stored on private `local` disk (`storage/app/chat-attachments`) via 30-minute signed URLs + authenticated `/attachment-url` renewal; soft-deleted messages immediately return `404`; `privacy:prune-logs` scrubs both disks after 30 days; GDrive backup sync included — **shipped PR #5747** (`34ae00283`). |
| `StudentSingIn` | `StudentID` + `TeacherID` + timestamps (attendance pattern) | **L3 / Medium** | Campus-scoped | Swipe photos already served from private `local` disk with signed URLs (`SwipeRfidController::showPhoto`). |

## 2. Retention & deletion policy (Founder Option A, 2026-11-17)

- **Active automated disposal (`php artisan privacy:prune-logs`, shipped `#5421`, extended `#5747`)**:
  - `user_login_activities`: pruned after **1 year**.
  - `password_reset_requests`: pruned after **30 days**.
  - `parent_binding_attempts`: pruned after **90 days**.
  - `line_parent_messages` (the parent's text and the director's reply in the same row): pruned after **90 days**; both emptied at once when the parent unsends the message (`#6440`).
  - Soft-deleted `chat_messages`: body & attachments scrubbed on both `local` and `public` disks after **30 days** (preserving 「已刪除」 placeholder row).
  - Legacy pre-2026-11-28 `bug-reports/*` and `chat-attachments/*` on `public` disk: automatically migrated to private `local` disk with SHA-256 verification before removing the `public` copy (`#6278`).
  - `User.AvatarUrl`: immediate deletion of old owned file on clear/replace in `AuthController` + nightly sweep of unreferenced orphan files under `public/avatars/` (`#6278`).
- **Student & financial records**: Financial records retained for statutory accounting requirements; student hard-delete purge cleans all 7 satellite PII tables (`#5736`). Two-year inactive student de-identification dry-run currently shows `0` eligible rows until `2027-10` (see [`docs/REF_PRIVACY_DATA_INVENTORY.md`](../REF_PRIVACY_DATA_INVENTORY.md)).
- **Remaining gap (tracked honestly)**: Two-year inactive student de-identification (due before `2027-09`; earliest eligible row `2027-10`); active `User.AvatarUrl` files stay on `public` disk (via `PublicAvatarUrl::forBrowser()`) with automated replace/clear deletion and orphan sweeping; free-text columns (`Student.notes`, `StudentClass.Memo`, `chat_messages.body`) rely on campus/role RBAC rather than content scanning.

## 3. Test data & production dump boundary

- Local dev does **not** connect to production DB (`docs/WSL2_DEV_SETUP.md` §4). CI tests run against isolated ephemeral MySQL containers with synthetic fixtures only.
- `.sql`/`.dump` commits are blocked by `gitleaks scan` + `Block secret file types` CI gates on every PR.
- Production backup sync (`scripts/gdrive-backup-sync.sh`) backs up DB + `storage/app/public` + private `bug-reports` and `chat-attachments` while explicitly excluding host-local `storage/app/private`.

## 4. Acceptance against #889

- [x] Field-level PII inventory & L1–L4 classification synchronized with [`docs/REF_PRIVACY_DATA_INVENTORY.md`](../REF_PRIVACY_DATA_INVENTORY.md) (`2026-11-29`).
- [x] Retention policy decided by Founder (Option A, `2026-11-17`) and enforced daily via `privacy:prune-logs` (`#5421`, `#5747`).
- [x] Orphan student PII purge (`#5736`) and private attachment storage (`#5746`, `#5747`) merged and deployed to production (`deploy.yml` run `46159998207`).
- [x] Quarterly review cadence registered in `portfolio-ops/catalog/alltrue.yaml` (`lastPiiReviewAt: "2026-11-29"`, next review due **2027-02-27**).
