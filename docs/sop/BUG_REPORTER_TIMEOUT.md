# Bug reporter-verify timeout

Use this guide to distinguish a system timeout from a reporter's confirmation. Only the reporter can confirm a fix. After deployment and production verification, give the reporter a plain-language update. Explain that no action is required and how to report a remaining problem. Preserve the public reply and its delivery evidence.

The [December 19 decision, item 9](../governance/FOUNDER_STANDING_DECISIONS.md#batch-20261219) replaced the former 14-day automatic window. The [December 30 decision, item 3](../governance/FOUNDER_STANDING_DECISIONS.md#all-ai-operation-2026-12-30) explains the reporter's role. The previous manual-only description and seven-day minimum are superseded. The [Evidence Contract](../governance/EVIDENCE_CONTRACT.md#reporter-verify-timeout-in-app) and the implemented eligibility checks still apply.

## Semantics

| Path | Days | Minimum for `--days` | Limit per run or request | Regular reporter replies publicly | Self-filing `super_admin` replies publicly |
| --- | --- | --- | --- | --- | --- |
| `auto` | 3 | fixed | 20 | `in_progress` | `in_progress` |
| `manual` | 7 | 3 | reviewed IDs | `in_progress` | `in_progress` |
| `awaiting_reporter` | 14 | fixed | reviewed IDs | `triaged` | `closed` |
| `inapp-report-reporter-timeout` | 14 | fixed | 20 | `in_progress` | `in_progress` |

- **Resolved reports.** Both the latest resolution and the effective publication of the latest qualifying public staff invitation must have aged through the selected window. Count from the later event. A newer public staff reply supersedes an earlier invitation, even when the newer text fails the invitation check. A draft or a missing publication record cannot establish delivery on its own.
- **Production evidence.** The latest resolve needs its `[resolution_evidence]` marker or valid append-only production verification for that report at or after that resolution. Keep reports with missing evidence, ambiguous support origin, an unqualified invitation or a new reporter reply out of routine timeout closure. This includes a reporter reply at the resolution timestamp. Investigate regression signals.
- **Self-filed invitations.** [SelfFiledInvitation](../../backend/app/Operations/Inapp/SelfFiledInvitation.php) checks the latest public comment. The account must have both filed and resolved the report. Its invitation must qualify, include both outcome buttons, use the current format and have exactly one publication receipt for that comment. Delivery, production evidence and the waiting period still apply. A later reporter reply blocks automatic closure, even in the same second. Only the individually reviewed manual path has the [separate two-second rule](../../backend/app/Services/BugReportService.php) for a single qualifying reply posted with the resolution. Never infer support authorship from matching user IDs alone.
- **Waiting for a reporter.** The separate `triaged` queue requires an actual staff question as the latest public comment, no later reporter response and a full waiting window since that question. Internal notes do not restart it. Review each candidate. The daily automatic run excludes this queue.
- **Managed operation.** The [POP strategy](../../backend/app/Operations/Strategies/InappReportReporterTimeoutStrategy.php) considers resolved reports only. Its own window and request cap apply. Its existing approval and execution requirements remain in force.
- **Reopening.** The [comment controller](../../backend/app/Http/Controllers/BugReportController.php) routes a self-filing `super_admin` to `addSelfFiledAdminPublicComment`. For timeouts, that path reopens only when the latest closure note starts with `closed_by_timeout — Evidence Contract`. The awaiting-reporter timeout stays closed. The table shows both public reply paths. Each timeout reopening records `reopened_by_reporter_reply`. Internal notes, another administrator’s reply and reporter-confirmed closures do not trigger it. Selecting “still broken” while a report is resolved returns it to `in_progress`.

## Dry-run / apply

Owner for the existing manual procedure is the Founder or authorized operator. Start with a preview in the approved environment. The [manual workflow](../../.github/workflows/bug-reporter-timeout.yml) retains its existing access controls.

```bash
cd backend
php artisan bugs:close-stale-resolved --dry-run
php artisan bugs:close-stale-resolved --actor=<super_admin_user_id> --reviewed-ids=<individually_reviewed_ids>
```

The preview lists candidates. For each ID, read the public thread, related issues, delivery evidence and regression signals before including it in `--reviewed-ids`. Use the same window for preview and apply. The [command](../../backend/app/Console/Commands/CloseStaleResolvedBugsCommand.php) rejects malformed and below-minimum values. The service clamps lower values to its minimum. Only the manual resolved window takes `--days`. The command refuses missing, duplicate or ineligible IDs before manual apply. Unlisted candidates keep their prior state. The separate historical `--legacy` procedure has its own scope and approval.

## Scheduler

The production [Laravel scheduler](../../backend/app/Console/Kernel.php) registers `bugs-reporter-timeout` daily at 08:20 Taipei. It runs `--auto` with neither `--days` nor `--reviewed-ids`. Excess eligible reports wait for a later run, oldest resolution first. Check Scheduler Evidence for completion, zero work, failure or missing execution. Match the result against the in-app queue, the public reply and the status log. A scheduled time alone proves nothing about an individual report.

## Failure / retry

- A missing actor fails the command. Check aggregate counts and skipped IDs even after a successful run.
- Eligibility is checked again under lock. Inspect the public comment and status before retrying. An existing timeout may return `already_closed_by_timeout`. Preserve its history and avoid duplicate messages.
- Record a system timeout as `closed_by_timeout`. Keep user confirmation, system closure and delivered fixes separate in reporting.

Run `python3 -B scripts/tests/test_evidence_contract_timeouts.py` to compare the four paths with the PHP constants and command default. The [feature tests](../../backend/tests/Feature/BugReporterTimeoutTest.php) cover the behavior, including reporter replies and reopening.
