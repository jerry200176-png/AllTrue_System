---
owner: jerry (CEO)
review_cycle: quarterly
last_reviewed: 2026-11-29
---

# IAM / Access Review

> Addresses [#888](https://github.com/jerry200176-png/AllTrue_System/issues/888). Reference model: Deloitte / DAMA-DMBOK Data Security & SOC2 least-privilege access review (quarterly cycle, `<= 90 days`, tracked automatically in `portfolio-ops/catalog/alltrue.yaml`). Findings below reflect a live read-only GitHub API + workflow reference pull on **2026-11-29** (Pi accounts & SSH keys retain the 2026-08-08 baseline because production SSH is disallowed for agents; see §3–§4).

## 1. GitHub repository access (live pull 2026-11-29)

| Repository | Collaborators (`gh api .../collaborators`) | Role | Delta vs 2026-08-08 |
|---|---|---|---|
| `jerry200176-png/AllTrue_System` | `jerry200176-png` | Admin (owner) | `MonkeyJeng` (formerly Write) is **no longer a repository collaborator** |
| `jerry200176-png/sunrise-cafe` | `jerry200176-png` | Admin (owner) | Single-owner verified |
| `jerry200176-png/bookkeeping` | `jerry200176-png` | Admin (owner) | Single-owner verified |
| `jerry200176-png/portfolio-ops` | `jerry200176-png` | Admin (owner) | Single-owner verified |

All 4 active portfolio repositories are strictly single-owner (`jerry200176-png`).

## 2. GitHub Actions repository secrets (live pull 2026-11-29, names only)

Checked all 23 repository-level secrets against `.github/workflows/*.yml` on `origin/main` (`15899b86b`):

- **Pi deploy secrets (`PI_HOST`, `PI_USER`, `PI_HOST_KEY`, `PI_SSH_HOST`, `PI_SSH_KEY`, `PI_SSH_USER`)**: no longer stored at unscoped repository level (scoped to protected GitHub Environment secrets — improvement vs 2026-08-08). Workflows (`slow-query-report.yml`, `td076-collision-evidence.yml`, `telegram-webhook-presence-audit.yml`, `ui-smoke.yml`) still reference `PI_HOST`, `PI_USER`, and `SMOKE_TEACHER_PASS` — **do not delete those while referenced**.
- **Referenced active repository secrets (19)**: `CLOUDFLARE_ACCOUNT_ID`, `CLOUDFLARE_API_TOKEN`, `DUMP_ARTIFACT_KEY`, `LAND_QUEUE_TOKEN`, `PREVIEW_DEMO_DIRECTOR_PASSWORD`, `PREVIEW_DEMO_PARENT_PHONE`, `PREVIEW_DEMO_PARENT_STUDENT_ID`, `PREVIEW_DEMO_TEACHER_PASSWORD`, `PROJECT_TOKEN`, `SENTRY_DSN`, `SMOKE_BASE_URL`, `SMOKE_DIRECTOR_PASS`, `SMOKE_DIRECTOR_USER`, `SMOKE_TEACHER_LOGIN`, `SMOKE_TEACHER_PASS`, `SMOKE_TEACHER_PASSWORD`, `SMOKE_TEACHER_USER`, `STAGING_GATE_COOKIE`, `UPTIMEROBOT_API_KEY`.
- **Unused repository secret — cleanup candidate (1)**:
  - `CI_DB_PASSWORD` (set `2026-04-24`): **0 references** in `.github/workflows/` on `origin/main`. Safe candidate for Founder removal.
- **One-off repair secrets — retire after workflows archive (3)**:
  - `AGREED_FEE_CORRECTION_CAMPUS_IDS` (`2026-10-21`)
  - `AGREED_FEE_CORRECTION_COURSE_IDS` (`2026-10-21`)
  - `POP_MOUNT_REVIEWED_FINANCIAL_B64` (`2026-11-22`)

## 3. Production Pi (`pi.lifenet.com.tw`) — system accounts (baseline 2026-08-08; not re-queried via SSH)

| User | UID | Note |
|---|---|---|
| `jeng` | 1000 | Colleague account (confirm retention when convenient) |
| `huihui` | 1001 | **Owner action needed**: confirm still needed |
| `admin` | 1002 | Deploy/service account used by GitHub Actions |

Host security posture (firewall, SSH root/password disabled, fail2ban, open ports 22/80/443) is now checked daily via `pi-health.yml` (`docs/changes/2026-11-27-host-hardening-daily-audit.md`, `#887`).

### 3.1 Third-party production agent

The colleague-owned Hermes gateway running under `admin` is tracked as a temporary, Founder-approved exception in [`PRODUCTION_AGENT_EXCEPTION_HERMES_2026-08.md`](./PRODUCTION_AGENT_EXCEPTION_HERMES_2026-08.md) and [Issue #1676](https://github.com/jerry200176-png/AllTrue_System/issues/1676).

## 4. Production Pi — SSH keys authorized on `admin` (baseline 2026-08-08)

| Label | Assessment |
|---|---|
| `rsa-key-20230629` | Dated label (2023). **Owner action needed**: confirm in use or rotate/remove. |
| `github-actions-deploy` | Expected — matches `deploy.yml`'s automated deploy path. |
| *(unlabeled ed25519 key)* | **Owner action needed**: identify owner and label, or remove if unused. |
| `jerry200176@gmail.com` | Founder's key. |

## 5. Third-party platform access (console-only; Founder check on quarterly review)

- [ ] LINE Developers console member list
- [ ] Sentry (`alltrue-n5.sentry.io`) organization members + API key scopes
- [ ] UptimeRobot account access
- [ ] Cloudflare & Google Drive backup folder sharing permissions

## 6. Acceptance against #888

- [x] GitHub repository collaborator & workflow secret-reference inventory refreshed live (`2026-11-29`).
- [x] High-privilege accounts have an owner column above; cross-repo single-owner posture confirmed.
- [x] Quarterly cadence wired into `portfolio-ops/catalog/alltrue.yaml` (`lastAccessReviewAt: "2026-11-29"`, monitored weekly by `portfolio-freshness.py`; next review due **2027-02-27**).
- [ ] Founder-only removals (`CI_DB_PASSWORD`, one-off repair secrets after workflow retirement, legacy Pi SSH keys, third-party console audit) remain explicitly flagged for Founder decision rather than silently mutated.
