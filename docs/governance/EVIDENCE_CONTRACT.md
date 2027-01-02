# Evidence Contract

## What counts as done

| Claim | Required evidence |
|-------|-------------------|
| Code verified | Targeted regression and required CI passed for the fix |
| Merged | PR merged to main; this alone does not prove deployment |
| Deployed | Canonical deployment workflow succeeded |
| Production version verified | Public production SHA/hash contains the fix; this alone does not prove the affected user path |
| Production user-path verified | Direct observation of the affected production API/UI path; record `NO` when absent |
| R0/R1 engineering delivery | Exact production SHA containing the change + deterministic affected-path regression + production health/version, provided no schema, identity/permission, billing, migration, or production data mutation/repair is involved. Record direct production user-path verification separately; absent means `NO`, not `YES`. |
| R2/R3 or protected behavior fixed | Direct affected production API/UI path evidence, plus existing risk-specific approval, rollback, and acceptance requirements; low-risk evidence is not a substitute. |
| In-app bug engineering-complete | Public comment + `resolved` + **API evidence** (below) |
| Reporter accepted | Reporter-verify succeeded; timeout closure is a separate operational outcome, not affirmative reporter acceptance |
| In-app bug closed | Reporter-verify **or** timeout below |
| Governance control live | File on main + ≥1 CI/Rule/code enforcement |

## API: `POST /api/v1/bugs/{id}/status` → `resolved`

Enforced in `BugReportService` (not free-text “done”):

| Field | Rule |
|-------|------|
| Public reply | ≥1 comment with `is_internal_note=false` already on the bug |
| `production_revision` | Git SHA 7–40 hex **or** |
| `evidence_exception_reason` | ≥20 chars, **super_admin only** (no deploy cases) |
| `deploy_run_id` | Optional Actions run id |
| Resolver / time | `changed_by` + status log `created_at`; encoded in `[resolution_evidence]{...}` note |

Missing evidence → **422**, status unchanged. Internal-only comments do **not** satisfy public reply.

For a qualifying R0/R1 fix, `resolved` means engineering delivery with a public request to retry, **not** reporter acceptance. Reporter acceptance remains `PENDING` until reporter-verify; a policy-qualified timeout is operational closure without affirmative acceptance. If the reporter says the problem persists, reopen investigation. No new production fixture or status schema is implied.

## Anti-metrics (never sole success)

- File/doc count  
- Issue close count  
- CI green alone  
- “Agent said done”

## Reporter-verify timeout (in-app)

The ordinary resolved queue requires verified production evidence and a qualifying public invitation. Both the resolution and the effective invitation time must be old enough. A newer staff update supersedes the earlier invitation. A system timeout and a reporter confirmation have different audit records. See the [four operational paths](../sop/BUG_REPORTER_TIMEOUT.md#semantics).

Source of truth is the code; the values below are checked against it by `scripts/tests/test_evidence_contract_timeouts.py` (#3918).

- **Daily automatic run (Founder 2A, 2026-10-08):** The production Laravel scheduler runs `php artisan bugs:close-stale-resolved --auto` every day at 08:20 Taipei. Scheduler Evidence records completion and aggregate counts. `bug-reporter-timeout.yml` retains the manual path. It closes `resolved` reports with no reporter reply for `CloseStaleResolvedBugsCommand::AUTO_DAYS` = **3** calendar days (14 until 2026-12-19, FSD-2026-12-19-BATCH), with the standard plain public reply. Resolved queue only (never the awaiting-reporter queue). It closes at most `CloseStaleResolvedBugsCommand::AUTO_MAX_PER_RUN` = **20** reports per run, the oldest resolve first. The rest wait for the next daily run (Founder 2026-11-17; before, a pile over 20 made the whole run refuse, and 44 reports waited with nobody reviewing them).
- **Manual run:** `php artisan bugs:close-stale-resolved --dry-run` then apply with `--reviewed-ids` (each ID individually reviewed) — see [`docs/sop/BUG_REPORTER_TIMEOUT.md`](../sop/BUG_REPORTER_TIMEOUT.md). `--days` defaults to 7 and may not be lower than `BugReportService::REPORTER_TIMEOUT_MIN_DAYS` = **3** calendar days.  
- If no reply and no regression signal: may move to `closed` with note `closed_by_timeout` citing this contract.  
- Exclude a resolve unless its status log has `[resolution_evidence]` or the same report has [valid append-only production evidence](../../backend/app/Services/BugReportService.php) at or after that resolution.
- If reporter reports still broken: reopen to `in_progress` (do not game close).

### Awaiting-reporter timeout (`triaged`)

- Applies to `triaged` bugs whose latest **non-internal** comment is a staff question (an apparent reporter comment requires verified support origin to qualify as staff), at least **14 calendar days** old, with no reporter reply after it. The 14 days is a fixed constant (`BugReportService::AWAITING_REPORTER_TIMEOUT_DAYS` = **14**), independent of the workflow/command `--days`.
- Same individually reviewed apply (`--reviewed-ids`) as above. The public comment and the `closed` status (note `closed_by_timeout — awaiting reporter reply 14 days`) commit atomically after an eligibility recheck.
- A regular reporter's public comment on a `closed_by_timeout` bug moves an awaiting-timeout closure to `triaged` and a resolved-timeout closure to `in_progress` (note `reopened_by_reporter_reply`). For a self-filing `super_admin`, the [public HTTP reply](../../backend/app/Services/BugReportService.php) reopens a resolved-verification timeout to `in_progress`. An awaiting-reporter timeout stays `closed` on this path. Internal notes, another administrator’s reply and reporter-confirmed closures do not trigger timeout reopening.

## Independent verification

Prefer a second agent/role assuming the fix is wrong before merge of high-risk changes. Same-session self-check is Partial only.
