---
owner: jerry (CEO)
review_cycle: quarterly
last_reviewed: 2026-12-30
---

# Production Host Hardening Verification

[Tracking issue #887](https://github.com/jerry200176-png/AllTrue_System/issues/887) remains open. The quarterly review on 2026-12-30 checked the repository's workflow and reporting rules only. No host was contacted, tested or changed. Current production status remains unverified.

## Reading the daily check

[Pi Health Monitor](../../.github/workflows/pi-health.yml) is scheduled daily at 09:00 Asia/Taipei (01:00 UTC). Its read-only [host controls check](../../scripts/pi-host-hardening-audit.sh) covers firewall, SSH policy, login protection and listener policy in the evaluated context. It does not establish external reachability.

The listener policy accepts the standard ports plus any the owner lists on the host in `/etc/alltrue-audit-ports`: a regular file owned by root, mode `644`, one port number per line and nothing else. Without the file the policy is strict, and an unreadable, writable-by-others or malformed file fails the check. Only the owner edits it. Never put its contents in this repository or a public ticket. To undo, remove the file.

| Evidence from the same run | Interpretation |
|---|---|
| `Host hardening audit (read-only)` succeeds with the expected `OK` summary | The evaluated controls passed for that run. Record the run link, time and revision. |
| The step fails, is skipped, or the result is missing | Treat the evidence as unconfirmed. `continue-on-error` allows other checks to finish. The later `Enforce host hardening result` step fails the job if the audit outcome is anything other than success. |
| The overall job fails | Inspect the step outcomes. Other health checks can fail independently of host controls. |
| No completed run is available | Leave verification open. A schedule alone provides no evidence. |

## Reporting and remediation

On a scheduled failure, the workflow attempts to open or update the single `[ops-alert] Pi Health Monitor failing` issue. The operations notification also depends on the workflow's configuration check. Keep public records to aggregate status and a run link. Use the approved private channel for details.

Record the owner and follow-up decision on [#887](https://github.com/jerry200176-png/AllTrue_System/issues/887). Host changes require separate Founder approval, a reviewed change and a rollback plan. A fresh successful run after that change is needed to document the outcome. This guide grants no authority to change production.

## Historical record

The [2026-08-08 report and 2026-11-27 automation note](https://github.com/jerry200176-png/AllTrue_System/blob/65fbbdc75e1966d13b3565ff8d35ae0520ebcc4d/docs/security/RUNBOOK_HOST_HARDENING_VERIFICATION.md) documented observations and proposed follow-up. That review left remediation open. The previous warning-only description has been superseded by the enforcement step above. Historical service details and proposed checks are excluded from current operating instructions.
