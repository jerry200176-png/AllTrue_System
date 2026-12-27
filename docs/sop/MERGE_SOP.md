# Merge SOP (Risk-Based)

**Owner:** Founder / CTO Agent  
**Tier definitions:** [`docs/governance/RISK_BASED_MERGE_POLICY.md`](../governance/RISK_BASED_MERGE_POLICY.md)  
**Fleet capability:** [portfolio-ops `AUTONOMY_POLICY`](https://github.com/jerry200176-png/portfolio-ops/blob/main/governance/AUTONOMY_POLICY.md) — AllTrue applies its stricter T3/protected product boundary.
**Last verified:** 2026-08-29

## Before opening a PR

1. Local WSL worktree only: run `make agent-preflight` in a **non-forbidden** worktree. Cloud sessions skip this ([`WORKTREE_POLICY.md`](../governance/WORKTREE_POLICY.md)).  
2. Classify **Risk-Class** (R0–R3) and **Autonomy-Tier** (T0–T3); when unsure, pick higher.
3. Ensure tests match risk (R1+ needs regression coverage for the bug/path).

## Before merge

Each class's merge requirements are defined only in [`RISK_BASED_MERGE_POLICY.md`](../governance/RISK_BASED_MERGE_POLICY.md#risk-classes) (not restated here); the lane and gates per class are in [`DELIVERY_LIFECYCLE.md`](DELIVERY_LIFECYCLE.md).

All classes also need the exact final-head review evidence described in [Final-head review evidence](#final-head-review-evidence): a completed clean Codex summary, or an actual independent review recorded by the exact owner for the full head when Codex has not reviewed it. Current-head running/incomplete review or findings cannot be overridden by fallback. Missing evidence is `review-pending`, not merge clearance.

## After required checks (R0–R2 only)

When the applicable risk gates and exact-head review pass without a T3/protected boundary, add `queue`; do not wait for a blanket human approval. A changed head needs fresh CI and review; `review-pending` retains the queue label while waiting. Mechanics: [below](#land-queue-and-auto-delivery-mechanics).

Right before adding `queue`, run the repo's CI preflight script `npm run ci:preflight` (`scripts/ci-preflight.mjs`; not the retired local agent preflight). It checks the branch name, `sync-generated --check`, workflow YAML sanity, secret patterns in the diff and the legacy PR-size limit. It does not run `routes --check`, the ratchets, presubmit CHECK 0d or the declaration lint; those remain CI's job. For an agent, `.claude/hooks/guard_bash.py` runs it on every `git push`, together with the other fast pre-push checks listed in `scripts/agent-prepush.sh` (the same list lefthook runs for people); a failing check blocks the push and prints the fix.

```bash
gh pr edit <PR-number> --add-label queue
```

This SOP does not authorize a ruleset edit or a fake owner review marker. Never `--admin`. If a **code** merge to `main` starts `deploy.yml`, that is the product control plane (I1). Docs-only still skips deploy. Extra mutation uses committed `workflow_dispatch`, never SSH / artisan / phpunit on the Pi.

## R3 control-plane self-check (author, before asking for R3 review)

Seen on 2026-11-07: 18 R3 FAIL rounds, most of them "a guard mutant survives / a test is missing". Run this list on your own diff first; the reviewer should find new things, not these.

1. **Fail closed.** For every input of a gate (comment, API field, flag, timestamp, list): missing, `null`, non-boolean and tied values must block, not pass. Compare with `=== false` / `=== true`, never truthiness; a tie never gets decided by sort order.
2. **Cleanup in `finally`.** Temp dirs, repos and locks are removed on success, failure and throw.
3. **One test per credential or security line.** Delete the line in a scratch copy: a test must go red (credential helper, token scope, ownership check, base-branch check).
4. **Mutation-check each key line.** By hand: flip or drop every guard line (a condition, a `!`, a veto, an early return) in a scratch copy and confirm a test fails. If an advisory mutation job ran on the PR (today: `infection-billing.yml`, which reports in its job summary and artifact), every survivor it lists on a guard line must also get a test that fails for it before you ask for R3 review. Survivors on logging or message text may stay.
5. **The sticky evidence is one record.** Codex keeps a single state comment per PR, so a late review of an older commit overwrites newer findings. Do not rely on it alone; also read `pulls/N/reviews` when a gate depends on findings of an earlier head.
6. **Run it unset and set.** A test that reads the environment (`GITHUB_REPOSITORY`, `REPO`) passes with the variable unset, `x/y` and the real value.

## Route each PR once

Run `node scripts/ci/pr-digest.mjs --triage` for the next-action groups. Use `--pr N` for the PR you take. The short view reads checks and issue metadata, skips comments and comparisons, and gives each number one group. `review/<app>` suggests a compatible connector from the verified opener. Check actual contributors and existing assignments first. `verify` still needs a current thread and policy check. Never approve your own work, including a shared branch. A prose review alone does not change `review/final-head`.

- Use `autoland` for eligible changes. It reuses the queue checks, current review and resolved threads. Leave it off all paths on the governance T3 prefix list (including migrations) and delivery/control-plane paths. This path filter cannot clear a content-based risk or review gate. For those paths, verify the applicable decision and reviewed version, remove `autoland` while held, then request `queue` explicitly. A queue label records merge intent only. It cannot grant permission to deploy.
- To pause, apply `hold` before handing off. `needs-founder`, `status:blocked` and `do-not-touch` also stop the queue. Clear the stop once its owner confirms the prerequisite. To cancel, remove **both** enrollment labels while held. A plan, a message or green checks cannot authorize a release.
- The queue reads the live PR again before every squash, including batches. GitHub pins the head at merge but cannot atomically pin labels. If a hold races a merge, check main and the pending release target immediately. Keep production review separate.
- The first responder owns the current head until handoff. Record the PR number, head, remaining failure and next check time in the team ledger. A new head replaces the old assignment. Keep independent evidence for the exact version and skip duplicate reviews.

## Dependabot PRs

`autoland` skips bot-authored PRs (`untrusted author` in `.github/scripts/autoland.mjs`; the land queue only runs such PRs serially), so a Dependabot PR never gets queued by itself. Founder decision 2026-11-14 (coordinating chat): for a **patch or minor** update the agent merges it directly with a normal squash merge (`gh pr merge --squash`, never `--admin`) once all of these hold:
- the PR body has the risk declaration (`python3 scripts/governance/pr_declaration.py`), added by the agent if the bot omitted it;
- every required check is green on the head, including the full PHPUnit / Vitest run;
- an independent reviewer has read the upstream release notes for each changed package, checked the lock diff touches only those packages, and checked the app's use of any changed behaviour (e.g. queued closures for a serialization library); its marker is on the head;
- no review thread is open.

A **major** version, a change outside lock files, or anything the reviewer flags stays with the Founder.

## Continue an approved task

Apply [approval continuity](../governance/RISK_BASED_MERGE_POLICY.md#approval-continuity-within-the-authorized-task): after explicit Founder GO, execute the approved scope without asking again at every merge/deploy/verification step. Recheck exact-head evidence and the approved boundary; request a new decision only for a material scope change or a genuinely missing authorization. Existing platform gates remain mandatory.

## After merge

Follow [`DELIVERY_LIFECYCLE.md`](DELIVERY_LIFECYCLE.md) stages 7–9 (release → verify → done). For high-risk changes also update the Knowledge Graph / Lessons.

## Do not

- Force-push `main`.  
- Bypass required checks (`--admin`).  
- Wait for a human merge click when checks are already green and no T3/protected boundary is involved.
- Re-enable known CI-storm / autonomous-loop workflows without R3.  
- Use a fake second identity to satisfy R2/R3.

## Land queue and auto-delivery mechanics

For same-repository, non-draft PRs, `.github/workflows/presubmit.yml` evaluates the diff from the base revision using `scripts/governance/autonomy_gate.py`.

**Auto-merge is dormant.** `.github/workflows/auto-merge-safe.yml` would enable GitHub server-side squash auto-merge for an exact, declared, machine-validated T0/T1 result, but its `enable-auto-merge` job holds (exit 0, no merge) until `review/final-head` is a required check in the main ruleset. That is not the case today, so land every PR with the `queue` label.

### Land queue

Add label `queue` to a green-ready PR instead of racing `gh pr update-branch` or `gh pr merge --auto`. `.github/workflows/land-queue.yml` runs its script from the base branch and never executes PR code. It never rewrites a batchable PR; a conflict, failed required check, or unresolved review thread removes `queue` with one per-head explanation. Unknown thread metadata never merges. Green required checks and zero unresolved threads still need exact-head review evidence: missing or incomplete review waits as `review-pending`, retaining `queue`. Immediately before every serial or batch squash, the queue re-reads both threads and review for the tested head. With strict up-to-date off it tests 1–4 eligible heads merged onto the main tip, then lands only a green batch whose base and member heads remain unchanged (the bors / merge-queue model: test the merge, never update the PR, so its CI and review stay valid). Batching: the queue cuts `chore/land-queue-batch-<run>` from the main tip and merges up to 4 oldest eligible heads into it (a conflicting PR is left out with a comment), dispatches the required-check workflows on it, and squash-merges the members in order only when every required context is green and main has not moved. Red or timed out: members get a `batch-failed` comment and land one at a time. A head that already contains main merges serially (one per run). Only serial-only PRs (untrusted author, failed batch, `intentional-revert`) are updated (`behindBy`) before a serial merge, so strict off never merges an untested combination. Fork PRs never queue. Never `--admin`. GitHub's native merge queue is unavailable for this user-owned repo (the `merge_queue` ruleset probe returned 422).

#### Final-head review evidence

The shared `.github/scripts/review-gate.mjs` accepts a trusted Codex summary only when it is completed for the full lowercase head SHA and explicitly has no unresolved findings. An actual independent review may instead be recorded by the exact repository-owner account with the full-head `independent-review:v1` pass marker when Codex has not reviewed that head. A current-head Codex state with status `failed` (Codex could not run, for example a usage limit) counts as not reviewed: its carried-over findings flag neither passes nor vetoes, and open review threads still block through the land queue. For a PR declaring R3 or T3 (an unknown or unparsable tier counts as R3) the gate additionally needs, on the exact head, an owner `<!-- gate:security-data-reviewer:v1 sha=<head> verdict=pass -->` marker (written by `.claude/agents/security-data-reviewer.md`) or the `independent-review:v1` marker; any owner `gate:<role>:v1 ... verdict=fail` marker on the head vetoes in every lane. Trivial-rebase carry (Gerrit `changekind:TRIVIAL_REBASE`): a Codex clean state, an `independent-review:v1` marker or an R3 marker on an earlier PR head carries to the current head only when the PR's diff against main has the same `git patch-id --verbatim` and every commit added since is a 2-parent merge whose second parent is on main and whose tree equals `git merge-tree --write-tree p1 p2` (the automatic merge). A conflict-resolution or hand-edited merge, a non-merge commit, any binary change in the PR (no blob-sha path any more), any owner `verdict=fail` marker (for the Codex carry) or any API/git error needs a fresh review. Any Codex record whose findings flag is not exactly `false` (also the current head's `failed` sticky state), and any Codex PR review (`pulls/N/reviews`) on a commit added after the old head, stops the carry: Codex keeps one sticky comment, so a late review of an older commit can overwrite an intermediate head's findings. One exception, for the `independent-review:v1` marker carry only (#5201): a usage-limited Codex writes `status: failed` with `has_unresolved_findings: true` without reviewing anything, and on the reviewed head that state never blocked the marker. When every such record is exactly that could-not-run state, sits on the reviewed SHA or one of its ancestors in the PR (never on the current head), is older than the marker comment's creation time, and Codex left no PR review on the reviewed SHA, the marker still carries; anything else (a real-findings or unfinished record, an unreadable time, the same state on the current head) needs a fresh review. A carried verdict's check output names both SHAs (`... marker for <reviewed SHA> carried over base merges to <head>`). The marker is provenance, not a second identity. Current-head findings, an active or otherwise incomplete current-head Codex review, unreadable evidence, or malformed state fail closed; an owner marker cannot override them. Since 2026-12-24 a pass marker (`independent-review` or `gate:security-data-reviewer`) counts only when GitHub recorded that the comment was posted through another vendor's connector app (`performed_via_github_app.slug` in `REVIEWER_APPS`: `chatgpt-codex-connector`, `meta-muse-ai`). Ordinary markers from the shared owner token or Claude cannot pass. Fail markers still block from any owner comment. The sole Claude exception is documented below. An edited comment (GitHub's edit record, or `created_at` ≠ `updated_at`) is never pass evidence, because the shared token can edit owner comments: post a new comment per verdict. A vendor cannot pass a PR opened through its own connector.

`review-gate.yml` publishes `review/final-head` from default-branch code. Its event and scheduled publishers share one non-cancelling lock with pending-run retention, and comment deletion re-evaluates withdrawn evidence. Until the main ruleset pins this check to the GitHub Actions app, native auto-merge stays off (a running/incomplete current-head Codex review also cannot be overridden by owner fallback); use the land queue. The Founder may add the required check only after the workflow is on main and has published its first sweep. This change makes no ruleset mutation. Batch heads have no PR review check; each member is checked in-process before squash.

##### Claude review for a Codex-opened PR

Use the ordinary route first. Only the original repository can use this exception. PR #6745 cannot approve itself. It must first merge into main through the old route, with a successful `review/final-head` and all eight pinned Actions checks completed on its final head before merge. Missing or expired proof disables this route. No old review counts.

1. The Codex author checks the actual history, including patches, transferred work and coauthors. Omit any uncertain or Claude-written version. A shared login or a commit name alone cannot establish independence. Through the official Codex App, post one new unedited declaration on **merged #6745**. Use one to 32 distinct PRs, one per line, full lowercase SHA. Do not copy customer data.
2. A different reviewer in the official Claude App independently reviews the exact version and confirms they contributed no implementation. Check the latest discussions and evidence. After the declaration, post a new, unedited, standalone two-line receipt **on the reviewed PR**. Replace N and SHA. Use the security role for R3/T3 after the security and data review. For a lower tier, use `independent-review:v1` instead of `gate:security-data-reviewer:v1`. Keep detailed findings in the review. If any finding remains, use the ordinary fail verdict and do not issue a pass.

```text
Codex authorship v1. Claude did not write any part of the listed versions.
PR N SHA
```

```text
Claude independent review v1 for PR N. I did not author any part of this version. Approved.
<!-- gate:security-data-reviewer:v1 sha=SHA verdict=pass -->
```

Both Apps, their owner IDs, the posting account and the opening App are pinned. Both receipts must be visible and match GitHub's edit records. No carry on rebase. Edited or minimized receipts, Claude coauthors, unresolved or unanswered threads, a negative decision, a failed or ambiguous Codex state, incomplete pages or an unavailable API keep this route closed. A later error calls for a fail verdict on the same head. The queue rechecks live evidence before squash. The operator must still honor all holds, required checks, launch authorizations and the protected production approval.

[GitHub issue comment evidence](https://docs.github.com/en/rest/issues/comments#get-an-issue-comment) and the [GraphQL review fields](https://docs.github.com/en/graphql/reference/objects#pullrequest) provide provenance for the receipts. Neither service can detect every off-platform contribution. Where uncertain, retain the ordinary independent reviewer.

Installing this control-plane gate remains a T3 merge decision. Existing scoped approvals and accepted review evidence remain valid under [approval continuity](../governance/RISK_BASED_MERGE_POLICY.md#approval-continuity-within-the-authorized-task); this gate does not retroactively reopen completed approved work or grant new merge, deployment, identity, credential or production authority.

After merge, `deploy.yml` remains the only application production executor. Its
deploy and principal-rotation jobs, together with the guarded repair workflows,
share the non-cancelling `alltrue-production-side-effects-v2` concurrency lock;
preflight/classification runs do not occupy that side-effect queue. The deploy
workflow compares the exact production manifest SHA to current `main` and uses
`classify_activation_scope`: tests, docs, Exo metadata, and the read-only
convergence scheduler do not turn an ordinary runtime release into a manual
activation. T0/T1/T2 deploys do not reference the protected
`production-activation` environment; exact-SHA, required CI, preflight,
health/smoke, rollback, and fail-closed behavior remain mandatory.

Control-plane-only changes are reported as `control-plane-verified` once merged
to `main`; they do not require an application runtime deployment and are never
reported as `production-verified`. A mixed control-plane/application change
remains an application release and is classified from its full effect.

Reversible T2 changes with successful exact-target CI, rollback readiness, and
non-protected scope may auto-deploy. Missing or contradictory deterministic
evidence is ambiguous and stays held. T3, unknown classifications, production executor
changes, security/data boundaries, and irreversible operations stay held for
risk-appropriate review or the protected Founder boundary. Only
Founder-required/T3 activation references `production-activation`; all supported events use the same
static policy: Founder required reviewer, self-review allowed, administrator
bypass disabled, and main-only deployment branch policy. Workflow-dispatch typed
confirmation remains only for exceptional manual phases; it is not a second
normal approval path. No fake reviewer or admin bypass is introduced.

Founder 1A (2026-10-07): a deploy run skips the manual approve and uses the reviewer-less,
main-only `production-auto` Environment only when `autonomy_gate.evaluate_founder_go_range`
(see its docstrings for the exact evidence and GO token) accepts every PR between the
production manifest SHA and the target, under both the deployed and the target policy,
again right before the executor. Anything else keeps the unchanged `production-activation`
reviewer gate, and the run summary names the PRs that lack a GO.

This governance change itself is T3: it must pass the governance cool-off and
protected review process before its new capability is used in production.

### Activation classification by effect

For production activation, a sensitive path is a signal for inspection, not an
automatic T3 decision. The deterministic classifier uses three outcomes:

| Activation class | Machine rule | Result |
|---|---|---|
| `routine` | T0/T1/T2 behavior remains unchanged; no protected effect is found | Existing automatic path, with T2 exact-target CI and rollback evidence |
| `guarded-sensitive` | Sensitive runtime path, inspectable read-only diff, at most 3 sensitive files and 240 changed code lines, and no protected effect | Machine minimum T2; existing exact-SHA, rollback, health, critical-smoke, production-verification and automatic abort/rollback path |
| `founder-required` | Control plane, migration/repair, entitlement/deduction, auth trust boundary, billing/ledger semantics, privilege/credential/privacy boundary, uninspectable diff, or boundedness failure | T3/protected; hold for Founder approval |

Generated historical release-note bundles are excluded from current-effect
marker scanning. This removes false T3 classifications caused by old words in a
generated asset while preserving the real business/security operation when the
changed code expresses it. Unknown or missing evidence fails closed.

### Parallel agents

- Before starting: run `node scripts/pr-overlap.mjs` (or read the PR's `<!-- pr-overlap -->` sticky comment). If another open PR touches the same files, coordinate with that session or wait. Prefer small PRs that merge fast (limits: [`FOUNDER_STANDING_DECISIONS.md`](../governance/FOUNDER_STANDING_DECISIONS.md)).
- Landing: add label `queue`. Don't loop `update-branch`, `--auto` or custom merge scripts.
- No stacked PRs: branch from main after the dependency merges.
- Before merging an agent PR, read every `-` line of `git diff origin/main...HEAD`; nothing outside the PR's scope may be removed (2026-10-06 PR-C2 #3631 stale-copy revert).
- Release notes: change fragments only (`docs/changes/…`). Never edit `CHANGELOG.md`, the generated JS or the exemption lists; `phpstan-baseline.neon` may only shrink.
- Deploys: only `deploy.yml`. A range of R0-R2 PRs, or an R3 range that passes the R3 auto controls (final-head Codex review, no open threads, no freeze; no migration, data-repair, identity/credential or control-plane effect), deploys on its own CI with no Founder click; anything else waits for the release train (`FOUNDER_STANDING_DECISIONS.md` 2026-10-21（二）之二), two windows a day at 12:17 and 18:17 Asia/Taipei (Founder 1A, 2026-10-07; batch approvals, 2026-10-14 — see `FOUNDER_STANDING_DECISIONS.md`). Gates exist to stop untrusted input (in-app report text, non-Founder GitHub content, bot output), not Founder-directed work.
- Stale-copy guard: presubmit `[CHECK 0d]` fails a PR that deletes lines another PR merged to main in the last 7 days (`scripts/check-recent-work-revert.py`). Rebuild from current main; if intended, add a PR body line `Rewrites: #N — reason` for each listed PR (presubmit re-runs on body edits).
- Helpers (subagents) start from fresh `origin/main` in their own branch/session; never copy files from another worktree or session.
- Review: when Codex is rate-limited, run `/code-review` (control-plane changes: an independent adversarial reviewer) before merging.
- Codex review: fix P1s and regressions; P2s get one fix round, later P2s become follow-up issues (AGENTS.md §PR review; `docs/governance/FOUNDER_STANDING_DECISIONS.md` ④). Reply to and resolve every thread.
- Codex review threads must be replied to and resolved, or they block merge.
- Presubmit size limits: defined only in [`FOUNDER_STANDING_DECISIONS.md`](../governance/FOUNDER_STANDING_DECISIONS.md) 2026-10-28（二）item 3 (presubmit CHECK 2); split, don't stack.
- A job cancelled after ~15 min with 0 steps is runner starvation — just rerun it.
- New classes need a mapping in `scripts/arch-contexts.json` (FIT-10).
- Anything that needs Jerry: collect it into one list and send it to the coordinating session, not one message per item.
