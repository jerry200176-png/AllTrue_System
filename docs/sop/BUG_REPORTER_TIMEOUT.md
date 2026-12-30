# Bug reporter-verify timeout (manual operational)

> Founder 2A automatic close runs daily at 08:20 Taipei on the production Laravel scheduler. It invokes `--auto` (resolved queue, 3 days, max 20 per run, oldest first, plain public reply). The `bugs-reporter-timeout` entry in Scheduler Evidence shows completed, zero work, failed, or missing executions. GitHub remains available for the existing manual preview and apply paths.

**Status:** Manual operational capability — **not** fully automated.  
**Owner:** Founder / CTO Agent  
**Cadence:** Weekly dry-run; apply only after reviewing output  
**Command:** `php artisan bugs:close-stale-resolved [--dry-run] [--days=7] [--actor=USER_ID] [--reviewed-ids=ID,ID]`
**Policy:** [`docs/governance/EVIDENCE_CONTRACT.md`](../governance/EVIDENCE_CONTRACT.md)

## Semantics

| Event | Result |
|-------|--------|
| Reporter confirms | `closed` via `reporter-verify` (`closed_by_reporter` in product UX) |
| 7 days after verified resolve and public staff ask-to-retest, no reporter reply since resolve, no regression signal | Eligible for individually reviewed `closed_by_timeout` |
| Reporter replied after resolve, including same-second timestamp | **Excluded** from timeout; investigate the reply |
| Self-filed report (the reporter's account also resolved it): the newest public comment is that account's full invitation with both buttons (「確認已修好」「問題仍存在」) and exactly one publication receipt | Eligible, counted from the invitation ([Founder 2026-12-30](../governance/FOUNDER_STANDING_DECISIONS.md#inapp-reissue-standing-2026-12-30), #6886). Any later public comment by that account, even in the same second, excludes it |
| No recent public staff ask-to-retest, or ask newer than 7 days | **Excluded** from timeout |
| `triaged`, latest public comment is staff's and >= 14 days old, no reporter reply after it (internal notes ignored) | Eligible (same `--reviewed-ids` gate, listed as `[awaiting_reporter]`): public comment `超過 14 天沒收到回覆，先結案。直接在這裡回覆就會重開。` then `closed` with note `closed_by_timeout — awaiting reporter reply 14 days` |
| Reporter adds a public comment on a `closed_by_timeout` bug | Reopened to `triaged` (note `reopened_by_reporter_reply`); staff/super_admin comments and reporter-verified closes never reopen. On a self-filed report the filing `super_admin`'s own public reply after a resolved timeout reopens it to `in_progress`; an internal note does not |
| Reporter says still broken | `in_progress` via reporter-verify |
| Resolved without `[resolution_evidence]` **or** valid append-only production evidence | **Excluded** from timeout (do not auto-close) |

## Dry-run / apply

```bash
cd backend
php artisan bugs:close-stale-resolved --dry-run
php artisan bugs:close-stale-resolved --actor=<super_admin_user_id> --reviewed-ids=<individually_reviewed_ids>
```

The dry-run is a **candidate list, not approval to close**. For each ID, read the
public thread and related issues, check for later regression signals, and only
then include it in `--reviewed-ids`. The apply command refuses missing, duplicate,
or ineligible IDs before changing any status; unlisted candidates stay resolved.
The command and service enforce a minimum of seven calendar days even if a caller
passes a lower `--days` value; the command rejects malformed or shorter values.
The machine recognizes a public staff retest request near the latest resolve;
ambiguous free text is excluded rather than assumed to be a request. Neither
the machine check nor a seven-day wait proves reporter acceptance.

Idempotent: a service re-run yields `already_closed_by_timeout`. Does not delete comments or rewrite history.

## Scheduler

The production `Kernel` registers `bugs-reporter-timeout` with private output and failure evidence. The 08:20 slot includes the 30-minute grace period before the 09:00 Pi Health check. Before the first approved deployment, confirm that the retired GitHub `schedule` source has no queued, waiting or running jobs. Verify the first run in Scheduler Evidence and check its outcome against the In-app queue.

## Failure / retry

- Command exits non-zero if no actor user.
- Per-bug failures are skipped and logged (`bug_closed_by_timeout` / `bugs_close_stale_resolved`).
- Safe to retry (idempotent).
